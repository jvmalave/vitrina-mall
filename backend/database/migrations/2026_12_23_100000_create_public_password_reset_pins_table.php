<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            CREATE TABLE IF NOT EXISTS public.password_reset_pins (
                id UUID PRIMARY KEY,
                user_id UUID NOT NULL REFERENCES public.users(id) ON DELETE CASCADE,
                pin_hash VARCHAR(255) NOT NULL,
                attempts SMALLINT NOT NULL DEFAULT 0,
                expires_at TIMESTAMPTZ NOT NULL,
                used_at TIMESTAMPTZ NULL,
                created_at TIMESTAMPTZ NOT NULL
            )
        ");

        DB::statement("
            CREATE INDEX IF NOT EXISTS idx_public_password_reset_pins_user_active
            ON public.password_reset_pins (user_id, used_at)
        ");
    }

    public function down(): void
    {
        DB::statement("DROP TABLE IF EXISTS public.password_reset_pins");
    }
};
