<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ItemUnitConversion;
use App\Models\Unit;
use App\Support\SchemaCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Converts between units, in decimal strings (bcmath), never floats. An item's own conversions come first;
 * otherwise the two units must be in one category, each with a fixed ratio to its reference.
 */
class UomConverter
{
    private const SCALE = 8;

    /** A number as a decimal string, whatever the driver or a cast handed over. */
    public static function dec(mixed $v): string
    {
        if ($v === null || $v === '') {
            return '0';
        }

        return is_string($v) && is_numeric($v) && ! str_contains(strtolower($v), 'e') ? $v : number_format((float) $v, self::SCALE, '.', '');
    }

    /** Half up to $scale decimals. */
    public static function roundDec(mixed $v, int $scale = 2): string
    {
        $v = self::dec($v);
        $half = bcdiv('5', bcpow('10', (string) ($scale + 1)), $scale + 1);

        return bcadd(bccomp($v, '0', self::SCALE) < 0 ? bcsub($v, $half, self::SCALE) : bcadd($v, $half, self::SCALE), '0', $scale);
    }

    /** What $qty of a document line is in the item's own unit; stock columns keep two decimals. */
    public static function baseQty(mixed $qty, mixed $ratio): string
    {
        return self::roundDec(bcmul(self::dec($qty), self::dec($ratio ?? '1'), self::SCALE), 2);
    }

    public static function isOne(mixed $ratio): bool
    {
        return bccomp(self::dec($ratio ?? '1'), '1', 6) === 0;
    }

    /**
     * What is set for this item, keyed by unit code: Accurate's (UNIT2/RATIO2, UNIT3/RATIO3, read only:
     * 1 UNIT2 = RATIO2 UNIT1) over the ones entered here.
     *
     * @return Collection<string, array{id:?int, unit_id:?int, code:string, ratio:float, ratio_decimal:string, source:string}>
     */
    public function itemConversions(Item $item, bool $withStale = false): Collection
    {
        $units = Unit::pluck('id', 'code');
        // a ratio set against another base unit than the item's of today is not used until it is reviewed
        $tracked = SchemaCache::hasColumn('item_unit_conversions', 'base_unit_id');
        // callers may have loaded only id and code: the item's unit is then read here
        $itemUnit = ! $tracked ? null : (array_key_exists('unit_id', $item->getAttributes()) ? $item->unit_id : Item::whereKey($item->id)->value('unit_id'));
        $out = ItemUnitConversion::with($tracked ? ['unit:id,code', 'baseUnit:id,code'] : ['unit:id,code'])->where('item_id', $item->id)->get()
            ->filter(fn ($c) => $withStale || ! ($tracked && $c->isStale($itemUnit)))
            ->mapWithKeys(fn ($c) => [$c->unit->code => ['id' => $c->id, 'unit_id' => $c->unit_id, 'code' => $c->unit->code, 'ratio' => (float) $c->ratio, 'ratio_decimal' => self::dec($c->ratio), 'source' => ($c->source ?? null) === 'PI' ? 'PI' : 'MANUAL', 'source_ref' => $c->source_ref ?? null]
                + ($withStale ? ['needs_review' => $tracked && $c->isStale($itemUnit), 'set_against' => $tracked ? $c->baseUnit?->code : null] : [])]);
        if (filled($item->code) && Schema::hasTable('accurate_item')) {
            $row = DB::table('accurate_item')->where('ITEMNO', $item->code)->first();
            foreach ([['UNIT2', 'RATIO2'], ['UNIT3', 'RATIO3']] as [$u, $r]) {
                $code = mb_strtoupper(trim((string) ($row->{$u} ?? '')));
                if ($code !== '' && bccomp(self::dec($row->{$r} ?? 0), '0', 6) > 0) {
                    $out[$code] = ['id' => null, 'unit_id' => $units[$code] ?? null, 'code' => $code, 'ratio' => (float) $row->{$r}, 'ratio_decimal' => self::dec($row->{$r}), 'source' => 'ACCURATE'];
                }
            }
        }

        return collect($out);
    }

