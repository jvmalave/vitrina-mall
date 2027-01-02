<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Mensaje individual perteneciente a una conversación privada contextual.
 * Soporta texto sanitizado y/o un adjunto de imagen almacenado de forma privada.
 */
class PrivateMessage extends Model
{
    use HasUuids;
    use SoftDeletes;

    public const SENDER_CUSTOMER = 'customer';
    public const SENDER_MERCHANT = 'merchant';
    public const SENDER_SYSTEM = 'system';

    protected $table = 'private_messages';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'conversation_id',
        'sender_type',
        'sender_user_id',
        'sender_display_name',
        'body',
        'attachment_path',
        'attachment_mime',
        'attachment_size_bytes',
        'is_ai_assisted',
        'read_at',
    ];

    protected $casts = [
        'attachment_size_bytes' => 'integer',
        'is_ai_assisted'        => 'boolean',
        'read_at'               => 'datetime',
        'created_at'            => 'datetime',
        'updated_at'            => 'datetime',
        'deleted_at'            => 'datetime',
    ];

    /**
     * Conversación padre dentro del mismo esquema tenant_{uuid}.
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(PrivateConversation::class, 'conversation_id');
    }

    /**
     * Indica si el mensaje posee una imagen adjunta persistida en almacenamiento privado.
     */
    public function hasAttachment(): bool
    {
        return is_string($this->attachment_path) && trim($this->attachment_path) !== '';
    }
}
