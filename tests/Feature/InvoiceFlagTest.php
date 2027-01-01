<?php

namespace Tests\Feature;

use App\Models\AccountingOutbox;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InvoiceFlagTest extends TestCase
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
        $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Admin')));
        $this->product = Product::create(['name' => 'Visor', 'item_no' => '1', 'item_code' => '2268', 'cost_price' => 5000, 'selling_price' => 7500]);
    }

    private function bill(string $name): int
    {
        return $this->postJson('/api/invoices', ['customer_name' => $name,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 7500]]])->assertCreated()->json('id');
    }

    public function test_invoices_can_be_starred_and_given_a_remark(): void
    {
        $a = $this->bill('Nimal');
        $b = $this->bill('Kasun');
        $outbox = AccountingOutbox::count();

        $this->patchJson("/api/invoices/{$a}/flag", ['is_starred' => true])->assertOk()->assertJsonPath('is_starred', true);
        $this->patchJson("/api/invoices/{$b}/flag", ['remark' => '  Collect on Monday  '])->assertOk()->assertJsonPath('remark', 'Collect on Monday');

        $this->assertSame([$a], collect($this->getJson('/api/invoices?starred=1')->json('data'))->pluck('id')->all());
        $this->assertSame([$b], collect($this->getJson('/api/invoices?search=monday')->json('data'))->pluck('id')->all());

        // The star stays when only the remark changes; an empty remark clears it.
        $this->patchJson("/api/invoices/{$a}/flag", ['remark' => 'VIP'])->assertJsonPath('is_starred', true);
        $this->patchJson("/api/invoices/{$b}/flag", ['remark' => ''])->assertJsonPath('remark', null);
        $this->patchJson("/api/invoices/{$b}/flag", ['remark' => str_repeat('x', 501)])->assertUnprocessable();

        // Editing the bill keeps them; they are shop notes, so nothing goes to the accounting system.
        $this->putJson("/api/invoices/{$a}", ['items' => [['product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 7500]]])->assertOk();
        $this->assertSame([true, 'VIP'], array_values(\App\Models\Invoice::find($a)->only('is_starred', 'remark')));
        $this->assertSame($outbox + 1, AccountingOutbox::count()); // only the edit
        $this->assertTrue(AuditLog::where('description', 'like', 'Changed star or remark of%')->exists());
    }

    public function test_the_invoice_list_pages_with_a_chosen_size(): void
    {
        foreach (range(1, 5) as $n) {
            $this->bill("Customer {$n}");
        }
        $page = $this->getJson('/api/invoices?per_page=2&page=3')->assertOk();
        $this->assertSame([3, 2, 5, 1], [$page->json('last_page'), $page->json('per_page'), $page->json('total'), count($page->json('data'))]);
        $this->assertStringContainsString('per_page=2', $page->json('next_page_url') ?? $page->json('prev_page_url'));
        $this->assertSame(200, $this->getJson('/api/invoices?per_page=5000')->json('per_page'));
        $this->assertSame(20, $this->getJson('/api/invoices')->json('per_page'));
    }
}
