<?php

declare(strict_types=1);

namespace App\Console\Commands\Tenancy;

use App\Services\Tenancy\TenantLifecycleService;
use Illuminate\Console\Command;

/**
 * Tarea programada que verifica el estado de las suscripciones SaaS, emite recordatorios
 * en período de gracia y suspende tiendas morosas cuyo plazo expiró (US-E02-02).
 */
final class CheckSubscriptionsLifecycleCommand extends Command
{
    protected $signature = 'subscriptions:check-lifecycle';

    protected $description = 'Evalúa suscripciones past_due y suspende tiendas con período de gracia expirado (CU-E02-02)';

    public function handle(TenantLifecycleService $lifecycleService): int
    {
        $summary = $lifecycleService->processOverdueSubscriptions();

        $this->info(sprintf(
            'Ciclo de vida verificado: %d tiendas suspendidas, %d avisos de período de gracia despachados.',
            $summary['suspended_count'],
            $summary['reminded_count']
        ));

        return self::SUCCESS;
    }
}
