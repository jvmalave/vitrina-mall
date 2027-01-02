<?php

declare(strict_types=1);

namespace App\Services\AI\Contracts;

interface AiProviderInterface
{
    public function getProviderName(): string;

    /**
     * Genera descripción persuasiva de catálogo, copy para WhatsApp/Instagram y etiquetas SEO.
     *
     * @param array<string, mixed> $context
     * @return array{
     *   suggested_title: string,
     *   description: string,
     *   whatsapp_copy: string,
     *   instagram_caption: string,
     *   seo_tags: array<int, string>,
     *   suggested_highlights: array<int, string>
     * }
     */
    public function generateProductCopy(array $context): array;

    /**
     * Analiza métricas reales de ventas, inventario y compras del comercio y responde una consulta.
     *
     * @param string $question
     * @param array<string, mixed> $storeSnapshot
     * @return array{
     *   answer: string,
     *   key_insights: array<int, string>,
     *   recommended_actions: array<int, array{title: string, action_type: string, detail: string}>
     * }
     */
    public function analyzeBusinessContext(string $question, array $storeSnapshot): array;

    /**
     * Redacta un borrador de respuesta (Human-in-the-Loop) para una pregunta pública
     * o una conversación privada contextual del comercio.
     *
     * @param array<string, mixed> $context
     * @return array{
     *   suggested_reply: string,
     *   tone_applied: string,
     *   confidence_note: string
     * }
     */
    public function draftCustomerReply(array $context): array;
}
