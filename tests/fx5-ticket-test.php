<?php
/**
 * fx5-ticket-test.php - the fx5 ticket findings (29 Nov 2026).
 *
 *   1. payWords(): a CONFIRMED, not pay-at-boarding ticket with a balance is state 'due'
 *      (तिर्न बाँकी · BALANCE DUE, its own colour) - never "NOT VALID UNTIL APPROVED";
 *      pending stays pending, COD stays board; ticket_due_state_on off = the old words.
 *   2. PDF fare box 'बाँकी रकम' prints the DUE (+ Total / Paid on a part payment).
 *   3. PDF रिपोर्टिङ = pickup - report_before_min (60 by default; was - 30).
 *   4. PDF seat box / stub seat line stay inside their boxes at 5 and 7 berths ("+N").
 *   5. PDF office-contact rows never cross the footer rule (7 pax + note + extras + CORRECTED).
 *   6. NPR sale extras priced in NPR on the PNG line and the PDF line; INR sale unchanged.
 *   7. Ticket::bsDateLabel(), and the BS date on ticket/view.php + verify-ticket.php (source).
 *
 * Seeds its OWN bookings (date 2099-11-29, blocked schedules, names "ZZTEST fx5 ...") in
 * the test DB and removes every row and file at the end. Settings go into Settings'
 * in-memory cache only (reflection); the shared settings table is never written.
 * With FX5_OUT=<dir> the rendered PDFs / PNGs are copied there to be looked at.
 *
 *   php -c .claude/php-dev.ini tests/fx5-ticket-test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/fare.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/booking.php';
if (!class_exists('Boarding')) { require_once INCLUDE_PATH . '/boarding.php'; }
if (!class_exists('CounterDesk') && is_file(INCLUDE_PATH . '/counterdesk.php')) { require_once INCLUDE_PATH . '/counterdesk.php'; }

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l" . ($extra !== '' ? " - $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? " - $extra" : '') . "\n"; }
}

if (!str_contains((string) (defined('DB_NAME') ? DB_NAME : ''), 'test')) {
    echo "  SKIP  not the test database (" . (defined('DB_NAME') ? DB_NAME : '?') . ")\n";
    exit(0);
}

/* In-memory settings only. */
$ref   = new ReflectionClass('Settings');
$cache = $ref->getProperty('cache');
$cache->setAccessible(true);
Settings::get('upi_id');
$orig = $cache->getValue();
$setMem = static function (array $pairs) use ($cache): void {
    $c = $cache->getValue() ?? [];
    foreach ($pairs as $k => [$v, $t]) {
        $c[$k] = ['value' => $v, 'type' => $t, 'public' => false];
    }
    $cache->setValue(null, $c);
    $dec = (new ReflectionClass('Settings'))->getProperty('decoded');
    $dec->setAccessible(true);
    $dec->setValue(null, []);
};
$restoreMem = static function () use ($cache, $orig): void { $cache->setValue(null, $orig); };
$setMem([
    'upi_id'            => ['9104801507.eazypay@icici', 'string'],
    'upi_name'          => ['S HARI GLOBAL PRIVATE LIMITED', 'string'],
    'npr_per_inr'       => ['1.6', 'float'],
    'ticket_npr_primary'=> ['1', 'bool'],
    'report_before_min' => ['60', 'int'],
]);

$out = (string) (getenv('FX5_OUT') ?: '');
if ($out !== '' && !is_dir($out)) { @mkdir($out, 0777, true); }

const FX5_DATE = '2099-11-29';
$made = ['sched' => [], 'book' => []];
$cleanup = static function () use (&$made): void {
    foreach ($made['book'] as $bid => $pnr) {
        $t = Database::fetch('SELECT png_path, pdf_path FROM tickets WHERE booking_id = :b', ['b' => $bid]);
        foreach (['.png', '.pdf', '.png.lock', '.pdf.lock'] as $ext) { @unlink(TICKET_PATH . '/ticket_' . $pnr . $ext); }
        foreach (['png_path', 'pdf_path'] as $c) { if (!empty($t[$c])) { @unlink(TICKET_PATH . '/' . basename((string) $t[$c])); } }
        foreach (['tickets', 'payments', 'booking_passengers', 'booking_seats', 'booking_legs', 'notifications'] as $tb) {
            try { Database::delete($tb, 'booking_id = :b', ['b' => $bid]); } catch (Throwable $e) {}
        }
        try { Database::delete('audit_logs', "entity_type = 'booking' AND entity_id = :p", ['p' => $pnr]); } catch (Throwable $e) {}
        Database::delete('bookings', 'id = :b', ['b' => $bid]);
    }
    $made['book'] = [];
    foreach ($made['sched'] as $sid) {
        try { Database::delete('schedules', 'id = :s', ['s' => $sid]); } catch (Throwable $e) {}
    }
    $made['sched'] = [];
};

