<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'invoice_no', 'customer_id', 'store_id', 'customer_name', 'customer_phone', 'customer_tin', 'customer_address',
    'vehicle_no', 'vehicle_model', 'vehicle_year',
    'delivery_date', 'place_of_supply', 'payment_mode', 'additional_info', 'vat_rate', 'vat_amount',
    'subtotal', 'discount', 'tax', 'total',
    'paid_amount', 'due_amount', 'status', 'is_credit', 'created_offline', 'client_ref', 'created_by',
    'delivery_name', 'delivery_address', 'delivery_phone', 'delivery_via', 'is_starred', 'remark',
])]
class Invoice extends Model
{
    protected function casts(): array
    {
        return [
            'is_credit' => 'boolean',
            'is_starred' => 'boolean',
            'created_offline' => 'boolean',
            'delivery_date' => 'date:Y-m-d',
            'vat_rate' => 'decimal:2',
            'vat_amount' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'tax' => 'decimal:2',
            'total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'due_amount' => 'decimal:2',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
