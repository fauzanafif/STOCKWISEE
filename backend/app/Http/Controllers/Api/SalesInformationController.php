<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Item;
use App\Models\SalesInformation;
use App\Support\LooseSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * /api/sales-information — Sales Information (SI): reference data for selling (prices per customer / item, product
 * specifications, commercial terms, notes). Not a stage of the sale: a quotation shows it as a hint and copies only what
 * Sales types. Every change is kept (sales_information_events). Prices: only for who sees sale prices (si.view).
 */
class SalesInformationController extends Controller
{
    private const FIELDS = ['kind', 'customer_id', 'item_id', 'title', 'content', 'price', 'unit', 'payment_terms', 'delivery_terms', 'valid_from', 'valid_until', 'is_active'];

    public function __construct()
    {
        abort_unless(SalesInformation::ready(), 503, 'Migrasi Sales Information belum dijalankan.');
    }

    public function index(Request $request): JsonResponse
    {
        $q = SalesInformation::query()->with('customer:id,name', 'item:id,code,description');
        $request->whenFilled('kind', fn ($v) => $q->where('kind', strtoupper((string) $v)));
        $request->whenFilled('customer_id', fn ($v) => $q->where(fn ($x) => $x->where('customer_id', (int) $v)->orWhereNull('customer_id')));
        $request->whenFilled('item_id', fn ($v) => $q->where('item_id', (int) $v));
        if ($request->query('active', '1') !== 'all') {
            $q->where('is_active', $request->query('active', '1') === '1');
        }
        foreach (LooseSearch::words($request->string('search')->value()) as $w) {
            $q->where(fn ($x) => $x->where('title', 'like', "%{$w}%")->orWhere('content', 'like', "%{$w}%")->orWhere('payment_terms', 'like', "%{$w}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$w}%"))
                ->orWhereHas('item', fn ($i) => $i->where('code', 'like', "%{$w}%")->orWhere('description', 'like', "%{$w}%")));
        }
        $page = $q->orderByDesc('updated_at')->orderByDesc('id')->paginate(min(max((int) $request->integer('per_page', 25), 1), 100));

