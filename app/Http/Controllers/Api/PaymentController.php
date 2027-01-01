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
}
