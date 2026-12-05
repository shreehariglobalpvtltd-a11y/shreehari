<?php
/**
 * =====================================================================
 *  ob1-onebook-test.php — one-page ticket, owner 5 Dec 2026:
 *  "Nepal bata kholexi Nepal -> India, India bata kholexi India -> Nepal; najik ko thau;
 *   default = badi aamdani hune thau; har ticket ma mantra; ticket ma pickup ko QR + bank
 *   QR, Android ma GPay / BHIM; WhatsApp navaye admin lai msg".
 *
 *   A helpers: nearFrom (lat,lng parsing), km (great circle)
 *   B nearestDirection: a phone near Nepalgunj -> toIndia, near Surat / Ahmedabad -> toNepal
 *   C customer plan with `near`: nearest stop still ahead + pickWhy 'near' + nearKm; far away -> not 'near'
 *   D customer plan without GPS: the most-earning stop ('popular') or the default; an
 *     explicit boarding -> 'asked'; staff never get an auto pick
 *   E the plan / sale carry the pickup pin (boardingLat / boardingLng) and stops[].lat
 *   F the script: time zone direction, GPS (first tap / allowed), near sent, map + UPI QR,
 *     Android upi:// + iPhone app links, Fonepay for Nepal, mantra (unlock in the tap,
 *     bell, 🔇 switch), ES5
 *   G the API: near passed to the bot, the WhatsApp-not-sent bell (once per PNR, switch)
 *   H the mantra file exists (an MP3)
 *
 *    php -c .claude/php-dev.ini tests/ob1-onebook-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/quickticket.php';
require_once INCLUDE_PATH . '/ticketbot.php';

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 400) : '') . "\n"; }
}
$root = dirname(__DIR__);

/* ---------------- A ---------------- */
echo "A helpers\n";
check('A1 nearFrom parses "lat,lng"', QuickTicket::nearFrom('23.1710,72.6230') === [23.171, 72.623]);
check('A2 nearFrom refuses junk / 0,0 / out of range', QuickTicket::nearFrom('abc') === null && QuickTicket::nearFrom('0,0') === null
    && QuickTicket::nearFrom('95,10') === null && QuickTicket::nearFrom('') === null && QuickTicket::nearFrom('23.1;72.6') === null);
$kmAS = QuickTicket::km([23.0225, 72.5714], [21.1702, 72.8311]);   // Ahmedabad -> Surat ~ 207 km
check('A3 km: Ahmedabad -> Surat about 205-210 km', $kmAS > 200 && $kmAS < 215, (string) $kmAS);

/* ---------------- B ---------------- */
echo "B direction from the phone\n";
$routes = QuickTicket::routes();
$dirs = array_unique(array_map(static fn(array $r): string => (string) $r['direction'], $routes));
if (!in_array('toIndia', $dirs, true) || !in_array('toNepal', $dirs, true)) {
    check('B (skipped: the test DB lacks both directions)', true);
} else {
    $nepalgunj = [28.0700, 81.6300];
    $surat     = [21.1702, 72.8311];
    $dNp = QuickTicket::nearestDirection($routes, $nepalgunj);
    $dIn = QuickTicket::nearestDirection($routes, $surat);
    check('B1 a phone in Nepalgunj -> Nepal to India', $dNp === 'toIndia', $dNp);
    check('B2 a phone in Surat -> India to Nepal', $dIn === 'toNepal', $dIn);
    check('B4 a phone 600+ km from every pickup (Delhi) -> no direction from GPS', QuickTicket::nearestDirection($routes, [28.61, 77.21]) === '');
    $sNp = TicketBot::suggest(['name' => 'Sita Kumari', 'phone' => '', 'seats' => 1, 'direction' => 'toNepal', 'dirAuto' => true, 'near' => '28.0640,81.6170'], null);
    check('B5 time-zone guess toNepal + GPS in Nepalgunj -> toIndia', ($sNp['plan']['direction'] ?? '') === 'toIndia', (string) ($sNp['plan']['direction'] ?? ($sNp['planError'] ?? '')));
    $sTap = TicketBot::suggest(['name' => 'Sita Kumari', 'phone' => '', 'seats' => 1, 'direction' => 'toNepal', 'near' => '28.0640,81.6170'], null);
    check('B6 a tapped direction (no dirAuto) is never changed by GPS', ($sTap['plan']['direction'] ?? '') === 'toNepal', (string) ($sTap['plan']['direction'] ?? ($sTap['planError'] ?? '')));
}

