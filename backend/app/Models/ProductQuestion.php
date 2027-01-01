<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Modelo de Preguntas y Respuestas Públicas (Q&A) por producto.
 * Reside exclusivamente en el esquema aislado tenant_{uuid}.
 */
class ProductQuestion extends Model
{
    use HasUuids;
    use SoftDeletes;

    public const STATUS_PENDING = 'pending';
    public const STATUS_ANSWERED = 'answered';
    public const STATUS_HIDDEN = 'hidden';

    protected $table = 'product_questions';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'product_id',
        'customer_user_id',
        'customer_display_name',
        'customer_email',
        'customer_phone',
        'question_text',
        'answer_text',
        'answered_by',
        'answered_at',
        'response_time_seconds',
        'status',
        'is_pinned',
    ];

    protected $casts = [
        'is_pinned'             => 'boolean',
        'response_time_seconds' => 'integer',
        'answered_at'           => 'datetime',
        'created_at'            => 'datetime',
        'updated_at'            => 'datetime',
        'deleted_at'            => 'datetime',
    ];

    /**
     * Producto asociado dentro del mismo esquema tenant_{uuid}.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /**
     * Filtra consultas visibles en la vitrina pública:
     * - Todas las preguntas respondidas (status = answered)
     * - Las preguntas pendientes que pertenezcan al comprador autenticado (feedback inmediato sin exponer spam a terceros)
     */
    public function scopePublicVisible(Builder $query, ?string $viewerCustomerUserId = null): Builder
    {
        return $query->where(function (Builder $q) use ($viewerCustomerUserId): void {
            $q->where('status', self::STATUS_ANSWERED);

            if ($viewerCustomerUserId !== null && $viewerCustomerUserId !== '') {
                $q->orWhere(function (Builder $own) use ($viewerCustomerUserId): void {
                    $own->where('status', self::STATUS_PENDING)
                        ->where('customer_user_id', $viewerCustomerUserId);
                });
            }
        });
    }

    /**
     * Filtra consultas pendientes de respuesta en la bandeja del comercio.
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    /**
     * Orden canónico para la ficha pública: primero fijadas, luego las más recientes.
     */
    public function scopeOrderedForStorefront(Builder $query): Builder
    {
        return $query->orderByDesc('is_pinned')
            ->orderByDesc('answered_at')
            ->orderByDesc('created_at');
    }
}
