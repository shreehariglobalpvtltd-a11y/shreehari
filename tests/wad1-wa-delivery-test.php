<?php
/**
 * =====================================================================
 *  wad1-wa-delivery-test.php — why outgoing WhatsApp failed at Meta, and
 *  what the code now does about it (1 Dec 2026, wad1).
 *
 *  Live, 7 days to 1 Dec 19:25 IST: 57 sent, 126 failed. 93 of the failures
 *  were 131070 "Caller is not thread owner". Measured against wa_inbound:
 *  since 19 Nov every free message inside an open 24 h window was accepted
 *  (90 of 90) and every free message outside it was refused 131070 (138 of
 *  138). So on this account 131070 = a free message outside the window.
 *
 *   H  WaHealth::threadBlocked ends when the person writes AFTER the refusal
 *      (it used to hold the number for the full 12 h: the office wrote at
 *      23:59 and its 00:00 report was still held); an older inbound does not
 *      end it; "Meta fixed" still does
 *   F  WaHealth::freeHold: closed window -> held, with the "(held 131070)"
 *      marker the retry cron parks on and codeIn() does not read (no
 *      self-renewing hold); open window -> ''; switch off -> as before
 *   N  Notify::whatsapp on the Meta number (fake Graph, nothing leaves this
 *      machine): a free message outside the window makes NO call to Meta and
 *      the log row says why; inside the window it goes; a template refused
 *      132001 outside the window is not followed by a doomed free copy (the
 *      row keeps the template's own error), inside the window the message
 *      goes free at once; the number is not put on a 12 h hold by our own
 *      held row
 *   T  trip_events: a reminder Meta accepted and then failed (webhook) no
 *      longer says "Sent via wa" (only when WhatsApp was the only channel);
 *      a reminder that reached nobody gets ONE retry when the passenger has
 *      written since or the office pressed "Meta fixed" - never otherwise,
 *      never twice, never after the pickup, never for a row that was sent
 *   B  (wad1b) the three BODY-only template copies: valid, a BODY and nothing
 *      else (no footer / button / header), used for their purpose only once
 *      Meta has APPROVED them, the pay link is the last variable
 *
 *    php -c .claude/php-dev.ini tests/wad1-wa-delivery-test.php
 *  Uses numbers 9190004471xx, PNR SHG-TEST-WAD1; removes its bookings,
 *  kv rows, message_logs rows and puts every setting back.
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

define('META_ACCESS_TOKEN', 'WAD1_TEST_TOKEN');
define('META_PHONE_NUMBER_ID', '555000111000888');
define('META_WABA_ID', '555000111000999');
define('SHG_APP', true);
define('SHG_WA_INBOUND_REPLAY', true);          // functions only, never the HTTP part
require_once dirname(__DIR__) . '/whatsapp/webhook.php';
require_once INCLUDE_PATH . '/waroute.php';
require_once INCLUDE_PATH . '/wahealth.php';
require_once INCLUDE_PATH . '/watplmeta.php';
require_once INCLUDE_PATH . '/notify.php';
require_once INCLUDE_PATH . '/tripnotify.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l\n"; }
    else     { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function tset(string $k, mixed $v): void {
    Settings::get('__load__');
    $r = new ReflectionProperty(Settings::class, 'cache');
    $c = (array) $r->getValue();
    $c[$k] = ['value' => is_bool($v) ? ($v ? '1' : '0') : (string) $v, 'type' => is_bool($v) ? 'bool' : 'string', 'public' => false];
    $r->setValue(null, $c);
}

$PNR = 'SHG-TEST-WAD1';
$num = static fn(string $nn): string => '9190004471' . $nn;
$kvKeep = [];
foreach (Database::fetchAll("SELECT kscope, kkey, kvalue FROM kv_store WHERE kscope = 'wa_health' AND kkey IN ('fixed_at', 'billing_hold_at', 'released_at')") as $r) {
    $kvKeep[(string) $r['kkey']] = (string) $r['kvalue'];
}
$routeKeep = null;
$TPLS = ['shg_trip_reminder', 'shg_daily_collection', 'shg_pay_request', 'shg_trip_reminder_v2', 'shg_daily_collection_v2', 'shg_pay_request_v2'];
$tplKeep = [];
foreach ($TPLS as $tn) {
    foreach (['status.' . $tn, 'refused.' . $tn] as $k) {
        $tplKeep[$k] = Database::fetch("SELECT kvalue FROM kv_store WHERE kscope = 'wa_tpl_meta' AND kkey = :k", ['k' => $k]);
    }
}
$logFloor = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM message_logs', [], 0);

$cleanup = static function () use ($PNR, &$kvKeep, &$routeKeep, $logFloor, $tplKeep): void {
    try {
        foreach ($tplKeep as $k => $row) {
            if ($row === null) {
                Database::run("DELETE FROM kv_store WHERE kscope = 'wa_tpl_meta' AND kkey = :k", ['k' => $k]);
            } else {
                Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('wa_tpl_meta', :k, :v, 'wad1test')
                               ON DUPLICATE KEY UPDATE kvalue = VALUES(kvalue)", ['k' => $k, 'v' => (string) $row['kvalue']]);
            }
        }
        Database::run("DELETE FROM kv_store WHERE kscope IN ('wa_inbound', 'wa_health') AND (kkey LIKE '9190004471%' OR kkey LIKE 'thread.9190004471%')");
        Database::run("DELETE FROM kv_store WHERE kscope = 'wa_tpl_meta' AND kkey LIKE '%wad1_test_tpl'");
        foreach (['fixed_at', 'billing_hold_at', 'released_at'] as $k) {
            if (isset($kvKeep[$k])) {
                Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('wa_health', :k, :v, 'wad1test')
                               ON DUPLICATE KEY UPDATE kvalue = VALUES(kvalue)", ['k' => $k, 'v' => $kvKeep[$k]]);
            } else {
                Database::run("DELETE FROM kv_store WHERE kscope = 'wa_health' AND kkey = :k", ['k' => $k]);
            }
        }
        Database::run("DELETE FROM message_logs WHERE id > :f AND to_number LIKE '9190004471%'", ['f' => $logFloor]);
        foreach (Database::fetchAll('SELECT id FROM bookings WHERE pnr LIKE :p', ['p' => $PNR . '%']) as $b) {
            Database::delete('trip_events', 'booking_id = :b', ['b' => (int) $b['id']]);
            Database::delete('message_logs', 'booking_id = :b', ['b' => (int) $b['id']]);
            Database::delete('bookings', 'id = :i', ['i' => (int) $b['id']]);
        }
        if (is_array($routeKeep)) {
            Database::update('routes', ['dep_time' => $routeKeep['dep_time']], 'id = :i', ['i' => (int) $routeKeep['id']]);
        }
    } catch (Throwable $e) {
        echo 'cleanup: ' . $e->getMessage() . "\n";
    }
};
register_shutdown_function($cleanup);
$cleanup();

$seen = static function (string $intl, int $at): void {
    Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('wa_inbound', :k, :v, 'wad1test')
                   ON DUPLICATE KEY UPDATE kvalue = VALUES(kvalue)", ['k' => $intl, 'v' => (string) $at]);
};
$block = static function (string $intl, int $at): void {
    Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('wa_health', :k, :v, 'wad1test')
                   ON DUPLICATE KEY UPDATE kvalue = VALUES(kvalue)", ['k' => 'thread.' . $intl, 'v' => (string) $at]);
};

/* every Graph call is captured; $NEXT holds the answers the fake Meta gives, in order */
$CALLS = [];
$NEXT  = [];
$GLOBALS['WA_GRAPH_HOOK'] = static function (string $to, array $body, string $type) use (&$CALLS, &$NEXT): array {
    $CALLS[] = ['to' => $to, 'type' => (string) ($body['type'] ?? $type), 'body' => $body];
    $r = array_shift($NEXT);
    return $r ?? ['success' => true, 'message_id' => 'wamid.WAD1.' . count($CALLS), 'error' => '', 'http' => 200, 'code' => 0];
};
$refuse = static fn(int $http, int $code, string $msg): array => ['success' => false, 'message_id' => '', 'error' => 'HTTP ' . $http . ' (code ' . $code . ') ' . $msg, 'http' => $http, 'code' => $code];

