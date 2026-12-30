<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentReceipt;
use App\Models\ProductVariant;
use App\Services\Tenant\TenantSettingsService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Servicio de Dominio para el Flujo Independiente de Solicitudes de Crédito Comunitario.
 * Separa estrictamente la evaluación de riesgo (Clientes y Créditos) de la verificación de pagos (Pedidos y Pagos).
 */
class CreditApplicationService
{
    public const STATUS_REQUESTED = 'credit_requested';
    public const STATUS_APPROVED_AWAITING_DOWN_PAYMENT = 'credit_approved_awaiting_down_payment';
    public const STATUS_DOWN_PAYMENT_PENDING = 'down_payment_pending_verification';
    public const STATUS_CREDIT_ACTIVE = 'credit_pending';
    public const STATUS_REJECTED = 'credit_rejected';
    public const STATUS_EXPIRED = 'credit_expired';

    public const CRITICAL_STOCK_THRESHOLD = 3;

    public function __construct(
        private readonly TenantSettingsService $tenantSettingsService,
        private readonly CommunityCreditBureauService $bureauService,
        private readonly CustomerAccountService $customerAccountService,
        private readonly CreditNotificationService $creditNotifier,
    ) {}

    /**
     * Lista las solicitudes de crédito para la bandeja de Clientes y Créditos.
     */
    public function listApplications(string $status = 'all'): array
    {
        $query = Order::query()
            ->with(['items.variant.product'])
            ->where('payment_method', 'credit')
            ->whereIn('status', [
                self::STATUS_REQUESTED,
                self::STATUS_APPROVED_AWAITING_DOWN_PAYMENT,
                self::STATUS_DOWN_PAYMENT_PENDING,
                self::STATUS_CREDIT_ACTIVE,
                self::STATUS_REJECTED,
                self::STATUS_EXPIRED,
            ])
            ->orderByDesc('created_at');

        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $tenantUuid = app()->bound('current_tenant') ? (string) app('current_tenant')->uuid : '';
        $settings = $tenantUuid !== '' ? $this->tenantSettingsService->getAdminSettingsByUuid($tenantUuid) : [];
        $communitySlug = (string) ($settings['community_slug'] ?? 'general');

        return $query->limit(100)->get()->map(function (Order $order) use ($communitySlug) {
            $billing = is_array($order->billing_address) ? $order->billing_address : [];
            $meta = is_array($billing['credit_request'] ?? null) ? $billing['credit_request'] : [];
            $idNumber = (string) ($meta['id_number'] ?? '');
            $normalizedId = $this->bureauService->normalizeIdNumber($idNumber);
            $risk = $normalizedId
                ? $this->bureauService->getRiskSnapshot($communitySlug, $normalizedId)
                : ($meta['community_risk'] ?? ['risk_level' => 'neutral']);

            $stockAudit = $this->auditOrderStock($order);

            return [
                'id'                         => $order->id,
                'order_number'               => $order->order_number,
                'credit_public_token'        => $order->credit_public_token,
                'status'                     => $order->status,
                'customer_name'              => $order->customer_name,
                'customer_email'             => $order->customer_email,
                'customer_phone'             => $order->customer_phone,
                'id_number'                  => $idNumber,
                'grand_total'                => number_format((float) $order->grand_total, 2, '.', ''),
                'credit_down_payment_amount' => number_format((float) ($order->credit_down_payment_amount ?? 0), 2, '.', ''),
                'credit_financed_amount'     => number_format((float) ($order->credit_financed_amount ?? $order->grand_total), 2, '.', ''),
                'credit_installments_count'  => (int) ($order->credit_installments_count ?? $meta['installments_count'] ?? 1),
                'initial_percent'            => (int) ($meta['initial_percent'] ?? 0),
                'customer_notes'             => (string) ($meta['customer_notes'] ?? ''),
                'community_risk'             => $risk,
                'stock_audit'                => $stockAudit,
                'credit_approved_at'         => $order->credit_approved_at ? Carbon::parse($order->credit_approved_at)->toIso8601String() : null,
                'credit_approval_expires_at' => $order->credit_approval_expires_at ? Carbon::parse($order->credit_approval_expires_at)->toIso8601String() : null,
                'credit_terms_accepted_at'   => $order->credit_terms_accepted_at ? Carbon::parse($order->credit_terms_accepted_at)->toIso8601String() : null,
                'credit_rejection_reason'    => $order->credit_rejection_reason,
                'created_at'                 => $order->created_at ? Carbon::parse($order->created_at)->toIso8601String() : null,
                'items'                      => $order->items->map(fn ($item) => [
                    'product_name' => $item->product_name ?? $item->variant?->product?->name ?? 'Producto',
                    'sku'          => $item->sku ?? $item->variant?->sku ?? '',
                    'quantity'     => (int) $item->quantity,
                    'unit_price'   => number_format((float) ($item->unit_price ?? 0), 2, '.', ''),
                    'subtotal'     => number_format(
                        (float) ($item->line_subtotal ?? $item->subtotal ?? ((float) ($item->unit_price ?? 0) * (int) $item->quantity)),
                        2,
                        '.',
                        ''
                    ),
                ])->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * Paso 2 (Aprobar): El emprendedor confirma o ajusta condiciones, valida stock y fija vigencia (12h/24h).
     */
    public function approveApplication(string $orderId, array $data, string $actorId): Order
    {
        return DB::transaction(function () use ($orderId, $data, $actorId) {
            /** @var Order $order */
            $order = Order::query()->with(['items.variant'])->lockForUpdate()->findOrFail($orderId);

            if ($order->status !== self::STATUS_REQUESTED) {
                throw ValidationException::withMessages([
                    'status' => ['Esta solicitud ya fue procesada y no puede aprobarse nuevamente.'],
                ]);
            }

            $stockAudit = $this->auditOrderStock($order);
            if (! $stockAudit['has_sufficient_stock']) {
                throw ValidationException::withMessages([
                    'stock' => ['Uno o más productos de esta solicitud se quedaron sin stock suficiente: ' . implode(', ', $stockAudit['out_of_stock_items'])],
                ]);
            }

            $grandTotal = (float) $order->grand_total;
            $initialPercent = max(0, min(90, (int) ($data['initial_percent'] ?? 0)));
            $installments = max(1, min(12, (int) ($data['installments_count'] ?? $order->credit_installments_count ?? 1)));

            $downPayment = round($grandTotal * ($initialPercent / 100), 2);
            $financed = round(max(0, $grandTotal - $downPayment), 2);

            // Vigencia dinámica: 12h si algún ítem está en stock crítico, 24h si hay stock suficiente
            $validityHours = $stockAudit['has_critical_stock'] ? 12 : 24;
            $now = now('America/Caracas');

            $billing = is_array($order->billing_address) ? $order->billing_address : [];
            $meta = is_array($billing['credit_request'] ?? null) ? $billing['credit_request'] : [];
            $idNumber = strtoupper(trim((string) ($meta['id_number'] ?? '')));

            // Opcional: agregar/actualizar cliente en Lista de Confianza
            if (! empty($data['add_to_trusted_list'])) {
                $existing = Customer::query()
                    ->where('id_number', $idNumber)
                    ->orWhere('email', $order->customer_email)
                    ->first();

                $this->customerAccountService->upsertCustomer([
                    'full_name'              => $order->customer_name,
                    'email'                  => $order->customer_email,
                    'phone'                  => $order->customer_phone,
                    'id_number'              => $idNumber,
                    'credit_limit'           => (float) ($data['credit_limit'] ?? $grandTotal),
                    'custom_initial_percent' => isset($data['custom_initial_percent']) && $data['custom_initial_percent'] !== ''
                        ? (int) $data['custom_initial_percent']
                        : null,
                ], $existing?->id);
            }

            $meta['initial_percent'] = $initialPercent;
            $meta['installments_count'] = $installments;
            $meta['validity_hours'] = $validityHours;
            $billing['credit_request'] = $meta;

            $order->update([
                'status'                     => $downPayment <= 0 ? self::STATUS_CREDIT_ACTIVE : self::STATUS_APPROVED_AWAITING_DOWN_PAYMENT,
                'credit_public_token'        => $order->credit_public_token ?: Str::random(40),
                'credit_down_payment_amount' => number_format($downPayment, 2, '.', ''),
                'credit_financed_amount'     => number_format($financed, 2, '.', ''),
                'credit_installments_count'  => $installments,
                'credit_approved_by'         => $actorId,
                'credit_approved_at'         => $now,
                'credit_approval_expires_at' => $downPayment <= 0 ? null : $now->copy()->addHours($validityHours),
                'billing_address'            => $billing,
            ]);

            // Si el comerciante aprobó con inicial 0%, activar el crédito y abrir cuenta por cobrar de inmediato
            if ($downPayment <= 0) {
                $this->activateCreditLedger($order, $idNumber, $financed, $installments, $actorId);
            }

            $freshOrder = $order->fresh(['items']);
            if ($downPayment > 0) {
                $tenantUuid = app()->bound('current_tenant') ? (string) app('current_tenant')->uuid : null;
                $host = request()->getHost();
                $storeHost = preg_replace('/^admin\./', '', $host);
                $scheme = request()->getScheme();
                $approvalUrl = "{$scheme}://{$storeHost}/credit-approval/{$freshOrder->credit_public_token}";
                $notifier = $this->creditNotifier;
                DB::afterCommit(static function () use ($notifier, $freshOrder, $approvalUrl, $validityHours, $tenantUuid): void {
                    $notifier->notifyCreditApplicationApproved($freshOrder, $approvalUrl, $validityHours, $tenantUuid);
                });
            }

            return $freshOrder;
        });
    }

    /**
     * Paso 2 (Rechazar): El emprendedor rechaza la solicitud con motivo.
     */
    public function rejectApplication(string $orderId, string $reason, string $actorId): Order
    {
        return DB::transaction(function () use ($orderId, $reason) {
            /** @var Order $order */
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);

            if ($order->status !== self::STATUS_REQUESTED) {
                throw ValidationException::withMessages([
                    'status' => ['Esta solicitud ya fue procesada.'],
                ]);
            }

            $order->update([
                'status'                  => self::STATUS_REJECTED,
                'credit_rejection_reason' => trim($reason),
            ]);

            $freshOrder = $order->fresh();
            $tenantUuid = app()->bound('current_tenant') ? (string) app('current_tenant')->uuid : null;
            $notifier = $this->creditNotifier;
            $cleanReason = trim($reason);
            DB::afterCommit(static function () use ($notifier, $freshOrder, $cleanReason, $tenantUuid): void {
                $notifier->notifyCreditApplicationRejected($freshOrder, $cleanReason, $tenantUuid);
            });

            return $freshOrder;
        });
    }

    /**
     * Paso 3 (Consulta Pública): Muestra al cliente sus condiciones aprobadas y métodos electrónicos para la inicial.
     */
    public function getPublicApplicationByToken(string $token): array
    {
        /** @var Order $order */
        $order = Order::query()
            ->with(['items.variant.product'])
            ->where('credit_public_token', $token)
            ->firstOrFail();

        if ($order->status === self::STATUS_APPROVED_AWAITING_DOWN_PAYMENT
            && $order->credit_approval_expires_at
            && Carbon::parse($order->credit_approval_expires_at)->isPast()
        ) {
            $order->update(['status' => self::STATUS_EXPIRED]);
        }

        $installments = max(1, (int) ($order->credit_installments_count ?? 1));
        $financed = (float) ($order->credit_financed_amount ?? $order->grand_total);
        $installmentAmount = round($financed / $installments, 2);

        $schedule = [];
        for ($i = 1; $i <= $installments; $i++) {
            $days = $i * 7;
            $schedule[] = [
                'number'         => $i,
                'relative_label' => "A los {$days} días del pago de la inicial",
                'amount_usd'     => number_format($installmentAmount, 2, '.', ''),
            ];
        }

        return [
            'order_number'               => $order->order_number,
            'status'                     => $order->status,
            'customer_name'              => $order->customer_name,
            'grand_total'                => number_format((float) $order->grand_total, 2, '.', ''),
            'credit_down_payment_amount' => number_format((float) ($order->credit_down_payment_amount ?? 0), 2, '.', ''),
            'credit_financed_amount'     => number_format((float) ($order->credit_financed_amount ?? $order->grand_total), 2, '.', ''),
            'credit_installments_count'  => $installments,
            'credit_approval_expires_at' => $order->credit_approval_expires_at ? Carbon::parse($order->credit_approval_expires_at)->toIso8601String() : null,
            'allowed_electronic_methods' => ['pago_movil', 'zelle', 'binance'],
            'relative_schedule'          => $schedule,
            'items'                      => $order->items->map(fn ($item) => [
                'product_name' => $item->product_name ?? $item->variant?->product?->name ?? 'Producto',
                'quantity'     => (int) $item->quantity,
                'subtotal'     => number_format(
                    (float) ($item->line_subtotal ?? $item->subtotal ?? ((float) ($item->unit_price ?? 0) * (int) $item->quantity)),
                    2,
                    '.',
                    ''
                ),
            ])->values()->all(),
        ];
    }

    /**
     * Paso 3 (Aceptación y Pago de Inicial Electrónica): Envía el comprobante de la inicial a Pedidos y Pagos.
     */
    public function submitDownPayment(string $token, array $data, ?UploadedFile $receiptImage = null): Order
    {
        return DB::transaction(function () use ($token, $data, $receiptImage) {
            /** @var Order $order */
            $order = Order::query()->lockForUpdate()->where('credit_public_token', $token)->firstOrFail();

            if ($order->status !== self::STATUS_APPROVED_AWAITING_DOWN_PAYMENT) {
                throw ValidationException::withMessages([
                    'status' => ['Esta solicitud no está disponible para reportar pago de inicial.'],
                ]);
            }

            if ($order->credit_approval_expires_at && Carbon::parse($order->credit_approval_expires_at)->isPast()) {
                $order->update(['status' => self::STATUS_EXPIRED]);
                throw ValidationException::withMessages([
                    'status' => ['El plazo de aprobación expiró. Por favor realiza una nueva solicitud.'],
                ]);
            }

            if (empty($data['terms_accepted'])) {
                throw ValidationException::withMessages([
                    'terms_accepted' => ['Debes aceptar las condiciones del crédito antes de reportar la inicial.'],
                ]);
            }

            $method = (string) ($data['payment_method'] ?? '');
            if (! in_array($method, ['pago_movil', 'zelle', 'binance'], true)) {
                throw ValidationException::withMessages([
                    'payment_method' => ['Para créditos online la inicial solo puede pagarse por medios electrónicos (Pago Móvil, Zelle o Binance).'],
                ]);
            }

            $imagePath = null;
            if ($receiptImage) {
                $tenantUuid = app()->bound('current_tenant') ? (string) app('current_tenant')->uuid : 'default';
                $imagePath = $receiptImage->store("tenants/{$tenantUuid}/receipts", 'local');
            }

            PaymentReceipt::create([
                'order_id'           => $order->id,
                'bank_code'          => strtoupper((string) ($data['bank_code'] ?? $method)),
                'id_number'          => strtoupper(trim((string) ($data['id_number'] ?? $data['payer_identifier'] ?? 'N/A'))),
                'phone_number'       => trim((string) ($data['phone_number'] ?? $order->customer_phone ?? 'N/A')),
                'reference'          => trim((string) ($data['reference'] ?? '')),
                'amount'             => isset($data['amount']) && (float) $data['amount'] > 0 ? number_format((float) $data['amount'], 2, '.', '') : (string) ($order->credit_down_payment_amount ?? '0.00'),
                'payment_date'       => ! empty($data['payment_date']) ? (string) $data['payment_date'] : now('America/Caracas')->toDateString(),
                'receipt_image_path' => $imagePath,
                'status'             => 'pending_verification',
            ]);

            $billing = is_array($order->billing_address) ? $order->billing_address : [];
            $meta = is_array($billing['credit_request'] ?? null) ? $billing['credit_request'] : [];
            $meta['down_payment_method'] = $method;
            $billing['credit_request'] = $meta;

            $order->update([
                'status'                   => self::STATUS_DOWN_PAYMENT_PENDING,
                'credit_terms_accepted_at' => now('America/Caracas'),
                'billing_address'          => $billing,
            ]);

            return $order->fresh();
        });
    }

    /**
     * Audita stock actual de los ítems de la orden y detecta si alguno está en nivel crítico.
     */
    public function auditOrderStock(Order $order): array
    {
        $hasSufficient = true;
        $hasCritical = false;
        $outOfStock = [];

        foreach ($order->items as $item) {
            /** @var ProductVariant|null $variant */
            $variant = $item->variant;
            $available = $variant ? (int) ($variant->stock_quantity ?? $variant->stock ?? 0) : 0;
            $qty = (int) $item->quantity;

            if ($available < $qty) {
                $hasSufficient = false;
                $outOfStock[] = ($item->product_name ?? $variant?->sku ?? 'Producto') . " (Disp: {$available})";
            } elseif (($available - $qty) <= self::CRITICAL_STOCK_THRESHOLD) {
                $hasCritical = true;
            }
        }

        return [
            'has_sufficient_stock' => $hasSufficient,
            'has_critical_stock'   => $hasCritical,
            'out_of_stock_items'   => $outOfStock,
            'suggested_hours'      => $hasCritical ? 12 : 24,
        ];
    }

    /**
     * Registra la cuenta por cobrar en Clientes y Créditos únicamente por el saldo financiado.
     */
    public function activateCreditLedger(Order $order, string $idNumber, float $financedAmount, int $installments, ?string $actorId = null): void
    {
        if ($financedAmount <= 0) {
            return;
        }

        // Guarda de idempotencia: evitar duplicar cuotas si esta orden ya tiene cargos en el ledger
        if (\App\Models\CustomerLedgerEntry::where('order_id', $order->id)->where('type', 'charge')->exists()) {
            return;
        }

        $customer = null;
        if (trim($idNumber) !== '') {
            $customer = Customer::query()
                ->whereRaw('UPPER(TRIM(id_number)) = ?', [strtoupper(trim($idNumber))])
                ->first();
        }
        if (! $customer && ! empty($order->customer_email)) {
            $customer = Customer::query()
                ->where('email', strtolower(trim((string) $order->customer_email)))
                ->first();
        }

        if (! $customer) {
            $customer = $this->customerAccountService->upsertCustomer([
                'full_name' => $order->customer_name,
                'email'     => $order->customer_email,
                'phone'     => $order->customer_phone,
                'id_number' => $idNumber,
            ]);
        }

        $billing = is_array($order->billing_address) ? $order->billing_address : [];
        $meta = is_array($billing['credit_request'] ?? null) ? $billing['credit_request'] : [];
        $dpMethod = (string) ($meta['down_payment_method'] ?? 'pago_movil');
        $downPaymentUsd = number_format((float) ($order->credit_down_payment_amount ?? 0), 4, '.', '');
        $grandTotalUsd = number_format((float) ($order->grand_total ?? 0), 4, '.', '');

        $this->customerAccountService->recordCreditCharge(
            customerId: (string) $customer->id,
            financedAmountUsd: number_format($financedAmount, 4, '.', ''),
            orderId: (string) $order->id,
            notes: "Crédito online #{$order->order_number} ({$installments} cuota(s) semanal(es))",
            actorId: $actorId,
            firstDueDate: now('America/Caracas')->addDays(7)->toDateString(),
            installmentsCount: $installments,
            installmentFrequency: 'weekly',
            orderNumber: (string) $order->order_number,
            initialDownPaymentUsd: $downPaymentUsd,
            initialPaymentMethod: $dpMethod,
            grandTotalUsd: $grandTotalUsd,
        );
    }
}
