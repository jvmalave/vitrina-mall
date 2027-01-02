<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Plantilla de respuesta rápida configurable por cada comercio en su esquema tenant_{uuid}.
 * Reutilizable tanto en Preguntas Públicas (Etapa 1) como en Mensajes Privados (Etapa 2).
 */
class QuickReplyTemplate extends Model
{
    use HasUuids;
    use SoftDeletes;

    public const SCOPE_ALL = 'all';
    public const SCOPE_PUBLIC_QA = 'public_qa';
    public const SCOPE_PRIVATE_CHAT = 'private_chat';

    public const MAX_TEMPLATES_PER_TENANT = 20;

    protected $table = 'quick_reply_templates';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'title',
        'body',
        'channel_scope',
        'sort_order',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'is_active'  => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    /**
     * Filtra únicamente plantillas activas.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Filtra plantillas válidas para un canal específico (incluyendo siempre las de ámbito 'all').
     */
    public function scopeForChannel(Builder $query, string $channel): Builder
    {
        if ($channel === self::SCOPE_ALL) {
            return $query;
        }

        return $query->whereIn('channel_scope', [self::SCOPE_ALL, $channel]);
    }

    /**
     * Orden canónico configurado por el comerciante.
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')
            ->orderBy('created_at');
    }
}
