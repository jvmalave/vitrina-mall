<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordWithPinRequest;
use App\Http\Requests\Auth\ForceChangePasswordRequest;
use App\Services\Auth\PasswordLifecycleService;
use App\Services\Cart\CartMergerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AuthController extends Controller
{
    public function __construct(
        private readonly CartMergerService $cartMergerService,
        private readonly PasswordLifecycleService $passwordLifecycleService,
    ) {}

    /**
     * Resuelve el identificador único del inquilino activo.
     */
    private function resolveTenantUuid(): string
    {
        try {
            $tenant = app('current_tenant') ?? app('currentTenant');
            if (is_object($tenant)) {
                return (string) ($tenant->uuid ?? (method_exists($tenant, 'getUuid') ? $tenant->getUuid() : 'global'));
            }
            return 'global';
        } catch (Throwable) {
            return 'global';
        }
    }

    /**
     * Resuelve el nombre comercial de la tienda activa para contextualizar correos.
     */
    private function resolveTenantName(): string
    {
        try {
            $tenant = app('current_tenant') ?? app('currentTenant');
            if (is_object($tenant) && ! empty($tenant->name)) {
                return (string) $tenant->name;
            }
            return 'Vitrina Mall';
        } catch (Throwable) {
            return 'Vitrina Mall';
        }
    }

    /**
     * POST /api/v1/auth/login
     * Autentica al usuario en el esquema tenant activo verificando vigencia, estado activo
     * e indicador de cambio obligatorio de contraseña inicial (US-E01-05).
     */
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email'    => 'required|email',
            'password' => 'required|string',
        ]);

        if (! auth()->guard('api')->validate($credentials)) {
            return response()->json([
                'error'   => 'Credenciales inválidas.',
                'message' => 'Credenciales inválidas.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $user = auth()->guard('api')->getProvider()->retrieveByCredentials($credentials);

        if (! $user || $user->deleted_at !== null) {
            return response()->json([
                'error'   => 'Acceso revocado. Esta cuenta de usuario ha sido eliminada de la tienda.',
                'message' => 'Acceso revocado. Esta cuenta de usuario ha sido eliminada de la tienda.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        if (isset($user->is_active) && ! (bool) $user->is_active) {
            return response()->json([
                'error'   => 'Cuenta desactivada temporalmente. Contacta al propietario de la tienda.',
                'message' => 'Cuenta desactivada temporalmente. Contacta al propietario de la tienda.',
            ], Response::HTTP_FORBIDDEN);
        }

        $tenantUuid = $this->resolveTenantUuid();
        $userRole = $user->role ?? 'customer';
        $mustChangePassword = (bool) ($user->must_change_password ?? false);

        // 1. Emisión del JWT con claims tenant_id y role (RN-E01-04.1)
        $token = auth()->guard('api')->claims([
            'tenant_id' => $tenantUuid,
            'role'      => $userRole,
        ])->login($user);

        // 2. Fusión de carrito ÚNICAMENTE para clientes con sesión temporal activa (US-E06-04)
        $cartToken = $request->header('X-Cart-Session');
        $cartPayload = null;

        if ($userRole === 'customer' && ! empty($cartToken)) {
            try {
                $consolidatedCart = $this->cartMergerService->mergeGuestCart(
                    $tenantUuid,
                    (string) $user->id,
                    $cartToken
                );
                $cartPayload = $consolidatedCart->toArray();
            } catch (Throwable $e) {
                Log::warning('[Auth] No fue posible fusionar el carrito del invitado: ' . $e->getMessage());
            }
        }

        $response = [
            'message'              => $mustChangePassword
                ? 'Inicio de sesión exitoso. Debes actualizar tu contraseña inicial antes de continuar.'
                : 'Inicio de sesión exitoso.',
            'access_token'         => $token,
            'token_type'           => 'Bearer',
            'expires_in'           => auth()->guard('api')->factory()->getTTL() * 60,
            'must_change_password' => $mustChangePassword,
            'user'                 => [
                'id'                   => $user->id,
                'name'                 => $user->name,
                'email'                => $user->email,
                'role'                 => $userRole,
                'is_active'            => (bool) ($user->is_active ?? true),
                'can_operate_pos'      => in_array($userRole, ['owner', 'manager'], true) ? true : (bool) ($user->can_operate_pos ?? false),
                'must_change_password' => $mustChangePassword,
                'password_changed_at'  => $user->password_changed_at?->toIso8601String(),
            ],
        ];

        if ($cartPayload !== null) {
            $response['cart'] = $cartPayload;
        }

        return response()->json($response, Response::HTTP_OK);
    }

    /**
     * POST /api/v1/auth/force-change-password
     * Completa el cambio obligatorio de contraseña en el primer inicio de sesión (US-E01-05).
     */
    public function forceChangePassword(ForceChangePasswordRequest $request): JsonResponse
    {
        $userId = (string) ($request->attributes->get('jwt_sub') ?? $request->user()?->id ?? '');
        if ($userId === '') {
            return response()->json([
                'success' => false,
                'message' => 'Sesión no identificada.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $result = $this->passwordLifecycleService->forceChangePassword(
                userId: $userId,
                newPassword: (string) $request->validated('new_password'),
                tenantUuid: $this->resolveTenantUuid(),
            );

            return response()->json([
                'success' => true,
                'message' => 'Contraseña inicial actualizada exitosamente. Ya puedes operar en la tienda.',
                'data'    => $result,
            ], Response::HTTP_OK);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], Response::HTTP_NOT_FOUND);
        }
    }

    /**
     * POST /api/v1/auth/password/request-pin
     * Valida enfriamiento de 24h en UTC y despacha un PIN numérico de 6 dígitos por correo vía Redis.
     */
    public function requestPasswordPin(Request $request): JsonResponse
    {
        $userId = (string) ($request->attributes->get('jwt_sub') ?? $request->user()?->id ?? '');
        if ($userId === '') {
            return response()->json([
                'success' => false,
                'message' => 'Sesión no identificada.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $result = $this->passwordLifecycleService->requestChangePin(
                userId: $userId,
                tenantUuid: $this->resolveTenantUuid(),
                storeName: $this->resolveTenantName(),
            );

            return response()->json([
                'success' => true,
                'message' => 'Hemos enviado un PIN numérico de 6 dígitos a tu correo electrónico registrado.',
                'data'    => $result,
            ], Response::HTTP_OK);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], Response::HTTP_NOT_FOUND);
        }
    }

    /**
     * POST /api/v1/auth/password/change
     * Valida el PIN vigente, aplica reglas de complejidad y actualiza la contraseña en UTC.
     */
    public function changePasswordWithPin(ChangePasswordWithPinRequest $request): JsonResponse
    {
        $userId = (string) ($request->attributes->get('jwt_sub') ?? $request->user()?->id ?? '');
        if ($userId === '') {
            return response()->json([
                'success' => false,
                'message' => 'Sesión no identificada.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $validated = $request->validated();
            $result = $this->passwordLifecycleService->confirmVoluntaryPasswordChange(
                userId: $userId,
                pin: (string) $validated['pin'],
                newPassword: (string) $validated['new_password'],
                tenantUuid: $this->resolveTenantUuid(),
            );

            return response()->json([
                'success' => true,
                'message' => 'Tu contraseña ha sido actualizada correctamente.',
                'data'    => $result,
            ], Response::HTTP_OK);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], Response::HTTP_NOT_FOUND);
        }
    }


    /**
     * POST /api/v1/auth/forgot-password/request-pin
     * Envía un PIN de 6 dígitos al correo del usuario de la tienda para recuperar contraseña.
     */
    public function requestForgotPasswordPin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
        ]);

        $result = $this->passwordLifecycleService->requestForgotPasswordPin(
            email: (string) $validated['email'],
            tenantUuid: $this->resolveTenantUuid(),
            storeName: $this->resolveTenantName(),
        );

        return response()->json([
            'success' => true,
            'message' => 'Si el correo está asociado a una cuenta activa en esta tienda, recibirás un PIN de 6 dígitos en breve.',
            'data'    => $result,
        ], Response::HTTP_OK);
    }

    /**
     * POST /api/v1/auth/forgot-password/reset
     * Valida el PIN de recuperación y establece una nueva contraseña cumpliendo las reglas estrictas.
     */
    public function resetForgottenPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email'                     => 'required|email',
            'pin'                       => 'required|string|size:6',
            'new_password'              => 'required|string|confirmed',
            'new_password_confirmation' => 'required|string',
        ]);

        try {
            $result = $this->passwordLifecycleService->resetForgottenPasswordWithPin(
                email: (string) $validated['email'],
                pin: (string) $validated['pin'],
                newPassword: (string) $validated['new_password'],
                tenantUuid: $this->resolveTenantUuid(),
            );

            return response()->json([
                'success' => true,
                'message' => 'Contraseña restablecida exitosamente. Ya puedes iniciar sesión con tu nueva clave.',
                'data'    => $result,
            ], Response::HTTP_OK);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }
    /**
     * POST /api/v1/auth/logout
     */
    public function logout(): JsonResponse
    {
        auth()->guard('api')->logout();

        return response()->json([
            'message' => 'Sesión cerrada exitosamente.',
        ], Response::HTTP_OK);
    }
}
