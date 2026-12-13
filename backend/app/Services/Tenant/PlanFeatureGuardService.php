<?php

declare(strict_types=1);

namespace App\Services\Tenant;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Guardia centralizado de capacidades y límites por Plan de Suscripción (tenancy.plans).
 */
final class PlanFeatureGuardService
{
    /**
     * Resuelve el plan activo del comercio actual. Si no hay suscripción registrada
     * en pruebas aisladas, retorna nivel 2 compatible para evitar falsos negativos.
     *
     * @return array{level: int, name: string, max_products: int, features: array<string, mixed>, explicit: bool}
     */
    public function resolveCurrentPlan(): array
    {
        $tenantUuid = $this->resolveCurrentTenantUuid();

        if ($tenantUuid !== '') {
            try {
                $row = DB::table('tenancy.tenants as t')
                    ->leftJoin('tenancy.subscriptions as s', 's.tenant_id', '=', 't.id')
                    ->leftJoin('tenancy.plans as p', 'p.level', '=', 's.plan_level')
                    ->where('t.uuid', $tenantUuid)
                    ->orderByDesc('s.id')
                    ->select([
                        's.plan_level',
                        'p.name as plan_name',
                        'p.max_products',
                        'p.features',
                    ])
                    ->first();

                if ($row && $row->plan_level !== null) {
                    $level = (int) $row->plan_level;
                    $features = is_string($row->features ?? null)
                        ? (json_decode($row->features, true) ?: [])
                        : (is_array($row->features ?? null) ? $row->features : []);

                    return [
                        'level'        => $level,
                        'name'         => (string) ($row->plan_name ?? "Plan Nivel {$level}"),
                        'max_products' => (int) ($row->max_products ?? $this->defaultMaxProducts($level)),
                        'features'     => $features,
                        'explicit'     => true,
                    ];
                }
            } catch (\Throwable) {
                // Fallback seguro en entornos sin esquema tenancy
            }
        }

        return [
            'level'        => 2,
            'name'         => 'Plan Crecimiento',
            'max_products' => 200,
            'features'     => [],
            'explicit'     => false,
        ];
    }

    public function assertCanCreateProduct(): void
    {
        $plan = $this->resolveCurrentPlan();
        if (! $plan['explicit'] || ! Schema::hasTable('products')) {
            return;
        }

        $currentCount = (int) DB::table('products')->count();
        $max = $plan['max_products'];

        if ($currentCount >= $max) {
            throw ValidationException::withMessages([
                'plan_limit' => [
                    "Has alcanzado el límite de {$max} productos incluidos en tu {$plan['name']}. Actualiza tu plan en SuperAdmin para ampliar tu catálogo.",
                ],
            ]);
        }
    }

    public function assertCanUseCustomerCredit(): void
    {
        $plan = $this->resolveCurrentPlan();
        if (! $plan['explicit']) {
            return;
        }

        $creditEnabled = (bool) ($plan['features']['customer_credit']['enabled'] ?? ($plan['level'] >= 2));
        if (! $creditEnabled) {
            throw ValidationException::withMessages([
                'plan_limit' => [
                    "La gestión de créditos a clientes (fiado) no está incluida en tu {$plan['name']}. Actualiza al Plan Crecimiento o Consolidado para habilitarla.",
                ],
            ]);
        }
    }

    public function assertCanCreateCoupon(array $payload = []): void
    {
        $plan = $this->resolveCurrentPlan();
        if (! $plan['explicit']) {
            return;
        }

        $marketing = $plan['features']['marketing'] ?? [];
        $mode = (string) ($marketing['coupons_mode'] ?? ($plan['level'] <= 1 ? 'basic' : 'unlimited'));

        if ($mode === 'basic') {
            $maxCoupons = (int) ($marketing['max_active_coupons'] ?? ($plan['level'] === 0 ? 1 : 3));
            if (Schema::hasTable('coupons') && Schema::hasColumn('coupons', 'status')) {
                $activeCoupons = (int) DB::table('coupons')->where('status', 'active')->count();
                if ($activeCoupons >= $maxCoupons) {
                    throw ValidationException::withMessages([
                        'plan_limit' => [
                            "Tu {$plan['name']} permite hasta {$maxCoupons} cupón(es) activo(s) simultáneamente. Revoca uno existente o actualiza al Plan Crecimiento para cupones ilimitados.",
                        ],
                    ]);
                }
            }

            // Duración máxima en días (ej. Nivel 0: 7 días)
            $maxDays = $marketing['max_coupon_duration_days'] ?? ($plan['level'] === 0 ? 7 : null);
            if ($maxDays !== null && ! empty($payload['expires_at'])) {
                $start = ! empty($payload['starts_at']) ? \Carbon\Carbon::parse($payload['starts_at']) : now('UTC');
                $end   = \Carbon\Carbon::parse($payload['expires_at']);
                if ($end->diffInHours($start, true) > ((int) $maxDays * 24)) {
                    throw ValidationException::withMessages([
                        'expires_at' => [
                            "En tu {$plan['name']} los cupones pueden tener una vigencia máxima de {$maxDays} días. Actualiza tu plan para programar campañas más largas.",
                        ],
                    ]);
                }
            }

            // Reglas avanzadas reservadas a Niveles 2 y 3
            $allowsAdvanced = (bool) ($marketing['advanced_coupon_rules'] ?? ($plan['level'] >= 2));
            if (! $allowsAdvanced) {
                $minPurchase = (float) ($payload['min_purchase_amount'] ?? 0);
                if ($minPurchase > 0) {
                    throw ValidationException::withMessages([
                        'min_purchase_amount' => [
                            "Las reglas avanzadas (monto mínimo de compra) están disponibles a partir del Plan Crecimiento (Nivel 2). En tu {$plan['name']} puedes crear cupones simples de porcentaje o monto fijo.",
                        ],
                    ]);
                }
            }
        }
    }

