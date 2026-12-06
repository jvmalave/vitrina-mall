<?php

declare(strict_types=1);

namespace App\DTOs;

readonly class PaymentSessionDTO
{
    public function __construct(
        public string $paymentTier,
        public string $paymentMethod,
        public ?string $paymentIntentId = null,
        public ?string $clientSecret = null,
        public ?string $redirectUrl = null,
        public array $metadata = []
    ) {}

    public function toArray(): array
    {
        return [
            'payment_tier'      => $this->paymentTier,
            'payment_method'    => $this->paymentMethod,
            'payment_intent_id' => $this->paymentIntentId,
            'client_secret'     => $this->clientSecret,
            'redirect_url'      => $this->redirectUrl,
            'metadata'          => $this->metadata,
        ];
    }
}