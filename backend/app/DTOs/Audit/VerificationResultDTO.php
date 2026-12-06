<?php

declare(strict_types=1);

namespace App\DTOs\Audit;

/**
 * Resultado de la verificación secuencial de la cadena forense (CU-E03-02).
 */
final readonly class VerificationResultDTO
{
    public function __construct(
        public bool $isIntact,
        public int $totalVerified,
        public ?string $compromisedId = null,
        public ?string $compromisedTimestamp = null,
        public ?string $errorMessage = null,
    ) {}
}
