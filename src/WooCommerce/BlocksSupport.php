<?php
/**
 * Pay on account in the Checkout block.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit\WooCommerce;

use HuloGlobal\WooCommerce\BusinessCredit\{Accounts, AccountPage, Admin, BcError, CreditMath, Money, Repo, Settings, Settlements, Util};

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

defined('ABSPATH') || exit;

final class BlocksSupport extends AbstractPaymentMethodType
{
    protected $name = Gateway::ID;

    public function initialize()
    {
        $this->settings = get_option('woocommerce_' . Gateway::ID . '_settings', []);
    }

    public function is_active()
    {
        return ($this->settings['enabled'] ?? 'no') === 'yes';
    }

    public function get_payment_method_script_handles()
    {
        wp_register_script(
            'hulo-business-credit-blocks',
            plugins_url('assets/js/blocks.js', HULO_BUSINESS_CREDIT_FILE),
            ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n'],
            HULO_BUSINESS_CREDIT_VERSION,
            true
        );
        return ['hulo-business-credit-blocks'];
    }

    public function get_payment_method_data()
    {
        $ctx = is_admin() ? null : Gateway::context();
        return [
            'title' => $this->settings['title'] ?? __('Pay on account', 'hulo-business-credit'),
            'description' => $this->settings['description'] ?? '',
            'supports' => ['products', 'refunds'],
            'hasAccount' => (bool) $ctx,
            /* translators: 1: available credit, 2: terms in days */
            'available' => $ctx ? sprintf(__('Available credit: %1$s · %2$d-day terms', 'hulo-business-credit'), $ctx['available_text'], $ctx['terms_days']) : '',
            'notice' => $ctx && !$ctx['eligible'] ? (string) $ctx['message'] : '',
            'requirePo' => $ctx ? $ctx['require_po'] : false,
            'poLabel' => $ctx && $ctx['require_po'] ? __('Purchase order number (required)', 'hulo-business-credit') : __('Purchase order number (optional)', 'hulo-business-credit'),
            'poMissing' => __('A purchase order number is required to pay on account.', 'hulo-business-credit'),
        ];
    }
}
