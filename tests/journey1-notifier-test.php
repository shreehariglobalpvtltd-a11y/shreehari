<?php
/**
 * =====================================================================
 *  journey1-notifier-test.php - the passenger HEARS the journey
 *  (30 Nov 2026, journey1 unit 1, includes/journeynotify.php). On the test
 *  database only:
 *
 *    1. decide(): every trigger from fake fixes / halts - started, late
 *       (30-min buckets), halt_next / halt_on / halt_end, border_near,
 *       drop_near, reached; no fix (or a timetable-only position) = nothing
 *    2. run(): claim-before-send dedupe (a second run sends nothing), a trip
 *       with no fresh fix sends nothing, halt_end after halt_on + halt - 5,
 *       night silent, ONE updating notification (tag / renotify / vibrate /
 *       Open / track url / requireInteraction), family skip list
 *    3. WhatsApp fallback: only when push reached nobody AND the 24 h window
 *       is open AND journey_wa_fallback_on; never at night for a halt
 *    4. onDelay (the driver's delay tap): once per 30-min bucket, reason chip
 *    5. WebPush: sendToBooking skipVia / byLang, subscribe via
 *    6. TripNotify: the timetable "departed" is left to the GPS when a live trip runs
 *    7. over HTTP: api/push.php accepts the family TRACK key (via = track)
 *
 *    php -c .claude/php-dev.ini tests/journey1-notifier-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/journeynotify.php';
require_once INCLUDE_PATH . '/tripnotify.php';
require_once INCLUDE_PATH . '/notify.php';

if (DB_NAME !== 'shari_test') { exit("Refusing to run: DB_NAME is not shari_test.\n"); }

const JN_DATE  = '2099-11-03';
const JN_TAG   = 'SHG-JN1-';
const JN_PHONE = '9000009891';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 600) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

if (!JourneyNotify::available()) {
    check('journey1 migration applied (database/upgrade-2026-11-30-journey1-notify.sql)', false);
    echo "\n  $PASS passed, $FAIL failed\n";
    exit(1);
}

/* ---------------- settings: snapshot, the defaults, put back exactly ---------------- */
$KEYS = ['journey_notify_on', 'journey_started_on', 'journey_late_on', 'journey_late_min', 'journey_halt_on', 'journey_border_on',
         'journey_drop_on', 'journey_drop_min', 'journey_wa_fallback_on', 'journey_night_silent_on', 'track_link_days'];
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
    Settings::set('journey_notify_on', true, 'bool', 'journey');   // the migration's value (the PHP default is off)
    Settings::flush();
};

/* ---------------- a fake status (the WhereIs::status() shape) ---------------- */
/** @param array<int,int> $etas  timeline index => eta minutes */
function jnTimeline(float $posKm, array $etas = [], bool $dropPassed = false): array
{
    $rows = [
        ['kind' => 'stop', 'role' => 'board', 'name' => 'Surat',     'km' => 0.0,    'border' => false, 'halt' => '',          'haltMin' => null, 'mine' => ''],
        ['kind' => 'stop', 'role' => 'board', 'name' => 'Kamrej',    'km' => 27.0,   'border' => false, 'halt' => '',          'haltMin' => null, 'mine' => 'board'],
        ['kind' => 'halt', 'role' => 'halt',  'name' => 'Kota',      'km' => 841.0,  'border' => false, 'halt' => 'breakfast', 'haltMin' => 30,   'mine' => ''],
        ['kind' => 'halt', 'role' => 'halt',  'name' => 'Jhansi',    'km' => 1164.0, 'border' => false, 'halt' => 'lunch',     'haltMin' => 40,   'mine' => ''],
        ['kind' => 'halt', 'role' => 'halt',  'name' => 'No-km tea', 'km' => null,   'border' => false, 'halt' => 'tea',       'haltMin' => 15,   'mine' => ''],
        ['kind' => 'stop', 'role' => 'drop',  'name' => 'Rupaidiha', 'km' => 1688.0, 'border' => true,  'halt' => '',          'haltMin' => null, 'mine' => 'drop'],
    ];
    foreach ($rows as $i => $r) {
        $rows[$i]['passed'] = $r['km'] !== null && $r['km'] <= $posKm + 0.5;
        $rows[$i]['eta']    = $etas[$i] ?? null;
        $rows[$i]['next']   = false;
    }
    if ($dropPassed) { $rows[5]['passed'] = true; }
    return $rows;
}
function jnSt(array $o = []): array
{
    $km = (float) ($o['km'] ?? 5);
    unset($o['km']);
    return array_replace([
        'live' => true, 'progress' => ['km' => (int) round($km), 'pct' => 0.3, 'source' => 'gps'], 'kmh' => 45,
        'onBoard' => false, 'passed' => false, 'etaMin' => 40, 'stop' => 'Kamrej', 'route' => 'Surat → Rupaidiha',
        'bus' => 'GJ-05-1234', 'delayMin' => 0, 'delayNote' => '', 'pace' => ['lateMin' => 0, 'source' => 'gps'],
        'pickupPassed' => false, 'drop' => 'Rupaidiha', 'dropEtaMin' => null, 'timeline' => jnTimeline($km),
    ], $o);
}
/** @return list<string> "event:ekey" */
function jnEv(array $st, int $now, array $seen = []): array
{
    return array_map(static fn(array $e): string => $e['event'] . ($e['ekey'] !== '' ? ':' . $e['ekey'] : ''),
        JourneyNotify::decide($st, $now, $seen, 30, 10));
}
function jnHas(array $evs, string $prefix): bool
{
    foreach ($evs as $e) { if (str_starts_with($e, $prefix)) { return true; } }
    return false;
}

$NOW = (int) strtotime('2099-11-04 14:00:00');   // daytime
$NIGHT = (int) strtotime('2099-11-05 01:00:00');

