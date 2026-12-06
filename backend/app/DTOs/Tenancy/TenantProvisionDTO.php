<?php

declare(strict_types=1);

namespace App\DTOs\Tenancy;

/**
 * DTO de entrada validado para el aprovisionamiento bi-nivel de una tienda (CU-E02-01).
 */
final readonly class TenantProvisionDTO
{
    public function __construct(
        public int $communityId,
        public string $name,
        public string $subdomain,
        public string $ownerName,
        public string $ownerEmail,
        public string $ownerPassword,
        public ?string $taxId = null,
        public int $planLevel = 1,
        public ?string $whatsappPhone = null,
        public int $months = 1,
        public string $paymentMethod = 'Transferencia Bancaria / Pago Móvil',
        public ?string $paymentReference = null,
        public ?string $paymentNotes = null,
    ) {}
}
