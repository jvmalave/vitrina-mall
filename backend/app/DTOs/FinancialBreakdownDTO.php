<?php

declare(strict_types=1);

namespace App\DTOs;

final class FinancialBreakdownDTO
{
    /**
     * @param string $originalSubtotal Subtotal original antes de descuentos
     * @param string $discountAmount Monto exacto deducido
     * @param string $taxableBase Base imponible calculada (subtotal - descuento)
     * @param string $taxAmount Monto de impuestos calculados
     * @param string $grandTotal Total neto a pagar
     * @param string $appliedCouponCode Código promocional aplicado
     * @param bool $isFreeShipping Determina si incluye flete gratuito
     */
    public function __construct(
        public readonly string $originalSubtotal,
        public readonly string $discountAmount,
        public readonly string $taxableBase,
        public readonly string $taxAmount,
        public readonly string $grandTotal,
        public readonly string $appliedCouponCode,
        public readonly bool $isFreeShipping = false
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'original_subtotal'    => $this->originalSubtotal,
            'discount_amount'      => $this->discountAmount,
            'taxable_base'         => $this->taxableBase,
            'tax_amount'           => $this->taxAmount,
            'grand_total'          => $this->grandTotal,
            'applied_coupon_code'  => $this->appliedCouponCode,
            'is_free_shipping'     => $this->isFreeShipping,
        ];
    }
}