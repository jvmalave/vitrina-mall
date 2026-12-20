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
        public string $taxRate = '16.00',
        public ?string $addedAt = null,
        public ?string $imageUrl = null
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
            'tax_rate'     => (float) $this->taxRate,
            'added_at'     => $this->addedAt ?? now()->toIso8601String(),
            'image_url'    => $this->imageUrl,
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
            taxRate: isset($data['tax_rate']) ? number_format((float) $data['tax_rate'], 2, '.', '') : '16.00',
            addedAt: isset($data['added_at']) ? (string) $data['added_at'] : null,
            imageUrl: isset($data['image_url']) ? (string) $data['image_url'] : null
        );
    }
}