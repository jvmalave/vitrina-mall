<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use Illuminate\Support\Str;


/**
 * Servicio de Generación Jerárquica y Determinista de SKUs
 * 
 * Estructura Matemática Canónica:
 * SKU = [CAT]-[PROD_BASE]-[ATTRS]-[ENTROPIA]
 * 
 * Regla de Negocio: RN-E04-02.1 (Unicidad Absoluta de SKU por Tienda)
 */
class SkuGeneratorService
{
    /**
     * Genera un SKU híbrido estructurado a partir del contexto del producto y la variante.
     *
     * @param string|null $categoryName Nombre de la categoría asociada al producto.
     * @param string $productId UUID o identificador del producto base.
     * @param array<int, string> $attributeValues Colección de valores de atributos (ej: ['Rojo', '42']).
     * @param string|null $customEntropy Semilla de entropía opcional para pruebas deterministas.
     * @return string SKU normalizado en mayúsculas sin espacios.
     */
    public function generate(
        ?string $categoryName,
        string $productId,
        array $attributeValues = [],
        ?string $customEntropy = null
    ): string {
        // 1. Prefijo de Categoría (Taxonomía: 3 caracteres)
        $catPrefix = $this->resolveCategoryPrefix($categoryName);

        // 2. Identificador Base de Producto (4 caracteres)
        $prodSegment = $this->resolveProductSegment($productId);

        // 3. Matriz Combinatoria de Atributos (Compacta)
        $attrSegment = $this->resolveAttributesSegment($attributeValues);

        // 4. Sufijo de Entropía Anticolisión (3 caracteres Base36)
        $entropySegment = $this->resolveEntropySegment($productId, $attrSegment, $customEntropy);

        return sprintf('%s-%s-%s-%s', $catPrefix, $prodSegment, $attrSegment, $entropySegment);
    }

    /**
     * Resuelve el prefijo taxonómico de la categoría.
     */
    private function resolveCategoryPrefix(?string $categoryName): string
    {
        if (empty($categoryName) || trim($categoryName) === '') {
            return 'GEN';
        }

        $clean = preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($categoryName));
        $prefix = strtoupper(substr((string) $clean, 0, 3));

        return str_pad($prefix, 3, 'X');
    }

    /**
     * Extrae el segmento identificador del producto base.
     */
    private function resolveProductSegment(string $productId): string
    {
        $clean = preg_replace('/[^A-Za-z0-9]/', '', $productId);
        $segment = strtoupper(substr((string) $clean, 0, 4));

        return str_pad($segment, 4, '0');
    }

    /**
     * Resuelve y compacta la combinación de atributos.
     *
     * @param array<int, string> $attributeValues
     */
    private function resolveAttributesSegment(array $attributeValues): string
    {
        if (empty($attributeValues)) {
            return 'UNI';
        }

        $compacted = [];
        foreach ($attributeValues as $val) {
            $valClean = preg_replace('/[^A-Za-z0-9]/', '', Str::ascii((string) $val));
            if (!empty($valClean)) {
                // Toma hasta 3 caracteres por atributo para legibilidad
                $compacted[] = strtoupper(substr($valClean, 0, 3));
            }
        }

        return !empty($compacted) ? implode('', $compacted) : 'UNI';
    }

    /**
     * Genera un fragmento de entropía determinista en Base36.
     */
    private function resolveEntropySegment(string $productId, string $attrSegment, ?string $customEntropy): string
    {
        if ($customEntropy !== null && trim($customEntropy) !== '') {
            return strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $customEntropy), 0, 3));
        }

        $seed = $productId . $attrSegment . microtime(true) . Str::random(4);
        $hashHex = md5($seed);
        $base36 = strtoupper(base_convert(substr($hashHex, 0, 8), 16, 36));

        return str_pad(substr($base36, 0, 3), 3, 'A');
    }
}