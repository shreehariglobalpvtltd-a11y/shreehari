<?php
/**
 * =====================================================================
 *  ops1-announce-test.php - crew / office announcements to passengers
 *  (ops1, owner 30 Nov 2026: includes/journeynotify.php announce(),
 *  api/driver.php action=announce, includes/whereis.php announcements,
 *  admin/api/trip-announce.php + the Bus Control panel, track-simple.js).
 *  On the test database only:
 *
 *    1. the free text: no links, no phone numbers (Devanagari digits too), 160 chars
 *    2. who hears it (annRecipient): on-board kinds vs late / custom, GPS vs no GPS
 *    3. announce(): only that departure's passengers, one updating push that rings,
 *       the sender's role in the words, WhatsApp only in the 24 h window
 *    4. dedupe: same trip + kind + minutes within 5 min = one (the earlier id)
 *    5. late: sets schedules.delay_minutes / delay_note, waiting first, and the
 *       driver's delay tap (onDelay) does not ring a second time
 *    6. daily cap: 12 per departure per day
 *    7. refusals: unknown kind, minutes, unnamed sender, cancelled trip, switch off
 *    8. WhereIs announcements: shape, newest first, max 5, last 6 h only
 *    9. staff scope: office / agent (own sales) / counter (own desk) / none
 *   10. XSS: the text is escaped wherever it is drawn
 *   10b. ops1 review: staff only on a departure still on the road (today .. 2 days back, not
 *       arrived); "late" re-times the trip only for the crew (driver_delay_to_schedule) or
 *       schedules.manage; the driver's delay tap then "late" = one ring; halt notices silent at
 *       night (board_back / late still ring, no WhatsApp at night for a halt); the cron's
 *       halt_on is not rung again after the crew's "meal 30"; a return ticket riding the
 *       departure hears it too; free text never rings a family (track link) phone
 *   11. over HTTP (php -S): api/driver.php me.crew + announce (crew must hold the trip),
 *       track.php renders the text escaped
 *   12. over HTTP: Bus Control panel + admin/api/trip-announce.php on a departure TODAY
 *       (an extra bus, slot OA_SLOT, removed afterwards): office / agent / viewer, the
 *       far-future trip refused, an agent's "late" never re-times the trip
 *
 *    php -c .claude/php-dev.ini tests/ops1-announce-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/journeynotify.php';
require_once INCLUDE_PATH . '/livetrips.php';
require_once INCLUDE_PATH . '/driverauth.php';

if (DB_NAME !== 'shari_test') { exit("Refusing to run: DB_NAME is not shari_test.\n"); }

const OA_D1     = '2099-11-10';
const OA_D2     = '2099-11-11';
const OA_TAG    = 'SHG-OA1-';
const OA_PHONE  = '9000009881';
const OA_PHONE2 = '9000009882';
const OA_DESK   = 'OPS1T';
const OA_FAKE_ADMIN = 99000077;
const OA_PW   = 'Oa1Announce@12345';
const OA_SLOT = 231;   // ops1 review: the test's own extra bus TODAY (section 12) - no real departure has slot 231
$RUN = bin2hex(random_bytes(3));
$ACC = ['manager' => 'oa1-manager-' . $RUN, 'agent' => 'oa1-agent-' . $RUN, 'viewer' => 'oa1-viewer-' . $RUN];
$ADM = [];

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 600) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }
/** @return array{0:int, 1:mixed} */
function oaHttp(string $url, string $token = '', ?array $json = null): array {
    $ch = curl_init($url);
    $h  = ['Accept: application/json'];
    if ($token !== '') { $h[] = 'X-Driver-Token: ' . $token; }
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_NOPROXY => '*'];
    if ($json !== null) {
        $h[] = 'Content-Type: application/json';
        $opt[CURLOPT_POST] = true;
        $opt[CURLOPT_POSTFIELDS] = json_encode($json);
    }
    $opt[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opt);
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = json_decode($body, true);
    return [$code, $j ?? $body];
}
/** A cookie-jar request (the staff pages): $form = a form post, $json = a JSON post with the CSRF header. */
function oaReq(string $base, string $method, string $url, string $jar, ?array $form = null, ?array $json = null, string $csrf = ''): array {
    $ch = curl_init($base . $url);
    $h  = ['Accept: application/json, text/html'];
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60, CURLOPT_NOPROXY => '*'];
    if ($form !== null) {
        $opt[CURLOPT_POSTFIELDS] = http_build_query($form);
    } elseif ($json !== null) {
        $h[] = 'Content-Type: application/json';
        if ($csrf !== '') { $h[] = 'X-CSRF-Token: ' . $csrf; }
        $opt[CURLOPT_POSTFIELDS] = json_encode($json);
    }
    $opt[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opt);
    $raw  = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hsz  = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $head = substr($raw, 0, $hsz);
    $loc  = preg_match('/^Location:\s*(.+)$/mi', $head, $m) === 1 ? trim($m[1]) : '';
    return ['code' => $code, 'body' => substr($raw, $hsz), 'location' => $loc];
}
function oaCsrf(string $html): string {
    if (preg_match('/name="shg_csrf" value="([a-f0-9]+)"/', $html, $m) === 1) { return $m[1]; }
    return preg_match('/<meta name="(?:csrf-token|csrf|shg-admin-csrf)" content="([a-f0-9]+)"/', $html, $m) === 1 ? $m[1] : '';
}
/** @return array{0:?int, 1:string} code + message of the refusal, [null, ''] when announce() went through */
function oaRefused(callable $fn): array {
    try { $fn(); } catch (AnnounceRefused $e) { return [(int) $e->getCode(), $e->getMessage()]; }
    return [null, ''];
}

if (!JourneyNotify::available() || !JourneyNotify::annAvailable()) {
    check('journey1 + ops1 migrations applied (upgrade-2026-11-30-journey1-notify.sql, upgrade-2026-11-30-ops1-announce.sql)', false);
    echo "\n  $PASS passed, $FAIL failed\n";
    exit(1);
}

/* ---------------- settings: snapshot, put back exactly ---------------- */
$KEYS = ['trip_announce_on', 'journey_notify_on', 'journey_late_on', 'journey_late_min', 'journey_wa_fallback_on', 'track_link_days', 'track_simple_on',
         'journey_halt_on', 'journey_night_silent_on', 'driver_delay_to_schedule'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT skey, svalue, stype, sgroup, label, is_public FROM settings WHERE skey = :k', ['k' => $k]); }
$restoreSettings = static function () use ($KEYS, $saved): void {
    foreach ($KEYS as $k) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        if ($saved[$k] !== null) { Database::insert('settings', $saved[$k]); }
    }
    Settings::flush();
};
$setDefaults = static function () use ($KEYS): void {
    foreach ($KEYS as $k) { Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]); }
    Settings::set('journey_notify_on', true, 'bool', 'journey');
    Settings::flush();
};

