<?php
/**
 * Customer and merchant e-mails: plain-text templates with {{vars}}, sent as
 * HTML (EmailLayout) with a plain-text alternative, through wp_mail(), or
 * through the WooCommerce mailer (in the store's e-mail template) while
 * WooCommerce is active. Sending never throws; a failure returns false and is
 * logged in the event log.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Mailer
{
    private const SIGN_OFF = "\n\nKind regards,\n{{businessName}}";

    public static function templates(): array
    {
        $woo = Plugin::woo();
        $t = [
            'application_received' => [
                'subject' => __('We have received your credit account application', 'hulo-business-credit'),
                'body' => __("Hi {{customerName}},\n\nThank you for applying for a credit account with {{businessName}}. We have received your application and will review it shortly.\n\nRequested credit limit: {{creditLimit}}\n\n{{note}}\n\nWe will e-mail you as soon as a decision has been made.", 'hulo-business-credit') . self::SIGN_OFF,
            ],
            'application_approved' => [
                'subject' => __('Your credit account with {{businessName}} has been approved', 'hulo-business-credit'),
                'body' => __("Hi {{customerName}},\n\nGood news — your credit account has been approved.\n\nCredit limit: {{creditLimit}}\nPayment terms: {{termsDays}} days\n\n{{checkoutLine}}\n\nYour invoices and statements are here:\n{{statementUrl}}\n\n{{note}}", 'hulo-business-credit') . self::SIGN_OFF,
            ],
            'application_rejected' => [
                'subject' => __('Your credit account application with {{businessName}}', 'hulo-business-credit'),
                // "Our other payment methods" only where there is a checkout (WooCommerce).
                'body' => ($woo
                    ? __("Hi {{customerName}},\n\nThank you for applying for a credit account with {{businessName}}. Unfortunately we are unable to offer a credit account at this time.\n\n{{note}}\n\nYou are welcome to keep ordering with our other payment methods, and to apply again in the future.", 'hulo-business-credit')
                    : __("Hi {{customerName}},\n\nThank you for applying for a credit account with {{businessName}}. Unfortunately we are unable to offer a credit account at this time.\n\n{{note}}\n\nYou are welcome to apply again in the future.", 'hulo-business-credit')) . self::SIGN_OFF,
            ],
            'invoice_issued' => [
                'subject' => __('Invoice {{invoiceNumber}} from {{businessName}} — due {{dueDate}}', 'hulo-business-credit'),
                'body' => __("Hi {{customerName}},\n\nHere is invoice {{invoiceNumber}} from {{businessName}}. It has been added to your credit account.\n\n{{lineItems}}\n\nInvoice number: {{invoiceNumber}}\nAmount: {{amount}}\nDue date: {{dueDate}}\n{{purchaseOrderLine}}\nAvailable credit: {{availableCredit}} (limit {{creditLimit}})\n\nView it online:\n{{payUrl}}\n\n{{remittanceText}}", 'hulo-business-credit') . self::SIGN_OFF,
            ],
            'settlement_received' => [
                'subject' => __('Payment received — thank you, from {{businessName}}', 'hulo-business-credit'),
                'body' => __("Hi {{customerName}},\n\nWe have received your payment of {{amount}}{{reference}} and applied it to your account.\n\n{{allocationLines}}\n\nAvailable credit: {{availableCredit}} (limit {{creditLimit}})\n\nYour up-to-date statement is here:\n{{statementUrl}}", 'hulo-business-credit') . self::SIGN_OFF,
            ],
            'reminder_before' => [
                'subject' => __('Invoice {{invoiceNumber}} from {{businessName}} is due on {{dueDate}}', 'hulo-business-credit'),
                'body' => __("Hi {{customerName}},\n\nA friendly reminder that invoice {{invoiceNumber}} for {{amount}} is due for payment on {{dueDate}}.\n\nYou can view and pay it here:\n{{payUrl}}\n\n{{remittanceText}}\n\nIf you have already arranged payment, thank you — please ignore this e-mail.", 'hulo-business-credit') . self::SIGN_OFF,
            ],
            'reminder_due' => [
                'subject' => __('Invoice {{invoiceNumber}} from {{businessName}} is due today', 'hulo-business-credit'),
                'body' => __("Hi {{customerName}},\n\nInvoice {{invoiceNumber}} for {{amount}} is due for payment today ({{dueDate}}).\n\nYou can view and pay it here:\n{{payUrl}}\n\n{{remittanceText}}\n\nIf payment is already on its way, thank you — please ignore this e-mail.", 'hulo-business-credit') . self::SIGN_OFF,
            ],
            'reminder_overdue' => [
                'subject' => __('Overdue: invoice {{invoiceNumber}} from {{businessName}} ({{daysOverdue}} days)', 'hulo-business-credit'),
                'body' => __("Hi {{customerName}},\n\nOur records show that invoice {{invoiceNumber}} for {{amount}} was due on {{dueDate}} and is now {{daysOverdue}} days overdue.\n\nPlease settle it as soon as possible to keep your credit account in good standing:\n{{payUrl}}\n\n{{remittanceText}}\n\nIf you believe this is a mistake, or payment has already been made, please reply so we can update our records.", 'hulo-business-credit') . self::SIGN_OFF,
            ],
            'suspended' => [
                'subject' => __('Your credit account with {{businessName}} has been suspended', 'hulo-business-credit'),
                'body' => ($woo
                    ? __("Hi {{customerName}},\n\nYour credit account has been placed on hold.\n\nReason: {{reason}}\n\nOrders on account cannot be placed until this is resolved. Your open invoices are here:\n{{statementUrl}}\n\n{{remittanceText}}\n\nPlease reply to this e-mail if you would like to discuss it.", 'hulo-business-credit')
                    : __("Hi {{customerName}},\n\nYour credit account has been placed on hold.\n\nReason: {{reason}}\n\nNew invoices cannot be raised on the account until this is resolved. Your open invoices are here:\n{{statementUrl}}\n\n{{remittanceText}}\n\nPlease reply to this e-mail if you would like to discuss it.", 'hulo-business-credit')) . self::SIGN_OFF,
            ],
            'member_added' => [
                'subject' => __('You have been added to a credit account at {{businessName}}', 'hulo-business-credit'),
                'body' => __("Hi {{customerName}},\n\nYou have been added to the {{companyName}} trade credit account with {{businessName}} as a {{role}}.\n\n{{roleLine}}\n\nYou can see the account, its invoices and statements here:\n{{accountUrl}}", 'hulo-business-credit') . self::SIGN_OFF,
            ],
        ];
        // For the site owner (the notification e-mail address in the settings).
        $t['application_notify'] = [
            'subject' => __('New credit account application: {{companyName}}', 'hulo-business-credit'),
            'body' => __("Hi,\n\nA credit account application is waiting for a decision.\n\nCompany: {{companyName}}\nApplicant: {{customerName}} <{{email}}>\nRequested credit limit: {{creditLimit}}\nRequested terms: {{termsDays}} days\n\nApprove or reject it under HULO → Business credit → Applications:\n{{adminUrl}}", 'hulo-business-credit') . self::SIGN_OFF,
        ];
        if ($woo) {
            // An order paid on account at the WooCommerce checkout.
            $t['order_on_account'] = [
                'subject' => __('Invoice {{invoiceNumber}} from {{businessName}} — due {{dueDate}}', 'hulo-business-credit'),
                'body' => __("Hi {{customerName}},\n\nThank you for your order{{orderRef}}. It has been charged to your credit account.\n\nInvoice number: {{invoiceNumber}}\nAmount: {{amount}}\nDue date: {{dueDate}}\n{{purchaseOrderLine}}\nAvailable credit after this order: {{availableCredit}} (limit {{creditLimit}})\n\nView it online:\n{{payUrl}}\n\n{{remittanceText}}", 'hulo-business-credit') . self::SIGN_OFF,
            ];
        }
        /** Add-ons register more kinds here: kind => [subject, body]. */
        return (array) apply_filters('hulo_business_credit_email_templates', $t);
    }

    /**
     * Per-kind presentation: the heading (may use {{vars}}), the button label,
     * a warning box for the opening paragraph, and the compact layout for
     * e-mails to the site owner. Kinds added through the filter may carry the
     * same keys; without them the heading is the subject.
     */
    public static function meta(string $kind): array
    {
        $m = [
            'application_received' => ['heading' => __('Application received', 'hulo-business-credit')],
            'application_approved' => ['heading' => __('Your credit account is approved', 'hulo-business-credit'), 'cta_label' => __('View your credit account', 'hulo-business-credit')],
            'application_rejected' => ['heading' => __('Your credit account application', 'hulo-business-credit')],
            'invoice_issued' => ['heading' => __('Invoice {{invoiceNumber}}', 'hulo-business-credit'), 'cta_label' => __('View invoice', 'hulo-business-credit')],
            'order_on_account' => ['heading' => __('Invoice {{invoiceNumber}}', 'hulo-business-credit'), 'cta_label' => __('View invoice', 'hulo-business-credit')],
            'settlement_received' => ['heading' => __('Payment received, thank you', 'hulo-business-credit'), 'cta_label' => __('View statement', 'hulo-business-credit')],
            'reminder_before' => ['heading' => __('Invoice {{invoiceNumber}} is due on {{dueDate}}', 'hulo-business-credit'), 'cta_label' => __('View invoice', 'hulo-business-credit')],
            'reminder_due' => ['heading' => __('Invoice {{invoiceNumber}} is due today', 'hulo-business-credit'), 'cta_label' => __('View invoice', 'hulo-business-credit')],
            'reminder_overdue' => ['heading' => __('Invoice {{invoiceNumber}} is overdue', 'hulo-business-credit'), 'cta_label' => __('View invoice', 'hulo-business-credit'), 'warn' => true],
            'suspended' => ['heading' => __('Your credit account is on hold', 'hulo-business-credit'), 'cta_label' => __('View open invoices', 'hulo-business-credit'), 'warn' => true],
            'member_added' => ['heading' => __('You have been added to a credit account', 'hulo-business-credit'), 'cta_label' => __('View the account', 'hulo-business-credit')],
            'application_notify' => ['heading' => __('New credit account application', 'hulo-business-credit'), 'admin' => true],
        ];
        $tpl = self::templates()[$kind] ?? [];
        return array_merge(['heading' => '', 'cta_label' => '', 'warn' => false, 'admin' => false], $m[$kind] ?? [], array_intersect_key((array) $tpl, array_flip(['heading', 'cta_label', 'warn', 'admin'])));
    }

    /** @return array{subject: string, text: string, heading: string} */
    public static function render(string $kind, array $vars): array
    {
        $tpl = self::templates()[$kind] ?? null;
        if (!$tpl) {
            return ['subject' => '', 'text' => '', 'heading' => ''];
        }
        $cfg = Settings::get();
        $vars += ['businessName' => $cfg['business_name'] ?: get_bloginfo('name'), 'remittanceText' => $cfg['remittance_text'], 'statementUrl' => AccountPage::url(), 'note' => ''];
        $sub = static fn(string $s) => preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', static fn($m) => isset($vars[$m[1]]) ? (string) $vars[$m[1]] : '', $s);
        $text = trim(preg_replace("/\n{3,}/", "\n\n", preg_replace("/[ \t]+\n/", "\n", $sub($tpl['body']))));
        $subject = trim(preg_replace('/\s+/', ' ', $sub($tpl['subject'])));
        $heading = trim(preg_replace('/\s+/', ' ', $sub((string) self::meta($kind)['heading'])));
        return ['subject' => $subject, 'text' => $text, 'heading' => $heading !== '' ? $heading : $subject];
    }

    /** The layout options shared by the HTML and the plain-text part. */
    private static function layout(string $subject, string $text, array $opts): array
    {
        $cfg = Settings::get();
        $meta = self::meta((string) ($opts['kind'] ?? ''));
        $accent = EmailLayout::accent((string) ($cfg['email_accent_color'] ?? ''));
        $logo = EmailLayout::logo((string) ($cfg['email_logo_url'] ?? ''));
        $remit = trim((string) ($opts['remittance_text'] ?? $cfg['remittance_text']));
        $cta = (string) ($opts['cta'] ?? '');
        $ctaLabel = (string) (($opts['cta_label'] ?? '') ?: ($meta['cta_label'] ?: __('View your account', 'hulo-business-credit')));
        return [
            'heading' => (string) ($opts['heading'] ?? '') !== '' ? (string) $opts['heading'] : $subject,
            'content' => EmailLayout::blocks($text, $accent, [
                'warn' => !empty($meta['warn']), 'info_text' => $remit, 'info_label' => __('How to pay', 'hulo-business-credit'),
                'support_email' => (string) $cfg['reply_to'],
                'cta_html' => $cta !== '' ? EmailLayout::button($cta, $ctaLabel, $accent) : '',
            ]),
            'brand_name' => (string) ($cfg['business_name'] ?: get_bloginfo('name')),
            'accent' => $accent, 'logo_url' => $logo['url'], 'logo_width' => $logo['width'],
            'footer' => (string) $cfg['email_footer'], 'compact' => !empty($meta['admin']),
            'cta' => $cta,
            'cta_label' => $ctaLabel,
            'preheader' => (string) ($opts['preheader'] ?? ''),
        ];
    }

    /**
     * The HTML e-mail. In WooCommerce's e-mail template while WooCommerce is
     * active; otherwise in the plugin's own layout (logo or store name,
     * accent bar, card, footer). $opts: kind, cta, cta_label, heading.
     */
    public static function html(string $subject, string $text, array $opts = []): string
    {
        $l = self::layout($subject, $text, $opts);
        if (EmailLayout::woo()) {
            $html = WC()->mailer()->wrap_message($l['heading'], EmailLayout::wooContent($l));
            $email = new \WC_Email();
            return $email->style_inline($html);
        }
        return EmailLayout::document($l);
    }

    /** The plain-text part: the message, the button's address and the footer. */
    public static function text(string $subject, string $text, array $opts = []): string
    {
        $l = self::layout($subject, $text, $opts);
        $out = $text;
        if ($l['cta'] !== '' && !str_contains($text, $l['cta'])) {
            $out .= "\n\n" . $l['cta_label'] . ': ' . $l['cta'];
        }
        if (trim($l['footer']) !== '') {
            $out .= "\n\n--\n" . trim($l['footer']);
        }
        return $out;
    }

    /** @param array{cta?:string, cta_label?:string, note?:string} $opts */
    public static function send(string $kind, string $to, array $vars, array $opts = []): bool
    {
        $to = sanitize_email($to);
        if (!is_email($to)) {
            return false;
        }
        if (isset($opts['note'])) {
            $vars['note'] = $opts['note'];
        }
        $r = self::render($kind, $vars);
        if ($r['subject'] === '') {
            return false;
        }
        $opts += ['kind' => $kind, 'heading' => $r['heading']];
        if (isset($vars['remittanceText'])) {
            $opts['remittance_text'] = (string) $vars['remittanceText'];
        }
        $cfg = Settings::get();
        $headers = ['Content-Type: text/html; charset=UTF-8'];
        if (!empty($cfg['reply_to'])) {
            $headers[] = 'Reply-To: ' . $cfg['reply_to'];
        }
        $html = self::html($r['subject'], $r['text'], $opts);
        try {
            $ok = (bool) EmailLayout::withAltBody(self::text($r['subject'], $r['text'], $opts), static fn() => EmailLayout::woo()
                ? WC()->mailer()->send($to, $r['subject'], $html, $headers)
                : wp_mail($to, $r['subject'], $html, $headers));
        } catch (\Throwable $e) {
            $ok = false;
        }
        if (!$ok) {
            Repo::event(null, 'email.failed', ['kind' => $kind], 'system');
        }
        return $ok;
    }

    public static function recipient(array $account): string
    {
        return $account['billing_email'] ?: Util::customer((int) $account['customer_id'])['email'];
    }

    /** E-mail to the account holder with the account's standard variables. */
    public static function accountMail(string $kind, array $account, array $vars, array $opts = []): bool
    {
        $c = Util::customer((int) $account['customer_id']);
        $av = Repo::availability($account);
        $vars += [
            'customerName' => $c['name'],
            'companyName' => $account['company_name'] ?: $c['name'],
            'creditLimit' => Money::text($av['effective_limit'], $account['currency']),
            'availableCredit' => Money::text($av['available'], $account['currency']),
            'termsDays' => (string) $account['terms_days'],
        ];
        return self::send($kind, self::recipient($account), $vars, $opts + ['cta' => AccountPage::url()]);
    }

    /**
     * Sample values for the preview and the test e-mail of `$kind`. The due
     * date agrees with the wording: today for "due today", 14 days ago for
     * "14 days overdue", 14 days ahead otherwise.
     */
    public static function sample(string $kind = ''): array
    {
        $due = ['reminder_due' => time(), 'reminder_overdue' => time() - 14 * Util::DAY][$kind] ?? time() + 14 * Util::DAY;
        return [
            'customerName' => 'Alex Example', 'invoiceNumber' => 'INV-000123', 'amount' => Money::text(123456), 'dueDate' => Util::date($due),
            'daysOverdue' => '14', 'payUrl' => AccountPage::url(), 'creditLimit' => Money::text(1000000), 'availableCredit' => Money::text(650000),
            'reason' => 'Invoice INV-000123 is 45 days overdue', 'period' => gmdate('F Y'), 'termsDays' => '30', 'orderRef' => ' 1042',
            'purchaseOrderLine' => 'Purchase order: PO-77812', 'reference' => ' (ref BACS-9921)', 'allocationLines' => 'Allocated to INV-000123: ' . Money::text(123456),
            'companyName' => 'Example Trading Ltd', 'email' => 'alex@example.com', 'role' => 'buyer', 'roleLine' => Accounts::roleLine('buyer'),
            'accountUrl' => AccountPage::url(), 'checkoutLine' => self::checkoutLine(),
            'lineItems' => self::lineItems([['description' => 'Cabinet supply', 'qty' => 2, 'total' => 54800], ['description' => 'Delivery', 'qty' => 1, 'total' => 4500]]),
            'adminUrl' => Admin\Page::url(['tab' => 'applications']),
        ];
    }

    /** Invoice lines as e-mail text: "2 × Cabinet supply: £548.00", one per line. */
    public static function lineItems(array $lines, ?string $currency = null): string
    {
        $out = [];
        foreach ($lines as $l) {
            if (!is_array($l) || (string) ($l['description'] ?? '') === '') {
                continue;
            }
            $qty = (float) ($l['qty'] ?? 1);
            $out[] = rtrim(rtrim(number_format_i18n($qty, 3), '0'), '.,') . ' × ' . $l['description'] . ': ' . Money::text((int) ($l['total'] ?? 0), $currency);
        }
        return implode("\n", $out);
    }

    /** "Pay on account at checkout" — only where there is a checkout (WooCommerce). */
    public static function checkoutLine(): string
    {
        return Plugin::woo() ? __('You can now choose "Pay on account" at checkout.', 'hulo-business-credit') : '';
    }
}
