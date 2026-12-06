<?php

namespace App\DTOs;

readonly class CartItemDTO
{
    /**
     * @param array<string, string> $attributes
     */
    public function __construct(
        public int $variantId,
        public string $productName,
        public string $sku,
        public float $price,
        public int $quantity,
        public array $attributes = [],
        public ?string $addedAt = null
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'variant_id'   => $this->variantId,
            'product_name' => $this->productName,
            'sku'          => $this->sku,
            'price'        => $this->price,
            'quantity'     => $this->quantity,
            'attributes'   => $this->attributes,
            'added_at'     => $this->addedAt ?? now()->toIso8601String(),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            variantId: (int) $data['variant_id'],
            productName: (string) $data['product_name'],
            sku: (string) $data['sku'],
            price: (float) $data['price'],
            quantity: (int) $data['quantity'],
            attributes: (array) ($data['attributes'] ?? []),
            addedAt: isset($data['added_at']) ? (string) $data['added_at'] : null
        );
    }
}