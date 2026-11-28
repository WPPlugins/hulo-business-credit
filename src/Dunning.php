<?php
/**
 * The daily pass (Action Scheduler or WP-Cron, at the "daily at" time in the site's
 * time zone): expire temporary limits, mark overdue invoices, flag credit
 * reviews and apply held funds. Extensions hook `hulo_business_credit_daily`
 * for steps of their own. One run at a time
 * (MySQL lock); each run is recorded in the dunning_run table.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Dunning
{
    public const HOOK = 'hulo_business_credit_daily_run';
    public const GROUP = 'hulo-business-credit';
    public const REVIEW_REPEAT_DAYS = 30;
    private const BATCH = 200;

    public static function hooks(): void
    {
        add_action(self::HOOK, [self::class, 'cron']);
        add_action('init', [self::class, 'ensureScheduled'], 20);
    }

    public static function ensureScheduled(): void
    {
        Scheduler::ensureDaily(self::HOOK, Schedule::nextDailyAt((string) Settings::get()['daily_at'], time()));
    }

    public static function reschedule(): void
    {
        Scheduler::clear(self::HOOK);
        self::ensureScheduled();
    }

    public static function cron($trigger = 'cron'): void
    {
        self::run(time(), is_string($trigger) ? $trigger : 'cron');
    }

    public static function emptyReport(int $now, string $trigger): array
    {
        return [
            'ran_at' => $now, 'trigger' => $trigger, 'scanned' => 0, 'marked_overdue' => 0, 'temp_limits_expired' => 0, 'reviews_due' => 0,
            'credit_applied' => 0, 'errors' => 0, 'error_details' => [], 'skipped' => [],
        ];
    }

    /** @return array the report, or ['locked' => true] when another run holds the lock */
    public static function run(?int $now = null, string $trigger = 'manual'): array
    {
        global $wpdb;
        $now ??= time();
        if (!Repo::lock('dunning', 0)) {
            update_option('hulo_business_credit_last_run', ['trigger' => $trigger, 'at' => time(), 'outcome' => 'locked'], false);
            return ['locked' => true];
        }
        $report = self::emptyReport($now, $trigger);
        $fail = static function (string $what, \Throwable $e) use (&$report): void {
            $report['errors']++;
            if (count($report['error_details']) < 20) {
                $report['error_details'][] = $what . ': ' . $e->getMessage();
            }
        };
        try {
            try {
                $report['temp_limits_expired'] = Accounts::expireTempLimits($now);
            } catch (\Throwable $e) {
                $fail('temp limits', $e);
            }
            self::markOverdue($now, $report, $fail);
            self::reviews($now, $report, $fail);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
            foreach (Repo::normAll($wpdb->get_results($wpdb->prepare("SELECT DISTINCT s.account_id FROM %i s JOIN %i i ON i.account_id = s.account_id AND i.status IN ('open','part_paid','overdue')
                WHERE s.status = 'completed' AND s.unallocated > 0", Util::table('settlement'), Util::table('invoice')), ARRAY_A)) as $r) {
                try {
                    $report['credit_applied'] += Settlements::applyCredit((int) $r['account_id'], 'system')['applied'];
                } catch (\Throwable $e) {
                    $fail('apply credit ' . $r['account_id'], $e);
                }
            }
            /** Steps added by an extension run here and may add counts of their own to $report. */
            do_action_ref_array('hulo_business_credit_daily', [&$report, $now]);
        } finally {
            Repo::unlock('dunning');
        }
        Repo::insert('dunning_run', [
            'day' => gmdate('Y-m-d', $now), 'ran_at' => Util::sql(time()), 'trigger_name' => mb_substr($trigger, 0, 16),
            'marked_overdue' => (int) $report['marked_overdue'], 'errors' => (int) $report['errors'],
            'report' => wp_json_encode($report),
        ]);
        update_option('hulo_business_credit_last_run', ['trigger' => $trigger, 'at' => time(), 'outcome' => 'completed', 'report' => $report], false);
        return $report;
    }

    private static function markOverdue(int $now, array &$report, callable $fail): void
    {
        global $wpdb;
        $last = 0;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
            $rows = Repo::normAll($wpdb->get_results($wpdb->prepare("SELECT i.*, a.grace_days AS account_grace FROM %i i JOIN %i a ON a.id = i.account_id
                WHERE i.status IN ('open','part_paid') AND i.id > %d ORDER BY i.id ASC LIMIT %d", Util::table('invoice'), Util::table('account'), $last, self::BATCH), ARRAY_A));
            foreach ($rows as $inv) {
                $last = $inv['id'];
                $report['scanned']++;
                try {
                    $grace = (int) $inv['account_grace'] > 0 ? (int) $inv['account_grace'] : (int) Settings::get()['grace_days'];
                    $late = Schedule::isOverdue((int) Util::ts($inv['due_at']), $grace, $now);
                    /** Filters whether an open invoice is late on this day. */
                    $late = (bool) apply_filters('hulo_business_credit_invoice_late', $late, $inv, $grace, $now);
                    if ($late && CreditMath::balance($inv) > 0) {
                        Repo::update('invoice', ['status' => 'overdue', 'updated_at' => Util::sql($now)], ['id' => $inv['id']]);
                        Repo::event($inv['account_id'], 'invoice.overdue', ['invoice_id' => $inv['id'], 'invoice_number' => $inv['invoice_number'], 'days_overdue' => Schedule::daysSinceDue((int) Util::ts($inv['due_at']), $now)], 'system');
                        $report['marked_overdue']++;
                    }
                } catch (\Throwable $e) {
                    $fail('overdue ' . $inv['id'], $e);
                }
            }
        } while (count($rows) === self::BATCH);
    }

    private static function reviews(int $now, array &$report, callable $fail): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $rows = Repo::normAll($wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE status <> 'closed' AND review_at IS NOT NULL AND review_at <= %s
            AND (review_notified_at IS NULL OR review_notified_at <= %s) LIMIT 500", Util::table('account'), Util::sql($now), Util::sql($now - self::REVIEW_REPEAT_DAYS * Util::DAY)), ARRAY_A));
        foreach ($rows as $a) {
            try {
                Repo::update('account', ['review_notified_at' => Util::sql($now)], ['id' => $a['id']]);
                Repo::event($a['id'], 'account.review_due', ['review_at' => $a['review_at'], 'company_name' => $a['company_name']], 'system');
                do_action('hulo_business_credit_review_due', $a);
                $report['reviews_due']++;
            } catch (\Throwable $e) {
                $fail('review ' . $a['id'], $e);
            }
        }
    }
}
