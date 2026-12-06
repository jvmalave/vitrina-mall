<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Modelo de auditoría de notificaciones multicanal (US-E08-03).
 * Reside exclusivamente en el esquema aislado tenant_{uuid}.
 */
class NotificationLog extends Model
{
    use HasUuids;

    protected $table = 'notification_logs';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'order_id',
        'channel',
        'recipient',
        'external_message_id',
        'status',
        'error_message',
        'sent_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    /**
     * Orden vinculada a esta notificación.
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}