<?php

declare(strict_types=1);

namespace App\Services\AI\Providers;

use App\Services\AI\Contracts\AiProviderInterface;
use Illuminate\Support\Str;

class LocalFallbackAiProvider implements AiProviderInterface
{
    public function getProviderName(): string
    {
        return 'vitrina-local-engine';
    }

    public function generateProductCopy(array $context): array
    {
        $rawName = trim((string) ($context['name'] ?? 'Producto Artesanal'));
        $category = trim((string) ($context['category_name'] ?? 'Catálogo Comunitario'));
        $attributes = trim((string) ($context['attributes_summary'] ?? ''));
        $price = isset($context['price']) && (float) $context['price'] > 0
            ? '$' . number_format((float) $context['price'], 2) . ' USD'
            : null;
        $hasImage = !empty($context['image_base64']);
        $targetUrl = trim((string) ($context['product_url'] ?? $context['store_url'] ?? ''));

        $suggestedTitle = Str::title($rawName);
        $corpus = Str::lower("{$rawName} {$category}");

        if (Str::contains($corpus, ['zapato', 'calzado', 'tenis', 'runner', 'sandalia', 'alpargata', 'bota'])) {
            $hook = "Eleva cada paso con {$suggestedTitle}, diseñado para combinar comodidad ergonómica, ligereza y resistencia en tu rutina diaria.";
            $detail = "Su confección cuidada y materiales seleccionados ofrecen un ajuste firme y transpirable ideal tanto para entrenar como para vestir con estilo urbano.";
            $cta = "Elige tu talla ideal y recíbelo hoy mismo en tu comunidad.";
            $highlights = ['Amortiguación y confort diario', 'Acabados resistentes de alta durabilidad', 'Variedad de tallas y colores'];
        } elseif (Str::contains($corpus, ['torta', 'dulce', 'postre', 'pan', 'comida', 'arepa', 'café', 'chocolate', 'galleta'])) {
            $hook = "Consiente tu paladar y celebra momentos especiales con {$suggestedTitle}, preparado artesanalmente con ingredientes frescos y seleccionados.";
            $detail = "Cada porción destaca por su textura esponjosa, sabor equilibrado y presentación impecable lista para compartir en familia o regalar.";
            $cta = "Haz tu encargo con anticipación y disfruta frescura garantizada.";
            $highlights = ['Elaboración artesanal con ingredientes frescos', 'Presentación ideal para celebraciones', 'Entrega rápida y cuidadosa'];
        } elseif (Str::contains($corpus, ['camisa', 'franela', 'pantalon', 'vestido', 'ropa', 'blusa', 'gorra', 'bolso'])) {
            $hook = "Renueva tu estilo con {$suggestedTitle}, una prenda versátil de corte moderno pensada para acompañarte en cualquier ocasión.";
            $detail = "Confeccionada con telas suaves al tacto y costuras reforzadas que mantienen su forma y color lavado tras lavado.";
            $cta = "Consulta disponibilidad de tallas y asegura el tuyo antes de que se agote.";
            $highlights = ['Corte cómodo y favorecedor', 'Textiles frescos y resistentes', 'Combina fácilmente con tu guardarropa'];
        } else {
            $hook = "Conoce {$suggestedTitle}, una opción seleccionada dentro de nuestra colección de {$category} por su excelente relación calidad-precio.";
            $detail = "Pensado para brindarte rendimiento confiable, acabado cuidado y utilidad práctica desde el primer día.";
            $cta = "Adquiérelo en nuestra tienda oficial con atención directa y despacho seguro.";
            $highlights = ['Calidad verificada para uso diario', "Línea destacada en {$category}", 'Atención personalizada en tu comunidad'];
        }

        $attrSentence = $attributes !== '' ? " Disponible en opciones: {$attributes}." : '';
        $visualNote = $hasImage ? ' Fotografía real del artículo verificado en tienda.' : '';

        $description = "{$hook} {$detail}{$attrSentence}{$visualNote} {$cta}";

        $priceLine = $price ? "🏷️ *Precio:* {$price}\n" : '';
        $linkLineWa = $targetUrl !== '' ? "\n🔗 *Ver y pedir en tienda:* {$targetUrl}" : '';
        $whatsappCopy = "✨ *{$suggestedTitle}* ✨\n\n"
            . "{$hook}\n\n"
            . "📂 *Categoría:* {$category}\n"
            . ($attributes !== '' ? "🎨 *Opciones:* {$attributes}\n" : '')
            . $priceLine
            . "\n📲 Haz tu pedido directo en nuestra vitrina digital con entrega rápida:{$linkLineWa}";

        $baseSlug = Str::slug($rawName, '');
        $catSlug = Str::slug($category, '');
        $seoTags = array_values(array_unique(array_filter([
            Str::lower($rawName),
            Str::lower($category),
            'emprendimiento local',
            'calidad garantizada',
            'compra directa',
        ])));

        $linkLineIg = $targetUrl !== '' ? "\n🔗 Cómpralo aquí: {$targetUrl}\n" : "\n";
        $instagramCaption = "🌟 ¡Disponible ahora: {$suggestedTitle}!\n\n"
            . "{$hook}{$attrSentence}\n"
            . "👉 Entra a nuestra tienda digital para ver disponibilidad y hacer tu pedido hoy.{$linkLineIg}\n"
            . "#{$baseSlug} #{$catSlug} #ComercioLocal #HechoConCalidad #Venezuela";

        return [
            'suggested_title' => $suggestedTitle,
            'description' => $description,
            'whatsapp_copy' => $whatsappCopy,
            'instagram_caption' => $instagramCaption,
            'seo_tags' => $seoTags,
            'suggested_highlights' => $highlights,
        ];
    }

