<?php
/**
 * Every admin form posts to admin-post.php?action=hulo_bc with `do`. Each
 * action checks manage_options (or manage_woocommerce with WooCommerce) and its own nonce (hulo_bc_<do>).
 * Add-ons register more with the `hulo_business_credit_admin_actions` filter
 * (do => callable(array $post): string notice).
 */

namespace HuloGlobal\WooCommerce\BusinessCredit\Admin;

use HuloGlobal\WooCommerce\BusinessCredit\{Accounts, BcError, Dunning, Mailer, Money, Settings, Settlements, Util};

defined('ABSPATH') || exit;

final class Actions
{
    public static function hooks(): void
    {
        add_action('admin_post_hulo_bc', [self::class, 'dispatch']);
    }

    /** @return array<string, callable> */
    public static function handlers(): array
    {
        $h = [
            'save_settings' => static function (array $p): string {
                $old = Settings::get()['daily_at'];
                $oldCurrency = Money::storeCurrency();
                $bools = ['require_po', 'delete_data', 'allow_applications'];
                foreach ($bools as $b) {
                    $p[$b] = !empty($p[$b]);
                }
                $p['default_limit'] = Money::parse($p['default_limit'] ?? 0);
                if (!isset($p['currency'])) {
                    unset($p['currency']);
                }
                $new = Settings::save($p);
                if ($new['daily_at'] !== $old) {
                    Dunning::reschedule();
                }
                // Accounts opened before the currency was set follow it while nothing is booked on them.
                $currency = Money::storeCurrency();
                $moved = $currency !== $oldCurrency ? Accounts::adoptCurrency($currency, Util::actor()) : 0;
                return $moved
                    /* translators: 1: number of accounts, 2: currency code */
                    ? sprintf(_n('Settings saved. %1$d account with no invoices or payments yet now uses %2$s.', 'Settings saved. %1$d accounts with no invoices or payments yet now use %2$s.', $moved, 'hulo-business-credit'), $moved, $currency)
                    : __('Settings saved.', 'hulo-business-credit');
            },
            'run_daily' => static function (): string {
                $r = Dunning::run(time(), 'manual');
                return !empty($r['locked']) ? __('A daily pass is already running — try again in a minute.', 'hulo-business-credit')
                    /* translators: 1: invoices marked overdue, 2: errors */
                    : sprintf(__('Daily pass finished: %1$d marked overdue, %2$d errors.', 'hulo-business-credit'), $r['marked_overdue'], $r['errors']);
            },
            'test_email' => static function (array $p): string {
                $kind = sanitize_key($p['kind'] ?? '');
                $ok = isset(Mailer::templates()[$kind]) && Mailer::send($kind, sanitize_email($p['to'] ?? ''), Mailer::sample($kind), ['cta' => home_url('/')]);
                return $ok ? __('Test e-mail sent.', 'hulo-business-credit') : __('The test e-mail could not be sent.', 'hulo-business-credit');
            },
            'create_account' => static function (array $p): string {
                $uid = absint($p['customer_id'] ?? 0);
                if (!$uid && ($u = Util::findUser(sanitize_text_field((string) ($p['customer'] ?? ''))))) {
                    $uid = (int) $u->ID;
                }
                $a = Accounts::create($uid ?: 999999999, [
                    'credit_limit' => Money::parse($p['credit_limit'] ?? 0), 'terms_days' => $p['terms_days'] ?? null,
                    'company_name' => $p['company_name'] ?? null, 'require_po' => !empty($p['require_po']),
                ], Util::actor());
                self::$redirect = Page::url(['tab' => 'accounts', 'account' => $a['id']]);
                return __('Account opened.', 'hulo-business-credit');
            },
            'update_account' => static function (array $p): string {
                $p['require_po'] = !empty($p['require_po']);
                Accounts::update(self::id($p, 'account_id'), $p, Util::actor());
                return __('Account saved.', 'hulo-business-credit');
            },
            'account_status' => static function (array $p): string {
                Accounts::setStatus(self::id($p, 'account_id'), sanitize_key($p['status'] ?? ''), (string) Util::str($p['reason'] ?? '', 255), Util::actor());
                return __('Status changed.', 'hulo-business-credit');
            },
            'account_limit' => static function (array $p): string {
                $exp = !empty($p['expires_at']) ? Util::ts(sanitize_text_field($p['expires_at'])) : null;
                Accounts::changeLimit(self::id($p, 'account_id'), Money::parse($p['new_limit'] ?? 0), sanitize_key($p['kind'] ?? 'permanent'), $exp !== null ? $exp + Util::DAY - 1 : null, (string) Util::str($p['reason'] ?? '', 500), Util::actor());
                return __('Limit changed.', 'hulo-business-credit');
            },
            'account_review' => static function (array $p): string {
                Accounts::markReviewed(self::id($p, 'account_id'), (string) Util::str($p['note'] ?? '', 500), Util::actor());
                return __('Review recorded.', 'hulo-business-credit');
            },
            'member_add' => static function (array $p): string {
                Accounts::addMember(self::id($p, 'account_id'), sanitize_email($p['email'] ?? ''), sanitize_key($p['role'] ?? ''), Util::actor());
                return __('Member added.', 'hulo-business-credit');
            },
            'member_role' => static function (array $p): string {
                Accounts::changeRole(self::id($p, 'account_id'), self::id($p, 'member_id'), sanitize_key($p['role'] ?? ''), Util::actor());
                return __('Role changed.', 'hulo-business-credit');
            },
            'member_remove' => static function (array $p): string {
                Accounts::removeMember(self::id($p, 'account_id'), self::id($p, 'member_id'), Util::actor());
                return __('Member removed.', 'hulo-business-credit');
            },
            'record_settlement' => static function (array $p): string {
                $amount = Money::parse($p['amount'] ?? 0);
                $target = (string) ($p['invoice_id'] ?? '');
                $alloc = $target === 'none' ? [] : (ctype_digit($target) ? [['invoice_id' => (int) $target, 'amount' => $amount]] : 'auto');
                $rec = Util::ts(sanitize_text_field($p['received_at'] ?? ''));
                $r = Settlements::record(self::id($p, 'account_id'), [
                    'method' => sanitize_key($p['method'] ?? ''), 'amount' => $amount, 'reference' => $p['reference'] ?? null,
                    'received_at' => $rec !== null ? $rec + 12 * 3600 : null, 'allocations' => $alloc, 'note' => $p['note'] ?? null,
                ], Util::actor());
                return $r['duplicate'] ? __('That payment was already recorded.', 'hulo-business-credit') : __('Settlement recorded.', 'hulo-business-credit');
            },
            'apply_credit' => static function (array $p): string {
                $r = Settlements::applyCredit(self::id($p, 'account_id'), Util::actor());
                /* translators: %s: amount */
                return sprintf(__('%s of held funds applied.', 'hulo-business-credit'), Money::text($r['applied']));
            },
            'withdraw' => static function (array $p): string {
                Settlements::withdraw(self::id($p, 'account_id'), Money::parse($p['amount'] ?? 0), (string) Util::str($p['note'] ?? '', 500), Util::actor());
                return __('Withdrawal booked. Return the money through your bank or payment provider.', 'hulo-business-credit');
            },
            'refund_settlement' => static function (array $p): string {
                Settlements::refund(self::id($p, 'id'), Money::parse($p['amount'] ?? 0), (string) Util::str($p['note'] ?? '', 500), Util::actor());
                return __('Refund booked in the ledger. Send the money back through your bank or payment provider.', 'hulo-business-credit');
            },
            'invoice_fee' => static function (array $p): string {
                Settlements::addFee(self::id($p, 'invoice_id'), Money::parse($p['amount'] ?? 0), (string) Util::str($p['note'] ?? '', 500), Util::actor());
                return __('Fee added.', 'hulo-business-credit');
            },
            'invoice_write_off' => static function (array $p): string {
                Settlements::writeOff(self::id($p, 'invoice_id'), (string) Util::str($p['note'] ?? '', 500), Util::actor());
                return __('Invoice written off.', 'hulo-business-credit');
            },
            'invoice_remind' => static function (array $p): string {
                $ok = \HuloGlobal\WooCommerce\BusinessCredit\Reminders::send(\HuloGlobal\WooCommerce\BusinessCredit\Repo::mustInvoice(self::id($p, 'invoice_id')), time(), null, Util::actor());
                return $ok ? __('Reminder sent.', 'hulo-business-credit') : __('The reminder could not be sent (no e-mail address?).', 'hulo-business-credit');
            },
            'raise_invoice' => static function (array $p): string {
                $raw = [];
                foreach ((array) ($p['lines'] ?? []) as $l) {
                    $raw[] = ['description' => $l['description'] ?? '', 'qty' => $l['qty'] ?? 1, 'unit' => Money::parse($l['unit'] ?? 0)];
                }
                $n = Accounts::normaliseLines($raw);
                $inv = Accounts::raiseInvoice(self::id($p, 'account_id'), [
                    'amount' => $n['total'], 'lines' => $n['lines'], 'po' => Util::str($p['po'] ?? null, 128),
                    'terms_days' => $p['terms_days'] ?? null, 'notes' => $p['notes'] ?? null, 'override_limit' => !empty($p['override_limit']),
                ], Util::actor());
                self::$redirect = Page::url(['tab' => 'invoices', 'invoice' => $inv['id']]);
                /* translators: %s: invoice number */
                return sprintf(__('Invoice %s raised and e-mailed to the customer.', 'hulo-business-credit'), $inv['invoice_number']);
            },
            'invoice_credit_note' => static function (array $p): string {
                Accounts::creditNote(self::id($p, 'invoice_id'), Money::parse($p['amount'] ?? 0), (string) Util::str($p['note'] ?? '', 500), Util::actor());
                return __('Credit note recorded.', 'hulo-business-credit');
            },
            'invoice_pay_link' => static function (array $p): string {
                $id = self::id($p, 'invoice_id');
                $l = \HuloGlobal\WooCommerce\BusinessCredit\Payments::payLink($id, null, \HuloGlobal\WooCommerce\BusinessCredit\AccountPage::invoiceUrl($id), Util::actor());
                /* translators: %s: payment page URL */
                return sprintf(__('Pay link (send it to the customer): %s', 'hulo-business-credit'), $l['url']);
            },
            'invoice_void' => static function (array $p): string {
                Settlements::void(self::id($p, 'invoice_id'), (string) Util::str($p['note'] ?? '', 500), Util::actor());
                return __('Invoice voided.', 'hulo-business-credit');
            },
            'approve_application' => static function (array $p): string {
                Accounts::approve(self::id($p, 'id'), Money::parse($p['credit_limit'] ?? 0), isset($p['terms_days']) && $p['terms_days'] !== '' ? (int) $p['terms_days'] : null, (string) Util::str($p['note'] ?? '', 1000), Util::actor());
                return __('Application approved — the account is active.', 'hulo-business-credit');
            },
            'reject_application' => static function (array $p): string {
                Accounts::reject(self::id($p, 'id'), (string) Util::str($p['note'] ?? '', 1000), Util::actor());
                return __('Application rejected.', 'hulo-business-credit');
            },
            'create_application' => static function (array $p): string {
                $p['requested_limit'] = Money::parse($p['requested_limit'] ?? 0);
                Accounts::submitApplication($p, null, 'admin', Util::actor());
                return __('Application recorded.', 'hulo-business-credit');
            },
        ];
        return (array) apply_filters('hulo_business_credit_admin_actions', $h);
    }

