<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\DTOs\FinancialBreakdownDTO;
use App\Models\Coupon;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Servicio de Dominio Financiero para Validación y Cálculo Aritmético de Cupones.
 * 
 * Cumplimiento de Reglas:
 * - RN-E07-01.1: Unicidad y aislamiento en el esquema transaccional del tenant.
 * - RN-E07-01.2: Normalización y vigencia temporal en UTC estricto.
 * - RN-E07-02.1: Aritmética de alta precisión con BCMath libre de comas flotantes binarias.
 * - RN-E07-02.2: Enlace proyectivo de descuento sin consumo anticipado del cupo.
 * - US-E07-01.B: Segmentación granular (ALL, CATEGORIES, PRODUCTS) y no acumulación con ofertas flash.
 */
class CouponCalculationService
{
    /**
     * Tasa impositiva estándar por defecto (16% de IVA).
     */
    private const DEFAULT_TAX_RATE = '0.16';

    /**
     * Evalúa y calcula el beneficio económico del cupón sin incrementar su contador de usos (RN-E07-02.1 y RN-E07-02.2).
     * Soporta segmentación granular por producto/categoría y exclusión de ofertas flash (US-E07-01.B).
     *
     * @param string                           $code      Código del cupón.
     * @param string                           $subtotal  Subtotal actual de la orden en formato decimal string.
     * @param string|null                      $userId    ID del usuario autenticado (si aplica).
     * @param string                           $taxRate   Tasa de impuesto aplicable (por defecto '0.16').
     * @param array<int, array<string, mixed>> $cartItems Lista opcional de líneas del carrito para evaluación granular.
     *
     * @throws ValidationException
     */
    public function evaluateAndCalculate(
        string $code,
        string $subtotal,
        ?string $userId = null,
        string $taxRate = self::DEFAULT_TAX_RATE,
        array $cartItems = []
    ): FinancialBreakdownDTO {
        $normalizedCode = strtoupper(trim($code));

        /** @var Coupon|null $coupon */
        $coupon = Coupon::with(['categories', 'products'])
            ->where('code', $normalizedCode)
            ->first();

        if (!$coupon) {
            throw ValidationException::withMessages([
                'code' => ['El cupón ingresado no existe o se encuentra inactivo.'],
            ]);
        }

        // Validación de estado activo (compatible con is_active boolean o status string)
        $isActive = isset($coupon->is_active) ? (bool) $coupon->is_active : ($coupon->status === 'active');
        if (!$isActive) {
            throw ValidationException::withMessages([
                'code' => ['El cupón ingresado no existe o se encuentra inactivo.'],
            ]);
        }

        $now = Carbon::now('UTC');

        // Validación de vigencia cronológica en UTC
        $startsAt = $coupon->starts_at ?? $coupon->starts_at_utc ?? null;
        if ($startsAt && $now->lessThan(Carbon::parse($startsAt)->utc())) {
            throw ValidationException::withMessages([
                'code' => ['La promoción asociada a este cupón aún no ha comenzado.'],
            ]);
        }

        $expiresAt = $coupon->expires_at ?? $coupon->expires_at_utc ?? null;
        if ($expiresAt && $now->greaterThan(Carbon::parse($expiresAt)->utc())) {
            throw ValidationException::withMessages([
                'code' => ['El cupón ha expirado.'],
            ]);
        }

        // Validación de límite global de usos (usage_limit o usage_limit_global)
        $limitGlobal = $coupon->usage_limit ?? $coupon->usage_limit_global ?? null;
        $currentUses = $coupon->used_count ?? $coupon->times_used ?? 0;
        if ($limitGlobal !== null && $currentUses >= (int) $limitGlobal) {
            throw ValidationException::withMessages([
                'code' => ['El cupón ha alcanzado su límite de canjes.'],
            ]);
        }

        // Validación de límite por usuario
        $limitPerUser = $coupon->usage_limit_per_user ?? null;
        if ($userId !== null && $limitPerUser !== null) {
            $userUsageCount = DB::table('orders')
                ->where('user_id', $userId)
                ->where('coupon_id', $coupon->id)
                ->where('status', 'paid')
                ->count();

            if ($userUsageCount >= (int) $limitPerUser) {
                throw ValidationException::withMessages([
                    'code' => ['Ha superado el límite de uso personal para este cupón.'],
                ]);
            }
        }

        // --- EVALUACIÓN DE BASE ELEGIBLE SEGÚN ÁMBITO Y EXCLUSIÓN FLASH (US-E07-01.B) ---
        $eligibleBase = $this->calculateEligibleBase($coupon, $subtotal, $cartItems);

        // Validación de monto mínimo de compra sobre la base elegible
        $minPurchase = (string) ($coupon->min_purchase_amount ?? '0.00');
        if (bccomp($eligibleBase, $minPurchase, 2) === -1) {
            throw ValidationException::withMessages([
                'code' => ["Los artículos aplicables no alcanzan el monto mínimo de compra requerido ($ {$minPurchase})."],
            ]);
        }

        // --- ARITMÉTICA FINANCIERA ESTRICTA CON BCMATH (RN-E07-02.1) ---
        $discountAmount = '0.00';
        $couponValue = (string) $coupon->value;

        if ($coupon->type === 'percentage') {
            $factor = bcdiv($couponValue, '100', 4);
            $rawDiscount = bcmul($eligibleBase, $factor, 2);
            $discountAmount = (bccomp($rawDiscount, $eligibleBase, 2) === 1) ? $eligibleBase : $rawDiscount;
        } elseif ($coupon->type === 'fixed_amount') {
            $discountAmount = (bccomp($couponValue, $eligibleBase, 2) === 1) ? $eligibleBase : $couponValue;
        }

        // El descuento no puede exceder el subtotal general de la compra
        if (bccomp($discountAmount, $subtotal, 2) === 1) {
            $discountAmount = $subtotal;
        }

        $taxableBase = bcsub($subtotal, $discountAmount, 2);
        $taxAmount = bcmul($taxableBase, $taxRate, 2);
        $grandTotal = bcadd($taxableBase, $taxAmount, 2);

        return new FinancialBreakdownDTO(
            originalSubtotal: number_format((float) $subtotal, 2, '.', ''),
            discountAmount: number_format((float) $discountAmount, 2, '.', ''),
            taxableBase: number_format((float) $taxableBase, 2, '.', ''),
            taxAmount: number_format((float) $taxAmount, 2, '.', ''),
            grandTotal: number_format((float) $grandTotal, 2, '.', ''),
            appliedCouponCode: $coupon->code,
            isFreeShipping: false
        );
    }

