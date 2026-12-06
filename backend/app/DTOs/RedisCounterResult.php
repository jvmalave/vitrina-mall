<?php

declare(strict_types=1);

namespace App\DTOs;

final readonly class RedisCounterResult
{
    /**
     * @param int $count Número acumulado de solicitudes en la ventana activa
     * @param int $ttl Segundos restantes de vigencia de la ventana
     */
    public function __construct(
        public int $count,
        public int $ttl,
    ) {}
}