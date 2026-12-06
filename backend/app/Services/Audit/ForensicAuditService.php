<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\DTOs\Audit\AuditEventDTO;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Servicio central de trazabilidad forense WORM (US-E03-01 & US-E03-02).
 * Persiste registros inmutables encadenados criptográficamente en audit.trail_logs.
 */
final class ForensicAuditService
{
    public function __construct(
        private readonly RequestContextResolver $contextResolver,
        private readonly ForensicHashChainService $hashChainService,
        private readonly CanonicalJsonSerializer $serializer,
    ) {}

    /**
     * Registra un evento forense dentro de la transacción activa (RN-E03-01.2).
     *
     * @param array<string, mixed> $beforeState
     * @param array<string, mixed> $afterState
     */
    public function recordEvent(
        string $action,
        string $entityType,
        string $entityId,
        array $beforeState = [],
        array $afterState = [],
        ?string $tenantId = null,
        ?string $userId = null,
    ): AuditEventDTO {
        $id = (string) Str::uuid7();
        $timestampUtc = CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.u\Z');

        $resolvedTenantId = $tenantId ?? $this->contextResolver->resolveTenantId();
        $resolvedUserId = $userId ?? $this->contextResolver->resolveUserId();

        $dto = new AuditEventDTO(
            id: $id,
            timestampUtc: $timestampUtc,
            tenantId: $resolvedTenantId && Str::isUuid($resolvedTenantId) ? $resolvedTenantId : null,
            userId: $resolvedUserId && Str::isUuid($resolvedUserId) ? $resolvedUserId : null,
            action: $action,
            entityType: $entityType,
            entityId: $entityId,
            ipAddress: $this->contextResolver->resolveIpAddress(),
            userAgent: $this->contextResolver->resolveUserAgent(),
            beforeState: $beforeState,
            afterState: $afterState,
        );

        $hashes = $this->hashChainService->generateHashesForEntry($dto);

        DB::table('audit.trail_logs')->insert([
            'id'            => $dto->id,
            'timestamp'     => $dto->timestampUtc,
            'tenant_id'     => $dto->tenantId,
            'user_id'       => $dto->userId,
            'action'        => $dto->action,
            'entity_type'   => $dto->entityType,
            'entity_id'     => $dto->entityId,
            'before_state'  => $this->serializer->serialize($dto->beforeState),
            'after_state'   => $this->serializer->serialize($dto->afterState),
            'ip_address'    => $dto->ipAddress,
            'user_agent'    => $dto->userAgent,
            'previous_hash' => $hashes->previousHash,
            'entry_hash'    => $hashes->entryHash,
            'created_at'    => $dto->timestampUtc,
        ]);

        return $dto;
    }
}
