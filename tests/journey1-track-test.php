<?php
/**
 * =====================================================================
 *  journey1-track-test.php - "सजिलो यात्रा · Simple journey" on track.php
 *  (journey1 unit 2, owner 30 Nov 2026). On the test database only:
 *
 *    1. WhereIs::journeyExtras() from a fake timeline: nextHalt (#11),
 *       nextBorder (#6), atHalt ONLY for a live GPS fix that is slow and
 *       within 2 km of the halt - never from the clock
 *    2. WhereIs::status() of a real test booking carries the three keys
 *    3. over HTTP (php -S): track.php draws the toggle, the simple section,
 *       the three big buttons + "turn on alerts", loads track-simple.js;
 *       ?simple=1 is kept on the language links; track_simple_on = 0 = the
 *       page exactly as before; api/whereis.php answers the new keys
 *    4. the strings: T.sx has the SAME keys in ne / hi / en, none empty, and
 *       every X.<key> the script reads exists
 *    5. node --check track-simple.js + a fake browser: the screen draws from
 *       the real page data, a real change (bus left) is announced only after
 *       "sound on", an aged copy is never announced
 *    6. app.template.html: the phone-GPS rail is gone, the Trip Companion
 *       opens the ticket's tracker with &simple=1
 *
 *  Own rows only: far date 2097-03-11, PNR SHG-J1T-*. The settings it
 *  changes are put back exactly.
 *
 *    php -c .claude/php-dev.ini tests/journey1-track-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);
require_once $ROOT . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/whereis.php';

if (DB_NAME !== 'shari_test') { exit("Refusing to run: DB_NAME is not shari_test.\n"); }

const J1_DATE = '2097-03-11';
const J1_TAG  = 'SHG-J1T-';
const J1_PORT = 8981;

$PASS = 0; $FAIL = 0; $SKIP = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 500) : '') . "\n"; }
}
function skip(string $l): void { global $SKIP; $SKIP++; echo "  \033[33mSKIP\033[0m  $l\n"; }
function section(string $s): void { echo "-- $s --\n"; }

$src = static fn(string $f): string => (string) file_get_contents($ROOT . '/' . $f);
/** the key is there AND null (?? would read a null as missing) */
function isNull(?array $a, string $k): bool { return is_array($a) && array_key_exists($k, $a) && $a[$k] === null; }

/* ---------------------------------------------------------------------
   1. journeyExtras from a fake timeline
--------------------------------------------------------------------- */
section('WhereIs::journeyExtras (fake timeline)');
$tl = [
    ['kind' => 'stop', 'name' => 'Surat',   'km' => 0.0,    'time' => '13:00', 'passed' => true,  'next' => false, 'eta' => null, 'border' => false],
    ['kind' => 'halt', 'name' => 'Udaipur', 'km' => 558.0,  'time' => '03:30', 'dayPlus' => 1, 'halt' => 'tea', 'haltMin' => 15, 'approx' => true, 'passed' => true, 'next' => false, 'eta' => null, 'border' => false],
    ['kind' => 'halt', 'name' => 'Kota',    'km' => 841.0,  'time' => '08:00', 'dayPlus' => 1, 'halt' => 'breakfast', 'haltMin' => 30, 'approx' => true, 'passed' => false, 'next' => true, 'eta' => 240, 'border' => false],
    ['kind' => 'halt', 'name' => 'Jhansi',  'km' => 1164.0, 'time' => '13:30', 'dayPlus' => 1, 'halt' => 'lunch', 'haltMin' => 40, 'approx' => true, 'passed' => false, 'next' => false, 'eta' => 500, 'border' => false],
    ['kind' => 'stop', 'name' => 'Rupaidiha', 'km' => 1700.0, 'time' => '06:00', 'dayPlus' => 2, 'passed' => false, 'next' => false, 'eta' => 900, 'border' => true],
];
$base = ['state' => 'on_route', 'live' => true, 'kmh' => 3, 'timeline' => $tl, 'progress' => ['km' => 559, 'pct' => 32.9, 'source' => 'gps']];

