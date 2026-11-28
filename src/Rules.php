<?php
/**
 * Pure rules: calendar months and credit review dates.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Rules
{
    /** Calendar months, clamped to the target month's last day (31 Jan + 1 → 28/29 Feb). */
    public static function addMonths(int $ts, int $months): int
    {
        $y = (int) gmdate('Y', $ts);
        $m = (int) gmdate('n', $ts);
        $d = (int) gmdate('j', $ts);
        $total = $y * 12 + ($m - 1) + $months;
        $ny = intdiv($total, 12);
        $nm = $total % 12 + 1;
        $last = (int) gmdate('t', gmmktime(0, 0, 0, $nm, 1, $ny));
        return gmmktime((int) gmdate('G', $ts), (int) gmdate('i', $ts), (int) gmdate('s', $ts), $nm, min($d, $last), $ny);
    }

    public static function initialReviewAt(int $now, int $months): ?int
    {
        return $months > 0 ? self::addMonths($now, $months) : null;
    }

    /** reviewAt + cycle; restarts from now when that is still in the past. */
    public static function nextReviewAt(?int $current, int $now, int $months): ?int
    {
        if ($months <= 0) {
            return null;
        }
        $next = self::addMonths($current ?? $now, $months);
        return $next > $now ? $next : self::addMonths($now, $months);
    }

    public static function isReviewDue(?int $reviewAt, string $status, int $now): bool
    {
        return $reviewAt !== null && $status !== 'closed' && $reviewAt <= $now;
    }
}
