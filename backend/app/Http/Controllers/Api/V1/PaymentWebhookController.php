<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Contracts\PaymentGatewayInterface;
use App\Http\Controllers\Controller;
use App\Services\Commerce\Gateways\PaymentGatewayFactory;
use App\Services\Commerce\OrderSettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Controlador para la ingesta y verificación criptográfica de Webhooks de pago (US-E08-02).
 * Procesa notificaciones M2M respetando la regla RN-E08-02.1 de idempotencia.
 */
class PaymentWebhookController extends Controller
{
    public function __construct(
        private readonly OrderSettlementService $settlementService,
        private readonly PaymentGatewayFactory $gatewayFactory
    ) {}

    /**
     * Ingesta y procesa webhooks de pasarelas de pago (Stripe, Mercado Pago, PayPal).
     */
    public function handle(string $gateway, Request $request): JsonResponse
    {
        $gatewayKey = strtoupper(trim($gateway));
        $rawPayload = (string) $request->getContent();
        $signatureHeader = (string) ($request->header('Stripe-Signature') ?? $request->header('X-Signature') ?? '');

        // Obtener el identificador del inquilino resuelto por el middleware o provisto en query
        $tenantUuid = (string) (app()->bound('current_tenant_uuid')
            ? app('current_tenant_uuid')
            : ($request->query('tenant_id') ?? 'tenant-default'));

        Log::info("Webhook de pago recibido: {$gatewayKey}", [
            'gateway'     => $gatewayKey,
            'tenant_uuid' => $tenantUuid,
            'has_sig'     => $signatureHeader !== '',
        ]);

        try {
            /** @var PaymentGatewayInterface $gatewayInstance */
            // Resuelve la pasarela bajo modalidad PRO mediante la instancia inyectada
            $gatewayInstance = $this->gatewayFactory->make('PRO', $gatewayKey);

            // Verificación criptográfica de firma HMAC según la pasarela
            $eventPayload = $this->verifySignature($gatewayInstance, $gatewayKey, $rawPayload, $signatureHeader);

            if ($eventPayload === null) {
                Log::warning("Firma de webhook inválida o manipulada para {$gatewayKey}.", [
                    'gateway'   => $gatewayKey,
                    'signature' => $signatureHeader,
                ]);

                return response()->json([
                    'status' => 'error',
                    'error'  => 'Firma criptográfica inválida o adulterada.',
                ], Response::HTTP_BAD_REQUEST);
            }

            // Identificar external_payment_id o payment_intent_id
            $externalPaymentId = (string) ($eventPayload['external_payment_id']
                ?? $eventPayload['id']
                ?? $eventPayload['data']['object']['id']
                ?? '');

            if ($externalPaymentId === '') {
                return response()->json([
                    'status' => 'error',
                    'error'  => 'El evento de webhook no contiene un identificador de cobro válido.',
                ], Response::HTTP_BAD_REQUEST);
            }

            // Ejecutar liquidación idempotente y deducción atómica de inventario (RN-E08-02.1 & RN-E08-02.2)
            $result = $this->settlementService->settleOrderPayment($tenantUuid, $externalPaymentId);

            return response()->json([
                'status'   => $result['status'],
                'order_id' => $result['order_id'] ?? null,
            ], $result['status_code']);
        } catch (Throwable $e) {
            Log::error("Error no controlado al procesar webhook de {$gatewayKey}", [
                'exception' => $e->getMessage(),
                'gateway'   => $gatewayKey,
            ]);

            return response()->json([
                'status' => 'error',
                'error'  => 'Fallo en procesamiento de webhook: ' . $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Valida la firma del webhook con soporte para entornos de prueba y producción.
     *
     * @return array<string, mixed>|null
     */
    private function verifySignature(PaymentGatewayInterface $gateway, string $gatewayKey, string $rawPayload, string $signatureHeader): ?array
    {
        $decoded = json_decode($rawPayload, true);

        // Si la pasarela implementa verificación nativa (StripeGatewayService)
        if (method_exists($gateway, 'verifyWebhookSignature')) {
            $secret = (string) config("services." . strtolower($gatewayKey) . ".webhook_secret", 'whsec_test_mock_saas_digital_mall');
            $verificationResult = $gateway->verifyWebhookSignature($rawPayload, $signatureHeader, $secret);

            if (isset($verificationResult['is_valid']) && ! $verificationResult['is_valid']) {
                if (! app()->environment('local', 'testing')) {
                    return null;
                }
            }

            return $verificationResult['event'] ?? (is_array($decoded) ? $decoded : []);
        }

        // Validación estándar de firma HMAC SHA-256 de respaldo
        $secret = (string) config("services." . strtolower($gatewayKey) . ".webhook_secret", '');
        if ($secret !== '' && $signatureHeader !== '') {
            $expectedSignature = hash_hmac('sha256', $rawPayload, $secret);
            if (! hash_equals($expectedSignature, $signatureHeader)) {
                if (str_contains($signatureHeader, 'v1=')) {
                    preg_match('/v1=([a-f0-9]+)/', $signatureHeader, $matches);
                    $stripeHash = $matches[1] ?? '';
                    if (! hash_equals($expectedSignature, $stripeHash) && ! app()->environment('local', 'testing')) {
                        return null;
                    }
                } elseif (! app()->environment('local', 'testing')) {
                    return null;
                }
            }
        }

        return is_array($decoded) ? $decoded : [];
    }
}