    public function analyzeBusinessContext(string $question, array $storeSnapshot): array
    {
        $q = Str::lower($question);
        $sales30d = (float) ($storeSnapshot['sales_last_30d_usd'] ?? 0);
        $ordersCount = (int) ($storeSnapshot['orders_last_30d_count'] ?? 0);
        $lowStock = $storeSnapshot['low_stock_items'] ?? [];
        $topProducts = $storeSnapshot['top_products'] ?? [];
        $slowProducts = $storeSnapshot['slow_moving_products'] ?? [];
        $apBalance = (float) ($storeSnapshot['accounts_payable_usd'] ?? 0);

        $insights = [
            'Ventas acumuladas (30 días): $' . number_format($sales30d, 2) . " USD en {$ordersCount} pedidos.",
            'Variantes con stock crítico (<= 5 uds): ' . count($lowStock) . ' SKUs.',
            'Saldo pendiente en cuentas por pagar: $' . number_format($apBalance, 2) . ' USD.',
        ];

        $actions = [];

        if (Str::contains($q, ['reponer', 'stock', 'inventario', 'compra', 'proveedor'])) {
            if (count($lowStock) > 0) {
                $names = collect($lowStock)->take(3)->pluck('label')->implode(', ');
                $answer = "Se detectaron " . count($lowStock) . " variantes con inventario crítico que requieren reposición prioritaria: {$names}. "
                    . "Te recomiendo emitir una orden de compra desde Compras → Abastecimiento para evitar quiebres de venta.";
                foreach (array_slice($lowStock, 0, 3) as $item) {
                    $actions[] = [
                        'title' => "Reponer {$item['label']}",
                        'action_type' => 'purchasing',
                        'detail' => "Stock actual: {$item['stock']} uds · Costo ref: \${$item['cost_price']}",
                    ];
                }
            } else {
                $answer = 'Tu inventario mantiene niveles saludables en todas las variantes activas (más de 5 unidades disponibles). No se requieren compras de emergencia por ahora.';
            }
        } elseif (Str::contains($q, ['margen', 'rentab', 'ganancia', 'vendid', 'top'])) {
            if (count($topProducts) > 0) {
                $leader = $topProducts[0];
                $answer = "Tu producto líder en ingresos es \"{$leader['name']}\" con \${$leader['revenue']} USD facturados y un margen bruto estimado del {$leader['margin_pct']}%. "
                    . "Mantener abastecida esta línea protege tu flujo de caja principal.";
                foreach (array_slice($topProducts, 0, 3) as $prod) {
                    $actions[] = [
                        'title' => "Impulsar {$prod['name']}",
                        'action_type' => 'marketing',
                        'detail' => "Ingresos: \${$prod['revenue']} · Margen bruto: {$prod['margin_pct']}%",
                    ];
                }
            } else {
                $answer = 'Aún no hay suficientes ventas cerradas en los últimos 30 días para calcular un ranking de rentabilidad. Registra ventas en POS o impulsa tu catálogo en redes.';
            }
        } else {
            $answer = "Resumen ejecutivo de tu tienda: has facturado \$" . number_format($sales30d, 2) . " USD en los últimos 30 días ({$ordersCount} órdenes). ";
            if (count($slowProducts) > 0) {
                $slowNames = collect($slowProducts)->take(2)->pluck('name')->implode(', ');
                $answer .= "Tienes inventario disponible con baja rotación ({$slowNames}); activar una Venta Flash o un cupón de 10% puede convertir ese stock en liquidez rápida.";
                $actions[] = [
                    'title' => 'Activar Venta Flash o Cupón',
                    'action_type' => 'marketing',
                    'detail' => "Impulsar rotación de: {$slowNames}",
                ];
            } else {
                $answer .= 'Tu rotación de catálogo es equilibrada. Sigue compartiendo tus novedades por WhatsApp para sostener el ritmo de pedidos.';
            }
        }

        if (empty($actions)) {
            $actions[] = [
                'title' => 'Revisar Abastecimiento y Costos',
                'action_type' => 'purchasing',
                'detail' => 'Verifica órdenes abiertas y costo promedio ponderado en Compras.',
            ];
        }

        return [
            'answer' => $answer,
            'key_insights' => $insights,
            'recommended_actions' => $actions,
        ];
    }

