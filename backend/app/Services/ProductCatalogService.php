<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\ProductPublishedEvent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\VariantAttributeValue;
use Illuminate\Support\Facades\DB;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use App\Services\Commerce\SkuGeneratorService;
use Throwable;


class ProductCatalogService
{
    /**
     * Servicio de generación de SKUs híbridos jerárquicos y deterministas.
     */
    public function __construct(
        private readonly SkuGeneratorService $skuGenerator
    ) {}

    /**
     * Registra de forma atómica un producto maestro junto a su matriz combinatoria de variantes
     * dentro del esquema transaccional del comercio (tenant_{uuid}).
     *
     * Aplica la herencia determinista de precio base y costo base (RN-E04-02.2),
     * persiste los valores de atributos en la tabla pivote y despacha el evento de integración hacia Redis.
     *
     * @param array<string, mixed> $data Datos validados provenientes de StoreProductRequest.
     * @return Product Instancia del producto creado con sus variantes e identificadores cargados.
     * @throws Throwable En caso de inconsistencia relacional, ejecutando rollback total.
     */
    public function createProductWithVariants(array $data): Product
    {
        return DB::transaction(function () use ($data): Product {
            // Generación determinista de UUIDv7 para la entidad maestro Product
            $productId = method_exists(Uuid::class, 'uuid7')
                ? Uuid::uuid7()->toString()
                : (string) Str::orderedUuid();

            $basePrice = (string) $data['base_price'];
            $baseCostPrice = isset($data['base_cost_price']) && $data['base_cost_price'] !== null
                ? (string) $data['base_cost_price']
                : null;

            // 1. Inserción de la ficha maestra del producto
            $product = Product::create([
                'id' => $productId,
                'category_id' => (int) $data['category_id'],
                'name' => trim((string) $data['name']),
                'slug' => Str::slug((string) $data['name']) . '-' . Str::lower(Str::random(6)),
                'description' => $data['description'] ?? null,
                'base_price' => $basePrice,
                'base_cost_price' => $baseCostPrice,
                'tax_rate' => array_key_exists('tax_rate', $data) ? $data['tax_rate'] : null,
                'is_active' => true,
            ]);

            // Resolución del nombre de categoría para taxonomía de SKU (RN-E04-02.1)
            $categoryName = DB::table('categories')
                ->where('id', (int) $data['category_id'])
                ->value('name');

            $skus = [];
            $variantsPayload = $data['variants'] ?? [];

            // 2. Procesamiento iterativo de la matriz combinatoria de variantes
            foreach ($variantsPayload as $variantItem) {
            $attributeValueIds = $variantItem['attribute_value_ids'] ?? [];

            // Resuelve valores textuales de los atributos para la variante
            $attributeValues = [];
            if (!empty($attributeValueIds)) {
                $attributeValues = DB::table('attribute_values')
                    ->whereIn('id', $attributeValueIds)
                    ->pluck('value')
                    ->toArray();
            }

            // Autogeneración estructurada de SKU si viene vacío o nulo
            $sku = !empty($variantItem['sku'])
                ? strtoupper(trim((string) $variantItem['sku']))
                : $this->skuGenerator->generate(
                    $categoryName,
                    $product->id,
                    $attributeValues
                );

            $skus[] = $sku;

                // RN-E04-02.2: Herencia determinista de precios y costos base
                $variantPrice = isset($variantItem['price']) && $variantItem['price'] !== null && $variantItem['price'] !== ''
                    ? (string) $variantItem['price']
                    : $basePrice;

                $variantCostPrice = isset($variantItem['cost_price']) && $variantItem['cost_price'] !== null && $variantItem['cost_price'] !== ''
                    ? (string) $variantItem['cost_price']
                    : $baseCostPrice;

                // RN-E04-02.3: Existencias no negativas
                $stock = max(0, (int) $variantItem['stock']);

                // Persistencia de la variante
                $variant = ProductVariant::create([
                    'product_id' => $product->id,
                    'sku' => $sku,
                    'price' => $variantPrice,
                    'cost_price' => $variantCostPrice,
                    'stock' => $stock,
                    'is_active' => true,
                ]);

                // 3. Vinculación atómica en la tabla pivote de valores de atributos
                $attributeValueIds = $variantItem['attribute_value_ids'] ?? [];
                if (!empty($attributeValueIds)) {
                    $pivotRecords = [];
                    foreach ($attributeValueIds as $attrValId) {
                        $pivotRecords[] = [
                            'variant_id' => $variant->id,
                            'attribute_value_id' => (int) $attrValId,
                        ];
                    }

                    VariantAttributeValue::insert($pivotRecords);
                }
            }

            // 4. Extracción del contexto de tenencia y comunidad para el evento de integración
            $tenant = app()->bound('current_tenant') ? app('current_tenant') : null;
            $tenantUuid = $tenant->uuid ?? '00000000-0000-0000-0000-000000000000';
            $communityId = isset($tenant->community_id) ? (int) $tenant->community_id : null;
            $communitySlug = $tenant->community_slug ?? ($tenant->community->slug ?? null);

            // 5. Emisión del evento asíncrono hacia Redis para proyecciones CQRS en el Mall Virtual
            ProductPublishedEvent::dispatch(
                $product->id,
                $tenantUuid,
                $communityId,
                $communitySlug,
                $skus
            );

            return $product->load(['variants.attributeValues.attribute', 'category']);
        });
    }