tset('whatsapp_driver', 'cloud_api');
tset('whatsapp_default_country', '91');
tset('wa_policy', 'meta_only');
tset('wa_meta_templates_on', false);
tset('wa_meta_health_on', true);
tset('wa_thread_block_on', true);
tset('wa_billing_hold_on', true);
tset('wa_free_window_guard_on', true);
tset('wa_thread_block_hours', '12');
tset('aisensy_mode', 'off');
tset('wa_cloud_fallback_on', false);
tset('sms_notify_customer', false);
tset('sms_enabled', false);
tset('whatsapp_notify_customer', true);
tset('whatsapp_template_name', '');
Database::run("DELETE FROM kv_store WHERE kscope = 'wa_health' AND kkey IN ('fixed_at', 'billing_hold_at', 'released_at')");

echo "\n=== wad1: WhatsApp delivery at Meta ===\n\n";
$now = time();

/* ---------------- H ---------------- */
echo "-- H. the 131070 number hold ends when the person writes --\n";
$h1 = $num('01');
check('H a number nobody refused is not held', !WaHealth::threadBlocked($h1));
WaHealth::noteFailure($h1, 131070);
check('H a 131070 refusal holds the number for free messages', WaHealth::threadBlocked($h1));
$seen($h1, $now - 3600);
check('H an inbound from BEFORE the refusal does not end the hold', WaHealth::threadBlocked($h1) && WaHealth::lastInboundAt($h1) === $now - 3600);
$block($h1, $now - 600);
$seen($h1, $now - 60);
check('H the person wrote AFTER the refusal -> the hold is over (their 24 h window is open)', !WaHealth::threadBlocked($h1));
check('H ... and a free message may go to them now', WaHealth::freeHold($h1) === '');
$h2 = $num('02');
$block($h2, $now - 13 * 3600);
check('H the hold still ends by itself after wa_thread_block_hours', !WaHealth::threadBlocked($h2));
$h3 = $num('03');
$block($h3, $now - 600);
check('H (held before "Meta fixed")', WaHealth::threadBlocked($h3));
WaHealth::markFixed();
check('H "Meta fixed" still clears every number hold', !WaHealth::threadBlocked($h3));
Database::run("DELETE FROM kv_store WHERE kscope = 'wa_health' AND kkey = 'fixed_at'");

