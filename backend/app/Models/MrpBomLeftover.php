<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Leftover material of a BoM: what is left over (back to the warehouse) for output_qty of the product, in the item's Base UOM. */
class MrpBomLeftover extends Model
{
    protected $guarded = ['id'];

    public function bom(): BelongsTo
    {
        return $this->belongsTo(MrpBom::class, 'mrp_bom_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
