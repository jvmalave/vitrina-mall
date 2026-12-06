<?php

declare(strict_types=1);

namespace App\DTOs\Audit;

/**
 * DTO inmutable que representa un evento de trazabilidad forense antes de su sellado criptográfico.
 */
final readonly class AuditEventDTO
{
    /**
     * @param array<string, mixed> $beforeState
     * @param array<string, mixed> $afterState
     */
    public function __construct(
        public string $id,
        public string $timestampUtc,
        public ?string $tenantId,
        public ?string $userId,
        public string $action,
        public string $entityType,
        public string $entityId,
        public string $ipAddress,
        public string $userAgent,
        public array $beforeState,
        public array $afterState,
    ) {}

    /**
     * Estructura canónica empleada para el cálculo determinista del HMAC-SHA256 (RN-E03-02.1).
     *
     * @return array<string, mixed>
     */
    public function toCanonicalPayload(): array
    {
        return [
            'action'       => $this->action,
            'after_state'  => $this->afterState,
            'before_state' => $this->beforeState,
            'entity_id'    => $this->entityId,
            'entity_type'  => $this->entityType,
            'id'           => $this->id,
            'tenant_id'    => $this->tenantId,
            'timestamp'    => $this->timestampUtc,
            'user_id'      => $this->userId,
        ];
    }
}
