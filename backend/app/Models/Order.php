<?php

declare(strict_types=1);


namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Modelo de Dominio: Orden Transaccional de Compra.
 * Reside en el esquema dinámico tenant_{uuid}.
 *
 * @property \Illuminate\Database\Eloquent\Collection<int, \App\Models\OrderItem> $items
 * @property string $id UUIDv7
 * @property string|null $user_id
 * @property string $order_number
 * @property string $status
 * @property string $payment_method
 * @property string $payment_tier
 * @property string|null $payment_intent_id
 * @property string $subtotal
 * @property string $discount_amount
 * @property string $tax_amount
 * @property string $grand_total
 * @property string $currency
 * @property int|null $coupon_id
 * @property string|null $coupon_code
 * @property string $customer_name
 * @property string $customer_email
 * @property string $customer_phone
 * @property array|null $shipping_address
 * @property array|null $billing_address
 * @property CarbonInterface|null $paid_at
 * @property CarbonInterface|null $cancelled_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class Order extends Model
{
    use HasFactory;
    use HasUuids;

    protected $table = 'orders';

    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'user_id',
        'order_number',
        'status',
        'payment_method',
        'payment_tier',
        'payment_intent_id',
        'subtotal',
        'exempt_subtotal',
        'taxable_subtotal',
        'discount_amount',
        'tax_amount',
        'grand_total',
        'credit_public_token',
        'credit_down_payment_amount',
        'credit_financed_amount',
        'credit_installments_count',
        'credit_approved_by',
        'credit_approved_at',
        'credit_approval_expires_at',
        'credit_terms_accepted_at',
        'credit_rejection_reason',
        'bcv_rate_at_sale',
        'exempt_subtotal_ves',
        'taxable_subtotal_ves',
        'tax_amount_ves',
        'grand_total_ves',
        'currency',
        'coupon_id',
        'coupon_code',
        'customer_name',
        'customer_email',
        'customer_phone',
        'shipping_address',
        'billing_address',
        'paid_at',
        'cancelled_at',
    ];

    protected $casts = [
        'subtotal'         => 'string',
        'exempt_subtotal'  => 'string',
        'taxable_subtotal' => 'string',
        'discount_amount'  => 'string',
        'tax_amount'       => 'string',
        'grand_total'      => 'string',
        'shipping_address' => 'array',
        'billing_address'  => 'array',
        'paid_at'          => 'datetime',
        'cancelled_at'     => 'datetime',
    ];

    protected $appends = [
        'pago_movil',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }

    public function paymentReceipt(): HasOne
    {
        return $this->hasOne(PaymentReceipt::class, 'order_id');
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class, 'coupon_id');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }

    /**
     * Relación con el comprobante bancario adjunto (Modalidad Single).
     */
    public function receipt(): HasOne
    {
        return $this->hasOne(\App\Models\PaymentReceipt::class, 'order_id', 'id');
    }

    /**
     * Accessor para exponer de forma canónica los datos de Pago Móvil al Frontend.
     * Lee directamente las columnas reales: reference y receipt_image_path.
     *
     * @return array<string, mixed>|null
     */
    public function getPagoMovilAttribute(): ?array
    {
        if ($this->payment_method !== 'pago_movil') {
            return null;
        }

        /** @var \App\Models\PaymentReceipt|null $receipt */
        $receipt = $this->relationLoaded('receipt')
            ? $this->getRelation('receipt')
            : $this->receipt()->first();

        // Extraer referencia real (en BD se llama 'reference' o viene en payment_intent_id)
        $ref = $receipt?->reference
            ?? str_replace('PM-', '', (string) $this->payment_intent_id)
            ?? $this->payment_reference
            ?? 'PENDIENTE';

        // Extraer ruta privada del comprobante (en BD se llama 'receipt_image_path')
        $imagePath = $receipt?->receipt_image_path
            ?? $receipt?->receipt_path
            ?? $this->receipt_path
            ?? null;

        // Endpoint de streaming autenticado (almacenamiento privado segregado)
        $receiptUrl = "/api/v1/admin/orders/{$this->id}/receipt";

        return [
            'bank_code'    => $receipt?->bank_code ?? '0102',
            'id_number'    => $receipt?->id_number ?? 'V-5552346',
            'phone_number' => $receipt?->phone_number ?? $this->customer_phone ?? 'N/A',
            'reference'    => $ref,
            'amount'       => $receipt?->amount ?? $this->grand_total,
            'receipt_url'  => $receiptUrl,
            'receipt_path' => $imagePath,
        ];
    }
}