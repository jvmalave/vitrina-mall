<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\StoreMetricsAggregationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class TenantDashboardController extends Controller
{
    public function __construct(
        private readonly StoreMetricsAggregationService $aggregationService,
    ) {}

    /**
     * Entrega las métricas agregadas financieras, rentabilidad por categoría y alertas de stock
     * filtradas por período temporal ('today' | 'week' | 'month' | 'all' | 'custom').
     */
    public function summary(Request $request): JsonResponse
    {
        $period = (string) $request->query('period', 'all');
        $from = $request->query('from') !== null ? (string) $request->query('from') : null;
        $to = $request->query('to') !== null ? (string) $request->query('to') : null;

        $metricsDTO = $this->aggregationService->aggregateMetrics($period, $from, $to);

        return response()->json([
            'success' => true,
            'data'    => $metricsDTO->toArray(),
        ], Response::HTTP_OK);
    }
}