    /**
     * The fields each action reads, by type. Every field is read from
     * $_POST on its own and sanitised for its type before a handler sees it.
     * Add-ons describe their actions with `hulo_business_credit_admin_action_fields`.
     * @return array<string, array<string, string>>
     */
    public static function fields(): array
    {
        $acct = ['account_id' => 'int'];
        $inv = ['invoice_id' => 'int'];
        $f = [
            'run_daily' => [],
            'save_settings' => ['default_terms' => 'text', 'default_limit' => 'text', 'grace_days' => 'text', 'invoice_prefix' => 'text', 'require_po' => 'bool',
                'allow_applications' => 'bool', 'review_every_months' => 'text', 'business_name' => 'text', 'notify_email' => 'email', 'reply_to' => 'email',
                'remittance_text' => 'textarea', 'email_footer' => 'textarea', 'daily_at' => 'text', 'delete_data' => 'bool', 'currency' => 'text', 'account_page_id' => 'int', 'trusted_proxies' => 'textarea',
                'email_accent_color' => 'text', 'email_logo_url' => 'text'],
            'test_email' => ['kind' => 'key', 'to' => 'email'],
            'create_account' => ['customer_id' => 'int', 'customer' => 'text', 'credit_limit' => 'text', 'terms_days' => 'text', 'company_name' => 'text', 'require_po' => 'bool'],
            'update_account' => $acct + ['terms_days' => 'text', 'grace_days' => 'text', 'require_po' => 'bool', 'company_name' => 'text', 'company_number' => 'text', 'vat_number' => 'text', 'billing_email' => 'email', 'notes' => 'textarea'],
            'account_status' => $acct + ['status' => 'key', 'reason' => 'text'],
            'account_limit' => $acct + ['new_limit' => 'text', 'kind' => 'key', 'expires_at' => 'text', 'reason' => 'text'],
            'account_review' => $acct + ['note' => 'text'],
            'member_add' => $acct + ['email' => 'email', 'role' => 'key'],
            'member_role' => $acct + ['member_id' => 'int', 'role' => 'key'],
            'member_remove' => $acct + ['member_id' => 'int'],
            'record_settlement' => $acct + ['method' => 'key', 'amount' => 'text', 'reference' => 'text', 'received_at' => 'text', 'invoice_id' => 'text', 'note' => 'text'],
            'apply_credit' => $acct,
            'withdraw' => $acct + ['amount' => 'text', 'note' => 'text'],
            'refund_settlement' => ['id' => 'int', 'amount' => 'text', 'note' => 'text'],
            'invoice_fee' => $inv + ['amount' => 'text', 'note' => 'text'],
            'invoice_write_off' => $inv + ['note' => 'text'],
            'invoice_void' => $inv + ['note' => 'text'],
            'invoice_remind' => $inv,
            'invoice_credit_note' => $inv + ['amount' => 'text', 'note' => 'text'],
            'invoice_pay_link' => $inv,
            'raise_invoice' => $acct + ['lines' => 'lines', 'po' => 'text', 'terms_days' => 'text', 'notes' => 'textarea', 'override_limit' => 'bool'],
            'approve_application' => ['id' => 'int', 'credit_limit' => 'text', 'terms_days' => 'text', 'note' => 'text'],
            'reject_application' => ['id' => 'int', 'note' => 'text'],
            'create_application' => ['email' => 'email', 'company_name' => 'text', 'company_number' => 'text', 'requested_limit' => 'text'],
        ];
        return (array) apply_filters('hulo_business_credit_admin_action_fields', $f);
    }

