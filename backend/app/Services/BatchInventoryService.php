<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ProductVariant;
use App\Services\Audit\ForensicAuditService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Servicio de dominio que orquesta la actualización masiva de inventario y precios.
 * Reglas de Negocio:
 * - RN-E05-02.1: No negatividad de existencias físicas y umbrales.
 * - RN-E05-02.2: Auditoría obligatoria de movimientos de stock con delta y usuario.
 */
class BatchInventoryService
{
    public function __construct(
        private readonly ?ForensicAuditService $forensicAuditService = null
    ) {}

    /**
     * Procesa la actualización en lote de variantes dentro de una transacción ACID.
     *
     * @param array<int, array{variant_id: int, stock: int, price?: float|string|null, cost_price?: float|string|null, low_stock_threshold?: int|null}> $items
     * @param string|null $userId UUID del usuario autenticado obtenido del JWT.
     * @return array{updated_count: int, variant_ids: array<int>}
     */
    public function processBatchUpdates(array $items, ?string $userId = null): array
    {
        return DB::transaction(function () use ($items, $userId) {
            $updatedVariantIds = [];
            $now = now('UTC');
            $hasAuditTable = null;

            foreach ($items as $item) {
                $variantId = (int) $item['variant_id'];
                $newStock = (int) $item['stock'];

                /** @var ProductVariant $variant */
                $variant = ProductVariant::where('id', $variantId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $previousStock = (int) $variant->stock;
                $previousPrice = (string) $variant->price;
                $delta = $newStock - $previousStock;

                $updateData = [
                    'stock' => $newStock,
                    'updated_at' => $now,
                ];

                if (array_key_exists('price', $item) && $item['price'] !== null) {
                    $updateData['price'] = $item['price'];
                }

                if (array_key_exists('cost_price', $item) && $item['cost_price'] !== null) {
                    $updateData['cost_price'] = $item['cost_price'];
                }

                if (array_key_exists('low_stock_threshold', $item) && $item['low_stock_threshold'] !== null) {
                    $updateData['low_stock_threshold'] = max(0, (int) $item['low_stock_threshold']);
                }

                $variant->update($updateData);

                // RN-E05-02.2: Registro de auditoría histórica en inventory_logs si hubo variación física
                if ($delta !== 0) {
                    DB::table('inventory_logs')->insert([
                        'variant_id' => $variantId,
                        'previous_stock' => $previousStock,
                        'new_stock' => $newStock,
                        'delta' => $delta,
                        'user_id' => !empty($userId) && Str::isUuid($userId) ? $userId : null,
                        'reason' => 'BATCH_MANUAL_ADJUSTMENT',
                        'created_at' => $now,
                    ]);
                }

                if ($hasAuditTable === null) {
                    $hasAuditTable = Schema::hasTable('audit.trail_logs');
                }

                if ($hasAuditTable) {
                    $this->recordForensicLog($variant, $previousStock, $previousPrice, $newStock, $delta, $userId, $now);
                }

                $updatedVariantIds[] = $variantId;
            }

            return [
                'updated_count' => count($updatedVariantIds),
                'variant_ids' => $updatedVariantIds,
            ];
        });
    }

    /**
     * Registra la traza forense WORM en audit.trail_logs empleando SAVEPOINT para no abortar la transacción en PostgreSQL.
     */
    private function recordForensicLog(
        ProductVariant $variant,
        int $previousStock,
        string $previousPrice,
        int $newStock,
        int $delta,
        ?string $userId,
        CarbonInterface $timestamp
    ): void {
        DB::statement('SAVEPOINT sp_batch_audit');
        try {
            $tenantUuid = app()->bound('current_tenant') ? (app('current_tenant')->uuid ?? null) : null;
            $auditSvc = $this->forensicAuditService ?? app(ForensicAuditService::class);
            $auditSvc->recordEvent(
                action: 'BATCH_INVENTORY_UPDATE',
                entityType: ProductVariant::class,
                entityId: (string) $variant->id,
                beforeState: ['stock' => $previousStock, 'price' => $previousPrice],
                afterState: ['stock' => $newStock, 'price' => (string) $variant->price, 'delta' => $delta],
                tenantId: $tenantUuid,
                userId: !empty($userId) && Str::isUuid($userId) ? $userId : null,
            );
            DB::statement('RELEASE SAVEPOINT sp_batch_audit');
        } catch (\Throwable) {
            DB::statement('ROLLBACK TO SAVEPOINT sp_batch_audit');
        }
    }
}
