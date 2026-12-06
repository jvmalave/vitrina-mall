<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE users ADD COLUMN IF NOT EXISTS is_active boolean NOT NULL DEFAULT true');
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_email_unique');
        DB::statement("DO \$\$ BEGIN EXECUTE format('DROP INDEX IF EXISTS %I.users_email_unique', current_schema()); END \$\$;");
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS users_email_active_unique ON users (email) WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        DB::statement("DO \$\$ BEGIN EXECUTE format('DROP INDEX IF EXISTS %I.users_email_active_unique', current_schema()); END \$\$;");
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_email_unique UNIQUE (email)');
        DB::statement('ALTER TABLE users DROP COLUMN IF EXISTS is_active');
    }
};
