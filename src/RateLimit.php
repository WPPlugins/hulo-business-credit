<?php
/**
 * Fixed-window rate limits (transients) and the client IP they key on.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class RateLimit
{
    /**
     * The client IP. REMOTE_ADDR by default; a proxy header is honoured only
     * when REMOTE_ADDR is one of the proxies the site owner trusts (the
     * HULO_TRUSTED_PROXIES constant or the "Trusted proxies" setting, as IPs
     * or CIDR ranges). For X-Forwarded-For the right-most address that is not
     * a trusted proxy is used, never the left-most.
     */
    public static function ip(): string
    {
        $remote = self::valid(sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? '')));
        $trusted = self::trustedProxies();
        if ($remote === '' || !$trusted || !self::inList($remote, $trusted)) {
            return $remote;
        }
        $cf = self::valid(sanitize_text_field(wp_unslash($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '')));
        if ($cf !== '') {
            return $cf;
        }
        $xff = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($xff !== '') {
            $hops = array_reverse(array_map('trim', explode(',', $xff)));
            foreach ($hops as $hop) {
                $hop = self::valid($hop);
                if ($hop !== '' && !self::inList($hop, $trusted)) {
                    return $hop;
                }
            }
        }
        $real = self::valid(sanitize_text_field(wp_unslash($_SERVER['HTTP_X_REAL_IP'] ?? '')));
        return $real !== '' ? $real : $remote;
    }

    private static function valid(string $ip): string
    {
        $ip = trim($ip);
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }

    /** @return string[] */
    public static function trustedProxies(): array
    {
        $raw = defined('HULO_TRUSTED_PROXIES') ? (string) constant('HULO_TRUSTED_PROXIES') : '';
        $raw .= ' ' . (string) (Settings::get()['trusted_proxies'] ?? '');
        $list = array_values(array_filter(preg_split('/[\s,]+/', $raw) ?: []));
        return (array) apply_filters('hulo_business_credit_trusted_proxies', $list);
    }

    /** Is $ip equal to, or inside, one of the IPs / CIDR ranges? (IPv4 and IPv6) */
    public static function inList(string $ip, array $list): bool
    {
        $bin = filter_var($ip, FILTER_VALIDATE_IP) ? inet_pton($ip) : false;
        if ($bin === false) {
            return false;
        }
        foreach ($list as $entry) {
            [$net, $bits] = array_pad(explode('/', trim((string) $entry), 2), 2, null);
            $nb = filter_var((string) $net, FILTER_VALIDATE_IP) ? inet_pton((string) $net) : false;
            if ($nb === false || strlen($nb) !== strlen($bin)) {
                continue;
            }
            $bits = $bits === null || $bits === '' ? strlen($nb) * 8 : max(0, min(strlen($nb) * 8, (int) $bits));
            $bytes = intdiv($bits, 8);
            if (substr($bin, 0, $bytes) !== substr($nb, 0, $bytes)) {
                continue;
            }
            $rem = $bits % 8;
            if ($rem === 0 || ((ord($bin[$bytes]) ^ ord($nb[$bytes])) & (0xFF << (8 - $rem)) & 0xFF) === 0) {
                return true;
            }
        }
        return false;
    }

    /** True while under the limit; counts the hit. */
    public static function hit(string $bucket, int $max, int $windowSeconds): bool
    {
        $ip = self::ip();
        $key = 'hulo_bc_rl_' . md5($bucket . '|' . $ip . '|' . intdiv(time(), max(1, $windowSeconds)));
        $n = (int) get_transient($key);
        if ($n >= $max) {
            return false;
        }
        set_transient($key, $n + 1, $windowSeconds);
        return true;
    }
}
