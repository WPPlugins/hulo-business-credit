<?php
/**
 * Money is integer minor units throughout (50000 = 500.00 with two decimals).
 * With WooCommerce active, amounts follow the store's currency and are
 * formatted by wc_price(); on plain WordPress the plugin's own currency
 * setting (default GBP) and formatter are used.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Money
{
    private const SYMBOLS = [
        'GBP' => '£', 'EUR' => '€', 'USD' => '$', 'AUD' => 'A$', 'CAD' => 'C$', 'NZD' => 'NZ$', 'CHF' => 'CHF ', 'JPY' => '¥', 'CNY' => '¥',
        'INR' => '₹', 'SEK' => 'kr ', 'NOK' => 'kr ', 'DKK' => 'kr ', 'PLN' => 'zł ', 'CZK' => 'Kč ', 'ZAR' => 'R ', 'SGD' => 'S$', 'HKD' => 'HK$',
        'AED' => 'AED ', 'BRL' => 'R$', 'MXN' => 'MX$', 'KRW' => '₩', 'TRY' => '₺', 'ILS' => '₪', 'HUF' => 'Ft ', 'RON' => 'lei ',
    ];
    private const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    public static function wc(): bool
    {
        return function_exists('wc_price') && class_exists('WooCommerce');
    }

    public static function decimals(?string $currency = null): int
    {
        if (self::wc()) {
            return max(0, (int) wc_get_price_decimals());
        }
        return in_array(strtoupper($currency ?? self::storeCurrency()), self::ZERO_DECIMAL, true) ? 0 : 2;
    }

    /**
     * A machine amount (a WooCommerce total, a float, "1234.50", or the value
     * of a type="number" field) → minor units. Text that is not in that form
     * is read like parse() reads it; anything unreadable is 0. Never throws.
     * Amounts typed by people go through parse() instead.
     */
    public static function toMinor($amount): int
    {
        if ($amount === null || $amount === '' || is_bool($amount)) {
            return 0;
        }
        if (is_int($amount) || is_float($amount)) {
            return abs($amount) >= 1e15 || is_nan((float) $amount) ? 0 : (int) round($amount * (10 ** self::decimals()));
        }
        $s = trim((string) $amount);
        if (preg_match('/^[+-]?(\d+)(\.\d+)?$/', $s, $m)) {
            return strlen(ltrim($m[1], '0')) > 15 ? 0 : self::decimalToMinor(ltrim($s, '+'));
        }
        if (is_numeric($s)) {
            return self::toMinor((float) $s);
        }
        $n = self::normalise($s);
        return $n === null || $n === '' ? 0 : self::decimalToMinor($n);
    }

    /**
     * An amount typed into one of the plugin's text fields → minor units.
     * Reads "2500.00", "2,500.00", "2.500,00", "2 500,00", "1'234.50", "£2,500"
     * and "2500 €": when "." and "," both appear the last one is the decimal
     * point; a lone separator followed by exactly three digits is a thousands
     * separator unless it is the site's own decimal separator (the store's
     * with WooCommerce). Empty input is 0.
     *
     * @throws BcError invalid_amount when the text is not an amount, so a
     *                 mistyped figure is never saved as a different one.
     */
    public static function parse($input): int
    {
        if (is_int($input) || is_float($input)) {
            return self::toMinor($input);
        }
        $n = self::normalise((string) $input);
        if ($n === null) {
            throw new BcError('invalid_amount', esc_html(sprintf(
                /* translators: %s: an example amount, such as 1234.56 */
                __('Enter the amount as a number, for example %s.', 'hulo-business-credit'),
                self::decimals() > 0 ? '1234' . self::decimalSeparator() . substr('5678', 0, self::decimals()) : '1234'
            )));
        }
        return $n === '' ? 0 : self::decimalToMinor($n);
    }

    /** The decimal separator people type here: the store's with WooCommerce, else the site language's. */
    public static function decimalSeparator(): string
    {
        if (self::wc() && function_exists('wc_get_price_decimal_separator')) {
            $d = (string) wc_get_price_decimal_separator();
        } else {
            global $wp_locale;
            $d = isset($wp_locale->number_format['decimal_point']) ? (string) $wp_locale->number_format['decimal_point'] : '.';
        }
        return $d === ',' ? ',' : '.';
    }

    /**
     * Typed text → a plain decimal ("-1234.5"), '' for empty input, or null
     * when it is not an amount. A currency symbol, the currency's code or its
     * symbol may lead or trail; spaces and apostrophes group thousands.
     */
    private static function normalise(string $s): ?string
    {
        $s = (string) preg_replace('/[\s\x{00A0}\x{2007}\x{2009}\x{202F}\'\x{2019}]+/u', '', $s);
        if ($s === '') {
            return '';
        }
        $s = str_replace("\u{2212}", '-', $s);
        $cur = self::storeCurrency();
        $tokens = array_unique(array_filter([$cur, (string) preg_replace('/\s+/u', '', self::symbol($cur))]));
        $strip = static function (string $v) use ($tokens): string {
            foreach ($tokens as $t) {
                $l = strlen($t);
                if (strncasecmp($v, $t, $l) === 0) {
                    $v = substr($v, $l);
                } elseif (strlen($v) > $l && strcasecmp(substr($v, -$l), $t) === 0) {
                    $v = substr($v, 0, -$l);
                }
            }
            return (string) preg_replace('/^\p{Sc}+|\p{Sc}+$/u', '', $v);
        };
        // One sign, before or after the symbol ("-£5", "£-5").
        $neg = false;
        $signed = false;
        $sign = static function (string $v) use (&$neg, &$signed): string {
            if (!$signed && $v !== '' && ($v[0] === '-' || $v[0] === '+')) {
                [$neg, $signed] = [$v[0] === '-', true];
                return substr($v, 1);
            }
            return $v;
        };
        $s = $sign($strip($sign($s)));
        if ($s === '' || !preg_match('/^[\d.,]+$/', $s) || !preg_match('/\d/', $s)) {
            return null;
        }
        $dot = strrpos($s, '.');
        $comma = strrpos($s, ',');
        // Thousands in threes ("1,234,567"), or lakh and crore ("12,34,567").
        $grouped = static fn(string $int, string $sep): bool => (bool) preg_match('/^\d{1,3}(' . preg_quote($sep, '/') . '\d{3})*$/', $int)
            || ($sep === ',' && preg_match('/^\d{1,2}(,\d{2})+,\d{3}$/', $int));
        if ($dot !== false && $comma !== false) {
            $dec = $dot > $comma ? '.' : ',';
            $thou = $dec === '.' ? ',' : '.';
            if (substr_count($s, $dec) > 1) {
                return null;
            }
            [$int, $frac] = explode($dec, $s);
            if (!$grouped($int, $thou)) {
                return null;
            }
            $int = str_replace($thou, '', $int);
        } elseif ($dot !== false || $comma !== false) {
            $sep = $dot !== false ? '.' : ',';
            if (substr_count($s, $sep) > 1) {
                if (!$grouped($s, $sep)) {
                    return null;
                }
                [$int, $frac] = [str_replace($sep, '', $s), ''];
            } else {
                [$int, $frac] = explode($sep, $s);
                // "1,200" on an English site, "1.200" on a German one: thousands. "0,500", ",5" and "12,50" are decimals.
                if ($sep !== self::decimalSeparator() && strlen($frac) === 3 && $int !== '' && strlen($int) <= 3 && ltrim($int, '0') !== '') {
                    [$int, $frac] = [$int . $frac, ''];
                }
            }
        } else {
            [$int, $frac] = [$s, ''];
        }
        $int = ltrim($int, '0');
        if (strlen($int) > 15 || ($int !== '' && !ctype_digit($int)) || ($frac !== '' && !ctype_digit($frac))) {
            return null;
        }
        return ($neg ? '-' : '') . ($int === '' ? '0' : $int) . ($frac !== '' ? '.' . $frac : '');
    }

    /** "-1234.565" → minor units, rounded half up on the digits themselves (no float error). */
    private static function decimalToMinor(string $n): int
    {
        $neg = $n !== '' && $n[0] === '-';
        [$int, $frac] = array_pad(explode('.', ltrim($n, '-'), 2), 2, '');
        $d = self::decimals();
        $frac = str_pad($frac, $d + 1, '0');
        $minor = (int) $int * (10 ** $d) + (int) substr($frac, 0, $d) + ((int) $frac[$d] >= 5 ? 1 : 0);
        return $neg ? -$minor : $minor;
    }

    public static function fromMinor(int $minor): float
    {
        return round($minor / (10 ** self::decimals()), self::decimals());
    }

    /** Machine value of an amount in minor units ("1234.50"), as in CSV exports. */
    public static function input(int $minor): string
    {
        return number_format(self::fromMinor($minor), self::decimals(), '.', '');
    }

    /** Value of an amount field people edit: no grouping, the site's decimal separator ("1234,50" on a German site). */
    public static function field(int $minor): string
    {
        return number_format(self::fromMinor($minor), self::decimals(), self::decimalSeparator(), '');
    }

    public static function symbol(?string $currency = null): string
    {
        $c = strtoupper($currency ?? self::storeCurrency());
        if (self::wc()) {
            return html_entity_decode((string) get_woocommerce_currency_symbol($c), ENT_QUOTES, 'UTF-8');
        }
        return self::SYMBOLS[$c] ?? $c . ' ';
    }

    /** HTML amount. */
    public static function html(int $minor, ?string $currency = null): string
    {
        if (self::wc()) {
            return wc_price(self::fromMinor($minor), $currency ? ['currency' => $currency] : []);
        }
        return '<span class="hulo-bc-amount">' . esc_html(self::text($minor, $currency)) . '</span>';
    }

    /** Plain-text amount for e-mails, CSV and notices ("£1,234.50"). */
    public static function text(int $minor, ?string $currency = null): string
    {
        if (self::wc()) {
            return html_entity_decode(wp_strip_all_tags(self::html($minor, $currency)), ENT_QUOTES, 'UTF-8');
        }
        $d = self::decimals($currency);
        $abs = number_format_i18n(abs($minor) / (10 ** $d), $d);
        return ($minor < 0 ? '-' : '') . self::symbol($currency) . $abs;
    }

    public static function storeCurrency(): string
    {
        if (function_exists('get_woocommerce_currency') && class_exists('WooCommerce')) {
            return (string) get_woocommerce_currency();
        }
        return (string) (Settings::get()['currency'] ?? 'GBP') ?: 'GBP';
    }
}
