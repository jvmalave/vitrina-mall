<?php

namespace App\DTOs;

use App\DTOs\CartItemDTO;

readonly class CartSummaryDTO
{
    /**
     * @param list<CartItemDTO> $items
     */
    public function __construct(
        public string $cartToken,
        public int $totalItems,
        public float $subtotal,
        public array $items,
        public int $ttlRemainingSeconds
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'cart_token'            => $this->cartToken,
            'total_items'           => $this->totalItems,
            'subtotal'              => $this->subtotal,
            'items'                 => array_map(fn(CartItemDTO $item) => $item->toArray(), $this->items),
            'ttl_remaining_seconds' => $this->ttlRemainingSeconds,
        ];
    }
}
