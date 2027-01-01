<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['invoice_id', 'amount', 'method', 'reference_no', 'bank_name', 'cheque_date', 'paid_at', 'received_by'])]
class Payment extends Model
{
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'cheque_date' => 'date:Y-m-d',
        ];
    }

    /** Methods that must carry a reference number (transfer reference or cheque number). */
    public const NEEDS_REFERENCE = ['bank_transfer', 'cheque'];

    public const METHODS = ['cash', 'card', 'bank_transfer', 'cheque', 'other'];

    /**
     * Validation rules for a payment's reference details. $prefix is '' for a payment, or
     * 'payment_' for the fields sent with an invoice. $method is the field holding the method.
     */
    public static function referenceRules(string $prefix, string $method): array
    {
        $needs = 'required_if:'.$method.','.implode(',', self::NEEDS_REFERENCE);

        return [
            $prefix.'reference_no' => [$needs, 'nullable', 'string', 'max:100'],
            $prefix.'bank_name' => ['nullable', 'string', 'max:100'],
            $prefix.'cheque_date' => ['nullable', 'date'],
        ];
    }

    public static function referenceMessages(string $prefix): array
    {
        return [$prefix.'reference_no.required_if' => 'Enter the transfer reference or cheque number.'];
    }

    /** The reference fields to store, kept only for a bank transfer or cheque. */
    public static function referenceFields(?string $method, array $data, string $prefix = ''): array
    {
        if (! in_array($method, self::NEEDS_REFERENCE, true)) {
            return ['reference_no' => null, 'bank_name' => null, 'cheque_date' => null];
        }
        $clean = fn ($key) => ($v = trim((string) ($data[$prefix.$key] ?? ''))) === '' ? null : $v;

        return [
            'reference_no' => $clean('reference_no'),
            'bank_name' => $clean('bank_name'),
            'cheque_date' => $method === 'cheque' ? $clean('cheque_date') : null,
        ];
    }

    /** e.g. "Cheque No. 004512, BOC, dated 2027-01-15" — for the bill and lists. */
    public function referenceLabel(): ?string
    {
        if (! $this->reference_no) {
            return null;
        }
        $parts = [($this->method === 'cheque' ? 'Cheque No. ' : 'Ref. ').$this->reference_no];
        if ($this->bank_name) {
            $parts[] = $this->bank_name;
        }
        if ($this->cheque_date) {
            $parts[] = 'dated '.$this->cheque_date->format('Y-m-d');
        }

        return implode(', ', $parts);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
