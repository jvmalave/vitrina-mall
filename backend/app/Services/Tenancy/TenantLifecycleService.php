<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Events\Tenancy\PaymentReminderEvent;
use App\Events\Tenancy\TenantSuspendedEvent;
use App\Services\Audit\ForensicAuditService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use InvalidArgumentException;

/**
 * Orquestador del ciclo de vida comercial de los inquilinos y sus suscripciones SaaS (US-E02-02).
 * Garantiza bloqueo perimetral inmediato en Redis (RN-E02-02.1) y preservación íntegra
 * del esquema transaccional tenant_{uuid} (RN-E02-02.2).
 */
final class TenantLifecycleService
{
    private const CACHE_TTL_SECONDS = 3600;

    public function __construct(
        private readonly ForensicAuditService $auditService,
    ) {}

    /**
     * Escenario A (CU-E02-02): Evalúa todas las suscripciones en estado 'past_due' de tiendas activas.
     * - Si NOW() <= grace_period_ends_at: mantiene la tienda activa y emite PaymentReminderEvent.
     * - Si NOW() > grace_period_ends_at: suspende atómicamente tenant y suscripción, sincroniza Redis y audita.
     *
     * @return array{suspended_count: int, reminded_count: int}
     */
    public function processOverdueSubscriptions(): array
    {
        $nowUtc = CarbonImmutable::now('UTC');
        $suspendedCount = 0;
        $remindedCount = 0;

        $overdueRecords = DB::table('tenancy.tenants as t')
            ->join('tenancy.subscriptions as s', 's.tenant_id', '=', 't.id')
            ->leftJoin('tenancy.domains as d', function ($join): void {
                $join->on('d.tenant_id', '=', 't.id')->where('d.is_primary', '=', true);
            })
            ->where('t.status', 'active')
            ->where('s.status', 'past_due')
            ->select([
                't.id as tenant_id',
                't.uuid as tenant_uuid',
                't.community_id',
                't.status as tenant_status',
                's.id as subscription_id',
                's.status as subscription_status',
                's.grace_period_ends_at',
                'd.domain',
            ])
            ->get();

        foreach ($overdueRecords as $record) {
            $graceEndsAt = $record->grace_period_ends_at !== null
                ? CarbonImmutable::parse((string) $record->grace_period_ends_at, 'UTC')
                : $nowUtc->subSecond();

            $domain = (string) ($record->domain ?? '');

            // Flujo Alternativo 2a: Período de gracia aún vigente (NOW() <= grace_period_ends_at)
            if ($nowUtc->lessThanOrEqualTo($graceEndsAt)) {
                event(new PaymentReminderEvent(
                    tenantUuid: (string) $record->tenant_uuid,
                    domain: $domain,
                    gracePeriodEndsAtUtc: $graceEndsAt->toIso8601String(),
                ));
                $remindedCount++;
                continue;
            }

            // Flujo Principal Escenario A: Período de gracia expirado -> Suspensión atómica
            $this->suspendTenant((int) $record->tenant_id, 'grace_period_expired');
            $suspendedCount++;
        }

        return [
            'suspended_count' => $suspendedCount,
            'reminded_count'  => $remindedCount,
        ];
    }