    /** "AUT.0126 (BAUT RODA BELAKANG KANAN …)" — callers may have loaded only some of its fields */
    private static function itemLabel(Item $item): array
    {
        $has = $item->getAttributes();
        $code = ($has['code'] ?? null) ?? Item::whereKey($item->id)->value('code') ?? "#{$item->id}";
        $name = ($has['description'] ?? null) ?? Item::whereKey($item->id)->value('description');
        $name = $name ? mb_strimwidth((string) $name, 0, 60, '…') : null;

        return ['code' => $code, 'label' => $name ? "{$code} ({$name})" : $code];
    }

    /** How many of $to one $from makes, as a decimal string. */
    public function factor(Unit $from, Unit $to, ?Item $item = null): string
    {
        if ($from->id === $to->id) {
            return '1';
        }
        if ($item) {
            $base = $item->unit;
            $own = $this->itemConversions($item);
            $a = $this->toItemUnit($from, $base, $own);
            $b = $this->toItemUnit($to, $base, $own);
            if ($a !== null && $b !== null) {
                return bcdiv($a, $b, self::SCALE);
            }
        }
        // which item, by its code and name, and where its ratio is set: never just "this item"
        $named = $item ? self::itemLabel($item) : null;
        // as the Per item form asks it: 1 <the other unit> = how many of the item's own unit
        $own = $item && (int) $item->unit_id === (int) $from->id ? $from : $to;
        $other = $own->id === $from->id ? $to : $from;
        $fix = $named ? " Atur di menu UOM › Per item › {$named['code']}: 1 {$other->code} = berapa {$own->code}." : '';
        if (! $from->uom_category_id || $from->uom_category_id !== $to->uom_category_id) {
            throw ValidationException::withMessages(['to' => "{$from->code} dan {$to->code} beda kategori, jadi tidak bisa dikonversi".($named ? " untuk {$named['label']}.{$fix}" : '. Pilih barangnya kalau rasionya ditetapkan per barang.')]);
        }
        if ($from->ratio === null || $to->ratio === null) {
            $varies = $from->ratio === null ? $from->code : $to->code;
            throw ValidationException::withMessages(['to' => "Isi {$varies} berbeda per barang. ".($named ? "Rasio {$from->code} → {$to->code} untuk {$named['label']} belum ditetapkan.{$fix}" : 'Pilih barangnya.')]);
        }

        return self::ratioBetween($from, $to);
    }

    /**
     * How many references one unit is, as an exact fraction [numerator, denominator]: a Smaller unit typed as
     * "60 in one reference" is 1/60, not 0.016667 (which made 59.9988 MIN per HOUR).
     *
     * @return array{0:string, 1:string}
     */
    public static function fraction(Unit $unit): array
    {
        if ($unit->is_reference) {
            return ['1', '1'];
        }
        $factor = $unit->getAttribute('factor');
        if ($factor !== null && bccomp(self::dec($factor), '0', 12) > 0 && $unit->ratio !== null) {
            return bccomp(self::dec($unit->ratio), '1', 12) < 0 ? ['1', self::dec($factor)] : [self::dec($factor), '1'];
        }

        return [self::dec($unit->ratio ?? '1'), '1'];
    }

    /** One $from in $to, both fixed units of one category. */
    public static function ratioBetween(Unit $from, Unit $to): string
    {
        [$fn, $fd] = self::fraction($from);
        [$tn, $td] = self::fraction($to);

        return bcdiv(bcmul($fn, $td, self::SCALE), bcmul($fd, $tn, self::SCALE), self::SCALE);
    }

    /**
     * Can an item have its own ratio between these two units? A pack (a unit whose size varies per item: BOX,
     * SET, ROL…) or a count (PCS) against anything is fine (1 ROL = 100 MTR of this cable); two different
     * measures (KG and LTR, MTR and KG) are not, without a rule of their own.
     */
    public static function perItemAllowed(Unit $alt, Unit $base): bool
    {
        if (! $alt->uom_category_id || ! $base->uom_category_id || $alt->uom_category_id === $base->uom_category_id) {
            return true;
        }
        if ($alt->ratio === null || $base->ratio === null) {
            return true;
        }
        $count = Unit::where('code', 'PCS')->value('uom_category_id');

        return (int) $alt->uom_category_id === (int) $count || (int) $base->uom_category_id === (int) $count;
    }