/* ---------------- F ---------------- */
echo "\n-- F. freeHold: no free message outside the 24 h window --\n";
$f1 = $num('11');
$hold = WaHealth::freeHold($f1);
check('F a number that never wrote: a free message is held, and the text says what it needs',
    str_contains($hold, '24 h window is closed') && str_contains($hold, 'approved template or the person writing first'), $hold);
check('F the held text carries "(held 131070)": parkCode reads it, codeIn does not (no self-renewing hold)',
    WaHealth::heldCodeIn($hold) === 131070 && WaHealth::parkCode($hold) === 131070 && WaHealth::codeIn($hold) === 0);
$seen($f1, $now - 25 * 3600);
check('F last wrote 25 h ago -> still held', WaHealth::freeHold($f1) !== '');
$seen($f1, $now - 3600);
check('F wrote an hour ago -> a free message may go', WaHealth::freeHold($f1) === '');
$f2 = $num('12');
tset('wa_free_window_guard_on', false);
check('F switch wa_free_window_guard_on off -> not held by the window (the old behaviour)', WaHealth::freeHold($f2) === '');
WaHealth::noteFailure($f2, 131070);
check('F ... a number that answered 131070 is still held with the switch off', str_contains(WaHealth::freeHold($f2), '(held 131070)'));
tset('wa_free_window_guard_on', true);
tset('wa_meta_health_on', false);
check('F wa_meta_health_on off -> nothing is held', WaHealth::freeHold($num('13')) === '');
tset('wa_meta_health_on', true);
check('F the health card no longer blames "another app": 131070 is explained as the closed window',
    str_contains(WaHealth::hint(131070), '24 h window') && !str_contains(WaHealth::hint(131070), 'another app owns'));