    /**
     * Suspende atómicamente un inquilino y su suscripción, sincroniza Redis y emite traza WORM.
     * Preserva intacto el esquema físico tenant_{uuid} (RN-E02-02.2).
     *
     * @return array<string, mixed>
     */
    public function suspendTenant(int $tenantId, string $reason = 'manual_suspension'): array
    {
        $nowUtc = CarbonImmutable::now('UTC');

        $tenant = DB::table('tenancy.tenants')->where('id', $tenantId)->first();
        if (! $tenant) {
            throw new InvalidArgumentException("Tenant ID [{$tenantId}] no encontrado.");
        }

        $subscription = DB::table('tenancy.subscriptions')->where('tenant_id', $tenantId)->first();
        $domains = DB::table('tenancy.domains')->where('tenant_id', $tenantId)->pluck('domain')->all();

        DB::transaction(function () use ($tenant, $subscription, $reason, $nowUtc): void {
            DB::table('tenancy.tenants')
                ->where('id', $tenant->id)
                ->update([
                    'status'     => 'suspended',
                    'updated_at' => $nowUtc,
                ]);

            DB::table('tenancy.subscriptions')
                ->where('tenant_id', $tenant->id)
                ->update([
                    'status'     => 'suspended',
                    'updated_at' => $nowUtc,
                ]);

            $this->auditService->recordEvent(
                action: 'TENANT_SUSPENDED',
                entityType: 'Tenancy\\Tenant',
                entityId: (string) $tenant->uuid,
                beforeState: [
                    'tenant_status'       => (string) $tenant->status,
                    'subscription_status' => (string) ($subscription->status ?? 'unknown'),
                ],
                afterState: [
                    'tenant_status'       => 'suspended',
                    'subscription_status' => 'suspended',
                    'reason'              => $reason,
                ],
                tenantId: (string) $tenant->uuid,
            );
        });

        // Sincronización perimétrica inmediata en Redis: DEL + SETEX (RN-E02-02.1)
        foreach ($domains as $domain) {
            $domainStr = strtolower(trim((string) $domain));
            $cacheKey = "tenant_domain:{$domainStr}";
            Redis::del($cacheKey);
            Redis::setex($cacheKey, self::CACHE_TTL_SECONDS, (string) json_encode([
                'id'     => (int) $tenant->id,
                'uuid'   => (string) $tenant->uuid,
                'status' => 'suspended',
            ], JSON_UNESCAPED_UNICODE));
        }

        $primaryDomain = (string) ($domains[0] ?? '');
        event(new TenantSuspendedEvent(
            tenantUuid: (string) $tenant->uuid,
            domain: $primaryDomain,
            suspendedAtUtc: $nowUtc->toIso8601String(),
            reason: $reason,
        ));

        return [
            'tenant_id'   => (int) $tenant->id,
            'tenant_uuid' => (string) $tenant->uuid,
            'status'      => 'suspended',
            'domains'     => $domains,
        ];
    }