    /**
     * Is the content between these two units not fixed? A measure (KG, LTR, MTR: a fixed ratio in its own
     * category) against a count (PCS): 1 KG of bolts is 5 one time, 7 the next, so the receipt counts the real
     * number and nothing is kept as a factor. A pack (BOX, ROL: varies per item, fixed for one) is not.
     */
    public static function isVariable(?Unit $a, ?Unit $b): bool
    {
        if (! $a || ! $b || (int) $a->id === (int) $b->id) {
            return false;
        }
        $count = Unit::where('code', 'PCS')->value('uom_category_id');
        if (! $count) {
            return false;
        }
        // a count is a fixed unit of the PCS category (PCS, LUSIN); a pack in it (ROL, BOX: no ratio) is not
        $isCount = fn (Unit $u) => (int) $u->uom_category_id === (int) $count && $u->ratio !== null;
        $isMeasure = fn (Unit $u) => $u->uom_category_id && ! $isCount($u) && $u->ratio !== null;

        return ($isCount($a) && $isMeasure($b)) || ($isMeasure($a) && $isCount($b));
    }

    public const FIXED = 'FIXED';

    public const VARIABLE = 'VARIABLE';

    /** no ratio is known between the two units for this item */
    public const UNKNOWN = 'UNKNOWN';

    /**
     * How a purchase unit of an item becomes its own unit: FIXED (a ratio), VARIABLE (counted at every receipt) or
     * UNKNOWN. What Master UOM says for the item goes first; otherwise the kind of the two units decides.
     */
    public function mode(?Item $item, ?Unit $unit): string
    {
        if (! $item || ! $unit || ! $item->unit_id || (int) $item->unit_id === (int) $unit->id) {
            return self::FIXED;
        }
        if (SchemaCache::hasColumn('item_unit_conversions', 'mode')) {
            $set = ItemUnitConversion::where(['item_id' => $item->id, 'unit_id' => $unit->id])->first();
            if ($set?->mode && ! $set->isStale((int) $item->unit_id)) {
                return $set->mode;
            }
        }
        $base = Unit::find($item->unit_id);
        // callers may have loaded only id and code of the unit
        $unit = array_key_exists('uom_category_id', $unit->getAttributes()) && array_key_exists('ratio', $unit->getAttributes()) ? $unit : Unit::find($unit->id);
        if (self::isVariable($unit, $base)) {
            return self::VARIABLE;
        }
        try {
            $this->documentRatio($item, $unit);

            return self::FIXED;
        } catch (ValidationException) {
            return self::UNKNOWN;
        }
    }

    /**
     * What a PO line keeps of the unit it is ordered in: [ratio, the item's own unit]. A unit whose content varies has
     * no ratio (the receipt counts); a fixed one its ratio now (refused when there is none).
     *
     * @return array{0:?string, 1:?string}
     */
    public function orderRatio(?Item $item, ?Unit $unit): array
    {
        if ($item && $unit && $this->mode($item, $unit) === self::VARIABLE) {
            return [null, Unit::whereKey($item->unit_id)->value('code')];
        }
        $ratio = $this->documentRatio($item, $unit);

        return [$ratio, self::isOne($ratio) ? null : $item?->unit?->code];
    }

    /**
     * The units a vendor may sell this item in: the ones with a ratio (orderUnits) and the ones whose content varies
     * (KG for an item kept in PCS), which have none.
     *
     * @return list<array{unit_id:int, code:string, ratio:?float, mode:string}>
     */
    public function purchaseUnits(Item $item): array
    {
        $base = $item->unit_id ? Unit::find($item->unit_id) : null;
        if (! $base) {
            return [];
        }
        $units = collect($this->orderUnits($item))->map(function ($u) use ($item) {
            $mode = $this->mode($item, Unit::find($u['unit_id']));

            return ['ratio' => $mode === self::VARIABLE ? null : $u['ratio'], 'mode' => $mode] + $u;
        })->keyBy('unit_id');
        // time is no way to buy goods
        $time = DB::table('uom_categories')->whereRaw('LOWER(name) = ?', ['time'])->value('id');
        foreach (Unit::where('is_active', true)->whereNotIn('id', $units->keys())->get() as $u) {
            if (self::isVariable($u, $base) && (int) $u->uom_category_id !== (int) $time) {
                $units[$u->id] = ['unit_id' => $u->id, 'code' => $u->code, 'ratio' => null, 'mode' => self::VARIABLE];
            }
        }

        return $units->sortBy('code')->values()->all();
    }

