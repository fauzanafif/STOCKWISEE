<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WarehouseLocation extends Model
{
    protected $fillable = ['warehouse_id', 'code', 'parts', 'description', 'capacity', 'capacity_unit', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'parts' => 'array'];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }
}