    /**
     * Escenario B (CU-E02-02): Reactiva inmediatamente un inquilino tras conciliación de pago
     * o cambio de plan, restaurando su estado en PostgreSQL y Redis.
     *
     * @return array<string, mixed>
     */
    public function reactivateTenant(
        int $tenantId,
        ?int $planLevel = null,
        ?string $newPeriodEndUtc = null,
    ): array {
        $nowUtc = CarbonImmutable::now('UTC');

        $tenant = DB::table('tenancy.tenants')->where('id', $tenantId)->first();
        if (! $tenant) {
            throw new InvalidArgumentException("Tenant ID [{$tenantId}] no encontrado.");
        }

        $subscription = DB::table('tenancy.subscriptions')->where('tenant_id', $tenantId)->first();
        $domains = DB::table('tenancy.domains')->where('tenant_id', $tenantId)->pluck('domain')->all();

        $effectivePlanLevel = $planLevel ?? (int) ($subscription->plan_level ?? 1);
        $plan = DB::table('tenancy.plans')->where('level', $effectivePlanLevel)->first();
        $monthlyPrice = (string) ($plan->monthly_price ?? ($subscription->plan_price ?? '29.0000'));

        $periodEnd = $newPeriodEndUtc !== null
            ? CarbonImmutable::parse($newPeriodEndUtc, 'UTC')
            : $nowUtc->addMonth();

        $graceEnd = $periodEnd->addDays(5);

        DB::transaction(function () use (
            $tenant,
            $subscription,
            $effectivePlanLevel,
            $monthlyPrice,
            $periodEnd,
            $graceEnd,
            $nowUtc
        ): void {
            DB::table('tenancy.tenants')
                ->where('id', $tenant->id)
                ->update([
                    'status'       => 'active',
                    'cancelled_at' => null,
                    'updated_at'   => $nowUtc,
                ]);

            DB::table('tenancy.subscriptions')
                ->where('tenant_id', $tenant->id)
                ->update([
                    'plan_level'             => $effectivePlanLevel,
                    'plan_price'             => $monthlyPrice,
                    'status'                 => 'active',
                    'current_period_ends_at' => $periodEnd,
                    'grace_period_ends_at'   => $graceEnd,
                    'updated_at'             => $nowUtc,
                ]);

            $this->auditService->recordEvent(
                action: 'TENANT_REACTIVATED',
                entityType: 'Tenancy\\Tenant',
                entityId: (string) $tenant->uuid,
                beforeState: [
                    'tenant_status'       => (string) $tenant->status,
                    'subscription_status' => (string) ($subscription->status ?? 'suspended'),
                ],
                afterState: [
                    'tenant_status'          => 'active',
                    'subscription_status'    => 'active',
                    'plan_level'             => $effectivePlanLevel,
                    'plan_price'             => $monthlyPrice,
                    'current_period_ends_at' => $periodEnd->toIso8601String(),
                ],
                tenantId: (string) $tenant->uuid,
            );
        });

        // Restaurar de inmediato la caché en Redis con status='active'
        foreach ($domains as $domain) {
            $domainStr = strtolower(trim((string) $domain));
            $cacheKey = "tenant_domain:{$domainStr}";
            Redis::del($cacheKey);
            Redis::setex($cacheKey, self::CACHE_TTL_SECONDS, (string) json_encode([
                'id'     => (int) $tenant->id,
                'uuid'   => (string) $tenant->uuid,
                'status' => 'active',
            ], JSON_UNESCAPED_UNICODE));
        }

        return [
            'tenant_id'              => (int) $tenant->id,
            'tenant_uuid'            => (string) $tenant->uuid,
            'status'                 => 'active',
            'plan_level'             => $effectivePlanLevel,
            'plan_price'             => $monthlyPrice,
            'current_period_ends_at' => $periodEnd->toIso8601String(),
        ];
    }

