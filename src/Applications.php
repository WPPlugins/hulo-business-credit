<?php
/**
 * Credit applications from the account page (and My Account with WooCommerce).
 * Every application waits in the admin
 * queue for a decision.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Applications
{
    public static function hooks(): void
    {
        add_action('hulo_business_credit_my_account_after', [self::class, 'form'], 10, 2);
        add_action('template_redirect', [self::class, 'handle']);
        add_action('hulo_business_credit_rest_routes', [self::class, 'routes']);
    }

    public static function canApply(int $customerId): bool
    {
        if (empty(Settings::get()['allow_applications']) || Accounts::resolve($customerId)) {
            return false;
        }
        $l = Accounts::latestApplication($customerId);
        return !$l || $l['status'] !== 'pending';
    }

    /** Storefront submission. */
    public static function submit(int $customerId, array $d): array
    {
        if (empty(Settings::get()['allow_applications'])) {
            throw new BcError('applications_disabled', esc_html__('Credit applications are not open at the moment.', 'hulo-business-credit'), 403);
        }
        return Accounts::submitApplication($d, $customerId, 'storefront', 'customer');
    }

    public static function form(?array $resolved, int $uid): void
    {
        if ($resolved || !self::canApply($uid)) {
            return;
        }
        /** Filters whether the application form shows for this signed-in user on this page view. */
        if (!apply_filters('hulo_business_credit_show_application_form', true, $uid)) {
            return;
        }
        $f = static fn(string $n, string $l, string $type = 'text', bool $req = false) => '<p class="form-row form-row-wide"><label for="bc-' . esc_attr($n) . '">' . esc_html($l) . ($req ? ' <span class="required">*</span>' : '') . '</label><input class="input-text" type="' . esc_attr($type) . '" id="bc-' . esc_attr($n) . '" name="' . esc_attr($n) . '"' . ($req ? ' required' : '') . '></p>';
        echo wp_kses('<h3>' . esc_html__('Apply for a credit account', 'hulo-business-credit') . '</h3><form method="post" class="hulo-bc-apply">'
            . wp_nonce_field('hulo_bc_my_apply', '_hulo_bc_nonce', true, false)
            . $f('company_name', __('Company name', 'hulo-business-credit'), 'text', true)
            . $f('company_number', __('Company registration number', 'hulo-business-credit'))
            . $f('vat_number', __('VAT number', 'hulo-business-credit'))
            . $f('contact_name', __('Contact name', 'hulo-business-credit'))
            . $f('phone', __('Phone', 'hulo-business-credit'), 'tel')
            . $f('website', __('Website', 'hulo-business-credit'), 'url')
            . $f('trading_since', __('Trading since (year)', 'hulo-business-credit'))
            /* translators: %s: currency symbol */
            . $f('requested_limit', sprintf(__('Credit limit you would like (%s)', 'hulo-business-credit'), Money::symbol()), 'number')
            . '<p class="form-row form-row-wide"><label for="bc-refs">' . esc_html__('Trade references', 'hulo-business-credit') . '</label><textarea id="bc-refs" name="trade_references" rows="3"></textarea></p>'
            . '<p class="form-row form-row-wide"><label for="bc-msg">' . esc_html__('Anything else we should know', 'hulo-business-credit') . '</label><textarea id="bc-msg" name="message" rows="3"></textarea></p>'
            . '<p><button type="submit" class="button" name="hulo_bc_my" value="apply">' . esc_html__('Send application', 'hulo-business-credit') . '</button></p></form>', \HuloGlobal\WooCommerce\BusinessCredit\Util::formHtml());
    }

    public static function handle(bool $return = false)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        if (sanitize_key(wp_unslash($_POST['hulo_bc_my'] ?? '')) !== 'apply') {
            return null;
        }
        // A signed-in user applies for their own account only: nonce and capability first.
        if (!is_user_logged_in() || !current_user_can('read') || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_hulo_bc_nonce'] ?? '')), 'hulo_bc_my_apply')) {
            if ($return) {
                return ['error', 'forbidden'];
            }
            wp_die(esc_html__('Your session has expired. Please try again.', 'hulo-business-credit'), 403);
        }
        $p = [];
        foreach (['company_name', 'company_number', 'vat_number', 'contact_name', 'phone', 'trading_since'] as $k) {
            $p[$k] = sanitize_text_field(wp_unslash($_POST[$k] ?? ''));
        }
        $p['website'] = esc_url_raw(wp_unslash($_POST['website'] ?? ''));
        $p['trade_references'] = sanitize_textarea_field(wp_unslash($_POST['trade_references'] ?? ''));
        $p['message'] = sanitize_textarea_field(wp_unslash($_POST['message'] ?? ''));
        $p['requested_limit'] = Money::toMinor(sanitize_text_field(wp_unslash($_POST['requested_limit'] ?? '')));
        try {
            if (!RateLimit::hit('apply_' . get_current_user_id(), 5, HOUR_IN_SECONDS)) {
                throw new BcError('rate_limited', esc_html__('Too many applications — please try again later.', 'hulo-business-credit'), 429);
            }
            $r = self::submit(get_current_user_id(), $p);
            /** Filters the message shown after an application is sent (the outcome of Accounts::submitApplication is passed). */
            $out = ['success', (string) apply_filters('hulo_business_credit_application_message', __('Thank you — your application has been sent. We will e-mail you with a decision.', 'hulo-business-credit'), $r)];
        } catch (BcError $e) {
            $out = ['error', $e->getMessage()];
        }
        if ($return) {
            return $out;
        }
        \HuloGlobal\WooCommerce\BusinessCredit\AccountPage::flash($out[1], $out[0]);
        wp_safe_redirect(AccountPage::url());
        exit;
    }

    /** The fields an application may carry, each read and sanitised on its own (REST). */
    public static function fromRequest(\WP_REST_Request $r): array
    {
        $d = [];
        foreach (['company_name', 'company_number', 'vat_number', 'contact_name', 'phone', 'trading_since'] as $k) {
            $d[$k] = sanitize_text_field((string) $r->get_param($k));
        }
        $d['website'] = esc_url_raw((string) $r->get_param('website'));
        $d['trade_references'] = sanitize_textarea_field((string) $r->get_param('trade_references'));
        $d['message'] = sanitize_textarea_field((string) $r->get_param('message'));
        $d['requested_limit'] = absint($r->get_param('requested_limit')); // minor units
        $terms = $r->get_param('requested_terms');
        if ($terms !== null && $terms !== '') {
            $d['requested_terms'] = absint($terms);
        }
        return $d;
    }

    public static function routes(string $ns): void
    {
        register_rest_route($ns, '/my/apply', ['methods' => 'POST', 'permission_callback' => [Rest::class, 'customer'], 'callback' => static function (\WP_REST_Request $r) {
            try {
                if (!RateLimit::hit('apply_' . get_current_user_id(), 5, HOUR_IN_SECONDS)) {
                    throw new BcError('rate_limited', esc_html__('Too many applications — please try again later.', 'hulo-business-credit'), 429);
                }
                $out = self::submit(get_current_user_id(), self::fromRequest($r));
                $account = Accounts::resolve(get_current_user_id())['account'] ?? null;
                // The applicant's view only: no IP address, admin user names or internal notes.
                return new \WP_REST_Response(['application' => Rest::applicationOut(Accounts::application((int) $out['application']['id'])), 'account' => Rest::accountOut($account), 'availability' => $account ? Repo::availability($account) : null], 201);
            } catch (BcError $e) {
                return $e->toWpError();
            }
        }]);
    }
}
