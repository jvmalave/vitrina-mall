<?php

declare(strict_types=1);

namespace App\Services\Commerce;

use App\Models\Category;
use App\Models\Product;
use App\Services\SaaS\TaxGovernanceService;
use Illuminate\Support\Facades\DB;

/**
 * Motor Tributario de Tres Niveles (Tienda -> Categoría -> Producto).
 * Soporta tanto precios PVP con IVA incluido (desglose inverso) como precios base + IVA,
 * operando con aritmética exacta BCMath.
 */
class TaxResolutionService
{
    /**
     * Obtiene la configuración fiscal de la tienda activa (tasa por defecto y si los precios incluyen IVA).
     *
     * @return array{tax_rate: string, prices_include_tax: bool}
     */
    public function getStoreTaxConfig(?string $tenantUuid = null): array
    {
        $uuid = $tenantUuid;
        if (! $uuid && app()->bound('current_tenant') && ! empty(app('current_tenant')->uuid)) {
            $uuid = (string) app('current_tenant')->uuid;
        }
        if (! $uuid) {
            $row = DB::selectOne('SHOW search_path');
            if (preg_match('/tenant_([0-9a-f-]{36})/i', (string) ($row->search_path ?? ''), $m)) {
                $uuid = $m[1];
            }
        }

        if ($uuid) {
            $tenant = DB::table('tenancy.tenants')->where('uuid', $uuid)->first();
            if ($tenant && isset($tenant->settings)) {
                $settings = is_string($tenant->settings)
                    ? json_decode($tenant->settings, true)
                    : (array) $tenant->settings;

                $fin = $settings['financial'] ?? [];
                $rate = isset($fin['tax_rate'])
                    ? number_format((float) $fin['tax_rate'], 2, '.', '')
                    : app(TaxGovernanceService::class)->getDefaultRate();
                $includeTax = array_key_exists('prices_include_tax', $fin)
                    ? (bool) $fin['prices_include_tax']
                    : true;

                return [
                    'tax_rate'           => $rate,
                    'prices_include_tax' => $includeTax,
                ];
            }
        }

        return [
            'tax_rate'           => app(TaxGovernanceService::class)->getDefaultRate(),
            'prices_include_tax' => true,
        ];
    }

    public function getStoreDefaultTaxRate(?string $tenantUuid = null): string
    {
        return $this->getStoreTaxConfig($tenantUuid)['tax_rate'];
    }

    public function doesStoreIncludeTaxInPrices(?string $tenantUuid = null): bool
    {
        return $this->getStoreTaxConfig($tenantUuid)['prices_include_tax'];
    }

    public function resolveEffectiveRateForProduct(?Product $product, ?string $storeDefaultRate = null): string
    {
        $storeRate = $storeDefaultRate ?? $this->getStoreDefaultTaxRate();

        if (! $product) {
            return $storeRate;
        }

        if ($product->tax_rate !== null && $product->tax_rate !== '') {
            return number_format((float) $product->tax_rate, 2, '.', '');
        }

        $category = $product->relationLoaded('category')
            ? $product->category
            : ($product->category_id ? Category::find($product->category_id) : null);

        if ($category && $category->tax_rate !== null && $category->tax_rate !== '') {
            return number_format((float) $category->tax_rate, 2, '.', '');
        }

        return $storeRate;
    }

