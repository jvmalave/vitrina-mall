<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Habilitación de extensiones globales y creación de esquemas fijos maestros.
     */
    public function up(): void
    {
        // 1. Extensiones globales en el esquema public
        DB::statement('CREATE EXTENSION IF NOT EXISTS "uuid-ossp" SCHEMA public;');
        DB::statement('CREATE EXTENSION IF NOT EXISTS "pg_trgm" SCHEMA public;');
        DB::statement('CREATE EXTENSION IF NOT EXISTS "btree_gist" SCHEMA public;');

        // 2. Creación de los cuatro esquemas maestros del ecosistema SaaS
        DB::statement('CREATE SCHEMA IF NOT EXISTS tenancy;');
        DB::statement('CREATE SCHEMA IF NOT EXISTS mall;');
        DB::statement('CREATE SCHEMA IF NOT EXISTS academy;');
        DB::statement('CREATE SCHEMA IF NOT EXISTS audit;');
    }

    /**
     * Reversión de esquemas y extensiones.
     */
    public function down(): void
    {
        DB::statement('DROP SCHEMA IF EXISTS audit CASCADE;');
        DB::statement('DROP SCHEMA IF EXISTS academy CASCADE;');
        DB::statement('DROP SCHEMA IF EXISTS mall CASCADE;');
        DB::statement('DROP SCHEMA IF EXISTS tenancy CASCADE;');

        DB::statement('DROP EXTENSION IF EXISTS "btree_gist";');
        DB::statement('DROP EXTENSION IF EXISTS "pg_trgm";');
        DB::statement('DROP EXTENSION IF EXISTS "uuid-ossp";');
    }
};