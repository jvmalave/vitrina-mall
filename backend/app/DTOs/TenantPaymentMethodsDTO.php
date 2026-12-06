<?php

declare(strict_types=1);

namespace App\DTOs;

readonly class TenantPaymentMethodsDTO
{
    /**
     * @param string $paymentTier 'single' | 'pro'
     * @param array<int, array{id: string, name: string, type: string}> $availableMethods
     * @param string $defaultMethod
     */
    public function __construct(
        public string $paymentTier,
        public array $availableMethods,
        public string $defaultMethod = 'pago_movil'
    ) {}

    public function toArray(): array
    {
        return [
            'payment_tier'      => $this->paymentTier,
            'available_methods' => $this->availableMethods,
            'default_method'    => $this->defaultMethod,
        ];
    }
}