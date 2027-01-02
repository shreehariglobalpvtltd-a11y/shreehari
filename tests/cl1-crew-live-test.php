<?php
/** cl1-crew-live-test.php (2 Jan 2027) - the crew link sends the bus's place: one press starts the trip, a family link never can, an ended trip stays ended. Test databases only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test')) { exit("Refusing to run: not a test database.\n"); }
foreach (['buslink', 'buswhere', 'gpstrackers'] as $f) { require_once INCLUDE_PATH . "/$f.php"; }
const PLATE = 'CL1-T-9999'; const SLOT = 11; const BASE = 'http://127.0.0.1:8874';
$keep = ($argv[1] ?? '') === '--keep';      // leave one bus leaving now and print its links (to look at the page)
$pass = 0; $fail = 0;
function check(string $l, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . (!$ok ? ' - ' . json_encode($x, 256) : '') . "\n"; }
$clean = static function (): void {
    foreach (Database::fetchAll('SELECT id FROM buses WHERE bus_number = :n', ['n' => PLATE]) as $b) {
        foreach (Database::fetchAll('SELECT id FROM schedules WHERE bus_id = :b', ['b' => (int) $b['id']]) as $s) {
            foreach (Database::fetchAll('SELECT id FROM live_trips WHERE schedule_id = :s', ['s' => (int) $s['id']]) as $t) { Database::delete('trip_locations', 'trip_id = :t', ['t' => (int) $t['id']]); Database::delete('live_trips', 'id = :t', ['t' => (int) $t['id']]); }
            Database::delete('trip_status', 'schedule_id = :s', ['s' => (int) $s['id']]); Database::delete('schedules', 'id = :s', ['s' => (int) $s['id']]);
        }
        Database::delete('buses', 'id = :b', ['b' => (int) $b['id']]);
    }
    Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'bus_live%'");
};
$server = null;
try {
    $clean();
    $R = Database::fetch("SELECT * FROM routes WHERE from_city = 'Surat' AND to_city = 'Rupaidiha' AND is_active = 1 LIMIT 1"); $B = Database::fetch("SELECT * FROM routes WHERE from_city = 'Rupaidiha' AND is_active = 1 LIMIT 1");
    $bus = (int) Database::insert('buses', ['bus_number' => PLATE, 'bus_name' => 'CL1 Test', 'total_seats' => 72, 'is_active' => 1]);
    $trip = static fn(array $r, int $dep): int => (int) Database::insert('schedules', ['route_id' => (int) $r['id'], 'travel_date' => date('Y-m-d', $dep), 'slot' => SLOT, 'status' => 'scheduled', 'total_seats' => 72, 'bus_id' => $bus, 'dep_time_override' => date('H:i:s', $dep)]);
    $H = 3600; $pt = static fn(int $t, float $la, float $ln, array $x = []): array => $x + ['t' => $t * 1000, 'lat' => $la, 'lng' => $ln, 'kmh' => 50, 'acc' => 8];
    $link = static fn(int $s, string $r): array => ['sid' => $s, 'role' => $r, 'exp' => 0];
    $row = static fn(int $s): ?array => Database::fetch('SELECT * FROM live_trips WHERE trip_ref = :r', ['r' => LiveTrips::tripRef($s)]);
    $now = intdiv(time(), 60) * 60;

    if ($keep) { $s = $trip($R, $now - 20 * 60); echo 'C ' . parse_url(BusLink::url($s, 'c'), PHP_URL_QUERY) . "\nP " . parse_url(BusLink::url($s, 'p'), PHP_URL_QUERY) . "\n"; exit(0); }

    $d = $now + 40 * 86400; $a = $trip($R, $d);
    $r = BusLink::place($link($a, 'c'), [$pt($d - 5 * $H, 21.17, 72.83)], $d - 5 * $H);
    check('5 h before: wait, with the time it opens; nothing is started or kept', $r['state'] === 'wait' && $r['from'] === ($d - $H) * 1000 && $row($a) === null, $r);
    $r = BusLink::place($link($a, 'p'), [$pt($d, 21.17, 72.83)], $d); check('a family link never sends a place', $r['state'] === 'off' && $row($a) === null, $r);
    $r = BusLink::place($link($a, 'c'), [$pt($d, 21.17, 72.83)], $d); $t = $row($a);
    check('one press at departure: the trip runs, the bus is there', $r === ['state' => 'on', 'moved' => true] && $t['status'] === 'running' && abs((float) $t['last_lat'] - 21.17) < 0.001 && (int) $t['bus_id'] === $bus && $t['device_id'] === null, [$r, $t]);
    $w = BusWhere::of($a, $d + 60); check('the customer sees it live', $w['live'] === true && $w['state'] === 'running', $w);
    $n = static fn(): int => (int) Database::scalar('SELECT COUNT(*) FROM trip_locations WHERE trip_id = :t', ['t' => (int) $t['id']]);
    BusLink::place($link($a, 'c'), [$pt($d, 21.17, 72.83)], $d + 20); check('the same place sent twice is kept once', $n() === 1, $n());
    $r = BusLink::place($link($a, 'c'), [$pt($d + 60, 28.0, 81.6)], $d + 60); check('a jump of 1,200 km in a minute does not move the bus', $r['moved'] === false && abs((float) $row($a)['last_lat'] - 21.17) < 0.001, $r);
    $r = BusLink::place($link($a, 'c'), [['lat' => 1], 'x', ['t' => 'no', 'lat' => 21.2, 'lng' => 72.9], $pt($d + 90, 0, 0)], $d + 90); check('rubbish is taken and dropped', $r === ['state' => 'on', 'moved' => false], $r);
    $far = $d + 10 * $H; $r = BusLink::place($link($a, 'c'), [$pt($far - 1200, 23.0, 72.6), $pt($far - 600, 23.1, 72.62), $pt($far, 23.17, 72.62)], $far); check('after hours without network: all of them, the newest shown', $r['moved'] && abs((float) $row($a)['last_lat'] - 23.17) < 0.001, $r);
    Database::query('SET FOREIGN_KEY_CHECKS = 0'); Database::update('live_trips', ['device_id' => 987654321], 'id = :i', ['i' => (int) $t['id']]);
    $r = BusLink::place($link($a, 'c'), [$pt($far + 60, 23.18, 72.62)], $far + 60); $r2 = BusLink::place($link($a, 'c'), [$pt($far + 3600, 23.5, 72.6)], $far + 3600);
    check('the driver\'s app is sending: it keeps the bus; silent for an hour: the crew link takes over', $r['state'] === 'driver' && $r2['state'] === 'on' && $r2['moved'], [$r, $r2]);
    Database::update('live_trips', ['device_id' => null], 'id = :i', ['i' => (int) $t['id']]); Database::query('SET FOREIGN_KEY_CHECKS = 1');
    $r = BusLink::place($link($a, 'c'), [$pt($d + 35 * $H, 27.4, 81.4)], $d + 35 * $H); check('35 h on, still this journey', $r['state'] === 'on', $r);
    Database::update('schedules', ['status' => 'arrived'], 'id = :i', ['i' => $a]); $r = BusLink::place($link($a, 'c'), [$pt($d + 36 * $H, 28.0, 81.6)], $d + 36 * $H); check('arrived: nothing more is taken', $r['state'] === 'over', $r); Database::update('schedules', ['status' => 'scheduled'], 'id = :i', ['i' => $a]);
    LiveTrips::end((int) $t['id'], $d + 36 * $H); $r = BusLink::place($link($a, 'c'), [$pt($d + 36 * $H, 28.0, 81.6)], $d + 36 * $H); check('ended stays ended', $r['state'] === 'over' && $row($a)['status'] === 'completed', $r);
    $b = $trip($B, $d + 48 * $H); $e = $trip($R, $d + 20 * 86400);
    $r = BusLink::place($link($b, 'c'), [$pt($d + 48 * $H, 28.0, 81.6)], $d + 48 * $H); $r2 = BusLink::place($link($a, 'c'), [$pt($d + 48 * $H, 28.0, 81.6)], $d + 48 * $H); check('the way back is its own link; the old one is over', $r['state'] === 'on' && $r2['state'] === 'over', [$r, $r2]);
    $r = BusLink::place($link($e, 'c'), [$pt($d + 22 * 86400, 27.4, 81.4)], $d + 22 * 86400); check('a bus nobody started is not started two days late', $r['state'] === 'over' && $row($e) === null, $r);
    $c = $trip($R, $d + 30 * 86400); Database::update('schedules', ['status' => 'cancelled'], 'id = :i', ['i' => $c]); check('a cancelled bus: over', BusLink::place($link($c, 'c'), [], $d + 30 * 86400)['state'] === 'over');

    echo "-- on the web --\n";
    $x = $trip($R, $now - 600); $nul = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:8874', '-t', dirname(__DIR__)], [['pipe', 'r'], ['file', $nul, 'w'], ['file', $nul, 'w']], $pipes, dirname(__DIR__), getenv());
    for ($i = 0; $i < 40 && !@fsockopen('127.0.0.1', 8874, $en, $es, 0.2); $i++) { usleep(100000); }
    $post = static function (string $q, string $body): array { $c = curl_init(BASE . '/api/bus-live.php?' . $q); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 25]); $r = (string) curl_exec($c); return [(int) curl_getinfo($c, CURLINFO_HTTP_CODE), json_decode($r, true)]; };
    $cu = (string) parse_url(BusLink::url($x, 'c'), PHP_URL_QUERY); $pu = (string) parse_url(BusLink::url($x, 'p'), PHP_URL_QUERY); $body = (string) json_encode(['points' => [$pt($now, 21.2, 72.85)]]);
    [$k, $j] = $post($pu, $body); [$k2] = $post(str_replace('r=p', 'r=c', $pu), $body); check('a family link is refused, and so is one changed to r=c', $k === 403 && $k2 === 404 && $row($x) === null, [$k, $k2]);
    [$k] = $post($cu, 'nonsense'); check('a broken request: 400', $k === 400, $k);
    [$k, $j] = $post($cu, $body); check('the crew link: on', $k === 200 && $j['data'] === ['state' => 'on', 'moved' => true], $j);
    $g = json_decode((string) file_get_contents(BASE . '/api/bus-live.php?' . $pu), true); check('the family link shows the bus live right away', ($g['data']['where']['live'] ?? null) === true, $g['data']['where'] ?? $g);
    $hc = (string) file_get_contents(BASE . '/bus-live.php?' . $cu); $hp = (string) file_get_contents(BASE . '/bus-live.php?' . $pu); check('the button is on the crew page only', str_contains($hc, 'id="sdOn"') && !str_contains($hp, 'id="sdOn"'));
} finally {
    if (is_resource($server)) { proc_terminate($server); }
    if (!$keep) { $clean(); }
}
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
