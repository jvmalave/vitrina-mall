<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\Response;

class TenantResolverMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        // 1. Extraer dominio normalizado (soportando cabecera X-Tenant-Domain, storefront y subdominio admin.)
        $rawHost = $request->header('X-Tenant-Domain');
        if (empty($rawHost)) {
            $rawHost = $request->getHost();
        }

        $host = strtolower(trim((string) $rawHost));
        $host = preg_replace('/^admin\./i', '', $host);

        if (empty($host) || in_array($host, ['localhost', '127.0.0.1', 'api.mall.local', 'superadmin.mall.local'], true)) {
            return response()->json(['error' => 'Tenant domain missing'], 400);
        }

        $cacheKey = "tenant_domain:{$host}";
        $cachedData = Redis::get($cacheKey);
        $tenant = null;

        if ($cachedData) {
            $decoded = json_decode($cachedData, true);
            if (is_array($decoded)) {
                $tenant = (object) $decoded;
            }
        }

        // 2. Fallback a Base de Datos Central si no está en Redis
        if (!$tenant || !isset($tenant->uuid)) {
            $record = DB::table('tenancy.tenants as t')
                ->join('tenancy.domains as d', 'd.tenant_id', '=', 't.id')
                ->select('t.id', 't.uuid', 't.status')
                ->where('d.domain', $host)
                ->first();

            if (!$record) {
                return response()->json(['error' => 'Tenant not found'], 404);
            }

            $tenant = $record;

            // Guardar en Redis en formato JSON puro por 3600 segundos
            Redis::setex($cacheKey, 3600, json_encode([
                'id' => $tenant->id,
                'uuid' => $tenant->uuid,
                'status' => $tenant->status,
            ]));
        }

        // 3. Validar estado activo
        if ($tenant->status !== 'active') {
            return response()->json(['error' => 'Tenant access suspended'], 403);
        }

        // 4. Conmutar el search_path en PostgreSQL
        $schemaName = "tenant_{$tenant->uuid}";
        DB::statement("SET search_path TO \"{$schemaName}\", public");

        // 5. Inyectar instancia en el contenedor de Laravel con ambas nomenclaturas
        app()->instance('current_tenant', $tenant);
        app()->instance('currentTenant', $tenant);

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        // Restablecer search_path a public para evitar fuga cruzada en PHP-FPM
        try {
            DB::statement('SET search_path TO public');
        } catch (\Throwable $e) {
            // Ignorar excepciones al cerrar conexión
        }
    }
}
