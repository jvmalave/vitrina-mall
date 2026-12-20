<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Migración aditiva (no destructiva) para el catálogo de planes SaaS (tenancy.plans),
     * precio mensual en tenancy.subscriptions y proyecciones globales de ventas (US-E02-01, US-E02-02, US-E02-03).
     */
    public function up(): void
    {
        // 1. Catálogo de Planes SaaS (1: Básico, 2: Pro, 3: Enterprise)
        DB::statement("
            CREATE TABLE IF NOT EXISTS tenancy.plans (
                id SERIAL PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                slug VARCHAR(60) UNIQUE NOT NULL,
                level INT UNIQUE NOT NULL,
                monthly_price NUMERIC(12,4) NOT NULL DEFAULT 0.0000,
                max_products INT NOT NULL DEFAULT 100,
                commission_rate NUMERIC(5,2) NOT NULL DEFAULT 0.00,
                has_academy_access BOOLEAN NOT NULL DEFAULT true,
                is_active BOOLEAN NOT NULL DEFAULT true,
                created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT NOW()
            );
        ");

        // Sembrar planes canónicos de forma idempotente
        $now = now('UTC');
        $plans = [
            ['name' => 'Plan Básico (Single)', 'slug' => 'basico', 'level' => 1, 'monthly_price' => '29.0000', 'max_products' => 100, 'commission_rate' => '2.50'],
            ['name' => 'Plan Crecimiento',             'slug' => 'pro',    'level' => 2, 'monthly_price' => '12.0000', 'max_products' => 1000, 'commission_rate' => '1.00'],
            ['name' => 'Plan Enterprise',      'slug' => 'enterprise', 'level' => 3, 'monthly_price' => '199.0000', 'max_products' => 10000, 'commission_rate' => '0.00'],
        ];

        foreach ($plans as $plan) {
            DB::table('tenancy.plans')->updateOrInsert(
                ['level' => $plan['level']],
                array_merge($plan, ['has_academy_access' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now])
            );
        }

        // 2. Asegurar columna plan_price en tenancy.subscriptions para cálculo directo de MRR (CU-E02-03)
        DB::statement("
            ALTER TABLE tenancy.subscriptions
            ADD COLUMN IF NOT EXISTS plan_price NUMERIC(12,4) NOT NULL DEFAULT 29.0000;
        ");

        // 3. Asegurar columna cancelled_at en tenancy.tenants para cálculo exacto de Churn mensual (CU-E02-03)
        DB::statement("
            ALTER TABLE tenancy.tenants
            ADD COLUMN IF NOT EXISTS cancelled_at TIMESTAMP WITH TIME ZONE NULL;
        ");

        // 4. Tabla de Proyecciones Globales de Ventas para cálculo de GMV sin escanear esquemas tenant_{uuid} (RN-E02-03.1)
        DB::statement("
            CREATE TABLE IF NOT EXISTS tenancy.global_sales_projections (
                id UUID PRIMARY KEY,
                tenant_uuid UUID NOT NULL,
                community_id INT NULL REFERENCES tenancy.communities(id) ON DELETE SET NULL,
                order_id UUID NOT NULL UNIQUE,
                order_number VARCHAR(60) NULL,
                total_amount NUMERIC(12,4) NOT NULL,
                currency VARCHAR(10) NOT NULL DEFAULT 'USD',
                paid_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT NOW(),
                created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT NOW()
            );
        ");

        DB::statement('CREATE INDEX IF NOT EXISTS idx_global_sales_tenant_paid ON tenancy.global_sales_projections (tenant_uuid, paid_at DESC);');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_global_sales_community ON tenancy.global_sales_projections (community_id);');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS tenancy.global_sales_projections CASCADE;');
        DB::statement('DROP TABLE IF EXISTS tenancy.plans CASCADE;');
    }
};
