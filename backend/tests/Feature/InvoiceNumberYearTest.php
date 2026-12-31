<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InvoiceNumberYearTest extends TestCase
{
    use RefreshDatabase;

    private array $line;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() === 'sqlite') {
            DB::getPdo()->sqliteCreateFunction('REGEXP', fn ($pattern, $value) => (int) preg_match("~{$pattern}~", (string) $value), 2);
        }
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->actingAs($admin);
        $store = Store::create(['name' => 'Main', 'code' => 'T-01', 'location' => 'Colombo']);
        $product = Product::create(['name' => 'Oil filter', 'item_no' => '1', 'item_code' => 'OF1', 'cost_price' => 500, 'selling_price' => 900, 'store_id' => $store->id]);
        $this->line = ['items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 900]]];
    }

    private function bill(array $headers = [], array $extra = []): string
    {
        return $this->postJson('/api/invoices', $this->line + $extra, $headers)->assertCreated()->json('invoice_no');
    }

    public function test_year_in_prefix_restarts_numbering_at_sri_lankan_new_year(): void
    {
        Setting::set('invoice_prefix', 'JM-{YYYY}-');

        // 31 Dec 2026, 11:00 pm in Sri Lanka (17:30 UTC).
        $this->travelTo(Carbon::parse('2026-12-31 23:00', 'Asia/Colombo'));
        $this->assertSame('JM-2026-00001', $this->bill());
        $this->assertSame('JM-2026-00002', $this->bill());

        // 1 Jan 2027, 12:05 am in Sri Lanka — still 31 Dec in UTC.
        $this->travelTo(Carbon::parse('2027-01-01 00:05', 'Asia/Colombo'));
        $this->assertSame('JM-2027-00001', $this->bill());

        // An offline bill made before midnight but uploaded after keeps 2026 and its counter.
        $soldAt = Carbon::parse('2026-12-31 23:50', 'Asia/Colombo')->toIso8601String();
        $this->assertSame('JM-2026-00003', $this->bill(['X-Offline-Sale' => '1'], ['sold_at' => $soldAt]));

        $this->assertSame('JM-2027-00002', $this->bill());
    }

    public function test_prefix_without_year_keeps_one_running_counter(): void
    {
        Setting::set('invoice_prefix', 'JM-INV-');
        Setting::set('last_invoice_no', 141);

        $this->travelTo(Carbon::parse('2026-12-31 23:00', 'Asia/Colombo'));
        $this->assertSame('JM-INV-00142', $this->bill());
        $this->travelTo(Carbon::parse('2027-01-01 09:00', 'Asia/Colombo'));
        $this->assertSame('JM-INV-00143', $this->bill());
    }
}
