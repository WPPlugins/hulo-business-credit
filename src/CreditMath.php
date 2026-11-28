<?php
/**
 * Pure credit maths (no database). Money is integer minor units; times are
 * Unix timestamps.
 *
 *   balance(invoice) = amount + lateFee − paid, floored at 0
 *   exposure         = Σ balance over open | part_paid | overdue invoices
 *   effectiveLimit   = temporary limit while unexpired, else the permanent limit
 *   available        = max(0, effectiveLimit − exposure + creditBalance)
 *
 * Invoice arrays use the table's column names: amount, paid, late_fee,
 * status, due_at (timestamp or DATETIME string).
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class CreditMath
{
    public const OPEN_STATUSES = ['open', 'part_paid', 'overdue'];

    public static function isOpen(string $status): bool
    {
        return in_array($status, self::OPEN_STATUSES, true);
    }

    public static function balance(array $inv): int
    {
        return max(0, (int) ($inv['amount'] ?? 0) + (int) ($inv['late_fee'] ?? 0) - (int) ($inv['paid'] ?? 0));
    }

    public static function daysPastDue(array $inv, int $now): int
    {
        $due = Util::ts($inv['due_at'] ?? null);
        return $due === null ? 0 : max(0, Util::daysBetween($due, $now));
    }

    /** Already marked overdue, or open / part-paid past due + grace. Grace never moves the due date. */
    public static function isOverdue(array $inv, int $graceDays, int $now): bool
    {
        $status = (string) ($inv['status'] ?? '');
        if ($status === 'overdue') {
            return true;
        }
        if ($status !== 'open' && $status !== 'part_paid') {
            return false;
        }
        $due = Util::ts($inv['due_at'] ?? null);
        return $due !== null && $due + max(0, $graceDays) * Util::DAY < $now;
    }

    public static function summarise(array $invoices, int $graceDays, int $now): array
    {
        $out = ['exposure' => 0, 'overdue' => 0, 'oldest_overdue_days' => 0, 'open_count' => 0, 'overdue_count' => 0, 'due_in7' => 0, 'due_in7_count' => 0];
        $in7 = $now + 7 * Util::DAY;
        foreach ($invoices as $inv) {
            if (!self::isOpen((string) $inv['status'])) {
                continue;
            }
            $b = self::balance($inv);
            if ($b <= 0) {
                continue;
            }
            $out['open_count']++;
            $out['exposure'] += $b;
            if (self::isOverdue($inv, $graceDays, $now)) {
                $out['overdue_count']++;
                $out['overdue'] += $b;
                $out['oldest_overdue_days'] = max($out['oldest_overdue_days'], self::daysPastDue($inv, $now));
            } else {
                $due = Util::ts($inv['due_at']);
                if ($due !== null && $due >= $now && $due <= $in7) {
                    $out['due_in7_count']++;
                    $out['due_in7'] += $b;
                }
            }
        }
        return $out;
    }

    public static function effectiveLimit(int $limit, ?int $tempLimit, $tempExpires, int $now): int
    {
        $exp = Util::ts($tempExpires);
        if ($tempLimit !== null && $exp !== null && $exp > $now) {
            return $tempLimit;
        }
        return $limit;
    }

    /**
     * @param array $account account row (status, currency, credit_limit, temp_limit, temp_limit_expires_at, terms_days, grace_days, require_po, id)
     */
    public static function availability(array $account, array $invoices, int $creditBalance, int $graceDays, int $now): array
    {
        $s = self::summarise($invoices, $graceDays, $now);
        $limit = (int) ($account['credit_limit'] ?? 0);
        $temp = isset($account['temp_limit']) && $account['temp_limit'] !== null && $account['temp_limit'] !== '' ? (int) $account['temp_limit'] : null;
        $eff = self::effectiveLimit($limit, $temp, $account['temp_limit_expires_at'] ?? null, $now);
        $exp = Util::ts($account['temp_limit_expires_at'] ?? null);
        $tempActive = $temp !== null && $exp !== null && $exp > $now;
        $credit = max(0, $creditBalance);
        return [
            'account_id' => (int) ($account['id'] ?? 0),
            'status' => (string) ($account['status'] ?? 'pending'),
            'currency' => (string) ($account['currency'] ?? ''),
            'credit_limit' => $limit,
            'effective_limit' => $eff,
            'temp_limit' => $tempActive ? $temp : null,
            'temp_limit_expires_at' => $tempActive ? $exp : null,
            'exposure' => $s['exposure'],
            'credit_balance' => $credit,
            'available' => max(0, $eff - $s['exposure'] + $credit),
            'overdue' => $s['overdue'],
            'oldest_overdue_days' => $s['oldest_overdue_days'],
            'overdue_hold' => $s['overdue'] > 0,
            'open_count' => $s['open_count'],
            'due_in7' => $s['due_in7'],
            'terms_days' => (int) ($account['terms_days'] ?? 0),
            'grace_days' => $graceDays,
            'require_po' => !empty($account['require_po']),
        ];
    }

    /**
     * May this account pay `amount` on credit now? First failing reason wins:
     * no_account, member_viewer, suspended, not_active, currency_mismatch,
     * po_required, overdue_hold, over_limit. The messages speak to the
     * customer at checkout, or to the site owner raising an invoice by hand
     * when `merchant` is set.
     *
     * @param array{requirePo?:bool, poProvided?:bool, currency?:?string, role?:?string, merchant?:bool} $opts
     */
    public static function decide(?array $av, int $amount, array $opts): array
    {
        $merchant = !empty($opts['merchant']);
        if (!$av) {
            return ['ok' => false, 'reason' => 'no_account', 'message' => __('No business credit account is set up for this customer.', 'hulo-business-credit')];
        }
        $cur = $av['currency'] ?: Money::storeCurrency();
        if (($opts['role'] ?? null) === 'viewer') {
            return ['ok' => false, 'reason' => 'member_viewer', 'message' => __('Your account role does not allow placing orders on account.', 'hulo-business-credit')];
        }
        if ($av['status'] === 'suspended') {
            return ['ok' => false, 'reason' => 'suspended', 'message' => $merchant
                ? __('This account is suspended. Reactivate it to raise an invoice.', 'hulo-business-credit')
                : __('Your business credit account is on hold. Please contact us to settle any outstanding invoices.', 'hulo-business-credit')];
        }
        if ($av['status'] !== 'active') {
            if ($merchant) {
                return ['ok' => false, 'reason' => 'not_active', 'message' => $av['status'] === 'pending'
                    ? __('This account is waiting for approval. Approve it to raise an invoice.', 'hulo-business-credit')
                    : __('This account is closed.', 'hulo-business-credit')];
            }
            return ['ok' => false, 'reason' => 'not_active', 'message' => $av['status'] === 'pending'
                ? __('Your business credit account is awaiting approval.', 'hulo-business-credit')
                : __('Your business credit account is closed.', 'hulo-business-credit')];
        }
        if (!empty($opts['currency']) && strtoupper((string) $opts['currency']) !== strtoupper($cur)) {
            /* translators: 1: account currency, 2: order currency */
            return ['ok' => false, 'reason' => 'currency_mismatch', 'message' => sprintf(__('Your credit account is held in %1$s; this order is in %2$s.', 'hulo-business-credit'), $cur, strtoupper((string) $opts['currency']))];
        }
        if (!empty($opts['requirePo']) && empty($opts['poProvided'])) {
            return ['ok' => false, 'reason' => 'po_required', 'message' => $merchant
                ? __('This account needs a purchase order number on every invoice. Enter one, or tick the override.', 'hulo-business-credit')
                : __('A purchase order number is required to pay on account.', 'hulo-business-credit')];
        }
        if (!empty($av['overdue_hold'])) {
            return ['ok' => false, 'reason' => 'overdue_hold', 'message' => $merchant
                /* translators: %s: amount */
                ? sprintf(__('This account has overdue invoices (%s). Tick the override to raise the invoice anyway.', 'hulo-business-credit'), Money::text((int) $av['overdue'], $cur))
                /* translators: %s: amount */
                : sprintf(__('Your account has overdue invoices (%s). Please settle them before placing further orders on account.', 'hulo-business-credit'), Money::text((int) $av['overdue'], $cur))];
        }
        $amount = max(0, $amount);
        if ($amount > (int) $av['available']) {
            return ['ok' => false, 'reason' => 'over_limit', 'message' => $merchant
                /* translators: 1: invoice total, 2: available credit */
                ? sprintf(__('This invoice (%1$s) is more than the account’s available credit of %2$s. Tick the override to raise it anyway.', 'hulo-business-credit'), Money::text($amount, $cur), Money::text((int) $av['available'], $cur))
                /* translators: 1: order total, 2: available credit */
                : sprintf(__('This order (%1$s) exceeds your available credit of %2$s.', 'hulo-business-credit'), Money::text($amount, $cur), Money::text((int) $av['available'], $cur))];
        }
        return ['ok' => true, 'reason' => null, 'message' => null];
    }

    /** Open balances by days past due (current = not yet due). */
    public static function aging(array $invoices, int $now): array
    {
        $b = ['current' => 0, 'd1_30' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90plus' => 0];
        foreach ($invoices as $inv) {
            if (!self::isOpen((string) $inv['status'])) {
                continue;
            }
            $bal = self::balance($inv);
            if ($bal <= 0) {
                continue;
            }
            $d = self::daysPastDue($inv, $now);
            $k = $d <= 0 ? 'current' : ($d <= 30 ? 'd1_30' : ($d <= 60 ? 'd31_60' : ($d <= 90 ? 'd61_90' : 'd90plus')));
            $b[$k] += $bal;
        }
        return $b;
    }

    /** due = issued + terms, to the end of that UTC day; grace is NOT added. */
    public static function dueDate(int $issuedAt, int $termsDays): int
    {
        return Util::dayStart($issuedAt + max(0, $termsDays) * Util::DAY) + Util::DAY - 1;
    }

    public static function invoiceNumber(string $prefix, int $seq): string
    {
        return $prefix . str_pad((string) max(0, $seq), 6, '0', STR_PAD_LEFT);
    }
}
