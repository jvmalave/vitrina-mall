<?php

declare(strict_types=1);

namespace App\DTOs\Tenancy;

/**
 * Resultado inmutable emitido tras aprovisionar exitosamente un inquilino (CU-E02-01).
 */
final readonly class ProvisionedResultDTO
{
    public function __construct(
        public int $tenantId,
        public string $tenantUuid,
        public int $communityId,
        public string $communitySlug,
        public string $name,
        public string $slug,
        public string $domain,
        public string $schemaName,
        public string $status,
        public string $ownerEmail,
        public int $planLevel,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'tenant_id'      => $this->tenantId,
            'tenant_uuid'    => $this->tenantUuid,
            'community_id'   => $this->communityId,
            'community_slug' => $this->communitySlug,
            'name'           => $this->name,
            'slug'           => $this->slug,
            'domain'         => $this->domain,
            'schema_name'    => $this->schemaName,
            'status'         => $this->status,
            'owner_email'    => $this->ownerEmail,
            'plan_level'     => $this->planLevel,
        ];
    }
}
