<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['accounts_dispatch_id', 'part_no', 'name', 'unit', 'cost_price', 'selling_price', 'quantity', 'category', 'brand', 'product_id', 'created_product'])]
class AccountsDispatchItem extends Model
{
    protected function casts(): array
    {
        return ['cost_price' => 'decimal:2', 'selling_price' => 'decimal:2', 'quantity' => 'integer', 'created_product' => 'boolean'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
