<?php

namespace App\DTOs;

readonly class VariantStockDTO
{
    /**
     * @param array<string, string> $attributes
     */
    public function __construct(
        public int $variantId,
        public string $productName,
        public string $sku,
        public float $price,
        public int $stock,
        public array $attributes = [],
        public bool $isAvailable = true,
        public string $taxRate = '16.00'
    ) {}

    /**
     * Comprueba si las existencias en bodega cubren la cantidad requerida (RN-E06-03.2).
     */
    public function hasSufficientStock(int $requestedQuantity): bool
    {
        return $this->stock >= $requestedQuantity;
    }
}