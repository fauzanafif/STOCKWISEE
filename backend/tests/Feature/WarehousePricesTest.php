<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReturn;
use App\Models\Ri;
use App\Models\SalesOrder;
use App\Models\Unit;
use App\Models\UserActivityLog;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Support\Prices;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The warehouse handles goods, not prices: no answer of the server tells it what anything costs. */
class WarehousePricesTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private const PHOTO = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    /** an amount nothing else in an answer looks like */
    private const PRICE = 918273;

    private PurchaseOrderItem $line;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['stockwise.stockwise_ledger_since' => now()->subDay()->toDateTimeString()]);
        $pcs = Unit::factory()->create(['code' => 'PCS']);
        Warehouse::factory()->create();
        $this->item = Item::factory()->create(['code' => 'PRC.1', 'unit_id' => $pcs->id, 'is_active' => true]);
        $po = PurchaseOrder::factory()->create(['number' => 'PO/HARGA/1', 'status' => 'DIBELI', 'accurate_po_id' => null, 'vendor_id' => Vendor::factory()->create()->id]);
        $this->line = PurchaseOrderItem::create(['purchase_order_id' => $po->id, 'item_id' => $this->item->id, 'description_raw' => 'BARANG', 'qty' => 5, 'unit_id' => $pcs->id, 'unit_price' => self::PRICE, 'line_total' => self::PRICE * 5, 'line_status' => 'PENDING']);
    }

    private function noPrice(string $url): void
    {
        $body = $this->get($url, ['Accept' => 'application/json'])->assertOk()->getContent();
        $this->assertStringNotContainsString((string) self::PRICE, $body, $url);
        $this->assertStringNotContainsString((string) (self::PRICE * 2), $body, $url);
    }

    public function test_receipts_are_made_and_read_without_prices_and_still_keep_the_po_price(): void
    {
        $this->actingAsRole('admin_gudang');
        $this->noPrice('/api/ri/po-orders');
        $this->noPrice('/api/ri/po-lines');
        $ri = $this->postJson('/api/ri/from-po', ['purchase_order_id' => $this->line->purchase_order_id, 'divisi' => 'NA',
            'lines' => [['purchase_order_item_id' => $this->line->id, 'qty' => 2, 'photos' => [self::PHOTO]]]])->assertCreated();
        $this->assertStringNotContainsString((string) self::PRICE, $ri->getContent());
        // kept for who may see it
        $this->assertEquals(self::PRICE, Ri::sole()->harga_satuan);
        // a price sent by the warehouse is not taken
        $this->postJson('/api/ri', ['divisi' => 'NA', 'sumber' => 'MANUAL', 'kode_barang' => 'PRC.1', 'deskripsi_barang' => 'X', 'kuantitas' => 1, 'satuan' => 'PCS', 'harga_satuan' => 777, 'photos' => [self::PHOTO]])->assertCreated();
        $this->assertNull(Ri::orderByDesc('id')->first()->harga_satuan);

        $id = Ri::orderBy('id')->value('id');
        foreach (['/api/ri', "/api/ri/{$id}", '/api/module-stats/ri'] as $url) {
            $this->noPrice($url);
        }
        $this->assertNotContains('value', array_column($this->getJson('/api/module-stats/ri')->assertOk()->json('data.kpis'), 'key'));
        $csv = $this->get('/api/export/ri?format=csv')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('Harga', $csv);

        $this->actingAsRole('purchasing');
        $this->assertEquals(self::PRICE, $this->getJson("/api/ri/{$id}")->assertOk()->json('data.harga_satuan'));
        $this->assertContains('value', array_column($this->getJson('/api/module-stats/ri')->json('data.kpis'), 'key'));
        $this->assertStringContainsString('Harga', $this->get('/api/export/ri?format=csv')->streamedContent());
    }

    public function test_returns_purchase_orders_and_prices_are_closed_to_the_warehouse(): void
    {
        $ri = Ri::create(['no_ri' => 'RI/HARGA/1', 'tgl_ri' => now(), 'kode_barang' => 'PRC.1', 'deskripsi_barang' => 'BARANG', 'kuantitas' => 2, 'satuan' => 'PCS', 'harga_satuan' => self::PRICE]);
        $ret = PurchaseReturn::create(['number' => 'RTR/1', 'no_ri' => 'RI/HARGA/1', 'tgl_retur' => now(), 'reason' => 'rusak', 'status' => 'DIBUAT', 'resolution' => PurchaseReturn::RESOLUTIONS[0]]);
        $ret->lines()->create(['ri_id' => $ri->id, 'kode_barang' => 'PRC.1', 'deskripsi_barang' => 'BARANG', 'qty' => 2, 'satuan' => 'PCS', 'harga_satuan' => self::PRICE, 'ri_qty' => 2]);

        $this->actingAsRole('admin_gudang');
        foreach (['/api/purchase-returns', "/api/purchase-returns/{$ret->id}", '/api/purchase-returns/ri-lines?no_ri='.urlencode('RI/HARGA/1')] as $url) {
            $this->noPrice($url);
        }
        $this->getJson("/api/purchase-orders/{$this->line->purchase_order_id}")->assertForbidden();
        $this->getJson('/api/po-draft-lines')->assertForbidden();
        $this->getJson('/api/price-list')->assertForbidden();

        $this->actingAsRole('purchasing');
        $this->assertEquals(self::PRICE, $this->getJson("/api/purchase-returns/{$ret->id}")->assertOk()->json('data.lines.0.harga_satuan'));
    }

    public function test_a_sales_order_shows_the_warehouse_what_to_ship_not_what_it_costs(): void
    {
        $customer = Customer::create(['name' => 'PT PELANGGAN', 'is_active' => true]);
        $sales = $this->actingAsRole('sales');
        // a legacy order (made by hand, before quotations), its price changed while a draft
        $service = app(\App\Services\SalesOrderService::class);
        $made = $service->create($sales, ['customer_id' => $customer->id, 'order_date' => now()->toDateString(), 'ppn_rate' => 11, 'payment_terms' => 'TEMPO-30',
            'lines' => [['item_id' => $this->item->id, 'qty' => 2, 'price' => self::PRICE]]]);
        $this->putJson("/api/sales-orders/{$made->id}", ['customer_id' => $customer->id, 'order_date' => now()->toDateString(), 'ppn_rate' => 11, 'payment_terms' => 'TEMPO-30', 'delivery_method' => 'DELIVERY',
            'lines' => [['item_id' => $this->item->id, 'qty' => 2, 'price' => self::PRICE * 2]]])->assertOk();
        $o = ['id' => $made->id];

        $this->actingAsRole('admin_gudang');
        $this->noPrice('/api/sales-orders');
        $this->noPrice("/api/sales-orders/{$o['id']}");
        $show = $this->getJson("/api/sales-orders/{$o['id']}")->json('data');
        $this->assertEquals([null, null, null, 2, 'PT PELANGGAN'], [$show['total'], $show['payment_terms'], $show['lines'][0]['price'], $show['lines'][0]['qty'], $show['customer_name']]);
        $this->assertStringNotContainsString('Rp', json_encode($show['activity']));

        $this->actingAs($sales);
        $this->assertNotNull($this->getJson("/api/sales-orders/{$o['id']}")->json('data.total'));
        foreach (['manager', 'direktur'] as $approver) {
            $this->actingAsRole($approver);
            $this->assertNotNull($this->getJson("/api/sales-orders/{$o['id']}")->json('data.total'), $approver);
        }
        $this->assertSame(1, SalesOrder::count());
    }

    public function test_the_user_log_keeps_prices_out_of_the_warehouse(): void
    {
        UserActivityLog::create(['event' => 'UPDATE', 'module' => 'PO', 'description' => 'x', 'created_at' => now(),
            'details' => ['input' => ['qty' => 3, 'vendor_id' => 1, 'lines' => [['id' => 1, 'unit_price' => self::PRICE, 'harga' => self::PRICE]]]]]);
        $this->actingAsRole('admin_gudang');
        $this->noPrice('/api/activity-logs');
        $this->assertTrue(Prices::isMoney('line.2.unit_price'));
        $this->assertFalse(Prices::isMoney('qty_received'));
        $this->actingAsRole('direktur');
        $this->assertStringContainsString((string) self::PRICE, $this->getJson('/api/activity-logs')->assertOk()->getContent());
    }
}