/* ---------------- N ---------------- */
echo "\n-- N. Notify::whatsapp on the Meta number --\n";
$lastLog = static fn(string $to): array => Database::fetch("SELECT * FROM message_logs WHERE to_number = :t ORDER BY id DESC LIMIT 1", ['t' => $to]) ?? [];
$n1 = $num('21');
$CALLS = [];
$r = Notify::whatsapp($n1, 'wad1 free outside the window', null, 'IN', [], null, ['purpose' => 'office_report']);
$row = $lastLog($n1);
check('N a free message to a number outside the window: NO call to Meta', $CALLS === [] && $r !== true, json_encode($CALLS));
check('N ... the log row is failed with the held reason and the click-to-chat note',
    ($row['status'] ?? '') === 'failed' && str_contains((string) ($row['error'] ?? ''), '(held 131070)') && str_contains((string) ($row['error'] ?? ''), '24 h window is closed'),
    (string) ($row['error'] ?? ''));
check('N ... and our own held row does not put the number on the 12 h hold', !WaHealth::threadBlocked($n1));
$seen($n1, time() - 120);
$CALLS = [];
$r = Notify::whatsapp($n1, 'wad1 free inside the window', null, 'IN', [], null, ['purpose' => 'office_report']);
$row = $lastLog($n1);
check('N the same number after it wrote: the free message goes (one text call, row sent)',
    $r === true && count($CALLS) === 1 && $CALLS[0]['type'] === 'text' && ($row['status'] ?? '') === 'sent', json_encode([$r, $CALLS]));

$n2 = $num('22');
$CALLS = [];
$NEXT  = [$refuse(404, 132001, 'template name (wad1_test_tpl) does not exist in en')];
$r = Notify::whatsapp($n2, 'wad1 template outside the window', null, 'IN', ['1' => 'A', '2' => 'B'], null,
    ['purpose' => 'booking_received', 'template_name' => 'wad1_test_tpl', 'template_lang' => 'en']);
$row = $lastLog($n2);
check('N a template refused 132001 OUTSIDE the window: one call (the template), no doomed free copy',
    $r !== true && count($CALLS) === 1 && $CALLS[0]['type'] === 'template', json_encode($CALLS));
check('N ... the row keeps the template\'s own error (132001), not a second 131070',
    str_contains((string) ($row['error'] ?? ''), '132001') && !str_contains((string) ($row['error'] ?? ''), '(code 131070)'), (string) ($row['error'] ?? ''));
check('N ... and the number is not held', !WaHealth::threadBlocked($n2));
$n3 = $num('23');
$seen($n3, time() - 120);
Database::run("DELETE FROM kv_store WHERE kscope = 'wa_tpl_meta' AND kkey = 'refused.wad1_test_tpl'");
$CALLS = [];
$NEXT  = [];
$r = Notify::whatsapp($n3, 'wad1 template inside the window', null, 'IN', ['1' => 'A', '2' => 'B'], null,
    ['purpose' => 'booking_received', 'template_name' => 'wad1_test_tpl', 'template_lang' => 'en']);
check('N INSIDE the window the same message goes free at once (one text call, no template needed)',
    $r === true && count($CALLS) === 1 && $CALLS[0]['type'] === 'text', json_encode([$r, array_column($CALLS, 'type')]));

