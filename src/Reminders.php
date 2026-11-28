<?php
/**
 * Payment reminder e-mails for one invoice, sent from the invoice screen
 * (and by any extension that calls send()).
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Reminders
{
    /**
     * Send the payment reminder for one open invoice: "due on", "due today"
     * or "overdue", by its due date (or the given kind).
     */
    public static function send(array $inv, int $now, ?string $kind = null, string $actor = 'admin'): bool
    {
        if (!CreditMath::isOpen($inv['status']) || $inv['balance'] <= 0) {
            throw new BcError('invoice_not_open', esc_html__('This invoice has nothing to pay.', 'hulo-business-credit'), 409);
        }
        $due = (int) Util::ts($inv['due_at']);
        $days = Schedule::daysSinceDue($due, $now);
        $kind ??= Schedule::reminderKind($days < 0 ? -1 : $days);
        $acc = Repo::mustAccount((int) $inv['account_id']);
        $ok = Mailer::accountMail($kind, $acc, [
            'invoiceNumber' => $inv['invoice_number'],
            'amount' => Money::text($inv['balance'], $inv['currency']),
            'dueDate' => Util::date($due),
            'daysOverdue' => (string) max(0, $days),
            'payUrl' => AccountPage::invoiceUrl((int) $inv['id']),
        ], ['cta' => AccountPage::invoiceUrl((int) $inv['id']), 'cta_label' => __('View the invoice', 'hulo-business-credit')]);
        if ($ok) {
            Repo::update('invoice', ['last_reminder_at' => Util::sql($now)], ['id' => $inv['id']]);
            Repo::event((int) $inv['account_id'], 'reminder.sent', ['invoice_id' => $inv['id'], 'kind' => $kind, 'days' => $days], $actor);
        }
        return $ok;
    }
}
