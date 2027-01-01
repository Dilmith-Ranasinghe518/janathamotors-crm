<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeliveryNoteDetailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_view_edit_and_reset_delivery_note_details(): void
    {
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
        $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Cashier')));

        $customer = Customer::create(['name' => 'Kandy Motors', 'phone' => '0771234567', 'address' => '12 Main St, Kandy']);
        $invoice = Invoice::create(['invoice_no' => 'JM-T-1', 'customer_id' => $customer->id, 'customer_name' => 'Kandy Motors',
            'subtotal' => 1000, 'discount' => 0, 'tax' => 0, 'total' => 1000, 'paid_amount' => 1000, 'due_amount' => 0, 'status' => 'paid']);
        $url = "/api/invoices/{$invoice->id}/delivery-details";

        // Filled from the invoice / customer
        $this->getJson($url)->assertOk()->assertJson([
            'name' => 'Kandy Motors', 'address' => '12 Main St, Kandy', 'phone' => '0771234567', 'via' => null, 'edited' => false,
        ]);

        // Edit for this delivery only: the invoice and customer keep their details
        $this->putJson($url, ['name' => 'Kandy Motors', 'address' => 'Warehouse 3, Peradeniya Rd, Kandy', 'phone' => '0771234567', 'via' => 'Domex (TRK99)'])
            ->assertOk()->assertJson(['address' => 'Warehouse 3, Peradeniya Rd, Kandy', 'via' => 'Domex (TRK99)', 'edited' => true])
            ->assertJsonPath('defaults.address', '12 Main St, Kandy');
        $invoice->refresh();
        $this->assertSame([null, 'Warehouse 3, Peradeniya Rd, Kandy', null, 'Domex (TRK99)'],
            [$invoice->delivery_name, $invoice->delivery_address, $invoice->delivery_phone, $invoice->delivery_via]);   // unchanged values aren't stored
        $this->assertSame('12 Main St, Kandy', $customer->fresh()->address);

        // The PDF uses the edited details
        $this->get("/api/invoices/{$invoice->id}/delivery-note")->assertOk()->assertHeader('content-type', 'application/pdf');

        // Back to the invoice's details
        $this->putJson($url, ['name' => 'Kandy Motors', 'address' => '12 Main St, Kandy', 'phone' => '0771234567', 'via' => ''])
            ->assertOk()->assertJson(['address' => '12 Main St, Kandy', 'edited' => false]);

        // Nothing to deliver to: the PDF explains what's missing
        $this->putJson($url, ['name' => '', 'address' => '', 'phone' => '', 'via' => '']);
        $invoice->update(['customer_id' => null, 'customer_name' => null]);
        $this->getJson("/api/invoices/{$invoice->id}/delivery-note")->assertStatus(422);
    }
}
