<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\StockInEntry;
use App\Models\StockInItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockInTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
    }

    private function as(string $role): User
    {
        $user = tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
        $this->actingAs($user);

        return $user;
    }

    public function test_manager_adds_items_and_staff_stock_in_by_scanning(): void
    {
        $this->as('Manager');
        $item = $this->postJson('/api/stock-in/items', ['name' => 'Engine oil 4L', 'unit' => 'cans', 'location' => 'Rack A'])->assertCreated()->json();
        $this->assertSame('SI-'.str_pad((string) $item['id'], 5, '0', STR_PAD_LEFT), $item['code']);
        $this->postJson('/api/stock-in/items', ['code' => strtolower($item['code']), 'name' => 'Dup', 'unit' => 'pcs'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $products = Product::count();

        $staff = $this->as('Staff');
        $link = 'https://crm.janathamotors.com/stock-in?code='.$item['code'];
        $found = $this->getJson('/api/stock-in/items/lookup?code='.urlencode($link))->assertOk()->json();
        $this->assertSame($item['id'], $found['id']);
        $this->getJson('/api/stock-in/items/lookup?code=NOPE')->assertNotFound();

        $this->postJson("/api/stock-in/items/{$item['id']}/entries", ['quantity' => 12])->assertCreated()->assertJsonPath('balance_after', 12);
        $this->postJson("/api/stock-in/items/{$item['id']}/entries", ['quantity' => 3, 'note' => 'From Lanka Lubes'])->assertCreated()->assertJsonPath('balance_after', 15);
        // Staff can only add, not correct, and cannot create or edit items
        $this->postJson("/api/stock-in/items/{$item['id']}/entries", ['quantity' => -2, 'note' => 'x'])->assertUnprocessable();
        $this->postJson("/api/stock-in/items/{$item['id']}/entries", ['quantity' => 0])->assertUnprocessable();
        $this->postJson('/api/stock-in/items', ['name' => 'X', 'unit' => 'pcs'])->assertForbidden();
        $this->assertSame(15, StockInItem::find($item['id'])->quantity);
        $this->assertSame(2, $this->getJson('/api/stock-in/entries')->json('total'));
        $this->assertSame($staff->id, StockInEntry::first()->user_id);
        $this->assertSame($products, Product::count(), 'Inventory is not touched');
        $this->assertTrue(AuditLog::where('description', 'like', 'Recorded stock in for Stock In %')->exists());

        // A manager corrects with a reason, but never below zero
        $this->as('Manager');
        $this->postJson("/api/stock-in/items/{$item['id']}/entries", ['quantity' => -5])->assertJsonValidationErrors('note');
        $this->postJson("/api/stock-in/items/{$item['id']}/entries", ['quantity' => -20, 'note' => 'Miscount'])->assertJsonValidationErrors('quantity');
        $this->postJson("/api/stock-in/items/{$item['id']}/entries", ['quantity' => -5, 'note' => 'Miscount'])->assertCreated()->assertJsonPath('balance_after', 10);
        $this->assertSame(3, $this->getJson('/api/stock-in/entries')->json('total'), 'managers see everyone\'s');
        $this->get('/api/stock-in/entries?format=csv')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');

        // An item with history is switched off, not deleted, and then takes no more stock
        $this->deleteJson("/api/stock-in/items/{$item['id']}")->assertOk();
        $this->assertFalse(StockInItem::find($item['id'])->is_active);
        $this->postJson("/api/stock-in/items/{$item['id']}/entries", ['quantity' => 1])->assertUnprocessable();
        $this->assertSame(3, StockInEntry::count());
        $empty = $this->postJson('/api/stock-in/items', ['name' => 'Unused', 'unit' => 'pcs'])->json('id');
        $this->deleteJson("/api/stock-in/items/{$empty}")->assertNoContent();
    }

    public function test_admin_can_switch_the_feature_off(): void
    {
        $item = StockInItem::create(['code' => 'A1', 'name' => 'Tyre', 'unit' => 'pcs']);
        $this->as('Manager');
        $this->postJson('/api/settings/stock-in', ['enabled' => false])->assertForbidden();
        $this->assertTrue($this->getJson('/api/me')->json('features.stock_in'));

        $this->as('Admin');
        $this->postJson('/api/settings/stock-in', ['enabled' => false])->assertOk();
        $this->getJson('/api/stock-in/items')->assertOk(); // Admins can still prepare items

        $this->as('Staff');
        $this->assertFalse($this->getJson('/api/me')->json('features.stock_in'));
        $this->getJson('/api/stock-in/items')->assertForbidden()->assertJsonPath('disabled', true);
        $this->postJson("/api/stock-in/items/{$item->id}/entries", ['quantity' => 1])->assertForbidden();

        $this->as('Admin');
        $this->postJson('/api/settings/stock-in', ['enabled' => true])->assertOk();
        $this->as('Staff');
        $this->postJson("/api/stock-in/items/{$item->id}/entries", ['quantity' => 1])->assertCreated();
    }

    public function test_roles_without_the_permission_are_kept_out(): void
    {
        $this->as('Finance Admin');
        $this->getJson('/api/stock-in/items')->assertForbidden();
    }

    public function test_entries_cannot_be_changed(): void
    {
        $item = StockInItem::create(['code' => 'A1', 'name' => 'Tyre', 'unit' => 'pcs']);
        $entry = StockInEntry::create(['stock_in_item_id' => $item->id, 'quantity' => 2, 'balance_after' => 2]);
        $this->expectException(\LogicException::class);
        $entry->update(['quantity' => 5]);
    }
}
