<?php
/**
 * REST routes under /wp-json/hulo-business-credit/v1 for headless
 * storefronts and scripts. Customer routes need a signed-in user (cookie +
 * wp_rest nonce, or application passwords); admin routes need
 * manage_options (or manage_woocommerce with WooCommerce).
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Rest
{
    public const NS = 'hulo-business-credit/v1';

    public static function hooks(): void
    {
        add_action('rest_api_init', [self::class, 'routes']);
    }

    /**
     * Customer routes: a signed-in user with the basic `read` capability.
     * REST cookie authentication also needs the wp_rest nonce, and every
     * route works only on the user's own account (Accounts::resolve).
     */
    public static function customer(): bool
    {
        return is_user_logged_in() && current_user_can('read');
    }

    public static function admin(): bool
    {
        return \HuloGlobal\WooCommerce\BusinessCredit\Plugin::canManage();
    }

    /** Run a callback and turn BcError into a REST error. */
    public static function wrap(callable $fn)
    {
        try {
            return rest_ensure_response($fn());
        } catch (BcError $e) {
            return $e->toWpError();
        }
    }

    public static function routes(): void
    {
        register_rest_route(self::NS, '/my/account', ['methods' => 'GET', 'permission_callback' => [self::class, 'customer'], 'callback' => [self::class, 'myAccount']]);
        register_rest_route(self::NS, '/my/invoices', ['methods' => 'GET', 'permission_callback' => [self::class, 'customer'], 'callback' => [self::class, 'myInvoices']]);
        register_rest_route(self::NS, '/my/statement', ['methods' => 'GET', 'permission_callback' => [self::class, 'customer'], 'callback' => [self::class, 'myStatement']]);
        register_rest_route(self::NS, '/my/invoices/(?P<id>\\d+)', ['methods' => 'GET', 'permission_callback' => [self::class, 'customer'], 'callback' => [self::class, 'myInvoice']]);
        register_rest_route(self::NS, '/my/invoices/(?P<id>\\d+)/pay-link', ['methods' => 'POST', 'permission_callback' => [self::class, 'customer'], 'callback' => [self::class, 'myInvoicePayLink']]);
        register_rest_route(self::NS, '/my/settlements', ['methods' => 'GET', 'permission_callback' => [self::class, 'customer'], 'callback' => [self::class, 'mySettlements']]);
        register_rest_route(self::NS, '/my/ledger', ['methods' => 'GET', 'permission_callback' => [self::class, 'customer'], 'callback' => [self::class, 'myLedger']]);
        register_rest_route(self::NS, '/my/application', ['methods' => 'GET', 'permission_callback' => [self::class, 'customer'], 'callback' => [self::class, 'myApplication']]);
        register_rest_route(self::NS, '/my/application/withdraw', ['methods' => 'POST', 'permission_callback' => [self::class, 'customer'], 'callback' => [self::class, 'myApplicationWithdraw']]);
        register_rest_route(self::NS, '/dashboard', ['methods' => 'GET', 'permission_callback' => [self::class, 'admin'], 'callback' => static fn() => rest_ensure_response(Statements::dashboard())]);
        register_rest_route(self::NS, '/dunning/run', ['methods' => 'POST', 'permission_callback' => [self::class, 'admin'], 'callback' => static fn() => rest_ensure_response(Dunning::run(time(), 'rest'))]);
        do_action('hulo_business_credit_rest_routes', self::NS);
    }

    // ── what a customer may see ──────────────────────────────────────────
    // Customer routes return these fields only. The site owner's own notes
    // (account notes, review notes, invoice notes), who approved or decided
    // (admin user names), the applicant's IP address and internal ids stay
    // in the admin.

    private const ACCOUNT_FIELDS = ['id', 'status', 'currency', 'credit_limit', 'terms_days', 'require_po', 'company_name', 'company_number', 'vat_number', 'billing_email', 'hold_reason', 'approved_at', 'created_at'];
    private const INVOICE_FIELDS = ['id', 'invoice_number', 'source', 'order_id', 'order_number', 'currency', 'amount', 'late_fee', 'paid', 'balance', 'status', 'issued_at', 'due_at', 'paid_at', 'purchase_order', 'line_items', 'created_at'];
    private const APPLICATION_FIELDS = ['id', 'status', 'company_name', 'requested_limit', 'requested_terms', 'currency', 'created_at', 'decided_at', 'decision_note'];
    private const LINE_FIELDS = ['date', 'type', 'reference', 'description', 'debit', 'credit', 'balance', 'invoice_id'];
    private const SETTLEMENT_FIELDS = ['id', 'method', 'status', 'amount', 'currency', 'reference', 'received_at', 'unallocated', 'refunded'];
    private const LEDGER_FIELDS = ['id', 'kind', 'amount', 'currency', 'invoice_id', 'invoice_number', 'reference', 'created_at'];

    /** A credit account as its holder and members see it. */
    public static function accountOut(?array $a): ?array
    {
        return $a ? array_intersect_key($a, array_flip(self::ACCOUNT_FIELDS)) + ['account_ref' => Repo::ref($a)] : null;
    }

    /** An invoice as the customer sees it, with its balance and days overdue. */
    public static function invoiceOut(array $i, ?int $now = null): array
    {
        $i = Repo::withBalance($i);
        return array_intersect_key($i, array_flip(self::INVOICE_FIELDS)) + ['days_overdue' => CreditMath::daysPastDue($i, $now ?? time())];
    }

    /** The applicant's own view of an application: what they asked for and the decision. */
    public static function applicationOut(?array $app): ?array
    {
        return $app ? array_intersect_key($app, array_flip(self::APPLICATION_FIELDS)) : null;
    }

    /** A statement (Statements::build) with the account and open invoices as the customer sees them. */
    public static function statementOut(array $st): array
    {
        $st['account'] = self::accountOut($st['account']);
        $st['lines'] = array_map(static fn(array $l) => array_intersect_key($l, array_flip(self::LINE_FIELDS)), $st['lines']);
        $st['open_invoices'] = array_map(static fn(array $i) => self::invoiceOut($i, (int) $st['generated_at']), $st['open_invoices']);
        return $st;
    }

    public static function myAccount(): \WP_REST_Response
    {
        $uid = get_current_user_id();
        $r = Accounts::resolve($uid);
        if (!$r) {
            return rest_ensure_response(['account' => null, 'availability' => null, 'role' => null, 'application' => self::applicationOut(Accounts::latestApplication($uid))]);
        }
        $a = $r['account'];
        return rest_ensure_response([
            'account' => self::accountOut($a),
            'availability' => Repo::availability($a),
            'role' => $r['role'],
            'is_owner' => $r['is_owner'],
        ]);
    }

    public static function myInvoices(\WP_REST_Request $req)
    {
        global $wpdb;
        $r = Accounts::resolve(get_current_user_id());
        if (!$r) {
            return rest_ensure_response(['account' => null, 'items' => []]);
        }
        $status = sanitize_key((string) $req->get_param('status'));
        $t = Util::table('invoice');
        $rows = $status === 'open_any'
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
            ? Repo::normAll($wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE account_id = %d AND status IN ('open','part_paid','overdue') ORDER BY due_at ASC LIMIT 200", $t, (int) $r['account']['id']), ARRAY_A))
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
            : Repo::normAll($wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE account_id = %d ORDER BY issued_at DESC LIMIT 200', $t, (int) $r['account']['id']), ARRAY_A));
        $now = time();
        return rest_ensure_response(['items' => array_map(static fn(array $i) => self::invoiceOut($i, $now), $rows)]);
    }

    public static function myStatement(\WP_REST_Request $req)
    {
        $r = Accounts::resolve(get_current_user_id());
        if (!$r) {
            return new \WP_Error('hulo_bc_no_account', __('No credit account.', 'hulo-business-credit'), ['status' => 404]);
        }
        $from = Util::ts(sanitize_text_field((string) $req->get_param('from')));
        $toRaw = sanitize_text_field((string) $req->get_param('to'));
        $to = Util::ts($toRaw);
        if ($to !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toRaw)) {
            $to += Util::DAY - 1; // a date ends at the end of that day, as on the account page
        }
        return rest_ensure_response(self::statementOut(Statements::build((int) $r['account']['id'], $from, $to)));
    }

    /** A settlement as the customer sees it: no internal note, provider id or admin user name. */
    public static function settlementOut(array $s): array
    {
        $alloc = is_array($s['allocations'] ?? null) ? $s['allocations'] : Util::json($s['allocations'] ?? '[]');
        $out = array_intersect_key($s, array_flip(self::SETTLEMENT_FIELDS));
        $out['allocations'] = array_values(array_map(static fn($a) => ['invoice_id' => (int) ($a['invoice_id'] ?? 0), 'amount' => (int) ($a['amount'] ?? 0)], array_filter((array) $alloc, 'is_array')));
        return $out;
    }

    /** A ledger row as the customer sees it: no note or admin user name. */
    public static function ledgerOut(array $l): array
    {
        return array_intersect_key($l, array_flip(self::LEDGER_FIELDS));
    }

    /** The signed-in customer's account (as holder or member), or a 404 error. */
    private static function mine(): array
    {
        $r = Accounts::resolve(get_current_user_id());
        if (!$r) {
            throw new BcError('no_account', esc_html__('No credit account.', 'hulo-business-credit'), 404);
        }
        return $r;
    }

    /** One invoice of the customer's account, with its lines and the money booked against it. */
    public static function myInvoice(\WP_REST_Request $req)
    {
        return self::wrap(static function () use ($req): array {
            global $wpdb;
            $r = self::mine();
            $inv = AccountPage::ownInvoice($r, absint($req['id']));
            if (!$inv) {
                throw new BcError('invoice_not_found', esc_html__('Invoice not found.', 'hulo-business-credit'), 404);
            }
            $out = self::invoiceOut($inv);
            $out['line_items'] = array_values(array_map(static fn($l) => [
                'description' => (string) ($l['description'] ?? ''), 'qty' => $l['qty'] ?? 1, 'unit' => (int) ($l['unit'] ?? 0), 'total' => (int) ($l['total'] ?? 0),
            ], array_filter(Util::json($inv['line_items'] ?? '[]'), 'is_array')));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
            $rows = Repo::normAll($wpdb->get_results($wpdb->prepare('SELECT l.*, i.invoice_number FROM %i l JOIN %i i ON i.id = l.invoice_id WHERE l.invoice_id = %d ORDER BY l.id ASC', Util::table('ledger'), Util::table('invoice'), (int) $inv['id']), ARRAY_A));
            $out['ledger'] = array_map([self::class, 'ledgerOut'], $rows);
            $out['can_pay_online'] = $out['balance'] > 0 && CreditMath::isOpen($inv['status']) && $r['role'] !== 'viewer' && Payments::available();
            $out['remittance_text'] = $out['balance'] > 0 ? (string) Settings::get()['remittance_text'] : '';
            return $out;
        });
    }

    /** A HULO Payments link for the balance of one invoice (needs HULO Payments; viewers cannot pay). */
    public static function myInvoicePayLink(\WP_REST_Request $req)
    {
        return self::wrap(static function () use ($req): array {
            $r = self::mine();
            if (!RateLimit::hit('rest_pay_' . get_current_user_id(), 20, HOUR_IN_SECONDS)) {
                throw new BcError('rate_limited', esc_html__('Too many requests — please try again later.', 'hulo-business-credit'), 429);
            }
            if ($r['role'] === 'viewer') {
                throw new BcError('forbidden', esc_html__('Your role on this account cannot pay invoices.', 'hulo-business-credit'), 403);
            }
            $id = absint($req['id']);
            if (!AccountPage::ownInvoice($r, $id)) {
                throw new BcError('invoice_not_found', esc_html__('Invoice not found.', 'hulo-business-credit'), 404);
            }
            $back = AccountPage::invoiceUrl($id);
            $ret = wp_validate_redirect(esc_url_raw((string) $req->get_param('return_url')), $back);
            $l = Payments::payLink($id, (int) $r['account']['id'], $ret, 'customer:' . get_current_user_id());
            return ['url' => $l['url']];
        });
    }

    /** Money received on the customer's account, newest first (write-offs are not payments). */
    public static function mySettlements(\WP_REST_Request $req)
    {
        return self::wrap(static function () use ($req): array {
            global $wpdb;
            $r = self::mine();
            $per = Util::int($req->get_param('per_page'), 1, 100, 50);
            $page = Util::int($req->get_param('page'), 1, 100000, 1);
            $t = Util::table('settlement');
            $aid = (int) $r['account']['id'];
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
            $rows = Repo::normAll($wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE account_id = %d AND method <> 'write_off' ORDER BY received_at DESC, id DESC LIMIT %d OFFSET %d", $t, $aid, $per, ($page - 1) * $per), ARRAY_A));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
            $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE account_id = %d AND method <> 'write_off'", $t, $aid));
            return ['items' => array_map([self::class, 'settlementOut'], $rows), 'total' => $total, 'page' => $page, 'per_page' => $per, 'funds_held' => Repo::creditBalance($aid), 'currency' => $r['account']['currency']];
        });
    }

    /** The account's ledger, newest first, with the running balance owed. */
    public static function myLedger(\WP_REST_Request $req)
    {
        return self::wrap(static function () use ($req): array {
            $r = self::mine();
            $per = Util::int($req->get_param('per_page'), 1, 100, 50);
            $page = Util::int($req->get_param('page'), 1, 100000, 1);
            $l = Settlements::ledger((int) $r['account']['id'], $page, $per);
            return ['items' => array_map([self::class, 'ledgerOut'], $l['items']), 'total' => $l['total'], 'balance' => $l['balance'], 'page' => $page, 'per_page' => $per, 'currency' => $r['account']['currency']];
        });
    }

    /** The customer's latest application and whether they may apply now. */
    public static function myApplication(): \WP_REST_Response
    {
        $uid = get_current_user_id();
        return rest_ensure_response(['application' => self::applicationOut(Accounts::latestApplication($uid)), 'can_apply' => Applications::canApply($uid)]);
    }

    /** Withdraw the customer's pending application. */
    public static function myApplicationWithdraw()
    {
        return self::wrap(static function (): array {
            if (!RateLimit::hit('rest_withdraw_' . get_current_user_id(), 10, HOUR_IN_SECONDS)) {
                throw new BcError('rate_limited', esc_html__('Too many requests — please try again later.', 'hulo-business-credit'), 429);
            }
            $app = Accounts::withdraw(get_current_user_id());
            if (!$app) {
                throw new BcError('no_pending_application', esc_html__('You have no pending application.', 'hulo-business-credit'), 404);
            }
            return ['application' => self::applicationOut($app)];
        });
    }
}
