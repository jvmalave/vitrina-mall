<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\DTOs\Tenancy\ProvisionedResultDTO;
use App\DTOs\Tenancy\TenantProvisionDTO;
use App\Events\Tenancy\TenantProvisionedEvent;
use App\Exceptions\Tenancy\ProvisioningException;
use App\Services\Audit\ForensicAuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Throwable;

/**
 * Servicio de dominio encargado del aprovisionamiento transaccional bi-nivel (Comunidad -> Tienda),
 * aislamiento físico de esquema PostgreSQL y compensación ante fallos (CU-E02-01 / RN-E02-01.1).
 */
final class TenantProvisioningService
{
    private const CACHE_TTL_SECONDS = 3600;

    public function __construct(
        private readonly TenantMigratorService $migratorService,
        private readonly ForensicAuditService $auditService,
    ) {}

    /**
     * Orquesta el alta atómica de una tienda dentro de una comunidad.
     */
    public function provisionTenant(TenantProvisionDTO $dto): ProvisionedResultDTO
    {
        $tenantUuid = (string) Str::uuid7();
        $schemaName = "tenant_{$tenantUuid}";
        $nowUtc = now('UTC');

        $community = DB::table('tenancy.communities')
            ->where('id', $dto->communityId)
            ->first();

        if (! $community) {
            throw new ProvisioningException('Comunidad destino no encontrada.');
        }

        $communitySlug = str_replace('-', '', (string) $community->slug);
        $fullDomain = str_contains($dto->subdomain, '.')
            ? $dto->subdomain
            : "{$dto->subdomain}.{$communitySlug}.mall.local";

        $plan = DB::table('tenancy.plans')
            ->where('level', $dto->planLevel)
            ->first();

        $monthlyPrice = (string) ($plan->monthly_price ?? '29.0000');
        $monthsPaid = max(1, $dto->months);
        $totalPaidUsd = number_format(((float) $monthlyPrice) * $monthsPaid, 2, '.', '');

        DB::beginTransaction();

        try {
            // 1. Insertar registro maestro en tenancy.tenants con estado inicial 'provisioning'
            $settings = [
                'contact' => [
                    'email'          => $dto->ownerEmail,
                    'whatsapp_phone' => $dto->whatsappPhone ?? '+584122722086',
                ],
                'theme' => [
                    'primary_color' => '#0F172A',
                ],
            ];

            $tenantId = (int) DB::table('tenancy.tenants')->insertGetId([
                'uuid'         => $tenantUuid,
                'community_id' => $dto->communityId,
                'name'         => $dto->name,
                'slug'         => $dto->subdomain,
                'tax_id'       => $dto->taxId,
                'status'       => 'provisioning',
                'settings'     => json_encode($settings, JSON_UNESCAPED_UNICODE),
                'created_at'   => $nowUtc,
                'updated_at'   => $nowUtc,
            ]);

            // 2. Insertar subdominio en tenancy.domains
            DB::table('tenancy.domains')->insert([
                'tenant_id'  => $tenantId,
                'domain'     => $fullDomain,
                'is_primary' => true,
                'created_at' => $nowUtc,
                'updated_at' => $nowUtc,
            ]);

            // 3. Crear suscripción inicial en tenancy.subscriptions
            DB::table('tenancy.subscriptions')->insert([
                'tenant_id'              => $tenantId,
                'plan_level'             => $dto->planLevel,
                'plan_price'             => $monthlyPrice,
                'status'                 => 'active',
                'current_period_ends_at' => $nowUtc->copy()->addMonths($monthsPaid),
                'grace_period_ends_at'   => $nowUtc->copy()->addMonths($monthsPaid)->addDays(5),
                'created_at'             => $nowUtc,
                'updated_at'             => $nowUtc,
            ]);

            // 4. Crear esquema físico tenant_{uuid} y correr suite de migraciones transaccionales
            $this->migratorService->createSchema($schemaName);
            $this->migratorService->migrate($schemaName);

            // 5. Sembrar usuario propietario (owner) con Argon2id/Bcrypt dentro de tenant_{uuid}.users
            DB::statement(sprintf('SET search_path TO "%s", public;', $schemaName));

            DB::table('users')->insert([
                'name'       => $dto->ownerName !== '' ? $dto->ownerName : "Propietario {$dto->name}",
                'email'      => $dto->ownerEmail,
                'password'   => Hash::make($dto->ownerPassword),
                'role'                 => 'owner',
                'must_change_password' => true,
                'password_changed_at'  => null,
                'created_at' => $nowUtc,
                'updated_at' => $nowUtc,
            ]);

            // Sembrar categoría y atributo base inicial para operatividad inmediata en tenant-admin
            DB::table('categories')->insert([
                'name'        => 'Catálogo General',
                'slug'        => 'catalogo-general',
                'description' => 'Categoría principal de la tienda',
                'is_active'   => true,
                'created_at'  => $nowUtc,
                'updated_at'  => $nowUtc,
            ]);

            $defaultAttrId = (int) DB::table('attributes')->insertGetId([
                'name'       => 'Presentación',
                'created_at' => $nowUtc,
                'updated_at' => $nowUtc,
            ]);

            DB::table('attribute_values')->insert([
                ['attribute_id' => $defaultAttrId, 'value' => 'Estándar', 'created_at' => $nowUtc, 'updated_at' => $nowUtc],
                ['attribute_id' => $defaultAttrId, 'value' => 'Especial', 'created_at' => $nowUtc, 'updated_at' => $nowUtc],
            ]);

            DB::statement('SET search_path TO public;');

            // 6. Actualizar estado del inquilino a 'active' en tenancy.tenants
            DB::table('tenancy.tenants')
                ->where('id', $tenantId)
                ->update([
                    'status'     => 'active',
                    'updated_at' => now('UTC'),
                ]);

            // 7. Registrar evento forense inmutable en audit.trail_logs
            $this->auditService->recordEvent(
                action: 'TENANT_PROVISIONED',
                entityType: 'Tenancy\\Tenant',
                entityId: $tenantUuid,
                beforeState: ['status' => 'provisioning'],
                afterState: [
                    'tenant_id'    => $tenantId,
                    'tenant_uuid'  => $tenantUuid,
                    'community_id' => $dto->communityId,
                    'name'         => $dto->name,
                    'domain'       => $fullDomain,
                    'plan_level'        => $dto->planLevel,
                    'plan_price'        => $monthlyPrice,
                    'months_paid'       => $monthsPaid,
                    'total_paid_usd'    => $totalPaidUsd,
                    'payment_method'    => $dto->paymentMethod,
                    'payment_reference' => $dto->paymentReference,
                    'payment_notes'     => $dto->paymentNotes,
                    'status'            => 'active',
                ],
                tenantId: $tenantUuid,
            );

            DB::commit();
        } catch (Throwable $exception) {
            $this->compensate($tenantUuid, $schemaName, $dto, $exception);

            throw new ProvisioningException(
                'Provisioning failed: ' . $exception->getMessage(),
                500,
                $exception
            );
        }

        // 8. Calentar caché en Redis para resolución < 2ms en TenantResolverMiddleware
        $cachePayload = json_encode([
            'id'             => $tenantId,
            'uuid'           => $tenantUuid,
            'name'           => $dto->name,
            'slug'           => $dto->subdomain,
            'community_id'   => $dto->communityId,
            'community_slug' => (string) $community->slug,
            'domain'         => $fullDomain,
            'status'         => 'active',
        ], JSON_UNESCAPED_UNICODE);

        Redis::setex("tenant_domain:{$fullDomain}", self::CACHE_TTL_SECONDS, (string) $cachePayload);

        // 9. Disparar evento de dominio TenantProvisionedEvent
        event(new TenantProvisionedEvent(
            tenantUuid: $tenantUuid,
            ownerEmail: $dto->ownerEmail,
            domain: $fullDomain,
            timestampUtc: $nowUtc->toIso8601String(),
        ));

        return new ProvisionedResultDTO(
            tenantId: $tenantId,
            tenantUuid: $tenantUuid,
            communityId: $dto->communityId,
            communitySlug: (string) $community->slug,
            name: $dto->name,
            slug: $dto->subdomain,
            domain: $fullDomain,
            schemaName: $schemaName,
            status: 'active',
            ownerEmail: $dto->ownerEmail,
            planLevel: $dto->planLevel,
        );
    }

