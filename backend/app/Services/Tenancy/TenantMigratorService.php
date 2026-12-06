<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Orquestador de operaciones DDL (CREATE SCHEMA, migraciones aisladas y DROP SCHEMA CASCADE)
 * para esquemas privados de inquilinos tenant_{uuid} (US-E02-01).
 */
class TenantMigratorService
{
    private const TENANT_MIGRATIONS_PATH = 'database/migrations/tenant';

    public function createSchema(string $schemaName): void
    {
        DB::statement(sprintf('CREATE SCHEMA IF NOT EXISTS "%s";', $schemaName));
    }

    public function migrate(string $schemaName): void
    {
        DB::statement(sprintf('SET search_path TO "%s", public;', $schemaName));

        try {
            $exitCode = Artisan::call('migrate', [
                '--path'  => self::TENANT_MIGRATIONS_PATH,
                '--force' => true,
            ]);

            if ($exitCode !== 0) {
                throw new RuntimeException(sprintf(
                    'Fallo al ejecutar las migraciones del esquema [%s]. Código de salida: %d',
                    $schemaName,
                    $exitCode
                ));
            }
        } finally {
            DB::statement('SET search_path TO public;');
        }
    }

    public function dropSchema(string $schemaName): void
    {
        DB::statement('SET search_path TO public;');
        DB::statement(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE;', $schemaName));
    }
}