/* ---------------- C / D / E ---------------- */
echo "C/D/E customer plan\n";
$planFor = static function (array $in): array {
    $s = TicketBot::suggest($in + ['name' => 'Sita Kumari', 'phone' => '', 'seats' => 1], null);
    return [(array) ($s['plan'] ?? []), (string) ($s['planError'] ?? '')];
};
[$p0, $e0] = $planFor([]);
if ($p0 === []) {
    check('C (skipped: no bus on sale in the test DB) ' . $e0, true);
} else {
    check('D1 no GPS: the card still picks (popular / default / first), never "near"', in_array($p0['pickWhy'] ?? '', ['popular', 'default', 'first'], true), (string) ($p0['pickWhy'] ?? 'none'));
    check('E1 plan carries the pickup pin keys + stops[].lat', array_key_exists('boardingLat', $p0) && array_key_exists('boardingLng', $p0)
        && array_key_exists('lat', (array) (($p0['stops'] ?? [[]])[0] ?? [])));
    // a stop with a pin, still ahead, on the plan's own direction
    $pin = null;
    foreach ((array) ($p0['stops'] ?? []) as $st) {
        if (($st['ahead'] ?? true) !== false && $st['lat'] !== null && $st['lng'] !== null) { $pin = $st; break; }
    }
    if ($pin === null) {
        check('C (skipped: no stop with a pin ahead)', true);
    } else {
        [$p1, $e1] = $planFor(['direction' => (string) $p0['direction'], 'near' => ($pin['lat'] + 0.01) . ',' . ($pin['lng'] + 0.01)]);
        check('C1 GPS 1-2 km from ' . $pin['name'] . ' -> that stop, pickWhy near', ($p1['pickWhy'] ?? '') === 'near'
            && str_starts_with((string) ($p1['boarding'] ?? ''), (string) $pin['name']), ($p1['boarding'] ?? $e1) . ' / ' . ($p1['pickWhy'] ?? ''));
        check('C2 nearKm is small (< 5 km)', isset($p1['nearKm']) && $p1['nearKm'] !== null && $p1['nearKm'] < 5, (string) ($p1['nearKm'] ?? 'null'));
        check('E2 the chosen pickup has its pin', abs((float) ($p1['boardingLat'] ?? 0) - (float) $pin['lat']) < 0.0001);
        [$p2] = $planFor(['direction' => (string) $p0['direction'], 'near' => '-33.86,151.20']);   // Sydney
        check('C3 a phone 10,000 km away -> not "near"', ($p2['pickWhy'] ?? '') !== 'near', (string) ($p2['pickWhy'] ?? ''));
        [$p3] = $planFor(['direction' => (string) $p0['direction'], 'boarding' => (string) $pin['name'], 'near' => '-33.86,151.20']);
        check('D2 an explicit pickup wins over GPS -> pickWhy asked', ($p3['pickWhy'] ?? '') === 'asked'
            && str_starts_with((string) ($p3['boarding'] ?? ''), (string) $pin['name']), ($p3['boarding'] ?? '') . ' / ' . ($p3['pickWhy'] ?? ''));
        // with no direction, the GPS decides it (the pin's own direction)
        [$p4] = $planFor(['near' => $pin['lat'] . ',' . $pin['lng']]);
        check('B3 no direction + GPS at a pickup -> that pickup\'s direction', ($p4['direction'] ?? '') === $p0['direction'], (string) ($p4['direction'] ?? ''));
    }
    // staff never get the auto pick
    $staffPlan = QuickTicket::plan(['seats' => 1, 'near' => '23.17,72.62']);
    check('D3 staff plan: no near / popular pick', !in_array($staffPlan['pickWhy'] ?? '', ['near', 'popular'], true), (string) ($staffPlan['pickWhy'] ?? ''));
    // popular stops: a label => money map
    $pop = QuickTicket::popularStops((int) $p0['routeId']);
    check('D4 popularStops returns label => money (no "@ time" / "[pin]" in labels)', is_array($pop)
        && array_filter(array_keys($pop), static fn($k): bool => str_contains((string) $k, '@') || str_contains((string) $k, '[')) === []);
}

