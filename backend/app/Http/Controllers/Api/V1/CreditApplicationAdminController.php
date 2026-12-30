<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Commerce\CreditApplicationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CreditApplicationAdminController extends Controller
{
    public function __construct(
        private readonly CreditApplicationService $creditService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', 'all');

        return response()->json([
            'status' => 'success',
            'data'   => $this->creditService->listApplications($status),
        ]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'initial_percent'        => ['required', 'integer', 'min:0', 'max:90'],
            'installments_count'     => ['required', 'integer', 'min:1', 'max:12'],
            'add_to_trusted_list'    => ['nullable', 'boolean'],
            'credit_limit'           => ['nullable', 'numeric', 'min:0'],
            'custom_initial_percent' => ['nullable', 'integer', 'min:0', 'max:90'],
        ]);

        $actorId = (string) ($request->user()?->id ?? '');
        $order = $this->creditService->approveApplication($id, $validated, $actorId);

        return response()->json([
            'status'  => 'success',
            'message' => 'Solicitud de crédito aprobada correctamente.',
            'data'    => $order,
        ]);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $actorId = (string) ($request->user()?->id ?? '');
        $order = $this->creditService->rejectApplication($id, $validated['reason'], $actorId);

        return response()->json([
            'status'  => 'success',
            'message' => 'Solicitud de crédito rechazada.',
            'data'    => $order,
        ]);
    }
}
