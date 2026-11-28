<?php
/**
 * Settlements and allocation: money received (bank transfer, card, direct
 * debit, cheque, cash, credit note, write-off), oldest-due-first or explicit
 * allocation, credit held on the account (prepaid funds), refunds of
 * settlements, void / write-off / fees on invoices.
 *
 * Ledger sign convention: charge and fee positive, payment / credit_note /
 * write_off negative, refund positive, adjustment either.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Settlements
{
    public const METHODS = ['bank_transfer', 'card', 'direct_debit', 'cheque', 'cash', 'credit_note', 'write_off', 'other'];

    public static function methodLabel(string $m): string
    {
        $l = [
            'bank_transfer' => __('Bank transfer', 'hulo-business-credit'), 'card' => __('Card', 'hulo-business-credit'),
            'direct_debit' => __('Direct debit', 'hulo-business-credit'), 'cheque' => __('Cheque', 'hulo-business-credit'),
            'cash' => __('Cash', 'hulo-business-credit'), 'credit_note' => __('Credit note', 'hulo-business-credit'),
            'write_off' => __('Write-off', 'hulo-business-credit'), 'other' => __('Other', 'hulo-business-credit'),
        ];
        return $l[$m] ?? $m;
    }

    public static function get(int $id): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $s = Repo::norm($wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', Util::table('settlement'), $id), ARRAY_A));
        if (!$s) {
            throw new BcError('settlement_not_found', esc_html__('Settlement not found.', 'hulo-business-credit'), 404);
        }
        $s['allocations'] = Util::json($s['allocations']);
        return $s;
    }

    public static function byProviderRef(string $ref): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $id = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE provider_ref = %s', Util::table('settlement'), $ref));
        return $id ? self::get((int) $id) : null;
    }

    /**
     * @param array{method:string, amount:int, reference?:?string, provider_ref?:?string, received_at?:?int, allocations?:array|string, note?:?string} $in
     * @return array{settlement:array, duplicate:bool, paid_invoice_ids:int[]}
     */
    public static function record(int $accountId, array $in, string $actor = 'admin'): array
    {
        $method = (string) ($in['method'] ?? '');
        if (!in_array($method, self::METHODS, true)) {
            throw new BcError('invalid_method', esc_html__('Unknown settlement method.', 'hulo-business-credit'));
        }
        $amount = (int) ($in['amount'] ?? 0);
        if ($amount <= 0) {
            throw new BcError('invalid_amount', esc_html__('The amount must be positive.', 'hulo-business-credit'));
        }
        $providerRef = isset($in['provider_ref']) && $in['provider_ref'] !== '' ? mb_substr((string) $in['provider_ref'], 0, 190) : null;
        if ($providerRef && ($dup = self::byProviderRef($providerRef))) {
            return ['settlement' => $dup, 'duplicate' => true, 'paid_invoice_ids' => []];
        }
        $account = Repo::mustAccount($accountId);
        $received = isset($in['received_at']) && $in['received_at'] ? (int) $in['received_at'] : time();

        return Repo::withLock('acct_' . $accountId, static function () use ($accountId, $account, $method, $amount, $providerRef, $received, $in, $actor) {
            $open = array_map(static fn($i) => ['id' => $i['id'], 'balance' => $i['balance'], 'due_at' => $i['due_at']] + $i, Repo::openInvoices($accountId));
            $alloc = is_array($in['allocations'] ?? null) ? Allocation::explicit($amount, $in['allocations'], $open) : Allocation::oldestFirst($amount, $open);
            if ($method === 'write_off' && $alloc['unallocated'] > 0) {
                throw new BcError('write_off_requires_allocation', esc_html__('A write-off must be allocated in full to invoices.', 'hulo-business-credit'));
            }
            global $wpdb;
            $now = Util::nowSql();
            $ok = $wpdb->insert(Util::table('settlement'), [ // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table
                'account_id' => $accountId, 'method' => $method, 'status' => 'completed', 'amount' => $amount, 'currency' => $account['currency'],
                'reference' => Util::str($in['reference'] ?? null), 'provider_ref' => $providerRef, 'received_at' => Util::sql($received),
                'allocations' => wp_json_encode($alloc['allocations']), 'unallocated' => $alloc['unallocated'], 'refunded' => 0,
                'note' => Util::str($in['note'] ?? null, 500), 'actor_name' => mb_substr($actor, 0, 190), 'created_at' => $now, 'updated_at' => $now,
            ]);
            if (!$ok) {
                if ($providerRef && ($dup = self::byProviderRef($providerRef))) {
                    return ['settlement' => $dup, 'duplicate' => true, 'paid_invoice_ids' => []];
                }
                throw new BcError('db_error', esc_html($wpdb->last_error ?: 'insert failed'), 500);
            }
            $sid = (int) $wpdb->insert_id;
            $kind = $method === 'credit_note' ? 'credit_note' : ($method === 'write_off' ? 'write_off' : 'payment');
            $byId = array_column($open, null, 'id');
            $paid = [];
            foreach ($alloc['allocations'] as $a) {
                $inv = $byId[$a['invoice_id']];
                Repo::ledger(['account_id' => $accountId, 'kind' => $kind, 'amount' => -$a['amount'], 'currency' => $account['currency'], 'invoice_id' => $inv['id'], 'settlement_id' => $sid, 'order_id' => $inv['order_id'], 'reference' => $in['reference'] ?? $inv['invoice_number'], 'note' => $in['note'] ?? null, 'actor' => $actor]);
                if (self::creditInvoice((int) $inv['id'], $a['amount'], $sid, $actor) === 'paid') {
                    $paid[] = (int) $inv['id'];
                }
            }
            if ($alloc['unallocated'] > 0) {
                Repo::ledger(['account_id' => $accountId, 'kind' => $kind, 'amount' => -$alloc['unallocated'], 'currency' => $account['currency'], 'settlement_id' => $sid, 'reference' => $in['reference'] ?? null, 'note' => __('Held as funds on account', 'hulo-business-credit'), 'actor' => $actor]);
            }
            Repo::event($accountId, 'settlement.recorded', ['settlement_id' => $sid, 'method' => $method, 'amount' => $amount, 'allocations' => $alloc['allocations'], 'unallocated' => $alloc['unallocated'], 'provider_ref' => $providerRef, 'paid_invoice_ids' => $paid], $actor);
            $s = self::get($sid);
            if (!in_array($method, ['credit_note', 'write_off'], true)) {
                self::receiptMail($account, $s);
            }
            return ['settlement' => $s, 'duplicate' => false, 'paid_invoice_ids' => $paid];
        });
    }

    private static function receiptMail(array $account, array $s): void
    {
        $lines = [];
        foreach ($s['allocations'] as $a) {
            $inv = Repo::invoice((int) $a['invoice_id']);
            if ($inv) {
                /* translators: 1: invoice number, 2: amount */
                $lines[] = sprintf(__('Allocated to %1$s: %2$s', 'hulo-business-credit'), $inv['invoice_number'], Money::text((int) $a['amount'], $s['currency']));
            }
        }
        if ($s['unallocated'] > 0) {
            /* translators: %s: amount */
            $lines[] = sprintf(__('Held as credit on your account: %s', 'hulo-business-credit'), Money::text($s['unallocated'], $s['currency']));
        }
        $av = Repo::availability(Repo::mustAccount((int) $account['id']));
        Mailer::accountMail('settlement_received', $account, [
            'amount' => Money::text($s['amount'], $s['currency']),
            /* translators: %s: payment reference */
            'reference' => $s['reference'] ? ' (' . sprintf(__('ref %s', 'hulo-business-credit'), $s['reference']) . ')' : '',
            'allocationLines' => implode("\n", $lines),
            'availableCredit' => Money::text($av['available'], $account['currency']),
            'creditLimit' => Money::text($av['effective_limit'], $account['currency']),
        ]);
    }

    /** paid += amount in the database, status from the live row. Returns the new status. */
    public static function creditInvoice(int $invoiceId, int $amount, ?int $settlementId = null, string $actor = 'system'): string
    {
        global $wpdb;
        $t = Util::table('invoice');
        $wpdb->query($wpdb->prepare("UPDATE %i SET paid = paid + %d, updated_at = %s WHERE id = %d", $t, $amount, Util::nowSql(), $invoiceId)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table
        $inv = Repo::mustInvoice($invoiceId);
        $status = $inv['status'];
        if ($inv['paid'] >= $inv['amount'] + $inv['late_fee']) {
            $status = 'paid';
            $wpdb->query($wpdb->prepare("UPDATE %i SET status = 'paid', paid_at = %s, pay_link_ref = NULL WHERE id = %d", $t, Util::nowSql(), $invoiceId)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table
            Repo::event($inv['account_id'], 'invoice.paid', ['invoice_id' => $invoiceId, 'invoice_number' => $inv['invoice_number'], 'settlement_id' => $settlementId], $actor);
        } elseif ($inv['paid'] > 0 && $inv['status'] === 'open') {
            $status = 'part_paid';
            $wpdb->query($wpdb->prepare("UPDATE %i SET status = 'part_paid' WHERE id = %d", $t, $invoiceId)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table
        }
        do_action('hulo_business_credit_invoice_credited', $invoiceId, $amount, $status);
        return $status;
    }

    /**
     * Move held funds onto open invoices, oldest first (a net-zero adjustment +
     * payment pair per invoice). Runs under the account lock, and each amount
     * is claimed from the settlement with a conditional UPDATE before it is
     * booked, so the same money can never settle two invoices.
     */
    public static function applyCredit(int $accountId, string $actor = 'system'): array
    {
        return Repo::withLock('acct_' . $accountId, static fn() => self::applyCreditLocked($accountId, $actor));
    }

    /** Take `$amount` off a settlement's held funds; false when it is no longer there. */
    private static function claimFunds(int $settlementId, int $amount): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table; compare-and-swap on the held balance.
        $n = $wpdb->query($wpdb->prepare("UPDATE %i SET unallocated = unallocated - %d, updated_at = %s WHERE id = %d AND status = 'completed' AND unallocated >= %d", Util::table('settlement'), $amount, Util::nowSql(), $settlementId, $amount));
        return (int) $n === 1;
    }

    private static function applyCreditLocked(int $accountId, string $actor): array
    {
        global $wpdb;
        $result = ['applied' => 0, 'allocations' => []];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $credits = Repo::normAll($wpdb->get_results($wpdb->prepare("SELECT id FROM %i WHERE account_id = %d AND status = 'completed' AND unallocated > 0 ORDER BY received_at ASC, id ASC", Util::table('settlement'), $accountId), ARRAY_A));
        if (!$credits) {
            return $result;
        }
        $account = Repo::mustAccount($accountId);
        foreach ($credits as $c) {
            $open = Repo::openInvoices($accountId);
            if (!$open) {
                break;
            }
            $s = self::get((int) $c['id']);
            $alloc = Allocation::oldestFirst($s['unallocated'], $open);
            if (!$alloc['allocations']) {
                break;
            }
            $byId = array_column($open, null, 'id');
            $applied = [];
            foreach ($alloc['allocations'] as $a) {
                if (!self::claimFunds((int) $s['id'], (int) $a['amount'])) {
                    break;
                }
                $inv = $byId[$a['invoice_id']];
                /* translators: %d: settlement id */
                $note = sprintf(__('Credit applied from settlement #%d', 'hulo-business-credit'), $s['id']);
                Repo::ledger(['account_id' => $accountId, 'kind' => 'adjustment', 'amount' => $a['amount'], 'currency' => $account['currency'], 'settlement_id' => $s['id'], 'note' => $note, 'actor' => $actor]);
                Repo::ledger(['account_id' => $accountId, 'kind' => 'payment', 'amount' => -$a['amount'], 'currency' => $account['currency'], 'invoice_id' => $inv['id'], 'settlement_id' => $s['id'], 'order_id' => $inv['order_id'], 'reference' => $s['reference'], 'note' => $note, 'actor' => $actor]);
                self::creditInvoice((int) $inv['id'], $a['amount'], (int) $s['id'], $actor);
                $applied[] = $a;
                $result['allocations'][] = ['settlement_id' => $s['id'], 'invoice_id' => $a['invoice_id'], 'amount' => $a['amount']];
                $result['applied'] += $a['amount'];
            }
            if (!$applied) {
                continue;
            }
            // Record where the money went (re-read: the held balance was moved by the claims above).
            $fresh = self::get((int) $s['id']);
            $merged = $fresh['allocations'];
            foreach ($applied as $a) {
                $found = false;
                foreach ($merged as &$m) {
                    if ((int) $m['invoice_id'] === (int) $a['invoice_id']) {
                        $m['amount'] += $a['amount'];
                        $found = true;
                    }
                }
                unset($m);
                if (!$found) {
                    $merged[] = $a;
                }
            }
            Repo::update('settlement', ['allocations' => wp_json_encode($merged), 'updated_at' => Util::nowSql()], ['id' => $s['id']]);
            Repo::event($accountId, 'settlement.credit_applied', ['settlement_id' => $s['id'], 'allocations' => $applied, 'remaining' => $fresh['unallocated']], $actor);
        }
        return $result;
    }

    public static function writeOff(int $invoiceId, string $note = '', string $actor = 'admin'): array
    {
        $inv = Repo::mustInvoice($invoiceId);
        if (!CreditMath::isOpen($inv['status'])) {
            throw new BcError('invoice_not_open', esc_html__('This invoice is not open.', 'hulo-business-credit'), 409);
        }
        $bal = $inv['balance'];
        $sid = null;
        if ($bal > 0) {
            $sid = Repo::insert('settlement', [
                'account_id' => $inv['account_id'], 'method' => 'write_off', 'status' => 'completed', 'amount' => $bal, 'currency' => $inv['currency'],
                'reference' => $inv['invoice_number'], 'received_at' => Util::nowSql(), 'allocations' => wp_json_encode([['invoice_id' => $inv['id'], 'amount' => $bal]]),
                'unallocated' => 0, 'refunded' => 0, 'note' => mb_substr($note, 0, 500) ?: null, 'actor_name' => $actor, 'created_at' => Util::nowSql(), 'updated_at' => Util::nowSql(),
            ]);
            Repo::ledger(['account_id' => $inv['account_id'], 'kind' => 'write_off', 'amount' => -$bal, 'currency' => $inv['currency'], 'invoice_id' => $inv['id'], 'settlement_id' => $sid, 'order_id' => $inv['order_id'], 'reference' => $inv['invoice_number'], 'note' => $note ?: null, 'actor' => $actor]);
        }
        /* translators: %s: note */
        Repo::update('invoice', ['status' => 'written_off', 'pay_link_ref' => null, 'notes' => trim(($inv['notes'] ? $inv['notes'] . "\n" : '') . ($note ? sprintf(__('Written off: %s', 'hulo-business-credit'), $note) : __('Written off', 'hulo-business-credit'))), 'updated_at' => Util::nowSql()], ['id' => $inv['id']]);
        Repo::event($inv['account_id'], 'invoice.written_off', ['invoice_id' => $inv['id'], 'amount' => $bal, 'settlement_id' => $sid, 'note' => $note], $actor);
        do_action('hulo_business_credit_invoice_closed', (int) $inv['id'], 'written_off');
        return Repo::mustInvoice($invoiceId);
    }

    public static function void(int $invoiceId, string $note = '', string $actor = 'admin'): array
    {
        $inv = Repo::mustInvoice($invoiceId);
        if (!CreditMath::isOpen($inv['status'])) {
            throw new BcError('invoice_not_open', esc_html__('This invoice is not open.', 'hulo-business-credit'), 409);
        }
        if ($inv['paid'] > 0) {
            throw new BcError('invoice_has_payments', esc_html__('Money has been paid against this invoice — refund or write it off instead.', 'hulo-business-credit'), 409);
        }
        $reverse = $inv['amount'] + $inv['late_fee'];
        if ($reverse > 0) {
            /* translators: %s: invoice number */
            Repo::ledger(['account_id' => $inv['account_id'], 'kind' => 'adjustment', 'amount' => -$reverse, 'currency' => $inv['currency'], 'invoice_id' => $inv['id'], 'order_id' => $inv['order_id'], 'reference' => $inv['invoice_number'], 'note' => trim(sprintf(__('Void — %s', 'hulo-business-credit'), $inv['invoice_number']) . ($note ? ': ' . $note : '')), 'actor' => $actor]);
        }
        /* translators: %s: note */
        Repo::update('invoice', ['status' => 'void', 'pay_link_ref' => null, 'notes' => trim(($inv['notes'] ? $inv['notes'] . "\n" : '') . ($note ? sprintf(__('Voided: %s', 'hulo-business-credit'), $note) : __('Voided', 'hulo-business-credit'))), 'updated_at' => Util::nowSql()], ['id' => $inv['id']]);
        Repo::event($inv['account_id'], 'invoice.voided', ['invoice_id' => $inv['id'], 'amount' => $reverse, 'note' => $note], $actor);
        do_action('hulo_business_credit_invoice_closed', (int) $inv['id'], 'void');
        return Repo::mustInvoice($invoiceId);
    }

    /** Add a fee to an open invoice (from the invoice screen or the admin REST route). */
    public static function addFee(int $invoiceId, int $fee, string $note = '', string $actor = 'admin'): array
    {
        if ($fee <= 0) {
            throw new BcError('invalid_amount', esc_html__('The fee must be positive.', 'hulo-business-credit'));
        }
        $inv = Repo::mustInvoice($invoiceId);
        if (!CreditMath::isOpen($inv['status'])) {
            throw new BcError('invoice_not_open', esc_html__('This invoice is not open.', 'hulo-business-credit'), 409);
        }
        global $wpdb;
        $t = Util::table('invoice');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
        $wpdb->query($wpdb->prepare('UPDATE %i SET late_fee = late_fee + %d, last_fee_applied_at = %s, updated_at = %s WHERE id = %d', $t, $fee, Util::nowSql(), Util::nowSql(), $invoiceId));
        if ($inv['status'] === 'paid') {
            $wpdb->query($wpdb->prepare("UPDATE %i SET status = 'part_paid' WHERE id = %d", $t, $invoiceId)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table
        }
        Repo::ledger(['account_id' => $inv['account_id'], 'kind' => 'fee', 'amount' => $fee, 'currency' => $inv['currency'], 'invoice_id' => $inv['id'], 'order_id' => $inv['order_id'], 'reference' => $inv['invoice_number'], 'note' => $note ?: __('Late fee', 'hulo-business-credit'), 'actor' => $actor]);
        Repo::event($inv['account_id'], 'fee.applied', ['invoice_id' => $inv['id'], 'amount' => $fee, 'note' => $note], $actor);
        return Repo::mustInvoice($invoiceId);
    }

    /**
     * Reverse (part of) a settlement in the ledger: unallocated credit first,
     * then the invoice allocations proportionally. The money itself leaves
     * through your bank or payment provider.
     */
    public static function refund(int $settlementId, int $amount, string $note = '', string $actor = 'admin'): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $accountId = (int) $wpdb->get_var($wpdb->prepare('SELECT account_id FROM %i WHERE id = %d', Util::table('settlement'), $settlementId));
        return Repo::withLock('acct_' . $accountId, static fn() => self::refundLocked($settlementId, $amount, $note, $actor));
    }

    private static function refundLocked(int $settlementId, int $amount, string $note, string $actor): array
    {
        if ($amount <= 0) {
            throw new BcError('invalid_amount', esc_html__('The refund must be positive.', 'hulo-business-credit'));
        }
        $s = self::get($settlementId);
        if ($s['status'] !== 'completed' || $s['method'] === 'write_off') {
            throw new BcError('settlement_not_refundable', esc_html__('This settlement cannot be refunded.', 'hulo-business-credit'), 409);
        }
        $remaining = $s['amount'] - $s['refunded'];
        if ($amount > $remaining) {
            throw new BcError('over_amount', esc_html__('The refund is more than is left of this settlement.', 'hulo-business-credit'), 400, ['remaining' => (int) $remaining]);
        }
        $left = $amount;
        $fromCredit = min($left, $s['unallocated']);
        if ($fromCredit > 0) {
            Repo::ledger(['account_id' => $s['account_id'], 'kind' => 'refund', 'amount' => $fromCredit, 'currency' => $s['currency'], 'settlement_id' => $s['id'], 'reference' => $s['reference'], 'note' => $note ?: __('Funds on account returned', 'hulo-business-credit'), 'actor' => $actor]);
            $left -= $fromCredit;
        }
        $live = array_map(static fn($a) => ['key' => (int) $a['invoice_id'], 'amount' => (int) $a['amount'] - (int) ($a['refunded'] ?? 0)], $s['allocations']);
        $reversed = $left > 0 ? Allocation::reverseProportionally($left, $live) : [];
        $byInvoice = [];
        foreach ($reversed as $r) {
            $byInvoice[$r['key']] = $r['amount'];
            $inv = Repo::mustInvoice($r['key']);
            Repo::ledger(['account_id' => $s['account_id'], 'kind' => 'refund', 'amount' => $r['amount'], 'currency' => $s['currency'], 'invoice_id' => $inv['id'], 'settlement_id' => $s['id'], 'order_id' => $inv['order_id'], 'reference' => $s['reference'], 'note' => $note ?: __('Refund', 'hulo-business-credit'), 'actor' => $actor]);
            if (in_array($inv['status'], ['written_off', 'void'], true)) {
                continue;
            }
            $newPaid = max(0, $inv['paid'] - $r['amount']);
            $total = $inv['amount'] + $inv['late_fee'];
            $pastDue = Util::ts($inv['due_at']) < time();
            $status = $newPaid >= $total ? 'paid' : ($pastDue ? 'overdue' : ($newPaid > 0 ? 'part_paid' : 'open'));
            Repo::update('invoice', ['paid' => $newPaid, 'status' => $status, 'paid_at' => $status === 'paid' ? $inv['paid_at'] : null, 'updated_at' => Util::nowSql()], ['id' => $inv['id']]);
            do_action('hulo_business_credit_invoice_credited', (int) $inv['id'], -$r['amount'], $status);
        }
        $allocs = array_map(static function ($a) use ($byInvoice) {
            $a['refunded'] = (int) ($a['refunded'] ?? 0) + ($byInvoice[(int) $a['invoice_id']] ?? 0);
            return $a;
        }, $s['allocations']);
        $full = $s['refunded'] + $amount >= $s['amount'];
        Repo::update('settlement', ['unallocated' => $s['unallocated'] - $fromCredit, 'refunded' => $s['refunded'] + $amount, 'allocations' => wp_json_encode($allocs), 'status' => $full ? 'refunded' : 'completed', 'updated_at' => Util::nowSql()], ['id' => $s['id']]);
        Repo::event($s['account_id'], 'settlement.refunded', ['settlement_id' => $s['id'], 'amount' => $amount, 'from_credit' => $fromCredit, 'reversed' => $reversed, 'fully_refunded' => $full], $actor);
        return self::get($s['id']);
    }

    /** Book the return of held funds (most recent deposit first). */
    public static function withdraw(int $accountId, int $amount, string $note = '', string $actor = 'admin'): array
    {
        return Repo::withLock('acct_' . $accountId, static fn() => self::withdrawLocked($accountId, $amount, $note, $actor));
    }

    private static function withdrawLocked(int $accountId, int $amount, string $note, string $actor): array
    {
        global $wpdb;
        if ($amount <= 0) {
            throw new BcError('invalid_amount', esc_html__('The amount must be positive.', 'hulo-business-credit'));
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $rows = Repo::normAll($wpdb->get_results($wpdb->prepare("SELECT id, unallocated FROM %i WHERE account_id = %d AND status = 'completed' AND unallocated > 0 ORDER BY received_at DESC, id DESC", Util::table('settlement'), $accountId), ARRAY_A));
        $available = array_sum(array_column($rows, 'unallocated'));
        if ($amount > $available) {
            /* translators: %s: amount */
            throw new BcError('insufficient_funds', esc_html(sprintf(__('Only %s is held as funds on this account.', 'hulo-business-credit'), Money::text($available))), 409, ['available' => (int) $available]);
        }
        $left = $amount;
        $touched = [];
        foreach ($rows as $r) {
            if ($left <= 0) {
                break;
            }
            $take = min($left, $r['unallocated']);
            self::refund($r['id'], $take, $note ?: __('Funds withdrawal', 'hulo-business-credit'), $actor);
            $touched[] = $r['id'];
            $left -= $take;
        }
        Repo::event($accountId, 'funds.withdrawn', ['amount' => $amount, 'settlement_ids' => $touched, 'note' => $note], $actor);
        return ['withdrawn' => $amount, 'settlements' => $touched];
    }

    public static function ledger(int $accountId, int $page = 1, int $per = 50): array
    {
        global $wpdb;
        $t = Util::table('ledger');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $items = Repo::normAll($wpdb->get_results($wpdb->prepare('SELECT l.*, i.invoice_number FROM %i l LEFT JOIN %i i ON i.id = l.invoice_id WHERE l.account_id = %d ORDER BY l.created_at DESC, l.id DESC LIMIT %d OFFSET %d', $t, Util::table('invoice'), $accountId, $per, ($page - 1) * $per), ARRAY_A));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        return ['items' => $items, 'total' => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE account_id = %d', $t, $accountId)), 'balance' => (int) $wpdb->get_var($wpdb->prepare('SELECT COALESCE(SUM(amount),0) FROM %i WHERE account_id = %d', $t, $accountId))];
    }
}