    /**
     * Read the listed fields of action $do from the request, one by one,
     * sanitised by type, after verifying that action's own nonce (the request
     * dies on a missing or wrong nonce). Only fields that were sent are returned.
     */
    public static function read(string $do, array $spec): array
    {
        check_admin_referer('hulo_bc_' . $do);
        $out = [];
        foreach ($spec as $name => $type) {
            if (!isset($_POST[$name])) {
                continue;
            }
            switch ($type) {
                case 'int':
                    $out[$name] = absint(wp_unslash($_POST[$name]));
                    break;
                case 'key':
                    $out[$name] = sanitize_key(wp_unslash($_POST[$name]));
                    break;
                case 'email':
                    $out[$name] = sanitize_email(sanitize_text_field(wp_unslash($_POST[$name])));
                    break;
                case 'textarea':
                    $out[$name] = sanitize_textarea_field(wp_unslash($_POST[$name]));
                    break;
                case 'bool':
                    $out[$name] = '1';
                    break;
                case 'lines':
                    $rows = [];
                    $raw = is_array($_POST[$name]) ? map_deep(wp_unslash($_POST[$name]), 'sanitize_text_field') : [];
                    foreach ($raw as $row) {
                        if (is_array($row)) {
                            $rows[] = ['description' => (string) ($row['description'] ?? ''), 'qty' => (string) ($row['qty'] ?? '1'), 'unit' => (string) ($row['unit'] ?? '')];
                        }
                    }
                    $out[$name] = $rows;
                    break;
                case 'rows':
                    // A list of rows of plain text fields (each sanitised as text; the handler casts them).
                    $rows = [];
                    $raw = is_array($_POST[$name]) ? map_deep(wp_unslash($_POST[$name]), 'sanitize_text_field') : [];
                    foreach ($raw as $row) {
                        if (is_array($row)) {
                            $rows[] = array_filter($row, static fn($v, $k) => is_string($k) && is_scalar($v), ARRAY_FILTER_USE_BOTH);
                        }
                    }
                    $out[$name] = $rows;
                    break;
                default:
                    $out[$name] = sanitize_text_field(wp_unslash($_POST[$name]));
            }
        }
        return $out;
    }

