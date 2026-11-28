<?php
/**
 * Credit accounts, limits, reviews, applications, company members and
 * invoices (raised by the site owner, or for an order paid on account).
 * A user has at most one account.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Accounts
{
    public const STATUSES = ['pending', 'active', 'suspended', 'closed'];
    public const ROLES = ['buyer', 'viewer'];

    // ── resolution ───────────────────────────────────────────────────────

    /**
     * "My account": the customer's own account unless closed, otherwise the
     * account they are a member of (earliest membership).
     * @return array{account:array, role:string, is_owner:bool}|null
     */
    public static function resolve(int $customerId): ?array
    {
        global $wpdb;
        if ($customerId <= 0) {
            return null;
        }
        $own = Repo::accountByCustomer($customerId);
        if ($own && $own['status'] !== 'closed') {
            return ['account' => $own, 'role' => 'owner', 'is_owner' => true];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $m = Repo::norm($wpdb->get_row($wpdb->prepare("SELECT m.role, m.account_id FROM %i m JOIN %i a ON a.id = m.account_id
            WHERE m.customer_id = %d AND a.status <> 'closed' ORDER BY m.id ASC LIMIT 1", Util::table('member'), Util::table('account'), $customerId), ARRAY_A));
        if ($m) {
            return ['account' => Repo::mustAccount((int) $m['account_id']), 'role' => (string) $m['role'], 'is_owner' => false];
        }
        return null;
    }

    // ── accounts ─────────────────────────────────────────────────────────

    public static function create(int $customerId, array $d, string $actor = 'admin', string $approvedBy = ''): array
    {
        if (!get_userdata($customerId)) {
            throw new BcError('no_customer', esc_html__('That customer does not exist.', 'hulo-business-credit'), 409);
        }
        $cfg = Settings::get();
        $existing = Repo::accountByCustomer($customerId);
        if ($existing && $existing['status'] !== 'closed') {
            throw new BcError('account_exists', esc_html__('This customer already has a credit account.', 'hulo-business-credit'), 409, ['account_id' => (int) $existing['id']]);
        }
        $now = time();
        $status = in_array($d['status'] ?? 'active', ['pending', 'active'], true) ? ($d['status'] ?? 'active') : 'active';
        $limit = max(0, (int) ($d['credit_limit'] ?? $cfg['default_limit']));
        $row = [
            'customer_id' => $customerId,
            'status' => $status,
            'currency' => strtoupper((string) (Util::str($d['currency'] ?? '', 8) ?? Money::storeCurrency())),
            'credit_limit' => $limit,
            'temp_limit' => null,
            'temp_limit_expires_at' => null,
            'terms_days' => Util::int($d['terms_days'] ?? null, 0, 365, (int) $cfg['default_terms']),
            'grace_days' => Util::int($d['grace_days'] ?? null, 0, 365, (int) $cfg['grace_days']),
            'require_po' => !empty($d['require_po']) ? 1 : 0,
            'company_name' => Util::str($d['company_name'] ?? null),
            'company_number' => Util::str($d['company_number'] ?? null, 64),
            'vat_number' => Util::str($d['vat_number'] ?? null, 64),
            'billing_email' => is_email((string) ($d['billing_email'] ?? '')) ? sanitize_email((string) $d['billing_email']) : null,
            'notes' => Util::text($d['notes'] ?? null),
            'hold_reason' => null,
            'suspended_at' => null,
            'approved_at' => $status === 'active' ? Util::sql($now) : null,
            'approved_by' => $status === 'active' ? mb_substr($approvedBy ?: $actor, 0, 190) : null,
            'closed_at' => null,
            'review_at' => $status === 'active' ? Util::sql(Rules::initialReviewAt($now, (int) $cfg['review_every_months'])) : null,
            'review_note' => null,
            'review_notified_at' => null,
            'updated_at' => Util::sql($now),
        ];
        if ($existing) {
            Repo::update('account', $row, ['id' => $existing['id']]);
            $id = (int) $existing['id'];
            $old = (int) $existing['credit_limit'];
        } else {
            $row['created_at'] = Util::sql($now);
            $id = Repo::insert('account', $row);
            $old = 0;
        }
        if ($old !== $limit) {
            Repo::insert('limit_change', ['account_id' => $id, 'old_limit' => $old, 'new_limit' => $limit, 'kind' => 'permanent', 'reason' => $existing ? __('Account reopened', 'hulo-business-credit') : __('Opening limit', 'hulo-business-credit'), 'actor_name' => $actor, 'created_at' => Util::sql($now)]);
        }
        Repo::event($id, $existing ? 'account.reopened' : 'account.created', ['customer_id' => $customerId, 'credit_limit' => $limit, 'terms_days' => $row['terms_days'], 'status' => $status], $actor);
        return Repo::mustAccount($id);
    }

    public static function update(int $id, array $p, string $actor = 'admin'): array
    {
        $a = Repo::mustAccount($id);
        $set = [];
        if (array_key_exists('terms_days', $p)) $set['terms_days'] = Util::int($p['terms_days'], 0, 365, $a['terms_days']);
        if (array_key_exists('grace_days', $p)) $set['grace_days'] = Util::int($p['grace_days'], 0, 365, $a['grace_days']);
        if (array_key_exists('require_po', $p)) $set['require_po'] = Util::bool($p['require_po']) ? 1 : 0;
        $currency = array_key_exists('currency', $p) ? strtoupper(trim((string) Util::str($p['currency'], 8))) : '';
        if ($currency !== '' && $currency !== $a['currency']) {
            if (!preg_match('/^[A-Z]{3}$/', $currency)) {
                throw new BcError('bad_currency', esc_html__('The currency must be a three-letter code such as GBP, EUR or USD.', 'hulo-business-credit'));
            }
            // The ledger is kept in the account's currency: once anything is booked it cannot change.
            if (self::hasHistory($id)) {
                throw new BcError('currency_locked', esc_html__('This account already has invoices or payments in its currency, so its currency cannot be changed.', 'hulo-business-credit'), 409);
            }
            $set['currency'] = $currency;
        }
        foreach (['company_name' => 191, 'company_number' => 64, 'vat_number' => 64] as $k => $max) {
            if (array_key_exists($k, $p)) $set[$k] = Util::str($p[$k], $max);
        }
        if (array_key_exists('billing_email', $p)) $set['billing_email'] = is_email((string) $p['billing_email']) ? sanitize_email((string) $p['billing_email']) : null;
        if (array_key_exists('notes', $p)) $set['notes'] = Util::text($p['notes']);
        if ($set) {
            $set['updated_at'] = Util::nowSql();
            Repo::update('account', $set, ['id' => $id]);
            Repo::event($id, 'account.updated', array_keys($set), $actor);
        }
        return Repo::mustAccount($id);
    }

    /** Whether anything was ever booked on the account: an invoice, a settlement or a ledger row. */
    public static function hasHistory(int $accountId): bool
    {
        global $wpdb;
        foreach (['invoice', 'settlement', 'ledger'] as $t) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
            if ($wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE account_id = %d LIMIT 1', Util::table($t), $accountId))) {
                return true;
            }
        }
        return false;
    }

    /**
     * The site currency changed (Settings): accounts with nothing booked yet,
     * and applications still waiting for a decision, take the new currency, so
     * accounts opened before the currency was set are not stuck in the old one.
     * Accounts with invoices or payments keep the currency their ledger is in.
     * Returns the number of accounts moved.
     */
    public static function adoptCurrency(string $currency, string $actor = 'admin'): int
    {
        global $wpdb;
        $currency = strtoupper($currency);
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            return 0;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE currency <> %s ORDER BY id ASC', Util::table('account'), $currency)));
        $moved = 0;
        foreach ($ids as $id) {
            try {
                // Under the account lock, so an invoice raised at the same moment is either seen here or booked in the new currency.
                $done = Repo::withLock('acct_' . $id, static function () use ($id, $currency): bool {
                    if (self::hasHistory($id)) {
                        return false;
                    }
                    Repo::update('account', ['currency' => $currency, 'updated_at' => Util::nowSql()], ['id' => $id]);
                    return true;
                });
            } catch (BcError $e) {
                $done = false; // busy: left as it was
            }
            if ($done) {
                Repo::event($id, 'account.currency_changed', ['currency' => $currency], $actor);
                $moved++;
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $wpdb->query($wpdb->prepare("UPDATE %i SET currency = %s, updated_at = %s WHERE status = 'pending' AND currency <> %s", Util::table('application'), $currency, Util::nowSql(), $currency));
        return $moved;
    }

    public static function setStatus(int $id, string $status, string $reason = '', string $actor = 'admin', bool $email = true): array
    {
        $a = Repo::mustAccount($id);
        if (!in_array($status, ['active', 'suspended', 'closed'], true)) {
            throw new BcError('bad_status', esc_html__('Unknown account status.', 'hulo-business-credit'));
        }
        if ($a['status'] === 'closed') {
            throw new BcError('account_closed', esc_html__('A closed account cannot be changed. The customer may apply again.', 'hulo-business-credit'), 409);
        }
        $now = Util::nowSql();
        if ($status === 'closed') {
            $av = Repo::availability($a);
            if ($av['exposure'] > 0) {
                throw new BcError('exposure_outstanding', esc_html__('The account still has open invoices; settle or write them off before closing it.', 'hulo-business-credit'), 409);
            }
            Repo::update('account', ['status' => 'closed', 'closed_at' => $now, 'updated_at' => $now], ['id' => $id]);
            Repo::event($id, 'account.closed', ['reason' => $reason], $actor);
        } elseif ($status === 'suspended') {
            Repo::update('account', ['status' => 'suspended', 'hold_reason' => mb_substr($reason ?: __('Suspended by the merchant', 'hulo-business-credit'), 0, 255), 'suspended_at' => $now, 'updated_at' => $now], ['id' => $id]);
            Repo::event($id, 'account.suspended', ['reason' => $reason], $actor);
            if ($email) {
                Mailer::accountMail('suspended', Repo::mustAccount($id), ['reason' => $reason ?: __('Suspended by the merchant', 'hulo-business-credit')]);
            }
        } else {
            $set = ['status' => 'active', 'hold_reason' => null, 'suspended_at' => null, 'updated_at' => $now];
            if (!$a['approved_at']) {
                $set['approved_at'] = $now;
                $set['approved_by'] = $actor;
                $set['review_at'] = Util::sql(Rules::initialReviewAt(time(), (int) Settings::get()['review_every_months']));
            }
            Repo::update('account', $set, ['id' => $id]);
            Repo::event($id, $a['status'] === 'pending' ? 'account.approved' : 'account.reactivated', ['reason' => $reason], $actor);
        }
        return Repo::mustAccount($id);
    }

    public static function changeLimit(int $id, int $newLimit, string $kind, ?int $expiresAt, string $reason = '', string $actor = 'admin'): array
    {
        $a = Repo::mustAccount($id);
        if ($newLimit < 0) {
            throw new BcError('bad_limit', esc_html__('The limit cannot be negative.', 'hulo-business-credit'));
        }
        $now = time();
        if ($kind === 'temporary') {
            if (!$expiresAt || $expiresAt <= $now) {
                throw new BcError('bad_expiry', esc_html__('A temporary limit needs an expiry in the future.', 'hulo-business-credit'));
            }
            $old = CreditMath::effectiveLimit($a['credit_limit'], $a['temp_limit'], $a['temp_limit_expires_at'], $now);
            Repo::update('account', ['temp_limit' => $newLimit, 'temp_limit_expires_at' => Util::sql($expiresAt), 'updated_at' => Util::sql($now)], ['id' => $id]);
        } else {
            $kind = 'permanent';
            $old = $a['credit_limit'];
            Repo::update('account', ['credit_limit' => $newLimit, 'updated_at' => Util::sql($now)], ['id' => $id]);
        }
        Repo::insert('limit_change', ['account_id' => $id, 'old_limit' => $old, 'new_limit' => $newLimit, 'kind' => $kind, 'expires_at' => $kind === 'temporary' ? Util::sql($expiresAt) : null, 'reason' => mb_substr($reason, 0, 500) ?: null, 'actor_name' => $actor, 'created_at' => Util::sql($now)]);
        Repo::event($id, 'account.limit_changed', ['old' => $old, 'new' => $newLimit, 'kind' => $kind, 'expires_at' => Util::iso($expiresAt), 'reason' => $reason], $actor);
        return Repo::mustAccount($id);
    }

    public static function expireTempLimits(int $now): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $rows = Repo::normAll($wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE temp_limit IS NOT NULL AND temp_limit_expires_at IS NOT NULL AND temp_limit_expires_at <= %s', Util::table('account'), Util::sql($now)), ARRAY_A));
        foreach ($rows as $a) {
            Repo::update('account', ['temp_limit' => null, 'temp_limit_expires_at' => null, 'updated_at' => Util::sql($now)], ['id' => $a['id']]);
            Repo::insert('limit_change', ['account_id' => $a['id'], 'old_limit' => (int) $a['temp_limit'], 'new_limit' => $a['credit_limit'], 'kind' => 'expired', 'expires_at' => $a['temp_limit_expires_at'], 'reason' => __('Temporary limit expired', 'hulo-business-credit'), 'actor_name' => 'system', 'created_at' => Util::sql($now)]);
            Repo::event($a['id'], 'account.temp_limit_expired', ['temp_limit' => (int) $a['temp_limit']], 'system');
        }
        return count($rows);
    }

    public static function markReviewed(int $id, string $note = '', string $actor = 'admin'): array
    {
        $a = Repo::mustAccount($id);
        if ($a['status'] === 'closed') {
            throw new BcError('account_closed', esc_html__('This account is closed.', 'hulo-business-credit'), 409);
        }
        $next = Rules::nextReviewAt(Util::ts($a['review_at']), time(), (int) Settings::get()['review_every_months']);
        Repo::update('account', ['review_at' => Util::sql($next), 'review_note' => mb_substr($note, 0, 500) ?: null, 'review_notified_at' => null, 'updated_at' => Util::nowSql()], ['id' => $id]);
        Repo::event($id, 'account.reviewed', ['note' => $note, 'next_review_at' => Util::iso($next)], $actor);
        return Repo::mustAccount($id);
    }

    // ── applications ─────────────────────────────────────────────────────

    /**
     * @param string $source 'storefront' or 'admin'
     * @return array{application:array, account:?array}
     */
    public static function submitApplication(array $d, ?int $customerId, string $source = 'storefront', string $actor = 'customer'): array
    {
        global $wpdb;
        $cfg = Settings::get();
        $email = '';
        if ($customerId) {
            $u = get_userdata($customerId);
            if (!$u) {
                throw new BcError('no_customer', esc_html__('That customer does not exist.', 'hulo-business-credit'), 409);
            }
            $email = (string) $u->user_email;
        } else {
            $email = sanitize_email((string) ($d['email'] ?? ''));
            if (!is_email($email)) {
                throw new BcError('email_required', esc_html__('Enter a valid e-mail address.', 'hulo-business-credit'));
            }
            $u = get_user_by('email', $email);
            $customerId = $u ? (int) $u->ID : null;
        }
        $company = Util::str($d['company_name'] ?? null);
        if (!$company) {
            throw new BcError('company_required', esc_html__('Enter the company name.', 'hulo-business-credit'));
        }
        if ($customerId) {
            $r = self::resolve($customerId);
            if ($r) {
                throw new BcError('account_exists', esc_html__('You already have a credit account.', 'hulo-business-credit'), 409);
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
            $pending = $wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE customer_id = %d AND status = 'pending' LIMIT 1", Util::table('application'), $customerId));
            if ($pending) {
                throw new BcError('application_pending', esc_html__('An application is already waiting for a decision.', 'hulo-business-credit'), 409);
            }
        }
        $now = Util::nowSql();
        $requested = max(0, (int) ($d['requested_limit'] ?? 0));
        $id = Repo::insert('application', [
            'customer_id' => $customerId,
            'email' => $email,
            'company_name' => $company,
            'company_number' => Util::str($d['company_number'] ?? null, 64),
            'vat_number' => Util::str($d['vat_number'] ?? null, 64),
            'contact_name' => Util::str($d['contact_name'] ?? null),
            'phone' => Util::str($d['phone'] ?? null, 64),
            'website' => ($w = esc_url_raw((string) ($d['website'] ?? ''))) ? mb_substr($w, 0, 191) : null,
            'requested_limit' => $requested,
            'requested_terms' => Util::int($d['requested_terms'] ?? null, 0, 365, (int) $cfg['default_terms']),
            'currency' => Money::storeCurrency(),
            'trading_since' => Util::str($d['trading_since'] ?? null, 32),
            'trade_references' => Util::text($d['trade_references'] ?? null),
            'message' => Util::text($d['message'] ?? null),
            'status' => 'pending',
            'source' => $source === 'admin' ? 'admin' : 'storefront',
            'ip' => $source === 'storefront' ? mb_substr(RateLimit::ip(), 0, 64) : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $app = self::application($id);
        Repo::event(null, 'application.received', ['application_id' => $id, 'company_name' => $company, 'requested_limit' => $requested, 'source' => $source], $actor);
        $applicantName = $app['contact_name'] ?: ($customerId ? Util::customer((int) $customerId)['name'] : $email);
        Mailer::send('application_received', $email, ['customerName' => $applicantName, 'creditLimit' => Money::text($requested)]);
        if (!empty($cfg['notify_email'])) {
            // The site owner's own notice; what the applicant typed loses links and web addresses.
            Mailer::send('application_notify', $cfg['notify_email'], [
                'companyName' => mb_substr(Util::noUrls($company), 0, 100),
                'customerName' => Util::noUrls((string) $applicantName),
                'email' => $email,
                'creditLimit' => Money::text($requested),
                'termsDays' => (string) $app['requested_terms'],
                'adminUrl' => Admin\Page::url(['tab' => 'applications']),
            ]);
        }
        /** Filters the outcome of a new application (application, account). */
        return (array) apply_filters('hulo_business_credit_application_result', ['application' => $app, 'account' => null], $app, $source);
    }

    public static function application(int $id): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $a = Repo::norm($wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', Util::table('application'), $id), ARRAY_A));
        if (!$a) {
            throw new BcError('application_not_found', esc_html__('Application not found.', 'hulo-business-credit'), 404);
        }
        return $a;
    }

    public static function approve(int $id, int $limit, ?int $terms, string $note = '', string $actor = 'admin'): array
    {
        $app = self::application($id);
        if ($app['status'] !== 'pending') {
            throw new BcError('application_not_pending', esc_html__('This application has already been decided.', 'hulo-business-credit'), 409);
        }
        $customerId = (int) $app['customer_id'];
        if (!$customerId) {
            $u = get_user_by('email', $app['email']);
            if (!$u) {
                throw new BcError('no_customer', esc_html__('Nobody has registered with that e-mail address yet. Ask the applicant to create a customer account first.', 'hulo-business-credit'), 409);
            }
            $customerId = (int) $u->ID;
        }
        $account = self::create($customerId, [
            'credit_limit' => max(0, $limit),
            'terms_days' => $terms ?? $app['requested_terms'],
            'company_name' => $app['company_name'],
            'company_number' => $app['company_number'],
            'vat_number' => $app['vat_number'],
            'billing_email' => $app['email'],
            'status' => 'active',
        ], $actor, $actor);
        Repo::update('application', ['status' => 'approved', 'customer_id' => $customerId, 'decision_note' => $note ?: null, 'decided_by' => $actor, 'decided_at' => Util::nowSql(), 'account_id' => $account['id'], 'updated_at' => Util::nowSql()], ['id' => $id]);
        Repo::event($account['id'], 'application.approved', ['application_id' => $id, 'credit_limit' => $limit, 'terms_days' => $account['terms_days']], $actor);
        Mailer::accountMail('application_approved', $account, ['note' => $note, 'checkoutLine' => Mailer::checkoutLine()]);
        return ['application' => self::application($id), 'account' => $account];
    }

    public static function reject(int $id, string $note = '', string $actor = 'admin'): array
    {
        $app = self::application($id);
        if ($app['status'] !== 'pending') {
            throw new BcError('application_not_pending', esc_html__('This application has already been decided.', 'hulo-business-credit'), 409);
        }
        Repo::update('application', ['status' => 'rejected', 'decision_note' => $note ?: null, 'decided_by' => $actor, 'decided_at' => Util::nowSql(), 'updated_at' => Util::nowSql()], ['id' => $id]);
        Repo::event(null, 'application.rejected', ['application_id' => $id, 'note' => $note], $actor);
        Mailer::send('application_rejected', $app['email'], ['customerName' => $app['contact_name'] ?: Util::customer((int) $app['customer_id'])['name'], 'note' => $note]);
        return self::application($id);
    }

    public static function withdraw(int $customerId): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $app = Repo::norm($wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE customer_id = %d AND status = 'pending' ORDER BY id DESC LIMIT 1", Util::table('application'), $customerId), ARRAY_A));
        if (!$app) {
            return null;
        }
        Repo::update('application', ['status' => 'withdrawn', 'updated_at' => Util::nowSql()], ['id' => $app['id']]);
        Repo::event(null, 'application.withdrawn', ['application_id' => $app['id']], 'customer');
        return self::application((int) $app['id']);
    }

    public static function latestApplication(int $customerId): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        return Repo::norm($wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE customer_id = %d ORDER BY id DESC LIMIT 1', Util::table('application'), $customerId), ARRAY_A));
    }

    // ── members ──────────────────────────────────────────────────────────

    public static function members(int $accountId): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $rows = Repo::normAll($wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE account_id = %d ORDER BY id ASC', Util::table('member'), $accountId), ARRAY_A));
        foreach ($rows as &$r) {
            $c = Util::customer($r['customer_id']);
            $r['name'] = $c['name'];
            $r['email'] = $c['email'];
        }
        return $rows;
    }

    public static function addMember(int $accountId, string $emailOrId, string $role, string $actor = 'admin'): array
    {
        global $wpdb;
        $a = Repo::mustAccount($accountId);
        if (!in_array($role, self::ROLES, true)) {
            throw new BcError('bad_role', esc_html__('The role must be buyer or viewer.', 'hulo-business-credit'));
        }
        $u = ctype_digit($emailOrId) ? get_userdata((int) $emailOrId) : get_user_by('email', sanitize_email($emailOrId));
        if (!$u) {
            throw new BcError('no_customer', esc_html__('No registered customer has that e-mail address. Ask them to create an account first.', 'hulo-business-credit'), 404);
        }
        $cid = (int) $u->ID;
        if ($cid === $a['customer_id']) {
            throw new BcError('is_owner', esc_html__('That customer is the account holder.', 'hulo-business-credit'), 409);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        if ($wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE account_id = %d AND customer_id = %d', Util::table('member'), $accountId, $cid))) {
            throw new BcError('already_member', esc_html__('That customer is already a member of this account.', 'hulo-business-credit'), 409);
        }
        $own = Repo::accountByCustomer($cid);
        if ($own && $own['status'] !== 'closed') {
            throw new BcError('owns_account', esc_html__('That customer holds their own credit account.', 'hulo-business-credit'), 409);
        }
        $id = Repo::insert('member', ['account_id' => $accountId, 'customer_id' => $cid, 'role' => $role, 'added_by' => $actor, 'created_at' => Util::nowSql()]);
        Repo::event($accountId, 'member.added', ['member_id' => $id, 'customer_id' => $cid, 'role' => $role], $actor);
        $c = Util::customer($cid);
        Mailer::send('member_added', $c['email'], [
            'customerName' => $c['name'],
            'companyName' => Util::noUrls((string) ($a['company_name'] ?: Util::customer($a['customer_id'])['name'])) ?: __('a business', 'hulo-business-credit'),
            'role' => $role,
            'roleLine' => self::roleLine($role),
            'accountUrl' => AccountPage::url(),
        ], ['cta' => AccountPage::url()]);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        return Repo::norm($wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', Util::table('member'), $id), ARRAY_A));
    }

    /** What a member's role lets them do, for the member's e-mail. Orders on account exist only with a checkout (WooCommerce). */
    public static function roleLine(string $role): string
    {
        if ($role !== 'buyer') {
            return __('As a viewer you can see the invoices and statements.', 'hulo-business-credit');
        }
        return Plugin::woo() ? __('As a buyer you can place orders on account.', 'hulo-business-credit') : __('As a buyer you can see and pay the account’s invoices.', 'hulo-business-credit');
    }

    public static function changeRole(int $accountId, int $memberId, string $role, string $actor = 'admin'): array
    {
        if (!in_array($role, self::ROLES, true)) {
            throw new BcError('bad_role', esc_html__('The role must be buyer or viewer.', 'hulo-business-credit'));
        }
        $m = self::member($accountId, $memberId);
        Repo::update('member', ['role' => $role], ['id' => $memberId]);
        Repo::event($accountId, 'member.role_changed', ['member_id' => $memberId, 'from' => $m['role'], 'to' => $role], $actor);
        return self::member($accountId, $memberId);
    }

    public static function removeMember(int $accountId, int $memberId, string $actor = 'admin'): array
    {
        $m = self::member($accountId, $memberId);
        global $wpdb;
        $wpdb->delete(Util::table('member'), ['id' => $memberId]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table
        Repo::event($accountId, 'member.removed', ['member_id' => $memberId, 'customer_id' => $m['customer_id']], $actor);
        return $m;
    }

    private static function member(int $accountId, int $memberId): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $m = Repo::norm($wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d AND account_id = %d', Util::table('member'), $memberId, $accountId), ARRAY_A));
        if (!$m) {
            throw new BcError('member_not_found', esc_html__('Member not found.', 'hulo-business-credit'), 404);
        }
        return $m;
    }

    // ── invoices ─────────────────────────────────────────────────────────

    /**
     * Raise an invoice against an account: decide under the account lock
     * (the invoice counts against the limit), insert it with its charge row,
     * apply held funds, e-mail it. Used for invoices the merchant raises by
     * hand and, through the WooCommerce integration, for orders paid on account.
     *
     * @param array{amount:int, lines?:array, po?:?string, terms_days?:?int, source?:string, source_id?:?int, order_number?:?string,
     *              placed_by?:?int, role?:?string, currency?:?string, override_limit?:bool, notes?:?string, email?:bool} $in
     */
    public static function raiseInvoice(int $accountId, array $in, string $actor = 'admin'): array
    {
        $cfg = Settings::get();
        $amount = (int) $in['amount'];
        if ($amount <= 0) {
            throw new BcError('invalid_amount', esc_html__('The invoice total must be positive.', 'hulo-business-credit'));
        }
        $po = isset($in['po']) && $in['po'] !== '' ? (string) $in['po'] : null;
        $invoice = Repo::withLock('acct_' . $accountId, static function () use ($accountId, $in, $amount, $po, $cfg, $actor) {
            $acc = Repo::mustAccount($accountId);
            $d = CreditMath::decide(Repo::availability($acc), $amount, [
                'requirePo' => !empty($acc['require_po']) || !empty($cfg['require_po']),
                'poProvided' => $po !== null,
                'currency' => $in['currency'] ?? null,
                'role' => $in['role'] ?? null,
                'merchant' => ($in['source'] ?? 'manual') === 'manual', // raised by hand in the admin: the notice is for the site owner
            ]);
            if (!$d['ok'] && !(!empty($in['override_limit']) && in_array($d['reason'], ['over_limit', 'overdue_hold', 'po_required'], true))) {
                throw new BcError(sanitize_key((string) $d['reason']), esc_html((string) $d['message']), 402);
            }
            return self::insertInvoice($acc, $amount, $in, $po, $actor);
        });
        if (Repo::creditBalance($accountId) > 0) {
            Settlements::applyCredit($accountId, 'system');
            $invoice = Repo::mustInvoice((int) $invoice['id']);
        }
        if (($in['email'] ?? true) !== false) {
            $acc = Repo::mustAccount($accountId);
            $av = Repo::availability($acc);
            // An order paid on account thanks the customer for the order; an invoice raised by hand reads as an invoice.
            Mailer::accountMail($invoice['source'] === 'woocommerce' && Plugin::woo() ? 'order_on_account' : 'invoice_issued', $acc, [
                'lineItems' => Mailer::lineItems(Util::json($invoice['line_items'] ?? '[]'), $invoice['currency']),
                'invoiceNumber' => $invoice['invoice_number'],
                'amount' => Money::text($invoice['amount'], $invoice['currency']),
                'dueDate' => Util::date(Util::ts($invoice['due_at'])),
                'orderRef' => !empty($in['order_number']) ? ' ' . $in['order_number'] : '',
                /* translators: %s: purchase order number */
                'purchaseOrderLine' => $po ? sprintf(__('Purchase order: %s', 'hulo-business-credit'), $po) : '',
                'availableCredit' => Money::text($av['available'], $acc['currency']),
                'creditLimit' => Money::text($av['effective_limit'], $acc['currency']),
                'payUrl' => AccountPage::invoiceUrl((int) $invoice['id']),
            ], ['cta' => AccountPage::invoiceUrl((int) $invoice['id'])]);
        }
        return $invoice;
    }

    /**
     * Invoice lines typed by the merchant: [{description, qty, unit}] →
     * normalised lines with totals (minor units) and the invoice total.
     * @return array{lines: array, total: int}
     */
    public static function normaliseLines(array $raw): array
    {
        $lines = [];
        $total = 0;
        foreach ($raw as $l) {
            $desc = Util::str($l['description'] ?? null, 190);
            $q = $l['qty'] ?? null;
            $qty = $q === null || $q === '' ? 1.0 : (is_numeric($q) ? round((float) $q, 3) : 0.0); // a mistyped quantity is refused, never read as 1
            $unit = (int) ($l['unit'] ?? 0);
            if ($desc === null && $unit === 0) {
                continue;
            }
            if ($desc === null || $qty <= 0 || $unit < 0) {
                throw new BcError('invalid_line', esc_html__('Every invoice line needs a description, a positive quantity and a price.', 'hulo-business-credit'));
            }
            $lt = (int) round($qty * $unit);
            $lines[] = ['description' => $desc, 'qty' => $qty, 'unit' => $unit, 'total' => $lt];
            $total += $lt;
        }
        if (!$lines) {
            throw new BcError('no_lines', esc_html__('Add at least one invoice line.', 'hulo-business-credit'));
        }
        return ['lines' => $lines, 'total' => $total];
    }

    private static function insertInvoice(array $account, int $amount, array $in, ?string $po, string $actor): array
    {
        $cfg = Settings::get();
        $now = time();
        $number = CreditMath::invoiceNumber((string) $cfg['invoice_prefix'], Install::nextSeq('invoice'));
        $terms = isset($in['terms_days']) && $in['terms_days'] !== null && $in['terms_days'] !== '' ? Util::int($in['terms_days'], 0, 365, (int) $account['terms_days']) : (int) $account['terms_days'];
        $due = CreditMath::dueDate($now, $terms);
        $source = in_array($in['source'] ?? 'manual', ['manual', 'woocommerce'], true) ? ($in['source'] ?? 'manual') : 'manual';
        $id = Repo::insert('invoice', [
            'account_id' => $account['id'],
            'customer_id' => $account['customer_id'],
            'placed_by' => !empty($in['placed_by']) ? (int) $in['placed_by'] : null,
            'source' => $source,
            'order_id' => $source === 'woocommerce' && !empty($in['source_id']) ? (int) $in['source_id'] : null,
            'order_number' => !empty($in['order_number']) ? mb_substr((string) $in['order_number'], 0, 64) : null,
            'invoice_number' => $number,
            'currency' => $account['currency'],
            'amount' => $amount,
            'paid' => 0,
            'late_fee' => 0,
            'status' => 'open',
            'issued_at' => Util::sql($now),
            'due_at' => Util::sql($due),
            'paid_at' => null,
            'purchase_order' => $po ? mb_substr($po, 0, 128) : null,
            'line_items' => wp_json_encode(array_values((array) ($in['lines'] ?? []))),
            'notes' => isset($in['notes']) ? Util::text($in['notes']) : null,
            'created_at' => Util::sql($now),
            'updated_at' => Util::sql($now),
        ]);
        /* translators: %s: order number */
        $note = !empty($in['order_number']) ? sprintf(__('Order %s', 'hulo-business-credit'), $in['order_number']) : __('Invoice raised', 'hulo-business-credit');
        Repo::ledger(['account_id' => $account['id'], 'kind' => 'charge', 'amount' => $amount, 'currency' => $account['currency'], 'invoice_id' => $id, 'order_id' => $source === 'woocommerce' ? ($in['source_id'] ?? null) : null, 'reference' => $number, 'note' => $note, 'actor' => $actor]);
        Repo::event($account['id'], 'invoice.issued', ['invoice_id' => $id, 'invoice_number' => $number, 'source' => $source, 'amount' => $amount, 'due_at' => Util::iso($due), 'purchase_order' => $po], $actor);
        return Repo::mustInvoice($id);
    }

    /** Credit note against an invoice (a refund of an on-account order, or raised by hand); any excess becomes credit on the account. */
    public static function creditNote(int $invoiceId, int $amount, string $note = '', string $actor = 'admin'): array
    {
        $inv = Repo::invoice($invoiceId);
        if (!$inv) {
            throw new BcError('invoice_not_found', esc_html__('No invoice for this order.', 'hulo-business-credit'), 404);
        }
        if ($inv['status'] === 'written_off') {
            throw new BcError('invoice_written_off', esc_html__('The invoice has been written off.', 'hulo-business-credit'), 409);
        }
        if ($amount <= 0) {
            throw new BcError('bad_amount', esc_html__('The refund amount must be positive.', 'hulo-business-credit'));
        }
        $credited = min($amount, $inv['amount']);
        $newAmount = $inv['amount'] - $credited;
        $newBalance = $newAmount + $inv['late_fee'] - $inv['paid'];
        $excess = max(0, -$newBalance);
        $set = ['amount' => $newAmount, 'updated_at' => Util::nowSql()];
        if ($newBalance <= 0 && $inv['status'] !== 'void') {
            $set['status'] = 'paid';
            $set['paid_at'] = $inv['paid_at'] ?: Util::nowSql();
        }
        Repo::update('invoice', $set, ['id' => $inv['id']]);
        /* translators: %s: invoice number */
        $ledgerId = Repo::ledger(['account_id' => $inv['account_id'], 'kind' => 'credit_note', 'amount' => -$credited, 'currency' => $inv['currency'], 'invoice_id' => $inv['id'], 'order_id' => $inv['order_id'], 'reference' => $inv['invoice_number'], 'note' => $note ?: sprintf(__('Credit note against %s', 'hulo-business-credit'), $inv['invoice_number']), 'actor' => $actor]);
        $settlementId = null;
        if ($excess > 0) {
            $settlementId = Repo::insert('settlement', [
                'account_id' => $inv['account_id'], 'method' => 'credit_note', 'status' => 'completed', 'amount' => $excess, 'currency' => $inv['currency'],
                'reference' => $inv['invoice_number'], 'received_at' => Util::nowSql(), 'allocations' => '[]', 'unallocated' => $excess, 'refunded' => 0,
                /* translators: %s: invoice number */
                'note' => sprintf(__('Overpayment on %s after credit note', 'hulo-business-credit'), $inv['invoice_number']), 'actor_name' => $actor,
                'created_at' => Util::nowSql(), 'updated_at' => Util::nowSql(),
            ]);
        }
        Repo::event($inv['account_id'], 'invoice.credit_note', ['invoice_id' => $inv['id'], 'credited' => $credited, 'excess_to_credit' => $excess, 'settlement_id' => $settlementId], $actor);
        do_action('hulo_business_credit_invoice_credited', (int) $inv['id'], $credited, $newBalance <= 0 ? 'paid' : $inv['status']);
        return ['ledger_id' => $ledgerId, 'invoice' => Repo::mustInvoice((int) $inv['id']), 'credited' => $credited, 'excess' => $excess, 'settlement_id' => $settlementId];
    }
}
