<?php
/**
 * Pure allocation maths: oldest-due-first, explicit (validated) and the
 * proportional reversal used by settlement refunds.
 *
 * Allocatable invoices are ['id' => int, 'balance' => int, 'due_at' => ts|string].
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Allocation
{
    private static function money($v): int
    {
        if (!is_numeric($v) || (float) $v < 0 || floor((float) $v) != (float) $v) {
            throw new BcError('invalid_amount', esc_html__('Amount must be a non-negative whole number of minor units.', 'hulo-business-credit'));
        }
        return (int) $v;
    }

    public static function sortOldestFirst(array $invoices): array
    {
        usort($invoices, static function ($a, $b) {
            $ta = Util::ts($a['due_at']) ?? PHP_INT_MAX;
            $tb = Util::ts($b['due_at']) ?? PHP_INT_MAX;
            return $ta <=> $tb ?: ((int) $a['id'] <=> (int) $b['id']);
        });
        return $invoices;
    }

    /** @return array{allocations: array<int, array{invoice_id:int, amount:int}>, unallocated:int} */
    public static function oldestFirst(int $amount, array $invoices): array
    {
        $remaining = self::money($amount);
        $out = [];
        foreach (self::sortOldestFirst($invoices) as $inv) {
            if ($remaining <= 0) {
                break;
            }
            $bal = max(0, (int) $inv['balance']);
            if ($bal <= 0) {
                continue;
            }
            $take = min($remaining, $bal);
            $out[] = ['invoice_id' => (int) $inv['id'], 'amount' => $take];
            $remaining -= $take;
        }
        return ['allocations' => $out, 'unallocated' => $remaining];
    }

    public static function explicit(int $amount, array $requested, array $invoices): array
    {
        $amount = self::money($amount);
        $byId = [];
        foreach ($invoices as $inv) {
            $byId[(int) $inv['id']] = $inv;
        }
        $seen = [];
        $out = [];
        $sum = 0;
        foreach ($requested as $r) {
            $id = (int) ($r['invoice_id'] ?? 0);
            $amt = $r['amount'] ?? null;
            if (!isset($byId[$id])) {
                /* translators: %d: invoice id */
                throw new BcError('unknown_invoice', esc_html(sprintf(__('Invoice %d is not open on this account.', 'hulo-business-credit'), $id)), 400, ['invoice_id' => (int) $id]);
            }
            if (isset($seen[$id])) {
                /* translators: %d: invoice id */
                throw new BcError('duplicate_invoice', esc_html(sprintf(__('Invoice %d is listed twice.', 'hulo-business-credit'), $id)), 400, ['invoice_id' => (int) $id]);
            }
            $seen[$id] = true;
            if (!is_numeric($amt) || (int) $amt != $amt || (int) $amt <= 0) {
                /* translators: %d: invoice id */
                throw new BcError('invalid_allocation_amount', esc_html(sprintf(__('The allocation for invoice %d must be a positive amount.', 'hulo-business-credit'), $id)), 400, ['invoice_id' => (int) $id]);
            }
            $amt = (int) $amt;
            $bal = max(0, (int) $byId[$id]['balance']);
            if ($amt > $bal) {
                /* translators: %d: invoice id */
                throw new BcError('over_balance', esc_html(sprintf(__('The allocation exceeds the balance of invoice %d.', 'hulo-business-credit'), $id)), 400, ['invoice_id' => (int) $id]);
            }
            $sum += $amt;
            if ($sum > $amount) {
                throw new BcError('over_amount', esc_html__('The allocations add up to more than the settlement amount.', 'hulo-business-credit'));
            }
            $out[] = ['invoice_id' => $id, 'amount' => $amt];
        }
        return ['allocations' => $out, 'unallocated' => $amount - $sum];
    }

    /**
     * Spread a reversal across parts proportionally, largest remainder first
     * so the parts add up exactly; never more than a part's own amount.
     * @param array<int, array{key:int, amount:int}> $parts
     */
    public static function reverseProportionally(int $amount, array $parts): array
    {
        $amount = self::money($amount);
        $live = array_values(array_filter($parts, static fn($p) => (int) $p['amount'] > 0));
        $total = array_sum(array_map(static fn($p) => (int) $p['amount'], $live));
        if ($amount === 0 || $total === 0) {
            return [];
        }
        if ($amount >= $total) {
            return array_map(static fn($p) => ['key' => (int) $p['key'], 'amount' => (int) $p['amount']], $live);
        }
        $rows = [];
        foreach ($live as $p) {
            $exact = $amount * (int) $p['amount'] / $total;
            $rows[] = ['key' => (int) $p['key'], 'amount' => min((int) $p['amount'], (int) floor($exact)), 'frac' => $exact - floor($exact), 'cap' => (int) $p['amount']];
        }
        $assigned = array_sum(array_column($rows, 'amount'));
        $order = array_keys($rows);
        usort($order, static fn($a, $b) => $rows[$b]['frac'] <=> $rows[$a]['frac']);
        foreach ($order as $i) {
            if ($assigned >= $amount) {
                break;
            }
            if ($rows[$i]['amount'] < $rows[$i]['cap']) {
                $rows[$i]['amount']++;
                $assigned++;
            }
        }
        $out = [];
        foreach ($rows as $r) {
            if ($r['amount'] > 0) {
                $out[] = ['key' => $r['key'], 'amount' => $r['amount']];
            }
        }
        return $out;
    }
}
