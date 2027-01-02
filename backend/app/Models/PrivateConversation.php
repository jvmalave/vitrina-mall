<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Raíz de agregado para conversaciones privadas contextuales comprador–comercio.
 * Reside exclusivamente en el esquema aislado tenant_{uuid}.
 */
class PrivateConversation extends Model
{
    use HasUuids;
    use SoftDeletes;

    public const CONTEXT_PRODUCT = 'product';
    public const CONTEXT_ORDER = 'order';
    public const CONTEXT_GENERAL = 'general';

    public const STATUS_OPEN = 'open';
    public const STATUS_RESOLVED = 'resolved';
    public const STATUS_ARCHIVED = 'archived';

    protected $table = 'private_conversations';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'customer_user_id',
        'customer_display_name',
        'customer_email',
        'customer_phone',
        'context_type',
        'product_id',
        'order_id',
        'context_snapshot',
        'status',
        'unread_merchant_count',
        'unread_customer_count',
        'last_message_at',
        'last_message_preview',
        'last_sender_type',
        'closed_by',
        'closed_at',
    ];

    protected $casts = [
        'context_snapshot'      => 'array',
        'unread_merchant_count' => 'integer',
        'unread_customer_count' => 'integer',
        'last_message_at'       => 'datetime',
        'closed_at'             => 'datetime',
        'created_at'            => 'datetime',
        'updated_at'            => 'datetime',
        'deleted_at'            => 'datetime',
    ];

    /**
     * Producto contextual dentro del mismo esquema tenant_{uuid} (nullable).
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /**
     * Pedido contextual dentro del mismo esquema tenant_{uuid} (nullable).
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * Mensajes del hilo ordenados cronológicamente (desempate determinista por UUIDv7).
     */
    public function messages(): HasMany
    {
        return $this->hasMany(PrivateMessage::class, 'conversation_id')
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * Restringe la consulta estrictamente al comprador propietario del hilo (protección anti-IDOR).
     */
    public function scopeForCustomer(Builder $query, string $customerUserId): Builder
    {
        return $query->where('customer_user_id', $customerUserId);
    }

    /**
     * Filtra conversaciones que tienen mensajes sin leer por parte del comercio.
     */
    public function scopeUnreadForMerchant(Builder $query): Builder
    {
        return $query->where('unread_merchant_count', '>', 0);
    }

    /**
     * Orden canónico de bandeja: primero la actividad más reciente.
     */
    public function scopeOrderedForInbox(Builder $query): Builder
    {
        return $query->orderByDesc('last_message_at')
            ->orderByDesc('created_at');
    }
}