    public function updateSubscriptionPlan(
        int $tenantId,
        int $planLevel,
        int $months,
        string $paymentReference,
        string $paymentMethod,
        ?string $notes = null,
    ): array {
        $nowUtc = CarbonImmutable::now('UTC');

        $tenant = DB::table('tenancy.tenants')->where('id', $tenantId)->first();
        if (! $tenant) {
            throw new InvalidArgumentException("Tenant ID [{$tenantId}] no encontrado.");
        }

        $plan = DB::table('tenancy.plans')
            ->where('level', $planLevel)
            ->where('is_active', true)
            ->first();

        if (! $plan) {
            throw new InvalidArgumentException("Plan de suscripción nivel [{$planLevel}] no encontrado o inactivo.");
        }

        $subscription = DB::table('tenancy.subscriptions')->where('tenant_id', $tenantId)->first();
        $domains = DB::table('tenancy.domains')->where('tenant_id', $tenantId)->pluck('domain')->all();

        // Regla comercial Plan Demo (Nivel 0): vigencia estricta de 1 mes y uso único por comercio
        if ($planLevel === 0) {
            $alreadyUsedDemo = DB::table('audit.trail_logs')
                ->where('tenant_id', (string) $tenant->uuid)
                ->where('action', 'TENANT_SUBSCRIPTION_UPDATED')
                ->whereRaw("after_state->>'plan_level' = '0'")
                ->exists();

            if ($alreadyUsedDemo || ($subscription && (int) $subscription->plan_level === 0)) {
                throw new InvalidArgumentException('Este comercio ya utilizó el Plan Demo promocional de 30 días. Selecciona un plan comercial (Emprendedor, Crecimiento o Consolidado).');
            }

            $months = 1;
            $baseDate = $nowUtc;
        } else {
            $baseDate = (! empty($subscription?->current_period_ends_at) && CarbonImmutable::parse((string) $subscription->current_period_ends_at, 'UTC')->gt($nowUtc))
                ? CarbonImmutable::parse((string) $subscription->current_period_ends_at, 'UTC')
                : $nowUtc;
        }

        $newPeriodEnd = $baseDate->addMonths(max(1, $months));
        $newGraceEnd = $newPeriodEnd->addDays(5);
        $monthlyPrice = (string) $plan->monthly_price;
        $totalAmount = number_format(((float) $monthlyPrice) * max(1, $months), 2, '.', '');

        DB::transaction(function () use (
            $tenant,
            $subscription,
            $plan,
            $planLevel,
            $monthlyPrice,
            $months,
            $totalAmount,
            $paymentReference,
            $paymentMethod,
            $notes,
            $newPeriodEnd,
            $newGraceEnd,
            $nowUtc
        ): void {
            DB::table('tenancy.tenants')
                ->where('id', $tenant->id)
                ->update([
                    'status'       => 'active',
                    'cancelled_at' => null,
                    'updated_at'   => $nowUtc,
                ]);

            if ($subscription) {
                DB::table('tenancy.subscriptions')
                    ->where('tenant_id', $tenant->id)
                    ->update([
                        'plan_level'             => $planLevel,
                        'plan_price'             => $monthlyPrice,
                        'status'                 => 'active',
                        'current_period_ends_at' => $newPeriodEnd,
                        'grace_period_ends_at'   => $newGraceEnd,
                        'updated_at'             => $nowUtc,
                    ]);
            } else {
                DB::table('tenancy.subscriptions')->insert([
                    'tenant_id'              => $tenant->id,
                    'plan_level'             => $planLevel,
                    'plan_price'             => $monthlyPrice,
                    'status'                 => 'active',
                    'current_period_ends_at' => $newPeriodEnd,
                    'grace_period_ends_at'   => $newGraceEnd,
                    'created_at'             => $nowUtc,
                    'updated_at'             => $nowUtc,
                ]);
            }

            $this->auditService->recordEvent(
                action: 'TENANT_SUBSCRIPTION_UPDATED',
                entityType: 'Tenancy\\Subscription',
                entityId: (string) $tenant->uuid,
                beforeState: [
                    'plan_level'             => (int) ($subscription->plan_level ?? 1),
                    'plan_price'             => (string) ($subscription->plan_price ?? '29.0000'),
                    'status'                 => (string) ($subscription->status ?? 'unknown'),
                    'current_period_ends_at' => $subscription?->current_period_ends_at,
                ],
                afterState: [
                    'plan_level'             => $planLevel,
                    'plan_name'              => (string) $plan->name,
                    'plan_price'             => $monthlyPrice,
                    'months_paid'            => $months,
                    'total_paid_usd'         => $totalAmount,
                    'payment_method'         => $paymentMethod,
                    'payment_reference'      => $paymentReference,
                    'notes'                  => $notes,
                    'status'                 => 'active',
                    'current_period_ends_at' => $newPeriodEnd->toIso8601String(),
                ],
                tenantId: (string) $tenant->uuid,
            );
        });

        foreach ($domains as $domain) {
            $domainStr = strtolower(trim((string) $domain));
            $cacheKey = "tenant_domain:{$domainStr}";
            Redis::del($cacheKey);
            Redis::setex($cacheKey, self::CACHE_TTL_SECONDS, (string) json_encode([
                'id'     => (int) $tenant->id,
                'uuid'   => (string) $tenant->uuid,
                'status' => 'active',
            ], JSON_UNESCAPED_UNICODE));
        }

        return [
            'tenant_id'              => (int) $tenant->id,
            'tenant_uuid'            => (string) $tenant->uuid,
            'status'                 => 'active',
            'plan_level'             => $planLevel,
            'plan_name'              => (string) $plan->name,
            'plan_price'             => $monthlyPrice,
            'subscription_status'    => 'active',
            'current_period_ends_at' => $newPeriodEnd->toIso8601String(),
            'payment_reference'      => $paymentReference,
            'total_paid_usd'         => $totalAmount,
        ];
    }
}
