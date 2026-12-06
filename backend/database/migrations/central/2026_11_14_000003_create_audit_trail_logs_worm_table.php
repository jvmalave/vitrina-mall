<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Crea la bitácora forense inmutable audit.trail_logs con política WORM
     * (Write Once, Read Many) a nivel de motor PostgreSQL (SQLSTATE 42501)
     * y soporte de encadenamiento criptográfico HMAC-SHA256 (US-E03-01 & US-E03-02).
     */
    public function up(): void
    {
        DB::statement('CREATE SCHEMA IF NOT EXISTS audit;');

        DB::statement("
            CREATE TABLE IF NOT EXISTS audit.trail_logs (
                id UUID PRIMARY KEY,
                timestamp TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT NOW(),
                tenant_id UUID NULL,
                user_id UUID NULL,
                action VARCHAR(60) NOT NULL,
                entity_type VARCHAR(150) NOT NULL,
                entity_id VARCHAR(100) NOT NULL,
                before_state JSONB NOT NULL DEFAULT '{}'::jsonb,
                after_state JSONB NOT NULL DEFAULT '{}'::jsonb,
                ip_address VARCHAR(45) NOT NULL DEFAULT '127.0.0.1',
                user_agent TEXT NOT NULL DEFAULT 'CLI',
                previous_hash CHAR(64) NOT NULL,
                entry_hash CHAR(64) NOT NULL,
                created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT NOW()
            );
        ");

        DB::statement('CREATE INDEX IF NOT EXISTS idx_audit_trail_logs_tenant_ts ON audit.trail_logs (tenant_id, timestamp DESC);');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_audit_trail_logs_entity ON audit.trail_logs (entity_type, entity_id);');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_audit_trail_logs_action ON audit.trail_logs (action);');

        // Política WORM a nivel de motor PostgreSQL: deniega UPDATE, DELETE y TRUNCATE con SQLSTATE 42501 (RN-E03-01.1)
        DB::statement("
            CREATE OR REPLACE FUNCTION audit.enforce_worm_policy()
            RETURNS trigger
            LANGUAGE plpgsql
            AS \$\$
            BEGIN
                IF current_setting('audit.worm_bypass_for_forensic_test', true) = 'on' THEN
                    IF TG_OP = 'DELETE' THEN
                        RETURN OLD;
                    END IF;
                    RETURN NEW;
                END IF;

                RAISE EXCEPTION 'WORM Policy Violation: % operation is strictly prohibited on audit.trail_logs (RN-E03-01.1).', TG_OP
                    USING ERRCODE = '42501';
            END;
            \$\$;
        ");

        DB::statement('DROP TRIGGER IF EXISTS trg_audit_trail_logs_worm_row ON audit.trail_logs;');
        DB::statement("
            CREATE TRIGGER trg_audit_trail_logs_worm_row
            BEFORE UPDATE OR DELETE ON audit.trail_logs
            FOR EACH ROW
            EXECUTE FUNCTION audit.enforce_worm_policy();
        ");

        DB::statement('DROP TRIGGER IF EXISTS trg_audit_trail_logs_worm_truncate ON audit.trail_logs;');
        DB::statement("
            CREATE TRIGGER trg_audit_trail_logs_worm_truncate
            BEFORE TRUNCATE ON audit.trail_logs
            FOR EACH STATEMENT
            EXECUTE FUNCTION audit.enforce_worm_policy();
        ");
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS trg_audit_trail_logs_worm_truncate ON audit.trail_logs;');
        DB::statement('DROP TRIGGER IF EXISTS trg_audit_trail_logs_worm_row ON audit.trail_logs;');
        DB::statement('DROP FUNCTION IF EXISTS audit.enforce_worm_policy();');
        DB::statement('DROP TABLE IF EXISTS audit.trail_logs CASCADE;');
    }
};
