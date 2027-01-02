<?php

namespace Tests\Feature;

use App\Models\AccountingOutbox;
use App\Models\AccountsDispatch;
use App\Models\Product;
use App\Models\StockLedger;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccountsStockTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'a-test-secret-that-is-at-least-32-characters-long';

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() === 'sqlite') {
            DB::getPdo()->sqliteCreateFunction('REGEXP', fn ($pattern, $value) => (int) preg_match("~{$pattern}~", (string) $value), 2);
        }
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
        config(['accounting.url' => 'https://accounts.test/api/webhooks/crm', 'accounting.secret' => self::SECRET]);
        Http::fake(['accounts.test/*' => Http::response(['outcome' => 'ok'])]);
        $this->store = Store::create(['name' => 'Main shop', 'code' => 'JMS-01', 'location' => 'Colombo', 'is_active' => true]);
    }

    /** A request signed the way Janatha Accounts signs it. */
    private function signed(string $method, string $path, array $body = [], ?int $at = null, string $secret = self::SECRET)
    {
        $content = $method === 'GET' ? '' : json_encode($body);
        $ts = (string) ($at ?? time());
        $headers = [
            'X-Link-Timestamp' => $ts,
            'X-Link-Signature' => hash_hmac('sha256', implode('|', ['accounts-stock', $ts, $method, ltrim($path, '/'), $content]), $secret),
            'Content-Type' => 'application/json', 'Accept' => 'application/json',
        ];

        return $this->call($method, $path, [], [], [], $this->transformHeadersToServerVars($headers), $content ?: null);
    }

    private function dispatchBody(array $extra = []): array
    {
        return $extra + [
            'uuid' => (string) Str::uuid(), 'dispatch_no' => 'DSP-00001', 'store_id' => $this->store->id,
            'sent_by' => 'Kamal', 'sent_at' => now()->toIso8601String(), 'notes' => 'Two boxes',
            'items' => [
                ['part_no' => 'BP-100', 'name' => 'Brake pad', 'unit' => 'set', 'cost_price' => 1200, 'selling_price' => 1800, 'quantity' => 10],
                ['part_no' => 'NEW-9', 'name' => 'Clutch cable', 'unit' => null, 'cost_price' => 450, 'selling_price' => null, 'quantity' => 4],
            ],
        ];
    }

    private function staff(string $role = 'Admin'): User
    {
        $user = tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
        $this->actingAs($user);

        return $user;
    }

    public function test_only_correctly_signed_recent_requests_are_accepted(): void
    {
        $this->signed('GET', '/api/accounts-link/stores')->assertOk()->assertJsonPath('stores.0.code', 'JMS-01');
        $this->signed('GET', '/api/accounts-link/stores', [], null, str_repeat('x', 40))->assertUnauthorized();
        $this->signed('GET', '/api/accounts-link/stores', [], time() - 600)->assertUnauthorized();
        $this->getJson('/api/accounts-link/stores')->assertUnauthorized();

        // A signature made for one request can't be reused for another.
        $ts = (string) time();
        $sig = hash_hmac('sha256', implode('|', ['accounts-stock', $ts, 'GET', 'api/accounts-link/stores', '']), self::SECRET);
        $this->withHeaders(['X-Link-Timestamp' => $ts, 'X-Link-Signature' => $sig])->postJson('/api/accounts-link/dispatches', $this->dispatchBody())->assertUnauthorized();

        config(['accounting.secret' => null]);
        $this->signed('GET', '/api/accounts-link/stores')->assertStatus(503);
        $this->assertSame(0, AccountsDispatch::count());
    }

    public function test_sent_stock_waits_until_received_and_a_repeat_send_is_ignored(): void
    {
        $body = $this->dispatchBody();
        $this->signed('POST', '/api/accounts-link/dispatches', $body)->assertCreated()->assertJsonPath('status', 'pending');
        $this->signed('POST', '/api/accounts-link/dispatches', $body)->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame(1, AccountsDispatch::count());
        $this->assertSame(0, StockLedger::count(), 'Nothing is added before someone receives it.');

        $this->signed('POST', '/api/accounts-link/dispatches', $this->dispatchBody(['store_id' => 999]))->assertUnprocessable()->assertJsonValidationErrors('store_id');
    }

    public function test_receiving_adds_stock_to_matching_products_and_creates_missing_ones(): void
    {
        $existing = Product::create(['name' => 'Brake pad (front)', 'part_no' => ' bp-100', 'item_no' => '1', 'item_code' => '4400', 'cost_price' => 1000, 'selling_price' => 2000]);
        $this->signed('POST', '/api/accounts-link/dispatches', $this->dispatchBody())->assertCreated();
        $dispatch = AccountsDispatch::sole();
        $user = $this->staff();

        $list = $this->getJson('/api/accounts-stock')->assertOk();
        $list->assertJsonPath('dispatches.data.0.items.0.match.item_code', '4400')->assertJsonPath('dispatches.data.0.items.1.match', null)->assertJsonPath('counts.pending', 1);

        $this->postJson("/api/accounts-stock/{$dispatch->id}/receive")->assertOk()->assertJsonPath('status', 'received');

        // Existing product: stock added, its prices left alone.
        $this->assertSame(10, $existing->fresh()->stock_on_hand);
        $this->assertSame('2000.00', $existing->fresh()->selling_price);
        // Missing part: added as a new product in the receiving store.
        $new = Product::where('part_no', 'NEW-9')->sole();
        $this->assertSame(['Clutch cable', 'pc', '450.00', 'accounts', $this->store->id, 4], [$new->name, $new->unit, $new->cost_price, $new->source, $new->store_id, $new->stock_on_hand]);
        $this->assertSame(2, StockLedger::where('type', 'transfer_in')->where('store_id', $this->store->id)->where('created_by', $user->id)->count());

        // Accounts is told, and it can't be received twice.
        $this->assertSame('stock.received', AccountingOutbox::sole()->event);
        $this->assertSame('received', AccountingOutbox::sole()->payload['dispatch']['status']);
        $this->postJson("/api/accounts-stock/{$dispatch->id}/receive")->assertStatus(409);
        $this->assertSame(2, StockLedger::count());
    }

    public function test_rejecting_needs_a_reason_adds_nothing_and_tells_accounts(): void
    {
        $this->signed('POST', '/api/accounts-link/dispatches', $this->dispatchBody())->assertCreated();
        $dispatch = AccountsDispatch::sole();
        $this->staff();

        $this->postJson("/api/accounts-stock/{$dispatch->id}/reject", ['reason' => ''])->assertUnprocessable();
        $this->postJson("/api/accounts-stock/{$dispatch->id}/reject", ['reason' => '2 sets missing'])->assertOk()->assertJsonPath('status', 'rejected');

        $this->assertSame(0, StockLedger::count());
        $this->assertSame(0, Product::count());
        $message = AccountingOutbox::sole();
        $this->assertSame(['stock.rejected', '2 sets missing'], [$message->event, $message->payload['dispatch']['reason']]);
        $this->postJson("/api/accounts-stock/{$dispatch->id}/receive")->assertStatus(409);
    }

    public function test_accounts_can_take_back_stock_nobody_has_received(): void
    {
        $body = $this->dispatchBody();
        $this->signed('POST', '/api/accounts-link/dispatches', $body)->assertCreated();
        $cancel = ['dispatch_no' => 'DSP-00001', 'store_id' => $this->store->id];
        $this->signed('POST', "/api/accounts-link/dispatches/{$body['uuid']}/cancel", $cancel)->assertOk()->assertJsonPath('arrived', true);
        $this->staff();
        $this->getJson('/api/accounts-stock')->assertJsonPath('dispatches.total', 0);
        $this->postJson('/api/accounts-stock/'.AccountsDispatch::sole()->id.'/receive')->assertStatus(409);

        // A send that never arrived: a late copy of it is ignored afterwards.
        $lost = $this->dispatchBody();
        $this->signed('POST', "/api/accounts-link/dispatches/{$lost['uuid']}/cancel", $cancel)->assertOk()->assertJsonPath('arrived', false);
        $this->signed('POST', '/api/accounts-link/dispatches', $lost)->assertOk()->assertJsonPath('status', 'cancelled');

        // Once received, it can't be taken back.
        $done = $this->dispatchBody();
        $this->signed('POST', '/api/accounts-link/dispatches', $done)->assertCreated();
        $this->postJson('/api/accounts-stock/'.AccountsDispatch::where('uuid', $done['uuid'])->value('id').'/receive')->assertOk();
        $this->signed('POST', "/api/accounts-link/dispatches/{$done['uuid']}/cancel", $cancel)->assertStatus(409)->assertJsonPath('status', 'received');
        $this->assertSame(0, StockLedger::where('reference_id', '<>', AccountsDispatch::where('uuid', $done['uuid'])->value('id'))->count());
    }

    public function test_accounts_can_look_up_crm_products_by_code_label_or_words(): void
    {
        $brakes = \App\Models\Category::create(['name' => 'Brakes']);
        Product::create(['name' => 'Brake pad front', 'part_no' => 'BP-100', 'item_no' => '1', 'item_code' => '4400', 'cost_price' => 1000, 'selling_price' => 2000, 'category_id' => $brakes->id, 'shelf_location' => 'A1']);
        Product::create(['name' => 'Clutch cable', 'part_no' => 'CC-9', 'item_no' => '2', 'item_code' => '4401', 'cost_price' => 400, 'selling_price' => 800]);

        $this->signed('POST', '/api/accounts-link/products/lookup', ['q' => 'bp-100'])->assertOk()
            ->assertJsonPath('exact', true)->assertJsonPath('products.0.item_code', '4400')->assertJsonPath('products.0.category', 'Brakes')->assertJsonPath('products.0.shelf_location', 'A1');
        // A scanned CRM label.
        $this->signed('POST', '/api/accounts-link/products/lookup', ['q' => 'Item Code: 4401 | Item: Clutch cable | Store: JMS-01'])->assertOk()->assertJsonPath('products.0.part_no', 'CC-9');
        $this->signed('POST', '/api/accounts-link/products/lookup', ['q' => 'clutch'])->assertOk()->assertJsonPath('exact', false)->assertJsonPath('products.0.item_code', '4401');
        $this->postJson('/api/accounts-link/products/lookup', ['q' => 'clutch'])->assertUnauthorized();
    }

    public function test_new_products_get_an_existing_category_and_brand_by_name(): void
    {
        $brakes = \App\Models\Category::create(['name' => 'Brakes']);
        $body = $this->dispatchBody();
        $body['items'][1] += ['category' => ' brakes ', 'brand' => 'Nobody makes this'];
        $this->signed('POST', '/api/accounts-link/dispatches', $body)->assertCreated();
        $this->staff();
        $this->postJson('/api/accounts-stock/'.AccountsDispatch::sole()->id.'/receive')->assertOk();

        $new = Product::where('part_no', 'NEW-9')->sole();
        $this->assertSame([$brakes->id, null], [$new->category_id, $new->brand_id]);
        $this->assertSame(1, \App\Models\Category::count(), 'No category is made up.');
    }

    public function test_only_staff_who_manage_stock_can_see_or_receive_it(): void
    {
        $this->signed('POST', '/api/accounts-link/dispatches', $this->dispatchBody())->assertCreated();
        $dispatch = AccountsDispatch::sole();

        $this->staff('Staff');
        $this->getJson('/api/accounts-stock')->assertForbidden();
        $this->postJson("/api/accounts-stock/{$dispatch->id}/receive")->assertForbidden();
        $this->assertSame('pending', $dispatch->fresh()->status);
    }
}
