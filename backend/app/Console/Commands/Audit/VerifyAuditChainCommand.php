<?php

declare(strict_types=1);

namespace App\Console\Commands\Audit;

use App\Services\Audit\ForensicHashChainService;
use App\Services\Audit\SecurityAlertNotifier;
use Illuminate\Console\Command;

/**
 * Comando de inspección forense para certificar la integridad matemática de la cadena
 * criptográfica en audit.trail_logs (US-E03-02 / RN-E03-02.2).
 */
final class VerifyAuditChainCommand extends Command
{
    protected $signature = 'audit:verify-chain';

    protected $description = 'Verifica secuencialmente la cadena criptográfica HMAC-SHA256 de audit.trail_logs (WORM)';

    public function handle(
        ForensicHashChainService $chainService,
        SecurityAlertNotifier $notifier,
    ): int {
        $result = $chainService->verifyChainIntegrity();

        if (! $result->isIntact) {
            $notifier->dispatchSecurityBreachAlert(
                compromisedRecordId: (string) $result->compromisedId,
                timestamp: (string) $result->compromisedTimestamp,
                reason: (string) $result->errorMessage,
            );

            $this->error(sprintf(
                '[INTEGRITY_COMPROMISED] Ruptura criptográfica detectada en el registro ID: %s (%s). Detalle: %s',
                $result->compromisedId,
                $result->compromisedTimestamp,
                $result->errorMessage
            ));

            return self::FAILURE;
        }

        $this->info(sprintf(
            '[INTEGRITY_CONFIRMED: 100%% Intacta] Se verificaron %d eslabones criptográficos sin anomalías.',
            $result->totalVerified
        ));

        return self::SUCCESS;
    }
}
