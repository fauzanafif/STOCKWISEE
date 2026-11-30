<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A Draft Price List: items × vendors whose prices are filled, then set in the Purchase Information. */
class PriceListDraft extends Model
{
    public const DRAFT = 'DRAFT';

    /** sent to the Direktur, who picks a vendor per item and approves (or returns it) */
    public const WAITING = 'WAITING';

    public const DONE = 'DONE';

    protected $fillable = ['number', 'note', 'status', 'created_by', 'done_by', 'done_at', 'done_note', 'submitted_at', 'submitted_by', 'return_note'];

    protected $casts = ['done_at' => 'datetime', 'submitted_at' => 'datetime'];

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function finisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    public function isOpen(): bool
    {
        return $this->status === self::DRAFT;
    }
}