    /**
     * Ejecuta el protocolo de compensación atómica ante fallos de aprovisionamiento (RN-E02-01.1):
     * 1. ROLLBACK de la transacción activa.
     * 2. DROP SCHEMA IF EXISTS tenant_{uuid} CASCADE.
     * 3. Limpieza de cualquier fila huérfana en tenancy.tenants.
     * 4. Registro de log crítico en audit.trail_logs.
     */
    private function compensate(
        string $tenantUuid,
        string $schemaName,
        TenantProvisionDTO $dto,
        Throwable $exception,
    ): void {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        // Destrucción forzada del esquema a medio construir (RN-E02-01.1)
        $this->migratorService->dropSchema($schemaName);

        // Asegurar eliminación de cualquier fila huérfana en tenancy.tenants
        DB::table('tenancy.tenants')->where('uuid', $tenantUuid)->delete();

        // Emitir log crítico en la bitácora forense WORM audit.trail_logs
        $this->auditService->recordEvent(
            action: 'PROVISIONING_FAILED',
            entityType: 'Tenancy\\Tenant',
            entityId: $tenantUuid,
            beforeState: [
                'subdomain'    => $dto->subdomain,
                'community_id' => $dto->communityId,
            ],
            afterState: [
                'level'        => 'CRITICAL',
                'message'      => 'Provisioning failed',
                'error_detail' => $exception->getMessage(),
                'compensated'  => true,
            ],
            tenantId: $tenantUuid,
        );
    }
}
