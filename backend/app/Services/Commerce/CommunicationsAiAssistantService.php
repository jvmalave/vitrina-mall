<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Models\Order;
use App\Models\PrivateConversation;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Services\AI\Contracts\AiProviderInterface;
use App\Services\AI\VitrinaAiStudioService;
use App\Services\Tenant\TenantSettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Orquestador del Asistente de Respuestas con IA (Etapa 3 - Plan Consolidado).
 * Aplica doble compuerta (Plan nivel >= 3 + interruptor ai_assistant_enabled),
 * descuenta 1 Crédito IA atómicamente y arma contexto verificado sin fuga de PII.
 */
class CommunicationsAiAssistantService
{
    public function __construct(
        private readonly TenantSettingsService $tenantSettingsService,
        private readonly VitrinaAiStudioService $aiStudioService,
        private readonly AiProviderInterface $aiProvider,
    ) {}

    /**
     * Retorna el estado de gobernanza y créditos IA disponibles para la Bandeja de Comunicaciones.
     *
     * @return array<string, mixed>
     */
    public function getAssistantStatus(): array
    {
        $gate = $this->resolveAiGate();
        $tenantUuid = $this->resolveCurrentTenantUuid();
        $credits = $this->aiStudioService->getCreditsStatus($tenantUuid);

        return [
            'allowed_by_plan' => $gate['allowed_by_plan'],
            'enabled' => $gate['enabled'],
            'available' => $gate['allowed_by_plan'] && $gate['enabled'],
            'credits' => $credits,
        ];
    }

    /**
     * Genera un borrador sugerido para responder una Pregunta Pública (Q&A).
     *
     * @return array<string, mixed>
     */
    public function suggestForPublicQuestion(string $questionId, string $tone = 'friendly'): array
    {
        $this->assertAiAssistantAvailable();
        $tenantUuid = $this->resolveCurrentTenantUuid();

        $question = ProductQuestion::query()
            ->with('product')
            ->find($questionId);

        if (! $question) {
            throw new NotFoundHttpException('No se encontró la pregunta solicitada.');
        }

        $productContext = $question->product
            ? $this->buildProductFactSheet($question->product)
            : [];

        $this->consumeCreditOrFailHttp($tenantUuid);

        $context = array_merge([
            'channel' => 'public_qa',
            'tone' => $tone,
            'store_name' => $this->resolveStoreName(),
            'customer_name' => $question->customer_display_name,
            'customer_message' => $question->question_text,
        ], $productContext);

        $draft = $this->aiProvider->draftCustomerReply($context);

        return [
            'channel' => 'public_qa',
            'target_id' => $question->id,
            'provider' => $this->aiProvider->getProviderName(),
            'suggestion' => $draft,
            'credits' => $this->aiStudioService->getCreditsStatus($tenantUuid),
        ];
    }

