<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Product;
use App\Support\ProductSearch;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        return Customer::query()
            ->when($request->string('search')->isNotEmpty(), fn ($q) => $q->where('name', 'like', '%'.$request->string('search').'%')
                ->orWhere('phone', 'like', '%'.$request->string('search').'%'))
            ->orderBy('name')
            ->paginate(20);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'tin' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string'],
            'vehicle_no' => ['nullable', 'string', 'max:50'],
            'opening_balance' => ['nullable', 'numeric', 'min:0'],
        ]);

        $data['current_due'] = $data['opening_balance'] ?? 0;

        return response()->json(Customer::create($data), 201);
    }

    public function show(Customer $customer)
    {
        $sales = fn () => $customer->invoices()->where('status', '!=', 'cancelled');

        return array_merge($customer->toArray(), ['summary' => [
            'invoices' => $sales()->count(),
            'total_spent' => (float) $sales()->sum('total'),
            'first_purchase' => $sales()->oldest()->first()?->created_at,
            'last_purchase' => $sales()->latest()->first()?->created_at,
            'vehicles' => $customer->invoices()->whereNotNull('vehicle_no')->distinct()->orderBy('vehicle_no')->pluck('vehicle_no'),
        ]]);
    }

    /**
     * Everything this customer bought. view=invoices: each bill with its items, newest first.
     * view=items: one row per product with the totals (cancelled bills left out).
     */
    public function history(Request $request, Customer $customer)
    {
        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $search = trim((string) $request->string('search'));

        $inRange = fn ($q) => $q
            ->when($request->filled('from'), fn ($q) => $q->whereDate('invoices.created_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('invoices.created_at', '<=', $request->date('to')));

        if ($request->input('view') === 'items') {
            return Product::query()
                ->join('invoice_items', 'invoice_items.product_id', '=', 'products.id')
                ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
                ->where('invoices.customer_id', $customer->id)
                ->where('invoices.status', '!=', 'cancelled')
                ->tap($inRange)
                ->when($search !== '', fn ($q) => ProductSearch::filter($q, $search))
                ->groupBy('products.id', 'products.name', 'products.item_code', 'products.part_no')
                ->select('products.id', 'products.name', 'products.item_code', 'products.part_no')
                ->selectRaw('SUM(invoice_items.quantity) as quantity, COUNT(DISTINCT invoices.id) as times, SUM(invoice_items.line_total) as total, MAX(invoices.created_at) as last_bought')
                ->orderByDesc('last_bought')
                ->orderBy('products.name')
                ->paginate(20);
        }

        return $customer->invoices()
            ->with(['items:id,invoice_id,product_id,quantity,unit_price,discount,line_total', 'items.product:id,name,item_code,part_no'])
            ->tap($inRange)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('invoice_no', 'like', "%{$search}%")
                ->orWhere('vehicle_no', 'like', "%{$search}%")
                ->tap(fn ($q) => ProductSearch::orWhereContains($q, 'items', $search))))
            ->latest()
            ->latest('id')
            ->paginate(20);
    }

    public function update(Request $request, Customer $customer)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'tin' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string'],
            'vehicle_no' => ['nullable', 'string', 'max:50'],
            'is_active' => ['boolean'],
        ]);

        $customer->update($data);

        return $customer;
    }

    public function destroy(Customer $customer)
    {
        // Deleting would unlink every bill and lose the purchase history.
        if ($customer->invoices()->exists()) {
            return response()->json(['message' => "{$customer->name} has invoices, so the purchase history must be kept. Customers with invoices cannot be deleted."], 422);
        }

        $customer->delete();

        return response()->json(null, 204);
    }
}
