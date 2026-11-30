<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Unit;
use App\Services\UomConverter;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The units an item can be ordered in: a unit of its category whose ratio for this item is not set yet is left out —
 * it used to fail the whole list (found on live data: T.011 in BOX, DOZEN not set), and with it the unit choice of
 * Sales Quotation, MO, Disassembly and Price List for that item.
 */
class UomOrderUnitsTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    public function test_a_unit_without_a_ratio_for_the_item_is_left_out_instead_of_failing_the_list(): void
    {
        $pack = DB::table('uom_categories')->insertGetId(['name' => 'Kemasan', 'created_at' => now(), 'updated_at' => now()]);
        $box = Unit::factory()->create(['code' => 'BOX', 'uom_category_id' => $pack, 'ratio' => null, 'is_active' => true]); // contents differ per item
        Unit::factory()->create(['code' => 'DOZEN', 'uom_category_id' => $pack, 'ratio' => 12, 'is_active' => true]);
        $item = Item::factory()->create(['code' => 'T.011', 'description' => 'GEROBAG', 'unit_id' => $box->id, 'is_active' => true]);

        $units = app(UomConverter::class)->orderUnits($item);
        $this->assertSame(['BOX'], array_column($units, 'code')); // DOZEN → BOX not set for this item: not offered
        $this->assertEquals(1, $units[0]['ratio']);

        $this->actingAsRole('super_admin');
        $this->getJson("/api/sales-orders/items/{$item->id}/units")->assertOk()->assertJsonPath('data.0.code', 'BOX');
        $this->getJson("/api/mrp/items/{$item->id}/units")->assertOk()->assertJsonCount(1, 'data');
    }
}
