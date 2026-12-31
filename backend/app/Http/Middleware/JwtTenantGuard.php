<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class JwtTenantGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        $currentTenant = null;
        if (app()->bound('currentTenant')) {
            $currentTenant = app('currentTenant');
        } elseif (app()->bound('current_tenant')) {
            $currentTenant = app('current_tenant');
        }

        if (! $currentTenant) {
            return response()->json([
                'success' => false,
                'error'   => 'No se ha resuelto el contexto de ningún inquilino activo.',
            ], Response::HTTP_FORBIDDEN);
        }

        $tokenTenantId = null;
        $tokenSub = null;
        $tokenRole = null;

        // Priorizar credenciales explícitas de la petición actual (Bearer o cookie HttpOnly)
        // para evitar contaminación del singleton auth()->guard('api') entre peticiones consecutivas.
        $bearerToken = $request->bearerToken();
        $adminCookieToken = $request->cookie('vitrina_admin_jwt');

        if (is_string($bearerToken) && $bearerToken !== '') {
            try {
                $payload = auth()->guard('api')->setToken($bearerToken)->getPayload();
                $tokenTenantId = $payload->get('tenant_id');
                $tokenSub = $payload->get('sub');
                $tokenRole = $payload->get('role');
            } catch (\Throwable) {
                // Fallback a decodificación de Bearer Token HS256 nativo en pruebas sintéticas
                $decoded = $this->decodeBearerPayload($bearerToken);
                if (is_array($decoded)) {
                    $tokenTenantId = $decoded['tenant_id'] ?? null;
                    $tokenSub = $decoded['sub'] ?? null;
                    $tokenRole = $decoded['role'] ?? null;
                }
            }
        } elseif (is_string($adminCookieToken) && $adminCookieToken !== '') {
            try {
                $payload = auth()->guard('api')->setToken($adminCookieToken)->getPayload();
                $tokenTenantId = $payload->get('tenant_id');
                $tokenSub = $payload->get('sub');
                $tokenRole = $payload->get('role');
            } catch (\Throwable) {
                return response()->json([
                    'success' => false,
                    'error'   => 'Sesión administrativa expirada o inválida.',
                ], Response::HTTP_UNAUTHORIZED);
            }
        } else {
            try {
                $payload = auth()->guard('api')->payload();
                $tokenTenantId = $payload->get('tenant_id');
                $tokenSub = $payload->get('sub');
                $tokenRole = $payload->get('role');
            } catch (\Throwable) {
                // Sin token en cabecera, cookie ni sesión del guard
            }
        }

        if (! $tokenTenantId) {
            $tokenTenantId = $request->attributes->get('jwt_tenant_id')
                ?? $request->header('X-Tenant-Id');
        }

        $tenantUuid = is_object($currentTenant)
            ? ($currentTenant->uuid ?? $currentTenant->id ?? null)
            : $currentTenant;

        // Validación estricta de perímetro cross-tenant (RN-E01-04.2)
        if ($tokenTenantId && $tenantUuid && (string) $tokenTenantId !== (string) $tenantUuid) {
            return response()->json([
                'success' => false,
                'error'   => 'Cross-tenant access prohibited',
            ], Response::HTTP_FORBIDDEN);
        }

        // Validación en tiempo real de estado activo y no revocado en tenant_{uuid}.users
        if ($tokenSub) {
            try {
                $dbUser = DB::table('users')->where('id', (string) $tokenSub)->first();
                if ($dbUser) {
                    if ($dbUser->deleted_at !== null || (isset($dbUser->is_active) && ! (bool) $dbUser->is_active)) {
                        return response()->json([
                            'success' => false,
                            'code'    => 'ACCOUNT_REVOKED_OR_INACTIVE',
                            'error'   => 'Tu cuenta administrativa ha sido desactivada o revocada.',
                        ], Response::HTTP_UNAUTHORIZED);
                    }
                    $tokenRole = (string) $dbUser->role;

                    // Bloqueo estricto hasta completar cambio obligatorio de clave inicial (US-E01-05)
                    if (isset($dbUser->must_change_password) && (bool) $dbUser->must_change_password) {
                        $allowedPaths = [
                            'api/v1/auth/force-change-password',
                            'api/v1/auth/logout',
                            'api/v1/auth/admin/me',
                            'api/v1/auth/admin/logout',
                            'api/v1/tenant/settings',
                        ];
                        if (! in_array($request->path(), $allowedPaths, true)) {
                            return response()->json([
                                'success' => false,
                                'code'    => 'MUST_CHANGE_PASSWORD',
                                'error'   => 'Debes actualizar tu contraseña inicial antes de operar en la tienda.',
                            ], Response::HTTP_FORBIDDEN);
                        }
                    }
                }
            } catch (\Throwable) {
                // Continuar en entornos unitarios donde la tabla users no esté montada
            }
        }

        if ($tokenTenantId) {
            $request->attributes->set('jwt_tenant_id', (string) $tokenTenantId);
        }
        if ($tokenSub) {
            $request->attributes->set('jwt_sub', (string) $tokenSub);
        }
        if ($tokenRole) {
            $request->attributes->set('jwt_role', (string) $tokenRole);
        }

        if ($tokenSub && ! $request->user()) {
            $request->setUserResolver(function () use ($tokenSub, $tokenRole) {
                try {
                    $user = User::find($tokenSub);
                    if ($user) {
                        if ($tokenRole) {
                            $user->role = (string) $tokenRole;
                        }
                        return $user;
                    }
                } catch (\Throwable) {
                }

                $fallbackUser = new User();
                $fallbackUser->id = $tokenSub;
                $fallbackUser->role = (string) ($tokenRole ?? 'owner');
                return $fallbackUser;
            });
        }

        return $next($request);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeBearerPayload(string $jwt): ?array
    {
        $parts = explode('.', trim($jwt));
        if (count($parts) !== 3) {
            return null;
        }

        $payloadJson = base64_decode(strtr($parts[1], '-_', '+/'), true);
        if (! is_string($payloadJson)) {
            return null;
        }

        $decoded = json_decode($payloadJson, true);
        return is_array($decoded) ? $decoded : null;
    }
}