$x = WhereIs::journeyExtras($base);
check('live, 3 km/h, 1 km past the Udaipur tea halt: atHalt = Udaipur tea 15 min',
    ($x['atHalt']['name'] ?? '') === 'Udaipur' && ($x['atHalt']['kind'] ?? '') === 'tea' && ($x['atHalt']['haltMin'] ?? 0) === 15, json_encode($x['atHalt']));
check('...nextHalt = the first halt not passed (Kota breakfast), GPS eta 240, not approximate-by-clock',
    ($x['nextHalt']['name'] ?? '') === 'Kota' && ($x['nextHalt']['kind'] ?? '') === 'breakfast' && ($x['nextHalt']['eta'] ?? null) === 240
    && ($x['nextHalt']['haltMin'] ?? 0) === 30 && ($x['nextHalt']['time'] ?? '') === '08:00', json_encode($x['nextHalt']));
check('...nextBorder = Rupaidiha, GPS eta 900, not at it, not passed', ($x['nextBorder']['name'] ?? '') === 'Rupaidiha' && ($x['nextBorder']['eta'] ?? null) === 900
    && ($x['nextBorder']['at'] ?? true) === false && ($x['nextBorder']['passed'] ?? true) === false && ($x['nextBorder']['source'] ?? '') === 'gps', json_encode($x['nextBorder']));

$x = WhereIs::journeyExtras(['kmh' => 62] + $base);
check('the same place at 62 km/h: NOT at a halt (driving past it)', $x['atHalt'] === null);
$x = WhereIs::journeyExtras(['progress' => ['km' => 600, 'pct' => 35, 'source' => 'gps']] + $base);
check('slow but 42 km from any halt: NOT at a halt', $x['atHalt'] === null);
$x = WhereIs::journeyExtras(['kmh' => null] + $base);
check('no speed in the fix: never assumed stopped', $x['atHalt'] === null);

$tt = ['live' => false, 'kmh' => null, 'progress' => ['km' => 559, 'pct' => 32.9, 'source' => 'timetable']] + $base;
$x = WhereIs::journeyExtras($tt);
check('timetable only (no live fix): no atHalt, nextHalt has no eta and is an estimate, border has no eta',
    $x['atHalt'] === null && isNull($x['nextHalt'], 'eta') && ($x['nextHalt']['approx'] ?? false) === true
    && isNull($x['nextBorder'], 'eta') && ($x['nextBorder']['source'] ?? '') === 'timetable', json_encode($x));

$atB = ['kmh' => 4, 'progress' => ['km' => 1699, 'pct' => 99.9, 'source' => 'gps'], 'timeline' => array_map(static function (array $r): array {
    $r['passed'] = $r['name'] !== 'Rupaidiha' ? true : true; $r['next'] = false; return $r; }, $tl)] + $base;
$x = WhereIs::journeyExtras($atB);
check('live 1 km from the border row: nextBorder.at = true and not "passed" (even when the row counts as passed)',
    ($x['nextBorder']['at'] ?? false) === true && ($x['nextBorder']['passed'] ?? true) === false && isNull($x['nextBorder'], 'eta'), json_encode($x['nextBorder']));
check('...every halt behind: no next halt', $x['nextHalt'] === null);

/* review: a from-Nepal coach STARTS at the border (Rupaidiha) - parked there it is never "at the border now" */
$inb = ['kmh' => 0, 'progress' => ['km' => 0, 'pct' => 0, 'source' => 'gps'], 'timeline' => [
    ['kind' => 'stop', 'name' => 'Rupaidiha', 'km' => 0.0, 'time' => '17:00', 'passed' => false, 'next' => true, 'eta' => 0, 'border' => true],
    ['kind' => 'stop', 'name' => 'Lucknow', 'km' => 130.0, 'time' => '21:00', 'passed' => false, 'next' => false, 'eta' => 150, 'border' => false],
]] + $base;
$x = WhereIs::journeyExtras($inb);
check('review: a from-Nepal coach parked at its Rupaidiha start: no nextBorder, never "at the border now"', $x['nextBorder'] === null, json_encode($x['nextBorder']));
check('review: "the bus has left" is announced from a real departure only (not the clock state, not a parked live phone)',
    str_contains($src('assets/js/track-simple.js'), 'function leftReal(d)') && !preg_match('/!started\(a\) && started\(b\)/', $src('assets/js/track-simple.js')));
