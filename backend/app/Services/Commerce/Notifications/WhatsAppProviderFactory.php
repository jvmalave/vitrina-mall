<?php

declare(strict_types=1);

namespace App\Services\Commerce\Notifications;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Services\Commerce\Notifications\Drivers\EvolutionApiWhatsAppDriver;
use App\Services\Commerce\Notifications\Drivers\MetaCloudWhatsAppDriver;
use InvalidArgumentException;

/**
 * Factoría responsable de instanciar la estrategia de mensajería WhatsApp
 * configurada en WHATSAPP_DRIVER ('evolution' | 'meta').
 */
final class WhatsAppProviderFactory
{
    public function make(?string $driver = null): WhatsAppProviderInterface
    {
        $selectedDriver = strtolower(trim($driver ?? (string) config('services.whatsapp.driver', 'evolution')));

        return match ($selectedDriver) {
            'evolution' => app(EvolutionApiWhatsAppDriver::class),
            'meta' => app(MetaCloudWhatsAppDriver::class),
            default => throw new InvalidArgumentException(
                sprintf('Driver de WhatsApp no soportado: [%s]. Valores válidos: evolution, meta.', $selectedDriver)
            ),
        };
    }
}
