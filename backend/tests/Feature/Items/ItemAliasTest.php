<?php

namespace Tests\Feature\Items;

use App\Models\Item;
use App\Models\Ppb;
use App\Models\Unit;
use App\Models\Vendor;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** An item goes by several names (technical, vendor, warehouse); every search finds it by any of them, in any word order. */
class ItemAliasTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private Item $bearing;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $pcs = Unit::factory()->create(['code' => 'PCS']);
        $this->bearing = Item::factory()->create(['code' => 'BRG.6204', 'description' => 'BEARING 6204 ZZ - NSK', 'unit_id' => $pcs->id, 'is_active' => true]);
        Item::factory()->create(['code' => 'KBL.001', 'description' => 'KABEL NYA 2.5 MM', 'unit_id' => $pcs->id, 'is_active' => true]);
    }

    public function test_an_item_takes_technical_vendor_and_warehouse_names_and_is_found_by_each(): void
    {
        $vendor = Vendor::factory()->create(['name' => 'PT SINAR', 'is_active' => true]);
        $this->actingAsRole('admin_gudang');
        $this->putJson("/api/items/{$this->bearing->id}/aliases", ['aliases' => [
            ['kind' => 'TEKNIS', 'name' => 'Deep Groove Ball Bearing'],
            ['kind' => 'VENDOR', 'name' => 'NSK-6204DDU', 'vendor_id' => $vendor->id],
            ['kind' => 'GUDANG', 'name' => 'Laher dinamo'],
        ]])->assertOk()->assertJsonPath('data.1.vendor', 'PT SINAR');

        // Master Barang, the pickers: by each name, words in any order
        foreach (['laher', 'dinamo laher', 'groove deep', '6204DDU', 'nsk bearing'] as $s) {
            $this->assertSame(['BRG.6204'], collect($this->getJson('/api/items?search='.urlencode($s))->assertOk()->json('data'))->pluck('code')->all(), $s);
            $this->assertSame(['BRG.6204'], collect($this->getJson('/api/items/lookup?search='.urlencode($s))->assertOk()->json('data'))->pluck('code')->all(), "lookup {$s}");
            $this->assertSame(['BRG.6204'], collect($this->getJson('/api/mrp/items?q='.urlencode($s))->assertOk()->json('data'))->pluck('code')->all(), "mrp {$s}");
        }
        $row = $this->getJson('/api/items?search=laher')->json('data.0');
        $this->assertSame(['TEKNIS', 'VENDOR', 'GUDANG'], array_column($row['names'], 'kind'));

        // the documents, kept by item code
        Ppb::create(['no_ppb' => 'PPB/A/1', 'kode_barang' => 'BRG.6204', 'deskripsi_barang' => 'BEARING 6204', 'kuantitas' => 1, 'tgl_ppb' => now()]);
        $this->getJson('/api/ppb?search=laher')->assertOk()->assertJsonPath('meta.total', 1);

        // changed and taken out: no longer found by it
        $names = $this->getJson("/api/items/{$this->bearing->id}/aliases")->json('data');
        $this->putJson("/api/items/{$this->bearing->id}/aliases", ['aliases' => [['id' => $names[0]['id'], 'kind' => 'TEKNIS', 'name' => 'Ball Bearing 6204']]])->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame([], $this->getJson('/api/items?search=laher')->json('data'));
    }

    public function test_a_name_may_belong_to_two_items_but_not_twice_to_one(): void
    {
        $this->actingAsRole('admin_gudang');
        $other = Item::where('code', 'KBL.001')->sole();
        $put = fn (Item $i, array $a) => $this->putJson("/api/items/{$i->id}/aliases", ['aliases' => $a]);
        $put($this->bearing, [['kind' => 'GUDANG', 'name' => 'barang A']])->assertOk();
        $put($other, [['kind' => 'GUDANG', 'name' => 'Barang A']])->assertOk();
        $put($other, [['kind' => 'GUDANG', 'name' => 'x'], ['kind' => 'GUDANG', 'name' => 'X ']])->assertStatus(422);
        $put($other, [['kind' => 'LAIN', 'name' => 'x']])->assertStatus(422);
        $this->assertCount(2, $this->getJson('/api/items?search=barang+a')->json('data'));
        $this->actingAsRole('purchasing');
        $put($other, [])->assertForbidden();
    }
}
