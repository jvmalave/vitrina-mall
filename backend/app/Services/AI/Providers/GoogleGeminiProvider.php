<?php

declare(strict_types=1);

namespace App\Services\AI\Providers;

use App\Services\AI\Contracts\AiProviderInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class GoogleGeminiProvider implements AiProviderInterface
{
    public function __construct(
        private readonly LocalFallbackAiProvider $fallback
    ) {}

    public function getProviderName(): string
    {
        $apiKey = (string) config('services.gemini.api_key', '');
        return $apiKey !== '' ? 'google-gemini-api' : $this->fallback->getProviderName();
    }

    private function httpClient(int $timeout = 20)
    {
        return Http::withOptions([
            'force_ip_resolve' => 'v4',
            'connect_timeout' => 8,
        ])->timeout($timeout);
    }

    private function resolveActiveModel(string $apiKey, bool $forceRefresh = false): string
    {
        $configured = trim((string) config('services.gemini.model', ''));
        $cacheKey = 'ai:gemini:verified_model_v4:' . md5($apiKey);

        if (!$forceRefresh) {
            $cached = Redis::get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        try {
            $res = $this->httpClient(10)->get("https://generativelanguage.googleapis.com/v1beta/models?key={$apiKey}");
            if ($res->successful()) {
                $models = collect($res->json('models', []))
                    ->filter(fn ($m) => in_array('generateContent', $m['supportedGenerationMethods'] ?? [], true))
                    ->map(fn ($m) => str_replace('models/', '', (string) ($m['name'] ?? '')))
                    ->values();

                if ($configured !== '' && $models->contains($configured)) {
                    Redis::setex($cacheKey, 3600, $configured);
                    return $configured;
                }

                $preferred = [
                    'gemini-flash-lite-latest',
                    'gemini-flash-latest',
                    'gemini-2.5-flash',
                    'gemini-2.0-flash',
                ];
                foreach ($preferred as $candidate) {
                    if ($models->contains($candidate)) {
                        Redis::setex($cacheKey, 3600, $candidate);
                        return $candidate;
                    }
                }

                $anyFlash = $models->first(fn ($name) => str_contains($name, 'flash') && !str_contains($name, 'tts'));
                if (is_string($anyFlash) && $anyFlash !== '') {
                    Redis::setex($cacheKey, 3600, $anyFlash);
                    return $anyFlash;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Excepción listando modelos Gemini.', ['error' => $e->getMessage()]);
        }

        return 'gemini-flash-lite-latest';
    }

    private function callGeminiJson(string $apiKey, array $parts, float $temperature = 0.7): ?array
    {
        $model = $this->resolveActiveModel($apiKey);
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}";

        $response = $this->httpClient(25)->post($url, [
            'contents' => [['parts' => $parts]],
            'generationConfig' => [
                'temperature' => $temperature,
                'responseMimeType' => 'application/json',
            ],
        ]);

        if ($response->status() === 404) {
            $model = $this->resolveActiveModel($apiKey, true);
            $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}";
            $response = $this->httpClient(25)->post($url, [
                'contents' => [['parts' => $parts]],
                'generationConfig' => [
                    'temperature' => $temperature,
                    'responseMimeType' => 'application/json',
                ],
            ]);
        }

        if ($response->successful()) {
            $rawText = (string) data_get($response->json(), 'candidates.0.content.parts.0.text', '');
            $decoded = json_decode($rawText, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        Log::warning('Gemini API respuesta no válida, activando fallback local.', [
            'status' => $response->status(),
            'model' => $model,
            'body' => substr($response->body(), 0, 350),
        ]);

        return null;
    }

    public function generateProductCopy(array $context): array
    {
        $apiKey = (string) config('services.gemini.api_key', '');
        if ($apiKey === '') {
            return $this->fallback->generateProductCopy($context);
        }

        $storeName = trim((string) ($context['store_name'] ?? ''));
        $brandRef = $storeName !== '' ? "{$storeName} en Vitrina Mall" : 'nuestra tienda en Vitrina Mall';
        $actionType = (string) ($context['action_type'] ?? 'catalog_description');
        $discountPct = isset($context['discount_pct']) ? (float) $context['discount_pct'] : 0.0;
        $flashDuration = trim((string) ($context['flash_duration'] ?? ''));
        $basePrice = isset($context['price']) ? (float) $context['price'] : 0.0;

        $durationText = $flashDuration !== '' ? " durante {$flashDuration}" : ' por tiempo limitado';

        $actionInstruction = match ($actionType) {
            'flash_sale' => "ACCIÓN COMERCIAL: Promoción Flash{$durationText}"
                . ($discountPct > 0 ? " con {$discountPct}% de descuento exclusivo" : '')
                . ". Crea urgencia mencionando exactamente la duración ({$flashDuration}) y la tienda ({$brandRef}).",
            'new_arrival' => "ACCIÓN COMERCIAL: Lanzamiento / Novedad recién llegada a {$brandRef}. Destaca exclusividad y disponibilidad inmediata.",
            'clearance' => "ACCIÓN COMERCIAL: Últimas unidades / Liquidación de temporada en {$brandRef}"
                . ($discountPct > 0 ? " con un {$discountPct}% de descuento especial por liquidación" : '')
                . ". Impulsa la compra rápida antes de que se agote.",
            default => "ACCIÓN COMERCIAL: Ficha comercial y campaña de ventas regular para {$brandRef}.",
        };

        $priceLine = $basePrice > 0 ? '$' . number_format($basePrice, 2) . ' USD' : 'No especificado';
        if (in_array($actionType, ['flash_sale', 'clearance'], true) && $discountPct > 0 && $basePrice > 0) {
            $promoPrice = round($basePrice * (1 - ($discountPct / 100)), 2);
            $priceLine .= " (Precio Promocional con {$discountPct}% OFF: $" . number_format($promoPrice, 2) . " USD)";
        }

        $targetUrl = trim((string) ($context['product_url'] ?? $context['store_url'] ?? ''));

        $prompt = "Eres el especialista senior de e-commerce y copywriting de Vitrina Mall (centro comercial digital comunitario en Venezuela). "
            . "Redacta una pieza comercial original, persuasiva y natural en español:\n"
            . "- Tienda Oficial: {$brandRef}\n"
            . "- Producto o Línea: " . ($context['name'] ?? '') . "\n"
            . "- Categoría: " . ($context['category_name'] ?? 'General') . "\n"
            . "- Atributos/Opciones: " . ($context['attributes_summary'] ?? 'No especificados') . "\n"
            . "- Precio: {$priceLine}\n"
            . "- {$actionInstruction}\n"
            . "- Enlace corto de la tienda: " . ($targetUrl !== '' ? $targetUrl : 'No disponible') . "\n\n"
            . "REGLA OBLIGATORIA DE MARCA: Menciona explícitamente '{$brandRef}' en el mensaje de WhatsApp y en el caption de Instagram para que el cliente identifique de inmediato el comercio. "
            . "Si se adjunta una fotografía, describe detalles visuales auténticos observados en la imagen. "
            . "Devuelve ÚNICAMENTE un JSON válido con las claves: "
            . "suggested_title (string), description (string de 2 a 4 oraciones vendedoras), "
            . "whatsapp_copy (string atractivo con emojis listo para WhatsApp que incluya '{$brandRef}' y el enlace corto en una línea limpia al final), "
            . "instagram_caption (string con llamado a la acción que incluya '{$brandRef}', el enlace corto limpio y hashtags relevantes), "
            . "seo_tags (array de 5 palabras clave cortas), "
            . "suggested_highlights (array de 3 puntos fuertes).";

        $parts = [['text' => $prompt]];

        if (!empty($context['image_base64']) && !empty($context['image_mime'])) {
            $parts[] = [
                'inline_data' => [
                    'mime_type' => $context['image_mime'],
                    'data' => $context['image_base64'],
                ],
            ];
        }

        try {
            $decoded = $this->callGeminiJson($apiKey, $parts, 0.75);
            if (is_array($decoded) && isset($decoded['description'], $decoded['whatsapp_copy'])) {
                $waCopy = (string) $decoded['whatsapp_copy'];
                $igCopy = (string) ($decoded['instagram_caption'] ?? $waCopy);

                if ($storeName !== '' && !str_contains(mb_strtolower($waCopy), mb_strtolower($storeName))) {
                    $waCopy = "🏪 *{$brandRef}*\n\n" . $waCopy;
                }
                if ($storeName !== '' && !str_contains(mb_strtolower($igCopy), mb_strtolower($storeName))) {
                    $igCopy = "🏪 {$brandRef}\n\n" . $igCopy;
                }

                if ($targetUrl !== '' && !str_contains($waCopy, $targetUrl)) {
                    $waCopy .= "\n\n👉 Pídelo aquí: {$targetUrl}";
                }
                if ($targetUrl !== '' && !str_contains($igCopy, $targetUrl)) {
                    $igCopy .= "\n\n👉 Disponible en: {$targetUrl}";
                }

                return [
                    'suggested_title' => (string) ($decoded['suggested_title'] ?? $context['name']),
                    'description' => (string) $decoded['description'],
                    'whatsapp_copy' => $waCopy,
                    'instagram_caption' => $igCopy,
                    'seo_tags' => is_array($decoded['seo_tags'] ?? null) ? array_values($decoded['seo_tags']) : [],
                    'suggested_highlights' => is_array($decoded['suggested_highlights'] ?? null) ? array_values($decoded['suggested_highlights']) : [],
                ];
            }
        } catch (\Throwable $e) {
            Log::warning('Excepción conectando con Gemini API, activando fallback local.', ['error' => $e->getMessage()]);
        }

        return $this->fallback->generateProductCopy($context);
    }

    public function analyzeBusinessContext(string $question, array $storeSnapshot): array
    {
        $apiKey = (string) config('services.gemini.api_key', '');
        if ($apiKey === '') {
            return $this->fallback->analyzeBusinessContext($question, $storeSnapshot);
        }

        $snapshotJson = json_encode($storeSnapshot, JSON_UNESCAPED_UNICODE);

        $prompt = "Eres el Copiloto de Inteligencia de Negocio de Vitrina AI Studio para un comercio en Vitrina Mall. "
            . "Analiza exclusivamente estas métricas agregadas de la tienda (en USD) y responde la pregunta del comerciante de forma clara, accionable y precisa:\n"
            . "Métricas: {$snapshotJson}\n"
            . "Pregunta del emprendedor: \"{$question}\"\n\n"
            . "Responde ÚNICAMENTE un objeto JSON válido con las claves exactas: "
            . "answer (string claro y directo), key_insights (array de 3 strings con hallazgos clave), "
            . "recommended_actions (array de objetos con title, action_type ['marketing'|'purchasing'|'inventory'], y detail).";

        try {
            $decoded = $this->callGeminiJson($apiKey, [['text' => $prompt]], 0.3);
            if (is_array($decoded) && isset($decoded['answer'])) {
                return [
                    'answer' => (string) $decoded['answer'],
                    'key_insights' => is_array($decoded['key_insights'] ?? null) ? array_values($decoded['key_insights']) : [],
                    'recommended_actions' => is_array($decoded['recommended_actions'] ?? null) ? array_values($decoded['recommended_actions']) : [],
                ];
            }
        } catch (\Throwable $e) {
            Log::warning('Excepción en analyzeBusinessContext Gemini, usando fallback local.', ['error' => $e->getMessage()]);
        }

        return $this->fallback->analyzeBusinessContext($question, $storeSnapshot);
    }

    public function draftCustomerReply(array $context): array
    {
        $apiKey = (string) config('services.gemini.api_key', '');
        if ($apiKey === '') {
            return $this->fallback->draftCustomerReply($context);
        }

        $tone = in_array($context['tone'] ?? 'friendly', ['friendly', 'direct', 'persuasive'], true)
            ? (string) $context['tone']
            : 'friendly';

        $toneInstruction = match ($tone) {
            'direct' => 'Tono directo, profesional y breve (máximo 2-3 oraciones).',
            'persuasive' => 'Tono cercano, comercial y orientado a cerrar la compra sin sonar agresivo.',
            default => 'Tono amable, cercano y servicial propio de un comercio comunitario.',
        };

        $safeContextJson = json_encode($context, JSON_UNESCAPED_UNICODE);

        $prompt = "Eres el asistente de atención al cliente de un comercio en Vitrina Mall (Venezuela). "
            . "Tu tarea es redactar UN borrador de respuesta en español para que el comerciante lo revise y lo envíe al comprador.\n"
            . "REGLAS ESTRICTAS:\n"
            . "1. Usa ÚNICAMENTE los datos verificados del contexto JSON (producto, precio, stock, variantes, pedido, historial).\n"
            . "2. NUNCA inventes precios, descuentos, tallas, tiempos de entrega ni garantías que no estén en el contexto.\n"
            . "3. Si falta un dato específico para responder, indícalo con naturalidad invitando a confirmar.\n"
            . "4. {$toneInstruction}\n"
            . "5. Longitud máxima de suggested_reply: 700 caracteres, texto plano listo para enviar (sin Markdown).\n\n"
            . "Contexto verificado:\n{$safeContextJson}\n\n"
            . "Devuelve ÚNICAMENTE un JSON válido con las claves exactas: "
            . "suggested_reply (string), tone_applied (string: '{$tone}'), confidence_note (string breve de 1 oración para el comerciante).";

        try {
            $decoded = $this->callGeminiJson($apiKey, [['text' => $prompt]], 0.45);
            if (is_array($decoded) && is_string($decoded['suggested_reply'] ?? null) && trim($decoded['suggested_reply']) !== '') {
                return [
                    'suggested_reply' => trim(strip_tags((string) $decoded['suggested_reply'])),
                    'tone_applied' => $tone,
                    'confidence_note' => trim((string) ($decoded['confidence_note'] ?? 'Revisa el borrador antes de enviarlo al cliente.')),
                ];
            }
        } catch (\Throwable $e) {
            Log::warning('Excepción en draftCustomerReply Gemini, usando fallback local.', ['error' => $e->getMessage()]);
        }

        return $this->fallback->draftCustomerReply($context);
    }
}
