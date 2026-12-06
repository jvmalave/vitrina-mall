<?php

declare(strict_types=1);

namespace App\DTOs;

final readonly class RateLimitResult
{
    /**
     * @param bool $isAllowed Indica si la petición no ha excedido la cuota
     * @param int $limit Límite total configurado para la ventana
     * @param int $remaining Solicitudes restantes antes del bloqueo
     * @param int $retryAfterSeconds Segundos que debe esperar el cliente si fue bloqueado
     */
    public function __construct(
        public bool $isAllowed,
        public int $limit,
        public int $remaining,
        public int $retryAfterSeconds,
    ) {}
}