$cleanup = static function (): void {
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE pnr LIKE '" . JN_TAG . "%'") as $b) {
        $bid = (int) $b['id'];
        Database::delete('journey_notices', 'booking_id = :b', ['b' => $bid]);
        Database::delete('push_log', 'booking_id = :b', ['b' => $bid]);
        Database::run('DELETE FROM push_log WHERE subscription_id IN (SELECT id FROM push_subscriptions WHERE booking_id = :b)', ['b' => $bid]);
        Database::delete('push_subscriptions', 'booking_id = :b', ['b' => $bid]);
        Database::delete('booking_passengers', 'booking_id = :b', ['b' => $bid]);
        Database::delete('booking_legs', 'booking_id = :b', ['b' => $bid]);
        Database::delete('bookings', 'id = :b', ['b' => $bid]);
    }
    foreach (Database::fetchAll('SELECT id FROM schedules WHERE travel_date = :d', ['d' => JN_DATE]) as $s) {
        $sid = (int) $s['id'];
        Database::delete('journey_notices', 'schedule_id = :s', ['s' => $sid]);
        Database::delete('live_trips', 'schedule_id = :s', ['s' => $sid]);
        Database::delete('trip_status', 'schedule_id = :s', ['s' => $sid]);
        Database::delete('trip_events', 'schedule_id = :s', ['s' => $sid]);
        Database::run("DELETE FROM audit_logs WHERE entity_type = 'schedule' AND entity_id = :s", ['s' => (string) $sid]);
        Database::delete('schedules', 'id = :s', ['s' => $sid]);
    }
};

$route = Database::fetch("SELECT * FROM routes WHERE is_active = 1 ORDER BY id LIMIT 1");
if ($route === null) {
    echo "  \033[33mSKIP\033[0m  needs an active route\n";
    exit(0);
}

