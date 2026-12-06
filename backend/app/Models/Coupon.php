<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Entidad de dominio Coupon confinada al esquema transaccional del tenant.
 * Soporta Segmentación Granular (US-E07-01.B) y Estados de Dominio.
 *
 * @property int $id
 * @property string $code
 * @property string $type
 * @property string $scope
 * @property bool $exclude_flash_items
 * @property string $value
 * @property string $min_purchase_amount
 * @property int|null $usage_limit_global
 * @property int $usage_limit_per_user
 * @property int $times_used
 * @property string $status
 * @property CarbonInterface|null $starts_at
 * @property CarbonInterface $expires_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class Coupon extends Model
{
    use HasFactory;

    protected $table = 'coupons';

    protected $fillable = [
        'code',
        'type',
        'scope',
        'exclude_flash_items',
        'value',
        'min_purchase_amount',
        'usage_limit_global',
        'usage_limit_per_user',
        'times_used',
        'status',
        'starts_at',
        'expires_at',
    ];

    protected $casts = [
        'scope'                => 'string',
        'exclude_flash_items'  => 'boolean',
        'value'                => 'decimal:4',
        'min_purchase_amount'  => 'decimal:4',
        'usage_limit_global'   => 'integer',
        'usage_limit_per_user' => 'integer',
        'times_used'           => 'integer',
        'starts_at'            => 'datetime',
        'expires_at'           => 'datetime',
        'status'               => 'string',
    ];

    /**
     * Categorías vinculadas para cupones con ámbito 'CATEGORIES'.
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(
            Category::class,
            'coupon_categories',
            'coupon_id',
            'category_id'
        )->withTimestamps();
    }

    /**
     * Productos vinculados para cupones con ámbito 'PRODUCTS'.
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(
            Product::class,
            'coupon_products',
            'coupon_id',
            'product_id'
        )->withTimestamps();
    }

    /**
     * Scope para cupones activos y no expirados.
     */
    public function scopeActive(Builder $query): Builder
    {
        $now = Carbon::now('UTC');

        return $query->where('status', 'active')
            ->where(function (Builder $sub) use ($now) {
                $sub->whereNull('starts_at')
                    ->orWhere('starts_at', '<=', $now);
            })
            ->where('expires_at', '>', $now)
            ->where(function (Builder $sub) {
                $sub->whereNull('usage_limit_global')
                    ->orWhereColumn('times_used', '<', 'usage_limit_global');
            });
    }

    /**
     * Valida si el cupón está vigente y utilizable en este instante.
     */
    public function isValidNow(): bool
    {
        $now = Carbon::now('UTC');

        if ($this->status !== 'active') {
            return false;
        }

        if ($this->starts_at && $now->lessThan($this->starts_at)) {
            return false;
        }

        if ($this->expires_at && $now->greaterThan($this->expires_at)) {
            return false;
        }

        if ($this->usage_limit_global !== null && $this->times_used >= $this->usage_limit_global) {
            return false;
        }

        return true;
    }
}