check('review: an aged copy drops the GPS extras (atHalt, halt / border ETA, at the border)',
    str_contains($src('track.php'), 'o.atHalt = null;') && str_contains($src('track.php'), 'o.nextBorder.at = false;'));

$x = WhereIs::journeyExtras(['state' => 'arrived', 'progress' => ['km' => 1700, 'pct' => 100, 'source' => 'done']] + $base);
check('arrived: no next halt, no atHalt, border passed', $x['nextHalt'] === null && $x['atHalt'] === null && ($x['nextBorder']['passed'] ?? false) === true);
$x = WhereIs::journeyExtras(['timeline' => []]);
check('no timeline: the three keys, all null', array_keys($x) === ['nextHalt', 'nextBorder', 'atHalt'] && $x['nextHalt'] === null && $x['nextBorder'] === null && $x['atHalt'] === null);

/* ---------------------------------------------------------------------
   4a. source pins (strings, script, CSS, template, migration)
--------------------------------------------------------------------- */
section('source');
$track = $src('track.php'); $js = $src('assets/js/track-simple.js'); $css = $src('assets/css/track-simple.css');
$tpl = $src('app.template.html'); $mig = $src('database/upgrade-2026-11-30-journey1-track.sql');
check('migration: INSERT IGNORE of track_simple_on + track_simple_pics_on (default 1)', str_contains($mig, 'INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public)')
    && preg_match("/\\('track_simple_on',\\s*'1'/", $mig) === 1 && preg_match("/\\('track_simple_pics_on',\\s*'1'/", $mig) === 1);
check('track.php: switch track_simple_on, the poll stays small (pictures only on the first paint)', str_contains($track, "Settings::getBool('track_simple_on', true)")
    && !str_contains($src('api/whereis.php'), 'pics'));
check('track.php: the fx1 pins still hold (stale setting, one request at a time, istNote outside the script)', str_contains($track, "Settings::getInt('track_stale_sec', 60)")
    && str_contains($track, 'if (document.hidden || busy) return;') && str_contains($track, "'mapSub', 'istNote'])"));
check('track.php: a satellite picture keeps the Esri credit line', str_contains($track, "'Satellite: Esri, Maxar, Earthstar Geographics'"));
check('CSS: Simple hides the details, reduced motion + Save-Data respected', str_contains($css, ':root[data-simple="1"] .det{display:none!important}')
    && str_contains($css, ':root[data-motion="reduced"]') && str_contains($css, 'prefers-reduced-motion') && str_contains($css, ':root[data-save="1"] .sx-bus img{display:none}'));
check('CSS: the three action buttons are 76 px, the switch 52 px, the alert button 58 px', str_contains($css, 'min-height:76px') && str_contains($css, 'min-height:52px') && str_contains($css, 'min-height:58px'));
check('JS: speech falls back ne-NP -> hi-IN at rate 0.9; chime 660 -> 990 Hz; vibrate 200-100-200', str_contains($js, "['ne-NP', 'ne', 'hi-IN', 'hi']") && str_contains($js, 'u.rate = 0.9')
    && str_contains($js, '[660, 990]') && str_contains($js, 'navigator.vibrate([200, 100, 200])'));
check('JS: push uses /api/push.php subscribe with this pnr + the track key', str_contains($js, "action: 'subscribe'") && str_contains($js, "pnr: PNR, k: P.k"));
check('JS: an aged copy is never announced; sound only after the tap', str_contains($js, 'if (!fresh()) return;') && str_contains($js, 'if (!A.unlocked) return;'));
check('app.template.html: the phone-GPS rail is gone (no #ltRail, no Start live GPS)', !str_contains($tpl, 'id="ltRail"') && !str_contains($tpl, 'Start live GPS') && !str_contains($tpl, 'id="ltStartBtn"'));
check('app.template.html: Trip Companion opens the ticket tracker with simple=1', str_contains($tpl, 'id="tcOpenTrack"') && str_contains($tpl, "b.trackUrl") && str_contains($tpl, "'simple=1'")
    && str_contains($tpl, 'लाइभ बस हेर्नुहोस् · Open live tracking'));
