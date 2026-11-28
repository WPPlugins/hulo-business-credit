<?php
/**
 * Admin REST routes under /wp-json/hulo-business-credit/v1/admin for
 * scripts and back-office tools. Every route needs manage_options (or
 * manage_woocommerce with WooCommerce) and the usual REST authentication
 * (cookie + wp_rest nonce, or an application password).
 *
 * Writes run the same handlers as the admin forms (Admin\Actions), with the
 * same fields sanitised the same way, so a REST call and a form post do the
 * same thing. Money sent in is a decimal amount in the account's currency,
 * as typed in the admin ("1250.00"); money sent back is in minor units.
 * Add-ons keep their own routes.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

use HuloGlobal\WooCommerce\BusinessCredit\Admin\Actions;

defined('ABSPATH') || exit;

final class AdminRest
{
    public static function hooks(): void
    {
        add_action('hulo_business_credit_rest_routes', [self::class, 'routes']);
    }

    public static function routes(string $ns): void
    {
        $id = '(?P<id>\d+)';
        $r = static function (string $path, string $method, callable $cb) use ($ns): void {
            register_rest_route($ns, '/admin' . $path, ['methods' => $method, 'permission_callback' => [Rest::class, 'admin'], 'callback' => $cb]);
        };
        // Reads.
        $r('/accounts', 'GET', [self::class, 'accounts']);
        $r("/accounts/$id", 'GET', [self::class, 'account']);
        $r("/accounts/$id/ledger", 'GET', [self::class, 'ledger']);
        $r("/accounts/$id/statement", 'GET', [self::class, 'statement']);
        $r("/accounts/$id/members", 'GET', static fn(\WP_REST_Request $q) => Rest::wrap(static fn() => ['items' => Accounts::members(Repo::mustAccount(absint($q['id']))['id'])]));
        $r("/accounts/$id/limit-history", 'GET', static fn(\WP_REST_Request $q) => Rest::wrap(static fn() => ['items' => self::rows('limit_change', Repo::mustAccount(absint($q['id']))['id'])]));
        $r("/accounts/$id/events", 'GET', static fn(\WP_REST_Request $q) => Rest::wrap(static fn() => ['items' => self::rows('event', Repo::mustAccount(absint($q['id']))['id'])]));
        $r('/invoices', 'GET', [self::class, 'invoices']);
        $r("/invoices/$id", 'GET', [self::class, 'invoice']);
        $r('/settlements', 'GET', [self::class, 'settlements']);
        $r("/settlements/$id", 'GET', static fn(\WP_REST_Request $q) => Rest::wrap(static fn() => Settlements::get(absint($q['id']))));
        $r('/applications', 'GET', [self::class, 'applications']);
        $r("/applications/$id", 'GET', static fn(\WP_REST_Request $q) => Rest::wrap(static fn() => Accounts::application(absint($q['id']))));
        $r('/settings', 'GET', static fn() => rest_ensure_response(Settings::get()));

        // Writes: path => [admin action, id parameter name, how to answer].
        $acct = static fn(array $p) => ['account' => Repo::account((int) $p['account_id'])];
        $inv = static fn(array $p) => ['invoice' => Repo::withBalance(Repo::invoice((int) $p['invoice_id']))];
        $writes = [
            ["/accounts/$id", 'update_account', 'account_id', $acct],
            ["/accounts/$id/status", 'account_status', 'account_id', $acct],
            ["/accounts/$id/limit", 'account_limit', 'account_id', $acct],
            ["/accounts/$id/review", 'account_review', 'account_id', $acct],
            ["/accounts/$id/members", 'member_add', 'account_id', static fn(array $p) => ['items' => Accounts::members((int) $p['account_id'])]],
            ["/accounts/$id/apply-credit", 'apply_credit', 'account_id', $acct],
            ["/accounts/$id/withdraw", 'withdraw', 'account_id', $acct],
            ["/invoices/$id/fee", 'invoice_fee', 'invoice_id', $inv],
            ["/invoices/$id/write-off", 'invoice_write_off', 'invoice_id', $inv],
            ["/invoices/$id/void", 'invoice_void', 'invoice_id', $inv],
            ["/invoices/$id/credit-note", 'invoice_credit_note', 'invoice_id', $inv],
            ["/invoices/$id/remind", 'invoice_remind', 'invoice_id', $inv],
            ["/settlements/$id/refund", 'refund_settlement', 'id', static fn(array $p) => ['settlement' => Settlements::get((int) $p['id'])]],
            ["/applications/$id/approve", 'approve_application', 'id', static fn(array $p) => ['application' => Accounts::application((int) $p['id'])]],
            ["/applications/$id/reject", 'reject_application', 'id', static fn(array $p) => ['application' => Accounts::application((int) $p['id'])]],
            ['/settlements', 'record_settlement', null, static fn(array $p) => ['account' => Repo::account((int) ($p['account_id'] ?? 0))]],
            ['/applications', 'create_application', null, static fn() => []],
            ['/dunning/run', 'run_daily', null, static fn() => []],
        ];
        foreach ($writes as [$path, $do, $idName, $answer]) {
            $r($path, 'POST', static fn(\WP_REST_Request $q) => self::run($do, $q, $idName, $answer));
        }
        $r("/accounts/$id/members/(?P<member_id>\d+)", 'POST', static fn(\WP_REST_Request $q) => self::run('member_role', $q, 'account_id', static fn(array $p) => ['items' => Accounts::members((int) $p['account_id'])]));
        $r("/accounts/$id/members/(?P<member_id>\d+)", 'DELETE', static fn(\WP_REST_Request $q) => self::run('member_remove', $q, 'account_id', static fn(array $p) => ['items' => Accounts::members((int) $p['account_id'])]));
        $r("/invoices/$id/pay-link", 'POST', [self::class, 'payLink']);
        $r('/accounts', 'POST', [self::class, 'createAccount']);
        $r("/accounts/$id/invoices", 'POST', [self::class, 'raiseInvoice']);
        $r('/settings', 'POST', [self::class, 'saveSettings']);
    }

    /**
     * The fields of admin action $do from a REST request, each sanitised for
     * its type exactly as Actions::read does for a form post. Booleans are
     * present ('1') only when true.
     */
    public static function params(string $do, \WP_REST_Request $q): array
    {
        $out = [];
        foreach ((array) (Actions::fields()[$do] ?? []) as $name => $type) {
            $v = $q->get_param($name);
            if ($v === null) {
                continue;
            }
            switch ($type) {
                case 'int':
                    $out[$name] = absint($v);
                    break;
                case 'key':
                    $out[$name] = sanitize_key((string) $v);
                    break;
                case 'email':
                    $out[$name] = sanitize_email(sanitize_text_field((string) $v));
                    break;
                case 'textarea':
                    $out[$name] = sanitize_textarea_field((string) $v);
                    break;
                case 'bool':
                    if (rest_sanitize_boolean($v)) {
                        $out[$name] = '1';
                    }
                    break;
                case 'lines':
                    $rows = [];
                    foreach (is_array($v) ? $v : [] as $row) {
                        if (is_array($row)) {
                            $rows[] = ['description' => sanitize_text_field((string) ($row['description'] ?? '')), 'qty' => sanitize_text_field((string) ($row['qty'] ?? '1')), 'unit' => sanitize_text_field((string) ($row['unit'] ?? ''))];
                        }
                    }
                    $out[$name] = $rows;
                    break;
                default:
                    $out[$name] = is_scalar($v) ? sanitize_text_field((string) $v) : '';
            }
        }
        return $out;
    }

    /** Run admin action $do with the request's fields; answer with its message plus $answer($fields). */
    public static function run(string $do, \WP_REST_Request $q, ?string $idName, callable $answer)
    {
        $handlers = Actions::handlers();
        if (!isset($handlers[$do])) {
            return new \WP_Error('hulo_bc_unknown_action', __('Unknown action.', 'hulo-business-credit'), ['status' => 404]);
        }
        $p = self::params($do, $q);
        if ($idName !== null) {
            $p[$idName] = absint($q['id']);
        }
        if (isset($q['member_id'])) {
            $p['member_id'] = absint($q['member_id']);
        }
        return Rest::wrap(static fn() => ['message' => (string) call_user_func($handlers[$do], $p)] + (array) $answer($p));
    }

    private static function page(\WP_REST_Request $q, int $max = 200): array
    {
        $per = Util::int($q->get_param('per_page'), 1, $max, 50);
        $page = Util::int($q->get_param('page'), 1, 100000, 1);
        return [$per, ($page - 1) * $per, $page];
    }

    /** Newest rows of one of the account's history tables (limit_change, event). */
    private static function rows(string $table, int $accountId): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        return Repo::normAll($wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE account_id = %d ORDER BY id DESC LIMIT 100', Util::table($table), $accountId), ARRAY_A));
    }

    /** Accounts, filtered as on the admin Accounts tab: status, s (company, e-mail or name), review_due=1. */
    public static function accounts(\WP_REST_Request $q): \WP_REST_Response
    {
        global $wpdb;
        [$per, $off, $page] = self::page($q);
        $status = sanitize_key((string) $q->get_param('status'));
        $status = in_array($status, Accounts::STATUSES, true) ? $status : '';
        $search = sanitize_text_field((string) $q->get_param('s'));
        $reviewDue = absint($q->get_param('review_due')) === 1 ? 1 : 0;
        $like = '%' . $wpdb->esc_like($search) . '%';
        $now = Util::nowSql();
        // Each filter is off while its first argument is empty / 0.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $rows = Repo::normAll($wpdb->get_results($wpdb->prepare(
            "SELECT a.*, u.user_email FROM %i a LEFT JOIN %i u ON u.ID = a.customer_id
            WHERE (%s = '' OR a.status = %s)
              AND (%d = 0 OR (a.status <> 'closed' AND a.review_at IS NOT NULL AND a.review_at <= %s))
              AND (%s = '' OR a.company_name LIKE %s OR u.user_email LIKE %s OR u.display_name LIKE %s)
            ORDER BY a.id DESC LIMIT %d OFFSET %d",
            Util::table('account'), $wpdb->users, $status, $status, $reviewDue, $now, $search, $like, $like, $like, $per, $off
        ), ARRAY_A));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i a LEFT JOIN %i u ON u.ID = a.customer_id
            WHERE (%s = '' OR a.status = %s)
              AND (%d = 0 OR (a.status <> 'closed' AND a.review_at IS NOT NULL AND a.review_at <= %s))
              AND (%s = '' OR a.company_name LIKE %s OR u.user_email LIKE %s OR u.display_name LIKE %s)",
            Util::table('account'), $wpdb->users, $status, $status, $reviewDue, $now, $search, $like, $like, $like
        ));
        $items = array_map(static fn(array $a) => $a + ['availability' => Repo::availability($a)], $rows);
        return rest_ensure_response(['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    public static function account(\WP_REST_Request $q)
    {
        return Rest::wrap(static function () use ($q): array {
            $a = Repo::mustAccount(absint($q['id']));
            return ['account' => $a, 'availability' => Repo::availability($a), 'customer' => Util::customer((int) $a['customer_id']), 'members' => Accounts::members((int) $a['id']),
                'open_invoices' => array_map([Repo::class, 'withBalance'], Repo::openInvoices((int) $a['id'])), 'funds_held' => Repo::creditBalance((int) $a['id'])];
        });
    }

    public static function ledger(\WP_REST_Request $q)
    {
        return Rest::wrap(static function () use ($q): array {
            $a = Repo::mustAccount(absint($q['id']));
            [$per, , $page] = self::page($q, 100);
            return Settlements::ledger((int) $a['id'], $page, $per) + ['page' => $page, 'per_page' => $per];
        });
    }

    /** Statement for a period (from / to as YYYY-MM-DD; default: the last full month and this one). */
    public static function statement(\WP_REST_Request $q)
    {
        return Rest::wrap(static function () use ($q): array {
            $a = Repo::mustAccount(absint($q['id']));
            $from = Util::ts(sanitize_text_field((string) $q->get_param('from')));
            $toRaw = sanitize_text_field((string) $q->get_param('to'));
            $to = Util::ts($toRaw);
            if ($to !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toRaw)) {
                $to += Util::DAY - 1;
            }
            return Statements::build((int) $a['id'], $from, $to);
        });
    }

    /** Invoices, filtered as on the admin Invoices tab: status ('open_any' = anything open), account_id, s. */
    public static function invoices(\WP_REST_Request $q): \WP_REST_Response
    {
        global $wpdb;
        [$per, $off, $page] = self::page($q);
        $status = sanitize_key((string) $q->get_param('status'));
        $search = sanitize_text_field((string) $q->get_param('s'));
        $account = absint($q->get_param('account_id'));
        $like = '%' . $wpdb->esc_like($search) . '%';
        // Status: '' = all, 'open_any' = anything still open, else that status. Account and search off while 0 / empty.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $rows = Repo::normAll($wpdb->get_results($wpdb->prepare(
            "SELECT i.*, a.company_name, a.customer_id AS holder FROM %i i JOIN %i a ON a.id = i.account_id
            WHERE (%s = '' OR (%s = 'open_any' AND i.status IN ('open','part_paid','overdue')) OR i.status = %s)
              AND (%d = 0 OR i.account_id = %d)
              AND (%s = '' OR i.invoice_number LIKE %s OR i.order_number LIKE %s OR i.purchase_order LIKE %s OR a.company_name LIKE %s)
            ORDER BY i.id DESC LIMIT %d OFFSET %d",
            Util::table('invoice'), Util::table('account'), $status, $status, $status, $account, $account, $search, $like, $like, $like, $like, $per, $off
        ), ARRAY_A));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i i JOIN %i a ON a.id = i.account_id
            WHERE (%s = '' OR (%s = 'open_any' AND i.status IN ('open','part_paid','overdue')) OR i.status = %s)
              AND (%d = 0 OR i.account_id = %d)
              AND (%s = '' OR i.invoice_number LIKE %s OR i.order_number LIKE %s OR i.purchase_order LIKE %s OR a.company_name LIKE %s)",
            Util::table('invoice'), Util::table('account'), $status, $status, $status, $account, $account, $search, $like, $like, $like, $like
        ));
        $now = time();
        $items = array_map(static fn(array $i) => Repo::withBalance($i) + ['days_overdue' => CreditMath::daysPastDue(Repo::withBalance($i), $now)], $rows);
        return rest_ensure_response(['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    public static function invoice(\WP_REST_Request $q)
    {
        return Rest::wrap(static function () use ($q): array {
            global $wpdb;
            $inv = Repo::withBalance(Repo::mustInvoice(absint($q['id'])));
            $inv['line_items'] = Util::json($inv['line_items'] ?? '[]');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
            $ledger = Repo::normAll($wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE invoice_id = %d ORDER BY id ASC', Util::table('ledger'), (int) $inv['id']), ARRAY_A));
            return ['invoice' => $inv + ['days_overdue' => CreditMath::daysPastDue($inv, time())], 'ledger' => $ledger, 'account' => Repo::account((int) $inv['account_id'])];
        });
    }

    /** Settlements, newest first; account_id and method filter. */
    public static function settlements(\WP_REST_Request $q): \WP_REST_Response
    {
        global $wpdb;
        [$per, $off, $page] = self::page($q);
        $account = absint($q->get_param('account_id'));
        $method = sanitize_key((string) $q->get_param('method'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $rows = Repo::normAll($wpdb->get_results($wpdb->prepare(
            "SELECT s.*, a.company_name, a.customer_id FROM %i s JOIN %i a ON a.id = s.account_id
            WHERE (%d = 0 OR s.account_id = %d) AND (%s = '' OR s.method = %s) ORDER BY s.id DESC LIMIT %d OFFSET %d",
            Util::table('settlement'), Util::table('account'), $account, $account, $method, $method, $per, $off
        ), ARRAY_A));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i s WHERE (%d = 0 OR s.account_id = %d) AND (%s = '' OR s.method = %s)", Util::table('settlement'), $account, $account, $method, $method));
        foreach ($rows as &$s) {
            $s['allocations'] = Util::json($s['allocations']);
        }
        unset($s);
        return rest_ensure_response(['items' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    /** Applications, pending first; status filter. */
    public static function applications(\WP_REST_Request $q): \WP_REST_Response
    {
        global $wpdb;
        [$per, $off, $page] = self::page($q);
        $status = sanitize_key((string) $q->get_param('status'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $rows = Repo::normAll($wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE (%s = '' OR status = %s) ORDER BY (status = 'pending') DESC, id DESC LIMIT %d OFFSET %d", Util::table('application'), $status, $status, $per, $off), ARRAY_A));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE (%s = '' OR status = %s)", Util::table('application'), $status, $status));
        return rest_ensure_response(['items' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    /** A HULO Payments link for an invoice's balance, to send to the customer. */
    public static function payLink(\WP_REST_Request $q)
    {
        return Rest::wrap(static function () use ($q): array {
            $id = absint($q['id']);
            $l = Payments::payLink($id, null, AccountPage::invoiceUrl($id), Util::actor());
            return ['url' => $l['url'], 'amount' => $l['amount'], 'currency' => $l['currency']];
        });
    }

    /** Open an account for a user (customer_id, or customer = e-mail / login). */
    public static function createAccount(\WP_REST_Request $q)
    {
        $p = self::params('create_account', $q);
        return Rest::wrap(static function () use ($p): \WP_REST_Response {
            $uid = (int) ($p['customer_id'] ?? 0);
            if (!$uid && ($u = Util::findUser((string) ($p['customer'] ?? '')))) {
                $uid = (int) $u->ID;
            }
            $a = Accounts::create($uid ?: 999999999, [
                'credit_limit' => Money::parse($p['credit_limit'] ?? 0), 'terms_days' => $p['terms_days'] ?? null,
                'company_name' => $p['company_name'] ?? null, 'require_po' => !empty($p['require_po']),
            ], Util::actor());
            return new \WP_REST_Response(['account' => $a, 'availability' => Repo::availability($a)], 201);
        });
    }

    /** Raise an invoice with lines and no order (lines: [{description, qty, unit}]) and e-mail it. */
    public static function raiseInvoice(\WP_REST_Request $q)
    {
        $p = self::params('raise_invoice', $q);
        $accountId = absint($q['id']);
        return Rest::wrap(static function () use ($p, $accountId): \WP_REST_Response {
            $raw = [];
            foreach ((array) ($p['lines'] ?? []) as $l) {
                $raw[] = ['description' => $l['description'] ?? '', 'qty' => $l['qty'] ?? 1, 'unit' => Money::parse($l['unit'] ?? 0)];
            }
            $n = Accounts::normaliseLines($raw);
            $inv = Accounts::raiseInvoice($accountId, [
                'amount' => $n['total'], 'lines' => $n['lines'], 'po' => Util::str($p['po'] ?? null, 128),
                'terms_days' => $p['terms_days'] ?? null, 'notes' => $p['notes'] ?? null, 'override_limit' => !empty($p['override_limit']),
            ], Util::actor());
            return new \WP_REST_Response(['invoice' => Repo::withBalance($inv)], 201);
        });
    }

    /**
     * Change some settings: only the fields sent change (default_limit is a
     * decimal amount). Changing daily_at moves the daily pass; changing the
     * currency moves accounts with nothing booked on them, as the form does.
     */
    public static function saveSettings(\WP_REST_Request $q)
    {
        $p = self::params('save_settings', $q);
        foreach (Actions::fields()['save_settings'] ?? [] as $name => $type) {
            if ($type === 'bool' && $q->get_param($name) !== null) {
                $p[$name] = rest_sanitize_boolean($q->get_param($name));
            }
        }
        return Rest::wrap(static function () use ($p): array {
            $old = Settings::get();
            if (array_key_exists('default_limit', $p)) {
                $p['default_limit'] = Money::parse($p['default_limit']);
            }
            $oldCurrency = Money::storeCurrency();
            $new = Settings::save($p);
            if ($new['daily_at'] !== $old['daily_at']) {
                Dunning::reschedule();
            }
            $currency = Money::storeCurrency();
            $moved = $currency !== $oldCurrency ? Accounts::adoptCurrency($currency, Util::actor()) : 0;
            return ['settings' => Settings::get(), 'accounts_moved_to_currency' => $moved];
        });
    }
}
