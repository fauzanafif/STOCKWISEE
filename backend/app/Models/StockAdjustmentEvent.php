<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** The audit trail of a Stock Adjustment. Append only. */
class StockAdjustmentEvent extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['meta' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit trail tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Audit trail tidak boleh dihapus.'));
    }
}
