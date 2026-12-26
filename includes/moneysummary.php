<?php
declare(strict_types=1);

/**
 * MoneySummary — the dashboard's money figures, with ONE meaning each
 * (Oct 2026 redesign, owner brief: "distinguish collections, revenue,
 * outstanding balances and profit; label missing data, never invent").
 *
 * Every definition here is the one admin/accounting.php already uses, with
 * the same SQL shape, so the Dashboard and Accounting can never disagree:
 *
 *   collected     money actually in: confirmed/completed bookings whose
 *                 confirmation falls in the window, EXCEPT cash-on-delivery
 *                 still marked cod_pending. NPR converted at npr_per_inr.
 *   collectedCash / collectedOnline  the same money split by the booking's
 *                 LATEST payment method, accounting.php's rule: cash or a
 *                 settled cod = cash in a drawer; every other method (UPI,
 *                 eSewa, bank, wallet, gateway, none recorded) = online.
 *                 collectedCash + collectedOnline == collected, always
 *                 (15 Oct 2026, owner: "cash vs online on the dashboard").
 *   confirmedFare revenue: the fare of every confirmed/completed booking in
 *                 the window, collected or not (= collected + codPending).
 *   codPending    confirmed fares whose cash is still to be collected.
 *   agentCash     ticket cash sellers (agents, counters, office staff) hold for
 *                 the company right now (live agent_ledger 'cash' balance).
 *   codOutstanding  every cash-on-boarding fare not yet collected, live — the
 *                 same query as admin/payments.php's COD tab.
 *   commission    commission accrued to agents in the window, net of voids
 *                 (agent_ledger, the single ledger source).
 *   expenses      recorded trip_expenses in the window + how many rows.
 *
 * Profit is deliberately NOT computed here: it needs recorded expenses and
 * salaries, and Accounting owns that formula ("Net after expenses &
 * salaries"). The dashboard says "Not available" when no expense is
 * recorded for the window and links to Accounting otherwise.
 */
