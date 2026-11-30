<?php

namespace App\Console\Commands;

use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use App\Services\PpbApprovalService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 10 approved STOCKWISE PPBs (Purchase Request) to try the purchasing flow with: numbered DUMMY/PPB-APV/...,
 * approved by Manager then Direktur, each with its "Menunggu PO" entry (DUMMY/PO-PPB/...) so its lines are in
 * the list of Approved Purchase Request Items, ready for a PO priced from the Purchase Information.
 *
 * Written straight to the tables (no notifications, no real PO number used). The lines are real master items
 * (items with a vendor price first, so the Direktur's PI pick shows), so while they exist those items count as
 * on order. --remove deletes them again, plus a PO made only of their lines; it refuses when a PO mixes them
 * with real lines or goods were received on them.
 */
class DummyApprovedPpbCommand extends Command
{
    protected $signature = 'stockwise:dummy-approved-ppb {--remove : Delete the dummy approved PPBs instead of creating them}';

    protected $description = 'Create (or --remove) 10 dummy approved PPBs (Purchase Request) waiting for a PO';

    private const PREFIX = 'DUMMY/PPB-APV/';

    private const PO_PREFIX = 'DUMMY/PO-PPB/';

    public function handle(): int
    {
        return $this->option('remove') ? $this->remove() : $this->create();
    }

    private function create(): int
    {
        if (DB::table('ppb')->where('no_ppb', 'like', self::PREFIX.'%')->exists()) {
            $this->error('Dummy approved PPBs already exist. Remove them first with --remove.');

            return self::FAILURE;
        }
        $admin = User::where('username', 'superadmin')->firstOrFail();

        // active items with a unit; those with a vendor price first (the PI pick then applies), by id for a stable pick
        $priced = DB::table('vendor_prices')->distinct()->pluck('item_id');
        $items = Item::query()->with('unit:id,code')->where('is_active', true)->whereNotNull('unit_id')
            ->orderByRaw('CASE WHEN id IN ('.($priced->map(fn ($id) => (int) $id)->implode(',') ?: '0').') THEN 0 ELSE 1 END')
            ->orderBy('id')->limit(18)->get(['id', 'code', 'description', 'unit_id']);
        if ($items->count() < 18) {
            $this->error('Not enough active items with a unit.');

            return self::FAILURE;
        }

        // divisi, days ago, needed in days, number of lines, peminta
        $rows = [
            ['GUDANG', 0, 14, 2, 'Andi'], ['MAINTENANCE', 0, 7, 1, 'Budi'], ['PRODUKSI', 1, 10, 3, 'Citra'],
            ['GUDANG', 1, 21, 1, 'Andi'], ['IT', 2, 5, 2, 'Dewi'], ['MAINTENANCE', 2, 3, 2, 'Budi'],
            ['PRODUKSI', 3, 14, 1, 'Citra'], ['GA', 3, 30, 2, 'Eka'], ['GUDANG', 4, 10, 2, 'Andi'], ['IT', 5, 7, 2, 'Dewi'],
        ];
        $qty = [5, 10, 2, 24, 6, 12, 3, 50, 8, 4, 20, 1, 15, 30, 2, 6, 10, 40];

        DB::transaction(function () use ($rows, $items, $qty, $admin) {
            $next = 0;
            foreach ($rows as $i => [$divisi, $daysAgo, $neededIn, $count, $peminta]) {
                $no = self::PREFIX.sprintf('%03d', $i + 1);
                $at = now()->subDays($daysAgo)->setTime(8, 0)->addMinutes(($i + 1) * 13);
                $lines = [];
                for ($n = 0; $n < $count; $n++, $next++) {
                    $item = $items[$next];
                    $lines[] = ['item' => $item, 'id' => DB::table('ppb')->insertGetId([
                        'no_ppb' => $no, 'tgl_ppb' => $at->toDateString(), 'tgl_diperlukan' => $at->copy()->addDays($neededIn)->toDateString(),
                        'created_by' => $admin->id, 'status' => 'OPEN', 'line_status' => 'REQUESTED', 'is_amend' => false,
                        'divisi' => $divisi, 'keterangan' => 'DUMMY: contoh PPB disetujui, boleh dihapus.',
                        'kode_barang' => $item->code, 'deskripsi_barang' => mb_substr((string) $item->description, 0, 400),
                        'kuantitas' => $qty[$next], 'satuan' => $item->unit?->code, 'unit_ratio' => 1,
                        'peminta' => "DUMMY - {$peminta}", 'created_at' => $at, 'updated_at' => $at,
                    ])];
                }
                // the approval log as the two-step STOCKWISE approval writes it
                foreach ([['DIAJUKAN', null, null, 'Sistem', 0], ['APPROVE_MANAGER', $admin->id, $admin->name, null, 30], ['APPROVE', $admin->id, $admin->name, null, 90]] as [$action, $uid, $uname, $fallback, $min]) {
                    DB::table(PpbApprovalService::TABLE)->insert([
                        'no_ppb' => $no, 'action' => $action, 'note' => $action === 'APPROVE' ? 'DUMMY' : null,
                        'user_id' => $uid, 'user_name' => $uname ?? $fallback, 'created_at' => $at->copy()->addMinutes($min),
                    ]);
                }
                // its "Menunggu PO" entry, as an approval makes it (own DUMMY number, so no real PO number is used)
                $approvedAt = $at->copy()->addMinutes(90);
                $po = PurchaseOrder::create([
                    'number' => self::PO_PREFIX.sprintf('%03d', $i + 1), 'prefix' => 'DUMMY', 'year' => (int) $approvedAt->format('y'),
                    'month' => (int) $approvedAt->format('n'), 'sequence' => $i + 1, 'date' => $approvedAt->toDateString(),
                    'vendor_id' => null, 'site_id' => $admin->site_id ?? DB::table('sites')->value('id'),
                    'status' => PpbApprovalService::WAITING, 'subtotal' => 0, 'tax' => 0, 'total' => 0,
                    'notes' => "DUMMY: dari PPB {$no} (STOCKWISE), disetujui {$admin->name}. Lengkapi vendor & harga untuk jadi PO STOCKWISE.",
                    'from_ppb_approval' => $no, 'approved_by' => $admin->id, 'approved_at' => $approvedAt, 'created_by' => $admin->id,
                ]);
                foreach ($lines as $n => ['item' => $item, 'id' => $ppbId]) {
                    $po->items()->create([
                        'approved_ppb_id' => $ppbId, 'item_id' => $item->id,
                        'description_raw' => mb_substr((string) $item->description, 0, 400),
                        'qty' => $qty[$next - $count + $n], 'unit_id' => $item->unit_id, 'unit_ratio' => 1,
                        'unit_price' => 0, 'line_total' => 0, 'qty_received' => 0, 'line_status' => PpbApprovalService::WAITING,
                    ]);
                }
            }
        });
        $this->info('Created 10 approved PPBs ('.self::PREFIX.'001-010), '.$items->count().' lines, now in the Draft PO.');

        return self::SUCCESS;
    }

    private function remove(): int
    {
        $ppbIds = DB::table('ppb')->where('no_ppb', 'like', self::PREFIX.'%')->pluck('id');
        $lines = PurchaseOrderItem::whereIn('approved_ppb_id', $ppbIds)->get(['id', 'purchase_order_id', 'qty_received']);
        $poIds = PurchaseOrder::where('number', 'like', self::PO_PREFIX.'%')->pluck('id')->merge($lines->pluck('purchase_order_id'))->unique()->values();

        // refuse when something real would go with it
        $mixed = PurchaseOrderItem::whereIn('purchase_order_id', $poIds)
            ->where(fn ($q) => $q->whereNull('approved_ppb_id')->orWhereNotIn('approved_ppb_id', $ppbIds->all() ?: [0]))
            ->with('purchaseOrder:id,number')->get()->pluck('purchaseOrder.number')->unique();
        $received = $lines->where('qty_received', '>', 0)->isNotEmpty()
            || DB::table('receiving_items')->whereIn('purchase_order_item_id', PurchaseOrderItem::whereIn('purchase_order_id', $poIds)->pluck('id'))->exists()
            || DB::table('receivings')->whereIn('purchase_order_id', $poIds)->exists();
        if ($mixed->isNotEmpty() || $received) {
            $this->error('Refused: '.($mixed->isNotEmpty() ? 'PO '.$mixed->implode(', ').' also has real lines' : 'goods were received on a dummy line').'. Handle that PO first.');

            return self::FAILURE;
        }
        $real = PurchaseOrder::whereIn('id', $poIds)->where('number', 'not like', self::PO_PREFIX.'%')->pluck('number');

        DB::transaction(function () use ($ppbIds, $poIds) {
            PurchaseOrder::whereIn('id', $poIds)->delete();   // lines, quotes, vendor columns go with it (foreign keys)
            DB::table(PpbApprovalService::TABLE)->where('no_ppb', 'like', self::PREFIX.'%')->delete();
            DB::table('ppb')->whereIn('id', $ppbIds)->delete();
        });
        $this->info("Removed {$ppbIds->count()} PPB lines and {$poIds->count()} PO entries".($real->isNotEmpty() ? ' (incl. PO made from them: '.$real->implode(', ').')' : '').'.');

        return self::SUCCESS;
    }
}
