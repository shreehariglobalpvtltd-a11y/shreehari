<?php
/**
 * =====================================================================
 *  includes/dayaccount.php — the owner's two PAPER FORMS, digital and auto-sent (acct1, 1 Dec 2026).
 *
 *  Owner (1 Dec 2026, with "SHari Global Daily Counter Account Form" and "Daily Collection Report"):
 *  "harek counter ko lagi yo vanda better khalko form - digital ni, auto WhatsApp send ni, AiSensy
 *  lai bharpur use garnu, admin / agent / app bich relation connection msg haru ... daily cash
 *  collection ko kura haru lai ekdam milayera".
 *
 *  Built ON ops2's branch cash (includes/branchcash.php: counter_day_close + counter_day_lines,
 *  submit -> verify -> approve / return). Nothing here writes money: every rupee is
 *  BranchCash::state() / board() (the day account, frozen at submit) or ChalaniPng::departureMoney()
 *  (the bus, the chalani's own rule). This file only READS them into the two forms and SENDS:
 *
 *    counterForm()  form 1 "दैनिक काउन्टर हिसाब · Daily Counter Account" of one desk and day:
 *                   the 4 buses ticked, bus / driver / chalani no., the passenger box (reserved seats,
 *                   online booked boarding here, offline booked by this desk, sleeper, seater, total),
 *                   pax x fare rate = gross - discount = net, the expense lines, the cash account
 *                   (cash, online, total, discount, expenses, handover, left with me), given by /
 *                   received by, the rules.
 *    hoReport()     form 2 "हेड अफिस - दैनिक संकलन विवरण · HO Daily Collection Report": desk by desk
 *                   (contact, pax, cash, online, discount, expenses, handover, total), location-wise
 *                   passengers, head office / en-route extra expenses (bus costs NOT paid from a desk),
 *                   the financial summary and the final remaining balance.
 *
 *  WhatsApp (Notify::whatsapp -> the sender chain in force: AiSensy when the office turns it on,
 *  else Meta Cloud with the approved office template outside the 24 h window; GENERIC_OK purposes):
 *    onSubmitted()  a desk files its day  -> the office numbers (form summary + links) and a receipt
 *                                            to the person who filed it
 *    onChecked()    verify / approve / return -> the person who filed it (with the reason)
 *    cron()         day_acct_remind_time (21:00): every desk / seller who sold today and filed nothing
 *                   gets a reminder; day_acct_report_time (22:30): the HO collection summary to the office
 *
 *  Switches: day_acct_on (1), day_acct_wa_on (1), day_acct_receipt_on (1), day_acct_remind_on (1),
 *  day_acct_remind_time (21:00), day_acct_report_on (1), day_acct_report_time (22:30).
 *  Never throws from a hook: a failed message is logged and the day account is unchanged.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once INCLUDE_PATH . '/branchcash.php';
require_once INCLUDE_PATH . '/companyrules.php';

final class DayAccount
{
    /** Tests replace the sender: fn(string $to, string $text, string $purpose): bool. */
    public static $transport = null;

    /** @var list<array{to:string,purpose:string,ok:bool}> what the last calls sent (tests, the page's answer) */
    public static array $sent = [];

    public static function on(): bool
    {
        return Settings::getBool('day_acct_on', true);
    }

    public static function waOn(): bool
    {
        return Settings::getBool('day_acct_wa_on', true);
    }

    /* =================================================================
     *  Buses of a day, desk by desk (the chalani's own money rule)
     * ================================================================= */

    /** Seller admin id -> desk code (admin_profiles.counter_code), cached per request. @var array<int,string> */
    private static array $sellerDesk = [];

    private static function sellerDesk(int $seller): string
    {
        if ($seller <= 0) {
            return '';
        }
        if (!array_key_exists($seller, self::$sellerDesk)) {
            try {
                self::$sellerDesk[$seller] = strtoupper(trim((string) Database::scalar(
                    'SELECT COALESCE(counter_code, \'\') FROM admin_profiles WHERE admin_id = :a', ['a' => $seller], '')));
            } catch (Throwable $e) {
                self::$sellerDesk[$seller] = '';
            }
        }
        return self::$sellerDesk[$seller];
    }

    /** The desk key of one chalani row: the code frozen on the sale, else the seller's desk, else AG:<seller>, else '' (online). */
    public static function rowDesk(array $r): string
    {
        $code = strtoupper(trim((string) ($r['counter_code'] ?? '')));
        if ($code !== '') {
            return $code;
        }
        $seller = (int) ($r['sold_by_admin_id'] ?? 0);
        $d = self::sellerDesk($seller);
        return $d !== '' ? $d : ($seller > 0 ? 'AG:' . $seller : '');
    }

    /** sleeper | seater for one passenger row. */
    public static function berthKind(string $seat, string $coach): string
    {
        if (strtolower($coach) === 'seater') {
            return 'seater';
        }
        return preg_match('/^[LU]\d/i', trim($seat)) === 1 ? 'sleeper' : 'seater';
    }

    /** The first word of a place ("Ahmedabad — Paldi" -> "ahmedabad"), for matching a boarding stop to a desk's town. */
    public static function town(string $place): string
    {
        $p = trim((string) (preg_split('/\s+[—–-]\s+|,|\(/u', $place)[0] ?? $place));
        return mb_strtolower(trim((string) (preg_split('/\s+/u', $p)[0] ?? $p)));
    }

    /** Does a boarding stop belong to a desk's town (first word of the desk name / its default_from)? */
    public static function stopAtDesk(string $stop, string $deskKey): bool
    {
        if ($deskKey === '' || str_starts_with($deskKey, 'AG:')) {
            return false;
        }
        $d = CounterDesk::get($deskKey);
        if ($d === null) {
            return false;
        }
        $s = self::town($stop);
        if ($s === '') {
            return false;
        }
        foreach ([(string) ($d['name'] ?? ''), (string) ($d['default_from'] ?? '')] as $n) {
            $t = self::town($n);
            if ($t !== '' && mb_strlen($t) >= 3 && ($s === $t || str_starts_with($s, $t) || str_starts_with($t, $s))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Every departure on $day with passengers, each split desk by desk (ChalaniPng::departureMoney).
     *
     * @return list<array<string,mixed>>
     */
    public static function departures(string $day, ?int $onlySid = null): array
    {
        require_once INCLUDE_PATH . '/chalanipng.php';
        require_once INCLUDE_PATH . '/driverlist.php';
        $day = Security::isValidDate($day) ? $day : todayISO();
        $out = [];
        $sql = "SELECT s.id, s.slot, COALESCE(s.dep_time_override, r.dep_time) AS dep_time, r.from_city, r.to_city, r.route_code,
                       COALESCE(s.bus_id, r.bus_id) AS bus_id, bu.bus_number, bu.bus_name, bu.coach_type
                  FROM schedules s JOIN routes r ON r.id = s.route_id
                  LEFT JOIN buses bu ON bu.id = COALESCE(s.bus_id, r.bus_id)
                 WHERE s.travel_date = :d AND s.status <> 'cancelled'" . ($onlySid !== null ? ' AND s.id = :s' : '') . '
                 ORDER BY dep_time, s.slot, s.id';
        $p = ['d' => $day] + ($onlySid !== null ? ['s' => $onlySid] : []);
        foreach (Database::fetchAll($sql, $p) as $s) {
            $sid = (int) $s['id'];
            $dm  = ChalaniPng::departureMoney($sid);
            $rows = $dm['rows'];
            if ($rows === []) {
                continue;
            }
            $money = $dm['money'];
            $extrasOf = $dm['extrasOf'];
            $coach = (string) ($s['coach_type'] ?? 'sleeper');
            $desks = [];
            $stops = [];
            $seenDisc = [];
            $tot = self::blankLine('', 'जम्मा · Total');
            foreach ($rows as $r) {
                $key = self::rowDesk($r);
                if (!isset($desks[$key])) {
                    $desks[$key] = self::blankLine($key, $key === '' ? 'अनलाइन · Online (website)' : BranchCash::label($key));
                }
                $m   = $money($r);
                $bid = (int) ($r['booking_id'] ?? 0);
                $disc = 0.0;
                if ($bid > 0 && !isset($seenDisc[$bid])) {
                    $seenDisc[$bid] = true;
                    $base = (float) ($r['base_total'] ?? 0);
                    if ($base > 0) {
                        $disc = max(0.0, $base - max(0.0, (float) ($r['total_amount'] ?? 0) - $extrasOf($r)));
                    }
                }
                $web  = strtolower((string) ($r['source'] ?? '')) === 'web' && $key === '';
                $kind = self::berthKind((string) ($r['seat_no'] ?? ''), $coach);
                foreach ([&$desks[$key], &$tot] as &$L) {
                    $L['pax']++;
                    $L['seats'][(string) ($r['seat_no'] ?? '')] = true;
                    $L[$web ? 'online' : 'offline']++;
                    $L[$kind]++;
                    $L['net']      += (float) $m['ticket'];
                    $L['discount'] += $disc;
                    $L['cash']     += (float) $m['cash'];
                    $L['onlineAmt'] += (float) $m['online'];
                    $L['extras']   += (float) $m['extra'];
                    $L['bookings'][$bid] = true;
                }
                unset($L);
                $stop = trim((string) (preg_split('/\s+·\s+/u', (string) ($r['boarding_stop'] ?? ''))[0] ?? ''));
                $stop = $stop !== '' ? $stop : '—';
                $stops[$stop] = ($stops[$stop] ?? 0) + 1;
            }
            foreach ($desks as &$L) {
                $L = self::finishLine($L);
            }
            unset($L);
            uasort($desks, static fn(array $a, array $b): int => ($a['key'] === '') <=> ($b['key'] === '') ?: strcmp($a['label'], $b['label']));
            arsort($stops);
            $crew = DriverList::crewFor($sid);
            $bus  = CompanyRules::bus((int) ($s['bus_id'] ?? 0));
            $trip = ['route_code' => (string) ($s['route_code'] ?? ''), 'slot' => (int) ($s['slot'] ?? 1)];
            $out[] = [
                'sid' => $sid, 'day' => $day, 'time' => substr((string) $s['dep_time'], 0, 5),
                'from' => trim((string) $s['from_city']), 'to' => trim((string) $s['to_city']),
                'route' => trim((string) $s['from_city']) . ' → ' . trim((string) $s['to_city']),
                'busId' => (int) ($s['bus_id'] ?? 0), 'busNo' => Fleet::publicNumber((string) ($s['bus_number'] ?? '')),
                'busName' => trim((string) ($s['bus_name'] ?? '')), 'busCode' => $bus['code'] ?? '', 'busPhone' => $bus['phone'] ?? '',
                'coach' => $coach, 'driver' => $crew['name'], 'driverPhone' => $crew['phone'],
                'chalaniNo' => ChalaniPng::chalaniNo($trip, $day),
                'desks' => $desks, 'stops' => $stops, 'totals' => self::finishLine($tot),
                'boardDue' => (float) $dm['boardDue'], 'boardDueN' => (int) $dm['boardDueN'],
            ];
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private static function blankLine(string $key, string $label): array
    {
        return ['key' => $key, 'label' => $label, 'pax' => 0, 'seats' => [], 'online' => 0, 'offline' => 0, 'sleeper' => 0, 'seater' => 0,
                'net' => 0.0, 'discount' => 0.0, 'cash' => 0.0, 'onlineAmt' => 0.0, 'extras' => 0.0, 'bookings' => []];
    }

    /** @return array<string,mixed> */
    private static function finishLine(array $L): array
    {
        $L['reserved'] = count(array_filter(array_keys($L['seats']), 'strlen'));
        $L['tickets']  = count(array_filter(array_keys($L['bookings'])));
        unset($L['seats'], $L['bookings']);
        foreach (['net', 'discount', 'cash', 'onlineAmt', 'extras'] as $f) {
            $L[$f] = round((float) $L[$f], 2);
        }
        $L['gross'] = round($L['net'] + $L['discount'], 2);
        $L['rate']  = $L['pax'] > 0 ? round($L['gross'] / $L['pax']) : 0.0;
        $L['collected'] = round($L['cash'] + $L['onlineAmt'], 2);
        return $L;
    }

    /* =================================================================
     *  Form 1 - one desk's Daily Counter Account
     * ================================================================= */

    /**
     * @param array<string,mixed> $admin
     * @return array<string,mixed>
     */
    public static function counterForm(array $admin, string $day, ?string $desk = null): array
    {
        $s    = BranchCash::state($admin, $day, $desk);
        $key  = (string) $s['desk'];
        $dRow = CounterDesk::get($key);
        $buses = [];
        $sum  = self::blankLine($key, (string) $s['label']);
        $sum  = self::finishLine($sum);
        $online = 0;
        foreach (self::departures((string) $s['day']) as $dep) {
            $mine = $dep['desks'][$key] ?? null;
            /* online (website) passengers who board at this desk's town are the desk's to seat and count */
            $webHere = 0;
            if (isset($dep['desks'][''])) {
                $webHere = self::webBoardingAt((int) $dep['sid'], $key);
            }
            if ($mine === null && $webHere === 0) {
                continue;
            }
            $mine ??= self::finishLine(self::blankLine($key, (string) $s['label']));
            $mine['online'] = $webHere;
            $mine['pax']   += $webHere;
            $online += $webHere;
            $buses[] = ['dep' => $dep, 'line' => $mine];
            foreach (['pax', 'offline', 'online', 'sleeper', 'seater', 'reserved', 'tickets'] as $f) {
                $sum[$f] += (int) $mine[$f];
            }
            foreach (['net', 'discount', 'cash', 'onlineAmt', 'gross'] as $f) {
                $sum[$f] = round((float) $sum[$f] + (float) $mine[$f], 2);
            }
        }
        $sum['rate'] = ($sum['pax'] - $online) > 0 ? round($sum['gross'] / max(1, $sum['pax'] - $online)) : 0.0;

        $f = $s['figures'];
        $expenses = [];
        foreach ($s['lines'] as $l) {
            if ($l['kind'] === 'expense') {
                $expenses[] = $l;
            }
        }
        foreach ($s['tripCosts'] as $t) {
            $expenses[] = ['kind' => 'expense', 'icon' => $t['icon'], 'ne' => $t['ne'], 'en' => $t['en'], 'amountDesk' => $t['amountDesk'],
                'trip' => $t['trip'], 'note' => $t['note'], 'at' => '', 'by' => ''];
        }
        $handovers = array_values(array_filter($s['lines'], static fn(array $l): bool => $l['kind'] === 'handover'));
        $collected = round((float) $f['cash'] + (float) $f['online'], 2);
        return [
            'state' => $s, 'desk' => $key, 'deskRow' => $dRow, 'label' => (string) $s['label'],
            'deskPhone' => CompanyRules::pretty((string) ($dRow['phone'] ?? '')),
            'buses' => $buses, 'busIds' => array_values(array_unique(array_map(static fn(array $b): int => (int) $b['dep']['busId'], $buses))),
            'pax' => $sum, 'expenses' => $expenses, 'handovers' => $handovers,
            'cash' => [
                'cash' => (float) $f['cash'], 'online' => (float) $f['online'], 'total' => $collected,
                'discount' => (float) $f['discount'], 'expenses' => (float) $f['expenses'], 'handed' => (float) $f['handed'],
                'opening' => (float) $f['opening'], 'left' => (float) $f['left'],
                'counted' => $f['counted'], 'variance' => $f['variance'],
            ],
            'rules' => CompanyRules::get('counter'),
            'link' => appUrl('admin/counter-form.php?day=' . rawurlencode((string) $s['day']) . '&desk=' . rawurlencode($key)),
        ];
    }

    /** Website passengers of one departure whose boarding stop is in this desk's town. */
    public static function webBoardingAt(int $sid, string $deskKey): int
    {
        if ($deskKey === '' || str_starts_with($deskKey, 'AG:')) {
            return 0;
        }
        $n = 0;
        try {
            require_once INCLUDE_PATH . '/chalanipng.php';
            foreach (ChalaniPng::departureMoney($sid)['rows'] as $r) {
                if (self::rowDesk($r) === '' && strtolower((string) ($r['source'] ?? '')) === 'web'
                    && self::stopAtDesk((string) ($r['boarding_stop'] ?? ''), $deskKey)) {
                    $n++;
                }
            }
        } catch (Throwable $e) {
            return 0;
        }
        return $n;
    }

    /* =================================================================
     *  Form 2 - the Head Office Daily Collection Report
     * ================================================================= */

    /** @return array<string,mixed> */
    public static function hoReport(string $day, ?int $sid = null): array
    {
        $day   = Security::isValidDate($day) ? $day : todayISO();
        $board = BranchCash::board($day);
        $deps  = self::departures($day);
        $pick  = null;
        foreach ($deps as $d) {
            if ($sid !== null && $d['sid'] === $sid) {
                $pick = $d;
            }
        }
        $use = $pick !== null ? [$pick] : $deps;

        /* desk rows: the day account (money), the passengers of the chosen bus(es) */
        $rows = [];
        $sum  = ['pax' => 0, 'cash' => 0.0, 'online' => 0.0, 'discount' => 0.0, 'expenses' => 0.0, 'handed' => 0.0, 'total' => 0.0];
        $busPax = [];
        foreach ($use as $d) {
            foreach ($d['desks'] as $k => $L) {
                $busPax[(string) $k] = ($busPax[(string) $k] ?? 0) + (int) $L['pax'];
            }
        }
        foreach ($board['rows'] as $r) {
            if ($r['noSales'] && !isset($busPax[$r['key']])) {
                continue;
            }
            $d   = CounterDesk::get((string) $r['key']);
            $inr = $r['currency'] === 'INR';
            $rate = $inr ? 1.0 : max(0.0001, BranchCash::rateOf((string) $r['key']));
            /* expenses / handover live in the desk's money: the INR column needs rupees */
            $exp  = $inr ? (float) $r['expenses'] : (float) $r['expensesInr'];
            $hand = $inr ? (float) $r['handed'] : round((float) $r['handed'] / $rate, 2);
            $row = [
                'key' => (string) $r['key'], 'label' => (string) $r['label'], 'phone' => CompanyRules::pretty((string) ($d['phone'] ?? '')),
                'pax' => $pick !== null ? (int) ($busPax[$r['key']] ?? 0) : (int) $r['pax'],
                'cash' => (float) $r['cash'], 'online' => (float) $r['online'], 'discount' => (float) $r['discount'],
                'expenses' => round($exp, 2), 'handed' => round($hand, 2),
                'status' => (string) $r['status'], 'statusIcon' => (string) $r['statusIcon'], 'statusNe' => (string) $r['statusNe'],
                'noEntry' => (bool) $r['noEntry'], 'variance' => $r['variance'], 'currency' => (string) $r['currency'],
                'counted' => $r['counted'], 'signed' => (string) $r['signed'], 'makerName' => (string) $r['makerName'],
                'verifiedBy' => (string) $r['verifiedBy'], 'approvedBy' => (string) $r['approvedBy'],
            ];
            $row['total'] = round($row['cash'] + $row['online'] - $row['expenses'] - $row['handed'], 2);
            $rows[] = $row;
            foreach (['pax', 'cash', 'online', 'discount', 'expenses', 'handed', 'total'] as $f) {
                $sum[$f] = is_int($sum[$f]) ? $sum[$f] + (int) $row[$f] : round($sum[$f] + (float) $row[$f], 2);
            }
        }
        /* website passengers on the bus (no desk money: the company was paid online) */
        if (($busPax[''] ?? 0) > 0) {
            $webCash = 0.0; $webOnline = 0.0; $webDisc = 0.0;
            foreach ($use as $d) {
                if (isset($d['desks'][''])) {
                    $webCash += (float) $d['desks']['']['cash'];
                    $webOnline += (float) $d['desks']['']['onlineAmt'];
                    $webDisc += (float) $d['desks']['']['discount'];
                }
            }
            $rows[] = ['key' => '', 'label' => 'अनलाइन (वेबसाइट) · Online (website)', 'phone' => '', 'pax' => (int) $busPax[''],
                'cash' => round($webCash, 2), 'online' => round($webOnline, 2), 'discount' => round($webDisc, 2), 'expenses' => 0.0, 'handed' => 0.0,
                'total' => round($webCash + $webOnline, 2), 'status' => 'online', 'statusIcon' => '🌐', 'statusNe' => 'बुकिङ बस', 'noEntry' => false,
                'variance' => null, 'currency' => 'INR', 'counted' => null, 'signed' => '', 'makerName' => '', 'verifiedBy' => '', 'approvedBy' => '',
                'busOnly' => true];
            $sum['pax'] += (int) $busPax[''];
        }

        /* location-wise passengers + en-route extra expenses of the chosen bus(es) */
        $stops = [];
        $extra = [];
        $extraTot = 0.0;
        foreach ($use as $d) {
            foreach ($d['stops'] as $st => $n) {
                $stops[$st] = ($stops[$st] ?? 0) + (int) $n;
            }
            foreach (self::enRouteCosts((int) $d['sid']) as $x) {
                $extra[] = $x + ['bus' => $d['busCode'] !== '' ? $d['busCode'] : $d['busNo']];
                $extraTot += (float) $x['inr'];
            }
        }
        arsort($stops);
        $extraTot = round($extraTot, 2);
        $collection = round($sum['cash'] + $sum['online'], 2);
        $expAll = round($sum['expenses'] + $extraTot, 2);
        $final  = round($collection - $expAll - $sum['handed'], 2);

        $status = ['none' => 0, 'submitted' => 0, 'verified' => 0, 'approved' => 0, 'returned' => 0, 'draft' => 0];
        $missing = [];
        foreach ($rows as $r) {
            if (isset($status[$r['status']])) {
                $status[$r['status']]++;
            }
            if ($r['noEntry']) {
                $missing[] = $r['label'];
            }
        }
        return [
            'day' => $day, 'bs' => $board['bs'], 'departures' => $deps, 'pick' => $pick, 'rows' => $rows, 'sum' => $sum,
            'stops' => $stops, 'extra' => $extra, 'extraTotal' => $extraTot,
            'summary' => ['cash' => $sum['cash'], 'online' => $sum['online'], 'collection' => $collection, 'discount' => $sum['discount'],
                          'expenses' => $expAll, 'deskExpenses' => $sum['expenses'], 'extraExpenses' => $extraTot,
                          'handed' => $sum['handed'], 'final' => $final],
            'status' => $status, 'missing' => $missing,
            'link' => appUrl('admin/collection-report.php?day=' . rawurlencode($day) . ($pick !== null ? '&sid=' . $pick['sid'] : '')),
        ];
    }

    /**
     * A bus's costs that were NOT paid from a desk's drawer (the driver, the head office): the
     * "हेड अफिस र बाटोको अतिरिक्त खर्च" table. A cost paid from a drawer is already in that desk's
     * expenses, so it is never counted twice.
     *
     * @return list<array{type:string,where:string,by:string,inr:float,note:string}>
     */
    public static function enRouteCosts(int $sid): array
    {
        $out = [];
        try {
            require_once INCLUDE_PATH . '/tripexpense.php';
            $hasDesk = TripExpense::hasCol('paid_from_desk');
            foreach (Database::fetchAll(
                'SELECT te.*, a.full_name AS by_admin, d.full_name AS by_driver
                   FROM trip_expenses te
                   LEFT JOIN admins a ON a.id = te.created_by
                   LEFT JOIN drivers d ON d.id = te.driver_id
                  WHERE te.schedule_id = :s' . ($hasDesk ? " AND COALESCE(te.paid_from_desk, '') = ''" : '') . '
                  ORDER BY te.id', ['s' => $sid]) as $te) {
                $amt = (float) ($te['amount'] ?? 0) > 0 ? (float) $te['amount'] : (float) ($te['total'] ?? 0);
                if ($amt <= 0) {
                    continue;
                }
                $cur = strtoupper((string) ($te['currency'] ?? 'INR'));
                $rate = (float) ($te['fx_rate'] ?? 0);
                $inr = TripExpense::toInr($amt, $cur !== '' ? $cur : 'INR', $rate > 0 ? $rate : null);
                $out[] = ['type' => TripExpense::label(TripExpense::categoryOf($te)), 'where' => trim((string) ($te['note'] ?? '')),
                          'by' => trim((string) ($te['by_driver'] ?? '')) !== '' ? 'चालक · ' . trim((string) $te['by_driver']) : trim((string) ($te['by_admin'] ?? 'Office')),
                          'inr' => round($inr, 2), 'note' => $cur !== 'INR' ? $cur . ' ' . indianNumber($amt) : ''];
            }
        } catch (Throwable $e) {
            Logger::warning('day account: en-route costs not read: ' . $e->getMessage());
        }
        return $out;
    }

    /* =================================================================
     *  WhatsApp - admin <-> counter / agent, automatically
     * ================================================================= */

    /** The phone(s) of a staff member: admin_profiles.whatsapp, else admins.phone. @return list<string> */
    public static function staffPhones(int $adminId): array
    {
        if ($adminId <= 0) {
            return [];
        }
        try {
            $r = Database::fetch('SELECT a.phone, ap.whatsapp, ap.country_code FROM admins a LEFT JOIN admin_profiles ap ON ap.admin_id = a.id
                                   WHERE a.id = :a AND a.is_active = 1', ['a' => $adminId]);
        } catch (Throwable $e) {
            return [];
        }
        if ($r === null) {
            return [];
        }
        foreach ([(string) ($r['whatsapp'] ?? ''), (string) ($r['phone'] ?? '')] as $p) {
            $d = preg_replace('/\D+/', '', $p) ?? '';
            if (strlen($d) >= 10) {
                $cc = preg_replace('/\D+/', '', (string) ($r['country_code'] ?? '')) ?? '';
                if (strlen($d) === 10 && $cc !== '') {
                    $d = $cc . $d;
                }
                return [$d];
            }
        }
        return [];
    }

    /** People who work a desk (counter staff / agents with that counter_code), for the reminder. @return list<int> */
    public static function deskStaff(string $deskKey): array
    {
        if (str_starts_with($deskKey, 'AG:')) {
            return [(int) substr($deskKey, 3)];
        }
        try {
            return array_map('intval', array_column(Database::fetchAll(
                "SELECT a.id FROM admins a JOIN admin_profiles ap ON ap.admin_id = a.id
                  WHERE a.is_active = 1 AND UPPER(COALESCE(ap.counter_code, '')) = :c AND a.role IN ('counter','agent','manager','operations','support','accountant')
                  ORDER BY a.id LIMIT 6", ['c' => strtoupper($deskKey)]), 'id'));
        } catch (Throwable $e) {
            return [];
        }
    }

    /** One message, never throws. */
    public static function send(string $to, string $text, string $purpose): bool
    {
        $ok = false;
        try {
            if (self::$transport !== null) {
                $ok = (self::$transport)($to, $text, $purpose) === true;
            } else {
                require_once INCLUDE_PATH . '/notify.php';
                $ok = Notify::whatsapp($to, $text, null, null, [], null, ['purpose' => $purpose]) === true;
            }
        } catch (Throwable $e) {
            Logger::warning('day account WhatsApp not sent: ' . $e->getMessage(), [], 'whatsapp');
            $ok = false;
        }
        self::$sent[] = ['to' => substr(preg_replace('/\D+/', '', $to) ?? '', -4), 'purpose' => $purpose, 'ok' => $ok];
        return $ok;
    }

    /** The office numbers of the counter report (admin, CEO, counter_day_report_numbers). @return list<string> */
    public static function officeNumbers(): array
    {
        require_once INCLUDE_PATH . '/officereport.php';
        return OfficeReport::counterDayNumbers();
    }

    private static function m(float $v, string $cur = 'INR'): string
    {
        return BranchCash::fmt($v, $cur);
    }

    /** The verdict words of a variance. */
    public static function verdictText(?float $v, string $cur): string
    {
        if ($v === null) {
            return '';
        }
        $ver = CounterShift::verdict($v);
        return $ver === 'ok' ? '✅ मिल्यो · matches' : ($ver === 'short' ? '🔴 कम · SHORT ' : '🟠 बढी · MORE ') . ($ver === 'ok' ? '' : self::m(abs($v), $cur));
    }

    /** The WhatsApp text of a filed day (from the saved row). */
    public static function submittedText(array $row, bool $forOffice): string
    {
        $key  = (string) $row['desk_key'];
        $cur  = (string) ($row['currency'] ?? 'INR');
        $day  = (string) $row['business_date'];
        $cash = (float) ($row['cash_inr'] ?? 0);
        $onl  = (float) ($row['online_inr'] ?? 0);
        $left = $row['left_in_drawer'] !== null ? (float) $row['left_in_drawer'] : 0.0;
        $l = [];
        $l[] = $forOffice ? '🧾 *दैनिक काउन्टर हिसाब बुझायो* · Day account submitted' : '✅ *तपाईंको आजको हिसाब हेड अफिसमा पुग्यो* · Your day account reached the head office';
        $l[] = '📍 ' . BranchCash::label($key) . ' · ' . date('j M Y', (int) strtotime($day)) . (BranchCash::bsLabel($day) !== '' ? ' (' . BranchCash::bsLabel($day) . ')' : '');
        $l[] = '👥 टिकट ' . (int) ($row['tickets'] ?? 0) . ' · यात्रु ' . (int) ($row['pax'] ?? 0);
        $l[] = '💵 नगद ' . inr($cash) . ' · 📲 अनलाइन ' . inr($onl) . ' · जम्मा ' . inr($cash + $onl);
        $l[] = '🏷️ छुट ' . inr((float) ($row['discount_inr'] ?? 0)) . ' · 🧾 खर्च ' . self::m((float) ($row['expenses'] ?? 0), $cur)
             . ' · 🏦 बुझाएको ' . self::m((float) ($row['handed_over'] ?? 0), $cur);
        $l[] = '💰 आफूसँग बाँकी हुनुपर्ने ' . self::m($left, $cur) . ' · गनेको ' . self::m((float) ($row['counted_cash'] ?? 0), $cur);
        $l[] = self::verdictText((float) ($row['variance'] ?? 0), $cur);
        if (trim((string) ($row['signed_name'] ?? '')) !== '') {
            $l[] = '✍️ ' . trim((string) $row['signed_name']);
        }
        $l[] = '📄 फारम · Form: ' . appUrl('admin/counter-form.php?day=' . $day . '&desk=' . rawurlencode($key));
        if ($forOffice) {
            $l[] = '✔️ जाँच्ने · Verify: ' . appUrl('admin/branch-cash.php?day=' . $day);
        }
        return implode("\n", array_values(array_filter($l, static fn(string $s): bool => $s !== '')));
    }

    /** BranchCash::submit() calls this after a NEW submit (never for a resend). Never throws. */
    public static function onSubmitted(array $row, int $by): array
    {
        $res = ['office' => 0, 'receipt' => 0];
        if ($row === [] || !self::on() || !self::waOn()) {
            return $res;
        }
        try {
            $text = self::submittedText($row, true);
            $mine = self::staffPhones($by);
            $mineK = array_map('normalisePhone', $mine);
            foreach (self::officeNumbers() as $n) {
                if (in_array(normalisePhone($n), $mineK, true)) {
                    continue;   // the office person who filed it gets the receipt below, once
                }
                self::send($n, $text, 'counter_day') && $res['office']++;
            }
            if (Settings::getBool('day_acct_receipt_on', true)) {
                $rec = self::submittedText($row, false);
                foreach ($mine as $n) {
                    self::send($n, $rec, 'staff_note') && $res['receipt']++;
                }
            }
        } catch (Throwable $e) {
            Logger::warning('day account submit message failed: ' . $e->getMessage(), [], 'whatsapp');
        }
        return $res;
    }

    /** BranchCash::check() calls this after verify / approve / return. To the person who filed the day. Never throws. */
    public static function onChecked(array $row, string $action, int $by): int
    {
        if ($row === [] || !self::on() || !self::waOn()) {
            return 0;
        }
        try {
            $key = (string) $row['desk_key'];
            $day = (string) $row['business_date'];
            $who = '';
            try {
                $who = trim((string) Database::scalar('SELECT full_name FROM admins WHERE id = :a', ['a' => $by], ''));
            } catch (Throwable $e) {
                $who = '';
            }
            $head = match ($action) {
                'verify'  => '🔍 *तपाईंको हिसाब जाँचियो* · Your day account was verified',
                'approve' => '🔒 *तपाईंको हिसाब स्वीकृत भयो* · Your day account is approved',
                default   => '↩️ *तपाईंको हिसाब फर्काइयो - सच्याएर फेरि बुझाउनुहोस्* · Returned - correct it and submit again',
            };
            $l = [$head, '📍 ' . BranchCash::label($key) . ' · ' . date('j M Y', (int) strtotime($day))];
            if ($action === 'return' && trim((string) ($row['return_reason'] ?? '')) !== '') {
                $l[] = '📝 कारण · Reason: ' . trim((string) $row['return_reason']);
            }
            $l[] = '💰 गनेको ' . self::m((float) ($row['counted_cash'] ?? 0), (string) ($row['currency'] ?? 'INR')) . ' · ' . self::verdictText((float) ($row['variance'] ?? 0), (string) ($row['currency'] ?? 'INR'));
            if ($who !== '') {
                $l[] = '👤 ' . $who . ' (हेड अफिस)';
            }
            $l[] = $action === 'return' ? '✍️ सच्याउने · Fix: ' . appUrl('admin/day-close.php?day=' . $day) : '📄 ' . appUrl('admin/counter-form.php?day=' . $day . '&desk=' . rawurlencode($key));
            $n = 0;
            foreach (self::staffPhones((int) ($row['closed_by'] ?? 0)) as $p) {
                self::send($p, implode("\n", $l), 'staff_note') && $n++;
            }
            return $n;
        } catch (Throwable $e) {
            Logger::warning('day account check message failed: ' . $e->getMessage(), [], 'whatsapp');
            return 0;
        }
    }

    /** Send form 1 of a desk/day to the office now (the counter form's button). @return array{sent:int,numbers:int} */
    public static function sendFormToOffice(array $form): array
    {
        $s = $form['state'];
        $c = $form['cash'];
        $cur = (string) $s['currency'];
        $l = ['🧾 *दैनिक काउन्टर हिसाब* · Daily counter account',
              '📍 ' . $form['label'] . ' · ' . date('j M Y', (int) strtotime((string) $s['day'])) . ' · ' . $s['statusNe']];
        foreach ($form['buses'] as $b) {
            $d = $b['dep']; $L = $b['line'];
            $l[] = '🚌 ' . trim($d['busCode'] . ' ' . $d['busNo']) . ' ' . $d['time'] . ' · यात्रु ' . $L['pax'] . ' (अफलाइन ' . $L['offline'] . ', अनलाइन ' . $L['online'] . ')';
        }
        $l[] = '💵 नगद ' . inr($c['cash']) . ' · 📲 अनलाइन ' . inr($c['online']) . ' · जम्मा ' . inr($c['total']);
        $l[] = '🏷️ छुट ' . inr($c['discount']) . ' · 🧾 खर्च ' . self::m($c['expenses'], $cur) . ' · 🏦 बुझाएको ' . self::m($c['handed'], $cur);
        $l[] = '💰 आफूसँग बाँकी ' . self::m($c['left'], $cur) . ($c['counted'] !== null ? ' · गनेको ' . self::m((float) $c['counted'], $cur) : '');
        if ($c['variance'] !== null) {
            $l[] = self::verdictText((float) $c['variance'], $cur);
        }
        $l[] = '📄 ' . $form['link'];
        $text = implode("\n", $l);
        $nums = self::officeNumbers();
        $sent = 0;
        foreach ($nums as $n) {
            self::send($n, $text, 'counter_day') && $sent++;
        }
        return ['sent' => $sent, 'numbers' => count($nums)];
    }

    /** The HO summary text (form 2). */
    public static function hoText(array $rep): string
    {
        $s = $rep['summary'];
        $l = ['🏢 *हेड अफिस - दैनिक संकलन विवरण* · HO daily collection',
              '📅 ' . date('j M Y', (int) strtotime($rep['day'])) . ($rep['bs'] !== '' ? ' (' . $rep['bs'] . ')' : '')];
        foreach ($rep['departures'] as $d) {
            $l[] = '🚌 ' . trim($d['busCode'] . ' ' . $d['busNo']) . ' ' . $d['time'] . ' ' . $d['route'] . ' · यात्रु ' . (int) $d['totals']['pax'];
        }
        foreach ($rep['rows'] as $r) {
            $l[] = ' • ' . $r['statusIcon'] . ' ' . $r['label'] . ': यात्रु ' . $r['pax'] . ' · नगद ' . inr($r['cash']) . ' · अनलाइन ' . inr($r['online'])
                 . ($r['expenses'] > 0 ? ' · खर्च ' . inr($r['expenses']) : '') . ($r['handed'] > 0 ? ' · बुझाएको ' . inr($r['handed']) : '')
                 . ($r['noEntry'] ? ' · ⏳ हिसाब छैन' : '');
        }
        $l[] = '💵 कुल नगद ' . inr($s['cash']) . ' + 📲 अनलाइन ' . inr($s['online']) . ' = *' . inr($s['collection']) . '*';
        $l[] = '🧾 कुल खर्च ' . inr($s['expenses']) . ($s['extraExpenses'] > 0 ? ' (बाटो ' . inr($s['extraExpenses']) . ')' : '') . ' · 🏦 हस्तान्तरण ' . inr($s['handed']);
        $l[] = '💰 *अन्तिम बाँकी · Final balance: ' . inr($s['final']) . '*';
        $st = $rep['status'];
        $l[] = '📊 बुझायो ' . ($st['submitted'] + $st['verified'] + $st['approved']) . ' · स्वीकृत ' . $st['approved'] . ' · फर्काइयो ' . $st['returned']
             . ($rep['missing'] !== [] ? ' · ⏳ बाँकी: ' . implode(', ', array_slice($rep['missing'], 0, 8)) : '');
        $l[] = '📄 ' . $rep['link'];
        $text = implode("\n", $l);
        while (mb_strlen($text) > 3900 && count($l) > 6) {
            array_splice($l, 3, 1);
            $text = implode("\n", $l);
        }
        return $text;
    }

    /** Send form 2 to the office numbers. @return array{sent:int,numbers:int} */
    public static function sendHoReport(string $day, ?int $sid = null): array
    {
        $rep  = self::hoReport($day, $sid);
        $text = self::hoText($rep);
        $nums = self::officeNumbers();
        $sent = 0;
        foreach ($nums as $n) {
            self::send($n, $text, 'office_report') && $sent++;
        }
        return ['sent' => $sent, 'numbers' => count($nums)];
    }

    /** Remind every desk / seller who sold today and filed nothing. @return array{desks:int,sent:int} */
    public static function remindMissing(string $day): array
    {
        $out = ['desks' => 0, 'sent' => 0];
        $board = BranchCash::board($day);
        foreach ($board['rows'] as $r) {
            $key = (string) $r['key'];
            if ($r['status'] !== 'none' && $r['status'] !== 'draft' && $r['status'] !== 'returned') {
                continue;
            }
            if ((float) $r['cash'] <= 0 && (int) $r['tickets'] <= 0) {
                continue;
            }
            $out['desks']++;
            $text = '⏳ *आजको हिसाब बुझाउन बाँकी* · Day account not filed yet' . "\n"
                  . '📍 ' . $r['label'] . ' · ' . date('j M', (int) strtotime($day)) . "\n"
                  . '👥 टिकट ' . (int) $r['tickets'] . ' · यात्रु ' . (int) $r['pax'] . "\n"
                  . '💵 नगद ' . inr((float) $r['cash']) . ' · 📲 अनलाइन ' . inr((float) $r['online']) . "\n"
                  . ($r['status'] === 'returned' ? '↩️ हेड अफिसले फर्काएको: ' . $r['returnReason'] . "\n" : '')
                  . '👉 खर्च, बुझाएको र दराजको नगद भरेर बुझाउनुहोस्: ' . appUrl('admin/day-close.php?day=' . $day);
            $done = [];
            foreach (self::deskStaff($key) as $aid) {
                foreach (self::staffPhones($aid) as $p) {
                    $k = normalisePhone($p);
                    if (isset($done[$k])) {
                        continue;
                    }
                    $done[$k] = true;
                    self::send($p, $text, 'staff_note') && $out['sent']++;
                }
            }
        }
        return $out;
    }

    /**
     * The evening run, from cron/office-report.php: reminder then HO report, each once a day at its
     * time (OfficeReport::dueSlot, with its grace).
     *
     * @return array<string,mixed>
     */
    public static function cron(string $now): array
    {
        $out = [];
        if (!self::on() || !self::waOn() || !BranchCash::ready()) {
            return ['skipped' => 'off'];
        }
        require_once INCLUDE_PATH . '/officereport.php';
        $day = substr($now, 0, 10);
        if (Settings::getBool('day_acct_remind_on', true)) {
            $slot = OfficeReport::dueSlot(Settings::getString('day_acct_remind_time', '21:00'), $now, Settings::getString('day_acct_remind_last', ''));
            if ($slot !== null) {
                Settings::set('day_acct_remind_last', $slot, 'string', 'reports');
                $out['remind'] = self::remindMissing($day);
            }
        }
        if (Settings::getBool('day_acct_report_on', true)) {
            $slot = OfficeReport::dueSlot(Settings::getString('day_acct_report_time', '22:30'), $now, Settings::getString('day_acct_report_last', ''));
            if ($slot !== null) {
                Settings::set('day_acct_report_last', $slot, 'string', 'reports');
                $out['report'] = self::sendHoReport($day);
            }
        }
        return $out;
    }
}