final class MoneySummary
{
    /** @return array{codOutstanding: float, codOutstandingCount: int, collected: float, collectedCount: int, collectedCash: float, collectedCashCount: int, collectedOnline: float, collectedOnlineCount: int, confirmedFare: float, confirmedCount: int, codPending: float, codCount: int, agentCash: float, commission: float, expenses: float, expenseRows: int, peg: float} */
    public static function window(string $from, string $to): array
    {
        $peg = Settings::getFloat('npr_per_inr', (float) NPR_PER_INR);
        if ($peg <= 0) {
            $peg = (float) NPR_PER_INR;
        }
        $t1  = addDaysISO($to, 1);
        $out = [
            'collected' => 0.0, 'collectedCount' => 0, 'confirmedFare' => 0.0, 'confirmedCount' => 0,
            'collectedCash' => 0.0, 'collectedCashCount' => 0, 'collectedOnline' => 0.0, 'collectedOnlineCount' => 0,
            'codPending' => 0.0, 'codCount' => 0, 'agentCash' => 0.0, 'commission' => 0.0,
            'expenses' => 0.0, 'expenseRows' => 0, 'peg' => $peg,
            'codOutstanding' => 0.0, 'codOutstandingCount' => 0,
        ];
        try {
            foreach (Database::fetchAll(
                "SELECT (b.total_amount - COALESCE((SELECT SUM(pv.amount) FROM payments pv WHERE pv.booking_id = b.id AND pv.status = 'verified'), 0)) AS total_amount, b.currency   /* adv1: less an advance already in */
                   FROM bookings b
                   JOIN payments p ON p.booking_id = b.id
                        AND p.id = (SELECT MAX(p2.id) FROM payments p2 WHERE p2.booking_id = b.id)
                  WHERE b.is_cod = 1 AND p.status = 'cod_pending'
                    AND b.status NOT IN ('cancelled','rejected')"
            ) as $r) {
                $out['codOutstandingCount']++;
                $out['codOutstanding'] += strtoupper((string) $r['currency']) === 'NPR' ? (float) $r['total_amount'] / $peg : (float) $r['total_amount'];
            }
        } catch (Throwable $e) { /* payments absent */ }

        try {
            require_once __DIR__ . '/advancepay.php';
            $rows = Database::fetchAll(
                "SELECT b.total_amount, b.currency,
                        (SELECT p2.status FROM payments p2 WHERE p2.booking_id = b.id ORDER BY p2.id DESC LIMIT 1) AS pay_status,
                        (SELECT " . AdvancePay::methodSql('p2') . " FROM payments p2 WHERE p2.booking_id = b.id ORDER BY p2.id DESC LIMIT 1) AS pay_method,
                        (SELECT COALESCE(SUM(pv.amount), 0) FROM payments pv WHERE pv.booking_id = b.id AND pv.status = 'verified') AS paid_in,
                        " . AdvancePay::onlineInSql('b') . " AS online_in" . (AdvancePay::ready() ? ', b.advance_amount AS adv_amt' : ', 0 AS adv_amt') . "
                   FROM bookings b
                  WHERE b.status IN ('confirmed','completed')
                    AND b.confirmed_at >= :f AND b.confirmed_at < :t1",
                ['f' => $from, 't1' => $t1]
            );
            foreach ($rows as $r) {
                $amt = strtoupper((string) $r['currency']) === 'NPR' ? (float) $r['total_amount'] / $peg : (float) $r['total_amount'];
                $out['confirmedCount']++;
                $out['confirmedFare'] += $amt;
                if ((string) ($r['pay_status'] ?? '') === 'cod_pending') {
                    /* adv1 (20 Dec 2026): an advance already paid online is money in; only the rest is to collect */
                    $paidIn = min($amt, strtoupper((string) $r['currency']) === 'NPR' ? (float) $r['paid_in'] / $peg : (float) $r['paid_in']);
                    $out['codCount']++;
                    $out['codPending'] += $amt - $paidIn;
                    if ($paidIn > 0) {
                        /* app1226: a desk may have taken the advance in cash */
                        $onIn = min($paidIn, strtoupper((string) $r['currency']) === 'NPR' ? (float) ($r['online_in'] ?? 0) / $peg : (float) ($r['online_in'] ?? 0));
                        $out['collected'] += $paidIn;
                        $out['collectedOnline'] += $onIn;
                        $out['collectedCash'] += $paidIn - $onIn;
                    }
                    continue;
                }
                $out['collectedCount']++;
                $out['collected'] += $amt;
                // a settled COD is cash in the drawer (accounting.php's rule)
                if (in_array(strtolower((string) ($r['pay_method'] ?? '')), ['cash', 'cod'], true)) {
                    /* adv1 review: a settled advance booking's advance came in online, only the rest in cash */
                    $onIn = min($amt, strtoupper((string) $r['currency']) === 'NPR' ? (float) ($r['online_in'] ?? 0) / $peg : (float) ($r['online_in'] ?? 0));
                    $out['collectedCashCount']++;
                    $out['collectedCash'] += $amt - $onIn;
                    $out['collectedOnline'] += $onIn;
                } else {
                    /* app1226: the balance came in online, the desk's advance may have been cash */
                    $cashIn = (float) ($r['online_in'] ?? 0) > 0 || (float) ($r['adv_amt'] ?? 0) > 0
                        ? max(0.0, $amt - min($amt, strtoupper((string) $r['currency']) === 'NPR' ? (float) $r['online_in'] / $peg : (float) $r['online_in'])) : 0.0;
                    $out['collectedOnlineCount']++;
                    $out['collectedOnline'] += $amt - $cashIn;
                    $out['collectedCash'] += $cashIn;
                }
            }
        } catch (Throwable $e) {
            // leave zeros — the page still renders
        }

        try {
            $out['commission'] = (float) Database::scalar(
                "SELECT COALESCE(SUM(amount), 0) FROM agent_ledger
                  WHERE account = 'commission' AND entry_type IN ('commission', 'commission_void')
                    AND created_at >= :f AND created_at < :t1",
                ['f' => $from, 't1' => $t1],
                0
            );
        } catch (Throwable $e) { /* ledger absent */ }

        try {
            $out['agentCash'] = (float) Database::scalar(
                "SELECT COALESCE(SUM(bal), 0) FROM (
                    SELECT SUM(amount) bal FROM agent_ledger WHERE account = 'cash' GROUP BY agent_admin_id HAVING bal > 0.5
                 ) t",
                [],
                0
            );
        } catch (Throwable $e) { /* ledger absent */ }

        try {
            $ex = Database::fetch(
                'SELECT COUNT(*) c, COALESCE(SUM(total), 0) amt FROM trip_expenses WHERE expense_date BETWEEN :f AND :t',
                ['f' => $from, 't' => $to]
            );
            $out['expenseRows'] = (int) ($ex['c'] ?? 0);
            $out['expenses']    = (float) ($ex['amt'] ?? 0);
        } catch (Throwable $e) { /* table absent */ }

        return $out;
    }
}
