<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Commerce\CustomerAccountService;
use App\Services\Tenant\PlanFeatureGuardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CustomerAdminController extends Controller
{
    public function __construct(
        private readonly CustomerAccountService $customerService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $search = (string) $request->query('search', '');
        $debtorsOnly = filter_var($request->query('debtors_only', 'false'), FILTER_VALIDATE_BOOLEAN);

        $result = $this->customerService->listCustomers($search, $debtorsOnly);

        return response()->json([
            'success' => true,
            'data'    => $result['customers'],
            'summary' => $result['summary'],
        ], Response::HTTP_OK);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'full_name'             => ['required', 'string', 'max:150'],
            'id_number'             => ['nullable', 'string', 'max:30'],
            'phone'                 => ['nullable', 'string', 'max:30'],
            'email'                 => ['nullable', 'email', 'max:150'],
            'address'               => ['nullable', 'string', 'max:500'],
            'credit_limit'          => ['nullable', 'numeric', 'min:0'],
            'credit_blocked'        => ['nullable', 'boolean'],
            'credit_blocked_reason' => ['nullable', 'string', 'max:255'],
            'notes'                 => ['nullable', 'string', 'max:500'],
        ]);

        if ((float) ($validated['credit_limit'] ?? 0) > 0) {
            app(PlanFeatureGuardService::class)->assertCanUseCustomerCredit();
        }

        $customer = $this->customerService->upsertCustomer($validated);

        return response()->json([
            'success' => true,
            'message' => "Cliente {$customer->full_name} registrado en el directorio.",
            'data'    => $customer,
        ], Response::HTTP_CREATED);
    }

    public function update(string $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'full_name'             => ['required', 'string', 'max:150'],
            'id_number'             => ['nullable', 'string', 'max:30'],
            'phone'                 => ['nullable', 'string', 'max:30'],
            'email'                 => ['nullable', 'email', 'max:150'],
            'address'               => ['nullable', 'string', 'max:500'],
            'credit_limit'          => ['nullable', 'numeric', 'min:0'],
            'credit_blocked'        => ['nullable', 'boolean'],
            'credit_blocked_reason' => ['nullable', 'string', 'max:255'],
            'notes'                 => ['nullable', 'string', 'max:500'],
        ]);

        if ((float) ($validated['credit_limit'] ?? 0) > 0) {
            app(PlanFeatureGuardService::class)->assertCanUseCustomerCredit();
        }

        $customer = $this->customerService->upsertCustomer($validated, $id);

        return response()->json([
            'success' => true,
            'message' => 'Datos del cliente actualizados.',
            'data'    => $customer,
        ], Response::HTTP_OK);
    }

    public function show(string $id): JsonResponse
    {
        $statement = $this->customerService->getCustomerStatement($id);

        return response()->json([
            'success' => true,
            'data'    => $statement,
        ], Response::HTTP_OK);
    }

    public function recordPayment(string $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'amount'         => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['required', 'string', 'in:cash_usd,cash_ves,pago_movil,debit_card,transfer'],
            'reference'      => ['nullable', 'string', 'max:80'],
            'notes'          => ['nullable', 'string', 'max:500'],
        ]);

        $actorId = (string) ($request->user()?->uuid ?? $request->attributes->get('jwt_sub') ?? 'admin-operator');
        $result = $this->customerService->recordPaymentAbono($id, $validated, $actorId);

        return response()->json([
            'success' => true,
            'message' => 'Abono registrado exitosamente.',
            'data'    => $result,
        ], Response::HTTP_OK);
    }

    public function toggleBlock(string $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'credit_blocked'        => ['required', 'boolean'],
            'credit_blocked_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $customer = $this->customerService->toggleCreditBlock(
            $id,
            (bool) $validated['credit_blocked'],
            $validated['credit_blocked_reason'] ?? null
        );

        return response()->json([
            'success' => true,
            'message' => $customer->credit_blocked
                ? "Crédito bloqueado para {$customer->full_name}."
                : "Crédito habilitado nuevamente para {$customer->full_name}.",
            'data'    => $customer,
        ], Response::HTTP_OK);
    }

    public function syncFromOrders(): JsonResponse
    {
        $imported = $this->customerService->syncFromHistoricalOrders();

        return response()->json([
            'success' => true,
            'message' => $imported > 0
                ? "Se importaron {$imported} cliente(s) desde el historial de pedidos."
                : 'El directorio ya está sincronizado con todos los clientes de tus pedidos.',
            'data'    => ['imported_count' => $imported],
        ], Response::HTTP_OK);
    }

    public function runRemindersNow(): JsonResponse
    {
        $tenantUuid = app()->bound('current_tenant') ? (string) (app('current_tenant')->uuid ?? '') : null;
        $sent = $this->customerService->processDueRemindersForCurrentSchema($tenantUuid);

        return response()->json([
            'success' => true,
            'message' => $sent > 0
                ? "Se enviaron {$sent} recordatorio(s) de vencimiento/mora por WhatsApp y correo."
                : 'No hay créditos próximos a vencer ni vencidos pendientes de aviso hoy.',
            'data'    => ['sent_count' => $sent],
        ], Response::HTTP_OK);
    }
}
