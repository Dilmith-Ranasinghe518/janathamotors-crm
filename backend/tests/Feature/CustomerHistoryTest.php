<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CustomerHistoryTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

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
        $this->product = Product::create(['name' => 'Door visor set', 'item_no' => '1', 'item_code' => '2268', 'part_no' => '89465-B1010', 'cost_price' => 5000, 'selling_price' => 7500]);
    }

    private function sell(?string $name, ?string $phone, int $qty = 1): Invoice
    {
        return Invoice::find($this->postJson('/api/invoices', [
            'customer_name' => $name, 'customer_phone' => $phone,
            'items' => [['product_id' => $this->product->id, 'quantity' => $qty, 'unit_price' => 7500]],
        ])->assertCreated()->json('id'));
    }

    public function test_each_person_keeps_their_own_history(): void
    {
        $first = $this->sell('Kamal', '0771234567')->customer_id;

        $this->assertSame($first, $this->sell('Kamal P', '+94 77 123 4567')->customer_id, 'same phone, written differently');
        $this->assertSame($first, $this->sell(null, '077-1234567')->customer_id, 'phone only');
        $this->assertSame($first, $this->sell('Kamal', null)->customer_id, 'only one Kamal');
        $this->assertNotSame($first, $this->sell('Kamal', '0719999999')->customer_id, 'another Kamal');
        $this->assertNotSame($this->sell('Ajith', '0')->customer_id, $this->sell('Ruwan', '0')->customer_id, 'filler phone');
        $this->assertNull($this->sell(null, null)->customer_id, 'walk-in');
    }

    public function test_history_lists_invoices_and_items_without_cost_price(): void
    {
        $customer = $this->sell('Nimal', '0711111111', 2)->customer_id;
        $this->sell('Nimal', '0711111111', 3);
        $voided = $this->sell('Nimal', '0711111111', 9);
        $this->postJson("/api/invoices/{$voided->id}/void")->assertOk();

        $this->getJson("/api/customers/{$customer}")->assertOk()
            ->assertJsonPath('summary.invoices', 2)->assertJsonPath('summary.total_spent', 37500);
        $this->getJson("/api/customers/{$customer}/history?search=89465")->assertOk()
            ->assertJsonCount(3, 'data')->assertJsonPath('data.2.items.0.product.name', 'Door visor set')
            ->assertJsonMissingPath('data.0.items.0.product.cost_price');
        $items = $this->getJson("/api/customers/{$customer}/history?view=items")->assertOk()->assertJsonCount(1, 'data');
        $this->assertEquals([5, 2], [$items->json('data.0.quantity'), $items->json('data.0.times')]);
        $this->getJson("/api/customers/{$customer}/history?to=2000-01-01")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_customer_with_invoices_cannot_be_deleted(): void
    {
        $customer = $this->sell('Sunil', '0722222222')->customer_id;
        $this->deleteJson("/api/customers/{$customer}")->assertStatus(422);
        $this->assertNotNull(Customer::find($customer));

        $unused = Customer::create(['name' => 'Unused']);
        $this->deleteJson("/api/customers/{$unused->id}")->assertNoContent();
    }
}
