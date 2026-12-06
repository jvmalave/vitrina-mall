<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\SaaS;

use App\Http\Controllers\Controller;
use App\Services\Tenancy\SaaSMetricsAggregatorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Redis;

/**
 * Controlador delgado para el Dashboard Global de Métricas del Negocio SaaS (US-E02-03).
 * Implementa estrategia Cache-Aside en Redis con TTL de 300s garantizando latencia < 300ms (RN-E02-03.1).
 */
final class SaaSAnalyticsController extends Controller
{
    public const CACHE_KEY = 'saas:analytics:summary:today';
    private const CACHE_TTL_SECONDS = 300;

    public function __construct(
        private readonly SaaSMetricsAggregatorService $metricsService,
    ) {}

    public function summary(): JsonResponse
    {
        $cached = Redis::get(self::CACHE_KEY);

        if (is_string($cached) && $cached !== '') {
            /** @var array<string, mixed>|null $decoded */
            $decoded = json_decode($cached, true);
            if (is_array($decoded)) {
                return response()->json([
                    'status' => 'success',
                    'source' => 'cache',
                    'data'   => $decoded,
                ]);
            }
        }

        $dto = $this->metricsService->getConsolidatedMetrics();
        $payload = $dto->toArray();

        Redis::setex(
            self::CACHE_KEY,
            self::CACHE_TTL_SECONDS,
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE)
        );

        return response()->json([
            'status' => 'success',
            'source' => 'database',
            'data'   => $payload,
        ]);
    }
}
