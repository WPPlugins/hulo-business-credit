<?php
/**
 * Row loaders, the ledger, the audit log, availability and named locks —
 * shared by every service. Every query is a literal passed straight to
 * $wpdb->prepare(), with %i for table names and %d / %s for values.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Repo
{
    private const INT_COLS = ['id', 'customer_id', 'credit_limit', 'terms_days', 'grace_days', 'require_po', 'account_id', 'placed_by', 'order_id',
        'amount', 'paid', 'late_fee', 'unallocated', 'refunded', 'invoice_id', 'settlement_id', 'old_limit', 'new_limit', 'requested_limit',
        'requested_terms', 'balance'];

    public static function norm(?array $r): ?array
    {
        if (!$r) {
            return null;
        }
        foreach (self::INT_COLS as $c) {
            if (array_key_exists($c, $r) && $r[$c] !== null) {
                $r[$c] = (int) $r[$c];
            }
        }
        if (array_key_exists('temp_limit', $r) && $r['temp_limit'] !== null) {
            $r['temp_limit'] = (int) $r['temp_limit'];
        }
        return $r;
    }

    /** Rows from $wpdb->get_results(..., ARRAY_A), each normalised by norm(). */
    public static function normAll(?array $rows): array
    {
        return array_map([self::class, 'norm'], $rows ?: []);
    }

    public static function insert(string $table, array $data): int
    {
        global $wpdb;
        if (!$wpdb->insert(Util::table($table), $data)) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table
            throw new BcError('db_error', esc_html($wpdb->last_error ?: 'insert failed'), 500);
        }
        return (int) $wpdb->insert_id;
    }

    public static function update(string $table, array $data, array $where): int
    {
        global $wpdb;
        $r = $wpdb->update(Util::table($table), $data, $where); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table
        return (int) $r;
    }

    // ── loaders ──────────────────────────────────────────────────────────

    public static function account(int $id): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        return self::norm($wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', Util::table('account'), $id), ARRAY_A));
    }

    public static function mustAccount(int $id): array
    {
        $a = self::account($id);
        if (!$a) {
            throw new BcError('account_not_found', esc_html__('Credit account not found.', 'hulo-business-credit'), 404);
        }
        return $a;
    }

    public static function accountByCustomer(int $customerId): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        return self::norm($wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE customer_id = %d', Util::table('account'), $customerId), ARRAY_A));
    }

    public static function invoice(int $id): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        return self::withBalance(self::norm($wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', Util::table('invoice'), $id), ARRAY_A)));
    }

    public static function mustInvoice(int $id): array
    {
        $i = self::invoice($id);
        if (!$i) {
            throw new BcError('invoice_not_found', esc_html__('Invoice not found.', 'hulo-business-credit'), 404);
        }
        return $i;
    }

    public static function invoiceByOrder(int $orderId): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        return self::withBalance(self::norm($wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE order_id = %d ORDER BY id DESC LIMIT 1', Util::table('invoice'), $orderId), ARRAY_A)));
    }

    public static function withBalance(?array $inv): ?array
    {
        if ($inv) {
            $inv['balance'] = CreditMath::balance($inv);
        }
        return $inv;
    }

    /** Invoices that can still take money, oldest due first. */
    public static function openInvoices(int $accountId): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $rows = self::normAll($wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE account_id = %d AND status IN ('open','part_paid','overdue') ORDER BY due_at ASC, id ASC", Util::table('invoice'), $accountId), ARRAY_A));
        $out = [];
        foreach ($rows as $r) {
            $r = self::withBalance($r);
            if ($r['balance'] > 0) {
                $out[] = $r;
            }
        }
        return $out;
    }

    /** Funds held: unallocated money of completed settlements. */
    public static function creditBalance(int $accountId): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(unallocated), 0) FROM %i WHERE account_id = %d AND status = 'completed' AND unallocated > 0", Util::table('settlement'), $accountId));
    }

    public static function graceFor(array $account): int
    {
        $g = (int) ($account['grace_days'] ?? 0);
        return $g > 0 ? $g : (int) Settings::get()['grace_days'];
    }

    public static function availability(array $account, ?int $now = null): array
    {
        global $wpdb;
        $now ??= time();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $inv = self::normAll($wpdb->get_results($wpdb->prepare("SELECT amount, paid, late_fee, status, due_at FROM %i WHERE account_id = %d AND status IN ('open','part_paid','overdue')", Util::table('invoice'), (int) $account['id']), ARRAY_A));
        $av = CreditMath::availability($account, $inv, self::creditBalance((int) $account['id']), self::graceFor($account), $now);
        $av['account_ref'] = self::ref($account);
        return $av;
    }

    public static function ref(array $account): string
    {
        return 'BC-' . str_pad((string) $account['id'], 6, '0', STR_PAD_LEFT);
    }

    // ── ledger + events ──────────────────────────────────────────────────

    public static function ledger(array $row): int
    {
        return self::insert('ledger', [
            'account_id' => (int) $row['account_id'],
            'kind' => $row['kind'],
            'amount' => (int) $row['amount'],
            'currency' => $row['currency'] ?? Money::storeCurrency(),
            'invoice_id' => $row['invoice_id'] ?? null,
            'settlement_id' => $row['settlement_id'] ?? null,
            'order_id' => $row['order_id'] ?? null,
            'reference' => isset($row['reference']) ? mb_substr((string) $row['reference'], 0, 190) : null,
            'note' => isset($row['note']) ? mb_substr((string) $row['note'], 0, 500) : null,
            'actor_name' => mb_substr((string) ($row['actor'] ?? 'system'), 0, 190),
            'created_at' => $row['created_at'] ?? Util::nowSql(),
        ]);
    }

    /** Audit row (never throws) + the `hulo_business_credit_event` action for hosts that want their own handling. */
    public static function event(?int $accountId, string $type, array $payload = [], string $actor = 'system'): void
    {
        try {
            self::insert('event', [
                'account_id' => $accountId,
                'type' => mb_substr($type, 0, 64),
                'payload' => wp_json_encode($payload),
                'actor_name' => mb_substr($actor, 0, 190),
                'created_at' => Util::nowSql(),
            ]);
        } catch (\Throwable $e) {
            // An audit failure never rolls back the business action.
        }
        do_action('hulo_business_credit_event', $type, $accountId, $payload, $actor);
    }

    // ── locks (MySQL GET_LOCK) ───────────────────────────────────────────

    public static function lock(string $name, int $timeout = 10): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a MySQL named lock, prepared
        return (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', self::lockName($name), $timeout)) === 1;
    }

    public static function unlock(string $name): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a MySQL named lock, prepared
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::lockName($name)));
    }

    private static function lockName(string $name): string
    {
        global $wpdb;
        return substr('hulo_bc_' . $wpdb->prefix . $name, 0, 64);
    }

    /** Run $fn under a named lock; `busy` error when it cannot be taken. */
    public static function withLock(string $name, callable $fn, int $timeout = 10)
    {
        if (!self::lock($name, $timeout)) {
            throw new BcError('account_busy', esc_html__('The account is busy — please try again in a moment.', 'hulo-business-credit'), 409);
        }
        try {
            return $fn();
        } finally {
            self::unlock($name);
        }
    }
}
