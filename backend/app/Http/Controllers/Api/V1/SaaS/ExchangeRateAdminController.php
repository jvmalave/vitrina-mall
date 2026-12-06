<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\SaaS;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaaS\StoreManualExchangeRateRequest;
use App\Services\Tenant\BcvExchangeRateService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Controlador de Gobernanza Cambiaria (SuperAdmin).
 * Permite monitorear el estado del escaneo BCV, visualizar alertas de fallo
 * y registrar tasas manuales de contingencia con trazabilidad forense WORM.
 */
class ExchangeRateAdminController extends Controller
{
    public function __construct(
        private readonly BcvExchangeRateService $bcvService
    ) {}

    /**
     * Retorna la tasa vigente, alerta activa de fallo (si existe) e historial reciente.
     */
    public function status(): JsonResponse
    {
        $currentRate = $this->bcvService->getCurrentRate();
        $activeAlert = $this->bcvService->getActiveSyncAlert();
        $recentRates = $this->bcvService->getRecentRates(7);

        $formattedAlert = null;
        if ($activeAlert !== null) {
            $formattedAlert = [
                'id' => (int) $activeAlert->id,
                'status' => (string) $activeAlert->status,
                'error_message' => (string) $activeAlert->error_message,
                'whatsapp_notified' => (bool) $activeAlert->whatsapp_notified,
                'created_at_caracas' => Carbon::parse((string) $activeAlert->created_at)
                    ->setTimezone(BcvExchangeRateService::CARACAS_TZ)
                    ->format('Y-m-d H:i:s'),
            ];
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'current_rate' => $currentRate,
                'active_alert' => $formattedAlert,
                'recent_rates' => $recentRates,
            ],
        ]);
    }

    /**
     * Registra una tasa manual de contingencia, resuelve alertas pendientes
     * e invalida la caché en Redis.
     */
    public function storeManual(StoreManualExchangeRateRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $userId = is_string($request->attributes->get('auth_user_id'))
            ? $request->attributes->get('auth_user_id')
            : null;

        $updatedRate = $this->bcvService->upsertRate(
            rateVes: (string) $validated['rate_ves'],
            operationDate: (string) $validated['operation_date'],
            valueDate: (string) $validated['value_date'],
            source: 'BCV_SUPERADMIN_MANUAL',
            userId: $userId
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Tasa oficial BCV registrada manualmente y alerta de contingencia resuelta.',
            'data' => [
                'current_rate' => $updatedRate,
                'active_alert' => null,
                'recent_rates' => $this->bcvService->getRecentRates(7),
            ],
        ], 201);
    }

    /**
     * Permite disparar manualmente un intento de escaneo automático desde el portal SuperAdmin.
     */
    public function triggerSync(Request $request): JsonResponse
    {
        $userId = is_string($request->attributes->get('auth_user_id'))
            ? $request->attributes->get('auth_user_id')
            : null;

        try {
            $syncedRate = $this->bcvService->syncFromOfficialBcv($userId);

            return response()->json([
                'status' => 'success',
                'message' => 'Sincronización automática con el portal BCV completada exitosamente.',
                'data' => [
                    'current_rate' => $syncedRate,
                    'active_alert' => null,
                    'recent_rates' => $this->bcvService->getRecentRates(7),
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Fallo en el escaneo automático del BCV: ' . $e->getMessage(),
                'data' => [
                    'current_rate' => $this->bcvService->getCurrentRate(),
                    'active_alert' => $this->bcvService->getActiveSyncAlert(),
                ],
            ], 502);
        }
    }
}
