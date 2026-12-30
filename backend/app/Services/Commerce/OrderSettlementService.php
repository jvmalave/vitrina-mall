<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Events\Commerce\OrderPaidEvent;
use App\Models\Coupon;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Models\PaymentReceipt;
use App\Models\ProductVariant;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use App\Jobs\Commerce\SendOrderRejectedCustomerEmailJob;
use App\Jobs\Commerce\SendOrderRejectedCustomerWhatsAppJob;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Servicio de Liquidación e Idempotencia Transaccional de Pagos (US-E08-02).
 * Confinado al esquema activo tenant_{uuid}.
 */
class OrderSettlementService
{
    /**
     * Resuelve de forma determinista el UUID real del inquilino activo en la petición,
     * extrayéndolo del Service Container o del search_path vigente en PostgreSQL.
     */
    private function resolveRealTenantUuid(string $providedTenantUuid): string
    {
        if (
            $providedTenantUuid !== ''
            && $providedTenantUuid !== 'tenant-current'
            && $providedTenantUuid !== 'default'
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $providedTenantUuid) === 1
        ) {
            return $providedTenantUuid;
        }

        if (app()->bound('current_tenant')) {
            $currentTenant = app('current_tenant');
            if (is_object($currentTenant) && ! empty($currentTenant->uuid)) {
                return (string) $currentTenant->uuid;
            }
            if (is_array($currentTenant) && ! empty($currentTenant['uuid'])) {
                return (string) $currentTenant['uuid'];
            }
        }

        $searchPathRow = DB::selectOne('SHOW search_path');
        $searchPath = (string) ($searchPathRow->search_path ?? '');
        if (preg_match('/tenant_([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/i', $searchPath, $matches) === 1) {
            return $matches[1];
        }

