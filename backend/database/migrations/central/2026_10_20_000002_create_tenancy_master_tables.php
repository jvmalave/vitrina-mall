<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Tablas maestras de gobernanza Bi-Nivel en el esquema tenancy:
     * 1. tenancy.communities (Nivel 1: Comunidades territoriales - El Encantado, Sebucán, etc.)
     * 2. tenancy.tenants (Nivel 2: Tiendas de comerciantes adscritas a comunidades)
     * 3. tenancy.domains (Subdominios y dominios personalizados)
     * 4. tenancy.subscriptions (Planes y ciclo de cobro recurrente)
     */
    public function up(): void
    {
        // 1. Comunidades Territoriales (Nivel 1)
        DB::statement("
            CREATE TABLE IF NOT EXISTS tenancy.communities (
                id SERIAL PRIMARY KEY,
                uuid UUID DEFAULT uuid_generate_v4() UNIQUE NOT NULL,
                name VARCHAR(150) NOT NULL,
                slug VARCHAR(100) UNIQUE NOT NULL,
                domain VARCHAR(255) UNIQUE NOT NULL,
                status VARCHAR(30) DEFAULT 'active' NOT NULL,
                metadata JSONB DEFAULT '{}'::jsonb,
                created_by UUID NULL,
                updated_by UUID NULL,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW() NOT NULL,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW() NOT NULL
            );
        ");

        // 2. Inquilinos / Tiendas Comerciales (Nivel 2)
        DB::statement("
            CREATE TABLE IF NOT EXISTS tenancy.tenants (
                id SERIAL PRIMARY KEY,
                uuid UUID DEFAULT uuid_generate_v4() UNIQUE NOT NULL,
                community_id INT NOT NULL REFERENCES tenancy.communities(id) ON DELETE RESTRICT,
                name VARCHAR(150) NOT NULL,
                slug VARCHAR(100) NOT NULL,
                tax_id VARCHAR(50) NULL,
                status VARCHAR(30) DEFAULT 'provisioning' NOT NULL,
                settings JSONB DEFAULT '{}'::jsonb,
                created_by UUID NULL,
                updated_by UUID NULL,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW() NOT NULL,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW() NOT NULL,
                CONSTRAINT uq_community_tenant_slug UNIQUE (community_id, slug)
            );
        ");

        // 3. Dominios y Enrutamiento Perimetral
        DB::statement("
            CREATE TABLE IF NOT EXISTS tenancy.domains (
                id SERIAL PRIMARY KEY,
                tenant_id INT NOT NULL REFERENCES tenancy.tenants(id) ON DELETE CASCADE,
                domain VARCHAR(255) UNIQUE NOT NULL,
                is_primary BOOLEAN DEFAULT true NOT NULL,
                created_by UUID NULL,
                updated_by UUID NULL,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW() NOT NULL,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW() NOT NULL
            );
        ");

        // 4. Suscripciones SaaS
        DB::statement("
            CREATE TABLE IF NOT EXISTS tenancy.subscriptions (
                id SERIAL PRIMARY KEY,
                tenant_id INT UNIQUE NOT NULL REFERENCES tenancy.tenants(id) ON DELETE CASCADE,
                plan_level INT DEFAULT 1 NOT NULL,
                status VARCHAR(30) DEFAULT 'active' NOT NULL,
                grace_period_ends_at TIMESTAMP WITH TIME ZONE NULL,
                current_period_ends_at TIMESTAMP WITH TIME ZONE NULL,
                created_by UUID NULL,
                updated_by UUID NULL,
                created_at TIMESTAMP WITH TIME ZONE DEFAULT NOW() NOT NULL,
                updated_at TIMESTAMP WITH TIME ZONE DEFAULT NOW() NOT NULL
            );
        ");

        // Índices para optimizar la resolución en el middleware (< 2 ms)
        DB::statement("CREATE INDEX IF NOT EXISTS idx_tenancy_domains_lookup ON tenancy.domains(domain);");
        DB::statement("CREATE INDEX IF NOT EXISTS idx_tenants_community ON tenancy.tenants(community_id);");
    }

    public function down(): void
    {
        DB::statement("DROP TABLE IF EXISTS tenancy.subscriptions CASCADE;");
        DB::statement("DROP TABLE IF EXISTS tenancy.domains CASCADE;");
        DB::statement("DROP TABLE IF EXISTS tenancy.tenants CASCADE;");
        DB::statement("DROP TABLE IF EXISTS tenancy.communities CASCADE;");
    }
};