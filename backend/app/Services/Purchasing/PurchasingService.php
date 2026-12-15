<?php

declare(strict_types=1);

namespace App\Services\Purchasing;

use App\Services\Audit\ForensicAuditService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PurchasingService
{
    public function __construct(
        private readonly ?ForensicAuditService $auditService = null
    ) {}

    public function getOverviewMetrics(): array
    {
        $activeSuppliers = (int) DB::table('suppliers')->where('is_active', true)->count();
        $openOrders = (int) DB::table('purchase_orders')
            ->whereIn('status', ['draft', 'ordered', 'partially_received'])
            ->count();

        $monthlyPurchases = (string) (DB::table('purchase_orders')
            ->whereIn('status', ['partially_received', 'received'])
            ->where('received_at', '>=', now('UTC')->startOfMonth())
            ->sum('total_amount') ?? '0.0000');

        $monthlyInputVat = (string) (DB::table('purchase_orders')
            ->whereIn('status', ['partially_received', 'received'])
            ->where('received_at', '>=', now('UTC')->startOfMonth())
            ->sum('tax_amount') ?? '0.0000');

        $totalPayable = '0.0000';
        $supplierIds = DB::table('suppliers')->pluck('id');
        foreach ($supplierIds as $sid) {
            $lastBalance = DB::table('supplier_ledger_entries')
                ->where('supplier_id', $sid)
                ->orderByDesc('id')
                ->value('balance_after');
            if ($lastBalance !== null && bccomp((string) $lastBalance, '0', 4) > 0) {
                $totalPayable = bcadd($totalPayable, (string) $lastBalance, 4);
            }
        }

        return [
            'active_suppliers' => $activeSuppliers,
            'open_orders' => $openOrders,
            'monthly_purchases_usd' => number_format((float) $monthlyPurchases, 2, '.', ''),
            'monthly_input_vat_usd' => number_format((float) $monthlyInputVat, 2, '.', ''),
            'accounts_payable_balance_usd' => number_format((float) $totalPayable, 2, '.', ''),
        ];
    }

    public function listSuppliers(): array
    {
        $suppliers = DB::table('suppliers')
            ->orderBy('business_name')
            ->get();

        return $suppliers->map(function ($s) {
            $balance = DB::table('supplier_ledger_entries')
                ->where('supplier_id', $s->id)
                ->orderByDesc('id')
                ->value('balance_after') ?? '0.0000';

            $ordersCount = DB::table('purchase_orders')
                ->where('supplier_id', $s->id)
                ->count();

            $s->current_balance = number_format((float) $balance, 2, '.', '');
            $s->orders_count = $ordersCount;
            $s->bank_info = is_string($s->bank_info) ? json_decode($s->bank_info, true) : $s->bank_info;

            return $s;
        })->all();
    }

    public function createSupplier(array $data): object
    {
        $taxId = strtoupper(trim((string) $data['tax_id']));
        $exists = DB::table('suppliers')->where('tax_id', $taxId)->exists();
        if ($exists) {
            throw new DomainException("Ya existe un proveedor registrado con el RIF/Cédula {$taxId}.");
        }

        $now = now('UTC');
        $id = DB::table('suppliers')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tax_id' => $taxId,
            'business_name' => trim((string) $data['business_name']),
            'contact_name' => $data['contact_name'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'address' => $data['address'] ?? null,
            'payment_terms' => $data['payment_terms'] ?? 'cash',
            'credit_days' => (int) ($data['credit_days'] ?? 0),
            'bank_info' => isset($data['bank_info']) ? json_encode($data['bank_info']) : null,
            'is_active' => $data['is_active'] ?? true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return DB::table('suppliers')->where('id', $id)->first();
    }

    public function updateSupplier(int $supplierId, array $data): object
    {
        $supplier = DB::table('suppliers')->where('id', $supplierId)->first();
        if (! $supplier) {
            throw new DomainException('Proveedor no encontrado.');
        }

        $taxId = isset($data['tax_id']) ? strtoupper(trim((string) $data['tax_id'])) : $supplier->tax_id;
        $duplicate = DB::table('suppliers')
            ->where('tax_id', $taxId)
            ->where('id', '!=', $supplierId)
            ->exists();

        if ($duplicate) {
            throw new DomainException("El RIF/Cédula {$taxId} ya pertenece a otro proveedor.");
        }

        DB::table('suppliers')->where('id', $supplierId)->update([
            'tax_id' => $taxId,
            'business_name' => trim((string) ($data['business_name'] ?? $supplier->business_name)),
            'contact_name' => array_key_exists('contact_name', $data) ? $data['contact_name'] : $supplier->contact_name,
            'email' => array_key_exists('email', $data) ? $data['email'] : $supplier->email,
            'phone' => array_key_exists('phone', $data) ? $data['phone'] : $supplier->phone,
            'address' => array_key_exists('address', $data) ? $data['address'] : $supplier->address,
            'payment_terms' => $data['payment_terms'] ?? $supplier->payment_terms,
            'credit_days' => isset($data['credit_days']) ? (int) $data['credit_days'] : $supplier->credit_days,
            'bank_info' => array_key_exists('bank_info', $data) ? json_encode($data['bank_info']) : $supplier->bank_info,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $supplier->is_active,
            'updated_at' => now('UTC'),
        ]);

        return DB::table('suppliers')->where('id', $supplierId)->first();
    }

    public function listPurchaseOrders(?string $status = null): array
    {
        $query = DB::table('purchase_orders as po')
            ->join('suppliers as s', 's.id', '=', 'po.supplier_id')
            ->select([
                'po.*',
                's.business_name as supplier_name',
                's.tax_id as supplier_tax_id',
                's.phone as supplier_phone',
                's.email as supplier_email',
                's.contact_name as supplier_contact',
                's.payment_terms as supplier_payment_terms',
                's.credit_days as supplier_credit_days',
            ])
            ->orderByDesc('po.id');

        if ($status && $status !== 'all') {
            $query->where('po.status', $status);
        }

        $orders = $query->get();

        return $orders->map(function ($po) {
            $po->items = DB::table('purchase_order_items as poi')
                ->join('product_variants as pv', 'pv.id', '=', 'poi.variant_id')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->where('poi.purchase_order_id', $po->id)
                ->select([
                    'poi.*',
                    'pv.sku',
                    'pv.stock as current_stock',
                    'pv.cost_price as current_cost_price',
                    'p.name as product_name',
                ])
                ->get()
                ->all();

            return $po;
        })->all();
    }

    public function createPurchaseOrder(array $data, ?string $userId = null): object
    {
        return DB::transaction(function () use ($data, $userId) {
            $supplier = DB::table('suppliers')->where('id', (int) $data['supplier_id'])->first();
            if (! $supplier || ! $supplier->is_active) {
                throw new DomainException('El proveedor seleccionado no existe o está inactivo.');
            }

            $items = $data['items'] ?? [];
            if (empty($items)) {
                throw new DomainException('La orden de compra debe incluir al menos una variante de producto.');
            }

            $nextSeq = ((int) DB::table('purchase_orders')->max('id')) + 1;
            $orderNumber = 'OC-' . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);

            $subtotal = '0.0000';
            $taxAmount = '0.0000';
            $preparedLines = [];

            foreach ($items as $line) {
                $variantId = (int) $line['variant_id'];
                $variant = DB::table('product_variants')->where('id', $variantId)->first();
                if (! $variant) {
                    throw new DomainException("La variante de producto ID {$variantId} no existe.");
                }

                $qty = (int) $line['quantity_ordered'];
                if ($qty <= 0) {
                    throw new DomainException('La cantidad ordenada debe ser mayor a cero.');
                }

                $unitCost = number_format((float) $line['unit_cost'], 4, '.', '');
                if (bccomp($unitCost, '0', 4) < 0) {
                    throw new DomainException('El costo unitario no puede ser negativo.');
                }

                $taxRate = number_format((float) ($line['tax_rate'] ?? 16.00), 2, '.', '');
                $lineSubtotal = bcmul($unitCost, (string) $qty, 4);
                $lineTax = bcmul($lineSubtotal, bcdiv($taxRate, '100', 6), 4);
                $lineTotal = bcadd($lineSubtotal, $lineTax, 4);

                $subtotal = bcadd($subtotal, $lineSubtotal, 4);
                $taxAmount = bcadd($taxAmount, $lineTax, 4);

                $preparedLines[] = [
                    'variant_id' => $variantId,
                    'quantity_ordered' => $qty,
                    'quantity_received' => 0,
                    'unit_cost' => $unitCost,
                    'tax_rate' => $taxRate,
                    'line_subtotal' => $lineSubtotal,
                    'line_tax' => $lineTax,
                    'line_total' => $lineTotal,
                ];
            }

            $totalAmount = bcadd($subtotal, $taxAmount, 4);
            $status = ($data['issue_immediately'] ?? true) ? 'ordered' : 'draft';
            $now = now('UTC');

            $bcvRate = DB::table('tenancy.exchange_rates')
                ->where('currency_pair', 'USD/VES')
                ->orderByDesc('value_date')
                ->value('rate_ves') ?? '1.0000';

            $poId = DB::table('purchase_orders')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'order_number' => $orderNumber,
                'supplier_id' => $supplier->id,
                'status' => $status,
                'currency' => 'USD',
                'bcv_rate' => number_format((float) $bcvRate, 4, '.', ''),
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
                'supplier_invoice_number' => $data['supplier_invoice_number'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
                'ordered_at' => $status === 'ordered' ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($preparedLines as $pl) {
                $pl['purchase_order_id'] = $poId;
                $pl['created_at'] = $now;
                $pl['updated_at'] = $now;
                DB::table('purchase_order_items')->insert($pl);
            }

            return $this->getPurchaseOrderById($poId);
        });
    }

    /**
     * Recepción física (parcial o total) de orden de compra:
     * 1. Incrementa stock de product_variants
     * 2. Recalcula Costo Promedio Ponderado (BCMath 4 decimales)
     * 3. Registra entrada en inventory_logs (Kardex)
     * 4. Genera asiento en supplier_ledger_entries (Cuentas por Pagar)
     */
    public function receivePurchaseOrder(int $orderId, array $payload, ?string $userId = null): object
    {
        return DB::transaction(function () use ($orderId, $payload, $userId) {
            $order = DB::table('purchase_orders')
                ->where('id', $orderId)
                ->lockForUpdate()
                ->first();

            if (! $order) {
                throw new DomainException('Orden de compra no encontrada.');
            }

            if (in_array($order->status, ['received', 'cancelled'], true)) {
                throw new DomainException("La orden {$order->order_number} ya está en estado '{$order->status}' y no admite nuevas recepciones.");
            }

            $supplier = DB::table('suppliers')->where('id', $order->supplier_id)->first();
            $receivedLinesInput = collect($payload['items'] ?? [])->keyBy('item_id');
            $dbItems = DB::table('purchase_order_items')
                ->where('purchase_order_id', $orderId)
                ->lockForUpdate()
                ->get();

            $now = now('UTC');
            $receivedNetSubtotal = '0.0000';
            $receivedNetTax = '0.0000';
            $anyLineReceived = false;

            foreach ($dbItems as $item) {
                $pending = (int) $item->quantity_ordered - (int) $item->quantity_received;
                if ($pending <= 0) {
                    continue;
                }

                // Si no se pasan items explícitos, se recibe el 100% pendiente
                if ($receivedLinesInput->isEmpty()) {
                    $qtyToReceive = $pending;
                } else {
                    $lineInput = $receivedLinesInput->get($item->id);
                    $qtyToReceive = $lineInput ? (int) $lineInput['quantity_received'] : 0;
                }

                if ($qtyToReceive <= 0) {
                    continue;
                }

                if ($qtyToReceive > $pending) {
                    throw new DomainException("La cantidad recibida ({$qtyToReceive}) excede el pendiente ({$pending}) para el renglón #{$item->id}.");
                }

                $anyLineReceived = true;

                $variant = DB::table('product_variants')
                    ->where('id', $item->variant_id)
                    ->lockForUpdate()
                    ->first();

                $prevStock = (int) $variant->stock;
                $newStock = $prevStock + $qtyToReceive;
                $prevCost = number_format((float) $variant->cost_price, 4, '.', '');
                $purchaseUnitCost = number_format((float) $item->unit_cost, 4, '.', '');

                // Costo Promedio Ponderado = ((prevStock * prevCost) + (qtyToReceive * purchaseUnitCost)) / newStock
                $totalValuation = bcadd(
                    bcmul((string) $prevStock, $prevCost, 4),
                    bcmul((string) $qtyToReceive, $purchaseUnitCost, 4),
                    4
                );
                $weightedAvgCost = $newStock > 0
                    ? bcdiv($totalValuation, (string) $newStock, 4)
                    : $purchaseUnitCost;

                DB::table('product_variants')
                    ->where('id', $variant->id)
                    ->update([
                        'stock' => $newStock,
                        'cost_price' => $weightedAvgCost,
                        'updated_at' => $now,
                    ]);

                // Sincronizar base_cost_price referencial del producto padre
                DB::table('products')
                    ->where('id', $variant->product_id)
                    ->update([
                        'base_cost_price' => $weightedAvgCost,
                        'updated_at' => $now,
                    ]);

                // Registrar movimiento en Kardex (inventory_logs)
                DB::table('inventory_logs')->insert([
                    'variant_id' => $variant->id,
                    'previous_stock' => $prevStock,
                    'new_stock' => $newStock,
                    'delta' => $qtyToReceive,
                    'user_id' => $userId,
                    'reason' => "PURCHASE_RECEIPT:{$order->order_number}",
                    'created_at' => $now,
                ]);

                DB::table('purchase_order_items')
                    ->where('id', $item->id)
                    ->update([
                        'quantity_received' => (int) $item->quantity_received + $qtyToReceive,
                        'updated_at' => $now,
                    ]);

                $lineSub = bcmul($purchaseUnitCost, (string) $qtyToReceive, 4);
                $lineTax = bcmul($lineSub, bcdiv((string) $item->tax_rate, '100', 6), 4);
                $receivedNetSubtotal = bcadd($receivedNetSubtotal, $lineSub, 4);
                $receivedNetTax = bcadd($receivedNetTax, $lineTax, 4);
            }

            if (! $anyLineReceived) {
                throw new DomainException('Debe especificar al menos una unidad válida para recepcionar.');
            }

            $allFullyReceived = DB::table('purchase_order_items')
                ->where('purchase_order_id', $orderId)
                ->whereColumn('quantity_received', '<', 'quantity_ordered')
                ->doesntExist();

            $newStatus = $allFullyReceived ? 'received' : 'partially_received';
            $invoiceNumber = $payload['supplier_invoice_number'] ?? $order->supplier_invoice_number;
            $controlNumber = $payload['supplier_control_number'] ?? ($order->supplier_control_number ?? null);
            $invoiceDate = $payload['invoice_date'] ?? ($order->invoice_date ?? $now->copy()->setTimezone('America/Caracas')->toDateString());

            $bcvSvc = app(\App\Services\Tenant\BcvExchangeRateService::class);
            $purchaseRate = isset($payload['bcv_rate']) && (float) $payload['bcv_rate'] > 0
                ? number_format((float) $payload['bcv_rate'], 4, '.', '')
                : ((float) ($order->bcv_rate ?? 0) > 1
                    ? number_format((float) $order->bcv_rate, 4, '.', '')
                    : (string) ($bcvSvc->getCurrentRate()['rate_ves'] ?? '1.0000'));

            $receivedSubtotalVes = isset($payload['subtotal_ves']) && is_numeric($payload['subtotal_ves'])
                ? number_format((float) $payload['subtotal_ves'], 2, '.', '')
                : $bcvSvc->convertUsdToVes($receivedNetSubtotal, $purchaseRate, 2);

            $receivedTaxVes = isset($payload['tax_amount_ves']) && is_numeric($payload['tax_amount_ves'])
                ? number_format((float) $payload['tax_amount_ves'], 2, '.', '')
                : $bcvSvc->convertUsdToVes($receivedNetTax, $purchaseRate, 2);

            $receivedTotalVes = bcadd($receivedSubtotalVes, $receivedTaxVes, 2);

            $poUpdate = [
                'status'                  => $newStatus,
                'supplier_invoice_number' => $invoiceNumber,
                'bcv_rate'                => $purchaseRate,
                'received_at'             => $now,
                'updated_at'              => $now,
            ];

            if (Schema::hasColumn('purchase_orders', 'supplier_control_number')) {
                $poUpdate['supplier_control_number'] = $controlNumber;
                $poUpdate['invoice_date'] = $invoiceDate;
                $poUpdate['subtotal_ves'] = bcadd((string) ($order->subtotal_ves ?? '0'), $receivedSubtotalVes, 2);
                $poUpdate['tax_amount_ves'] = bcadd((string) ($order->tax_amount_ves ?? '0'), $receivedTaxVes, 2);
                $poUpdate['total_amount_ves'] = bcadd((string) ($order->total_amount_ves ?? '0'), $receivedTotalVes, 2);
            }

            DB::table('purchase_orders')
                ->where('id', $orderId)
                ->update($poUpdate);

            // Asiento en Libro Mayor de Cuentas por Pagar (supplier_ledger_entries)
            $receivedTotal = bcadd($receivedNetSubtotal, $receivedNetTax, 4);
            $prevBalance = (string) (DB::table('supplier_ledger_entries')
                ->where('supplier_id', $supplier->id)
                ->orderByDesc('id')
                ->value('balance_after') ?? '0.0000');

            $balanceAfterInvoice = bcadd($prevBalance, $receivedTotal, 4);
            $dueDate = $supplier->payment_terms === 'credit' && (int) $supplier->credit_days > 0
                ? $now->copy()->addDays((int) $supplier->credit_days)->toDateString()
                : $now->toDateString();

            DB::table('supplier_ledger_entries')->insert([
                'uuid' => (string) Str::uuid(),
                'supplier_id' => $supplier->id,
                'purchase_order_id' => $order->id,
                'entry_type' => 'invoice',
                'reference_number' => $invoiceNumber ?: $order->order_number,
                'payment_method' => $supplier->payment_terms === 'credit' ? 'credit' : ($payload['payment_method'] ?? 'cash'),
                'amount' => $receivedTotal,
                'balance_after' => $balanceAfterInvoice,
                'due_date' => $dueDate,
                'notes' => "Recepción {$order->order_number} (IVA Crédito Fiscal: \${$receivedNetTax})",
                'created_by' => $userId,
                'created_at' => $now,
            ]);

            // Si la compra es de contado (cash), liquidar inmediatamente el saldo en el libro mayor
            if ($supplier->payment_terms === 'cash') {
                DB::table('supplier_ledger_entries')->insert([
                    'uuid' => (string) Str::uuid(),
                    'supplier_id' => $supplier->id,
                    'purchase_order_id' => $order->id,
                    'entry_type' => 'payment',
                    'reference_number' => $payload['payment_reference'] ?? "CONTADO-{$order->order_number}",
                    'payment_method' => $payload['payment_method'] ?? 'transfer_ves',
                    'amount' => '-' . $receivedTotal,
                    'balance_after' => $prevBalance,
                    'due_date' => null,
                    'notes' => "Pago de contado recepción {$order->order_number}",
                    'created_by' => $userId,
                    'created_at' => $now,
                ]);
            }

            if ($this->auditService && Schema::hasTable('audit.trail_logs')) {
                $this->auditService->record(
                    action: 'PURCHASE_ORDER_RECEIVED',
                    entityType: 'purchase_order',
                    entityId: (string) $order->uuid,
                    actorId: $userId,
                    metadata: [
                        'order_number' => $order->order_number,
                        'status' => $newStatus,
                        'received_total_usd' => $receivedTotal,
                        'input_vat_usd' => $receivedNetTax,
                    ]
                );
            }

            return $this->getPurchaseOrderById($orderId);
        });
    }

    public function recordSupplierPayment(int $supplierId, array $data, ?string $userId = null): object
    {
        return DB::transaction(function () use ($supplierId, $data, $userId) {
            $supplier = DB::table('suppliers')->where('id', $supplierId)->lockForUpdate()->first();
            if (! $supplier) {
                throw new DomainException('Proveedor no encontrado.');
            }

            $amount = number_format((float) $data['amount'], 4, '.', '');
            if (bccomp($amount, '0', 4) <= 0) {
                throw new DomainException('El monto del abono debe ser mayor a cero.');
            }

            $prevBalance = (string) (DB::table('supplier_ledger_entries')
                ->where('supplier_id', $supplierId)
                ->orderByDesc('id')
                ->value('balance_after') ?? '0.0000');

            $newBalance = bcsub($prevBalance, $amount, 4);
            $now = now('UTC');

            $entryId = DB::table('supplier_ledger_entries')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'supplier_id' => $supplierId,
                'purchase_order_id' => $data['purchase_order_id'] ?? null,
                'entry_type' => 'payment',
                'reference_number' => $data['reference_number'] ?? null,
                'payment_method' => $data['payment_method'] ?? 'pago_movil',
                'amount' => '-' . $amount,
                'balance_after' => $newBalance,
                'notes' => $data['notes'] ?? 'Abono a cuenta por pagar',
                'created_by' => $userId,
                'created_at' => $now,
            ]);

            return DB::table('supplier_ledger_entries')->where('id', $entryId)->first();
        });
    }

    public function listSupplierLedger(?int $supplierId = null): array
    {
        $query = DB::table('supplier_ledger_entries as sle')
            ->join('suppliers as s', 's.id', '=', 'sle.supplier_id')
            ->leftJoin('purchase_orders as po', 'po.id', '=', 'sle.purchase_order_id')
            ->select([
                'sle.*',
                's.business_name as supplier_name',
                's.tax_id as supplier_tax_id',
                's.phone as supplier_phone',
                's.email as supplier_email',
                's.contact_name as supplier_contact',
                'po.order_number',
            ])
            ->orderByDesc('sle.id');

        if ($supplierId) {
            $query->where('sle.supplier_id', $supplierId);
        }

        return $query->limit(100)->get()->all();
    }

    public function getPurchaseOrderById(int $orderId): object
    {
        $po = DB::table('purchase_orders as po')
            ->join('suppliers as s', 's.id', '=', 'po.supplier_id')
            ->where('po.id', $orderId)
            ->select([
                'po.*',
                's.business_name as supplier_name',
                's.tax_id as supplier_tax_id',
                's.phone as supplier_phone',
                's.email as supplier_email',
                's.contact_name as supplier_contact',
                's.payment_terms as supplier_payment_terms',
                's.credit_days as supplier_credit_days',
            ])
            ->first();

        if (! $po) {
            throw new DomainException('Orden de compra no encontrada.');
        }

        $po->items = DB::table('purchase_order_items as poi')
            ->join('product_variants as pv', 'pv.id', '=', 'poi.variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('poi.purchase_order_id', $po->id)
            ->select([
                'poi.*',
                'pv.sku',
                'pv.stock as current_stock',
                'pv.cost_price as current_cost_price',
                'p.name as product_name',
            ])
            ->get()
            ->all();

        return $po;
    }
}
