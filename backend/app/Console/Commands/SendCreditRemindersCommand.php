<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Commerce\CustomerAccountService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class SendCreditRemindersCommand extends Command
{
    protected $signature = 'credits:send-reminders';
    protected $description = 'Envía recordatorios diarios de vencimiento y mora de créditos en todos los comercios (1 día antes, el día del vencimiento y mora diaria).';

    public function handle(CustomerAccountService $accountService): int
    {
        $tenants = DB::table('tenancy.tenants')->get();
        $totalSent = 0;

        foreach ($tenants as $tenant) {
            $uuid = (string) $tenant->uuid;
            $schema = "tenant_{$uuid}";

            try {
                DB::statement("SET search_path TO \"{$schema}\", tenancy, public");
                app()->instance('current_tenant', $tenant);

                $sent = $accountService->processDueRemindersForCurrentSchema($uuid);
                $totalSent += $sent;

                if ($sent > 0) {
                    $this->info("[{$tenant->name}] Recordatorios enviados: {$sent}");
                }
            } catch (Throwable $e) {
                $this->error("Error procesando {$schema}: " . $e->getMessage());
            }
        }

        DB::statement('SET search_path TO tenancy, public');
        $this->info("Proceso finalizado. Total recordatorios enviados: {$totalSent}");

        return self::SUCCESS;
    }
}
