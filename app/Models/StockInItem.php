<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An item in the separate Stock In list. Not linked to Inventory products. */
#[Fillable(['code', 'name', 'unit', 'location', 'notes', 'is_active', 'created_by'])]
class StockInItem extends Model
{
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'quantity' => 'integer'];
    }

    public static function enabled(): bool
    {
        return in_array(Setting::get('stock_in_enabled', 'true'), ['true', '1'], true);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(StockInEntry::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
