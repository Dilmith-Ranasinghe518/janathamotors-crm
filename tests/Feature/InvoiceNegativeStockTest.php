<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockLedger;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InvoiceNegativeStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_selling_more_than_stock_goes_negative_and_edit_and_void_put_it_back(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::getPdo()->sqliteCreateFunction('REGEXP', fn ($pattern, $value) => (int) preg_match("~{$pattern}~", (string) $value), 2);
        }
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->actingAs($admin);

        $store = Store::create(['name' => 'Main', 'code' => 'T-01', 'location' => 'Colombo']);
        $product = Product::create(['name' => 'Door visor set', 'item_no' => '1', 'item_code' => '2268', 'cost_price' => 5000, 'selling_price' => 7500, 'store_id' => $store->id]);
        $inStore = fn () => (int) StockLedger::where('product_id', $product->id)->where('store_id', $store->id)->sum('quantity');
        $line = fn (int $qty) => ['items' => [['product_id' => $product->id, 'quantity' => $qty, 'unit_price' => 7500]]];

        $id = $this->postJson('/api/invoices', $line(1))->assertCreated()->json('id');
        $this->assertSame([-1, -1], [$product->stock_on_hand, $inStore()]);

        $this->putJson("/api/invoices/{$id}", $line(3))->assertOk();
        $this->assertSame([-3, -3], [$product->fresh()->stock_on_hand, $inStore()]);

        $this->postJson("/api/invoices/{$id}/void")->assertOk();
        $this->assertSame([0, 0], [$product->fresh()->stock_on_hand, $inStore()]);
    }
}
