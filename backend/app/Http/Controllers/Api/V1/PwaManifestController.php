<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Sirve el Web App Manifest dinámico multi-inquilino para la PWA del Backoffice (tenant-admin).
 * Garantiza nombre comercial real del inquilino, accesos directos operativos e íconos PNG válidos.
 */
class PwaManifestController extends Controller
{
    public function adminManifest(Request $request): JsonResponse
    {
        $tenantUuid = $this->resolveTenantUuid($request);

        $storeName = 'Vitrina Mall';
        $communityName = '';
        $slug = 'backoffice';

        if ($tenantUuid !== '') {
            $row = DB::table('tenancy.tenants as t')
                ->leftJoin('tenancy.communities as c', 'c.id', '=', 't.community_id')
                ->where('t.uuid', $tenantUuid)
                ->select([
                    't.name',
                    't.slug',
                    'c.name as community_name',
                ])
                ->first();

            if ($row && ! empty($row->name)) {
                $storeName = trim((string) $row->name);
                $slug = trim((string) ($row->slug ?? 'backoffice'));
                $communityName = trim((string) ($row->community_name ?? ''));
            }
        }

        $fullName = $storeName === 'Vitrina Mall'
            ? 'Vitrina Mall — Backoffice'
            : "{$storeName} — Admin";

        $shortName = $this->buildShortName($storeName);
        $description = $communityName !== ''
            ? "Backoffice comercial y POS móvil de {$storeName} ({$communityName}) en Vitrina Mall."
            : "Backoffice comercial y Punto de Venta móvil de {$storeName} en Vitrina Mall.";

        $manifest = [
            'id'               => "/?pwa_admin={$slug}",
            'name'             => $fullName,
            'short_name'       => $shortName,
            'description'      => $description,
            'lang'             => 'es-VE',
            'start_url'        => '/',
            'scope'            => '/',
            'display'          => 'standalone',
            'display_override' => ['standalone', 'minimal-ui'],
            'orientation'      => 'any',
            'theme_color'      => '#0F172A',
            'background_color' => '#F8FAFC',
            'categories'       => ['business', 'finance', 'productivity'],
            'icons'            => [
                [
                    'src'     => '/icons/icon-192x192.png',
                    'sizes'   => '192x192',
                    'type'    => 'image/png',
                    'purpose' => 'any',
                ],
                [
                    'src'     => '/icons/icon-512x512.png',
                    'sizes'   => '512x512',
                    'type'    => 'image/png',
                    'purpose' => 'any',
                ],
                [
                    'src'     => '/icons/icon-maskable-192x192.png',
                    'sizes'   => '192x192',
                    'type'    => 'image/png',
                    'purpose' => 'maskable',
                ],
                [
                    'src'     => '/icons/icon-maskable-512x512.png',
                    'sizes'   => '512x512',
                    'type'    => 'image/png',
                    'purpose' => 'maskable',
                ],
            ],
            'shortcuts'        => [
                [
                    'name'       => 'Venta Rápida (POS)',
                    'short_name' => 'POS',
                    'url'        => '/pos',
                    'icons'      => [['src' => '/icons/icon-192x192.png', 'sizes' => '192x192', 'type' => 'image/png']],
                ],
                [
                    'name'       => 'Pedidos y Pagos',
                    'short_name' => 'Pedidos',
                    'url'        => '/orders',
                    'icons'      => [['src' => '/icons/icon-192x192.png', 'sizes' => '192x192', 'type' => 'image/png']],
                ],
                [
                    'name'       => 'Productos',
                    'short_name' => 'Catálogo',
                    'url'        => '/products',
                    'icons'      => [['src' => '/icons/icon-192x192.png', 'sizes' => '192x192', 'type' => 'image/png']],
                ],
                [
                    'name'       => 'Dashboard',
                    'short_name' => 'Inicio',
                    'url'        => '/dashboard',
                    'icons'      => [['src' => '/icons/icon-192x192.png', 'sizes' => '192x192', 'type' => 'image/png']],
                ],
            ],
        ];

        return response()
            ->json($manifest, 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            ->header('Content-Type', 'application/manifest+json; charset=utf-8')
            ->header('Cache-Control', 'public, max-age=300');
    }

    private function resolveTenantUuid(Request $request): string
    {
        foreach (['currentTenant', 'current_tenant'] as $binding) {
            if (app()->bound($binding)) {
                $tenant = app($binding);
                $uuid = is_object($tenant)
                    ? (string) ($tenant->uuid ?? '')
                    : (string) ($tenant['uuid'] ?? '');
                if ($uuid !== '') {
                    return $uuid;
                }
            }
        }

        $attrTenant = $request->attributes->get('tenant');
        if (is_object($attrTenant) && ! empty($attrTenant->uuid)) {
            return (string) $attrTenant->uuid;
        }

        return '';
    }

    private function buildShortName(string $storeName): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $storeName) ?? $storeName);
        if (mb_strlen($clean) <= 12) {
            return $clean;
        }

        $words = explode(' ', $clean);
        if (mb_strlen($words[0]) >= 4 && mb_strlen($words[0]) <= 12) {
            return $words[0];
        }

        return rtrim(mb_substr($clean, 0, 12));
    }
}
