<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\SaaS;

use App\DTOs\Tenancy\TenantProvisionDTO;
use App\Exceptions\Tenancy\ProvisioningException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenancy\TenantProvisionRequest;
use App\Services\Audit\ForensicAuditService;
use App\Services\Tenancy\TenantProvisioningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/**
 * Controlador delgado para gobernanza bi-nivel (Comunidades y Aprovisionamiento/Edición de Tiendas)
 * consumido desde superadmin-portal (US-E02-01).
 */
final class TenantProvisioningController extends Controller
{
    private const RESERVED_SUBDOMAINS = [
        'api', 'www', 'mall', 'academy', 'superadmin', 'app', 'mail', 'admin', 'ns1', 'ns2',
    ];

    public function __construct(
        private readonly TenantProvisioningService $provisioningService,
        private readonly ForensicAuditService $auditService,
    ) {}

    public function index(): JsonResponse
    {
        $tenants = DB::table('tenancy.tenants as t')
            ->join('tenancy.communities as c', 'c.id', '=', 't.community_id')
            ->leftJoin('tenancy.domains as d', function ($join): void {
                $join->on('d.tenant_id', '=', 't.id')->where('d.is_primary', '=', true);
            })
            ->leftJoin('tenancy.subscriptions as s', 's.tenant_id', '=', 't.id')
            ->leftJoin('tenancy.plans as p', 'p.level', '=', 's.plan_level')
            ->select([
                't.id',
                't.uuid',
                't.name',
                't.slug',
                't.tax_id',
                't.status',
                't.community_id',
                'c.name as community_name',
                'c.slug as community_slug',
                'c.domain as community_domain',
                'd.domain',
                'p.name as plan_name',
                's.plan_level',
                's.plan_price',
                's.status as subscription_status',
                's.current_period_ends_at',
                's.grace_period_ends_at',
                't.created_at',
            ])
            ->orderByDesc('t.created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data'   => $tenants,
        ]);
    }

    public function store(TenantProvisionRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $dto = new TenantProvisionDTO(
            communityId: (int) $validated['community_id'],
            name: (string) $validated['name'],
            subdomain: (string) $validated['subdomain'],
            ownerName: (string) ($validated['owner_name'] ?? "Owner {$validated['name']}"),
            ownerEmail: (string) $validated['email'],
            ownerPassword: (string) ($validated['password'] ?? 'VitrinaMall2026!'),
            taxId: isset($validated['tax_id']) ? (string) $validated['tax_id'] : null,
            planLevel: (int) ($validated['plan_level'] ?? 1),
            whatsappPhone: isset($validated['whatsapp_phone']) ? (string) $validated['whatsapp_phone'] : null,
            months: (int) ($validated['months'] ?? 1),
            paymentMethod: (string) ($validated['payment_method'] ?? 'Transferencia Bancaria / Pago Móvil'),
            paymentReference: isset($validated['payment_reference']) ? trim((string) $validated['payment_reference']) : null,
            paymentNotes: isset($validated['payment_notes']) ? trim((string) $validated['payment_notes']) : null,
        );

        try {
            $result = $this->provisioningService->provisionTenant($dto);

            return response()->json([
                'status'      => 'active',
                'tenant_uuid' => $result->tenantUuid,
                'subdomain'   => $result->domain,
                'data'        => $result->toArray(),
            ], 201);
        } catch (ProvisioningException $e) {
            return response()->json([
                'error'   => 'Provisioning failed',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $tenant = DB::table('tenancy.tenants')->where('id', $id)->first();
        if (! $tenant) {
            return response()->json(['message' => 'Tienda no encontrada.'], 404);
        }

        $validated = $request->validate([
            'name'                => ['required', 'string', 'min:3', 'max:150'],
            'tax_id'              => ['required', 'string', 'min:5', 'max:32'],
            'reassign_subdomain'  => ['nullable', 'boolean'],
            'subdomain'           => ['nullable', 'string', 'min:3', 'max:63', 'regex:/^[a-z0-9](?:[a-z0-9-]{1,61}[a-z0-9])?$/'],
        ]);

        $community = DB::table('tenancy.communities')->where('id', $tenant->community_id)->first();
        $primaryDomainRow = DB::table('tenancy.domains')
            ->where('tenant_id', $tenant->id)
            ->where('is_primary', true)
            ->first();

        $oldDomain = (string) ($primaryDomainRow->domain ?? '');
        $newName = trim((string) $validated['name']);
        $newTaxId = strtoupper(trim((string) $validated['tax_id']));
        $reassignSubdomain = (bool) ($validated['reassign_subdomain'] ?? false);
        $newSlug = (string) $tenant->slug;
        $newDomain = $oldDomain;

        if ($reassignSubdomain && ! empty($validated['subdomain'])) {
            $candidateSlug = strtolower(trim((string) $validated['subdomain']));

            if (in_array($candidateSlug, self::RESERVED_SUBDOMAINS, true)) {
                return response()->json([
                    'message' => "El subdominio '{$candidateSlug}' está reservado por la infraestructura del sistema.",
                ], 422);
            }

            $baseDomain = (string) ($community->domain ?? "{$community->slug}.mall.local");
            $candidateDomain = "{$candidateSlug}.{$baseDomain}";

            $domainInUse = DB::table('tenancy.domains')
                ->where('domain', $candidateDomain)
                ->where('tenant_id', '!=', $tenant->id)
                ->exists();

            if ($domainInUse) {
                return response()->json([
                    'message' => "El subdominio FQDN '{$candidateDomain}' ya está asignado a otra tienda.",
                ], 422);
            }

            $newSlug = $candidateSlug;
            $newDomain = $candidateDomain;
        }

        $nowUtc = now('UTC');

        DB::transaction(function () use (
            $tenant,
            $newName,
            $newTaxId,
            $newSlug,
            $oldDomain,
            $newDomain,
            $reassignSubdomain,
            $nowUtc
        ): void {
            DB::table('tenancy.tenants')
                ->where('id', $tenant->id)
                ->update([
                    'name'       => $newName,
                    'tax_id'     => $newTaxId,
                    'slug'       => $newSlug,
                    'updated_at' => $nowUtc,
                ]);

            if ($reassignSubdomain && $newDomain !== $oldDomain) {
                DB::table('tenancy.domains')
                    ->where('tenant_id', $tenant->id)
                    ->where('is_primary', true)
                    ->update([
                        'domain'     => $newDomain,
                        'updated_at' => $nowUtc,
                    ]);
            }

            $schema = "tenant_{$tenant->uuid}";
            $hasSettingsTable = DB::selectOne(
                "SELECT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = 'tenant_settings') AS ok",
                [$schema]
            );

            if ($hasSettingsTable && $hasSettingsTable->ok) {
                DB::statement("SET search_path TO \"{$schema}\", public");
                DB::table('tenant_settings')->update([
                    'store_name' => $newName,
                    'tax_id'     => $newTaxId,
                    'updated_at' => $nowUtc,
                ]);
                DB::statement('SET search_path TO public');
            }

            $this->auditService->recordEvent(
                action: ($reassignSubdomain && $newDomain !== $oldDomain)
                    ? 'TENANT_SUBDOMAIN_AND_PROFILE_UPDATED'
                    : 'TENANT_PROFILE_UPDATED',
                entityType: 'Tenancy\\Tenant',
                entityId: (string) $tenant->uuid,
                beforeState: [
                    'name'   => (string) $tenant->name,
                    'tax_id' => (string) ($tenant->tax_id ?? ''),
                    'slug'   => (string) $tenant->slug,
                    'domain' => $oldDomain,
                ],
                afterState: [
                    'name'   => $newName,
                    'tax_id' => $newTaxId,
                    'slug'   => $newSlug,
                    'domain' => $newDomain,
                ],
                tenantId: (string) $tenant->uuid,
            );
        });

        if ($reassignSubdomain && $newDomain !== $oldDomain) {
            if ($oldDomain !== '') {
                Redis::del('tenant_domain:' . strtolower($oldDomain));
            }
            Redis::setex(
                'tenant_domain:' . strtolower($newDomain),
                3600,
                (string) json_encode([
                    'id'     => (int) $tenant->id,
                    'uuid'   => (string) $tenant->uuid,
                    'status' => (string) $tenant->status,
                ], JSON_UNESCAPED_UNICODE)
            );
        }

        $updated = DB::table('tenancy.tenants as t')
            ->join('tenancy.communities as c', 'c.id', '=', 't.community_id')
            ->leftJoin('tenancy.domains as d', function ($join): void {
                $join->on('d.tenant_id', '=', 't.id')->where('d.is_primary', '=', true);
            })
            ->leftJoin('tenancy.subscriptions as s', 's.tenant_id', '=', 't.id')
            ->leftJoin('tenancy.plans as p', 'p.level', '=', 's.plan_level')
            ->where('t.id', $tenant->id)
            ->select([
                't.id', 't.uuid', 't.name', 't.slug', 't.tax_id', 't.status', 't.community_id',
                'c.name as community_name', 'c.slug as community_slug', 'd.domain',
                'p.name as plan_name', 's.plan_level', 's.plan_price',
                's.status as subscription_status', 's.current_period_ends_at', 't.created_at',
            ])
            ->first();

        return response()->json([
            'status'  => 'success',
            'message' => ($reassignSubdomain && $newDomain !== $oldDomain)
                ? "Tienda actualizada y subdominio reasignado atómicamente a {$newDomain}."
                : 'Datos generales y fiscales de la tienda actualizados exitosamente.',
            'data'    => $updated,
        ]);
    }

    public function communities(): JsonResponse
    {
        $communities = DB::table('tenancy.communities as c')
            ->leftJoin('tenancy.tenants as t', 't.community_id', '=', 'c.id')
            ->select([
                'c.id',
                'c.uuid',
                'c.name',
                'c.slug',
                'c.domain',
                'c.status',
                'c.metadata',
                'c.created_at',
                DB::raw('COUNT(t.id) as tenants_count'),
            ])
            ->groupBy('c.id', 'c.uuid', 'c.name', 'c.slug', 'c.domain', 'c.status', 'c.metadata', 'c.created_at')
            ->orderBy('c.name')
            ->get()
            ->map(function ($row) {
                $meta = is_string($row->metadata) ? json_decode($row->metadata, true) : (array) ($row->metadata ?? []);
                $row->state = $meta['state'] ?? 'Miranda';
                $row->city = $meta['city'] ?? 'Caracas';
                return $row;
            });

        return response()->json([
            'status' => 'success',
            'data'   => $communities,
        ]);
    }

    public function storeCommunity(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name'   => ['required', 'string', 'min:3', 'max:150'],
            'slug'   => ['nullable', 'string', 'max:100'],
            'domain' => ['nullable', 'string', 'max:255'],
            'state'  => ['nullable', 'string', 'max:100'],
            'city'   => ['nullable', 'string', 'max:100'],
        ]);

        $slug = Str::slug((string) ($validated['slug'] ?? $validated['name']));
        $compactSlug = str_replace('-', '', $slug);
        $domain = (string) ($validated['domain'] ?? "{$compactSlug}.mall.local");

        $exists = DB::table('tenancy.communities')
            ->where('slug', $slug)
            ->orWhere('domain', $domain)
            ->exists();

        if ($exists) {
            return response()->json([
                'message' => 'La comunidad o su dominio ya se encuentran registrados.',
                'errors'  => ['slug' => ['La comunidad ya existe en tenancy.communities.']],
            ], 422);
        }

        $uuid = (string) Str::uuid7();
        $id = DB::table('tenancy.communities')->insertGetId([
            'uuid'       => $uuid,
            'name'       => $validated['name'],
            'slug'       => $slug,
            'domain'     => $domain,
            'status'     => 'active',
            'metadata'   => json_encode([
                'region' => 'Gran Caracas',
                'state'  => $validated['state'] ?? 'Miranda',
                'city'   => $validated['city'] ?? 'Caracas',
            ]),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $created = DB::table('tenancy.communities')->where('id', $id)->first();
        $created->state = $validated['state'] ?? 'Miranda';
        $created->city = $validated['city'] ?? 'Caracas';
        $created->tenants_count = 0;

        return response()->json([
            'status' => 'success',
            'data'   => $created,
        ], 201);
    }

    public function updateCommunity(Request $request, int $id): JsonResponse
    {
        $community = DB::table('tenancy.communities')->where('id', $id)->first();
        if (! $community) {
            return response()->json(['message' => 'Comunidad territorial no encontrada.'], 404);
        }

        $validated = $request->validate([
            'name'   => ['required', 'string', 'min:3', 'max:150'],
            'status' => ['required', 'string', 'in:active,inactive'],
            'state'  => ['nullable', 'string', 'max:100'],
            'city'   => ['nullable', 'string', 'max:100'],
            'domain' => ['nullable', 'string', 'max:255'],
        ]);

        $tenantsCount = DB::table('tenancy.tenants')->where('community_id', $id)->count();
        $newDomain = (string) $community->domain;

        if (! empty($validated['domain']) && trim((string) $validated['domain']) !== $community->domain) {
            if ($tenantsCount > 0) {
                return response()->json([
                    'message' => 'No es posible modificar el dominio base de una comunidad que ya tiene tiendas aprovisionadas.',
                ], 422);
            }
            $candidateDomain = strtolower(trim((string) $validated['domain']));
            $dup = DB::table('tenancy.communities')
                ->where('domain', $candidateDomain)
                ->where('id', '!=', $id)
                ->exists();
            if ($dup) {
                return response()->json(['message' => 'El dominio base ya está asignado a otra comunidad.'], 422);
            }
            $newDomain = $candidateDomain;
        }

        $oldMeta = is_string($community->metadata) ? json_decode($community->metadata, true) : (array) ($community->metadata ?? []);
        $newMeta = array_merge($oldMeta, [
            'state' => trim((string) ($validated['state'] ?? ($oldMeta['state'] ?? 'Miranda'))),
            'city'  => trim((string) ($validated['city'] ?? ($oldMeta['city'] ?? 'Caracas'))),
        ]);

        $nowUtc = now('UTC');

        DB::transaction(function () use ($community, $validated, $newDomain, $newMeta, $nowUtc): void {
            DB::table('tenancy.communities')
                ->where('id', $community->id)
                ->update([
                    'name'       => trim((string) $validated['name']),
                    'domain'     => $newDomain,
                    'status'     => (string) $validated['status'],
                    'metadata'   => json_encode($newMeta, JSON_UNESCAPED_UNICODE),
                    'updated_at' => $nowUtc,
                ]);

            $this->auditService->recordEvent(
                action: 'COMMUNITY_UPDATED',
                entityType: 'Tenancy\\Community',
                entityId: (string) $community->uuid,
                beforeState: [
                    'name'   => (string) $community->name,
                    'domain' => (string) $community->domain,
                    'status' => (string) $community->status,
                ],
                afterState: [
                    'name'   => trim((string) $validated['name']),
                    'domain' => $newDomain,
                    'status' => (string) $validated['status'],
                    'state'  => $newMeta['state'],
                    'city'   => $newMeta['city'],
                ],
                tenantId: null,
            );
        });

        $updated = DB::table('tenancy.communities')->where('id', $id)->first();
        $updated->state = $newMeta['state'];
        $updated->city = $newMeta['city'];
        $updated->tenants_count = $tenantsCount;

        return response()->json([
            'status'  => 'success',
            'message' => 'Comunidad territorial actualizada exitosamente.',
            'data'    => $updated,
        ]);
    }
}
