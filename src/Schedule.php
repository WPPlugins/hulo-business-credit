<?php
/**
 * Pure date/money logic of the daily dunning pass, on whole UTC calendar
 * days so a run at 07:00 or 23:00 decides the same.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Schedule
{
    /** Whole days between the due day and today (negative before the due day). */
    public static function daysSinceDue(int $dueAt, int $now): int
    {
        return Util::daysBetween(Util::dayStart($dueAt), Util::dayStart($now));
    }

    public static function reminderKind(int $day): string
    {
        return $day < 0 ? 'reminder_before' : ($day === 0 ? 'reminder_due' : 'reminder_overdue');
    }

    public static function isOverdue(int $dueAt, int $graceDays, int $now): bool
    {
        return self::daysSinceDue($dueAt, $now) > max(0, $graceDays);
    }

    /** Next local (site time zone) HH:MM after now, as a timestamp. */
    public static function nextDailyAt(string $hhmm, int $now): int
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($hhmm), $m) || (int) $m[1] > 23 || (int) $m[2] > 59) {
            $m = [0, 7, 0];
        }
        $tz = wp_timezone();
        $d = (new \DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime((int) $m[1], (int) $m[2]);
        if ($d->getTimestamp() <= $now) {
            $d = $d->modify('+1 day');
        }
        return $d->getTimestamp();
    }
}
