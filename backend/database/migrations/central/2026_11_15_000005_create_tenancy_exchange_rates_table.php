<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Crea la tabla central de Tasas de Cambio Oficiales BCV (SSOT) en el esquema tenancy.
     * Cumple la Regla de Oro #2: numeric(12,4) prohibiendo punto flotante,
     * y la regla bancaria venezolana de Fecha de Operación vs. Fecha Valor (value_date).
     */
    public function up(): void
    {
        DB::statement('
            CREATE TABLE IF NOT EXISTS tenancy.exchange_rates (
                id BIGSERIAL PRIMARY KEY,
                currency_pair VARCHAR(10) NOT NULL DEFAULT \'USD_VES\',
                rate_ves NUMERIC(12, 4) NOT NULL CHECK (rate_ves > 0),
                operation_date DATE NOT NULL,
                value_date DATE NOT NULL,
                source VARCHAR(80) NOT NULL DEFAULT \'BCV_OFFICIAL\',
                is_active BOOLEAN NOT NULL DEFAULT TRUE,
                published_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT NOW(),
                created_by UUID NULL,
                created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT NOW(),
                CONSTRAINT uq_tenancy_exchange_rates_pair_value_date UNIQUE (currency_pair, value_date)
            );
        ');

        DB::statement('
            CREATE INDEX IF NOT EXISTS idx_tenancy_exchange_rates_lookup
            ON tenancy.exchange_rates (currency_pair, is_active, value_date DESC, id DESC);
        ');

        // Semilla inicial garantizada para que el ecosistema tenga siempre una tasa oficial BCV válida
        DB::table('tenancy.exchange_rates')->updateOrInsert(
            [
                'currency_pair' => 'USD_VES',
                'value_date'    => '2026-11-13',
            ],
            [
                'rate_ves'       => '910.5000',
                'operation_date' => '2026-11-12',
                'source'         => 'BCV_OFFICIAL_SEED',
                'is_active'      => true,
                'published_at'   => now('UTC'),
                'created_at'     => now('UTC'),
                'updated_at'     => now('UTC'),
            ]
        );

        DB::table('tenancy.exchange_rates')->updateOrInsert(
            [
                'currency_pair' => 'USD_VES',
                'value_date'    => '2026-11-16',
            ],
            [
                'rate_ves'       => '914.0218',
                'operation_date' => '2026-11-13',
                'source'         => 'BCV_OFFICIAL_SMC',
                'is_active'      => true,
                'published_at'   => now('UTC'),
                'created_at'     => now('UTC'),
                'updated_at'     => now('UTC'),
            ]
        );
    }

    /**
     * Revierte la tabla de tasas de cambio en el esquema tenancy.
     */
    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS tenancy.exchange_rates CASCADE;');
    }
};
