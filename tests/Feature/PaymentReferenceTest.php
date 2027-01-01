<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PaymentReferenceTest extends TestCase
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
        config(['accounting.url' => null]);
        $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Admin')));
        $this->product = Product::create(['name' => 'Visor', 'item_no' => '1', 'item_code' => '2268', 'cost_price' => 5000, 'selling_price' => 7500]);
    }

    private function bill(array $extra = [])
    {
        return $this->postJson('/api/invoices', $extra + ['customer_name' => 'Nimal', 'paid_amount' => 7500,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 7500]]]);
    }

    public function test_bank_transfer_and_cheque_bills_need_a_reference(): void
    {
        $this->bill(['payment_mode' => 'bank_transfer'])->assertUnprocessable()->assertJsonValidationErrors('payment_reference_no');
        $this->bill(['payment_mode' => 'cheque'])->assertUnprocessable()->assertJsonValidationErrors('payment_reference_no');
        // Cash, and a bill with nothing paid yet, don't.
        $this->bill(['payment_mode' => 'cash'])->assertCreated();
        $this->bill(['payment_mode' => 'cheque', 'paid_amount' => 0])->assertCreated();
    }

    public function test_the_reference_is_saved_with_the_payment_and_printed(): void
    {
        $id = $this->bill(['payment_mode' => 'cheque', 'payment_reference_no' => ' 004512 ',
            'payment_bank_name' => 'BOC', 'payment_cheque_date' => '2027-01-15'])->assertCreated()->json('id');

        $payment = Payment::where('invoice_id', $id)->sole();
        $this->assertSame(['cheque', '004512', 'BOC', '2027-01-15'],
            [$payment->method, $payment->reference_no, $payment->bank_name, $payment->cheque_date->toDateString()]);
        $this->assertSame('Cheque No. 004512, BOC, dated 2027-01-15', $payment->referenceLabel());
        $this->getJson("/api/invoices/{$id}")->assertOk()->assertJsonPath('payments.0.reference_no', '004512');
        $pdf = $this->get("/api/invoices/{$id}/pdf")->assertOk();
        $this->assertStringContainsString('application/pdf', $pdf->headers->get('content-type'));

        // A cheque date or bank sent with a cash bill is not kept.
        $cash = $this->bill(['payment_mode' => 'cash', 'payment_reference_no' => 'X', 'payment_cheque_date' => '2027-01-15'])->json('id');
        $this->assertNull(Payment::where('invoice_id', $cash)->sole()->reference_no);
    }

    public function test_recording_a_payment_by_transfer_or_cheque_needs_a_reference(): void
    {
        $id = $this->bill(['paid_amount' => 0])->json('id');

        $this->postJson("/api/invoices/{$id}/payments", ['amount' => 2000, 'method' => 'bank_transfer'])
            ->assertUnprocessable()->assertJsonValidationErrors('reference_no');
        $this->postJson("/api/invoices/{$id}/payments", ['amount' => 2000, 'method' => 'bank_transfer', 'reference_no' => 'FT2701015523', 'bank_name' => 'Commercial Bank'])
            ->assertCreated();
        $this->postJson("/api/invoices/{$id}/payments", ['amount' => 1000, 'method' => 'cheque', 'reference_no' => '778812', 'cheque_date' => '2027-02-01'])
            ->assertCreated()->assertJsonPath('status', 'partial');

        $this->assertSame(
            [['bank_transfer', 'FT2701015523', 'Commercial Bank', null], ['cheque', '778812', null, '2027-02-01']],
            Payment::where('invoice_id', $id)->orderBy('id')->get()
                ->map(fn ($p) => [$p->method, $p->reference_no, $p->bank_name, $p->cheque_date?->toDateString()])->all()
        );
    }

    public function test_editing_a_bill_updates_its_payment_reference(): void
    {
        $id = $this->bill(['payment_mode' => 'bank_transfer', 'payment_reference_no' => 'OLD1'])->json('id');

        $edit = ['payment_mode' => 'cheque', 'paid_amount' => 7500,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 7500]]];
        $this->putJson("/api/invoices/{$id}", $edit)->assertUnprocessable()->assertJsonValidationErrors('payment_reference_no');
        $this->putJson("/api/invoices/{$id}", $edit + ['payment_reference_no' => '990011'])->assertOk();

        $payment = Payment::where('invoice_id', $id)->sole();
        $this->assertSame(['cheque', '990011'], [$payment->method, $payment->reference_no]);
    }

    public function test_a_payment_can_be_corrected_and_the_invoice_follows(): void
    {
        $customer = \App\Models\Customer::create(['name' => 'Prabath', 'phone' => '0712342341']);
        $id = $this->bill(['customer_id' => $customer->id, 'paid_amount' => 0])->json('id');
        $this->postJson("/api/invoices/{$id}/payments", ['amount' => 3000, 'method' => 'cash'])->assertCreated();
        $payment = Payment::where('invoice_id', $id)->sole();
        $url = "/api/invoices/{$id}/payments/{$payment->id}";

        // Changing it to a transfer needs the reference; more than the invoice total is refused.
        $this->putJson($url, ['amount' => 3000, 'method' => 'bank_transfer'])->assertUnprocessable()->assertJsonValidationErrors('reference_no');
        $this->putJson($url, ['amount' => 7600, 'method' => 'cash'])->assertUnprocessable()->assertJsonValidationErrors('amount');

        $this->putJson($url, ['amount' => 7500, 'method' => 'bank_transfer', 'reference_no' => 'FT1', 'bank_name' => 'HNB'])
            ->assertOk()->assertJsonPath('status', 'paid')->assertJsonPath('payments.0.reference_no', 'FT1');
        $this->assertSame(0.0, (float) $customer->fresh()->current_due);

        $this->putJson($url, ['amount' => 2500, 'method' => 'cash', 'reference_no' => 'FT1'])->assertOk()->assertJsonPath('status', 'partial');
        $payment->refresh();
        $this->assertSame(['cash', null, null], [$payment->method, $payment->reference_no, $payment->bank_name]);
        $this->assertSame(['paid_amount' => 2500.0, 'due_amount' => 5000.0], array_map('floatval', \App\Models\Invoice::find($id)->only('paid_amount', 'due_amount')));
        $this->assertSame(5000.0, (float) $customer->fresh()->current_due);

        $log = \App\Models\AuditLog::where('action', 'invoice.payment_update')->latest('id')->first();
        $this->assertEquals([7500, 2500], [$log->changes['details']['before']['amount'], $log->changes['details']['after']['amount']]);

        // A payment belongs to its own invoice only.
        $other = $this->bill(['paid_amount' => 0])->json('id');
        $this->putJson("/api/invoices/{$other}/payments/{$payment->id}", ['amount' => 100, 'method' => 'cash'])->assertNotFound();
    }
}
