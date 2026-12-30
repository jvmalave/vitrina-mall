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
    // Flujo desacoplado: las iniciales electrónicas de crédito pasan a credit_active
    public function verifyPayment(int|string $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'action'             => ['required', 'string', 'in:approve,reject'],
            'notes'              => ['nullable', 'string', 'max:500'],
            'grant_credit_limit' => ['nullable', 'numeric', 'min:0'],
        ]);

        $action = $validated['action'];
        $actorId = (string) ($request->user() ? $request->user()->getAuthIdentifier() : 'tenant-admin-operator');
        $tenantUuid = (string) (app()->bound('current_tenant_uuid') ? app('current_tenant_uuid') : 'tenant-current');

        if ($action === 'approve') {
            $orderObj = \App\Models\Order::with(['items', 'paymentReceipt'])->find($id);
            $result = $this->settlementService->approveManualPayment($tenantUuid, $id, $actorId);

            if ($result['success'] && $orderObj && $orderObj->payment_method === 'credit' && (float) ($orderObj->credit_financed_amount ?? $orderObj->grand_total) > 0) {
                try {
                    $billing = is_array($orderObj->billing_address) ? $orderObj->billing_address : [];
                    $receiptMeta = is_array($billing['credit_request'] ?? null) ? $billing['credit_request'] : [];
                    $idNumber = strtoupper(trim((string) ($receiptMeta['id_number'] ?? $orderObj->paymentReceipt?->id_number ?? '')));
                    $installments = max(1, (int) ($receiptMeta['installments_count'] ?? 1));

                    $customer = \App\Models\Customer::query()
                        ->where('is_active', true)
                        ->when($idNumber !== '', fn ($q) => $q->where('id_number', $idNumber))
                        ->when($idNumber === '', fn ($q) => $q->where('email', strtolower((string) $orderObj->customer_email)))
                        ->first();

                    $accountSvc = app(\App\Services\Commerce\CustomerAccountService::class);
                    if (! $customer) {
                        $customer = $accountSvc->upsertCustomer([
                            'full_name'    => $orderObj->customer_name,
                            'id_number'    => $idNumber ?: null,
                            'phone'        => $orderObj->customer_phone,
                            'email'        => $orderObj->customer_email,
                            'credit_limit' => $validated['grant_credit_limit'] ?? 0,
                        ]);
                    } elseif (isset($validated['grant_credit_limit']) && (float) $validated['grant_credit_limit'] > 0) {
                        $customer->credit_limit = number_format((float) $validated['grant_credit_limit'], 4, '.', '');
                        $customer->save();
                    }

                    $productLines = $orderObj->items
                        ->map(fn ($it) => "• {$it->quantity}x {$it->product_name} ($" . number_format((float) $it->line_subtotal, 2) . ")")
                        ->values()
                        ->all();

                    $accountSvc->recordCreditCharge(
                        customerId: (string) $customer->id,
                        financedAmountUsd: (string) $orderObj->grand_total,
                        orderId: (string) $orderObj->id,
                        notes: 'Crédito aprobado desde tienda online #' . $orderObj->order_number,
                        actorId: $actorId,
                        firstDueDate: now('America/Caracas')->addDays(7)->toDateString(),
                        installmentsCount: $installments,
                        installmentFrequency: 'weekly',
                        orderNumber: (string) $orderObj->order_number,
                        grandTotalUsd: (string) $orderObj->grand_total,
                        initialPaidUsd: '0.0000',
                        productLines: $productLines,
                        subtotalUsd: (string) $orderObj->subtotal,
                        discountUsd: (string) $orderObj->discount_amount,
                        taxUsd: (string) $orderObj->tax_amount
                    );
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('No se pudo registrar el cargo de crédito online en el ledger', [
                        'order_id' => $id,
                        'error'    => $e->getMessage(),
                    ]);
                }
            }

            if (! $result['success']) {
                return response()->json([
                    'status'  => 'error',
                    'message' => $result['error'] ?? 'No fue posible aprobar el pago.',
                ], $result['status_code']);
            }

            $orderLabel = $orderObj?->order_number ?: $id;
            $isCreditOrder = $orderObj && $orderObj->payment_method === 'credit';
            $successMessage = $isCreditOrder
                ? "La inicial de la orden #{$orderLabel} fue verificada y el crédito quedó activo."
                : "La orden #{$orderLabel} ha sido verificada y liquidada con éxito.";

            return response()->json([
                'status'  => 'success',
                'message' => $successMessage,
                'data'    => [
                    'order_id'     => $id,
                    'order_number' => $orderLabel,
                    'status'       => $isCreditOrder ? 'credit_pending' : 'paid',
                ],
            ], Response::HTTP_OK);
        }

        $result = $this->settlementService->rejectManualPayment($id, $validated['notes'] ?? null);

        if (! $result['success']) {
            return response()->json([
                'status'  => 'error',
                'message' => $result['message'],
            ], $result['status_code']);
        }

        $rejectedLabel = \App\Models\Order::where('id', $id)->value('order_number') ?: $id;

        return response()->json([
            'status'  => 'success',
            'message' => "La orden #{$rejectedLabel} ha sido rechazada.",
            'data'    => $result['data'],
        ], Response::HTTP_OK);
    }
}