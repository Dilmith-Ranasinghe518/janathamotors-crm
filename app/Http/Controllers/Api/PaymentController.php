<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Validation\Rule;
use App\Support\AccountingSync;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentController extends Controller
{
    public function store(Request $request, Invoice $invoice)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'method' => ['required', Rule::in(Payment::METHODS)],
        ] + Payment::referenceRules('', 'method'), Payment::referenceMessages(''));

        if ($invoice->status === 'cancelled') {
            throw ValidationException::withMessages(['invoice' => ['Cannot pay a cancelled invoice.']]);
        }

        if ($data['amount'] > $invoice->due_amount) {
            throw ValidationException::withMessages(['amount' => ['Amount exceeds the outstanding due of '.$invoice->due_amount.'.']]);
        }

        $payment = DB::transaction(function () use ($data, $invoice, $request) {
            $payment = $invoice->payments()->create([
                'amount' => $data['amount'],
                'method' => $data['method'],
                'paid_at' => now(),
            ] + Payment::referenceFields($data['method'], $data) + [
                'received_by' => $request->user()->id,
            ]);

            $invoice->paid_amount += $data['amount'];
            $invoice->due_amount -= $data['amount'];
            $invoice->status = $invoice->due_amount <= 0 ? 'paid' : 'partial';
            $invoice->save();

            if ($invoice->customer_id) {
                $invoice->customer()->decrement('current_due', $data['amount']);
            }

            AccountingSync::record($invoice, 'payment');

            return $payment;
        });

        return response()->json($invoice->fresh(['payments', 'customer']), 201);
    }

    /**
     * Correct a payment: its amount, method or reference. The invoice's paid / due amounts and the
     * customer's balance move by the difference. The old and new values go in the activity log.
     */
    public function update(Request $request, Invoice $invoice, Payment $payment)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'method' => ['required', Rule::in(Payment::METHODS)],
        ] + Payment::referenceRules('', 'method'), Payment::referenceMessages(''));

        if ($invoice->status === 'cancelled') {
            throw ValidationException::withMessages(['invoice' => ['Cannot change a payment on a cancelled invoice.']]);
        }

        $difference = round((float) $data['amount'] - (float) $payment->amount, 2);
        if ($difference > round((float) $invoice->due_amount, 2)) {
            $most = number_format((float) $payment->amount + (float) $invoice->due_amount, 2, '.', '');
            throw ValidationException::withMessages(['amount' => ["This payment can be at most {$most}, the invoice total."]]);
        }

        $fields = ['amount', 'method', 'reference_no', 'bank_name', 'cheque_date'];
        $before = $this->snapshot($payment, $fields);

        DB::transaction(function () use ($data, $invoice, $payment, $difference) {
            $payment->update([
                'amount' => $data['amount'],
                'method' => $data['method'],
            ] + Payment::referenceFields($data['method'], $data));

            if ($difference != 0) {
                $invoice->paid_amount += $difference;
                $invoice->due_amount -= $difference;
                $invoice->status = $invoice->due_amount <= 0 ? 'paid' : ($invoice->paid_amount > 0 ? 'partial' : 'due');
                $invoice->save();

                if ($invoice->customer_id) {
                    $invoice->customer()->decrement('current_due', $difference);
                }
            }

            AccountingSync::record($invoice, 'payment');
        });

        $request->attributes->set('activity', [
            'action' => 'invoice.payment_update',
            'changes' => ['payment_id' => $payment->id, 'before' => $before, 'after' => $this->snapshot($payment->fresh(), $fields)],
        ]);

        return response()->json($invoice->fresh(['payments', 'customer']));
    }

    private function snapshot(Payment $payment, array $fields): array
    {
        return collect($fields)->mapWithKeys(fn ($f) => [$f => match ($f) {
            'amount' => (float) $payment->amount,
            'cheque_date' => $payment->cheque_date?->toDateString(),
            default => $payment->{$f},
        }])->all();
    }
}