$server = null;
$cleanup();
$setDefaults();
try {
    /* ================================================================= */
    section('1. decide(): the triggers, from fake fixes and halts');
    check('no live fix: nothing at all', jnEv(jnSt(['live' => false]), $NOW) === []);
    check('a TIMETABLE position (no GPS): nothing at all', jnEv(jnSt(['progress' => ['km' => 50, 'source' => 'timetable']]), $NOW) === []);
    check('GPS without km: nothing', jnEv(jnSt(['progress' => ['km' => null, 'source' => 'gps']]), $NOW) === []);

    $e = jnEv(jnSt(['km' => 5, 'kmh' => 45]), $NOW);
    check('started: the coach 5 km out, a waiting passenger hears it', $e === ['started'], json_encode($e));
    check('started: standing at the origin (0 km, 3 km/h) = not yet', jnEv(jnSt(['km' => 0, 'kmh' => 3]), $NOW) === []);
    check('started: 0 km but rolling at 15 km/h = started', jnEv(jnSt(['km' => 0, 'kmh' => 15]), $NOW) === ['started']);
    $ob = ['onBoard' => true, 'etaMin' => null, 'pickupPassed' => true];
    check('started: on board near the origin (10 km) yes', jnEv(jnSt(['km' => 10] + $ob), $NOW) === ['started']);
    check('started: on board 200 km out: not said (switch-on mid-journey)', jnEv(jnSt(['km' => 200] + $ob), $NOW) === []);
    check('started: the bus passed this stop without them: not said', jnEv(jnSt(['km' => 60, 'passed' => true, 'etaMin' => null]), $NOW) === []);
    $sv = JourneyNotify::decide(jnSt(['km' => 5]), $NOW, [], 30, 10)[0]['vars'] ?? [];
    check('started vars: waiting, stop, GPS eta', ($sv['waiting'] ?? null) === true && $sv['stop'] === 'Kamrej' && $sv['etaMin'] === 40);

    $e = jnEv(jnSt(['km' => 5, 'pace' => ['lateMin' => 45, 'source' => 'gps']]), $NOW);
    check('late: GPS pace 45 min -> late:b1', in_array('late:b1', $e, true), json_encode($e));
    check('late: 25 min -> nothing (journey_late_min 30)', !jnHas(jnEv(jnSt(['pace' => ['lateMin' => 25, 'source' => 'gps']]), $NOW), 'late'));
    check('late: a pace from the timetable is not a measurement', !jnHas(jnEv(jnSt(['pace' => ['lateMin' => 90, 'source' => 'timetable']]), $NOW), 'late'));
    check('late: the driver\'s delay 65 min -> late:b2', in_array('late:b2', jnEv(jnSt(['delayMin' => 65, 'delayNote' => 'traffic']), $NOW), true));
    $lv = null;
    foreach (JourneyNotify::decide(jnSt(['delayMin' => 40, 'delayNote' => 'Traffic jam']), $NOW, [], 30, 10) as $x) { if ($x['event'] === 'late') { $lv = $x['vars']; } }
    check('late vars carry the reason (delay_note)', ($lv['note'] ?? '') === 'Traffic jam' && ($lv['min'] ?? 0) === 40);

    // on board, 830 km: Kota (841) is 11 km / 15 min ahead
    $obSt = static fn(float $km, array $etas = [], array $o = []): array => jnSt(['km' => $km, 'timeline' => jnTimeline($km, $etas)] + $o + $ob);
    $e = jnEv($obSt(830, [2 => 15, 3 => 480, 5 => 1200]), $NOW);
    check('halt_next: Kota in 15 min', count(array_filter($e, static fn($x) => str_starts_with($x, 'halt_next:h2'))) === 1, json_encode($e));
    check('halt_next: only the NEXT halt (Jhansi not said)', !jnHas($e, 'halt_next:h3'));
    check('halt_next: 20 min away = not yet', !jnHas(jnEv($obSt(820, [2 => 20]), $NOW), 'halt_next'));
    check('halt_next: never to a waiting passenger', !jnHas(jnEv(jnSt(['km' => 830, 'timeline' => jnTimeline(830, [2 => 15])]), $NOW), 'halt'));
    $e = jnEv($obSt(841, [3 => 480], ['kmh' => 2]), $NOW);
    check('halt_on: standing at Kota (2 km/h)', jnHas($e, 'halt_on:h2') && !jnHas($e, 'halt_next'), json_encode($e));
    check('halt_on: driving through Kota at 40 km/h = not a halt', !jnHas(jnEv($obSt(841, [], ['kmh' => 40]), $NOW), 'halt_on'));
    check('halt_on: no speed known = not claimed', !jnHas(jnEv($obSt(841, [], ['kmh' => null]), $NOW), 'halt_on'));
    $k2 = 'h2' . substr(md5('Kota'), 0, 6);
    check('halt_end: 26 min after arriving (30-min halt): "bus leaves soon"',
        jnHas(jnEv($obSt(841, [], ['kmh' => 0]), $NOW, ['halt_on|' . $k2 => $NOW - 26 * 60]), 'halt_end:' . $k2));
    check('halt_end: 10 min after arriving: not yet', !jnHas(jnEv($obSt(841, [], ['kmh' => 0]), $NOW, ['halt_on|' . $k2 => $NOW - 600]), 'halt_end'));
    check('halt_end: never without a halt_on claim', !jnHas(jnEv($obSt(841, [], ['kmh' => 0]), $NOW), 'halt_end'));
    check('a halt without road km is never guessed', !jnHas(jnEv($obSt(1300, [4 => 5]), $NOW), 'halt_next:h4'));

    check('border_near: the border 25 min ahead', jnHas(jnEv($obSt(1670, [5 => 25]), $NOW), 'border_near'));
    check('border_near: 40 min ahead = not yet', !jnHas(jnEv($obSt(1650, [5 => 40]), $NOW), 'border_near'));
    check('drop_near: their drop 10 min ahead', jnHas(jnEv($obSt(1680, [5 => 10], ['dropEtaMin' => 10]), $NOW), 'drop_near'));
    check('drop_near: 15 min = not yet (journey_drop_min 10)', !jnHas(jnEv($obSt(1670, [5 => 15], ['dropEtaMin' => 15]), $NOW), 'drop_near'));
    $past = static fn(float $km): array => jnSt(['km' => $km, 'timeline' => jnTimeline($km), 'pickupPassed' => true, 'etaMin' => null, 'dropEtaMin' => null]);
    check('reached: the coach is 2 km past their drop', jnEv($past(1690), $NOW) === ['reached'], json_encode(jnEv($past(1690), $NOW)));
    check('reached: 50 km past = too late to say, not said', !jnHas(jnEv($past(1738), $NOW), 'reached'));
    check('reached: never before their own pickup moment', !jnHas(jnEv(jnSt(['km' => 1690, 'timeline' => jnTimeline(1690), 'pickupPassed' => false, 'etaMin' => null]), $NOW), 'reached'));
    check('isNight: 01:00 yes, 14:00 no, 23:30 yes, 05:00 no', JourneyNotify::isNight($NIGHT) && !JourneyNotify::isNight($NOW)
        && JourneyNotify::isNight((int) strtotime('2099-11-04 23:30:00')) && !JourneyNotify::isNight((int) strtotime('2099-11-05 05:00:00')));

    /* ================================================================= */
    section('2. run(): claim before send, one updating notification');
    $routeId = (int) $route['id'];
    $sid = (int) Seats::schedule($routeId, JN_DATE)['id'];
    Database::update('schedules', ['status' => 'scheduled', 'is_blocked' => 0, 'delay_minutes' => 0, 'delay_note' => null], 'id = :i', ['i' => $sid]);
    $mk = static function (string $tag, string $stop) use ($sid): array {
        $pnr = JN_TAG . $tag . strtoupper(bin2hex(random_bytes(2)));
        $bid = Database::insert('bookings', ['pnr' => $pnr, 'contact_phone' => JN_PHONE, 'total_amount' => 1500,
            'status' => 'confirmed', 'source' => 'admin', 'is_cod' => 0]);
        $leg = Database::insert('booking_legs', ['booking_id' => $bid, 'schedule_id' => $sid, 'travel_date' => JN_DATE,
            'seat_count' => 1, 'boarding_stop' => $stop, 'fare_per_seat' => 1500]);
        Database::insert('booking_passengers', ['booking_id' => $bid, 'leg_id' => $leg, 'passenger_ref' => 'JN' . bin2hex(random_bytes(6)),
            'seat_no' => 'A' . random_int(1, 9), 'full_name' => 'Journey Tester', 'id_type' => 'Citizenship', 'id_number' => 'X']);
        return ['id' => $bid, 'pnr' => $pnr];
    };
    $A = $mk('A', 'Kamrej');    // waiting
    $B = $mk('B', 'Surat');     // on board
    $fake = [$A['id'] => jnSt(['km' => 5]), $B['id'] => jnSt(['km' => 5, 'onBoard' => true, 'etaMin' => null, 'pickupPassed' => true])];
    JourneyNotify::$statusFn = static function (array $b, int $now) use (&$fake): array { return $fake[(int) $b['id']] ?? ['live' => false]; };
    $pushed = [];
    $pushSent = 1;
    JourneyNotify::$pushFn = static function (int $bid, array $p, string $ev, int $ttl, array $opt) use (&$pushed, &$pushSent): array {
        $pushed[] = ['bid' => $bid, 'p' => $p, 'ev' => $ev, 'ttl' => $ttl, 'opt' => $opt];
        return ['sent' => $pushSent, 'failed' => 0, 'skipped' => 0];
    };
    $waSent = [];
    $windowOpen = false;
    JourneyNotify::$windowFn = static function (string $phone) use (&$windowOpen): bool { return $windowOpen; };
    JourneyNotify::$waFn = static function (string $phone, string $text, array $meta) use (&$waSent): bool { $waSent[] = [$phone, $text, $meta]; return true; };
    $trip = ['id' => $sid, 'route_id' => $routeId, 'fix' => ['lat' => 21.2, 'lng' => 72.9, 'kmh' => 45.0]];

    $r = JourneyNotify::run($NOW, [['id' => $sid, 'route_id' => $routeId]]);
    check('a trip with NO fresh fix (no live trip): nothing sent, even with a status saying live', $pushed === [] && $r['trips'] === 0, json_encode($r));

    $r = JourneyNotify::run($NOW, [$trip]);
    check('first run: started to both (waiting + on board near the origin)', count($pushed) === 2 && ($r['events']['started'] ?? 0) === 2
        && $r['push'] === 2, json_encode($r));
    $p = $pushed[0]['p'] ?? [];
    check('ONE updating notice: tag shg-trip-<pnr>, renotify, long buzz', ($p['tag'] ?? '') === 'shg-trip-' . strtolower($A['pnr'])
        && ($p['renotify'] ?? false) === true && ($p['vibrate'] ?? []) === [400, 150, 400, 150, 800], json_encode($p, JSON_UNESCAPED_UNICODE));
    check('…Open button, tap = the passenger\'s track page (with its key)', ($p['actions'][0]['action'] ?? '') === 'open'
        && str_contains((string) $p['actions'][0]['title'], 'हेर्नुहोस्')
        && str_contains((string) ($p['url'] ?? ''), 'track.php?pnr=' . urlencode($A['pnr']) . '&k=' . Ticket::trackToken($A['pnr'])));
    check('…Nepali first: "तपाईंको बस हिँड्यो · Your bus has started"', str_starts_with((string) $p['title'], '🚌 तपाईंको बस हिँड्यो · Your bus has started'));
    check('…waiting: pickup time as a RANGE, labelled an estimate', preg_match('/Kamrej मा करिब \d\d:\d\d–\d\d:\d\d \(अनुमान\)/u', (string) $p['body']) === 1
        && str_contains((string) $p['body'], '(estimate)'), (string) $p['body']);
    check('…push event jn_started, ttl 2 h, topic per ticket, Hindi words for hi phones', $pushed[0]['ev'] === 'jn_started' && $pushed[0]['ttl'] === 7200
        && $pushed[0]['opt']['topic'] === 'shg-trip-' . $A['pnr'] && str_contains((string) ($pushed[0]['opt']['byLang']['hi']['title'] ?? ''), 'आपकी बस'));
    check('…family phones hear "started" (no skip list)', $pushed[0]['opt']['skipVia'] === []);
    check('…claimed in journey_notices with channel push', (string) Database::scalar(
        "SELECT channels FROM journey_notices WHERE booking_id = :b AND schedule_id = :s AND event = 'started'", ['b' => $A['id'], 's' => $sid], '') === 'push');

    $pushed = [];
    $r = JourneyNotify::run($NOW + 180, [$trip]);
    check('second run 3 min later: nothing twice (dedupe)', $pushed === [] && $r['sent'] === 0, json_encode($r));

    // on board B reaches Kota and stands there; A still waiting further on (keeps silent: no new event)
    $fake[$A['id']] = jnSt(['km' => 5]);
    $fake[$B['id']] = $obSt(841, [3 => 480], ['kmh' => 1]);
    $pushed = [];
    JourneyNotify::run($NOW + 600, [$trip]);
    $evs = array_column($pushed, 'ev');
    check('halt_on: B told "bus stopped at Kota"', $evs === ['jn_halt_on'], json_encode($evs));
    $hp = $pushed[0]['p'] ?? [];
    check('…halt words: breakfast halt, ~30 min (timetable), bus number', str_contains((string) $hp['title'], 'नास्ता बिसौनी') && str_contains((string) $hp['title'], 'Kota')
        && str_contains((string) $hp['body'], '30 मिनेट (समय तालिका)') && str_contains((string) $hp['body'], 'GJ-05-1234'), json_encode($hp, JSON_UNESCAPED_UNICODE));
    check('…family phones are skipped for halt notices (via track)', ($pushed[0]['opt']['skipVia'] ?? []) === ['track']);
    check('…daytime: it rings (no silent)', !isset($hp['silent']) && isset($hp['vibrate']));
    $pushed = [];
    JourneyNotify::run($NOW + 600 + 10 * 60, [$trip]);
    check('10 min into the halt: nothing new', $pushed === []);
    JourneyNotify::run($NOW + 600 + 25 * 60, [$trip]);
    $he = $pushed[0]['p'] ?? [];
    check('25 min into a 30-min halt: "bus leaves soon - come back", stays on screen', count($pushed) === 1 && $pushed[0]['ev'] === 'jn_halt_end'
        && ($he['requireInteraction'] ?? false) === true && str_contains((string) $he['title'], 'बसमा फर्कनुहोस्') && $pushed[0]['ttl'] === 600, json_encode($pushed, JSON_UNESCAPED_UNICODE));
    $pushed = [];
    JourneyNotify::run($NOW + 600 + 28 * 60, [$trip]);
    check('…and only once', $pushed === []);

    // night: Jhansi lunch halt next at 01:00 -> silent push
    $fake[$B['id']] = $obSt(1150, [3 => 15]);
    JourneyNotify::run($NIGHT, [$trip]);
    $np = $pushed[0]['p'] ?? [];
    check('night 01:00: halt_next arrives SILENT (no sound, no buzz)', ($pushed[0]['ev'] ?? '') === 'jn_halt_next' && ($np['silent'] ?? false) === true
        && !isset($np['vibrate']) && !isset($np['requireInteraction']) && ($pushed[0]['opt']['urgency'] ?? '') === 'normal', json_encode($pushed));
    check('…words: next lunch stop in ~15 min (40 min halt · timetable)', str_contains((string) $np['title'], 'अर्को') && str_contains((string) $np['title'], 'Jhansi')
        && str_contains((string) $np['body'], 'Lunch stop in ~15 min (40 min halt · timetable)'), json_encode($np, JSON_UNESCAPED_UNICODE));

    /* ================================================================= */
    section('3. WhatsApp fallback: only when no push reached, window open, switch on');
    $pushSent = 0;
    $pushed = [];
    $waSent = [];
    $windowOpen = true;
    $fake[$B['id']] = $obSt(1164, [], ['kmh' => 0]);
    JourneyNotify::run($NIGHT + 1200, [$trip]);
    check('night: a halt_on with no push is NOT sent by WhatsApp (sleep)', count($pushed) === 1 && $waSent === []
        && str_contains((string) Database::scalar("SELECT detail FROM journey_notices WHERE booking_id = :b AND event = 'halt_on' AND ekey LIKE 'h3%'", ['b' => $B['id']], ''), 'night'));
    // daytime border near, no push subscriber: window closed -> nothing; open -> free WA text
    $windowOpen = false;
    $fake[$B['id']] = $obSt(1670, [5 => 25], ['dropEtaMin' => 25]);
    JourneyNotify::run($NOW + 86400, [$trip]);
    check('no push + window CLOSED: no WhatsApp (never a paid template)', $waSent === []
        && (string) Database::scalar("SELECT channels FROM journey_notices WHERE booking_id = :b AND event = 'border_near'", ['b' => $B['id']], '') === 'none');
    Database::delete('journey_notices', "booking_id = :b AND event = 'border_near'", ['b' => $B['id']]);
    $windowOpen = true;
    JourneyNotify::run($NOW + 86400 + 180, [$trip]);
    $wt = (string) ($waSent[0][1] ?? '');
    check('no push + window OPEN: one free WhatsApp text (title, words, track link)', count($waSent) === 1 && $waSent[0][0] === JN_PHONE
        && str_contains($wt, '🛂 बोर्डर नजिक · Border near: ID तयार राख्नुहोस्') && str_contains($wt, 'track.php?pnr=')
        && (string) Database::scalar("SELECT channels FROM journey_notices WHERE booking_id = :b AND event = 'border_near'", ['b' => $B['id']], '') === 'wa', $wt);
    Settings::set('journey_wa_fallback_on', false, 'bool', 'journey');
    $waSent = [];
    $fake[$B['id']] = $obSt(1682, [5 => 10], ['dropEtaMin' => 10]);
    JourneyNotify::run($NOW + 86400 + 900, [$trip]);
    check('journey_wa_fallback_on off: no WhatsApp even with the window open', $waSent === [] && in_array('jn_drop_near', array_column($pushed, 'ev'), true));
    $dp = null;
    foreach ($pushed as $x) { if ($x['ev'] === 'jn_drop_near') { $dp = $x; } }
    check('drop_near: stays on screen, family hears it, "your stop is near"', ($dp['p']['requireInteraction'] ?? false) === true && ($dp['opt']['skipVia'] ?? null) === []
        && str_contains((string) $dp['p']['title'], 'ओर्लने ठाउँ नजिक') && str_contains((string) $dp['p']['body'], 'Rupaidiha करिब 10 मिनेटमा'));
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'journey_wa_fallback_on']);
    Settings::flush();
    $pushSent = 1;

    // switches
    Settings::set('journey_border_on', false, 'bool', 'journey');
    Database::delete('journey_notices', "booking_id = :b AND event = 'border_near'", ['b' => $B['id']]);
    $pushed = [];
    $fake[$B['id']] = $obSt(1670, [5 => 25]);
    JourneyNotify::run($NOW + 90000, [$trip]);
    check('switch journey_border_on off: no border notice', !in_array('jn_border_near', array_column($pushed, 'ev'), true));
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'journey_border_on']);
    Settings::set('journey_notify_on', false, 'bool', 'journey');
    check('master switch off: run() skipped', isset(JourneyNotify::run($NOW + 90000, [$trip])['skipped']));
    Settings::set('journey_notify_on', true, 'bool', 'journey');

    /* ================================================================= */
    section('4. onDelay: the driver\'s delay tap');
    Database::delete('journey_notices', "schedule_id = :s AND event = 'late'", ['s' => $sid]);
    $fake[$A['id']] = ['live' => false, 'stop' => 'Kamrej', 'pickupPassed' => false];
    $fake[$B['id']] = ['live' => false, 'pickupPassed' => true];
    Database::update('schedules', ['delay_minutes' => 20, 'delay_note' => 'traffic'], 'id = :i', ['i' => $sid]);
    $pushed = [];
    check('20 min: below journey_late_min, nothing', isset(JourneyNotify::onDelay($sid, $NOW)['skipped']) && $pushed === []);
    Database::update('schedules', ['delay_minutes' => 45, 'delay_note' => 'Heavy traffic near Kota'], 'id = :i', ['i' => $sid]);
    $r = JourneyNotify::onDelay($sid, $NOW);
    $la = null; $lb = null;
    foreach ($pushed as $x) { if ($x['bid'] === $A['id']) { $la = $x; } if ($x['bid'] === $B['id']) { $lb = $x; } }
    check('45 min: both told at once, no GPS needed (a real driver tap)', count($pushed) === 2 && ($r['events']['late'] ?? 0) === 2, json_encode($r));
    check('…waiting: "बस करिब 45 मिनेट ढिला · About 45 min late" + reason chip ट्राफिक', str_contains((string) $la['p']['title'], 'बस करिब 45 मिनेट ढिला · About 45 min late')
        && str_contains((string) $la['p']['body'], 'कारण: ट्राफिक'), json_encode($la['p'] ?? null, JSON_UNESCAPED_UNICODE));
    check('…on board: softer words', str_contains((string) $lb['p']['title'], 'ढिलो चल्दैछ') && str_contains((string) $lb['p']['body'], 'चिन्ता नगर्नुहोस्'));
    $pushed = [];
    JourneyNotify::onDelay($sid, $NOW + 60);
    Database::update('schedules', ['delay_minutes' => 55], 'id = :i', ['i' => $sid]);
    JourneyNotify::onDelay($sid, $NOW + 120);
    check('the same 30-min bucket again (45 -> 55): nothing twice', $pushed === []);
    Database::update('schedules', ['delay_minutes' => 70], 'id = :i', ['i' => $sid]);
    JourneyNotify::onDelay($sid, $NOW + 180);
    check('70 min (next bucket): told again', count($pushed) === 2);
    $fake[$A['id']] = jnSt(['km' => 5, 'pace' => ['lateMin' => 75, 'source' => 'gps']]);
    $pushed = [];
    JourneyNotify::run($NOW + 240, [$trip]);
    check('GPS late 75 min in the same bucket as the tap (b2): not repeated', !in_array('jn_late', array_column($pushed, 'ev'), true));
    check('tripevents.php calls JourneyNotify::onDelay after a stored driver delay',
        str_contains((string) file_get_contents(INCLUDE_PATH . '/tripevents.php'), 'JourneyNotify::onDelay((int) $row[\'schedule_id\'], $now)'));
    check('reasonChip: known word in Nepali / Hindi, free text as typed', JourneyNotify::reasonChip('Traffic', 'ne') === 'कारण: ट्राफिक · Reason: traffic'
        && str_contains(JourneyNotify::reasonChip('fog', 'hi'), 'कोहरा') && JourneyNotify::reasonChip('टायर फेर्दै') === 'कारण · Reason: टायर फेर्दै');
    /* journey1 review: nobody already set down / passed without boarding hears "wait at your stop" */
    Database::delete('journey_notices', "schedule_id = :s AND event = 'late'", ['s' => $sid]);
    $fake[$A['id']] = jnSt(['km' => 1700, 'etaMin' => null, 'pickupPassed' => true, 'timeline' => jnTimeline(1700, [], true)]);
    $fake[$B['id']] = jnSt(['km' => 60, 'etaMin' => null, 'pickupPassed' => true, 'timeline' => jnTimeline(60)]);
    $pushed = [];
    JourneyNotify::onDelay($sid, $NOW + 300);
    check('onDelay: a passenger set down (drop passed) or live-past the pickup and not on board is not told', $pushed === [], json_encode(array_column($pushed, 'bid')));
    $fake[$B['id']] = jnSt(['km' => 5, 'etaMin' => 40, 'pickupPassed' => true, 'timeline' => []]);
    $pushed = [];
    JourneyNotify::onDelay($sid, $NOW + 360);
    check('onDelay: a late bus not yet at a stop whose CLOCK pickup passed (no timeline) is still told', count($pushed) === 1 && $pushed[0]['bid'] === $B['id']);
    Database::update('schedules', ['delay_minutes' => 0, 'delay_note' => null], 'id = :i', ['i' => $sid]);

    /* ================================================================= */
    section('5. WebPush: family skip list, Hindi words, subscribe via');
    JourneyNotify::reset();
    $pair = WebPush::generateKeyPair();
    $mkSub = static fn(): array => ['endpoint' => 'https://127.0.0.1:9/jn1-test-' . bin2hex(random_bytes(8)),
        'p256dh' => WebPush::b64u($pair['pub']), 'auth' => WebPush::b64u(random_bytes(16))];
    $s1 = $mkSub(); $s2 = $mkSub();
    $id1 = WebPush::subscribe($s1, ['booking_id' => $A['id'], 'lang' => 'hi', 'via' => null]);
    $id2 = WebPush::subscribe($s2, ['booking_id' => $A['id'], 'lang' => 'ne', 'via' => 'track']);
    check('subscribe: via = track is stored for the family phone', (string) Database::scalar('SELECT via FROM push_subscriptions WHERE id = :i', ['i' => $id2], '') === 'track'
        && Database::scalar('SELECT via FROM push_subscriptions WHERE id = :i', ['i' => $id1]) === null);
    $r = WebPush::sendToBooking($A['id'], ['title' => 'x', 'body' => 'y', 'url' => '/'], 'jn_halt_on', 600, ['skipVia' => ['track'], 'topic' => 'shg-trip-x']);
    check('sendToBooking skipVia: the family phone is skipped, the passenger\'s tried', $r['skipped'] === 1 && $r['sent'] + $r['failed'] === 1, json_encode($r));
    $r = WebPush::sendToBooking($A['id'], ['title' => 'x', 'body' => 'y', 'url' => '/'], 'jn_started', 600, ['byLang' => ['hi' => ['title' => 'हिन्दी']]]);
    check('…no skip list: both tried (old callers unchanged)', $r['skipped'] === 0 && $r['sent'] + $r['failed'] === 2, json_encode($r));
    $by = ['hi' => ['title' => 'हिन्दी', 'url' => '/evil']];
    check('…byLang: a hi phone gets the Hindi title, a ne phone the original; url never replaced',
        WebPush::forLang(['title' => 'x', 'url' => '/t'], 'hi', $by) === ['title' => 'हिन्दी', 'url' => '/t']
        && WebPush::forLang(['title' => 'x', 'url' => '/t'], 'ne', $by) === ['title' => 'x', 'url' => '/t']);
    WebPush::subscribe($s2, ['booking_id' => $A['id'], 'lang' => 'ne', 'via' => null]);
    check('subscribe again as the passenger (via null) clears "track"', Database::scalar('SELECT via FROM push_subscriptions WHERE id = :i', ['i' => $id2]) === null);
    WebPush::subscribe($s2, ['booking_id' => $A['id'], 'lang' => 'ne', 'via' => 'track']);
    WebPush::subscribe($s2, ['booking_id' => $A['id'], 'lang' => 'ne']);
    check('a caller that does not pass via leaves it untouched', (string) Database::scalar('SELECT via FROM push_subscriptions WHERE id = :i', ['i' => $id2], '') === 'track');
    $s3 = $mkSub();
    $id3 = WebPush::subscribe($s3, ['phone' => JN_PHONE, 'booking_id' => $A['id'], 'lang' => 'ne', 'via' => null]);
    WebPush::subscribe($s3, ['booking_id' => $B['id'], 'lang' => 'ne', 'via' => 'track']);
    check('a handset bound to a verified passenger phone is never marked family by a track link', Database::scalar('SELECT via FROM push_subscriptions WHERE id = :i', ['i' => $id3]) === null);
    Database::delete('push_subscriptions', 'id = :i', ['i' => $id3]);

    /* ================================================================= */
    section('6. TripNotify: the timetable "departed" yields to the GPS');
    check('no live trip: journeyTakesDeparted = false (old behaviour)', TripNotify::journeyTakesDeparted($sid) === false);
    Database::query("INSERT INTO live_trips (trip_ref, schedule_id, route_id, departure_at, started_at, status, last_ping_at, last_lat, last_lng)
                     VALUES (:ref, :s, :r, :d1, :d2, 'running', :d3, 21.2, 72.9)",
        ['ref' => LiveTrips::tripRef($sid), 's' => $sid, 'r' => $routeId, 'd1' => JN_DATE . ' 13:00:00', 'd2' => JN_DATE . ' 13:00:00', 'd3' => date('Y-m-d H:i:s', time() - 3600)]);
    check('the driver app runs but its fix is an hour old: journeyTakesDeparted = false (timetable message goes)', TripNotify::journeyTakesDeparted($sid) === false);
    Database::update('live_trips', ['last_ping_at' => date('Y-m-d H:i:s')], 'schedule_id = :s', ['s' => $sid]);
    check('a live GPS trip runs with a fresh fix: journeyTakesDeparted = true', TripNotify::journeyTakesDeparted($sid) === true);
    $msgsBefore = (int) Database::scalar("SELECT COUNT(*) FROM trip_events WHERE schedule_id = :s", ['s' => $sid], 0);
    $res = TripNotify::markTrip($sid, 'departed', 0);
    check('lifecycle "departed" (admin 0): status flips, nobody messaged, the message says GPS', (string) Database::scalar('SELECT status FROM schedules WHERE id = :s', ['s' => $sid]) === 'departed'
        && $res['notified'] === 0 && $res['failed'] === 0 && str_contains($res['message'], 'live GPS')
        && (int) Database::scalar("SELECT COUNT(*) FROM trip_events WHERE schedule_id = :s", ['s' => $sid], 0) === $msgsBefore, json_encode($res));
    Settings::set('journey_started_on', false, 'bool', 'journey');
    check('journey_started_on off: the old timetable message path is used again', TripNotify::journeyTakesDeparted($sid) === false);
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'journey_started_on']);
    Settings::flush();
    Database::delete('live_trips', 'schedule_id = :s', ['s' => $sid]);
    Database::delete('trip_status', 'schedule_id = :s', ['s' => $sid]);
    Database::update('schedules', ['status' => 'scheduled'], 'id = :i', ['i' => $sid]);

    /* ================================================================= */
    section('6b. the REAL path: a live trip\'s fresh GPS fix through WhereIs::status()');
    $kam = Database::fetch("SELECT latitude, longitude FROM route_stops WHERE route_id = :r AND stop_name = 'Kamrej' AND latitude IS NOT NULL", ['r' => $routeId]);
    $far = Database::fetch("SELECT stop_name FROM route_stops WHERE route_id = :r AND stop_type = 'boarding' AND stop_name LIKE '%Nana Chiloda%' AND latitude IS NOT NULL", ['r' => $routeId]);
    if ($kam === null || $far === null) {
        echo "  \033[33mSKIP\033[0m  the active route has no pinned Kamrej / Nana Chiloda stops\n";
    } else {
        JourneyNotify::reset();
        $pushed = [];
        JourneyNotify::$pushFn = static function (int $bid, array $p, string $ev, int $ttl, array $opt) use (&$pushed): array {
            $pushed[] = ['bid' => $bid, 'p' => $p, 'ev' => $ev];
            return ['sent' => 1, 'failed' => 0, 'skipped' => 0];
        };
        $C = $mk('C', (string) $far['stop_name']);
        $t0 = (int) strtotime(JN_DATE . ' 13:45:00');
        Database::query("INSERT INTO live_trips (trip_ref, schedule_id, route_id, departure_at, started_at, status, last_ping_at, last_lat, last_lng, last_speed, last_acc_m)
                         VALUES (:ref, :s, :r, :d1, :d2, 'running', :p, :la, :ln, 55, 12)",
            ['ref' => LiveTrips::tripRef($sid), 's' => $sid, 'r' => $routeId, 'd1' => JN_DATE . ' 13:00:00', 'd2' => JN_DATE . ' 13:00:00',
             'p' => date('Y-m-d H:i:s', $t0 - 20), 'la' => (float) $kam['latitude'], 'ln' => (float) $kam['longitude']]);
        Database::update('schedules', ['status' => 'departed'], 'id = :i', ['i' => $sid]);
        $real = WhereIs::status(Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => $C['id']]), $t0);
        $r = JourneyNotify::run($t0);
        $mine = array_values(array_filter($pushed, static fn($x) => $x['bid'] === $C['id']));
        $hasEta = ($real['etaMin'] ?? null) !== null;
        check('real fix at Kamrej: the Nana Chiloda passenger hears "started" (a pickup range only when WhereIs has a GPS ETA)', count($mine) === 1 && $mine[0]['ev'] === 'jn_started'
            && str_contains((string) $mine[0]['p']['body'], '(अनुमान)') === $hasEta && ($real['live'] ?? false) === true, json_encode(['r' => $r, 'live' => $real['live'] ?? null, 'eta' => $real['etaMin'] ?? null,
            'src' => $real['progress']['source'] ?? null, 'km' => $real['progress']['km'] ?? null, 'why' => $real['reason'] ?? ''], JSON_UNESCAPED_UNICODE));
        Database::update('live_trips', ['last_ping_at' => date('Y-m-d H:i:s', $t0 - 900)], 'schedule_id = :s', ['s' => $sid]);
        Database::delete('journey_notices', 'booking_id = :b', ['b' => $C['id']]);
        $pushed = [];
        $r = JourneyNotify::run($t0);
        check('the same trip with a 15-min-old fix: nothing at all', $pushed === [] && $r['trips'] === 0, json_encode($r));
        Database::delete('live_trips', 'schedule_id = :s', ['s' => $sid]);
        Database::update('schedules', ['status' => 'scheduled'], 'id = :i', ['i' => $sid]);
        JourneyNotify::reset();
    }

    /* ================================================================= */
    section('7. over HTTP: the family track key may subscribe (api/push.php)');
    $probe = @stream_socket_server('tcp://127.0.0.1:0');
    $port  = $probe ? (int) substr((string) stream_socket_get_name($probe, false), (int) strrpos((string) stream_socket_get_name($probe, false), ':') + 1) : 0;
    if ($probe) { fclose($probe); }
    $ini  = (string) php_ini_loaded_file();
    $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $server = @proc_open(array_merge([PHP_BINARY], $ini !== '' ? ['-c', $ini] : [], ['-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__)]),
        [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, dirname(__DIR__));
    for ($i = 0; $i < 100; $i++) { $c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2); if ($c !== false) { fclose($c); break; } usleep(100000); }
    $BASE = 'http://127.0.0.1:' . $port;
    $jar  = sys_get_temp_dir() . '/shg_jn1_' . getmypid() . '.cookies';
    @unlink($jar);
    $req = static function (string $method, string $path, ?array $json = null, array $h = []) use ($BASE, $jar): array {
        $ch = curl_init($BASE . $path);
        $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
              CURLOPT_TIMEOUT => 60, CURLOPT_NOPROXY => '*'];
        if ($json !== null) { $o[CURLOPT_POSTFIELDS] = json_encode($json); $h[] = 'Content-Type: application/json'; }
        if ($h !== []) { $o[CURLOPT_HTTPHEADER] = $h; }
        curl_setopt_array($ch, $o);
        $body = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, json_decode($body, true), $body];
    };
    Database::query("DELETE FROM rate_limits WHERE identifier IN ('127.0.0.1', '::1') AND bucket = 'push'");
    [$hc, , $home] = $req('GET', '/');
    preg_match('/window\.SHG_BOOT = (\{.*?\});/s', $home, $m);
    $csrf = (string) ((json_decode($m[1] ?? '{}', true) ?: [])['csrf'] ?? '');
    if ($hc !== 200 || $csrf === '') {
        echo "  \033[33mSKIP\033[0m  local server / boot payload not available (HTTP $hc)\n";
    } else {
        $H = ['X-CSRF-Token: ' . $csrf];
        $fcm = static fn(): array => ['endpoint' => 'https://fcm.googleapis.com/fcm/send/shg-jn1-test-' . bin2hex(random_bytes(10)),
            'keys' => ['p256dh' => WebPush::b64u($pair['pub']), 'auth' => WebPush::b64u(random_bytes(16))]];
        $sub = $fcm();
        [$c] = $req('POST', '/api/push.php', ['action' => 'subscribe', 'subscription' => $sub, 'pnr' => $B['pnr'], 'k' => 'wrongkey000000000000'], $H);
        check('a wrong key still cannot subscribe (401)', $c === 401, (string) $c);
        [$c, $j, $raw] = $req('POST', '/api/push.php', ['action' => 'subscribe', 'subscription' => $sub, 'pnr' => $B['pnr'], 'k' => Ticket::trackToken($B['pnr'])], $H);
        $row = Database::fetch('SELECT booking_id, via, phone FROM push_subscriptions WHERE endpoint_hash = :h', ['h' => sha1($sub['endpoint'])]);
        check('the family TRACK key subscribes this ticket, marked via = track', $c === 200 && $row !== null && (int) $row['booking_id'] === $B['id']
            && (string) $row['via'] === 'track' && (string) $row['phone'] === '', $c . ' ' . mb_substr($raw, 0, 300));
        $sub2 = $fcm();
        [$c] = $req('POST', '/api/push.php', ['action' => 'subscribe', 'subscription' => $sub2, 'pnr' => $B['pnr'], 'k' => Ticket::downloadToken($B['pnr'])], $H);
        $row2 = Database::fetch('SELECT booking_id, via FROM push_subscriptions WHERE endpoint_hash = :h', ['h' => sha1($sub2['endpoint'])]);
        check('the ticket (download) key still subscribes, not marked family', $c === 200 && $row2 !== null && $row2['via'] === null);
        Database::run('DELETE FROM push_subscriptions WHERE endpoint_hash IN (:a, :b)', ['a' => sha1($sub['endpoint']), 'b' => sha1($sub2['endpoint'])]);
        Settings::set('track_link_days', 2, 'int', 'general');
        $oldDate = Database::scalar('SELECT travel_date FROM booking_legs WHERE booking_id = :b', ['b' => $B['id']]);
        Database::update('booking_legs', ['travel_date' => '2020-01-01'], 'booking_id = :b', ['b' => $B['id']]);
        $sub3 = $fcm();
        [$c] = $req('POST', '/api/push.php', ['action' => 'subscribe', 'subscription' => $sub3, 'pnr' => $B['pnr'], 'k' => Ticket::trackToken($B['pnr'])], $H);
        check('a RUN-OUT track link (track_link_days) cannot subscribe (401)', $c === 401, (string) $c);
        Database::update('booking_legs', ['travel_date' => $oldDate], 'booking_id = :b', ['b' => $B['id']]);
        Database::run('DELETE FROM push_subscriptions WHERE endpoint_hash = :a', ['a' => sha1($sub3['endpoint'])]);
    }
    @unlink($jar);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    JourneyNotify::reset();
    $restoreSettings();
    $cleanup();
    $left = (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE pnr LIKE '" . JN_TAG . "%'", [], 0)
          + (int) Database::scalar('SELECT COUNT(*) FROM schedules WHERE travel_date = :d', ['d' => JN_DATE], 0)
          + (int) Database::scalar("SELECT COUNT(*) FROM push_subscriptions WHERE endpoint LIKE '%jn1-test-%'", [], 0);
    check('cleanup: no test rows left behind', $left === 0, (string) $left);
}

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
