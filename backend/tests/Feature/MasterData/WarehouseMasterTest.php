<?php

namespace Tests\Feature\MasterData;

use App\Http\Controllers\Api\WarehouseMasterController;
use App\Models\Item;
use App\Models\Warehouse;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WarehouseMasterTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    public function test_values_expand_from_ranges_and_lists(): void
    {
        $this->assertSame(['A', 'B', 'C', '1', '2', 'KANAN'], WarehouseMasterController::expand('A-C, 1-2; KANAN, A'));
        $this->assertSame(['08', '09', '10'], WarehouseMasterController::expand('08-10'));
    }

    public function test_a_warehouse_has_its_own_levels_and_a_grid_of_locations(): void
    {
        $this->actingAsRole('admin_gudang');
        $site = Warehouse::factory()->create()->site_id;
        $w = $this->postJson('/api/master/warehouses', ['site_id' => $site, 'code' => 'GUDANG 9', 'name' => 'Gudang Sembilan'])->assertCreated()->json('data');
        $url = "/api/master/warehouses/{$w['id']}";
        $this->postJson('/api/master/warehouses', ['site_id' => $site, 'code' => 'GUDANG 9', 'name' => 'x'])->assertStatus(422);

        $levels = ['levels' => [['name' => 'Zona', 'values' => 'A-B'], ['name' => 'Rak', 'values' => '1-3'], ['name' => 'Tingkat', 'values' => '1,2']], 'separator' => '.'];
        $this->postJson("{$url}/locations/generate", $levels + ['preview' => true])->assertOk()->assertJsonPath('data.new', 12);
        $this->assertCount(0, $this->getJson($url)->json('data.locations'));
        $this->postJson("{$url}/locations/generate", $levels)->assertOk()->assertJsonPath('data.new', 12);
        // again with more racks: only the new ones
        $levels['levels'][1]['values'] = '1-4';
        $this->postJson("{$url}/locations/generate", $levels)->assertOk()->assertJsonPath('data.new', 4)->assertJsonPath('data.existing', 12);
        $show = $this->getJson($url)->assertOk()->json('data');
        $this->assertSame(['Zona', 'Rak', 'Tingkat'], $show['location_levels']);
        $this->assertCount(16, $show['locations']);
        // the order is the order of the levels; MySQL's JSON type reorders keys (PostgreSQL keeps them), so there only the values
        \Illuminate\Support\Facades\DB::getDriverName() === 'mysql' ? $this->assertEquals(['Zona' => 'A', 'Rak' => '1', 'Tingkat' => '1'], $show['locations'][0]['parts'])
            : $this->assertSame(['Zona' => 'A', 'Rak' => '1', 'Tingkat' => '1'], $show['locations'][0]['parts']);
        $this->postJson("{$url}/locations/generate", ['levels' => [['name' => 'X', 'values' => '1-5000']], 'separator' => ''])->assertStatus(422);

        // one by one too, with a capacity; edited
        $l = $this->postJson("{$url}/locations", ['code' => 'LANTAI', 'capacity' => 50, 'capacity_unit' => 'PCS'])->assertCreated()->json('data');
        $this->postJson("{$url}/locations", ['code' => 'LANTAI'])->assertStatus(422);
        $this->putJson("{$url}/locations/{$l['id']}", ['description' => 'dekat pintu'])->assertOk()->assertJsonPath('data.description', 'dekat pintu');

        // items on a location; a used one is not deleted
        $item = Item::factory()->create(['is_active' => true]);
        $this->postJson("{$url}/locations/{$l['id']}/items", ['item_ids' => [$item->id]])->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame([$w['id'], $l['id']], [$item->fresh()->default_warehouse_id, $item->fresh()->default_location_id]);
        $ids = array_column($this->getJson($url)->json('data.locations'), 'id');
        $this->postJson("{$url}/locations/bulk", ['ids' => $ids, 'action' => 'delete'])->assertOk()->assertJsonPath('data.done', 16)->assertJsonPath('data.kept', 1);
        $this->postJson("{$url}/locations/bulk", ['ids' => [$l['id']], 'action' => 'deactivate'])->assertOk();
        $this->postJson("{$url}/locations/{$l['id']}/items", ['item_ids' => [$item->id]])->assertStatus(422);
        $this->postJson("{$url}/locations/{$l['id']}/items", ['item_ids' => [$item->id], 'remove' => true])->assertOk()->assertJsonCount(0, 'data');

        $this->assertSame('GUDANG 9', $this->getJson('/api/master/warehouses?search=sembilan+gudang')->json('data.0.code'));
        $this->actingAsRole('purchasing');
        $this->getJson($url)->assertOk();
        $this->postJson("{$url}/locations", ['code' => 'Z'])->assertForbidden();
    }
}
