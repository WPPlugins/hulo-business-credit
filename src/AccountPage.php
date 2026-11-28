<?php
/**
 * The customer's credit account page: credit position, invoices (one invoice
 * with its payments and a "pay now" link), payments, statement (with a
 * printable page) and the company members. Shown by the [hulo_business_credit]
 * shortcode or the "HULO business credit account" block on any page, and
 * under My Account when WooCommerce is active. Members see the company's
 * account.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class AccountPage
{
    public const SHORTCODE = 'hulo_business_credit';
    public const BLOCK = 'hulo/business-credit-account';

    /** Base URL override (the WooCommerce integration points it at My Account). */
    private static ?string $base = null;

    public static function hooks(): void
    {
        add_shortcode(self::SHORTCODE, [self::class, 'shortcode']);
        add_action('init', [self::class, 'registerBlock']);
        add_action('template_redirect', [self::class, 'printStatement']);
        add_action('template_redirect', [self::class, 'handle']);
        add_action('wp_enqueue_scripts', static function (): void {
            wp_register_style('hulo-business-credit', plugins_url('assets/css/frontend.css', HULO_BUSINESS_CREDIT_FILE), [], HULO_BUSINESS_CREDIT_VERSION);
        });
    }

    public static function registerBlock(): void
    {
        wp_register_script('hulo-business-credit-account-block', plugins_url('assets/js/account-block.js', HULO_BUSINESS_CREDIT_FILE), ['wp-blocks', 'wp-element', 'wp-i18n', 'wp-block-editor'], HULO_BUSINESS_CREDIT_VERSION, true);
        wp_set_script_translations('hulo-business-credit-account-block', 'hulo-business-credit');
        register_block_type(self::BLOCK, [
            'api_version' => 3,
            'title' => __('HULO business credit account', 'hulo-business-credit'),
            'category' => 'widgets',
            'supports' => ['align' => ['wide', 'full'], 'html' => false],
            'editor_script' => 'hulo-business-credit-account-block',
            'render_callback' => static fn() => '<div ' . get_block_wrapper_attributes() . '>' . self::shortcode() . '</div>',
        ]);
    }

    /**
     * Create the "Credit account" page (on activation) unless a published
     * account page is set or the site owner chose "none" in the settings. A
     * published page that already shows the account (one left by an earlier
     * install whose data was deleted, or one made by hand) is used instead.
     */
    public static function ensurePage(): void
    {
        $stored = get_option(Settings::OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        $id = (int) ($stored['account_page_id'] ?? 0);
        if ($id && get_post_status($id) === 'publish') {
            return;
        }
        if ($id === 0 && array_key_exists('account_page_id', $stored)) {
            return; // "— none —" was chosen
        }
        $id = self::existingPage() ?: wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => __('Credit account', 'hulo-business-credit'), 'post_name' => 'credit-account', 'post_content' => '<!-- wp:' . self::BLOCK . ' {"align":"wide"} /-->']);
        if ($id && !is_wp_error($id)) {
            $o = get_option(Settings::OPTION, []);
            $o = is_array($o) ? $o : [];
            $o['account_page_id'] = (int) $id;
            update_option(Settings::OPTION, $o, false);
            Settings::flush();
        }
    }

    /**
     * The oldest published page with the account block or shortcode, or 0.
     * The shortcode is matched by its pattern, not has_shortcode(): that needs
     * it registered, and the activation request never ran this plugin's boot.
     */
    public static function existingPage(): int
    {
        foreach (['wp:' . self::BLOCK, '[' . self::SHORTCODE] as $needle) {
            foreach (get_posts(['post_type' => 'page', 'post_status' => 'publish', 's' => $needle, 'numberposts' => 20, 'orderby' => 'ID', 'order' => 'ASC']) as $p) {
                if (has_block(self::BLOCK, $p) || preg_match('/' . get_shortcode_regex([self::SHORTCODE]) . '/', (string) $p->post_content)) {
                    return (int) $p->ID;
                }
            }
        }
        return 0;
    }

    /**
     * Whether a page holds nothing but the account block or shortcode, like
     * the page activation creates. uninstall.php trashes only such pages, so a
     * page the site owner added their own content to is kept. No other class
     * of the plugin is loaded there.
     */
    public static function holdsOnlyAccount(string $content): bool
    {
        $block = preg_quote(self::BLOCK, '~');
        $rest = (string) preg_replace([
            '~<!--\s*wp:' . $block . '(?=[\s/])[^>]*?/-->~', // the block, self-closing
            '~<!--\s*/?wp:' . $block . '(?=[\s/]|-->)[^>]*-->~', // or as an opening and closing comment
            '~<!--\s*/?wp:shortcode\s*-->~',
            '~\[' . self::SHORTCODE . '(?:\s[^\]]*)?\]~',
        ], '', $content);
        return $rest !== $content && trim($rest) === '';
    }

    public static function setBase(?string $url): void
    {
        self::$base = $url;
    }

    public static function url(array $args = []): string
    {
        $base = self::$base;
        if ($base === null) {
            $id = (int) Settings::get()['account_page_id'];
            $base = $id ? (string) get_permalink($id) : home_url('/');
            $base = (string) apply_filters('hulo_business_credit_account_url', $base);
        }
        return $args ? add_query_arg($args, $base) : $base;
    }

    /**
     * Hidden inputs for the account page URL's own query arguments, so a GET
     * form lands back on the page: page_id with Plain permalinks, the My
     * Account endpoint with WooCommerce. A GET submission replaces the query.
     */
    public static function urlFields(array $except = []): string
    {
        $args = [];
        wp_parse_str((string) wp_parse_url(self::url(), PHP_URL_QUERY), $args);
        $h = '';
        foreach ($args as $k => $v) {
            if (is_scalar($v) && !in_array((string) $k, $except, true)) {
                $h .= '<input type="hidden" name="' . esc_attr((string) $k) . '" value="' . esc_attr((string) $v) . '">';
            }
        }
        return $h;
    }

    public static function invoiceUrl(int $id): string
    {
        return self::url(['view' => 'invoice', 'id' => $id]);
    }

    /** One-shot notice for the next account page view (per user). */
    public static function flash(string $text, string $type = 'success'): void
    {
        $uid = get_current_user_id();
        $all = (array) get_transient('hulo_bc_flash_' . $uid);
        $all[] = ['text' => $text, 'type' => in_array($type, ['success', 'error', 'info'], true) ? $type : 'info'];
        set_transient('hulo_bc_flash_' . $uid, $all, 120);
    }

    private static function notices(): void
    {
        $uid = get_current_user_id();
        $all = get_transient('hulo_bc_flash_' . $uid);
        if (!is_array($all)) {
            return;
        }
        delete_transient('hulo_bc_flash_' . $uid);
        foreach ($all as $n) {
            if (is_array($n) && isset($n['text'])) {
                echo '<p class="hulo-bc-notice hulo-bc-notice-' . esc_attr((string) $n['type']) . '" role="status">' . esc_html((string) $n['text']) . '</p>';
            }
        }
    }

    /** Redirect back to the account page after a form post. */
    public static function back(?string $url = null): void
    {
        wp_safe_redirect($url ?: self::url());
        exit;
    }

    public static function shortcode($atts = []): string
    {
        wp_enqueue_style('hulo-business-credit');
        ob_start();
        if (!is_user_logged_in()) {
            echo '<div class="hulo-bc-account">';
            do_action('hulo_business_credit_account_logged_out');
            echo '<p>' . esc_html__('Sign in to see your credit account.', 'hulo-business-credit') . '</p>';
            wp_login_form(); // returns the visitor to this page (with its query) after signing in
            echo '</div>';
        } else {
            echo '<div class="hulo-bc-account">';
            self::render();
            echo '</div>';
        }
        return (string) ob_get_clean();
    }

    /** The customer posts a form (pay an invoice); other forms are handled by their own modules. */
    public static function handle(bool $return = false)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below.
        if (sanitize_key(wp_unslash($_POST['hulo_bc_my'] ?? '')) !== 'pay_invoice') {
            return null;
        }
        // Nonce and capability first; then the invoice must be on the user's own (company) account.
        if (!is_user_logged_in() || !current_user_can('read') || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_hulo_bc_nonce'] ?? '')), 'hulo_bc_my_pay_invoice')) {
            if ($return) {
                return ['error', 'forbidden'];
            }
            wp_die(esc_html__('Your session has expired. Please try again.', 'hulo-business-credit'), 403);
        }
        $id = absint(wp_unslash($_POST['invoice_id'] ?? 0));
        try {
            if (!RateLimit::hit('rest_pay_' . get_current_user_id(), 20, HOUR_IN_SECONDS)) {
                throw new BcError('rate_limited', esc_html__('Too many requests — please try again later.', 'hulo-business-credit'), 429);
            }
            $r = Accounts::resolve(get_current_user_id());
            $inv = $r ? self::ownInvoice($r, $id) : null;
            if (!$inv) {
                throw new BcError('invoice_not_found', esc_html__('Invoice not found.', 'hulo-business-credit'), 404);
            }
            // The same rule as the REST route and the button: viewers see invoices but cannot pay them.
            if ($r['role'] === 'viewer') {
                throw new BcError('forbidden', esc_html__('Your role on this account cannot pay invoices.', 'hulo-business-credit'), 403);
            }
            $link = Payments::payLink((int) $inv['id'], (int) $r['account']['id'], self::invoiceUrl($id), 'customer:' . get_current_user_id());
        } catch (BcError $e) {
            if ($return) {
                return ['error', $e->getMessage()];
            }
            self::flash($e->getMessage(), 'error');
            self::back(self::invoiceUrl($id));
        }
        if ($return) {
            return ['success', $link['url']];
        }
        // HULO Payments' hosted payment page is on this site.
        wp_safe_redirect(wp_validate_redirect($link['url'], self::invoiceUrl($id)));
        exit;
    }

    private static function views(): array
    {
        $v = [
            'overview' => __('Overview', 'hulo-business-credit'),
            'invoices' => __('Invoices', 'hulo-business-credit'),
            'payments' => __('Payments', 'hulo-business-credit'),
            'statement' => __('Statement', 'hulo-business-credit'),
        ];
        return (array) apply_filters('hulo_business_credit_my_views', $v);
    }

    public static function render(): void
    {
        $uid = get_current_user_id();
        $r = Accounts::resolve($uid);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view selection.
        $view = sanitize_key(wp_unslash($_GET['view'] ?? 'overview'));
        if (!$r) {
            self::notices();
            self::noAccount($uid);
            return;
        }
        self::notices();
        $views = self::views();
        echo '<nav class="hulo-bc-tabs">';
        foreach ($views as $k => $label) {
            $cur = $view === $k || ($view === 'invoice' && $k === 'invoices');
            echo '<a class="' . ($cur ? 'is-active' : '') . '" href="' . esc_url(self::url($k === 'overview' ? [] : ['view' => $k])) . '">' . esc_html($label) . '</a> ';
        }
        echo '</nav>';
        switch ($view) {
            case 'invoices': self::invoices($r); break;
            case 'invoice': self::invoice($r); break;
            case 'payments': self::payments($r); break;
            case 'statement': self::statement($r); break;
            case 'overview': self::overview($r, $uid); break;
            default:
                if (isset($views[$view])) {
                    do_action('hulo_business_credit_my_view_' . $view, $r, $uid);
                } else {
                    self::overview($r, $uid);
                }
        }
    }

    private static function noAccount(int $uid): void
    {
        $app = Accounts::latestApplication($uid);
        echo '<div class="hulo-bc-none">';
        if ($app && $app['status'] === 'pending') {
            /* translators: %s: date */
            echo '<p class="woocommerce-info">' . esc_html(sprintf(__('Your credit account application from %s is being reviewed. We will e-mail you when a decision has been made.', 'hulo-business-credit'), Util::date(Util::ts($app['created_at'])))) . '</p>';
        } else {
            echo '<p>' . esc_html__('You do not have a business credit account. A credit account lets your business order now and pay later on invoice.', 'hulo-business-credit') . '</p>';
        }
        echo '</div>';
        do_action('hulo_business_credit_my_account_after', null, $uid);
    }

    private static function overview(array $r, int $uid): void
    {
        $a = $r['account'];
        $av = Repo::availability($a);
        $cur = $a['currency'];
        echo '<div class="hulo-bc-overview">';
        if ($a['status'] === 'suspended') {
            /* translators: %s: reason */
            echo '<p class="woocommerce-error">' . esc_html(sprintf(__('Your account is on hold: %s', 'hulo-business-credit'), $a['hold_reason'] ?: __('please contact us.', 'hulo-business-credit'))) . '</p>';
        } elseif ($av['overdue_hold']) {
            // Ordering on account exists only with a checkout (WooCommerce); without one the hold stops new invoices.
            echo '<p class="woocommerce-info">' . esc_html(Plugin::woo() ? __('Settle your overdue invoices to keep ordering on account.', 'hulo-business-credit') : __('Please settle your overdue invoices. New invoices cannot be raised on the account until they are paid.', 'hulo-business-credit')) . '</p>';
        }
        echo '<table class="shop_table hulo-bc-position"><tbody>';
        $row = static function (string $l, string $v): void {
            echo '<tr><th>' . esc_html($l) . '</th><td>' . wp_kses_post($v) . '</td></tr>';
        };
        $row(__('Account', 'hulo-business-credit'), esc_html(($a['company_name'] ? $a['company_name'] . ' · ' : '') . $av['account_ref']));
        $row(__('Your role', 'hulo-business-credit'), esc_html(self::roleLabel($r['role'])));
        /* translators: %s: credit limit */
        $row(__('Credit available', 'hulo-business-credit'), Money::html($av['available'], $cur) . ' ' . esc_html(sprintf(__('of %s', 'hulo-business-credit'), Money::text($av['effective_limit'], $cur))));
        if ($av['temp_limit'] !== null) {
            $row(__('Temporary limit until', 'hulo-business-credit'), esc_html(Util::date($av['temp_limit_expires_at'])));
        }
        $row(__('Outstanding', 'hulo-business-credit'), Money::html($av['exposure'], $cur));
        if ($av['overdue'] > 0) {
            $row(__('Overdue', 'hulo-business-credit'), Money::html($av['overdue'], $cur));
        }
        if ($av['credit_balance'] > 0) {
            $row(__('Funds on account', 'hulo-business-credit'), Money::html($av['credit_balance'], $cur));
        }
        /* translators: %d: number of days */
        $row(__('Payment terms', 'hulo-business-credit'), esc_html(sprintf(_n('%d day', '%d days', $a['terms_days'], 'hulo-business-credit'), $a['terms_days'])));
        echo '</tbody></table>';
        $members = $r['role'] !== 'viewer' ? Accounts::members((int) $a['id']) : [];
        if ($members) {
            echo '<h3>' . esc_html__('People on this account', 'hulo-business-credit') . '</h3><ul class="hulo-bc-members">';
            $owner = Util::customer($a['customer_id']);
            echo '<li>' . esc_html($owner['name'] . ' — ' . self::roleLabel('owner')) . '</li>';
            foreach ($members as $m) {
                echo '<li>' . esc_html($m['name'] . ' (' . $m['email'] . ') — ' . self::roleLabel($m['role'])) . '</li>';
            }
            echo '</ul>';
        }
        echo '</div>';
        do_action('hulo_business_credit_my_account_after', $r, $uid);
    }

    public static function roleLabel(string $role): string
    {
        return ['owner' => __('Account holder', 'hulo-business-credit'), 'buyer' => __('Buyer', 'hulo-business-credit'), 'viewer' => __('Viewer', 'hulo-business-credit')][$role] ?? $role;
    }

    private static function invoices(array $r): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $rows = Repo::normAll($wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE account_id = %d ORDER BY issued_at DESC, id DESC LIMIT 200', Util::table('invoice'), (int) $r['account']['id']), ARRAY_A));
        if (!$rows) {
            echo '<p>' . esc_html__('No invoices yet.', 'hulo-business-credit') . '</p>';
            return;
        }
        $orders = (bool) array_filter(array_column($rows, 'order_number')); // the Order column only when invoices came from orders
        echo '<table class="shop_table shop_table_responsive hulo-bc-invoices"><thead><tr><th>' . esc_html__('Invoice', 'hulo-business-credit') . '</th>' . ($orders ? '<th>' . esc_html__('Order', 'hulo-business-credit') . '</th>' : '') . '<th>' . esc_html__('Issued', 'hulo-business-credit') . '</th><th>' . esc_html__('Due', 'hulo-business-credit') . '</th><th>' . esc_html__('Status', 'hulo-business-credit') . '</th><th>' . esc_html__('Balance', 'hulo-business-credit') . '</th></tr></thead><tbody>';
        foreach ($rows as $i) {
            $i = Repo::withBalance($i);
            echo '<tr><td data-title="' . esc_attr__('Invoice', 'hulo-business-credit') . '"><a href="' . esc_url(self::invoiceUrl($i['id'])) . '">' . esc_html($i['invoice_number']) . '</a></td>'
                . ($orders ? '<td>' . esc_html((string) $i['order_number']) . '</td>' : '') . '<td>' . esc_html(Util::date(Util::ts($i['issued_at']))) . '</td><td>' . esc_html(Util::date(Util::ts($i['due_at']))) . '</td>'
                . '<td>' . esc_html(Admin\Page::statusLabel($i['status'])) . '</td><td>' . wp_kses_post(Money::html($i['balance'], $i['currency'])) . '</td></tr>';
        }
        echo '</tbody></table>';
        do_action('hulo_business_credit_my_invoices_after', $r);
    }

    /** Invoice of the customer's (company) account, or null. */
    public static function ownInvoice(array $r, int $id): ?array
    {
        $inv = Repo::invoice($id);
        return $inv && $inv['account_id'] === (int) $r['account']['id'] ? $inv : null;
    }

    private static function invoice(array $r): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $inv = self::ownInvoice($r, absint(wp_unslash($_GET['id'] ?? 0)));
        if (!$inv) {
            echo '<p class="woocommerce-error">' . esc_html__('Invoice not found.', 'hulo-business-credit') . '</p>';
            return;
        }
        $cur = $inv['currency'];
        /* translators: %s: invoice number */
        echo '<h3>' . esc_html(sprintf(__('Invoice %s', 'hulo-business-credit'), $inv['invoice_number'])) . '</h3><table class="shop_table"><tbody>';
        $rows = [
            __('Status', 'hulo-business-credit') => esc_html(Admin\Page::statusLabel($inv['status'])),
            __('Issued', 'hulo-business-credit') => esc_html(Util::date(Util::ts($inv['issued_at']))),
            __('Due', 'hulo-business-credit') => esc_html(Util::date(Util::ts($inv['due_at']))),
            __('Amount', 'hulo-business-credit') => Money::html($inv['amount'], $cur),
            __('Fees', 'hulo-business-credit') => Money::html($inv['late_fee'], $cur),
            __('Paid', 'hulo-business-credit') => Money::html($inv['paid'], $cur),
            __('Balance', 'hulo-business-credit') => Money::html($inv['balance'], $cur),
        ];
        if ($inv['order_number']) {
            $rows = array_slice($rows, 0, 1, true) + [__('Order', 'hulo-business-credit') => esc_html((string) $inv['order_number'])] + array_slice($rows, 1, null, true);
        }
        if ($inv['purchase_order']) {
            $rows[__('Purchase order', 'hulo-business-credit')] = esc_html($inv['purchase_order']);
        }
        foreach ($rows as $l => $v) {
            echo '<tr><th>' . esc_html($l) . '</th><td>' . wp_kses_post($v) . '</td></tr>';
        }
        echo '</tbody></table>';
        if ($inv['order_id'] && function_exists('wc_get_order') && ($o = wc_get_order($inv['order_id'])) && (int) $o->get_customer_id() === get_current_user_id()) {
            echo '<p><a href="' . esc_url($o->get_view_order_url()) . '">' . esc_html__('View the order', 'hulo-business-credit') . '</a></p>';
        }
        $lines = Util::json($inv['line_items'] ?? '[]');
        if ($lines) {
            echo '<table class="shop_table hulo-bc-lines"><thead><tr><th>' . esc_html__('Item', 'hulo-business-credit') . '</th><th>' . esc_html__('Qty', 'hulo-business-credit') . '</th><th>' . esc_html__('Price', 'hulo-business-credit') . '</th><th>' . esc_html__('Total', 'hulo-business-credit') . '</th></tr></thead><tbody>';
            foreach ($lines as $ln) {
                echo '<tr><td>' . esc_html((string) ($ln['description'] ?? '')) . '</td><td>' . esc_html((string) ($ln['qty'] ?? 1)) . '</td><td>' . wp_kses_post(Money::html((int) ($ln['unit'] ?? 0), $cur)) . '</td><td>' . wp_kses_post(Money::html((int) ($ln['total'] ?? 0), $cur)) . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        if ($inv['balance'] > 0 && CreditMath::isOpen($inv['status']) && $r['role'] !== 'viewer' && Payments::available()) {
            echo wp_kses('<form method="post" class="hulo-bc-pay">' . wp_nonce_field('hulo_bc_my_pay_invoice', '_hulo_bc_nonce', true, false)
                . '<input type="hidden" name="invoice_id" value="' . (int) $inv['id'] . '"><button type="submit" class="button" name="hulo_bc_my" value="pay_invoice">'
                /* translators: %s: amount */
                . esc_html(sprintf(__('Pay %s now', 'hulo-business-credit'), Money::text($inv['balance'], $cur))) . '</button></form>', Util::formHtml());
        }
        $cfg = Settings::get();
        if ($inv['balance'] > 0 && $cfg['remittance_text']) {
            echo '<p>' . nl2br(esc_html($cfg['remittance_text'])) . '</p>';
        }
        do_action('hulo_business_credit_my_invoice_after', $inv, $r);
    }

    private static function payments(array $r): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $rows = Repo::normAll($wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE account_id = %d AND method NOT IN ('write_off') ORDER BY received_at DESC, id DESC LIMIT 100", Util::table('settlement'), (int) $r['account']['id']), ARRAY_A));
        $held = Repo::creditBalance((int) $r['account']['id']);
        if ($held > 0) {
            /* translators: %s: amount */
            echo '<p>' . wp_kses_post(sprintf(__('Funds held on your account: %s', 'hulo-business-credit'), Money::html($held, $r['account']['currency']))) . '</p>';
        }
        if (!$rows) {
            echo '<p>' . esc_html__('No payments recorded yet.', 'hulo-business-credit') . '</p>';
            return;
        }
        echo '<table class="shop_table shop_table_responsive"><thead><tr><th>' . esc_html__('Date', 'hulo-business-credit') . '</th><th>' . esc_html__('Method', 'hulo-business-credit') . '</th><th>' . esc_html__('Reference', 'hulo-business-credit') . '</th><th>' . esc_html__('Amount', 'hulo-business-credit') . '</th></tr></thead><tbody>';
        foreach ($rows as $s) {
            echo '<tr><td>' . esc_html(Util::date(Util::ts($s['received_at']))) . '</td><td>' . esc_html(Settlements::methodLabel($s['method'])) . '</td><td>' . esc_html((string) $s['reference']) . '</td><td>' . wp_kses_post(Money::html($s['amount'], $s['currency'])) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function period(): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $from = Util::ts(sanitize_text_field(wp_unslash($_GET['from'] ?? '')));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $to = Util::ts(sanitize_text_field(wp_unslash($_GET['to'] ?? '')));
        return [$from, $to !== null ? $to + Util::DAY - 1 : null];
    }

    private static function statement(array $r): void
    {
        [$from, $to] = self::period();
        $st = Statements::build((int) $r['account']['id'], $from, $to);
        echo wp_kses('<form method="get" class="hulo-bc-period" action="' . esc_url(self::url()) . '">' . self::urlFields(['view', 'from', 'to', 'print']) . '<input type="hidden" name="view" value="statement">'
            . '<label>' . esc_html__('From', 'hulo-business-credit') . ' <input type="date" name="from" value="' . esc_attr(gmdate('Y-m-d', $st['from'])) . '"></label> '
            . '<label>' . esc_html__('To', 'hulo-business-credit') . ' <input type="date" name="to" value="' . esc_attr(gmdate('Y-m-d', $st['to'])) . '"></label> '
            . '<button type="submit" class="button">' . esc_html__('Show', 'hulo-business-credit') . '</button> '
            . '<a class="button" target="_blank" rel="noopener" href="' . esc_url(self::url(['view' => 'statement', 'print' => 1, 'from' => gmdate('Y-m-d', $st['from']), 'to' => gmdate('Y-m-d', $st['to'])])) . '">' . esc_html__('Printable', 'hulo-business-credit') . '</a></form>', Util::formHtml());
        echo wp_kses(Statements::html($st), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
    }

    public static function printStatement(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (absint(wp_unslash($_GET['print'] ?? 0)) !== 1 || sanitize_key(wp_unslash($_GET['view'] ?? '')) !== 'statement' || !is_user_logged_in()) {
            return;
        }
        $r = is_user_logged_in() ? Accounts::resolve(get_current_user_id()) : null;
        if (!$r) {
            return;
        }
        [$from, $to] = self::period();
        $st = Statements::build((int) $r['account']['id'], $from, $to);
        nocache_headers();
        wp_register_style('hulo-business-credit-print', plugins_url('assets/css/statement-print.css', HULO_BUSINESS_CREDIT_FILE), [], HULO_BUSINESS_CREDIT_VERSION);
        wp_register_script('hulo-business-credit-print', plugins_url('assets/js/statement-print.js', HULO_BUSINESS_CREDIT_FILE), [], HULO_BUSINESS_CREDIT_VERSION, true);
        echo '<!doctype html><html><head><meta charset="utf-8"><title>' . esc_html__('Statement', 'hulo-business-credit') . '</title>';
        wp_print_styles('hulo-business-credit-print');
        echo '</head><body>';
        echo wp_kses(Statements::html($st), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
        wp_print_scripts('hulo-business-credit-print');
        echo '</body></html>';
        exit;
    }
}
