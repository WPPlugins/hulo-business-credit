<?php
/**
 * WooCommerce integration — loaded only while WooCommerce is active:
 * the Pay on account payment method (classic and block checkout), invoices
 * for orders, refunds as credit notes, order screens and e-mails, and the
 * My Account endpoint.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit\WooCommerce;

defined('ABSPATH') || exit;

final class Integration
{
    private static bool $booted = false;

    public static function active(): bool
    {
        return self::$booted;
    }

    public static function boot(): void
    {
        if (self::$booted || !class_exists('WooCommerce')) {
            return;
        }
        self::$booted = true;
        add_action('before_woocommerce_init', static function (): void {
            if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
                \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', HULO_BUSINESS_CREDIT_FILE, true);
                \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', HULO_BUSINESS_CREDIT_FILE, true);
            }
        });
        add_filter('woocommerce_payment_gateways', static function (array $g): array {
            $g[] = Gateway::class;
            return $g;
        });
        add_action('woocommerce_blocks_payment_method_type_registration', static function ($registry): void {
            $registry->register(new BlocksSupport());
        });
        Orders::hooks();
        MyAccountEndpoint::hooks();
        // A new store currency: accounts with nothing booked yet follow it (as with the plugin's own currency setting), or Pay on account would refuse them.
        add_action('update_option_woocommerce_currency', static function ($old, $new): void {
            if (is_string($new) && $new !== $old) {
                \HuloGlobal\WooCommerce\BusinessCredit\Accounts::adoptCurrency($new, \HuloGlobal\WooCommerce\BusinessCredit\Util::actor());
            }
        }, 10, 2);
        do_action('hulo_business_credit_woocommerce_loaded');
    }
}
