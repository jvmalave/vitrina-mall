<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Services\Commerce\Notifications\WhatsAppProviderFactory;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Registra los enlaces de contratos e interfaces en el contenedor IoC de Laravel (SOLID / DIP).
     */
    public function register(): void
    {
        $this->app->bind(
            \App\Services\AI\Contracts\AiProviderInterface::class,
            \App\Services\AI\Providers\GoogleGeminiProvider::class
        );
        $this->app->singleton(WhatsAppProviderFactory::class);

        $this->app->bind(
            WhatsAppProviderInterface::class,
            static fn ($app): WhatsAppProviderInterface => $app->make(WhatsAppProviderFactory::class)->make()
        );
    }

    /**
     * Inicializa los servicios de aplicación.
     * Nota arquitectónica: En Laravel 11, los Listeners en app/Listeners (OrderCreatedListener
     * y OrderPaidListener) son auto-descubiertos mediante reflexión por tipado de método handle().
     * No deben registrarse manualmente con Event::listen() para evitar ejecución duplicada.
     */
    public function boot(): void
    {
        //
    }
}
