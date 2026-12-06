<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Models\Coupon;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Servicio de Dominio para Gestión y Parametrización de Cupones de Descuento.
 *
 * Cumplimiento de Reglas:
 * - RN-E07-01.1: Unicidad y aislamiento en el esquema transaccional del tenant.
 * - RN-E07-01.2: Normalización cronológica y validación en tiempo UTC.
 * - RN-E07-02.1: Precisión numérica obligatoria (numeric 12,4 sin coma flotante).
 * - US-E07-01.B: Segmentación granular (ALL, CATEGORIES, PRODUCTS) y no acumulación con ofertas flash.
 */
class CouponManagementService
{
    /**
     * Retorna la lista paginada de cupones con sus relaciones de segmentación precargadas.
     */
    public function paginateCoupons(int $perPage = 15): LengthAwarePaginator
    {
        return Coupon::query()
            ->with(['categories', 'products'])
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    /**
     * Retorna la colección completa de cupones registrados en la tienda.
     */
    public function listCoupons(): Collection
    {
        return Coupon::query()
            ->with(['categories', 'products'])
            ->orderByDesc('created_at')
            ->get();
    }

    /**
     * Persiste atómicamente un nuevo cupón en el esquema del inquilino (US-E07-01 / US-E07-01.B).
     *
     * @param array<string, mixed> $data Datos validados provenientes de StoreCouponRequest.
     */
    public function createCoupon(array $data): Coupon
    {
        return DB::transaction(function () use ($data) {
            $startsAtUtc = !empty($data['starts_at'])
                ? Carbon::parse($data['starts_at'])->setTimezone('UTC')->toIso8601String()
                : null;

            $expiresAtUtc = Carbon::parse($data['expires_at'])->setTimezone('UTC')->toIso8601String();

            /** @var Coupon $coupon */
            $coupon = Coupon::create([
                'code'                 => strtoupper(trim((string) $data['code'])),
                'type'                 => $data['type'],
                'scope'                => $data['scope'] ?? 'ALL',
                'exclude_flash_items'  => (bool) ($data['exclude_flash_items'] ?? true),
                'value'                => number_format((float) $data['value'], 4, '.', ''),
                'min_purchase_amount'  => isset($data['min_purchase_amount'])
                    ? number_format((float) $data['min_purchase_amount'], 4, '.', '')
                    : '0.0000',
                'usage_limit_global'   => $data['usage_limit_global'] ?? null,
                'usage_limit_per_user' => $data['usage_limit_per_user'] ?? 1,
                'times_used'           => 0,
                'status'               => 'active',
                'starts_at'            => $startsAtUtc,
                'expires_at'           => $expiresAtUtc,
            ]);

            // Sincronización atómica de tablas pivote según el ámbito (US-E07-01.B)
            if ($coupon->scope === 'CATEGORIES' && !empty($data['category_ids'])) {
                $coupon->categories()->sync($data['category_ids']);
            } elseif ($coupon->scope === 'PRODUCTS' && !empty($data['product_ids'])) {
                $coupon->products()->sync($data['product_ids']);
            }

            return $coupon->load(['categories', 'products']);
        });
    }

    /**
     * Alterna el estado del cupón entre activo e inactivo.
     */
    public function toggleStatus(Coupon $coupon): Coupon
    {
        return DB::transaction(function () use ($coupon) {
            $newStatus = ($coupon->status === 'active') ? 'inactive' : 'active';
            $coupon->update(['status' => $newStatus]);

            return $coupon;
        });
    }

    /**
     * Revoca un cupón por su identificador primario.
     */
    public function revokeCoupon(int $couponId): Coupon
    {
        /** @var Coupon $coupon */
        $coupon = Coupon::findOrFail($couponId);
        return $this->toggleStatus($coupon);
    }

    /**
     * Revoca masivamente un lote de cupones marcando su estado como inactivo.
     *
     * @param array<int|string> $couponIds
     */
    public function bulkRevoke(array $couponIds, string $actorId): int
    {
        return DB::transaction(function () use ($couponIds, $actorId) {
            $updatedCount = Coupon::query()
                ->whereIn('id', $couponIds)
                ->where('status', 'active')
                ->update(['status' => 'inactive']);

            Log::info('Cupones comerciales revocados masivamente.', [
                'coupon_ids'    => $couponIds,
                'revoked_count' => $updatedCount,
                'actor_id'      => $actorId,
            ]);

            return $updatedCount;
        });
    }
}