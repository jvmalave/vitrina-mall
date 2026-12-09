<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Modelo de Dominio: Línea de Pedido (Snapshot Inmutable - RN-E08-01.2).
 * Reside en el esquema dinámico tenant_{uuid}.
 *
 * @property int $id
 * @property string $order_id
 * @property string|null $product_id
 * @property int|null $variant_id
 * @property string $product_name
 * @property string $sku
 * @property string $unit_price
 * @property int $quantity
 * @property string $line_subtotal
 * @property array|null $variant_attributes
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class OrderItem extends Model
{
    use HasFactory;

    protected $table = 'order_items';

    protected $fillable = [
        'order_id',
        'product_id',
        'variant_id',
        'product_name',
        'sku',
        'unit_price',
        'quantity',
        'line_subtotal',
        'tax_rate',
        'tax_amount',
        'variant_attributes',
    ];

    protected $casts = [
        'unit_price'         => 'string',
        'line_subtotal'      => 'string',
        'tax_rate'           => 'decimal:2',
        'tax_amount'         => 'string',
        'quantity'           => 'integer',
        'variant_attributes' => 'array',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }
}