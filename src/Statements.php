<?php
/**
 * Statements (opening balance, running lines, closing balance, aging) and
 * the admin overview figures, aggregated in SQL.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

final class Statements
{
    public const MAX_DAYS = 400;

    /**
     * Period defaults to this month so far (see defaultPeriod()); callers
     * may pass any other period. Longer than 400 days is cut back.
     */
    public static function build(int $accountId, ?int $from = null, ?int $to = null, ?int $now = null): array
    {
        global $wpdb;
        $now ??= time();
        $a = Repo::mustAccount($accountId);
        if ($from === null || $to === null) {
            [$from, $to] = self::defaultPeriod($now);
        }
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $clamped = false;
        if ($to - $from > self::MAX_DAYS * Util::DAY) {
            $to = $from + self::MAX_DAYS * Util::DAY;
            $clamped = true;
        }
        $t = Util::table('ledger');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $opening = (int) $wpdb->get_var($wpdb->prepare('SELECT COALESCE(SUM(amount),0) FROM %i WHERE account_id = %d AND created_at < %s', $t, $accountId, Util::sql($from)));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $rows = Repo::normAll($wpdb->get_results($wpdb->prepare('SELECT l.*, i.invoice_number, i.purchase_order, s.method, s.reference AS settlement_reference FROM %i l LEFT JOIN %i i ON i.id = l.invoice_id LEFT JOIN %i s ON s.id = l.settlement_id
            WHERE l.account_id = %d AND l.created_at >= %s AND l.created_at <= %s ORDER BY l.created_at ASC, l.id ASC', $t, Util::table('invoice'), Util::table('settlement'), $accountId, Util::sql($from), Util::sql($to)), ARRAY_A));
        $bal = $opening;
        $lines = [];
        $debit = 0;
        $credit = 0;
        $applied = self::fundsApplied($rows);
        $appliedPay = array_flip($applied);
        foreach ($rows as $k => $r) {
            if (isset($appliedPay[$k])) {
                continue; // the payment half of a "funds applied" line below
            }
            if (isset($applied[$k])) {
                // Held funds moved onto an invoice: no money moves, so one line without amounts (the money was credited when it was received).
                $pay = $rows[$applied[$k]];
                $lines[] = [
                    'date' => Util::ts($r['created_at']), 'type' => 'funds_applied', 'reference' => $r['settlement_reference'] ?: $pay['invoice_number'],
                    /* translators: %s: invoice number */
                    'description' => sprintf(__('Funds on account applied to %s', 'hulo-business-credit'), (string) $pay['invoice_number']),
                    'debit' => 0, 'credit' => 0, 'balance' => $bal, 'invoice_id' => $pay['invoice_id'], 'settlement_id' => $r['settlement_id'],
                ];
                continue;
            }
            $bal += $r['amount'];
            $d = $r['amount'] > 0 ? $r['amount'] : 0;
            $c = $r['amount'] < 0 ? -$r['amount'] : 0;
            $debit += $d;
            $credit += $c;
            $lines[] = [
                'date' => Util::ts($r['created_at']), 'type' => $r['kind'], 'reference' => $r['invoice_number'] ?: $r['reference'],
                'description' => self::describe($r), 'debit' => $d, 'credit' => $c, 'balance' => $bal,
                'invoice_id' => $r['invoice_id'], 'settlement_id' => $r['settlement_id'],
            ];
        }
        $open = Repo::openInvoices($accountId);
        // The aging belongs to the statement date: a past period is aged as at its last day, from the ledger up to then.
        $agingAt = min($to, $now);
        return [
            'account' => $a, 'from' => $from, 'to' => $to, 'clamped' => $clamped, 'opening' => $opening, 'lines' => $lines, 'closing' => $bal,
            'totals' => ['debit' => $debit, 'credit' => $credit],
            'aging' => $agingAt < $now ? CreditMath::aging(self::openAt($accountId, $agingAt), $agingAt) : CreditMath::aging($open, $now),
            'aging_at' => $agingAt, 'open_invoices' => $open,
            'currency' => $a['currency'], 'generated_at' => $now, 'availability' => Repo::availability($a, $now),
        ];
    }

    /** This month so far (UTC): from the 1st, 00:00, to the end of today. */
    public static function defaultPeriod(int $now): array
    {
        return [gmmktime(0, 0, 0, (int) gmdate('n', $now), 1, (int) gmdate('Y', $now)), Util::dayStart($now) + Util::DAY - 1];
    }

    /**
     * Applying held funds to an invoice books a net-zero pair: an adjustment
     * (+amount, the settlement, no invoice) followed by a payment (−amount,
     * the same settlement, the invoice). Finds those pairs among ledger rows
     * in date order: [index of the adjustment => index of its payment].
     */
    private static function fundsApplied(array $rows): array
    {
        $pairs = [];
        $waiting = []; // "settlement:amount" => adjustments still waiting for their payment, oldest first
        foreach ($rows as $k => $r) {
            if (empty($r['settlement_id'])) {
                continue;
            }
            if ($r['kind'] === 'adjustment' && empty($r['invoice_id']) && $r['amount'] > 0) {
                $waiting[$r['settlement_id'] . ':' . $r['amount']][] = $k;
                continue;
            }
            $key = $r['settlement_id'] . ':' . (-$r['amount']);
            if ($r['kind'] === 'payment' && !empty($r['invoice_id']) && !empty($waiting[$key])) {
                $pairs[array_shift($waiting[$key])] = $k;
            }
        }
        return $pairs;
    }

    /**
     * The account's invoices that were open at $at, with what was owed on
     * each then (its ledger rows up to $at). Invoices written off or voided
     * by then are left out.
     * @return array<int, array{id:int, amount:int, paid:int, late_fee:int, status:string, due_at:string}>
     */
    public static function openAt(int $accountId, int $at): array
    {
        global $wpdb;
        $atSql = Util::sql($at);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $rows = Repo::normAll($wpdb->get_results($wpdb->prepare(
            "SELECT i.id, i.due_at, i.status, COALESCE(SUM(l.amount), 0) AS owed,
                COALESCE(SUM(CASE WHEN l.kind = 'write_off' OR (l.kind = 'adjustment' AND l.settlement_id IS NULL) THEN 1 ELSE 0 END), 0) AS closings
            FROM %i i JOIN %i l ON l.invoice_id = i.id
            WHERE i.account_id = %d AND i.issued_at <= %s AND l.created_at <= %s
            GROUP BY i.id, i.due_at, i.status ORDER BY i.due_at ASC, i.id ASC",
            Util::table('invoice'), Util::table('ledger'), $accountId, $atSql, $atSql
        ), ARRAY_A));
        $out = [];
        foreach ($rows as $r) {
            if ((int) $r['owed'] <= 0 || (in_array($r['status'], ['written_off', 'void'], true) && (int) $r['closings'] > 0)) {
                continue;
            }
            $out[] = ['id' => (int) $r['id'], 'amount' => (int) $r['owed'], 'paid' => 0, 'late_fee' => 0, 'status' => 'open', 'due_at' => $r['due_at']];
        }
        return $out;
    }

    private static function describe(array $r): string
    {
        $map = [
            'charge' => __('Invoice', 'hulo-business-credit'), 'payment' => __('Payment', 'hulo-business-credit'),
            'credit_note' => __('Credit note', 'hulo-business-credit'), 'write_off' => __('Write-off', 'hulo-business-credit'),
            'fee' => __('Fee', 'hulo-business-credit'), 'adjustment' => __('Adjustment', 'hulo-business-credit'), 'refund' => __('Refund', 'hulo-business-credit'),
        ];
        $label = $map[$r['kind']] ?? $r['kind'];
        $s = $label;
        if ($r['kind'] === 'payment' && !empty($r['method'])) {
            $s .= ' (' . Settlements::methodLabel((string) $r['method']) . ')';
        }
        if (!empty($r['purchase_order']) && $r['kind'] === 'charge') {
            $s .= ' · PO ' . $r['purchase_order'];
        }
        // A note that only repeats what the line already says is left out: "Invoice raised" on an invoice, the default "Refund" on a refund.
        $note = trim((string) ($r['note'] ?? ''));
        if ($note !== '' && strcasecmp($note, $label) !== 0 && !($r['kind'] === 'charge' && $note === __('Invoice raised', 'hulo-business-credit'))) {
            $s .= ' — ' . $note;
        }
        return $s;
    }

    /** The statement as an HTML fragment (admin, My Account, printable page). */
    public static function html(array $st): string
    {
        $a = $st['account'];
        $cur = $st['currency'];
        $c = Util::customer($a['customer_id']);
        $cfg = Settings::get();
        ob_start();
        ?>
<div class="hulo-bc-statement">
  <h2><?php
    /* translators: %s: company name */
    echo esc_html(sprintf(__('Statement of account — %s', 'hulo-business-credit'), $a['company_name'] ?: $c['name'])); ?></h2>
  <p><?php echo esc_html($cfg['business_name']); ?> · <?php echo esc_html(Repo::ref($a)); ?> · <?php echo esc_html(Util::date($st['from']) . ' – ' . Util::date($st['to'])); ?></p>
  <?php if ($st['clamped']) : ?><p><em><?php esc_html_e('The period was cut back to 400 days.', 'hulo-business-credit'); ?></em></p><?php endif; ?>
  <table class="widefat striped shop_table">
    <thead><tr><th><?php esc_html_e('Date', 'hulo-business-credit'); ?></th><th><?php esc_html_e('Reference', 'hulo-business-credit'); ?></th><th><?php esc_html_e('Description', 'hulo-business-credit'); ?></th><th class="hulo-bc-num"><?php esc_html_e('Debit', 'hulo-business-credit'); ?></th><th class="hulo-bc-num"><?php esc_html_e('Credit', 'hulo-business-credit'); ?></th><th class="hulo-bc-num"><?php esc_html_e('Balance', 'hulo-business-credit'); ?></th></tr></thead>
    <tbody>
      <tr><td><?php echo esc_html(Util::date($st['from'])); ?></td><td></td><td><?php esc_html_e('Opening balance', 'hulo-business-credit'); ?></td><td></td><td></td><td class="hulo-bc-num"><?php echo wp_kses_post(Money::html($st['opening'], $cur)); ?></td></tr>
      <?php foreach ($st['lines'] as $l) : ?>
      <tr><td><?php echo esc_html(Util::date($l['date'])); ?></td><td><?php echo esc_html((string) $l['reference']); ?></td><td><?php echo esc_html($l['description']); ?></td>
        <td class="hulo-bc-num"><?php echo $l['debit'] ? wp_kses_post(Money::html($l['debit'], $cur)) : ''; ?></td>
        <td class="hulo-bc-num"><?php echo $l['credit'] ? wp_kses_post(Money::html($l['credit'], $cur)) : ''; ?></td>
        <td class="hulo-bc-num"><?php echo wp_kses_post(Money::html($l['balance'], $cur)); ?></td></tr>
      <?php endforeach; ?>
      <tr><td><?php echo esc_html(Util::date($st['to'])); ?></td><td></td><td><strong><?php esc_html_e('Closing balance', 'hulo-business-credit'); ?></strong></td><td class="hulo-bc-num"><?php echo wp_kses_post(Money::html($st['totals']['debit'], $cur)); ?></td><td class="hulo-bc-num"><?php echo wp_kses_post(Money::html($st['totals']['credit'], $cur)); ?></td><td class="hulo-bc-num"><strong><?php echo wp_kses_post(Money::html($st['closing'], $cur)); ?></strong></td></tr>
    </tbody>
  </table>
  <h3><?php
    /* translators: %s: date */
    echo esc_html(sprintf(__('Aging of open invoices at %s', 'hulo-business-credit'), Util::date($st['aging_at'] ?? $st['to']))); ?></h3>
  <?php echo wp_kses(self::agingTable($st['aging'], $cur), Util::formHtml()); ?>
  <?php if ($cfg['remittance_text']) : ?><p><?php echo nl2br(esc_html($cfg['remittance_text'])); ?></p><?php endif; ?>
</div>
        <?php
        return (string) ob_get_clean();
    }

    public static function agingTable(array $ag, ?string $cur = null): string
    {
        $labels = ['current' => __('Not yet due', 'hulo-business-credit'), 'd1_30' => __('1–30 days', 'hulo-business-credit'), 'd31_60' => __('31–60 days', 'hulo-business-credit'), 'd61_90' => __('61–90 days', 'hulo-business-credit'), 'd90plus' => __('Over 90 days', 'hulo-business-credit')];
        $h = '<table class="widefat shop_table hulo-bc-aging"><tr>';
        foreach ($labels as $k => $l) {
            $h .= '<th>' . esc_html($l) . '</th>';
        }
        $h .= '</tr><tr>';
        foreach ($labels as $k => $l) {
            $h .= '<td>' . wp_kses_post(Money::html((int) $ag[$k], $cur)) . '</td>';
        }
        return $h . '</tr></table>';
    }

    /** Overview figures for the admin dashboard, aggregated in SQL. */
    public static function dashboard(?int $now = null): array
    {
        global $wpdb;
        $now ??= time();
        $ta = Util::table('account');
        $ti = Util::table('invoice');
        $ts = Util::table('settlement');
        $g = (int) Settings::get()['grace_days'];
        $byStatus = [];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        foreach (Repo::normAll($wpdb->get_results($wpdb->prepare('SELECT status, COUNT(*) AS n FROM %i GROUP BY status', $ta), ARRAY_A)) as $r) {
            $byStatus[$r['status']] = (int) $r['n'];
        }
        $nowSql = Util::sql($now);
        $in7 = Util::sql($now + 7 * Util::DAY);
        $d1 = Util::sql($now - Util::DAY + 1);
        $d31 = Util::sql($now - 31 * Util::DAY);
        $d61 = Util::sql($now - 61 * Util::DAY);
        $d91 = Util::sql($now - 91 * Util::DAY);
        // b = every open invoice with its balance and whether it is late (marked overdue, or past due + grace).
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $agg = Repo::norm($wpdb->get_row($wpdb->prepare(
            "SELECT COALESCE(SUM(b.bal),0) AS exposure, COUNT(*) AS open_count,
                COALESCE(SUM(CASE WHEN b.late = 1 THEN b.bal ELSE 0 END),0) AS overdue,
                COALESCE(SUM(CASE WHEN b.late = 1 THEN 1 ELSE 0 END),0) AS overdue_count,
                COALESCE(SUM(CASE WHEN b.late = 0 AND b.due_at >= %s AND b.due_at <= %s THEN b.bal ELSE 0 END),0) AS due7,
                COALESCE(SUM(CASE WHEN b.late = 0 AND b.due_at >= %s AND b.due_at <= %s THEN 1 ELSE 0 END),0) AS due7_count,
                COALESCE(SUM(CASE WHEN b.due_at >= %s THEN b.bal ELSE 0 END),0) AS a_current,
                COALESCE(SUM(CASE WHEN b.due_at < %s AND b.due_at >= %s THEN b.bal ELSE 0 END),0) AS a_30,
                COALESCE(SUM(CASE WHEN b.due_at < %s AND b.due_at >= %s THEN b.bal ELSE 0 END),0) AS a_60,
                COALESCE(SUM(CASE WHEN b.due_at < %s AND b.due_at >= %s THEN b.bal ELSE 0 END),0) AS a_90,
                COALESCE(SUM(CASE WHEN b.due_at < %s THEN b.bal ELSE 0 END),0) AS a_90p
            FROM (
                SELECT GREATEST(i.amount + i.late_fee - i.paid, 0) AS bal, i.due_at,
                    CASE WHEN i.status = 'overdue' OR DATE_ADD(i.due_at, INTERVAL (CASE WHEN a.grace_days > 0 THEN a.grace_days ELSE %d END) DAY) < %s THEN 1 ELSE 0 END AS late
                FROM %i i JOIN %i a ON a.id = i.account_id
                WHERE i.status IN ('open','part_paid','overdue') AND i.amount + i.late_fee - i.paid > 0
            ) b",
            $nowSql, $in7, $nowSql, $in7, $d1, $d1, $d31, $d31, $d61, $d61, $d91, $d91, $g, $nowSql, $ti, $ta
        ), ARRAY_A)) ?: [];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $top = Repo::normAll($wpdb->get_results($wpdb->prepare(
            "SELECT a.id, a.customer_id, a.company_name, a.credit_limit, SUM(GREATEST(i.amount + i.late_fee - i.paid, 0)) AS exposure
            FROM %i i JOIN %i a ON a.id = i.account_id
            WHERE i.status IN ('open','part_paid','overdue') GROUP BY a.id ORDER BY exposure DESC LIMIT 10",
            $ti, $ta
        ), ARRAY_A));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
        $reviews = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status <> 'closed' AND review_at IS NOT NULL AND review_at <= %s", $ta, $nowSql));
        return [
            'accounts_by_status' => $byStatus,
            'total_accounts' => array_sum($byStatus),
            'exposure' => (int) ($agg['exposure'] ?? 0),
            'overdue' => (int) ($agg['overdue'] ?? 0),
            'open_invoices' => (int) ($agg['open_count'] ?? 0),
            'overdue_invoices' => (int) ($agg['overdue_count'] ?? 0),
            'due_in7' => ['count' => (int) ($agg['due7_count'] ?? 0), 'amount' => (int) ($agg['due7'] ?? 0)],
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
            'credit_held' => (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(unallocated),0) FROM %i WHERE status = 'completed'", $ts)),
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
            'pending_applications' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status = 'pending'", Util::table('application'))),
            'reviews_due' => $reviews,
            'aging' => ['current' => (int) ($agg['a_current'] ?? 0), 'd1_30' => (int) ($agg['a_30'] ?? 0), 'd31_60' => (int) ($agg['a_60'] ?? 0), 'd61_90' => (int) ($agg['a_90'] ?? 0), 'd90plus' => (int) ($agg['a_90p'] ?? 0)],
            'top' => $top,
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; prepared with placeholders
            'collected_30d' => (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(amount),0) FROM %i WHERE status IN ('completed','refunded') AND method NOT IN ('credit_note','write_off') AND received_at >= %s", $ts, Util::sql($now - 30 * Util::DAY))),
        ];
    }
}