check('app.template.html: the real whereis banner (#tcManualLive) stays', str_contains($tpl, 'id="tcManualLive"'));

$node = null;
foreach (['node', 'node.exe'] as $n) {
    $o = []; $rc = 1;
    @exec($n . ' --version 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'), $o, $rc);
    if ($rc === 0) { $node = $n; break; }
}
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'j1trk-' . getmypid();
@mkdir($tmp, 0700, true);
$nodeRun = static function (array $args) use (&$node): array {
    $p = proc_open(array_merge([$node], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) { return [1, '', 'could not start node']; }
    fclose($pipes[0]);
    $o = (string) stream_get_contents($pipes[1]); $e = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($p), $o, $e];
};
if ($node === null) {
    skip('node --check assets/js/track-simple.js (node is not installed)');
} else {
    [$rc, , $err] = $nodeRun(['--check', $ROOT . '/assets/js/track-simple.js']);
    check('node --check assets/js/track-simple.js', $rc === 0, $err);
}

/* ---------------------------------------------------------------------
   2 + 3. a real test booking, then the page over HTTP
--------------------------------------------------------------------- */
$KEYS = ['track_simple_on', 'track_simple_pics_on'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT svalue, stype, sgroup, is_public FROM settings WHERE skey = :k', ['k' => $k]); }
$restore = static function () use ($saved): void {
    foreach ($saved as $k => $row) {
        if ($row === null) {
            Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        } else {
            Database::run('INSERT INTO settings (skey, svalue, stype, sgroup, is_public) VALUES (:k, :v, :t, :g, :p)
                 ON DUPLICATE KEY UPDATE svalue = VALUES(svalue), stype = VALUES(stype)',
                ['k' => $k, 'v' => $row['svalue'], 't' => $row['stype'], 'g' => $row['sgroup'], 'p' => (int) $row['is_public']]);
        }
    }
    Settings::flush();
};
$cleanup = static function (): void {
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE pnr LIKE '" . J1_TAG . "%'") as $b) {
        Database::delete('booking_legs', 'booking_id = :b', ['b' => (int) $b['id']]);
        Database::delete('bookings', 'id = :b', ['b' => (int) $b['id']]);
    }
    foreach (Database::fetchAll('SELECT id FROM schedules WHERE travel_date = :a', ['a' => J1_DATE]) as $s) {
        Database::delete('schedules', 'id = :s', ['s' => (int) $s['id']]);
    }
};
$setting = static function (string $k, string $v): void { Settings::set($k, $v, 'bool', 'gps'); Settings::flush(); };

