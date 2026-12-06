<?php

declare(strict_types=1);

namespace App\Events;

use Carbon\CarbonImmutable;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Evento de integración asíncrono emitido tras la persistencia confirmada
 * de un producto y su matriz de variantes dentro del esquema transaccional del tenant.
 *
 * Se despacha hacia colas en Redis para actualizar las proyecciones CQRS del Mall Virtual
 * (mall.catalog_projections) manteniendo el aislamiento de esquemas y el soporte territorial bi-nivel.
 */
class ProductPublishedEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * Nombre de la cola dedicada para indexación y proyecciones en Redis.
     */
    public string $queue = 'indexing';

    /**
     * Instancia inmutable con la marca temporal exacta de emisión en UTC.
     */
    public string $publishedAt;

    /**
     * @param string $productId UUIDv7 del producto creado en el catálogo del comercio.
     * @param string $tenantUuid UUID del inquilino propietario del producto.
     * @param int|null $communityId Identificador relacional de la comunidad adscrita (Nivel 1).
     * @param string|null $communitySlug Slug de la comunidad (ej. "el-encantado").
     * @param array<int, string> $skus Lista de códigos SKU pertenecientes a las variantes del producto.
     */
    public function __construct(
        public readonly string $productId,
        public readonly string $tenantUuid,
        public readonly ?int $communityId = null,
        public readonly ?string $communitySlug = null,
        public readonly array $skus = []
    ) {
        $this->publishedAt = CarbonImmutable::now('UTC')->toIso8601String();
    }
}