    /** How many of the item's own unit one of this document unit is; 1 when there is nothing to convert. */
    public function documentRatio(?Item $item, ?Unit $unit): string
    {
        if (! $item || ! $unit || ! $item->unit_id || (int) $item->unit_id === (int) $unit->id) {
            return '1';
        }
        $item->setRelation('unit', Unit::find($item->unit_id)); // whole: callers may have loaded only id and code

        return self::roundDec($this->factor($unit, $item->unit, $item), 6);
    }

    /**
     * What a document line stores for a unit written as text: the ratio frozen at this moment and the item's
     * own unit. `known` is false when the text is no unit of the master, or the item has none: nothing is
     * guessed, the quantity counts as it is and the line is marked for mapping.
     *
     * @return array{unit_ratio:string, base_satuan:?string, known:bool}
     */
    public function snapshot(?Item $item, ?string $unitText, string $label, string $field): array
    {
        $code = mb_strtoupper(trim((string) $unitText));
        // as written: PACK is the master's PCK ("Pack")
        $unit = Unit::fromText($code);
        if (! $item || ! $item->unit_id || ! $unit) {
            return ['unit_ratio' => '1', 'base_satuan' => null, 'known' => $code === '' && (bool) $item?->unit_id];
        }
        try {
            $ratio = $this->documentRatio($item, $unit);
        } catch (ValidationException $e) {
            $why = (string) collect($e->errors())->flatten()->first();
            throw ValidationException::withMessages([$field => "{$label}: {$why}".(str_contains($why, 'Atur di menu UOM') ? '' : ' Atur di menu UOM, tab Per item.')]);
        }

        return ['unit_ratio' => $ratio, 'base_satuan' => (int) $item->unit_id !== (int) $unit->id ? $item->unit?->code : null, 'known' => true];
    }

    /**
     * The units this item can be ordered in, each with how many of its own unit it is: its own unit,
     * the ones set for the item, and the fixed ones of its category.
     *
     * @return list<array{unit_id:int, code:string, ratio:float}>
     */
    public function orderUnits(Item $item): array
    {
        $base = $item->unit_id ? Unit::find($item->unit_id) : null;
        if (! $base) {
            return [];
        }
        $item->setRelation('unit', $base);
        $units = Unit::where('is_active', true)->where(fn ($q) => $q->where('id', $base->id)
            ->orWhereIn('code', $this->itemConversions($item)->keys()->all())
            ->orWhere(fn ($c) => $c->whereNotNull('ratio')->whereNotNull('uom_category_id')->where('uom_category_id', $base->uom_category_id ?? 0)))->orderBy('code')->get();

        // a unit whose ratio for this item is not set yet (e.g. BOX, its contents differ per item) cannot be used for it:
        // left out, instead of failing the whole list (and with it the unit choice of every form for this item)
        $out = [];
        foreach ($units as $u) {
            try {
                $out[] = ['unit_id' => $u->id, 'code' => $u->code, 'ratio' => (float) $this->documentRatio($item, $u)];
            } catch (\Illuminate\Validation\ValidationException) {
                continue;
            }
        }

        return $out;
    }

    /** A quantity in this unit, on a multiple of the unit's rounding (halves go up). */
    public function roundTo(Unit $unit, mixed $qty): string
    {
        $step = bccomp(self::dec($unit->rounding), '0', 6) > 0 ? self::dec($unit->rounding) : '0.01';
        $steps = self::roundDec(bcdiv(self::dec($qty), $step, self::SCALE), 0);

        return self::roundDec(bcmul($steps, $step, self::SCALE), 6);
    }

    private function toItemUnit(Unit $unit, ?Unit $base, Collection $own): ?string
    {
        if ($base && $unit->id === $base->id) {
            return '1';
        }
        if (isset($own[$unit->code])) {
            return $own[$unit->code]['ratio_decimal'];
        }
        if ($base && $base->uom_category_id && $unit->uom_category_id === $base->uom_category_id && $unit->ratio !== null && $base->ratio !== null) {
            return self::ratioBetween($unit, $base);
        }

        return null;
    }
}
