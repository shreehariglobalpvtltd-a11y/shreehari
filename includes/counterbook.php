<?php
/**
 * includes/counterbook.php — the counter-wise DAY BOOK (19 Nov 2026, WA-6).
 *
 * Owner: "counter wise hisab - kati ticket, kati yatri, nagad kati, online
 * kati - office ko WhatsApp ma aaos". admin/counters.php already answered this
 * for the screen, inline. The same five queries are COPIED here (not moved:
 * that page belongs to another change) so the office WhatsApp report, the day
 * close card and the tests read one rule:
 *
 *   sold     - confirmed/completed bookings by confirmed_at, per desk: the code
 *              frozen on the sale, else the seller's desk today
 *   taken    - VERIFIED payments by verified_at, per desk of the person who
 *              verified (whose drawer), else the selling desk; cash + cod = नगद,
 *              everything else = अनलाइन; NPR physically taken (local_amount);
 *              cashLocal = the DRAWER in the line's money (cash + cod only:
 *              local_amount, else amount x payments.fx_rate, else x desk rate)
 *   refund   - processed refunds by cancelled_at (display only: refunds stay
 *              a manual act of the owner)
 *   pending  - COD tickets still to collect (latest payment cod_pending)
 *   + pax        - passengers on the sold bookings
 *   + commission - agent_ledger commission + commission_void in the window
 *   + discount   - ops2 (owner 30 Nov): every discount on the sold bookings, the
 *                  Ticket::discountTotal() rule (coupon/desk + group + return +
 *                  member tier, each never below 0). Shown for information only.
 *   + cod        - ops2 (owner 30 Nov): the pay-at-boarding cash collected
 *                  (verified method 'cod' in the window). Already INSIDE cash -
 *                  never add it to cash a second time.
 *
 * KEY: the desk code; a sale with no desk but a seller is the SELLER's own
 * line 'AG:<admin id>' (an agent or a clerk with no desk is not "online");
 * '' = a true online sale. net = cash + online - commission - refunds.
 *
 * Read-only. Never writes a booking, a payment or a ledger row.
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class CounterBook
{
    /**
     * app1226 (owner 26 Dec 2026: "5 ota office ko UPI box"): the one rule for WHOSE money it is.
     *   - a sale belongs to the desk frozen on it, else the desk of the person who CUT it (never the desk of an agent it was
     *     only credited to); the line without a desk is that person's own.
     *   - CASH belongs to the drawer it went into: the desk of the person who took it, else the selling desk. The person who
     *     sold it took it at the desk frozen on the ticket - moving a clerk to another office does not move old cash.
     *   - UPI / bank / eSewa never enters a drawer: it is the selling desk's, whoever in the office pressed Verify.
     *   - a boarding balance settled as "online" is stored as 'cod' but is bank money (cod_holder), so it reads as UPI.
     *
     * @return array{code:string,taken:string,seller:string,join:string,cash:string,method:string}
     */
    private static function exprs(): array
    {
        require_once __DIR__ . '/advancepay.php';
        $by     = CounterDesk::hasColumn('bookings', 'booked_by_admin_id');
        $seller = $by ? 'COALESCE(NULLIF(b.booked_by_admin_id, 0), b.sold_by_admin_id, 0)' : 'COALESCE(b.sold_by_admin_id, 0)';
        $stamp  = CounterDesk::stampColumn() ? "NULLIF(b.counter_code,''), " : '';
        $code   = 'COALESCE(' . $stamp . "NULLIF(ap.counter_code,''), '')";
        $cash   = 'NOT ' . AdvancePay::onlineSql('p');
        $taken  = "CASE WHEN $cash" . ($stamp !== '' ? " AND NOT (COALESCE(b.counter_code,'') <> '' AND p.verified_by <=> NULLIF($seller, 0))" : '')
                . " THEN COALESCE(NULLIF(apv.counter_code,''), $code) ELSE $code END";
        return ['code' => $code, 'taken' => $taken, 'seller' => $seller,
            'join' => "LEFT JOIN admin_profiles ap ON ap.admin_id = $seller", 'cash' => $cash, 'method' => AdvancePay::methodSql('p')];
    }

    /** The offices the box always shows, even at zero (setting office_box_desks). @return list<string> */
    public static function boxDesks(): array
    {
        $out = [];
        foreach (explode(',', Settings::getString('office_box_desks', 'MSA,AMD,SRT,RJT,NPJ')) as $c) {
            $c = strtoupper(trim($c));
            if ($c !== '' && CounterDesk::get($c) !== null) { $out[] = $c; }
        }
        return $out;
    }

    /** SQL: which part of an office's box one verified payment is. */
    private static function bucketSql(string $cash): string
    {
        $icici = "(p.utr_number LIKE 'ICICI-%' OR p.match_hint = 'icici_paid')";
        $card  = CounterDesk::hasColumn('pay_intents', 'kind')
            ? "WHEN $icici AND EXISTS (SELECT 1 FROM pay_intents pi WHERE pi.booking_id = p.booking_id AND pi.kind = 'sale' AND pi.state = 'paid') THEN 'card' " : '';
        return "CASE WHEN $cash THEN 'cash' $card WHEN $icici THEN 'icici' WHEN p.method = 'esewa' THEN 'esewa'
                     WHEN COALESCE(p.utr_number, '') <> '' THEN 'direct' ELSE 'noref' END";
    }

    /**
     * Every office's box for [$from, $to]: what came in by the company UPI (ICICI), card, UPI with / without a reference,
     * eSewa and cash. Same rows and same totals as range() - the parts of 'online' and 'cash', never another count.
     * $onlySeller = one person's own sales (an agent sees no colleague).
     *
     * @return array{from:string,to:string,rows:array<string,array<string,mixed>>,totals:array<string,float|int>,ok:bool}
     */
    public static function box(string $from, string $to, ?int $onlySeller = null): array
    {
        $book = self::range($from, $to);
        $from = $book['from'];
        $to   = $book['to'];
        $w    = ['f' => $from, 't1' => addDaysISO($to, 1)];
        $x    = self::exprs();
        $mine = '';
        if ($onlySeller !== null) { $mine = " AND {$x['seller']} = :me"; $w['me'] = $onlySeller; }
        $parts = ['icici', 'card', 'direct', 'esewa', 'noref', 'cash'];
        $zero  = array_fill_keys($parts, 0.0) + ['n' => 0, 'advance' => 0.0, 'local' => 0.0, 'total' => 0.0, 'upi' => 0.0, 'wait' => 0.0, 'waitN' => 0, 'pending' => 0.0, 'pendingN' => 0, 'tickets' => 0];
        $local = CounterDesk::hasColumn('payments', 'local_amount')
            ? "SUM(CASE WHEN p.local_currency = 'NPR' AND COALESCE(p.local_amount, 0) > 0 THEN p.local_amount ELSE 0 END) AS loc,
               SUM(CASE WHEN p.local_currency = 'NPR' AND COALESCE(p.local_amount, 0) > 0 THEN 0 ELSE p.amount END) AS bare" : '0 AS loc, SUM(p.amount) AS bare';
        $adv   = AdvancePay::ready() ? "SUM(CASE WHEN b.advance_amount > 0 AND p.method <> 'cod' THEN p.amount ELSE 0 END)" : '0';
        $rows  = [];
        $keyOf = static fn(array $r): string => (string) $r['code'] !== '' ? (string) $r['code'] : ((int) $r['seller'] > 0 ? 'AG:' . (int) $r['seller'] : '');
        $meta  = static function (string $k) use ($book): array {
            if (isset($book['rows'][$k])) { return array_intersect_key($book['rows'][$k], ['label' => 1, 'kind' => 1, 'currency' => 1, 'rate' => 1, 'adminId' => 1, 'role' => 1]); }
            if ($k === '') { return ['label' => 'अनलाइन · Online', 'kind' => 'online', 'currency' => 'INR', 'rate' => 1.0]; }
            if (str_starts_with($k, 'AG:')) {
                $id = (int) substr($k, 3);
                return ['label' => (string) Database::scalar("SELECT COALESCE(NULLIF(full_name,''), username) FROM admins WHERE id = :i", ['i' => $id], $k), 'kind' => 'seller', 'currency' => 'INR', 'rate' => 1.0, 'adminId' => $id];
            }
            return ['label' => (string) (CounterDesk::get($k)['name'] ?? $k), 'kind' => 'desk', 'currency' => CounterDesk::currency($k), 'rate' => CounterDesk::rate($k)];
        };
        $row = static function (string $k) use (&$rows, $zero, $meta): void { if (!isset($rows[$k])) { $rows[$k] = ['key' => $k] + $zero + $meta($k); } };
        if ($onlySeller === null) { foreach (self::boxDesks() as $c) { $row($c); } }

        foreach (Database::fetchAll(
            "SELECT {$x['taken']} AS code, {$x['seller']} AS seller, " . self::bucketSql($x['cash']) . " AS part,
                    COUNT(*) AS n, SUM(p.amount) AS amt, $adv AS adv, $local
               FROM payments p JOIN bookings b ON b.id = p.booking_id
               {$x['join']}
               LEFT JOIN admin_profiles apv ON apv.admin_id = p.verified_by
              WHERE p.status = 'verified' AND p.verified_at >= :f AND p.verified_at < :t1" . $mine . '
              GROUP BY code, seller, part', $w) as $r) {
            $k = $keyOf($r);
            $row($k);
            $rows[$k][(string) $r['part']] += (float) $r['amt'];
            $rows[$k]['n']       += (int) $r['n'];
            $rows[$k]['advance'] += (float) $r['adv'];
            $rows[$k]['local']   += (float) $r['loc'] + (float) $r['bare'] * (float) $rows[$k]['rate'];
        }
        /* told us they paid, the office has not checked yet: whenever it was sent, not only today's */
        $wm = $onlySeller !== null ? ['me' => $onlySeller] : [];
        foreach (Database::fetchAll(
            "SELECT {$x['code']} AS code, {$x['seller']} AS seller, COUNT(*) AS n, SUM(p.amount) AS amt
               FROM payments p JOIN bookings b ON b.id = p.booking_id {$x['join']}
              WHERE p.status = 'pending' AND b.status = 'pending' AND COALESCE(p.utr_number, '') <> ''" . $mine . '
              GROUP BY code, seller', $wm) as $r) {
            $k = $keyOf($r);
            $row($k);
            $rows[$k]['wait']  += (float) $r['amt'];
            $rows[$k]['waitN'] += (int) $r['n'];
        }
        foreach (Database::fetchAll(
            "SELECT {$x['code']} AS code, {$x['seller']} AS seller, COUNT(*) AS n,
                    SUM(CASE WHEN (SELECT p2.status FROM payments p2 WHERE p2.booking_id = b.id ORDER BY p2.id DESC LIMIT 1) = 'cod_pending' THEN 1 ELSE 0 END) AS dn,
                    SUM(CASE WHEN (SELECT p2.status FROM payments p2 WHERE p2.booking_id = b.id ORDER BY p2.id DESC LIMIT 1) = 'cod_pending' THEN " . AdvancePay::dueSql('b') . " ELSE 0 END) AS due
               FROM bookings b {$x['join']}
              WHERE b.status IN ('confirmed','completed') AND b.confirmed_at >= :f AND b.confirmed_at < :t1" . $mine . '
              GROUP BY code, seller', $w) as $r) {
            $k = $keyOf($r);
            $row($k);
            $rows[$k]['tickets']  += (int) $r['n'];
            $rows[$k]['pending']  += (float) $r['due'];
            $rows[$k]['pendingN'] += (int) $r['dn'];
        }

        $order = array_flip(array_merge(self::boxDesks(), array_diff(array_keys(CounterDesk::all()), self::boxDesks())));
        uksort($rows, static function ($a, $b) use ($order): int {
            $g = static fn(string $k): int => $k === '' ? 2 : (str_starts_with($k, 'AG:') ? 1 : 0);
            return $g((string) $a) <=> $g((string) $b) ?: ($order[$a] ?? 999) <=> ($order[$b] ?? 999) ?: strcmp((string) $a, (string) $b);
        });
        $tot = $zero;
        foreach ($rows as &$r) {
            $r['upi']   = round($r['icici'] + $r['card'] + $r['direct'] + $r['esewa'] + $r['noref'], 2);
            $r['total'] = round($r['upi'] + $r['cash'], 2);
            foreach ($zero as $f => $_) { $r[$f] = is_int($zero[$f]) ? $r[$f] : round($r[$f], 2); $tot[$f] += $r[$f]; }
        }
        unset($r);
        $ok = $onlySeller !== null || (abs($tot['cash'] - $book['totals']['cash']) < 0.01 && abs($tot['upi'] - $book['totals']['online']) < 0.01);
        return ['from' => $from, 'to' => $to, 'rows' => $rows, 'totals' => $tot, 'ok' => $ok];
    }

    /**
     * The payments behind one line of box(), newest first.
     *
     * @return list<array<string,mixed>>
     */
    public static function boxLines(string $from, string $to, string $key, ?int $onlySeller = null, int $limit = 200): array
    {
        if (!Security::isValidDate($from) || !Security::isValidDate($to)) { return []; }
        $x = self::exprs();
        $w = ['f' => $from, 't1' => addDaysISO($to, 1)];
        if (str_starts_with($key, 'AG:')) { $where = "{$x['taken']} = '' AND {$x['seller']} = :k"; $w['k'] = (int) substr($key, 3); }
        elseif ($key === '') { $where = "{$x['taken']} = '' AND {$x['seller']} = 0"; }
        else { $where = "{$x['taken']} = :k"; $w['k'] = $key; }
        if ($onlySeller !== null) { $where .= " AND {$x['seller']} = :me"; $w['me'] = $onlySeller; }
        return Database::fetchAll(
            'SELECT p.id, p.amount, p.utr_number, p.verified_at, ' . (CounterDesk::hasColumn('payments', 'local_amount') ? 'p.local_currency, p.local_amount' : "'' AS local_currency, 0 AS local_amount") . ",
                    b.id AS booking_id, b.pnr, " . (AdvancePay::ready() ? 'b.advance_amount' : '0 AS advance_amount') . ", p.method, " . self::bucketSql($x['cash']) . " AS part,
                    COALESCE(NULLIF(s.full_name,''), s.username, '') AS seller,
                    (SELECT bp.full_name FROM booking_passengers bp WHERE bp.booking_id = b.id ORDER BY bp.is_primary DESC, bp.id LIMIT 1) AS pax
               FROM payments p JOIN bookings b ON b.id = p.booking_id
               {$x['join']}
               LEFT JOIN admin_profiles apv ON apv.admin_id = p.verified_by
               LEFT JOIN admins s ON s.id = {$x['seller']}
              WHERE p.status = 'verified' AND p.verified_at >= :f AND p.verified_at < :t1 AND $where
              ORDER BY p.verified_at DESC, p.id DESC LIMIT " . max(1, min(500, $limit)), $w);
    }

    /** @return array{from:string,to:string,rows:array<string,array<string,mixed>>,totals:array<string,float|int>} */
    public static function day(string $day): array
    {
        return self::range($day, $day);
    }

    /**
     * The book for [$from, $to] (Y-m-d, inclusive, IST app clock).
     *
     * @return array{from:string,to:string,rows:array<string,array<string,mixed>>,totals:array<string,float|int>}
     */
    public static function range(string $from, string $to): array
    {
        if (!Security::isValidDate($from)) { $from = todayISO(); }
        if (!Security::isValidDate($to))   { $to = $from; }
        if ($from > $to) { [$from, $to] = [$to, $from]; }
        $t1 = addDaysISO($to, 1);
        $w  = ['f' => $from, 't1' => $t1];

        $hasStamp = CounterDesk::stampColumn();
        $hasFx    = CounterDesk::hasColumn('bookings', 'fx_total');
        $hasLocal = CounterDesk::hasColumn('payments', 'local_amount');
        /* ops2 (owner 30 Nov): the discount on the sold bookings, from the columns this database has */
        $discParts = [];
        foreach (['coupon_discount', 'group_discount', 'return_discount', 'tier_discount'] as $dc) {
            if (CounterDesk::hasColumn('bookings', $dc)) {
                $discParts[] = 'GREATEST(COALESCE(b.' . $dc . ', 0), 0)';
            }
        }
        $discExpr = $discParts !== [] ? 'COALESCE(SUM(' . implode(' + ', $discParts) . '), 0)' : '0';

        /* the same expressions as admin/counters.php:143-153 */
        ['code' => $codeExpr, 'taken' => $takenExpr, 'seller' => $sellerExpr, 'join' => $sellJoin, 'cash' => $cashSql, 'method' => $methodSql] = self::exprs();
        /* no desk: the seller's own line, never mixed into "online" */
        $keyOf = static fn(string $code, int $seller): string => $code !== '' ? $code : ($seller > 0 ? 'AG:' . $seller : '');

        $rows = [];
        $row  = static function (string $key) use (&$rows): void {
            if (!isset($rows[$key])) {
                $rows[$key] = ['key' => $key, 'tickets' => 0, 'seats' => 0, 'pax' => 0, 'inr' => 0.0, 'npr' => 0.0,
                    'cash' => 0.0, 'online' => 0.0, 'takenNpr' => 0.0, 'pending' => 0.0, 'pendingN' => 0,
                    'refund' => 0.0, 'commission' => 0.0, 'stamped' => 0,
                    'cashNprKnown' => 0.0, 'cashInrBare' => 0.0, 'cashLocal' => 0.0,
                    'discount' => 0.0, 'cod' => 0.0];   // ops2 (owner 30 Nov)
            }
        };

        foreach (Database::fetchAll(
            "SELECT $codeExpr AS code, $sellerExpr AS seller,
                    COUNT(*) AS tickets,
                    COALESCE(SUM((SELECT COUNT(*) FROM booking_seats bs WHERE bs.booking_id = b.id)), 0) AS seats,
                    COALESCE(SUM((SELECT COUNT(*) FROM booking_passengers bp WHERE bp.booking_id = b.id)), 0) AS pax,
                    COALESCE(SUM(b.total_amount), 0) AS inr, $discExpr AS discount" .
                    ($hasFx ? ", COALESCE(SUM(CASE WHEN b.fx_currency = 'NPR' THEN b.fx_total ELSE 0 END), 0) AS npr" : ', 0 AS npr') .
                    ($hasStamp ? ", SUM(CASE WHEN COALESCE(b.counter_code,'') <> '' THEN 1 ELSE 0 END) AS stamped" : ', 0 AS stamped') . "
               FROM bookings b
               $sellJoin
              WHERE b.status IN ('confirmed','completed')
                AND b.confirmed_at >= :f AND b.confirmed_at < :t1
              GROUP BY code, seller", $w) as $r) {
            $k = $keyOf((string) $r['code'], (int) $r['seller']);
            $row($k);
            $rows[$k]['tickets'] += (int) $r['tickets'];
            $rows[$k]['seats']   += (int) $r['seats'];
            $rows[$k]['pax']     += (int) $r['pax'];
            $rows[$k]['inr']     += (float) $r['inr'];
            $rows[$k]['npr']     += (float) $r['npr'];
            $rows[$k]['stamped'] += (int) $r['stamped'];
            $rows[$k]['discount'] += (float) $r['discount'];   // ops2 (owner 30 Nov)
        }

        /* The DRAWER in the desk's own money, cash / cod only and payment by
           payment (review fix, 19 Nov 2026): the NPR physically taken where it
           was stamped (payments.local_amount), else the rupee x the rate frozen
           on that payment, else (bare) x the desk's rate - applied below once
           the line's desk is known. takenNpr above stays "every NPR stamped",
           for display only; the day close reads cashLocal. */
        $hasPFx = $hasLocal && CounterDesk::hasColumn('payments', 'fx_rate');
        $stampedNpr = "(COALESCE(p.local_currency, '') = 'NPR' AND COALESCE(p.local_amount, 0) > 0)";   // never NULL: NOT stays a real NOT
        $drawerCols = $hasLocal
            ? ", COALESCE(SUM(CASE WHEN $stampedNpr THEN p.local_amount ELSE 0 END), 0) AS cash_npr_known"
              . ($hasPFx
                  ? ", COALESCE(SUM(CASE WHEN NOT $stampedNpr AND COALESCE(p.fx_rate, 0) > 0 THEN p.amount * p.fx_rate ELSE 0 END), 0) AS cash_npr_fx"
                    . ", COALESCE(SUM(CASE WHEN NOT $stampedNpr AND COALESCE(p.fx_rate, 0) <= 0 THEN p.amount ELSE 0 END), 0) AS cash_inr_bare"
                  : ", 0 AS cash_npr_fx, COALESCE(SUM(CASE WHEN NOT $stampedNpr THEN p.amount ELSE 0 END), 0) AS cash_inr_bare")
            : ', 0 AS cash_npr_known, 0 AS cash_npr_fx, COALESCE(SUM(p.amount), 0) AS cash_inr_bare';
        foreach (Database::fetchAll(
            "SELECT $takenExpr AS code, $sellerExpr AS seller, $methodSql AS pay_way,
                    COALESCE(SUM(p.amount), 0) AS inr" . $drawerCols .
                    ($hasLocal ? ", COALESCE(SUM(CASE WHEN p.local_currency = 'NPR' THEN p.local_amount ELSE 0 END), 0) AS npr" : ', 0 AS npr') . "
               FROM payments p
               JOIN bookings b ON b.id = p.booking_id
               $sellJoin
               LEFT JOIN admin_profiles apv ON apv.admin_id = p.verified_by
              WHERE p.status = 'verified'
                AND p.verified_at >= :f AND p.verified_at < :t1
              GROUP BY code, seller, pay_way", $w) as $r) {   // app1226: not "method" - GROUP BY reads the table's own column first
            $k = $keyOf((string) $r['code'], (int) $r['seller']);
            $row($k);
            $m = strtolower((string) $r['pay_way']);
            if ($m === 'cash' || $m === 'cod') {
                $rows[$k]['cash'] += (float) $r['inr'];
                if ($m === 'cod') {
                    $rows[$k]['cod'] += (float) $r['inr'];   // ops2 (owner 30 Nov): COD collected - a part of cash, not on top
                }
                $rows[$k]['cashNprKnown'] += (float) $r['cash_npr_known'] + (float) $r['cash_npr_fx'];
                $rows[$k]['cashInrBare']  += (float) $r['cash_inr_bare'];
            } else {
                $rows[$k]['online'] += (float) $r['inr'];
            }
            $rows[$k]['takenNpr'] += (float) $r['npr'];
        }

        foreach (Database::fetchAll(
            "SELECT $codeExpr AS code, $sellerExpr AS seller, COALESCE(SUM(b.refund_amount), 0) AS amt
               FROM bookings b
               $sellJoin
              WHERE b.refund_status = 'processed'
                AND b.cancelled_at >= :f AND b.cancelled_at < :t1
              GROUP BY code, seller", $w) as $r) {
            $k = $keyOf((string) $r['code'], (int) $r['seller']);
            $row($k);
            $rows[$k]['refund'] += (float) $r['amt'];
        }

        /* pr1 (31 Dec 2026): extra money given back on a ticket that stays valid - on the day it was handed over */
        require_once __DIR__ . '/refunddesk.php';
        if (RefundDesk::kindReady()) {
            foreach (Database::fetchAll(
                "SELECT $codeExpr AS code, $sellerExpr AS seller, COALESCE(SUM(rf.amount), 0) AS amt
                   FROM refunds rf
                   JOIN bookings b ON b.id = rf.booking_id
                   $sellJoin
                  WHERE rf.kind = '" . RefundDesk::OVER . "' AND rf.status = 'paid'
                    AND rf.paid_at >= :f AND rf.paid_at < :t1
                  GROUP BY code, seller", $w) as $r) {
                $k = $keyOf((string) $r['code'], (int) $r['seller']);
                $row($k);
                $rows[$k]['refund'] += (float) $r['amt'];
            }
        }

        foreach (Database::fetchAll(
            "SELECT $codeExpr AS code, $sellerExpr AS seller, COUNT(*) AS n, COALESCE(SUM(" . AdvancePay::dueSql('b') . "), 0) AS amt
               FROM bookings b
               $sellJoin
              WHERE b.status IN ('confirmed','completed')
                AND b.confirmed_at >= :f AND b.confirmed_at < :t1
                AND (SELECT p2.status FROM payments p2 WHERE p2.booking_id = b.id ORDER BY p2.id DESC LIMIT 1) = 'cod_pending'
              GROUP BY code, seller", $w) as $r) {
            $k = $keyOf((string) $r['code'], (int) $r['seller']);
            $row($k);
            $rows[$k]['pending']  += (float) $r['amt'];
            $rows[$k]['pendingN'] += (int) $r['n'];
        }

        try {
            $cCode = $hasStamp ? "COALESCE(NULLIF(b.counter_code,''), ap.counter_code, '')" : "COALESCE(ap.counter_code, '')";
            foreach (Database::fetchAll(
                "SELECT $cCode AS code, l.agent_admin_id AS seller, COALESCE(SUM(l.amount), 0) AS amt
                   FROM agent_ledger l
                   LEFT JOIN bookings b ON b.id = l.booking_id
                   LEFT JOIN admin_profiles ap ON ap.admin_id = l.agent_admin_id
                  WHERE l.entry_type IN ('commission','commission_void')
                    AND l.created_at >= :f AND l.created_at < :t1
                  GROUP BY code, seller", $w) as $r) {
                $k = $keyOf((string) $r['code'], (int) $r['seller']);
                $row($k);
                $rows[$k]['commission'] += (float) $r['amt'];
            }
        } catch (Throwable $e) {
            // no ledger table on a bare database: commission reads 0
        }

        /* labels, currency, net */
        $names = [];
        $ids = [];
        foreach (array_keys($rows) as $k) {
            if (str_starts_with((string) $k, 'AG:')) { $ids[] = (int) substr((string) $k, 3); }
        }
        if ($ids !== []) {
            foreach (Database::fetchAll('SELECT id, full_name, username, role FROM admins WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')') as $a) {
                $names[(int) $a['id']] = $a;
            }
        }
        $desks = CounterDesk::all();
        foreach ($rows as $k => &$r) {
            $k = (string) $k;
            $r['currency'] = 'INR';
            $r['rate']     = 1.0;
            if ($k === '') {
                $r['kind'] = 'online';
                $r['label'] = 'अनलाइन · Online';
            } elseif (str_starts_with($k, 'AG:')) {
                $id = (int) substr($k, 3);
                $a  = $names[$id] ?? null;
                $code = '';
                if (class_exists('AgentWallet') && method_exists('AgentWallet', 'agentCodeLabel')) {
                    try { $code = (string) AgentWallet::agentCodeLabel($id); } catch (Throwable $e) { $code = ''; }
                }
                $r['kind']  = 'seller';
                $r['role']  = (string) ($a['role'] ?? '');
                $r['label'] = trim(($code !== '' ? $code . ' ' : '') . (string) (($a['full_name'] ?? '') ?: ($a['username'] ?? ('#' . $id))));
                $r['adminId'] = $id;
            } else {
                $r['kind']     = 'desk';
                $r['label']    = (string) ($desks[$k]['name'] ?? $k);
                $r['currency'] = CounterDesk::currency($k);
                $r['rate']     = CounterDesk::rate($k);
            }
            /* the drawer in the line's own money: cash + cod only, payment by payment */
            $r['cashLocal'] = $r['currency'] === 'INR'
                ? round($r['cash'], 2)
                : (float) round($r['cashNprKnown'] + $r['cashInrBare'] * (float) $r['rate'], 2);
            unset($r['cashNprKnown'], $r['cashInrBare']);
            $r['commission'] = round($r['commission'], 2);
            $r['discount']   = round($r['discount'], 2);   // ops2 (owner 30 Nov)
            $r['cod']        = round($r['cod'], 2);
            $r['net'] = round($r['cash'] + $r['online'] - $r['commission'] - $r['refund'], 2);
        }
        unset($r);

        /* desks first (in the office's order), then sellers, then online */
        $order = array_flip(array_keys($desks));
        uksort($rows, static function ($a, $b) use ($order): int {
            $ra = $a === '' ? 2 : (str_starts_with((string) $a, 'AG:') ? 1 : 0);
            $rb = $b === '' ? 2 : (str_starts_with((string) $b, 'AG:') ? 1 : 0);
            if ($ra !== $rb) { return $ra <=> $rb; }
            return ($order[$a] ?? 999) <=> ($order[$b] ?? 999) ?: strcmp((string) $a, (string) $b);
        });

        $tot = ['tickets' => 0, 'seats' => 0, 'pax' => 0, 'inr' => 0.0, 'cash' => 0.0, 'online' => 0.0,
                'takenNpr' => 0.0, 'pending' => 0.0, 'pendingN' => 0, 'refund' => 0.0, 'commission' => 0.0, 'net' => 0.0,
                'discount' => 0.0, 'cod' => 0.0];   // ops2 (owner 30 Nov)
        foreach ($rows as $r) {
            foreach ($tot as $f => $_) { $tot[$f] += $r[$f]; }
        }
        return ['from' => $from, 'to' => $to, 'rows' => $rows, 'totals' => $tot];
    }

    /**
     * The register figures for ONE line of the book (a desk code, 'AG:<id>' or ''),
     * zeros when it sold / took nothing that day.
     *
     * @return array<string,mixed>
     */
    public static function line(string $day, string $key): array
    {
        $b = self::day($day);
        return $b['rows'][$key] ?? ['key' => $key, 'tickets' => 0, 'seats' => 0, 'pax' => 0, 'inr' => 0.0, 'npr' => 0.0,
            'cash' => 0.0, 'online' => 0.0, 'takenNpr' => 0.0, 'cashLocal' => 0.0, 'pending' => 0.0, 'pendingN' => 0, 'refund' => 0.0,
            'commission' => 0.0, 'net' => 0.0, 'discount' => 0.0, 'cod' => 0.0, 'currency' => str_starts_with($key, 'AG:') || $key === '' ? 'INR' : CounterDesk::currency($key),
            'rate' => $key !== '' && !str_starts_with($key, 'AG:') ? CounterDesk::rate($key) : 1.0, 'kind' => $key === '' ? 'online' : (str_starts_with($key, 'AG:') ? 'seller' : 'desk'),
            'label' => $key];
    }
}
