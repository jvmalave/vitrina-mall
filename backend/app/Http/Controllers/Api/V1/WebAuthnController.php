<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\WebauthnCredential;
use App\Services\Auth\WebAuthnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Throwable;

class WebAuthnController extends Controller
{
    public function __construct(private readonly WebAuthnService $webAuthnService) {}

    public function listCredentials(Request $request): JsonResponse
    {
        $items = WebauthnCredential::where('user_id', (string)$request->user()->id)
            ->orderByDesc('updated_at')
            ->get(['id', 'device_label', 'last_used_at', 'created_at']);

        return response()->json([
            'status' => 'success',
            'data' => $items,
        ]);
    }

    public function deleteCredential(Request $request, int$id): JsonResponse
    {
        $deleted = WebauthnCredential::where('user_id', (string)$request->user()->id)
            ->where('id', $id)
            ->delete();

        return response()->json([
            'status' => 'success',
            'data' => ['deleted' => $deleted],
        ]);
    }

    public function registerOptions(Request $request): JsonResponse
    {
        $rpId = $this->resolveRpId($request);
        $options =$this->webAuthnService->getRegistrationOptions(
            user: $request->user(),
            rpId: $rpId,
            rpName: 'Vitrina Mall',
        );

        return response()->json([
            'status' => 'success',
            'data' => $options,
        ]);
    }

    public function registerVerify(Request $request): JsonResponse
    {
        $validated =$request->validate([
            'clientDataJSON' => ['required', 'string'],
            'attestationObject' => ['required', 'string'],
            'device_label' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $credential =$this->webAuthnService->verifyRegistration(
                user: $request->user(),
                payload: $validated,
                rpId: $this->resolveRpId($request),
                rpName: 'Vitrina Mall',
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Acceso biométrico registrado correctamente.',
                'data' => [
                    'id' => $credential->id,
                    'device_label' => $credential->device_label,
                ],
            ], Response::HTTP_CREATED);
        } catch (Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function loginOptions(Request $request): JsonResponse
    {
        $validated =$request->validate([
            'email' => ['nullable', 'email'],
        ]);

        $options =$this->webAuthnService->getLoginOptions(
            email: $validated['email'] ?? null,
            rpId: $this->resolveRpId($request),
            rpName: 'Vitrina Mall',
        );

        return response()->json([
            'status' => 'success',
            'data' => $options,
        ]);
    }

    public function loginVerify(Request $request): JsonResponse
    {
        $validated =$request->validate([
            'challenge_token' => ['required', 'string'],
            'id' => ['required', 'string'],
            'clientDataJSON' => ['required', 'string'],
            'authenticatorData' => ['required', 'string'],
            'signature' => ['required', 'string'],
        ]);

        try {
            $user =$this->webAuthnService->verifyLogin(
                payload: $validated,
                rpId: $this->resolveRpId($request),
                rpName: 'Vitrina Mall',
            );
        } catch (Throwable $e) {
            return response()->json([
                'error' => $e->getMessage(),
                'message' => $e->getMessage(),
            ], Response::HTTP_UNAUTHORIZED);
        }

        if ($user->deleted_at !== null) {
            return response()->json([
                'error' => 'Acceso revocado. Esta cuenta de usuario ha sido eliminada de la tienda.',
                'message' => 'Acceso revocado. Esta cuenta de usuario ha sido eliminada de la tienda.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        if (isset($user->is_active) && ! (bool)$user->is_active) {
            return response()->json([
                'error' => 'Cuenta desactivada temporalmente. Contacta al propietario de la tienda.',
                'message' => 'Cuenta desactivada temporalmente. Contacta al propietario de la tienda.',
            ], Response::HTTP_FORBIDDEN);
        }

        $tenantUuid =$this->resolveTenantUuid();
        $userRole =$user->role ?? 'customer';
        $mustChangePassword = (bool) ($user->must_change_password ?? false);

        $token = auth()->guard('api')->claims([
            'tenant_id' => $tenantUuid,
            'role' => $userRole,
        ])->login($user);

        $jsonResponse = response()->json([
            'message' => 'Inicio de sesión biométrico exitoso.',
            'access_token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => auth()->guard('api')->factory()->getTTL() * 60,
            'must_change_password' => $mustChangePassword,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $userRole,
                'is_active' => (bool) ($user->is_active ?? true),
                'can_operate_pos' => in_array($userRole, ['owner', 'manager'], true) ? true : (bool) ($user->can_operate_pos ?? false),
                'must_change_password' => $mustChangePassword,
                'password_changed_at' => $user->password_changed_at?->toIso8601String(),
            ],
        ], Response::HTTP_OK);

        $isSecure = $request->isSecure() || strtolower((string) $request->header('X-Forwarded-Proto')) === 'https';
        $cookieName = $userRole === 'customer' ? 'vitrina_customer_jwt' : 'vitrina_admin_jwt';

        return $jsonResponse->withCookie(cookie(
            name: $cookieName,
            value: $token,
            minutes: (int) auth()->guard('api')->factory()->getTTL(),
            path: '/',
            domain: null,
            secure: $isSecure,
            httpOnly: true,
            raw: false,
            sameSite: 'Lax',
        ));
    }

    private function resolveRpId(Request $request): string
    {
        $host =$request->getHost();
        return $host !== '' ?$host : 'localhost';
    }

    private function resolveTenantUuid(): string
    {
        if (app()->bound('tenant.uuid')) {
            return (string) app('tenant.uuid');
        }

        $row = DB::selectOne('SHOW search_path');
        $path = (string) ($row->search_path ?? '');
        if (preg_match('/tenant_([0-9a-f\-]+)/i', $path,$m)) {
            return $m[1];
        }

        return 'default';
    }
}
