<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerLedgerEntry extends Model
{
    protected $table = 'customer_ledger_entries';

    protected $fillable = [
        'customer_id',
        'order_id',
        'type',
        'amount',
        'balance_after',
        'payment_method',
        'reference',
        'due_date',
        'installments_count',
        'installment_frequency',
        'status',
        'last_reminded_at',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'amount'             => 'decimal:4',
        'balance_after'      => 'decimal:4',
        'installments_count' => 'integer',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }
}
