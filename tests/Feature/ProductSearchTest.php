<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // SQLite has no REGEXP of its own; product numbering uses it (MySQL/MariaDB in production).
        if (DB::getDriverName() === 'sqlite') {
            DB::getPdo()->sqliteCreateFunction('REGEXP', fn ($pattern, $value) => (int) preg_match("~{$pattern}~", (string) $value), 2);
        }
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->actingAs($admin);
    }

    private function product(string $name, string $itemNo, ?string $partNo, string $itemCode): Product
    {
        return Product::create([
            'name' => $name, 'item_no' => $itemNo, 'part_no' => $partNo, 'item_code' => $itemCode,
            'cost_price' => 100, 'selling_price' => 150,
        ]);
    }

    private function search(string $term, array $params = []): array
    {
        return collect($this->getJson('/api/products?'.http_build_query(['search' => $term] + $params))->assertOk()->json('data'))
            ->pluck('name')->all();
    }

    public function test_best_matches_come_first_and_codes_ignore_punctuation(): void
    {
        $this->product('Name mentions 48531', '1', 'ZZZ-1', '5');
        $this->product('Contains', '2', '99-48531', '6');
        $this->product('Starts', '3', '48531-BEZZA', '7');
        $this->product('Exact', '4', '48531', '8');

        $this->assertSame(['Exact', 'Starts', 'Contains', 'Name mentions 48531'], $this->search('48531'));
        $this->assertSame(['Starts'], $this->search('48531bezza'));
        $this->assertSame('Name mentions 48531', $this->search('48531', ['sort' => 'item_code'])[0]);
    }

    public function test_every_word_must_match_and_wildcards_are_literal(): void
    {
        $this->product('Boot steering rack Elite', '1', 'A-1', '5');
        $this->product('Boot drive shaft Axia', '2', 'A-2', '6');

        $this->assertSame(['Boot steering rack Elite'], $this->search('elite boot'));
        $this->assertSame([], $this->search('%'));
    }

    public function test_invoices_are_found_by_a_part_on_them(): void
    {
        $product = $this->product('Boot steering rack', '1', '45535-87Z01', '5');
        $invoice = Invoice::create(['invoice_no' => 'INV-1', 'created_by' => auth()->id()]);
        $invoice->items()->create(['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 150, 'line_total' => 150]);

        $this->getJson('/api/invoices?search=4553587Z01')->assertOk()->assertJsonPath('data.0.invoice_no', 'INV-1');
        $this->getJson('/api/invoices?search=nomatch')->assertOk()->assertJsonCount(0, 'data');
    }
}