        return response()->json([
            'data' => collect($page->items())->map(fn (SalesInformation $s) => self::row($s)),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(), 'kinds' => SalesInformation::KINDS],
        ]);
    }

    public function show(SalesInformation $information): JsonResponse
    {
        return response()->json(['data' => self::row($information->load('customer:id,name', 'item:id,code,description')) + [
            'history' => DB::table('sales_information_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')->where('e.sales_information_id', $information->id)->orderByDesc('e.id')
                ->get(['e.id', 'e.action', 'e.changes', 'e.created_at', 'u.name as user_name'])
                ->map(fn ($e) => ['id' => $e->id, 'action' => $e->action, 'changes' => $e->changes ? json_decode($e->changes, true) : [], 'user_name' => $e->user_name, 'at' => self::iso($e->created_at)]),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->input($request);
        $si = DB::transaction(function () use ($data, $request) {
            $si = SalesInformation::create($data + ['created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
            $this->log($si, 'CREATED', [], $request->user()->id);

            return $si;
        });

        return $this->show($si)->setStatusCode(201);
    }

    public function update(Request $request, SalesInformation $information): JsonResponse
    {
        $data = $this->input($request);
        DB::transaction(function () use ($information, $data, $request) {
            $si = SalesInformation::lockForUpdate()->findOrFail($information->id);
            $changes = [];
            foreach ($data as $f => $v) {
                $before = $this->plain($si->{$f});
                $after = $this->plain($v);
                if ($before !== $after) {
                    $changes[$f] = [$before, $after];
                }
            }
            if ($changes) {
                $si->update($data + ['updated_by' => $request->user()->id]);
                $this->log($si, isset($changes['is_active']) && count($changes) === 1 ? ($data['is_active'] ? 'ACTIVATED' : 'ARCHIVED') : 'UPDATED', $changes, $request->user()->id);
            }
        });

        return $this->show($information->refresh());
    }

    /** GET /sales-information/reference?customer_id=&item_ids=1,2 — what SI says for a quotation being typed. */
    public function reference(Request $request): JsonResponse
    {
        $items = array_values(array_filter(array_map('intval', explode(',', (string) $request->query('item_ids', '')))));

        return response()->json(['data' => self::referenceRows($request->integer('customer_id') ?: null, $items)]);
    }

    /**
     * Valid, active SI of this customer (or of every customer), for these items or for none (terms, notes).
     *
     * @param  list<int>  $itemIds
     */
    public static function referenceRows(?int $customerId, array $itemIds): array
    {
        $today = now()->timezone('Asia/Jakarta')->toDateString();

        return SalesInformation::query()->with('customer:id,name', 'item:id,code,description')->where('is_active', true)
            ->where(fn ($x) => $x->whereNull('valid_from')->orWhereDate('valid_from', '<=', $today))
            ->where(fn ($x) => $x->whereNull('valid_until')->orWhereDate('valid_until', '>=', $today))
            ->where(fn ($x) => $x->whereNull('customer_id')->when($customerId, fn ($y) => $y->orWhere('customer_id', $customerId)))
            ->where(fn ($x) => $x->whereNull('item_id')->when($itemIds, fn ($y) => $y->orWhereIn('item_id', $itemIds)))
            ->orderByRaw('customer_id IS NULL')->orderBy('kind')->orderByDesc('id')->limit(100)->get()->map(fn ($s) => self::row($s))->all();
    }

    private function input(Request $request): array
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(SalesInformation::KINDS))],
            'customer_id' => ['nullable', 'integer'],
            'item_id' => ['nullable', 'integer'],
            'title' => ['required', 'string', 'max:150'],
            'content' => ['nullable', 'string', 'max:5000'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'unit' => ['nullable', 'string', 'max:20'],
            'payment_terms' => ['nullable', 'string', 'max:100'],
            'delivery_terms' => ['nullable', 'string', 'max:255'],
            'valid_from' => ['nullable', 'date'],
            'valid_until' => ['nullable', 'date'],
            'is_active' => ['nullable', 'boolean'],
        ], ['title.required' => 'Isi judul informasi.']);
        // the masters are used as they are: never a second customer or item
        if (! empty($data['customer_id']) && ! Customer::whereKey($data['customer_id'])->exists()) {
            throw ValidationException::withMessages(['customer_id' => 'Pelanggan tidak ditemukan.']);
        }
        if (! empty($data['item_id']) && ! Item::whereKey($data['item_id'])->exists()) {
            throw ValidationException::withMessages(['item_id' => 'Barang tidak ditemukan di Master Produk.']);
        }
        if ($data['kind'] === 'PRICE' && (! isset($data['price']) || $data['price'] === null || empty($data['item_id']))) {
            throw ValidationException::withMessages(['price' => 'Harga referensi butuh barang dan harganya.']);
        }
        if (! empty($data['valid_from']) && ! empty($data['valid_until']) && $data['valid_until'] < $data['valid_from']) {
            throw ValidationException::withMessages(['valid_until' => 'Berlaku sampai tidak boleh sebelum berlaku dari.']);
        }
        $out = [];
        foreach (self::FIELDS as $f) {
            $v = $data[$f] ?? null;
            $out[$f] = is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v;
        }
        $out['unit'] = $out['unit'] ? mb_strtoupper($out['unit']) : null;
        $out['is_active'] = (bool) ($data['is_active'] ?? true);
        $out['customer_id'] = $out['customer_id'] ? (int) $out['customer_id'] : null;
        $out['item_id'] = $out['item_id'] ? (int) $out['item_id'] : null;

        return $out;
    }

    private function log(SalesInformation $si, string $action, array $changes, int $userId): void
    {
        DB::table('sales_information_events')->insert(['sales_information_id' => $si->id, 'action' => $action, 'changes' => $changes ? json_encode($changes, JSON_UNESCAPED_UNICODE) : null,
            'user_id' => $userId, 'created_at' => now()]);
    }

    private function plain(mixed $v): ?string
    {
        if ($v instanceof \DateTimeInterface) {
            return $v->format('Y-m-d');
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_numeric($v)) {
            return rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
        }
        $s = trim((string) ($v ?? ''));

        return $s === '' ? null : (strlen($s) >= 10 && preg_match('/^\d{4}-\d{2}-\d{2}/', $s) ? substr($s, 0, 10) : $s);
    }

    private static function row(SalesInformation $s): array
    {
        return [
            'id' => $s->id, 'kind' => $s->kind, 'kind_label' => SalesInformation::KINDS[$s->kind] ?? $s->kind, 'title' => $s->title, 'content' => $s->content,
            'customer_id' => $s->customer_id, 'customer_name' => $s->customer?->name, 'item_id' => $s->item_id, 'item_code' => $s->item?->code, 'item_name' => $s->item?->description,
            'price' => $s->price === null ? null : (float) $s->price, 'unit' => $s->unit, 'payment_terms' => $s->payment_terms, 'delivery_terms' => $s->delivery_terms,
            'valid_from' => $s->valid_from?->toDateString(), 'valid_until' => $s->valid_until?->toDateString(), 'is_active' => (bool) $s->is_active, 'updated_at' => self::iso($s->updated_at),
            // written by an approved quotation (history), not typed by hand
            'sales_quotation_id' => $s->sales_quotation_id ?? null, 'sales_quotation_label' => $s->sales_quotation_id ? $s->quotation?->label() : null,
            'qty' => $s->qty === null ? null : (float) $s->qty, 'discount_pct' => $s->discount_pct === null ? null : (float) $s->discount_pct,
        ];
    }

    private static function iso(mixed $t): ?string
    {
        return $t ? Carbon::parse($t)->timezone(config('app.timezone'))->toIso8601String() : null;
    }
}
