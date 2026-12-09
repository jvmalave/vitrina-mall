<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;



class Product extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'products';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'name',
        'slug',
        'description',
        'base_price',
        'base_cost_price',
        'tax_rate',
        'category_id',
        'is_active',
    ];

    protected $appends = [
        'effective_tax_rate',
    ];

    protected $casts = [
        'base_price' => 'decimal:4',
        'base_cost_price' => 'decimal:4',
        'tax_rate' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    /**
     * Categoría a la que pertenece el producto dentro del tenant.
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    /**
     * Matriz de variantes configurables del producto.
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class, 'product_id');
    }

    /**
     * Margen de ganancia bruto unitario base (Precio Base - Costo Base).
     */
    public function getBaseGrossMarginAttribute(): string
    {
        return bcsub((string) $this->base_price, (string) $this->base_cost_price, 4);
    }

    /**
     * Galería multimedia de fotografías asociadas al producto.
     */
    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class, 'product_id', 'id')->orderBy('sort_order', 'asc');
    }

    /**
     * Imagen principal de portada del producto.
     */
    public function defaultImage(): HasOne
    {
        return $this->hasOne(ProductImage::class, 'product_id', 'id')->where('is_default', true);
    }

    public function getEffectiveTaxRateAttribute(): string
    {
        return app(\App\Services\Commerce\TaxResolutionService::class)->resolveEffectiveRateForProduct($this);
    }
}
