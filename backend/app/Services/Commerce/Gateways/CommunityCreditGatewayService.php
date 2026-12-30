<?php

declare(strict_types=1);

namespace App\Services\Commerce\Gateways;

use App\Contracts\PaymentGatewayInterface;
use App\DTOs\PaymentSessionDTO;
use App\Models\Customer;
use App\Models\Order;
use App\Services\Commerce\CommunityCreditBureauService;
use App\Services\Commerce\CreditApplicationService;
use App\Services\Tenant\TenantSettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Estrategia de checkout para Crédito / Fiado Comunitario.
 * - Carril A (Solicitud Abierta): deja la orden en CREDIT_REQUESTED (sin recibo de pago en Pedidos y Pagos).
 * - Carril B (Lista de Confianza): salta la evaluación y pasa a CREDIT_APPROVED_AWAITING_DOWN_PAYMENT
 *   (o directo a CREDIT_ACTIVE si el cliente tiene beneficio de Inicial 0%).
 */
class CommunityCreditGatewayService implements PaymentGatewayInterface
{
    public function __construct(
        private readonly TenantSettingsService $tenantSettingsService,
        private readonly CommunityCreditBureauService $bureauService,
        private readonly CreditApplicationService $creditApplicationService,
    ) {}

    public function createCharge(Order $order, array $context = []): PaymentSessionDTO
    {
        $tenantUuid = app()->bound('current_tenant') ? (string) app('current_tenant')->uuid : '';
        $settings = $tenantUuid !== '' ? $this->tenantSettingsService->getAdminSettingsByUuid($tenantUuid) : null;
        $creditCfg = $settings['credit'] ?? [];
        $communitySlug = (string) ($settings['community_slug'] ?? 'general');

        if (empty($creditCfg['allowed_by_plan']) || empty($creditCfg['enabled']) || empty($creditCfg['allow_online'])) {
            throw ValidationException::withMessages([
                'payment_method' => ['Esta tienda no tiene habilitadas las solicitudes de crédito en línea en este momento.'],
            ]);
        }

        $req = $context['credit_request'] ?? [];
        $rawIdNumber = (string) ($req['id_number'] ?? '');
        $normalizedId = $this->bureauService->normalizeIdNumber($rawIdNumber);

        if ($normalizedId === null) {
            throw ValidationException::withMessages([
                'credit_request.id_number' => ['Debes ingresar una cédula o RIF válido para solicitar crédito comunitario.'],
            ]);
        }

        $maxInstallments = max(1, (int) ($creditCfg['max_installments'] ?? 4));
        $installments = max(1, min($maxInstallments, (int) ($req['installments_count'] ?? 1)));
        $storeMinInitial = max(0, min(90, (int) ($creditCfg['default_initial_percent'] ?? 0)));

        // 1. Consultar Buró Comunitario
        $risk = $this->bureauService->getRiskSnapshot($communitySlug, $normalizedId);
        if (! empty($creditCfg['auto_block_high_risk']) && ($risk['risk_level'] ?? 'neutral') === 'high_risk') {
            throw ValidationException::withMessages([
                'payment_method' => [
                    'No es posible procesar tu solicitud de crédito en este momento porque registras cuotas vencidas activas en la comunidad. Ponte al día para rehabilitar tu beneficio.',
                ],
            ]);
        }

        // 2. Verificar cliente local / Lista de Confianza
        $existingCustomer = Customer::query()
            ->where('is_active', true)
            ->where(function ($q) use ($rawIdNumber, $normalizedId) {
                $q->whereRaw("REGEXP_REPLACE(UPPER(COALESCE(id_number, '')), '[^A-Z0-9]', '', 'g') = ?", [$normalizedId])
                    ->orWhere('id_number', strtoupper(trim($rawIdNumber)));
            })
            ->first();

        if ($existingCustomer && $existingCustomer->credit_blocked) {
            throw ValidationException::withMessages([
                'payment_method' => ['Tu línea de crédito en esta tienda se encuentra temporalmente restringida.'],
            ]);
        }

        $isTrusted = $existingCustomer !== null && (float) $existingCustomer->credit_limit > 0;
        $onlineMode = (string) ($creditCfg['online_mode'] ?? 'trusted_only');

        if ($onlineMode === 'trusted_only' && ! $isTrusted) {
            throw ValidationException::withMessages([
                'payment_method' => ['Esta tienda solo habilita crédito en línea para clientes en su Lista de Confianza.'],
            ]);
        }

        // Determinar inicial mínima aplicable (beneficio individual si es de confianza, o mínimo de tienda)
        $effectiveMinInitial = ($isTrusted && $existingCustomer->custom_initial_percent !== null)
            ? max(0, min(90, (int) $existingCustomer->custom_initial_percent))
            : $storeMinInitial;

        $proposedInitial = isset($req['initial_percent']) && $req['initial_percent'] !== ''
            ? (int) $req['initial_percent']
            : $effectiveMinInitial;

        if ($proposedInitial < $effectiveMinInitial) {
            throw ValidationException::withMessages([
                'credit_request.initial_percent' => ["La inicial mínima requerida es del {$effectiveMinInitial}%."],
            ]);
        }

        $initialPercent = min(90, $proposedInitial);
        $grandTotal = (float) $order->grand_total;
        $downPayment = round($grandTotal * ($initialPercent / 100), 2);
        $financed = round(max(0, $grandTotal - $downPayment), 2);

        // Validar cupo disponible si aplica Carril B (Lista de Confianza)
        $qualifiesForFastTrack = false;
        if ($isTrusted) {
            $projectedBalance = bcadd((string) $existingCustomer->current_balance, number_format($financed, 2, '.', ''), 4);
            if (bccomp($projectedBalance, (string) $existingCustomer->credit_limit, 4) <= 0) {
                $qualifiesForFastTrack = true;
            } elseif ($onlineMode === 'trusted_only') {
                $available = bcsub((string) $existingCustomer->credit_limit, (string) $existingCustomer->current_balance, 2);
                throw ValidationException::withMessages([
                    'payment_method' => ["El monto a financiar supera tu cupo de crédito disponible (\${$available} USD)."],
                ]);
            }
        }

        $publicToken = Str::random(40);
        $billing = is_array($order->billing_address) ? $order->billing_address : [];
        $billing['credit_request'] = [
            'type'               => 'credit_request',
            'lane'               => $qualifiesForFastTrack ? 'trusted_fast_track' : 'open_application',
            'id_number'          => strtoupper(trim($rawIdNumber)),
            'installments_count' => $installments,
            'initial_percent'    => $initialPercent,
            'customer_notes'     => trim((string) ($req['notes'] ?? '')),
            'community_risk'     => $risk,
        ];

        $now = now('America/Caracas');

        if ($qualifiesForFastTrack) {
            // CARRIL B: Lista de Confianza
            $order->loadMissing('items.variant');
            $stockAudit = $this->creditApplicationService->auditOrderStock($order);
            $validityHours = $stockAudit['has_critical_stock'] ? 12 : 24;

            if ($downPayment <= 0) {
                // Beneficio Inicial 0% -> pasa directo a CREDIT_ACTIVE
                $order->update([
                    'status'                     => CreditApplicationService::STATUS_CREDIT_ACTIVE,
                    'credit_public_token'        => $publicToken,
                    'credit_down_payment_amount' => '0.00',
                    'credit_financed_amount'     => number_format($financed, 2, '.', ''),
                    'credit_installments_count'  => $installments,
                    'credit_approved_at'         => $now,
                    'credit_terms_accepted_at'   => $now,
                    'billing_address'            => $billing,
                ]);

                $this->creditApplicationService->activateCreditLedger(
                    $order,
                    strtoupper(trim($rawIdNumber)),
                    $financed,
                    $installments
                );

                $nextStatus = CreditApplicationService::STATUS_CREDIT_ACTIVE;
                $instructions = '¡Crédito pre-aprobado con Inicial 0%! Tu pedido está activo y listo para despacho.';
            } else {
                // Lista de Confianza con inicial > 0% -> directo a Paso 3 (Aceptar y Pagar Inicial Electrónica)
                $order->update([
                    'status'                     => CreditApplicationService::STATUS_APPROVED_AWAITING_DOWN_PAYMENT,
                    'credit_public_token'        => $publicToken,
                    'credit_down_payment_amount' => number_format($downPayment, 2, '.', ''),
                    'credit_financed_amount'     => number_format($financed, 2, '.', ''),
                    'credit_installments_count'  => $installments,
                    'credit_approved_at'         => $now,
                    'credit_approval_expires_at' => $now->copy()->addHours($validityHours),
                    'billing_address'            => $billing,
                ]);

                $nextStatus = CreditApplicationService::STATUS_APPROVED_AWAITING_DOWN_PAYMENT;
                $instructions = "Crédito pre-aprobado por Lista de Confianza. Acepta las condiciones y reporta tu inicial (\${$downPayment} USD) en las próximas {$validityHours} horas.";
            }
        } else {
            // CARRIL A: Solicitud Abierta (NO entra a Pedidos y Pagos ni reserva stock todavía)
            $order->update([
                'status'                     => CreditApplicationService::STATUS_REQUESTED,
                'credit_public_token'        => $publicToken,
                'credit_down_payment_amount' => number_format($downPayment, 2, '.', ''),
                'credit_financed_amount'     => number_format($financed, 2, '.', ''),
                'credit_installments_count'  => $installments,
                'billing_address'            => $billing,
            ]);

            $nextStatus = CreditApplicationService::STATUS_REQUESTED;
            $instructions = 'Tu solicitud de crédito fue recibida. El comercio te responderá en un máximo de 12 horas por WhatsApp y correo.';
        }

        return new PaymentSessionDTO(
            paymentTier: (string) ($order->payment_tier ?: 'single'),
            paymentMethod: 'credit',
            paymentIntentId: 'credit_req_' . Str::lower(Str::random(12)),
            clientSecret: null,
            redirectUrl: null,
            metadata: [
                'status'                     => $nextStatus,
                'lane'                       => $qualifiesForFastTrack ? 'trusted_fast_track' : 'open_application',
                'credit_public_token'        => $publicToken,
                'initial_percent'            => $initialPercent,
                'credit_down_payment_amount' => number_format($downPayment, 2, '.', ''),
                'credit_financed_amount'     => number_format($financed, 2, '.', ''),
                'installments_count'         => $installments,
                'community_risk'             => $risk,
                'instructions'               => $instructions,
            ]
        );
    }

    public function handleWebhook(Request $request): array
    {
        return ['status' => 'ignored'];
    }

    public function refund(string $transactionId, string $amount): bool
    {
        return false;
    }
}
