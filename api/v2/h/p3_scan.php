<?php
/**
 * =====================================================================
 *  Part 3 (ag1, 3 Dec 2026): the boarding gate in the staff app.
 *  Switch api_v2_agent_on, permission tickets.scan (the scanner page's).
 *
 *    POST /agent/scan        {code} a scanned QR / barcode text, or {pnr} typed
 *                            -> the gate's verdict (ScanGate::check), audited
 *                               'ticket.scan' exactly like admin/scan.php
 *    POST /agent/scan/board  {code|pnr, override_note?, id_checked?, cash_collected?}
 *                            -> BookingService::markBoarded(), the one write path
 *
 *  The SAME rules as admin/scan.php (shared through includes/scangate.php):
 *  an AGENT login checks / boards a ticket it sold, or any ticket whose SIGNED
 *  code it sends - never a stranger's PNR typed by hand. Wrong date / bus /
 *  cancelled trip needs a written reason; an unsigned on-screen QR needs
 *  id_checked; cash on boarding needs cash_collected. Nothing here cancels,
 *  voids or refunds a ticket.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/p3_lib.php';
require_once INCLUDE_PATH . '/scangate.php';
require_once INCLUDE_PATH . '/paymentrisk.php';   // TicketLive

/**
 * What the request points at: [pnr, qrState|null, via].
 * code = a camera / gun read (classified like the scanner page), pnr = typed.
 *
 * @return array{0:string, 1:?string, 2:string}
 */
function p3_scan_target(array $in): array
{
    $code = (string) (is_scalar($v = p3_in($in, 'code', 'qr')) ? $v : '');
    $pnr = strtoupper(Security::clean((string) (is_scalar($v = p3_in($in, 'pnr')) ? $v : ''), 40));
    if (trim($code) !== '') {
        if (strlen($code) > 2000) {
            ApiV2::fail('VALIDATION', ['code' => 'Too long to be a ticket code.']);
        }
        [$p, $state] = ScanGate::classify($code);
        return [$p, $state, 'qr'];
    }
    if ($pnr === '') {
        ApiV2::fail('VALIDATION', ['code' => 'Send the scanned code, or the PNR.']);
    }
    /* the barcode's text typed by hand / a USB gun proves the ticket in hand, like a scan (admin/scan.php) */
    if (Ticket::looksLikeScanCode($pnr)) {
        $v = Ticket::verifyScanCode($pnr);
        return $v !== null ? [$v, 'signed', 'qr'] : ['', 'forged', 'qr'];
    }
    return [$pnr, null, 'lookup'];
}

/** admin/scan.php's $agentMay: an agent sees its own sale, or a ticket proved by a signed code. */
function p3_scan_agent_may(array $admin, ?array $b, ?string $qrState): bool
{
    if (($admin['role'] ?? '') !== 'agent' || $b === null) {
        return true;
    }
    return (int) ($b['sold_by_admin_id'] ?? 0) === (int) $admin['id'] || $qrState === 'signed';
}

function p3_scan_who(array $admin): string
{
    return (string) (($admin['full_name'] ?? '') ?: ($admin['username'] ?? ('#' . (int) $admin['id'])));
}

/** The booking as the gate shows it (no money beyond the cash to collect). */
function p3_scan_booking(array $b, array $chk): array
{
    $leg = (array) ($chk['leg'] ?? []);
    $names = [];
    foreach ((array) ($b['passengers'] ?? []) as $p) {
        $names[] = ['name' => (string) ($p['full_name'] ?? ''), 'seat' => (string) ($p['seat_no'] ?? ''),
            'gender' => (string) ($p['gender'] ?? ''), 'boarded' => !empty($p['boarded_at'])];
    }
    $pnr = (string) $b['pnr'];
    /* the printed security code + live code only on a green / amber verdict, as the scanner page shows them */
    $show = (string) ($chk['tone'] ?? 'red') !== 'red';
    return [
        'pnr' => $pnr, 'ticket_number' => (string) ($b['ticket_number'] ?? ''), 'status' => (string) ($b['status'] ?? ''),
        'travel_date' => (string) ($leg['travel_date'] ?? ''), 'dep_time' => (string) ($leg['dep_time'] ?? ''),
        'route' => trim((string) ($leg['from_city'] ?? '') . ' → ' . (string) ($leg['to_city'] ?? '')),
        'schedule_id' => (int) ($leg['schedule_id'] ?? 0), 'boarding' => (string) ($leg['boarding_stop'] ?? ''),
        'seats' => (array) ($leg['seats'] ?? ($b['seats'] ?? [])), 'passengers' => $names,
        'scanned_at' => $b['ticket']['scanned_at'] ?? null, 'scan_count' => (int) ($b['ticket']['scan_count'] ?? 0),
        'security_code' => $show ? TicketLive::securityCode($pnr) : null,
        'live_code' => ($show && TicketLive::on()) ? TicketLive::code($pnr) : null, 'live_valid_for' => TicketLive::validFor(),
        'cut_at' => (static fn(array $c): array => ['code' => $c['code'], 'place' => $c['label'], 'kind' => $c['kind']])(CutPlace::of($b)),   // 25 Dec 2026: the counter that cut it
    ];
}

