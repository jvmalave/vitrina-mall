<?php

declare(strict_types=1);

namespace App\DTOs;

final readonly class LowStockAlertDTO
{
    /**
     * @param int $variantId Identificador único de la variante en el esquema tenant
     * @param string $sku Código de inventario de la variante
     * @param string $productName Nombre comercial del producto maestro
     * @param int $currentStock Nivel actual de existencias físicas disponibles
     * @param int $lowStockThreshold Umbral mínimo configurado para alertas
     * @param bool $isDepleted Indica si el stock ha llegado a cero absoluto
     */
    public function __construct(
        public int $variantId,
        public string $sku,
        public string $productName,
        public int $currentStock,
        public int $lowStockThreshold,
        public bool $isDepleted,
    ) {}

    /**
     * Serializa la instancia a un arreglo asociativo para respuestas JSON.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'variant_id' => $this->variantId,
            'sku' => $this->sku,
            'product_name' => $this->productName,
            'current_stock' => $this->currentStock,
            'low_stock_threshold' => $this->lowStockThreshold,
            'is_depleted' => $this->isDepleted,
        ];
    }
}