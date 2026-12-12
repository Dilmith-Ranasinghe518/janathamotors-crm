<?php

namespace Tests\Feature;

use App\Models\AccountingOutbox;
use App\Models\Product;
use App\Models\User;
use App\Support\AccountingSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AccountingSyncTest extends TestCase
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
        config(['accounting.url' => 'https://books.test/api/webhooks/crm', 'accounting.secret' => 'shh']);
        $this->actingAs($this->userWithRole('Admin'));
        $this->product = Product::create(['name' => 'Visor', 'item_no' => '1', 'item_code' => '2268', 'cost_price' => 5000, 'selling_price' => 7500]);
    }

    private function userWithRole(string $role): User
    {
        return tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
    }

    private function sell(float $paid = 0): array
    {
        return $this->postJson('/api/invoices', ['customer_name' => 'Nimal', 'paid_amount' => $paid,
            'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 7500]]])->assertCreated()->json();
    }

    public function test_every_kind_of_change_is_queued_with_the_full_invoice(): void
    {
        $id = $this->sell()['id'];
        $this->postJson("/api/invoices/{$id}/payments", ['amount' => 5000, 'method' => 'cash'])->assertCreated();
        $this->patchJson("/api/invoices/{$id}/number", ['invoice_no' => 'A/1'])->assertOk();
        $this->putJson("/api/invoices/{$id}", ['items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 7500]]])->assertOk();
        $this->postJson("/api/invoices/{$id}/void")->assertOk();
        $this->deleteJson("/api/invoices/{$id}")->assertNoContent();

        $this->assertSame(
            ['invoice.created', 'invoice.payment', 'invoice.number_changed', 'invoice.updated', 'invoice.voided', 'invoice.deleted'],
            AccountingOutbox::orderBy('id')->pluck('event')->all()
        );
        $last = AccountingOutbox::latest('id')->first()->payload['invoice'];
        $this->assertSame(['A/1', 'cancelled', 1, 1], [$last['invoice_no'], $last['status'], count($last['items']), count($last['payments'])]);
    }

    public function test_messages_are_signed_retried_and_kept_in_order(): void
    {
        $this->sell();
        $this->sell();

        Http::fakeSequence()->push(['message' => 'busy'], 500)->push([], 200)->push(['message' => 'bad'], 422);
        $this->assertStringContainsString('500', AccountingSync::send()['error']);
        $this->assertSame(0, AccountingSync::send()['sent'], 'waits before the next try');
        AccountingSync::retryNow();
        AccountingSync::send();
        $this->assertSame(['sent', 'rejected'], AccountingOutbox::orderBy('id')->pluck('status')->all());

        Http::assertSent(fn ($r) => hash_equals(hash_hmac('sha256', $r->header('X-Webhook-Timestamp')[0].'.'.$r->body(), 'shh'), $r->header('X-Webhook-Signature')[0]));
    }

    public function test_nothing_is_queued_when_not_set_up_and_existing_invoices_can_be_sent_later(): void
    {
        config(['accounting.url' => null]);
        $this->sell();
        $this->assertSame(0, AccountingOutbox::count());

        config(['accounting.url' => 'https://books.test/x']);
        Http::fake();
        $this->postJson('/api/accounting/sync')->assertOk()->assertJsonPath('queued', 1)->assertJsonPath('sent', 1)->assertJsonPath('pending', 0);
    }

    public function test_invoice_number_rules(): void
    {
        $a = $this->sell();
        $b = $this->sell();
        $this->patchJson("/api/invoices/{$a['id']}/number", ['invoice_no' => $b['invoice_no']])->assertStatus(422);
        $this->patchJson("/api/invoices/{$a['id']}/number", ['invoice_no' => '<b>1</b>'])->assertStatus(422);
        // Take the next automatic number: numbering must step over it.
        $next = preg_replace_callback('/\d+$/', fn ($m) => str_pad((string) ($m[0] + 1), strlen($m[0]), '0', STR_PAD_LEFT), $b['invoice_no']);
        $this->patchJson("/api/invoices/{$a['id']}/number", ['invoice_no' => $next])->assertOk()->assertJsonPath('invoice_no', $next);
        $this->assertNotSame($next, $this->sell()['invoice_no']);

        $this->actingAs($this->userWithRole('Cashier'));
        $this->patchJson("/api/invoices/{$a['id']}/number", ['invoice_no' => 'X-1'])->assertForbidden();
    }
}
