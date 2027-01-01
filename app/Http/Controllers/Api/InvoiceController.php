<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockLedger;
use App\Models\WhatsappOrder;
use App\Models\Store;
use App\Support\AmountInWords;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Support\AccountingSync;
use App\Support\ProductSearch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InvoiceController extends Controller
{
    use \App\Support\PrintsCompanyHeader;

    public const PAYMENT_MODES = ['cash', 'card', 'bank_transfer', 'cheque', 'credit', 'online'];

    public function index(Request $request)
    {
        return Invoice::query()
            ->with('customer:id,name,phone,tin,address')
            ->when($request->integer('customer_id'), fn ($q, $id) => $q->where('customer_id', $id))
            ->when($request->string('status')->isNotEmpty(), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->boolean('starred'), fn ($q) => $q->where('is_starred', true))
            ->when($request->filled('type'), fn ($q) => $q->where('is_credit', $request->input('type') === 'credit'))
            ->when($request->filled('store_id'), fn ($q) => $q->where('store_id', $request->input('store_id')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->date('to')))
            ->when($request->string('search')->trim()->isNotEmpty(), function ($q) use ($request) {
                $term = '%'.$request->string('search')->trim().'%';
                $q->where(fn ($q) => $q->where('invoice_no', 'like', $term)
                    ->orWhere('remark', 'like', $term)
                    ->orWhere('customer_name', 'like', $term)
                    ->orWhere('customer_phone', 'like', $term)
                    ->orWhere('vehicle_no', 'like', $term)
                    ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', $term)->orWhere('phone', 'like', $term))
                    ->tap(fn ($q) => ProductSearch::orWhereContains($q, 'items', (string) $request->string('search'))));
            })
            ->latest()
            ->latest('id')
            ->paginate(min(max($request->integer('per_page', 20), 1), 200))
            ->withQueryString();
    }

    /**
     * Star an invoice or change its remark. These are notes for the shop only: the bill, its
     * totals and the accounting system are not touched.
     */
    public function updateFlag(Request $request, Invoice $invoice)
    {
        $data = $request->validate([
            'is_starred' => ['sometimes', 'boolean'],
            'remark' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        if (array_key_exists('remark', $data)) {
            $data['remark'] = trim((string) $data['remark']) ?: null;
        }

        $request->attributes->set('activity', [
            'changes' => ['before' => $invoice->only(array_keys($data)), 'after' => $data],
        ]);
        $invoice->update($data);

        return response()->json($invoice->only('id', 'is_starred', 'remark'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'is_credit' => ['boolean'],
            // Credit bills must be raised against a registered customer.
            'customer_id' => ['nullable', 'required_if_accepted:is_credit', 'exists:customers,id'],
            'store_id' => ['nullable', 'exists:stores,id'],
            // Bills saved while offline: when the sale happened (kept as the bill date).
            'sold_at' => ['nullable', 'date', 'before:+1 day', 'after:-30 days'],  // allows a till clock a little fast
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:50'],
            'vehicle_no' => ['nullable', 'string', 'max:100'],
            'vehicle_model' => ['nullable', 'string', 'max:255'],
            'vehicle_year' => ['nullable', 'string', 'max:50'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'customer_tin' => ['nullable', 'string', 'max:50'],
            'customer_address' => ['nullable', 'string', 'max:500'],
            'delivery_date' => ['nullable', 'date'],
            'place_of_supply' => ['nullable', 'string', 'max:255'],
            'payment_mode' => ['nullable', Rule::in(self::PAYMENT_MODES)],
            'additional_info' => ['nullable', 'string', 'max:1000'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_reference_no' => [Rule::requiredIf(fn () => $this->needsPaymentReference($request)), 'nullable', 'string', 'max:100'],
            'payment_bank_name' => ['nullable', 'string', 'max:100'],
            'payment_cheque_date' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1'],
            // A line is either an existing product, or a new item typed on the invoice (name + price).
            'items.*.product_id' => ['nullable', 'required_without:items.*.new_product_name', 'exists:products,id'],
            'items.*.new_product_name' => ['nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
        ], [
            'customer_id.required' => 'Please select a customer for this credit bill.',
            'customer_id.required_if_accepted' => 'Please select a customer for this credit bill.',
            'payment_reference_no.required' => 'Enter the transfer reference or cheque number.',
        ]);

        // The same bill sent again (a retry, or an offline bill re-uploaded) returns the first copy.
        $clientRef = $this->clientRef($request);
        if ($clientRef && ($existing = Invoice::where('client_ref', $clientRef)->first())) {
            return response()->json($existing->load('items.product', 'customer'), 200);
        }
        $offlineSale = $request->header('X-Offline-Sale') === '1';

        $invoice = DB::transaction(function () use (&$data, $request, $clientRef, $offlineSale) {
            $newItemStock = $this->createProductsFromLines($data['items'], $data['store_id'] ?? null, $request);

            // Stock is not a limit: selling more than is on hand takes the product below zero
            // until a purchase or adjustment brings it back.

            $customerId = $data['customer_id'] ?? null;
            $customerName = ! empty($data['customer_name']) ? trim($data['customer_name']) : null;
            $customerPhone = ! empty($data['customer_phone']) ? trim($data['customer_phone']) : null;
            $vehicleNo = ! empty($data['vehicle_no']) ? trim($data['vehicle_no']) : null;

            // Link the sale to its customer (created if new), so it shows in their purchase history.
            if (! $customerId && ($customerName || $customerPhone)) {
                $customerId = Customer::forSale($customerName, $customerPhone, $vehicleNo)?->id;
            }

            $subtotal = collect($data['items'])->sum(
                fn ($item) => ($item['quantity'] * $item['unit_price']) - ($item['discount'] ?? 0)
            );
            $discount = $data['discount'] ?? 0;
            $this->enforceDiscountLimit($data['items'], (float) $discount, $request);
            // Selling prices already include VAT: it is broken out of the total, never added on top.
            $tax = 0;
            $total = $subtotal - $discount;
            $paidAmount = min($data['paid_amount'] ?? 0, $total);
            $dueAmount = $total - $paidAmount;

            $invoice = Invoice::create([
                'invoice_no' => $this->nextInvoiceNumber($offlineSale ? ($data['sold_at'] ?? null) : null),
                'customer_id' => $customerId,
                'store_id' => $data['store_id'] ?? null,
                'customer_name' => $customerName,
                'customer_phone' => $customerPhone,
                'vehicle_no' => $vehicleNo,
                'vehicle_model' => $data['vehicle_model'] ?? null,
                'vehicle_year' => $data['vehicle_year'] ?? null,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'tax' => $tax,
                'total' => $total,
                'paid_amount' => $paidAmount,
                'due_amount' => $dueAmount,
                'status' => $dueAmount <= 0 ? 'paid' : ($paidAmount > 0 ? 'partial' : 'due'),
                'is_credit' => $data['is_credit'] ?? false,
                'created_offline' => $offlineSale,
                'client_ref' => $clientRef,
                'created_by' => $request->user()->id,
            ] + $this->taxInvoiceFields($data, (float) Setting::get('tax_rate', 0), $total));

            $this->rememberCustomerTaxDetails($customerId, $data);
            $this->linkProductsToInvoice($newItemStock, $invoice);

            foreach ($data['items'] as $item) {
                $lineTotal = ($item['quantity'] * $item['unit_price']) - ($item['discount'] ?? 0);

                $invoice->items()->create([
                    'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'discount' => $item['discount'] ?? 0,
                    'line_total' => $lineTotal,
                ]);

                $product = Product::find($item['product_id']);

                StockLedger::create([
                    'product_id' => $item['product_id'],
                    'store_id' => $data['store_id'] ?? $product?->store_id,
                    'type' => 'sale',
                    'quantity' => -$item['quantity'],
                    'reference_type' => Invoice::class,
                    'reference_id' => $invoice->id,
                    'created_by' => $request->user()->id,
                ]);
            }

            if ($paidAmount > 0) {
                $method = $this->paymentMethodFor($data['payment_mode'] ?? null);
                $invoice->payments()->create([
                    'amount' => $paidAmount,
                    'method' => $method,
                    'paid_at' => now(),
                    'received_by' => $request->user()->id,
                ] + Payment::referenceFields($method, $data, 'payment_'));
            }

            if ($invoice->customer_id) {
                $invoice->customer()->increment('current_due', $dueAmount);
            }

            // Offline bills keep the time of the sale, not the time they were uploaded.
            if ($offlineSale && ! empty($data['sold_at'])) {
                $soldAt = \Illuminate\Support\Carbon::parse($data['sold_at']);
                $invoice->forceFill(['created_at' => $soldAt])->saveQuietly();
                $invoice->payments()->update(['paid_at' => $soldAt]);
            }

            AccountingSync::record($invoice, 'created');

            return $invoice;
        });

        return response()->json($invoice->load('items.product', 'customer'), 201);
    }

    public function update(Request $request, Invoice $invoice)
    {
        if ($invoice->status === 'cancelled') {
            return response()->json(['message' => 'Cancelled invoices cannot be edited.'], 422);
        }

        $data = $request->validate([
            'customer_id' => [$invoice->is_credit ? 'required' : 'nullable', 'exists:customers,id'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:50'],
            'vehicle_no' => ['nullable', 'string', 'max:100'],
            'vehicle_model' => ['nullable', 'string', 'max:255'],
            'vehicle_year' => ['nullable', 'string', 'max:50'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'customer_tin' => ['nullable', 'string', 'max:50'],
            'customer_address' => ['nullable', 'string', 'max:500'],
            'delivery_date' => ['nullable', 'date'],
            'place_of_supply' => ['nullable', 'string', 'max:255'],
            'payment_mode' => ['nullable', Rule::in(self::PAYMENT_MODES)],
            'additional_info' => ['nullable', 'string', 'max:1000'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_reference_no' => [Rule::requiredIf(fn () => $this->needsPaymentReference($request)), 'nullable', 'string', 'max:100'],
            'payment_bank_name' => ['nullable', 'string', 'max:100'],
            'payment_cheque_date' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1'],
            // A line is either an existing product, or a new item typed on the invoice (name + price).
            'items.*.product_id' => ['nullable', 'required_without:items.*.new_product_name', 'exists:products,id'],
            'items.*.new_product_name' => ['nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
        ], [
            'customer_id.required' => 'Please select a customer for this credit bill.',
            'customer_id.required_if_accepted' => 'Please select a customer for this credit bill.',
            'payment_reference_no.required' => 'Enter the transfer reference or cheque number.',
        ]);

        $updatedInvoice = DB::transaction(function () use (&$data, $invoice, $request) {
            $newItemStock = $this->createProductsFromLines($data['items'], $invoice->store_id, $request);

            // Revert stock for existing items
            foreach ($invoice->items as $oldItem) {
                StockLedger::create([
                    'product_id' => $oldItem->product_id,
                    'store_id' => $this->soldFromStore($invoice, $oldItem->product_id),
                    'type' => 'return',
                    'quantity' => $oldItem->quantity,
                    'reference_type' => Invoice::class,
                    'reference_id' => $invoice->id,
                    'created_by' => $request->user()->id,
                    'note' => 'Stock restored for invoice edit',
                ]);
            }

            // Revert customer due balance if invoice had a customer
            if ($invoice->customer_id && $invoice->due_amount > 0) {
                $invoice->customer()->decrement('current_due', $invoice->due_amount);
            }

            $customerId = $data['customer_id'] ?? null;
            $customerName = ! empty($data['customer_name']) ? trim($data['customer_name']) : null;
            $customerPhone = ! empty($data['customer_phone']) ? trim($data['customer_phone']) : null;
            $vehicleNo = ! empty($data['vehicle_no']) ? trim($data['vehicle_no']) : null;

            if (! $customerId && ($customerName || $customerPhone)) {
                $customerId = Customer::forSale($customerName, $customerPhone, $vehicleNo)?->id;
            }

            // Delete old line items
            $invoice->items()->delete();

            // Calculate totals
            $subtotal = collect($data['items'])->sum(
                fn ($item) => ($item['quantity'] * $item['unit_price']) - ($item['discount'] ?? 0)
            );
            $discount = $data['discount'] ?? 0;
            $this->enforceDiscountLimit($data['items'], (float) $discount, $request);
            // Selling prices already include VAT: it is broken out of the total, never added on top.
            $tax = 0;
            $total = $subtotal - $discount;
            $paidAmount = min($data['paid_amount'] ?? $invoice->paid_amount, $total);
            $dueAmount = $total - $paidAmount;
            $status = $dueAmount <= 0 ? 'paid' : ($paidAmount > 0 ? 'partial' : 'due');

            $invoice->update([
                'customer_id' => $customerId,
                'customer_name' => $customerName,
                'customer_phone' => $customerPhone,
                'vehicle_no' => $vehicleNo,
                'vehicle_model' => $data['vehicle_model'] ?? null,
                'vehicle_year' => $data['vehicle_year'] ?? null,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'tax' => $tax,
                'total' => $total,
                'paid_amount' => $paidAmount,
                'due_amount' => $dueAmount,
                'status' => $status,
            ] + $this->taxInvoiceFields($data, (float) $invoice->vat_rate, $total));

            $this->rememberCustomerTaxDetails($customerId, $data);
            $this->linkProductsToInvoice($newItemStock, $invoice);

            // Create new line items & stock ledger entries
            foreach ($data['items'] as $item) {
                $lineTotal = ($item['quantity'] * $item['unit_price']) - ($item['discount'] ?? 0);

                $invoice->items()->create([
                    'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'discount' => $item['discount'] ?? 0,
                    'line_total' => $lineTotal,
                ]);

                StockLedger::create([
                    'product_id' => $item['product_id'],
                    'store_id' => $invoice->store_id ?? Product::whereKey($item['product_id'])->value('store_id'),
                    'type' => 'sale',
                    'quantity' => -$item['quantity'],
                    'reference_type' => Invoice::class,
                    'reference_id' => $invoice->id,
                    'created_by' => $request->user()->id,
                    'note' => 'Deducted for invoice edit',
                ]);
            }

            if ($invoice->customer_id && $dueAmount > 0) {
                $invoice->customer()->increment('current_due', $dueAmount);
            }

            // A changed mode of payment, or its reference, goes on the payment taken with the bill.
            $first = $invoice->payments()->orderBy('id')->first();
            $takenWithBill = $first && abs($first->paid_at->diffInSeconds($invoice->created_at)) <= 120;
            if (! empty($data['payment_mode']) && $data['payment_mode'] !== 'credit' && $takenWithBill) {
                $method = $this->paymentMethodFor($data['payment_mode']);
                $first->update(['method' => $method] + Payment::referenceFields($method, $data, 'payment_'));
            }

            AccountingSync::record($invoice, 'updated');

            return $invoice;
        });

        return response()->json($updatedInvoice->load('items.product', 'customer'));
    }

    public function show(Invoice $invoice)
    {
        return $invoice->load(['items.product.brand', 'items.product.vehicleBrand', 'items.product.vehicleModel', 'customer', 'payments', 'creator:id,name']);
    }

    /**
     * Change an invoice's number. Automatic numbering carries on as before and skips any number already used.
     */
    public function updateNumber(Request $request, Invoice $invoice)
    {
        $request->merge(['invoice_no' => trim((string) $request->input('invoice_no'))]);
        $data = $request->validate([
            'invoice_no' => ['required', 'string', 'max:50', 'regex:~^[A-Za-z0-9][A-Za-z0-9 /_.#-]*$~', Rule::unique('invoices', 'invoice_no')->ignore($invoice->id)],
        ], [
            'invoice_no.regex' => 'Use only letters, numbers, spaces and / - _ . #',
            'invoice_no.unique' => 'Another invoice already has this number.',
        ]);

        if ($data['invoice_no'] !== $invoice->invoice_no) {
            DB::transaction(function () use ($invoice, $data) {
                $invoice->update($data);
                AccountingSync::record($invoice, 'number_changed');
            });
        }

        return response()->json($invoice->fresh(['items.product', 'customer']));
    }

    /** The store this invoice took the product from, so a return goes back to the same store. */
    private function soldFromStore(Invoice $invoice, int $productId): ?int
    {
        return StockLedger::where('reference_type', Invoice::class)
            ->where('reference_id', $invoice->id)
            ->where('product_id', $productId)
            ->where('type', 'sale')
            ->whereNotNull('store_id')
            ->latest('id')
            ->value('store_id');
    }

    public function void(Invoice $invoice)
    {
        if ($invoice->status === 'cancelled') {
            return response()->json(['message' => 'Invoice is already cancelled.'], 422);
        }

        DB::transaction(function () use ($invoice) {
            foreach ($invoice->items as $item) {
                StockLedger::create([
                    'product_id' => $item->product_id,
                    'store_id' => $this->soldFromStore($invoice, $item->product_id),
                    'type' => 'return',
                    'quantity' => $item->quantity,
                    'reference_type' => Invoice::class,
                    'reference_id' => $invoice->id,
                    'created_by' => request()->user()->id,
                    'note' => 'Reversed via invoice void',
                ]);
            }

            if ($invoice->customer_id) {
                $invoice->customer()->decrement('current_due', $invoice->due_amount);
            }

            $invoice->update(['status' => 'cancelled', 'due_amount' => 0]);
            AccountingSync::record($invoice, 'voided');
        });

        return response()->json($invoice->fresh(['items.product', 'customer']));
    }

    /**
     * Admin only: permanently delete an invoice in any status. Its stock movements (sales, and any
     * returns from edits or a void) are removed, which puts the stock back exactly as it was before
     * the sale; its payments go too, and an unpaid balance comes off the customer's account.
     */
    public function destroy(Request $request, Invoice $invoice)
    {
        DB::transaction(function () use ($invoice, $request) {
            $restored = StockLedger::where('reference_type', Invoice::class)
                ->where('reference_id', $invoice->id)
                ->sum('quantity');

            StockLedger::where('reference_type', Invoice::class)->where('reference_id', $invoice->id)->delete();

            // A voided invoice already took its balance off the customer; an open one has not.
            if ($invoice->status !== 'cancelled' && $invoice->customer_id && $invoice->due_amount > 0) {
                $invoice->customer()->decrement('current_due', $invoice->due_amount);
            }

            $request->attributes->set('activity', [
                'changes' => [
                    'invoice_no' => $invoice->invoice_no,
                    'status' => $invoice->status,
                    'total' => $invoice->total,
                    'customer' => $invoice->customer_name,
                    'stock_units_restored' => (int) -$restored,
                ],
            ]);

            AccountingSync::record($invoice, 'deleted');
            $invoice->payments()->delete();
            $invoice->items()->delete();
            $invoice->delete();
        });

        return response()->json(null, 204);
    }

    /**
     * Download the bill as PDF: the normal bill, or (?type=vat) the tax invoice when the purchaser has a TIN.
     */
    /**
     * Delivery note / parcel label (From: us, To: the customer). The destination comes from the
     * invoice's WhatsApp order if it has one, otherwise from the invoice / customer record.
     */
    /**
     * What the delivery note prints: details edited for this invoice first, otherwise the
     * WhatsApp order's, then the invoice's, then the customer's.
     */
    private function deliveryDetails(Invoice $invoice): array
    {
        $invoice->loadMissing('customer');
        $order = WhatsappOrder::where('invoice_id', $invoice->id)->latest('id')->first();

        $via = null;
        if ($order) {
            $partner = ['pickme' => 'PickMe', 'uber' => 'Uber', 'bus' => 'Bus', 'dhl' => 'DHL', 'prompt_xp' => 'Prompt XP', 'pronto' => 'Pronto', 'domex' => 'Domex'][$order->shipping_partner] ?? $order->shipping_partner;
            $detail = $order->tracking_no ?: trim(implode(' · ', array_filter([$order->bus_route, $order->vehicle_no, $order->driver_name, $order->driver_mobile])));
            $via = trim($partner.($detail ? " ({$detail})" : '')) ?: null;
        }

        $defaults = [
            'name' => $order?->customer_name ?: ($invoice->customer_name ?: $invoice->customer?->name),
            'address' => $order?->shipping_address ?: ($invoice->customer_address ?: $invoice->customer?->address),
            'phone' => $order?->customer_phone ?: ($invoice->customer_phone ?: $invoice->customer?->phone),
            'via' => $via,
        ];
        $edited = [
            'name' => $invoice->delivery_name,
            'address' => $invoice->delivery_address,
            'phone' => $invoice->delivery_phone,
            'via' => $invoice->delivery_via,
        ];

        return [
            'details' => array_map(fn ($key) => filled($edited[$key]) ? $edited[$key] : $defaults[$key], array_combine(array_keys($defaults), array_keys($defaults))),
            'defaults' => $defaults,
            'edited' => collect($edited)->filter(fn ($v) => filled($v))->isNotEmpty(),
        ];
    }

    /** The delivery note's details, for the dialog shown before opening it. */
    public function showDeliveryDetails(Invoice $invoice)
    {
        $info = $this->deliveryDetails($invoice);

        return response()->json([...$info['details'], 'defaults' => $info['defaults'], 'edited' => $info['edited']]);
    }

    /** Save the delivery note's details for this invoice. A value equal to the invoice's own is not stored. */
    public function updateDeliveryDetails(Request $request, Invoice $invoice)
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:1000'],
            'phone' => ['nullable', 'string', 'max:50'],
            'via' => ['nullable', 'string', 'max:255'],
        ]);

        $defaults = $this->deliveryDetails($invoice)['defaults'];
        $clean = fn ($v) => ($v = trim((string) $v)) === '' ? null : $v;
        $store = fn ($key) => ($value = $clean($data[$key] ?? null)) === $clean($defaults[$key]) ? null : $value;

        $invoice->update([
            'delivery_name' => $store('name'),
            'delivery_address' => $store('address'),
            'delivery_phone' => $store('phone'),
            'delivery_via' => $store('via'),
        ]);

        return $this->showDeliveryDetails($invoice->fresh());
    }

    public function deliveryNote(Invoice $invoice)
    {
        ['name' => $name, 'address' => $address, 'phone' => $phone, 'via' => $shipping] = $this->deliveryDetails($invoice)['details'];

        if (blank($name) || (blank($address) && blank($phone))) {
            return response()->json([
                'message' => 'Add the customer\'s name and an address or phone number to print a delivery note.',
            ], 422);
        }

        $company = $this->companyDetails();
        $pdf = Pdf::loadView('invoices.delivery', [
            'invoice' => $invoice,
            'company' => $company,
            'brands' => $this->brandLogos((string) $company['delivery_brands']),
            'recipient' => [
                'name' => $name,
                // Commas or new lines split the address over several lines on the label.
                'address_lines' => array_values(array_filter(array_map('trim', preg_split('/\r?\n|,(?=\s*[A-Za-z0-9])/', (string) $address)))),
                'phone' => $phone,
            ],
            'shipping' => $shipping,
        ])->setPaper('a5', 'portrait');

        $fileName = preg_replace('~[\\\\/:*?"<>|]+~', '-', $invoice->invoice_no);

        return $pdf->download("{$fileName}-delivery-note.pdf");
    }

    /**
     * Brands for the delivery note, each with its logo (resources/images/brands/<brand>.png) when
     * one exists, matched on the brand's first word, e.g. "Mitsubishi Motors" → mitsubishi.png.
     * Brands without a logo file print as text.
     */
    private function brandLogos(string $brands): array
    {
        return collect(explode(',', $brands))
            ->map(fn ($name) => trim($name))
            ->filter()
            ->map(function ($name) {
                $key = strtolower(preg_replace('/[^a-z0-9]/i', '', strtok($name, ' ')));
                $file = resource_path("images/brands/{$key}.png");

                return [
                    'name' => $name,
                    'logo' => is_file($file) ? 'data:image/png;base64,'.base64_encode(file_get_contents($file)) : null,
                ];
            })
            ->values()
            ->all();
    }

    public function pdf(Request $request, Invoice $invoice)
    {
        [$pdf, $fileName] = $this->buildBill($invoice, $request->query('type') === 'vat');

        return $pdf->download($fileName);
    }

    /** How long a bill link sent to a customer on WhatsApp keeps working. */
    /** How long a bill link sent to a customer works, unless Settings says otherwise. */
    public const SHARE_LINK_DAYS = 30;

    /** Days a newly sent bill link works: the "Bill link validity" setting (1–365), else 30. */
    public static function shareLinkDays(): int
    {
        $days = (int) Setting::get('bill_link_days');

        return $days >= 1 && $days <= 365 ? $days : self::SHARE_LINK_DAYS;
    }

    /**
     * Everything needed to send the bill on WhatsApp: the customer's number in international form
     * (empty if unknown, so WhatsApp asks for a contact), a ready message and a signed link to the PDF
     * that works without signing in, for SHARE_LINK_DAYS days.
     */
    public function whatsapp(Request $request, Invoice $invoice)
    {
        $data = $request->validate(['type' => ['nullable', Rule::in(['normal', 'vat'])]]);
        if ($invoice->status === 'cancelled') {
            return response()->json(['message' => 'This invoice was voided, so it cannot be sent.'], 422);
        }
        $invoice->load('customer');
        $order = WhatsappOrder::where('invoice_id', $invoice->id)->latest('id')->first();
        $phone = $invoice->customer_phone ?: ($order?->customer_phone ?: $invoice->customer?->phone);
        $name = $invoice->customer_name ?: ($invoice->customer?->name ?: $order?->customer_name);
        $isVat = ($data['type'] ?? 'normal') === 'vat' && filled($invoice->customer_tin ?: $invoice->customer?->tin);

        $days = self::shareLinkDays();
        // On the public website when it is set up (the CRM's address stays private), else on the CRM.
        $url = self::shortLinksEnabled()
            ? \App\Models\InvoiceShareLink::forInvoice($invoice, $isVat ? 'vat' : 'normal', $days)->url()
            : url(\Illuminate\Support\Facades\URL::temporarySignedRoute(
                'invoices.shared-pdf',
                now()->addDays($days),
                ['id' => $invoice->id, 'type' => $isVat ? 'vat' : null],
                absolute: false,
            ));

        $company = $this->companyDetails()['name'];
        $money = fn ($v) => 'LKR '.number_format((float) $v, 2);
        $lines = [
            'Hello'.($name ? ' '.trim($name) : '').',',
            '',
            "Thank you for choosing {$company}. Here is your ".($isVat ? 'tax invoice' : 'invoice')." {$invoice->invoice_no} for {$money($invoice->total)}."
                .((float) $invoice->due_amount > 0 ? " Balance due: {$money($invoice->due_amount)}." : ''),
            '',
            $url,
            '',
            '(This link works for '.$days.' '.($days === 1 ? 'day' : 'days').'.)',
        ];

        return response()->json([
            'phone' => self::whatsappNumber($phone),
            'phone_display' => $phone,
            'message' => implode("\n", $lines),
            'url' => $url,
            'file_name' => $this->billFileName($invoice, $isVat),
            'type' => $isVat ? 'vat' : 'normal',
            'link_days' => $days,
        ]);
    }

    /**
     * The bill PDF for a customer who opens the WhatsApp link. No sign-in: the route only answers
     * a valid, unexpired signature (see whatsapp()), so the link cannot be guessed or changed.
     */
    public function sharedPdf(Request $request, string $id)
    {
        // Looked up only after the signature check (the route takes a plain id), so a changed
        // link is refused the same way whether or not that invoice exists.
        $invoice = Invoice::findOrFail($id);
        if ($invoice->status === 'cancelled') {
            return response('This invoice has been cancelled. Please contact us for details.', 410)->header('Content-Type', 'text/plain; charset=UTF-8');
        }
        [$pdf, $fileName] = $this->buildBill($invoice, $request->query('type') === 'vat');

        return $pdf->stream($fileName)->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex');
    }

    public static function shortLinksEnabled(): bool
    {
        return filled(config('bill_links.base_url')) && filled(config('bill_links.proxy_key'));
    }

    /**
     * The bill behind a short link, for the public website's bill-link script only: it must send
     * the proxy key. Customers never call this; they open https://<website>/b/<code>.
     */
    public function proxiedPdf(Request $request, string $code)
    {
        $key = (string) config('bill_links.proxy_key');
        if ($key === '' || ! hash_equals($key, (string) $request->header('X-Bill-Proxy-Key'))) {
            abort(404);
        }
        $link = \App\Models\InvoiceShareLink::with('invoice')->where('code', strtoupper($code))->first();
        if (! $link || ! $link->invoice || $link->expires_at->isPast()) {
            return response('This link has expired or is not valid. Please contact us for a new one.', 404)->header('Content-Type', 'text/plain; charset=UTF-8');
        }
        if ($link->invoice->status === 'cancelled') {
            return response('This invoice has been cancelled. Please contact us for details.', 410)->header('Content-Type', 'text/plain; charset=UTF-8');
        }
        $link->forceFill(['last_opened_at' => now(), 'open_count' => $link->open_count + 1])->saveQuietly();
        [$pdf, $fileName] = $this->buildBill($link->invoice, $link->type === 'vat');

        return $pdf->stream($fileName)->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex');
    }

    /**
     * A Sri Lankan or international phone number in the digits-only form WhatsApp links use
     * (0771234567 -> 94771234567), or null if it does not look like a phone number.
     */
    public static function whatsappNumber(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 10 && $digits[0] === '0') {
            $digits = '94'.substr($digits, 1);
        } elseif (strlen($digits) === 9 && $digits[0] !== '0') {
            $digits = '94'.$digits;
        }

        return strlen($digits) >= 10 && strlen($digits) <= 15 ? $digits : null;
    }

    private function billFileName(Invoice $invoice, bool $isVat): string
    {
        // Invoice numbers may contain "/" (e.g. JMINV/2026/00010), which a file name cannot.
        $fileName = preg_replace('~[\\\\/:*?"<>|]+~', '-', $invoice->invoice_no);

        return $isVat ? "{$fileName}-tax-invoice.pdf" : "{$fileName}.pdf";
    }

    /**
     * The bill PDF and its file name: the normal bill, or the tax invoice when asked for and the purchaser has a TIN.
     *
     * @return array{0: \Barryvdh\DomPDF\PDF, 1: string}
     */
    private function buildBill(Invoice $invoice, bool $wantVat): array
    {
        $invoice->load(['items.product.brand', 'items.product.vehicleBrand', 'items.product.vehicleModel', 'customer', 'creator:id,name']);

        // A tax invoice needs the purchaser's TIN; without one the normal bill is issued instead.
        $purchaserTin = $invoice->customer_tin ?: $invoice->customer?->tin;
        $isVat = $wantVat && filled($purchaserTin);
        $logoPath = resource_path('images/logo.png');

        $pdf = Pdf::loadView('invoices.bill', [
            'isVat' => $isVat,
            'purchaserTin' => $purchaserTin,
            'invoice' => $invoice,
            'company' => $this->companyDetails(),
            'vat' => $this->vatBreakdown($invoice),
            'paymentMode' => $invoice->payment_mode ? ucwords(str_replace('_', ' ', $invoice->payment_mode)) : null,
            // Transfer references and cheque numbers of the payments, for the bill.
            'paymentReferences' => $invoice->payments()->orderBy('id')->get()->map->referenceLabel()->filter()->values()->all(),
            'icons' => $this->billIcons(),
            'logoDataUri' => file_exists($logoPath)
                ? 'data:image/png;base64,'.base64_encode(file_get_contents($logoPath))
                : null,
        ]);

        return [$pdf, $this->billFileName($invoice, $isVat)];
    }

    /**
     * Splits the VAT-inclusive bill into value of supply + VAT, line by line.
     * Line amounts are nudged by any rounding cent so they add up exactly to the value of supply.
     */
    private function vatBreakdown(Invoice $invoice): array
    {
        $rate = (float) $invoice->vat_rate;
        $total = (float) $invoice->total;
        $vatAmount = (float) $invoice->vat_amount;
        $supply = round($total - $vatAmount, 2);

        // Older bills had tax added on top, so their line prices are already VAT-exclusive.
        $factor = (float) $invoice->tax > 0 ? 1 : 1 + $rate / 100;

        $lines = $invoice->items->map(fn ($item) => [
            'item' => $item,
            'unit_excl' => round($item->unit_price / $factor, 2),
            'amount_excl' => round($item->line_total / $factor, 2),
        ])->values()->all();

        $linesSum = round(array_sum(array_column($lines, 'amount_excl')), 2);
        $discountExcl = 0.0;
        if ((float) $invoice->discount > 0) {
            $discountExcl = round($linesSum - $supply, 2);
        } elseif ($lines && $linesSum !== $supply) {
            $last = count($lines) - 1;
            $lines[$last]['amount_excl'] = round($lines[$last]['amount_excl'] + ($supply - $linesSum), 2);
        }

        return [
            'rate' => $rate,
            'lines' => $lines,
            'discount_excl' => $discountExcl,
            'supply' => $supply,
            'vat_amount' => $vatAmount,
            'total' => $total,
            'words' => AmountInWords::rupees($total),
        ];
    }

    /**
     * Lines typed on the invoice for items not in inventory become new products (source "invoice"),
     * priced at the line's selling price. The quantity sold is booked in first, so the sale's stock
     * check passes and the new item nets to zero stock. Fills in each line's product_id; returns the
     * new products and their stock entries, to be tied to the invoice once it exists.
     */
    private function createProductsFromLines(array &$items, $storeId, Request $request): array
    {
        $created = [];
        // New items go to the invoice's store if it has one, otherwise JMS-02.
        $storeId = $storeId ?: (Store::where('code', 'JMS-02')->value('id') ?? Store::value('id'));

        foreach ($items as &$item) {
            if (! empty($item['product_id']) || blank($item['new_product_name'] ?? null)) {
                continue;
            }

            $product = Product::create([
                'name' => trim($item['new_product_name']),
                'selling_price' => $item['unit_price'],
                'cost_price' => 0,
                'store_id' => $storeId,
                'unit' => 'pc',
                'reorder_level' => 0,
                'source' => 'invoice',
            ]);

            $entry = StockLedger::create([
                'product_id' => $product->id,
                'store_id' => $storeId,
                'type' => 'adjustment',
                'quantity' => $item['quantity'],
                'created_by' => $request->user()->id,
                'note' => 'New item added through an invoice',
            ]);

            $item['product_id'] = $product->id;
            $created[] = [$product, $entry];
        }
        unset($item);

        return $created;
    }

    /** Tie products created on an invoice (and their opening stock entries) to that invoice. */
    private function linkProductsToInvoice(array $created, Invoice $invoice): void
    {
        foreach ($created as [$product, $entry]) {
            $product->update(['source_invoice_id' => $invoice->id]);
            $entry->update(['reference_type' => Invoice::class, 'reference_id' => $invoice->id]);
        }
    }

    /**
     * Total discount on a bill, against the products' list (selling) prices: line discounts, the
     * bill discount, and any unit price typed below the list price. Users without the
     * "apply_discount_over_limit" permission are held to Settings → maximum discount %.
     */
    private function enforceDiscountLimit(array $items, float $billDiscount, Request $request): void
    {
        $limit = Setting::get('max_discount_percent');
        if ($limit === null || $limit === '' || $request->user()->can('apply_discount_over_limit')) {
            return;
        }

        $prices = Product::whereIn('id', collect($items)->pluck('product_id')->filter())->pluck('selling_price', 'id');
        $listTotal = 0.0;
        $charged = 0.0;
        foreach ($items as $item) {
            $listPrice = max((float) ($prices[$item['product_id']] ?? $item['unit_price']), (float) $item['unit_price']);
            $listTotal += $item['quantity'] * $listPrice;
            $charged += $item['quantity'] * $item['unit_price'] - ($item['discount'] ?? 0);
        }
        $charged -= $billDiscount;

        if ($listTotal <= 0) {
            return;
        }
        $percent = round(($listTotal - $charged) / $listTotal * 100, 2);
        if ($percent > (float) $limit + 0.001) {
            throw ValidationException::withMessages([
                'discount' => ["This bill gives a {$percent}% discount; your limit is {$limit}%. Ask a manager to approve it."],
            ]);
        }
    }

    /** The payment method stored for an invoice's mode of payment ("online" and the like are "other"). */
    private function paymentMethodFor(?string $mode): string
    {
        if (! $mode || $mode === 'credit') {
            return 'cash';
        }

        return in_array($mode, Payment::METHODS, true) ? $mode : 'other';
    }

    /** A bank transfer or cheque bill that takes money now must say its reference. */
    private function needsPaymentReference(Request $request): bool
    {
        return in_array($request->input('payment_mode'), Payment::NEEDS_REFERENCE, true)
            && (float) $request->input('paid_amount', 0) > 0
            && ! $request->boolean('is_credit');
    }

    /** The app's own reference for a bill (X-Client-Ref header), used to avoid duplicates. */
    private function clientRef(Request $request): ?string
    {
        $ref = trim((string) $request->header('X-Client-Ref'));

        return preg_match('/^[A-Za-z0-9-]{8,64}$/', $ref) ? $ref : null;
    }

    /**
     * Purchaser / delivery details plus the VAT contained in a VAT-inclusive total.
     */
    private function taxInvoiceFields(array $data, float $vatRate, float $total): array
    {
        return [
            'customer_tin' => $data['customer_tin'] ?? null,
            'customer_address' => $data['customer_address'] ?? null,
            'delivery_date' => $data['delivery_date'] ?? now()->toDateString(),
            'place_of_supply' => $data['place_of_supply'] ?? null,
            'payment_mode' => $data['payment_mode'] ?? null,
            'additional_info' => $data['additional_info'] ?? null,
            'vat_rate' => $vatRate,
            'vat_amount' => round($total * $vatRate / (100 + $vatRate), 2),
        ];
    }

    /** Keep the customer's TIN / address on file the first time a bill supplies them. */
    private function rememberCustomerTaxDetails(?int $customerId, array $data): void
    {
        $customer = $customerId ? Customer::find($customerId) : null;
        if (! $customer) {
            return;
        }

        $updates = [];
        if (! empty($data['customer_tin']) && empty($customer->tin)) {
            $updates['tin'] = $data['customer_tin'];
        }
        if (! empty($data['customer_address']) && empty($customer->address)) {
            $updates['address'] = $data['customer_address'];
        }
        if ($updates) {
            $customer->update($updates);
        }
    }

    /** Shop's local time zone: decides which year a bill belongs to. */
    public const INVOICE_TIMEZONE = 'Asia/Colombo';

    /**
     * Next number from the "Invoice prefix" setting. {YYYY} (or {YY}) in the prefix is
     * replaced by the bill's year, and then the counter restarts at 1 every year:
     * JM-{YYYY}- gives JM-2026-00142, then JM-2027-00001. Without it, one counter runs forever.
     */
    protected function nextInvoiceNumber(?string $soldAt = null): string
    {
        $template = (string) Setting::get('invoice_prefix', 'INV-');
        $yearly = str_contains($template, '{YYYY}') || str_contains($template, '{YY}');

        // An offline bill keeps the year it was made in, even if it uploads after New Year.
        $date = ($soldAt ? \Illuminate\Support\Carbon::parse($soldAt) : now())->setTimezone(self::INVOICE_TIMEZONE);
        $prefix = strtr($template, ['{YYYY}' => $date->format('Y'), '{YY}' => $date->format('y')]);
        $key = $yearly ? 'last_invoice_no_'.$date->format('Y') : 'last_invoice_no';

        // Make sure the counter row exists, so the lock below holds even for the year's first bill.
        DB::table('settings')->insertOrIgnore(['key' => $key, 'value' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $row = DB::table('settings')->where('key', $key)->lockForUpdate()->first();
        $next = (int) $row->value;

        // Skip numbers already taken by an invoice whose number was edited.
        do {
            $next++;
            $number = $prefix.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
        } while (Invoice::where('invoice_no', $number)->exists());

        DB::table('settings')->where('key', $key)->update(['value' => $next, 'updated_at' => now()]);

        return $number;
    }
}
