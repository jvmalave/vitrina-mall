<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Commerce\OrderSettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Controlador Delgado Administrativo de Órdenes (US-E08-02).
 * Sin consultas directas a Eloquent ni bases de datos.
 */
class OrderAdminController extends Controller
{
    public function __construct(
        private readonly OrderSettlementService $settlementService
    ) {}

    /**
     * Consulta paginada de órdenes del comercio para el panel de administración.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = (int) $request->query('per_page', '20');
        $status = (string) $request->query('status', '');

        $orders = $this->settlementService->getPaginatedOrders($perPage, $status);

        return response()->json([
            'status' => 'success',
            'data'   => $orders->items(),
            'meta'   => [
                'current_page' => $orders->currentPage(),
                'last_page'    => $orders->lastPage(),
                'per_page'     => $orders->perPage(),
                'total'        => $orders->total(),
            ],
        ], Response::HTTP_OK);
    }

    /**
     * Muestra el detalle exhaustivo de una orden delegando al servicio de dominio.
     */
    public function show(int|string $id): JsonResponse
    {
        $result = $this->settlementService->getOrderDetail($id);

        if (! $result['found']) {
            return response()->json([
                'status'  => 'error',
                'message' => $result['error'],
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'status' => 'success',
            'data'   => $result['data'],
        ], Response::HTTP_OK);
    }

    /**
     * Transmite de forma segura el archivo del comprobante bancario privado.
     */
    public function receipt(int|string $id): BinaryFileResponse|JsonResponse
    {
        $fileData = $this->settlementService->getOrderReceiptFile($id);

        if (! $fileData['found']) {
            return response()->json([
                'status'  => 'error',
                'message' => $fileData['error'],
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->file($fileData['path'], [
            'Content-Type'        => $fileData['mime_type'],
            'Content-Disposition' => 'inline; filename="' . $fileData['filename'] . '"',
            'Cache-Control'       => 'private, no-cache, no-store, must-revalidate',
        ]);
    }

    /**
     * Acción operativa para aprobar o rechazar manualmente una orden con Pago Móvil.
     */
    public function verifyPayment(int|string $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'string', 'in:approve,reject'],
            'notes'  => ['nullable', 'string', 'max:500'],
        ]);

        $action = $validated['action'];
        $actorId = (string) ($request->user() ? $request->user()->getAuthIdentifier() : 'tenant-admin-operator');
        $tenantUuid = (string) (app()->bound('current_tenant_uuid') ? app('current_tenant_uuid') : 'tenant-current');

        if ($action === 'approve') {
            $result = $this->settlementService->approveManualPayment($tenantUuid, $id, $actorId);

            if (! $result['success']) {
                return response()->json([
                    'status'  => 'error',
                    'message' => $result['error'] ?? 'No fue posible aprobar el pago.',
                ], $result['status_code']);
            }

            return response()->json([
                'status'  => 'success',
                'message' => "La orden #{$id} ha sido verificada y liquidada con éxito.",
                'data'    => ['order_id' => $id, 'status' => 'paid'],
            ], Response::HTTP_OK);
        }

        $result = $this->settlementService->rejectManualPayment($id, $validated['notes'] ?? null);

        if (! $result['success']) {
            return response()->json([
                'status'  => 'error',
                'message' => $result['message'],
            ], $result['status_code']);
        }

        return response()->json([
            'status'  => 'success',
            'message' => "La orden #{$id} ha sido rechazada.",
            'data'    => $result['data'],
        ], Response::HTTP_OK);
    }
}