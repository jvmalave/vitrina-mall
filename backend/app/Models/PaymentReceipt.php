<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Modelo de Dominio: Comprobante de Pago Móvil / Transferencia (Modalidad Single).
 * Reside en el esquema dinámico tenant_{uuid}.
 *
 * @property int $id
 * @property string $order_id
 * @property string $bank_code
 * @property string $id_number
 * @property string $phone_number
 * @property string $reference
 * @property string $amount
 * @property string $payment_date
 * @property string|null $receipt_image_path
 * @property string $status
 * @property string|null $verified_by
 * @property CarbonInterface|null $verified_at
 * @property string|null $rejection_reason
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class PaymentReceipt extends Model
{
    use HasFactory;

    protected $table = 'payment_receipts';

    protected $fillable = [
        'order_id',
        'bank_code',
        'id_number',
        'phone_number',
        'reference',
        'amount',
        'payment_date',
        'receipt_image_path',
        'status',
        'verified_by',
        'verified_at',
        'rejection_reason',
    ];

    protected $casts = [
        'amount'       => 'string',
        'payment_date' => 'date:Y-m-d',
        'verified_at'  => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function isVerified(): bool
    {
        return $this->status === 'verified';
    }

    public function isPending(): bool
    {
        return $this->status === 'pending_verification';
    }
}