/* ---------------- T ---------------- */
echo "\n-- T. trip reminders: honest record, one retry when it can arrive --\n";
$route = Database::fetch("SELECT r.id, r.dep_time FROM routes r JOIN schedules s ON s.route_id = r.id WHERE s.status = 'scheduled' ORDER BY r.id LIMIT 1");
if ($route === null) {
    check('T a scheduled route exists in the test database', false);
} else {
    $routeKeep = $route;
    $pickTs = time() + 100 * 60;                       // pickup in 100 minutes -> the 2-hour reminder band
    $sched = Database::fetch("SELECT id FROM schedules WHERE route_id = :r AND status = 'scheduled' ORDER BY id LIMIT 1", ['r' => (int) $route['id']]);
    $sid = (int) ($sched['id'] ?? 0);
    $mk = static function (string $suffix, string $phone10) use ($PNR, $sid, $pickTs): int {
        $bid = Database::insert('bookings', ['pnr' => $PNR . $suffix, 'contact_phone' => $phone10, 'contact_email' => '',
            'status' => 'confirmed', 'total_amount' => 1800.00, 'confirmed_at' => date('Y-m-d H:i:s')]);
        $leg = Database::insert('booking_legs', ['booking_id' => $bid, 'schedule_id' => $sid, 'leg_type' => 'outbound',
            'travel_date' => date('Y-m-d', $pickTs), 'boarding_time' => date('H:i:s', $pickTs), 'seat_count' => 1, 'fare_per_seat' => 1800.00, 'leg_total' => 1800.00]);
        Database::insert('booking_passengers', ['booking_id' => $bid, 'leg_id' => $leg, 'seat_no' => 'L' . (40 + (int) substr($phone10, -1)), 'full_name' => 'Wad One',
            'passenger_ref' => generatePassengerRef()]);
        return $bid;
    };
    $ev = static fn(int $bid): array => Database::fetch("SELECT * FROM trip_events WHERE booking_id = :b AND `event` = 'reminder_2h'", ['b' => $bid]) ?? [];
    $dueRow = static function (int $bid) use ($sid, $pickTs): array {
        $b = Database::fetch('SELECT * FROM bookings WHERE id = :b', ['b' => $bid]) ?? [];
        $r = Database::fetch('SELECT r.from_city, r.to_city, r.dep_time, r.id AS route_id FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :s', ['s' => $sid]) ?? [];
        return ['booking_id' => $bid, 'pnr' => $b['pnr'], 'contact_phone' => $b['contact_phone'], 'contact_email' => '', 'id_type' => (string) ($b['id_type'] ?? ''),
                'schedule_id' => $sid, 'travel_date' => date('Y-m-d', $pickTs), 'boarding_stop' => '', 'boarding_time' => date('H:i:s', $pickTs),
                'from_city' => $r['from_city'], 'to_city' => $r['to_city'], 'dep_time' => $r['dep_time'], 'route_dep_time' => $r['dep_time'],
                'slot' => 1, 'route_id' => (int) $r['route_id'], 'seats' => 'L41', 'coach_type' => 'sleeper', 'booking_mode' => 'sharing',
                'pickup_ts' => $pickTs, 'mins_to_go' => 100];
    };
    tset('trip_reminders_enabled', true);
    tset('reminder_2h_enabled', true);
    tset('reminder_retry_on', true);

    /* T1: accepted, then failed by webhook */
    $p1 = '9000447131'; $t1 = '91' . $p1;
    $b1 = $mk('A', $p1);
    Database::insert('trip_events', ['booking_id' => $b1, 'schedule_id' => $sid, 'event' => 'reminder_2h', 'channels' => 'wa', 'ok' => 1, 'detail' => 'Sent via wa']);
    $ml = Database::insert('message_logs', ['booking_id' => $b1, 'channel' => 'whatsapp', 'provider' => 'cloud_api', 'purpose' => 'reminder_2h',
        'to_number' => $t1, 'status' => 'sent', 'body' => 'wad1 reminder', 'provider_ref' => 'wamid.WAD1.ASYNC']);
    wh_status(['id' => 'wamid.WAD1.ASYNC', 'status' => 'failed', 'recipient_id' => $t1, 'timestamp' => (string) time(),
               'errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]);
    $e1 = $ev($b1);
    check('T Meta accepted a reminder and then reported it failed (webhook): trip_events no longer says "Sent via wa"',
        (int) ($e1['ok'] ?? 1) === 0 && str_contains((string) ($e1['detail'] ?? ''), 'code 131026') && (string) ($e1['channels'] ?? 'x') === '', json_encode($e1));
    check('T ... and the message_logs row is failed with the code', (string) Database::scalar('SELECT status FROM message_logs WHERE id = :i', ['i' => $ml], '') === 'failed');
    $b1b = $mk('B', '9000447132');
    Database::insert('trip_events', ['booking_id' => $b1b, 'schedule_id' => $sid, 'event' => 'reminder_2h', 'channels' => 'wa,push', 'ok' => 1, 'detail' => 'Sent via wa + push']);
    check('T a reminder that also went by push keeps ok = 1 when only its WhatsApp failed', !TripNotify::noteAsyncFailure($b1b, 'reminder_2h', 131026) && (int) ($ev($b1b)['ok'] ?? 0) === 1);
    check('T a purpose that is not a trip event is ignored', !TripNotify::noteAsyncFailure($b1, 'ticket', 131026));

    /* T2: a missed reminder is retried once, only when it can arrive */
    $p2 = '9000447133'; $t2 = '91' . $p2;
    $b2 = $mk('C', $p2);
    Database::insert('trip_events', ['booking_id' => $b2, 'schedule_id' => $sid, 'event' => 'reminder_2h', 'channels' => '', 'ok' => 0,
        'detail' => 'No channel delivered it', 'created_at' => date('Y-m-d H:i:s', time() - 1800)]);
    $CALLS = [];
    $rt = TripNotify::retryMissed([$dueRow($b2)]);
    check('T a missed reminder is NOT retried while nothing changed (window still closed, Meta not fixed) - no call',
        $rt === ['tried' => 0, 'sent' => 0] && $CALLS === [] && !str_starts_with((string) ($ev($b2)['detail'] ?? ''), TripNotify::RETRY_MARK), json_encode($rt));
    $seen($t2, time() - 300);                          // the passenger wrote 5 minutes ago, after the failed try
    $CALLS = [];
    $rt = TripNotify::retryMissed([$dueRow($b2)]);
    $e2 = $ev($b2);
    check('T the passenger wrote since -> ONE retry, as a free message, and it is recorded as sent',
        $rt === ['tried' => 1, 'sent' => 1] && count($CALLS) === 1 && $CALLS[0]['to'] === $t2 && $CALLS[0]['type'] === 'text'
        && (int) ($e2['ok'] ?? 0) === 1 && str_starts_with((string) ($e2['detail'] ?? ''), TripNotify::RETRY_MARK), json_encode([$rt, array_column($CALLS, 'type'), $e2]));
    $CALLS = [];
    $rt = TripNotify::retryMissed([$dueRow($b2)]);
    check('T a reminder that was sent is never sent again', $rt['tried'] === 0 && $CALLS === []);

    $p3 = '9000447134'; $t3 = '91' . $p3;
    $b3 = $mk('D', $p3);
    Database::insert('trip_events', ['booking_id' => $b3, 'schedule_id' => $sid, 'event' => 'reminder_2h', 'channels' => '', 'ok' => 0,
        'detail' => 'No channel delivered it', 'created_at' => date('Y-m-d H:i:s', time() - 1800)]);
    $seen($t3, time() - 300);
    $CALLS = [];
    $NEXT  = [$refuse(400, 131026, 'Message undeliverable'), $refuse(400, 131026, 'Message undeliverable')];   // the free-first try and the driver's own
    $rt = TripNotify::retryMissed([$dueRow($b3)]);
    $NEXT  = [];
    $e3 = $ev($b3);
    check('T a retry that fails again is marked and stays failed', $rt === ['tried' => 1, 'sent' => 0] && (int) ($e3['ok'] ?? 1) === 0 && str_starts_with((string) ($e3['detail'] ?? ''), TripNotify::RETRY_MARK), json_encode([$rt, $e3]));
    $CALLS = [];
    $rt = TripNotify::retryMissed([$dueRow($b3)]);
    check('T ... and is never retried a second time', $rt['tried'] === 0 && $CALLS === []);

    $p4 = '9000447135'; $t4 = '91' . $p4;
    $b4 = $mk('E', $p4);
    Database::insert('trip_events', ['booking_id' => $b4, 'schedule_id' => $sid, 'event' => 'reminder_2h', 'channels' => '', 'ok' => 0,
        'detail' => 'No channel delivered it', 'created_at' => date('Y-m-d H:i:s', time() - 1800)]);
    $seen($t4, time() - 300);
    $late = $dueRow($b4); $late['pickup_ts'] = time() + 60;
    $CALLS = [];
    check('T no retry when the pickup is (almost) here - it would not be a reminder any more', TripNotify::retryMissed([$late])['tried'] === 0 && $CALLS === []);
    tset('reminder_retry_on', false);
    check('T switch reminder_retry_on off -> no retry', TripNotify::retryMissed([$dueRow($b4)])['tried'] === 0 && $CALLS === []);
    tset('reminder_retry_on', true);
    tset('reminder_2h_enabled', false);
    check('T the reminder\'s own switch off -> no retry', TripNotify::retryMissed([$dueRow($b4)])['tried'] === 0 && $CALLS === []);
    tset('reminder_2h_enabled', true);

    $p5 = '9000447136'; $t5 = '91' . $p5;
    $b5 = $mk('F', $p5);
    Database::insert('trip_events', ['booking_id' => $b5, 'schedule_id' => $sid, 'event' => 'reminder_2h', 'channels' => '', 'ok' => 0,
        'detail' => 'No channel delivered it', 'created_at' => date('Y-m-d H:i:s', time() - 1800)]);
    $CALLS = [];
    check('T (window closed, Meta not marked fixed: no retry)', TripNotify::retryMissed([$dueRow($b5)])['tried'] === 0);
    WaHealth::markFixed();
    $rt = TripNotify::retryMissed([$dueRow($b5)]);
    check('T the office pressed "Meta fixed" after the failed try -> the reminder gets its one retry',
        $rt['tried'] === 1 && str_starts_with((string) ($ev($b5)['detail'] ?? ''), TripNotify::RETRY_MARK), json_encode($rt));
    check('T ... with the window still closed and no template that retry made no free call to Meta', array_filter($CALLS, static fn(array $c): bool => $c['type'] !== 'template') === [], json_encode(array_column($CALLS, 'type')));
}

/* ---------------- B ---------------- */
echo "\n-- B. BODY-only template copies (wad1b) --\n";
$tplState = static function (string $name, ?string $status): void {
    Database::run("DELETE FROM kv_store WHERE kscope = 'wa_tpl_meta' AND kkey IN (:a, :b)", ['a' => 'status.' . $name, 'b' => 'refused.' . $name]);
    if ($status !== null) {
        Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('wa_tpl_meta', :k, :v, 'wad1test')",
            ['k' => 'status.' . $name, 'v' => json_encode(['status' => $status, 'category' => 'UTILITY', 'language' => 'en', 'id' => '1', 'at' => time()])]);
    }
};
tset('wa_tpl_meta_on', true);
$defs = WaTplMeta::defs();
$okShape = true; $why = '';
foreach (WaTplMeta::BODY_ONLY as $orig => $copy) {
    $d = $defs[$copy] ?? null;
    if ($d === null || WaTplMeta::validate($copy, $d) !== []) { $okShape = false; $why .= $copy . ': ' . json_encode($d === null ? 'missing' : WaTplMeta::validate($copy, $d)) . ' '; continue; }
    $pl = WaTplMeta::payload($copy, $d);
    if (array_column($pl['components'], 'type') !== ['BODY'] || $pl['category'] !== 'UTILITY' || $pl['language'] !== 'en' || $pl['name'] !== $copy) { $okShape = false; $why .= $copy . ' payload ' . json_encode(array_column($pl['components'], 'type')) . ' '; }
    if (count($pl['components'][0]['example']['body_text'][0] ?? []) !== count($d['vars'])) { $okShape = false; $why .= $copy . ' examples '; }
    if (!str_contains((string) $d['body'], 'S Hari Global')) { $okShape = false; $why .= $copy . ' no company name '; }
}
check('B the three copies are valid and their Meta payload is a BODY and nothing else (no footer, button or header), UTILITY en, the company named in the text', $okShape, $why);
$payEx = (string) (($defs['shg_pay_request_v2']['examples'] ?? [])[3] ?? '');
check('B the pay link example is a real https link to pay.php (no {BASE} left)', preg_match('#^https?://[^\s{}]+/pay\.php\?pnr=SHG-2026-00584$#', $payEx) === 1, $payEx);
check('B the copies keep the variables of their originals (the pay link replaces the button)',
    WaTplMeta::DEFS['shg_trip_reminder_v2']['vars'] === WaTplMeta::DEFS['shg_trip_reminder']['vars']
    && WaTplMeta::DEFS['shg_daily_collection_v2']['vars'] === WaTplMeta::DEFS['shg_daily_collection']['vars']
    && WaTplMeta::DEFS['shg_pay_request_v2']['vars'] === ['amount', 'seat', 'date', 'pay_link']);

foreach ($TPLS as $tn) { $tplState($tn, null); }
foreach (['shg_trip_reminder', 'shg_daily_collection', 'shg_pay_request'] as $tn) { $tplState($tn, 'APPROVED'); }
check('B while the copies are not approved nothing changes: each purpose keeps its original template',
    WaTplMeta::nameFor('reminder_2h') === 'shg_trip_reminder' && WaTplMeta::nameFor('counter_day') === 'shg_daily_collection' && WaTplMeta::nameFor('pay') === 'shg_pay_request');
$tplState('shg_trip_reminder_v2', 'PENDING');
check('B a copy that is still PENDING is not used', WaTplMeta::nameFor('reminder_12h') === 'shg_trip_reminder');
foreach (WaTplMeta::BODY_ONLY as $copy) { $tplState($copy, 'APPROVED'); }
check('B once Meta approves them the purposes use the BODY-only copies',
    WaTplMeta::nameFor('reminder_24h') === 'shg_trip_reminder_v2' && WaTplMeta::nameFor('reminder_2h') === 'shg_trip_reminder_v2'
    && WaTplMeta::nameFor('counter_day') === 'shg_daily_collection_v2' && WaTplMeta::nameFor('counter_report') === 'shg_daily_collection_v2'
    && WaTplMeta::nameFor('pay') === 'shg_pay_request_v2' && WaTplMeta::nameFor('booking_received') === 'shg_pay_request_v2');
check('B other purposes are untouched (bus_live, ticket)', WaTplMeta::nameFor('departed') === 'shg_bus_live');
$rt = WaTplMeta::forPurpose('reminder_2h', ['name' => 'Ram', 'route' => 'Surat to Rupaidiha', 'date' => '2 Dec 2026', 'time' => '1:00 PM', 'boarding' => 'Kamrej']);
check('B reminder -> shg_trip_reminder_v2 with its 5 values, no header, no button',
    ($rt['name'] ?? '') === 'shg_trip_reminder_v2' && ($rt['vars'] ?? []) === ['Ram', 'Surat to Rupaidiha', '2 Dec 2026', '1:00 PM', 'Kamrej'] && $rt['header'] === [] && $rt['buttons'] === [], json_encode($rt));
$pt = WaTplMeta::forPurpose('pay', ['amount' => '₹2,200', 'seat' => 'L3', 'date' => '2 Dec 2026', 'pnr' => 'SHG-2026-00975']);
check('B pay request -> shg_pay_request_v2: the pay link for that PNR is the 4th value, no button',
    ($pt['name'] ?? '') === 'shg_pay_request_v2' && count($pt['vars'] ?? []) === 4 && str_ends_with((string) $pt['vars'][3], '/pay.php?pnr=SHG-2026-00975')
    && str_starts_with((string) $pt['vars'][3], 'http') && $pt['buttons'] === [], json_encode($pt));
check('B a pay request with no PNR cannot go on that template (no invented link)', WaTplMeta::forPurpose('pay', ['amount' => '₹2,200', 'seat' => 'L3', 'date' => '2 Dec 2026']) === null);
$ct = WaTplMeta::forPurpose('counter_day', ['date' => '1 Dec 2026', 'counter' => 'All counters', 'tickets' => '6', 'passengers' => '7', 'cash' => '₹0', 'online' => '₹13,200', 'total' => '₹13,200']);
check('B day report -> shg_daily_collection_v2 with its 7 values', ($ct['name'] ?? '') === 'shg_daily_collection_v2' && count($ct['vars'] ?? []) === 7, json_encode($ct));
WaTplMeta::noteRefused('shg_trip_reminder_v2', 132001);
check('B a copy Meta has just refused steps back to the original for a few hours', WaTplMeta::nameFor('reminder_2h') === 'shg_trip_reminder');
foreach ($TPLS as $tn) { $tplState($tn, null); }

/* ---------------- S ---------------- */
echo "\n-- S. source wiring --\n";
$ROOT = dirname(__DIR__);
$nSrc = (string) file_get_contents($ROOT . '/includes/notify.php');
$wSrc = (string) file_get_contents($ROOT . '/whatsapp/webhook.php');
$tSrc = (string) file_get_contents($ROOT . '/includes/tripnotify.php');
check('S Notify asks WaHealth::freeHold before a free message and before the free copy of a refused template', substr_count($nSrc, 'WaHealth::freeHold($number)') === 2);
check('S the webhook tells TripNotify about a failed trip message', str_contains($wSrc, 'TripNotify::noteAsyncFailure('));
check('S runReminders runs the retry', str_contains($tSrc, 'self::retryMissed($due)'));

$cleanup();
echo "\n  {$PASS} passed, {$FAIL} failed\n\n";
exit($FAIL > 0 ? 1 : 0);
