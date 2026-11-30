<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\Site;
use App\Models\Warehouse;
use App\Models\WarehouseLocation;
use App\Support\LooseSearch;
use App\Support\SchemaCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Master Warehouse: the warehouses and their locations (racks). Each warehouse names its own levels — one, or as many
 * as five (Zone / Rack / Row / Column / Bin) — and locations are made one by one or a whole grid at once. A location
 * in use (by an item or a stock opname) is switched off, not deleted.
 */
class WarehouseMasterController extends Controller
{
    private const MAX_LEVELS = 5;

    /** locations made in one go */
    private const MAX_MADE = 2000;

    public function __construct()
    {
        abort_unless(SchemaCache::hasColumn('warehouses', 'location_levels'), 503, 'Migrasi Master Warehouse belum dijalankan.');
    }

    // ------------------------------------------------------------------ warehouses

    /** GET /master/warehouses */
    public function index(Request $request): JsonResponse
    {
        $q = Warehouse::query()->with('site:id,code,name')->withCount(['locations', 'locations as active_locations_count' => fn ($w) => $w->where('is_active', true)])->orderBy('code');
        foreach (LooseSearch::words($request->string('search')->value()) as $w) {
            $q->where(fn ($x) => $x->where('code', 'like', "%{$w}%")->orWhere('name', 'like', "%{$w}%")->orWhere('address', 'like', "%{$w}%")
                ->orWhereHas('locations', fn ($l) => $l->where('code', 'like', "%{$w}%")));
        }
        $request->whenFilled('is_active', fn ($v) => $q->where('is_active', filter_var($v, FILTER_VALIDATE_BOOL)));
        $rows = $q->get();
        $items = DB::table('items')->whereIn('default_warehouse_id', $rows->pluck('id'))->whereNull('deleted_at')->groupBy('default_warehouse_id')->selectRaw('default_warehouse_id w, COUNT(*) n')->pluck('n', 'w');

        return response()->json(['data' => $rows->map(fn (Warehouse $w) => $this->row($w) + [
            'locations_count' => $w->locations_count, 'active_locations_count' => $w->active_locations_count, 'items_count' => (int) ($items[$w->id] ?? 0),
        ])]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->input($request, null);
        $warehouse = Warehouse::create($data + ['site_id' => $data['site_id'] ?? Site::query()->orderBy('id')->value('id'), 'is_active' => true]);

        return response()->json(['data' => $this->row($warehouse)], 201);
    }

    public function update(Request $request, Warehouse $warehouse): JsonResponse
    {
        $data = $this->input($request, $warehouse);
        if (($data['is_active'] ?? true) === false && DB::table('inventory')->where('warehouse_id', $warehouse->id)->where('actual_qty', '!=', 0)->exists()) {
            throw ValidationException::withMessages(['is_active' => 'Gudang ini masih punya stok, belum bisa dinonaktifkan.']);
        }
        $warehouse->update($data);

        return response()->json(['data' => $this->row($warehouse->refresh())]);
    }

    /** GET /master/warehouses/{warehouse} — with its locations and how many items each holds. */
    public function show(Warehouse $warehouse): JsonResponse
    {
        $items = $this->itemCounts($warehouse->locations()->pluck('id')->all());
        $opname = DB::table('stock_opnames')->where('warehouse_id', $warehouse->id)->whereNotNull('warehouse_location_id')->pluck('warehouse_location_id')
            ->merge(DB::table('stock_opname_items')->whereIn('warehouse_location_id', $warehouse->locations()->select('id'))->distinct()->pluck('warehouse_location_id'))->flip();

        return response()->json(['data' => $this->row($warehouse->load('site:id,code,name')) + [
            'locations' => $warehouse->locations()->get()->sortBy('code', SORT_NATURAL | SORT_FLAG_CASE)->values()->map(fn (WarehouseLocation $l) => $this->location($l)
                + ['items_count' => (int) ($items[$l->id] ?? 0), 'deletable' => ! isset($items[$l->id]) && ! isset($opname[$l->id])]),
        ]]);
    }

    // ------------------------------------------------------------------ locations

    public function storeLocation(Request $request, Warehouse $warehouse): JsonResponse
    {
        $data = $this->locationInput($request, $warehouse, null);
        $location = $warehouse->locations()->create($data + ['is_active' => true]);

        return response()->json(['data' => $this->location($location)], 201);
    }

    public function updateLocation(Request $request, Warehouse $warehouse, WarehouseLocation $location): JsonResponse
    {
        $this->own($warehouse, $location);
        $location->update($this->locationInput($request, $warehouse, $location));

        return response()->json(['data' => $this->location($location->refresh())]);
    }

    /**
     * POST /master/warehouses/{warehouse}/locations/generate {levels: [{name, values}], separator, preview}
     * values: "A-D", "1-12", "01-12", "A, B, KANAN" or any mix; every combination becomes one location. The ones that
     * exist are left as they are.
     */
    public function generate(Request $request, Warehouse $warehouse): JsonResponse
    {
        $data = $request->validate([
            'levels' => ['required', 'array', 'min:1', 'max:'.self::MAX_LEVELS],
            'levels.*.name' => ['required', 'string', 'max:30'],
            'levels.*.values' => ['required', 'string', 'max:1000'],
            'separator' => ['present', 'nullable', 'string', 'max:3'],
            'preview' => ['sometimes', 'boolean'],
        ]);
        $sep = (string) ($data['separator'] ?? '');
        $combos = [[]];
        foreach ($data['levels'] as $i => $level) {
            $values = self::expand($level['values'], "levels.{$i}.values");
            $next = [];
            foreach ($combos as $c) {
                foreach ($values as $v) {
                    $next[] = [...$c, $v];
                }
                if (count($next) > self::MAX_MADE) {
                    throw ValidationException::withMessages(['levels' => 'Terlalu banyak lokasi sekaligus (paling banyak '.self::MAX_MADE.'). Kurangi isi levelnya.']);
                }
            }
            $combos = $next;
        }
        $codes = [];
        foreach ($combos as $parts) {
            $code = implode($sep, $parts);
            if (mb_strlen($code) > 30) {
                throw ValidationException::withMessages(['levels' => "Kode {$code} terlalu panjang (paling banyak 30 huruf)."]);
            }
            $codes[$code] = $parts;
        }
        $have = $warehouse->locations()->pluck('code')->map(fn ($c) => mb_strtoupper($c))->flip();
        $new = array_filter($codes, fn ($parts, $code) => ! isset($have[mb_strtoupper((string) $code)]), ARRAY_FILTER_USE_BOTH);
        $names = array_map(fn ($l) => trim($l['name']), $data['levels']);
        if (! ($data['preview'] ?? false) && $new !== []) {
            DB::transaction(function () use ($warehouse, $new, $names, $sep) {
                $now = now();
                foreach (array_chunk(array_map(fn ($code, $parts) => ['warehouse_id' => $warehouse->id, 'code' => (string) $code, 'is_active' => true,
                    'parts' => json_encode(array_combine($names, $parts)), 'created_at' => $now, 'updated_at' => $now], array_keys($new), $new), 500) as $chunk) {
                    DB::table('warehouse_locations')->insert($chunk);
                }
                // the levels used are the warehouse's own from now on
                $warehouse->update(['location_levels' => $names, 'location_separator' => $sep]);
            });
        }

        return response()->json(['data' => ['new' => count($new), 'existing' => count($codes) - count($new), 'sample' => array_slice(array_map('strval', array_keys($new)), 0, 12)]]);
    }

    /** POST …/locations/bulk {ids, action: activate|deactivate|delete} — a location in use is never deleted. */
    public function bulk(Request $request, Warehouse $warehouse): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_MADE], 'ids.*' => ['integer'], 'action' => ['required', Rule::in(['activate', 'deactivate', 'delete'])]]);
        $q = $warehouse->locations()->whereIn('id', $data['ids']);
        if ($data['action'] !== 'delete') {
            return response()->json(['data' => ['done' => $q->update(['is_active' => $data['action'] === 'activate']), 'kept' => 0]]);
        }
        $ids = $q->pluck('id');
        $used = DB::table('items')->whereIn('default_location_id', $ids)->distinct()->pluck('default_location_id')
            ->merge(DB::table('stock_opnames')->whereIn('warehouse_location_id', $ids)->pluck('warehouse_location_id'))
            ->merge(DB::table('stock_opname_items')->whereIn('warehouse_location_id', $ids)->distinct()->pluck('warehouse_location_id'))->unique();
        $free = $ids->diff($used);
        WarehouseLocation::whereIn('id', $free)->delete();

        return response()->json(['data' => ['done' => $free->count(), 'kept' => $ids->count() - $free->count()]]);
    }

    /** GET …/locations/{location}/items */
    public function items(Warehouse $warehouse, WarehouseLocation $location): JsonResponse
    {
        $this->own($warehouse, $location);
        $rows = Item::query()->with('unit:id,code')->where('default_location_id', $location->id)->orderBy('code')->limit(500)->get(['id', 'code', 'description', 'unit_id']);
        $qty = DB::table('inventory')->where('warehouse_id', $warehouse->id)->whereIn('item_id', $rows->pluck('id'))->pluck('actual_qty', 'item_id');

        return response()->json(['data' => $rows->map(fn (Item $i) => ['id' => $i->id, 'code' => $i->code, 'description' => $i->description, 'unit' => $i->unit?->code, 'qty' => (float) ($qty[$i->id] ?? 0)])]);
    }

    /** POST …/locations/{location}/items {item_ids, remove?} — put items on this location (their rack), or take them off. */
    public function assign(Request $request, Warehouse $warehouse, WarehouseLocation $location): JsonResponse
    {
        $this->own($warehouse, $location);
        $data = $request->validate(['item_ids' => ['required', 'array', 'min:1', 'max:200'], 'item_ids.*' => ['integer', 'exists:items,id'], 'remove' => ['sometimes', 'boolean']]);
        if (! ($data['remove'] ?? false) && ! $location->is_active) {
            throw ValidationException::withMessages(['item_ids' => 'Lokasi ini nonaktif.']);
        }
        // one save per item, so the search index and the audit see the change
        foreach (Item::whereIn('id', $data['item_ids'])->get() as $item) {
            if ($data['remove'] ?? false) {
                if ((int) $item->default_location_id === (int) $location->id) {
                    $item->update(['default_location_id' => null]);
                }
            } else {
                $item->update(['default_warehouse_id' => $warehouse->id, 'default_location_id' => $location->id]);
            }
        }

        return $this->items($warehouse, $location);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * "A-D, 1-3, KANAN" → A B C D 1 2 3 KANAN; "01-12" keeps its zeros.
     *
     * @return list<string>
     */
    public static function expand(string $text, string $field = 'values'): array
    {
        $out = [];
        foreach (preg_split('/[,;\n]+/', $text) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (preg_match('/^(\d+)\s*-\s*(\d+)$/', $part, $m) && (int) $m[2] >= (int) $m[1]) {
                if ((int) $m[2] - (int) $m[1] >= self::MAX_MADE) {
                    throw ValidationException::withMessages([$field => "Rentang {$part} terlalu panjang."]);
                }
                $width = str_starts_with($m[1], '0') ? strlen($m[1]) : 0;
                foreach (range((int) $m[1], (int) $m[2]) as $n) {
                    $out[] = $width ? str_pad((string) $n, $width, '0', STR_PAD_LEFT) : (string) $n;
                }
            } elseif (preg_match('/^([A-Za-z])\s*-\s*([A-Za-z])$/', $part, $m) && ord(strtoupper($m[2])) >= ord(strtoupper($m[1]))) {
                foreach (range(strtoupper($m[1]), strtoupper($m[2])) as $l) {
                    $out[] = (string) $l;
                }
            } else {
                $out[] = $part;
            }
        }
        $out = array_values(array_unique($out));
        if ($out === []) {
            throw ValidationException::withMessages([$field => 'Isi nilainya, mis. A-D atau 1-12.']);
        }

        return $out;
    }

    private function input(Request $request, ?Warehouse $warehouse): array
    {
        $need = $warehouse ? 'sometimes' : 'required';
        $site = $request->integer('site_id') ?: ($warehouse?->site_id ?? Site::query()->orderBy('id')->value('id'));
        $data = $request->validate([
            'site_id' => ['sometimes', 'integer', 'exists:sites,id'],
            'code' => [$need, 'string', 'max:20', Rule::unique('warehouses', 'code')->where('site_id', $site)->ignore($warehouse?->id)],
            'name' => [$need, 'string', 'max:80'],
            'location_levels' => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_LEVELS],
            'location_levels.*' => ['required', 'string', 'max:30', 'distinct:ignore_case'],
            'location_separator' => ['sometimes', 'nullable', 'string', 'max:3'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ], ['code.unique' => 'Kode gudang ini sudah dipakai.']);
        if (array_key_exists('location_separator', $data)) {
            $data['location_separator'] = (string) $data['location_separator'];
        }

        return $data;
    }

    private function locationInput(Request $request, Warehouse $warehouse, ?WarehouseLocation $location): array
    {
        return $request->validate([
            'code' => [$location ? 'sometimes' : 'required', 'string', 'max:30', Rule::unique('warehouse_locations', 'code')->where('warehouse_id', $warehouse->id)->ignore($location?->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'capacity' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'capacity_unit' => ['sometimes', 'nullable', 'string', 'max:20'],
            'is_active' => ['sometimes', 'boolean'],
        ], ['code.unique' => 'Kode lokasi ini sudah ada di gudang ini.']);
    }

    private function own(Warehouse $warehouse, WarehouseLocation $location): void
    {
        abort_unless((int) $location->warehouse_id === (int) $warehouse->id, 404);
    }

    private function itemCounts(array $ids): array
    {
        return DB::table('items')->whereIn('default_location_id', $ids)->whereNull('deleted_at')->groupBy('default_location_id')->selectRaw('default_location_id l, COUNT(*) n')->pluck('n', 'l')->all();
    }

    private function row(Warehouse $w): array
    {
        return ['id' => $w->id, 'code' => $w->code, 'name' => $w->name, 'site' => $w->relationLoaded('site') ? $w->site?->only('id', 'code', 'name') : null, 'site_id' => $w->site_id,
            'location_levels' => $w->location_levels ?? [], 'location_separator' => $w->location_separator ?? '.', 'address' => $w->address, 'notes' => $w->notes, 'is_active' => (bool) $w->is_active];
    }

    private function location(WarehouseLocation $l): array
    {
        return ['id' => $l->id, 'code' => $l->code, 'parts' => $l->parts, 'description' => $l->description,
            'capacity' => $l->capacity === null ? null : (float) $l->capacity, 'capacity_unit' => $l->capacity_unit, 'is_active' => (bool) $l->is_active];
    }
}
