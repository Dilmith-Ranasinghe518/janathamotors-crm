<?php

namespace App\Support;

use App\Models\AccountingOutbox;
use App\Models\AccountsDispatch;
use App\Models\Invoice;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends every invoice and every later change to it to the separate accounting system.
 *
 * record() is called inside the transaction that changes the invoice, so a change and its outgoing
 * message are saved together or not at all. send() delivers the messages, straight after the response
 * and again from the scheduler, until the other side confirms them.
 */
class AccountingSync
{
    private const LOCK = 'accounting-sync-send';

    public static function enabled(): bool
    {
        return filled(config('accounting.url')) && filled(config('accounting.secret'));
    }

    /** @param string $event created | updated | number_changed | payment | voided | deleted | synced */
    public static function record(Invoice $invoice, string $event): void
    {
        if (! self::enabled()) {
            return;
        }

        $invoice = $event === 'deleted' ? $invoice : $invoice->fresh();
        $user = auth()->user();

        AccountingOutbox::create([
            'event_id' => (string) Str::uuid(),
            'event' => 'invoice.'.$event,
            'invoice_id' => $invoice->id,
            'invoice_no' => $invoice->invoice_no,
            'payload' => [
                'actor' => $user ? ['name' => $user->name, 'username' => $user->username, 'email' => $user->email] : null,
                'occurred_at' => now()->toIso8601String(),
                'invoice' => self::snapshot($invoice),
            ],
        ]);

        if ($event !== 'synced') {
            self::sendAfterResponse();
        }
    }

    /**
     * Tell Accounts that stock it sent was received or rejected. Goes through the same queue as the
     * invoices, so it is retried until Accounts confirms it.
     *
     * @param string $event received | rejected
     */
    public static function recordStock(AccountsDispatch $dispatch, string $event): void
    {
        if (! self::enabled()) {
            return;
        }
        $dispatch->loadMissing(['items.product:id,item_code,part_no', 'store:id,code,name', 'decider:id,name']);

        AccountingOutbox::create([
            'event_id' => (string) Str::uuid(),
            'event' => 'stock.'.$event,
            'invoice_id' => 0, // not an invoice
            'invoice_no' => $dispatch->dispatch_no,
            'payload' => [
                'occurred_at' => now()->toIso8601String(),
                'dispatch' => [
                    'uuid' => $dispatch->uuid,
                    'dispatch_no' => $dispatch->dispatch_no,
                    'status' => $dispatch->status,
                    'store' => $dispatch->store?->code,
                    'decided_by' => $dispatch->decider?->name,
                    'decided_at' => $dispatch->decided_at?->toIso8601String(),
                    'reason' => $dispatch->reject_reason,
                    'items' => $dispatch->items->map(fn ($i) => [
                        'part_no' => $i->part_no,
                        'quantity' => $i->quantity,
                        'item_code' => $i->product?->item_code,
                        'created_product' => $i->created_product,
                    ])->values()->all(),
                ],
            ],
        ]);

        self::sendAfterResponse();
    }

    /** The whole invoice as it is now: each message stands on its own, so none depends on another. */
    private static function snapshot(Invoice $invoice): array
    {
        $invoice->load(['items.product.category', 'items.product.brand', 'payments.receiver:id,name', 'customer', 'store:id,code,name', 'creator:id,name']);

        return [
            'id' => $invoice->id,
            'invoice_no' => $invoice->invoice_no,
            'created_at' => $invoice->created_at?->toIso8601String(),
            'status' => $invoice->status,
            'is_credit' => (bool) $invoice->is_credit,
            'store' => $invoice->store?->code,
            'created_by' => $invoice->creator?->name,
            'customer' => [
                'id' => $invoice->customer_id,
                'name' => $invoice->customer_name ?: $invoice->customer?->name,
                'phone' => $invoice->customer_phone ?: $invoice->customer?->phone,
                'email' => $invoice->customer?->email,
                'tin' => $invoice->customer_tin ?: $invoice->customer?->tin,
                'address' => $invoice->customer_address ?: $invoice->customer?->address,
            ],
            'vehicle_no' => $invoice->vehicle_no,
            'vehicle_model' => $invoice->vehicle_model,
            'vehicle_year' => $invoice->vehicle_year,
            'payment_mode' => $invoice->payment_mode,
            'additional_info' => $invoice->additional_info,
            'subtotal' => (float) $invoice->subtotal,
            'discount' => (float) $invoice->discount,
            'total' => (float) $invoice->total,
            'vat_rate' => (float) $invoice->vat_rate,
            'vat_amount' => (float) $invoice->vat_amount,
            'paid_amount' => (float) $invoice->paid_amount,
            'due_amount' => (float) $invoice->due_amount,
            'items' => $invoice->items->map(fn ($item) => [
                'product_id' => $item->product_id,
                'item_code' => $item->product?->item_code,
                'part_no' => $item->product?->part_no,
                'name' => $item->product?->name ?? 'Deleted product',
                'category' => $item->product?->category?->name,
                'brand' => $item->product?->brand?->name,
                'quantity' => (int) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'discount' => (float) $item->discount,
                'line_total' => (float) $item->line_total,
                'unit_cost' => (float) ($item->product?->cost_price ?? 0),
            ])->values()->all(),
            'payments' => $invoice->payments->sortBy('id')->map(fn ($p) => [
                'id' => $p->id,
                'amount' => (float) $p->amount,
                'method' => $p->method,
                'reference_no' => $p->reference_no,
                'bank_name' => $p->bank_name,
                'cheque_date' => $p->cheque_date?->toDateString(),
                'paid_at' => $p->paid_at?->toIso8601String(),
                'received_by' => $p->receiver?->name,
            ])->values()->all(),
        ];
    }