function v2_agentScan(array $ctx): array
{
    $admin = p3_staff();
    $in = ApiV2::body();
    $tripId = (int) (is_numeric($v = p3_in($in, 'trip_id', 'trip')) ? $v : 0);
    [$pnr, $qrState, $via] = p3_scan_target($in);
    $me = p3_scan_who($admin);

    $b = ($pnr !== '' && Security::isValidPnr($pnr) && $qrState !== 'forged') ? BookingService::detail($pnr) : null;
    /* fix (review, 3 Dec): an UNSIGNED code is just the PNR text (anyone can type "SHG-2026-…" into `code`),
       so for an agent it proves nothing: only its own sale or a SIGNED code gets a verdict. */
    if ($b !== null && !p3_scan_agent_may($admin, $b, $qrState)) {
        /* an agent typed someone else's PNR: no verdict, no bell, no audit row (admin/scan.php) */
        ApiV2::fail('FORBIDDEN', ['pnr' => 'Scan the ticket\'s code instead.'],
            'Agents check tickets they sold. For any other ticket, scan its QR / barcode.',
            'आफूले बेचेको टिकट मात्र खोज्न मिल्छ; अरू टिकटको QR क्यामेराले स्क्यान गर्नुहोस्।');
    }

    $chk = null;
    if ($qrState === 'forged') {
        $outcome = 'forged';
    } elseif ($qrState === 'foreign') {
        $outcome = 'foreign';
    } elseif ($b === null) {
        $outcome = 'not_found';
    } else {
        $chk = ScanGate::check($b, $tripId, $qrState);
        $outcome = $chk['outcome'];
    }
    Logger::audit('ticket.scan', 'booking', $pnr !== '' ? $pnr : '-', null, [
        'outcome' => $outcome, 'via' => $via, 'trip' => $tripId, 'flags' => $chk['flags'] ?? [], 'door' => 'api.v2',
    ] + ($b !== null ? ['cut_at' => CutPlace::of($b)['code']] : []), 'Gate scan by ' . $me);
    ScanGate::alert($outcome, $pnr, $me, $tripId);

    $words = ScanGate::WORDS[$outcome] ?? ['', ''];
    return [
        'outcome' => $outcome,
        'tone' => $chk['tone'] ?? 'red',
        'can_board' => (bool) ($chk['canBoard'] ?? false),
        'need_note' => (bool) ($chk['needNote'] ?? false),
        'need_id' => (bool) ($chk['needId'] ?? false),
        'cash_to_collect' => (float) ($chk['cash'] ?? 0),
        'flags' => $chk['flags'] ?? [],
        'qr' => $qrState,
        'headline' => $words[0],
        'subline' => $words[1],
        'booking' => ($b !== null && $chk !== null) ? p3_scan_booking($b, $chk) : null,
    ];
}

