<?php

namespace App\Support;

use App\Models\ItemRequest;
use Illuminate\Support\Facades\DB;
use WeakMap;

/**
 * The document an Item Request was made for (warehouse_gate_links): a Sales Order, a Manufacturing or a Disassembly
 * Order. None = somebody's own request. The goods of a Sales Order are shipped to its customer; those of any other
 * request are handed over to the requester.
 */
final class RequestOrigin
{
    public const SO = 'SO';

    /** the filter of the list => the owners it means */
    public const GROUPS = ['SO' => ['SO'], 'PRODUCTION' => ['MO', 'DSA']];

    private const TABLES = ['SO' => ['sales_orders', 'Sales Order'], 'MO' => ['mrp_productions', 'Manufacturing Order'], 'DSA' => ['disassembly_orders', 'Disassembly Order']];

    /** @var WeakMap<ItemRequest, array|false>|null */
    private static ?WeakMap $known = null;

    /** @return array{type:string, id:int, label:string, number:string, customer?:?string, address?:?string, delivery_date?:?string, customer_po?:?string}|null */
    public static function of(ItemRequest $r): ?array
    {
        self::$known ??= new WeakMap;
        if (! isset(self::$known[$r])) {
            $found = self::read([$r->id])[$r->id] ?? null;
            if ($found === null) {
                return null; // its link may still be written (a request being made)
            }
            self::$known[$r] = $found;
        }

        return self::$known[$r] ?: null;
    }

    /** The origins of a page of requests, read together. */
    public static function load(iterable $requests): void
    {
        self::$known ??= new WeakMap;
        $list = collect($requests);
        $found = self::read($list->pluck('id')->all());
        foreach ($list as $r) {
            self::$known[$r] = $found[$r->id] ?? false;
        }
    }

    public static function isSale(ItemRequest $r): bool
    {
        return (self::of($r)['type'] ?? null) === self::SO;
    }

    /** The words of the handover, for a request whose goods are shipped to a customer. */
    public static function worded(ItemRequest $r, string $text): string
    {
        return self::isSale($r) ? strtr($text, ['Siapkan & serah terima gudang' => 'Siapkan pengiriman ke pelanggan', 'Siap serah terima' => 'Siap dikirim ke pelanggan']) : $text;
    }

    /** The requests of one origin: SO, PRODUCTION, or NONE (somebody's own request). */
    public static function filter($query, string $group): void
    {
        if (! self::ready()) {
            return;
        }
        $links = DB::table('warehouse_gate_links')->whereNotNull('item_request_id')->select('item_request_id')
            ->when(isset(self::GROUPS[$group]), fn ($q) => $q->whereIn('owner_type', self::GROUPS[$group]));
        isset(self::GROUPS[$group]) ? $query->whereIn('id', $links) : $query->whereNotIn('id', $links);
    }

    private static function ready(): bool
    {
        return SchemaCache::hasColumn('warehouse_gate_links', 'item_request_id');
    }

    /** @return array<int, array> request id => its origin */
    private static function read(array $ids): array
    {
        if ($ids === [] || ! self::ready()) {
            return [];
        }
        $out = [];
        foreach (DB::table('warehouse_gate_links')->whereIn('item_request_id', $ids)->get(['owner_type', 'owner_id', 'item_request_id'])->groupBy('owner_type') as $type => $links) {
            if (! isset(self::TABLES[$type])) {
                continue;
            }
            [$table, $label] = self::TABLES[$type];
            $cols = $type === self::SO ? ['id', 'number', 'customer_name', 'customer_po', 'delivery_address', 'delivery_date'] : ['id', 'number'];
            $docs = DB::table($table)->whereIn('id', $links->pluck('owner_id')->unique()->all())->get($cols)->keyBy('id');
            foreach ($links as $l) {
                $d = $docs->get($l->owner_id);
                $out[(int) $l->item_request_id] = ['type' => $type, 'id' => (int) $l->owner_id, 'label' => $label, 'number' => $d->number ?? "#{$l->owner_id}"]
                    + ($type === self::SO ? ['customer' => $d->customer_name ?? null, 'customer_po' => $d->customer_po ?? null, 'address' => $d->delivery_address ?? null,
                        'delivery_date' => isset($d->delivery_date) ? substr((string) $d->delivery_date, 0, 10) : null] : []);
            }
        }

        return $out;
    }
}
