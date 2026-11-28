<?php
/**
 * Paying an invoice through HULO Payments (optional plugin): a hosted pay
 * link for the open balance of one invoice, and the settlement booked
 * exactly once when HULO Payments reports the payment succeeded. Every call
 * is guarded, so the plugin works without HULO Payments (customers then pay
 * by the remittance instructions and you record the money by hand).
 *
 * The pay link itself is HULO Payments' hosted payment page; this plugin
 * never exposes a public action of its own for it.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Payments
{
    public static function hooks(): void
    {
        add_action('hulo_payments_standalone_succeeded', [self::class, 'succeeded']);
        add_action('hulo_payments_standalone_failed', [self::class, 'failed'], 10, 4);
    }

    public static function available(): bool
    {
        return function_exists('hulo_payments_create_payment');
    }

    /**
     * The invoice, checked for a payment: it exists, belongs to $accountId
     * (when given: the customer's own account) and has an open balance.
     */
    public static function payableInvoice(int $invoiceId, ?int $accountId): array
    {
        $inv = $invoiceId > 0 ? Repo::invoice($invoiceId) : null;
        if (!$inv) {
            throw new BcError('invoice_not_found', esc_html__('Invoice not found.', 'hulo-business-credit'), 404);
        }
        if ($accountId !== null && $inv['account_id'] !== $accountId) {
            throw new BcError('forbidden', esc_html__('That invoice is not on your account.', 'hulo-business-credit'), 403);
        }
        if (!CreditMath::isOpen($inv['status']) || $inv['balance'] <= 0) {
            /* translators: %s: invoice number */
            throw new BcError('invoice_not_open', esc_html(sprintf(__('Invoice %s has nothing to pay.', 'hulo-business-credit'), $inv['invoice_number'])), 409);
        }
        return $inv;
    }

    /**
     * Pay link (HULO Payments hosted page, source = invoice) for the open
     * balance of one invoice.
     * @return array{id:int, url:string, amount:int, currency:string, invoice_id:int}
     */
    public static function payLink(int $invoiceId, ?int $accountId, string $returnUrl, string $actor = 'customer'): array
    {
        if (!self::available()) {
            throw new BcError('payments_unavailable', esc_html__('Online payment is not available — install and set up HULO Payments.', 'hulo-business-credit'), 409);
        }
        $inv = self::payableInvoice($invoiceId, $accountId);
        $account = Repo::mustAccount($inv['account_id']);
        $c = Util::customer((int) $account['customer_id']);
        $amount = (int) $inv['balance'];
        $r = hulo_payments_create_payment([
            'amount_minor' => $amount,
            'currency' => $account['currency'],
            /* translators: %s: invoice number */
            'description' => mb_substr(sprintf(__('Invoice %s', 'hulo-business-credit'), $inv['invoice_number']), 0, 190),
            'email' => $account['billing_email'] ?: $c['email'],
            'name' => $account['company_name'] ?: $c['name'],
            'reference' => mb_substr($inv['invoice_number'], 0, 190),
            'source' => 'invoice',
            'source_id' => (int) $inv['id'],
            'metadata' => ['business_credit' => 1, 'account_id' => (int) $account['id'], 'invoice_id' => (int) $inv['id']],
            'capture' => 'automatic',
            'return_url' => $returnUrl,
        ]);
        if (is_wp_error($r)) {
            throw new BcError('payment_error', esc_html($r->get_error_message()), 502);
        }
        if (!is_array($r) || empty($r['id']) || empty($r['url'])) {
            throw new BcError('payment_error', esc_html__('HULO Payments returned no payment page.', 'hulo-business-credit'), 502);
        }
        Repo::update('invoice', ['pay_link_ref' => 'hulo_payments:' . (int) $r['id']], ['id' => (int) $inv['id']]);
        Repo::event((int) $account['id'], 'paylink.created', ['payment_id' => (int) $r['id'], 'invoice_id' => (int) $inv['id'], 'amount' => $amount], $actor);
        return ['id' => (int) $r['id'], 'url' => (string) $r['url'], 'amount' => $amount, 'currency' => $account['currency'], 'invoice_id' => (int) $inv['id']];
    }

    /**
     * HULO Payments says a payment made from one of this plugin's pay links
     * succeeded: book a card settlement on its invoice (anything over the
     * balance is held as funds on the account). Idempotent by payment id.
     */
    public static function succeeded($payment): ?array
    {
        if (!is_array($payment) || ($payment['source'] ?? '') !== 'invoice') {
            return null;
        }
        $m = is_array($payment['metadata'] ?? null) ? $payment['metadata'] : [];
        if (empty($m['business_credit'])) {
            return null;
        }
        $account = Repo::account((int) ($m['account_id'] ?? 0));
        $amount = (int) ($payment['amount_minor'] ?? 0) - (int) ($payment['refunded_minor'] ?? 0);
        if (!$account || $amount <= 0) {
            return null;
        }
        // Without a known open invoice the money is held as funds, which pay
        // the account's open invoices oldest first (applyCredit below).
        $invoiceId = (int) ($m['invoice_id'] ?? 0);
        $alloc = [];
        $inv = $invoiceId ? Repo::invoice($invoiceId) : null;
        if ($inv && $inv['account_id'] === $account['id'] && CreditMath::isOpen($inv['status']) && $inv['balance'] > 0) {
            $alloc[] = ['invoice_id' => $invoiceId, 'amount' => min($amount, $inv['balance'])];
        }
        $r = Settlements::record((int) $account['id'], [
            'method' => 'card', 'amount' => $amount, 'reference' => (string) ($payment['reference'] ?? ''),
            'provider_ref' => 'hulo_payments:' . (int) $payment['id'], 'allocations' => $alloc,
            'note' => __('Online payment', 'hulo-business-credit'),
        ], 'hulo_payments');
        if (!$r['duplicate']) {
            Settlements::applyCredit((int) $account['id'], 'hulo_payments');
        }
        return $r;
    }

    public static function failed($payment, $code = '', $message = '', $source = ''): void
    {
        if (is_array($payment) && ($payment['source'] ?? '') === 'invoice' && !empty($payment['metadata']['business_credit'])) {
            Repo::event((int) ($payment['metadata']['account_id'] ?? 0) ?: null, 'payment.failed', ['payment_id' => (int) ($payment['id'] ?? 0), 'code' => (string) $code], 'hulo_payments');
        }
    }
}
