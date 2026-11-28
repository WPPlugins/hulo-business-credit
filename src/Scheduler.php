<?php
/**
 * Background jobs: Action Scheduler when it is available (bundled with
 * WooCommerce), otherwise WP-Cron. The rest of the plugin only calls these.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Scheduler
{
    public const GROUP = 'hulo-business-credit';

    public static function actionScheduler(): bool
    {
        return function_exists('as_schedule_recurring_action') && function_exists('as_next_scheduled_action') && did_action('action_scheduler_init');
    }

    /** Make sure $hook runs daily, first at $firstTs. */
    public static function ensureDaily(string $hook, int $firstTs): void
    {
        if (self::actionScheduler()) {
            if (as_next_scheduled_action($hook, [], self::GROUP) === false) {
                as_schedule_recurring_action($firstTs, DAY_IN_SECONDS, $hook, [], self::GROUP);
            }
            wp_clear_scheduled_hook($hook);
            return;
        }
        if (!wp_next_scheduled($hook)) {
            wp_schedule_event($firstTs, 'daily', $hook);
        }
    }

    public static function next(string $hook): ?int
    {
        if (self::actionScheduler()) {
            $n = as_next_scheduled_action($hook, [], self::GROUP);
            return is_int($n) ? $n : null;
        }
        $n = wp_next_scheduled($hook);
        return $n ? (int) $n : null;
    }

    public static function clear(string $hook): void
    {
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions($hook, [], self::GROUP);
        }
        wp_clear_scheduled_hook($hook);
    }
}
