<?php
/**
 * =====================================================================
 *  wc1-voice-test.php — "बोल्ने सहायक" voice reminders (wc1 B3, 2 Dec 2026).
 *
 *  Local shari_test database: throwaway bookings (PNR VRT-…) with claim rows
 *  in trip_events / journey_notices / eta_alert_steps / pickup_call_marks /
 *  kv_store, deleted before and after; settings put back. JS rules (Nepali
 *  numbers / times, quiet hours, voice pick, gesture, mute, phrase table) run
 *  in node (tests/wc1-voice-harness.js). Optional HTTP checks on :8997 when
 *  the --http flag is given (a php -S on that port must be running).
 *
 *     php -c .claude/php-dev.ini tests/wc1-voice-test.php [--http]
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/voicefeed.php';
require_once INCLUDE_PATH . '/alertbus.php';

set_exception_handler(static function (Throwable $e): void {
    echo "\n  UNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n\nFAILED: 1 (uncaught)\n";
    exit(1);
});
ob_start();
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
register_shutdown_function(static function (): void { while (ob_get_level() > 0) { ob_end_flush(); } });

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }
function setS(string $k, mixed $v, string $type = 'bool'): void { Settings::set($k, $v, $type, 'voice', true); Settings::flush(); }

$ROOT = dirname(__DIR__);
$HTTP = in_array('--http', $argv, true);
$KEYS = ['voice_remind_on', 'voice_remind_customer_on', 'voice_remind_staff_on', 'voice_quiet_from', 'voice_quiet_to', 'voice_rate'];
$saved = [];
foreach ($KEYS as $k) {
    $saved[$k] = Database::fetch('SELECT svalue, is_public FROM settings WHERE skey = :k', ['k' => $k]);
}
$cleanup = static function (): void {
    $ids = array_map(static fn(array $r): int => (int) $r['id'], Database::fetchAll("SELECT id FROM bookings WHERE pnr LIKE 'VRT-%'"));
    if ($ids !== []) {
        $in = implode(',', $ids);
        foreach (['trip_events', 'journey_notices', 'eta_alert_steps', 'pickup_call_marks', 'payment_screenshots', 'payments', 'booking_legs'] as $t) {
            Database::run("DELETE FROM $t WHERE booking_id IN ($in)");
        }
        foreach ($ids as $i) {
            Database::run("DELETE FROM kv_store WHERE kscope = 'wa_pay_nudge' AND kkey = :k", ['k' => (string) $i]);
        }
        Database::run("DELETE FROM bookings WHERE id IN ($in)");
    }
    Database::run("DELETE FROM trip_announcements WHERE text = 'VRT announcement'");
    Database::run("DELETE FROM rate_limits WHERE bucket IN ('reminders', 'track_page')");
};

try {
    $cleanup();

    section('migration');
    $rows = [];
    foreach (Database::fetchAll("SELECT skey, svalue, is_public FROM settings WHERE skey LIKE 'voice\\_%'") as $r) {
        $rows[$r['skey']] = $r;
    }
    check('migration rows exist (6)', count(array_intersect_key($rows, array_flip($KEYS))) === 6, implode(',', array_keys($rows)));
    $sql = (string) file_get_contents($ROOT . '/database/upgrade-2026-12-02-voice-remind.sql');
    check('migration ships every switch OFF and is INSERT IGNORE only', str_contains($sql, "('voice_remind_on',          '0'") && str_contains($sql, "('voice_remind_customer_on', '0'")
        && str_contains($sql, "('voice_remind_staff_on',    '0'") && !preg_match('/\b(UPDATE|DELETE|DROP|ALTER)\b/', $sql));
    check('customer keys public, staff switch private', (int) ($rows['voice_remind_customer_on']['is_public'] ?? 0) === 1 && (int) ($rows['voice_remind_staff_on']['is_public'] ?? 1) === 0
        && (int) ($rows['voice_quiet_from']['is_public'] ?? 0) === 1);

    section('switch off');
    setS('voice_remind_on', false); setS('voice_remind_customer_on', false); Settings::set('voice_remind_staff_on', false, 'bool', 'voice', false); Settings::flush();
    check('off: VoiceFeed::on / customerOn / staffOn all false', !VoiceFeed::on() && !VoiceFeed::customerOn() && !VoiceFeed::staffOn());
    check('off: staff script tag is empty (panel byte-for-byte as before)', VoiceFeed::staffScriptTag() === '');

    section('seed');
    $sid = (int) Database::scalar("SELECT id FROM schedules ORDER BY id DESC LIMIT 1", [], 0);
    check('a schedule to hang the legs on', $sid > 0);
    $mk = static function (string $pnr, string $phone, string $status, string $legDate, ?string $exp = null) use ($sid): int {
        $id = Database::insert('bookings', [
            'pnr' => $pnr, 'status' => $status, 'contact_phone' => $phone, 'total_amount' => 4321, 'currency' => 'INR', 'source' => 'web',
            'contact_email' => 'vrt-secret@example.com', 'emergency_name' => 'VRT Secret Name', 'expires_at' => $exp,
            'confirmed_at' => $status === 'confirmed' ? date('Y-m-d H:i:s') : null,
        ]);
        Database::insert('booking_legs', ['booking_id' => $id, 'schedule_id' => $sid, 'leg_type' => 'outbound', 'travel_date' => $legDate,
            'boarding_stop' => 'Surat @ 07:30', 'drop_stop' => 'Kathmandu', 'boarding_time' => '07:30:00', 'fare_per_seat' => 4321, 'seat_count' => 1, 'leg_total' => 4321]);
        return $id;
    };
    $tomorrow = date('Y-m-d', time() + 86400);
    $A = $mk('VRT-A0001', '9811100001', 'confirmed', $tomorrow);
    $B = $mk('VRT-B0002', '9811100002', 'confirmed', $tomorrow);            // somebody else's
    $P = $mk('VRT-P0003', '9811100001', 'pending', $tomorrow, date('Y-m-d H:i:s', time() + 1500));
    $now = time();
    Database::insert('trip_events', ['booking_id' => $A, 'schedule_id' => $sid, 'event' => 'reminder_2h', 'channels' => 'wa', 'ok' => 1]);
    Database::run("INSERT INTO trip_events (booking_id, schedule_id, event, channels, ok, created_at) VALUES (:b, :s, 'reminder_12h', 'wa', 1, NOW() - INTERVAL 5 HOUR)", ['b' => $A, 's' => $sid]);
    Database::insert('trip_events', ['booking_id' => $B, 'schedule_id' => $sid, 'event' => 'reminder_2h', 'channels' => 'wa', 'ok' => 1]);
    $jt = date('Y-m-d H:i:s', $now - 120);
    Database::insert('journey_notices', ['booking_id' => $A, 'schedule_id' => $sid, 'event' => 'board_1h', 'ekey' => 'b1h', 'channels' => 'push', 'ok' => 1, 'created_at' => $jt, 'sent_at' => $jt]);
    Database::insert('journey_notices', ['booking_id' => $A, 'schedule_id' => $sid, 'event' => 'late', 'ekey' => 'b2', 'channels' => 'push', 'ok' => 1, 'created_at' => $jt, 'sent_at' => $jt]);
    Database::insert('journey_notices', ['booking_id' => $A, 'schedule_id' => $sid, 'event' => 'halt_on', 'ekey' => 'h9', 'channels' => 'ann', 'ok' => 1, 'created_at' => $jt, 'sent_at' => $jt]);
    $annId = 0;
    try {
        $annId = Database::insert('trip_announcements', ['schedule_id' => $sid, 'kind' => 'food', 'minutes' => 30, 'text' => 'VRT announcement', 'by_type' => 'driver', 'by_id' => 1, 'by_name' => 'VRT Driver Name', 'created_at' => $jt]);
        Database::insert('journey_notices', ['booking_id' => $A, 'schedule_id' => $sid, 'event' => 'ann', 'ekey' => (string) $annId, 'channels' => 'ann', 'ok' => 1, 'created_at' => $jt, 'sent_at' => $jt]);
    } catch (Throwable $e) {
        $annId = 0;
    }
    Database::insert('eta_alert_steps', ['booking_id' => $A, 'schedule_id' => $sid, 'step_min' => 5, 'stop_name' => 'Surat', 'eta_min' => 5, 'dist_km' => 2.0, 'pushed' => 1, 'ok' => 1, 'sent_at' => date('Y-m-d H:i:s', $now - 60)]);
    Database::insert('pickup_call_marks', ['task_id' => 999901, 'booking_id' => $A, 'pax_notified_at' => date('Y-m-d H:i:s', $now - 300)]);
    Database::run("INSERT IGNORE INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('wa_pay_nudge', :k, :v, 'vrt')", ['k' => (string) $P, 'v' => (string) ($now - 240)]);

    section('feed');
    $f = VoiceFeed::feed([$A, $P], $now);
    $byEv = [];
    foreach ($f['items'] as $it) {
        $byEv[$it['ev']] = $it;
    }
    check('lists the claims of the last 3 h: reminder_2h, board_1h, late, bus_near_5, pickup_call, pay_due', isset($byEv['reminder_2h'], $byEv['jn_board_1h'], $byEv['jn_late'], $byEv['bus_near_5'], $byEv['pickup_call'], $byEv['pay_due']),
        implode(',', array_keys($byEv)));
    check('an event older than 3 h (reminder_12h at -5 h) is left out', !isset($byEv['reminder_12h']));
    check('a notice "said by announcement" is left out; the announcement itself is listed', !isset($byEv['jn_halt_on']) && ($annId === 0 || (isset($byEv['jn_ann_food']) && $byEv['jn_ann_food']['v']['text'] === 'VRT announcement')));
    check('urgent flags: board_1h, bus_near_5, pickup_call yes; reminder_2h, late, pay_due no',
        $byEv['jn_board_1h']['urgent'] && $byEv['bus_near_5']['urgent'] && $byEv['pickup_call']['urgent'] && !$byEv['reminder_2h']['urgent'] && !$byEv['jn_late']['urgent'] && !$byEv['pay_due']['urgent']);
    check('ids carry their source prefix (te: jn: es: pc: pay:)', str_starts_with($byEv['reminder_2h']['id'], 'te:') && str_starts_with($byEv['jn_board_1h']['id'], 'jn:')
        && str_starts_with($byEv['bus_near_5']['id'], 'es:') && str_starts_with($byEv['pickup_call']['id'], 'pc:') && $byEv['pay_due']['id'] === 'pay:' . $P);
    check('vars: stop "Surat", pickup 07:30 (Boarding::pickupTs day), minutes ahead, late bucket 60 min, bus_near 4 min left', ($byEv['reminder_2h']['v']['stop'] ?? '') !== '' && ($byEv['reminder_2h']['v']['t'] ?? '') === '07:30'
        && ($byEv['reminder_2h']['v']['d'] ?? -1) >= 1 && ($byEv['reminder_2h']['v']['min'] ?? 0) > 0 && ($byEv['jn_late']['v']['late'] ?? 0) === 60 && ($byEv['bus_near_5']['v']['min'] ?? 0) === 4, json_encode($byEv['reminder_2h']['v']));
    check('pay_due says the hold\'s end time, never an amount', ($byEv['pay_due']['v']['t'] ?? '') === date('H:i', $now + 1500) && !array_key_exists('amount', $byEv['pay_due']['v']));
    check('pnr4 = last 4 characters only', $byEv['reminder_2h']['pnr4'] === '0001');
    $json = (string) json_encode($f, JSON_UNESCAPED_UNICODE);
    check('no name, phone, email, amount or whole PNR in the feed', !str_contains($json, '9811100001') && !str_contains($json, 'VRT Secret') && !str_contains($json, 'vrt-secret')
        && !str_contains($json, '4321') && !str_contains($json, 'VRT-A0001') && !str_contains($json, 'VRT Driver'));
    check('newest first, max 20', count($f['items']) <= 20 && $f['items'][0]['age'] <= end($f['items'])['age']);
    check('poll hint 90 s while a pickup is within 26 h', $f['poll'] === 90);
    check('somebody else\'s booking never appears', !str_contains($json, '"pnr4":"0002"'));
    check('no bookings -> empty, poll 0', VoiceFeed::feed([], $now) === ['items' => [], 'poll' => 0]);

    /* review fix 2 Dec: proof sent after the nudge claimed the hold -> "payment due" is never said */
    $hasPay = static function () use ($A, $P, $now): bool {
        foreach (VoiceFeed::feed([$A, $P], $now)['items'] as $it) {
            if ($it['ev'] === 'pay_due') {
                return true;
            }
        }
        return false;
    };
    $payId = (int) Database::insert('payments', ['booking_id' => $P, 'payment_ref' => 'VRT-PAY-1', 'method' => 'upi', 'mode' => 'utr', 'amount' => 0, 'utr_number' => 'VRT123456789', 'status' => 'pending']);
    check('FIX: a UTR on a still-pending hold -> no pay_due', !$hasPay());
    Database::run('UPDATE payments SET utr_number = NULL, mode = :m WHERE id = :i', ['m' => 'screenshot', 'i' => $payId]);
    check('control: a payments row with no UTR and no screenshot -> pay_due still listed', $hasPay());
    Database::insert('payment_screenshots', ['payment_id' => $payId, 'booking_id' => $P, 'file_path' => 'vrt/none.jpg', 'mime_type' => 'image/jpeg']);
    check('FIX: a payment screenshot on a still-pending hold -> no pay_due', !$hasPay());
    Database::run('DELETE FROM payment_screenshots WHERE booking_id = :b', ['b' => $P]);
    Database::run('DELETE FROM payments WHERE booking_id = :b', ['b' => $P]);
    Database::run('UPDATE bookings SET is_cod = 1 WHERE id = :b', ['b' => $P]);
    check('FIX: a cash-on-boarding (COD) hold -> no pay_due', !$hasPay());
    Database::run('UPDATE bookings SET is_cod = 0 WHERE id = :b', ['b' => $P]);
    check('control: proof removed again -> pay_due back', $hasPay());

    section('who may read');
    $_SESSION = [];
    check('anonymous session -> no bookings', VoiceFeed::sessionBookingIds() === []);
    $_SESSION[Auth::OWN_PNRS_KEY] = ['VRT-A0001'];
    $own = VoiceFeed::sessionBookingIds();
    check('own PNR of this browser session -> only that booking', $own === [] || $own === [$A], json_encode($own));
    $_SESSION = [];
    check('track key opens ONE booking', VoiceFeed::keyedBookingIds('VRT-A0001', Ticket::trackToken('VRT-A0001')) === [$A]);
    check('a wrong key opens nothing', VoiceFeed::keyedBookingIds('VRT-A0001', 'wrong') === [] && VoiceFeed::keyedBookingIds('VRT-A0001', Ticket::trackToken('VRT-B0002')) === []);
    check('an empty PNR opens nothing', VoiceFeed::keyedBookingIds('', 'x') === []);

    section('config + staff tag');
    setS('voice_quiet_from', '9:99', 'string'); setS('voice_rate', 5, 'float');
    $c = VoiceFeed::config();
    check('a bad quiet time / rate falls back to 21:30 / 0.9', $c['qf'] === '21:30' && $c['rate'] === 0.9);
    setS('voice_quiet_from', '21:30', 'string'); setS('voice_rate', 0.9, 'float');
    if (!function_exists('admin_asset_url')) {
        function admin_asset_url(string $rel): string { return '/' . ltrim($rel, '/') . '?v=1'; }
    }
    setS('voice_remind_on', true); Settings::set('voice_remind_staff_on', true, 'bool', 'voice', false); Settings::flush();
    $tag = VoiceFeed::staffScriptTag();
    check('staff on: one script tag for admin-voice.js with the core URL in data-cfg', str_contains($tag, 'admin-voice.js') && str_contains($tag, '38-voice.js') && substr_count($tag, '<script') === 1, $tag);
    Settings::set('voice_remind_staff_on', false, 'bool', 'voice', false); Settings::flush();
    check('staff switch off again: no tag', VoiceFeed::staffScriptTag() === '');

    section('staff ring push (VR3)');
    $row = ['id' => 777001, 'event' => 'driver_sos', 'title' => 'SOS', 'body' => 'b', 'link' => '', 'icon' => '', 'created_at' => date('Y-m-d H:i:s'), 'pnr' => 'SHG-26-4207', 'booking_id' => 0, 'src_key' => 'x'];
    $pl = AlertBus::pushPayload($row, 1);
    check('ring push carries event / loud / pnr4 (and keeps the old keys)', ($pl['event'] ?? '') === 'driver_sos' && ($pl['loud'] ?? 0) === 1 && ($pl['pnr4'] ?? '') === '4207'
        && ($pl['ring'] ?? 0) === 1 && isset($pl['ackToken'], $pl['alertId'], $pl['actions']));
    $pm = AlertBus::pushPayload($row, 1, 3);
    check('a merged ring says event "many", no pnr', ($pm['event'] ?? '') === 'many' && ($pm['pnr4'] ?? 'x') === '');

    section('files');
    $sw = (string) file_get_contents($ROOT . '/sw.js');
    check('sw.js: push hands every payload to open windows (shg-push), tap path keeps shg-open + url', str_contains($sw, "type: 'shg-push'") && str_contains($sw, "type: 'shg-open', url: url")
        && str_contains($sw, "caches.open('shg-voice-tap-v1')"));
    $nodeOk = trim((string) @shell_exec('node --check ' . escapeshellarg($ROOT . '/sw.js') . ' 2>&1 && echo OK'));
    check('sw.js still parses', str_ends_with($nodeOk, 'OK'), $nodeOk);
    $guard = (string) file_get_contents($ROOT . '/admin/_guard.php');
    check('_guard.php prints the staff voice tag once', substr_count($guard, 'VoiceFeed::staffScriptTag()') === 1);
    $tpl = (string) file_get_contents($ROOT . '/app.template.html');
    check('app.template.html still loads 38 + 39 once each', substr_count($tpl, '/assets/js/38-voice.js') === 1 && substr_count($tpl, '/assets/js/39-voice-remind.js') === 1);
    $js = (string) file_get_contents($ROOT . '/assets/js/39-voice-remind.js') . file_get_contents($ROOT . '/assets/js/admin-voice.js');
    check('JS never calls alert-ack or pay; the only request is /api/reminders.php', !str_contains($js, 'alert-ack') && !str_contains($js, 'pay.php')
        && substr_count($js, 'fetch(') === 1 && str_contains($js, "'/api/reminders.php'"));
    check('customer JS: no optional chaining / arrow functions (cheap phones)', !preg_match('/\?\.|=>/', (string) file_get_contents($ROOT . '/assets/js/38-voice.js') . $js));

    section('JS rules (node)');
    $raw = (string) @shell_exec('node ' . escapeshellarg($ROOT . '/tests/wc1-voice-harness.js') . ' ' . escapeshellarg($ROOT . '/assets/js/38-voice.js') . ' ' . escapeshellarg($ROOT . '/assets/js/39-voice-remind.js') . ' 2>&1');
    $o = json_decode(trim($raw), true);
    if (!is_array($o) || isset($o['error'])) {
        check('harness runs', false, mb_substr($raw, 0, 600));
    } else {
        check('switch off: SHGVoice is not defined', $o['offDefined'] === 'undefined');
        check('Nepali numbers 0-99 are 100 different words; 21/45/79/99 right', $o['neUnique'] === 100 && $o['n']['21'] === 'एक्काइस' && $o['n']['45'] === 'पैँतालीस' && $o['n']['79'] === 'उनासी' && $o['n']['99'] === 'उनान्सय');
        check('Hindi numbers 0-99 distinct; 21 = इक्कीस', $o['hiUnique'] === 100 && $o['n']['hi21'] === 'इक्कीस');
        check('hundreds / thousands: दुई सय पचास, एक हजार पाँच सय', $o['n']['250'] === 'दुई सय पचास' && $o['n']['1500'] === 'एक हजार पाँच सय');
        check('times: बिहान साढे सात बजे / राति साढे नौ बजे / साँझ पौने आठ बजे / दिउँसो डेढ बजे', $o['t']['a'] === 'बिहान साढे सात बजे' && $o['t']['b'] === 'राति साढे नौ बजे'
            && $o['t']['e'] === 'साँझ पौने आठ बजे' && $o['t']['d'] === 'दिउँसो डेढ बजे' && $o['t']['c'] === 'बिहान सात बजे' && $o['t']['g'] === 'दिउँसो अढाई बजे', json_encode($o['t'], JSON_UNESCAPED_UNICODE));
        check('odd minutes: बिहान छ बजेर दस मिनेट; Hindi सुबह साढ़े सात बजे', $o['t']['f'] === 'बिहान छ बजेर दस मिनेट' && $o['t']['hi'] === 'सुबह साढ़े सात बजे');
        check('shown on screen: राति ९:३० बजे', $o['t']['shown'] === 'राति ९:३० बजे');
        check('durations: दुई घण्टा / डेढ घण्टा / पन्ध्र मिनेट', $o['dur']['a'] === 'दुई घण्टा' && $o['dur']['b'] === 'डेढ घण्टा' && $o['dur']['c'] === 'पन्ध्र मिनेट');
        check('PNR read digit by digit, last 4 only', $o['pnr'] === 'चार दुई शून्य सात');
        check('push title: emoji and English half dropped', $o['plain'] === 'बस नजिक');
        check('quiet hours 21:30-07:00 (22:00, 06:59 quiet; 12:00, 07:00, 21:29 not)', $o['quiet']['q2200'] && $o['quiet']['q0659'] && $o['quiet']['q2130'] && !$o['quiet']['q1200'] && !$o['quiet']['q0700'] && !$o['quiet']['q2129']);
        check('voice pick: ne-NP first, else hi-IN', $o['pickNe'] === 'Nepali' && $o['pickHiOnly'] === 'Hindi');
        check('no ne/hi voice -> "novoice" (text + chime), nothing spoken', $o['noVoice'] === 'novoice' && $o['noVoiceSpoken'] === 0);
        check('quiet hours: normal line silent, urgent line spoken', $o['quietSay'] === 'quiet' && $o['quietUrgent'] === 'spoke' && $o['quietSpoken'] === ['y']);
        check('spoken with rate 0.9 and the ne-NP voice', $o['spoke'] === 'spoke' && $o['spokeU']['rate'] === 0.9 && $o['spokeU']['voice'] === 'Nepali');
        check('mute 8 h silences even urgent; a "listen" tap (force) still speaks; unmute works', $o['muted'] === 'muted' && $o['forced'] === 'spoke' && $o['unmuted'] === 'spoke');
        check('no tap on the page yet -> "gesture" (caller shows the listen card)', $o['gesture'] === 'gesture');
        check('page in the background -> silent', $o['hidden'] === 'hidden');
        check('track page / panel config via data-cfg', $o['cfgTag'] === ['22:00', 1.1]);
        check('bot: customer switch off -> no listener, nothing exposed', $o['bot39Off']['sw'] === 0 && $o['bot39Off']['lines'] === 'undefined');
        check('bot: customer switch on -> listens to the worker', $o['bot39On']['sw'] === 1);
        check('preview mode (admin page): lines exposed, no listener', $o['previewSw'] === 0);
        $l = $o['l'];
        check('board_1h line: Nepali, एक घण्टामा, + (तालिका अनुसार) on the timetable', str_contains($l['b1h']['say'], 'एक घण्टामा') && str_contains($l['b1h']['say'], 'तालिका अनुसार'));
        check('24 h line: भोलि बिहान साढे सात बजे (spoken) / बिहान ७:३० बजे (shown)', str_contains($l['r24']['say'], 'भोलि बिहान साढे सात बजे') && str_contains($l['r24']['show'], 'बिहान ७:३० बजे'));
        check('pay_due: "भुक्तानी बाँकी", seat held till आज बिहान साढे दस बजे, no amount', str_contains($l['pay']['say'], 'भुक्तानी बाँकी') && str_contains($l['pay']['say'], 'आज बिहान साढे दस बजेसम्म')
            && !preg_match('/\d/', $l['pay']['say']));
        check('a "$&" in a place name is kept literally', $l['dollar']['say'] === 'बस A$&B पुग्यो। धन्यवाद!');
        check('crew announcement read without emoji', $l['ann']['say'] === 'बसबाट सूचना: खाना');
        check('unknown event -> no line (and the caller then says nothing)', $l['unknown'] === null);
        check('no line ever says "paid" / "भुक्तानी भयो"', $o['paidFree'] === true);
        check('every Nepali line has Hindi and English', $o['missingHi'] === [] && $o['missingEn'] === []);
        /* review fix 2 Dec: no title fallback */
        $quiet = static fn($r): bool => is_array($r) && $r['spoken'] === [] && $r['cards'] === 0;
        check('FIX: silent promo push -> nothing said, no card', $quiet($o['pushPromo'] ?? null), json_encode($o['pushPromo'] ?? null, JSON_UNESCAPED_UNICODE));
        check('FIX: a loud promo push (no phrase) -> title never read, no card', $quiet($o['pushPromoLoud'] ?? null), json_encode($o['pushPromoLoud'] ?? null, JSON_UNESCAPED_UNICODE));
        check('FIX: a push without an event (title with an amount) -> nothing said or shown', $quiet($o['pushNoEv'] ?? null), json_encode($o['pushNoEv'] ?? null, JSON_UNESCAPED_UNICODE));
        check('FIX: a silent push stays silent even for a reminder event', $quiet($o['pushSilentReal'] ?? null));
        check('control: a real bus_near_5 push is still spoken (from the phrase, not the title)', is_array($o['pushReal'] ?? null) && count($o['pushReal']['spoken']) === 1
            && str_contains($o['pushReal']['spoken'][0], 'बस') && !str_contains($o['pushReal']['spoken'][0], 'Bus near')
            && substr_count($o['pushReal']['spoken'][0], 'तपाईंको स्टप') === 1, json_encode($o['pushReal'] ?? null, JSON_UNESCAPED_UNICODE));
        check('FIX: a tapped promo notification -> no Listen card', $quiet($o['tapPromo'] ?? null), json_encode($o['tapPromo'] ?? null, JSON_UNESCAPED_UNICODE));
        check('control: a tapped pay_due reminder still offers the Listen card', ($o['tapReal']['cards'] ?? 0) === 1);
        $botSrc = (string) file_get_contents($ROOT . '/assets/js/39-voice-remind.js');
        check('FIX: 39-voice-remind.js no longer builds a line from the push title', !str_contains($botSrc, 'V.plain(d.title)'));
        check('FIX: sw.js passes the silent flag to the open windows', str_contains((string) file_get_contents($ROOT . '/sw.js'), "silent: data.silent === true"));
    }

    section('HTTP (optional)');
    if ($HTTP) {
        $get = static function (string $path): array {
            $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]);
            $body = (string) @file_get_contents('http://127.0.0.1:8997' . $path, false, $ctx);
            return [$body, $http_response_header ?? []];
        };
        Database::run("DELETE FROM rate_limits WHERE bucket IN ('reminders', 'track_page')");
        setS('voice_remind_on', false); setS('voice_remind_customer_on', false);
        [$b0] = $get('/api/reminders.php');
        $j0 = json_decode($b0, true);
        check('HTTP off: {on:false, items:[]}', ($j0['data']['on'] ?? null) === false && ($j0['data']['items'] ?? null) === [], mb_substr($b0, 0, 200));
        $tok = Ticket::trackToken('VRT-A0001');
        [$t0] = $get('/track.php?pnr=VRT-A0001&k=' . rawurlencode($tok));
        check('HTTP off: track page has no voice scripts', $t0 !== '' && !str_contains($t0, '38-voice.js') && !str_contains($t0, '39-voice-remind.js'), (string) strlen($t0));
        setS('voice_remind_on', true);
        [$b1] = $get('/api/reminders.php');
        $j1 = json_decode($b1, true);
        check('HTTP on, no session: on:true, empty', ($j1['data']['on'] ?? null) === true && ($j1['data']['items'] ?? null) === [], mb_substr($b1, 0, 200));
        [$b2] = $get('/api/reminders.php?pnr=VRT-A0001&k=' . rawurlencode($tok));
        $j2 = json_decode($b2, true);
        $evs = array_column($j2['data']['items'] ?? [], 'ev');
        check('HTTP keyed: the ticket\'s own reminders', in_array('reminder_2h', $evs, true) && in_array('jn_board_1h', $evs, true) && !str_contains($b2, '9811100001'), implode(',', $evs));
        [$b3] = $get('/api/reminders.php?pnr=VRT-A0001&k=nope');
        check('HTTP wrong key: empty', (json_decode($b3, true)['data']['items'] ?? null) === []);
        setS('voice_remind_customer_on', true);
        [$t1] = $get('/track.php?pnr=VRT-A0001&k=' . rawurlencode($tok));
        check('HTTP on: track page loads 38 + 39 with the ticket key', str_contains($t1, '/assets/js/38-voice.js') && str_contains($t1, 'data-pnr="VRT-A0001"') && str_contains($t1, '39-voice-remind.js'));
    } else {
        echo "  (skipped - pass --http with php -S 127.0.0.1:8997 running)\n";
    }
} finally {
    $cleanup();
    foreach ($saved as $k => $row) {
        if ($row === null) {
            Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        } else {
            Database::run('UPDATE settings SET svalue = :v, is_public = :p WHERE skey = :k', ['v' => $row['svalue'], 'p' => $row['is_public'], 'k' => $k]);
        }
    }
    Settings::flush();
    $_SESSION = [];
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
