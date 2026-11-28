<?php
/**
 * Admin detail screens: one account (position, terms, status, limit,
 * members, settlements, funds, statement, review, invoices, ledger, history)
 * and one invoice (ledger, write-off, void, fee).
 */

namespace HuloGlobal\WooCommerce\BusinessCredit\Admin;

use HuloGlobal\WooCommerce\BusinessCredit\{Accounts, CreditMath, AccountPage, Money, Plugin, Repo, Rules, Settlements, Statements, Util};

defined('ABSPATH') || exit;

final class Account
{
    public static function render(int $id): void
    {
        global $wpdb;
        $a = Repo::account($id);
        if (!$a) {
            echo '<p>' . esc_html__('Account not found.', 'hulo-business-credit') . '</p>';
            return;
        }
        $av = Repo::availability($a);
        $c = Util::customer($a['customer_id']);
        $cur = $a['currency'];
        $m = static fn(int $v) => wp_kses_post(Money::html($v, $cur));
        echo '<p><a href="' . esc_url(Page::url(['tab' => 'accounts'])) . '">&larr; ' . esc_html__('All accounts', 'hulo-business-credit') . '</a></p>';
        echo '<h2>' . esc_html($a['company_name'] ?: $c['name']) . ' <small>' . esc_html(Repo::ref($a)) . ' · ' . esc_html(Page::statusLabel($a['status'])) . '</small></h2>';
        echo '<p>' . esc_html($c['name'] . ' <' . $c['email'] . '>') . ' · <a href="' . esc_url(get_edit_user_link($a['customer_id'])) . '">' . esc_html__('Customer profile', 'hulo-business-credit') . '</a></p>';
        if ($a['hold_reason']) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html($a['hold_reason']) . '</p></div>';
        }
        echo '<div class="hulo-bc-tiles">';
        foreach ([
            /* translators: %s: date */
            [__('Effective limit', 'hulo-business-credit'), $m($av['effective_limit']) . ($av['temp_limit'] !== null ? '<small> ' . esc_html(sprintf(__('temporary until %s', 'hulo-business-credit'), Util::date($av['temp_limit_expires_at']))) . '</small>' : '')],
            [__('Exposure', 'hulo-business-credit'), $m($av['exposure'])],
            [__('Available', 'hulo-business-credit'), $m($av['available'])],
            [__('Overdue', 'hulo-business-credit'), $m($av['overdue']) . ($av['overdue'] ? ' <small>(' . (int) $av['oldest_overdue_days'] . 'd)</small>' : '')],
            [__('Funds held', 'hulo-business-credit'), $m($av['credit_balance'])],
            [__('Next review', 'hulo-business-credit'), esc_html(Util::date(Util::ts($a['review_at']))) . (Rules::isReviewDue(Util::ts($a['review_at']), $a['status'], time()) ? ' <span class="hulo-bc-badge">' . esc_html__('due', 'hulo-business-credit') . '</span>' : '')],
        ] as [$l, $v]) {
            echo wp_kses('<div class="hulo-bc-tile"><span>' . esc_html($l) . '</span><strong>' . $v . '</strong></div>', \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
        }
        echo '</div>';
        $h = ['account_id' => $a['id']];
        $closed = $a['status'] === 'closed';

        echo '<div class="hulo-bc-cols"><div class="hulo-bc-card"><h3>' . esc_html__('Terms and details', 'hulo-business-credit') . '</h3>';
        if ($closed) {
            echo '<p>' . esc_html__('This account is closed. The customer may apply again.', 'hulo-business-credit') . '</p>';
        } else {
            echo wp_kses(Page::form('update_account',
                '<p><label>' . esc_html__('Terms (days)', 'hulo-business-credit') . ' <input type="number" class="small-text" name="terms_days" min="0" max="365" value="' . esc_attr((string) $a['terms_days']) . '"></label> '
                . '<label>' . esc_html__('Grace days', 'hulo-business-credit') . ' <input type="number" class="small-text" name="grace_days" min="0" max="365" value="' . esc_attr((string) $a['grace_days']) . '"></label> '
                . '<label><input type="checkbox" name="require_po" value="1"' . checked($a['require_po'], 1, false) . '> ' . esc_html__('Require PO', 'hulo-business-credit') . '</label></p>'
                . '<p><input type="text" name="company_name" value="' . esc_attr((string) $a['company_name']) . '" placeholder="' . esc_attr__('Company', 'hulo-business-credit') . '"> <input type="text" name="company_number" value="' . esc_attr((string) $a['company_number']) . '" placeholder="' . esc_attr__('Company number', 'hulo-business-credit') . '"> <input type="text" name="vat_number" value="' . esc_attr((string) $a['vat_number']) . '" placeholder="' . esc_attr__('VAT number', 'hulo-business-credit') . '"></p>'
                . '<p><input type="email" name="billing_email" class="regular-text" value="' . esc_attr((string) $a['billing_email']) . '" placeholder="' . esc_attr__('Billing e-mail', 'hulo-business-credit') . '"></p>'
                . '<p><textarea name="notes" rows="2" class="large-text" placeholder="' . esc_attr__('Internal notes', 'hulo-business-credit') . '">' . esc_textarea((string) $a['notes']) . '</textarea></p>',
                __('Save', 'hulo-business-credit'), $h, 'button button-primary'), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
            echo '<h4>' . esc_html__('Status', 'hulo-business-credit') . '</h4>';
            if ($a['status'] !== 'active') {
                echo wp_kses(Page::form('account_status', '', $a['status'] === 'pending' ? __('Approve', 'hulo-business-credit') : __('Reactivate', 'hulo-business-credit'), $h + ['status' => 'active']), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
            }
            if ($a['status'] !== 'suspended') {
                echo wp_kses(Page::form('account_status', '<input type="text" name="reason" placeholder="' . esc_attr__('Reason (e-mailed)', 'hulo-business-credit') . '">', __('Suspend', 'hulo-business-credit'), $h + ['status' => 'suspended']), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
            }
            echo wp_kses(Page::form('account_status', '', __('Close account', 'hulo-business-credit'), $h + ['status' => 'closed'], 'button button-link-delete'), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
            echo wp_kses('<h4>' . esc_html__('Credit limit', 'hulo-business-credit') . '</h4>' . Page::form('account_limit',
                Page::money('new_limit', $a['credit_limit'], true) . ' <select name="kind"><option value="permanent">' . esc_html__('Permanent', 'hulo-business-credit') . '</option><option value="temporary">' . esc_html__('Temporary until', 'hulo-business-credit') . '</option></select> <input type="date" name="expires_at"> <input type="text" name="reason" placeholder="' . esc_attr__('Reason', 'hulo-business-credit') . '">',
                __('Change limit', 'hulo-business-credit'), $h), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
            echo wp_kses('<h4>' . esc_html__('Review', 'hulo-business-credit') . '</h4>' . Page::form('account_review', '<input type="text" name="note" class="regular-text" placeholder="' . esc_attr__('Review note', 'hulo-business-credit') . '" value="' . esc_attr((string) $a['review_note']) . '">', __('Mark reviewed', 'hulo-business-credit'), $h), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
        }
        echo '</div><div class="hulo-bc-card"><h3>' . esc_html__('Money in', 'hulo-business-credit') . '</h3>';
        $open = Repo::openInvoices($a['id']);
        $invOpts = '<option value="">' . esc_html__('Oldest due first', 'hulo-business-credit') . '</option><option value="none">' . esc_html__('Hold as funds', 'hulo-business-credit') . '</option>';
        foreach ($open as $i) {
            $invOpts .= '<option value="' . (int) $i['id'] . '">' . esc_html($i['invoice_number'] . ' — ' . Money::text($i['balance'], $cur)) . '</option>';
        }
        $methods = '';
        foreach (Settlements::METHODS as $mm) {
            $methods .= '<option value="' . esc_attr($mm) . '">' . esc_html(Settlements::methodLabel($mm)) . '</option>';
        }
        if (!$closed) {
            echo wp_kses(Page::form('record_settlement',
                '<p><select name="method">' . $methods . '</select> ' . Page::money('amount', null, true, __('Amount', 'hulo-business-credit')) . ' <input type="text" name="reference" placeholder="' . esc_attr__('Reference', 'hulo-business-credit') . '"> <input type="date" name="received_at" value="' . esc_attr(gmdate('Y-m-d')) . '"></p>'
                . '<p><label>' . esc_html__('Allocate to', 'hulo-business-credit') . ' <select name="invoice_id">' . $invOpts . '</select></label> <input type="text" name="note" placeholder="' . esc_attr__('Note (on the statement)', 'hulo-business-credit') . '"></p>',
                __('Record settlement', 'hulo-business-credit'), $h, 'button button-primary'), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
            // Dunning::run() and Accounts::raiseInvoice() both apply held funds: say so before money is held on purpose.
            echo '<p class="description">' . esc_html__('Funds held on the account pay its open invoices automatically, oldest due first: at the next daily pass and whenever an invoice is raised.', 'hulo-business-credit') . '</p>';
        }
        /* translators: %s: amount */
        echo '<p>' . wp_kses_post(sprintf(__('Funds held: %s', 'hulo-business-credit'), Money::html($av['credit_balance'], $cur))) . '</p>';
        if ($av['credit_balance'] > 0) {
            if ($open) {
                echo wp_kses(Page::form('apply_credit', '', __('Apply held funds to open invoices', 'hulo-business-credit'), $h), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
            }
            echo wp_kses(Page::form('withdraw', Page::money('amount', $av['credit_balance'], true) . ' <input type="text" name="note" placeholder="' . esc_attr__('Note (on the statement)', 'hulo-business-credit') . '">', __('Withdraw funds', 'hulo-business-credit'), $h), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
        }
        echo '<h4>' . esc_html__('Statement', 'hulo-business-credit') . '</h4><form method="get"><input type="hidden" name="page" value="' . esc_attr(Page::SLUG) . '"><input type="hidden" name="tab" value="accounts"><input type="hidden" name="account" value="' . (int) $a['id'] . '"><input type="hidden" name="statement" value="1"><input type="date" name="from"> <input type="date" name="to"> <button class="button">' . esc_html__('Show statement', 'hulo-business-credit') . '</button></form>';
        do_action('hulo_business_credit_admin_money_after', $a, $av);
        if (!$closed) {
            $rows = '';
            for ($i = 0; $i < 5; $i++) {
                $rows .= '<tr><td><input type="text" name="lines[' . $i . '][description]" class="hulo-bc-wide"' . ($i === 0 ? ' required' : '') . '></td><td><input type="number" step="0.001" min="0" name="lines[' . $i . '][qty]" value="1" class="small-text"></td><td>' . Page::money('lines[' . $i . '][unit]', null, false, '0.00') . '</td></tr>';
            }
            echo '<h4>' . esc_html__('Raise an invoice', 'hulo-business-credit') . '</h4>';
            echo wp_kses(Page::form('raise_invoice',
                '<table class="widefat"><thead><tr><th>' . esc_html__('Description', 'hulo-business-credit') . '</th><th>' . esc_html__('Qty', 'hulo-business-credit') . '</th><th>' . esc_html__('Unit price', 'hulo-business-credit') . '</th></tr></thead><tbody>' . $rows . '</tbody></table>'
                . '<p><input type="text" name="po" placeholder="' . esc_attr__('Purchase order', 'hulo-business-credit') . '"> <label>' . esc_html__('Terms (days)', 'hulo-business-credit') . ' <input type="number" class="small-text" name="terms_days" min="0" max="365" value="' . esc_attr((string) $a['terms_days']) . '"></label> '
                . '<label><input type="checkbox" name="override_limit" value="1"> ' . esc_html__('Raise even if over the limit, overdue or without a purchase order', 'hulo-business-credit') . '</label></p>'
                . '<p><textarea name="notes" rows="2" class="large-text" placeholder="' . esc_attr__('Internal note (not shown to the customer)', 'hulo-business-credit') . '"></textarea></p>',
                __('Raise invoice', 'hulo-business-credit'), $h, 'button button-primary'), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
        }
        echo '</div></div>';

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (absint(wp_unslash($_GET['statement'] ?? 0)) === 1) {
            // phpcs:disable WordPress.Security.NonceVerification.Recommended
            $from = Util::ts(sanitize_text_field(wp_unslash($_GET['from'] ?? '')));
            $to = Util::ts(sanitize_text_field(wp_unslash($_GET['to'] ?? '')));
            // phpcs:enable
            echo wp_kses('<div class="hulo-bc-card">' . Statements::html(Statements::build($a['id'], $from, $to !== null ? $to + Util::DAY - 1 : null)) . '</div>', \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
        }

        echo '<h3>' . esc_html__('Members', 'hulo-business-credit') . '</h3>';
        $members = Accounts::members($a['id']);
        echo '<table class="widefat striped"><tbody><tr><td>' . esc_html($c['name'] . ' <' . $c['email'] . '>') . '</td><td>' . esc_html(AccountPage::roleLabel('owner')) . '</td><td></td></tr>';
        foreach ($members as $mem) {
            $roleSel = '<select name="role"><option value="buyer"' . selected($mem['role'], 'buyer', false) . '>' . esc_html__('Buyer', 'hulo-business-credit') . '</option><option value="viewer"' . selected($mem['role'], 'viewer', false) . '>' . esc_html__('Viewer', 'hulo-business-credit') . '</option></select>';
            echo wp_kses('<tr><td>' . esc_html($mem['name'] . ' <' . $mem['email'] . '>') . '</td><td>' . Page::form('member_role', $roleSel, __('Change', 'hulo-business-credit'), $h + ['member_id' => $mem['id']]) . '</td><td>'
                . Page::form('member_remove', '', __('Remove', 'hulo-business-credit'), $h + ['member_id' => $mem['id']], 'button-link button-link-delete') . '</td></tr>', \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
        }
        echo '</tbody></table>';
        if (!$closed) {
            echo wp_kses(Page::form('member_add', '<input type="email" name="email" required placeholder="' . esc_attr__('Colleague’s e-mail (registered customer)', 'hulo-business-credit') . '" class="regular-text"> <select name="role"><option value="buyer">' . esc_html(Plugin::woo() ? __('Buyer — orders on account', 'hulo-business-credit') : __('Buyer — sees and pays invoices', 'hulo-business-credit')) . '</option><option value="viewer">' . esc_html__('Viewer — sees invoices', 'hulo-business-credit') . '</option></select>', __('Add member', 'hulo-business-credit'), $h), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
        }

        do_action('hulo_business_credit_admin_account_after', $a);

        echo '<h3>' . esc_html__('Invoices', 'hulo-business-credit') . '</h3>';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        Page::invoiceTable(Repo::normAll($wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE account_id = %d ORDER BY id DESC LIMIT 100', Util::table('invoice'), $a['id']), ARRAY_A)));

        echo '<h3>' . esc_html__('Ledger', 'hulo-business-credit') . '</h3>';
        $l = Settlements::ledger($a['id'], 1, 100);
        self::ledgerTable($l['items'], $cur);
        /* translators: %s: amount */
        echo '<p>' . wp_kses_post(sprintf(__('Balance (sum of the ledger): %s', 'hulo-business-credit'), Money::html($l['balance'], $cur))) . '</p>';

        echo '<div class="hulo-bc-cols"><div class="hulo-bc-card"><h3>' . esc_html__('Limit history', 'hulo-business-credit') . '</h3><table class="widefat striped"><tbody>';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        foreach (Repo::normAll($wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE account_id = %d ORDER BY id DESC LIMIT 50', Util::table('limit_change'), $a['id']), ARRAY_A)) as $lc) {
            /* translators: %s: date */
            echo '<tr><td>' . esc_html(Util::date(Util::ts($lc['created_at']))) . '</td><td>' . esc_html(Money::text($lc['old_limit'], $cur) . ' → ' . Money::text($lc['new_limit'], $cur)) . '</td><td>' . esc_html($lc['kind'] . ($lc['expires_at'] ? ' ' . sprintf(__('until %s', 'hulo-business-credit'), Util::date(Util::ts($lc['expires_at']))) : '')) . '</td><td>' . esc_html((string) $lc['reason']) . '</td><td><small>' . esc_html((string) $lc['actor_name']) . '</small></td></tr>';
        }
        echo '</tbody></table></div><div class="hulo-bc-card"><h3>' . esc_html__('Events', 'hulo-business-credit') . '</h3><table class="widefat striped"><tbody>';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        foreach (Repo::normAll($wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE account_id = %d ORDER BY id DESC LIMIT 50', Util::table('event'), $a['id']), ARRAY_A)) as $e) {
            echo '<tr><td>' . esc_html(wp_date('Y-m-d H:i', (int) Util::ts($e['created_at']))) . '</td><td><code>' . esc_html($e['type']) . '</code></td><td><small>' . esc_html((string) $e['actor_name']) . '</small></td></tr>';
        }
        echo '</tbody></table></div></div>';
    }

    public static function ledgerTable(array $rows, ?string $cur): void
    {
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Date', 'hulo-business-credit') . '</th><th>' . esc_html__('Kind', 'hulo-business-credit') . '</th><th>' . esc_html__('Invoice', 'hulo-business-credit') . '</th><th>' . esc_html__('Reference', 'hulo-business-credit') . '</th><th>' . esc_html__('Amount', 'hulo-business-credit') . '</th><th>' . esc_html__('Note', 'hulo-business-credit') . '</th><th>' . esc_html__('By', 'hulo-business-credit') . '</th></tr></thead><tbody>';
        if (!$rows) {
            echo '<tr><td colspan="7">' . esc_html__('Nothing yet.', 'hulo-business-credit') . '</td></tr>';
        }
        foreach ($rows as $r) {
            echo '<tr><td>' . esc_html(wp_date('Y-m-d H:i', (int) Util::ts($r['created_at']))) . '</td><td>' . esc_html($r['kind']) . '</td><td>' . esc_html((string) ($r['invoice_number'] ?? '')) . '</td><td>' . esc_html((string) $r['reference']) . '</td><td>' . wp_kses_post(Money::html($r['amount'], $cur)) . '</td><td>' . esc_html((string) $r['note']) . '</td><td><small>' . esc_html((string) $r['actor_name']) . '</small></td></tr>';
        }
        echo '</tbody></table>';
    }

    public static function invoice(int $id): void
    {
        global $wpdb;
        $inv = Repo::invoice($id);
        if (!$inv) {
            echo '<p>' . esc_html__('Invoice not found.', 'hulo-business-credit') . '</p>';
            return;
        }
        $a = Repo::mustAccount($inv['account_id']);
        $cur = $inv['currency'];
        $order = $inv['order_id'] && function_exists('wc_get_order') ? wc_get_order($inv['order_id']) : null;
        echo '<p><a href="' . esc_url(Page::url(['tab' => 'invoices'])) . '">&larr; ' . esc_html__('All invoices', 'hulo-business-credit') . '</a></p>';
        echo '<h2>' . esc_html($inv['invoice_number']) . ' <small>' . esc_html(Page::statusLabel($inv['status'])) . '</small></h2><table class="widefat striped hulo-bc-narrow"><tbody>';
        $rows = [
            __('Account', 'hulo-business-credit') => '<a href="' . esc_url(Page::url(['tab' => 'accounts', 'account' => $a['id']])) . '">' . esc_html($a['company_name'] ?: Util::customer($a['customer_id'])['name']) . '</a>',
            __('Order', 'hulo-business-credit') => $order ? '<a href="' . esc_url($order->get_edit_order_url()) . '">' . esc_html($order->get_order_number()) . '</a>' : esc_html((string) $inv['order_number']),
            __('Placed by', 'hulo-business-credit') => esc_html($inv['placed_by'] ? Util::customer($inv['placed_by'])['name'] : '—'),
            __('Issued', 'hulo-business-credit') => esc_html(Util::date(Util::ts($inv['issued_at']))),
            __('Due', 'hulo-business-credit') => esc_html(Util::date(Util::ts($inv['due_at']))) . (CreditMath::daysPastDue($inv, time()) && CreditMath::isOpen($inv['status']) ? ' (' . (int) CreditMath::daysPastDue($inv, time()) . ' ' . esc_html__('days overdue', 'hulo-business-credit') . ')' : ''),
            __('Amount', 'hulo-business-credit') => Money::html($inv['amount'], $cur),
            __('Fees', 'hulo-business-credit') => Money::html($inv['late_fee'], $cur),
            __('Paid', 'hulo-business-credit') => Money::html($inv['paid'], $cur),
            __('Balance', 'hulo-business-credit') => '<strong>' . Money::html($inv['balance'], $cur) . '</strong>',
            __('Purchase order', 'hulo-business-credit') => esc_html((string) $inv['purchase_order']),
            __('Internal notes', 'hulo-business-credit') => nl2br(esc_html((string) $inv['notes'])),
        ];
        $optional = [__('Order', 'hulo-business-credit'), __('Placed by', 'hulo-business-credit'), __('Purchase order', 'hulo-business-credit'), __('Internal notes', 'hulo-business-credit')];
        foreach ($rows as $l => $v) {
            if (in_array($l, $optional, true) && in_array(trim(wp_strip_all_tags((string) $v)), ['', '—'], true)) {
                continue;
            }
            echo '<tr><th>' . esc_html($l) . '</th><td>' . wp_kses_post($v) . '</td></tr>';
        }
        echo '</tbody></table>';
        $lines = Util::json($inv['line_items'] ?? '[]');
        if ($lines) {
            echo '<h3>' . esc_html__('Lines', 'hulo-business-credit') . '</h3><table class="widefat striped hulo-bc-narrow hulo-bc-lines"><thead><tr><th>' . esc_html__('Description', 'hulo-business-credit') . '</th><th class="hulo-bc-num">' . esc_html__('Qty', 'hulo-business-credit') . '</th><th class="hulo-bc-num">' . esc_html__('Unit price', 'hulo-business-credit') . '</th><th class="hulo-bc-num">' . esc_html__('Total', 'hulo-business-credit') . '</th></tr></thead><tbody>';
            foreach ($lines as $ln) {
                echo '<tr><td>' . esc_html((string) ($ln['description'] ?? '')) . '</td><td class="hulo-bc-num">' . esc_html((string) ($ln['qty'] ?? 1)) . '</td><td class="hulo-bc-num">' . wp_kses_post(Money::html((int) ($ln['unit'] ?? 0), $cur)) . '</td><td class="hulo-bc-num">' . wp_kses_post(Money::html((int) ($ln['total'] ?? 0), $cur)) . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        if (CreditMath::isOpen($inv['status'])) {
            $h = ['invoice_id' => $inv['id']];
            echo wp_kses('<div class="hulo-bc-cols"><div class="hulo-bc-card">'
                . Page::form('invoice_remind', '', __('Send payment reminder', 'hulo-business-credit'), $h, 'button button-primary')
                /* translators: %s: date */
                . ($inv['last_reminder_at'] ? '<p class="description">' . esc_html(sprintf(__('Last reminder: %s', 'hulo-business-credit'), Util::date(Util::ts($inv['last_reminder_at'])))) . '</p>' : '')
                . Page::form('invoice_credit_note', Page::money('amount', null, true, __('Credit amount', 'hulo-business-credit')) . ' <input type="text" name="note" placeholder="' . esc_attr__('Reason (on the statement)', 'hulo-business-credit') . '">', __('Credit note', 'hulo-business-credit'), $h)
                . (\HuloGlobal\WooCommerce\BusinessCredit\Payments::available() ? Page::form('invoice_pay_link', '', __('Create an online pay link', 'hulo-business-credit'), $h) : '')
                . Page::form('invoice_fee', Page::money('amount', null, true, __('Fee amount', 'hulo-business-credit')) . ' <input type="text" name="note" placeholder="' . esc_attr__('Fee note (on the statement)', 'hulo-business-credit') . '">', __('Add fee', 'hulo-business-credit'), $h)
                . Page::form('invoice_write_off', '<input type="text" name="note" placeholder="' . esc_attr__('Reason (on the statement)', 'hulo-business-credit') . '">', __('Write off balance', 'hulo-business-credit'), $h)
                . ($inv['paid'] === 0 ? Page::form('invoice_void', '<input type="text" name="note" placeholder="' . esc_attr__('Reason (on the statement)', 'hulo-business-credit') . '">', __('Void invoice', 'hulo-business-credit'), $h, 'button button-link-delete') : '')
                . '</div></div>', \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
        }
        do_action('hulo_business_credit_admin_invoice_after', $inv);
        echo '<h3>' . esc_html__('Ledger', 'hulo-business-credit') . '</h3>';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        self::ledgerTable(Repo::normAll($wpdb->get_results($wpdb->prepare('SELECT l.*, i.invoice_number FROM %i l JOIN %i i ON i.id = l.invoice_id WHERE l.invoice_id = %d ORDER BY l.id ASC', Util::table('ledger'), Util::table('invoice'), $inv['id']), ARRAY_A)), $cur);
    }
}
