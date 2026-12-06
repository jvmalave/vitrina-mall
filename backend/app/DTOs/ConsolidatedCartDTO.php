<?php

declare(strict_types=1);

namespace App\DTOs;

use App\DTOs\CartItemDTO;

readonly class ConsolidatedCartDTO
{
    /**
     * @param list<CartItemDTO> $items
     * @param list<string> $stockWarnings
     */
    public function __construct(
        public string $userId,
        public int $totalItems,
        public float $subtotal,
        public array $items,
        public array $stockWarnings = []
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'user_id'       => $this->userId,
            'total_items'   => $this->totalItems,
            'subtotal'      => $this->subtotal,
            'items'         => array_map(fn(CartItemDTO $item) => $item->toArray(), $this->items),
            'stock_warnings' => $this->stockWarnings,
        ];
    }
}