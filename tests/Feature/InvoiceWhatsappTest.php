<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\InvoiceController;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InvoiceWhatsappTest extends TestCase
{
    use RefreshDatabase;

    private function invoice(array $extra = []): int
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::getPdo()->sqliteCreateFunction('REGEXP', fn ($pattern, $value) => (int) preg_match("~{$pattern}~", (string) $value), 2);
        }
        $store = Store::create(['name' => 'Main', 'code' => 'T-01', 'location' => 'Colombo']);
        $product = Product::create(['name' => 'Door visor set', 'item_no' => '1', 'item_code' => '2268', 'cost_price' => 5000, 'selling_price' => 7500, 'store_id' => $store->id]);

        return $this->postJson('/api/invoices', [
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 7500]],
            ...$extra,
        ])->assertCreated()->json('id');
    }

    public function test_cashier_sends_bill_link_that_customer_opens_without_signing_in(): void
    {
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
        $cashier = tap(User::factory()->create(), fn ($u) => $u->assignRole('Cashier'));
        $this->actingAs($cashier);
        $id = $this->invoice(['customer_name' => 'Nimal Perera', 'customer_phone' => '077 123 4567']);

        $res = $this->postJson("/api/invoices/{$id}/whatsapp")->assertOk()->json();
        $this->assertSame('94771234567', $res['phone']);
        $this->assertStringContainsString('Hello Nimal Perera,', $res['message']);
        $this->assertStringContainsString('LKR 15,000.00', $res['message']);
        $this->assertStringContainsString($res['url'], $res['message']);
        $this->assertTrue(AuditLog::where('action', 'invoice.whatsapp')->where('description', 'like', 'Prepared WhatsApp message for invoice%')->exists());

        // The customer opens the link signed out
        $this->app['auth']->forgetGuards();
        $path = parse_url($res['url'], PHP_URL_PATH).'?'.parse_url($res['url'], PHP_URL_QUERY);
        $pdf = $this->get($path)->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringContainsString('inline', $pdf->headers->get('Content-Disposition'));

        // Changing the link (another invoice, a removed signature) or letting it expire is refused
        $this->get(str_replace("/bill/{$id}?", '/bill/'.($id + 1).'?', $path))->assertForbidden();
        $this->get("/api/bill/{$id}")->assertForbidden();
        $this->travel(InvoiceController::SHARE_LINK_DAYS + 1)->days();
        $this->get($path)->assertForbidden();
    }

    public function test_voided_invoice_cannot_be_sent_and_its_link_stops_working(): void
    {
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
        $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Admin')));
        $id = $this->invoice();

        $res = $this->postJson("/api/invoices/{$id}/whatsapp")->assertOk()->json();
        $this->assertNull($res['phone'], 'No number: WhatsApp lets the cashier pick the contact');
        $this->assertStringStartsWith('Hello,', $res['message']);

        $this->postJson("/api/invoices/{$id}/void")->assertOk();
        $this->postJson("/api/invoices/{$id}/whatsapp")->assertUnprocessable();
        $this->get(parse_url($res['url'], PHP_URL_PATH).'?'.parse_url($res['url'], PHP_URL_QUERY))->assertStatus(410);
    }

    public function test_phone_numbers_become_whatsapp_numbers(): void
    {
        $this->assertSame('94771234567', InvoiceController::whatsappNumber('0771234567'));
        $this->assertSame('94771234567', InvoiceController::whatsappNumber('+94 77 123 4567'));
        $this->assertSame('94771234567', InvoiceController::whatsappNumber('0094771234567'));
        $this->assertSame('94771234567', InvoiceController::whatsappNumber('771234567'));
        $this->assertSame('447911123456', InvoiceController::whatsappNumber('+44 7911 123456'));
        $this->assertNull(InvoiceController::whatsappNumber('12345'));
        $this->assertNull(InvoiceController::whatsappNumber(null));
    }

    public function test_links_go_through_the_public_website_when_it_is_set_up(): void
    {
        config(['bill_links.base_url' => 'https://janathamotors.com/b', 'bill_links.proxy_key' => 'k3y-for-tests']);
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
        $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Admin')));
        $id = $this->invoice(['customer_name' => 'Nimal']);

        $res = $this->postJson("/api/invoices/{$id}/whatsapp")->assertOk()->json();
        $this->assertMatchesRegularExpression('~^https://janathamotors\.com/b/[2-9A-HJKMNP-TV-Z]{10}$~', $res['url']);
        $this->assertStringNotContainsString('crm', $res['message']);
        $this->assertStringNotContainsString('localhost', $res['message']);
        $code = basename($res['url']);

        // Sending again reuses the code; the VAT bill gets its own.
        $this->assertSame($res['url'], $this->postJson("/api/invoices/{$id}/whatsapp")->json('url'));

        // Only the website's script, with the key, gets the PDF.
        $this->app['auth']->forgetGuards();
        $this->get("/api/shared-bill/{$code}")->assertNotFound();
        $this->get("/api/shared-bill/{$code}", ['X-Bill-Proxy-Key' => 'wrong'])->assertNotFound();
        $pdf = $this->get("/api/shared-bill/{$code}", ['X-Bill-Proxy-Key' => 'k3y-for-tests'])->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertSame(1, \App\Models\InvoiceShareLink::where('code', $code)->value('open_count'));
        $this->get('/api/shared-bill/ZZZZZZZZZZ', ['X-Bill-Proxy-Key' => 'k3y-for-tests'])->assertNotFound();

        // Expired, then voided.
        $this->travel(InvoiceController::SHARE_LINK_DAYS + 1)->days();
        $this->get("/api/shared-bill/{$code}", ['X-Bill-Proxy-Key' => 'k3y-for-tests'])->assertNotFound();
        $this->travelBack();
        \App\Models\Invoice::whereKey($id)->update(['status' => 'cancelled']);
        $this->get("/api/shared-bill/{$code}", ['X-Bill-Proxy-Key' => 'k3y-for-tests'])->assertStatus(410);
    }

    public function test_the_website_endpoint_is_closed_until_a_key_is_set(): void
    {
        config(['bill_links.base_url' => 'https://janathamotors.com/b', 'bill_links.proxy_key' => null]);
        $this->get('/api/shared-bill/ABCDEFGHJK', ['X-Bill-Proxy-Key' => ''])->assertNotFound();
        $this->assertFalse(InvoiceController::shortLinksEnabled());
    }

    public function test_link_validity_comes_from_settings(): void
    {
        config(['bill_links.base_url' => 'https://www.janathamotors.com/b', 'bill_links.proxy_key' => 'k']);
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
        $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Admin')));
        $id = $this->invoice();

        $this->putJson('/api/settings', ['bill_link_days' => 0])->assertUnprocessable();
        $this->putJson('/api/settings', ['bill_link_days' => 400])->assertUnprocessable();
        $this->putJson('/api/settings', ['bill_link_days' => 7])->assertOk();
        $this->assertSame('7', (string) $this->getJson('/api/settings')->json('bill_link_days'));

        $res = $this->postJson("/api/invoices/{$id}/whatsapp")->assertOk()->json();
        $this->assertSame(7, $res['link_days']);
        $this->assertStringContainsString('(This link works for 7 days.)', $res['message']);
        $code = basename($res['url']);
        $open = fn () => $this->get("/api/shared-bill/{$code}", ['X-Bill-Proxy-Key' => 'k']);

        $this->travel(6)->days();
        $open()->assertOk();
        $this->travel(2)->days();
        $open()->assertNotFound();

        // 1 day reads naturally; an empty setting goes back to 30.
        $this->putJson('/api/settings', ['bill_link_days' => 1])->assertOk();
        $this->assertStringContainsString('(This link works for 1 day.)', $this->postJson("/api/invoices/{$id}/whatsapp")->json('message'));
        $this->putJson('/api/settings', ['bill_link_days' => null])->assertOk();
        $this->assertSame(30, $this->postJson("/api/invoices/{$id}/whatsapp")->json('link_days'));
    }
}
