<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockLedger;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Models\VehicleBrand;
use App\Models\VehicleModel;
use App\Support\ProductSearch;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $query = Product::query()
            ->with(['category', 'brand', 'store', 'vehicleBrand', 'vehicleModel', 'sourceInvoice:id,invoice_no'])
            ->withSum('stockLedger as stock_on_hand', 'quantity')
            ->when(! $request->boolean('include_inactive'), fn ($q) => $q->where('is_active', true))
            ->when($request->filled('source'), fn ($q) => $q->where('source', $request->input('source')))
            ->when($request->filled('store_id'), fn ($q) => $q->where('store_id', $request->input('store_id')))
            // A parent category also matches the products in its sub-categories.
            ->when($request->filled('category_id'), fn ($q) => $q->whereIn('category_id', \App\Models\Category::where('id', $request->input('category_id'))
                ->orWhere('parent_id', $request->input('category_id'))->pluck('id')))
            ->when($request->filled('vehicle_brand_id'), fn ($q) => $this->filterByVehicle($q, VehicleModel::where('vehicle_brand_id', $request->input('vehicle_brand_id'))->get(), (int) $request->input('vehicle_brand_id')))
            ->when($request->filled('vehicle_model_id'), fn ($q) => $this->filterByVehicle($q, VehicleModel::whereKey($request->input('vehicle_model_id'))->get()))
            ->when($request->filled('search'), fn ($q) => ProductSearch::filter($q, (string) $request->string('search')))
            ->when($request->boolean('low_stock'), fn ($q) => $q->whereRaw(
                '(select coalesce(sum(quantity), 0) from stock_ledger where stock_ledger.product_id = products.id) <= products.reorder_level'
            ));
        $perPage = min(max($request->integer('per_page', 100), 1), 1000);

        // A search without a chosen column lists the best matches first.
        $products = $request->filled('search') && ! $request->filled('sort')
            ? $this->paginateByRelevance($query, $request, $perPage)
            : $query->tap(fn ($q) => $this->applySort($q, $request))->paginate($perPage);

        $this->attachStoreStock($products->getCollection());

        return $products;
    }

    /** One page of search results in relevance order, after the other filters (store, category …). */
    private function paginateByRelevance($query, Request $request, int $perPage): LengthAwarePaginator
    {
        $ordered = $this->relevanceOrder($query, (string) $request->string('search'));
        $page = max(1, $request->integer('page', 1));
        $slice = array_slice($ordered, ($page - 1) * $perPage, $perPage);
        $position = array_flip($slice);
        $items = $slice === []
            ? collect()
            : (clone $query)->whereIntegerInRaw('products.id', $slice)->get()->sortBy(fn ($p) => $position[$p->id])->values();

        return new LengthAwarePaginator($items, count($ordered), $perPage, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);
    }

    /** Ids of the products this query returns, best search match first. */
    private function relevanceOrder($query, string $search): array
    {
        $allowed = array_flip((clone $query)->reorder()->pluck('products.id')->all());

        return array_values(array_filter(array_keys(ProductSearch::rank($search)), fn ($id) => isset($allowed[$id])));
    }

    /**
     * Attach a per-store stock breakdown (stores holding non-zero stock) to each product.
     */
    /**
     * Products for these vehicle models: those set to the model (or, for a whole make, to the make),
     * plus those whose name, part no or compatible-models note names the model as a whole word
     * (the catalogue mostly marks vehicles that way, e.g. "BOOT STEERING RACK ELITE", "48531-BEZZA").
     */
    private function filterByVehicle($query, $models, ?int $makeId = null)
    {
        // A vehicle sold under another name (Viva = Elite) brings in that name too.
        $words = $models->flatMap(fn ($m) => preg_split('/[^A-Za-z0-9]+/', strtoupper($m->name)))
            ->filter(fn ($w) => strlen($w) >= 3 && ! ctype_digit($w))
            ->flatMap(fn ($w) => ProductSearch::vehicleAliases($w))
            ->unique()
            ->values();
        $aliasOnly = $words->diff($models->flatMap(fn ($m) => preg_split('/[^A-Za-z0-9]+/', strtoupper($m->name))));
        if ($aliasOnly->isNotEmpty()) {
            $models = $models->merge(VehicleModel::all()->filter(
                fn ($m) => array_intersect(preg_split('/[^A-Za-z0-9]+/', strtoupper($m->name)), $aliasOnly->all()) !== []
            ))->unique('id');
        }

        return $query->where(function ($q) use ($models, $makeId, $words) {
            $q->whereIn('products.vehicle_model_id', $models->pluck('id')->all() ?: [0]);
            if ($makeId) {
                $q->orWhere('products.vehicle_brand_id', $makeId);
            }
            if ($words->isNotEmpty()) {
                $pattern = '(^|[^A-Za-z0-9])('.$words->map(fn ($w) => preg_quote($w))->join('|').')([^A-Za-z0-9]|$)';
                $q->orWhereRaw('UPPER(products.name) REGEXP ?', [$pattern])
                    ->orWhereRaw('UPPER(COALESCE(products.part_no, \'\')) REGEXP ?', [$pattern])
                    ->orWhereRaw('UPPER(COALESCE(products.compatible_models, \'\')) REGEXP ?', [$pattern]);
            }
        });
    }

    private function attachStoreStock($products): void
    {
        $rows = StockLedger::query()
            ->whereIn('product_id', $products->pluck('id'))
            ->whereNotNull('store_id')
            ->groupBy('product_id', 'store_id')
            ->havingRaw('SUM(quantity) <> 0')
            ->selectRaw('product_id, store_id, SUM(quantity) as quantity')
            ->get()
            ->groupBy('product_id');

        $stores = Store::whereIn('id', $rows->flatten()->pluck('store_id')->unique())->get()->keyBy('id');

        foreach ($products as $product) {
            $product->setAttribute('store_stock', ($rows[$product->id] ?? collect())
                ->map(fn ($r) => [
                    'store_id' => $r->store_id,
                    'code' => $stores[$r->store_id]?->code,
                    'name' => $stores[$r->store_id]?->name,
                    'quantity' => (int) $r->quantity,
                ])
                ->sortByDesc('quantity')
                ->values());
        }
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'item_code' => ['nullable', 'string', 'max:100', 'unique:products,item_code'],
            'part_no' => ['nullable', 'string', 'max:100'],
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['nullable', 'exists:categories,id'],
            'brand_id' => ['nullable', 'exists:brands,id'],
            'store_id' => ['nullable', 'exists:stores,id'],
            'shelf_location' => ['nullable', 'string', 'max:100'],
            'vehicle_brand_id' => ['nullable', 'exists:vehicle_brands,id'],
            'vehicle_model_id' => ['nullable', 'exists:vehicle_models,id'],
            'compatible_models' => ['nullable', 'string'],
            'cost_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            'unit' => ['nullable', 'string', 'max:20'],
            'reorder_level' => ['nullable', 'integer', 'min:0'],
        ]);

        if (empty($data['store_id'])) {
            $defaultStore = Store::where('code', 'JMS-01')->first() ?? Store::first();
            if ($defaultStore) {
                $data['store_id'] = $defaultStore->id;
            }
        }

        return response()->json(Product::create($data)->load(['category', 'brand', 'store', 'vehicleBrand', 'vehicleModel']), 201);
    }

    public function show(Product $product)
    {
        return $product->load(['category', 'brand', 'store', 'vehicleBrand', 'vehicleModel'])->append('stock_on_hand');
    }

    public function update(Request $request, Product $product)
    {
        $data = $request->validate([
            'item_code' => ['nullable', 'string', 'max:100', 'unique:products,item_code,'.$product->id],
            'part_no' => ['nullable', 'string', 'max:100'],
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['nullable', 'exists:categories,id'],
            'brand_id' => ['nullable', 'exists:brands,id'],
            'store_id' => ['nullable', 'exists:stores,id'],
            'shelf_location' => ['nullable', 'string', 'max:100'],
            'vehicle_brand_id' => ['nullable', 'exists:vehicle_brands,id'],
            'vehicle_model_id' => ['nullable', 'exists:vehicle_models,id'],
            'compatible_models' => ['nullable', 'string'],
            'cost_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            'unit' => ['nullable', 'string', 'max:20'],
            'reorder_level' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['boolean'],
        ]);

        // A blank Item Code keeps the current one rather than clearing it.
        if (blank($data['item_code'] ?? null)) {
            unset($data['item_code']);
        }

        $product->update($data);

        return $product->load(['category', 'brand', 'store', 'vehicleBrand', 'vehicleModel']);
    }

    public function destroy(Product $product)
    {
        $product->delete();

        return response()->json(null, 204);
    }

    /**
     * Column sorting for the inventory list and export (?sort=…&dir=asc|desc); defaults to name.
     * Codes and numbers sort numerically (2, 10, 4400), names alphabetically; ties fall back to name.
     */
    private function applySort($query, Request $request): void
    {
        $dir = strtolower((string) $request->input('dir')) === 'desc' ? 'desc' : 'asc';
        $numeric = fn (string $column) => $query
            ->orderByRaw("{$column} IS NULL")
            ->orderByRaw("CAST({$column} AS UNSIGNED) {$dir}")
            ->orderBy($column, $dir);

        match ($request->input('sort')) {
            'item_no' => $numeric('products.item_no'),
            'item_code' => $numeric('products.item_code'),
            'part_no' => $query->orderByRaw('products.part_no IS NULL')->orderBy('products.part_no', $dir),
            'brand' => $query->orderBy(Brand::select('name')->whereColumn('brands.id', 'products.brand_id'), $dir),
            'store' => $query->orderBy(Store::select('code')->whereColumn('stores.id', 'products.store_id'), $dir),
            'vehicle' => $query->orderBy(VehicleBrand::select('name')->whereColumn('vehicle_brands.id', 'products.vehicle_brand_id'), $dir)
                ->orderBy(VehicleModel::select('name')->whereColumn('vehicle_models.id', 'products.vehicle_model_id'), $dir),
            'stock' => $query->orderBy('stock_on_hand', $dir),
            'cost_price' => $query->orderBy('products.cost_price', $dir),
            'selling_price' => $query->orderBy('products.selling_price', $dir),
            'created_at' => $query->orderBy('products.created_at', $dir),
            default => $query->orderBy('products.name', $request->input('sort') === 'name' ? $dir : 'asc'),
        };

        $query->orderBy('products.name')->orderBy('products.id');
    }

    /**
     * Admin only. mode "stock": every stock quantity back to zero (products kept).
     * mode "products": delete every product and its stock. Products already on invoices or
     * purchases cannot be deleted without breaking those bills, so they are archived instead:
     * hidden from Inventory, with the Item Code freed for reuse.
     */
    public function flush(Request $request)
    {
        $data = $request->validate([
            'mode' => ['required', 'in:stock,products'],
            'confirm' => ['required', 'in:FLUSH'],
        ], [
            'confirm.in' => 'Type FLUSH to confirm.',
        ]);

        $summary = DB::transaction(function () use ($data, $request) {
            $summary = [
                'stock_entries_cleared' => StockLedger::count(),
                'transfers_cleared' => StockTransfer::count(),
            ];

            StockLedger::query()->delete();
            StockTransfer::query()->delete();

            if ($data['mode'] === 'products') {
                $usedIds = DB::table('invoice_items')->pluck('product_id')
                    ->merge(DB::table('purchase_items')->pluck('product_id'))
                    ->unique();

                $summary['products_archived'] = Product::whereIn('id', $usedIds)->where('is_active', true)
                    ->update(['is_active' => false, 'item_code' => null]);
                $summary['products_deleted'] = Product::whereNotIn('id', $usedIds)->delete();
            }

            $request->attributes->set('activity', [
                'action' => $data['mode'] === 'products' ? 'inventory.flush_products' : 'inventory.flush_stock',
                'changes' => $summary,
            ]);

            return $summary;
        });

        return response()->json([
            'message' => $data['mode'] === 'products'
                ? "Inventory flushed: {$summary['products_deleted']} products deleted, {$summary['products_archived']} archived."
                : 'Stock reset: all quantities are now zero.',
        ] + $summary);
    }

    /**
     * Export inventory products to a downloadable CSV file.
     */
    public function export(Request $request): StreamedResponse
    {
        $products = Product::query()
            ->with(['category', 'brand', 'store', 'vehicleBrand', 'vehicleModel'])
            ->withSum('stockLedger as stock_on_hand', 'quantity')
            ->when(! $request->boolean('include_inactive'), fn ($q) => $q->where('is_active', true))
            ->when($request->filled('source'), fn ($q) => $q->where('source', $request->input('source')))
            ->when($request->filled('store_id'), fn ($q) => $q->where('store_id', $request->input('store_id')))
            // A parent category also matches the products in its sub-categories.
            ->when($request->filled('category_id'), fn ($q) => $q->whereIn('category_id', \App\Models\Category::where('id', $request->input('category_id'))
                ->orWhere('parent_id', $request->input('category_id'))->pluck('id')))
            ->when($request->filled('vehicle_brand_id'), fn ($q) => $this->filterByVehicle($q, VehicleModel::where('vehicle_brand_id', $request->input('vehicle_brand_id'))->get(), (int) $request->input('vehicle_brand_id')))
            ->when($request->filled('vehicle_model_id'), fn ($q) => $this->filterByVehicle($q, VehicleModel::whereKey($request->input('vehicle_model_id'))->get()))
            ->when($request->filled('search'), fn ($q) => ProductSearch::filter($q, (string) $request->string('search')))
            ->when($request->boolean('low_stock'), fn ($q) => $q->whereRaw(
                '(select coalesce(sum(quantity), 0) from stock_ledger where stock_ledger.product_id = products.id) <= products.reorder_level'
            ))
            ->tap(fn ($q) => $this->applySort($q, $request))
            ->get();
        if ($request->filled('search') && ! $request->filled('sort')) {
            $position = array_flip(array_keys(ProductSearch::rank((string) $request->string('search'))));
            $products = $products->sortBy(fn ($p) => $position[$p->id] ?? PHP_INT_MAX)->values();
        }

        $filename = 'inventory_export_'.now()->format('Y-m-d_His').'.csv';

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        return response()->stream(function () use ($products) {
            $file = fopen('php://output', 'w');
            // Write BOM for full UTF-8 / Excel compatibility
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));

            fputcsv($file, [
                'Item No',
                'Part No',
                'Item Code',
                'Name',
                'Brand',
                'Category',
                'Store Code',
                'Shelf Location',
                'Vehicle Brand',
                'Vehicle Model',
                'Compatible Models',
                'Cost Price',
                'Selling Price',
                'Current Stock',
                'Reorder Level',
                'Unit',
                'Added Date',
            ]);

            foreach ($products as $p) {
                fputcsv($file, $this->csvSafe([
                    $p->item_no,
                    $p->part_no ?? '',
                    $p->item_code ?? '',
                    $p->name,
                    $p->brand?->name ?? '',
                    $p->category?->name ?? '',
                    $p->store?->code ?? $p->store?->name ?? '',
                    $p->shelf_location ?? '',
                    $p->vehicleBrand?->name ?? '',
                    $p->vehicleModel?->name ?? '',
                    $p->compatible_models ?? '',
                    $p->cost_price,
                    $p->selling_price,
                    (int) ($p->stock_on_hand ?? 0),
                    $p->reorder_level,
                    $p->unit ?? 'pc',
                    $p->created_at?->format('Y-m-d'),
                ]));
            }

            fclose($file);
        }, 200, $headers);
    }

    /**
     * Stop spreadsheet formula injection: a text cell starting with = + - @ (or a tab / CR) is
     * prefixed with ' so Excel shows it as text instead of running it. Numbers are left alone.
     */
    private function csvSafe(array $row): array
    {
        return array_map(function ($value) {
            if (is_string($value) && $value !== '' && ! is_numeric($value) && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                return "'".$value;
            }

            return $value;
        }, $row);
    }

    /**
     * Download a clean CSV template for bulk importing products.
     */
    public function template(): StreamedResponse
    {
        $filename = 'inventory_template.csv';
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        return response()->stream(function () {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));

            fputcsv($file, [
                'Item Code',
                'Part No',
                'Name',
                'Brand',
                'Category',
                'Store Code',
                'Shelf Location',
                'Vehicle Brand',
                'Vehicle Model',
                'Compatible Models',
                'Cost Price',
                'Selling Price',
                'Current Stock',
                'Reorder Level',
                'Unit',
            ]);

            fputcsv($file, [
                'AF-PER-AXIA',
                '17801-B2050',
                'Air Filter - Perodua Axia 1.0',
                'Denso',
                'Filters',
                'JMS-01',
                'Rack A3',
                'Perodua',
                'Axia',
                'Axia 1.0 (1KR-VE)',
                '1400.00',
                '2100.00',
                '20',
                '5',
                'pc',
            ]);

            fputcsv($file, [
                'BP-BOSCH-BEZ',
                '0986AB1234',
                'Front Brake Pads - Perodua Bezza',
                'Bosch',
                'Brakes',
                'JMS-01',
                'Rack B1, Bin 4',
                'Perodua',
                'Bezza',
                'Bezza 1.0 / 1.3 (2016-on)',
                '3200.00',
                '4900.00',
                '15',
                '5',
                'set',
            ]);

            fclose($file);
        }, 200, $headers);
    }

    /**
     * Bulk import inventory products from a CSV file.
     */
    public function import(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'max:10240', 'mimes:csv,txt', 'mimetypes:text/csv,text/plain,application/csv,application/vnd.ms-excel'],
            'update_existing' => ['nullable'],
        ]);

        $file = $request->file('file');
        $path = $file->getRealPath();
        $handle = fopen($path, 'r');

        if (! $handle) {
            return response()->json(['message' => 'Unable to read the uploaded CSV file.'], 422);
        }

        // Read and parse header
        $header = fgetcsv($handle, null, ',', '"', '');
        if (! $header) {
            fclose($handle);
            return response()->json(['message' => 'The uploaded CSV file is empty.'], 422);
        }

        // Strip UTF-8 BOM if present on the first header cell
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);

        $columnMap = [];
        foreach ($header as $index => $col) {
            // "Rack / Shelf Location" → "rack_shelf_location" (runs of symbols collapse to one underscore)
            $clean = trim(strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', trim((string) $col))), '_');

            if (in_array($clean, ['item_no', 'item_number'])) {
                $columnMap['item_no'] = $index;
            } elseif (in_array($clean, ['part_no', 'part_number', 'oem_no', 'oem_number'])) {
                $columnMap['part_no'] = $index;
            } elseif (in_array($clean, ['item_code', 'code', 'sku'])) {
                $columnMap['item_code'] = $index;
            } elseif (in_array($clean, ['name', 'product_name', 'item_name', 'title'])) {
                $columnMap['name'] = $index;
            } elseif (in_array($clean, ['brand', 'brand_name', 'part_brand', 'part_brand_manufacturer', 'manufacturer'])) {
                $columnMap['brand'] = $index;
            } elseif (in_array($clean, ['category', 'category_name'])) {
                $columnMap['category'] = $index;
            } elseif (in_array($clean, ['store', 'store_code', 'store_location', 'outlet', 'location'])) {
                $columnMap['store'] = $index;
            } elseif (in_array($clean, ['shelf_location', 'shelf', 'rack', 'rack_location', 'rack_shelf_location', 'bin', 'bin_location'])) {
                $columnMap['shelf_location'] = $index;
            } elseif (in_array($clean, ['vehicle_brand', 'vehicle_brand_make', 'car_brand', 'vehicle_make', 'make'])) {
                $columnMap['vehicle_brand'] = $index;
            } elseif (in_array($clean, ['vehicle_model', 'car_model', 'model'])) {
                $columnMap['vehicle_model'] = $index;
            } elseif (in_array($clean, ['compatible_models', 'compatible_models_notes', 'compatibility', 'compatible', 'compatible_vehicles', 'notes'])) {
                $columnMap['compatible_models'] = $index;
            } elseif (in_array($clean, ['cost_price', 'cost', 'buying_price', 'purchase_price'])) {
                $columnMap['cost_price'] = $index;
            } elseif (in_array($clean, ['selling_price', 'price', 'sale_price', 'retail_price', 'unit_price'])) {
                $columnMap['selling_price'] = $index;
            } elseif (in_array($clean, ['stock', 'current_stock', 'stock_on_hand', 'quantity', 'qty'])) {
                $columnMap['stock'] = $index;
            } elseif (in_array($clean, ['reorder_level', 'reorder', 'min_stock', 'alert_quantity', 'low_stock_threshold'])) {
                $columnMap['reorder_level'] = $index;
            } elseif (in_array($clean, ['unit', 'uom'])) {
                $columnMap['unit'] = $index;
            }
        }

        $hasIdentifier = isset($columnMap['item_no']) || isset($columnMap['item_code']) || isset($columnMap['part_no']);
        if (! $hasIdentifier || ! isset($columnMap['name'])) {
            fclose($handle);
            return response()->json([
                'message' => "Invalid CSV format: The file must contain a 'Name' column and at least one of 'Item No', 'Item Code' or 'Part No'.",
            ], 422);
        }

        $updateExisting = filter_var($request->input('update_existing', true), FILTER_VALIDATE_BOOLEAN);

        // Preload master lookup caches for performance
        $categories = Category::all()->keyBy(fn ($c) => strtolower(trim($c->name)));
        $brands = Brand::all()->keyBy(fn ($b) => strtolower(trim($b->name)));
        $storesByCode = Store::all()->keyBy(fn ($s) => strtoupper(trim((string) $s->code)));
        $storesByName = Store::all()->keyBy(fn ($s) => strtolower(trim($s->name)));
        $vehicleBrands = VehicleBrand::all()->keyBy(fn ($vb) => strtolower(trim($vb->name)));
        $vehicleModels = VehicleModel::all()->keyBy(fn ($vm) => strtolower(trim($vm->name)).'_'.$vm->vehicle_brand_id);
        $defaultStore = Store::where('code', 'JMS-01')->first() ?? Store::first();

        $rowNumber = 1;
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];

        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $rowNumber++;

            // Skip completely empty lines
            if (empty(array_filter($row, fn ($val) => trim((string) $val) !== ''))) {
                continue;
            }

            $itemNo = isset($columnMap['item_no']) ? trim((string) ($row[$columnMap['item_no']] ?? '')) : '';
            $partNo = isset($columnMap['part_no']) ? trim((string) ($row[$columnMap['part_no']] ?? '')) : '';
            $itemCode = isset($columnMap['item_code']) ? trim((string) ($row[$columnMap['item_code']] ?? '')) : '';
            $rowLabel = $itemNo ?: ($itemCode ?: $partNo);
            $name = isset($columnMap['name']) && isset($row[$columnMap['name']]) ? trim((string) $row[$columnMap['name']]) : '';

            if ($rowLabel === '') {
                $errors[] = "Row {$rowNumber}: Missing Item No, Item Code and Part No. Row skipped.";
                $skipped++;
                continue;
            }

            if (empty($name)) {
                $errors[] = "Row {$rowNumber} ({$rowLabel}): Missing product name. Row skipped.";
                $skipped++;
                continue;
            }

            // Resolve or create Category
            $categoryId = null;
            if (isset($columnMap['category']) && ! empty(trim((string) ($row[$columnMap['category']] ?? '')))) {
                $cName = trim((string) $row[$columnMap['category']]);
                $cKey = strtolower($cName);
                if (! isset($categories[$cKey])) {
                    $newCat = Category::create(['name' => $cName]);
                    $categories[$cKey] = $newCat;
                }
                $categoryId = $categories[$cKey]->id;
            }

            // Resolve or create Brand
            $brandId = null;
            if (isset($columnMap['brand']) && ! empty(trim((string) ($row[$columnMap['brand']] ?? '')))) {
                $bName = trim((string) $row[$columnMap['brand']]);
                $bKey = strtolower($bName);
                if (! isset($brands[$bKey])) {
                    $newBrand = Brand::create(['name' => $bName]);
                    $brands[$bKey] = $newBrand;
                }
                $brandId = $brands[$bKey]->id;
            }

            // Resolve Store
            $storeId = $defaultStore?->id;
            if (isset($columnMap['store']) && ! empty(trim((string) ($row[$columnMap['store']] ?? '')))) {
                $stVal = trim((string) $row[$columnMap['store']]);
                $stCodeKey = strtoupper($stVal);
                $stNameKey = strtolower($stVal);
                if (isset($storesByCode[$stCodeKey])) {
                    $storeId = $storesByCode[$stCodeKey]->id;
                } elseif (isset($storesByName[$stNameKey])) {
                    $storeId = $storesByName[$stNameKey]->id;
                }
            }

            // Resolve or create Vehicle Brand
            $vehicleBrandId = null;
            if (isset($columnMap['vehicle_brand']) && ! empty(trim((string) ($row[$columnMap['vehicle_brand']] ?? '')))) {
                $vbName = trim((string) $row[$columnMap['vehicle_brand']]);
                $vbKey = strtolower($vbName);
                if (! isset($vehicleBrands[$vbKey])) {
                    $newVb = VehicleBrand::create(['name' => $vbName]);
                    $vehicleBrands[$vbKey] = $newVb;
                }
                $vehicleBrandId = $vehicleBrands[$vbKey]->id;
            }

            // Resolve or create Vehicle Model
            $vehicleModelId = null;
            if ($vehicleBrandId && isset($columnMap['vehicle_model']) && ! empty(trim((string) ($row[$columnMap['vehicle_model']] ?? '')))) {
                $vmName = trim((string) $row[$columnMap['vehicle_model']]);
                $vmKey = strtolower($vmName).'_'.$vehicleBrandId;
                if (! isset($vehicleModels[$vmKey])) {
                    $newVm = VehicleModel::create(['name' => $vmName, 'vehicle_brand_id' => $vehicleBrandId]);
                    $vehicleModels[$vmKey] = $newVm;
                }
                $vehicleModelId = $vehicleModels[$vmKey]->id;
            }

            $costPrice = isset($columnMap['cost_price']) && is_numeric(trim((string) ($row[$columnMap['cost_price']] ?? '')))
                ? (float) trim((string) $row[$columnMap['cost_price']])
                : 0.0;

            $sellingPrice = isset($columnMap['selling_price']) && is_numeric(trim((string) ($row[$columnMap['selling_price']] ?? '')))
                ? (float) trim((string) $row[$columnMap['selling_price']])
                : 0.0;

            $reorderLevel = isset($columnMap['reorder_level']) && is_numeric(trim((string) ($row[$columnMap['reorder_level']] ?? '')))
                ? (int) trim((string) $row[$columnMap['reorder_level']])
                : 5;

            $unit = isset($columnMap['unit']) && ! empty(trim((string) ($row[$columnMap['unit']] ?? '')))
                ? trim((string) $row[$columnMap['unit']])
                : 'pc';

            $shelfLocation = isset($columnMap['shelf_location'])
                ? trim((string) ($row[$columnMap['shelf_location']] ?? ''))
                : '';

            $compatible = isset($columnMap['compatible_models'])
                ? trim((string) ($row[$columnMap['compatible_models']] ?? ''))
                : null;

            $stockSpecified = isset($columnMap['stock']) && is_numeric(trim((string) ($row[$columnMap['stock']] ?? '')));
            $targetStock = $stockSpecified ? (int) trim((string) $row[$columnMap['stock']]) : 0;

            // Match an existing product by Item No or Item Code. Part No is shared by alternative
            // parts (different brands of the same OEM part), so it is used only when a row has neither.
            $product = ($itemNo !== '' ? Product::where('item_no', $itemNo)->first() : null)
                ?? ($itemCode !== '' ? Product::where('item_code', $itemCode)->first() : null)
                ?? ($itemNo === '' && $itemCode === '' && $partNo !== '' ? Product::where('part_no', $partNo)->first() : null);

            if ($product) {
                if (! $updateExisting) {
                    $skipped++;
                    continue;
                }

                $product->update([
                    'is_active' => true, // re-importing an archived product brings it back
                    'part_no' => $partNo !== '' ? $partNo : $product->part_no,
                    'item_code' => $itemCode !== '' ? $itemCode : $product->item_code,
                    'name' => $name,
                    'category_id' => $categoryId ?? $product->category_id,
                    'brand_id' => $brandId ?? $product->brand_id,
                    'store_id' => $storeId ?? $product->store_id,
                    'shelf_location' => $shelfLocation !== '' ? $shelfLocation : $product->shelf_location,
                    'vehicle_brand_id' => $vehicleBrandId ?? $product->vehicle_brand_id,
                    'vehicle_model_id' => $vehicleModelId ?? $product->vehicle_model_id,
                    'compatible_models' => $compatible ?? $product->compatible_models,
                    'cost_price' => $costPrice ?: $product->cost_price,
                    'selling_price' => $sellingPrice ?: $product->selling_price,
                    'reorder_level' => $reorderLevel,
                    'unit' => $unit,
                ]);

                if ($stockSpecified) {
                    $currentStock = $product->stock_on_hand;
                    $diff = $targetStock - $currentStock;
                    if ($diff !== 0) {
                        StockLedger::create([
                            'product_id' => $product->id,
                            'store_id' => $product->store_id,
                            'type' => 'adjustment',
                            'quantity' => $diff,
                            'created_by' => $request->user()->id,
                            'note' => 'Stock adjustment via CSV import',
                        ]);
                    }
                }

                $updated++;
            } else {
                $newProduct = Product::create([
                    'part_no' => $partNo !== '' ? $partNo : null,
                    'item_code' => $itemCode !== '' ? $itemCode : null,
                    'name' => $name,
                    'category_id' => $categoryId,
                    'brand_id' => $brandId,
                    'store_id' => $storeId,
                    'shelf_location' => $shelfLocation !== '' ? $shelfLocation : null,
                    'vehicle_brand_id' => $vehicleBrandId,
                    'vehicle_model_id' => $vehicleModelId,
                    'compatible_models' => $compatible,
                    'cost_price' => $costPrice,
                    'selling_price' => $sellingPrice,
                    'reorder_level' => $reorderLevel,
                    'unit' => $unit,
                ]);

                if ($stockSpecified && $targetStock > 0) {
                    StockLedger::create([
                        'product_id' => $newProduct->id,
                        'store_id' => $newProduct->store_id,
                        'type' => 'adjustment',
                        'quantity' => $targetStock,
                        'created_by' => $request->user()->id,
                        'note' => 'Initial stock via CSV import',
                    ]);
                }

                $created++;
            }
        }

        fclose($handle);

        return response()->json([
            'message' => "Import completed: {$created} created, {$updated} updated.",
            'total_processed' => $created + $updated + $skipped,
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'errors' => $errors,
        ]);
    }
}
