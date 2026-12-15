<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Rules\ValidActiveTaxRate;
use App\Services\Purchasing\PurchasingService;
use App\Services\Tenant\PlanFeatureGuardService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PurchasingAdminController extends Controller
{
    public function __construct(
        private readonly PurchasingService $purchasingService
    ) {}

    public function overview(): JsonResponse
    {
        $guard = app(PlanFeatureGuardService::class);
        $policy = $guard->getPurchasingPolicy();
        $metrics = $policy['enabled']
            ? $this->purchasingService->getOverviewMetrics()
            : [
                'active_suppliers' => 0,
                'open_orders' => 0,
                'monthly_purchases_usd' => '0.00',
                'monthly_input_vat_usd' => '0.00',
                'accounts_payable_balance_usd' => '0.00',
            ];
        $metrics['policy'] = $policy;

        return response()->json([
            'status' => 'success',
            'data' => $metrics,
        ]);
    }

    public function suppliers(): JsonResponse
    {
        app(PlanFeatureGuardService::class)->assertCanAccessPurchasing();
        return response()->json([
            'status' => 'success',
            'data' => $this->purchasingService->listSuppliers(),
        ]);
    }

    public function storeSupplier(Request $request): JsonResponse
    {
        app(PlanFeatureGuardService::class)->assertCanCreateSupplier();
        $validated = $request->validate([
            'tax_id' => ['required', 'string', 'max:32'],
            'business_name' => ['required', 'string', 'max:160'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:255'],
            'payment_terms' => ['nullable', 'in:cash,credit'],
            'credit_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'bank_info' => ['nullable', 'array'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $supplier = $this->purchasingService->createSupplier($validated);

            return response()->json([
                'status' => 'success',
                'message' => 'Proveedor registrado exitosamente.',
                'data' => $supplier,
            ], 201);
        } catch (DomainException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }
    }

    public function updateSupplier(Request $request, int $supplierId): JsonResponse
    {
        app(PlanFeatureGuardService::class)->assertCanAccessPurchasing();
        $validated = $request->validate([
            'tax_id' => ['sometimes', 'string', 'max:32'],
            'business_name' => ['sometimes', 'string', 'max:160'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:255'],
            'payment_terms' => ['nullable', 'in:cash,credit'],
            'credit_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'bank_info' => ['nullable', 'array'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $supplier = $this->purchasingService->updateSupplier($supplierId, $validated);

            return response()->json([
                'status' => 'success',
                'message' => 'Proveedor actualizado.',
                'data' => $supplier,
            ]);
        } catch (DomainException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }
    }

    public function orders(Request $request): JsonResponse
    {
        app(PlanFeatureGuardService::class)->assertCanAccessPurchasing();
        $status = $request->query('status');

        return response()->json([
            'status' => 'success',
            'data' => $this->purchasingService->listPurchaseOrders(is_string($status) ? $status : null),
        ]);
    }

    public function storeOrder(Request $request): JsonResponse
    {
        app(PlanFeatureGuardService::class)->assertCanCreatePurchaseOrder();
        $validated = $request->validate([
            'supplier_id' => ['required', 'integer'],
            'supplier_invoice_number' => ['nullable', 'string', 'max:60'],
            'supplier_control_number' => ['nullable', 'string', 'max:60'],
            'invoice_date'            => ['nullable', 'date'],
            'bcv_rate'                => ['nullable', 'numeric', 'min:0.0001'],
            'subtotal_ves'            => ['nullable', 'numeric', 'min:0'],
            'tax_amount_ves'          => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'issue_immediately' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.variant_id' => ['required', 'integer'],
            'items.*.quantity_ordered' => ['required', 'integer', 'min:1'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'items.*.tax_rate' => ['nullable', 'numeric', new ValidActiveTaxRate()],
        ]);

        try {
            $userId = $request->attributes->get('auth_user_id');
            $order = $this->purchasingService->createPurchaseOrder($validated, is_string($userId) ? $userId : null);

            return response()->json([
                'status' => 'success',
                'message' => "Orden de compra {$order->order_number} creada exitosamente.",
                'data' => $order,
            ], 201);
        } catch (DomainException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }
    }

    public function receiveOrder(Request $request, int $orderId): JsonResponse
    {
        app(PlanFeatureGuardService::class)->assertCanAccessPurchasing();
        $validated = $request->validate([
            'supplier_invoice_number' => ['nullable', 'string', 'max:60'],
            'supplier_control_number' => ['nullable', 'string', 'max:60'],
            'invoice_date'            => ['nullable', 'date'],
            'bcv_rate'                => ['nullable', 'numeric', 'min:0.0001'],
            'subtotal_ves'            => ['nullable', 'numeric', 'min:0'],
            'tax_amount_ves'          => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'payment_reference' => ['nullable', 'string', 'max:80'],
            'items' => ['nullable', 'array'],
            'items.*.item_id' => ['required_with:items', 'integer'],
            'items.*.quantity_received' => ['required_with:items', 'integer', 'min:0'],
        ]);

        try {
            $userId = $request->attributes->get('auth_user_id');
            $order = $this->purchasingService->receivePurchaseOrder($orderId, $validated, is_string($userId) ? $userId : null);

            return response()->json([
                'status' => 'success',
                'message' => "Recepción de {$order->order_number} procesada. Inventario y costos actualizados.",
                'data' => $order,
            ]);
        } catch (DomainException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }
    }

    public function ledger(Request $request): JsonResponse
    {
        app(PlanFeatureGuardService::class)->assertCanUsePurchasingLedger();
        $supplierId = $request->query('supplier_id') ? (int) $request->query('supplier_id') : null;

        return response()->json([
            'status' => 'success',
            'data' => $this->purchasingService->listSupplierLedger($supplierId),
        ]);
    }

    public function storePayment(Request $request, int $supplierId): JsonResponse
    {
        app(PlanFeatureGuardService::class)->assertCanUsePurchasingLedger();
        $validated = $request->validate([
            'purchase_order_id' => ['nullable', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['required', 'string', 'max:40'],
            'reference_number' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $userId = $request->attributes->get('auth_user_id');
            $entry = $this->purchasingService->recordSupplierPayment($supplierId, $validated, is_string($userId) ? $userId : null);

            return response()->json([
                'status' => 'success',
                'message' => 'Pago a proveedor registrado correctamente.',
                'data' => $entry,
            ], 201);
        } catch (DomainException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }
    }

    public function notifyOrderEmail(int $orderId): JsonResponse
    {
        app(PlanFeatureGuardService::class)->assertCanNotifyPurchaseOrderEmail();
        try {
            $order = $this->purchasingService->getPurchaseOrderById($orderId);
            if (empty($order->supplier_email)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'El proveedor no tiene un correo electrónico registrado.',
                ], 422);
            }

            $linesText = collect($order->items)->map(function ($item) {
                return "- {$item->product_name} ({$item->sku}): {$item->quantity_ordered} uds x ${$item->unit_cost} (IVA {$item->tax_rate}%)";
            })->implode("\n");

            $body = "Estimado(a) {$order->supplier_name},\n\n"
                . "Se ha emitido la Orden de Compra {$order->order_number} por un monto total de ${$order->total_amount} USD.\n\n"
                . "Detalle de productos solicitados:\n{$linesText}\n\n"
                . ($order->notes ? "Observaciones: {$order->notes}\n\n" : '')
                . "Atentamente,\nDepartamento de Compras — Vitrina Mall";

            \Illuminate\Support\Facades\Mail::raw($body, function ($message) use ($order) {
                $message->to($order->supplier_email, $order->supplier_name)
                    ->subject("Orden de Compra {$order->order_number} — Vitrina Mall");
            });

            return response()->json([
                'status' => 'success',
                'message' => "Orden {$order->order_number} enviada por correo a {$order->supplier_email}.",
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'No se pudo enviar el correo al proveedor: ' . $e->getMessage(),
            ], 422);
        }
    }
}