    public function draftCustomerReply(array $context): array
    {
        $tone = in_array($context['tone'] ?? 'friendly', ['friendly', 'direct', 'persuasive'], true)
            ? (string) $context['tone']
            : 'friendly';
        $channel = (string) ($context['channel'] ?? 'public_qa');
        $storeName = trim((string) ($context['store_name'] ?? 'nuestra tienda'));
        $customerName = trim((string) ($context['customer_name'] ?? ''));
        $productName = trim((string) ($context['product_name'] ?? ''));
        $productPrice = trim((string) ($context['product_price'] ?? ''));
        $stockSummary = trim((string) ($context['stock_summary'] ?? ''));
        $orderNumber = trim((string) ($context['order_number'] ?? ''));
        $orderStatus = trim((string) ($context['order_status'] ?? ''));
        $customerText = Str::lower((string) ($context['customer_message'] ?? ''));

        $greeting = match ($tone) {
            'direct' => $customerName !== '' ? "Hola {$customerName}." : 'Hola.',
            'persuasive' => $customerName !== '' ? "¡Hola {$customerName}! Qué gusto saludarte desde {$storeName}." : "¡Hola! Qué gusto saludarte desde {$storeName}.",
            default => $customerName !== '' ? "¡Hola {$customerName}! Gracias por escribirnos." : '¡Hola! Gracias por tu consulta.',
        };

        $bodyParts = [];

        if ($orderNumber !== '') {
            $statusLabel = $orderStatus !== '' ? " (estado actual: {$orderStatus})" : '';
            $bodyParts[] = "Revisamos tu pedido #{$orderNumber}{$statusLabel} y con gusto te apoyamos con cualquier detalle o coordinación de entrega.";
        } elseif ($productName !== '') {
            $info = "Sobre {$productName}";
            if ($productPrice !== '') {
                $info .= " (precio de referencia: {$productPrice})";
            }
            if ($stockSummary !== '') {
                $info .= ", {$stockSummary}";
            }
            $bodyParts[] = "{$info}.";
        }

        if (Str::contains($customerText, ['pago', 'bolivar', 'bs', 'bcv', 'pago movil', 'pago móvil', 'zelle', 'efectivo'])) {
            $bodyParts[] = 'Aceptamos Pago Móvil a tasa oficial BCV del día y los métodos habilitados al momento de confirmar tu compra.';
        } elseif (Str::contains($customerText, ['envio', 'envío', 'entrega', 'delivery', 'retiro', 'horario'])) {
            $bodyParts[] = 'Coordinamos entregas rápidas dentro de la comunidad y también contamos con retiro en tienda en horario comercial.';
        } elseif (Str::contains($customerText, ['talla', 'color', 'disponible', 'stock', 'queda', 'hay'])) {
            if ($stockSummary === '') {
                $bodyParts[] = 'Puedes verificar las opciones activas directamente en la ficha del producto y con gusto te confirmamos disponibilidad inmediata.';
            }
        } elseif (empty($bodyParts)) {
            $bodyParts[] = "Con gusto te ayudamos desde {$storeName}. Cuéntanos qué detalle necesitas confirmar para atenderte de inmediato.";
        }

        $closing = match ($tone) {
            'direct' => 'Quedamos atentos para confirmar tu pedido.',
            'persuasive' => $channel === 'public_qa'
                ? '¡Anímate a hacer tu pedido hoy mismo por la vitrina antes de que se agote!'
                : 'Si deseas reservarlo hoy mismo, avísanos por aquí y lo coordinamos de inmediato.',
            default => 'Si tienes otra duda, estamos a la orden para ayudarte.',
        };

        $reply = trim($greeting . ' ' . implode(' ', $bodyParts) . ' ' . $closing);

        return [
            'suggested_reply' => $reply,
            'tone_applied' => $tone,
            'confidence_note' => 'Borrador generado con el motor local contextual. Revisa los detalles antes de enviar.',
        ];
    }
}
