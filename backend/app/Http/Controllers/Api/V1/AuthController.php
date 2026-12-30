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
    private const CUSTOMER_COOKIE_NAME = 'vitrina_customer_jwt';
    private const ADMIN_COOKIE_NAME = 'vitrina_admin_jwt';

    private function isSecureRequest(Request $request): bool
    {
        return $request->isSecure()
            || strtolower((string) $request->header('X-Forwarded-Proto')) === 'https';
    }

    private function makeCustomerAuthCookie(string $token, int $ttlMinutes, Request $request): \Symfony\Component\HttpFoundation\Cookie
    {
        $domain = config('auth.customer_cookie_domain') ?: null;

        return cookie(
            name: self::CUSTOMER_COOKIE_NAME,
            value: $token,
            minutes: $ttlMinutes,
            path: '/',
            domain: $domain,
            secure: $this->isSecureRequest($request),
            httpOnly: true,
            raw: false,
            sameSite: 'Lax',
        );
    }

    private function makeAdminAuthCookie(string $token, int $ttlMinutes, Request $request): \Symfony\Component\HttpFoundation\Cookie
    {
        return cookie(
            name: self::ADMIN_COOKIE_NAME,
            value: $token,
            minutes: $ttlMinutes,
            path: '/',
            domain: null,
            secure: $this->isSecureRequest($request),
            httpOnly: true,
            raw: false,
            sameSite: 'Lax',
        );
    }

    private function expireAdminAuthCookie(Request $request): \Symfony\Component\HttpFoundation\Cookie
    {
        return cookie(
            name: self::ADMIN_COOKIE_NAME,
            value: '',
            minutes: -2628000,
            path: '/',
            domain: null,
            secure: $this->isSecureRequest($request),
            httpOnly: true,
            raw: false,
            sameSite: 'Lax',
        );
    }

    private function expireCustomerAuthCookie(Request $request): \Symfony\Component\HttpFoundation\Cookie
    {
        $domain = config('auth.customer_cookie_domain') ?: null;

        return cookie(
            name: self::CUSTOMER_COOKIE_NAME,
            value: '',
            minutes: -2628000,
            path: '/',
            domain: $domain,
            secure: $this->isSecureRequest($request),
            httpOnly: true,
            raw: false,
            sameSite: 'Lax',
        );
    }

    /**
     * Registro global de comprador (rol customer) para todo el ecosistema Vitrina Mall.
     */
    public function register(Request $request): JsonResponse
    {
        $request->merge([
            'id_number' => strtoupper(trim((string) $request->input('id_number', ''))),
            'email'     => strtolower(trim((string) $request->input('email', ''))),
        ]);

        $validated = $request->validate([
            'name'      => 'required|string|min:2|max:120',
            'id_number' => 'required|string|min:5|max:30',
            'phone'     => 'required|string|min:7|max:30',
            'address'   => 'nullable|string|max:300',
            'email'     => 'required|email|max:150',
            'password'  => 'required|string|min:8|confirmed',
        ], [
            'id_number.unique'   => 'Esta cédula o RIF ya está registrada en Vitrina Mall. Inicia sesión con tu cuenta.',
            'email.unique'       => 'Este correo electrónico ya está registrado. Inicia sesión con tu cuenta.',
            'password.confirmed' => 'Las contraseñas no coinciden.',
            'password.min'       => 'La contraseña debe tener al menos 8 caracteres.',
        ]);

        $errors = [];
        if (\Illuminate\Support\Facades\DB::table('public.users')->where('id_number', $validated['id_number'])->exists()) {
            $errors['id_number'] = ['Esta cédula o RIF ya está registrada en Vitrina Mall. Inicia sesión con tu cuenta.'];
        }
        if (\Illuminate\Support\Facades\DB::table('public.users')->where('email', $validated['email'])->exists()) {
            $errors['email'] = ['Este correo electrónico ya está registrado. Inicia sesión con tu cuenta.'];
        }
        if (! empty($errors)) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }

        $user = new \App\Models\User();
        $user->setTable('public.users');
        $user->fill([
            'name'      => trim((string) $validated['name']),
            'id_number' => $validated['id_number'],
            'phone'     => trim((string) $validated['phone']),
            'address'   => ! empty($validated['address']) ? trim((string) $validated['address']) : null,
            'email'     => $validated['email'],
            'password'  => \Illuminate\Support\Facades\Hash::make((string) $validated['password']),
            'role'      => 'customer',
        ]);
        $user->save();

        $tenantUuid = $this->resolveTenantUuid();
        $token = auth()->guard('api')->claims([
            'tenant_id' => $tenantUuid,
            'role'      => 'customer',
        ])->login($user);

        $cartToken = $request->header('X-Cart-Session');
        $cartPayload = null;

        if (! empty($cartToken)) {
            try {
                $consolidatedCart = $this->cartMergerService->mergeGuestCart(
                    $tenantUuid,
                    (string) $user->id,
                    $cartToken
                );
                $cartPayload = $consolidatedCart->toArray();
            } catch (Throwable $e) {
                Log::warning('[Auth] No fue posible fusionar el carrito tras registro: ' . $e->getMessage());
            }
        }

        $response = [
            'message'              => 'Cuenta creada exitosamente.',
            'access_token'         => $token,
            'token_type'           => 'Bearer',
            'expires_in'           => auth()->guard('api')->factory()->getTTL() * 60,
            'must_change_password' => false,
            'user'                 => [
                'id'        => $user->id,
                'name'      => $user->name,
                'email'     => $user->email,
                'id_number' => $user->id_number,
                'phone'     => $user->phone,
                'address'   => $user->address,
                'role'      => 'customer',
            ],
        ];

        if ($cartPayload !== null) {
            $response['cart'] = $cartPayload;
        }

        return response()->json($response, Response::HTTP_CREATED)->withCookie(
            $this->makeCustomerAuthCookie($token, (int) auth()->guard('api')->factory()->getTTL(), $request)
        );
    }

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email'    => 'required|email',
            'password' => 'required|string',
        ]);

        $user = null;

        if (auth()->guard('api')->validate($credentials)) {
            $user = auth()->guard('api')->getProvider()->retrieveByCredentials($credentials);
        } else {
            // Fallback: buscar comprador global en public.users (identidad única del ecosistema)
            $globalUser = (new \App\Models\User())
                ->setTable('public.users')
                ->newQuery()
                ->where('email', strtolower(trim((string) $credentials['email'])))
                ->whereNull('deleted_at')
                ->first();

            if ($globalUser && \Illuminate\Support\Facades\Hash::check((string) $credentials['password'], (string) $globalUser->password)) {
                $user = $globalUser;
            }
        }

        if (! $user) {
            return response()->json([
                'error'   => 'Credenciales inválidas.',
                'message' => 'Credenciales inválidas.',
            ], Response::HTTP_UNAUTHORIZED);
        }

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
                'id_number'            => $user->id_number,
                'phone'                => $user->phone,
                'address'              => $user->address,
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

        $jsonResponse = response()->json($response, Response::HTTP_OK);

        if ($userRole === 'customer') {
            return $jsonResponse->withCookie(
                $this->makeCustomerAuthCookie($token, (int) auth()->guard('api')->factory()->getTTL(), $request)
            );
        }

        return $jsonResponse->withCookie(
            $this->makeAdminAuthCookie($token, (int) auth()->guard('api')->factory()->getTTL(), $request)
        );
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
     * GET /api/v1/auth/me
     * Verifica criptográficamente la sesión activa desde cookie HttpOnly (o Bearer) y retorna el perfil.
     */
    public function me(Request $request): JsonResponse
    {
        $cookieToken = $request->cookie(self::CUSTOMER_COOKIE_NAME);
        $rawToken = (is_string($cookieToken) && $cookieToken !== '') ? $cookieToken : $request->bearerToken();

        if (! is_string($rawToken) || $rawToken === '') {
            return response()->json([
                'authenticated' => false,
                'user'          => null,
            ], Response::HTTP_OK);
        }

        try {
            $payload = auth()->guard('api')->setToken($rawToken)->getPayload();
            $sub = (string) ($payload->get('sub') ?? '');
            $role = (string) ($payload->get('role') ?? 'customer');
        } catch (\Throwable) {
            $res = response()->json([
                'authenticated' => false,
                'user'          => null,
            ], Response::HTTP_OK);

            return is_string($cookieToken) && $cookieToken !== ''
                ? $res->withCookie($this->expireCustomerAuthCookie($request))
                : $res;
        }

        if ($sub === '') {
            return response()->json(['authenticated' => false, 'user' => null], Response::HTTP_OK);
        }

        $user = $role === 'customer'
            ? \Illuminate\Support\Facades\DB::table('public.users')
                ->where('id', $sub)
                ->whereNull('deleted_at')
                ->first(['id', 'name', 'email', 'id_number', 'phone', 'address', 'role'])
            : \Illuminate\Support\Facades\DB::table('users')
                ->where('id', $sub)
                ->whereNull('deleted_at')
                ->first(['id', 'name', 'email', 'role']);

        if (! $user) {
            $res = response()->json([
                'authenticated' => false,
                'user'          => null,
            ], Response::HTTP_OK);

            return is_string($cookieToken) && $cookieToken !== ''
                ? $res->withCookie($this->expireCustomerAuthCookie($request))
                : $res;
        }

        return response()->json([
            'authenticated' => true,
            'user'          => [
                'id'        => (string) $user->id,
                'name'      => $user->name,
                'email'     => $user->email,
                'id_number' => $user->id_number ?? null,
                'phone'     => $user->phone ?? null,
                'address'   => $user->address ?? null,
                'role'      => $user->role ?? $role,
            ],
        ], Response::HTTP_OK);
    }

    /**
     * POST /api/v1/auth/customer-logout
     * Invalida el JWT del comprador y expira la cookie HttpOnly.
     */
    public function customerLogout(Request $request): JsonResponse
    {
        try {
            $rawToken = $request->cookie(self::CUSTOMER_COOKIE_NAME) ?: $request->bearerToken();
            if (is_string($rawToken) && $rawToken !== '') {
                auth()->guard('api')->setToken($rawToken)->invalidate();
            }
        } catch (\Throwable) {
            // Token expirado o inválido: igualmente se expira la cookie
        }

        return response()->json([
            'message' => 'Sesión cerrada exitosamente.',
        ], Response::HTTP_OK)->withCookie($this->expireCustomerAuthCookie($request));
    }

    /**
     * GET /api/v1/auth/admin/me
     * Verifica criptográficamente la sesión del panel administrativo desde cookie HttpOnly.
     */
    public function adminMe(Request $request): JsonResponse
    {
        $cookieToken = $request->cookie(self::ADMIN_COOKIE_NAME);
        $rawToken = (is_string($cookieToken) && $cookieToken !== '') ? $cookieToken : $request->bearerToken();

        if (! is_string($rawToken) || $rawToken === '') {
            return response()->json([
                'authenticated' => false,
                'user'          => null,
            ], Response::HTTP_OK);
        }

        try {
            $payload = auth()->guard('api')->setToken($rawToken)->getPayload();
            $sub = (string) ($payload->get('sub') ?? '');
            $tokenRole = (string) ($payload->get('role') ?? '');
            $tokenTenantId = (string) ($payload->get('tenant_id') ?? '');
            $exp = (int) ($payload->get('exp') ?? 0);
        } catch (\Throwable) {
            $res = response()->json([
                'authenticated' => false,
                'user'          => null,
            ], Response::HTTP_OK);

            return is_string($cookieToken) && $cookieToken !== ''
                ? $res->withCookie($this->expireAdminAuthCookie($request))
                : $res;
        }

        $currentTenantUuid = $this->resolveTenantUuid();
        if ($sub === '' || $tokenRole === 'customer' || ($tokenTenantId !== '' && $currentTenantUuid !== '' && $tokenTenantId !== $currentTenantUuid)) {
            $res = response()->json([
                'authenticated' => false,
                'user'          => null,
            ], Response::HTTP_OK);

            return is_string($cookieToken) && $cookieToken !== ''
                ? $res->withCookie($this->expireAdminAuthCookie($request))
                : $res;
        }

        $user = \Illuminate\Support\Facades\DB::table('users')
            ->where('id', $sub)
            ->whereNull('deleted_at')
            ->first();

        if (! $user || (isset($user->is_active) && ! (bool) $user->is_active)) {
            $res = response()->json([
                'authenticated' => false,
                'user'          => null,
            ], Response::HTTP_OK);

            return is_string($cookieToken) && $cookieToken !== ''
                ? $res->withCookie($this->expireAdminAuthCookie($request))
                : $res;
        }

        $effectiveRole = (string) ($user->role ?? $tokenRole ?: 'staff');

        return response()->json([
            'authenticated' => true,
            'expires_at'    => $exp,
            'tenant_id'     => $currentTenantUuid,
            'user'          => [
                'id'                   => (string) $user->id,
                'name'                 => (string) $user->name,
                'email'                => (string) $user->email,
                'role'                 => $effectiveRole,
                'is_active'            => (bool) ($user->is_active ?? true),
                'can_operate_pos'      => in_array($effectiveRole, ['owner', 'manager'], true) ? true : (bool) ($user->can_operate_pos ?? false),
                'must_change_password' => (bool) ($user->must_change_password ?? false),
                'password_changed_at'  => ! empty($user->password_changed_at) ? (string) $user->password_changed_at : null,
            ],
        ], Response::HTTP_OK);
    }

    /**
     * POST /api/v1/auth/admin/logout
     * Invalida el JWT administrativo y expira la cookie HttpOnly vitrina_admin_jwt.
     */
    public function adminLogout(Request $request): JsonResponse
    {
        try {
            $rawToken = $request->cookie(self::ADMIN_COOKIE_NAME) ?: $request->bearerToken();
            if (is_string($rawToken) && $rawToken !== '') {
                auth()->guard('api')->setToken($rawToken)->invalidate();
            }
        } catch (\Throwable) {
            // Token expirado o inválido: igualmente se expira la cookie
        }

        return response()->json([
            'message' => 'Sesión administrativa cerrada exitosamente.',
        ], Response::HTTP_OK)->withCookie($this->expireAdminAuthCookie($request));
    }

    /**
     * POST /api/v1/auth/logout
     */
    public function logout(Request $request): JsonResponse
    {
        try {
            $rawToken = $request->bearerToken()
                ?: $request->cookie(self::ADMIN_COOKIE_NAME)
                ?: $request->cookie(self::CUSTOMER_COOKIE_NAME);
            if (is_string($rawToken) && $rawToken !== '') {
                auth()->guard('api')->setToken($rawToken)->invalidate();
            } else {
                auth()->guard('api')->logout();
            }
        } catch (\Throwable) {
            // Token expirado o inválido: igualmente se expiran cookies
        }

        return response()->json([
            'message' => 'Sesión cerrada exitosamente.',
        ], Response::HTTP_OK)
            ->withCookie($this->expireAdminAuthCookie($request))
            ->withCookie($this->expireCustomerAuthCookie($request));
    }
}
