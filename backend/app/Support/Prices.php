<?php

namespace App\Support;

use App\Models\User;

/**
 * Who sees money. The warehouse handles goods, not prices: it needs to know that an item was asked, ordered, bought or
 * shipped, never what it costs. Purchase prices are for who buys or approves buying, sales prices for who sells or
 * approves a sale. Decided here, on the server; a screen without prices is only the consequence.
 */
final class Prices
{
    private const PURCHASE = ['po.view', 'po.create', 'po.approve_director', 'rfq.view'];

    private const SALE = ['so.create', 'so.process', 'so.approve_manager', 'so.approve_director', 'sq.view', 'sq.create', 'sq.approve', 'si.view'];

    /** names of fields that hold money (the raw details of the user log and the sync log) */
    private const FIELDS = '/(^|[._])(harga\w*|unit_price|price|prices|line_total|subtotal|tax|total|discount_pct|ppn_\w+)$/i';

    public static function purchase(?User $user): bool
    {
        return (bool) $user?->hasAnyPermission(...self::PURCHASE);
    }

    public static function sale(?User $user): bool
    {
        return (bool) $user?->hasAnyPermission(...self::SALE);
    }

    public static function isMoney(string $field): bool
    {
        return preg_match(self::FIELDS, $field) === 1;
    }

    /**
     * Tracked changes of a document, the money ones left out for who sees none.
     *
     * @param  array<string, mixed>  $changes
     */
    public static function changes(?User $user, array $changes): array
    {
        return self::purchase($user) || self::sale($user) ? $changes : array_filter($changes, fn ($f) => ! self::isMoney((string) $f), ARRAY_FILTER_USE_KEY);
    }

    /** The same details with every amount of money hidden. */
    public static function masked(mixed $details): mixed
    {
        if (! is_array($details)) {
            return $details;
        }
        foreach ($details as $k => $v) {
            $details[$k] = is_string($k) && self::isMoney($k) ? '***' : self::masked($v);
        }

        return $details;
    }
}
