<?php

declare(strict_types=1);

namespace App\DTOs\Audit;

/**
 * Par criptográfico resultante del encadenamiento HMAC-SHA256 (US-E03-02).
 */
final readonly class HashPairDTO
{
    public function __construct(
        public string $previousHash,
        public string $entryHash,
    ) {}
}
