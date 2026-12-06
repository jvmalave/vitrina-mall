<?php

declare(strict_types=1);

namespace App\DTOs;

final readonly class RateLimitConfig
{
    /**
     * @param int $maxRequests Número máximo de solicitudes permitidas en la ventana
     * @param int $windowSeconds Duración de la ventana de tiempo en segundos
     */
    public function __construct(
        public int $maxRequests,
        public int $windowSeconds = 60,
    ) {}
}