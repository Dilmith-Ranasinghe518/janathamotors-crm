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

    public function test_smart_search_forgives_typos_plurals_and_trade_names(): void
    {
        $this->product('HEAD LAMP ASSY LH', '1', '81150-0D050', '101');
        $this->product('TAIL LIGHT RH', '2', null, '102');
        $this->product('BRAKE PADS FRONT', '3', '04465-52180', '103');
        $this->product('SHOCK ABSORBER FRONT', '4', null, '104');
        $this->product('FRONT BUMPER', '5', null, '105');
        $this->product('FAN BELT', '6', null, '106');
        $this->product('WHEEL BOLT', '7', null, '107');

        $this->assertSame(['HEAD LAMP ASSY LH'], $this->search('headlight left'));       // synonym + LH
        $this->assertSame(['HEAD LAMP ASSY LH'], $this->search('head lights'));           // plural + split word
        $this->assertSame(['TAIL LIGHT RH'], $this->search('taillamp'));
        $this->assertSame(['BRAKE PADS FRONT'], $this->search('brak pad'));               // typo
        $this->assertSame(['BRAKE PADS FRONT'], $this->search('break pads'));
        $this->assertSame(['SHOCK ABSORBER FRONT'], $this->search('shocker'));
        $this->assertSame(['FRONT BUMPER'], $this->search('bumbper'));
        $this->assertSame(['FAN BELT'], $this->search('belt'));                           // no "bolt" when "belt" matches
        $this->assertSame(['FRONT BUMPER'], $this->search('bumper for car'));             // unknown words ignored
        $this->assertSame(['BRAKE PADS FRONT'], $this->search('04465 52180'));            // code typed with a space
        $this->assertSame([], $this->search('zzzzqq'));
    }

    public function test_search_index_follows_renames_immediately(): void
    {
        $p = $this->product('OIL FILTER', '1', null, '201');
        $this->assertSame(['OIL FILTER'], $this->search('oil'));
        $p->update(['name' => 'FUEL FILTER']);
        $this->assertSame([], $this->search('oil'));
        $this->assertSame(['FUEL FILTER'], $this->search('fuel'));
    }

    public function test_search_keeps_other_filters_and_paginates_in_relevance_order(): void
    {
        foreach (range(1, 5) as $n) {
            $this->product("BRAKE PAD {$n}", (string) $n, null, (string) (300 + $n));
        }
        $this->product('PAD', '9', null, '399');

        $page = $this->getJson('/api/products?search=pad&per_page=2&page=1')->assertOk();
        $page->assertJsonPath('total', 6)->assertJsonPath('last_page', 3)->assertJsonPath('data.0.name', 'PAD');
        $this->assertCount(2, $page->json('data'));
        $this->assertSame(['BRAKE PAD 4', 'BRAKE PAD 5'], collect($this->getJson('/api/products?search=pad&per_page=2&page=3')->json('data'))->pluck('name')->all());
    }

    public function test_viva_and_elite_are_the_same_vehicle(): void
    {
        $this->product('BOOT STEERING RACK ELITE', '1', null, '501');
        $this->product('HEAD LAMP VIVA LH', '2', null, '502');
        $this->product('BRAKE PAD AXIA', '3', null, '503');

        // Both show; the name actually typed comes first.
        $this->assertSame(['HEAD LAMP VIVA LH', 'BOOT STEERING RACK ELITE'], $this->search('viva'));
        $this->assertSame(['BOOT STEERING RACK ELITE', 'HEAD LAMP VIVA LH'], $this->search('elite'));
        $this->assertSame(['HEAD LAMP VIVA LH'], $this->search('elite head lamp'));
    }

    public function test_vehicle_filter_treats_viva_and_elite_as_one(): void
    {
        $make = \App\Models\VehicleBrand::create(['name' => 'Perodua']);
        $viva = \App\Models\VehicleModel::create(['name' => 'Viva', 'vehicle_brand_id' => $make->id]);
        $elite = \App\Models\VehicleModel::create(['name' => 'Elite', 'vehicle_brand_id' => $make->id]);
        $axia = \App\Models\VehicleModel::create(['name' => 'Axia', 'vehicle_brand_id' => $make->id]);

        $this->product('SHOCK ABSORBER', '1', null, '601')->update(['vehicle_model_id' => $elite->id]);
        $this->product('HEAD LAMP VIVA LH', '2', null, '602');
        $this->product('BOOT STEERING RACK ELITE', '3', null, '603');
        $this->product('BRAKE PAD', '4', null, '604')->update(['vehicle_model_id' => $axia->id]);

        $names = fn ($model) => collect($this->getJson("/api/products?vehicle_model_id={$model->id}&sort=item_code")->assertOk()->json('data'))->pluck('name')->all();
        $all = ['SHOCK ABSORBER', 'HEAD LAMP VIVA LH', 'BOOT STEERING RACK ELITE'];
        $this->assertSame($all, $names($viva));
        $this->assertSame($all, $names($elite));
        $this->assertSame(['BRAKE PAD'], $names($axia));
    }
}
