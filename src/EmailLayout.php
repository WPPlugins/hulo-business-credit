<?php
/**
 * The e-mail layout: a 600px white card on a light grey background, the
 * store's logo (or its name) over a thin accent bar, a heading, the message,
 * an accent button and a footer strip. Inline styles and tables only (some
 * mail clients strip <style> blocks); every interpolated value is escaped.
 *
 * With WooCommerce active the message keeps WooCommerce's own e-mail
 * template (header, heading and footer) and only the content inside it uses
 * this styling.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class EmailLayout
{
    public const DEFAULT_ACCENT = '#155dfc';
    public const MONO = "Consolas,Menlo,Monaco,'Courier New',monospace";

    private const P = 'margin:0 0 14px;font-size:14px;line-height:22px;color:#374151;';
    private const LABEL = 'font-size:12px;line-height:16px;color:#6b7280;text-transform:uppercase;letter-spacing:1px;font-weight:bold;';

    /** True when WooCommerce's mailer (and its e-mail template) is available. */
    public static function woo(): bool
    {
        return class_exists('WooCommerce') && function_exists('WC') && WC() && method_exists(WC(), 'mailer') && WC()->mailer();
    }

    /** A valid #rrggbb colour, or null. */
    public static function colour($c): ?string
    {
        $c = trim((string) $c);
        return preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? strtolower($c) : (preg_match('/^#[0-9a-fA-F]{3}$/', $c) ? strtolower($c) : null);
    }

    /**
     * The accent colour: the plugin's own setting, else WooCommerce's e-mail
     * base colour while WooCommerce is active, else the default blue.
     */
    public static function accent(string $setting = ''): string
    {
        $c = self::colour($setting);
        if ($c === null && self::woo()) {
            $c = self::colour(get_option('woocommerce_email_base_color', ''));
        }
        return $c ?? self::DEFAULT_ACCENT;
    }

    /**
     * The header logo: the configured URL, else the theme's custom logo, else
     * the site icon. Empty when there is none (the store name is shown instead).
     *
     * @return array{url: string, width: int}
     */
    public static function logo(string $setting = ''): array
    {
        $url = $setting !== '' ? esc_url_raw($setting, ['https', 'http']) : '';
        if ($url !== '') {
            return ['url' => $url, 'width' => 160];
        }
        $id = (int) get_theme_mod('custom_logo');
        if ($id && ($u = wp_get_attachment_image_url($id, 'medium'))) {
            return ['url' => (string) $u, 'width' => 160];
        }
        if (function_exists('get_site_icon_url') && ($u = get_site_icon_url(96))) {
            return ['url' => (string) $u, 'width' => 48];
        }
        return ['url' => '', 'width' => 0];
    }

    public static function esc($s): string
    {
        return esc_html((string) $s);
    }

    /** Escaped text with web addresses turned into links. */
    public static function linkify(string $text, string $accent): string
    {
        $out = '';
        $parts = preg_split('~(https?://[^\s<>"\']+)~i', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        foreach ($parts as $i => $p) {
            if ($i % 2 === 1) {
                $out .= '<a href="' . esc_url($p) . '" style="color:' . esc_attr($accent) . ';text-decoration:underline;word-break:break-all;">' . esc_html($p) . '</a>';
            } else {
                $out .= nl2br(esc_html($p), false);
            }
        }
        return $out;
    }

    public static function p(string $html): string
    {
        return '<p style="' . self::P . '">' . $html . '</p>';
    }

    /** An info box (#f9fafb, 1px #e5e7eb border, 8px radius) around trusted HTML. */
    public static function infoBox(string $innerHtml, string $label = ''): string
    {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;margin:0 0 16px;"><tr>'
            . '<td style="padding:14px 16px;background-color:#f9fafb;border:1px solid #e5e7eb;border-radius:8px;font-size:14px;line-height:22px;color:#374151;">'
            . ($label !== '' ? '<div style="' . self::LABEL . 'padding-bottom:6px;">' . esc_html($label) . '</div>' : '')
            . $innerHtml . '</td></tr></table>';
    }

    /** A warning box (#fffbeb with a #fde68a border) around trusted HTML. */
    public static function warnBox(string $innerHtml): string
    {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;margin:0 0 16px;"><tr>'
            . '<td style="padding:14px 16px;background-color:#fffbeb;border:1px solid #fde68a;border-radius:8px;font-size:14px;line-height:22px;color:#78350f;">'
            . $innerHtml . '</td></tr></table>';
    }

    /** "Label: value" lines as a two-column table inside an info box; codes in a monospace font. */
    public static function detailsBox(array $pairs): string
    {
        $rows = '';
        foreach ($pairs as [$k, $v]) {
            $code = (bool) preg_match('~^[A-Z0-9][A-Z0-9\-/_.]{3,}$~', $v) && preg_match('/\d/', $v);
            $rows .= '<tr><td style="padding:3px 12px 3px 0;font-size:13px;line-height:20px;color:#6b7280;vertical-align:top;">' . esc_html($k) . '</td>'
                . '<td align="right" style="padding:3px 0;font-size:14px;line-height:20px;color:#111827;font-weight:bold;vertical-align:top;' . ($code ? 'font-family:' . self::MONO . ';' : '') . '">' . esc_html($v) . '</td></tr>';
        }
        return self::infoBox('<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;">' . $rows . '</table>');
    }

    /** Primary (accent background) or secondary (accent outline) button. */
    public static function button(string $url, string $label, string $accent, bool $secondary = false): string
    {
        $a = esc_attr($accent);
        $td = $secondary ? 'border:2px solid ' . $a . ';border-radius:8px;' : 'background-color:' . $a . ';border-radius:8px;';
        $link = $secondary ? 'color:' . $a . ';' : 'color:#ffffff;';
        return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;margin:6px 0 18px;"><tr>'
            . '<td align="center" style="padding:0;' . $td . '"><a href="' . esc_url($url) . '" style="display:inline-block;padding:12px 24px;font-family:Arial,Helvetica,sans-serif;font-size:15px;font-weight:bold;line-height:20px;text-decoration:none;' . $link . '">'
            . esc_html($label) . '</a></td></tr></table>';
    }

    /**
     * Plain text (blank-line paragraphs) as styled HTML blocks:
     *   - "Label: value" paragraphs (two lines or more) become a details box;
     *   - the paragraph equal to $o['info_text'] becomes an info box titled $o['info_label'];
     *   - the first paragraph after the greeting becomes a warning box when $o['warn'];
     *   - the closing "Kind regards," paragraph gets the support address under it;
     *   - $o['cta_html'] (the button) goes just before that closing paragraph, or last.
     */
    public static function blocks(string $text, string $accent, array $o = []): string
    {
        $paras = array_values(array_filter(array_map('trim', preg_split("/\n\s*\n/", trim($text)) ?: []), 'strlen'));
        $info = trim((string) ($o['info_text'] ?? ''));
        $html = '';
        $warned = empty($o['warn']);
        $cta = (string) ($o['cta_html'] ?? '');
        foreach ($paras as $i => $p) {
            $lines = array_map('trim', explode("\n", $p));
            if ($info !== '' && $p === $info) {
                $html .= self::infoBox(self::linkify($p, $accent), (string) ($o['info_label'] ?? ''));
                continue;
            }
            if (preg_match('/^(kind regards|best regards|regards|many thanks|thanks)\b/i', $lines[0]) && $i === count($paras) - 1) {
                $sig = self::linkify($p, $accent);
                if (!empty($o['support_email']) && is_email($o['support_email']) && stripos($p, (string) $o['support_email']) === false) {
                    $sig .= '<br><a href="mailto:' . esc_attr($o['support_email']) . '" style="color:' . esc_attr($accent) . ';text-decoration:none;">' . esc_html($o['support_email']) . '</a>';
                }
                $html .= $cta . '<p style="margin:8px 0 0;font-size:14px;line-height:22px;color:#374151;">' . $sig . '</p>';
                $cta = '';
                continue;
            }
            $pairs = [];
            $segments = 0;
            foreach ($lines as $l) {
                foreach (explode(' · ', $l) as $seg) {
                    $segments++;
                    if (preg_match('/^([^:\n]{2,40}):\s+(.+)$/u', trim($seg), $m) && !preg_match('~https?://~', $m[2])) {
                        $pairs[] = [$m[1], $m[2]];
                    }
                }
            }
            if ($segments >= 2 && count($pairs) === $segments) {
                $html .= self::detailsBox($pairs);
                continue;
            }
            if (!$warned && $i > 0) {
                $html .= self::warnBox(self::linkify($p, $accent));
                $warned = true;
                continue;
            }
            $html .= self::p(self::linkify($p, $accent));
        }
        return $html . $cta;
    }

    /**
     * The whole e-mail.
     *
     * @param array{heading?:string, content:string, brand_name:string, accent:string, logo_url?:string, logo_width?:int,
     *              footer?:string, compact?:bool, preheader?:string} $o  content: blocks() output, button included
     */
    public static function document(array $o): string
    {
        $accent = esc_attr($o['accent']);
        $compact = !empty($o['compact']);
        $pad = $compact ? '18px 22px' : '28px';
        $name = (string) $o['brand_name'];
        $logo = (string) ($o['logo_url'] ?? '');
        $head = $logo !== ''
            ? '<img src="' . esc_url($logo) . '" alt="' . esc_attr($name) . '" width="' . (int) ($o['logo_width'] ?? 160) . '" style="display:block;border:0;outline:none;height:auto;max-width:' . (int) ($o['logo_width'] ?? 160) . 'px;">'
            : '<span style="font-size:' . ($compact ? '16' : '18') . 'px;line-height:24px;font-weight:bold;color:#111827;">' . esc_html($name) . '</span>';
        $heading = (string) ($o['heading'] ?? '');
        $footer = trim((string) ($o['footer'] ?? ''));
        return '<!DOCTYPE html><html lang="' . esc_attr(str_replace('_', '-', get_locale())) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html($heading) . '</title></head>'
            . '<body style="margin:0;padding:0;background-color:#f3f4f6;font-family:Arial,Helvetica,sans-serif;">'
            . (!empty($o['preheader']) ? '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;">' . esc_html((string) $o['preheader']) . '</div>' : '')
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f3f4f6;border-collapse:collapse;"><tr><td align="center" style="padding:24px 12px;">'
            . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background-color:#ffffff;border:1px solid #e5e7eb;border-radius:10px;border-collapse:separate;font-family:Arial,Helvetica,sans-serif;">'
            . '<tr><td style="padding:' . ($compact ? '14px 22px' : '22px 28px') . ';border-bottom:3px solid ' . $accent . ';">' . $head . '</td></tr>'
            . '<tr><td style="padding:' . $pad . ';">'
            . ($heading !== '' ? '<h1 style="margin:0 0 14px;font-family:Arial,Helvetica,sans-serif;font-size:' . ($compact ? '18px;line-height:24px' : '22px;line-height:28px') . ';font-weight:bold;color:#111827;">' . esc_html($heading) . '</h1>' : '')
            . $o['content']
            . '</td></tr>'
            . '<tr><td style="padding:14px ' . ($compact ? '22px' : '28px') . ';background-color:#f9fafb;border-top:1px solid #e5e7eb;border-radius:0 0 10px 10px;font-size:11px;line-height:17px;color:#6b7280;">'
            . ($footer !== '' ? nl2br(esc_html($footer), false) : esc_html($name))
            . '</td></tr></table></td></tr></table></body></html>';
    }

    /** Content for WooCommerce's e-mail template: the styled blocks, the button and a small footer note. */
    public static function wooContent(array $o): string
    {
        $footer = trim((string) ($o['footer'] ?? ''));
        return '<div style="font-family:Arial,Helvetica,sans-serif;">' . $o['content']
            . ($footer !== '' ? '<p style="margin:18px 0 0;font-size:11px;line-height:17px;color:#6b7280;">' . nl2br(esc_html($footer), false) . '</p>' : '')
            . '</div>';
    }

    /** HTML (as rendered by this class) to a plain-text fallback. */
    public static function htmlToText(string $html): string
    {
        $html = preg_replace('~<(script|style|head|title)[^>]*>.*?</\1>~is', '', $html);
        $html = preg_replace_callback('~<a\s[^>]*href="([^"]+)"[^>]*>(.*?)</a>~is', static function ($m) {
            $t = trim(wp_strip_all_tags($m[2]));
            $u = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            return ($t === '' || $t === $u || str_starts_with($u, 'mailto:')) ? ($t !== '' ? $t : $u) : $t . ' (' . $u . ')';
        }, (string) $html);
        $html = preg_replace('~<br\s*/?>~i', "\n", (string) $html);
        $html = preg_replace('~</(p|div|h[1-6]|tr|table|li)>~i', "\n\n", (string) $html);
        $html = preg_replace('~<li[^>]*>~i', '- ', (string) $html);
        $html = preg_replace('~</t[dh]>~i', ' ', (string) $html);
        $t = html_entity_decode(wp_strip_all_tags((string) $html), ENT_QUOTES, 'UTF-8');
        $t = preg_replace("/[ \t]+/", ' ', $t);
        $t = preg_replace("/ *\n */", "\n", (string) $t);
        return trim((string) preg_replace("/\n{3,}/", "\n\n", (string) $t));
    }

    /**
     * Runs $send (which calls wp_mail(), directly or through WooCommerce's
     * mailer) with $alt as the plain-text part of the message. The hook is
     * removed again afterwards, so other e-mails are not touched.
     */
    public static function withAltBody(string $alt, callable $send)
    {
        $cb = static function ($phpmailer) use ($alt): void {
            if (is_object($phpmailer) && property_exists($phpmailer, 'AltBody')) {
                $phpmailer->AltBody = $alt;
            }
        };
        add_action('phpmailer_init', $cb);
        try {
            return $send();
        } finally {
            remove_action('phpmailer_init', $cb);
        }
    }
}
