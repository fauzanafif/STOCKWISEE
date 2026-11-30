<?php

namespace Tests\Feature\Purchasing;

use App\Models\Item;
use App\Models\ItemUnitConversion;
use App\Models\Ppb;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Ri;
use App\Models\Unit;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Services\Inventory\OnOrder;
use App\Services\Inventory\StockwiseNet;
use App\Services\ReceiptConversion;
use App\Services\UomConverter;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Bolts stocked in PCS, sold per KG, and 1 KG is 20 one time, 25 the next: the PI is priced per KG, the PO is ordered
 * in KG, the receipt counts the PCS that go to stock. Nothing becomes a factor of the item.
 */
class VariableUnitTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private const PHOTO = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private Item $bolt;

    private Unit $kg;

    private Unit $pcs;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['stockwise.stockwise_ledger_since' => now()->subDay()->toDateTimeString()]);
        $this->artisan('stockwise:seed-uom')->assertSuccessful();
        $this->kg = Unit::where('code', 'KG')->firstOrFail();
        $this->pcs = Unit::where('code', 'PCS')->firstOrFail();
        $this->bolt = Item::factory()->create(['code' => 'BAUT.M10', 'description' => 'Baut Stainless M10', 'unit_id' => $this->pcs->id, 'is_active' => true]);
        Warehouse::factory()->create();
    }

    // ------------------------------------------------------------------ helpers

    private function stock(?Item $item = null): float
    {
        return (float) DB::table('inventory')->where('item_id', ($item ?? $this->bolt)->id)->sum('actual_qty');
    }

    /** an approved PO of $qty in this unit, at Rp 85.000 */
    private function po(float $qty, ?Unit $unit = null, ?Item $item = null, array $line = []): PurchaseOrderItem
    {
        $po = PurchaseOrder::factory()->create(['status' => 'APPROVED', 'vendor_id' => Vendor::factory()->create(['is_active' => true])->id, 'accurate_po_id' => null]);

        return PurchaseOrderItem::create($line + ['purchase_order_id' => $po->id, 'item_id' => ($item ?? $this->bolt)->id, 'description_raw' => 'Baut', 'qty' => $qty, 'unit_id' => ($unit ?? $this->kg)->id,
            'unit_price' => 85000, 'line_total' => $qty * 85000, 'qty_received' => 0, 'line_status' => 'PENDING']);
    }

    private function receive(PurchaseOrderItem $line, array $in, array $head = [])
    {
        static $n = 0;

        return $this->postJson('/api/ri/from-po', $head + ['purchase_order_id' => $line->purchase_order_id, 'divisi' => 'NA', 'no_surat_jalan' => 'SJ-'.(++$n),
            'lines' => [$in + ['purchase_order_item_id' => $line->id, 'photos' => [self::PHOTO]]]]);
    }

    private function history(): array
    {
        return $this->getJson("/api/items/{$this->bolt->id}/conversion-history?unit=KG")->assertOk()->json('data');
    }

    // ------------------------------------------------------------------ modes

    public function test_the_mode_comes_from_the_units_unless_master_uom_says_otherwise(): void
    {
        $uom = app(UomConverter::class);
        $this->assertTrue(UomConverter::isVariable($this->kg, $this->pcs));
        $this->assertFalse(UomConverter::isVariable(Unit::where('code', 'BOX')->first(), $this->pcs));
        $this->assertSame('VARIABLE', $uom->mode($this->bolt, $this->kg));
        $this->assertSame('FIXED', $uom->mode($this->bolt, $this->pcs));
        $box = Unit::where('code', 'BOX')->first();
        $this->assertSame('UNKNOWN', $uom->mode($this->bolt, $box));
        ItemUnitConversion::create(['item_id' => $this->bolt->id, 'unit_id' => $box->id, 'ratio' => 12]);
        $this->assertSame('FIXED', $uom->mode($this->bolt, $box));
        // set for the item in Master UOM: a box whose content varies, KG that is fixed
        $this->actingAsRole('super_admin');
        $this->postJson("/api/items/{$this->bolt->id}/unit-conversions", ['unit_id' => $box->id, 'ratio' => 12, 'mode' => 'VARIABLE'])->assertCreated();
        $this->assertSame('VARIABLE', $uom->mode($this->bolt, $box));
        $this->postJson("/api/items/{$this->bolt->id}/unit-conversions", ['unit_id' => $this->kg->id, 'ratio' => 20, 'mode' => 'FIXED'])->assertCreated();
        $this->assertSame('FIXED', $uom->mode($this->bolt, $this->kg));
        $this->postJson("/api/items/{$this->bolt->id}/unit-conversions", ['unit_id' => $this->kg->id, 'ratio' => 20, 'mode' => 'SOMETIMES'])->assertStatus(422);
    }

    public function test_a_fixed_conversion_uses_its_ratio_and_a_deviation_is_counted_with_a_note(): void
    {
        $this->actingAsRole('super_admin');
        $box = Unit::where('code', 'BOX')->first();
        ItemUnitConversion::create(['item_id' => $this->bolt->id, 'unit_id' => $box->id, 'ratio' => 12, 'base_unit_id' => $this->pcs->id]);
        $line = $this->po(5, $box);
        $ri = $this->receive($line, ['qty' => 2])->assertCreated()->json('data');
        $this->assertEquals(['FIXED', 24], [$ri['conversion_mode'], $ri['stock_qty']]);
        $this->assertEquals(24, $this->stock());
        // a box that held 11: manual, only with a note
        $this->receive($line, ['qty' => 1, 'qty_counted' => 11, 'count_manually' => true])->assertStatus(422)->assertJsonValidationErrors('lines');
        $ri = $this->receive($line, ['qty' => 1, 'qty_counted' => 11, 'count_manually' => true, 'conversion_note' => '1 hilang'])->assertCreated()->json('data');
        $this->assertEquals(['MANUAL', 11, '1 hilang'], [$ri['conversion_mode'], $ri['stock_qty'], $ri['conversion_note']]);
        $this->assertEquals(35, $this->stock());
        // the master ratio is untouched
        $this->assertEquals(12, (float) ItemUnitConversion::sole()->ratio);
    }

    public function test_without_a_known_ratio_the_receipt_is_counted_manually(): void
    {
        $this->actingAsRole('super_admin');
        $line = $this->po(2, Unit::where('code', 'BOX')->first());
        $this->receive($line, ['qty' => 1])->assertStatus(422);
        $this->receive($line, ['qty' => 1, 'qty_counted' => 30])->assertStatus(422); // a note is needed
        $this->receive($line, ['qty' => 1, 'qty_counted' => 30, 'conversion_note' => 'hitung fisik'])->assertCreated()->assertJsonPath('data.conversion_mode', 'MANUAL');
        $this->assertEquals(30, $this->stock());
        $this->assertSame(0, ItemUnitConversion::count());
    }

    // ------------------------------------------------------------------ variable

    public function test_one_kg_is_20_22_and_25_pcs_in_three_receipts(): void
    {
        $this->actingAsRole('super_admin');
        $line = $this->po(3);
        $made = [];
        foreach ([20, 22, 25] as $pcs) {
            $ri = $this->receive($line, ['qty' => 1, 'qty_counted' => $pcs])->assertCreated()->json('data');
            $this->assertEquals([1, 'KG', $pcs, $pcs, 'PCS', 'VARIABLE'], [$ri['kuantitas'], $ri['satuan'], $ri['stock_qty'], $ri['unit_ratio'], $ri['base_satuan'], $ri['conversion_mode']]);
            $made[] = $ri['id'];
        }
        $this->assertEquals(67, $this->stock());
        // one ledger movement per receipt, in PCS, traceable to RI → PO line
        $moves = DB::table('stock_movements')->where('item_id', $this->bolt->id)->orderBy('id')->get();
        $this->assertEquals([20, 22, 25], $moves->pluck('qty')->map(fn ($q) => (float) $q)->all());
        $this->assertSame($made, $moves->pluck('reference_id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame([$line->id], Ri::whereIn('id', $made)->distinct()->pluck('accurate_po_item_id')->all());
        // the history of each stays, and nothing became a factor of the item
        $this->assertEquals([20, 22, 25], Ri::orderBy('id')->pluck('stock_qty')->map(fn ($q) => (float) $q)->all());
        $this->assertSame(0, ItemUnitConversion::count());
        $h = $this->history();
        $this->assertEquals([3, 22.3333, 20, 25, 25], [$h['receipts'], $h['average'], $h['min'], $h['max'], $h['latest']]);
        $this->assertEquals([20, 22, 25], array_column($h['trend'], 'ratio'));
    }

    public function test_a_count_is_required_valid_and_never_taken_from_the_history(): void
    {
        $this->actingAsRole('super_admin');
        $line = $this->po(10);
        foreach ([20, 20, 20] as $pcs) {
            $this->receive($line, ['qty' => 1, 'qty_counted' => $pcs])->assertCreated();
        }
        $before = $this->stock();
        $this->receive($line, ['qty' => 1])->assertStatus(422)->assertJsonValidationErrors('lines');
        $this->receive($line, ['qty' => 1, 'qty_counted' => 0])->assertStatus(422);
        $this->receive($line, ['qty' => 1, 'qty_counted' => -5])->assertStatus(422);
        $this->receive($line, ['qty' => 1, 'qty_counted' => 20.123])->assertStatus(422);
        $this->receive($line, ['qty' => -1, 'qty_counted' => 20])->assertStatus(422);
        $this->assertEquals($before, $this->stock());
        $this->assertEquals(3, (float) $line->fresh()->qty_received); // nothing half done
        // PCS kept whole in Master UOM: no half a bolt
        $this->pcs->update(['rounding' => 1]);
        $this->receive($line, ['qty' => 1, 'qty_counted' => 20.5])->assertStatus(422);
        // far from the history: accepted as counted, only flagged
        $ri = $this->receive($line, ['qty' => 1, 'qty_counted' => 40])->assertCreated()->json('data');
        $this->assertEquals(40, $ri['stock_qty']);
        $h = ['receipts' => 3, 'average' => 20.0, 'min' => 20.0, 'max' => 20.0, 'unit' => 'KG', 'base_unit' => 'PCS'];
        $this->assertStringContainsString('100%', ReceiptConversion::warning($h, 40));
        $this->assertNull(ReceiptConversion::warning($h, 24));
        $this->assertNull(ReceiptConversion::warning(['receipts' => 2] + $h, 40));
    }

    public function test_packages_with_different_counts_add_up(): void
    {
        $this->actingAsRole('super_admin');
        $line = $this->po(5);
        $packages = array_map(fn ($c) => ['qty' => 1, 'counted' => $c], [20, 22, 23, 21, 24]);
        $this->receive($line, ['qty' => 4, 'packages' => $packages])->assertStatus(422); // not what was received
        $this->receive($line, ['qty' => 5, 'qty_counted' => 100, 'packages' => $packages])->assertStatus(422); // not the total
        $ri = $this->receive($line, ['packages' => $packages])->assertCreated()->json('data');
        $this->assertEquals([5, 110, 22], [$ri['kuantitas'], $ri['stock_qty'], $ri['unit_ratio']]);
        $this->assertEquals(110, $this->stock());
        $this->assertEquals([20, 22, 23, 21, 24], array_column($this->getJson("/api/ri/{$ri['id']}")->assertOk()->json('data.packages'), 'counted'));
        $this->assertSame('RECEIVED', $line->fresh()->line_status);
        $this->assertEquals(5, (float) $line->fresh()->qty_received); // received in KG
    }

    public function test_the_exact_count_is_kept_when_the_ratio_does_not_divide(): void
    {
        $this->actingAsRole('super_admin');
        $this->receive($this->po(3), ['qty' => 3, 'qty_counted' => 70])->assertCreated();
        $this->assertEquals(70, $this->stock());
        $this->assertSame(70.0, (float) Ri::sole()->stock_qty);
        // what follows Accurate's quantity keeps 70 too, not 3 × 23,333333
        $this->assertSame(70.0, StockwiseNet::byItem()[$this->bolt->id]);
    }

    public function test_partial_receipts_and_a_receipt_sent_twice(): void
    {
        $this->actingAsRole('super_admin');
        $line = $this->po(5);
        $body = ['qty' => 2, 'qty_counted' => 44];
        $first = $this->receive($line, $body, ['client_key' => 'form-1'])->assertCreated()->json('data');
        $again = $this->receive($line, $body, ['client_key' => 'form-1'])->assertOk()->json('data');
        $this->assertSame($first['id'], $again['id']);
        $this->assertSame([1, 44.0, 2.0], [Ri::count(), $this->stock(), (float) $line->fresh()->qty_received]);
        $this->assertSame('PARTIAL_RECEIVED', $line->fresh()->line_status);
        // the same delivery note again is refused too
        $this->receive($line, $body, ['no_surat_jalan' => 'SJ-X'])->assertCreated();
        $this->receive($line, $body, ['no_surat_jalan' => 'SJ-X'])->assertStatus(422);
        $this->receive($line, ['qty' => 1, 'qty_counted' => 21])->assertCreated();
        $this->assertSame('RECEIVED', $line->fresh()->line_status);
        $this->receive($line, ['qty' => 1, 'qty_counted' => 21])->assertStatus(422); // received in full already
        $this->assertEquals(44 + 44 + 21, $this->stock());
    }

    public function test_two_posts_at_once_the_key_is_unique_and_the_po_is_locked(): void
    {
        $this->actingAsRole('super_admin');
        $line = $this->po(5);
        // the lock of the PO is held by another save: this one waits and gives up, nothing is posted
        $lock = \Illuminate\Support\Facades\Cache::lock('dup:ri-po:'.md5((string) $line->purchase_order_id), 60);
        $this->assertTrue($lock->get());
        \Illuminate\Support\Facades\Cache::shouldReceive('lock')->andReturn(new class
        {
            public function block($s, $cb)
            {
                throw new \Illuminate\Contracts\Cache\LockTimeoutException;
            }
        });
        $this->receive($line, ['qty' => 1, 'qty_counted' => 20])->assertStatus(500);
        $this->assertSame([0, 0.0], [Ri::count(), $this->stock()]);
        // the database itself refuses a second receipt with the key
        Ri::create(['no_ri' => 'A', 'client_key' => 'k', 'kuantitas' => 1]);
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        Ri::create(['no_ri' => 'B', 'client_key' => 'k', 'kuantitas' => 1]);
    }

    public function test_a_failed_posting_leaves_nothing_behind(): void
    {
        $this->actingAsRole('super_admin');
        $line = $this->po(5);
        $other = PurchaseOrderItem::create(['purchase_order_id' => $line->purchase_order_id, 'item_id' => Item::factory()->create(['unit_id' => $this->pcs->id])->id, 'description_raw' => 'Mur', 'qty' => 2, 'unit_id' => $this->kg->id,
            'unit_price' => 1, 'line_total' => 2, 'qty_received' => 0, 'line_status' => 'PENDING']);
        // the second line has no count: the first is not received either
        $this->postJson('/api/ri/from-po', ['purchase_order_id' => $line->purchase_order_id, 'divisi' => 'NA', 'lines' => [
            ['purchase_order_item_id' => $line->id, 'qty' => 1, 'qty_counted' => 20, 'photos' => [self::PHOTO]],
            ['purchase_order_item_id' => $other->id, 'qty' => 1, 'photos' => [self::PHOTO]],
        ]])->assertStatus(422);
        $this->assertSame([0, 0.0, 0.0, 0], [Ri::count(), $this->stock(), (float) $line->fresh()->qty_received, DB::table('stock_movements')->count()]);
    }

    public function test_a_manual_receipt_in_kg_is_counted_too(): void
    {
        $this->actingAsRole('super_admin');
        // an old estimate in the master is not used for stock
        ItemUnitConversion::create(['item_id' => $this->bolt->id, 'unit_id' => $this->kg->id, 'ratio' => 6, 'base_unit_id' => $this->pcs->id]);
        $body = ['divisi' => 'NA', 'sumber' => 'MANUAL', 'kode_barang' => 'BAUT.M10', 'deskripsi_barang' => 'Baut', 'kuantitas' => 2, 'satuan' => 'KG', 'photos' => [self::PHOTO]];
        $this->postJson('/api/ri', $body)->assertStatus(422)->assertJsonValidationErrors('satuan');
        $this->postJson('/api/ri', $body + ['qty_counted' => 45, 'client_key' => 'm1'])->assertCreated()->assertJsonPath('data.conversion_mode', 'VARIABLE');
        $this->postJson('/api/ri', $body + ['qty_counted' => 45, 'client_key' => 'm1'])->assertOk();
        $this->assertEquals(45, $this->stock());
        $this->assertEquals(6, (float) ItemUnitConversion::sole()->ratio); // not refreshed from receipts
        // in its own unit nothing changes
        $this->postJson('/api/ri', ['kuantitas' => 7, 'satuan' => 'PCS'] + $body)->assertCreated()->assertJsonPath('data.conversion_mode', 'FIXED');
        $this->assertEquals(52, $this->stock());
    }

    public function test_the_manual_form_knows_when_to_ask_for_a_count(): void
    {
        $this->actingAsRole('super_admin');
        $this->getJson('/api/ri/conversion?code=BAUT.M10&unit=kg')->assertOk()->assertJsonPath('data.mode', 'VARIABLE')->assertJsonPath('data.unit_ratio', null)->assertJsonPath('data.stock_unit', 'PCS')->assertJsonPath('data.item_id', $this->bolt->id);
        $this->getJson('/api/ri/conversion?code=BAUT.M10&unit=PCS')->assertOk()->assertJsonPath('data', null);
        $this->getJson('/api/ri/conversion?code=NONE&unit=KG')->assertOk()->assertJsonPath('data', null);
        $this->actingAsRole('karyawan');
        $this->getJson('/api/ri/conversion?code=BAUT.M10&unit=KG')->assertForbidden();
    }

    public function test_the_statistics_never_mix_units_or_other_receipts(): void
    {
        $this->actingAsRole('super_admin');
        $gr = Unit::where('code', 'GR')->first();
        $this->receive($this->po(5), ['qty' => 5, 'qty_counted' => 110])->assertCreated();
        $this->receive($this->po(1), ['qty' => 1, 'qty_counted' => 28])->assertCreated();
        $this->receive($this->po(1000, $gr), ['qty' => 1000, 'qty_counted' => 21])->assertCreated();
        Ri::create(['no_ri' => 'ACC/1', 'kode_barang' => 'BAUT.M10', 'satuan' => 'KG', 'kuantitas' => 1, 'unit_ratio' => 500]); // an Accurate mirror row
        $h = $this->history();
        // weighted: 138 PCS of 6 KG
        $this->assertEquals([2, 23, 22, 28, 28], [$h['receipts'], $h['average'], $h['min'], $h['max'], $h['latest']]);
        $this->actingAsRole('karyawan');
        $this->getJson("/api/items/{$this->bolt->id}/conversion-history?unit=KG")->assertForbidden();
    }

    public function test_only_who_may_receive_posts_and_who_did_is_kept(): void
    {
        $line = $this->po(5);
        $this->actingAsRole('purchasing');
        $this->receive($line, ['qty' => 1, 'qty_counted' => 20])->assertForbidden();
        $user = $this->actingAsRole('admin_gudang', ['name' => 'CHINDY']);
        $ri = $this->receive($line, ['qty' => 1, 'qty_counted' => 20])->assertCreated()->json('data');
        $this->assertSame('CHINDY', $this->getJson("/api/ri/{$ri['id']}")->json('data.recorded_by.name'));
        $this->assertSame($user->id, (int) DB::table('stock_movements')->value('created_by'));
        $log = DB::table('doc_audit_logs')->where(['res_type' => 'receipt', 'event' => 'CREATED'])->first();
        $this->assertStringContainsString('stock_qty', (string) $log->changes);
        // there is no way to change or delete a posted receipt
        $this->putJson("/api/ri/{$ri['id']}", ['qty_counted' => 1])->assertStatus(405);
        $this->deleteJson("/api/ri/{$ri['id']}")->assertStatus(405);
    }

    // ------------------------------------------------------------------ PI and PO

    public function test_priced_per_kg_ordered_in_kg_received_by_count(): void
    {
        $vendor = Vendor::factory()->create(['is_active' => true]);

        // PI: priced per KG, no estimate asked and no ratio kept
        $this->actingAsRole('purchasing');
        $d = $this->postJson('/api/price-list/drafts', ['item_ids' => [$this->bolt->id], 'vendor_ids' => [$vendor->id]])->json('data');
        $url = "/api/price-list/drafts/{$d['id']}";
        $shown = $this->putJson("{$url}/items/{$this->bolt->id}/unit", ['unit_id' => $this->kg->id])->assertOk()->json('data.items.0');
        $this->assertSame(['KG', 'PCS', null, true, 'VARIABLE'], [$shown['unit'], $shown['stock_unit'], $shown['ratio'], $shown['variable'], $shown['conversion']]);
        $this->putJson("{$url}/cells", ['item_id' => $this->bolt->id, 'vendor_id' => $vendor->id, 'price' => 85000])->assertOk();
        $this->postJson("{$url}/submit")->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("{$url}/approve")->assertOk();
        $this->assertNull(\App\Models\VendorPrice::sole()->unit_ratio);
        $this->assertSame(0, ItemUnitConversion::count());

        // a Purchase Request for 100 PCS
        $this->actingAsRole('super_admin');
        $this->postJson('/api/ppb', ['no_ppb' => 'PPB/KG/001', 'tgl_ppb' => now()->toDateString(), 'kode_barang' => $this->bolt->code, 'deskripsi_barang' => 'Baut M10', 'kuantitas' => 100, 'satuan' => 'PCS'])->assertCreated();
        $ppb = Ppb::where('no_ppb', 'PPB/KG/001')->sole();
        $this->actingAsRole('manager');
        $this->postJson("/api/ppb/{$ppb->id}/approval", ['action' => 'APPROVE'])->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("/api/ppb/{$ppb->id}/approval", ['action' => 'APPROVE'])->assertOk();
        $line = PurchaseOrderItem::where('approved_ppb_id', $ppb->id)->sole();

        // ordered in KG: how much is typed, never worked out from an average
        $this->actingAsRole('purchasing');
        $row = collect($this->getJson('/api/po-draft-lines?stage=SIAP')->json('data'))->firstWhere('id', $line->id);
        $this->assertSame(['KG', null, true], [$row['pi']['po_unit'], $row['pi']['po_qty'], $row['pi']['variable']]);
        $this->assertEquals([85000, 100], [$row['pi']['unit_price'], $row['pi']['need_base']]);
        $this->postJson('/api/po-draft-lines/create-po', ['line_ids' => [$line->id]])->assertStatus(422)->assertJsonValidationErrors('lines');
        $po = $this->postJson('/api/po-draft-lines/create-po', ['line_ids' => [$line->id], 'lines' => [['id' => $line->id, 'qty' => 5]]])->assertCreated()->json('data.0');
        $line->refresh();
        $this->assertEquals([5, $this->kg->id, null, 'PCS', 85000, 425000, 100], [$line->qty, $line->unit_id, $line->unit_ratio, $line->base_unit, $line->unit_price, $line->line_total, $line->requested_base_qty]);
        // the forecast is what was requested, not a made-up count
        PurchaseOrder::whereKey($po['id'])->update(['status' => 'APPROVED']);
        $this->assertEquals(100, OnOrder::approvedByItem([$this->bolt->id])[$this->bolt->id]['po']);
        $shown = $this->getJson("/api/purchase-orders/{$po['id']}")->json('data.items.0');
        $this->assertEquals([true, 100, 'KG'], [$shown['variable'], $shown['requested_base_qty'], $shown['unit']]);

        // 5 KG arrive and are 110 PCS
        $this->actingAsRole('super_admin');
        $shown = collect($this->getJson('/api/ri/po-orders')->assertOk()->json('data'))->firstWhere('id', $po['id'])['lines'][0];
        $this->assertSame(['VARIABLE', null, 'PCS'], [$shown['mode'], $shown['unit_ratio'], $shown['stock_unit']]);
        $ri = $this->receive($line, ['qty' => 5, 'qty_counted' => 110])->assertCreated()->json('data');
        $this->assertEquals([5, 'KG', 22, 110, 85000], [$ri['kuantitas'], $ri['satuan'], $ri['unit_ratio'], $ri['stock_qty'], $ri['harga_satuan']]);
        $this->assertEquals(110, $this->stock());
        $this->assertEquals(5, (float) $line->fresh()->qty_received);
        $this->assertArrayNotHasKey($this->bolt->id, OnOrder::approvedByItem([$this->bolt->id]));
        $this->assertSame(0, ItemUnitConversion::count());
    }

    public function test_prices_per_kg_and_per_pcs_are_not_compared_and_notes_say_who_and_when(): void
    {
        $this->actingAsRole('purchasing', ['name' => 'RINA']);
        [$a, $b, $c] = Vendor::factory()->count(3)->create(['is_active' => true]);
        $add = fn (Vendor $v, Unit $u, int $price, array $x = []) => $this->postJson('/api/price-list', $x + ['item_id' => $this->bolt->id, 'vendor_id' => $v->id, 'unit_id' => $u->id, 'price' => $price, 'status' => 'ACTIVE'])->assertCreated()->json('data');
        $this->assertContains('VARIABLE', array_column($this->getJson("/api/price-list/items/{$this->bolt->id}/units")->json('data.units'), 'mode'));
        $pa = $add($a, $this->kg, 85000, ['notes' => 'galvanis', 'min_qty' => 2]);
        $add($b, $this->kg, 90000);
        $row = fn () => $this->getJson('/api/price-list/matrix')->assertOk()->json('data.rows.0');
        // KG against KG compares
        $this->assertSame([true, $pa['id']], [$row()['comparable'], $row()['lowest_price_id']]);
        $cell = $row()['cells'][$a->id];
        $this->assertSame(['KG', 'PCS', 'VARIABLE', 'galvanis', 'RINA'], [$cell['unit'], $cell['stock_unit'], $cell['conversion'], $cell['note']['text'], $cell['note']['by']]);
        $this->assertNotNull($cell['note']['at']);
        $this->assertNotNull($cell['updated_at']);
        $this->assertNull($pa['unit_ratio']);
        // a price per PCS beside them: no comparison
        $add($c, $this->pcs, 4000);
        $this->assertSame([false, null], [$row()['comparable'], $row()['lowest_price_id']]);
        // the note's author follows the last change of the note
        $this->actingAsRole('purchasing', ['name' => 'DODI']);
        $this->putJson("/api/price-list/{$pa['id']}", ['vendor_id' => $a->id, 'unit_id' => $this->kg->id, 'price' => 85000, 'min_qty' => 2, 'status' => 'ACTIVE', 'notes' => 'hitam'])->assertOk();
        $this->assertSame('DODI', $row()['cells'][$a->id]['note']['by']);
    }

    public function test_the_content_the_vendor_states_in_the_pi_becomes_the_items_conversion_when_the_po_is_made(): void
    {
        $vendor = Vendor::factory()->create(['is_active' => true]);
        $this->actingAsRole('purchasing');
        $d = $this->postJson('/api/price-list/drafts', ['item_ids' => [$this->bolt->id], 'vendor_ids' => [$vendor->id]])->json('data');
        $url = "/api/price-list/drafts/{$d['id']}";
        $this->putJson("{$url}/items/{$this->bolt->id}/unit", ['unit_id' => $this->kg->id])->assertOk();
        // 1 KG → 20 PCS, as the vendor says it
        $this->putJson("{$url}/cells", ['item_id' => $this->bolt->id, 'vendor_id' => $vendor->id, 'price' => 85000, 'ratio' => 0])->assertStatus(422);
        $this->putJson("{$url}/cells", ['item_id' => $this->bolt->id, 'vendor_id' => $vendor->id, 'price' => 85000, 'ratio' => 20])->assertOk();
        $this->assertEquals(20, $this->getJson($url)->json("data.cell_ratios.{$this->bolt->id}:{$vendor->id}"));
        // changing only the price keeps it
        $this->putJson("{$url}/cells", ['item_id' => $this->bolt->id, 'vendor_id' => $vendor->id, 'price' => 86000])->assertOk();
        $this->assertEquals(20, $this->getJson($url)->json("data.cell_ratios.{$this->bolt->id}:{$vendor->id}"));
        $this->postJson("{$url}/submit")->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("{$url}/approve")->assertOk();
        $this->assertEquals(20, (float) \App\Models\VendorPrice::sole()->unit_ratio);
        $this->assertSame(0, ItemUnitConversion::count(), 'not before the PO');

        $this->actingAsRole('super_admin');
        $this->postJson('/api/ppb', ['no_ppb' => 'PPB/KG/002', 'tgl_ppb' => now()->toDateString(), 'kode_barang' => $this->bolt->code, 'deskripsi_barang' => 'Baut M10', 'kuantitas' => 100, 'satuan' => 'PCS'])->assertCreated();
        $ppb = Ppb::where('no_ppb', 'PPB/KG/002')->sole();
        $this->actingAsRole('manager');
        $this->postJson("/api/ppb/{$ppb->id}/approval", ['action' => 'APPROVE'])->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("/api/ppb/{$ppb->id}/approval", ['action' => 'APPROVE'])->assertOk();
        $line = PurchaseOrderItem::where('approved_ppb_id', $ppb->id)->sole();

        // 100 PCS at 20 a KG: 5 KG, worked out
        $this->actingAsRole('purchasing');
        $row = collect($this->getJson('/api/po-draft-lines?stage=SIAP')->json('data'))->firstWhere('id', $line->id);
        $this->assertEquals(['KG', 5, false, 20], [$row['pi']['po_unit'], $row['pi']['po_qty'], $row['pi']['variable'], $row['pi']['ratio']]);
        $po = $this->postJson('/api/po-draft-lines/create-po', ['line_ids' => [$line->id]])->assertCreated()->json('data.0');
        $this->assertEquals([5, 20], [(float) $line->fresh()->qty, (float) $line->fresh()->unit_ratio]);
        // its number: from a Purchase Request, the month before the year
        $this->assertMatchesRegularExpression('#^PO/PR/[IVX]+/\d{2}/001$#', $po['number']);

        // the item keeps it: Master UOM, from the PI and its PO; the receipt takes it as its reference
        $c = ItemUnitConversion::sole();
        $this->assertEquals([$this->kg->id, 20, 'FIXED', 'PI'], [$c->unit_id, (float) $c->ratio, $c->mode, $c->source]);
        $this->assertSame("{$d['number']} · {$po['number']}", $c->source_ref);
        $this->assertSame('FIXED', app(UomConverter::class)->mode($this->bolt->fresh(), $this->kg));
        $shown = collect($this->getJson("/api/items/{$this->bolt->id}/unit-conversions")->assertOk()->json('data.conversions'))->firstWhere('code', 'KG');
        $this->assertEquals(['PI', "{$d['number']} · {$po['number']}"], [$shown['source'], $shown['source_ref']]);
        PurchaseOrder::whereKey($po['id'])->update(['status' => 'APPROVED']);
        $this->actingAsRole('super_admin');
        $ri = $this->receive($line->fresh(), ['qty' => 5])->assertCreated()->json('data');
        $this->assertEquals(['FIXED', 100], [$ri['conversion_mode'], $ri['stock_qty']]);
    }
}
