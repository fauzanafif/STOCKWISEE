<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\ItemAlias;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The other names of an item: technical, per vendor, and what the warehouse calls it. Every search of items finds an
 * item by them; the code and the description stay the originals.
 */
class ItemAliasController extends Controller
{
    /** GET /items/{item}/aliases */
    public function index(Item $item): JsonResponse
    {
        return response()->json(['data' => self::rows($item)]);
    }

    /** PUT /items/{item}/aliases {aliases: [{id?, kind, name, vendor_id?}]} — the whole list; what is not in it goes. */
    public function sync(Request $request, Item $item): JsonResponse
    {
        abort_unless(ItemAlias::kindsReady(), 409, 'Migrasi alias item belum dijalankan.');
        $data = $request->validate([
            'aliases' => ['present', 'array', 'max:100'],
            'aliases.*.id' => ['nullable', 'integer'],
            'aliases.*.kind' => ['required', Rule::in(array_keys(ItemAlias::KINDS))],
            'aliases.*.name' => ['required', 'string', 'max:400'],
            'aliases.*.vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
        ], ['aliases.*.name.required' => 'Nama alias tidak boleh kosong.']);

        $rows = collect($data['aliases'])->map(fn ($a) => [
            'id' => $a['id'] ?? null, 'kind' => $a['kind'], 'alias_description' => trim(preg_replace('/\s+/u', ' ', $a['name'])),
            'vendor_id' => $a['kind'] === ItemAlias::VENDOR ? ($a['vendor_id'] ?? null) : null,
        ]);
        $seen = [];
        foreach ($rows as $i => $r) {
            if ($r['alias_description'] === '') {
                throw ValidationException::withMessages(["aliases.{$i}.name" => 'Nama alias tidak boleh kosong.']);
            }
            $key = $r['kind'].'|'.$r['vendor_id'].'|'.Item::normalize($r['alias_description']);
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["aliases.{$i}.name" => "Alias \"{$r['alias_description']}\" tertulis dua kali."]);
            }
            $seen[$key] = true;
        }

        DB::transaction(function () use ($item, $rows, $request) {
            $mine = $item->aliases()->lockForUpdate()->get()->keyBy('id');
            $keep = [];
            foreach ($rows as $r) {
                $alias = $r['id'] ? $mine->get($r['id']) : null;
                $alias ??= new ItemAlias(['item_id' => $item->id, 'match_status' => 'MANUAL', 'created_by' => $request->user()->id]);
                $alias->fill(['kind' => $r['kind'], 'vendor_id' => $r['vendor_id'], 'alias_description' => $r['alias_description']])->save();
                $keep[] = $alias->id;
            }
            $item->aliases()->whereNotIn('id', $keep)->delete();
        });

        return response()->json(['data' => self::rows($item)]);
    }

    /** @return list<array{id:int, kind:string, name:string, vendor_id:?int, vendor:?string}> */
    public static function rows(Item $item): array
    {
        $ready = ItemAlias::kindsReady();

        return $item->aliases()->when($ready, fn ($q) => $q->with('vendor:id,name'))->orderBy('id')->get()
            ->map(fn (ItemAlias $a) => $a->toRow())->all();
    }
}
