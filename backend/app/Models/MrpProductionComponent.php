<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A component of one MO: the BoM line frozen at creation, with what is required and held for it. */
class MrpProductionComponent extends Model
{
    protected $guarded = ['id'];

    /** Added by hand (not a BoM line): a total of its own, not a quantity per unit. */
    public function isManual(): bool
    {
        return ! $this->is_extra && (float) $this->qty_per_unit == 0.0;
    }

    protected function casts(): array
    {
        return ['is_extra' => 'boolean'];
    }

    public function production(): BelongsTo
    {
        return $this->belongsTo(MrpProduction::class, 'mrp_production_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