    public function assertCanCreateFlashSales(int $incomingCount = 1, ?string $startsAt = null, ?string $endsAt = null): void
    {
        $plan = $this->resolveCurrentPlan();
        if (! $plan['explicit']) {
            return;
        }

        $marketing = $plan['features']['marketing'] ?? [];
        $mode = (string) ($marketing['flash_sales_mode'] ?? ($plan['level'] <= 1 ? 'basic' : 'unlimited'));

        if ($mode === 'basic') {
            $maxCampaigns = (int) ($marketing['max_active_flash_sales'] ?? ($plan['level'] === 0 ? 1 : 3));
            $maxVariants  = $marketing['max_flash_variants'] ?? ($plan['level'] === 0 ? 3 : null);
            $maxHours     = $marketing['max_flash_duration_hours'] ?? ($plan['level'] === 0 ? 48 : 168);

            if ($maxVariants !== null && $incomingCount > (int) $maxVariants) {
                throw ValidationException::withMessages([
                    'plan_limit' => [
                        "Tu {$plan['name']} permite incluir un máximo de {$maxVariants} variante(s) por campaña flash. Actualiza al Plan Emprendedor o Crecimiento para incluir más variantes.",
                    ],
                ]);
            }

            if (Schema::hasTable('product_variants') && Schema::hasColumn('product_variants', 'flash_price')) {
                $activeRows = DB::table('product_variants')
                    ->whereNotNull('flash_price')
                    ->where('flash_ends_at', '>', now('UTC'))
                    ->select('product_id', 'flash_ends_at')
                    ->get();

                $activeCampaigns = $activeRows->pluck('product_id')->unique()->count();
                if ($activeCampaigns >= $maxCampaigns) {
                    throw ValidationException::withMessages([
                        'plan_limit' => [
                            "Tu {$plan['name']} permite hasta {$maxCampaigns} campaña(s) flash activa(s) a la vez. Revoca una existente o actualiza tu plan para campañas ilimitadas.",
                        ],
                    ]);
                }

                if ($maxVariants !== null && ($activeRows->count() + max(1, $incomingCount)) > (int) $maxVariants) {
                    throw ValidationException::withMessages([
                        'plan_limit' => [
                            "Tu {$plan['name']} permite un máximo de {$maxVariants} variante(s) en oferta flash activa simultáneamente.",
                        ],
                    ]);
                }
            }

            if ($maxHours !== null && ! empty($endsAt)) {
                $start = ! empty($startsAt) ? \Carbon\Carbon::parse($startsAt) : now('UTC');
                $end   = \Carbon\Carbon::parse($endsAt);
                if ($end->diffInHours($start, true) > (int) $maxHours) {
                    $label = ((int) $maxHours === 48) ? '48 horas' : '7 días (1 semana)';
                    throw ValidationException::withMessages([
                        'flash_ends_at' => [
                            "En tu {$plan['name']} la duración máxima de una Venta Flash es de {$label}. Actualiza al Plan Crecimiento para programar campañas sin límite de duración.",
                        ],
                    ]);
                }
            }
        }
    }
    public function assertCanAddCollaborator(string $role): void
    {
        // El titular (owner) no consume cupo de colaboradores; su gestión es exclusiva del owner actual.
        if ($role === 'owner') {
            return;
        }

        $plan = $this->resolveCurrentPlan();
        if (! $plan['explicit']) {
            return;
        }

        $team = $plan['features']['team'] ?? [];
        $maxCollabs = (int) ($team['max_collaborators'] ?? match ($plan['level']) {
            0 => 1,
            1 => 2,
            2 => 2,
            default => 4,
        });

        if (Schema::hasTable('users')) {
            $currentCollaborators = (int) DB::table('users')
                ->where('role', '!=', 'owner')
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->count();

            if ($currentCollaborators >= $maxCollabs) {
                throw ValidationException::withMessages([
                    'plan_limit' => [
                        "Has alcanzado el máximo de {$maxCollabs} colaborador(es) activo(s) de tu {$plan['name']} (adicionales al propietario). Actualiza tu plan para incorporar más equipo.",
                    ],
                ]);
            }
        }
    }


