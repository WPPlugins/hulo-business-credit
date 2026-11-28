<?php
/**
 * Store-wide credit settings. Money fields are minor units. Add-ons keep
 * their own settings in their own option.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Settings
{
    public const OPTION = 'hulo_business_credit_settings';

    private static ?array $cache = null;

    public static function defaults(): array
    {
        return [
            'saved' => false,
            'default_terms' => 30,
            'default_limit' => 0,
            'grace_days' => 0,
            'invoice_prefix' => 'INV-',
            'require_po' => false,
            'allow_applications' => true,
            'remittance_text' => '',
            'business_name' => '',
            'notify_email' => '',
            'reply_to' => '',
            'email_footer' => '',
            'email_accent_color' => '',
            'email_logo_url' => '',
            'review_every_months' => 12,
            'daily_at' => '07:00',
            'currency' => 'GBP',
            'account_page_id' => 0,
            'trusted_proxies' => '',
            'delete_data' => false,
        ];
    }

    public static function get(): array
    {
        if (self::$cache === null) {
            $o = get_option(self::OPTION, []);
            self::$cache = array_merge(self::defaults(), is_array($o) ? $o : []);
            if (self::$cache['business_name'] === '') {
                self::$cache['business_name'] = (string) get_bloginfo('name');
            }
        }
        return self::$cache;
    }

    /** Sanitise a patch (admin form or test) and save; returns the new settings. */
    public static function save(array $patch): array
    {
        $cur = array_merge(self::defaults(), (array) get_option(self::OPTION, []));
        $d = self::defaults();
        foreach ($patch as $k => $v) {
            if (!array_key_exists($k, $d) || $k === 'saved') {
                continue;
            }
            switch ($k) {
                case 'default_terms': $cur[$k] = Util::int($v, 0, 365, 30); break;
                case 'default_limit': $cur[$k] = max(0, (int) $v); break;
                case 'grace_days': $cur[$k] = Util::int($v, 0, 365, 0); break;
                case 'review_every_months': $cur[$k] = Util::int($v, 0, 120, 12); break;
                case 'invoice_prefix': $cur[$k] = mb_substr(preg_replace('/[^A-Za-z0-9\-_\/]/', '', (string) $v), 0, 16); break;
                case 'notify_email': case 'reply_to': $cur[$k] = is_email(trim((string) $v)) ? sanitize_email((string) $v) : ''; break;
                case 'remittance_text': case 'email_footer': $cur[$k] = (string) Util::text($v, 2000); break;
                case 'business_name': $cur[$k] = (string) Util::str($v); break;
                case 'email_accent_color': $cur[$k] = strtolower((string) (sanitize_hex_color(trim((string) $v)) ?? '')); break;
                case 'email_logo_url': $cur[$k] = esc_url_raw(trim((string) $v), ['https', 'http']); break;
                case 'currency': $cur[$k] = preg_match('/^[A-Za-z]{3}$/', trim((string) $v)) ? strtoupper(trim((string) $v)) : 'GBP'; break;
                case 'account_page_id': $cur[$k] = absint($v); break;
                case 'trusted_proxies': $cur[$k] = implode("\n", array_filter(array_map('trim', preg_split('/[\s,]+/', (string) $v) ?: []), static fn($e) => (bool) preg_match('~^[0-9a-fA-F:.]+(/\d{1,3})?$~', $e))); break;
                case 'daily_at': $cur[$k] = preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', trim((string) $v)) ? trim((string) $v) : '07:00'; break;
                default: $cur[$k] = is_bool($d[$k]) ? Util::bool($v) : $v;
            }
        }
        $cur['saved'] = true;
        update_option(self::OPTION, $cur, false);
        self::$cache = null;
        return self::get();
    }

    public static function flush(): void
    {
        self::$cache = null;
    }
}
