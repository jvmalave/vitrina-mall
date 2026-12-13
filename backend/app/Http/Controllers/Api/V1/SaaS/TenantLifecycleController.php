<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\SaaS;

use App\Http\Controllers\Controller;
use App\Services\Tenancy\TenantLifecycleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Controlador delgado para la gestión de planes de suscripción, suspensión por morosidad
 * y reactivación inmediata de tiendas (US-E02-02).
 */
final class TenantLifecycleController extends Controller
{
    public function __construct(
        private readonly TenantLifecycleService $lifecycleService,
    ) {}

    /**
     * Retorna el catálogo de planes SaaS disponibles en tenancy.plans.
     */
    public function plans(): JsonResponse
    {
        $plans = DB::table('tenancy.plans')
            ->where('is_active', true)
            ->orderBy('level')
            ->get();

        return response()->json([
            'status' => 'success',
            'data'   => $plans,
        ]);
    }

    /**
     * Suspende un inquilino y bloquea inmediatamente su resolución en Redis (POST /api/v1/saas/tenants/{id}/suspend).
     */
    public function suspend(Request $request, int $id): JsonResponse
    {
        $reason = (string) $request->input('reason', 'manual_superadmin_suspension');

        try {
            $result = $this->lifecycleService->suspendTenant($id, $reason);

            return response()->json([
                'status' => 'success',
                'data'   => $result,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        }
    }

    /**
     * Reactiva un inquilino y su suscripción tras conciliación de pago (POST /api/v1/saas/tenants/{id}/reactivate).
     */
    public function reactivate(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'plan_level'             => ['nullable', 'integer', 'in:0,1,2,3'],
            'current_period_ends_at' => ['nullable', 'date'],
        ]);

        try {
            $result = $this->lifecycleService->reactivateTenant(
                tenantId: $id,
                planLevel: isset($validated['plan_level']) ? (int) $validated['plan_level'] : null,
                newPeriodEndUtc: isset($validated['current_period_ends_at']) ? (string) $validated['current_period_ends_at'] : null,
            );

            return response()->json([
                'status' => 'success',
                'data'   => $result,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        }
    }

    public function updateSubscription(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'plan_level'        => ['required', 'integer', 'in:0,1,2,3'],
            'months'            => ['required', 'integer', 'min:1', 'max:24'],
            'payment_reference' => ['required', 'string', 'min:4', 'max:100'],
            'payment_method'    => ['required', 'string', 'max:60'],
            'notes'             => ['nullable', 'string', 'max:300'],
        ]);

        try {
            $result = $this->lifecycleService->updateSubscriptionPlan(
                tenantId: $id,
                planLevel: (int) $validated['plan_level'],
                months: (int) $validated['months'],
                paymentReference: trim((string) $validated['payment_reference']),
                paymentMethod: trim((string) $validated['payment_method']),
                notes: isset($validated['notes']) ? trim((string) $validated['notes']) : null,
            );

            return response()->json([
                'status'  => 'success',
                'message' => "Suscripción actualizada a {$result[\x27plan_name\x27]} (Ref: {$result[\x27payment_reference\x27]}).",
                'data'    => $result,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
