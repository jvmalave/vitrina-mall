<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Resuelve la identidad autenticada de un comprador en el Storefront
 * a partir de la cookie HttpOnly `vitrina_customer_jwt` (o Bearer token de respaldo).
 * Reutilizable tanto en Q&A público (Etapa 1) como en Mensajería Privada (Etapa 2).
 */
class CustomerSessionResolver
{
    public const CUSTOMER_COOKIE_NAME = 'vitrina_customer_jwt';

    /**
     * Devuelve los datos del usuario autenticado o null si no existe sesión válida.
     *
     * @return array{id: string, name: string, email: string|null, phone: string|null, role: string}|null
     */
    public function resolve(Request $request): ?array
    {
        $cookieToken = $request->cookie(self::CUSTOMER_COOKIE_NAME);
        $rawToken = (is_string($cookieToken) && $cookieToken !== '')
            ? $cookieToken
            : $request->bearerToken();

        if (! is_string($rawToken) || trim($rawToken) === '') {
            return null;
        }

        try {
            $payload = auth()->guard('api')->setToken($rawToken)->getPayload();
            $sub = (string) ($payload->get('sub') ?? '');
            $role = (string) ($payload->get('role') ?? 'customer');
        } catch (\Throwable) {
            return null;
        }

        if ($sub === '') {
            return null;
        }

        // Identidad global de compradores en public.users; usuarios de tienda en el esquema tenant activo
        $user = $role === 'customer'
            ? DB::table('public.users')
                ->where('id', $sub)
                ->whereNull('deleted_at')
                ->first(['id', 'name', 'email', 'phone', 'role'])
            : DB::table('users')
                ->where('id', $sub)
                ->whereNull('deleted_at')
                ->first(['id', 'name', 'email', 'role']);

        if (! $user) {
            return null;
        }

        return [
            'id'    => (string) $user->id,
            'name'  => (string) ($user->name ?? 'Vecino'),
            'email' => isset($user->email) ? (string) $user->email : null,
            'phone' => isset($user->phone) ? (string) $user->phone : null,
            'role'  => (string) ($user->role ?? $role),
        ];
    }

    /**
     * Genera el nombre abreviado para la vitrina pública (ej. "María Eugenia Lobo" -> "María L.").
     * Por qué: protege la privacidad vecinal evitando exponer apellidos completos o datos de contacto.
     */
    public function abbreviateDisplayName(string $fullName): string
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', strip_tags($fullName)));
        if ($clean === '') {
            return 'Vecino';
        }

        $parts = explode(' ', $clean);
        $first = mb_convert_case($parts[0], MB_CASE_TITLE, 'UTF-8');

        if (count($parts) === 1) {
            return mb_substr($first, 0, 80, 'UTF-8');
        }

        $lastPart = end($parts);
        $initial = mb_strtoupper(mb_substr((string) $lastPart, 0, 1, 'UTF-8'), 'UTF-8');

        return mb_substr("{$first} {$initial}.", 0, 80, 'UTF-8');
    }
}
