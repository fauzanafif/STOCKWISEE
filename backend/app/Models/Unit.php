<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Unit extends Model
{
    use HasFactory;

    protected $fillable = ['code', 'name', 'is_active', 'uom_category_id', 'is_reference', 'ratio', 'factor', 'rounding'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'is_reference' => 'boolean'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(Item::class);
    }

    /** how people write a unit that the master codes otherwise (PACK for PCK) */
    private const WRITTEN = ['PACK' => 'PCK', 'PAK' => 'PCK', 'PC' => 'PCS', 'PIECE' => 'PCS', 'PIECES' => 'PCS'];

    /**
     * The unit a typed text means: its code, else its name when only one unit has it ("Pieces" → PCS), else the usual
     * way of writing it (PACK, PAK → PCK). Null when none: never guessed further.
     */
    public static function fromText(?string $text): ?self
    {
        $t = mb_strtoupper(trim((string) $text));
        if ($t === '') {
            return null;
        }

        if ($unit = self::where('code', $t)->first()) {
            return $unit;
        }
        // by its name only when one unit has it: several "PACK"s are not guessed between
        $named = self::whereRaw('UPPER(name) = ?', [$t])->limit(2)->get();

        return ($named->count() === 1 ? $named->first() : null)
            ?? (isset(self::WRITTEN[$t]) ? self::where('code', self::WRITTEN[$t])->first() : null);
    }
}
