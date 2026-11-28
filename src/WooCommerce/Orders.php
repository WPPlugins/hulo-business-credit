<?php
/**
 * Order integration: invoice details on the thank-you page and in order
 * e-mails, an invoice box on the admin order screen, and cancellation of an
 * on-account order voiding its unpaid invoice.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit\WooCommerce;

use HuloGlobal\WooCommerce\BusinessCredit\{Accounts, AccountPage, Admin, BcError, CreditMath, Money, Repo, Settings, Settlements, Util};

defined('ABSPATH') || exit;

final class Orders
{
    public static function hooks(): void
    {
        add_action('woocommerce_thankyou_' . Gateway::ID, [self::class, 'thankyou']);
        add_action('woocommerce_email_after_order_table', [self::class, 'email'], 10, 3);
        add_action('woocommerce_order_status_cancelled', [self::class, 'cancelled'], 10, 2);
        add_action('add_meta_boxes', [self::class, 'metaBox'], 10, 2);
        add_action('wp_enqueue_scripts', static function (): void {
            if (function_exists('is_account_page') && (is_account_page() || is_checkout())) {
                wp_enqueue_style('hulo-business-credit', plugins_url('assets/css/frontend.css', HULO_BUSINESS_CREDIT_FILE), [], HULO_BUSINESS_CREDIT_VERSION);
            }
        });
    }

    public static function invoiceFor(\WC_Order $order): ?array
    {
        if ($order->get_payment_method() !== Gateway::ID) {
            return null;
        }
        $id = (int) $order->get_meta('_hulo_bc_invoice_id');
        return $id ? Repo::invoice($id) : Repo::invoiceByOrder($order->get_id());
    }

    public static function thankyou($orderId): void
    {
        $order = wc_get_order($orderId);
        if (!$order || !($inv = self::invoiceFor($order))) {
            return;
        }
        $cfg = Settings::get();
        echo '<section class="hulo-bc-thankyou"><h2>' . esc_html__('Charged to your credit account', 'hulo-business-credit') . '</h2><ul class="woocommerce-order-overview">';
        echo '<li>' . esc_html__('Invoice', 'hulo-business-credit') . ' <strong>' . esc_html($inv['invoice_number']) . '</strong></li>';
        echo '<li>' . esc_html__('Due', 'hulo-business-credit') . ' <strong>' . esc_html(Util::date(Util::ts($inv['due_at']))) . '</strong></li>';
        if ($inv['purchase_order']) {
            echo '<li>' . esc_html__('Purchase order', 'hulo-business-credit') . ' <strong>' . esc_html($inv['purchase_order']) . '</strong></li>';
        }
        echo '</ul>';
        if ($cfg['remittance_text']) {
            echo '<p>' . nl2br(esc_html($cfg['remittance_text'])) . '</p>';
        }
        echo '<p><a class="button" href="' . esc_url(AccountPage::invoiceUrl((int) $inv['id'])) . '">' . esc_html__('View invoice', 'hulo-business-credit') . '</a></p></section>';
    }

    public static function email($order, $sentToAdmin = false, $plain = false): void
    {
        if (!$order instanceof \WC_Order || !($inv = self::invoiceFor($order))) {
            return;
        }
        /* translators: 1: invoice number, 2: due date */
        $line = sprintf(__('Charged to your credit account: invoice %1$s, due %2$s.', 'hulo-business-credit'), $inv['invoice_number'], Util::date(Util::ts($inv['due_at'])));
        /* translators: %s: purchase order number */
        $po = $inv['purchase_order'] ? ' ' . sprintf(__('Purchase order: %s', 'hulo-business-credit'), $inv['purchase_order']) : '';
        echo $plain ? "\n" . esc_html($line . $po) . "\n" : '<p>' . esc_html($line . $po) . '</p>';
    }

    /** Cancelling an on-account order voids its invoice when nothing has been paid against it. */
    public static function cancelled($orderId, $order = null): void
    {
        $order = $order instanceof \WC_Order ? $order : wc_get_order($orderId);
        if (!$order || !($inv = self::invoiceFor($order))) {
            return;
        }
        if (CreditMath::isOpen($inv['status']) && $inv['paid'] === 0) {
            try {
                Settlements::void((int) $inv['id'], __('Order cancelled', 'hulo-business-credit'), Util::actor());
                /* translators: %s: invoice number */
                $order->add_order_note(sprintf(__('Invoice %s voided because the order was cancelled.', 'hulo-business-credit'), $inv['invoice_number']));
            } catch (BcError $e) {
                $order->add_order_note($e->getMessage());
            }
        } elseif (CreditMath::isOpen($inv['status'])) {
            /* translators: %s: invoice number */
            $order->add_order_note(sprintf(__('Invoice %s has payments against it and was left open — refund the order to raise a credit note.', 'hulo-business-credit'), $inv['invoice_number']));
        }
    }

    /** The "Business credit" box, on the screens of orders paid on account only. */
    public static function metaBox($postType, $post = null): void
    {
        $order = $post instanceof \WC_Order ? $post : ($post instanceof \WP_Post ? wc_get_order($post->ID) : null);
        if (!$order instanceof \WC_Order || ($order->get_payment_method() !== Gateway::ID && !Repo::invoiceByOrder($order->get_id()))) {
            return;
        }
        $screen = function_exists('wc_get_page_screen_id') ? wc_get_page_screen_id('shop-order') : 'shop_order';
        add_meta_box('hulo-bc-invoice', __('Business credit', 'hulo-business-credit'), [self::class, 'renderBox'], $screen, 'side');
    }

    public static function renderBox($postOrOrder): void
    {
        $order = $postOrOrder instanceof \WC_Order ? $postOrOrder : wc_get_order($postOrOrder->ID ?? 0);
        $inv = $order ? Repo::invoiceByOrder($order->get_id()) : null;
        if (!$inv) {
            echo '<p>' . esc_html__('Not paid on account.', 'hulo-business-credit') . '</p>';
            return;
        }
        echo '<p><strong>' . esc_html($inv['invoice_number']) . '</strong> · ' . esc_html(Admin\Page::statusLabel($inv['status'])) . '<br>'
            . esc_html__('Due', 'hulo-business-credit') . ' ' . esc_html(Util::date(Util::ts($inv['due_at']))) . '<br>'
            . esc_html__('Balance', 'hulo-business-credit') . ' ' . wp_kses_post(Money::html($inv['balance'], $inv['currency'])) . '</p>'
            . '<p><a href="' . esc_url(Admin\Page::url(['tab' => 'invoices', 'invoice' => $inv['id']])) . '">' . esc_html__('Open invoice', 'hulo-business-credit') . '</a></p>';
    }
}
