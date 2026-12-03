<?php
/**
 * =====================================================================
 *  /api/v2/ops/* - Part 4 staff / admin operations (3 Dec 2026, op1).
 *
 *  Routes: api/v2/routes.d/p4-ops.php. Contract: docs/api-v2/paths.d/p4-ops.yaml.
 *  Switches: api_v2_ops_on (every route here), ops_expense_photo_on (expense
 *  with a photo), ops_maintenance_on (the maintenance log). A route whose own
 *  switch is a feature switch still needs api_v2_ops_on (p4_on()).
 *
 *  Every list wraps the class the admin page already uses:
 *    manifest     ChalaniPng::departureMoney + ChalaniStrip (admin/manifest.php,
 *                 the chalani PNG / PDF and the driver list read the same)
 *    collections  CounterForm (counter forms + HO report), BranchCash::board (day close)
 *    refunds      OpsRefunds - READ ONLY, there is no write route for refunds
 *    expenses     OpsExpense (BranchCash lines + trip_expenses)
 *    crew         OpsCrew (DriverList::crewFor; admin/trips.php + admin/drivers.php writes)
 *    maintenance  VehicleMaint
 *  ?format=csv (UTF-8 BOM, header row) | pdf (ReportPdf / ChalaniPdf / CounterFormPdf).
 *  Exports other than the chalani need reports.export as well (the existing
 *  "Download registers / Excel exports" permission); the chalani needs
 *  chalani.export (the route's own permission).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once INCLUDE_PATH . '/opsops.php';
require_once INCLUDE_PATH . '/opsexport.php';

/* ---------------------------------------------------------------- helpers */

/** The Part 4 master switch (each route's own switch was already checked by index.php). */
function p4_on(): void
{
    if (!Settings::getBool('api_v2_ops_on', false)) {
        ApiV2::fail('API_OFF');
    }
}

/** The signed-in staff session array (filled in memory for a bearer). @return array<string,mixed> */
function p4_admin(): array
{
    $a = Auth::admin();
    if ($a === null) {
        ApiV2::fail('AUTH_REQUIRED');
    }
    return $a;
}

/**
 * Whole-bus / every-booking lists (departures, manifest, crew, refunds) are never for a login
 * whose bookings are scoped to its own sales (an agent), even if a role or per-admin grant
 * gives it the route's permission: admin/manifest.php filters such a login to its own rows,
 * and these lists do not filter. Refused instead (review op1 fix).
 */
function p4_unscoped(): void
{
    if (Auth::bookingScopeAdminId() !== null) {
        ApiV2::fail('FORBIDDEN', [], 'Your own sales only - open them on the bookings page.', 'आफ्नै बिक्री मात्र - बुकिङ पेजमा हेर्नुहोस्।');
    }
}

/**
 * The day account door of api/day-close.php: only people who take money (bookings.view) or a
 * checker (BranchCash::mayCheck) may read or write expense lines. payments.view alone (an
 * 'official') is not enough (review op1 fix).
 *
 * @param array<string,mixed> $a
 */
function p4_day_account(array $a): void
{
    require_once INCLUDE_PATH . '/branchcash.php';
    if (!Auth::can('bookings.view') && !BranchCash::mayCheck($a)) {
        ApiV2::fail('FORBIDDEN', [], 'The day account is not for your role.', 'तपाईंको भूमिकाले मिल्दैन।');
    }
}

/** Stream a stored photo; a file that is not a picture of ours is a plain 404, never a 500. */
function p4_send_photo(string $abs, string $name): never
{
    try {
        OpsPhoto::send($abs, $name);
    } catch (OpsError $e) {
        ApiV2::fail('NOT_FOUND');
    }
}

/** ?date= (YYYY-MM-DD), default today; a bad one is a 422. */
function p4_day(array $q, string $key = 'date', bool $upToToday = false): string
{
    $d = trim((string) ($q[$key] ?? ''));
    if ($d === '') {
        return todayISO();
    }
    if (!Security::isValidDate($d)) {
        ApiV2::fail('VALIDATION', [$key => 'Use YYYY-MM-DD.']);
    }
    if ($upToToday && $d > todayISO()) {
        ApiV2::fail('VALIDATION', [$key => 'A day up to today.']);
    }
    return $d;
}

/** csv / pdf (other than the chalani) also need reports.export. */
function p4_format(array $q): string
{
    $f = OpsExport::format($q);
    if ($f !== 'json' && !Auth::can('reports.export')) {
        ApiV2::fail('FORBIDDEN', [], 'Downloads need the reports.export permission.', 'डाउनलोड गर्ने अनुमति छैन।');
    }
    return $f;
}

