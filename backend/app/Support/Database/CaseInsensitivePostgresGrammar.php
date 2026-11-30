<?php

namespace App\Support\Database;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;

/**
 * STOCKWISE grew up on MySQL (utf8mb4_unicode_ci), where `like` never cares about upper or lower case: searching
 * "pulpen" finds "PULPEN". PostgreSQL's LIKE does care, so every `where(…, 'like', …)` becomes ILIKE here — one
 * place instead of hundreds of queries, and searches behave as they always did.
 */
class CaseInsensitivePostgresGrammar extends PostgresGrammar
{
    protected function whereBasic(Builder $query, $where)
    {
        $operator = strtolower(trim((string) $where['operator']));
        if ($operator === 'like' || $operator === 'not like') {
            $where['operator'] = $operator === 'like' ? 'ilike' : 'not ilike';
        }

        return parent::whereBasic($query, $where);
    }

    /**
     * MySQL puts NULL first in an ascending order and last in a descending one; PostgreSQL does the opposite. Lists
     * keep their MySQL order: every orderBy() says where its NULLs go (raw orders are left as written).
     */
    protected function compileOrdersToArray(Builder $query, $orders)
    {
        return array_map(function ($order) use ($query) {
            if (! isset($order['sql']) && ($order['type'] ?? null) !== 'InOrderOf' && isset($order['column'], $order['direction'])) {
                $direction = strtolower((string) $order['direction']) === 'desc' ? 'desc' : 'asc';

                return $this->wrap($order['column']).' '.$direction.($direction === 'asc' ? ' nulls first' : ' nulls last');
            }

            return parent::compileOrdersToArray($query, [$order])[0];
        }, $orders);
    }
}
