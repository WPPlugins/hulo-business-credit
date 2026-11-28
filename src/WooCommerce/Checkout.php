<?php
/**
 * Orders paid on account (WooCommerce only): the invoice raised for an
 * order, and the credit note a WooCommerce refund becomes.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit\WooCommerce;

use HuloGlobal\WooCommerce\BusinessCredit\{Accounts, BcError, CreditMath, Money, Repo, Settings};

defined('ABSPATH') || exit;

final class Checkout
{
    /** Decide, raise the invoice (source woocommerce), apply funds, e-mail. Idempotent per order. */
    public static function payOrder(\WC_Order $order, ?string $po): array
    {
        $existing = Repo::invoiceByOrder($order->get_id());
        if ($existing) {
            return $existing;
        }
        $customerId = (int) $order->get_customer_id();
        $resolved = Accounts::resolve($customerId);
        $amount = Money::toMinor($order->get_total());
        if (!$resolved) {
            $d = CreditMath::decide(null, $amount, []);
            throw new BcError(sanitize_key((string) $d['reason']), esc_html((string) $d['message']), 402);
        }
        return Accounts::raiseInvoice((int) $resolved['account']['id'], [
            'amount' => $amount,
            'po' => $po,
            'source' => 'woocommerce',
            'source_id' => $order->get_id(),
            'order_number' => (string) $order->get_order_number(),
            'placed_by' => $customerId,
            'role' => $resolved['role'],
            'currency' => $order->get_currency(),
        ], $resolved['is_owner'] ? 'customer' : 'member:' . $customerId);
    }

    public static function creditNoteForOrder(int $orderId, int $amount, string $note = '', string $actor = 'admin'): array
    {
        $inv = Repo::invoiceByOrder($orderId);
        if (!$inv) {
            throw new BcError('invoice_not_found', esc_html__('No invoice for this order.', 'hulo-business-credit'), 404);
        }
        return Accounts::creditNote((int) $inv['id'], $amount, $note, $actor);
    }
}