    /**
     * Determina de forma determinista la base elegible sumando únicamente las líneas del carrito
     * que califiquen para el ámbito configurado y excluyendo artículos en venta flash activa.
     *
     * @param array<int, array<string, mixed>> $cartItems
     */
    private function calculateEligibleBase(Coupon $coupon, string $subtotal, array $cartItems): string
    {
        // Si no se suministraron ítems individuales, se asume el subtotal como base general
        if (empty($cartItems)) {
            return $subtotal;
        }

        $allowedCategoryIds = $coupon->categories->pluck('id')->map(fn ($id) => (int) $id)->toArray();

        // Incluir subcategorías descendientes cuando el cupón apunta a una categoría padre
        if ($coupon->scope === 'CATEGORIES' && !empty($allowedCategoryIds) && \Illuminate\Support\Facades\Schema::hasColumn('categories', 'parent_id')) {
            $allCategories = DB::table('categories')->select('id', 'parent_id')->get();
            $childrenByParent = [];
            foreach ($allCategories as $cat) {
                if ($cat->parent_id !== null) {
                    $childrenByParent[(int) $cat->parent_id][] = (int) $cat->id;
                }
            }
            $queue = $allowedCategoryIds;
            $expanded = array_flip($allowedCategoryIds);
            while (!empty($queue)) {
                $current = array_shift($queue);
                foreach ($childrenByParent[$current] ?? [] as $childId) {
                    if (!isset($expanded[$childId])) {
                        $expanded[$childId] = true;
                        $queue[] = $childId;
                    }
                }
            }
            $allowedCategoryIds = array_map('intval', array_keys($expanded));
        }
        $allowedProductIds = $coupon->products->pluck('id')->map(fn ($id) => (string) $id)->toArray();

        $eligibleAccumulator = '0.00';
        $hasAnyQualifyingItem = false;

        foreach ($cartItems as $item) {
            // Regla de no acumulación: excluir si la variante cuenta con venta flash activa (US-E07-01.B)
            $isFlash = (bool) ($item['is_flash_active'] ?? $item['isFlashActive'] ?? false);
            if ($coupon->exclude_flash_items && $isFlash) {
                continue;
            }

            // Evaluación de ámbito (Scope)
            $isScopeMatch = match ($coupon->scope) {
                'CATEGORIES' => in_array((int) ($item['category_id'] ?? 0), $allowedCategoryIds, true),
                'PRODUCTS'   => in_array((string) ($item['product_id'] ?? ''), $allowedProductIds, true),
                default      => true, // 'ALL'
            };

            if ($isScopeMatch) {
                $hasAnyQualifyingItem = true;
                $unitPrice = number_format((float) ($item['price'] ?? 0), 2, '.', '');
                $qty = (string) ((int) ($item['quantity'] ?? 1));
                $lineTotal = bcmul($unitPrice, $qty, 2);
                $eligibleAccumulator = bcadd($eligibleAccumulator, $lineTotal, 2);
            }
        }

        if (!$hasAnyQualifyingItem || bccomp($eligibleAccumulator, '0.00', 2) === 0) {
            throw ValidationException::withMessages([
                'code' => ['Este cupón no es aplicable a ninguno de los artículos de su carrito o las variantes seleccionadas ya cuentan con oferta flash.'],
            ]);
        }

        return $eligibleAccumulator;
    }
}