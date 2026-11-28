<?php
/**
 * Removes the plugin's tables and options — only when "Delete all business
 * credit data when the plugin is deleted" is ticked in the settings. The
 * "Credit account" page goes to the trash when it holds nothing but the
 * account block or shortcode; a page with the site owner's own content stays.
 */

defined('ABSPATH') || exit;
defined('WP_UNINSTALL_PLUGIN') || exit;

$hulo_bc_settings = get_option('hulo_business_credit_settings', []);
if (empty($hulo_bc_settings['delete_data'])) {
    return;
}
global $wpdb;
foreach (['account', 'application', 'limit_change', 'invoice', 'ledger', 'settlement', 'event', 'member', 'dunning_run', 'seq'] as $hulo_bc_t) {
    $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'hulo_business_credit_' . $hulo_bc_t)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- drops the plugin's own tables on uninstall
}
// The account page set in the settings, and any other page showing the account (one left by an earlier install).
require_once __DIR__ . '/src/AccountPage.php';
$hulo_bc_pages = [(int) ($hulo_bc_settings['account_page_id'] ?? 0)];
foreach (['wp:hulo/business-credit-account', '[hulo_business_credit'] as $hulo_bc_needle) {
    $hulo_bc_pages = array_merge($hulo_bc_pages, get_posts(['post_type' => 'page', 'post_status' => 'any', 's' => $hulo_bc_needle, 'numberposts' => 50, 'fields' => 'ids']));
}
foreach (array_unique(array_filter(array_map('intval', $hulo_bc_pages))) as $hulo_bc_id) {
    $hulo_bc_post = get_post($hulo_bc_id);
    if ($hulo_bc_post && $hulo_bc_post->post_type === 'page' && $hulo_bc_post->post_status !== 'trash'
        && \HuloGlobal\WooCommerce\BusinessCredit\AccountPage::holdsOnlyAccount((string) $hulo_bc_post->post_content)) {
        wp_trash_post($hulo_bc_id);
    }
}
foreach (['hulo_business_credit_settings', 'hulo_business_credit_db_version', 'hulo_business_credit_version', 'hulo_business_credit_last_run', 'hulo_business_credit_flush_rewrite', 'woocommerce_hulo_business_credit_settings'] as $hulo_bc_o) {
    delete_option($hulo_bc_o);
}
delete_metadata('user', 0, 'hulo_bc_pro_box_dismissed', '', true);
if (function_exists('as_unschedule_all_actions')) {
    as_unschedule_all_actions('hulo_business_credit_daily_run');
}