$cleanup = static function () use (&$ADM, $ACC): void {
    $sids = array_map(static fn(array $r): int => (int) $r['id'], Database::fetchAll('SELECT id FROM schedules WHERE travel_date IN (:a, :b) OR slot = :x',
        ['a' => OA_D1, 'b' => OA_D2, 'x' => OA_SLOT]));
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE pnr LIKE '" . OA_TAG . "%'") as $b) {
        $bid = (int) $b['id'];
        Database::delete('journey_notices', 'booking_id = :b', ['b' => $bid]);
        Database::delete('push_log', 'booking_id = :b', ['b' => $bid]);
        Database::delete('booking_passengers', 'booking_id = :b', ['b' => $bid]);
        Database::delete('booking_legs', 'booking_id = :b', ['b' => $bid]);
        Database::delete('bookings', 'id = :b', ['b' => $bid]);
    }
    foreach ($sids as $sid) {
        Database::delete('journey_notices', 'schedule_id = :s', ['s' => $sid]);
        Database::delete('trip_announcements', 'schedule_id = :s', ['s' => $sid]);
        Database::delete('live_trips', 'schedule_id = :s', ['s' => $sid]);
        Database::run("DELETE FROM audit_logs WHERE entity_type = 'schedule' AND entity_id = :s", ['s' => (string) $sid]);
        Database::delete('schedules', 'id = :s', ['s' => $sid]);
    }
    foreach (Database::fetchAll('SELECT id FROM drivers WHERE phone IN (:p, :q)', ['p' => OA_PHONE, 'q' => OA_PHONE2]) as $d) {
        Database::delete('live_trips', 'driver_id = :d', ['d' => (int) $d['id']]);
        Database::run('DELETE FROM rate_limits WHERE identifier = :i', ['i' => 'drv' . (int) $d['id']]);
        foreach (Database::fetchAll('SELECT id FROM driver_devices WHERE driver_id = :d', ['d' => (int) $d['id']]) as $dev) {
            Database::run('DELETE FROM rate_limits WHERE identifier = :i', ['i' => 'dev' . (int) $dev['id']]);
        }
        Database::run("DELETE FROM audit_logs WHERE entity_type = 'driver' AND entity_id = :i", ['i' => (string) $d['id']]);
        Database::delete('driver_devices', 'driver_id = :d', ['d' => (int) $d['id']]);
        Database::delete('drivers', 'id = :d', ['d' => (int) $d['id']]);
    }
    Database::delete('admin_profiles', 'admin_id = :a', ['a' => OA_FAKE_ADMIN]);
    foreach ($ACC as $u) {
        $aid = (int) Database::scalar('SELECT id FROM admins WHERE username = :u', ['u' => $u], 0);
        if ($aid > 0) {
            try { Database::delete('admin_sessions', 'admin_id = :a', ['a' => $aid]); } catch (Throwable $e) {}
            try { Database::run("DELETE FROM audit_logs WHERE actor_id = :a OR (entity_type = 'admin' AND entity_id = :s)", ['a' => $aid, 's' => (string) $aid]); } catch (Throwable $e) {}
            try { Database::run("DELETE FROM kv_store WHERE kscope = 'nav_use' AND kkey = :k", ['k' => 'a' . $aid]); } catch (Throwable $e) {}
            try { Database::run('DELETE FROM rate_limits WHERE identifier = :i', ['i' => 'admin:' . $aid]); } catch (Throwable $e) {}
            try { Database::delete('admin_profiles', 'admin_id = :a', ['a' => $aid]); } catch (Throwable $e) {}
            try { Database::delete('admins', 'id = :a', ['a' => $aid]); } catch (Throwable $e) {}
        }
        try { Database::delete('admin_login_events', 'username = :u', ['u' => $u]); } catch (Throwable $e) {}
    }
    Database::run("DELETE FROM rate_limits WHERE identifier IN ('127.0.0.1', '::1') AND bucket IN ('whereis', 'driver_login')");
};

$route = Database::fetch('SELECT * FROM routes WHERE is_active = 1 ORDER BY id LIMIT 1');
$agentId = (int) Database::scalar("SELECT id FROM admins WHERE role = 'agent' ORDER BY id LIMIT 1", [], 0);
if ($route === null) {
    echo "  \033[33mSKIP\033[0m  needs an active route\n";
    exit(0);
}

