<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\StockInEntry;
use App\Models\StockInItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The separate Stock In list: items with QR labels, and the stock-ins recorded against them. */
class StockInController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string) $request->input('search'));
        $query = StockInItem::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('code', 'like', "%{$search}%")->orWhere('name', 'like', "%{$search}%")->orWhere('location', 'like', "%{$search}%")))
            ->when($request->input('status', 'active') !== 'all', fn ($q) => $q->where('is_active', $request->input('status', 'active') === 'active'))
            // Exact code matches first, then by name.
            ->orderByRaw('code = ? desc', [$search])->orderBy('name');

        if ($request->boolean('all')) {
            return response()->json(['data' => $query->limit(2000)->get()]);
        }

        return response()->json($query->paginate(min(100, max(10, (int) $request->input('per_page', 30)))));
    }

    /** Find an item by the code on its label (or a scanned label link). */
    public function lookup(Request $request)
    {
        $code = self::codeFrom((string) $request->input('code'));
        $item = $code === '' ? null : StockInItem::where('code', $code)->first();
        if (! $item) {
            return response()->json(['message' => "No Stock In item has the code \"{$code}\"."], 404);
        }

        return response()->json($item);
    }

    public function show(StockInItem $stockInItem)
    {
        return response()->json($stockInItem->load('creator:id,name'));
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $item = DB::transaction(function () use ($data, $request) {
            $item = StockInItem::create([...$data, 'code' => $data['code'] ?? 'TMP-'.uniqid(), 'created_by' => $request->user()->id]);
            if (empty($data['code'])) {
                $item->update(['code' => 'SI-'.str_pad((string) $item->id, 5, '0', STR_PAD_LEFT)]);
            }

            return $item;
        });

        return response()->json($item->fresh(), 201);
    }

    public function update(Request $request, StockInItem $stockInItem)
    {
        $stockInItem->update($this->validated($request, $stockInItem));

        return response()->json($stockInItem->fresh());
    }

    /** Items with no stock-ins are removed; others are only switched off, so their history stays. */
    public function destroy(StockInItem $stockInItem)
    {
        if ($stockInItem->entries()->exists()) {
            $stockInItem->update(['is_active' => false]);

            return response()->json(['message' => 'This item has stock-ins, so it was switched off instead of deleted.', 'item' => $stockInItem->fresh()]);
        }
        $stockInItem->delete();

        return response()->noContent();
    }

    /** Record a stock-in. Managers may also correct with a negative quantity and a reason. */
    public function record(Request $request, StockInItem $stockInItem)
    {
        $canCorrect = $request->user()->can('manage_stock_in');
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'between:-1000000,1000000', $canCorrect ? 'not_in:0' : 'min:1'],
            'note' => [Rule::requiredIf(fn () => (int) $request->input('quantity') < 0), 'nullable', 'string', 'max:500'],
        ], [
            'quantity.min' => 'Enter how many came in (1 or more).',
            'quantity.not_in' => 'Enter a quantity other than 0.',
            'note.required' => 'Give a reason for a correction.',
        ]);

        $entry = DB::transaction(function () use ($stockInItem, $data, $request) {
            $item = StockInItem::whereKey($stockInItem->id)->lockForUpdate()->first();
            if (! $item->is_active) {
                throw ValidationException::withMessages(['quantity' => 'This item is switched off. Ask a manager to switch it on.']);
            }
            $balance = $item->quantity + $data['quantity'];
            if ($balance < 0) {
                throw ValidationException::withMessages(['quantity' => "That would take the stock below zero (it is {$item->quantity})."]);
            }
            $item->forceFill(['quantity' => $balance])->save();

            return StockInEntry::create([
                'stock_in_item_id' => $item->id, 'quantity' => $data['quantity'], 'balance_after' => $balance,
                'note' => $data['note'] ?? null, 'user_id' => $request->user()->id, 'ip_address' => $request->ip(),
            ]);
        });

        return response()->json($entry->load('item', 'user:id,name'), 201);
    }

    /** Stock-ins, newest first. People without manage rights see only their own. */
    public function entries(Request $request)
    {
        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'item' => ['nullable', 'integer'], 'user' => ['nullable', 'integer']]);
        $own = ! $request->user()->can('manage_stock_in') || $request->boolean('mine');
        $search = trim((string) $request->input('search'));
        $query = StockInEntry::with('item:id,code,name,unit', 'user:id,name')
            ->when($own, fn ($q) => $q->where('user_id', $request->user()->id))
            ->when(! $own && $request->filled('user'), fn ($q) => $q->where('user_id', $request->input('user')))
            ->when($request->filled('item'), fn ($q) => $q->where('stock_in_item_id', $request->input('item')))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', $request->date('from')->startOfDay()))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<=', $request->date('to')->endOfDay()))
            ->when($search !== '', fn ($q) => $q->whereHas('item', fn ($i) => $i->where('code', 'like', "%{$search}%")->orWhere('name', 'like', "%{$search}%")))
            ->latest('id');

        if ($request->input('format') === 'csv') {
            return $this->csv($query);
        }

        return response()->json($query->paginate(min(100, max(10, (int) $request->input('per_page', 30)))));
    }

    public function toggle(Request $request)
    {
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        Setting::set('stock_in_enabled', $enabled ? 'true' : 'false');

        return response()->json(['enabled' => (bool) $enabled]);
    }

    /** Labels hold a link such as https://crm.example.com/stock-in?code=SI-00001; typed codes work too. */
    public static function codeFrom(string $text): string
    {
        $text = trim($text);
        if (preg_match('~[?&]code=([^&#\s]+)~', $text, $m)) {
            return trim(rawurldecode($m[1]));
        }

        return $text;
    }

    private function validated(Request $request, ?StockInItem $item = null): array
    {
        $request->merge(['code' => filled($request->input('code')) ? strtoupper(trim((string) $request->input('code'))) : null]);

        return $request->validate([
            'code' => [$item ? 'required' : 'nullable', 'string', 'max:50', 'regex:~^[A-Za-z0-9][A-Za-z0-9/_.-]*$~', Rule::unique('stock_in_items', 'code')->ignore($item)],
            'name' => ['required', 'string', 'max:255'],
            'unit' => ['required', 'string', 'max:30'],
            'location' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['boolean'],
        ], [
            'code.regex' => 'Use only letters, numbers and / - _ . in the code.',
            'code.unique' => 'Another item already has this code.',
        ]);
    }

    private function csv($query): StreamedResponse
    {
        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Date', 'Time', 'Code', 'Item', 'Quantity', 'Unit', 'Stock after', 'By', 'Note']);
            $query->chunkById(500, function ($entries) use ($out) {
                foreach ($entries as $e) {
                    // A leading = + - @ would be read as a formula by spreadsheets.
                    $safe = fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'".$v : $v;
                    fputcsv($out, [$e->created_at->format('Y-m-d'), $e->created_at->format('H:i'), $safe($e->item?->code), $safe($e->item?->name), $e->quantity, $e->item?->unit, $e->balance_after, $safe($e->user?->name), $safe($e->note)]);
                }
            });
            fclose($out);
        }, 'stock-in-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }
}
