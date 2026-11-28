<?php
/**
 * Small helpers: UTC dates (every calendar-day figure of the plugin is UTC),
 * table names, JSON columns and input coercion.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Util
{
    public const DAY = 86400;

    public static function table(string $name): string
    {
        global $wpdb;
        return $wpdb->prefix . 'hulo_business_credit_' . $name;
    }

    /** Timestamp → `Y-m-d H:i:s` (UTC) for DATETIME columns. */
    public static function sql(?int $ts): ?string
    {
        return $ts === null ? null : gmdate('Y-m-d H:i:s', $ts);
    }

    public static function nowSql(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /** DATETIME column (UTC) or any parseable date → timestamp. */
    public static function ts($v): ?int
    {
        if ($v === null || $v === '' || $v === '0000-00-00 00:00:00') {
            return null;
        }
        if (is_int($v)) {
            return $v;
        }
        if (is_numeric($v)) {
            return (int) $v;
        }
        $s = (string) $v;
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $s)) {
            $s .= ' UTC';
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            $s .= ' 00:00:00 UTC';
        }
        $t = strtotime($s);
        return $t === false ? null : $t;
    }

    public static function iso(?int $ts): ?string
    {
        return $ts === null ? null : gmdate('c', $ts);
    }

    public static function dayStart(int $ts): int
    {
        return (int) (floor($ts / self::DAY) * self::DAY);
    }

    /** floor((b − a) / 1 day) */
    public static function daysBetween(int $a, int $b): int
    {
        return (int) floor(($b - $a) / self::DAY);
    }

    /** Date for people: the site's date format, the UTC calendar day. */
    public static function date(?int $ts): string
    {
        if ($ts === null) {
            return '—';
        }
        return wp_date((string) get_option('date_format', 'j F Y'), $ts, new \DateTimeZone('UTC'));
    }

    /** Allowed HTML for the plugin's own forms and tables (wp_kses). */
    public static function formHtml(): array
    {
        static $a = null;
        if ($a !== null) {
            return $a;
        }
        $common = ['class' => true, 'id' => true, 'style' => true, 'name' => true, 'value' => true, 'type' => true, 'placeholder' => true, 'required' => true,
            'min' => true, 'max' => true, 'step' => true, 'size' => true, 'inputmode' => true, 'autocomplete' => true, 'checked' => true, 'readonly' => true,
            'maxlength' => true, 'selected' => true, 'rows' => true, 'for' => true, 'data-placeholder' => true, 'data-nonce' => true, 'disabled' => true, 'role' => true, 'aria-label' => true];
        $a = wp_kses_allowed_html('post');
        foreach (['form', 'input', 'select', 'option', 'textarea', 'button', 'label', 'details', 'summary', 'progress', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'p', 'div', 'span', 'ul', 'li', 'strong', 'small', 'em', 'h3', 'h4', 'a'] as $t) {
            $a[$t] = array_merge($a[$t] ?? [], $common, $t === 'form' ? ['method' => true, 'action' => true] : [], $t === 'a' ? ['href' => true, 'target' => true, 'rel' => true] : []);
        }
        return $a;
    }

    public static function json($v): array
    {
        if (is_array($v)) {
            return $v;
        }
        $d = json_decode((string) $v, true);
        return is_array($d) ? $d : [];
    }

    public static function int($v, int $min, int $max, int $default): int
    {
        if ($v === null || $v === '' || !is_numeric($v)) {
            return $default;
        }
        return max($min, min($max, (int) floor((float) $v)));
    }

    public static function str($v, int $max = 191): ?string
    {
        $s = trim(sanitize_text_field((string) ($v ?? '')));
        return $s === '' ? null : mb_substr($s, 0, $max);
    }

    public static function text($v, int $max = 5000): ?string
    {
        $s = trim(sanitize_textarea_field((string) ($v ?? '')));
        return $s === '' ? null : mb_substr($s, 0, $max);
    }

    public static function bool($v): bool
    {
        return in_array($v, [true, 1, '1', 'yes', 'on', 'true'], true);
    }

    public static function actor(): string
    {
        $u = wp_get_current_user();
        return $u && $u->ID ? mb_substr('admin:' . $u->user_login, 0, 190) : 'system';
    }

    /** Text a customer typed, made safe to repeat in an e-mail: links and bare web addresses removed. */
    public static function noUrls(string $s): string
    {
        $s = (string) preg_replace('~(?:[a-z][a-z0-9+.-]*://|www\.)\S+~i', '', $s);
        $s = (string) preg_replace('~\b[a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,}(?:/\S*)?~i', '', $s);
        return trim((string) preg_replace('/\s{2,}/', ' ', $s));
    }

    /** A WordPress user by ID, e-mail or login (admin forms). */
    public static function findUser(string $s): ?\WP_User
    {
        $s = trim($s);
        if ($s === '') {
            return null;
        }
        $u = ctype_digit($s) ? get_userdata((int) $s) : (is_email($s) ? get_user_by('email', $s) : get_user_by('login', $s));
        return $u instanceof \WP_User ? $u : null;
    }

    /** Display name and e-mail of a WordPress user (the WooCommerce customer). */
    public static function customer(int $userId): array
    {
        $u = $userId ? get_userdata($userId) : false;
        if (!$u) {
            return ['id' => $userId, 'name' => '', 'email' => ''];
        }
        $first = (string) get_user_meta($userId, 'billing_first_name', true) ?: (string) $u->first_name;
        $last = (string) get_user_meta($userId, 'billing_last_name', true) ?: (string) $u->last_name;
        $name = trim($first . ' ' . $last) ?: (string) $u->display_name;
        return ['id' => $userId, 'name' => $name, 'email' => (string) $u->user_email];
    }
}
