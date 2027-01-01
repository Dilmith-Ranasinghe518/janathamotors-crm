<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['invoice_id', 'code', 'type', 'expires_at', 'last_opened_at', 'open_count'])]
class InvoiceShareLink extends Model
{
    /** No 0/O, 1/I/L or U, so a code read out over the phone is not mistyped. */
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTVWXYZ';

    public const CODE_LENGTH = 10;

    public const CODE_PATTERN = '[2-9A-HJKMNP-TV-Z]{10}';

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'last_opened_at' => 'datetime'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** The invoice's link for this bill type, made if needed, valid for $days more days. */
    public static function forInvoice(Invoice $invoice, string $type, int $days): self
    {
        $link = self::firstOrNew(['invoice_id' => $invoice->id, 'type' => $type]);
        if (! $link->exists) {
            do {
                $code = self::newCode();
            } while (self::where('code', $code)->exists());
            $link->code = $code;
        }
        $link->expires_at = now()->addDays($days);
        $link->save();

        return $link;
    }

    private static function newCode(): string
    {
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }

    public function url(): string
    {
        return config('bill_links.base_url').'/'.$this->code;
    }
}
