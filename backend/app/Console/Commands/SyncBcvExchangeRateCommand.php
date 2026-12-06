<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Tenant\BcvExchangeRateService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Comando Artisan para sincronizar o establecer la Tasa Oficial del BCV (USD -> VES)
 * respetando la Fecha Valor bancaria venezolana.
 */
class SyncBcvExchangeRateCommand extends Command
{
    protected $signature = 'bcv:sync-rate
                            {--rate= : Tasa manual en Bs./USD (ej. 914.0218) en caso de contingencia}
                            {--operation-date= : Fecha de operación YYYY-MM-DD}
                            {--value-date= : Fecha valor bancaria YYYY-MM-DD}
                            {--source=BCV_OFFICIAL : Fuente del registro}';

    protected $description = 'Sincroniza la tasa oficial USD -> VES del BCV con soporte de Fecha Valor bancaria';

    public function handle(BcvExchangeRateService $bcvService): int
    {
        $manualRate = $this->option('rate');

        try {
            if (is_string($manualRate) && trim($manualRate) !== '') {
                $todayCaracas = Carbon::now(BcvExchangeRateService::CARACAS_TZ)->toDateString();
                $opDate = is_string($this->option('operation-date')) && trim($this->option('operation-date')) !== ''
                    ? trim($this->option('operation-date'))
                    : $todayCaracas;
                $valDate = is_string($this->option('value-date')) && trim($this->option('value-date')) !== ''
                    ? trim($this->option('value-date'))
                    : $todayCaracas;
                $source = is_string($this->option('source')) && trim($this->option('source')) !== ''
                    ? trim($this->option('source'))
                    : 'BCV_CLI_MANUAL';

                $result = $bcvService->upsertRate(
                    rateVes: $manualRate,
                    operationDate: $opDate,
                    valueDate: $valDate,
                    source: $source
                );

                $this->info(sprintf(
                    'Tasa Oficial BCV registrada manualmente: Bs. %s | Fecha Operación: %s | Fecha Valor: %s',
                    $result['rate_ves'],
                    $opDate,
                    $valDate
                ));

                return self::SUCCESS;
            }

            $result = $bcvService->syncFromOfficialBcv();
            $this->info(sprintf(
                'Tasa Oficial BCV sincronizada desde portal BCV: Bs. %s | Fecha Valor: %s',
                $result['rate_ves'],
                $result['value_date']
            ));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Error al sincronizar la tasa BCV: ' . $e->getMessage());

            return self::FAILURE;
        }
    }
}