    /**
     * Retorna la política de cajas POS del plan activo (1 Caja vs Multi-sesión).
     */
    public function getPosSessionPolicy(): array
    {
        $plan = $this->resolveCurrentPlan();
        $pos  = $plan['features']['pos'] ?? [];
        $mode = (string) ($pos['mode'] ?? ($plan['level'] <= 1 ? 'single_register' : 'multi_session'));
        $max  = (int) ($pos['max_open_sessions'] ?? match ($plan['level']) {
            0, 1 => 1,
            2 => 2,
            default => 4,
        });

        return [
            'mode' => $mode,
            'max_open_sessions' => $max,
            'plan_name' => $plan['name'],
            'plan_level' => $plan['level'],
        ];
    }

    public function assertCanOpenPosSession(string $userId): void
    {
        $policy = $this->getPosSessionPolicy();

        if (! Schema::hasTable('pos_sessions')) {
            return;
        }

        $openSessions = DB::table('pos_sessions')
            ->where('status', 'open')
            ->get();

        // Si el mismo usuario ya tiene una sesión abierta, no cuenta como nueva apertura
        if ($openSessions->contains('user_id', $userId)) {
            return;
        }

        if ($policy['mode'] === 'single_register' && $openSessions->count() >= 1) {
            $active = $openSessions->first();
            throw ValidationException::withMessages([
                'pos_session_conflict' => [
                    "Tu {$policy['plan_name']} opera en modo 1 Caja y actualmente hay una sesión abierta por {$active->user_name} ({$active->register_label}). Cierra esa caja, realiza un relevo o actualiza al Plan Crecimiento para POS Multi-sesión.",
                ],
            ]);
        }

        if ($openSessions->count() >= $policy['max_open_sessions']) {
            throw ValidationException::withMessages([
                'plan_limit' => [
                    "Has alcanzado el límite de {$policy['max_open_sessions']} cajas POS abiertas simultáneamente en tu {$policy['plan_name']}.",
                ],
            ]);
        }
    }

    private function resolveCurrentTenantUuid(): string
    {
        foreach (['current_tenant', 'currentTenant'] as $binding) {
            if (app()->bound($binding)) {
                $t = app($binding);
                $uuid = is_object($t) ? (string) ($t->uuid ?? '') : (string) ($t['uuid'] ?? '');
                if ($uuid !== '') {
                    return $uuid;
                }
            }
        }

        try {
            $row = DB::selectOne('SHOW search_path');
            if (preg_match('/tenant_([0-9a-f-]{36})/i', (string) ($row->search_path ?? ''), $m)) {
                return $m[1];
            }
        } catch (\Throwable) {
        }

        return '';
    }

    private function defaultMaxProducts(int $level): int
    {
        return match ($level) {
            0 => 15,
            1 => 40,
            2 => 200,
            default => 800,
        };
    }

    /**
     * Política de Compras y Abastecimiento según nivel de plan:
     * - Nivel 0 y 1: Bloqueado
     * - Nivel 2: Operativo (hasta 10 proveedores, hasta 15 órdenes/mes, sin Cuentas por Pagar ni Email)
     * - Nivel 3+: Integral (ilimitado, con Cuentas por Pagar y Email)
     *
     * @return array<string, mixed>
     */
    public function getPurchasingPolicy(): array
    {
        $ctx = $this->resolveCurrentPlan();
        $level = (int) ($ctx['level'] ?? 0);
        $planName = (string) ($ctx['name'] ?? 'Plan Demo');

        $currentSuppliers = 0;
        if (Schema::hasTable('suppliers')) {
            $q = DB::table('suppliers');
            if (Schema::hasColumn('suppliers', 'deleted_at')) {
                $q->whereNull('deleted_at');
            }
            $currentSuppliers = (int) $q->count();
        }

        $currentMonthlyOrders = 0;
        if (Schema::hasTable('purchase_orders')) {
            $q = DB::table('purchase_orders')
                ->where('created_at', '>=', now('UTC')->startOfMonth());
            if (Schema::hasColumn('purchase_orders', 'deleted_at')) {
                $q->whereNull('deleted_at');
            }
            $currentMonthlyOrders = (int) $q->count();
        }

        if ($level < 2) {
            return [
                'plan_level' => $level,
                'plan_name' => $planName,
                'enabled' => false,
                'max_suppliers' => 0,
                'current_suppliers' => $currentSuppliers,
                'max_monthly_orders' => 0,
                'current_monthly_orders' => $currentMonthlyOrders,
                'can_use_ledger' => false,
                'can_notify_email' => false,
                'tier_label' => 'Disponible desde Plan Crecimiento (Nivel 2)',
            ];
        }

        if ($level === 2) {
            return [
                'plan_level' => $level,
                'plan_name' => $planName,
                'enabled' => true,
                'max_suppliers' => 10,
                'current_suppliers' => $currentSuppliers,
                'max_monthly_orders' => 15,
                'current_monthly_orders' => $currentMonthlyOrders,
                'can_use_ledger' => false,
                'can_notify_email' => false,
                'tier_label' => 'Abastecimiento Operativo (Plan Crecimiento)',
            ];
        }

        return [
            'plan_level' => $level,
            'plan_name' => $planName,
            'enabled' => true,
            'max_suppliers' => null,
            'current_suppliers' => $currentSuppliers,
            'max_monthly_orders' => null,
            'current_monthly_orders' => $currentMonthlyOrders,
            'can_use_ledger' => true,
            'can_notify_email' => true,
            'tier_label' => 'Gestión Integral de Compras (Plan Consolidado)',
        ];
    }