    private static ?string $redirect = null;

    public static function setRedirect(string $url): void
    {
        self::$redirect = $url;
    }

    public static function id(array $p, string $k): int
    {
        $id = absint($p[$k] ?? 0);
        if (!$id) {
            throw new BcError('bad_request', esc_html__('Missing identifier.', 'hulo-business-credit'));
        }
        return $id;
    }

    /** admin-post handler; returns [type, text] when $return is set (tests). */
    public static function dispatch(bool $return = false)
    {
        if (!\HuloGlobal\WooCommerce\BusinessCredit\Plugin::canManage()) {
            wp_die(esc_html__('You do not have permission to do that.', 'hulo-business-credit'), 403);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- names the action whose own nonce is verified just below, before any field is read.
        $do = sanitize_key(wp_unslash($_POST['do'] ?? ''));
        $handlers = self::handlers();
        if (!isset($handlers[$do])) {
            wp_die(esc_html__('Unknown action.', 'hulo-business-credit'), 400);
        }
        check_admin_referer('hulo_bc_' . $do);
        $post = self::read($do, (array) (self::fields()[$do] ?? []));
        self::$redirect = null;
        try {
            $msg = (string) call_user_func($handlers[$do], $post);
            $type = 'success';
        } catch (BcError $e) {
            $msg = $e->getMessage();
            $type = 'error';
        }
        if ($return) {
            return [$type, $msg];
        }
        if ($msg !== '') {
            set_transient('hulo_bc_notice_' . get_current_user_id(), ['type' => $type, 'text' => $msg], 60);
        }
        wp_safe_redirect(self::$redirect ?: (wp_get_referer() ?: Page::url()));
        exit;
    }
}
