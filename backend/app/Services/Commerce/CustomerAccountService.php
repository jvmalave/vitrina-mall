<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Services\Tenant\BcvExchangeRateService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Servicio de Dominio para Directorio de Clientes y Cuentas por Cobrar (Fiado / Crédito).
 * Soporta inicial opcional, cronograma de cuotas semanales escalonadas, amortización FIFO,
 * bloqueo de clientes riesgosos y notificaciones multicanal (WhatsApp + Email).
 */
class CustomerAccountService
{
    public function __construct(
        private readonly BcvExchangeRateService $bcvRateService,
        private readonly CreditNotificationService $creditNotifier,
        private readonly ?CommunityCreditBureauService $bureauService = null,
    ) {}

    private function bureau(): CommunityCreditBureauService
    {
        return $this->bureauService ?? app(CommunityCreditBureauService::class);
    }

    private function resolveCurrentCommunitySlug(): string
    {
        if (app()->bound('current_tenant') && ! empty(app('current_tenant')->community_slug)) {
            return (string) app('current_tenant')->community_slug;
        }

        $tenantUuid = $this->resolveCurrentTenantUuid();
        if ($tenantUuid) {
            try {
                $slug = DB::table('tenancy.tenants as t')
                    ->leftJoin('tenancy.communities as c', 'c.id', '=', 't.community_id')
                    ->where('t.uuid', $tenantUuid)
                    ->value('c.slug');
                if (! empty($slug)) {
                    return (string) $slug;
                }
            } catch (\Throwable) {
                // Fallback seguro en pruebas unitarias sin esquema central
            }
        }

        return 'general';
    }

