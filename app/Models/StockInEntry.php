<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** One stock-in (or correction). Entries are never changed or removed; a mistake is fixed with a correction. */
#[Fillable(['stock_in_item_id', 'quantity', 'balance_after', 'note', 'user_id', 'ip_address'])]
class StockInEntry extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'balance_after' => 'integer', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Stock in entries cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Stock in entries cannot be deleted.'));
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(StockInItem::class, 'stock_in_item_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
