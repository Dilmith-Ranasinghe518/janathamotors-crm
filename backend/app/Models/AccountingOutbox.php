<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['event_id', 'event', 'invoice_id', 'invoice_no', 'payload', 'status', 'attempts', 'last_error', 'next_attempt_at', 'sent_at'])]
class AccountingOutbox extends Model
{
    protected $table = 'accounting_outbox';

    protected function casts(): array
    {
        return ['payload' => 'array', 'next_attempt_at' => 'datetime', 'sent_at' => 'datetime'];
    }
}
