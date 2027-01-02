<?php

use App\Http\Controllers\Api\ActivityLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BrandController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PettyCashController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\PurchaseController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\ShipmentController;
use App\Http\Controllers\Api\StockController;
use App\Http\Controllers\Api\StockTransferController;
use App\Http\Controllers\Api\StoreController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VehicleBrandController;
use App\Http\Controllers\Api\VehicleModelController;
use App\Http\Controllers\Api\WhatsappOrderController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::get('/maintenance-status', [SettingController::class, 'publicStatus']);
// Janatha Accounts sending stock: signed with the accounting secret, no user login.
Route::prefix('accounts-link')->middleware('throttle:120,1')->controller(\App\Http\Controllers\Api\AccountsStockController::class)->group(function () {
    Route::get('/stores', 'linkStores');
    Route::post('/dispatches', 'linkDispatch');
    Route::post('/dispatches/{uuid}/cancel', 'linkCancel');
    Route::post('/products/lookup', 'linkLookup');
});
// Bill PDF for customers, from the signed link sent on WhatsApp (no sign-in; the signature is checked).
Route::get('/shared-bill/{code}', [InvoiceController::class, 'proxiedPdf'])->where('code', \App\Models\InvoiceShareLink::CODE_PATTERN)->middleware('throttle:120,1');
Route::get('/bill/{id}', [InvoiceController::class, 'sharedPdf'])->name('invoices.shared-pdf')->whereNumber('id')->middleware(['signed:relative', 'throttle:30,1']);

