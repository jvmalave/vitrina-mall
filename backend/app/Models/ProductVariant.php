<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Entidad ProductVariant dentro del esquema transaccional del inquilino tenant_{uuid}.
 *
 * @property int                    $id
 * @property string                 $product_id
 * @property string                 $sku
 * @property string                 $price
 * @property string|null            $cost_price
 * @property string|null            $flash_price
 * @property CarbonInterface|null   $flash_starts_at
 * @property CarbonInterface|null   $flash_ends_at
 * @property int                    $stock
 * @property int                    $low_stock_threshold
 * @property bool                   $is_active
 * @property CarbonInterface|null   $created_at
 * @property CarbonInterface|null   $updated_at
 * @property-read string            $gross_margin
 */
class ProductVariant extends Model
{
    use HasFactory;

    protected $table = 'product_variants';

    /**
     * Regla Arquitectónica: La tabla product_variants no implementa SoftDeletes.
     */
    protected $fillable = [
        'product_id',
        'sku',
        'price',
        'cost_price',
        'flash_price',
        'flash_starts_at',
        'flash_ends_at',
        'stock',
        'low_stock_threshold',
        'is_active',
    ];

    protected $casts = [
        'price'               => 'decimal:4',
        'cost_price'          => 'decimal:4',
        'flash_price'         => 'decimal:4',
        'flash_starts_at'     => 'datetime',
        'flash_ends_at'       => 'datetime',
        'stock'               => 'integer',
        'low_stock_threshold' => 'integer',
        'is_active'           => 'boolean',
    ];

    /**
     * Producto padre al cual pertenece la variante.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /**
     * Valores de atributos asociados a la variante (Talla 42, Color Azul, etc.).
     */
    public function attributeValues(): BelongsToMany
    {
        return $this->belongsToMany(
            AttributeValue::class,
            'variant_attribute_values',
            'variant_id',
            'attribute_value_id'
        );
    }

    /**
     * Verifica si la variante cuenta con existencias físicas disponibles (RN-E04-02.3).
     */
    public function hasStock(): bool
    {
        return $this->stock > 0;
    }

    /**
     * Margen unitario efectivo de la variante (Precio - Costo) calculado con precisión arbitraria.
     */
    public function getGrossMarginAttribute(): string
    {
        if ($this->cost_price === null) {
            return number_format((float) $this->price, 4, '.', '');
        }

        return bcsub((string) $this->price, (string) $this->cost_price, 4);
    }

    /**
     * Evalúa si la variante cuenta con una venta flash activa en el instante UTC actual (RN-E07-03.1).
     */
    public function isFlashActiveNow(): bool
    {
        if ($this->flash_price === null || $this->flash_ends_at === null) {
            return false;
        }

        $now = Carbon::now('UTC');

        $started = $this->flash_starts_at === null || $now->greaterThanOrEqualTo($this->flash_starts_at->utc());
        $notExpired = $now->lessThan($this->flash_ends_at->utc());

        return $started && $notExpired;
    }

    /**
     * Retorna el precio de venta efectivo utilizando aritmética de dominio libre de floats (RN-E07-03.2).
     */
    public function getEffectivePrice(): string
    {
        if ($this->isFlashActiveNow() && $this->flash_price !== null) {
            return number_format((float) $this->flash_price, 2, '.', '');
        }

        return number_format((float) $this->price, 2, '.', '');
    }

    /**
     * Scope local para filtrar variantes con oferta flash activa.
     */
    public function scopeFlashActive(Builder $query): Builder
    {
        $now = Carbon::now('UTC')->toIso8601String();

        return $query->whereNotNull('flash_price')
            ->whereNotNull('flash_ends_at')
            ->where('flash_ends_at', '>', $now)
            ->where(function (Builder $sub) use ($now) {
                $sub->whereNull('flash_starts_at')
                    ->orWhere('flash_starts_at', '<=', $now);
            });
    }
}