/** A refusal of a wrapped service as a v2 error (its own bilingual text kept). */
function p4_refuse(Throwable $e): never
{
    $status = 422;
    $field  = '';
    if ($e instanceof OpsError) {
        $status = $e->http;
        $field  = $e->field;
    } elseif ($e instanceof BranchCashError || (class_exists('CounterFormError', false) && $e instanceof CounterFormError)) {
        $status = $e->http;
        $field  = $e->why;
    } else {
        throw $e;
    }
    $msg = $e->getMessage();
    [$ne, $en] = str_contains($msg, ' · ') ? explode(' · ', $msg, 2) : [$msg, $msg];
    $code = match (true) {
        $status === 401 => 'AUTH_REQUIRED',
        $status === 403 => 'FORBIDDEN',
        $status === 404 => 'NOT_FOUND',
        $status === 409 => 'CONFLICT',
        $status === 413 => 'TOO_LARGE',
        $status === 415 => 'VALIDATION',
        $status >= 500  => 'UNAVAILABLE',
        default         => 'VALIDATION',
    };
    $fields = $code === 'VALIDATION' ? [($field !== '' ? $field : 'input') => $en] : [];
    ApiV2::fail($code, $fields, $en, $ne, $status === 415 ? 422 : $status);
}

/** JSON or form body (a multipart POST arrives in $_POST). @return array<string,mixed> */
function p4_body(): array
{
    if ($_POST !== []) {
        return $_POST;
    }
    $b = ApiV2::body();
    return is_array($b) ? $b : [];
}

/* ---------------------------------------------------------------- chalani / manifest */

