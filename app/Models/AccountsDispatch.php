<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Stock sent from Janatha Accounts, waiting to be received or rejected. */
#[Fillable(['uuid', 'dispatch_no', 'store_id', 'status', 'notes', 'sent_by', 'sent_at', 'decided_by', 'decided_at', 'reject_reason'])]
class AccountsDispatch extends Model
{
    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountsDispatchItem::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
