<?php
/**
 * HULO → Business credit: Overview, Accounts (and one account),
 * Applications, Invoices (and one invoice), Settlements, Settings.
 * Add-ons add tabs with the `hulo_business_credit_admin_tabs` filter.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit\Admin;

use HuloGlobal\WooCommerce\BusinessCredit\{Accounts, Dunning, Mailer, Money, Plugin, Repo, Rules, Settings, Settlements, Statements, Util};

defined('ABSPATH') || exit;

final class Page
{
    public const SLUG = 'hulo-business-credit';

    public static function hooks(): void
    {
        add_action('admin_menu', [self::class, 'menu'], 60);
        add_filter('plugin_action_links_' . plugin_basename(HULO_BUSINESS_CREDIT_FILE), [self::class, 'actionLinks']);
        add_action('admin_enqueue_scripts', static function ($hook): void {
            if (strpos((string) $hook, self::SLUG) === false) {
                return;
            }
            wp_enqueue_style('hulo-business-credit-admin', plugins_url('assets/css/admin.css', HULO_BUSINESS_CREDIT_FILE), [], HULO_BUSINESS_CREDIT_VERSION);
            if (class_exists('WooCommerce')) {
                wp_enqueue_script('wc-enhanced-select');
                wp_enqueue_style('woocommerce_admin_styles');
            }
        });
    }

    /** A "Settings" link on the plugin's row of the Plugins screen, so a new site owner finds the page. */
    public static function actionLinks($links): array
    {
        $links = (array) $links;
        if (Plugin::canManage()) {
            array_unshift($links, '<a href="' . esc_url(self::url(['tab' => 'settings'])) . '">' . esc_html__('Settings', 'hulo-business-credit') . '</a>');
        }
        return $links;
    }

    public static function capability(): string
    {
        return !current_user_can('manage_options') && class_exists('WooCommerce') && current_user_can('manage_woocommerce') ? 'manage_woocommerce' : 'manage_options';
    }

    /** The shared top-level "HULO" menu (created by whichever HULO plugin loads first) and this page under it. */
    public static function menu(): void
    {
        $cap = self::capability();
        if (empty($GLOBALS['admin_page_hooks']['hulo'])) {
            add_menu_page('HULO', 'HULO', $cap, 'hulo', [self::class, 'huloHome'], 'dashicons-shield', 56);
        }
        add_submenu_page('hulo', __('Business credit', 'hulo-business-credit'), __('Business credit', 'hulo-business-credit'), $cap, self::SLUG, [self::class, 'render']);
    }

    /** Landing page of the shared HULO menu: links to the HULO plugins installed. */
    public static function huloHome(): void
    {
        echo '<div class="wrap"><h1>HULO</h1><ul>';
        foreach ((array) ($GLOBALS['submenu']['hulo'] ?? []) as $item) {
            if (($item[2] ?? '') !== 'hulo' && current_user_can((string) $item[1])) {
                echo '<li><a href="' . esc_url(admin_url('admin.php?page=' . $item[2])) . '">' . esc_html(wp_strip_all_tags((string) $item[0])) . '</a></li>';
            }
        }
        echo '</ul></div>';
    }

    public static function url(array $args = []): string
    {
        return add_query_arg(array_merge(['page' => self::SLUG], $args), admin_url('admin.php'));
    }

    public static function statusLabel(string $s): string
    {
        $l = [
            'open' => __('Open', 'hulo-business-credit'), 'part_paid' => __('Part paid', 'hulo-business-credit'), 'paid' => __('Paid', 'hulo-business-credit'),
            'overdue' => __('Overdue', 'hulo-business-credit'), 'written_off' => __('Written off', 'hulo-business-credit'), 'void' => __('Void', 'hulo-business-credit'),
            'pending' => __('Pending', 'hulo-business-credit'), 'active' => __('Active', 'hulo-business-credit'), 'suspended' => __('Suspended', 'hulo-business-credit'),
            'closed' => __('Closed', 'hulo-business-credit'), 'approved' => __('Approved', 'hulo-business-credit'), 'rejected' => __('Rejected', 'hulo-business-credit'),
            'withdrawn' => __('Withdrawn', 'hulo-business-credit'), 'completed' => __('Completed', 'hulo-business-credit'), 'refunded' => __('Refunded', 'hulo-business-credit'),
        ];
        return $l[$s] ?? $s;
    }

    public static function tabs(): array
    {
        $t = [
            'overview' => __('Overview', 'hulo-business-credit'),
            'accounts' => __('Accounts', 'hulo-business-credit'),
            'applications' => __('Applications', 'hulo-business-credit'),
            'invoices' => __('Invoices', 'hulo-business-credit'),
            'settlements' => __('Settlements', 'hulo-business-credit'),
        ];
        $t = (array) apply_filters('hulo_business_credit_admin_tabs', $t);
        $t['settings'] = __('Settings', 'hulo-business-credit');
        return $t;
    }

    /** A form posting to admin-post.php with a per-action nonce. */
    public static function form(string $do, string $inner, string $button, array $hidden = [], string $class = 'button'): string
    {
        $h = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="hulo-bc-form">'
            . '<input type="hidden" name="action" value="hulo_bc"><input type="hidden" name="do" value="' . esc_attr($do) . '">'
            . wp_nonce_field('hulo_bc_' . $do, '_wpnonce', true, false);
        foreach ($hidden as $k => $v) {
            $h .= '<input type="hidden" name="' . esc_attr($k) . '" value="' . esc_attr((string) $v) . '">';
        }
        return $h . $inner . ' <button type="submit" class="' . esc_attr($class) . '">' . esc_html($button) . '</button></form>';
    }

    public static function money(string $name, ?int $minor = null, bool $required = false, string $placeholder = ''): string
    {
        return '<input type="text" inputmode="decimal" class="short wc_input_price" name="' . esc_attr($name) . '" value="' . esc_attr($minor === null ? '' : Money::field($minor)) . '" size="10"'
            . ($placeholder !== '' ? ' placeholder="' . esc_attr($placeholder) . '" aria-label="' . esc_attr($placeholder) . '"' : '') . ($required ? ' required' : '') . '>';
    }

    private static function notice(): void
    {
        $n = get_transient('hulo_bc_notice_' . get_current_user_id());
        if (is_array($n)) {
            delete_transient('hulo_bc_notice_' . get_current_user_id());
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($n['type']), esc_html($n['text']));
        }
    }

    public static function render(): void
    {
        if (!\HuloGlobal\WooCommerce\BusinessCredit\Plugin::canManage()) {
            wp_die(esc_html__('You do not have permission to view this page.', 'hulo-business-credit'), 403);
        }
        $tabs = self::tabs();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $tab = sanitize_key(wp_unslash($_GET['tab'] ?? 'overview'));
        if (!isset($tabs[$tab])) {
            $tab = 'overview';
        }
        echo '<div class="wrap hulo-bc-admin"><h1>' . esc_html__('Business credit', 'hulo-business-credit') . '</h1>';
        do_action('hulo_business_credit_admin_top');
        self::notice();
        echo '<nav class="nav-tab-wrapper">';
        foreach ($tabs as $k => $l) {
            echo '<a class="nav-tab' . ($k === $tab ? ' nav-tab-active' : '') . '" href="' . esc_url(self::url(['tab' => $k])) . '">' . esc_html($l) . '</a>';
        }
        echo '</nav><div class="hulo-bc-tab">';
        switch ($tab) {
            case 'overview': self::overview(); break;
            case 'accounts': self::accounts(); break;
            case 'applications': self::applications(); break;
            case 'invoices': self::invoices(); break;
            case 'settlements': self::settlements(); break;
            case 'settings': self::settings(); break;
            default: do_action('hulo_business_credit_admin_tab_' . $tab);
        }
        echo '</div></div>';
    }

    // ── overview ─────────────────────────────────────────────────────────

    private static function overview(): void
    {
        $d = Statements::dashboard();
        $tile = static function (string $label, string $value, string $link = ''): void {
            echo '<div class="hulo-bc-tile"><span>' . esc_html($label) . '</span><strong>' . ($link ? '<a href="' . esc_url($link) . '">' : '') . wp_kses_post($value) . ($link ? '</a>' : '') . '</strong></div>';
        };
        echo '<div class="hulo-bc-tiles">';
        $tile(__('Exposure', 'hulo-business-credit'), Money::html($d['exposure']));
        $tile(__('Overdue', 'hulo-business-credit'), Money::html($d['overdue']) . ' <small>(' . (int) $d['overdue_invoices'] . ')</small>', self::url(['tab' => 'invoices', 'status' => 'overdue']));
        $tile(__('Due in 7 days', 'hulo-business-credit'), Money::html($d['due_in7']['amount']) . ' <small>(' . (int) $d['due_in7']['count'] . ')</small>');
        $tile(__('Funds held', 'hulo-business-credit'), Money::html($d['credit_held']));
        $tile(__('Collected (30d)', 'hulo-business-credit'), Money::html($d['collected_30d']));
        $tile(__('Accounts', 'hulo-business-credit'), (string) $d['total_accounts'], self::url(['tab' => 'accounts']));
        $tile(__('Applications waiting', 'hulo-business-credit'), (string) $d['pending_applications'], self::url(['tab' => 'applications']));
        $tile(__('Reviews due', 'hulo-business-credit'), (string) $d['reviews_due'], self::url(['tab' => 'accounts', 'review_due' => 1]));
        do_action('hulo_business_credit_admin_tiles', $d);
        echo wp_kses('</div><h2>' . esc_html__('Aging', 'hulo-business-credit') . '</h2>' . Statements::agingTable($d['aging']), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
        echo '<h2>' . esc_html__('Top exposures', 'hulo-business-credit') . '</h2>';
        if (!$d['top']) {
            echo '<p>' . esc_html__('No open invoices.', 'hulo-business-credit') . '</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Account', 'hulo-business-credit') . '</th><th>' . esc_html__('Exposure', 'hulo-business-credit') . '</th><th>' . esc_html__('Limit', 'hulo-business-credit') . '</th></tr></thead><tbody>';
            foreach ($d['top'] as $t) {
                echo '<tr><td><a href="' . esc_url(self::url(['tab' => 'accounts', 'account' => $t['id']])) . '">' . esc_html($t['company_name'] ?: Util::customer($t['customer_id'])['name']) . '</a></td><td>' . wp_kses_post(Money::html((int) $t['exposure'])) . '</td><td>' . wp_kses_post(Money::html($t['credit_limit'])) . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        $gw = Plugin::woo() ? get_option('woocommerce_hulo_business_credit_settings', []) : ['enabled' => 'yes'];
        if (($gw['enabled'] ?? 'no') !== 'yes') {
            /* translators: %s: settings URL */
            echo '<p class="notice notice-info inline hulo-bc-inline-notice">' . wp_kses_post(sprintf(__('Pay on account is not enabled yet. <a href="%s">Enable it under WooCommerce → Settings → Payments</a>.', 'hulo-business-credit'), esc_url(admin_url('admin.php?page=wc-settings&tab=checkout&section=hulo_business_credit')))) . '</p>';
        }
    }

    // ── accounts ─────────────────────────────────────────────────────────

    private static function accounts(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $accountId = absint(wp_unslash($_GET['account'] ?? 0));
        if ($accountId) {
            Account::render($accountId);
            return;
        }
        $status = sanitize_key(wp_unslash($_GET['status'] ?? ''));
        $search = sanitize_text_field(wp_unslash($_GET['s'] ?? ''));
        $reviewDue = absint(wp_unslash($_GET['review_due'] ?? 0)) === 1;
        // phpcs:enable
        global $wpdb;
        $status = in_array($status, Accounts::STATUSES, true) ? $status : '';
        $like = '%' . $wpdb->esc_like($search) . '%';
        // Each filter is off while its first argument is empty / 0.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $rows = Repo::normAll($wpdb->get_results($wpdb->prepare(
            "SELECT a.*, u.user_email FROM %i a LEFT JOIN %i u ON u.ID = a.customer_id
            WHERE (%s = '' OR a.status = %s)
              AND (%d = 0 OR (a.status <> 'closed' AND a.review_at IS NOT NULL AND a.review_at <= %s))
              AND (%s = '' OR a.company_name LIKE %s OR u.user_email LIKE %s OR u.display_name LIKE %s)
            ORDER BY a.id DESC LIMIT 200",
            Util::table('account'), $wpdb->users, $status, $status, $reviewDue ? 1 : 0, Util::nowSql(), $search, $like, $like, $like
        ), ARRAY_A));
        echo '<form method="get" class="hulo-bc-filter"><input type="hidden" name="page" value="' . esc_attr(self::SLUG) . '"><input type="hidden" name="tab" value="accounts">'
            . '<input type="search" name="s" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Company, e-mail or name', 'hulo-business-credit') . '"> <select name="status"><option value="">' . esc_html__('All statuses', 'hulo-business-credit') . '</option>';
        foreach (Accounts::STATUSES as $s) {
            echo '<option value="' . esc_attr($s) . '"' . selected($status, $s, false) . '>' . esc_html(self::statusLabel($s)) . '</option>';
        }
        echo '</select> <button class="button">' . esc_html__('Filter', 'hulo-business-credit') . '</button></form>';
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Account', 'hulo-business-credit') . '</th><th>' . esc_html__('Customer', 'hulo-business-credit') . '</th><th>' . esc_html__('Status', 'hulo-business-credit') . '</th><th>' . esc_html__('Limit', 'hulo-business-credit') . '</th><th>' . esc_html__('Exposure', 'hulo-business-credit') . '</th><th>' . esc_html__('Available', 'hulo-business-credit') . '</th><th>' . esc_html__('Overdue', 'hulo-business-credit') . '</th><th>' . esc_html__('Review', 'hulo-business-credit') . '</th></tr></thead><tbody>';
        if (!$rows) {
            echo '<tr><td colspan="8">' . esc_html__('No accounts yet.', 'hulo-business-credit') . '</td></tr>';
        }
        foreach ($rows as $a) {
            $av = Repo::availability($a);
            $c = Util::customer($a['customer_id']);
            $due = Rules::isReviewDue(Util::ts($a['review_at']), $a['status'], time());
            echo '<tr><td><a href="' . esc_url(self::url(['tab' => 'accounts', 'account' => $a['id']])) . '"><strong>' . esc_html($a['company_name'] ?: $c['name']) . '</strong></a><br><small>' . esc_html(Repo::ref($a)) . '</small></td>'
                . '<td>' . esc_html($c['name']) . '<br><small>' . esc_html($c['email']) . '</small></td><td>' . esc_html(self::statusLabel($a['status'])) . '</td>'
                . '<td>' . wp_kses_post(Money::html($av['effective_limit'], $a['currency'])) . '</td><td>' . wp_kses_post(Money::html($av['exposure'], $a['currency'])) . '</td>'
                . '<td>' . wp_kses_post(Money::html($av['available'], $a['currency'])) . '</td><td>' . ($av['overdue'] ? wp_kses_post(Money::html($av['overdue'], $a['currency'])) . ' <small>(' . (int) $av['oldest_overdue_days'] . 'd)</small>' : '—') . '</td>'
                . '<td>' . esc_html(Util::date(Util::ts($a['review_at']))) . ($due ? ' <span class="hulo-bc-badge">' . esc_html__('due', 'hulo-business-credit') . '</span>' : '') . '</td></tr>';
        }
        echo '</tbody></table>';
        $cfg = Settings::get();
        echo wp_kses('<h2>' . esc_html__('Open an account', 'hulo-business-credit') . '</h2>'
            /* translators: %s: currency code */
            . '<p class="description">' . esc_html(sprintf(__('Accounts are opened in %s, the site currency.', 'hulo-business-credit'), Money::storeCurrency()))
            . (Plugin::woo() ? '' : ' <a href="' . esc_url(self::url(['tab' => 'settings'])) . '">' . esc_html__('Change it in the settings', 'hulo-business-credit') . '</a>') . '</p>'
            . self::form('create_account',
                (class_exists('WooCommerce')
                    ? '<p><select class="wc-customer-search hulo-bc-customer-search" name="customer_id" data-placeholder="' . esc_attr__('Search for a customer…', 'hulo-business-credit') . '"></select> ' . esc_html__('or', 'hulo-business-credit') . ' '
                    : '<p>')
                . '<input type="text" name="customer" class="regular-text" placeholder="' . esc_attr__('User e-mail, login or ID', 'hulo-business-credit') . '"></p>'
                . '<p><label>' . esc_html__('Credit limit', 'hulo-business-credit') . ' ' . self::money('credit_limit', (int) $cfg['default_limit']) . '</label> '
                . '<label>' . esc_html__('Terms (days)', 'hulo-business-credit') . ' <input type="number" min="0" max="365" name="terms_days" value="' . esc_attr((string) $cfg['default_terms']) . '" class="small-text"></label> '
                . '<label>' . esc_html__('Company', 'hulo-business-credit') . ' <input type="text" name="company_name"></label> '
                . '<label><input type="checkbox" name="require_po" value="1"> ' . esc_html__('Require purchase order', 'hulo-business-credit') . '</label></p>',
                __('Open account', 'hulo-business-credit'), [], 'button button-primary'), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
    }

    // ── applications ─────────────────────────────────────────────────────

    private static function applications(): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $rows = Repo::normAll($wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY (status = 'pending') DESC, id DESC LIMIT 200", Util::table('application')), ARRAY_A));
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Company', 'hulo-business-credit') . '</th><th>' . esc_html__('Applicant', 'hulo-business-credit') . '</th><th>' . esc_html__('Requested', 'hulo-business-credit') . '</th><th>' . esc_html__('Status', 'hulo-business-credit') . '</th><th>' . esc_html__('Decision', 'hulo-business-credit') . '</th></tr></thead><tbody>';
        if (!$rows) {
            echo '<tr><td colspan="5">' . esc_html__('No applications.', 'hulo-business-credit') . '</td></tr>';
        }
        foreach ($rows as $a) {
            $details = array_filter([
                $a['company_number'] ? __('Company no.', 'hulo-business-credit') . ' ' . $a['company_number'] : '',
                $a['vat_number'] ? __('VAT', 'hulo-business-credit') . ' ' . $a['vat_number'] : '',
                $a['trading_since'] ? __('Trading since', 'hulo-business-credit') . ' ' . $a['trading_since'] : '',
                $a['website'] ?: '', $a['phone'] ?: '',
            ]);
            echo '<tr><td><strong>' . esc_html($a['company_name']) . '</strong><br><small>' . esc_html(implode(' · ', $details)) . '</small>'
                . ($a['trade_references'] ? '<br><small>' . esc_html__('References:', 'hulo-business-credit') . ' ' . esc_html($a['trade_references']) . '</small>' : '')
                . ($a['message'] ? '<br><em>' . esc_html($a['message']) . '</em>' : '') . '</td>'
                . '<td>' . esc_html((string) ($a['contact_name'] ?: '')) . '<br><small>' . esc_html($a['email']) . '</small><br><small>' . esc_html(Util::date(Util::ts($a['created_at']))) . ' · ' . esc_html($a['source']) . '</small></td>'
                /* translators: %d: number of days */
                . '<td>' . wp_kses_post(Money::html($a['requested_limit'])) . '<br><small>' . esc_html(sprintf(__('%d days', 'hulo-business-credit'), $a['requested_terms'])) . '</small></td>'
                . '<td>' . esc_html(self::statusLabel($a['status'])) . ($a['decided_by'] ? '<br><small>' . esc_html($a['decided_by']) . '</small>' : '') . '</td><td>';
            if ($a['status'] === 'pending') {
                echo wp_kses(self::form('approve_application', '<label>' . esc_html__('Limit', 'hulo-business-credit') . ' ' . self::money('credit_limit', $a['requested_limit'] ?: (int) Settings::get()['default_limit'], true) . '</label> <label>' . esc_html__('Terms', 'hulo-business-credit') . ' <input type="number" class="small-text" name="terms_days" min="0" max="365" value="' . esc_attr((string) $a['requested_terms']) . '"></label> <input type="text" name="note" placeholder="' . esc_attr__('Note to the applicant', 'hulo-business-credit') . '">', __('Approve', 'hulo-business-credit'), ['id' => $a['id']], 'button button-primary')
                    . self::form('reject_application', '<input type="text" name="note" placeholder="' . esc_attr__('Reason (sent to the applicant)', 'hulo-business-credit') . '">', __('Reject', 'hulo-business-credit'), ['id' => $a['id']]), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
            } else {
                echo esc_html((string) $a['decision_note']);
            }
            echo '</td></tr>';
        }
        echo '</tbody></table><h2>' . esc_html__('Record an application for a customer', 'hulo-business-credit') . '</h2>';
        echo wp_kses(self::form('create_application',
            '<p><input type="email" name="email" placeholder="' . esc_attr__('Customer e-mail', 'hulo-business-credit') . '" required> <input type="text" name="company_name" placeholder="' . esc_attr__('Company name', 'hulo-business-credit') . '" required> <input type="text" name="company_number" placeholder="' . esc_attr__('Company number', 'hulo-business-credit') . '"> '
            . '<label>' . esc_html__('Requested limit', 'hulo-business-credit') . ' ' . self::money('requested_limit') . '</label></p>',
            __('Record application', 'hulo-business-credit')), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
    }

    // ── invoices ─────────────────────────────────────────────────────────

    private static function invoices(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $invoiceId = absint(wp_unslash($_GET['invoice'] ?? 0));
        if ($invoiceId) {
            Account::invoice($invoiceId);
            return;
        }
        $status = sanitize_key(wp_unslash($_GET['status'] ?? ''));
        $search = sanitize_text_field(wp_unslash($_GET['s'] ?? ''));
        // phpcs:enable
        global $wpdb;
        $like = '%' . $wpdb->esc_like($search) . '%';
        // Status: '' = all, 'open_any' = anything still open, else that status. Search off while empty.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $rows = Repo::normAll($wpdb->get_results($wpdb->prepare(
            "SELECT i.*, a.company_name, a.customer_id AS holder FROM %i i JOIN %i a ON a.id = i.account_id
            WHERE (%s = '' OR (%s = 'open_any' AND i.status IN ('open','part_paid','overdue')) OR i.status = %s)
              AND (%s = '' OR i.invoice_number LIKE %s OR i.order_number LIKE %s OR i.purchase_order LIKE %s OR a.company_name LIKE %s)
            ORDER BY i.id DESC LIMIT 300",
            Util::table('invoice'), Util::table('account'), $status, $status, $status, $search, $like, $like, $like, $like
        ), ARRAY_A));
        echo '<form method="get" class="hulo-bc-filter"><input type="hidden" name="page" value="' . esc_attr(self::SLUG) . '"><input type="hidden" name="tab" value="invoices"><input type="search" name="s" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Invoice, order, PO or company', 'hulo-business-credit') . '"> <select name="status"><option value="">' . esc_html__('All', 'hulo-business-credit') . '</option><option value="open_any"' . selected($status, 'open_any', false) . '>' . esc_html__('Anything open', 'hulo-business-credit') . '</option>';
        foreach (['open', 'part_paid', 'overdue', 'paid', 'written_off', 'void'] as $s) {
            echo '<option value="' . esc_attr($s) . '"' . selected($status, $s, false) . '>' . esc_html(self::statusLabel($s)) . '</option>';
        }
        echo '</select> <button class="button">' . esc_html__('Filter', 'hulo-business-credit') . '</button></form>';
        do_action('hulo_business_credit_admin_invoices_top');
        self::invoiceTable($rows);
    }

    public static function invoiceTable(array $rows): void
    {
        $orders = Plugin::woo() || array_filter(array_column($rows, 'order_number')); // the Order column only where there are orders
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Invoice', 'hulo-business-credit') . '</th><th>' . esc_html__('Account', 'hulo-business-credit') . '</th>' . ($orders ? '<th>' . esc_html__('Order', 'hulo-business-credit') . '</th>' : '') . '<th>' . esc_html__('Issued', 'hulo-business-credit') . '</th><th>' . esc_html__('Due', 'hulo-business-credit') . '</th><th>' . esc_html__('Amount', 'hulo-business-credit') . '</th><th>' . esc_html__('Balance', 'hulo-business-credit') . '</th><th>' . esc_html__('Status', 'hulo-business-credit') . '</th></tr></thead><tbody>';
        if (!$rows) {
            echo '<tr><td colspan="' . ($orders ? 8 : 7) . '">' . esc_html__('No invoices.', 'hulo-business-credit') . '</td></tr>';
        }
        foreach ($rows as $i) {
            $i = Repo::withBalance($i);
            $order = $i['order_id'] && function_exists('wc_get_order') ? wc_get_order($i['order_id']) : null;
            echo '<tr><td><a href="' . esc_url(self::url(['tab' => 'invoices', 'invoice' => $i['id']])) . '"><strong>' . esc_html($i['invoice_number']) . '</strong></a>' . ($i['purchase_order'] ? '<br><small>PO ' . esc_html($i['purchase_order']) . '</small>' : '') . '</td>'
                . '<td><a href="' . esc_url(self::url(['tab' => 'accounts', 'account' => $i['account_id']])) . '">' . esc_html((string) ($i['company_name'] ?? '') ?: Util::customer($i['customer_id'])['name']) . '</a></td>'
                . ($orders ? '<td>' . ($order ? '<a href="' . esc_url($order->get_edit_order_url()) . '">' . esc_html($order->get_order_number()) . '</a>' : esc_html((string) $i['order_number'])) . '</td>' : '')
                . '<td>' . esc_html(Util::date(Util::ts($i['issued_at']))) . '</td><td>' . esc_html(Util::date(Util::ts($i['due_at']))) . '</td>'
                . '<td>' . wp_kses_post(Money::html($i['amount'] + $i['late_fee'], $i['currency'])) . '</td><td>' . wp_kses_post(Money::html($i['balance'], $i['currency'])) . '</td>'
                . '<td><span class="hulo-bc-st hulo-bc-st-' . esc_attr($i['status']) . '">' . esc_html(self::statusLabel($i['status'])) . '</span></td></tr>';
        }
        echo '</tbody></table>';
    }

    // ── settlements ──────────────────────────────────────────────────────

    private static function settlements(): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $rows = Repo::normAll($wpdb->get_results($wpdb->prepare('SELECT s.*, a.company_name, a.customer_id FROM %i s JOIN %i a ON a.id = s.account_id ORDER BY s.id DESC LIMIT 300', Util::table('settlement'), Util::table('account')), ARRAY_A));
        do_action('hulo_business_credit_admin_settlements_top');
        self::settlementTable($rows);
    }

    public static function settlementTable(array $rows): void
    {
        echo '<table class="widefat striped"><thead><tr><th>#</th><th>' . esc_html__('Received', 'hulo-business-credit') . '</th><th>' . esc_html__('Account', 'hulo-business-credit') . '</th><th>' . esc_html__('Method', 'hulo-business-credit') . '</th><th>' . esc_html__('Amount', 'hulo-business-credit') . '</th><th>' . esc_html__('Allocated', 'hulo-business-credit') . '</th><th>' . esc_html__('Held', 'hulo-business-credit') . '</th><th>' . esc_html__('Status', 'hulo-business-credit') . '</th><th></th></tr></thead><tbody>';
        if (!$rows) {
            echo '<tr><td colspan="9">' . esc_html__('No settlements.', 'hulo-business-credit') . '</td></tr>';
        }
        foreach ($rows as $s) {
            $alloc = Util::json($s['allocations']);
            $parts = [];
            foreach ($alloc as $a) {
                $inv = Repo::invoice((int) $a['invoice_id']);
                $parts[] = ($inv ? $inv['invoice_number'] : '#' . $a['invoice_id']) . ' ' . Money::text((int) $a['amount'], $s['currency']);
            }
            echo '<tr><td>' . (int) $s['id'] . '</td><td>' . esc_html(Util::date(Util::ts($s['received_at']))) . '</td>'
                . '<td><a href="' . esc_url(self::url(['tab' => 'accounts', 'account' => $s['account_id']])) . '">' . esc_html((string) ($s['company_name'] ?? '') ?: Util::customer((int) ($s['customer_id'] ?? 0))['name']) . '</a></td>'
                . '<td>' . esc_html(Settlements::methodLabel($s['method'])) . ($s['reference'] ? '<br><small>' . esc_html($s['reference']) . '</small>' : '') . '</td>'
                /* translators: %s: amount */
                . '<td>' . wp_kses_post(Money::html($s['amount'], $s['currency'])) . ($s['refunded'] ? '<br><small>' . esc_html(sprintf(__('%s refunded', 'hulo-business-credit'), Money::text($s['refunded'], $s['currency']))) . '</small>' : '') . '</td>'
                . '<td><small>' . esc_html(implode(', ', $parts)) . '</small></td><td>' . wp_kses_post(Money::html($s['unallocated'], $s['currency'])) . '</td><td>' . esc_html(self::statusLabel($s['status'])) . '</td><td>';
            if ($s['status'] === 'completed' && $s['method'] !== 'write_off' && $s['amount'] > $s['refunded']) {
                echo wp_kses('<details><summary>' . esc_html__('Refund', 'hulo-business-credit') . '</summary>' . self::form('refund_settlement', self::money('amount', $s['amount'] - $s['refunded'], true) . ' <input type="text" name="note" placeholder="' . esc_attr__('Note (on the statement)', 'hulo-business-credit') . '" aria-label="' . esc_attr__('Note (on the statement)', 'hulo-business-credit') . '">', __('Book refund', 'hulo-business-credit'), ['id' => $s['id']]) . '</details>', \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }

    // ── settings ─────────────────────────────────────────────────────────

    private static function settings(): void
    {
        $c = Settings::get();
        $row = static function (string $label, string $field, string $help = ''): string {
            return '<tr><th scope="row">' . esc_html($label) . '</th><td>' . $field . ($help ? '<p class="description">' . esc_html($help) . '</p>' : '') . '</td></tr>';
        };
        $num = static fn(string $n, $v, int $min = 0, int $max = 365) => '<input type="number" class="small-text" name="' . esc_attr($n) . '" min="' . $min . '" max="' . $max . '" value="' . esc_attr((string) $v) . '">';
        $text = static fn(string $n, $v, string $type = 'text') => '<input type="' . esc_attr($type) . '" class="regular-text" name="' . esc_attr($n) . '" value="' . esc_attr((string) $v) . '">';
        $check = static fn(string $n, $v, string $l) => '<label><input type="checkbox" name="' . esc_attr($n) . '" value="1"' . checked(!empty($v), true, false) . '> ' . esc_html($l) . '</label>';
        $html = '<table class="form-table">'
            . $row(__('Default payment terms (days)', 'hulo-business-credit'), $num('default_terms', $c['default_terms']), __('Due date = invoice date + terms, to the end of that day (UTC).', 'hulo-business-credit'))
            . $row(__('Default credit limit', 'hulo-business-credit'), self::money('default_limit', (int) $c['default_limit']))
            . $row(__('Grace days', 'hulo-business-credit'), $num('grace_days', $c['grace_days']), __('Days after the due date before an invoice is marked overdue. An account’s own grace days win when set.', 'hulo-business-credit'))
            . $row(__('Invoice prefix', 'hulo-business-credit'), $text('invoice_prefix', $c['invoice_prefix']))
            . $row(__('Purchase orders', 'hulo-business-credit'), $check('require_po', $c['require_po'], __('Require a purchase order number on every invoice (and order on account)', 'hulo-business-credit')))
            . $row(__('Applications', 'hulo-business-credit'), $check('allow_applications', $c['allow_applications'], __('Let customers apply for a credit account from the account page', 'hulo-business-credit')))
            . $row(__('Review every (months)', 'hulo-business-credit'), $num('review_every_months', $c['review_every_months'], 0, 120), __('0 switches credit reviews off.', 'hulo-business-credit'))
            . (Plugin::woo() ? '' : $row(__('Currency', 'hulo-business-credit'), $text('currency', $c['currency']), __('Three-letter code (GBP, EUR, USD …). When you change it, accounts with no invoices or payments yet change with it; accounts with invoices or payments keep the currency they were opened in. With WooCommerce active the store currency is used.', 'hulo-business-credit')))
            . $row(__('Customer account page', 'hulo-business-credit'), wp_dropdown_pages(['name' => 'account_page_id', 'selected' => (int) $c['account_page_id'], 'echo' => 0, 'show_option_none' => esc_html__('— none —', 'hulo-business-credit'), 'option_none_value' => '0']), __('A page with the [hulo_business_credit] shortcode or the “HULO business credit account” block.', 'hulo-business-credit') . (Plugin::woo() ? ' ' . __('With WooCommerce the account also appears under My Account, and e-mails link there.', 'hulo-business-credit') : ''))
            . $row(__('Business name', 'hulo-business-credit'), $text('business_name', $c['business_name']))
            . $row(__('Notification e-mail', 'hulo-business-credit'), $text('notify_email', $c['notify_email'], 'email'), __('Receives new applications and other merchant notices.', 'hulo-business-credit'))
            . $row(__('Reply-to address', 'hulo-business-credit'), $text('reply_to', $c['reply_to'], 'email'))
            . $row(__('How to pay (remittance text)', 'hulo-business-credit'), '<textarea name="remittance_text" rows="4" class="large-text">' . esc_textarea($c['remittance_text']) . '</textarea>', __('Bank details or payment instructions: shown on invoices, statements, the thank-you page and e-mails.', 'hulo-business-credit'))
            . $row(__('E-mail footer', 'hulo-business-credit'), '<textarea name="email_footer" rows="2" class="large-text">' . esc_textarea($c['email_footer']) . '</textarea>')
            . $row(__('E-mail accent colour', 'hulo-business-credit'), '<input type="text" name="email_accent_color" value="' . esc_attr((string) $c['email_accent_color']) . '" placeholder="#155dfc" size="9" maxlength="7">', __('Optional. A hex colour such as #155dfc for the bar and buttons in e-mails. Left empty, e-mails use WooCommerce’s e-mail base colour when WooCommerce is active, otherwise blue.', 'hulo-business-credit'))
            . $row(__('E-mail logo', 'hulo-business-credit'), '<input type="url" name="email_logo_url" value="' . esc_attr((string) $c['email_logo_url']) . '" class="regular-text" placeholder="https://">', __('Optional. The address of an image for the top of e-mails sent without WooCommerce. Left empty, your site logo or site icon is used, or else the business name.', 'hulo-business-credit'))
            . $row(__('Daily pass at', 'hulo-business-credit'), '<input type="time" name="daily_at" value="' . esc_attr($c['daily_at']) . '">', __('Site time zone. Marks overdue invoices, expires temporary limits, flags reviews and applies held funds.', 'hulo-business-credit'))
            . $row(__('Trusted proxies', 'hulo-business-credit'), '<textarea name="trusted_proxies" rows="2" class="large-text code">' . esc_textarea((string) $c['trusted_proxies']) . '</textarea>', __('Only if your site is behind a proxy or CDN: its IP addresses or CIDR ranges, one per line. Client IPs are then read from its forwarding header; otherwise only the direct connection address is used.', 'hulo-business-credit'))
            . $row(__('Uninstall', 'hulo-business-credit'), $check('delete_data', $c['delete_data'], __('Delete all business credit data when the plugin is deleted', 'hulo-business-credit')), __('Accounts, invoices, the ledger and these settings. The “Credit account” page goes to the trash, unless you have added your own content to it.', 'hulo-business-credit'))
            . '</table>';
        echo wp_kses(self::form('save_settings', $html, __('Save settings', 'hulo-business-credit'), [], 'button button-primary'), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());

        echo '<h2>' . esc_html__('Daily pass', 'hulo-business-credit') . '</h2>';
        $last = get_option('hulo_business_credit_last_run');
        if (is_array($last)) {
            /* translators: 1: date and time, 2: trigger, 3: outcome */
            echo '<p>' . esc_html(sprintf(__('Last run: %1$s (%2$s, %3$s).', 'hulo-business-credit'), wp_date('Y-m-d H:i', (int) $last['at']), $last['trigger'], $last['outcome'])) . '</p>';
            if (!empty($last['report'])) {
                $r = $last['report'];
                $bits = [];
                $own = ['scanned', 'marked_overdue', 'temp_limits_expired', 'reviews_due', 'credit_applied'];
                foreach ($own as $k) {
                    $bits[] = $k . ': ' . (is_scalar($r[$k] ?? null) ? $r[$k] : '0');
                }
                // Counts that steps added by an extension put in the report, when they did something.
                foreach ($r as $k => $v) {
                    if (is_int($v) && $v > 0 && !in_array($k, $own, true) && !in_array($k, ['ran_at', 'errors'], true)) {
                        $bits[] = sanitize_key((string) $k) . ': ' . $v;
                    }
                }
                $bits[] = 'errors: ' . (int) ($r['errors'] ?? 0);
                echo '<p><code>' . esc_html(implode(' · ', $bits)) . '</code></p>';
                if (!empty($r['error_details'])) {
                    echo '<pre>' . esc_html(implode("\n", $r['error_details'])) . '</pre>';
                }
            }
        }
        if ($next = \HuloGlobal\WooCommerce\BusinessCredit\Scheduler::next(Dunning::HOOK)) {
            /* translators: %s: date and time */
            echo '<p>' . esc_html(sprintf(__('Next run: %s', 'hulo-business-credit'), wp_date('Y-m-d H:i', (int) $next))) . '</p>';
        }
        echo wp_kses(self::form('run_daily', '', __('Run now', 'hulo-business-credit')), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());

        echo '<h2>' . esc_html__('E-mails', 'hulo-business-credit') . '</h2>';
        $opts = '';
        foreach (array_keys(Mailer::templates()) as $k) {
            $opts .= '<option value="' . esc_attr($k) . '">' . esc_html($k) . '</option>';
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $preview = sanitize_key(wp_unslash($_GET['preview'] ?? ''));
        echo wp_kses('<form method="get"><input type="hidden" name="page" value="' . esc_attr(self::SLUG) . '"><input type="hidden" name="tab" value="settings"><select name="preview">' . str_replace('value="' . esc_attr($preview) . '"', 'value="' . esc_attr($preview) . '" selected', $opts) . '</select> <button class="button">' . esc_html__('Preview', 'hulo-business-credit') . '</button></form>', \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
        if ($preview && isset(Mailer::templates()[$preview])) {
            $r = Mailer::render($preview, Mailer::sample($preview));
            echo '<p><strong>' . esc_html($r['subject']) . '</strong></p><iframe class="hulo-bc-preview" sandbox="" srcdoc="' . esc_attr(Mailer::html($r['subject'], $r['text'], ['cta' => home_url('/'), 'kind' => $preview, 'heading' => $r['heading']])) . '"></iframe>';
        }
        echo wp_kses(self::form('test_email', '<select name="kind">' . $opts . '</select> <input type="email" name="to" required value="' . esc_attr(wp_get_current_user()->user_email) . '">', __('Send test', 'hulo-business-credit')), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
        do_action('hulo_business_credit_admin_settings_after');
        echo '<p class="description hulo-bc-pro-note">' . esc_html__('HULO Business Credit Pro is a separate add-on that adds auto-approval rules, credit invitations, a reminder schedule with late fees, monthly statement e-mails, one payment for several invoices, prepaid top-ups, payment plans, company members managed by the account holder, reward points and CSV exports.', 'hulo-business-credit')
            . ' <a href="' . esc_url(Plugin::PRO_URL) . '" target="_blank" rel="noopener">' . esc_html__('Learn more', 'hulo-business-credit') . '</a></p>';
    }
}
