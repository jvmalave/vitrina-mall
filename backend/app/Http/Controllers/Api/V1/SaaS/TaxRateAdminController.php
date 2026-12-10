<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\SaaS;

use App\Http\Controllers\Controller;
use App\Services\SaaS\TaxGovernanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Controlador de Gobernanza Tributaria (SuperAdmin).
 * Permite administrar las alícuotas vigentes del IVA (crear, modificar porcentaje,
 * propagar reformas legales y activar/desactivar alícuotas derogadas).
 */
class TaxRateAdminController extends Controller
{
    public function __construct(
        private readonly TaxGovernanceService $taxGovernance
    ) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data'   => [
                'tax_rates'    => $this->taxGovernance->listAll(),
                'default_rate' => $this->taxGovernance->getDefaultRate(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code'           => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name'           => ['required', 'string', 'max:100'],
            'rate'           => ['required', 'numeric', 'min:0', 'max:100'],
            'is_default'     => ['nullable', 'boolean'],
            'effective_from' => ['nullable', 'date'],
        ]);

        $userId = is_string($request->attributes->get('auth_user_id'))
            ? $request->attributes->get('auth_user_id')
            : null;

        $created = $this->taxGovernance->createRate($validated, $userId);

        return response()->json([
            'status'  => 'success',
            'message' => 'Alícuota tributaria creada y publicada exitosamente.',
            'data'    => $created,
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'name'                 => ['sometimes', 'string', 'max:100'],
            'rate'                 => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'is_default'           => ['sometimes', 'boolean'],
            'effective_from'       => ['sometimes', 'date'],
            'propagate_to_tenants' => ['nullable', 'boolean'],
        ]);

        $userId = is_string($request->attributes->get('auth_user_id'))
            ? $request->attributes->get('auth_user_id')
            : null;

        $propagate = (bool) ($validated['propagate_to_tenants'] ?? false);
        $updated = $this->taxGovernance->updateRate($id, $validated, $propagate, $userId);

        return response()->json([
            'status'  => 'success',
            'message' => 'Alícuota tributaria actualizada exitosamente.',
            'data'    => $updated,
        ]);
    }

    public function toggleStatus(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $userId = is_string($request->attributes->get('auth_user_id'))
            ? $request->attributes->get('auth_user_id')
            : null;

        $updated = $this->taxGovernance->toggleStatus($id, (bool) $validated['is_active'], $userId);

        return response()->json([
            'status'  => 'success',
            'message' => $updated['is_active']
                ? 'Alícuota reactivada exitosamente.'
                : 'Alícuota derogada/desactivada exitosamente.',
            'data'    => $updated,
        ]);
    }
}
