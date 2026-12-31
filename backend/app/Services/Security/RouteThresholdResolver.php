<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\DTOs\RateLimitConfig;
use Illuminate\Http\Request;

class RouteThresholdResolver
{
    /**
     * Resuelve la configuración de cuota según la ruta HTTP solicitada.
     *
     * Rutas de autenticación (POST /auth/login): 5 req/min.
     * Rutas comerciales y catálogo general: 60 req/min.
     *
     * @param Request $request
     * @return RateLimitConfig
     */
    public function resolveFor(Request $request): RateLimitConfig
    {
        $path = $request->path();

        // Rutas críticas de autenticación (protección contra fuerza bruta de contraseñas)
        if ($request->isMethod('POST') && (str_contains($path, 'auth/login') || str_contains($path, 'auth/register'))) {
            return new RateLimitConfig(maxRequests: 5, windowSeconds: 60);
        }

        // Cuota antispam dedicada para envío de preguntas en fichas de productos (5 req/min por tenant:IP)
        if ($request->isMethod('POST') && preg_match('#^api/v1/products/[^/]+/questions$#', $path) === 1) {
            return new RateLimitConfig(maxRequests: 5, windowSeconds: 60);
        }

        // Cuota general para catálogo, inventario y consultas comerciales
        return new RateLimitConfig(maxRequests: 60, windowSeconds: 60);
    }
}