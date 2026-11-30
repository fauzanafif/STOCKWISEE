<?php

namespace App\Models;

use App\Services\Mrp\MrpQty;
use App\Services\UomConverter;
use App\Support\SchemaCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Bill of Materials: what output_qty finished products are made of, per revision (DRAFT → ACTIVE → ARCHIVED). */
class MrpBom extends Model
{
    public const STATUSES = ['DRAFT', 'ACTIVE', 'ARCHIVED'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['revision' => 'integer', 'effective_date' => 'date', 'activated_at' => 'datetime', 'archived_at' => 'datetime'];
    }

    /** Until the migration has run every BoM makes 1. */
    public static function outputReady(): bool
    {
        return SchemaCache::hasColumn('mrp_boms', 'output_qty');
    }

    /** How many of the product the components are for (Base UOM). */
    public function output(): string
    {
        return MrpQty::cmp($this->output_qty ?? 0, '0') > 0 ? MrpQty::dec($this->output_qty) : '1';
    }

    /**
     * What $qty products need of a component: [per 1 product, for all of them]. The whole is worked out from the BoM
     * itself, so 10 screws for 3 products are 10 screws again for 3.
     *
     * @return array{0:string, 1:string}
     */
    public function need(mixed $lineQty, string $qty): array
    {
        $out = $this->output();
        $per = UomConverter::roundDec(bcdiv(MrpQty::dec($lineQty), $out, 12), MrpQty::SCALE);

        return [
            // never 0: that would read as a material added by hand
            MrpQty::cmp($per, '0') > 0 ? $per : '0.000001',
            MrpQty::cmp($out, '1') === 0 ? MrpQty::mul($lineQty, $qty) : UomConverter::roundDec(bcdiv(MrpQty::mul($lineQty, $qty, 12), $out, 12), MrpQty::SCALE),
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(MrpBomLine::class)->orderBy('sort')->orderBy('id');
    }

    /** Leftover material back to the warehouse, for output_qty of the product. */
    public function leftovers(): HasMany
    {
        return $this->hasMany(MrpBomLeftover::class)->orderBy('sort')->orderBy('id');
    }

    /** Until the leftover migration (2026_11_27_120000) has run, a BoM has none. */
    public static function leftoversReady(): bool
    {
        return SchemaCache::hasTable('mrp_bom_leftovers');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function activator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by');
    }
}
