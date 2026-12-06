<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\DTOs\RateLimitResult;
use App\Services\Security\RateLimiterService;
use App\Services\Security\RouteThresholdResolver;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RateLimitMiddleware
{
    public function __construct(
        private readonly RateLimiterService $rateLimiterService,
        private readonly RouteThresholdResolver $thresholdResolver,
    ) {}

    /**
     * Intercepta la petición HTTP y aplica la regulación de cuota por la tupla tenant:IP.
     *
     * @param Request $request
     * @param Closure(Request): Response $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        // 1. Resolver el UUID del inquilino (desde currentTenant o fallback a 'global')
        $tenantUuid = $this->resolveTenantUuid($request);
        $clientIp = $request->ip() ?? '127.0.0.1';

        // 2. Construir la clave compuesta según la regla RN-E03-03.1
        $rateLimitKey = "rate_limit:{$tenantUuid}:{$clientIp}";

        // 3. Determinar el umbral según la ruta (auth: 5 req/min, general: 60 req/min)
        $config = $this->thresholdResolver->resolveFor($request);

        // 4. Evaluar atómicamente la tasa de consumo en Redis
        $result = $this->rateLimiterService->attempt($rateLimitKey, $config);

        // 5. Manejo del caso de saturación (HTTP 429)
        if (! $result->isAllowed) {
            return new JsonResponse(
                data: [
                    'error' => 'Too Many Requests',
                    'message' => 'Límite de solicitudes por minuto excedido para esta tienda.',
                    'retry_after' => $result->retryAfterSeconds,
                ],
                status: Response::HTTP_TOO_MANY_REQUESTS,
                headers: $this->buildHeaders($result)
            );
        }

        // 6. Si es permitida, continuar por el pipeline de negocio e inyectar cabeceras estándar
        $response = $next($request);

        return $this->appendHeaders($response, $result);
    }

    /**
     * Resuelve el identificador único del tenant activo.
     */
    private function resolveTenantUuid(Request $request): string
    {
        if (app()->bound('currentTenant')) {
            $tenant = app('currentTenant');
            if (is_object($tenant) && isset($tenant->uuid)) {
                return (string) $tenant->uuid;
            }
        }

        if (app()->bound('current_tenant')) {
            $tenant = app('current_tenant');
            if (is_object($tenant) && isset($tenant->uuid)) {
                return (string) $tenant->uuid;
            }
        }

        $tenantAttr = $request->attributes->get('tenant');
        if (is_object($tenantAttr) && isset($tenantAttr->uuid)) {
            return (string) $tenantAttr->uuid;
        }

        return 'global';
    }

    /**
     * Construye las cabeceras HTTP de control de tasa según la regla RN-E03-03.2.
     *
     * @param RateLimitResult $result
     * @return array<string, string>
     */
    private function buildHeaders(RateLimitResult $result): array
    {
        $headers = [
            'X-RateLimit-Limit' => (string) $result->limit,
            'X-RateLimit-Remaining' => (string) $result->remaining,
        ];

        if (! $result->isAllowed && $result->retryAfterSeconds > 0) {
            $headers['Retry-After'] = (string) $result->retryAfterSeconds;
        }

        return $headers;
    }

    /**
     * Añade las cabeceras calculadas a la respuesta saliente.
     */
    private function appendHeaders(Response $response, RateLimitResult $result): Response
    {
        foreach ($this->buildHeaders($result) as $key => $value) {
            $response->headers->set($key, $value);
        }

        return $response;
    }
}