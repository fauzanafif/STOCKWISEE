<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** One item of a Stock Adjustment: what the system had, what was found, and (once posted) the stock before and after. */
class StockAdjustmentLine extends Model
{
    /** written by the posting, while its document is still APPROVED */
    private const POSTING = ['stock_before', 'stock_after', 'stock_movement_id', 'updated_at'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['system_qty' => 'float', 'actual_qty' => 'float', 'difference' => 'float', 'stock_before' => 'float', 'stock_after' => 'float'];
    }

    protected static function booted(): void
    {
        $status = fn (self $l) => StockAdjustmentDoc::whereKey($l->stock_adjustment_doc_id)->value('status');
        $frozen = fn () => new LogicException('Baris Stock Adjustment ini sudah dikirim / diposting: tidak bisa diubah.');
        static::creating(function (self $l) use ($status, $frozen) {
            throw_unless(in_array($status($l), StockAdjustmentDoc::EDITABLE, true), $frozen());
        });
        static::updating(function (self $l) use ($status, $frozen) {
            $now = $status($l);
            $posting = $now === StockAdjustmentDoc::APPROVED && array_diff(array_keys($l->getDirty()), self::POSTING) === [];
            throw_unless(in_array($now, StockAdjustmentDoc::EDITABLE, true) || $posting, $frozen());
        });
        static::deleting(function (self $l) use ($status, $frozen) {
            throw_unless(in_array($status($l), StockAdjustmentDoc::EDITABLE, true), $frozen());
        });
    }

    public function doc(): BelongsTo
    {
        return $this->belongsTo(StockAdjustmentDoc::class, 'stock_adjustment_doc_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