function v2_agentScanBoard(array $ctx): array
{
    $admin = p3_staff();
    $in = ApiV2::body();
    $tripId = (int) (is_numeric($v = p3_in($in, 'trip_id', 'trip')) ? $v : 0);
    [$pnr, $qrState, $via] = p3_scan_target($in);
    $me = p3_scan_who($admin);
    $note = Security::clean((string) (is_scalar($v = p3_in($in, 'override_note', 'note')) ? $v : ''), 255);
    $idChecked = !empty(p3_in($in, 'id_checked'));
    $cashCollected = !empty(p3_in($in, 'cash_collected'));

    if ($qrState === 'forged' || $qrState === 'foreign') {
        ScanGate::alert($qrState, $pnr, $me, $tripId);
        ApiV2::fail('SCAN_REFUSED', ['outcome' => $qrState], ScanGate::WORDS[$qrState][1], ScanGate::WORDS[$qrState][0]);
    }
    $b = Security::isValidPnr($pnr) ? BookingService::detail($pnr) : null;
    if ($b === null) {
        ApiV2::fail('NOT_FOUND', ['pnr' => 'Booking not found.']);
    }
    if (!p3_scan_agent_may($admin, $b, $qrState)) {
        ApiV2::fail('FORBIDDEN', ['code' => 'Scan the QR on this ticket first.'],
            'Scan the QR on this ticket first: an agent boards tickets they sold, or ones they scanned.',
            'पहिला टिकटको QR स्क्यान गर्नुहोस्।');
    }
    $chk = ScanGate::check($b, $tripId, $qrState === 'unsigned' ? 'unsigned' : null);
    if (!$chk['canBoard'] && $chk['outcome'] !== 'already') {
        ApiV2::fail('SCAN_REFUSED', ['outcome' => $chk['outcome']],
            (ScanGate::WORDS[$chk['outcome']][0] ?? 'Cannot board') . ' — ' . (ScanGate::WORDS[$chk['outcome']][1] ?? ''));
    }
    if ($chk['needNote'] && mb_strlen($note) < 4) {
        ApiV2::fail('VALIDATION', ['override_note' => 'Write why you are boarding this ticket anyway (wrong date / bus / cancelled trip).'],
            '', 'किन चढाउँदै हुनुहुन्छ, लेख्नुहोस्।');
    }
    if ($chk['needId'] && !$idChecked) {
        ApiV2::fail('VALIDATION', ['id_checked' => 'Check a photo ID first: this QR is not signed.'], '', 'परिचयपत्र जाँचेर टिक गर्नुहोस्।');
    }
    if ($chk['cash'] > 0 && !$cashCollected) {
        ApiV2::fail('VALIDATION', ['cash_collected' => 'Collect ' . inr($chk['cash']) . ' cash first.'], '', 'नगद लिएर टिक गर्नुहोस्।');
    }
    try {
        $boarded = BookingService::markBoarded($pnr, (int) $admin['id']);
    } catch (PDOException $e) {
        throw $e;
    } catch (RuntimeException $e) {
        p3_refuse('SCAN_REFUSED', $e);
    }
    if ($boarded['state'] !== 'boarded') {
        ScanGate::alert('already', $pnr, $me, $tripId);
        ApiV2::fail('SCAN_REFUSED', ['outcome' => 'already', 'scanned_at' => (string) $boarded['scannedAt'], 'scan_count' => (string) $boarded['scanCount']],
            ScanGate::WORDS['already'][1], ScanGate::WORDS['already'][0]);
    }
    if ($chk['needNote']) {
        Logger::audit('ticket.board_override', 'booking', $pnr, null, ['flags' => $chk['flags'], 'trip' => $tripId, 'door' => 'api.v2'], $note);
    }
    if ($chk['cash'] > 0) {
        Logger::audit('ticket.board_cash', 'booking', $pnr, null, ['cash' => $chk['cash'], 'door' => 'api.v2'],
            'Crew ticked cash collected at the gate (' . $me . ') — settle it in Payments → Cash Due');
        require_once INCLUDE_PATH . '/crewboard.php';
        if (($cbk = BookingService::detail($pnr)) !== null) {   // pro1: the same office bell as the driver app
            CrewBoard::cashBell($pnr, (int) $cbk['id'], (string) ($cbk['passengers'][0]['full_name'] ?? ''), [], (float) $chk['cash'], (string) $me);
        }
    }
    if ($chk['needId']) {
        Logger::audit('ticket.board_idcheck', 'booking', $pnr, null, ['src' => 'unsigned', 'door' => 'api.v2'], 'Photo ID checked at the gate by ' . $me);
    }
    return [
        'outcome' => 'boarded', 'pnr' => $pnr, 'boarded_at' => (string) $boarded['scannedAt'], 'scan_count' => (int) $boarded['scanCount'],
        'headline' => 'BOARDED · चढ्यो · सवार', 'subline' => 'Checked in. Do not scan this ticket again.',
    ];
}