$NOW = (int) strtotime(OA_D1 . ' 14:00:00');
$server = null;
$cleanup();
$setDefaults();
JourneyNotify::reset();
try {
    /* ================================================================= */
    section('1. the free text: no links, no phone numbers, 160 characters');
    foreach (['होटल राजमा, ढाबाको अगाडि', '12:30 मा हिँड्छ', 'Bus GJ05AB1234 सेतो', 'सिट A1-A12 तल्लो', '२० मिनेट', ''] as $ok) {
        check('allowed: "' . $ok . '"', JourneyNotify::textProblem($ok) === null, (string) JourneyNotify::textProblem($ok));
    }
    foreach (['https://x.co/a', 'www.cheapbus.in', 'wa.me/9779812345678', 'see shari-deals.com now', 'mail me a@b.com', 't.me/bus'] as $bad) {
        check('link refused: "' . $bad . '"', JourneyNotify::textProblem($bad) === 'link', (string) JourneyNotify::textProblem($bad));
    }
    foreach (['call 9812345678', 'फोन ९८१२३४५६७८ मा', '+91 98123 45678', '98-1234-5678'] as $bad) {
        check('phone refused: "' . $bad . '"', JourneyNotify::textProblem($bad) === 'phone', (string) JourneyNotify::textProblem($bad));
    }
    check('161 characters refused, 160 allowed', JourneyNotify::textProblem(str_repeat('क', 161)) === 'long' && JourneyNotify::textProblem(str_repeat('क', 160)) === null);
    check('cleanText: control characters out, spaces collapsed', JourneyNotify::cleanText("  होटल\n\tराज\u{202E}मा  ") === 'होटल राज मा');

    /* ================================================================= */
    section('2. who hears it (annRecipient)');
    $tl = static fn(bool $boardPassed, bool $dropPassed): array => [
        ['name' => 'Kamrej', 'mine' => 'board', 'passed' => $boardPassed], ['name' => 'Rupaidiha', 'mine' => 'drop', 'passed' => $dropPassed]];
    $gps = ['live' => true, 'progress' => ['km' => 300, 'source' => 'gps']];
    $onB = $gps + ['onBoard' => true, 'timeline' => $tl(true, false)];
    $wai = $gps + ['onBoard' => false, 'timeline' => $tl(false, false)];
    check('no GPS: everyone hears a meal stop (the crew is on the bus)', JourneyNotify::annRecipient('meal', ['live' => false]) === ['go' => true, 'waiting' => true]);
    check('a timetable position is not GPS: everyone', JourneyNotify::annRecipient('tea', ['live' => true, 'progress' => ['source' => 'timetable'], 'pickupPassed' => true])['go'] === true);
    check('GPS, on board: meal yes', JourneyNotify::annRecipient('meal', $onB) === ['go' => true, 'waiting' => false]);
    check('GPS, still waiting at their stop: meal / board_back / border no', !JourneyNotify::annRecipient('meal', $wai)['go']
        && !JourneyNotify::annRecipient('board_back', $wai)['go'] && !JourneyNotify::annRecipient('border', $wai)['go']);
    check('GPS, waiting: late yes, marked waiting', JourneyNotify::annRecipient('late', $wai) === ['go' => true, 'waiting' => true]);
    check('GPS, waiting: free text (custom) yes', JourneyNotify::annRecipient('custom', $wai)['go'] === true);
    check('GPS: already set down (drop passed, not on board): nothing', !JourneyNotify::annRecipient('late', $gps + ['onBoard' => false, 'timeline' => $tl(true, true)])['go']);
    check('GPS: the coach passed their stop without them: nothing', !JourneyNotify::annRecipient('late', $gps + ['onBoard' => false, 'passed' => true, 'timeline' => $tl(true, false)])['go']);

    /* ================================================================= */
    section('3. announce(): that departure\'s passengers only, one ringing notice');
    $routeId = (int) $route['id'];
    $S1 = (int) Seats::schedule($routeId, OA_D1)['id'];
    $S2 = (int) Seats::schedule($routeId, OA_D2)['id'];
    foreach ([$S1, $S2] as $s) {
        Database::update('schedules', ['status' => 'scheduled', 'is_blocked' => 0, 'delay_minutes' => 0, 'delay_note' => null], 'id = :i', ['i' => $s]);
    }
    $mk = static function (string $tag, int $sid, string $date, array $extra = []): array {
        $pnr = OA_TAG . $tag . strtoupper(bin2hex(random_bytes(2)));
        $bid = Database::insert('bookings', array_replace(['pnr' => $pnr, 'contact_phone' => OA_PHONE, 'total_amount' => 1500,
            'status' => 'confirmed', 'source' => 'admin', 'is_cod' => 0], $extra));
        $leg = Database::insert('booking_legs', ['booking_id' => $bid, 'schedule_id' => $sid, 'travel_date' => $date,
            'seat_count' => 1, 'boarding_stop' => 'Kamrej', 'fare_per_seat' => 1500]);
        Database::insert('booking_passengers', ['booking_id' => $bid, 'leg_id' => $leg, 'passenger_ref' => 'OA' . bin2hex(random_bytes(6)),
            'seat_no' => 'A' . random_int(1, 9), 'full_name' => 'Announce Tester', 'id_type' => 'Citizenship', 'id_number' => 'X']);
        return ['id' => $bid, 'pnr' => $pnr];
    };
    $A1 = $mk('A', $S1, OA_D1, $agentId > 0 ? ['sold_by_admin_id' => $agentId] : []);
    $A2 = $mk('B', $S1, OA_D1);
    $B1 = $mk('C', $S2, OA_D2, ['counter_code' => OA_DESK]);
    $Ax = $mk('X', $S1, OA_D1, ['status' => 'cancelled']);   // a cancelled ticket on the same bus hears nothing

    $fake = [];
    JourneyNotify::$statusFn = static function (array $b, int $now) use (&$fake): array { return $fake[(int) $b['id']] ?? ['live' => false]; };
    $pushed = [];
    $pushSent = 1;
    JourneyNotify::$pushFn = static function (int $bid, array $p, string $ev, int $ttl, array $opt) use (&$pushed, &$pushSent): array {
        $pushed[] = ['bid' => $bid, 'p' => $p, 'ev' => $ev, 'ttl' => $ttl, 'opt' => $opt];
        return ['sent' => $pushSent, 'failed' => 0, 'skipped' => 0];
    };
    $windowOpen = false;
    $waSent = [];
    JourneyNotify::$windowFn = static function (string $phone) use (&$windowOpen): bool { return $windowOpen; };
    JourneyNotify::$waFn = static function (string $phone, string $text, array $meta) use (&$waSent): bool { $waSent[] = [$phone, $text, $meta]; return true; };
    $crew = ['type' => 'crew', 'id' => 501, 'name' => 'Ram Driver'];

    $r = JourneyNotify::announce($S1, 'meal', 30, 'होटल राजमा', $crew, $NOW);
    $bids = array_column($pushed, 'bid');
    sort($bids);
    $want = [$A1['id'], $A2['id']];
    sort($want);
    check('meal (no GPS): both passengers of THIS departure, not the other day\'s, not the cancelled ticket', $bids === $want, json_encode([$bids, $want]));
    check('result: {sent:2, push:2, wa:0, none:0, id}', $r['sent'] === 2 && $r['push'] === 2 && $r['wa'] === 0 && $r['none'] === 0 && $r['id'] > 0, json_encode($r));
    $p = $pushed[0]['p'] ?? [];
    check('one updating notice: tag shg-trip-<pnr>, renotify, a long buzz', str_starts_with((string) ($p['tag'] ?? ''), 'shg-trip-' . strtolower(OA_TAG))
        && ($p['renotify'] ?? false) === true && ($p['vibrate'] ?? []) === JourneyNotify::ANN_VIBRATE, json_encode($p, JSON_UNESCAPED_UNICODE));
    check('…Nepali first: "🍛 खाना बिसौनी — 30 मिनेट रोकिन्छ · Meal stop — 30 min"', ($p['title'] ?? '') === '🍛 खाना बिसौनी — 30 मिनेट रोकिन्छ · Meal stop — 30 min', (string) ($p['title'] ?? ''));
    check('…the typed words + who sent it ("— बस स्टाफ · Bus crew") + the track link', str_contains((string) $p['body'], 'होटल राजमा')
        && str_contains((string) $p['body'], '— बस स्टाफ · Bus crew') && str_contains((string) ($p['url'] ?? ''), 'track.php?pnr='), (string) ($p['body'] ?? ''));
    check('…never the crew member\'s name or number on the passenger\'s phone', !str_contains(json_encode($p, JSON_UNESCAPED_UNICODE), 'Ram Driver'));
    check('…Hindi words for hi phones, family track phones skipped for a meal stop, ttl 30 min, high urgency',
        str_contains((string) ($pushed[0]['opt']['byLang']['hi']['title'] ?? ''), 'भोजन विराम') && $pushed[0]['opt']['skipVia'] === ['track']
        && $pushed[0]['ttl'] === 1800 && $pushed[0]['opt']['urgency'] === 'high' && $pushed[0]['ev'] === 'jn_ann_meal');
    $row = Database::fetch('SELECT * FROM trip_announcements WHERE id = :i', ['i' => $r['id']]);
    check('trip_announcements: who (crew #501 Ram Driver), what, reached 2', $row !== null && $row['by_type'] === 'crew' && (int) $row['by_id'] === 501
        && $row['by_name'] === 'Ram Driver' && $row['kind'] === 'meal' && (int) $row['minutes'] === 30 && (int) $row['sent'] === 2 && (int) $row['push'] === 2);
    check('journey_notices: each passenger claimed once (event ann, ekey = id, channel push)', (int) Database::scalar(
        "SELECT COUNT(*) FROM journey_notices WHERE schedule_id = :s AND event = 'ann' AND ekey = :k AND channels = 'push'", ['s' => $S1, 'k' => (string) $r['id']], 0) === 2);

    // live GPS: A1 on board, A2 still waiting at Kamrej -> a tea stop reaches A1 only
    $fake[$A1['id']] = $onB;
    $fake[$A2['id']] = $wai;
    $pushed = [];
    $r = JourneyNotify::announce($S1, 'tea', 15, '', $crew, $NOW + 10);
    check('tea with GPS: only the passenger on board', array_column($pushed, 'bid') === [$A1['id']] && $r['sent'] === 1, json_encode($r));
    $pushed = [];
    JourneyNotify::announce($S1, 'board_back', 5, '', $crew, $NOW + 20);
    $bb = $pushed[0]['p'] ?? [];
    check('board_back: "बसमा फर्कनुहोस् — 5 मिनेटमा हिँड्छ", stays on screen until tapped, ttl 10 min', str_contains((string) ($bb['title'] ?? ''), 'बसमा फर्कनुहोस् — 5 मिनेटमा हिँड्छ')
        && ($bb['requireInteraction'] ?? false) === true && ($pushed[0]['ttl'] ?? 0) === 600, json_encode($bb, JSON_UNESCAPED_UNICODE));
    $pushed = [];
    $r = JourneyNotify::announce($S1, 'border', 25, '', ['type' => 'office', 'id' => 1, 'name' => 'Office Didi'], $NOW + 30);
    check('border: no minutes kept, "बोर्डर आइपुग्यौं — ID तयार राख्नुहोस्", from the office', ($pushed[0]['p']['title'] ?? '') !== ''
        && str_contains((string) $pushed[0]['p']['title'], 'बोर्डर आइपुग्यौं') && str_contains((string) $pushed[0]['p']['body'], '— कार्यालय · Office')
        && Database::scalar('SELECT minutes FROM trip_announcements WHERE id = :i', ['i' => $r['id']]) === null);

    // WhatsApp: only when push reached nobody and the 24 h window is open
    $fake = [];
    $pushSent = 0;
    $pushed = [];
    $r = JourneyNotify::announce($S1, 'fuel', 10, '', $crew, $NOW + 40);
    check('no push + window closed: nothing sent, nothing on WhatsApp', $r['sent'] === 0 && $r['none'] === 2 && $waSent === [], json_encode($r));
    $windowOpen = true;
    $r = JourneyNotify::announce($S1, 'toilet', 10, '', $crew, $NOW + 50);
    check('no push + window open: free WhatsApp text (title + body + link)', $r['wa'] === 2 && count($waSent) === 2
        && str_contains($waSent[0][1], 'शौचालय बिसौनी') && str_contains($waSent[0][1], 'track.php?pnr='), json_encode($r));
    $windowOpen = false;
    $pushSent = 1;

    /* ================================================================= */
    section('4. dedupe: same trip + kind + minutes within 5 minutes = one');
    $pushed = [];
    $first = (int) Database::scalar("SELECT id FROM trip_announcements WHERE schedule_id = :s AND kind = 'meal' ORDER BY id LIMIT 1", ['s' => $S1], 0);
    $r = JourneyNotify::announce($S1, 'meal', 30, 'होटल राजमा', $crew, $NOW + 120);
    check('a second meal-30 tap 2 min later: the earlier id, dup, nobody rung again', $r['id'] === $first && !empty($r['dup']) && $pushed === [] && $r['sent'] === 2, json_encode($r));
    $r = JourneyNotify::announce($S1, 'meal', 45, '', $crew, $NOW + 130);
    check('meal with OTHER minutes (45) is a new announcement', $r['id'] !== $first && empty($r['dup']) && count($pushed) === 2);
    $pushed = [];
    $r = JourneyNotify::announce($S1, 'meal', 30, '', $crew, $NOW + 301);
    check('meal-30 again after 5 minutes: a new announcement', $r['id'] !== $first && empty($r['dup']) && count($pushed) === 2, json_encode($r));
    $pushed = [];
    $c1 = JourneyNotify::announce($S1, 'custom', null, 'पानी बोतल सिटमा छ', $crew, $NOW + 400);
    $c2 = JourneyNotify::announce($S1, 'custom', null, 'कम्बल माथि राखिएको छ', $crew, $NOW + 410);
    $c3 = JourneyNotify::announce($S1, 'custom', null, 'पानी बोतल सिटमा छ', $crew, $NOW + 420);
    check('free text: a different text is a new one, the same text within 5 min is the same', $c1['id'] !== $c2['id'] && $c3['id'] === $c1['id'] && !empty($c3['dup']));

    /* ================================================================= */
    section('5. late: the trip\'s delay too, waiting first, no second ring from the delay tap');
    $fake[$A1['id']] = $onB;
    $fake[$A2['id']] = $wai;
    $pushed = [];
    $r = JourneyNotify::announce($S1, 'late', 40, 'Traffic jam', $crew, $NOW + 500);
    $sch = Database::fetch('SELECT delay_minutes, delay_note FROM schedules WHERE id = :s', ['s' => $S1]);
    check('late 40: schedules.delay_minutes = 40, delay_note = the words', (int) $sch['delay_minutes'] === 40 && $sch['delay_note'] === 'Traffic jam', json_encode($sch));
    check('late goes to everyone, the WAITING passenger first', array_column($pushed, 'bid') === [$A2['id'], $A1['id']], json_encode(array_column($pushed, 'bid')));
    check('…words: "⏰ बस करिब 40 मिनेट ढिला · About 40 min late", family phones hear it too', ($pushed[0]['p']['title'] ?? '') === '⏰ बस करिब 40 मिनेट ढिला · About 40 min late'
        && ($pushed[0]['opt']['skipVia'] ?? null) === []);
    check('the 30-min "late" bucket is claimed for both (b1)', (int) Database::scalar(
        "SELECT COUNT(*) FROM journey_notices WHERE schedule_id = :s AND event = 'late' AND ekey = 'b1'", ['s' => $S1], 0) === 2);
    check('the delay is in the audit log, with the announcement and who', Database::exists(
        "SELECT 1 FROM audit_logs WHERE action = 'trip.set_delay' AND entity_type = 'schedule' AND entity_id = :s", ['s' => (string) $S1]));
    $pushed = [];
    $od = JourneyNotify::onDelay($S1, $NOW + 520);
    check('the driver\'s delay tap path (onDelay) afterwards: nobody rung a second time', $pushed === [] && ($od['sent'] ?? 0) === 0, json_encode($od));
    $fake = [];

    /* ================================================================= */
    section('6. daily cap: 12 announcements per departure per day');
    for ($i = 0; $i < JourneyNotify::ANN_DAY_MAX; $i++) {
        Database::insert('trip_announcements', ['schedule_id' => $S2, 'kind' => 'custom', 'minutes' => null, 'text' => 'cap ' . $i,
            'by_type' => 'office', 'by_id' => 1, 'by_name' => 'Cap Test', 'created_at' => date('Y-m-d H:i:s', $NOW - 3600 - $i)]);
    }
    [$code] = oaRefused(static fn() => JourneyNotify::announce($S2, 'tea', 10, '', $crew, $NOW));
    check('the 13th announcement today is refused (429)', $code === 429, (string) $code);
    $pushed = [];
    $r = JourneyNotify::announce($S2, 'tea', 10, '', $crew, $NOW + 86400);
    check('the next day it works again, and reaches only that day\'s passenger', $r['sent'] === 1 && array_column($pushed, 'bid') === [$B1['id']], json_encode($r));

    /* ================================================================= */
    section('7. refusals');
    $ref = static fn(string $kind, ?int $m, string $t, array $by = [], int $sid = 0): ?int => oaRefused(
        static fn() => JourneyNotify::announce($sid > 0 ? $sid : $S1, $kind, $m, $t, $by !== [] ? $by : $crew, $NOW + 7000))[0];
    check('a phone number in the text: 422', $ref('custom', null, 'call 9812345678') === 422);
    check('a link in the text: 422', $ref('meal', 30, 'menu at www.food.in') === 422);
    check('161 characters: 422', $ref('custom', null, str_repeat('a', 161)) === 422);
    check('free text without words: 422', $ref('custom', null, '   ') === 422);
    check('late without minutes: 422', $ref('late', null, '') === 422);
    check('an unknown kind: 422', $ref('party', 5, '') === 422);
    check('minutes out of range (0, 999 for a tea stop): 422', $ref('tea', 0, '') === 422 && $ref('tea', 999, '') === 422);
    check('a sender with no name / no id: 422 (REALISTIC ONLY)', $ref('tea', 10, '', ['type' => 'crew', 'id' => 0, 'name' => 'X']) === 422
        && $ref('tea', 10, '', ['type' => 'crew', 'id' => 5, 'name' => ' ']) === 422 && $ref('tea', 10, '', ['type' => 'robot', 'id' => 5, 'name' => 'Bot']) === 422);
    check('an unknown trip: 404', $ref('tea', 10, '', [], 999999999) === 404);
    Database::update('schedules', ['status' => 'cancelled'], 'id = :i', ['i' => $S2]);
    check('a cancelled trip: 409', $ref('tea', 10, '', [], $S2) === 409);
    Database::update('schedules', ['status' => 'scheduled'], 'id = :i', ['i' => $S2]);
    Settings::set('trip_announce_on', false, 'bool', 'journey');
    Settings::flush();
    check('switch trip_announce_on = 0: 503', $ref('tea', 12, '') === 503);
    Database::run("DELETE FROM settings WHERE skey = 'trip_announce_on'");
    Settings::flush();

    /* ================================================================= */
    section('8. WhereIs announcements: shape, newest first, max 5, last 6 h');
    Database::insert('trip_announcements', ['schedule_id' => $S1, 'kind' => 'tea', 'minutes' => 10, 'text' => 'OLD-7H',
        'by_type' => 'crew', 'by_id' => 501, 'by_name' => 'Ram Driver', 'created_at' => date('Y-m-d H:i:s', $NOW - 7 * 3600)]);
    $at = $NOW + 600;
    $ann = WhereIs::announcements($S1, $at);
    check('at most 5', count($ann) === 5, (string) count($ann));
    check('each {id, kind, minutes, text, by, at} - and no name, no id of the sender', $ann !== [] && array_keys($ann[0]) === ['id', 'kind', 'minutes', 'text', 'by', 'at']
        && !str_contains(json_encode($ann, JSON_UNESCAPED_UNICODE), 'Ram Driver'), json_encode($ann[0] ?? null, JSON_UNESCAPED_UNICODE));
    $ids = array_column($ann, 'id');
    $sorted = $ids;
    rsort($sorted);
    check('newest first', $ids === $sorted);
    check('the newest is the late notice: minutes 40, text, by crew, ISO time', $ann[0]['kind'] === 'late' && $ann[0]['minutes'] === 40
        && $ann[0]['text'] === 'Traffic jam' && $ann[0]['by'] === 'crew' && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', $ann[0]['at']) === 1);
    check('older than 6 h is gone', !in_array('OLD-7H', array_column(WhereIs::announcements($S1, $NOW + 3600), 'text'), true));
    check('an announcement "in the future" of the asked clock is not shown', WhereIs::announcements($S1, $NOW - 60) === []);
    $st = WhereIs::status(Database::fetch('SELECT * FROM bookings WHERE id = :b', ['b' => $A1['id']]), $at);
    check('WhereIs::status carries announcements for a confirmed ticket', count($st['announcements'] ?? []) === 5);
    $stX = WhereIs::status(Database::fetch('SELECT * FROM bookings WHERE id = :b', ['b' => $Ax['id']]), $at);
    check('…and none for a cancelled ticket', ($stX['announcements'] ?? null) === []);
    check('a departure with nothing announced: []', WhereIs::announcements($S2, $NOW - 7200) === []);

    /* ================================================================= */
    section('9. staff scope: office every trip, agent own sales, counter own desk');
    $both = [$S1, $S2];
    check('superadmin / manager / operations: every trip', JourneyNotify::staffMayAnnounceOn(['id' => 1, 'role' => 'superadmin'], $both) === [$S1 => true, $S2 => true]
        && JourneyNotify::staffMayAnnounceOn(['id' => 7, 'role' => 'manager'], $both) === [$S1 => true, $S2 => true]
        && JourneyNotify::staffScope(['id' => 7, 'role' => 'operations'])['kind'] === 'office');
    if ($agentId > 0) {
        check('agent: only the departure carrying a ticket they sold', JourneyNotify::staffMayAnnounceOn(['id' => $agentId, 'role' => 'agent'], $both) === [$S1 => true]);
        check('…staffMayAnnounce agrees', JourneyNotify::staffMayAnnounce(['id' => $agentId, 'role' => 'agent'], $S1) && !JourneyNotify::staffMayAnnounce(['id' => $agentId, 'role' => 'agent'], $S2));
    } else {
        echo "  \033[33mSKIP\033[0m  agent scope: no agent login in this database\n";
    }
    check('counter with no desk: nothing', JourneyNotify::staffScope(['id' => OA_FAKE_ADMIN, 'role' => 'counter'])['kind'] === 'none'
        && JourneyNotify::staffMayAnnounceOn(['id' => OA_FAKE_ADMIN, 'role' => 'counter'], $both) === []);
    Database::insert('admin_profiles', ['admin_id' => OA_FAKE_ADMIN, 'counter_code' => OA_DESK, 'counter_name' => 'Ops1 Test Desk']);
    check('counter at desk ' . OA_DESK . ': only the departure carrying a ticket of that desk', JourneyNotify::staffMayAnnounceOn(['id' => OA_FAKE_ADMIN, 'role' => 'counter'], $both) === [$S2 => true]);
    check('viewer / scanner: nothing', JourneyNotify::staffMayAnnounceOn(['id' => 3, 'role' => 'viewer'], $both) === []
        && JourneyNotify::staffMayAnnounceOn(['id' => 3, 'role' => 'scanner'], $both) === []);
    $api = (string) file_get_contents(ROOT_PATH . '/admin/api/trip-announce.php');
    check('admin/api/trip-announce.php: POST + CSRF + rate limit + the scope check before announce()', str_contains($api, 'Security::verifyCsrf()')
        && str_contains($api, "Security::rateLimit('trip_announce'") && str_contains($api, 'JourneyNotify::staffMayAnnounce($admin, $sid)')
        && strpos($api, 'JourneyNotify::staffMayAnnounce($admin, $sid)') < strpos($api, 'JourneyNotify::announce('));

    /* ================================================================= */
    section('10. XSS: the text is escaped wherever it is drawn');
    $xss = '<img src=x onerror=alert(1)>"\'</script>';
    $rx = JourneyNotify::announce($S1, 'custom', null, $xss, $crew, $NOW + 2 * 86400);   // a new day: section 4-8 used up today's 12
    check('the raw text is kept as typed (escaping is the drawer\'s job)', (string) Database::scalar('SELECT text FROM trip_announcements WHERE id = :i', ['i' => $rx['id']]) === $xss);
    $json = json_encode(WhereIs::announcements($S1, $NOW + 2 * 86400 + 60), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    check('track.php embeds the answer with JSON_HEX_TAG: no raw < or </script> in the page script', !str_contains((string) $json, '<') && !str_contains((string) $json, '</script'));
    $js = (string) file_get_contents(ROOT_PATH . '/assets/js/track-simple.js');
    preg_match('/function drawAnn\(d\) \{.*?\n  \}\n/s', $js, $m1);
    $draw = $m1[0] ?? '';
    check('track-simple.js drawAnn: every text through esc()', $draw !== '' && str_contains($draw, 'esc(a.text)') && str_contains($draw, 'esc(o.text)')
        && preg_match('/[^(]\b[ao]\.text\b(?!\s*\?)(?!\))/', str_replace(['esc(a.text)', 'esc(o.text)'], '', $draw)) === 0, $draw);
    check('…the banner goes through textContent (banner())', preg_match('/function banner\(txt\) \{[^}]*bt\.textContent = txt/', $js) === 1);
    $bc = (string) file_get_contents(ROOT_PATH . '/admin/bus-control.php');
    check('Bus Control history: text and name escaped on the server, textContent in the script', str_contains($bc, "\$e(\$h['text'])") && str_contains($bc, "\$e(\$h['byName'])")
        && str_contains($bc, 'document.createTextNode(') && !preg_match('/innerHTML\s*=/', substr($bc, (int) strpos($bc, 'ops1 (owner 30 Nov): the Tell-passengers panel - minute chips'))));

    /* ================================================================= */
    section('10b. ops1 review: which days, who re-times the trip, one ring per news, night, return tickets');
    $office  = ['type' => 'office', 'id' => 7, 'name' => 'Office Didi'];
    $counter = ['type' => 'counter', 'id' => 8, 'name' => 'Desk Bhai'];
    $D1 = $NOW + 86400;   // 2099-11-11 14:00: S1 left yesterday, S2 leaves today
    $fake = [];
    $pushed = [];

    // a. the office / a counter: only a departure still on the road (the API used to take any schedule id)
    [$code] = oaRefused(static fn() => JourneyNotify::announce($S1, 'tea', 10, '', $office, $NOW + 3 * 86400));
    check('office on a departure 3 days old: 409 (today and the last 2 days only)', $code === 409, (string) $code);
    [$code] = oaRefused(static fn() => JourneyNotify::announce($S2, 'tea', 10, '', $counter, $NOW));
    check('a counter on TOMORROW\'s departure: 409', $code === 409, (string) $code);
    [$code] = oaRefused(static fn() => JourneyNotify::announce($S1, 'tea', 10, '', $office, $NOW + 2 * 86400 + 600));
    check('office on a departure 2 days old (r2 reaches 00:39 two days later): allowed', $code === null, (string) $code);
    Database::update('schedules', ['status' => 'arrived'], 'id = :i', ['i' => $S1]);
    [$code] = oaRefused(static fn() => JourneyNotify::announce($S1, 'fuel', 15, '', $office, $D1));
    [$codeCrew] = oaRefused(static fn() => JourneyNotify::announce($S1, 'fuel', 15, '', $crew, $D1));
    Database::update('schedules', ['status' => 'scheduled'], 'id = :i', ['i' => $S1]);
    check('a bus marked arrived: the office 409; the crew (held by its own running trip) may', $code === 409 && $codeCrew === null, $code . ' / ' . $codeCrew);
    check('the crew is not limited by the date (api/driver.php holds it to its running trip)',
        oaRefused(static fn() => JourneyNotify::announce($S1, 'toilet', 10, '', $crew, $NOW + 3 * 86400))[0] === null);

    // b. "late" re-times the departure only for the crew (driver_delay_to_schedule) or schedules.manage (admin/trips.php set_delay)
    check('staffMaySetDelay: super-admin / manager / operations yes; counter / agent / support / viewer no; a counter granted schedules.manage yes',
        JourneyNotify::staffMaySetDelay(['id' => 1, 'role' => 'superadmin']) && JourneyNotify::staffMaySetDelay(['id' => 2, 'role' => 'manager'])
        && JourneyNotify::staffMaySetDelay(['id' => 3, 'role' => 'operations']) && !JourneyNotify::staffMaySetDelay(['id' => 4, 'role' => 'counter'])
        && !JourneyNotify::staffMaySetDelay(['id' => 5, 'role' => 'agent']) && !JourneyNotify::staffMaySetDelay(['id' => 6, 'role' => 'support'])
        && !JourneyNotify::staffMaySetDelay(['id' => 7, 'role' => 'viewer'])
        && JourneyNotify::staffMaySetDelay(['id' => 8, 'role' => 'counter', 'permissions' => ['schedules.manage']]));
    Database::update('schedules', ['delay_minutes' => 0, 'delay_note' => null], 'id = :i', ['i' => $S1]);
    $r = JourneyNotify::announce($S1, 'late', 45, 'ट्राफिक', $counter, $D1 + 60);
    check('a counter\'s "late 45": passengers told, the departure NOT re-timed', (int) Database::scalar('SELECT delay_minutes FROM schedules WHERE id = :s', ['s' => $S1], -1) === 0
        && ($r['delaySet'] ?? null) === false && $r['audience'] === 2, json_encode($r));
    $r = JourneyNotify::announce($S1, 'late', 75, '', $office + ['delay' => true], $D1 + 120);
    check('the office with schedules.manage (by.delay): delay_minutes = 75', (int) Database::scalar('SELECT delay_minutes FROM schedules WHERE id = :s', ['s' => $S1], -1) === 75
        && ($r['delaySet'] ?? null) === true, json_encode($r));
    Settings::set('driver_delay_to_schedule', false, 'bool', 'driver');
    Settings::flush();
    $r = JourneyNotify::announce($S1, 'late', 100, '', $crew, $D1 + 180);
    check('the crew with driver_delay_to_schedule = 0: told, the departure not re-timed (still 75)',
        (int) Database::scalar('SELECT delay_minutes FROM schedules WHERE id = :s', ['s' => $S1], -1) === 75 && ($r['delaySet'] ?? null) === false && $r['audience'] === 2);
    Database::run("DELETE FROM settings WHERE skey = 'driver_delay_to_schedule'");
    Settings::flush();

    // c. the driver's "Dhilo" tap rang this half hour, then "Tell passengers -> late" a minute later: one ring
    $T4 = $NOW + 4 * 86400;
    $fake[$A1['id']] = $onB;
    $fake[$A2['id']] = $wai;
    Database::update('schedules', ['delay_minutes' => 125, 'delay_note' => 'puncture'], 'id = :i', ['i' => $S1]);
    $pushed = [];
    JourneyNotify::onDelay($S1, $T4);
    $tap = count($pushed);
    $pushed = [];
    $r = JourneyNotify::announce($S1, 'late', 130, 'टायर पन्चर', $crew, $T4 + 60);
    check('delay tap (125 min) rang both, "late 130" a minute later: nobody rung again, both counted as told', $tap === 2 && $pushed === []
        && $r['sent'] === 2 && ($r['told'] ?? 0) === 2 && $r['push'] === 0, $tap . ' ' . json_encode($r));
    $r = JourneyNotify::announce($S1, 'late', 140, '', $crew, $T4 + 400);
    check('…"late 140" 6 minutes later is news again: both rung', count($pushed) === 2 && $r['push'] === 2, json_encode($r));

    // d. night: a halt notice arrives silent and never by WhatsApp; "back to the bus" / "late" still ring
    $NIGHT = (int) strtotime('2099-11-16 01:00:00');
    $fake = [];
    $pushed = [];
    JourneyNotify::announce($S1, 'meal', 30, '', $crew, $NIGHT);
    $np = $pushed[0]['p'] ?? [];
    check('01:00 meal stop: on screen but SILENT (silent, no vibrate, normal urgency)', count($pushed) === 2 && ($np['silent'] ?? false) === true
        && !isset($np['vibrate']) && ($pushed[0]['opt']['urgency'] ?? '') === 'normal', json_encode($pushed[0] ?? null, JSON_UNESCAPED_UNICODE));
    $pushed = [];
    JourneyNotify::announce($S1, 'board_back', 5, '', $crew, $NIGHT + 60);
    $bp = $pushed[0]['p'] ?? [];
    check('01:00 "back to the bus": rings + buzzes, stays until tapped', !isset($bp['silent']) && ($bp['vibrate'] ?? null) === JourneyNotify::ANN_VIBRATE
        && ($bp['requireInteraction'] ?? false) === true && ($pushed[0]['opt']['urgency'] ?? '') === 'high', json_encode($bp, JSON_UNESCAPED_UNICODE));
    $pushSent = 0;
    $windowOpen = true;
    $waSent = [];
    $r = JourneyNotify::announce($S1, 'tea', 10, '', $crew, $NIGHT + 120);
    check('01:00 tea stop and no push: never WhatsApp at night', $waSent === [] && $r['wa'] === 0 && $r['none'] === 2, json_encode($r));
    $r = JourneyNotify::announce($S1, 'late', 50, '', $crew, $NIGHT + 180);
    check('01:00 "late 50" and no push: WhatsApp in the 24 h window (a waiting passenger must know)', $r['wa'] === 2 && count($waSent) === 2, json_encode($r));
    $pushSent = 1;
    $windowOpen = false;
    $waSent = [];

    // e. the crew said "meal 30" as the coach pulled in: the cron's halt_on 2 min later is claimed, not rung again
    $T7 = $NOW + 7 * 86400;
    $fake[$A1['id']] = ['live' => true, 'progress' => ['km' => 300, 'source' => 'gps'], 'kmh' => 0, 'onBoard' => true, 'bus' => 'GJ05',
        'timeline' => [
            ['kind' => 'stop', 'name' => 'Kamrej', 'mine' => 'board', 'passed' => true, 'km' => 100],
            ['kind' => 'halt', 'halt' => 'meal', 'name' => 'Ops1 Dhaba', 'km' => 300.4, 'haltMin' => 30, 'passed' => false, 'mine' => ''],
            ['kind' => 'stop', 'name' => 'Rupaidiha', 'mine' => 'drop', 'passed' => false, 'km' => 1000],
        ]];
    $fake[$A2['id']] = ['live' => false];
    $pushed = [];
    $ra = JourneyNotify::announce($S1, 'meal', 30, '', $crew, $T7);
    $rang = count($pushed);
    $pushed = [];
    $run = JourneyNotify::run($T7 + 120, [['id' => $S1, 'route_id' => $routeId, 'fix' => ['lat' => 21.2, 'lng' => 72.9, 'kmh' => 0.0]]]);
    $hn = Database::fetch("SELECT channels, ok, detail FROM journey_notices WHERE booking_id = :b AND schedule_id = :s AND event = 'halt_on'", ['b' => $A1['id'], 's' => $S1]);
    check('crew "meal 30" rang both; the cron\'s halt_on 2 min later is claimed but NOT rung again', $rang === 2 && $pushed === [] && ($run['said'] ?? 0) === 1
        && $hn !== null && $hn['channels'] === 'ann' && str_contains((string) $hn['detail'], 'announcement #' . $ra['id']), json_encode([$rang, $run, $hn]));
    $fake = [];

    // f. a return ticket whose way back is this departure hears it too (its status describes the other leg: heard as "no GPS")
    $R = $mk('R', $S2, OA_D2);
    Database::insert('booking_legs', ['booking_id' => $R['id'], 'schedule_id' => $S1, 'travel_date' => OA_D1, 'leg_type' => 'return',
        'seat_count' => 1, 'boarding_stop' => 'Rupaidiha', 'fare_per_seat' => 1500]);
    $pushed = [];
    JourneyNotify::announce($S1, 'custom', null, 'फिर्ती टिकटको जाँच', $crew, $NOW + 8 * 86400);
    $bids = array_column($pushed, 'bid');
    sort($bids);
    $want = [$A1['id'], $A2['id'], $R['id']];
    sort($want);
    check('a return ticket riding this departure hears it, with the outbound passengers', $bids === $want, json_encode([$bids, $want]));
    check('free text never rings a FAMILY phone (track link): progress only, like journey1', ($pushed[0]['opt']['skipVia'] ?? null) === ['track'],
        json_encode($pushed[0]['opt'] ?? null));

    /* ================================================================= */
    section('11. over HTTP: api/driver.php (crew must hold the trip) + track.php');
    JourneyNotify::reset();
    Settings::set('journey_wa_fallback_on', false, 'bool', 'journey');   // the real server process must never message a test number
    Settings::flush();
    $dA = Database::insert('drivers', ['full_name' => 'Opsone Testkumar', 'phone' => OA_PHONE, 'role' => 'conductor', 'is_active' => 1, 'pin_hash' => null, 'pw_is_default' => 1]);
    $dB = Database::insert('drivers', ['full_name' => 'Opstwo Testkumar', 'phone' => OA_PHONE2, 'role' => 'driver', 'is_active' => 1, 'pin_hash' => null, 'pw_is_default' => 1]);
    $lA = DriverAuth::login(OA_PHONE, 'Opsone@2026', 'ops1 phone A');
    $lB = DriverAuth::login(OA_PHONE2, 'Opstwo@2026', 'ops1 phone B');
    check('two crew phones signed in', $lA !== null && $lB !== null);
    $tripId = Database::insert('live_trips', ['trip_ref' => LiveTrips::tripRef($S1), 'schedule_id' => $S1, 'route_id' => $routeId, 'driver_id' => $dA,
        'device_id' => (int) ($lA['deviceId'] ?? 0), 'departure_at' => OA_D1 . ' 10:00:00', 'started_at' => date('Y-m-d H:i:s'), 'status' => 'running']);
    // a fresh row the real clock can see on the track page
    Database::insert('trip_announcements', ['schedule_id' => $S1, 'kind' => 'custom', 'minutes' => null, 'text' => '<b>HTTPX</b><script>alert(7)</script>',
        'by_type' => 'crew', 'by_id' => $dA, 'by_name' => 'Opsone Testkumar', 'created_at' => date('Y-m-d H:i:s', time() - 60)]);

    $port  = random_int(18100, 18900);
    $BASE  = 'http://127.0.0.1:' . $port;
    $null  = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $cmd   = [PHP_BINARY];
    if (($ini = php_ini_loaded_file()) !== false) { $cmd[] = '-c'; $cmd[] = $ini; }
    array_push($cmd, '-S', '127.0.0.1:' . $port, '-t', ROOT_PATH);
    $server = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
    $up = false;
    for ($i = 0; $i < 50 && !$up; $i++) { usleep(200000); $up = oaHttp($BASE . '/api/driver.php?action=me')[0] > 0; }
    check('php -S is up', $up);
    if ($up && $lA !== null && $lB !== null) {
        [$c, $j] = oaHttp($BASE . '/api/driver.php?action=me', $lA['token']);
        $cr = is_array($j) ? ($j['data']['crew'] ?? []) : [];
        $kinds = array_column((array) ($cr['announceKinds'] ?? []), 'key');
        check('me: crew.announce = true + announceKinds [{key, ne, en, hi, icon, minutes}]', $c === 200 && ($cr['announce'] ?? null) === true
            && $kinds === array_keys(JourneyNotify::ANN_KINDS) && ($cr['announceKinds'][0]['minutes'] ?? null) === [20, 30, 45, 60]
            && isset($cr['announceKinds'][0]['ne'], $cr['announceKinds'][0]['en'], $cr['announceKinds'][0]['icon']), json_encode($j, JSON_UNESCAPED_UNICODE));
        check('me: this phone runs the trip', (int) ($j['data']['trip']['tripId'] ?? 0) === $tripId);

        [$c, $j] = oaHttp($BASE . '/api/driver.php', $lA['token'], ['action' => 'announce', 'tripId' => $tripId, 'kind' => 'halt_over']);
        $hid = (int) ($j['data']['id'] ?? 0);
        check('announce by the phone holding the trip: 200 {id, sent, dup:false}', $c === 200 && $hid > 0 && array_key_exists('sent', $j['data'] ?? [])
            && ($j['data']['dup'] ?? null) === false, json_encode($j, JSON_UNESCAPED_UNICODE));
        $hr = Database::fetch('SELECT by_type, by_id, by_name, kind FROM trip_announcements WHERE id = :i', ['i' => $hid]);
        check('…saved as the crew member who sent it', $hr !== null && $hr['by_type'] === 'crew' && (int) $hr['by_id'] === $dA && $hr['by_name'] === 'Opsone Testkumar' && $hr['kind'] === 'halt_over');
        [$c, $j] = oaHttp($BASE . '/api/driver.php', $lA['token'], ['action' => 'announce', 'tripId' => $tripId, 'kind' => 'halt_over']);
        check('the same tap again: the same id, dup', $c === 200 && (int) ($j['data']['id'] ?? 0) === $hid && ($j['data']['dup'] ?? null) === true);
        [$c, $j] = oaHttp($BASE . '/api/driver.php', $lB['token'], ['action' => 'announce', 'tripId' => $tripId, 'kind' => 'meal', 'minutes' => 30]);
        check('another crew phone (not holding this trip): 409, nothing saved', $c === 409
            && (int) Database::scalar("SELECT COUNT(*) FROM trip_announcements WHERE schedule_id = :s AND by_id = :d", ['s' => $S1, 'd' => $dB], 0) === 0, json_encode($j, JSON_UNESCAPED_UNICODE));
        [$c, $j] = oaHttp($BASE . '/api/driver.php', '', ['action' => 'announce', 'tripId' => $tripId, 'kind' => 'meal', 'minutes' => 30]);
        check('no token: 401', $c === 401);
        [$c, $j] = oaHttp($BASE . '/api/driver.php', $lA['token'], ['action' => 'announce', 'tripId' => $tripId, 'kind' => 'custom', 'text' => 'call ९८१२३४५६७८']);
        check('a phone number in the text: 422 with the reason', $c === 422 && str_contains((string) ($j['error'] ?? $j['message'] ?? json_encode($j, JSON_UNESCAPED_UNICODE)), 'फोन नम्बर'), json_encode($j, JSON_UNESCAPED_UNICODE));
        [$c] = oaHttp($BASE . '/api/driver.php?action=announce&tripId=' . $tripId, $lA['token']);
        check('GET is not allowed: 405', $c === 405);
        Database::update('live_trips', ['status' => 'completed'], 'id = :i', ['i' => $tripId]);
        [$c] = oaHttp($BASE . '/api/driver.php', $lA['token'], ['action' => 'announce', 'tripId' => $tripId, 'kind' => 'tea', 'minutes' => 10]);
        check('an ended trip: 409', $c === 409);
        Database::update('live_trips', ['status' => 'running'], 'id = :i', ['i' => $tripId]);

        // the passenger's page: the text arrives escaped (JSON_HEX_TAG), never as markup
        $pnr = $A1['pnr'];
        $url = $BASE . '/track.php?pnr=' . rawurlencode($pnr) . '&k=' . rawurlencode(Ticket::trackToken($pnr)) . '&simple=1';
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_NOPROXY => '*']);
        $html = (string) curl_exec($ch);
        $hc = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        check('track.php renders (200) with the announcement card + strings', $hc === 200 && str_contains($html, 'id="sxAnn"') && str_contains($html, '"annBy"'), 'HTTP ' . $hc);
        check('…the text is in the page data as \\u003C escapes, never raw markup', str_contains($html, 'HTTPX') && !str_contains($html, '<b>HTTPX</b>')
            && !str_contains($html, '<script>alert(7)') && str_contains($html, '\u003Cb\u003EHTTPX'));
        [$c, $j] = oaHttp($BASE . '/api/whereis.php?pnr=' . rawurlencode($pnr) . '&k=' . rawurlencode(Ticket::trackToken($pnr)));
        $wa = is_array($j) ? ($j['data']['announcements'] ?? null) : null;
        check('api/whereis.php: announcements in the 15 s poll (newest first, by role only)', $c === 200 && is_array($wa) && $wa !== []
            && ($wa[0]['id'] ?? 0) === $hid && ($wa[0]['by'] ?? '') === 'crew' && !str_contains(json_encode($wa, JSON_UNESCAPED_UNICODE), 'Opsone'), json_encode($wa, JSON_UNESCAPED_UNICODE));

        /* ============================================================= */
        section('12. over HTTP: Bus Control panel + admin/api/trip-announce.php (office / agent / viewer)');
        require_once INCLUDE_PATH . '/quickunlock.php';
        Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'admin_login%'");
        foreach ($ACC as $role => $u) {
            $ADM[$role] = Database::insert('admins', ['username' => $u, 'password_hash' => password_hash(OA_PW, PASSWORD_BCRYPT),
                'full_name' => 'Oa ' . ucfirst($role) . ' Tester', 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0]);
            try { QuickUnlock::set((int) $ADM[$role], 'pin', '461739'); } catch (Throwable $e) {}
        }
        /* ops1 review: the staff door only takes a departure still on the road, so this section works on the test's
           own extra bus TODAY (slot OA_SLOT; the cleanup removes it). The throwaway agent sold one ticket on it. */
        $today = todayISO();
        $ST = Database::insert('schedules', ['route_id' => $routeId, 'travel_date' => $today, 'slot' => OA_SLOT, 'status' => 'scheduled',
            'is_blocked' => 0, 'total_seats' => 40, 'delay_minutes' => 0]);
        $mk('G', $ST, $today, ['sold_by_admin_id' => $ADM['agent']]);
        $mk('H', $ST, $today);
        $jar = [];
        foreach ($ACC as $role => $u) {
            $jar[$role] = sys_get_temp_dir() . '/shg_oa1_' . $role . '_' . getmypid() . '.cookies';
            @unlink($jar[$role]);
            $lp = oaReq($BASE, 'GET', '/admin/login.php?classic=1&other=1', $jar[$role]);
            $li = oaReq($BASE, 'POST', '/admin/login.php', $jar[$role], ['shg_csrf' => oaCsrf($lp['body']), 'classic' => '1', 'username' => $u, 'password' => OA_PW]);
            check("$role signs in", $li['code'] === 302 && !str_contains($li['location'], 'login.php'), $li['code'] . ' ' . $li['location']);
        }
        $pm = oaReq($BASE, 'GET', '/admin/bus-control.php?date=' . $today . '&tab=trips', $jar['manager']);
        $csrfM = oaCsrf($pm['body']);
        check('manager: today\'s Bus Control shows "यात्रुलाई सूचना · Tell passengers" with the 9 kind chips + 48 px send', $pm['code'] === 200
            && str_contains($pm['body'], 'यात्रुलाई सूचना · Tell passengers') && substr_count($pm['body'], 'name="kind" value="') >= 9
            && str_contains($pm['body'], 'class="pc-btn pri pc-ann-go"') && str_contains($pm['body'], "admin/api/trip-announce.php")
            && str_contains($pm['body'], 'data-sid="' . $ST . '"'), 'HTTP ' . $pm['code']);
        $pa = oaReq($BASE, 'GET', '/admin/bus-control.php?date=' . $today . '&tab=trips', $jar['agent']);
        check('agent: the panel on the ONE trip carrying their own sale, none on the others', $pa['code'] === 200
            && substr_count($pa['body'], 'class="pc-ann-f"') === 1 && str_contains($pa['body'], 'data-sid="' . $ST . '"'), 'HTTP ' . $pa['code']);
        $pd = oaReq($BASE, 'GET', '/admin/bus-control.php?date=' . OA_D1 . '&tab=trips', $jar['manager']);
        check('a far-future date: no panel (today and the last 2 days only)', $pd['code'] === 200 && !str_contains($pd['body'], 'class="pc-ann-f"'));
        $pf = oaReq($BASE, 'POST', '/admin/api/trip-announce.php', $jar['manager'], null, ['sid' => $S1, 'kind' => 'tea', 'minutes' => 20], $csrfM);
        check('manager POST on a departure not on the road (2099): 409, nothing saved', $pf['code'] === 409
            && (int) Database::scalar('SELECT COUNT(*) FROM trip_announcements WHERE schedule_id = :s AND by_id = :a', ['s' => $S1, 'a' => (int) $ADM['manager']], 0) === 0,
            $pf['code'] . ' ' . $pf['body']);

        $r1 = oaReq($BASE, 'POST', '/admin/api/trip-announce.php', $jar['manager'], null, ['sid' => $ST, 'kind' => 'tea', 'minutes' => 20, 'text' => 'ढाबा नम्बर एक'], $csrfM);
        $j1 = json_decode($r1['body'], true);
        $aid = (int) ($j1['data']['id'] ?? 0);
        $row = $aid > 0 ? Database::fetch('SELECT by_type, by_id, by_name, kind, minutes FROM trip_announcements WHERE id = :i', ['i' => $aid]) : null;
        check('manager POST (JSON + CSRF header): 200, saved as the office + the manager\'s name, history back', $r1['code'] === 200 && ($j1['ok'] ?? false) === true
            && $row !== null && $row['by_type'] === 'office' && (int) $row['by_id'] === (int) $ADM['manager'] && $row['by_name'] === 'Oa Manager Tester'
            && (int) $row['minutes'] === 20 && ($j1['data']['history'][0]['id'] ?? 0) === $aid, $r1['code'] . ' ' . $r1['body']);
        $r0 = oaReq($BASE, 'POST', '/admin/api/trip-announce.php', $jar['manager'], null, ['sid' => $ST, 'kind' => 'tea', 'minutes' => 25], '');
        check('no CSRF token: 419, nothing saved', $r0['code'] === 419 && (int) Database::scalar("SELECT COUNT(*) FROM trip_announcements WHERE schedule_id = :s AND minutes = 25", ['s' => $ST], 0) === 0, (string) $r0['code']);
        $rp = oaReq($BASE, 'POST', '/admin/api/trip-announce.php', $jar['manager'], null, ['sid' => $ST, 'kind' => 'custom', 'text' => 'call 98123 45678'], $csrfM);
        check('a phone number from the office too: 422', $rp['code'] === 422, $rp['code'] . ' ' . $rp['body']);
        $rh = oaReq($BASE, 'GET', '/admin/api/trip-announce.php?sid=' . $ST, $jar['manager']);
        $jh = json_decode($rh['body'], true);
        check('GET ?sid= history: who / when / reached', $rh['code'] === 200 && ($jh['data']['history'][0]['byName'] ?? '') === 'Oa Manager Tester'
            && array_key_exists('sent', $jh['data']['history'][0] ?? []), $rh['body']);

        $pg = oaReq($BASE, 'GET', '/admin/bus-control.php?date=' . $today . '&tab=trips', $jar['agent']);
        $csrfA = oaCsrf($pg['body']);
        $ra = oaReq($BASE, 'POST', '/admin/api/trip-announce.php', $jar['agent'], null, ['sid' => $ST, 'kind' => 'board_back', 'minutes' => 5], $csrfA);
        $ja = json_decode($ra['body'], true);
        $arow = Database::fetch('SELECT by_type, by_id FROM trip_announcements WHERE id = :i', ['i' => (int) ($ja['data']['id'] ?? 0)]);
        check('agent on a trip carrying their own sale: 200, shown to passengers as the office counter', $ra['code'] === 200 && $arow !== null
            && $arow['by_type'] === 'counter' && (int) $arow['by_id'] === (int) $ADM['agent'], $ra['code'] . ' ' . $ra['body']);
        $rl = oaReq($BASE, 'POST', '/admin/api/trip-announce.php', $jar['agent'], null, ['sid' => $ST, 'kind' => 'late', 'minutes' => 90, 'text' => 'जाम'], $csrfA);
        $sd = Database::fetch('SELECT delay_minutes, delay_note FROM schedules WHERE id = :s', ['s' => $ST]);
        check('agent "late 90": the passengers are told, the departure is NOT re-timed (no schedules.manage)', $rl['code'] === 200
            && (int) $sd['delay_minutes'] === 0 && $sd['delay_note'] === null && str_contains($rl['body'], 'office only'), $rl['code'] . ' ' . $rl['body'] . ' ' . json_encode($sd));
        $rm = oaReq($BASE, 'POST', '/admin/api/trip-announce.php', $jar['manager'], null, ['sid' => $ST, 'kind' => 'late', 'minutes' => 60], $csrfM);
        check('manager "late 60": the departure re-timed too (delay_minutes 60)', $rm['code'] === 200
            && (int) Database::scalar('SELECT delay_minutes FROM schedules WHERE id = :s', ['s' => $ST], -1) === 60, $rm['code'] . ' ' . $rm['body']);
        $rb = oaReq($BASE, 'POST', '/admin/api/trip-announce.php', $jar['agent'], null, ['sid' => $S2, 'kind' => 'tea', 'minutes' => 10], $csrfA);
        check('agent on a trip with no sale of theirs: 404, nothing saved', $rb['code'] === 404
            && (int) Database::scalar('SELECT COUNT(*) FROM trip_announcements WHERE schedule_id = :s AND by_id = :a', ['s' => $S2, 'a' => (int) $ADM['agent']], 0) === 0, $rb['code'] . ' ' . $rb['body']);
        $rg = oaReq($BASE, 'GET', '/admin/api/trip-announce.php?sid=' . $S2, $jar['agent']);
        check('…and cannot read that trip\'s history either (404)', $rg['code'] === 404, (string) $rg['code']);
        $pv = oaReq($BASE, 'GET', '/admin/bus-control.php?date=' . $today . '&tab=trips', $jar['viewer']);
        $rv = oaReq($BASE, 'POST', '/admin/api/trip-announce.php', $jar['viewer'], null, ['sid' => $ST, 'kind' => 'tea', 'minutes' => 15], oaCsrf($pv['body']));
        check('viewer: never (403 / sent to the door)', in_array($rv['code'], [302, 403], true)
            && (int) Database::scalar('SELECT COUNT(*) FROM trip_announcements WHERE schedule_id = :s AND by_id = :a', ['s' => $ST, 'a' => (int) $ADM['viewer']], 0) === 0, (string) $rv['code']);
        $nHo = (int) Database::scalar("SELECT COUNT(*) FROM trip_announcements WHERE schedule_id = :s AND kind = 'halt_over'", ['s' => $ST], 0);
        $rf = oaReq($BASE, 'POST', '/admin/api/trip-announce.php', $jar['manager'], ['shg_csrf' => $csrfM, 'back' => '1', 'date' => $today, 'sid' => (string) $ST, 'kind' => 'halt_over']);
        check('the panel without JavaScript (form post, back=1): sent, back to Bus Control at the trip', $rf['code'] === 302
            && str_contains($rf['location'], 'bus-control.php') && str_contains($rf['location'], '#trip' . $ST)
            && (int) Database::scalar("SELECT COUNT(*) FROM trip_announcements WHERE schedule_id = :s AND kind = 'halt_over'", ['s' => $ST], 0) === $nHo + 1,
            $rf['code'] . ' ' . $rf['location']);
    }
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    JourneyNotify::reset();
    $cleanup();
    $restoreSettings();
    $left = (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE pnr LIKE '" . OA_TAG . "%'", [], 0)
        + (int) Database::scalar('SELECT COUNT(*) FROM schedules WHERE travel_date IN (:a, :b) OR slot = :x', ['a' => OA_D1, 'b' => OA_D2, 'x' => OA_SLOT], 0)
        + (int) Database::scalar('SELECT COUNT(*) FROM drivers WHERE phone IN (:p, :q)', ['p' => OA_PHONE, 'q' => OA_PHONE2], 0)
        + (int) Database::scalar('SELECT COUNT(*) FROM admin_profiles WHERE admin_id = :a', ['a' => OA_FAKE_ADMIN], 0)
        + (int) Database::scalar("SELECT COUNT(*) FROM admins WHERE username LIKE 'oa1-%'", [], 0);
    check('cleanup: no test rows left behind', $left === 0, (string) $left);
}

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