    /**
     * Consulta paginada del catálogo de productos con categorías, variantes e imágenes.
     *
     * @param int $perPage
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator
     */
    public function listProducts(int $perPage = 15): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        return Product::with([
            'category:id,name,slug,tax_rate',
            'variants.attributeValues.attribute',
            'images',
        ])
        ->orderBy('created_at', 'desc')
        ->paginate($perPage);
    }

    /**
     * Obtiene la ficha de producto maestro y sus variantes relacionadas,
     * admitiendo resolución tanto por UUIDv7 primario como por slug amigable.
     *
     * @param string $identifier UUIDv7 o slug del producto.
     * @return Product
     */
    public function getProductById(string $identifier): Product
    {
        $isUuid = preg_match('/^[0-9a-fA-F]{8}\b-[0-9a-fA-F]{4}\b-[0-9a-fA-F]{4}\b-[0-9a-fA-F]{4}\b-[0-9a-fA-F]{12}$/', $identifier);

        return Product::with(['variants.attributeValues.attribute', 'category', 'images'])
            ->when($isUuid, function ($query) use ($identifier) {
                return $query->where('id', $identifier);
            }, function ($query) use ($identifier) {
                return $query->where('slug', $identifier);
            })
            ->firstOrFail();
    }
    /**
     * Actualiza la ficha maestra y sincroniza atómicamente la matriz de variantes,
     * eliminando de la base de datos aquellas variantes descartadas por el comerciante.
     *
     * @param string $productId UUIDv7 del producto.
     * @param array $data Datos validados de la ficha y matriz de variantes.
     * @return Product
     */
    public function updateProduct(string $productId, array $data): Product
    {
        return DB::transaction(function () use ($productId, $data) {
            $product = Product::findOrFail($productId);

            // 1. Actualización de cabecera maestra
            $product->update([
                'category_id' => $data['category_id'],
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'base_price' => $data['base_price'],
                'base_cost_price' => $data['base_cost_price'] ?? null,
                'tax_rate' => array_key_exists('tax_rate', $data) ? $data['tax_rate'] : $product->tax_rate,
            ]);

            // 2. Sincronización de variantes
            if (isset($data['variants']) && is_array($data['variants'])) {
                // Extraer los IDs de las variantes persistidas que sobreviven en el formulario
                $incomingVariantIds = collect($data['variants'])
                    ->pluck('id')
                    ->filter()
                    ->map(fn($id) => (int) $id)
                    ->toArray();

                // Eliminar de la base de datos las variantes que fueron descartadas en la interfaz
                $product->variants()
                    ->whereNotIn('id', $incomingVariantIds)
                    ->delete();

                // Actualizar las existentes o registrar nuevas
                foreach ($data['variants'] as $variantData) {
                    $effectivePrice = !empty($variantData['price'])
                        ? $variantData['price']
                        : $product->base_price;

                    $effectiveCost = !empty($variantData['cost_price'])
                        ? $variantData['cost_price']
                        : $product->base_cost_price;

                    if (!empty($variantData['id'])) {
                        $variant = ProductVariant::where('product_id', $product->id)
                            ->where('id', $variantData['id'])
                            ->first();

                        if ($variant) {
                            $variant->update([
                                'sku' => strtoupper(trim($variantData['sku'])),
                                'price' => $effectivePrice,
                                'cost_price' => $effectiveCost,
                                'stock' => max(0, (int) $variantData['stock']),
                            ]);

                            if (!empty($variantData['attribute_value_ids'])) {
                                $variant->attributeValues()->sync($variantData['attribute_value_ids']);
                            }
                        }
                    } else {
                        $newVariant = ProductVariant::create([
                            'product_id' => $product->id,
                            'sku' => strtoupper(trim($variantData['sku'])),
                            'price' => $effectivePrice,
                            'cost_price' => $effectiveCost,
                            'stock' => max(0, (int) $variantData['stock']),
                        ]);

                        if (!empty($variantData['attribute_value_ids'])) {
                            $newVariant->attributeValues()->sync($variantData['attribute_value_ids']);
                        }
                    }
                }
            }

            return $product->fresh(['category', 'variants.attributeValues.attribute', 'images']);
        });
    }

    /**
     * Eliminación de un producto y su matriz de variantes dentro del esquema tenant.
     *
     * @param string $id UUID del producto a eliminar.
     * @return bool
     */
    public function deleteProduct(string $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $product = Product::findOrFail($id);
            return (bool) $product->delete();
        });
    }

    /**
     * Retorna la colección paginada de productos activos para la vitrina del Storefront.
     */
    public function getPaginatedCatalog(int $perPage = 12): LengthAwarePaginator
    {
        return Product::query()
            ->where('is_active', true)
            ->with(['category', 'images', 'variants.attributeValues.attribute'])
            ->latest()
            ->paginate($perPage);
    }

    /**
     * Recupera el detalle completo de un producto cargando variantes,
     * valores de atributos, atributos asociados e imágenes.
     */
    public function getProductDetail(string $idOrSlug): ?Product
    {
        $query = Product::query()->with([
            'category',
            'images',
            'variants' => function ($q) {
                $q->with(['attributeValues.attribute']);
            },
        ]);

        if (Str::isUuid($idOrSlug)) {
            $query->where('id', $idOrSlug);
        } else {
            $query->where('slug', $idOrSlug);
        }

        return $query->first();
    }
}