/* ---------------- F ---------------- */
echo "F the script\n";
$js = (string) file_get_contents($root . '/assets/js/43-onetap.js');
check('F1 time zone: Kathmandu -> toIndia, Kolkata -> toNepal, Nepal phone on +977', str_contains($js, "/Kathmandu|Katmandu/") && str_contains($js, "s.dir = tzNp ? 'toIndia' : 'toNepal'") && str_contains($js, "s.cc = 'NP'"));
check('F2 GPS: already allowed -> now; else the first tap in the card', str_contains($js, "st.state === 'granted'") && str_contains($js, 'focus: geoFirstTap') && str_contains($js, 'getCurrentPosition('));
check('F3 near sent with the plan (customer, auto pickup only)', str_contains($js, "near: C.cust && !s.board ? s.near : ''"));
check('F4 a time-zone direction is sent as dirAuto (GPS may change it), a tapped ⇄ is not', str_contains($js, 'dirAuto: C.cust && s.dirAuto && !!s.near') && str_contains($js, 's.dirAuto = false;'));
check('F5 pickup source line: near (km) / popular / AI', str_contains($js, "p.pickWhy === 'near'") && str_contains($js, "p.pickWhy === 'popular'") && str_contains($js, "'ot-chip--near'"));
check('F6 map QR (Google Maps directions to the pin)', str_contains($js, 'https://www.google.com/maps/dir/?api=1&destination=') && str_contains($js, 'function qrInto('));
check('F7 UPI QR + Android upi:// + iPhone GPay / PhonePe / Paytm', str_contains($js, 'pay.upiLink') && str_contains($js, "isAndroid()") && str_contains($js, "'tez://upi/pay?'") && str_contains($js, "'phonepe://pay?'") && str_contains($js, "'paytmmp://pay?'"));
check('F8 Nepal pays by Fonepay (no UPI QR)', str_contains($js, 'Fonepay') && str_contains($js, "var np = s.cc === 'NP' || x.direction === 'toIndia'"));
check('F9 mantra: unlocked inside the tap, bell + MP3, 🔇 per phone, stopped on next', str_contains($js, 'mantraUnlock();') && str_contains($js, "'/assets/audio/mantra-vishnu.mp3'")
    && str_contains($js, 'function bell(') && str_contains($js, "store('mantra', '0')") && str_contains($js, 'mantraStop();') && str_contains($js, 'if (!mantraPlay()) beep();'));
check('F10 ES5: no =>, let, const, template strings; no innerHTML', !preg_match('/=>|\blet\s|\bconst\s|`/', $js) && !str_contains($js, 'innerHTML'));
$css = (string) file_get_contents($root . '/assets/css/onetap.css');
check('F11 CSS: QR cards, two columns on wide screens, reduced motion', str_contains($css, '.ot-x--2{grid-template-columns:1fr 1fr}') && str_contains($css, '.ot-qr{') && str_contains($css, 'html[data-motion=reduced] .ot-xc'));

/* ---------------- G ---------------- */
echo "G the API\n";
$api = (string) file_get_contents($root . '/api/quick-ticket.php');
check('G1 customer_plan passes near to the bot', str_contains($api, "'near'         => Security::clean(\$in['near'] ?? '', 40)"));
check('G2 WhatsApp not sent -> office bell, once per PNR, switch', str_contains($api, "AdminAlerts::push('ticket_wa_unsent'") && str_contains($api, "'wa_unsent:' . \$wpnr") && str_contains($api, 'quick_ticket_wa_alert_on'));
$bot = (string) file_get_contents($root . '/includes/ticketbot.php');
check('G3 TicketBot threads near into the plan (and its fallback)', substr_count($bot, "'near'") >= 2);
$qt = (string) file_get_contents($root . '/includes/quickticket.php');
check('G4 the sale result carries boardingLat / boardingLng', str_contains($qt, "'boardingLat'  => \$plan['boardingLat'] ?? null"));
check('G5 switches: quick_ticket_auto_pick_on, quick_ticket_near_km, quick_ticket_popular_days', str_contains($qt, 'quick_ticket_auto_pick_on') && str_contains($qt, 'quick_ticket_near_km') && str_contains($qt, 'quick_ticket_popular_days'));

/* ---------------- H ---------------- */
echo "H mantra file\n";
$mp3 = $root . '/assets/audio/mantra-vishnu.mp3';
$head = is_file($mp3) ? (string) file_get_contents($mp3, false, null, 0, 3) : '';
check('H1 assets/audio/mantra-vishnu.mp3 is an MP3 (20-400 KB)', is_file($mp3) && filesize($mp3) > 20000 && filesize($mp3) < 400000
    && ($head === 'ID3' || (strlen($head) >= 2 && ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0)));

echo "\nob1-onebook: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
