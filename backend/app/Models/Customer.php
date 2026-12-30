<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    use HasUuids;

    protected $table = 'customers';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'full_name',
        'id_number',
        'phone',
        'email',
        'address',
        'credit_limit',
        'custom_initial_percent',
        'credit_blocked',
        'credit_blocked_reason',
        'current_balance',
        'notes',
        'is_active',
    ];

    protected $casts = [
        'credit_limit'    => 'decimal:4',
        'credit_blocked'  => 'boolean',
        'current_balance' => 'decimal:4',
        'is_active'       => 'boolean',
    ];

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(CustomerLedgerEntry::class, 'customer_id')->orderByDesc('created_at');
    }
}