    /**
     * Calcula el desglose fiscal completo línea por línea.
     * - Si $pricesIncludeTax = true: $line_subtotal ya es el PVP final con IVA incluido;
     *   se extrae Base = PVP / (1 + rate/100) y Tax = PVP - Base.
     * - Si $pricesIncludeTax = false: $line_subtotal es Base Neta;
     *   se calcula Tax = Base * (rate/100) y Total = Base + Tax.
     */
    public function calculateBreakdown(
        array $lines,
        string $discountAmount = '0.0000',
        bool $taxEnabled = true,
        ?bool $pricesIncludeTax = null
    ): array {
        $includeTax = $pricesIncludeTax ?? $this->doesStoreIncludeTaxInPrices();

        $grossSubtotal = '0.0000';
        foreach ($lines as $l) {
            $grossSubtotal = bcadd($grossSubtotal, bcadd((string) $l['line_subtotal'], '0', 4), 4);
        }

        $effectiveDiscount = bccomp($discountAmount, $grossSubtotal, 4) === 1
            ? $grossSubtotal
            : (bccomp($discountAmount, '0.0000', 4) === -1 ? '0.0000' : bcadd($discountAmount, '0', 4));

        $exemptSubtotal = '0.0000';
        $taxableSubtotal = '0.0000';
        $totalTax = '0.0000';
        $computedLines = [];

        $hasGross = bccomp($grossSubtotal, '0.0000', 4) === 1;
        $hasDiscount = bccomp($effectiveDiscount, '0.0000', 4) === 1;
        $allocatedDiscount = '0.0000';
        $totalCount = count($lines);

        $explicitDiscountTotal = '0.0000';
        foreach ($lines as $idx => $l) {
            $lineGross = bcadd((string) $l['line_subtotal'], '0', 4);
            $effectiveRate = $taxEnabled ? number_format((float) $l['tax_rate'], 2, '.', '') : '0.00';
            $explicitLineDisc = bcadd((string) ($l['line_discount'] ?? '0.0000'), '0', 4);
            if (bccomp($explicitLineDisc, $lineGross, 4) === 1) {
                $explicitLineDisc = $lineGross;
            }
            $explicitDiscountTotal = bcadd($explicitDiscountTotal, $explicitLineDisc, 4);

            if (! $hasDiscount || ! $hasGross) {
                $manualLineDiscount = '0.0000';
            } elseif ($idx === $totalCount - 1) {
                $manualLineDiscount = bcsub($effectiveDiscount, $allocatedDiscount, 4);
            } else {
                $weight = bcdiv($lineGross, $grossSubtotal, 8);
                $manualLineDiscount = bcmul($effectiveDiscount, $weight, 4);
                $allocatedDiscount = bcadd($allocatedDiscount, $manualLineDiscount, 4);
            }

            $lineDiscount = bcadd($explicitLineDisc, $manualLineDiscount, 4);
            if (bccomp($lineDiscount, $lineGross, 4) === 1) {
                $lineDiscount = $lineGross;
            }

            $netLineAmount = bcsub($lineGross, $lineDiscount, 4);
            if (bccomp($netLineAmount, '0.0000', 4) === -1) {
                $netLineAmount = '0.0000';
            }

            $isExempt = bccomp($effectiveRate, '0.00', 2) <= 0;

            if ($isExempt) {
                $netBase = $netLineAmount;
                $lineTax = '0.0000';
                $exemptSubtotal = bcadd($exemptSubtotal, $netBase, 4);
            } elseif ($includeTax) {
                // Desglose inverso: PVP = Base * (1 + r) => Base = PVP / (1 + r)
                $divisor = bcadd('1', bcdiv($effectiveRate, '100', 6), 6);
                $netBase = bcdiv($netLineAmount, $divisor, 4);
                $lineTax = bcsub($netLineAmount, $netBase, 4);
                $taxableSubtotal = bcadd($taxableSubtotal, $netBase, 4);
                $totalTax = bcadd($totalTax, $lineTax, 4);
            } else {
                // Modo Base + IVA: Base = netLineAmount, Tax = Base * r
                $netBase = $netLineAmount;
                $rateDecimal = bcdiv($effectiveRate, '100', 6);
                $lineTax = bcmul($netBase, $rateDecimal, 4);
                $taxableSubtotal = bcadd($taxableSubtotal, $netBase, 4);
                $totalTax = bcadd($totalTax, $lineTax, 4);
            }

            $computedLines[] = [
                'line_subtotal' => $lineGross,
                'tax_rate'      => $effectiveRate,
                'net_base'      => $netBase,
                'tax_amount'    => $lineTax,
                'is_exempt'     => $isExempt,
            ];
        }

        $netBasesSum = bcadd($exemptSubtotal, $taxableSubtotal, 4);
        $grandTotal = bcadd($netBasesSum, $totalTax, 4);

        return [
            'subtotal'           => $grossSubtotal,
            'discount_amount'    => bcadd($effectiveDiscount, $explicitDiscountTotal, 4),
            'exempt_subtotal'    => $exemptSubtotal,
            'taxable_subtotal'   => $taxableSubtotal,
            'tax_amount'         => $totalTax,
            'grand_total'        => $grandTotal,
            'prices_include_tax' => $includeTax,
            'lines'              => $computedLines,
        ];
    }
}
