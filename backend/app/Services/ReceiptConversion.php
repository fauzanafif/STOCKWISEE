<?php

namespace App\Services;

use App\Models\Item;
use App\Models\Ri;
use App\Models\Unit;
use App\Support\SchemaCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What a receipt makes in stock, in the item's own unit, and what the receipts before it made.
 *
 *   FIXED     quantity × the ratio (1 BOX = 12 PCS: Master UOM / Accurate)
 *   VARIABLE  the content differs per receipt (1 KG = 20, 22, 25 PCS): the physical count, always entered
 *   MANUAL    no ratio is known, or the fixed one is not what was found: the physical count, with a note
 *
 * A count is kept on its own receipt and never becomes a factor of the item. The history is for reference only.
 */
class ReceiptConversion
{
    public const FIXED = 'FIXED';

    public const VARIABLE = 'VARIABLE';

    public const MANUAL = 'MANUAL';

    public const MAX_PACKAGES = 200;

    /** receipts a trend shows */
    private const TREND = 20;

    public function __construct(private readonly UomConverter $uom) {}

    /** Until the migration has run a receipt keeps only its ratio. */
    public static function ready(): bool
    {
        return SchemaCache::hasColumn('ri', 'stock_qty');
    }

    /** The validation rules of one received line. */
    public static function rules(string $prefix): array
    {
        return [
            // how many were counted, in the item's own unit: that is what goes to stock
            "{$prefix}qty_counted" => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            // a fixed ratio, but the content was counted and is another (needs a note)
            "{$prefix}count_manually" => ['sometimes', 'boolean'],
            "{$prefix}conversion_note" => ['nullable', 'string', 'max:255'],
            // optional: the count of each package; the line's totals are their sums
            "{$prefix}packages" => ['nullable', 'array', 'max:'.self::MAX_PACKAGES],
            "{$prefix}packages.*.qty" => ['required', 'numeric', 'gt:0', 'max:999999999'],
            "{$prefix}packages.*.counted" => ['required', 'numeric', 'min:0', 'max:999999999'],
            "{$prefix}packages.*.note" => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @param  array{qty?:mixed, qty_counted?:mixed, count_manually?:bool, conversion_note?:?string, packages?:?list<array{qty:mixed, counted:mixed, note?:?string}>}  $in
     * @param  mixed  $orderedRatio  the fixed ratio the PO line was ordered at, if any
     * @return array{qty:float, stock_qty:string, ratio:string, base_unit:?string, mode:string, note:?string, packages:list<array{qty:string, counted:string, note:?string}>}
     */
    public function resolve(?Item $item, ?Unit $unit, array $in, string $label, string $field, mixed $orderedRatio = null): array
    {
        $fail = fn (string $m) => throw ValidationException::withMessages([$field => "{$label}: {$m}"]);
        $base = $item?->unit_id ? ($item->relationLoaded('unit') && $item->unit?->getAttribute('rounding') !== null ? $item->unit : Unit::find($item->unit_id)) : null;
        $qty = UomConverter::roundDec($in['qty'] ?? 0, 2);
        $counted = isset($in['qty_counted']) && $in['qty_counted'] !== '' ? UomConverter::dec($in['qty_counted']) : null;
        $note = trim((string) ($in['conversion_note'] ?? '')) ?: null;
        $packages = [];
        foreach (array_values($in['packages'] ?? []) as $p) {
            $packages[] = ['qty' => UomConverter::roundDec($p['qty'], 4), 'counted' => UomConverter::dec($p['counted']), 'note' => trim((string) ($p['note'] ?? '')) ?: null];
        }
        $same = ! $base || ! $unit || (int) $base->id === (int) $unit->id;
        $mode = $same ? self::FIXED : $this->uom->mode($item, $unit);
        if ($packages !== [] && ! $same) {
            // the totals are what the packages add up to
            $sumQty = array_reduce($packages, fn ($s, $p) => bcadd($s, $p['qty'], 4), '0');
            $sumCount = array_reduce($packages, fn ($s, $p) => bcadd($s, $p['counted'], 8), '0');
            if (bccomp($sumQty, UomConverter::roundDec($sumQty, 2), 4) !== 0) {
                $fail('jumlah semua kemasan paling banyak 2 angka di belakang koma.');
            }
            if (bccomp($qty, '0', 2) > 0 && bccomp($qty, $sumQty, 2) !== 0) {
                $fail('jumlah kemasan '.(float) $sumQty." {$unit->code} tidak sama dengan jumlah yang diterima ".(float) $qty.'.');
            }
            if ($counted !== null && bccomp($counted, $sumCount, 2) !== 0) {
                $fail('hitungan kemasan '.(float) $sumCount." {$base->code} tidak sama dengan total hitungan ".(float) $counted.'.');
            }
            [$qty, $counted] = [UomConverter::roundDec($sumQty, 2), $sumCount];
        } else {
            $packages = [];
        }
        if (bccomp($qty, '0', 2) <= 0) {
            $fail('jumlah yang diterima harus lebih dari 0.');
        }

        // the ratio is fixed and nothing else was found
        $manual = $mode === UomConverter::UNKNOWN || ($mode === self::FIXED && ! $same && ! empty($in['count_manually']));
        if ($mode === self::FIXED && ! $manual) {
            if ($same) {
                $ratio = '1';
            } else {
                try {
                    $ratio = $orderedRatio !== null ? UomConverter::dec($orderedRatio) : $this->uom->documentRatio($item, $unit);
                } catch (ValidationException $e) {
                    $fail(collect($e->errors())->flatten()->first().' Atur di menu UOM, tab Per item.');
                }
            }
            $stock = UomConverter::baseQty($qty, $ratio);
            if (bccomp($stock, '0', 2) <= 0) {
                $fail("jumlahnya terlalu kecil untuk tercatat di stok ({$base?->code}).");
            }

            return ['qty' => (float) $qty, 'stock_qty' => $stock, 'ratio' => $ratio, 'base_unit' => UomConverter::isOne($ratio) ? null : $base?->code,
                'mode' => self::FIXED, 'note' => $note, 'packages' => []];
        }

        // counted
        if ($counted === null || bccomp($counted, '0', 2) <= 0) {
            $fail("isi jumlah {$base->code} hasil hitung untuk ".(float) $qty." {$unit->code} yang diterima.");
        }
        if (bccomp($counted, UomConverter::roundDec($counted, 2), 8) !== 0) {
            $fail('hitungan paling banyak 2 angka di belakang koma.');
        }
        if (bccomp(UomConverter::dec($base->rounding), '0', 6) > 0 && bccomp($this->uom->roundTo($base, $counted), UomConverter::roundDec($counted, 6), 6) !== 0) {
            $fail("hitungan harus kelipatan ".(float) $base->rounding." {$base->code}.");
        }
        if ($manual && $note === null) {
            $fail($mode === UomConverter::UNKNOWN ? "belum ada rasio {$unit->code} ke {$base->code}; isi catatan hitungannya." : 'hitungan berbeda dari rasio tetapnya; isi catatannya.');
        }
        $stock = UomConverter::roundDec($counted, 2);

        return ['qty' => (float) $qty, 'stock_qty' => $stock, 'ratio' => UomConverter::roundDec(bcdiv($stock, $qty, 8), 6), 'base_unit' => $base->code,
            'mode' => $manual ? self::MANUAL : self::VARIABLE, 'note' => $note, 'packages' => $packages];
    }

    /** The columns of the receipt row (what the migration added; before it, only the ratio is kept). */
    public static function columns(array $c, ?string $clientKey = null): array
    {
        $row = ['unit_ratio' => $c['ratio'], 'base_satuan' => $c['base_unit']];

        return self::ready() ? $row + ['stock_qty' => $c['stock_qty'], 'conversion_mode' => $c['mode'], 'conversion_note' => $c['note'], 'client_key' => $clientKey] : $row;
    }

    public static function savePackages(Ri $ri, array $c, ?int $userId): void
    {
        if ($c['packages'] === [] || ! self::ready()) {
            return;
        }
        DB::table('ri_package_counts')->insert(array_map(fn ($p, $i) => ['ri_id' => $ri->id, 'seq' => $i + 1, 'qty' => $p['qty'], 'counted' => $p['counted'], 'note' => $p['note'],
            'created_by' => $userId, 'created_at' => now()], $c['packages'], array_keys($c['packages'])));
    }

    /** "5 KG = 110 PCS" for the ledger's note; empty when the units are the same. */
    public static function text(array $c, ?Unit $unit): string
    {
        return $c['base_unit'] ? ' · '.$c['qty']." {$unit?->code} = ".(float) $c['stock_qty']." {$c['base_unit']}".($c['mode'] !== self::FIXED ? ' (dihitung)' : '') : '';
    }

    /** The receipt a form that is sent again already made. */
    public static function already(?string $clientKey): ?Ri
    {
        return $clientKey && self::ready() ? Ri::where('client_key', $clientKey)->first() : null;
    }

    /**
     * What earlier receipts of this item in this unit came to in the base unit (average, range, latest, trend).
     *
     * @return array{unit:string, base_unit:?string, receipts:int, average:?float, min:?float, max:?float, latest:?float, latest_at:?string,
     *               trend:list<array{ri_id:int, no_ri:?string, date:?string, qty:float, stock_qty:float, ratio:float, vendor:?string, mode:string}>}
     */
    public function history(Item $item, Unit $unit): array
    {
        $base = $item->unit_id ? Unit::find($item->unit_id) : null;
        $empty = ['unit' => $unit->code, 'base_unit' => $base?->code, 'receipts' => 0, 'average' => null, 'min' => null, 'max' => null, 'latest' => null, 'latest_at' => null, 'trend' => []];
        if (! self::ready() || ! $base || ! filled($item->code)) {
            return $empty;
        }
        $rows = DB::table('ri')->where('kode_barang', $item->code)->where('satuan', $unit->code)->where('base_satuan', $base->code)
            ->whereIn('conversion_mode', [self::VARIABLE, self::MANUAL])->whereNotNull('stock_qty')->where('kuantitas', '>', 0)->orderBy('id')
            ->get(['id', 'no_ri', 'tgl_ri', 'kuantitas', 'stock_qty', 'vendor', 'conversion_mode']);
        if ($rows->isEmpty()) {
            return $empty;
        }
        $ratio = fn ($r) => (float) UomConverter::roundDec(bcdiv(UomConverter::dec($r->stock_qty), UomConverter::dec($r->kuantitas), 8), 4);
        $ratios = $rows->map($ratio);
        $last = $rows->last();

        return [
            'unit' => $unit->code, 'base_unit' => $base->code, 'receipts' => $rows->count(),
            // everything counted over everything received: a 50 KG receipt weighs more than a 1 KG one
            'average' => (float) UomConverter::roundDec(bcdiv($rows->reduce(fn ($s, $r) => bcadd($s, UomConverter::dec($r->stock_qty), 4), '0'), $rows->reduce(fn ($s, $r) => bcadd($s, UomConverter::dec($r->kuantitas), 4), '0'), 8), 4),
            'min' => $ratios->min(), 'max' => $ratios->max(), 'latest' => $ratio($last), 'latest_at' => $last->tgl_ri ? substr((string) $last->tgl_ri, 0, 10) : null,
            'trend' => $rows->slice(-self::TREND)->values()->map(fn ($r) => ['ri_id' => (int) $r->id, 'no_ri' => $r->no_ri, 'date' => $r->tgl_ri ? substr((string) $r->tgl_ri, 0, 10) : null,
                'qty' => (float) $r->kuantitas, 'stock_qty' => (float) $r->stock_qty, 'ratio' => $ratio($r), 'vendor' => $r->vendor, 'mode' => $r->conversion_mode])->all(),
        ];
    }

    /** A warning for review when a ratio is far from the receipts before it; it changes and refuses nothing. */
    public static function warning(array $history, float $ratio): ?string
    {
        $pct = (float) config('stockwise.conversion_warn_pct', 25);
        if ($history['receipts'] < (int) config('stockwise.conversion_warn_min_receipts', 3) || ! $history['average'] || $pct <= 0) {
            return null;
        }
        $diff = ($ratio - $history['average']) / $history['average'] * 100;
        if (abs($diff) <= $pct) {
            return null;
        }
        $n = fn (float $v) => rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',');

        return $n($ratio)." {$history['base_unit']}/{$history['unit']} berbeda ".$n(abs($diff)).'% dari rata-rata '.$n($history['average'])." ({$history['receipts']} RI, ".$n($history['min']).'–'.$n($history['max']).'). Periksa lagi hitungannya.';
    }
}
