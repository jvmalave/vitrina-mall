<?php

declare(strict_types=1);

namespace App\Events\Tenancy;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Evento disparado cuando un inquilino es suspendido por vencimiento de suscripción
 * o acción administrativa (CU-E02-02).
 */
final class TenantSuspendedEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly string $tenantUuid,
        public readonly string $domain,
        public readonly string $suspendedAtUtc,
        public readonly string $reason = 'past_due_expired',
    ) {}
}