    private function resolveCurrentTenantUuid(): ?string
    {
        if (app()->bound('current_tenant') && ! empty(app('current_tenant')->uuid)) {
            return (string) app('current_tenant')->uuid;
        }
        $row = DB::selectOne('SHOW search_path');
        if (preg_match('/tenant_([0-9a-f-]{36})/i', (string) ($row->search_path ?? ''), $m)) {
            return $m[1];
        }
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function listCustomers(string $search = '', bool $debtorsOnly = false): array
    {
        $todayCaracas = Carbon::now('America/Caracas')->toDateString();

        // Actualizar estado 'overdue' de cuotas vencidas abiertas
        CustomerLedgerEntry::where('type', 'charge')
            ->whereIn('status', ['open', 'partial'])
            ->whereNotNull('due_date')
            ->where('due_date', '<', $todayCaracas)
            ->update(['status' => 'overdue']);

        $query = Customer::query()
            ->where('is_active', true)
            ->orderByDesc('current_balance')
            ->orderBy('full_name', 'asc');

        if ($debtorsOnly) {
            $query->where('current_balance', '>', 0);
        }

        if (trim($search) !== '') {
            $term = '%' . trim($search) . '%';
            $query->where(function ($q) use ($term) {
                $q->where('full_name', 'ilike', $term)
                    ->orWhere('id_number', 'ilike', $term)
                    ->orWhere('phone', 'ilike', $term)
                    ->orWhere('email', 'ilike', $term);
            });
        }

        $rawCustomers = $query->get();
        $communitySlug = $this->resolveCurrentCommunitySlug();
        $bureau = $this->bureau();

        $customers = $rawCustomers->map(function (Customer $c) use ($communitySlug, $bureau) {
            $overdueCount = CustomerLedgerEntry::where('customer_id', $c->id)
                ->where('type', 'charge')
                ->where('status', 'overdue')
                ->count();

            $nextDue = CustomerLedgerEntry::where('customer_id', $c->id)
                ->where('type', 'charge')
                ->whereIn('status', ['open', 'partial', 'overdue'])
                ->whereNotNull('due_date')
                ->orderBy('due_date', 'asc')
                ->value('due_date');

            $isOverdue = $overdueCount > 0 && ((float) $c->current_balance) > 0;
            $c->setAttribute('overdue_count', $overdueCount);
            $c->setAttribute('next_due_date', $nextDue);
            $c->setAttribute('is_overdue', $isOverdue);

            if ($isOverdue && ! empty($c->id_number)) {
                try {
                    $oldestDue = CustomerLedgerEntry::where('customer_id', $c->id)
                        ->where('type', 'charge')
                        ->where('status', 'overdue')
                        ->whereNotNull('due_date')
                        ->orderBy('due_date', 'asc')
                        ->value('due_date');
                    $daysLate = $oldestDue ? max(1, (int) Carbon::parse($oldestDue)->diffInDays(Carbon::now('America/Caracas'))) : 1;
                    $bureau->syncOverdueStatus($communitySlug, $c->id_number, $overdueCount, $daysLate);
                } catch (\Throwable) {
                    // No interrumpir listado si el esquema mall no está disponible en pruebas aisladas
                }
            }

            return $c;
        });

        try {
            $snapshots = $bureau->getRiskSnapshotsBatch(
                $communitySlug,
                $customers->pluck('id_number')->all()
            );
            $customers->each(function (Customer $c) use ($snapshots, $bureau) {
                $norm = $bureau->normalizeIdNumber($c->id_number);
                $c->setAttribute('community_risk', ($norm && isset($snapshots[$norm]))
                    ? $snapshots[$norm]
                    : $bureau->getRiskSnapshot('general', null));
            });
        } catch (\Throwable) {
            // Fallback seguro
        }

        $totals = DB::table('customers')
            ->where('is_active', true)
            ->selectRaw('
                COUNT(*) as total_customers,
                COUNT(*) FILTER (WHERE current_balance > 0) as debtors_count,
                COUNT(*) FILTER (WHERE credit_blocked = true) as blocked_count,
                COALESCE(SUM(current_balance), 0) as total_receivable_usd
            ')
            ->first();

        $totalReceivableUsd = bcadd((string) ($totals->total_receivable_usd ?? '0'), '0', 4);
        $bcvInfo = $this->bcvRateService->getCurrentRate();
        $totalReceivableVes = $this->bcvRateService->convertUsdToVes($totalReceivableUsd, $bcvInfo['rate_ves'], 2);

        return [
            'customers' => $customers,
            'summary'   => [
                'total_customers'      => (int) ($totals->total_customers ?? 0),
                'debtors_count'        => (int) ($totals->debtors_count ?? 0),
                'blocked_count'        => (int) ($totals->blocked_count ?? 0),
                'total_receivable_usd' => $totalReceivableUsd,
                'total_receivable_ves' => $totalReceivableVes,
                'exchange_rate'        => $bcvInfo,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function upsertCustomer(array $data, ?string $customerId = null): Customer
    {
        $isBlocked = (bool) ($data['credit_blocked'] ?? false);
        $blockedReason = $isBlocked
            ? (trim((string) ($data['credit_blocked_reason'] ?? '')) ?: 'Bloqueo preventivo por riesgo crediticio / mora')
            : null;

        $payload = [
            'full_name'             => trim((string) $data['full_name']),
            'id_number'             => ! empty($data['id_number']) ? strtoupper(trim((string) $data['id_number'])) : null,
            'phone'                 => ! empty($data['phone']) ? trim((string) $data['phone']) : null,
            'email'                 => ! empty($data['email']) ? strtolower(trim((string) $data['email'])) : null,
            'address'               => ! empty($data['address']) ? trim((string) $data['address']) : null,
            'credit_limit'          => number_format((float) ($data['credit_limit'] ?? 0), 4, '.', ''),
            'custom_initial_percent'=> array_key_exists('custom_initial_percent', $data) && $data['custom_initial_percent'] !== null && $data['custom_initial_percent'] !== '' ? max(0, min(90, (int) $data['custom_initial_percent'])) : null,
            'credit_blocked'        => $isBlocked,
            'credit_blocked_reason' => $blockedReason,
            'notes'                 => ! empty($data['notes']) ? trim((string) $data['notes']) : null,
        ];

        if ($customerId !== null) {
            /** @var Customer $customer */
            $customer = Customer::findOrFail($customerId);
            $customer->update($payload);
            return $customer->fresh();
        }

        return Customer::create(array_merge($payload, [
            'id'              => (string) Str::uuid(),
            'current_balance' => '0.0000',
            'is_active'       => true,
        ]));
    }

    public function toggleCreditBlock(string $customerId, bool $blocked, ?string $reason = null): Customer
    {
        /** @var Customer $customer */
        $customer = Customer::findOrFail($customerId);
        $customer->credit_blocked = $blocked;
        $customer->credit_blocked_reason = $blocked
            ? (trim((string) $reason) !== '' ? trim((string) $reason) : 'Bloqueado por historial de mora / riesgo')
            : null;
        $customer->save();

        return $customer->fresh();
    }

    /**
     * Registra un cargo a crédito desglosado en N cuotas semanales con fechas de vencimiento
     * individuales (ej. +7 días, +14 días, +21 días...) y notificación multicanal.
     */
    public function recordCreditCharge(
        string $customerId,
        string $financedAmountUsd,
        ?string $orderId = null,
        ?string $notes = null,
        ?string $actorId = null,
        ?string $firstDueDate = null,
        int $installmentsCount = 1,
        string $installmentFrequency = 'weekly',
        string $orderNumber = '',
        string $initialDownPaymentUsd = '0.0000',
        string $initialPaymentMethod = 'pos_cash_usd',
        string $grandTotalUsd = '0.0000',
        array $productLines = [],
        string $subtotalUsd = '0.0000',
        string $discountUsd = '0.0000',
        string $taxUsd = '0.0000'
    ): CustomerLedgerEntry {
        $tenantUuid = $this->resolveCurrentTenantUuid();

        return DB::transaction(function () use (
            $customerId,
            $financedAmountUsd,
            $orderId,
            $notes,
            $actorId,
            $firstDueDate,
            $installmentsCount,
            $installmentFrequency,
            $orderNumber,
            $initialDownPaymentUsd,
            $initialPaymentMethod,
            $grandTotalUsd,
            $productLines,
            $subtotalUsd,
            $discountUsd,
            $taxUsd,
            $tenantUuid
        ) {
            /** @var Customer $customer */
            $customer = Customer::query()->where('id', $customerId)->lockForUpdate()->firstOrFail();

            if ($customer->credit_blocked) {
                $reason = $customer->credit_blocked_reason ?: 'Historial de mora';
                throw ValidationException::withMessages([
                    'customer_id' => ["Crédito bloqueado para {$customer->full_name} ({$reason}). Regulariza su estado antes de otorgar otro fiado."],
                ]);
            }

            $charge = bcadd($financedAmountUsd, '0', 4);
            if (bccomp($charge, '0.0000', 4) <= 0) {
                throw ValidationException::withMessages([
                    'amount' => ['El monto financiado a crédito debe ser mayor a cero.'],
                ]);
            }

            $currentBal = bcadd((string) $customer->current_balance, '0', 4);
            $creditLimit = bcadd((string) $customer->credit_limit, '0', 4);
            $newTotalBalance = bcadd($currentBal, $charge, 4);

            if (bccomp($creditLimit, '0.0000', 4) === 1 && bccomp($newTotalBalance, $creditLimit, 4) === 1) {
                throw ValidationException::withMessages([
                    'customer_id' => [
                        "El crédito excede el límite configurado para {$customer->full_name} (Límite: $" . number_format((float) $creditLimit, 2) . ", Saldo proyectado: $" . number_format((float) $newTotalBalance, 2) . ").",
                    ],
                ]);
            }

            $cuotas = max(1, $installmentsCount);
            $baseStart = $firstDueDate
                ? Carbon::parse($firstDueDate, 'America/Caracas')->startOfDay()
                : Carbon::now('America/Caracas')->addDays(7)->startOfDay();

            // Calcular cuota base con BCMath y ajustar centavos en la última cuota
            $baseInstallment = bcdiv($charge, (string) $cuotas, 2);
            $baseInstallment4 = bcadd($baseInstallment, '0', 4);
            $runningBalance = $currentBal;
            $allocatedSum = '0.0000';
            $createdEntries = [];
            $installmentSchedule = [];

            for ($i = 1; $i <= $cuotas; $i++) {
                if ($i < $cuotas) {
                    $installmentAmt = $baseInstallment4;
                    $allocatedSum = bcadd($allocatedSum, $installmentAmt, 4);
                } else {
                    $installmentAmt = bcsub($charge, $allocatedSum, 4);
                }

                $dueCarbon = $baseStart->copy()->addDays(7 * ($i - 1));
                $runningBalance = bcadd($runningBalance, $installmentAmt, 4);

                $cuotaLabel = $cuotas > 1
                    ? "Cuota {$i}/{$cuotas} · {$orderNumber}"
                    : ($notes ?? "Venta a crédito {$orderNumber}");

                $installmentSchedule[] = [
                    'number'   => $i,
                    'total'    => $cuotas,
                    'due_date' => $dueCarbon->toDateString(),
                    'amount'   => $installmentAmt,
                ];

                $createdEntries[] = CustomerLedgerEntry::create([
                    'customer_id'           => $customer->id,
                    'order_id'              => $orderId,
                    'type'                  => 'charge',
                    'amount'                => $installmentAmt,
                    'balance_after'         => $runningBalance,
                    'payment_method'        => 'pos_credit',
                    'due_date'              => $dueCarbon->toDateString(),
                    'installments_count'    => $cuotas,
                    'installment_frequency' => $installmentFrequency,
                    'status'                => 'open',
                    'notes'                 => $cuotaLabel,
                    'created_by'            => $actorId,
                ]);
            }

            // Registrar nota informativa si hubo pago de inicial en el mostrador
            if (bccomp($initialDownPaymentUsd, '0.0000', 4) === 1) {
                CustomerLedgerEntry::create([
                    'customer_id'    => $customer->id,
                    'order_id'       => $orderId,
                    'type'           => 'payment',
                    'amount'         => $initialDownPaymentUsd,
                    'balance_after'  => $runningBalance,
                    'payment_method' => $initialPaymentMethod,
                    'status'         => 'paid',
                    'notes'          => "Inicial pagada en tienda ({$orderNumber})",
                    'created_by'     => $actorId,
                ]);
            }

            $customer->current_balance = $runningBalance;
            $customer->save();

            // Construir entry resumen para el mensaje de notificación con el monto total financiado
            $summaryEntry = new CustomerLedgerEntry([
                'customer_id'        => $customer->id,
                'order_id'           => $orderId,
                'amount'             => $charge,
                'balance_after'      => $runningBalance,
                'due_date'           => $baseStart->toDateString(),
                'installments_count' => $cuotas,
            ]);

            $custSnapshot = $customer->fresh();
            $notifier = $this->creditNotifier;
            $refOrder = $orderNumber !== '' ? $orderNumber : ($orderId ?? 'CREDITO');

            $resolvedGrandTotal = bccomp($grandTotalUsd, '0.0000', 4) === 1 ? $grandTotalUsd : $charge;

            DB::afterCommit(static function () use (
                $notifier,
                $custSnapshot,
                $summaryEntry,
                $refOrder,
                $tenantUuid,
                $resolvedGrandTotal,
                $initialDownPaymentUsd,
                $installmentSchedule,
                $productLines,
                $subtotalUsd,
                $discountUsd,
                $taxUsd
            ): void {
                $notifier->notifyCreditGranted(
                    $custSnapshot,
                    $summaryEntry,
                    $refOrder,
                    $tenantUuid,
                    $resolvedGrandTotal,
                    $initialDownPaymentUsd,
                    $installmentSchedule,
                    $productLines,
                    $subtotalUsd,
                    $discountUsd,
                    $taxUsd
                );
            });

            return $createdEntries[0];
        });
    }

    /**
     * Registra un abono parcial o pago total, amortizando cuotas abiertas en orden cronológico
     * y enviando comprobante inmediato por WhatsApp y Correo.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function recordPaymentAbono(string $customerId, array $data, ?string $actorId = null): array
    {
        $tenantUuid = $this->resolveCurrentTenantUuid();

        return DB::transaction(function () use ($customerId, $data, $actorId, $tenantUuid) {
            /** @var Customer $customer */
            $customer = Customer::query()->where('id', $customerId)->lockForUpdate()->firstOrFail();

            $currentBal = bcadd((string) $customer->current_balance, '0', 4);
            $paymentAmount = number_format((float) $data['amount'], 4, '.', '');

            if (bccomp($paymentAmount, '0.0000', 4) <= 0) {
                throw ValidationException::withMessages([
                    'amount' => ['El monto del abono debe ser mayor a cero.'],
                ]);
            }

            if (bccomp($paymentAmount, $currentBal, 4) === 1) {
                throw ValidationException::withMessages([
                    'amount' => [
                        'El abono ($' . number_format((float) $paymentAmount, 2) . ') no puede superar el saldo pendiente ($' . number_format((float) $currentBal, 2) . ').',
                    ],
                ]);
            }

            $newBalance = bcsub($currentBal, $paymentAmount, 4);
            if (bccomp($newBalance, '0.0000', 4) === -1) {
                $newBalance = '0.0000';
            }

            $customer->current_balance = $newBalance;
            $customer->save();

            // Amortizar cuotas abiertas por orden de vencimiento
            if (bccomp($newBalance, '0.0000', 4) === 0) {
                CustomerLedgerEntry::where('customer_id', $customer->id)
                    ->where('type', 'charge')
                    ->whereIn('status', ['open', 'partial', 'overdue'])
                    ->update(['status' => 'paid']);
            } else {
                $remainingToApply = $paymentAmount;
                $openCharges = CustomerLedgerEntry::where('customer_id', $customer->id)
                    ->where('type', 'charge')
                    ->whereIn('status', ['open', 'partial', 'overdue'])
                    ->orderBy('due_date', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();

                foreach ($openCharges as $ch) {
                    if (bccomp($remainingToApply, '0.0000', 4) <= 0) {
                        break;
                    }
                    $chAmt = bcadd((string) $ch->amount, '0', 4);
                    if (bccomp($remainingToApply, $chAmt, 4) >= 0) {
                        $ch->status = 'paid';
                        $ch->save();
                        $remainingToApply = bcsub($remainingToApply, $chAmt, 4);
                    } else {
                        $ch->status = 'partial';
                        $ch->save();
                        $remainingToApply = '0.0000';
                    }
                }
            }

            // Cierre automático: si una orden credit_active/credit_pending ya no tiene cargos pendientes, pasarla a paid
            $activeCreditOrderIds = CustomerLedgerEntry::where('customer_id', $customer->id)
                ->where('type', 'charge')
                ->whereNotNull('order_id')
                ->pluck('order_id')
                ->unique();

            foreach ($activeCreditOrderIds as $ordId) {
                $stillOpen = CustomerLedgerEntry::where('customer_id', $customer->id)
                    ->where('order_id', $ordId)
                    ->where('type', 'charge')
                    ->whereIn('status', ['pending', 'partial', 'overdue'])
                    ->exists();
                if (! $stillOpen) {
                    \App\Models\Order::where('id', $ordId)
                        ->whereIn('status', ['credit_active', 'credit_pending'])
                        ->update(['status' => 'paid']);
                }
            }

            // Sincronizar comportamiento en el Buró Comunitario (esquema mall)
            if (! empty($customer->id_number)) {
                try {
                    $remainingOverdue = CustomerLedgerEntry::where('customer_id', $customer->id)
                        ->where('type', 'charge')
                        ->where('status', 'overdue')
                        ->count();
                    $creditCompleted = bccomp($newBalance, '0.0000', 4) === 0;
                    $this->bureau()->recordPaymentBehavior(
                        communitySlug: $this->resolveCurrentCommunitySlug(),
                        rawIdNumber: $customer->id_number,
                        wasOnTime: $remainingOverdue === 0,
                        daysLate: 0,
                        creditCompleted: $creditCompleted,
                        remainingOverdueCount: $remainingOverdue
                    );
                } catch (\Throwable) {
                    // No revertir el abono contable si falla el registro comunitario
                }
            }

            $entry = CustomerLedgerEntry::create([
                'customer_id'    => $customer->id,
                'order_id'       => null,
                'type'           => 'payment',
                'amount'         => $paymentAmount,
                'balance_after'  => $newBalance,
                'payment_method' => $data['payment_method'] ?? 'cash_usd',
                'reference'      => ! empty($data['reference']) ? trim((string) $data['reference']) : null,
                'status'         => 'paid',
                'notes'          => ! empty($data['notes']) ? trim((string) $data['notes']) : 'Abono a cuenta por cobrar',
                'created_by'     => $actorId,
            ]);

            $custSnapshot = $customer->fresh();
            $entrySnapshot = $entry->fresh();
            $notifier = $this->creditNotifier;

            DB::afterCommit(static function () use ($notifier, $custSnapshot, $entrySnapshot, $tenantUuid): void {
                $notifier->notifyPaymentAbono($custSnapshot, $entrySnapshot, $tenantUuid);
            });

            return [
                'customer' => $custSnapshot,
                'entry'    => $entrySnapshot,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getCustomerStatement(string $customerId): array
    {
        /** @var Customer $customer */
        $customer = Customer::with('ledgerEntries')->findOrFail($customerId);

        return [
            'customer' => $customer,
            'entries'  => $customer->ledgerEntries,
        ];
    }

    public function syncFromHistoricalOrders(): int
    {
        $orders = DB::table('orders')
            ->select(['customer_name', 'customer_email', 'customer_phone'])
            ->whereNotNull('customer_name')
            ->where('customer_name', '!=', '')
            ->where('customer_name', '!=', 'Cliente Mostrador')
            ->orderByDesc('created_at')
            ->get();

        $imported = 0;

        foreach ($orders as $ord) {
            $name = trim((string) $ord->customer_name);
            $email = strtolower(trim((string) ($ord->customer_email ?? '')));
            $phone = trim((string) ($ord->customer_phone ?? ''));

            if ($email === 'mostrador@vitrinamall.local') {
                $email = '';
            }
            if ($phone === '00000000000') {
                $phone = '';
            }

            $existsQuery = Customer::query();
            if ($email !== '' && $phone !== '') {
                $existsQuery->where(function ($q) use ($email, $phone) {
                    $q->where('email', $email)->orWhere('phone', $phone);
                });
            } elseif ($email !== '') {
                $existsQuery->where('email', $email);
            } elseif ($phone !== '') {
                $existsQuery->where('phone', $phone);
            } else {
                $existsQuery->where('full_name', 'ilike', $name);
            }

            if ($existsQuery->exists()) {
                continue;
            }

            Customer::create([
                'id'              => (string) Str::uuid(),
                'full_name'       => $name,
                'phone'           => $phone !== '' ? $phone : null,
                'email'           => $email !== '' ? $email : null,
                'credit_limit'    => '0.0000',
                'credit_blocked'  => false,
                'current_balance' => '0.0000',
                'notes'           => 'Importado automáticamente desde historial de pedidos',
                'is_active'       => true,
            ]);
            $imported++;
        }

        return $imported;
    }

    public function processDueRemindersForCurrentSchema(?string $tenantUuid = null): int
    {
        $today = Carbon::now('America/Caracas')->startOfDay();
        $todayStr = $today->toDateString();
        $tomorrowStr = $today->copy()->addDay()->toDateString();

        $charges = CustomerLedgerEntry::with('customer')
            ->where('type', 'charge')
            ->whereIn('status', ['open', 'partial', 'overdue'])
            ->whereNotNull('due_date')
            ->where('due_date', '<=', $tomorrowStr)
            ->where(function ($q) use ($todayStr) {
                $q->whereNull('last_reminded_at')
                    ->orWhere('last_reminded_at', '<', $todayStr);
            })
            ->get();

        $sentCount = 0;

        foreach ($charges as $entry) {
            $customer = $entry->customer;
            if (! $customer || ((float) $customer->current_balance) <= 0.009) {
                $entry->status = 'paid';
                $entry->save();
                continue;
            }

            $dueDate = Carbon::parse((string) $entry->due_date, 'America/Caracas')->startOfDay();

            if ($dueDate->equalTo($today->copy()->addDay())) {
                $stage = 'upcoming_1d';
                $daysOverdue = 0;
            } elseif ($dueDate->equalTo($today)) {
                $stage = 'due_today';
                $daysOverdue = 0;
            } else {
                $stage = 'overdue';
                $daysOverdue = max(1, (int) $dueDate->diffInDays($today));
                $entry->status = 'overdue';
            }

            $this->creditNotifier->notifyDueReminder($customer, $entry, $stage, $daysOverdue, $tenantUuid);

            $entry->last_reminded_at = $todayStr;
            $entry->save();
            $sentCount++;
        }

        return $sentCount;
    }
}
