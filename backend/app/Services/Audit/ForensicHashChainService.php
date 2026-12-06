<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\DTOs\Audit\AuditEventDTO;
use App\DTOs\Audit\HashPairDTO;
use App\DTOs\Audit\VerificationResultDTO;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Motor criptográfico de encadenamiento (Hash Chaining) y verificación de integridad
 * para la bitácora inmutable audit.trail_logs (US-E03-02).
 */
final class ForensicHashChainService
{
    public const GENESIS_SEED = '0000000000000000000000000000000000000000000000000000000000000000';

    public function __construct(
        private readonly CanonicalJsonSerializer $serializer,
    ) {}

    /**
     * Obtiene el último entry_hash con bloqueo exclusivo FOR UPDATE (o la semilla génesis
     * si es el primer registro) y computa el HMAC-SHA256 del nuevo eslabón.
     */
    public function generateHashesForEntry(AuditEventDTO $dto): HashPairDTO
    {
        $lastRow = DB::selectOne('SELECT entry_hash FROM audit.trail_logs ORDER BY id DESC LIMIT 1 FOR UPDATE');

        $previousHash = $lastRow !== null && isset($lastRow->entry_hash)
            ? trim((string) $lastRow->entry_hash)
            : self::GENESIS_SEED;

        $canonicalPayload = $this->serializer->serialize($dto->toCanonicalPayload());
        $entryHash = $this->computeHmac($previousHash . $canonicalPayload);

        return new HashPairDTO(
            previousHash: $previousHash,
            entryHash: $entryHash,
        );
    }

    /**
     * Recorre secuencialmente audit.trail_logs (ORDER BY id ASC) verificando cada eslabón
     * contra su predecesor y contra la firma HMAC-SHA256 recalculada (RN-E03-02.2).
     */
    public function verifyChainIntegrity(): VerificationResultDTO
    {
        $rows = DB::select('SELECT * FROM audit.trail_logs ORDER BY id ASC');

        $expectedPreviousHash = self::GENESIS_SEED;
        $verifiedCount = 0;

        foreach ($rows as $row) {
            $rowId = (string) $row->id;
            $timestampUtc = CarbonImmutable::parse((string) $row->timestamp)->utc()->format('Y-m-d\TH:i:s.u\Z');
            $actualPreviousHash = trim((string) $row->previous_hash);
            $actualEntryHash = trim((string) $row->entry_hash);

            /** @var array<string, mixed> $beforeState */
            $beforeState = json_decode((string) $row->before_state, true) ?? [];
            /** @var array<string, mixed> $afterState */
            $afterState = json_decode((string) $row->after_state, true) ?? [];

            $dto = new AuditEventDTO(
                id: $rowId,
                timestampUtc: $timestampUtc,
                tenantId: $row->tenant_id !== null ? (string) $row->tenant_id : null,
                userId: $row->user_id !== null ? (string) $row->user_id : null,
                action: (string) $row->action,
                entityType: (string) $row->entity_type,
                entityId: (string) $row->entity_id,
                ipAddress: (string) $row->ip_address,
                userAgent: (string) $row->user_agent,
                beforeState: $beforeState,
                afterState: $afterState,
            );

            // 1. Validar que previous_hash coincida con el entry_hash de la fila anterior (detección de borrado intermedio)
            if (! hash_equals($expectedPreviousHash, $actualPreviousHash)) {
                return new VerificationResultDTO(
                    isIntact: false,
                    totalVerified: $verifiedCount,
                    compromisedId: $rowId,
                    compromisedTimestamp: $timestampUtc,
                    errorMessage: sprintf(
                        'Ruptura de eslabón previo (previous_hash mismatch) en el registro [%s]. Esperado: %s, Encontrado: %s',
                        $rowId,
                        $expectedPreviousHash,
                        $actualPreviousHash
                    ),
                );
            }

            // 2. Recalcular el HMAC-SHA256 sobre el payload canónico actual (detección de adulteración de datos)
            $canonicalPayload = $this->serializer->serialize($dto->toCanonicalPayload());
            $recalculatedHash = $this->computeHmac($actualPreviousHash . $canonicalPayload);

            if (! hash_equals($recalculatedHash, $actualEntryHash)) {
                return new VerificationResultDTO(
                    isIntact: false,
                    totalVerified: $verifiedCount,
                    compromisedId: $rowId,
                    compromisedTimestamp: $timestampUtc,
                    errorMessage: sprintf(
                        'Adulteración de carga útil detectada (entry_hash mismatch) en el registro [%s].',
                        $rowId
                    ),
                );
            }

            $expectedPreviousHash = $actualEntryHash;
            $verifiedCount++;
        }

        return new VerificationResultDTO(
            isIntact: true,
            totalVerified: $verifiedCount,
        );
    }

    private function computeHmac(string $data): string
    {
        $secretKey = (string) config('app.audit_hmac_key', env('AUDIT_HMAC_KEY', config('app.key', 'vitrina-mall-forensic-key-2026')));

        return hash_hmac('sha256', $data, $secretKey);
    }
}