    /** Put every existing invoice in the queue. Safe to repeat: the other side skips what it already has. */
    public static function queueAll(): int
    {
        $count = 0;
        Invoice::query()->orderBy('id')->chunkById(200, function ($invoices) use (&$count) {
            foreach ($invoices as $invoice) {
                self::record($invoice, 'synced');
                $count++;
            }
        });

        return $count;
    }

    private static function sendAfterResponse(): void
    {
        if (app()->runningInConsole() || app()->bound('accounting.send-scheduled')) {
            return;
        }
        app()->instance('accounting.send-scheduled', true);
        app()->terminating(function () {
            try {
                self::send(10, 10);
            } catch (Throwable $e) {
                report($e); // the scheduler tries again
            }
        });
    }

    /** Deliver waiting messages, oldest first. Stops when the other side cannot be reached. */
    public static function send(int $limit = 500, int $maxSeconds = 50): array
    {
        $result = ['sent' => 0, 'rejected' => 0, 'error' => null];
        if (! self::enabled()) {
            return ['error' => 'The accounting sync is not set up (ACCOUNTING_WEBHOOK_URL / ACCOUNTING_WEBHOOK_SECRET).'] + $result;
        }

        $lock = Cache::lock(self::LOCK, $maxSeconds + 30);
        if (! $lock->get()) {
            return ['error' => 'Already sending.'] + $result;
        }

        try {
            $until = microtime(true) + $maxSeconds;
            while ($result['sent'] + $result['rejected'] < $limit && microtime(true) < $until) {
                $message = AccountingOutbox::where('status', 'pending')->orderBy('id')->first();
                // Keep the order: while the oldest one is waiting to retry, the rest wait too.
                if (! $message || $message->next_attempt_at?->isFuture()) {
                    break;
                }

                [$ok, $retry, $error] = self::deliver($message);
                $message->attempts++;
                if ($ok) {
                    $message->fill(['status' => 'sent', 'sent_at' => now(), 'last_error' => null, 'next_attempt_at' => null])->save();
                    $result['sent']++;
                } elseif ($retry) {
                    // 1, 2, 4 ... minutes, at most an hour.
                    $message->fill(['last_error' => $error, 'next_attempt_at' => now()->addMinutes(min(60, 2 ** min(6, $message->attempts - 1)))])->save();
                    $result['error'] = $error;
                    break;
                } else {
                    $message->fill(['status' => 'rejected', 'last_error' => $error])->save();
                    $result['rejected']++;
                    $result['error'] = $error;
                }
            }
        } finally {
            $lock->release();
        }

        return $result;
    }

    /** @return array{0: bool, 1: bool, 2: ?string} delivered, worth retrying, error */
    private static function deliver(AccountingOutbox $message): array
    {
        $body = json_encode([
            'event_id' => $message->event_id,
            'event' => $message->event,
            'sequence' => $message->id,
        ] + $message->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $timestamp = (string) now()->timestamp;

        try {
            $response = Http::timeout(config('accounting.timeout'))->connectTimeout(5)->withoutRedirecting()
                ->withHeaders([
                    'Accept' => 'application/json',
                    'X-Webhook-Timestamp' => $timestamp,
                    'X-Webhook-Signature' => hash_hmac('sha256', $timestamp.'.'.$body, config('accounting.secret')),
                ])
                ->withBody($body, 'application/json')
                ->post(config('accounting.url'));
        } catch (Throwable $e) {
            return [false, true, 'Could not reach the accounting system: '.Str::limit($e->getMessage(), 300)];
        }

        if ($response->successful()) {
            return [true, false, null];
        }
        $error = 'HTTP '.$response->status().': '.Str::limit((string) ($response->json('message') ?? 'unexpected reply'), 300);

        // Only a message the other side calls invalid is set aside; everything else is worth retrying.
        return [false, $response->status() !== 422, $error];
    }

    public static function status(): array
    {
        $pending = AccountingOutbox::where('status', 'pending');

        return [
            'enabled' => self::enabled(),
            'url' => config('accounting.url'),
            'invoices' => Invoice::count(),
            'pending' => (clone $pending)->count(),
            'rejected' => AccountingOutbox::where('status', 'rejected')->count(),
            'sent' => AccountingOutbox::where('status', 'sent')->count(),
            'last_sent_at' => AccountingOutbox::max('sent_at') ? \Illuminate\Support\Carbon::parse(AccountingOutbox::max('sent_at'))->toIso8601String() : null,
            'last_error' => (clone $pending)->orderBy('id')->value('last_error')
                ?? AccountingOutbox::where('status', 'rejected')->latest('id')->value('last_error'),
        ];
    }

    /** Try everything that has not arrived again now. */
    public static function retryNow(): void
    {
        AccountingOutbox::whereIn('status', ['pending', 'rejected'])->update(['status' => 'pending', 'next_attempt_at' => null]);
    }
}
