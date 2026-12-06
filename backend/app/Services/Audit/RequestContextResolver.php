<?php

declare(strict_types=1);

namespace App\Services\Audit;

use Illuminate\Support\Str;

/**
 * Extrae la metadata de contexto de ejecución HTTP o CLI (CU-E03-01).
 */
final class RequestContextResolver
{
    public function resolveUserId(): ?string
    {
        $user = auth()->user();
        if ($user && isset($user->uuid) && Str::isUuid((string) $user->uuid)) {
            return (string) $user->uuid;
        }
        if ($user && isset($user->id) && Str::isUuid((string) $user->id)) {
            return (string) $user->id;
        }

        if (app()->bound('current_user_uuid')) {
            $bound = (string) app('current_user_uuid');
            return Str::isUuid($bound) ? $bound : null;
        }

        return null;
    }

    public function resolveTenantId(): ?string
    {
        if (app()->bound('current_tenant')) {
            $tenant = app('current_tenant');
            if (is_object($tenant) && isset($tenant->uuid) && Str::isUuid((string) $tenant->uuid)) {
                return (string) $tenant->uuid;
            }
            if (is_array($tenant) && isset($tenant['uuid']) && Str::isUuid((string) $tenant['uuid'])) {
                return (string) $tenant['uuid'];
            }
        }

        return null;
    }

    public function resolveIpAddress(): string
    {
        if (app()->runningInConsole() && ! request()->server('REMOTE_ADDR')) {
            return '127.0.0.1';
        }

        return (string) (request()->ip() ?? '127.0.0.1');
    }

    public function resolveUserAgent(): string
    {
        if (app()->runningInConsole() && ! request()->userAgent()) {
            return 'Laravel-Artisan-CLI';
        }

        return (string) (request()->userAgent() ?? 'Unknown-Agent');
    }
}
