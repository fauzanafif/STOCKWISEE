<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;

/**
 * Text search that matches how people type, not the exact bytes Accurate
 * stores. Accurate descriptions use "Ø" (diameter, 419 items — not on a
 * keyboard) and sometimes a no-break space (U+00A0, e.g. "x 6mm"): typing
 * "O.T = (35/15)" or "x 6mm" must still find them. Registered as the
 * whereLoose / orWhereLoose query-builder macros (AppServiceProvider).
 */
class LooseSearch
{
    /** character in the data => what it is compared as */
    public const FOLD = ['Ø' => 'O', 'ø' => 'o', '⌀' => 'O', "\u{00A0}" => ' '];

    public static function term(string $term): string
    {
        return strtr(trim($term), self::FOLD);
    }

    /**
     * The words of a search: each must be found, in any order and in any of the columns searched ("bearing 6204" finds
     * "6204 ZZ BEARING"). At most 8, each once.
     *
     * @return list<string>
     */
    public static function words(?string $term): array
    {
        return array_slice(array_values(array_unique(preg_split('/[\s\x{00A0}]+/u', trim((string) $term), -1, PREG_SPLIT_NO_EMPTY) ?: [])), 0, 8);
    }

    public static function register(): void
    {
        $apply = function (Builder $query, string $column, string $term, string $boolean) {
            $sql = $query->getGrammar()->wrap($column);
            $bindings = [];
            foreach (self::FOLD as $from => $to) {
                $sql = "REPLACE({$sql}, ?, ?)";
                $bindings[] = $from;
                $bindings[] = $to;
            }
            $bindings[] = '%'.self::term($term).'%';

            // PostgreSQL's LIKE minds the case; MySQL's (and SQLite's) does not
            $like = $query->getConnection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';

            return $query->whereRaw("{$sql} {$like} ?", $bindings, $boolean);
        };

        Builder::macro('whereLoose', function (string $column, string $term) use ($apply) {
            /** @var Builder $this */
            return $apply($this, $column, $term, 'and');
        });
        Builder::macro('orWhereLoose', function (string $column, string $term) use ($apply) {
            /** @var Builder $this */
            return $apply($this, $column, $term, 'or');
        });
    }
}
