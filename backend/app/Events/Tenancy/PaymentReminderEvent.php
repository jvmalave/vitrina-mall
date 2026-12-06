<?php

declare(strict_types=1);

namespace App\Events\Tenancy;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Evento preventivo disparado cuando una suscripción está en past_due pero aún dentro
 * de su período de gracia vigente (NOW() <= grace_period_ends_at) (CU-E02-02 Flujo 2a).
 */
final class PaymentReminderEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly string $tenantUuid,
        public readonly string $domain,
        public readonly string $gracePeriodEndsAtUtc,
    ) {}
}
