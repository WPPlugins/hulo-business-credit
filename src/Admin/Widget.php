<?php
/**
 * Dashboard widget: what is owed and overdue now, applications waiting, and
 * the last seven days (invoiced, collected, reminders sent), with a link to
 * the plugin page.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit\Admin;

use HuloGlobal\WooCommerce\BusinessCredit\{Money, Plugin, Statements, Util};

defined('ABSPATH') || exit;

final class Widget
{
    public static function hooks(): void
    {
        add_action('wp_dashboard_setup', [self::class, 'register']);
    }

    public static function register(): void
    {
        if (Plugin::canManage()) {
            wp_add_dashboard_widget('hulo_business_credit', __('Business Credit', 'hulo-business-credit'), [self::class, 'render']);
        }
    }

    /** Last-seven-days figures from the plugin's own tables. */
    public static function week(?int $now = null): array
    {
        global $wpdb;
        $now ??= time();
        $f = Util::sql($now - 7 * Util::DAY);
        $t = Util::sql($now + 1);
        return [
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
            'invoiced' => (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(amount),0) FROM %i WHERE status <> 'void' AND issued_at >= %s AND issued_at < %s", Util::table('invoice'), $f, $t)),
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
            'collected' => (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(amount),0) FROM %i WHERE status IN ('completed','refunded') AND method NOT IN ('credit_note','write_off') AND received_at >= %s AND received_at < %s", Util::table('settlement'), $f, $t)),
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
            'reminders' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE type = 'reminder.sent' AND created_at >= %s AND created_at < %s", Util::table('event'), $f, $t)),
        ];
    }

    public static function render(): void
    {
        if (!Plugin::canManage()) {
            return;
        }
        $d = Statements::dashboard();
        $w = self::week();
        $rows = [
            [__('Outstanding', 'hulo-business-credit'), Money::html($d['exposure']), ''],
            /* translators: %d: number of invoices */
            [__('Overdue', 'hulo-business-credit'), Money::html($d['overdue']) . ' <small>(' . esc_html(sprintf(_n('%d invoice', '%d invoices', (int) $d['overdue_invoices'], 'hulo-business-credit'), (int) $d['overdue_invoices'])) . ')</small>', Page::url(['tab' => 'invoices', 'status' => 'overdue'])],
            [__('Applications waiting', 'hulo-business-credit'), esc_html(number_format_i18n((int) $d['pending_applications'])), Page::url(['tab' => 'applications'])],
            [__('Invoiced (7 days)', 'hulo-business-credit'), Money::html($w['invoiced']), ''],
            [__('Collected (7 days)', 'hulo-business-credit'), Money::html($w['collected']), ''],
            [__('Reminders sent (7 days)', 'hulo-business-credit'), esc_html(number_format_i18n($w['reminders'])), ''],
        ];
        $html = '<table class="widefat striped hulo-bc-widget"><tbody>';
        foreach ($rows as [$label, $value, $link]) {
            $html .= '<tr><th scope="row">' . ($link ? '<a href="' . esc_url($link) . '">' . esc_html($label) . '</a>' : esc_html($label)) . '</th><td>' . $value . '</td></tr>';
        }
        $html .= '</tbody></table>';
        $html .= '<p><a href="' . esc_url(Page::url()) . '">' . esc_html__('Open Business Credit', 'hulo-business-credit') . ' &rarr;</a></p>';
        echo wp_kses_post($html);
        do_action('hulo_business_credit_widget_after');
    }
}
