<?php
/**
 * My Account → Business credit (WooCommerce only): the same account page as
 * the [hulo_business_credit] shortcode, as a My Account endpoint. Customer
 * e-mails link here while WooCommerce is active.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit\WooCommerce;

use HuloGlobal\WooCommerce\BusinessCredit\AccountPage;

defined('ABSPATH') || exit;

final class MyAccountEndpoint
{
    public const ENDPOINT = 'business-credit';

    public static function hooks(): void
    {
        add_action('init', [self::class, 'addEndpoint']);
        add_filter('woocommerce_get_query_vars', static function (array $v): array {
            $v[self::ENDPOINT] = self::ENDPOINT;
            return $v;
        });
        add_filter('woocommerce_account_menu_items', [self::class, 'menu']);
        add_filter('woocommerce_endpoint_' . self::ENDPOINT . '_title', static fn() => __('Business credit', 'hulo-business-credit'));
        add_action('woocommerce_account_' . self::ENDPOINT . '_endpoint', static function (): void {
            echo wp_kses(AccountPage::shortcode(), \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
        });
        add_filter('hulo_business_credit_account_url', static fn($url) => wc_get_account_endpoint_url(self::ENDPOINT));
    }

    public static function addEndpoint(): void
    {
        add_rewrite_endpoint(self::ENDPOINT, EP_ROOT | EP_PAGES);
    }

    public static function menu(array $items): array
    {
        $out = [];
        foreach ($items as $k => $v) {
            if ($k === 'customer-logout') {
                $out[self::ENDPOINT] = __('Business credit', 'hulo-business-credit');
            }
            $out[$k] = $v;
        }
        $out[self::ENDPOINT] ??= __('Business credit', 'hulo-business-credit');
        return $out;
    }
}