$schedFor = static function (int $routeId, string $dep) use (&$made): int {
    for ($slot = 96; $slot >= 60; $slot--) {
        if (Database::scalar('SELECT id FROM schedules WHERE route_id = :r AND travel_date = :d AND slot = :s', ['r' => $routeId, 'd' => FX5_DATE, 's' => $slot]) === null) {
            $id = (int) Database::insert('schedules', ['route_id' => $routeId, 'travel_date' => FX5_DATE, 'slot' => $slot,
                'dep_time_override' => $dep, 'total_seats' => 40, 'status' => 'scheduled', 'is_blocked' => 1]);
            $made['sched'][] = $id;
            return $id;
        }
    }
    throw new RuntimeException('no free schedule slot');
};

/** @param list<string> $seats */
$seed = static function (string $tag, int $routeId, int $sched, string $board, string $drop, array $seats, array $extra = [], float $paidAmt = 0.0) use (&$made): int {
    $n   = count($seats);
    $pnr = 'SHG-2099-' . random_int(50000, 59999);
    $bid = (int) Database::insert('bookings', $extra + ['pnr' => $pnr, 'contact_phone' => '90000305' . str_pad((string) random_int(0, 99), 2, '0', STR_PAD_LEFT),
        'contact_country_code' => '91', 'booking_mode' => 'sharing', 'fare_per_seat' => 2200, 'base_total' => 2200 * $n, 'total_amount' => 2200 * $n,
        'status' => 'confirmed', 'source' => 'admin', 'confirmed_at' => date('Y-m-d H:i:s')]);
    $made['book'][$bid] = $pnr;
    $leg = (int) Database::insert('booking_legs', ['booking_id' => $bid, 'schedule_id' => $sched, 'travel_date' => FX5_DATE,
        'boarding_stop' => $board, 'drop_stop' => $drop, 'fare_per_seat' => 2200, 'seat_count' => $n, 'leg_total' => 2200 * $n]);
    $names = ['Ram Bahadur Thapa', 'Sita Kumari', 'Hari Prasad', 'Gita Devi', 'Krishna Lal', 'Maya Gurung', 'Bishnu Rana', 'Laxmi Sharma'];
    foreach ($seats as $i => $s) {
        Database::insert('booking_seats', ['schedule_id' => $sched, 'seat_no' => $s, 'booking_id' => $bid, 'leg_id' => $leg]);
        Database::insert('booking_passengers', ['booking_id' => $bid, 'leg_id' => $leg, 'passenger_ref' => 'FX5' . $tag . $i . substr($pnr, -4),
            'seat_no' => $s, 'full_name' => 'ZZTEST fx5 ' . $names[$i % 8], 'age' => 30 + $i, 'gender' => $i % 2 ? 'Female' : 'Male', 'is_primary' => $i === 0 ? 1 : 0]);
    }
    if ($paidAmt > 0) {
        Database::insert('payments', ['booking_id' => $bid, 'payment_ref' => 'FX5P' . substr($pnr, -5), 'method' => 'upi', 'mode' => 'utr',
            'amount' => $paidAmt, 'currency' => 'INR', 'status' => 'verified', 'verified_at' => date('Y-m-d H:i:s'), 'utr_number' => '123456789012']);
    }
    return $bid;
};

$load = static function (int $bid): array {
    $m = new ReflectionMethod('Ticket', 'loadBooking');
    $m->setAccessible(true);
    return $m->invoke(null, $bid);
};

/** Render a PDF the way pdfPath() does, with an optional reissue count (CORRECTED strip). */
$renderPdf = static function (int $bid, int $rev = 0) use ($load): string {
    Ticket::pdfPath($bid, true);   // issues the tickets row
    $ticket = Database::fetch('SELECT * FROM tickets WHERE booking_id = :b', ['b' => $bid]) ?? [];
    if ($rev > 0) { $ticket['reissue_count'] = $rev; $ticket['reissued_at'] = date('Y-m-d H:i:s'); }
    $m = new ReflectionMethod('Ticket', 'renderTicketPdf');
    $m->setAccessible(true);
    $path = rtrim(sys_get_temp_dir(), '\\/') . '/fx5-ticket-' . $bid . '-' . $rev . '.pdf';
    $m->invoke(null, $load($bid), $ticket)->save($path);
    return $path;
};

