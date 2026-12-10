<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            CREATE TABLE IF NOT EXISTS tenancy.tax_rates (
                id BIGSERIAL PRIMARY KEY,
                code VARCHAR(30) UNIQUE NOT NULL,
                name VARCHAR(100) NOT NULL,
                rate NUMERIC(5,2) NOT NULL CHECK (rate >= 0 AND rate <= 100),
                is_default BOOLEAN NOT NULL DEFAULT false,
                is_system BOOLEAN NOT NULL DEFAULT false,
                is_active BOOLEAN NOT NULL DEFAULT true,
                effective_from DATE NOT NULL DEFAULT CURRENT_DATE,
                created_by UUID NULL,
                updated_by UUID NULL,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW() NOT NULL,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW() NOT NULL
            );
        ");

        DB::statement("CREATE INDEX IF NOT EXISTS idx_tenancy_tax_rates_active ON tenancy.tax_rates(is_active, rate);");

        // Siembra idempotente de las 4 alícuotas vigentes en la Ley de IVA de Venezuela
        $defaults = [
            ['EXEMPT', 'Exento (E)', '0.00', false, true, true],
            ['REDUCED', 'Alícuota Reducida', '8.00', false, false, true],
            ['GENERAL', 'Alícuota General', '16.00', true, false, true],
            ['LUXURY', 'Alícuota Adicional Suntuaria', '31.00', false, false, true],
        ];

        foreach ($defaults as [$code, $name, $rate, $isDefault, $isSystem, $isActive]) {
            DB::statement("
                INSERT INTO tenancy.tax_rates (code, name, rate, is_default, is_system, is_active, effective_from, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, CURRENT_DATE, NOW(), NOW())
                ON CONFLICT (code) DO NOTHING;
            ", [$code, $name, $rate, $isDefault, $isSystem, $isActive]);
        }
    }

    public function down(): void
    {
        DB::statement("DROP TABLE IF EXISTS tenancy.tax_rates CASCADE;");
    }
};
