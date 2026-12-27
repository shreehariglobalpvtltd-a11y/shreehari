<?php
/** tl1-ticket-page-test.php (27 Dec 2026) - the one customer link, ticket/view.php, rendered through a real web server: the bus, the money, the counter, the bus photo. Test databases only. */
declare(strict_types=1);
if (PHP_SAPI === 'cli-server') {
    /* the test's own web server (php -S 127.0.0.1:8874 this-file). Two test-only headers: settings for this one request, and a sign-in for admin/buses.php */
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (preg_match('#^/(assets|uploads)/[\w./-]+$#', $path) === 1 && !str_contains($path, '..') && is_file(dirname(__DIR__) . $path)) { return false; }
    $file = ['/ticket/view.php' => 'ticket/view.php', '/api/whereis.php' => 'api/whereis.php', '/admin/buses.php' => 'admin/buses.php', '/track.php' => 'track.php', '/api/track-map.php' => 'api/track-map.php', '/download-ticket.php' => 'download-ticket.php', '/pay.php' => 'pay.php'][$path] ?? '';
    require_once dirname(__DIR__) . '/includes/bootstrap.php';
    if ($file === '' || !str_contains(DB_NAME, 'test') || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') { http_response_code(404); exit; }
    Settings::getString('company_name', '');
    $rp = new ReflectionProperty(Settings::class, 'cache');
    $c  = (array) $rp->getValue();
    parse_str((string) ($_SERVER['HTTP_X_TL1_SET'] ?? ''), $set);
    foreach ($set as $k => $v) { $c[$k] = ['value' => $v, 'type' => 'string', 'public' => false]; }
    $rp->setValue(null, $c);
    if (($as = (int) ($_SERVER['HTTP_X_TL1_AS'] ?? 0)) > 0 && $file === 'admin/buses.php') {
        $u = Database::fetch('SELECT id, username, full_name, role FROM admins WHERE id = :i', ['i' => $as]);
        $_SESSION[ADMIN_SESSION_KEY] = $u !== null ? $u + ['permissions' => [], 'last_seen' => time(), 'qk_ok' => true] : null;
        if ($_POST !== [] && !isset($_POST['bad'])) { $_POST[CSRF_TOKEN_NAME] = Security::csrfToken(); }
    }
    $_SERVER['SCRIPT_NAME'] = '/' . $file;
    chdir(dirname(__DIR__ . '/../' . $file));
    $prev = set_error_handler(static function (int $no, string $m, string $f, int $l) use (&$prev): bool { return str_contains($m, 'SHG_APP already defined') || ($prev !== null && $prev($no, $m, $f, $l) !== false); });   // each page boots the app itself
    require dirname(__DIR__) . '/' . $file;
    exit;
}
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test')) { exit("Refusing to run: not a test database.\n"); }
foreach (['fare', 'seats', 'qr', 'pdf', 'ticket', 'booking', 'notify', 'quickticket', 'offlinequeue', 'counterdesk', 'ticketlink', 'livetrips', 'busphoto', 'ticketpage', 'buswhere'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
$pass = 0; $fail = 0; $t0 = microtime(true);
function check(string $l, bool $ok, string $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . (!$ok && $x !== '' ? ' - ' . mb_substr($x, 0, 700) : '') . "\n"; }
function u4(): string { $d = random_bytes(16); $d[6] = chr((ord($d[6]) & 0x0f) | 0x40); $d[8] = chr((ord($d[8]) & 0x3f) | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4)); }
const PH = '90000091'; const WEB = 'http://127.0.0.1:8874'; const NAME = 'Ramesh Testwala'; const PLATE = 'GJ-09-TP-7741'; const DRV = '9000009199';
$http = static function (string $path, array $set = [], int $as = 0, ?array $post = null): array {
    $c = curl_init(WEB . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 40, CURLOPT_HTTPHEADER => ['X-TL1-Set: ' . http_build_query($set), 'X-TL1-As: ' . $as]]);
    if ($post !== null) { curl_setopt($c, CURLOPT_POSTFIELDS, $post); }
    $o = (string) curl_exec($c); $n = (int) curl_getinfo($c, CURLINFO_HEADER_SIZE); $code = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE); curl_close($c);
    return ['code' => $code, 'head' => substr($o, 0, $n), 'b' => substr($o, $n)];
};
$SET = ['ticket_bus_line_on' => '0', 'wa_driver_phone_on' => '1', 'map_track_links_on' => '1', 'track_link_days' => '2', 'pay_one_page_on' => '1', 'home_office_photo_on' => '1'];
$view = static function (string $code, array $set = []) use ($http, $SET): string { Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'ticket_short%'"); return $http('/ticket/view.php?code=' . $code, $set + $SET)['b']; };
$cut = static function (string $h, string $class): string { return preg_match('/<section class="card ' . $class . '[\s"].*?<\/section>/su', $h, $m) === 1 ? $m[0] : ''; };
$text = static fn(string $h): string => html_entity_decode(trim((string) preg_replace('/\s+/u', ' ', strip_tags(str_replace('<', ' <', $h)))), ENT_QUOTES);

$A = Database::fetch("SELECT * FROM admins WHERE is_active = 1 AND role = 'superadmin' ORDER BY id LIMIT 1"); $AG = Database::fetch("SELECT * FROM admins WHERE is_active = 1 AND role = 'agent' ORDER BY id LIMIT 1");
$made = []; $sid = $bus = $drv = 0; $server = null; $files = []; $D = addDaysISO(todayISO(), 57);
$had = Database::fetch("SHOW COLUMNS FROM buses LIKE 'photo'") !== null;
$clean = static function () use (&$made): void {
    foreach ($made as $u) { Database::delete('offline_requests', 'uuid = :u', ['u' => $u]); }
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE contact_phone LIKE '%" . PH . "%'") as $b) { try { Seats::releaseBooking((int) $b['id']); } catch (Throwable $e) {} Database::delete('ticket_links', 'booking_id = :b', ['b' => (int) $b['id']]); Database::delete('agent_ledger', 'booking_id = :b', ['b' => (int) $b['id']]); Database::delete('bookings', 'id = :b', ['b' => (int) $b['id']]); }
    foreach (Database::fetchAll('SELECT s.id FROM schedules s JOIN buses b ON b.id = s.bus_id WHERE b.bus_number = :p', ['p' => PLATE]) as $s) { foreach (['live_trips', 'trip_status'] as $t) { Database::delete($t, 'schedule_id = :s', ['s' => (int) $s['id']]); } Database::delete('schedules', 'id = :s', ['s' => (int) $s['id']]); }
    Database::delete('admins', 'username = :u', ['u' => 'tl1page']);
    Database::delete('buses', 'bus_number = :p', ['p' => PLATE]); Database::delete('drivers', 'phone = :p', ['p' => '91' . DRV]);
};
$setHere = static function (array $kv): void { Settings::getString('company_name', ''); $rp = new ReflectionProperty(Settings::class, 'cache'); $c = (array) $rp->getValue(); foreach ($kv as $k => $v) { $c[$k] = ['value' => $v, 'type' => 'string', 'public' => false]; } $rp->setValue(null, $c); };
try {
    $clean();
    if ($had && !Database::exists('SELECT 1 FROM buses WHERE photo IS NOT NULL')) { Database::run('ALTER TABLE buses DROP COLUMN photo'); }
    $server = proc_open(array_merge([PHP_BINARY], extension_loaded('fileinfo') ? [] : ['-d', 'extension=fileinfo'], extension_loaded('exif') ? [] : ['-d', 'extension=exif'], ['-d', 'upload_max_filesize=12M', '-d', 'post_max_size=20M', '-S', '127.0.0.1:8874', '-t', dirname(__DIR__), __FILE__]), [1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $pp, dirname(__DIR__));
    for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', 8874, $e1, $e2, 0.2) === false; $i++) { usleep(100000); }

    $R = array_values(array_filter(QuickTicket::routes(), static fn(array $r): bool => $r['direction'] === 'toNepal'))[0];
    $drv = (int) Database::insert('drivers', ['full_name' => 'Drivername Secret', 'phone' => '91' . DRV, 'is_active' => 1]);
    $bus = (int) Database::insert('buses', ['bus_number' => PLATE, 'bus_name' => 'TL1 Page Bus', 'total_seats' => 72, 'is_active' => 1, 'show_public' => 1, 'public_phone' => '98250 00177', 'default_driver_id' => $drv]);
    $sid = (int) Database::insert('schedules', ['route_id' => (int) $R['id'], 'travel_date' => $D, 'slot' => 7, 'status' => 'scheduled', 'total_seats' => 72, 'bus_id' => $bus]);
    $setHere(['advance_desk_on' => '1', 'advance_desk_min' => '100', 'offline_queue_on' => '1']);
    $fare = (float) QuickTicket::seatFare($R, Seats::scheduleById($sid), 'Surat');
    $sell = static function (string $n, string $seat, array $x = []) use (&$made, $A, $D, $sid, $fare): array { $u = u4(); $made[] = $u;
        $r = OfflineQueue::sync($x + ['uuid' => $u, 'name' => NAME, 'phone' => PH . $n, 'country' => 'IN', 'gender' => 'Male', 'seats' => 1, 'direction' => 'toNepal', 'date' => $D, 'boarding' => 'Surat', 'pay' => 'cash', 'cash' => $fare, 'takenAt' => date('c'), 'must' => 1, 'desk' => 'AMD', 'scheduleId' => $sid, 'seatNos' => [$seat], 'expect' => $fare], $A);
        if (($r['status'] ?? '') !== 'ticketed') { throw new RuntimeException('no sale: ' . json_encode($r, 256)); }
        $b = BookingService::findByPnr((string) $r['pnr']); return $b + ['code' => TicketLink::code((int) $b['id'])]; };
    $P = $sell('01', 'L15'); $V = $sell('02', 'L16', ['cash' => 500, 'part' => 1]); $C = $sell('03', 'L21'); $X = $sell('04', 'L22'); $O = $sell('05', 'L23');
    Database::update('bookings', ['status' => 'completed'], 'id = :i', ['i' => (int) $C['id']]); Database::update('bookings', ['status' => 'cancelled'], 'id = :i', ['i' => (int) $X['id']]);
    Database::run('UPDATE bookings SET counter_code = NULL, sold_by_admin_id = :a, booked_by_admin_id = :a2 WHERE id = :i', ['a' => (int) $AG['id'], 'a2' => (int) $AG['id'], 'i' => (int) $O['id']]);

    /* ---- weeks before: every state, and buses.photo not there yet ---- */
    $r = $http('/ticket/view.php?code=' . $P['code'], $SET); $h = $r['b'];
    check('paid ticket opens before the photo migration', $r['code'] === 200 && str_contains($h, (string) $P['pnr']) && Database::fetch("SHOW COLUMNS FROM buses LIKE 'photo'") === null && str_ends_with(trim($h), '</html>'), $h);
    check('noindex, no-store, no-referrer kept', stripos($r['head'], 'X-Robots-Tag: noindex') !== false && stripos($r['head'], 'no-store') !== false && stripos($r['head'], 'Referrer-Policy: no-referrer') !== false, $r['head']);
    $w = $cut($h, 'tw'); check('before the travel day the bus card is small, with the hour and the days left', str_contains($w, 'tt small') && str_contains($text($w), 'छुट्न बाँकी') && preg_match('/5[67] दिन बाँकी/u', $text($w)) === 1, $text($w));
    check('and it stands below the ticket facts', strpos($h, 'id="tw"') > strpos($h, 'class="pnr"'));
    $m = $text($cut($h, 'mny')); check('paid: total, paid, fully paid, nothing to pay', str_contains($m, 'Total') && str_contains($m, 'पूरा तिरिएको · Fully paid') && str_contains($m, 'नगद प्राप्त भयो') && !str_contains($m, 'Left to pay') && !str_contains($h, 'pay.php'), $m);
    $k = $cut($h, 'ctr'); $kt = $text($k); check('the counter that cut it: name, call, WhatsApp', str_contains($kt, 'टिकट काटेको काउन्टर') && str_contains($kt, 'Ahmedabad — Paldi') && preg_match('/href="tel:\+91\d{10}"/', $k) === 1 && str_contains($k, 'https://wa.me/91') && !str_contains($k, 'query=Ahmedabad'), $kt);
    $K = (int) Database::insert('admins', ['username' => 'tl1page', 'password_hash' => 'x', 'full_name' => 'Kamala Seller', 'role' => 'counter', 'is_active' => 1]); $who = static fn(int $a): int => (int) Database::run('UPDATE bookings SET sold_by_admin_id = :a, booked_by_admin_id = :a2 WHERE id = :i', ['a' => $a, 'a2' => $a, 'i' => (int) $P['id']]);
    $who($K); $h3 = $view($P['code']); $who((int) $A['id']); check('no staff name on it', str_contains($h3, 'id="tw"') && !str_contains($h3, 'Kamala'));
    $bc = $text($cut($h, 'busc')); check('the bus: its plate; no driver, no bus phone with the switch off', str_contains($bc, PLATE) && str_contains($bc, 'can change') && !str_contains($h, DRV) && !str_contains($h, '9825000177') && !str_contains($h, 'class="row bus-line"'), $bc);
    $h2 = $view($P['code'], ['ticket_bus_line_on' => '1']); check('with the office\'s switch on: the public bus line, as before', str_contains($h2, 'class="row bus-line"') && str_contains($h2, 'तपाईंको बस · Your bus') && str_contains($h2, 'href="tel:+919825000177"') && str_contains($h2, 'href="https://wa.me/919825000177?text='));
    check('picture, PDF, requests are still there', str_contains($h, '&amp;img=1&amp;k=') && str_contains($h, 'Download PDF') && str_contains($h, 'id="treq"') && str_contains($h, 'data-kind="cancel_seats"'));
    check('the old one-line row and its Google bus link are gone', !str_contains($h, 'Bus now') && !str_contains($w, 'google.com'));

    $h = $view($V['code']); $m = $text($cut($h, 'mny')); check('advance: total, paid 500, balance, a keyed pay button', str_contains($m, 'INR 500 ') && str_contains($m, 'Left to pay INR ' . indianNumber($fare - 500)) && !str_contains($m, 'Fully paid') && str_contains($cut($h, 'mny'), 'pay.php?pnr=' . $V['pnr'] . '&amp;k=' . Ticket::downloadToken((string) $V['pnr'])), $m);
    $pg = $http('/pay.php?pnr=' . $V['pnr'] . '&k=' . Ticket::downloadToken((string) $V['pnr']), $SET); check('and the pay page asks for exactly that', $pg['code'] === 200 && str_contains($pg['b'], indianNumber($fare - 500)), $pg['code'] . ' ' . $text($pg['b']));
    Database::run("UPDATE payments SET utr_number = 'TL1UTR123456', admin_note = '[pay_claim] · UPI' WHERE booking_id = :b AND status <> 'verified'", ['b' => (int) $V['id']]);
    $m = $cut($view($V['code']), 'mny'); check('money sent and not checked: not asked for twice', CodPayClaim::current((int) $V['id']) === null || (str_contains($m, 'फेरि नतिर्नुहोस्') && !str_contains($m, 'pay.php')), $text($m)); echo CodPayClaim::current((int) $V['id']) === null ? "        (note: no claim row could be made here)\n" : '';
    Database::run('UPDATE payments SET utr_number = NULL WHERE booking_id = :b AND status <> \'verified\'', ['b' => (int) $V['id']]);

    $h = $view($C['code']); check('completed: no broken picture, no PDF, it says why', str_contains($h, 'COMPLETED') && !str_contains($h, 'download-ticket.php') && !str_contains($h, 'class="tk"') && str_contains($h, 'close after the journey') && $http('/download-ticket.php?pnr=' . $C['pnr'] . '&img=1&k=' . Ticket::downloadToken((string) $C['pnr']))['code'] === 403);
    $h = $view($X['code']); check('cancelled: said, no bus, no money, no picture, the counter stays', str_contains($h, 'CANCELLED') && $cut($h, 'tw') === '' && $cut($h, 'mny') === '' && $cut($h, 'busc') === '' && !str_contains($h, 'download-ticket.php') && !str_contains($h, 'Get this ticket') && $cut($h, 'ctr') !== '');
    $h = $view($O['code']); $k = $text($cut($h, 'ctr')); check('an agent\'s sale without a counter: the office, once', str_contains($k, 'हाम्रो कार्यालय') && substr_count($h, 'Office WhatsApp') === 0 && !str_contains($h, (string) $AG['full_name']), $k);
    $r = $http('/ticket/view.php?code=ABCDEFGHJK', $SET); check('an unknown code: 404, the neutral page, no card', $r['code'] === 404 && str_contains($r['b'], 'Link not available') && !str_contains($r['b'], 'id="tw"') && !str_contains($r['b'], 'ticket-live.js'));
    Database::run('UPDATE tickets SET is_void = 1 WHERE booking_id = :b', ['b' => (int) $O['id']]); check('a void ticket shows no broken picture', !str_contains($view($O['code']), 'download-ticket.php')); Database::run('UPDATE tickets SET is_void = 0 WHERE booking_id = :b', ['b' => (int) $O['id']]);

    /* ---- the travel day ---- */
    $trip = static function (int $dep, string $status = 'scheduled', int $delay = 0) use ($sid): void { Database::update('schedules', ['travel_date' => date('Y-m-d', $dep), 'dep_time_override' => date('H:i:s', $dep), 'status' => $status, 'delay_minutes' => $delay], 'id = :s', ['s' => $sid]); Database::run('UPDATE booking_legs SET travel_date = :d WHERE schedule_id = :s', ['d' => date('Y-m-d', $dep), 's' => $sid]); };
    $now = time(); $trip($now - 5 * 3600);
    $h = $view($P['code']); $w = $cut($h, 'tw'); $wt = $text($w);
    check('on the road without GPS: the timetable\'s stop, plainly said', str_contains($wt, 'समयतालिका अनुसार · by timetable, not GPS') && str_contains($wt, 'पुगेको हुनुपर्छ') && !str_contains($wt, 'LIVE'), $wt);
    check('travelling: the bus card comes first', strpos($h, 'id="tw"') < strpos($h, 'class="pnr"'));
    preg_match('/data-w="([^"]*)"/', $w, $q); $J = (array) json_decode(html_entity_decode($q[1] ?? '', ENT_QUOTES), true);
    parse_str((string) parse_url(preg_match('/data-t="go" href="([^"]*)"/', $w, $q2) === 1 ? html_entity_decode($q2[1]) : '', PHP_URL_QUERY), $bl); check('the button opens this bus\'s own page, the family\'s one', (BusLink::check($bl)['sid'] ?? 0) === $sid && $bl['r'] === 'p', $q2[1] ?? '');
    check('the refresh asks with the TRACK key, not the download key', !str_contains($w, Ticket::downloadToken((string) $P['pnr'])) && $J['q'] === 'pnr=' . $P['pnr'] . '&k=' . Ticket::trackToken((string) $P['pnr']), (string) ($J['q'] ?? ''));
    $wi = (array) json_decode($http('/api/whereis.php?' . $J['q'], $SET)['b'], true); check('the refresh answers on that key, in the shape the script reads', ($wi['ok'] ?? false) === true && isset($wi['data']['timeline'][0]['ts'], $wi['data']['depTs'], $wi['data']['updatedAt'], $wi['data']['tripStatus']) && $wi['data']['depTs'] === $J['dep'] && $wi['data']['live'] === false, json_encode($wi, 256));
    $part = static fn(string $q, array $set = []): array => (static fn(array $r): array => [$r['code'], (array) json_decode($r['b'], true)])($http('/ticket/view.php?part=bus&' . $q, $set + $SET));
    $hits = Database::scalar('SELECT hits FROM ticket_links WHERE short_code = :c', ['c' => $P['code']]); [$c1, $p1] = $part($J['q']);
    check('the card\'s own refresh: the same facts, no opened-link count', $c1 === 200 && ($p1['data']['state'] ?? '') === 'road' && $p1['data']['plan'] === $J['plan'] && $p1['data']['next'] === $J['next'] && $hits === Database::scalar('SELECT hits FROM ticket_links WHERE short_code = :c', ['c' => $P['code']]), json_encode($p1, 256));
    check('only with the track key, and not while tracking is paused', $part('pnr=' . $P['pnr'] . '&k=' . Ticket::downloadToken((string) $P['pnr']))[0] === 404 && $part('pnr=' . $P['pnr'])[0] === 404 && $part('pnr=SHG-2020-99999&k=x')[0] === 404 && $part($J['q'], ['map_track_links_on' => '0'])[0] === 404);
    $bc = $cut($h, 'busc'); check('the driver\'s number on the travel day, never the name', str_contains($bc, 'href="tel:+91' . DRV . '"') && !str_contains($h, 'Drivername'), $text($bc));
    check('not with the bot\'s switch off', !str_contains($view($P['code'], ['wa_driver_phone_on' => '0']), DRV));
    check('the late line', str_contains((static function () use ($trip, $view, $P, $cut, $text, $now): string { $trip($now - 5 * 3600, 'scheduled', 40); $t = $text($cut($view($P['code']), 'tw')); $trip($now - 5 * 3600); return $t; })(), '40 मिनेट ढिला · late'));

    Database::insert('live_trips', ['trip_ref' => LiveTrips::tripRef($sid), 'schedule_id' => $sid, 'route_id' => (int) $R['id'], 'bus_id' => $bus, 'driver_id' => $drv, 'departure_at' => date('Y-m-d H:i:s', $now - 5 * 3600), 'started_at' => date('Y-m-d H:i:s', $now - 5 * 3600), 'status' => 'running', 'last_lat' => 23.588, 'last_lng' => 72.3693, 'last_speed' => 52, 'last_acc_m' => 12, 'last_ping_at' => date('Y-m-d H:i:s')]);
    $w = $cut($view($P['code']), 'tw'); $wt = $text($w); check('a fresh fix: LIVE, with a place', str_contains($w, 'card tw live') && str_contains($wt, 'LIVE') && (str_contains($wt, 'नजिक') || str_contains($wt, 'बीचमा')) && !str_contains($wt, 'not GPS'), $wt);
    $wi = (array) json_decode($http('/api/whereis.php?' . $J['q'], $SET)['b'], true); check('the refresh says live too', ($wi['data']['live'] ?? false) === true, json_encode(array_diff_key($wi['data'] ?? [], ['timeline' => 1]), 256));
    /* the POS board (TripNow, the row of api/pos-seats.php), the bus link (BusWhere) and this page: one bus, one answer */
    $three = static function (int $h, ?float $la, ?float $ln, int $old = 20) use ($trip, $sid, $P): array {
        $n = time(); $trip($n - $h * 60); Database::update('live_trips', ['last_lat' => $la, 'last_lng' => $ln, 'last_ping_at' => $la === null ? null : date('Y-m-d H:i:s', $n - $old)], 'schedule_id = :s', ['s' => $sid]);
        $t = TripNow::of(Database::fetch('SELECT s.*, r.route_code, r.from_city, r.to_city, r.dep_time, r.arr_time, r.day_offset, r.coach_type, COALESCE(s.dep_time_override, r.dep_time) AS dep FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :s', ['s' => $sid]), $n); $b = BusWhere::of($sid, $n); $c = TicketPage::where(Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => (int) $P['id']]), $n);
        return [$t['state'] . ($t['sure'] ? '' : '?') . ($t['live'] !== null ? '*' : ''), (['before' => 'wait', 'running' => 'road'][$b['state']] ?? $b['state']) . ($b['state'] === 'arrived' && $b['placeKind'] === 'timetable' ? '?' : '') . ($b['live'] ? '*' : ''), $c['state'] . ($c['sure'] ? '' : '?') . ($c['live'] ? '*' : '')]; };
    $bad = []; foreach ([['not left', -120, null, null, 20, 'wait'], ['5 h, no GPS', 300, null, null, 20, 'road'], ['5 h, live', 300, 23.588, 72.3693, 20, 'road*'], ['20 h at Kota', 1200, 25.18, 75.83, 20, 'road*'], ['20 h, seen 2 h ago', 1200, 25.18, 75.83, 7200, 'road'], ['20 h, a phone in Kathmandu', 1200, 27.70, 85.32, 20, 'road'], ['34 h at Rupaidiha', 2040, 28.06, 81.617, 20, 'arrived'], ['36 h 20, late, live before Rupaidiha', 2180, 27.2, 81.0, 20, 'road*'], ['36 h 20, silent', 2180, null, null, 20, 'arrived?'], ['37 h near Kanpur, live', 2220, 26.5, 80.4, 20, 'road*'], ['49 h, still sending', 2940, 26.5, 80.4, 20, 'arrived?']] as [$n0, $mn, $la, $ln, $old, $want]) { $g = $three($mn, $la, $ln, $old); if ($g !== [$want, $want, $want]) { $bad[$n0] = $g; } }
    check('the board, the bus link and the ticket say the same at 11 moments, with and without GPS', $bad === [], json_encode($bad));
    $three(1200, 25.18, 75.83); $w = $cut($view($P['code']), 'tw'); parse_str((string) parse_url(preg_match('/data-t="go" href="([^"]*)"/', $w, $q2) === 1 ? html_entity_decode($q2[1]) : '', PHP_URL_QUERY), $bl); $on = BusLink::data(BusLink::check($bl) ?? ['sid' => 0, 'role' => 'p', 'exp' => 0]);
    check('the page behind the button is as live as the card', str_contains($w, 'card tw live') && ($on['where']['live'] ?? false) === true && abs($on['where']['lat'] - 25.18) < 1e-5, json_encode(array_diff_key($on['where'] ?? [], ['stops' => 1]), 256));
    $trip($now - 5 * 3600); Database::update('live_trips', ['last_lat' => 23.588, 'last_lng' => 72.3693], 'schedule_id = :s', ['s' => $sid]);
    Database::update('live_trips', ['last_ping_at' => date('Y-m-d H:i:s', time() - 7500)], 'schedule_id = :s', ['s' => $sid]);
    $w = $cut($view($P['code']), 'tw'); $wt = $text($w); check('an old fix: not live, its age and hour', str_contains($w, 'card tw old') && str_contains($wt, 'Not live') && str_contains($wt, '2 घण्टा 5 मिनेट अघि') && str_contains($wt, date('H:i', time() - 7500)) && !str_contains($wt, '· LIVE'), $wt);
    $was = Boarding::lineStops((int) $R['id']) !== []; Database::update('live_trips', ['last_lat' => 26.45, 'last_lng' => 80.33], 'schedule_id = :s', ['s' => $sid]); $wt = $text($cut($view($P['code']), 'tw')); check('seen further than the timetable: no "should have reached" an earlier town', $was && str_contains($wt, 'Not live') && !str_contains($wt, 'पुगेको हुनुपर्छ'), $wt);
    $w = $cut($view($P['code'], ['map_track_links_on' => '0']), 'tw'); check('links switched off: paused, no key, no position, no button', str_contains($text($w), 'Live tracking is paused') && !str_contains($w, 'track.php') && !str_contains($w, 'bus-live.php') && !str_contains($w, Ticket::trackToken((string) $P['pnr'])) && !str_contains($w, '23.58'), $w);
    Database::insert('trip_status', ['schedule_id' => $sid, 'event' => 'arrived']);
    $wt = $text($cut($view($P['code']), 'tw')); check('the crew marked it: arrived', str_contains($wt, 'पुग्यो') && str_contains($wt, 'The bus has arrived'), $wt); check('the refresh knows the crew\'s mark too', ($part($J['q'])[1]['data']['state'] ?? '') === 'arrived' && $part($J['q'])[1]['data']['sure'] === true);
    Database::delete('trip_status', 'schedule_id = :s', ['s' => $sid]); Database::delete('live_trips', 'schedule_id = :s', ['s' => $sid]);
    $trip($now - 5 * 86400); $h = $view($P['code']); $w = $cut($h, 'tw'); check('days later: the live link is over, arrival is by the clock, no driver', str_contains($text($w), 'live link of this journey has ended') && str_contains($text($w), 'Should have arrived') && !str_contains($w, 'track.php') && !str_contains($w, 'bus-live.php') && !str_contains($h, DRV), $text($w));
    $trip($now + 3 * 3600); $wt = $text($cut($view($P['code']), 'tw')); check('three hours before: the countdown', str_contains($wt, 'Not left yet') && preg_match('/(2 घण्टा 59|3 घण्टा)/u', $wt) === 1, $wt);
    $trip($now - 3600, 'cancelled'); $h = $view($V['code']); check('the bus cancelled: said, no bus card, no pay button', str_contains($h, 'BUS CANCELLED') && $cut($h, 'tw') === '' && $cut($h, 'busc') === '' && !str_contains($h, 'pay.php') && ($part($J['q'])[1]['data'] ?? []) === ['state' => 'cancelled']);
    $trip($now - 5 * 3600);

    /* ---- the bus photo ---- */
    $sql = (string) file_get_contents(ROOT_PATH . '/database/upgrade-2026-12-27-tl1-bus-photo.sql'); Database::pdo()->exec($sql); Database::pdo()->exec($sql);
    check('the migration runs, and runs twice', Database::fetch("SHOW COLUMNS FROM buses LIKE 'photo'") !== null);
    $tmp = sys_get_temp_dir() . '/tl1-bus-' . bin2hex(random_bytes(4)) . '.jpg'; $files[] = $tmp; $im = imagecreatetruecolor(2000, 1125); imagefill($im, 0, 0, imagecolorallocate($im, 30, 90, 160)); imagefilledrectangle($im, 200, 300, 1800, 900, imagecolorallocate($im, 240, 200, 60)); imagejpeg($im, $tmp, 90);
    $jpg = (string) file_get_contents($tmp); $ex = "Exif\0\0GPSSECRET-TL1"; file_put_contents($tmp, substr($jpg, 0, 2) . "\xFF\xE1" . pack('n', strlen($ex) + 2) . $ex . substr($jpg, 2));
    $up = static fn(int $as, string $f, string $mime = 'image/jpeg', array $x = []): array => $http('/admin/buses.php', [], $as, $x + ['action' => 'photo', 'bus_id' => (string) $GLOBALS['bus'], 'bus_photo' => new CURLFile($f, $mime, 'IMG_2044.jpg')]);
    $ph = static fn(): string => (string) Database::scalar('SELECT photo FROM buses WHERE id = :i', ['i' => $GLOBALS['bus']], '');
    $r = $up((int) $AG['id'], $tmp); check('an agent cannot put a photo on a bus', $ph() === '', $r['code'] . '');
    $r = $up((int) $A['id'], $tmp, 'image/jpeg', ['bad' => '1']); check('nor anybody without the form\'s key', $ph() === '');
    $r = $up((int) $A['id'], $tmp); $p1 = $ph(); $files[] = ROOT_PATH . '/' . $p1; check('the office uploads one: a random name of its own', $r['code'] === 200 && str_contains($r['b'], 'Bus photo saved') && preg_match('#^uploads/locations/bus-' . $bus . '-[0-9a-f]{8}\.(webp|jpg)$#', $p1) === 1 && is_file(ROOT_PATH . '/' . $p1), $p1 . ' ' . $r['code'] . ' ' . $text(substr($r['b'], (int) strpos($r['b'], 'class="flash'), 300)));
    $raw = $p1 !== '' ? (string) file_get_contents(ROOT_PATH . '/' . $p1) : ''; check('smaller, and nothing of the phone\'s EXIF in it', $raw !== '' && !str_contains($raw, 'GPSSECRET') && !str_contains($raw, 'Exif') && (getimagesizefromstring($raw)[0] ?? 0) === 1400);
    check('who and when is in the audit', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'bus.photo' AND entity_id = :p", ['p' => PLATE]));
    $h = $view($P['code']); $src = preg_match('#<img class="ph" src="(/uploads/[^"]+)" alt="बस#u', $h, $mm) === 1 ? $mm[1] : ''; $im2 = $src !== '' ? $http($src) : ['code' => 0, 'head' => '']; check('the passenger sees it', $im2['code'] === 200 && stripos($im2['head'], 'image/') !== false, $src . ' ' . $im2['code']);
    $bad = sys_get_temp_dir() . '/tl1-bad-' . bin2hex(random_bytes(4)) . '.jpg'; $files[] = $bad; file_put_contents($bad, '<?php echo 1;'); $r = $up((int) $A['id'], $bad); check('a file that is no photo is refused, the old one stays', $ph() === $p1 && str_contains($r['b'], 'PNG, JPG or WebP'));
    $up((int) $A['id'], $tmp); $p2 = $ph(); $files[] = ROOT_PATH . '/' . $p2; check('a new photo replaces the file, small copies too', $p2 !== $p1 && $p2 !== '' && !is_file(ROOT_PATH . '/' . $p1) && ($src === '' || !is_file(ROOT_PATH . $src)));
    $http('/admin/buses.php', [], (int) $A['id'], ['action' => 'photo_remove', 'bus_id' => (string) $bus]); check('removed: gone from the disk and the page', $ph() === '' && !is_file(ROOT_PATH . '/' . $p2) && !str_contains($view($P['code']), '<img class="ph" src="/uploads/locations'));
    check('a path that is not ours is never shown', BusPhoto::url('uploads/locations/../../config/config.php') === '' && BusPhoto::url('uploads/2026/12/x.jpg') === '' && BusPhoto::url('https://x.y/bus-1-12345678.jpg') === '');

    /* ---- the counter's photo: a real one only ---- */
    $rf = new ReflectionProperty(CounterDesk::class, 'publicCache'); CounterDesk::publicOffices(); $list = $rf->getValue();
    foreach (['satellite' => false, 'photo' => true] as $kind => $want) { foreach ($list as &$o) { if ($o['code'] === 'AMD') { $o['officePhoto'] = '/uploads/locations/office-amd-12345678.webp'; $o['officePhotoKind'] = $kind; } } unset($o); $rf->setValue(null, $list); check('the office picture, kind ' . $kind . ': ' . ($want ? 'shown' : 'not shown'), (TicketPage::counter($P)['photo'] !== '') === $want); }
    $rf->setValue(null, null);

    /* ---- nothing private in any of them ---- */
    $leak = []; foreach ([$P, $V, $C, $X, $O] as $b) { $h = $view($b['code']); if (str_contains((string) preg_replace('/[\s\-]+/', '', $h), (string) $b['contact_phone'])) { $leak[] = $b['pnr'] . ' phone'; } if (str_contains($h, 'Testwala')) { $leak[] = $b['pnr'] . ' name'; } if (!str_contains($h, 'Ramesh T.')) { $leak[] = $b['pnr'] . ' no short name'; } if (preg_match('/(Warning|Notice|Deprecated|Fatal error)<\/b>|Application error/', $h) === 1) { $leak[] = $b['pnr'] . ' php error'; } }
    check('no phone, no full name, no PHP error in any page', $leak === [], json_encode($leak));
} catch (Throwable $e) { check('no error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()); }
finally {
    if ((string) getenv('TL1_KEEP') !== '') { if (isset($up, $tmp)) { $up((int) $A['id'], $tmp); $files[] = ROOT_PATH . '/' . $ph(); } echo 'KEEP ' . WEB . '/ticket/view.php?code=' . ($P['code'] ?? '') . ' ' . ($V['code'] ?? '') . " sid=$sid bus=$bus\n"; for ($i = 0; $i < 900 && !is_file((string) getenv('TL1_KEEP')); $i++) { sleep(1); } }   // look at the pages by hand; create that file to end
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    $clean(); foreach ($files as $f) { foreach (array_merge([$f], glob(dirname($f) . '/s/' . pathinfo($f, PATHINFO_FILENAME) . '-w*.webp') ?: []) as $g) { if (is_file($g)) { @unlink($g); } } }
    $has = Database::fetch("SHOW COLUMNS FROM buses LIKE 'photo'") !== null;
    if ($had && !$has) { Database::run('ALTER TABLE buses ADD COLUMN IF NOT EXISTS photo VARCHAR(255) NULL DEFAULT NULL'); } elseif (!$had && $has) { Database::run('ALTER TABLE buses DROP COLUMN photo'); }
}
echo "\n$pass passed, $fail failed (" . round(microtime(true) - $t0) . " s)\n";
exit($fail === 0 ? 0 : 1);
