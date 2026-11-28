<?php
/**
 * Plugin Name: HULO Business Credit
 * Plugin URI: https://huloglobal.com/wordpress-plugins/business-credit/
 * Description: Trade credit for WordPress: credit accounts for your users, invoices with net terms, statements, settlements and online payment of invoices. With WooCommerce it adds Pay on account at checkout.
 * Version: 0.1.5
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * WC requires at least: 9.0
 * WC tested up to: 11.3
 * Author: HULO Global
 * Author URI: https://huloglobal.com
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: hulo-business-credit
 */

defined('ABSPATH') || exit;

define('HULO_BUSINESS_CREDIT_VERSION', '0.1.5');
define('HULO_BUSINESS_CREDIT_FILE', __FILE__);
define('HULO_BUSINESS_CREDIT_DIR', __DIR__);

spl_autoload_register(static function (string $class): void {
    $prefix = 'HuloGlobal\\WooCommerce\\BusinessCredit\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_readable($file)) {
        require $file;
    }
});

register_activation_hook(__FILE__, [\HuloGlobal\WooCommerce\BusinessCredit\Install::class, 'activate']);
register_deactivation_hook(__FILE__, [\HuloGlobal\WooCommerce\BusinessCredit\Install::class, 'deactivate']);

add_action('plugins_loaded', static function (): void {
    \HuloGlobal\WooCommerce\BusinessCredit\Plugin::boot();
}, 5);