Route::middleware(['auth:sanctum', 'active', 'maintenance', 'throttle:api'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::put('/user/password', [AuthController::class, 'updatePassword']);

    Route::get('/dashboard', [DashboardController::class, 'index'])->middleware('permission:view_dashboard');
    Route::get('/reports/{type}', [ReportController::class, 'show'])->middleware('permission:view_reports');

    Route::apiResource('categories', CategoryController::class)->middleware('permission:manage_products');
    Route::apiResource('brands', BrandController::class)->middleware('permission:manage_products');
    Route::get('/vehicle-brands', [VehicleBrandController::class, 'index']);
    Route::get('/vehicle-models', [VehicleModelController::class, 'index']);
    Route::apiResource('vehicle-brands', VehicleBrandController::class)->except(['index'])->middleware('permission:manage_products');
    Route::apiResource('vehicle-models', VehicleModelController::class)->except(['index'])->middleware('permission:manage_products');
    Route::get('/products/export', [ProductController::class, 'export'])->middleware('permission:manage_products');
    Route::get('/products/template', [ProductController::class, 'template'])->middleware('permission:manage_products');
    Route::post('/products/import', [ProductController::class, 'import'])->middleware('permission:manage_products');
    Route::post('/products/flush', [ProductController::class, 'flush'])->middleware('role:Admin');
    // Looking products up is also needed for billing (item search) and the Parts Finder; changing them is not.
    Route::get('/products', [ProductController::class, 'index'])->middleware('permission:manage_products|create_invoice|find_parts|create_stock_transfer');
    Route::get('/products/{product}', [ProductController::class, 'show'])->middleware('permission:manage_products|create_invoice|find_parts|create_stock_transfer');
    Route::apiResource('products', ProductController::class)->except(['index', 'show'])->middleware('permission:manage_products');
    Route::post('/products/{product}/adjust-stock', [StockController::class, 'adjust'])->middleware('permission:manage_stock');
    Route::get('/stock-ledger', [StockController::class, 'index'])->middleware('permission:manage_stock');
    // Staff with create_stock_transfer can make and view transfers, but not adjust stock or read the ledger.
    Route::get('/stock-transfers/{stockTransfer}/po', [StockTransferController::class, 'po'])->middleware('permission:manage_stock|create_stock_transfer');
    Route::prefix('accounts-stock')->middleware('permission:manage_stock')->controller(\App\Http\Controllers\Api\AccountsStockController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/{dispatch}/receive', 'receive')->whereNumber('dispatch');
        Route::post('/{dispatch}/reject', 'reject')->whereNumber('dispatch');
    });
    Route::apiResource('stock-transfers', StockTransferController::class)->only(['index', 'store', 'show'])->middleware('permission:manage_stock|create_stock_transfer');

    Route::patch('/shipments/{shipment}/move', [ShipmentController::class, 'move'])->middleware('permission:manage_shipments');
    Route::apiResource('shipments', ShipmentController::class)->middleware('permission:manage_shipments');

    Route::middleware('permission:manage_orders')->group(function () {
        Route::get('/whatsapp-orders/invoices', [WhatsappOrderController::class, 'invoices']);
        Route::patch('/whatsapp-orders/{whatsappOrder}/status', [WhatsappOrderController::class, 'updateStatus']);
        Route::apiResource('whatsapp-orders', WhatsappOrderController::class);
    });

    Route::apiResource('suppliers', SupplierController::class)->middleware('permission:manage_suppliers');
    Route::apiResource('purchases', PurchaseController::class)->only(['index', 'store', 'show'])->middleware('permission:manage_suppliers');

    // Reading the customer / store lists is also needed by pages that are not the Customers or
    // Stores page (billing, inventory, transfers, shipments, reports); changing them is not.
    Route::get('/customers', [CustomerController::class, 'index'])->middleware('permission:manage_customers|create_invoice');
    Route::get('/customers/{customer}/history', [CustomerController::class, 'history'])->middleware('permission:manage_customers');
    Route::apiResource('customers', CustomerController::class)->except(['index'])->middleware('permission:manage_customers');
    Route::get('/stores', [StoreController::class, 'index'])
        ->middleware('permission:manage_stores|manage_products|manage_stock|create_invoice|manage_shipments|view_reports|create_stock_transfer');
    Route::apiResource('stores', StoreController::class)->except(['index'])->middleware('permission:manage_stores');

    Route::apiResource('invoices', InvoiceController::class)->only(['index', 'store', 'show', 'update'])->middleware('permission:create_invoice');
    Route::patch('/invoices/{invoice}/number', [InvoiceController::class, 'updateNumber'])->middleware('permission:edit_invoice_number');
    Route::patch('/invoices/{invoice}/flag', [InvoiceController::class, 'updateFlag'])->middleware('permission:create_invoice');
    Route::post('/invoices/{invoice}/void', [InvoiceController::class, 'void'])->middleware('permission:void_invoice');
    Route::delete('/invoices/{invoice}', [InvoiceController::class, 'destroy'])->middleware('role:Admin');
    Route::get('/invoices/{invoice}/pdf', [InvoiceController::class, 'pdf'])->middleware('permission:create_invoice');
    Route::post('/invoices/{invoice}/whatsapp', [InvoiceController::class, 'whatsapp'])->middleware('permission:create_invoice');
    Route::get('/invoices/{invoice}/delivery-note', [InvoiceController::class, 'deliveryNote'])->middleware('permission:create_invoice');
    Route::get('/invoices/{invoice}/delivery-details', [InvoiceController::class, 'showDeliveryDetails'])->middleware('permission:create_invoice');
    Route::put('/invoices/{invoice}/delivery-details', [InvoiceController::class, 'updateDeliveryDetails'])->middleware('permission:create_invoice');
    Route::post('/invoices/{invoice}/payments', [PaymentController::class, 'store'])->middleware('permission:create_invoice');
    Route::put('/invoices/{invoice}/payments/{payment}', [PaymentController::class, 'update'])->middleware('permission:create_invoice')->scopeBindings();

    // Petty Cash System
    Route::get('/petty-cash/summary', [PettyCashController::class, 'summary'])->middleware('permission:view_petty_cash');
    Route::get('/petty-cash/top-ups', [PettyCashController::class, 'topUps'])->middleware('permission:view_petty_cash');
    Route::post('/petty-cash/top-up', [PettyCashController::class, 'topUp'])->middleware('permission:manage_petty_cash');
    Route::get('/petty-cash', [PettyCashController::class, 'index'])->middleware('permission:view_petty_cash');
    Route::post('/petty-cash', [PettyCashController::class, 'store'])->middleware('permission:request_petty_cash');
    Route::get('/petty-cash/{pettyCashRequest}', [PettyCashController::class, 'show'])->middleware('permission:view_petty_cash');
    Route::post('/petty-cash/{pettyCashRequest}/approve', [PettyCashController::class, 'approve'])->middleware('permission:approve_petty_cash');
    Route::post('/petty-cash/{pettyCashRequest}/reject', [PettyCashController::class, 'reject'])->middleware('permission:approve_petty_cash');
    Route::post('/petty-cash/{pettyCashRequest}/disburse', [PettyCashController::class, 'disburse'])->middleware('permission:disburse_petty_cash');
    Route::get('/petty-cash/{pettyCashRequest}/pdf', [PettyCashController::class, 'voucherPdf'])->middleware('permission:view_petty_cash');
    Route::delete('/petty-cash/{pettyCashRequest}', [PettyCashController::class, 'destroy'])->middleware('permission:request_petty_cash|manage_petty_cash');

    Route::apiResource('users', UserController::class)->middleware('permission:manage_users');
    Route::get('/activity-logs', [ActivityLogController::class, 'index'])->middleware('role:Admin');
    Route::apiResource('roles', RoleController::class)->middleware('permission:manage_roles');
    Route::get('/permissions', [RoleController::class, 'permissions'])->middleware('permission:manage_roles');

    Route::get('/settings', [SettingController::class, 'index']);
    Route::put('/settings', [SettingController::class, 'update'])->middleware('permission:manage_settings');
    Route::get('/accounting/status', [\App\Http\Controllers\Api\AccountingSyncController::class, 'status'])->middleware('permission:manage_settings');
    Route::post('/accounting/sync', [\App\Http\Controllers\Api\AccountingSyncController::class, 'syncAll'])->middleware('permission:manage_settings');
    Route::post('/accounting/retry', [\App\Http\Controllers\Api\AccountingSyncController::class, 'retry'])->middleware('permission:manage_settings');
    // Stock In: a separate stock list with QR labels, for staff to record stock arriving from their phones.
    Route::post('/settings/stock-in', [\App\Http\Controllers\Api\StockInController::class, 'toggle'])->middleware('role:Admin');
    Route::prefix('stock-in')->middleware('stock_in')->controller(\App\Http\Controllers\Api\StockInController::class)->group(function () {
        Route::middleware('permission:stock_in|manage_stock_in')->group(function () {
            Route::get('/items', 'index');
            Route::get('/items/lookup', 'lookup');
            Route::get('/items/{stockInItem}', 'show');
            Route::post('/items/{stockInItem}/entries', 'record');
            Route::get('/entries', 'entries');
        });
        Route::middleware('permission:manage_stock_in')->group(function () {
            Route::post('/items', 'store');
            Route::put('/items/{stockInItem}', 'update');
            Route::delete('/items/{stockInItem}', 'destroy');
        });
    });
    Route::post('/settings/maintenance', [SettingController::class, 'toggleMaintenance'])->middleware('permission:manage_settings');
});
