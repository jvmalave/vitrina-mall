<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Incorpora ai_monthly_credits y matriz JSONB features en tenancy.plans,
     * alineando de forma idempotente el catálogo canónico de 4 niveles (Demo, Emprendedor, Crecimiento, Consolidado).
     */
    public function up(): void
    {
        DB::statement("
            ALTER TABLE tenancy.plans
            ADD COLUMN IF NOT EXISTS ai_monthly_credits INT NOT NULL DEFAULT 50;
        ");

        DB::statement("
            ALTER TABLE tenancy.plans
            ADD COLUMN IF NOT EXISTS features JSONB NOT NULL DEFAULT '{}'::jsonb;
        ");

        $now = now('UTC');

        $plans = [
            [
                'level'              => 0,
                'slug'               => 'demo',
                'name'               => 'Plan Demo',
                'monthly_price'      => '0.0000',
                'max_products'       => 15,
                'commission_rate'    => '0.00',
                'ai_monthly_credits' => 20,
                'features'           => json_encode([
                    'pos'                          => ['mode' => 'single_register', 'max_open_sessions' => 1, 'purchasing_module' => false],
                    'team'                         => ['roles_summary' => '1 Owner', 'max_collaborators' => 1],
                    'academy'                      => ['tier' => 'basic', 'mentorship' => false, 'mall_featured_badge' => false],
                    'marketing'                    => [
                        'coupons_mode'             => 'basic',
                        'flash_sales_mode'         => 'basic',
                        'mall_positioning'         => 'none',
                        'max_active_coupons'       => 1,
                        'max_flash_variants'       => 3,
                        'priority_campaigns'       => false,
                        'advanced_coupon_rules'    => false,
                        'max_active_flash_sales'   => 1,
                        'max_coupon_duration_days' => 7,
                        'max_flash_duration_hours' => 48,
                    ],
                    'trial_days'                   => 30,
                    'customer_credit'              => ['enabled' => false, 'credit_limits_and_reports' => false],
                    'store_payment_methods'        => ['zelle' => false, 'paypal' => false, 'binance' => false, 'cash_usd' => true, 'pago_movil_manual' => true, 'pago_movil_assisted' => false],
                    'subscription_discounts'       => ['anual_pct' => 0, 'semestral_pct' => 0],
                    'subscription_payment_methods' => ['sin_costo'],
                ], JSON_UNESCAPED_UNICODE),
            ],
            [
                'level'              => 1,
                'slug'               => 'basico',
                'name'               => 'Plan Emprendedor',
                'monthly_price'      => '6.0000',
                'max_products'       => 40,
                'commission_rate'    => '0.00',
                'ai_monthly_credits' => 50,
                'features'           => json_encode([
                    'pos'                          => ['mode' => 'single_register', 'max_open_sessions' => 1, 'purchasing_module' => false],
                    'team'                         => ['roles_summary' => '1 Owner + 1 Staff', 'max_collaborators' => 2],
                    'academy'                      => ['tier' => 'full', 'mentorship' => false, 'mall_featured_badge' => false],
                    'marketing'                    => [
                        'coupons_mode'             => 'basic',
                        'flash_sales_mode'         => 'basic',
                        'mall_positioning'         => 'none',
                        'max_active_coupons'       => 3,
                        'max_flash_variants'       => null,
                        'priority_campaigns'       => false,
                        'advanced_coupon_rules'    => false,
                        'max_active_flash_sales'   => 3,
                        'max_coupon_duration_days' => null,
                        'max_flash_duration_hours' => 168,
                    ],
                    'trial_days'                   => 0,
                    'customer_credit'              => ['enabled' => false, 'credit_limits_and_reports' => false],
                    'store_payment_methods'        => ['zelle' => true, 'paypal' => false, 'binance' => false, 'cash_usd' => true, 'pago_movil_manual' => true, 'pago_movil_assisted' => false],
                    'subscription_discounts'       => ['anual_pct' => 20, 'semestral_pct' => 10],
                    'subscription_payment_methods' => ['pago_movil', 'transferencia', 'efectivo_usd', 'zelle', 'binance'],
                ], JSON_UNESCAPED_UNICODE),
            ],
            [
                'level'              => 2,
                'slug'               => 'pro',
                'name'               => 'Plan Crecimiento',
                'monthly_price'      => '12.0000',
                'max_products'       => 200,
                'commission_rate'    => '0.00',
                'ai_monthly_credits' => 200,
                'features'           => json_encode([
                    'pos'                          => ['mode' => 'multi_session', 'max_open_sessions' => 2, 'purchasing_module' => false],
                    'team'                         => ['roles_summary' => '1 Owner + 1 Manager + 3 Staff', 'max_collaborators' => 5],
                    'academy'                      => ['tier' => 'full', 'mentorship' => false, 'mall_featured_badge' => false],
                    'marketing'                    => [
                        'coupons_mode'             => 'unlimited',
                        'flash_sales_mode'         => 'unlimited',
                        'mall_positioning'         => 'N2',
                        'max_active_coupons'       => null,
                        'max_flash_variants'       => null,
                        'priority_campaigns'       => false,
                        'advanced_coupon_rules'    => true,
                        'max_active_flash_sales'   => null,
                        'max_coupon_duration_days' => null,
                        'max_flash_duration_hours' => null,
                    ],
                    'trial_days'                   => 0,
                    'customer_credit'              => ['enabled' => true, 'credit_limits_and_reports' => false],
                    'store_payment_methods'        => ['zelle' => true, 'paypal' => false, 'binance' => false, 'cash_usd' => true, 'pago_movil_manual' => true, 'pago_movil_assisted' => true],
                    'subscription_discounts'       => ['anual_pct' => 20, 'semestral_pct' => 10],
                    'subscription_payment_methods' => ['pago_movil', 'transferencia', 'efectivo_usd', 'zelle', 'binance'],
                ], JSON_UNESCAPED_UNICODE),
            ],
            [
                'level'              => 3,
                'slug'               => 'enterprise',
                'name'               => 'Plan Consolidado',
                'monthly_price'      => '20.0000',
                'max_products'       => 800,
                'commission_rate'    => '0.00',
                'ai_monthly_credits' => 500,
                'features'           => json_encode([
                    'pos'                          => ['mode' => 'multi_session', 'max_open_sessions' => 4, 'purchasing_module' => true],
                    'team'                         => ['roles_summary' => '1 Owner + 2 Manager + 7 Staff', 'max_collaborators' => 10],
                    'academy'                      => ['tier' => 'full_mentorship', 'mentorship' => true, 'mall_featured_badge' => true],
                    'marketing'                    => [
                        'coupons_mode'             => 'unlimited',
                        'flash_sales_mode'         => 'unlimited',
                        'mall_positioning'         => 'N1',
                        'max_active_coupons'       => null,
                        'max_flash_variants'       => null,
                        'priority_campaigns'       => true,
                        'advanced_coupon_rules'    => true,
                        'max_active_flash_sales'   => null,
                        'max_coupon_duration_days' => null,
                        'max_flash_duration_hours' => null,
                    ],
                    'trial_days'                   => 0,
                    'customer_credit'              => ['enabled' => true, 'credit_limits_and_reports' => true],
                    'store_payment_methods'        => ['zelle' => true, 'paypal' => true, 'binance' => true, 'cash_usd' => true, 'pago_movil_manual' => true, 'pago_movil_assisted' => true],
                    'subscription_discounts'       => ['anual_pct' => 20, 'semestral_pct' => 10],
                    'subscription_payment_methods' => ['pago_movil', 'transferencia', 'efectivo_usd', 'zelle', 'binance'],
                ], JSON_UNESCAPED_UNICODE),
            ],
        ];

        foreach ($plans as $plan) {
            DB::table('tenancy.plans')->updateOrInsert(
                ['level' => $plan['level']],
                array_merge($plan, [
                    'has_academy_access' => true,
                    'is_active'          => true,
                    'created_at'         => $now,
                    'updated_at'         => $now,
                ])
            );
        }
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE tenancy.plans DROP COLUMN IF EXISTS features;');
        DB::statement('ALTER TABLE tenancy.plans DROP COLUMN IF EXISTS ai_monthly_credits;');
    }
};
