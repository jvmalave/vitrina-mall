<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Services\AI\Contracts\AiProviderInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class VitrinaAiStudioService
{
    private const DEFAULT_MONTHLY_QUOTA = 50;

    public function __construct(
        private readonly AiProviderInterface $provider
    ) {}

    public function getCreditsStatus(string $tenantUuid): array
    {
        $period = now('UTC')->format('Y-m');
        $quotaKey = "ai:quota:{$tenantUuid}";
        $usedKey = "ai:used:{$tenantUuid}:{$period}";

        $planInfo = $this->resolveTenantPlanQuota($tenantUuid);
        $rawCustomQuota = Redis::get($quotaKey);

        if ($rawCustomQuota !== null && $rawCustomQuota !== false) {
            $monthlyQuota = (int) $rawCustomQuota;
            $quotaSource = 'custom';
        } elseif ($planInfo !== null) {
            $monthlyQuota = (int) $planInfo['ai_monthly_credits'];
            $quotaSource = 'plan';
        } else {
            $monthlyQuota = self::DEFAULT_MONTHLY_QUOTA;
            $quotaSource = 'default';
        }

        $usedCredits = (int) (Redis::get($usedKey) ?? 0);
        $remaining = max(0, $monthlyQuota - $usedCredits);

        return [
            'tenant_uuid' => $tenantUuid,
            'period' => $period,
            'provider' => $this->provider->getProviderName(),
            'monthly_quota' => $monthlyQuota,
            'quota_source' => $quotaSource,
            'plan_name' => $planInfo['plan_name'] ?? 'Sin Plan Asignado',
            'plan_level' => $planInfo['plan_level'] ?? null,
            'plan_quota' => $planInfo['ai_monthly_credits'] ?? self::DEFAULT_MONTHLY_QUOTA,
            'used_credits' => $usedCredits,
            'remaining_credits' => $remaining,
            'cost_per_action' => 1,
        ];
    }

    /**
     * Consulta la cuota de Créditos IA definida en el Plan de Suscripción activo del comercio.
     *
     * @return array{plan_name: string, plan_level: int, ai_monthly_credits: int}|null
     */
    public function resolveTenantPlanQuota(string $tenantUuid): ?array
    {
        try {
            $row = DB::table('tenancy.tenants as t')
                ->join('tenancy.subscriptions as s', 's.tenant_id', '=', 't.id')
                ->join('tenancy.plans as p', 'p.level', '=', 's.plan_level')
                ->where('t.uuid', $tenantUuid)
                ->orderByDesc('s.id')
                ->select('p.name as plan_name', 'p.level as plan_level', 'p.ai_monthly_credits')
                ->first();

            if ($row) {
                return [
                    'plan_name' => (string) $row->plan_name,
                    'plan_level' => (int) $row->plan_level,
                    'ai_monthly_credits' => (int) $row->ai_monthly_credits,
                ];
            }
        } catch (\Throwable) {
            // En entornos de prueba aislados sin esquema tenancy activo, cae limpiamente a default
        }

        return null;
    }

    public function setTenantMonthlyQuota(string $tenantUuid, int $quota): array
    {
        $safeQuota = max(0, $quota);
        Redis::set("ai:quota:{$tenantUuid}", (string) $safeQuota);
        return $this->getCreditsStatus($tenantUuid);
    }

    public function resetTenantQuotaToPlan(string $tenantUuid): array
    {
        Redis::del("ai:quota:{$tenantUuid}");
        return $this->getCreditsStatus($tenantUuid);
    }

    public function generateProductCreativeCopy(string $tenantUuid, array $payload): array
    {
        $this->consumeCreditOrFail($tenantUuid, 1);

        $result = $this->provider->generateProductCopy($payload);

        return [
            'creative' => $result,
            'credits' => $this->getCreditsStatus($tenantUuid),
        ];
    }

    public function analyzeBusinessQuestion(string $tenantUuid, string $question): array
    {
        $this->consumeCreditOrFail($tenantUuid, 1);

        $snapshot = $this->buildAnonymizedStoreSnapshot();
        $cacheKey = 'ai:analysis_cache:' . $tenantUuid . ':' . md5(mb_strtolower(trim($question)) . json_encode($snapshot));

        $cached = Redis::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            $analysis = json_decode($cached, true);
        } else {
            $analysis = $this->provider->analyzeBusinessContext($question, $snapshot);
            Redis::setex($cacheKey, 900, json_encode($analysis, JSON_UNESCAPED_UNICODE));
        }

        return [
            'analysis' => $analysis,
            'snapshot_summary' => [
                'sales_last_30d_usd' => $snapshot['sales_last_30d_usd'],
                'orders_last_30d_count' => $snapshot['orders_last_30d_count'],
                'low_stock_count' => count($snapshot['low_stock_items']),
                'accounts_payable_usd' => $snapshot['accounts_payable_usd'],
            ],
            'credits' => $this->getCreditsStatus($tenantUuid),
        ];
    }

    private function consumeCreditOrFail(string $tenantUuid, int $cost = 1): void
    {
        $status = $this->getCreditsStatus($tenantUuid);
        if ($status['remaining_credits'] < $cost) {
            throw new RuntimeException('Has alcanzado tu límite mensual de Créditos IA. Solicita una ampliación de plan en SuperAdmin.');
        }

        $period = now('UTC')->format('Y-m');
        $usedKey = "ai:used:{$tenantUuid}:{$period}";
        Redis::incrby($usedKey, $cost);
        Redis::expire($usedKey, 60 * 60 * 24 * 45);
    }

    /**
     * Extrae métricas agregadas y anonimizadas del esquema tenant_{uuid} activo (Zero Data Leakage).
     *
     * @return array<string, mixed>
     */
    public function buildAnonymizedStoreSnapshot(): array
    {
        $salesLast30d = 0.0;
        $ordersLast30d = 0;
        $lowStockItems = [];
        $topProducts = [];
        $slowMovingProducts = [];
        $accountsPayable = 0.0;

        if (Schema::hasTable('orders')) {
            $since = now('UTC')->subDays(30);
            $salesRow = DB::table('orders')
                ->where('created_at', '>=', $since)
                ->whereNotIn('status', ['cancelled', 'rejected'])
                ->selectRaw('COALESCE(SUM(grand_total), 0) as total_sales, COUNT(*) as total_orders')
                ->first();

            $salesLast30d = round((float) ($salesRow->total_sales ?? 0), 2);
            $ordersLast30d = (int) ($salesRow->total_orders ?? 0);
        }

        if (Schema::hasTable('product_variants') && Schema::hasTable('products')) {
            $lowRows = DB::table('product_variants as pv')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->where('p.is_active', true)
                ->where('pv.is_active', true)
                ->whereRaw('pv.stock <= COALESCE(NULLIF(pv.low_stock_threshold, 0), 5)')
                ->orderBy('pv.stock')
                ->limit(8)
                ->select('p.name', 'pv.sku', 'pv.stock', 'pv.cost_price')
                ->get();

            foreach ($lowRows as $r) {
                $lowStockItems[] = [
                    'label' => "{$r->name} ({$r->sku})",
                    'stock' => (int) $r->stock,
                    'cost_price' => number_format((float) $r->cost_price, 2, '.', ''),
                ];
            }

            if (Schema::hasTable('order_items') && Schema::hasTable('orders')) {
                $topRows = DB::table('order_items as oi')
                    ->join('orders as o', 'o.id', '=', 'oi.order_id')
                    ->join('product_variants as pv', 'pv.id', '=', 'oi.variant_id')
                    ->join('products as p', 'p.id', '=', 'pv.product_id')
                    ->whereNotIn('o.status', ['cancelled', 'rejected'])
                    ->groupBy('p.id', 'p.name')
                    ->selectRaw('p.name, SUM(oi.line_subtotal) as revenue, SUM(oi.quantity * COALESCE(NULLIF(oi.unit_cost, 0), pv.cost_price, 0)) as total_cost')
                    ->orderByDesc('revenue')
                    ->limit(5)
                    ->get();

                foreach ($topRows as $tr) {
                    $rev = (float) $tr->revenue;
                    $cost = (float) $tr->total_cost;
                    $marginPct = $rev > 0 ? round((($rev - $cost) / $rev) * 100, 1) : 0.0;
                    $topProducts[] = [
                        'name' => $tr->name,
                        'revenue' => number_format($rev, 2, '.', ''),
                        'margin_pct' => $marginPct,
                    ];
                }
            }

            $slowRows = DB::table('products as p')
                ->join('product_variants as pv', 'pv.product_id', '=', 'p.id')
                ->where('p.is_active', true)
                ->where('pv.is_active', true)
                ->where('pv.stock', '>=', 10)
                ->groupBy('p.id', 'p.name')
                ->selectRaw('p.name, SUM(pv.stock) as total_stock')
                ->orderByDesc('total_stock')
                ->limit(4)
                ->get();

            foreach ($slowRows as $sr) {
                $slowMovingProducts[] = [
                    'name' => $sr->name,
                    'stock' => (int) $sr->total_stock,
                ];
            }
        }

        if (Schema::hasTable('supplier_ledger_entries')) {
            $latestBalances = DB::table('supplier_ledger_entries as sle')
                ->whereIn('sle.id', function ($query) {
                    $query->selectRaw('MAX(id)')
                        ->from('supplier_ledger_entries')
                        ->groupBy('supplier_id');
                })
                ->sum('sle.balance_after');

            $accountsPayable = round((float) $latestBalances, 2);
        }

        return [
            'sales_last_30d_usd' => $salesLast30d,
            'orders_last_30d_count' => $ordersLast30d,
            'low_stock_items' => $lowStockItems,
            'top_products' => $topProducts,
            'slow_moving_products' => $slowMovingProducts,
            'accounts_payable_usd' => $accountsPayable,
        ];
    }
}
