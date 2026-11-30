<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Leftover material of an MO that goes back to the warehouse with a Receipt: copied from the BoM (qty_per_unit > 0,
 * planned_qty = the BoM's for the planned quantity), or added on the MO (qty_per_unit 0); qty is what comes back.
 */
class MrpProductionLeftover extends Model
{
    protected $guarded = ['id'];

    public function production(): BelongsTo
    {
        return $this->belongsTo(MrpProduction::class, 'mrp_production_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