        throw new \RuntimeException('No se pudo determinar un tenant_uuid válido para emitir eventos asíncronos.');
    }

    /**
     * Consulta paginada de órdenes estructurando los datos de comprobantes.
     */
    public function getPaginatedOrders(int $perPage = 20, string $status = ''): LengthAwarePaginator
    {
        $query = Order::query()
            ->with(['items', 'receipt'])
            ->whereNotIn('status', ['credit_requested', 'credit_approved_awaiting_down_payment', 'credit_rejected', 'credit_expired'])
            ->orderByDesc('created_at');

        if ($status !== '') {
            $normalizedStatus = strtolower($status);
            if ($normalizedStatus === 'pending') {
                $query->whereIn('status', ['pending', 'down_payment_pending_verification']);
            } else {
                $query->where('status', $normalizedStatus);
            }
        }

        $paginator = $query->paginate($perPage);

        $paginator->getCollection()->transform(function (Order $order) {
            if ($order->payment_method === 'pago_movil' || $order->status === 'down_payment_pending_verification' || $order->receipt !== null) {
                /** @var PaymentReceipt|null $receipt */
                $receipt = $order->receipt;

                $reference = $receipt?->reference
                    ?? $receipt?->reference_number
                    ?? str_replace('PM-', '', (string) $order->payment_intent_id)
                    ?? $order->payment_reference
                    ?? 'PENDIENTE';

                $receiptImagePath = $receipt?->receipt_image_path
                    ?? $receipt?->receipt_path
                    ?? $order->receipt_path
                    ?? null;

                $order->setAttribute('pago_movil', [
                    'bank_code'    => $receipt?->bank_code ?? $order->bank_code ?? '0102',
                    'id_number'    => $receipt?->id_number ?? $order->id_number ?? 'V-5552346',
                    'phone_number' => $receipt?->phone_number ?? $order->customer_phone ?? 'N/A',
                    'reference'    => $reference,
                    'amount'       => $receipt?->amount ?? $order->grand_total,
                    'receipt_url'  => "/api/v1/admin/orders/{$order->id}/receipt",
                    'receipt_path' => $receiptImagePath,
                ]);
            } else {
                $order->setAttribute('pago_movil', null);
            }

            if ($order->payment_method === 'credit') {
                $receipt = $order->receipt;
                $billing = is_array($order->billing_address) ? $order->billing_address : (json_decode((string) $order->billing_address, true) ?? []);
                $meta = is_array($billing['credit_request'] ?? null) ? $billing['credit_request'] : [];
                $order->setAttribute('credit_request', [
                    'id_number'          => (string) ($meta['id_number'] ?? $receipt?->id_number ?? ''),
                    'installments_count' => (int) ($meta['installments_count'] ?? 1),
                    'initial_percent'    => (int) ($meta['initial_percent'] ?? 0),
                    'customer_notes'     => (string) ($meta['customer_notes'] ?? ''),
                    'community_risk'     => $meta['community_risk'] ?? null,
                ]);
            } else {
                $order->setAttribute('credit_request', null);
            }

            return $order;
        });

        return $paginator;
    }

    /**
     * Recupera el detalle completo y exhaustivo de una orden para el backoffice,
     * incluyendo la bitácora de auditoría de notificaciones multicanal (US-E08-03).
     *
     * @return array{found: bool, data?: array<string, mixed>, error?: string}
     */
    public function getOrderDetail(string|int $orderId): array
    {
        /** @var Order|null $order */
        $order = Order::with(['items', 'receipt'])->find($orderId);

        if (! $order) {
            return [
                'found' => false,
                'error' => "La orden #{$orderId} no existe en el comercio.",
            ];
        }

        /** @var PaymentReceipt|null $receipt */
        $receipt = $order->receipt;
        $meta = is_array($order->metadata) ? $order->metadata : (json_decode((string) $order->metadata, true) ?? []);
        $metaPm = $meta['pago_movil'] ?? $meta;

        $pagoMovilData = null;
        if ($order->payment_method === 'pago_movil' || $order->receipt !== null) {
            $pagoMovilData = [
                'bank_code'    => $receipt?->bank_code ?? $metaPm['bank_code'] ?? '0102',
                'id_number'    => $receipt?->id_number ?? $metaPm['id_number'] ?? 'V-5552346',
                'phone_number' => $receipt?->phone_number ?? $order->customer_phone ?? 'N/A',
                'reference'    => $receipt?->reference ?? str_replace('PM-', '', (string) $order->payment_intent_id) ?? 'PENDIENTE',
                'amount'       => $receipt?->amount ?? $order->grand_total,
                'receipt_url'  => "/api/v1/admin/orders/{$order->id}/receipt",
            ];
        }

        $items = $order->items->map(function ($item) {
            return [
                'id'            => $item->id,
                'product_name'  => $item->product_name,
                'sku'           => $item->sku,
                'unit_price'    => $item->unit_price,
                'quantity'      => (int) $item->quantity,
                'line_subtotal' => $item->line_subtotal,
                'tax_rate'      => (float) ($item->tax_rate ?? 0),
                'tax_amount'    => $item->tax_amount ?? 0,
            ];
        })->toArray();

        $notificationLogs = NotificationLog::where('order_id', $order->id)
            ->orderBy('sent_at', 'desc')
            ->get()
            ->map(static function ($log): array {
                return [
                    'id'                  => $log->id,
                    'channel'             => $log->channel,
                    'recipient'           => $log->recipient,
                    'external_message_id' => $log->external_message_id,
                    'status'              => $log->status,
                    'error_message'       => $log->error_message,
                    'sent_at'             => $log->sent_at?->toIso8601String(),
                ];
            })
            ->toArray();

        $methodLabels = [
            'pos_cash_usd'   => 'Efectivo ($)',
            'pos_cash_ves'   => 'Efectivo (Bs.)',
            'pos_pago_movil' => 'Pago Móvil',
            'pos_debit_card' => 'Punto / Biopago',
            'pos_zelle'      => 'Zelle',
            'pos_binance'    => 'Binance Pay',
            'pos_mixed'      => 'Pago Mixto',
            'pos_credit'     => 'Crédito / Fiado',
            'credit'         => 'Crédito / Fiado',
            'pago_movil'     => 'Pago Móvil',
            'stripe'         => 'Stripe',
        ];

        $billing = is_array($order->billing_address)
            ? $order->billing_address
            : (json_decode((string) $order->billing_address, true) ?? []);
        $posDetails = is_array($billing['pos_payment_details'] ?? null) ? $billing['pos_payment_details'] : [];

        $paymentBreakdown = [];
        if (! empty($posDetails['payments']) && is_array($posDetails['payments'])) {
            foreach ($posDetails['payments'] as $p) {
                $m = (string) ($p['method'] ?? $order->payment_method);
                $paymentBreakdown[] = [
                    'method'     => $m,
                    'label'      => $methodLabels[$m] ?? $m,
                    'amount_usd' => round((float) ($p['amount_usd'] ?? 0), 2),
                    'amount_ves' => round((float) ($p['amount_ves'] ?? 0), 2),
                    'reference'  => $p['reference'] ?? null,
                    'is_initial' => (bool) ($p['is_initial'] ?? false),
                ];
            }
        } elseif (str_starts_with((string) $order->payment_method, 'pos_') && $order->payment_method !== 'pos_credit') {
            $fallbackRef = null;
            $intent = (string) ($order->payment_intent_id ?? '');
            if ($intent !== '' && ! str_starts_with($intent, 'MIXED-') && ! str_starts_with($intent, 'CRED-')) {
                $fallbackRef = preg_replace('/^POS-/', '', $intent) ?: null;
            }
            $paymentBreakdown[] = [
                'method'     => (string) $order->payment_method,
                'label'      => $methodLabels[(string) $order->payment_method] ?? (string) $order->payment_method,
                'amount_usd' => round((float) $order->grand_total, 2),
                'amount_ves' => 0.0,
                'reference'  => $fallbackRef,
                'is_initial' => false,
            ];
        }

        if (empty($paymentBreakdown) && $order->payment_method === 'credit') {
            $receipt = $order->receipt;
            $downAmt = (float) ($order->credit_down_payment_amount ?? $receipt?->amount ?? 0);
            if ($downAmt > 0) {
                $reqMeta = is_array($billing['credit_request'] ?? null) ? $billing['credit_request'] : [];
                $dpMethod = (string) ($reqMeta['down_payment_method'] ?? 'pago_movil');
                $dpLabels = ['pago_movil' => 'Pago Móvil', 'zelle' => 'Zelle', 'binance' => 'Binance Pay'];
                $baseLabel = $dpLabels[$dpMethod] ?? 'Pago Móvil';
                $bankLabel = ($receipt?->bank_code && strtoupper($receipt->bank_code) !== strtoupper($dpMethod))
                    ? "{$baseLabel} ({$receipt->bank_code})"
                    : $baseLabel;
                $paymentBreakdown[] = [
                    'method'     => 'pago_movil',
                    'label'      => $bankLabel,
                    'amount_usd' => round($downAmt, 2),
                    'amount_ves' => 0.0,
                    'reference'  => $receipt?->reference ?? null,
                    'is_initial' => true,
                ];
            }
        }

        $creditPlan = null;
        if (in_array($order->payment_method, ['pos_credit', 'credit'], true)) {
            $creditMeta = is_array($posDetails['credit'] ?? null) ? $posDetails['credit'] : [];
            $ledgerEntries = \App\Models\CustomerLedgerEntry::where('order_id', $order->id)
                ->orderBy('due_date')
                ->orderBy('id')
                ->get();

            $charges = $ledgerEntries->where('type', 'charge')->values();
            $installments = $charges->map(static function ($entry, int $idx): array {
                return [
                    'number'   => $idx + 1,
                    'amount'   => round((float) $entry->amount, 2),
                    'due_date' => $entry->due_date ? (string) $entry->due_date : null,
                    'status'   => (string) ($entry->status ?? 'pending'),
                    'notes'    => $entry->notes,
                ];
            })->toArray();

            if (empty($installments) && $order->payment_method === 'credit') {
                $cnt = max(1, (int) ($order->credit_installments_count ?? 1));
                $fin = (float) ($order->credit_financed_amount ?? $order->grand_total);
                $perCuota = round($fin / $cnt, 2);
                for ($i = 1; $i <= $cnt; $i++) {
                    $days = $i * 7;
                    $installments[] = [
                        'number'   => $i,
                        'amount'   => $perCuota,
                        'due_date' => now('America/Caracas')->addDays($days)->toDateString(),
                        'status'   => 'pending',
                        'notes'    => 'Cuota proyectada',
                    ];
                }
            }

            $financedTotal = isset($creditMeta['financed_amount_usd'])
                ? (float) $creditMeta['financed_amount_usd']
                : ($order->credit_financed_amount !== null ? (float) $order->credit_financed_amount : round((float) $charges->sum('amount'), 2));
            $initialUsd = isset($creditMeta['initial_payment_usd'])
                ? (float) $creditMeta['initial_payment_usd']
                : ($order->credit_down_payment_amount !== null ? (float) $order->credit_down_payment_amount : max(0.0, round((float) $order->grand_total - $financedTotal, 2)));
            $initMethodKey = (string) ($creditMeta['initial_payment_method'] ?? ($order->payment_method === 'credit' ? 'pago_movil' : 'pos_cash_usd'));

            $creditPlan = [
                'initial_payment_usd'          => round($initialUsd, 2),
                'initial_payment_method'       => $initMethodKey,
                'initial_payment_method_label' => $methodLabels[$initMethodKey] ?? $initMethodKey,
                'initial_reference'            => $creditMeta['initial_reference'] ?? null,
                'financed_amount_usd'          => round($financedTotal, 2),
                'installments_count'           => (int) ($creditMeta['installments_count'] ?? max(1, count($installments))),
                'installment_frequency'        => (string) ($creditMeta['installment_frequency'] ?? ($charges->first()?->installment_frequency ?? 'weekly')),
                'installments'                 => $installments,
            ];
        }

        $discountValue = $order->discount_amount ?? $order->discount_total ?? 0;

        return [
            'found' => true,
            'data'  => [
                'id'                => $order->id,
                'order_number'      => $order->order_number,
                'customer_name'     => $order->customer_name,
                'customer_email'    => $order->customer_email,
                'customer_phone'    => $order->customer_phone,
                'payment_tier'      => $order->payment_tier,
                'payment_method'    => $order->payment_method,
                'status'            => $order->status,
                'subtotal'          => $order->subtotal,
                'exempt_subtotal'   => $order->exempt_subtotal ?? 0,
                'taxable_subtotal'  => $order->taxable_subtotal ?? 0,
                'discount_amount'   => $discountValue,
                'discount_total'    => $discountValue,
                'tax_amount'        => $order->tax_amount ?? 0,
                'grand_total'       => $order->grand_total,
                'coupon_code'       => $order->coupon_code,
                'created_at'        => $order->created_at?->toIso8601String(),
                'paid_at'           => $order->paid_at?->toIso8601String(),
                'items'             => $items,
                'pago_movil'        => $pagoMovilData,
                'payment_breakdown' => $paymentBreakdown,
                'credit_plan'       => $creditPlan,
                'notification_logs' => $notificationLogs,
            ],
        ];
    }

    /**
     * Resuelve y valida el comprobante bancario privado de una orden para su streaming seguro.
     *
     * @return array{found: bool, path?: string, mime_type?: string, filename?: string, error?: string}
     */
    public function getOrderReceiptFile(string|int $orderId): array
    {
        /** @var Order|null $order */
        $order = Order::with('receipt')->find($orderId);

        if (! $order) {
            return [
                'found' => false,
                'error' => "La orden #{$orderId} no existe en el comercio.",
            ];
        }

        $receipt = $order->receipt;
        $path = $receipt?->receipt_image_path
            ?? $receipt?->receipt_path
            ?? $order->receipt_path
            ?? null;

        $disk = Storage::disk('local');
        if (! $path || ! $disk->exists($path)) {
            return [
                'found' => false,
                'error' => 'El comprobante bancario no existe o no se encuentra en el almacenamiento privado del comercio.',
            ];
        }

        $fullPath = $disk->path($path);
        $mimeType = File::mimeType($fullPath) ?: 'application/octet-stream';

        return [
            'found'     => true,
            'path'      => $fullPath,
            'mime_type' => $mimeType,
            'filename'  => 'receipt_' . $order->id . '.webp',
        ];
    }

    /**
     * Liquida una orden proveniente de webhook automatizado (Modalidad Pro: Stripe).
     *
     * @return array{success: bool, status_code: int, status: string, order_id?: mixed, error?: string}
     */
    public function settleOrderPayment(string $tenantUuid, string $externalPaymentId): array
    {
        if (trim($externalPaymentId) === '') {
            return [
                'success'     => false,
                'status_code' => 400,
                'status'      => 'error',
                'error'       => 'El identificador de pago externo (payment_intent_id) es obligatorio.',
            ];
        }

        try {
            $realTenantUuid = $this->resolveRealTenantUuid($tenantUuid);

            return DB::transaction(function () use ($realTenantUuid, $externalPaymentId) {
                /** @var Order|null $order */
                $order = Order::query()
                    ->where('payment_intent_id', $externalPaymentId)
                    ->lockForUpdate()
                    ->first();

                if (! $order) {
                    return [
                        'success'     => false,
                        'status_code' => 404,
                        'status'      => 'not_found',
                        'error'       => "Orden vinculada a [{$externalPaymentId}] no localizada en el comercio.",
                    ];
                }

                if (in_array(strtolower((string) $order->status), ['paid', 'credit_pending'], true)) {
                    return [
                        'success'     => true,
                        'status_code' => 200,
                        'status'      => 'already_processed',
                        'order_id'    => $order->id,
                    ];
                }

                return $this->executeSettlementAtomic($order, $realTenantUuid, 'SYSTEM_WEBHOOK');
            });
        } catch (Throwable $e) {
            Log::error('Fallo en la liquidación atómica de la orden vía webhook.', [
                'tenant_uuid'       => $tenantUuid,
                'payment_intent_id' => $externalPaymentId,
                'exception'         => $e->getMessage(),
            ]);

            return [
                'success'     => false,
                'status_code' => 500,
                'status'      => 'error',
                'error'       => 'Error interno en la liquidación atómica: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Aprueba y liquida manualmente una orden con comprobante de Pago Móvil (Modalidad Single).
     *
     * @return array{success: bool, status_code: int, status: string, order_id?: mixed, error?: string}
     */
    public function approveManualPayment(string $tenantUuid, string|int $orderId, string $actorId): array
    {
        try {
            $realTenantUuid = $this->resolveRealTenantUuid($tenantUuid);

            return DB::transaction(function () use ($realTenantUuid, $orderId, $actorId) {
                /** @var Order|null $order */
                $order = Order::query()
                    ->where('id', $orderId)
                    ->lockForUpdate()
                    ->first();

                if (! $order) {
                    return [
                        'success'     => false,
                        'status_code' => 404,
                        'status'      => 'not_found',
                        'error'       => "Orden #{$orderId} no localizada en el comercio.",
                    ];
                }

                if (strtolower((string) $order->status) === 'paid') {
                    return [
                        'success'     => true,
                        'status_code' => 200,
                        'status'      => 'already_processed',
                        'order_id'    => $order->id,
                    ];
                }

                return $this->executeSettlementAtomic($order, $realTenantUuid, $actorId);
            });
        } catch (Throwable $e) {
            Log::error('Fallo al aprobar manualmente la orden en tenant-admin.', [
                'tenant_uuid' => $tenantUuid,
                'order_id'    => $orderId,
                'actor_id'    => $actorId,
                'exception'   => $e->getMessage(),
            ]);

            return [
                'success'     => false,
                'status_code' => 500,
                'status'      => 'error',
                'error'       => 'Error al consolidar la aprobación manual: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Rechaza operativamente una orden pendiente.
     *
     * @return array{success: bool, status_code: int, message: string, data?: mixed}
     */
    public function rejectManualPayment(int|string $orderId, ?string $notes = null): array
    {
        /** @var Order|null $order */
        $order = Order::find($orderId);

        if (! $order) {
            return [
                'success'     => false,
                'status_code' => 404,
                'message'     => "Orden #{$orderId} no localizada.",
            ];
        }

        if (strtolower((string) $order->status) === 'paid') {
            return [
                'success'     => false,
                'status_code' => 422,
                'message'     => 'No se puede rechazar una orden que ya ha sido liquidada.',
            ];
        }

        $order->status = 'rejected';
        $order->save();

        PaymentReceipt::where('order_id', $order->id)->update([
            'status' => 'rejected',
        ]);

        Log::info("Orden #{$orderId} rechazada manualmente en backoffice.", [
            'order_id' => $orderId,
            'notes'    => $notes,
        ]);

        $freshOrder = $order->fresh();

        // Notificar al cliente por WhatsApp y Correo Electrónico (aislado ante fallos de transporte/cola sync)
        try {
            $searchPathRow = DB::selectOne('SHOW search_path');
            $searchPath = (string) ($searchPathRow->search_path ?? '');
            if (preg_match('/tenant_([a-f0-9\-]+)/i', $searchPath, $matches)) {
                $tenantUuid = $matches[1];
                if (! empty($order->customer_phone)) {
                    SendOrderRejectedCustomerWhatsAppJob::dispatch((string) $order->id, $tenantUuid, $notes);
                }
                if (! empty($order->customer_email)) {
                    SendOrderRejectedCustomerEmailJob::dispatch((string) $order->id, $tenantUuid, $notes);
                }
            }
        } catch (Throwable $e) {
            Log::warning("No se pudo despachar notificación de rechazo para orden #{$orderId}.", [
                'order_id'  => $orderId,
                'exception' => $e->getMessage(),
            ]);
        }

        return [
            'success'     => true,
            'status_code' => 200,
            'message'     => "La orden #{$orderId} ha sido rechazada.",
            'data'        => $freshOrder,
        ];
    }

    /**
     * Deducción atómica de existencias, actualización del comprobante, incremento de cupón
     * y transición de estado a 'paid' (RN-E08-02.2).
     * Emite OrderPaidEvent únicamente después de confirmar el COMMIT transaccional.
     *
     * @return array{success: bool, status_code: int, status: string, order_id: mixed}
     */
    private function executeSettlementAtomic(Order $order, string $realTenantUuid, string $actorId): array
    {
        $isCreditDownPayment = $order->status === 'down_payment_pending_verification'
            || ($order->payment_method === 'credit' && (float) ($order->credit_financed_amount ?? 0) > 0);

        // 1. Transición de estado: 'credit_pending' si hay saldo financiado, 'paid' si es contado
        if ($isCreditDownPayment) {
            $order->status = 'credit_pending';
            $order->save();
        } else {
            $order->status = 'paid';
            $order->paid_at = Carbon::now('UTC');
            $order->save();
        }

        // 2. Actualizar estado del comprobante de Pago Móvil asociado (si existe)
        PaymentReceipt::where('order_id', $order->id)->update([
            'status' => 'verified',
        ]);

        // 3. Deducción atómica de existencias por cada ítem vendido
        $orderItems = DB::table('order_items')
            ->where('order_id', $order->id)
            ->get();

        foreach ($orderItems as $item) {
            $variantId = $item->variant_id ?? $item->product_variant_id ?? null;
            $quantity = max(1, (int) ($item->quantity ?? 1));

            /** @var ProductVariant|null $variant */
            $variant = null;

            if ($variantId !== null) {
                $variant = ProductVariant::query()->lockForUpdate()->find($variantId);
            }

            if (! $variant && ! empty($item->sku)) {
                $variant = ProductVariant::query()
                    ->where('sku', $item->sku)
                    ->lockForUpdate()
                    ->first();
            }

            if ($variant) {
                $newStock = max(0, ((int) $variant->stock) - $quantity);
                $variant->stock = $newStock;
                $variant->save();
            }
        }

        // 4. Incremento atómico de uso del cupón (si aplicó)
        if (! empty($order->coupon_id)) {
            /** @var Coupon|null $coupon */
            $coupon = Coupon::query()->lockForUpdate()->find($order->coupon_id);
            if ($coupon) {
                $coupon->increment('times_used');
            }
        }

        if ($isCreditDownPayment) {
            $billing = is_array($order->billing_address) ? $order->billing_address : [];
            $meta = is_array($billing['credit_request'] ?? null) ? $billing['credit_request'] : [];
            $idNumber = (string) ($meta['id_number'] ?? $order->receipt?->id_number ?? '');
            $financedAmount = (float) ($order->credit_financed_amount ?? $order->grand_total);
            $installments = max(1, (int) ($order->credit_installments_count ?? $meta['installments_count'] ?? 1));

            app(\App\Services\Commerce\CreditApplicationService::class)->activateCreditLedger(
                $order,
                $idNumber,
                $financedAmount,
                $installments,
                $actorId
            );
        }

        $orderIdString = (string) $order->id;

        Log::info('Orden liquidada exitosamente con deducción atómica de inventario (US-E08-02).', [
            'tenant_uuid' => $realTenantUuid,
            'order_id'    => $orderIdString,
            'actor_id'    => $actorId,
            'coupon_id'   => $order->coupon_id,
        ]);

        // 5. Emitir evento de notificaciones multicanal (WhatsApp + PDF) SOLO tras COMMIT exitoso
        if (! $isCreditDownPayment) {
            DB::afterCommit(static function () use ($orderIdString, $realTenantUuid): void {
                event(new OrderPaidEvent($orderIdString, $realTenantUuid));
            });
        }

        return [
            'success'     => true,
            'status_code' => 200,
            'status'      => $order->status,
            'order_id'    => $order->id,
        ];
    }
}
