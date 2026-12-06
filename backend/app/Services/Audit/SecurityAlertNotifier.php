<?php

declare(strict_types=1);

namespace App\Services\Audit;

use Illuminate\Support\Facades\Log;

/**
 * Despachador de alertas críticas ante rupturas en la cadena criptográfica forense (RN-E03-02.2).
 */
final class SecurityAlertNotifier
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function dispatchSecurityBreachAlert(
        string $compromisedRecordId,
        string $timestamp,
        string $reason,
        array $metadata = [],
    ): void {
        Log::critical('SECURITY_BREACH: Ruptura detectada en la cadena criptográfica de audit.trail_logs (RN-E03-02.2).', array_merge([
            'compromised_record_id' => $compromisedRecordId,
            'compromised_timestamp' => $timestamp,
            'reason'                => $reason,
            'detected_at_utc'       => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
        ], $metadata));
    }
}
