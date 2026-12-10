<?php

declare(strict_types=1);

namespace App\Services\SaaS;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TaxGovernanceService
{
    public const CACHE_KEY = 'vitrina:global:tax_rates:active';
    public const CACHE_TTL_SECONDS = 3600;

    public function listAll(): array
    {
        $rows = DB::table('tenancy.tax_rates')
            ->orderBy('rate', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        return $rows->map(fn (object $r) => $this->formatRow($r))->all();
    }

    public function getActiveRates(): array
    {
        $rows = DB::table('tenancy.tax_rates')
            ->where('is_active', true)
            ->orderBy('rate', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        return $rows->map(fn (object $r) => $this->formatRow($r))->all();
    }

    public function getDefaultRate(): string
    {
        $row = DB::table('tenancy.tax_rates')
            ->where('is_active', true)
            ->where('is_default', true)
            ->first();

        return $row ? number_format((float) $row->rate, 2, '.', '') : '16.00';
    }

    public function isValidActiveRate(string|float|int $rate): bool
    {
        $normalized = number_format((float) str_replace(',', '.', trim((string) $rate)), 2, '.', '');
        foreach ($this->getActiveRates() as $item) {
            if (number_format((float) $item['rate'], 2, '.', '') === $normalized) {
                return true;
            }
        }

        return false;
    }

    public function createRate(array $data, ?string $userId = null): array
    {
        $code = strtoupper(trim((string) $data['code']));
        $name = trim((string) $data['name']);
        $rate = number_format((float) $data['rate'], 2, '.', '');
        $isDefault = (bool) ($data['is_default'] ?? false);
        $effectiveFrom = (string) ($data['effective_from'] ?? now('America/Caracas')->toDateString());

        if (DB::table('tenancy.tax_rates')->where('code', $code)->exists()) {
            throw ValidationException::withMessages([
                'code' => ["Ya existe una alícuota registrada con el código {$code}."],
            ]);
        }

        if (DB::table('tenancy.tax_rates')->where('rate', $rate)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages([
                'rate' => ["Ya existe una alícuota activa con el porcentaje {$rate}%."],
            ]);
        }

        if ($isDefault) {
            DB::table('tenancy.tax_rates')->update(['is_default' => false, 'updated_at' => now('UTC')]);
        }

        $id = DB::table('tenancy.tax_rates')->insertGetId([
            'code'           => $code,
            'name'           => $name,
            'rate'           => $rate,
            'is_default'     => $isDefault,
            'is_system'      => false,
            'is_active'      => true,
            'effective_from' => $effectiveFrom,
            'created_by'     => $userId,
            'updated_by'     => $userId,
            'created_at'     => now('UTC'),
            'updated_at'     => now('UTC'),
        ]);

        $row = DB::table('tenancy.tax_rates')->where('id', $id)->first();
        $formatted = $this->formatRow($row);

        $this->recordWormAudit('TAX_RATE_CREATED', (string) $id, null, $formatted, $userId);
        $this->invalidateCache();

        return $formatted;
    }

    public function updateRate(int $id, array $data, bool $propagateToTenants = false, ?string $userId = null): array
    {
        $existing = DB::table('tenancy.tax_rates')->where('id', $id)->first();
        if (! $existing) {
            throw ValidationException::withMessages([
                'id' => ['La alícuota tributaria solicitada no existe.'],
            ]);
        }

        $oldRate = number_format((float) $existing->rate, 2, '.', '');
        $newRate = array_key_exists('rate', $data)
            ? number_format((float) $data['rate'], 2, '.', '')
            : $oldRate;

        if ((bool) $existing->is_system && $newRate !== $oldRate) {
            throw ValidationException::withMessages([
                'rate' => ['La alícuota base Exenta (0.00%) es estructural y no puede cambiar de porcentaje.'],
            ]);
        }

        $duplicateRate = DB::table('tenancy.tax_rates')
            ->where('id', '!=', $id)
            ->where('rate', $newRate)
            ->where('is_active', true)
            ->exists();
        if ($duplicateRate) {
            throw ValidationException::withMessages([
                'rate' => ["Ya existe otra alícuota activa configurada en {$newRate}%."],
            ]);
        }

        $beforeState = $this->formatRow($existing);
        $newName = array_key_exists('name', $data) ? trim((string) $data['name']) : (string) $existing->name;
        $isDefault = array_key_exists('is_default', $data) ? (bool) $data['is_default'] : (bool) $existing->is_default;
        $effectiveFrom = array_key_exists('effective_from', $data)
            ? (string) $data['effective_from']
            : (string) $existing->effective_from;

        if ($isDefault) {
            DB::table('tenancy.tax_rates')
                ->where('id', '!=', $id)
                ->update(['is_default' => false, 'updated_at' => now('UTC')]);
        }

        DB::table('tenancy.tax_rates')->where('id', $id)->update([
            'name'           => $newName,
            'rate'           => $newRate,
            'is_default'     => $isDefault,
            'effective_from' => $effectiveFrom,
            'updated_by'     => $userId,
            'updated_at'     => now('UTC'),
        ]);

        $propagatedStats = ['tenants_updated' => 0, 'categories_updated' => 0, 'products_updated' => 0];
        if ($propagateToTenants && $newRate !== $oldRate) {
            $propagatedStats = $this->propagateRateChange($oldRate, $newRate);
        }

        $fresh = DB::table('tenancy.tax_rates')->where('id', $id)->first();
        $afterState = $this->formatRow($fresh);
        $afterState['propagation'] = $propagatedStats;

        $this->recordWormAudit('TAX_RATE_UPDATED', (string) $id, $beforeState, $afterState, $userId);
        $this->invalidateCache();

        return $afterState;
    }

    public function toggleStatus(int $id, bool $isActive, ?string $userId = null): array
    {
        $existing = DB::table('tenancy.tax_rates')->where('id', $id)->first();
        if (! $existing) {
            throw ValidationException::withMessages([
                'id' => ['La alícuota tributaria solicitada no existe.'],
            ]);
        }

        if ((bool) $existing->is_system && ! $isActive) {
            throw ValidationException::withMessages([
                'is_active' => ['La alícuota Exenta (0.00%) es obligatoria en la Ley del IVA y no puede desactivarse.'],
            ]);
        }

        if ((bool) $existing->is_default && ! $isActive) {
            throw ValidationException::withMessages([
                'is_active' => ['No puede desactivar la alícuota predeterminada. Asigne otra alícuota como predeterminada primero.'],
            ]);
        }

        $beforeState = $this->formatRow($existing);

        DB::table('tenancy.tax_rates')->where('id', $id)->update([
            'is_active'  => $isActive,
            'updated_by' => $userId,
            'updated_at' => now('UTC'),
        ]);

        $fresh = DB::table('tenancy.tax_rates')->where('id', $id)->first();
        $afterState = $this->formatRow($fresh);

        $this->recordWormAudit('TAX_RATE_STATUS_CHANGED', (string) $id, $beforeState, $afterState, $userId);
        $this->invalidateCache();

        return $afterState;
    }

    public function propagateRateChange(string $oldRate, string $newRate): array
    {
        $tenantsUpdated = 0;
        $categoriesUpdated = 0;
        $productsUpdated = 0;

        $tenants = DB::table('tenancy.tenants')->get(['id', 'uuid', 'settings']);
        $currentSearchPathRow = DB::selectOne('SHOW search_path');
        $originalSearchPath = (string) ($currentSearchPathRow->search_path ?? 'public');

        try {
            foreach ($tenants as $tenant) {
                $settings = is_string($tenant->settings)
                    ? json_decode($tenant->settings, true)
                    : (array) ($tenant->settings ?? []);

                $currentTenantRate = isset($settings['financial']['tax_rate'])
                    ? number_format((float) $settings['financial']['tax_rate'], 2, '.', '')
                    : null;

                if ($currentTenantRate === $oldRate) {
                    $settings['financial']['tax_rate'] = $newRate;
                    DB::table('tenancy.tenants')->where('id', $tenant->id)->update([
                        'settings'   => json_encode($settings),
                        'updated_at' => now('UTC'),
                    ]);
                    $tenantsUpdated++;
                }

                $schema = "tenant_{$tenant->uuid}";
                $schemaExists = DB::selectOne(
                    'SELECT schema_name FROM information_schema.schemata WHERE schema_name = ?',
                    [$schema]
                );

                if ($schemaExists) {
                    DB::statement(sprintf('SET search_path TO "%s", public;', $schema));
                    $categoriesUpdated += DB::table('categories')
                        ->where('tax_rate', $oldRate)
                        ->update(['tax_rate' => $newRate, 'updated_at' => now('UTC')]);

                    $productsUpdated += DB::table('products')
                        ->where('tax_rate', $oldRate)
                        ->update(['tax_rate' => $newRate, 'updated_at' => now('UTC')]);

                    DB::statement("SET search_path TO {$originalSearchPath};");
                }
            }
        } finally {
            DB::statement("SET search_path TO {$originalSearchPath};");
        }

        return [
            'tenants_updated'    => $tenantsUpdated,
            'categories_updated' => $categoriesUpdated,
            'products_updated'   => $productsUpdated,
        ];
    }

    public function invalidateCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function formatRow(object $row): array
    {
        return [
            'id'             => (int) $row->id,
            'code'           => (string) $row->code,
            'name'           => (string) $row->name,
            'rate'           => number_format((float) $row->rate, 2, '.', ''),
            'is_default'     => (bool) $row->is_default,
            'is_system'      => (bool) $row->is_system,
            'is_active'      => (bool) $row->is_active,
            'effective_from' => (string) $row->effective_from,
        ];
    }

    private function recordWormAudit(
        string $eventType,
        string $entityId,
        ?array $beforeState,
        array $afterState,
        ?string $userId
    ): void {
        try {
            $prevHash = DB::table('audit.trail_logs')->orderByDesc('id')->value('current_hash')
                ?? str_repeat('0', 64);

            $payloadJson = json_encode([
                'event'  => $eventType,
                'entity' => 'tenancy.tax_rates:' . $entityId,
                'before' => $beforeState,
                'after'  => $afterState,
            ], JSON_UNESCAPED_UNICODE);

            $currentHash = hash('sha256', $prevHash . '|' . $payloadJson);

            DB::table('audit.trail_logs')->insert([
                'tenant_id'     => null,
                'actor_id'      => $userId,
                'actor_role'    => 'super_admin',
                'event_type'    => $eventType,
                'entity_type'   => 'tenancy.tax_rates',
                'entity_id'     => $entityId,
                'before_state'  => $beforeState ? json_encode($beforeState, JSON_UNESCAPED_UNICODE) : null,
                'after_state'   => json_encode($afterState, JSON_UNESCAPED_UNICODE),
                'previous_hash' => $prevHash,
                'current_hash'  => $currentHash,
                'created_at'    => now('UTC'),
            ]);
        } catch (\Throwable) {
        }
    }
}