    /**
     * Genera un borrador sugerido para responder una Conversación Privada Contextual.
     *
     * @return array<string, mixed>
     */
    public function suggestForPrivateConversation(string $conversationId, string $tone = 'friendly'): array
    {
        $this->assertAiAssistantAvailable();
        $tenantUuid = $this->resolveCurrentTenantUuid();

        $conversation = PrivateConversation::query()->find($conversationId);
        if (! $conversation) {
            throw new NotFoundHttpException('No se encontró la conversación solicitada.');
        }

        $recentMessages = $conversation->messages()
            ->reorder('created_at', 'desc')
            ->orderByDesc('id')
            ->limit(8)
            ->get()
            ->reverse()
            ->values();

        $history = [];
        $lastCustomerMessage = '';
        foreach ($recentMessages as $msg) {
            $text = trim((string) ($msg->body ?? ''));
            if ($text === '' && $msg->hasAttachment()) {
                $text = '[Imagen adjunta]';
            }
            $history[] = [
                'sender' => $msg->sender_type,
                'text' => $text,
            ];
            if ($msg->sender_type === 'customer' && $text !== '') {
                $lastCustomerMessage = $text;
            }
        }

        $extraContext = [];
        if ($conversation->context_type === 'product' && $conversation->product_id) {
            $product = Product::query()->find($conversation->product_id);
            if ($product) {
                $extraContext = $this->buildProductFactSheet($product);
            }
        } elseif ($conversation->context_type === 'order' && $conversation->order_id && Schema::hasTable('orders')) {
            $order = Order::query()->find($conversation->order_id);
            if ($order) {
                $extraContext = [
                    'order_number' => (string) ($order->order_number ?? $order->id),
                    'order_status' => (string) ($order->status ?? ''),
                    'order_total' => isset($order->grand_total)
                        ? '$' . number_format((float) $order->grand_total, 2) . ' USD'
                        : '',
                ];
            }
        }

        if (empty($extraContext) && is_array($conversation->context_snapshot)) {
            if (! empty($conversation->context_snapshot['title'])) {
                $extraContext['product_name'] = (string) $conversation->context_snapshot['title'];
            }
            if (! empty($conversation->context_snapshot['order_number'])) {
                $extraContext['order_number'] = (string) $conversation->context_snapshot['order_number'];
            }
        }

        $this->consumeCreditOrFailHttp($tenantUuid);

        $context = array_merge([
            'channel' => 'private_chat',
            'context_type' => $conversation->context_type,
            'tone' => $tone,
            'store_name' => $this->resolveStoreName(),
            'customer_name' => $conversation->customer_display_name,
            'customer_message' => $lastCustomerMessage !== '' ? $lastCustomerMessage : 'Consulta del cliente en hilo privado.',
            'recent_history' => $history,
        ], $extraContext);

        $draft = $this->aiProvider->draftCustomerReply($context);

        return [
            'channel' => 'private_chat',
            'target_id' => $conversation->id,
            'provider' => $this->aiProvider->getProviderName(),
            'suggestion' => $draft,
            'credits' => $this->aiStudioService->getCreditsStatus($tenantUuid),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function buildProductFactSheet(Product $product): array
    {
        $price = '';
        if (isset($product->base_price) && (float) $product->base_price > 0) {
            $price = '$' . number_format((float) $product->base_price, 2) . ' USD';
        }

        $stockSummary = '';
        if (Schema::hasTable('product_variants')) {
            $variants = DB::table('product_variants')
                ->where('product_id', $product->id)
                ->where('is_active', true)
                ->select('sku', 'stock', 'price')
                ->limit(10)
                ->get();

            if ($variants->isNotEmpty()) {
                $totalStock = (int) $variants->sum('stock');
                if ($price === '') {
                    $minPrice = (float) $variants->min('price');
                    if ($minPrice > 0) {
                        $price = '$' . number_format($minPrice, 2) . ' USD';
                    }
                }
                $stockSummary = $totalStock > 0
                    ? "actualmente contamos con {$totalStock} unidad(es) disponible(s) en inventario"
                    : 'actualmente esta referencia aparece sin stock disponible';
            }
        }

        return array_filter([
            'product_name' => trim((string) $product->name),
            'product_description' => mb_substr(trim(strip_tags((string) ($product->description ?? ''))), 0, 320),
            'product_price' => $price,
            'stock_summary' => $stockSummary,
        ], static fn ($v) => $v !== '');
    }

    private function assertAiAssistantAvailable(): void
    {
        $gate = $this->resolveAiGate();

        if (! $gate['allowed_by_plan']) {
            throw new HttpException(
                403,
                'El Asistente de Respuestas con IA está disponible a partir del Plan Consolidado.'
            );
        }

        if (! $gate['enabled']) {
            throw new HttpException(
                403,
                'El Asistente de Respuestas con IA está desactivado en los Ajustes de tu tienda.'
            );
        }
    }

    private function consumeCreditOrFailHttp(string $tenantUuid): void
    {
        try {
            $this->aiStudioService->consumeCreditOrFail($tenantUuid, 1);
        } catch (RuntimeException $e) {
            throw new HttpException(402, $e->getMessage(), $e);
        }
    }

    /**
     * @return array{allowed_by_plan: bool, enabled: bool, store_name: string}
     */
    private function resolveAiGate(): array
    {
        $tenantUuid = $this->resolveCurrentTenantUuid();
        if ($tenantUuid === '') {
            return [
                'allowed_by_plan' => false,
                'enabled'         => false,
                'store_name'      => 'Nuestra Tienda',
            ];
        }

        $settings = $this->tenantSettingsService->getPublicSettingsByUuid($tenantUuid) ?? [];
        $planLevel = (int) ($settings['plan']['level'] ?? $settings['plan']['plan_level'] ?? 1);
        $planComm = is_array($settings['plan']['features']['communications'] ?? null)
            ? $settings['plan']['features']['communications']
            : [];
        $comm = is_array($settings['communications'] ?? null)
            ? $settings['communications']
            : [];

        $allowedByPlan = array_key_exists('ai_assistant_allowed_by_plan', $comm)
            ? (bool) $comm['ai_assistant_allowed_by_plan']
            : (bool) ($planComm['ai_assistant'] ?? ($planLevel >= 3));

        $enabled = $allowedByPlan
            && (bool) ($comm['ai_assistant_enabled'] ?? $comm['ai_assistant'] ?? false);

        return [
            'allowed_by_plan' => $allowedByPlan,
            'enabled'         => $enabled,
            'store_name'      => trim((string) ($settings['name'] ?? 'Nuestra Tienda')) ?: 'Nuestra Tienda',
        ];
    }

    private function resolveStoreName(): string
    {
        return $this->resolveAiGate()['store_name'];
    }

    private function resolveCurrentTenantUuid(): string
    {
        $tenant = app()->bound('current_tenant') ? app('current_tenant') : null;
        if ($tenant && ! empty($tenant->uuid)) {
            return (string) $tenant->uuid;
        }

        $reqTenant = request()->attributes->get('tenant');
        if (is_object($reqTenant) && ! empty($reqTenant->uuid)) {
            return (string) $reqTenant->uuid;
        }

        $attrUuid = request()->attributes->get('tenant_uuid');
        if (is_string($attrUuid) && $attrUuid !== '') {
            return $attrUuid;
        }

        return '';
    }
}
