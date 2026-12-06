<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductImage extends Model
{
    protected $table = 'product_images';

    protected $fillable = [
        'product_id',
        'variant_id',
        'image_path',
        'thumbnail_path',
        'is_default',
        'sort_order',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'sort_order' => 'integer',
        'variant_id' => 'integer',
    ];

    protected $appends = [
        'url',
        'thumbnail_url',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id', 'id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id', 'id');
    }

    /**
     * Retorna la ruta pública relativa de la imagen estándar.
     */
    public function getUrlAttribute(): string
    {
        return '/storage/' . ltrim($this->image_path, '/');
    }

    /**
     * Retorna la ruta pública relativa de la miniatura WebP.
     */
    public function getThumbnailUrlAttribute(): string
    {
        return '/storage/' . ltrim($this->thumbnail_path, '/');
    }
}