$server = null;
$cleanup();
try {
    foreach ($KEYS as $k) { check("setting $k is in the test database (migration applied)", $saved[$k] !== null); }
    $setting('track_simple_on', '1'); $setting('track_simple_pics_on', '1');

    section('WhereIs::status (a real test booking)');
    $route = Database::fetch("SELECT id FROM routes WHERE route_code = 'r2' AND is_active = 1") ?? Database::fetch('SELECT id FROM routes WHERE is_active = 1 ORDER BY id LIMIT 1');
    $sid = (int) Seats::schedule((int) $route['id'], J1_DATE)['id'];
    $pnr = J1_TAG . strtoupper(substr(md5(uniqid('', true)), 0, 8));
    $bid = Database::insert('bookings', ['pnr' => $pnr, 'contact_phone' => '9811100931', 'contact_country_code' => '977', 'total_amount' => 2000, 'status' => 'confirmed', 'source' => 'admin']);
    Database::insert('booking_legs', ['booking_id' => $bid, 'schedule_id' => $sid, 'travel_date' => J1_DATE, 'seat_count' => 1, 'boarding_stop' => 'Surat']);
    $st = WhereIs::status(BookingService::findByPnr($pnr));
    check('status() carries nextHalt / nextBorder / atHalt', array_key_exists('nextHalt', $st) && array_key_exists('nextBorder', $st) && array_key_exists('atHalt', $st), implode(',', array_keys($st)));
    check('...a far-future trip: not live, so never "at a halt"', empty($st['live']) && $st['atHalt'] === null);
    $haltRows = array_filter((array) ($st['timeline'] ?? []), static fn($r) => ($r['kind'] ?? '') === 'halt');
    if ($haltRows !== []) {
        check('...route with halts: nextHalt is its first halt, as an estimate (no GPS eta)', ($st['nextHalt']['name'] ?? '') === (string) reset($haltRows)['name']
            && isNull($st['nextHalt'], 'eta') && ($st['nextHalt']['approx'] ?? false) === true, json_encode($st['nextHalt']));
    } else {
        skip('route has no halts in the test database');
    }

    section('HTTP: track.php + api/whereis.php');
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $cmd  = [PHP_BINARY];
    if (($ini = php_ini_loaded_file()) !== false) { $cmd[] = '-c'; $cmd[] = $ini; }
    array_push($cmd, '-S', '127.0.0.1:' . J1_PORT, '-t', $ROOT);
    $server = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
    $http = static function (string $path): array {
        $ch = curl_init('http://127.0.0.1:' . J1_PORT . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_NOPROXY => '*']);
        $body = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['code' => $code, 'body' => $body];
    };
    $up = false;
    for ($i = 0; $i < 50 && !$up; $i++) { usleep(200000); $up = $http('/robots.txt')['code'] > 0; }
    if (!$up) {
        check('php -S started on 127.0.0.1:' . J1_PORT, false);
    } else {
        Database::run("DELETE FROM rate_limits WHERE identifier IN ('127.0.0.1', '::1') AND (bucket LIKE 'track%' OR bucket LIKE 'whereis%')");   // our own buckets only (shared test db)
        $k = Ticket::trackToken($pnr);
        $pages = [];
        foreach (['ne', 'hi', 'en'] as $l) {
            $pages[$l] = $http('/track.php?pnr=' . urlencode($pnr) . '&k=' . $k . '&lang=' . $l);
        }
        $ne = $pages['ne']['body'];
        check('track.php (ne) answers 200', $pages['ne']['code'] === 200, (string) $pages['ne']['code']);
        check('...the Simple / Details switch (52 px buttons) and the simple section', str_contains($ne, 'id="sxOn"') && str_contains($ne, 'id="sxOff"') && str_contains($ne, '<section id="simple"'));
        check('...the three big buttons: Listen, Family, Office (tel)', str_contains($ne, 'id="sxSpeak"') && str_contains($ne, 'सुन्नुहोस्') && str_contains($ne, 'id="sxFamily"')
            && str_contains($ne, 'परिवारलाई पठाउनुहोस्') && preg_match('/id="sxOffice" href="tel:[0-9+]+"/', $ne) === 1);
        check('...the "turn on alerts with sound" button, the banner, the road scene with the bus picture', str_contains($ne, 'id="sxAlerts"') && str_contains($ne, 'सूचना खोल्नुहोस् · आवाजसहित')
            && str_contains($ne, 'id="sxBanner"') && str_contains($ne, 'id="sxScene"') && str_contains($ne, 'bus-cutout-t.webp'));
        check('...the details stay in .det; the script + CSS are loaded', str_contains($ne, '<div class="det">') && str_contains($ne, '/assets/js/track-simple.js?v=') && str_contains($ne, '/assets/css/track-simple.css?v='));
        check('...the mode is decided before the first frame (saved choice, else ON for ne/hi on touch)', str_contains($ne, "localStorage.getItem('shg:trkSimple')") && str_contains($ne, '(pointer:coarse)'));
        check('...S.P has the share text, the self link with the track key, push and the until date', str_contains($ne, 'S.P = {') && str_contains($ne, '"k":"' . $k . '"') && str_contains($ne, '"push":{') && str_contains($ne, '"until":"'));
        if (str_contains($ne, 'id="sxBorder"')) {
            check('...border step cards (route touches Nepal), first step from travel-info "At the border"', str_contains($ne, 'रुपैडिहामा रोकिन्छ') && str_contains($ne, 'बोर्डर पार गर्ने तरिका'));
        } else {
            skip('border cards: this route does not touch Nepal in the test database');
        }

        $f1 = $http('/track.php?pnr=' . urlencode($pnr) . '&k=' . $k . '&lang=ne&simple=1')['body'];
        check('?simple=1: forced for this visit, and the language links keep it', str_contains($f1, 'f="1"') && str_contains($f1, '&amp;lang=hi&amp;simple=1'));

        /* 4. the strings: the same keys in ne / hi / en, none empty; every X.key the script reads exists */
        $sx = [];
        foreach ($pages as $l => $pg) {
            if (preg_match('/\n  var T = (\{.*\});\n/', $pg['body'], $m) === 1) {
                $sx[$l] = (array) ((json_decode($m[1], true) ?? [])['sx'] ?? []);
            }
        }
        $kk = array_map(static fn(array $a): array => array_keys($a), $sx);
        check('T.sx exported in ne / hi / en', count($sx) === 3 && count($sx['ne']) > 30, implode(',', array_keys($sx)));
        check('...the same keys in all three languages', count($sx) === 3 && $kk['ne'] === $kk['hi'] && $kk['hi'] === $kk['en']);
        $empty = [];
        foreach ($sx as $l => $a) { foreach ($a as $key => $v) { if ($v === '' || $v === []) { $empty[] = "$l.$key"; } } }
        check('...none empty', $empty === [], implode(', ', $empty));
        preg_match_all('/\bX\.([A-Za-z]+)/', $js, $mm);
        $missing = array_values(array_diff(array_unique($mm[1]), array_keys($sx['en'] ?? [])));
        check('every X.<key> in track-simple.js exists in T.sx', $missing === [], implode(', ', $missing));
        check('...Nepali first: ne strings are Devanagari', preg_match('/\p{Devanagari}/u', (string) ($sx['ne']['speak'] ?? '')) === 1 && preg_match('/\p{Devanagari}/u', (string) ($sx['hi']['speak'] ?? '')) === 1);

        $w = json_decode($http('/api/whereis.php?pnr=' . urlencode($pnr) . '&k=' . $k)['body'], true);
        $wd = (array) ($w['data'] ?? []);
        check('api/whereis.php answers nextHalt / nextBorder / atHalt and no pictures (the poll stays small)', ($w['ok'] ?? false) === true
            && array_key_exists('nextHalt', $wd) && array_key_exists('nextBorder', $wd) && array_key_exists('atHalt', $wd) && !array_key_exists('pics', $wd));

        /* 5. a fake browser: the real page data through track-live.js + track-simple.js */
        if ($node !== null && preg_match('/var S = window\.SHG_TRACK = \{T: T, fill: fill, D: (.*)\};\n/', $ne, $md) === 1
            && preg_match('/\n  var T = (\{.*\});\n/', $ne, $mt) === 1 && preg_match('/\n  S\.P = (\{.*\}); S\.stale = (\d+);/', $ne, $mp) === 1) {
            $harness = <<<'JS'
var els = {}, store = {}, timers = [];
function cls() { var s = {}; return { add: function (c) { s[c] = 1; }, remove: function (c) { delete s[c]; }, toggle: function (c, on) { if (on === undefined) on = !s[c]; if (on) s[c] = 1; else delete s[c]; return on; }, contains: function (c) { return !!s[c]; } }; }
function el(id) {
  if (!els[id]) els[id] = { id: id, textContent: '', innerHTML: '', className: '', href: '', attrs: {}, classList: cls(), style: { setProperty: function (k, v) { this[k] = v; } },
    setAttribute: function (k, v) { this.attrs[k] = String(v); }, getAttribute: function (k) { return this.attrs[k] === undefined ? null : this.attrs[k]; },
    addEventListener: function (t, f) { this['on' + t] = f; }, removeEventListener: function () {} };
  return els[id];
}
global.window = global;
global.document = { getElementById: el, documentElement: el('<html>'), hidden: false, addEventListener: function () {}, removeEventListener: function () {} };
global.localStorage = { getItem: function (k) { return k in store ? store[k] : null; }, setItem: function (k, v) { store[k] = String(v); } };
global.setInterval = function () { return 0; };
global.setTimeout = function (f) { timers.push(f); return 0; };
global.clearTimeout = function () {};
Object.defineProperty(global, 'navigator', { value: { vibrate: function (p) { global.buzzed = p; return true; } }, configurable: true });
var T = __T__;
function fill(s, a) { return String(s).replace(/%(\d)\$[ds]/g, function (m, n) { var v = a[+n - 1]; return v === undefined || v === null ? '' : String(v); }).replace(/%[ds]/, function () { var v = a[0]; return v == null ? '' : String(v); }); }
el('<html>').setAttribute('data-simple', '1'); el('sxOn').setAttribute('data-v', '1'); el('sxOff').setAttribute('data-v', '0');
var S = window.SHG_TRACK = { T: T, fill: fill, D: __D__ };
S.P = __P__; S.stale = __STALE__; S.okAt = Date.now();
var out = {};
require(__LIVE__);
require(__SIMPLE__);
out.title0 = el('sxTitle').textContent;
out.tag0 = el('sxTag').textContent;
out.rail0 = el('sxRail').innerHTML.length;
out.pressed = el('sxOn').getAttribute('aria-pressed');
/* a real change WITHOUT sound on: nothing */
var d1 = JSON.parse(JSON.stringify(S.D)); d1.state = 'on_route'; d1.runningSinceMin = 5; d1.progress = { km: 20, pct: 1.2, source: 'timetable' };
S.okAt = Date.now(); S.extra(d1);
out.banner1 = el('sxBannerT').textContent;
/* "sound on" (the tap), then a real change: the bus is live and late */
el('sxAlerts').onclick();
out.armed = store['shg:trkSound:' + S.P.pnr];
var d2 = JSON.parse(JSON.stringify(d1)); d2.delayMin = 45;
S.okAt = Date.now(); S.extra(d2);
out.banner2 = el('sxBannerT').textContent;
out.buzz = JSON.stringify(global.buzzed || null);
out.chips2 = el('sxChips').innerHTML;
/* review: the same news is said once - the office delay 45 -> 0 -> 45 again is not a second alert */
el('sxBannerT').textContent = '';
var d2b = JSON.parse(JSON.stringify(d2)); d2b.delayMin = 0; S.okAt = Date.now(); S.extra(d2b);
var d2c = JSON.parse(JSON.stringify(d2)); S.okAt = Date.now(); S.extra(d2c);
out.bannerRepeat = el('sxBannerT').textContent;
/* an aged copy (no fresh answer for minutes) is never news */
el('sxBannerT').textContent = '';
var d3 = JSON.parse(JSON.stringify(d2)); d3.delayMin = 120;
S.okAt = Date.now() - 10 * 60000; S.extra(d3);
out.banner3 = el('sxBannerT').textContent;
out.saved3 = el('sxSaved').textContent;
/* switch to Details and back: remembered */
el('sxOff').onclick(); out.mode = el('<html>').getAttribute('data-simple'); out.remembered = store['shg:trkSimple'];
console.log(JSON.stringify(out));
JS;
            $harness = strtr($harness, ['__T__' => $mt[1], '__D__' => $md[1], '__P__' => $mp[1], '__STALE__' => $mp[2],
                '__LIVE__' => json_encode($ROOT . '/assets/js/track-live.js'), '__SIMPLE__' => json_encode($ROOT . '/assets/js/track-simple.js')]);
            $hf = $tmp . DIRECTORY_SEPARATOR . 'harness.js';
            file_put_contents($hf, $harness);
            [$rc, $o, $err] = $nodeRun([$hf]);
            $lines = explode("\n", trim($o));   // not preg_split('/\R/') without /u: 0x85 sits inside Devanagari letters
            $r = json_decode(trim((string) end($lines)), true);
            check('fake browser: the scripts run on the real page data', $rc === 0 && is_array($r), 'rc=' . $rc . ' ' . trim($err . ' ' . $o));
            $r = is_array($r) ? $r : [];
            check('...first paint: a status sentence, a scene tag ("not left yet"), the big list drawn, Simple pressed',
                ($r['title0'] ?? '') !== '' && ($r['tag0'] ?? '') === ($sx['ne']['notLeft'] ?? '?') && ($r['rail0'] ?? 0) > 50 && ($r['pressed'] ?? '') === 'true', json_encode($r));
            check('...a real change before "sound on": no banner', ($r['banner1'] ?? 'x') === '');
            check('..."sound on" is remembered for this ticket', ($r['armed'] ?? '') === '1');
            check('...then the office delay grows: a banner "late" + vibrate 200-100-200, the delay chip says office',
                str_contains((string) ($r['banner2'] ?? ''), fill_ne_late($sx['ne'] ?? [])) && ($r['buzz'] ?? '') === '[200,100,200]' && str_contains((string) ($r['chips2'] ?? ''), (string) ($sx['ne']['byOffice'] ?? '?')), json_encode($r));
            check('...review: the same delay coming back (45 -> 0 -> 45 min) is not announced again', ($r['bannerRepeat'] ?? 'x') === '', json_encode($r));
            check('...an aged copy (no answer for 10 min): no banner, "saved HH:MM" shown', ($r['banner3'] ?? 'x') === '' && str_contains((string) ($r['saved3'] ?? ''), explode(' ·', (string) ($sx['ne']['saved'] ?? '?'))[0]), json_encode($r));
            check('...Details tapped: the page switches and remembers it', ($r['mode'] ?? '') === '0' && ($r['remembered'] ?? '') === '0');
        } else {
            skip('fake browser (node missing or page data not found)');
        }

        /* 3b. switch off: the page exactly as before */
        $setting('track_simple_on', '0');
        $off = $http('/track.php?pnr=' . urlencode($pnr) . '&k=' . $k . '&lang=ne');
        check('track_simple_on = 0: no switch, no simple section, no script; the details still draw', $off['code'] === 200 && !str_contains($off['body'], 'id="sxOn"')
            && !str_contains($off['body'], '<section id="simple"') && !str_contains($off['body'], 'track-simple.js') && str_contains($off['body'], 'id="headCard"'));
        $setting('track_simple_on', '1');
        $bad = $http('/track.php?pnr=' . urlencode($pnr) . '&k=wrongkey0000000000xx');
        check('a wrong key: 404, no simple section, nothing of the trip leaks', $bad['code'] === 404 && !str_contains($bad['body'], 'id="simple"') && !str_contains($bad['body'], 'S.P ='));
    }
} catch (Throwable $e) {
    check('database / HTTP part threw: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    try {
        $restore();
        $cleanup();
        $left = (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE pnr LIKE '" . J1_TAG . "%'", [], 0)
              + (int) Database::scalar('SELECT COUNT(*) FROM schedules WHERE travel_date = :a', ['a' => J1_DATE], 0);
        check('nothing left behind', $left === 0);
        $same = true;
        foreach ($KEYS as $kk2) {
            $nowRow = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $kk2]);
            $same = $same && (($saved[$kk2]['svalue'] ?? null) === ($nowRow['svalue'] ?? null));
        }
        check('the settings are back exactly as they were', $same);
    } catch (Throwable $e) {
        check('clean-up', false, $e->getMessage());
    }
    foreach ((array) glob($tmp . DIRECTORY_SEPARATOR . '*') as $f) { @unlink((string) $f); }
    @rmdir($tmp);
}

/** "45 मिनेट ढिलो" as the script builds it (X.annLate with the minutes). */
function fill_ne_late(array $sx): string
{
    return str_replace('%s', '45 मिनेट', (string) ($sx['annLate'] ?? '?'));
}

echo "\n  $PASS passed, $FAIL failed" . ($SKIP > 0 ? ", $SKIP skipped" : '') . "\n";
exit($FAIL === 0 ? 0 : 1);