/**
 * Every text show op in the page stream: font, size, x, top (from the page top, as the
 * renderer's y), text (Latin decoded from WinAnsi; CID runs = '<cid>'), offset in the stream.
 *
 * @return array{items: list<array{font:string,size:float,x:float,top:float,text:string,pos:int}>, stream:string}
 */
$parse = static function (string $path): array {
    $raw = (string) file_get_contents($path);
    $H   = (new Pdf())->height();
    $best = '';
    if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $raw, $m)) {
        foreach ($m[1] as $s) {
            $z = @gzuncompress($s);
            $z = $z === false ? $s : $z;
            if (substr_count($z, ' Tj') > substr_count($best, ' Tj')) { $best = $z; }
        }
    }
    $items = [];
    $font = ''; $size = 0.0; $x = 0.0; $by = 0.0;
    if (preg_match_all('/\/(F\d+) ([\d.]+) Tf|([-\d.]+) ([-\d.]+) Td|1 0 0 1 ([-\d.]+) ([-\d.]+) Tm|\(((?:\\\\.|[^\\\\)])*)\) Tj|<([0-9A-F]+)> Tj/', $best, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($mm as $g) {
            if (($g[1][0] ?? '') !== '' && ($g[1][1] ?? -1) >= 0) { $font = $g[1][0]; $size = (float) $g[2][0]; continue; }
            if (isset($g[3]) && $g[3][1] >= 0 && $g[3][0] !== '') { $x = (float) $g[3][0]; $by = (float) $g[4][0]; continue; }
            if (isset($g[5]) && $g[5][1] >= 0 && $g[5][0] !== '') { $x = (float) $g[5][0]; $by = (float) $g[6][0]; continue; }
            $txt = '';
            if (isset($g[7]) && $g[7][1] >= 0) {
                $txt = (string) mb_convert_encoding(stripcslashes($g[7][0]), 'UTF-8', 'Windows-1252');
            } else {
                $txt = '<cid>';
            }
            $items[] = ['font' => $font, 'size' => $size, 'x' => $x, 'top' => $H - $by - 0.8 * $size, 'text' => $txt, 'pos' => (int) $g[0][1]];
        }
    }
    return ['items' => $items, 'stream' => $best];
};
$W  = (new Pdf())->width();
$H  = (new Pdf())->height();
$wOf = static function (string $t, float $sz, string $font): float {
    // the TRUE Helvetica width: one glyph per character ('·' is 278 like '.')
    return (new Pdf())->textWidth((string) preg_replace('/[^\x00-\x7F]/u', 'n', str_replace('·', '.', $t)), $sz, $font);
};

