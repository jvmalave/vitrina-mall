<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('
            CREATE TABLE IF NOT EXISTS tenancy.exchange_rate_sync_alerts (
                id BIGSERIAL PRIMARY KEY,
                currency_pair VARCHAR(10) NOT NULL DEFAULT \'USD_VES\',
                status VARCHAR(20) NOT NULL DEFAULT \'unresolved\',
                error_message TEXT NOT NULL,
                whatsapp_notified BOOLEAN NOT NULL DEFAULT FALSE,
                resolved_by UUID NULL,
                resolved_at TIMESTAMP WITH TIME ZONE NULL,
                created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT NOW()
            );
        ');

        DB::statement('
            CREATE INDEX IF NOT EXISTS idx_tenancy_bcv_sync_alerts_status
            ON tenancy.exchange_rate_sync_alerts (status, created_at DESC);
        ');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS tenancy.exchange_rate_sync_alerts;');
    }
};
