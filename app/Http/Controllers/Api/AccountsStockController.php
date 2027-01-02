<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountsDispatch;
use App\Models\Product;
use App\Models\StockLedger;
use App\Models\Store;
use App\Support\AccountingSync;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock sent from Janatha Accounts.
 *
 * Accounts calls the "link" endpoints, signed with the shared accounting secret. Staff then receive
 * the stock (it is added to the chosen store) or reject it (Accounts takes it back). Either way
 * Accounts is told through the accounting queue, which keeps retrying until it arrives.
 */
class AccountsStockController extends Controller
{
    /** Signed requests older or newer than this many seconds are refused. */
    private const TOLERANCE = 300;

    /* ---------- Called by Janatha Accounts ---------- */

    /** The stores Accounts may send to. */
    public function linkStores(Request $request)
    {
        $this->verify($request);

        return response()->json([
            'stores' => Store::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'location']),
        ]);
    }

    public function linkDispatch(Request $request)
    {
        $this->verify($request);

        $data = $request->validate([
            'uuid' => ['required', 'uuid'],
            'dispatch_no' => ['required', 'string', 'max:40'],
            'store_id' => ['required', 'integer'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'sent_by' => ['nullable', 'string', 'max:255'],
            'sent_at' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.part_no' => ['required', 'string', 'max:255'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.unit' => ['nullable', 'string', 'max:20'],
            'items.*.cost_price' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'items.*.selling_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.category' => ['nullable', 'string', 'max:255'],
            'items.*.brand' => ['nullable', 'string', 'max:255'],
        ]);

        // A repeat of a send that already arrived (e.g. the reply was lost): answer the same way.
        if ($existing = AccountsDispatch::where('uuid', $data['uuid'])->first()) {
            return response()->json(['status' => $existing->status, 'id' => $existing->id, 'duplicate' => true]);
        }
        if (! Store::whereKey($data['store_id'])->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['store_id' => 'That CRM store does not exist or is switched off. Choose another one.']);
        }

        $dispatch = DB::transaction(function () use ($data) {
            $dispatch = AccountsDispatch::create([
                'uuid' => $data['uuid'],
                'dispatch_no' => $data['dispatch_no'],
                'store_id' => $data['store_id'],
                'status' => 'pending',
                'notes' => $data['notes'] ?? null,
                'sent_by' => $data['sent_by'] ?? null,
                'sent_at' => isset($data['sent_at']) ? \Illuminate\Support\Carbon::parse($data['sent_at'])->setTimezone(config('app.timezone')) : now(),
            ]);
            foreach ($data['items'] as $item) {
                $dispatch->items()->create([
                    'part_no' => trim($item['part_no']),
                    'name' => trim($item['name']),
                    'unit' => $item['unit'] ?? null,
                    'cost_price' => $item['cost_price'],
                    'selling_price' => $item['selling_price'] ?? null,
                    'quantity' => $item['quantity'],
                    'category' => $item['category'] ?? null,
                    'brand' => $item['brand'] ?? null,
                ]);
            }

            return $dispatch;
        });

        return response()->json(['status' => 'pending', 'id' => $dispatch->id], 201);
    }

    /**
     * Find CRM products for Accounts, so a new Accounts item can be filled in from the CRM.
     * An exact Item Code / Part No / Item No (or a scanned QR or barcode) comes first, then the
     * best matches of the smart search.
     */
    public function linkLookup(Request $request)
    {
        $this->verify($request);
        $q = trim((string) $request->validate(['q' => ['required', 'string', 'max:255']])['q']);
        if (preg_match('/Item Code:\s*([^|]+)/i', $q, $m)) {
            $q = trim($m[1]);
        }

        $columns = ['id', 'item_no', 'item_code', 'part_no', 'name', 'unit', 'cost_price', 'selling_price', 'reorder_level', 'shelf_location', 'compatible_models', 'category_id', 'brand_id', 'store_id', 'is_active'];
        $exact = Product::query()->where(fn ($w) => $w->where('item_code', $q)->orWhere('item_no', $q)->orWhereRaw('LOWER(TRIM(part_no)) = ?', [mb_strtolower($q)]))
            ->orderByRaw('item_code = ? desc', [$q])->limit(5)->get($columns);
        $ranked = $exact->isNotEmpty() ? collect() : collect(array_keys(array_slice(\App\Support\ProductSearch::rank($q), 0, 10, true)));
        $found = $exact->isNotEmpty() ? $exact : Product::whereIn('id', $ranked)->get($columns)->sortBy(fn ($p) => $ranked->search($p->id))->values();
        $found->load(['category:id,name', 'brand:id,name', 'store:id,code']);

        return response()->json([
            'exact' => $exact->isNotEmpty(),
            'products' => $found->map(fn ($p) => [
                'item_code' => $p->item_code ?: $p->item_no,
                'part_no' => $p->part_no,
                'name' => $p->name,
                'unit' => $p->unit,
                'cost_price' => (float) $p->cost_price,
                'selling_price' => (float) $p->selling_price,
                'reorder_level' => $p->reorder_level,
                'category' => $p->category?->name,
                'brand' => $p->brand?->name,
                'shelf_location' => $p->shelf_location,
                'compatible_models' => $p->compatible_models,
                'store' => $p->store?->code,
                'is_active' => (bool) $p->is_active,
            ])->values(),
        ]);
    }

    /**
     * Accounts takes back stock it sent, before anyone here received it. Also used when a send failed
     * half-way: if it never arrived, a placeholder is kept so a late copy of the send is ignored.
     */
    public function linkCancel(Request $request, string $uuid)
    {
        $this->verify($request);
        $data = $request->validate(['dispatch_no' => ['required', 'string', 'max:40'], 'store_id' => ['required', 'integer']]);
        if (! \Illuminate\Support\Str::isUuid($uuid)) {
            abort(404);
        }

        return DB::transaction(function () use ($uuid, $data) {
            $dispatch = AccountsDispatch::where('uuid', $uuid)->lockForUpdate()->first();
            if (! $dispatch) {
                AccountsDispatch::create(['uuid' => $uuid, 'dispatch_no' => $data['dispatch_no'], 'store_id' => Store::whereKey($data['store_id'])->value('id') ?? Store::value('id'), 'status' => 'cancelled', 'decided_at' => now()]);

                return response()->json(['status' => 'cancelled', 'arrived' => false]);
            }
            if ($dispatch->status === 'pending') {
                $dispatch->update(['status' => 'cancelled', 'decided_at' => now()]);
            }
            if ($dispatch->status !== 'cancelled') {
                return response()->json(['status' => $dispatch->status, 'message' => "The CRM has already {$dispatch->status} this stock."], 409);
            }

            return response()->json(['status' => 'cancelled', 'arrived' => true]);
        });
    }

    /**
     * Same secret as the invoice messages, but signed over a different text (the "accounts-stock"
     * prefix, method and path), so a signature made for one purpose is useless for any other.
     */
    private function verify(Request $request): void
    {
        $secret = (string) config('accounting.secret');
        if (strlen($secret) < 32 || blank(config('accounting.url'))) {
            abort(response()->json(['message' => 'The CRM is not connected to Janatha Accounts (ACCOUNTING_WEBHOOK_URL / ACCOUNTING_WEBHOOK_SECRET).'], 503));
        }

        $timestamp = (string) $request->header('X-Link-Timestamp');
        $expected = hash_hmac('sha256', implode('|', ['accounts-stock', $timestamp, $request->method(), $request->path(), $request->getContent()]), $secret);

        if (! hash_equals($expected, (string) $request->header('X-Link-Signature'))) {
            abort(response()->json(['message' => 'Wrong signature: the secret is not the same on both systems.'], 401));
        }
        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::TOLERANCE) {
            abort(response()->json(['message' => 'The request is too old, or a server clock is wrong.'], 401));
        }
    }

    /* ---------- CRM staff ---------- */

    public function index(Request $request)
    {
        $status = in_array($request->input('status'), ['pending', 'received', 'rejected'], true) ? $request->input('status') : 'pending';

        $dispatches = AccountsDispatch::query()
            ->where('status', $status)
            ->with(['items.product:id,item_no,item_code,part_no,name', 'store:id,code,name', 'decider:id,name'])
            ->when($status === 'pending', fn ($q) => $q->orderBy('id'), fn ($q) => $q->latest('decided_at')->latest('id'))
            ->paginate(min(max((int) $request->input('per_page', 20), 1), 100))
            ->withQueryString();

        // Which waiting lines already match a CRM product, so staff can see what will be created.
        if ($status === 'pending') {
            $parts = $dispatches->getCollection()->flatMap->items->pluck('part_no')->map(fn ($p) => mb_strtolower(trim($p)))->unique()->values();
            $known = $parts->isEmpty() ? collect() : Product::query()
                ->whereIn(DB::raw('LOWER(TRIM(part_no))'), $parts->all())
                ->get(['id', 'item_code', 'part_no', 'name'])
                ->keyBy(fn ($p) => mb_strtolower(trim($p->part_no)));
            $dispatches->getCollection()->each(fn ($d) => $d->items->each(function ($item) use ($known) {
                $match = $known[mb_strtolower(trim($item->part_no))] ?? null;
                $item->setAttribute('match', $match ? ['id' => $match->id, 'item_code' => $match->item_code, 'name' => $match->name] : null);
            }));
        }

        return response()->json([
            'dispatches' => $dispatches,
            'counts' => AccountsDispatch::query()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    public function receive(Request $request, AccountsDispatch $dispatch)
    {
        $dispatch = DB::transaction(function () use ($request, $dispatch) {
            $dispatch = AccountsDispatch::whereKey($dispatch->id)->lockForUpdate()->firstOrFail();
            if ($dispatch->status !== 'pending') {
                abort(response()->json(['message' => "This stock was already {$dispatch->status}."], 409));
            }

            $created = 0;
            foreach ($dispatch->items as $item) {
                $product = Product::query()
                    ->whereRaw('LOWER(TRIM(part_no)) = ?', [mb_strtolower(trim($item->part_no))])
                    ->orderByDesc('is_active')->orderBy('id')
                    ->first();

                if (! $product) {
                    // Category and brand only if the CRM already has one by that name: none are made up here.
                    $named = fn (string $model, ?string $name) => $name ? $model::whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($name))])->value('id') : null;
                    $product = Product::create([
                        'category_id' => $named(\App\Models\Category::class, $item->category),
                        'brand_id' => $named(\App\Models\Brand::class, $item->brand),
                        'part_no' => $item->part_no,
                        'name' => $item->name,
                        'unit' => $item->unit ?: 'pc',
                        'cost_price' => $item->cost_price,
                        'selling_price' => $item->selling_price ?? 0,
                        'store_id' => $dispatch->store_id,
                        'is_active' => true,
                        'source' => 'accounts',
                    ]);
                    $created++;
                }

                StockLedger::create([
                    'product_id' => $product->id,
                    'store_id' => $dispatch->store_id,
                    'type' => 'transfer_in',
                    'quantity' => $item->quantity,
                    'reference_type' => AccountsDispatch::class,
                    'reference_id' => $dispatch->id,
                    'created_by' => $request->user()->id,
                    'note' => "Received from Janatha Accounts ({$dispatch->dispatch_no})",
                ]);
                $item->update(['product_id' => $product->id, 'created_product' => $product->wasRecentlyCreated]);
            }

            $dispatch->update(['status' => 'received', 'decided_by' => $request->user()->id, 'decided_at' => now()]);
            $request->attributes->set('activity', [
                'action' => 'accounts_stock.receive',
                'changes' => ['dispatch' => $dispatch->dispatch_no, 'lines' => $dispatch->items->count(), 'units' => $dispatch->items->sum('quantity'), 'new_products' => $created],
            ]);
            AccountingSync::recordStock($dispatch->fresh(), 'received');

            return $dispatch;
        });

        return response()->json($dispatch->fresh(['items.product:id,item_no,item_code,part_no,name', 'store:id,code,name', 'decider:id,name']));
    }

    public function reject(Request $request, AccountsDispatch $dispatch)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $dispatch = DB::transaction(function () use ($request, $dispatch, $data) {
            $dispatch = AccountsDispatch::whereKey($dispatch->id)->lockForUpdate()->firstOrFail();
            if ($dispatch->status !== 'pending') {
                abort(response()->json(['message' => "This stock was already {$dispatch->status}."], 409));
            }
            $dispatch->update(['status' => 'rejected', 'decided_by' => $request->user()->id, 'decided_at' => now(), 'reject_reason' => trim($data['reason'])]);
            $request->attributes->set('activity', [
                'action' => 'accounts_stock.reject',
                'changes' => ['dispatch' => $dispatch->dispatch_no, 'reason' => $dispatch->reject_reason],
            ]);
            AccountingSync::recordStock($dispatch->fresh(), 'rejected');

            return $dispatch;
        });

        return response()->json($dispatch->fresh(['items', 'store:id,code,name', 'decider:id,name']));
    }
}
