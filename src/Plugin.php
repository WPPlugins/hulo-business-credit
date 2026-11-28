<?php
/**
 * Wiring of the free plugin. Add-ons extend it through actions and filters:
 *
 *   hulo_business_credit_loaded                (Plugin class name) after boot
 *   hulo_business_credit_installed             after the tables are created or upgraded
 *   hulo_business_credit_admin_top             top of the admin page
 *   hulo_business_credit_admin_tabs            filter: tab slug => label
 *   hulo_business_credit_admin_tab_{slug}      render a tab added by the filter
 *   hulo_business_credit_admin_account_after   (account) account detail
 *   hulo_business_credit_admin_invoice_after   (invoice) invoice detail
 *   hulo_business_credit_admin_settings_after  settings tab, after the form
 *   hulo_business_credit_my_account_after      (resolved|null, user id) My Account overview
 *   hulo_business_credit_my_invoice_after      (invoice, resolved) customer invoice page
 *   hulo_business_credit_my_views              filter: extra My Account views
 *   hulo_business_credit_email_templates       filter: e-mail kinds
 *   hulo_business_credit_application_result    filter: outcome of a new application
 *   hulo_business_credit_application_message   filter: message after a customer applies
 *   hulo_business_credit_show_application_form filter: show the application form (user id)
 *   hulo_business_credit_invoice_late          filter: is an open invoice late on a day
 *   hulo_business_credit_invoice_credited      (invoice id, delta, status) money on/off an invoice
 *   hulo_business_credit_invoice_closed        (invoice id, status) void / written off
 *   hulo_business_credit_invoice_issued        (invoice, order) after an order is paid on account
 *   hulo_business_credit_daily                 (report array by reference, now) the daily pass
 *   hulo_business_credit_event                 (type, account id, payload, actor) every audit event
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Plugin
{
    public const SLUG = 'hulo-business-credit';
    /** Where the separate Pro add-on is described (a plain link on the Settings tab). */
    public const PRO_URL = 'https://huloglobal.com/wordpress-plugins/business-credit/';

    public static function boot(): void
    {
        Install::maybeUpgrade();
        add_action('init', [self::class, 'maybeFlushRewrite'], 99);

        Applications::hooks();
        AccountPage::hooks();
        Payments::hooks();
        Rest::hooks();
        AdminRest::hooks();
        Dunning::hooks();
        if (is_admin()) {
            Admin\Page::hooks();
            Admin\Actions::hooks();
            Admin\Widget::hooks();
        }
        // The WooCommerce integration loads only when WooCommerce is active.
        add_action('plugins_loaded', static function (): void {
            if (class_exists('WooCommerce')) {
                WooCommerce\Integration::boot();
            }
        }, 20);
        do_action('hulo_business_credit_loaded', self::class);
    }

    /**
     * The flush asked for by activation or an upgrade (free or Pro), run on
     * init after every endpoint of this request is registered, so the My
     * Account pages are in the saved rules.
     */
    public static function maybeFlushRewrite(): void
    {
        if (get_option('hulo_business_credit_flush_rewrite')) {
            delete_option('hulo_business_credit_flush_rewrite');
            flush_rewrite_rules(false);
        }
    }

    /** Who may run the plugin: manage_options, or manage_woocommerce while WooCommerce is active. */
    public static function canManage(): bool
    {
        return current_user_can('manage_options') || (class_exists('WooCommerce') && current_user_can('manage_woocommerce'));
    }

    public static function woo(): bool
    {
        return WooCommerce\Integration::active();
    }
}