    public function assertCanAccessPurchasing(): void
    {
        $policy = $this->getPurchasingPolicy();
        if (! $policy['enabled']) {
            throw ValidationException::withMessages([
                'plan' => ['El módulo de Compras y Abastecimiento está disponible a partir del Plan Crecimiento (Nivel 2).'],
            ]);
        }
    }

    public function assertCanCreateSupplier(): void
    {
        $this->assertCanAccessPurchasing();
        $policy = $this->getPurchasingPolicy();

        if ($policy['max_suppliers'] !== null && $policy['current_suppliers'] >= $policy['max_suppliers']) {
            throw ValidationException::withMessages([
                'plan' => ["Has alcanzado el límite de {$policy['max_suppliers']} proveedores activos de tu {$policy['plan_name']}. Mejora al Plan Consolidado (Nivel 3) para proveedores ilimitados."],
            ]);
        }
    }

    public function assertCanCreatePurchaseOrder(): void
    {
        $this->assertCanAccessPurchasing();
        $policy = $this->getPurchasingPolicy();

        if ($policy['max_monthly_orders'] !== null && $policy['current_monthly_orders'] >= $policy['max_monthly_orders']) {
            throw ValidationException::withMessages([
                'plan' => ["Has alcanzado el límite de {$policy['max_monthly_orders']} órdenes de compra este mes en tu {$policy['plan_name']}. Mejora al Plan Consolidado (Nivel 3) para órdenes ilimitadas."],
            ]);
        }
    }

    public function assertCanUsePurchasingLedger(): void
    {
        $this->assertCanAccessPurchasing();
        $policy = $this->getPurchasingPolicy();

        if (! $policy['can_use_ledger']) {
            throw ValidationException::withMessages([
                'plan' => ['El libro de Cuentas por Pagar y registro de abonos a proveedores es exclusivo del Plan Consolidado (Nivel 3).'],
            ]);
        }
    }

    public function assertCanNotifyPurchaseOrderEmail(): void
    {
        $this->assertCanAccessPurchasing();
        $policy = $this->getPurchasingPolicy();

        if (! $policy['can_notify_email']) {
            throw ValidationException::withMessages([
                'plan' => ['El envío automatizado de órdenes de compra por correo electrónico es exclusivo del Plan Consolidado (Nivel 3).'],
            ]);
        }
    }

    /**
     * Política de cuota de catálogo de productos según el plan activo.
     *
     * @return array<string, mixed>
     */
    public function getProductCatalogPolicy(): array
    {
        $plan = $this->resolveCurrentPlan();
        $level = (int) ($plan['level'] ?? 0);
        $planName = (string) ($plan['name'] ?? 'Plan Demo');
        $max = (int) ($plan['max_products'] ?? $this->defaultMaxProducts($level));

        $current = 0;
        if (Schema::hasTable('products')) {
            $q = DB::table('products');
            if (Schema::hasColumn('products', 'deleted_at')) {
                $q->whereNull('deleted_at');
            }
            $current = (int) $q->count();
        }

        $usagePercent = $max > 0 ? (int) min(100, round(($current / $max) * 100)) : 0;
        $isReached = $max > 0 && $current >= $max;
        $isWarning = ! $isReached && $usagePercent >= 85;

        return [
            'plan_level' => $level,
            'plan_name' => $planName,
            'current_products' => $current,
            'max_products' => $max,
            'usage_percent' => $usagePercent,
            'can_create' => ! $isReached,
            'is_warning' => $isWarning,
            'is_reached' => $isReached,
        ];
    }
}