/** The departures of a day, to pick a manifest from. */
function v2_opsDepartures(array $ctx): array
{
    p4_on();
    p4_unscoped();
    $day = p4_day($ctx['query']);
    $rows = Database::fetchAll(
        "SELECT s.id, s.travel_date, s.status, s.slot, r.route_code, r.from_city, r.to_city,
                COALESCE(s.dep_time_override, r.dep_time) AS dep_time, COALESCE(s.bus_id, r.bus_id) AS bus_id,
                bu.bus_number, bu.bus_name,
                (SELECT COUNT(*) FROM booking_passengers bp JOIN booking_legs bl ON bl.id = bp.leg_id JOIN bookings b ON b.id = bp.booking_id
                  WHERE bl.schedule_id = s.id AND b.status IN ('confirmed','pending','completed')) AS pax
           FROM schedules s JOIN routes r ON r.id = s.route_id
           LEFT JOIN buses bu ON bu.id = COALESCE(s.bus_id, r.bus_id)
          WHERE s.travel_date = :d AND r.is_active = 1
          ORDER BY dep_time, s.route_id, s.slot", ['d' => $day]);
    return ['date' => $day, 'departures' => array_map(static fn(array $s): array => [
        'schedule_id' => (int) $s['id'], 'route' => (string) $s['route_code'], 'from' => (string) $s['from_city'], 'to' => (string) $s['to_city'],
        'dep_time' => substr((string) $s['dep_time'], 0, 5), 'status' => (string) $s['status'], 'slot' => (int) $s['slot'],
        'bus_id' => $s['bus_id'] !== null ? (int) $s['bus_id'] : null,
        'bus' => trim((string) ($s['bus_name'] ?? '') . ' · ' . (string) ($s['bus_number'] ?? ''), ' ·'), 'pax' => (int) $s['pax'],
    ], $rows)];
}

/** Short place name of a boarding label ("Surat [x] @ 6 pm (y)" -> "Surat"), as the chalani prints it. */
function p4_place(string $label): string
{
    $s = (string) preg_replace('/\s*\[[^\]]*\]\s*/u', ' ', $label);
    $s = (string) preg_replace('/\s*@.*$/u', '', $s);
    $s = (string) preg_replace('/\s*\(.*?\)\s*/u', ' ', $s);
    $s = trim((string) preg_replace('/\s{2,}/u', ' ', $s), " \t·");
    return $s !== '' ? $s : trim($label);
}

/** The chalani of one departure (bus + date), optionally one pickup place / one desk's copy. */
function v2_opsManifest(array $ctx): array
{
    p4_on();
    p4_unscoped();
    require_once INCLUDE_PATH . '/chalanipng.php';
    require_once INCLUDE_PATH . '/chalanistrip.php';
    $q = $ctx['query'];
    if (!ChalaniStrip::mayExport()) {
        ApiV2::fail('FORBIDDEN');
    }
    $sid = ApiV2::int($q, 'schedule_id');
    if ($sid <= 0) {
        $busId = ApiV2::int($q, 'bus_id');
        if ($busId <= 0 || trim((string) ($q['date'] ?? '')) === '') {
            ApiV2::fail('VALIDATION', ['schedule_id' => 'Give schedule_id, or date + bus_id.']);
        }
        $day = p4_day($q);
        $ids = array_map(static fn(array $r): int => (int) $r['id'], Database::fetchAll(
            'SELECT s.id FROM schedules s JOIN routes r ON r.id = s.route_id
              WHERE s.travel_date = :d AND COALESCE(s.bus_id, r.bus_id) = :b AND r.is_active = 1 ORDER BY s.id', ['d' => $day, 'b' => $busId]));
        if ($ids === []) {
            ApiV2::fail('NOT_FOUND', [], 'No departure of that bus on that day.');
        }
        if (count($ids) > 1) {
            ApiV2::fail('VALIDATION', ['schedule_id' => 'That bus runs ' . count($ids) . ' departures that day: ' . implode(', ', $ids) . '. Give schedule_id.']);
        }
        $sid = $ids[0];
    }
    $trip = Database::fetch(
        "SELECT s.id, s.travel_date, s.status, r.route_code, r.from_city, r.to_city,
                COALESCE(s.dep_time_override, r.dep_time) AS dep_time, COALESCE(s.bus_id, r.bus_id) AS bus_id,
                bu.bus_number, bu.bus_name
           FROM schedules s JOIN routes r ON r.id = s.route_id
           LEFT JOIN buses bu ON bu.id = COALESCE(s.bus_id, r.bus_id)
          WHERE s.id = :s AND r.is_active = 1", ['s' => $sid]);
    if ($trip === null) {
        ApiV2::fail('NOT_FOUND', [], 'Departure not found.');
    }
    $desk  = ChalaniPng::deskCode(ApiV2::str($q, 'desk', 16));
    $place = trim(ApiV2::str($q, 'place', 80));
    $fmt   = OpsExport::format($q);

    /* the official chalani PDF of the whole bus (or a desk's copy): ChalaniPdf, the same file the office prints */
    if ($fmt === 'pdf' && $place === '') {
        require_once INCLUDE_PATH . '/pdf.php';
        require_once INCLUDE_PATH . '/chalanipdf.php';
        $sheet = ChalaniPng::sheetFor($sid, $desk);
        if ($sheet === null) {
            ApiV2::fail('NOT_FOUND');
        }
        ChalaniPdf::send($sheet['trip'], $sheet['rows'], $sheet['date'], $sheet['totals'], $sheet['fmt']);
        exit;
    }

    $dm    = ChalaniPng::departureMoney($sid, null, 'stop', $desk);
    $strip = ChalaniStrip::fromDm($dm);
    $pmBook = (array) $dm['pmBook'];
    $places = [];
    $rows   = [];
    foreach ((array) $dm['rows'] as $r) {
        $pl = p4_place((string) ($r['boarding_stop'] ?? ''));
        $places[$pl] ??= ['no' => count($places) + 1, 'place' => $pl, 'pax' => 0, 'seats' => []];
        $places[$pl]['pax']++;
        $places[$pl]['seats'][] = (string) $r['seat_no'];
        $line = $strip['rows'][(int) $r['pax_id']] ?? ChalaniStrip::row([], 'due');
        $bd   = ChalaniStrip::badge((string) $line['mode'], (bool) $line['paid'], ((float) $line['markedCash'] + (float) $line['markedOnline']) > 0.0);
        $rows[] = [
            'pax_id' => (int) $r['pax_id'], 'seat' => (string) $r['seat_no'], 'name' => (string) $r['full_name'],
            'age' => $r['age'] !== null ? (int) $r['age'] : null, 'gender' => (string) ($r['gender'] ?? ''),
            'phone' => (string) ($r['contact_phone'] ?? ''), 'pnr' => (string) $r['pnr'], 'ticket' => (string) ($r['ticket_number'] ?? ''),
            'place_no' => $places[$pl]['no'], 'place' => $pl, 'boarding' => (string) ($r['boarding_stop'] ?? ''), 'drop' => p4_place((string) ($r['drop_stop'] ?? '')),
            'sold_by' => trim((string) ($r['agent_name'] ?? '')), 'booking_status' => (string) $r['booking_status'],
            'boarded' => !empty($r['boarded_at']),
            'pay' => ['mode' => (string) $line['mode'], 'paid' => (bool) $line['paid'], 'label_ne' => $bd['ne'], 'label_en' => $bd['en'],
                      'amount' => round((float) $line['amount'], 2), 'cash' => round((float) $line['cash'], 2),
                      'online' => round((float) $line['online'], 2), 'due' => round((float) $line['due'], 2)],
            '_r' => $r,
        ];
    }
    if ($place !== '') {
        $want = ctype_digit($place) ? (int) $place : 0;
        $rows = array_values(array_filter($rows, static fn(array $x): bool => $want > 0 ? $x['place_no'] === $want : mb_strtolower($x['place']) === mb_strtolower($place)));
        $payMark = static fn(array $r): array => ['mode' => (string) ($pmBook[(int) ($r['booking_id'] ?? 0)] ?? 'due')];
        $strip = ChalaniStrip::fromRows(array_map(static fn(array $x): array => $x['_r'], $rows), $dm['money'], $payMark);
    }
    foreach ($rows as &$x) { unset($x['_r']); }
    unset($x);
    $sum = ['passengers' => (int) $strip['passengers'], 'amount' => $strip['amount'], 'cash' => $strip['cash'], 'online' => $strip['online'],
            'due' => $strip['due'], 'due_pax' => (int) $strip['dueN'], 'other' => $strip['other'], 'currency' => 'INR'];
    $tripOut = ['schedule_id' => $sid, 'date' => (string) $trip['travel_date'], 'route' => (string) $trip['route_code'],
                'from' => (string) $trip['from_city'], 'to' => (string) $trip['to_city'], 'dep_time' => substr((string) $trip['dep_time'], 0, 5),
                'bus_id' => $trip['bus_id'] !== null ? (int) $trip['bus_id'] : null,
                'bus' => trim((string) ($trip['bus_name'] ?? '') . ' · ' . (string) ($trip['bus_number'] ?? ''), ' ·'), 'status' => (string) $trip['status']];
    $stem = 'chalani-' . $tripOut['date'] . '-' . $tripOut['route'] . ($place !== '' ? '-' . $place : '');
    if ($fmt === 'csv') {
        OpsExport::csv($stem, ['Seat', 'Name', 'Age', 'Gender', 'Phone', 'PNR', 'Ticket', 'Place no', 'Place', 'Drop', 'Sold by', 'Pay', 'Amount', 'Cash', 'Online', 'Due', 'Boarded'],
            array_map(static fn(array $x): array => [$x['seat'], $x['name'], $x['age'] ?? '', $x['gender'], $x['phone'], $x['pnr'], $x['ticket'], $x['place_no'],
                $x['place'], $x['drop'], $x['sold_by'], $x['pay']['label_en'], $x['pay']['amount'], $x['pay']['cash'], $x['pay']['online'], $x['pay']['due'],
                $x['boarded'] ? 'yes' : ''], $rows));
    }
    if ($fmt === 'pdf') {
        OpsExport::pdf($stem, 'Chalani · ' . $tripOut['from'] . ' - ' . $tripOut['to'], $tripOut['date'] . ' · ' . $tripOut['bus'] . ' · ' . $place,
            [['Seat', 40], ['Name', 150], ['Age', 30, 'C'], ['Phone', 80], ['PNR', 80], ['Place', 110], ['Drop', 100], ['Pay', 80], ['Amount', 55, 'R'], ['Due', 45, 'R']],
            array_map(static fn(array $x): array => [$x['seat'], $x['name'], (string) ($x['age'] ?? ''), $x['phone'], $x['pnr'], $x['place'], $x['drop'],
                $x['pay']['label_en'], number_format($x['pay']['amount'], 0), number_format($x['pay']['due'], 0)], $rows),
            [['Passengers', (string) $sum['passengers']], ['Cash', number_format($sum['cash'], 0)], ['Due', number_format($sum['due'], 0)]]);
    }
    return ['trip' => $tripOut, 'desk' => $desk, 'place' => $place, 'summary' => $sum,
            'places' => array_values(array_map(static fn(array $p): array => ['no' => $p['no'], 'place' => $p['place'], 'pax' => $p['pax'], 'seats' => $p['seats']], $places)),
            'passengers' => $rows];
}

/* ---------------------------------------------------------------- counter + HO collection reports */

/** @return array<string,mixed> */
function p4_board_admin(): array
{
    require_once INCLUDE_PATH . '/counterform.php';
    $a = p4_admin();
    if (!BranchCash::mayViewBoard($a)) {
        ApiV2::fail('FORBIDDEN');   // never a counter / agent, whatever they hold (admin/counter-ho-report.php)
    }
    if (!CounterForm::ready()) {
        ApiV2::fail('UNAVAILABLE', [], 'Counter forms are not set up on this server yet.');
    }
    return $a;
}

/** The saved counter forms of a day (one desk or all). */
function v2_opsCounterForms(array $ctx): array
{
    p4_on();
    p4_board_admin();
    $q   = $ctx['query'];
    $day = p4_day($q, 'date', true);
    $fmt = p4_format($q);
    $desk = CounterForm::cleanKey($q['desk'] ?? '');
    $formId = ApiV2::int($q, 'form_id');
    if ($formId > 0) {
        $r = CounterForm::get($formId);
        if ($r === null) {
            ApiV2::fail('NOT_FOUND');
        }
        if ($fmt === 'pdf') {
            require_once INCLUDE_PATH . '/counterformpdf.php';
            $d = CounterForm::normalize(is_array($r['data']) ? $r['data'] : []);
            OpsExport::sendPdf(CounterFormPdf::counter($d), 'SHG-Counter-Account-' . (string) $r['desk_key'] . '-' . (string) $r['form_date']);
        }
        return ['form' => CounterForm::view($r)];
    }
    $forms = CounterForm::listDay($day, $desk !== '' ? $desk : null);
    $tot = ['forms' => count($forms), 'pax' => 0, 'net' => 0.0, 'cash' => 0.0, 'online' => 0.0, 'expenses' => 0.0, 'handover' => 0.0, 'left' => 0.0];
    $out = [];
    foreach ($forms as $f) {
        foreach (['pax', 'net', 'cash', 'online', 'expenses', 'handover', 'left'] as $k) {
            $tot[$k] = is_int($tot[$k]) ? $tot[$k] + (int) $f[$k] : round($tot[$k] + (float) $f[$k], 2);
        }
        unset($f['data']);
        $out[] = $f;
    }
    $stem = 'counter-forms-' . $day . ($desk !== '' ? '-' . $desk : '');
    $head = ['Date', 'Desk', 'Bus', 'Status', 'Filled by', 'Pax', 'Net fare', 'Cash', 'Online', 'Expenses', 'Handover', 'Cash left', 'Updated at'];
    $cells = array_map(static fn(array $f): array => [$f['day'], $f['desk'], $f['bus'], $f['statusEn'], $f['filledBy'], $f['pax'], $f['net'], $f['cash'],
        $f['online'], $f['expenses'], $f['handover'], $f['left'], $f['updatedAt']], $out);
    if ($fmt === 'csv') {
        OpsExport::csv($stem, $head, $cells);
    }
    if ($fmt === 'pdf') {
        OpsExport::pdf($stem, 'Counter forms · दैनिक काउन्टर हिसाब', $day,
            [['Desk', 60], ['Bus', 55], ['Status', 70], ['Filled by', 110], ['Pax', 35, 'R'], ['Net', 65, 'R'], ['Cash', 65, 'R'], ['Online', 65, 'R'],
             ['Expenses', 65, 'R'], ['Handover', 65, 'R'], ['Left', 65, 'R'], ['Updated', 50]],
            array_map(static fn(array $c): array => array_slice($c, 1), $cells), [],
            ['Total', '', '', '', (string) $tot['pax'], number_format($tot['net'], 2), number_format($tot['cash'], 2), number_format($tot['online'], 2),
             number_format($tot['expenses'], 2), number_format($tot['handover'], 2), number_format($tot['left'], 2), '']);
    }
    return ['date' => $day, 'desk' => $desk, 'forms' => $out, 'totals' => $tot];
}

/** The head office daily collection report of a day (+ bus). */
function v2_opsHoReport(array $ctx): array
{
    p4_on();
    p4_board_admin();
    $q   = $ctx['query'];
    $day = p4_day($q, 'date', true);
    $fmt = p4_format($q);
    $bus = strtoupper(trim(ApiV2::str($q, 'bus', 16)));
    $bus = $bus !== '' && CounterForm::busByCode($bus) !== null ? $bus : '';
    $st  = CounterForm::hoState($day, $bus);
    $d   = $st['data'];
    $stem = 'SHG-Daily-Collection-Report-' . $day . ($bus !== '' ? '-' . $bus : '');
    if ($fmt === 'pdf') {
        require_once INCLUDE_PATH . '/counterformpdf.php';
        OpsExport::sendPdf(CounterFormPdf::ho($d), $stem);
    }
    $rows = array_values(array_filter((array) $d['rows'], static fn(array $r): bool => (string) $r['desk'] !== '' || (string) $r['name'] !== ''));
    if ($fmt === 'csv') {
        $n = static fn($v): string => $v === null ? '' : (string) $v;
        $cells = array_map(static fn(array $r): array => [$day, $r['desk'], $r['name'], (int) $r['forms'], $n($r['pax']), $n($r['cash']), $n($r['online']),
            $n($r['discount']), $n($r['expenses']), $n($r['handover']), $n($r['total'])], $rows);
        $t = (array) $d['tot'];
        $cells[] = [$day, 'TOTAL', '', '', $n($t['pax']), $n($t['cash']), $n($t['online']), $n($t['discount']), $n($t['expenses']), $n($t['handover']), $n($t['total'])];
        OpsExport::csv($stem, ['Date', 'Desk', 'Counter', 'Forms', 'Pax', 'Cash', 'Online', 'Discount', 'Expenses', 'Handover', 'Collection'], $cells);
    }
    return ['date' => $day, 'bus' => $bus, 'status' => $st['status'], 'status_ne' => $st['statusNe'], 'status_en' => $st['statusEn'],
            'saved' => (bool) $st['saved'], 'forms_changed' => (bool) $st['formsChanged'],
            'prepared_by' => $st['preparerName'], 'checked_by' => $st['checkerName'], 'approved_by' => $st['approverName'],
            'rows' => $rows, 'totals' => $d['tot'], 'locations' => $d['locs'], 'extra' => $d['extra'], 'extra_total' => $d['extra_total'],
            'summary' => $d['sum'], 'forms' => (int) $d['forms']];
}

/** The day-close board: every desk's register, expenses, handover, count and check status. */
function v2_opsDayClose(array $ctx): array
{
    p4_on();
    p4_board_admin();
    $q   = $ctx['query'];
    $day = p4_day($q, 'date', true);
    $fmt = p4_format($q);
    if (!BranchCash::ready()) {
        ApiV2::fail('UNAVAILABLE', [], 'The day account is not set up on this server yet.');
    }
    $board = BranchCash::board($day);
    $desk  = strtoupper(trim(ApiV2::str($q, 'desk', 24)));
    if ($desk !== '') {
        $board['rows'] = array_values(array_filter($board['rows'], static fn(array $r): bool => (string) $r['key'] === $desk));
    }
    if ($fmt === 'csv') {
        $all = BranchCash::csvRows($board);
        OpsExport::csv('day-close-' . $day . ($desk !== '' ? '-' . $desk : ''), array_map('strval', $all[0]), array_slice($all, 1));
    }
    if ($fmt === 'pdf') {
        OpsExport::pdf('day-close-' . $day, 'Day close · आजको हिसाब', $day . ' · ' . (string) $board['bs'],
            [['Desk', 120], ['Status', 70], ['Tickets', 45, 'R'], ['Cash', 70, 'R'], ['Online', 70, 'R'], ['Expenses', 65, 'R'], ['Handed', 65, 'R'],
             ['Counted', 65, 'R'], ['Variance', 60, 'R'], ['By', 90]],
            array_map(static fn(array $r): array => [$r['label'], $r['statusEn'], (string) $r['tickets'], number_format((float) $r['cash'], 2),
                number_format((float) $r['online'], 2), number_format((float) $r['expenses'], 2), number_format((float) $r['handed'], 2),
                $r['counted'] === null ? '' : number_format((float) $r['counted'], 2), $r['variance'] === null ? '' : number_format((float) $r['variance'], 2),
                $r['makerName']], $board['rows']));
    }
    $keep = ['key', 'label', 'isDesk', 'currency', 'status', 'statusNe', 'statusEn', 'noEntry', 'tickets', 'pax', 'cash', 'online', 'discount', 'cod',
             'pending', 'drawer', 'expenses', 'handed', 'opening', 'left', 'counted', 'variance', 'verdict', 'makerName', 'submittedAt', 'verifiedBy',
             'approvedBy', 'returnReason', 'lines'];
    return ['date' => $day, 'bs' => $board['bs'], 'desk' => $desk,
            'rows' => array_map(static fn(array $r): array => array_intersect_key($r, array_flip($keep)), $board['rows']),
            'totals' => $board['totals'], 'categories' => $board['categories'], 'handover' => $board['handover']];
}

/* ---------------------------------------------------------------- refund list (READ ONLY) */

/**
 * What still needs settling by hand: refunds (pending by default) or the open cancel requests.
 * There is no write route: the owner settles on the refund desk.
 */
function v2_opsRefunds(array $ctx): array
{
    p4_on();
    p4_unscoped();
    $q      = $ctx['query'];
    $fmt    = p4_format($q);
    $kind   = (string) ($q['kind'] ?? 'refunds') === 'requests' ? 'requests' : 'refunds';
    $status = (string) ($q['status'] ?? 'pending');
    if ($kind === 'refunds' && !in_array($status, OpsRefunds::STATUSES, true)) {
        ApiV2::fail('VALIDATION', ['status' => 'pending | denied | processed']);
    }
    $limit  = $fmt === 'json' ? ApiV2::limit(50) : 1000;
    $after  = $fmt === 'json' ? ApiV2::afterId() : null;
    $rows   = $kind === 'requests'
        ? OpsRefunds::requests($after, $limit)
        : OpsRefunds::bookings($status, $after, $limit, (string) ($q['from'] ?? ''), (string) ($q['to'] ?? ''));
    $rows = $fmt === 'json' ? ApiV2::page($rows, $limit) : array_slice($rows, 0, $limit);
    $stem = 'refunds-' . ($kind === 'requests' ? 'cancel-requests' : $status) . '-' . todayISO();
    $flat = static fn(array $r): array => [
        $r['pnr'], (string) ($r['trip']['date'] ?? ''), $r['booking_status'], $r['refund_status'], $r['amount']['paid'], $r['amount']['refund'],
        $r['paid_by']['name'], $r['paid_by']['seller'], $r['paid_by']['channel'], $r['how']['method'], $r['how']['payment_status'], $r['how']['ref'],
        $r['contact']['phone'], $kind === 'requests' ? $r['asks'] . ' · ' . $r['detail'] : $r['reason'], $kind === 'requests' ? $r['requested_at'] : $r['cancelled_at'],
    ];
    if ($fmt === 'csv') {
        OpsExport::csv($stem, ['PNR', 'Travel date', 'Booking', 'Refund status', 'Paid INR', 'Refund INR', 'Passenger', 'Sold by', 'Channel',
            'Paid how', 'Payment status', 'Payment ref', 'Contact', $kind === 'requests' ? 'Request' : 'Reason', $kind === 'requests' ? 'Requested at' : 'Cancelled at'],
            array_map($flat, $rows));
    }
    if ($fmt === 'pdf') {
        $sum = 0.0;
        foreach ($rows as $r) { $sum += (float) $r['amount']['refund']; }
        OpsExport::pdf($stem, $kind === 'requests' ? 'Cancel requests · रद्द अनुरोध' : 'Refunds · फिर्ता (' . $status . ')', 'Settled by hand by the owner - this list changes nothing',
            [['PNR', 75], ['Travel', 55], ['Paid', 55, 'R'], ['Refund', 55, 'R'], ['Passenger', 110], ['Sold by', 90], ['How', 55], ['Ref', 75], ['Contact', 75], ['Reason', 120]],
            array_map(static fn(array $r): array => [$r['pnr'], (string) ($r['trip']['date'] ?? ''), number_format((float) $r['amount']['paid'], 0),
                number_format((float) $r['amount']['refund'], 0), $r['paid_by']['name'], $r['paid_by']['seller'], $r['how']['method'], $r['how']['ref'],
                $r['contact']['phone'], $kind === 'requests' ? $r['asks'] : $r['reason']], $rows),
            [], ['Total', '', '', number_format($sum, 0), '', '', '', '', '', '']);
    }
    return ['kind' => $kind, 'status' => $kind === 'refunds' ? $status : 'requested', 'summary' => OpsRefunds::summary(), 'read_only' => true, 'items' => $rows];
}

/* ---------------------------------------------------------------- expenses */

/** The day's expenses: desk / office day-account lines + trip costs (office: every desk; a counter: its own). */
function v2_opsExpenses(array $ctx): array
{
    p4_on();
    require_once INCLUDE_PATH . '/branchcash.php';
    $a   = p4_admin();
    p4_day_account($a);
    $q   = $ctx['query'];
    $day = p4_day($q, 'date', true);
    $fmt = p4_format($q);
    $asked = strtoupper(trim(ApiV2::str($q, 'desk', 24)));
    if (BranchCash::mayViewBoard($a)) {
        $desk = $asked !== '' ? $asked : null;
    } else {
        $desk = CounterShift::dayKeyFor((int) $a['id']);
        if ($asked !== '' && $asked !== $desk) {
            ApiV2::fail('FORBIDDEN', [], 'Your own desk only.', 'आफ्नै काउन्टरको मात्र।');
        }
    }
    $x = OpsExpense::day($day, $desk);
    $stem = 'expenses-' . $day . ($desk !== null ? '-' . $desk : '');
    $flat = [];
    foreach ($x['lines'] as $l) {
        $flat[] = [$day, 'desk', $l['desk'], $l['category_en'], $l['amount'], $l['currency'], $l['amount_inr'], $l['note'], $l['by'], $l['has_photo'] ? 'yes' : '', $l['id']];
    }
    foreach ($x['trips'] as $t) {
        $flat[] = [$day, $t['from_crew'] ? 'crew' : 'trip', $t['bus'], $t['category'], $t['amount'], $t['currency'], $t['amount_inr'], $t['note'], $t['by'], $t['has_receipt'] ? 'yes' : '', $t['id']];
    }
    if ($fmt === 'csv') {
        OpsExport::csv($stem, ['Date', 'Where', 'Desk / bus', 'Kind', 'Amount', 'Currency', 'Amount INR', 'Note', 'By', 'Photo', 'Id'], $flat);
    }
    if ($fmt === 'pdf') {
        OpsExport::pdf($stem, 'Expenses · खर्च', $day,
            [['Where', 45], ['Desk / bus', 90], ['Kind', 90], ['Amount', 65, 'R'], ['Cur', 35], ['INR', 65, 'R'], ['Note', 210], ['By', 100], ['Photo', 35]],
            array_map(static fn(array $f): array => [$f[1], $f[2], $f[3], number_format((float) $f[4], 2), $f[5], number_format((float) $f[6], 2), $f[7], $f[8], $f[9]], $flat),
            [], ['Total', '', '', '', '', number_format((float) $x['totals']['all_inr'], 2), '', '', '']);
    }
    $x['photo_on'] = OpsExpense::photoOn();
    return $x;
}

/** A desk / office expense with a bill photo (multipart: photo + fields; client_uuid makes a resend the same line). */
function v2_opsExpenseAdd(array $ctx): array
{
    p4_on();
    require_once INCLUDE_PATH . '/branchcash.php';
    $a = p4_admin();
    p4_day_account($a);
    $in = p4_body();
    try {
        $line = OpsExpense::addWithPhoto($a, $in, isset($_FILES['photo']) && is_array($_FILES['photo']) ? $_FILES['photo'] : null);
    } catch (OpsError | BranchCashError $e) {
        p4_refuse($e);
    }
    return ['line' => $line];
}

/** The photo of one expense line, streamed behind the login. */
function v2_opsExpensePhoto(array $ctx): array
{
    p4_on();
    $a = p4_admin();
    p4_day_account($a);
    $f = OpsExpense::photoFile($a, (int) ($ctx['params']['id'] ?? 0));
    if ($f === null) {
        ApiV2::fail('NOT_FOUND');
    }
    p4_send_photo($f, 'expense-' . (int) $ctx['params']['id']);
}

/* ---------------------------------------------------------------- crew */

function v2_opsCrew(array $ctx): array
{
    p4_on();
    p4_unscoped();
    $q   = $ctx['query'];
    $day = p4_day($q);
    $fmt = p4_format($q);
    $x = OpsCrew::day($day);
    $cells = array_map(static fn(array $d): array => [$d['date'], $d['dep_time'], $d['route'], $d['bus'], $d['driver']['name'], $d['driver']['phone'], $d['driver']['source'], $d['schedule_id']], $x['departures']);
    if ($fmt === 'csv') {
        OpsExport::csv('crew-' . $day, ['Date', 'Time', 'Route', 'Bus', 'Driver', 'Phone', 'From', 'Schedule id'], $cells);
    }
    if ($fmt === 'pdf') {
        OpsExport::pdf('crew-' . $day, 'Crew · चालक दल', $day, [['Time', 45], ['Route', 70], ['Bus', 150], ['Driver', 150], ['Phone', 100], ['From', 60], ['Id', 50, 'R']],
            array_map(static fn(array $c): array => array_slice($c, 1), $cells));
    }
    return $x;
}

function v2_opsCrewAssign(array $ctx): array
{
    p4_on();
    $a  = p4_admin();
    $in = p4_body();
    if (!isset($in['driver_id']) || !is_numeric($in['driver_id'])) {
        ApiV2::fail('VALIDATION', ['driver_id' => 'A driver id, or 0 to unassign.']);
    }
    try {
        return OpsCrew::assignTrip($a, ApiV2::int($in, 'schedule_id'), ApiV2::int($in, 'driver_id'));
    } catch (OpsError $e) {
        p4_refuse($e);
    }
}

function v2_opsCrewBus(array $ctx): array
{
    p4_on();
    $a  = p4_admin();
    $in = p4_body();
    if (!isset($in['bus_id']) || !is_numeric($in['bus_id'])) {
        ApiV2::fail('VALIDATION', ['bus_id' => 'A bus id, or 0 for none.']);
    }
    try {
        return OpsCrew::setBus($a, ApiV2::int($in, 'driver_id'), ApiV2::int($in, 'bus_id'));
    } catch (OpsError $e) {
        p4_refuse($e);
    }
}

/* ---------------------------------------------------------------- maintenance */

function p4_maint_ready(): void
{
    if (!VehicleMaint::ready()) {
        ApiV2::fail('UNAVAILABLE', [], 'The maintenance log is not set up on this server yet.');
    }
}

function v2_opsMaintList(array $ctx): array
{
    p4_on();
    p4_maint_ready();
    $q   = $ctx['query'];
    $fmt = p4_format($q);
    foreach (['from', 'to'] as $k) {
        if (trim((string) ($q[$k] ?? '')) !== '' && !Security::isValidDate((string) $q[$k])) {
            ApiV2::fail('VALIDATION', [$k => 'Use YYYY-MM-DD.']);
        }
    }
    $limit = $fmt === 'json' ? ApiV2::limit(50) : 2000;
    $after = $fmt === 'json' ? ApiV2::afterId() : null;
    $bus   = ApiV2::int($q, 'bus_id');
    $rows  = VehicleMaint::list($bus > 0 ? $bus : null, (string) ($q['from'] ?? ''), (string) ($q['to'] ?? ''), $after, $limit);
    $rows  = $fmt === 'json' ? ApiV2::page($rows, $limit) : array_slice($rows, 0, $limit);
    $stem  = 'maintenance-' . todayISO();
    if ($fmt === 'csv') {
        OpsExport::csv($stem, ['Date', 'Bus', 'Km', 'Kind', 'Cost', 'Currency', 'Note', 'By', 'Photo', 'Id'],
            array_map(static fn(array $r): array => [$r['date'], $r['bus'], $r['km'] ?? '', $r['type_en'], $r['cost'], $r['currency'], $r['note'], $r['by'], $r['has_photo'] ? 'yes' : '', $r['id']], $rows));
    }
    if ($fmt === 'pdf') {
        $t = VehicleMaint::totals($rows);
        OpsExport::pdf($stem, 'Bus maintenance · मर्मत', (string) ($q['from'] ?? '') . ' - ' . (string) ($q['to'] ?? ''),
            [['Date', 60], ['Bus', 150], ['Km', 60, 'R'], ['Kind', 80], ['Cost', 70, 'R'], ['Cur', 35], ['Note', 220], ['By', 95]],
            array_map(static fn(array $r): array => [$r['date'], $r['bus'], $r['km'] === null ? '' : (string) $r['km'], $r['type_en'], number_format($r['cost'], 2), $r['currency'], $r['note'], $r['by']], $rows),
            array_map(static fn(string $c, float $v): array => ['Total ' . $c, number_format($v, 2)], array_keys($t['cost']), array_values($t['cost'])));
    }
    return ['items' => $rows, 'totals' => VehicleMaint::totals($rows), 'types' => array_map(static fn(array $t): array => ['ne' => $t[0], 'en' => $t[1]], VehicleMaint::TYPES)];
}

function v2_opsMaintAdd(array $ctx): array
{
    p4_on();
    p4_maint_ready();
    $a = p4_admin();
    try {
        $row = VehicleMaint::add($a, p4_body(), isset($_FILES['photo']) && is_array($_FILES['photo']) ? $_FILES['photo'] : null);
    } catch (OpsError $e) {
        p4_refuse($e);
    }
    return ['entry' => $row];
}

function v2_opsMaintRemove(array $ctx): array
{
    p4_on();
    p4_maint_ready();
    $a = p4_admin();
    try {
        $changed = VehicleMaint::remove($a, (int) ($ctx['params']['id'] ?? 0));
    } catch (OpsError $e) {
        p4_refuse($e);
    }
    return ['id' => (int) $ctx['params']['id'], 'removed' => true, 'changed' => $changed];
}

function v2_opsMaintPhoto(array $ctx): array
{
    p4_on();
    p4_maint_ready();
    $f = VehicleMaint::photoFile((int) ($ctx['params']['id'] ?? 0));
    if ($f === null) {
        ApiV2::fail('NOT_FOUND');
    }
    p4_send_photo($f, 'maintenance-' . (int) $ctx['params']['id']);
}