try {
    echo "\n== payWords / extrasLine / helpers (no DB) ==\n";
    $base = ['status' => 'confirmed', 'is_cod' => 0, 'total_amount' => 2500, 'verified_paid' => 1000];
    $w = Ticket::payWords($base);
    $band = implode('', array_column($w['band'], 0));
    check('confirmed + balance -> state due', $w['state'] === 'due', $w['state']);
    check('…band says तिर्न बाँकी · CONFIRMED · BALANCE DUE with the due', str_contains($band, 'तिर्न बाँकी') && str_contains($band, 'BALANCE DUE') && str_contains($band, 'INR 1,500') && !str_contains($band, 'NOT VALID'), $band);
    check('…Nepali run flagged Devanagari, pill + word Nepali first', ($w['band'][0][1] ?? false) === true && str_starts_with($w['word'], 'तिर्न बाँकी') && str_starts_with((string) end($w['pill']), 'BALANCE DUE'), $w['word']);
    $wp = Ticket::payWords(['status' => 'pending'] + $base);
    check('pending online booking: unchanged PAYMENT PENDING', $wp['state'] === 'pending' && implode('', array_column($wp['band'], 0)) === 'PAYMENT PENDING  ·  NOT VALID UNTIL APPROVED');
    $wc = Ticket::payWords(['status' => 'completed'] + $base);
    check('completed (travelled) + balance -> state due too, never NOT VALID', $wc['state'] === 'due' && !str_contains(implode('', array_column($wc['band'], 0)), 'NOT VALID'), $wc['state']);
    check('pay at boarding (COD) stays board', Ticket::payWords(['is_cod' => 1] + $base)['state'] === 'board');
    check('fully paid stays paid', Ticket::payWords(['verified_paid' => 2500] + $base)['state'] === 'paid');
    $wn = Ticket::payWords(['fx_currency' => 'NPR', 'fx_rate' => 1.6, 'fx_total' => 4000, 'counter_code' => 'NPJ', 'entity' => 'NP'] + $base);
    check('NPR sale: the due band in NPR', $wn['state'] === 'due' && str_contains(implode('', array_column($wn['band'], 0)), 'NPR 2,400'), implode('', array_column($wn['band'], 0)));
    $setMem(['ticket_due_state_on' => ['0', 'bool']]);
    check('ticket_due_state_on off -> the old pending words', Ticket::payWords($base)['state'] === 'pending');
    $setMem(['ticket_due_state_on' => ['1', 'bool']]);

    $xb  = ['luggage_pieces' => 2, 'luggage_fee' => 400, 'infant_count' => 1, 'infant_fee' => 100, 'total_amount' => 2200];
    $xn  = $xb + ['fx_currency' => 'NPR', 'fx_rate' => 1.6, 'fx_total' => 3520, 'counter_code' => 'NPJ', 'entity' => 'NP'];
    $png = Ticket::extrasLine($xn);
    $pdf = Ticket::extrasLine($xn, true);
    check('NPR sale extras (PNG line): NPR 640 / NPR 160, no ₹', str_contains($png, 'NPR 640') && str_contains($png, 'NPR 160') && !str_contains($png, '₹'), $png);
    check('NPR sale extras (PDF line): = NPR 640, no INR', str_contains($pdf, '= NPR 640') && str_contains($pdf, '= NPR 160') && !str_contains($pdf, 'INR'), $pdf);
    check('INR sale extras unchanged (₹400 / INR 400)', Ticket::extrasLine($xb) === 'अतिरिक्त सामान 2 थान ₹400  ·  शिशु (काखमा, बर्थ छैन) 1 ₹100'
        && Ticket::extrasLine($xb, true) === 'Extra luggage 2 pc = INR 400  ·  Infant (lap, no berth) 1 = INR 100', Ticket::extrasLine($xb, true));
    $setMem(['ticket_extras_sale_currency_on' => ['0', 'bool']]);
    check('ticket_extras_sale_currency_on off -> INR again', str_contains(Ticket::extrasLine($xn, true), 'INR 400'));
    $setMem(['ticket_extras_sale_currency_on' => ['1', 'bool']]);

    $bs = Ticket::bsDateLabel('2026-11-03');
    check('bsDateLabel: a Devanagari BS date for an AD date', $bs !== '' && preg_match('/\p{Devanagari}/u', $bs) === 1 && str_contains($bs, '२०८३'), $bs);
    check('bsDateLabel: a DATETIME reads its date part, junk -> ""', Ticket::bsDateLabel('2026-11-03 18:00:00') === $bs && Ticket::bsDateLabel('') === '' && Ticket::bsDateLabel('soon') === '');
    check('reportBeforeMin: report_before_min (60)', Ticket::reportBeforeMin() === 60);

    echo "\n== web pages (source) ==\n";
    $view = (string) file_get_contents(ROOT_PATH . '/ticket/view.php');
    $ver  = (string) file_get_contents(ROOT_PATH . '/verify-ticket.php');
    check('ticket/view.php adds the BS date + IST time behind ticket_web_bs_date_on', str_contains($view, 'Ticket::bsDateLabel(') && str_contains($view, 'Ticket::zonedTime(') && str_contains($view, "'ticket_web_bs_date_on', true"));
    check('verify-ticket.php adds the BS date + IST time behind ticket_web_bs_date_on', str_contains($ver, 'Ticket::bsDateLabel(') && str_contains($ver, 'Ticket::zonedTime(') && str_contains($ver, "'ticket_web_bs_date_on', true"));

    $r2 = (int) (Database::scalar("SELECT id FROM routes WHERE route_code = 'r2'") ?? 0);
    if ($r2 === 0) { echo "  SKIP  route r2 missing - the PDF renders are skipped\n"; }
    else {
        $s2 = $schedFor($r2, '18:00:00');
        $P  = $seed('P', $r2, $s2, 'Surat @ 18:00', 'Rupaidiha', ['L3'], [], 1000.0);                  // part paid 1,000 of 2,200
        $F  = $seed('F', $r2, $s2, 'Surat @ 18:00', 'Rupaidiha', ['L5', 'L6', 'L7', 'L8', 'U9']);       // 5 berths, due
        $G  = $seed('G', $r2, $s2, 'Surat @ 18:00', 'Rupaidiha', ['L11', 'L12', 'L13', 'L14', 'L15', 'L16', 'U17'], [
            'ticket_note' => 'Window side please, elderly passenger travelling with family',
            'luggage_pieces' => 2, 'luggage_fee' => 400, 'infant_count' => 1, 'infant_fee' => 0,
        ]);
        $N  = $seed('N', $r2, $s2, 'Surat @ 18:00', 'Rupaidiha', ['L18'], ['counter_code' => 'NPJ', 'entity' => 'NP', 'source' => 'counter',
            'fx_currency' => 'NPR', 'fx_rate' => 1.6, 'fx_total' => 4160, 'total_amount' => 2600, 'luggage_pieces' => 2, 'luggage_fee' => 400]);

        echo "\n== PDF: part-paid fare box + band + reporting time ==\n";
        $pP = $renderPdf($P);
        if ($out !== '') { @copy($pP, $out . '/fx5-P-partpaid.pdf'); }   // before the switch renders below reuse the path
        $iP = $parse($pP)['items'];
        $txt = implode("\n", array_column($iP, 'text'));
        check('P: the band says CONFIRMED · BALANCE DUE, never NOT VALID UNTIL APPROVED', str_contains($txt, 'BALANCE DUE') && !str_contains($txt, 'NOT VALID UNTIL APPROVED'));
        check('P: fare box prints the DUE INR 1,200 (not the total) at 20 pt', (bool) array_filter($iP, static fn(array $i): bool => $i['text'] === 'INR 1,200' && $i['size'] >= 12));
        check('P: …and "Total INR 2,200  -  Paid INR 1,000" under it', str_contains($txt, 'Total INR 2,200  -  Paid INR 1,000'));
        check('P: रिपोर्टिङ 5:00 PM for an 18:00 pickup (60 min), never 5:30 PM', in_array('5:00 PM', array_column($iP, 'text'), true) && !in_array('5:30 PM', array_column($iP, 'text'), true));
        $band = (new ReflectionClass('Ticket'))->getConstant('DUE_RGB');
        $bandOp = sprintf('%.3F %.3F %.3F rg', $band[0] / 255, $band[1] / 255, $band[2] / 255);
        $str = $parse($pP)['stream'];
        check('P: the band is drawn in the due colour (not the pending orange)', str_contains($str, $bandOp) || str_contains($str, sprintf('%.2F %.2F %.2F rg', $band[0] / 255, $band[1] / 255, $band[2] / 255)), $bandOp);
        $setMem(['report_before_min' => ['30', 'int']]);
        $iP30 = $parse($renderPdf($P))['items'];
        check('report_before_min 30 -> 5:30 PM (the column follows the setting)', in_array('5:30 PM', array_column($iP30, 'text'), true));
        $setMem(['report_before_min' => ['60', 'int']]);
        $setMem(['ticket_pdf_due_box_on' => ['0', 'bool']]);
        $iPoff = $parse($renderPdf($P))['items'];
        check('ticket_pdf_due_box_on off -> the total again', in_array('INR 2,200', array_column($iPoff, 'text'), true) && !in_array('INR 1,200', array_column($iPoff, 'text'), true));
        $setMem(['ticket_pdf_due_box_on' => ['1', 'bool']]);

        echo "\n== PDF: seat box + stub at 5 and 7 berths ==\n";
        $tear = 36 + ($W - 72) * 0.68;
        $boxL = $tear - 20 - 112.0; $boxR = $tear - 20;
        $stL  = $tear + 16;         $stR  = 36 + ($W - 72) - 16;
        foreach (['F (5 berths)' => [$F, 0], 'G (7 berths, CORRECTED)' => [$G, 25]] as $lbl => [$bid, $rev]) {
            $p  = $renderPdf($bid, $rev);
            if ($out !== '') { @copy($p, $out . '/fx5-' . substr($lbl, 0, 1) . '.pdf'); }
            $it = $parse($p)['items'];
            $seatItems = array_values(array_filter($it, static fn(array $i): bool => $i['font'] === 'F2' && preg_match('/^[A-Z]\d+( · [A-Z]\d+)*( \+\d+)?$/u', $i['text']) === 1 && $i['x'] > $boxL - 40 && $i['x'] < $boxR));
            $box = $seatItems[0] ?? null;
            $bw  = $box !== null ? $wOf($box['text'], $box['size'], 'F2') : 0.0;
            check("$lbl: seat box text inside the box (" . round($boxL, 1) . '..' . round($boxR, 1) . ')', $box !== null && $box['x'] >= $boxL + 2 && $box['x'] + $bw <= $boxR - 2,
                $box !== null ? $box['text'] . ' @ ' . round($box['x'], 1) . '..' . round($box['x'] + $bw, 1) . ' ' . $box['size'] . 'pt' : 'not found');
            $stub = array_values(array_filter($it, static fn(array $i): bool => str_starts_with($i['text'], 'Seats ')))[0] ?? null;
            $sw2  = $stub !== null ? $wOf($stub['text'], $stub['size'], 'F2') : 0.0;
            check("$lbl: stub seat line between the tear line and the stub edge", $stub !== null && $stub['x'] >= $tear + 2 && $stub['x'] + $sw2 <= $stR + 1,
                $stub !== null ? $stub['text'] . ' @ ' . round($stub['x'], 1) . '..' . round($stub['x'] + $sw2, 1) . ' ' . $stub['size'] . 'pt' : 'not found');
            if ($bid === $G) {
                check('G: seat box text ends "+N" or shows every berth', $box !== null && (str_contains($box['text'], ' +') || substr_count($box['text'], ' · ') === 6), $box['text'] ?? '');
                /* everything drawn before the footer rule ends above it */
                $s     = $parse($p)['stream'];
                $footY = $H - 126;
                $rule  = strpos($s, sprintf('40.00 %.2F m', $H - $footY));
                $over  = array_values(array_filter($it, static fn(array $i): bool => $rule !== false && $i['pos'] < $rule && $i['top'] + $i['size'] * 0.9 > $footY - 1));
                check('G (7 pax + note + extras + CORRECTED): nothing above the footer runs into it', $rule !== false && $over === [],
                    $rule === false ? 'footer rule not found' : implode(' | ', array_map(static fn(array $i): string => $i['text'] . '@' . round($i['top'], 1), $over)));
                $txtG = implode("\n", array_column($it, 'text'));
                check('G: the extras strip and the "+ N more" fold are drawn', str_contains($txtG, 'Extra luggage 2 pc = INR 400') && preg_match('/\+ \d+ more passengers/', $txtG) === 1);
            }
        }

        echo "\n== PDF + PNG: NPR sale extras ==\n";
        $pN = $renderPdf($N);
        $tN = implode("\n", array_column($parse($pN)['items'], 'text'));
        check('N (NPR sale): PDF extras line = NPR 640, no INR 400', str_contains($tN, 'Extra luggage 2 pc = NPR 640') && !str_contains($tN, '= INR 400'));
        $pngN = Ticket::pngPath($N, true);
        $sz = @getimagesize($pngN);
        check('N: the PNG renders', is_array($sz) && $sz[0] === 1080, is_array($sz) ? $sz[0] . 'x' . $sz[1] : 'unreadable');
        if ($out !== '') { @copy($pN, $out . '/fx5-N-npr.pdf'); @copy($pngN, $out . '/fx5-N-npr.png'); @copy(Ticket::pngPath($P, true), $out . '/fx5-P-partpaid.png'); }
        foreach ([$P, $F, $G, $N] as $bid) {
            foreach ([0, 25] as $rev) { @unlink(rtrim(sys_get_temp_dir(), '\\/') . '/fx5-ticket-' . $bid . '-' . $rev . '.pdf'); }
        }
    }

    echo "\n== static ==\n";
    $pdfStamp = (string) (new ReflectionClass('Ticket'))->getConstant('PDF_LAYOUT_CHANGED');
    check('PDF layout stamp moved to 29 Nov (fx5) and is in the past', str_starts_with($pdfStamp, '2026-11-29') && strtotime($pdfStamp) <= time() + 60, $pdfStamp);
    $src = (string) file_get_contents(INCLUDE_PATH . '/ticket.php');
    check('no "- 30 * 60" reporting time left in the PDF', !str_contains($src, "strtotime(\$pickupHHMM) - 30 * 60"));
    check('the "reach early" note is built from report_before_min', str_contains($src, "self::nepaliDigits((string) self::reportBeforeMin()) . ' मिनेट अगाडि"));
} catch (Throwable $e) {
    check('ran without an exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $cleanup();
    $restoreMem();
}

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
