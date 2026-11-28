<?php
/**
 * "Pay on account" payment gateway. Offered to signed-in customers who hold
 * (or are a member of) a credit account; paying raises an invoice with a due
 * date and completes the order's payment at once. A WooCommerce refund
 * becomes a credit note against that invoice.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit\WooCommerce;

use HuloGlobal\WooCommerce\BusinessCredit\{Accounts, AccountPage, Admin, BcError, CreditMath, Money, Repo, Settings, Settlements, Util};

defined('ABSPATH') || exit;

class Gateway extends \WC_Payment_Gateway
{
    public const ID = 'hulo_business_credit';

    public function __construct()
    {
        $this->id = self::ID;
        $this->has_fields = true;
        $this->method_title = __('Pay on account (business credit)', 'hulo-business-credit');
        $this->method_description = __('Customers with an approved credit account pay by invoice with net terms. The order is paid at once; the invoice is settled later.', 'hulo-business-credit');
        $this->supports = ['products', 'refunds'];
        $this->init_form_fields();
        $this->init_settings();
        $this->title = (string) $this->get_option('title');
        $this->description = (string) $this->get_option('description');
        $this->enabled = (string) $this->get_option('enabled');
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
    }

    public function init_form_fields(): void
    {
        $this->form_fields = [
            'enabled' => ['title' => __('Enable', 'hulo-business-credit'), 'type' => 'checkbox', 'label' => __('Offer Pay on account to customers with a credit account', 'hulo-business-credit'), 'default' => 'no'],
            'title' => ['title' => __('Title', 'hulo-business-credit'), 'type' => 'text', 'default' => __('Pay on account', 'hulo-business-credit')],
            'description' => ['title' => __('Description', 'hulo-business-credit'), 'type' => 'textarea', 'default' => __('Charge this order to your business credit account and pay the invoice later.', 'hulo-business-credit')],
            'min_total' => ['title' => __('Minimum order total', 'hulo-business-credit'), 'type' => 'price', 'default' => '', 'description' => __('Leave empty for no minimum.', 'hulo-business-credit')],
        ];
    }

    /** The signed-in customer's account view for the checkout (null = not offered). */
    public static function context(): ?array
    {
        $uid = get_current_user_id();
        if (!$uid) {
            return null;
        }
        $r = Accounts::resolve($uid);
        if (!$r) {
            return null;
        }
        $av = Repo::availability($r['account']);
        $total = function_exists('WC') && WC()->cart ? Money::toMinor(WC()->cart->get_total('edit')) : 0;
        $d = CreditMath::decide($av, $total, ['requirePo' => false, 'poProvided' => true, 'currency' => get_woocommerce_currency(), 'role' => $r['role']]);
        return [
            'resolved' => $r,
            'availability' => $av,
            'require_po' => !empty($r['account']['require_po']) || !empty(Settings::get()['require_po']),
            'eligible' => $d['ok'],
            'message' => $d['message'],
            'available_text' => Money::text($av['available'], $av['currency']),
            'terms_days' => (int) $r['account']['terms_days'],
        ];
    }

    public function is_available()
    {
        if (!parent::is_available()) {
            return false;
        }
        if (is_admin() && !wp_doing_ajax()) {
            return true;
        }
        $ctx = self::context();
        if (!$ctx) {
            return false;
        }
        $min = (string) $this->get_option('min_total');
        if ($min !== '' && WC()->cart && Money::toMinor(WC()->cart->get_total('edit')) < Money::toMinor($min)) {
            return false;
        }
        return true;
    }

    public function payment_fields()
    {
        $ctx = self::context();
        if ($this->description) {
            echo wp_kses_post(wpautop($this->description));
        }
        if (!$ctx) {
            return;
        }
        /* translators: 1: available credit, 2: terms in days */
        echo '<p class="hulo-bc-available">' . esc_html(sprintf(__('Available credit: %1$s · %2$d-day terms', 'hulo-business-credit'), $ctx['available_text'], $ctx['terms_days'])) . '</p>';
        if (!$ctx['eligible'] && $ctx['message']) {
            echo '<p class="hulo-bc-ineligible woocommerce-info">' . esc_html($ctx['message']) . '</p>';
        }
        $label = $ctx['require_po'] ? __('Purchase order number (required)', 'hulo-business-credit') : __('Purchase order number (optional)', 'hulo-business-credit');
        echo '<p class="form-row form-row-wide"><label for="hulo_bc_po">' . esc_html($label) . '</label>'
            . '<input type="text" class="input-text" id="hulo_bc_po" name="hulo_bc_po" maxlength="128" autocomplete="off"></p>';
    }

    public function process_payment($order_id)
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return ['result' => 'failure'];
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the checkout nonce is verified by WooCommerce.
        $po = Util::str(sanitize_text_field(wp_unslash($_POST['hulo_bc_po'] ?? '')), 128) ?? (string) $order->get_meta('_hulo_bc_po');
        try {
            $inv = Checkout::payOrder($order, $po ?: null);
        } catch (BcError $e) {
            wc_add_notice($e->getMessage(), 'error');
            /* translators: %s: decline reason code */
            $order->add_order_note(sprintf(__('Pay on account declined: %s', 'hulo-business-credit'), $e->errorCode));
            return ['result' => 'failure'];
        }
        $order->update_meta_data('_hulo_bc_invoice_id', $inv['id']);
        $order->update_meta_data('_hulo_bc_invoice_number', $inv['invoice_number']);
        $order->update_meta_data('_hulo_bc_due_at', $inv['due_at']);
        if ($po) {
            $order->update_meta_data('_hulo_bc_po', $po);
        }
        /* translators: 1: invoice number, 2: due date */
        $order->add_order_note(sprintf(__('Charged to the credit account: invoice %1$s, due %2$s.', 'hulo-business-credit'), $inv['invoice_number'], Util::date(Util::ts($inv['due_at']))));
        $order->payment_complete($inv['invoice_number']);
        do_action('hulo_business_credit_invoice_issued', $inv, $order);
        if (WC()->cart) {
            WC()->cart->empty_cart();
        }
        return ['result' => 'success', 'redirect' => $this->get_return_url($order)];
    }

    public function process_refund($order_id, $amount = null, $reason = '')
    {
        $minor = Money::toMinor($amount);
        if ($minor <= 0) {
            return new \WP_Error('hulo_bc_refund', __('Enter a refund amount.', 'hulo-business-credit'));
        }
        try {
            $r = Checkout::creditNoteForOrder((int) $order_id, $minor, (string) $reason, Util::actor());
        } catch (BcError $e) {
            return new \WP_Error('hulo_bc_refund', $e->getMessage());
        }
        $order = wc_get_order($order_id);
        if ($order) {
            /* translators: 1: amount, 2: invoice number */
            $order->add_order_note(sprintf(__('Credit note of %1$s against invoice %2$s.', 'hulo-business-credit'), Money::text($r['credited']), $r['invoice']['invoice_number']) . ($r['excess'] ? ' ' . sprintf(__('%s held as credit on the account.', 'hulo-business-credit'), Money::text($r['excess'])) : ''));
        }
        return true;
    }
}
