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
}
