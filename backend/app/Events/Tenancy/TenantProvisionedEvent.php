<?php

declare(strict_types=1);

namespace App\Events\Tenancy;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Evento de dominio disparado al completar el aprovisionamiento atómico de una tienda (CU-E02-01).
 */
final class TenantProvisionedEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly string $tenantUuid,
        public readonly string $ownerEmail,
        public readonly string $domain,
        public readonly string $timestampUtc,
    ) {}
}
