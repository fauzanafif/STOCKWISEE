<?php

namespace App\Models;

use App\Support\LooseSearch;
use App\Support\SchemaCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One more name an item goes by: the technical one, a vendor's, or the warehouse's own. */
class ItemAlias extends Model
{
    public const VENDOR = 'VENDOR';

    public const KINDS = ['TEKNIS' => 'Technical', 'VENDOR' => 'Vendor', 'GUDANG' => 'Warehouse'];

    protected $fillable = [
        'item_id', 'kind', 'vendor_id', 'alias_description', 'alias_normalized', 'source',
        'confidence', 'match_status', 'created_by',
    ];

    protected function casts(): array
    {
        return ['confidence' => 'float'];
    }

    protected static function booted(): void
    {
        static::saving(function (ItemAlias $alias) {
            $alias->alias_normalized = Item::normalize($alias->alias_description);
        });
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /** Until the migration has run a name has no kind. */
    public static function kindsReady(): bool
    {
        return SchemaCache::hasColumn('item_aliases', 'kind');
    }

    public function toRow(): array
    {
        return ['id' => $this->id, 'kind' => $this->kind ?? 'GUDANG', 'name' => $this->alias_description, 'vendor_id' => $this->vendor_id,
            'vendor' => $this->relationLoaded('vendor') ? $this->vendor?->name : null];
    }

    /** @return \Illuminate\Database\Query\Builder the ids of the items a word of a search names (for whereIn) */
    public static function itemIds(string $word): \Illuminate\Database\Query\Builder
    {
        return \Illuminate\Support\Facades\DB::table('item_aliases')->whereLoose('alias_description', LooseSearch::term($word))->select('item_id');
    }

    /** @return \Illuminate\Database\Query\Builder their codes (for the documents kept by item code) */
    public static function itemCodes(string $word): \Illuminate\Database\Query\Builder
    {
        return \Illuminate\Support\Facades\DB::table('items')->whereIn('id', self::itemIds($word))->select('code');
    }
}
