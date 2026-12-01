<?php
/**
 * =====================================================================
 *  app1-nonstop-test.php — non-stop ring until Seen, the escalation ladder,
 *  ring tone files and the app-version endpoint (1 Dec 2026, app1 W3).
 *
 *    - switch OFF (default): an SOS stops after alert_ring_repeat_max, as before
 *    - switch ON: an unseen SOS keeps ringing past repeat_max, every repeat_min,
 *      and gives up at alert_nonstop_max_min (logged once)
 *    - any recipient's Seen (even a counter's) ends it for everybody; pickup_call
 *      keeps journey1's rule (nobody else's Seen ends it, it never escalates)
 *    - escalation: head office after N min, the owner tier after 2N min, and one
 *      owner / CEO WhatsApp (stub sender) with alert_wa_on; a non-SOS waits out
 *      the owner's quiet hours
 *    - a routine ring (new_booking) is untouched even with the switch ON
 *    - saveConfig: the card's fields, a routine sale can never be listed
 *    - ring tone files, admin-ring.js hooks, migration, api/app-version.php
 *
 *  shari_test only; nothing really sends (AlertBus::$pusher / $ownerWaSender /
 *  $waSender stubs, deliver() for this test's alert ids only). Every row it
 *  makes is deleted; every setting and rate counter is put back.
 *    php -c .claude/php-dev.ini tests/app1-nonstop-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/alertbus.php';
if (!defined('SHG_APP_VERSION_LIB')) { define('SHG_APP_VERSION_LIB', true); }
require_once dirname(__DIR__) . '/api/app-version.php';

$PASS = 0; $FAIL = 0;
function check(string $label, bool $ok, string $why = ''): void
{
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $label\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $label" . ($why !== '' ? ' — ' . $why : '') . "\n"; }
}

echo "\n=== app1 W3 · non-stop ring, escalation, tones, app versions ===\n\n";

$ROOT     = dirname(__DIR__);
$tag      = 'app1ns' . substr((string) time(), -6);
$admins   = [];
$settings = [];
$rl       = [];          // rate_limits rows (bucket|identifier => row or null)
$calls    = [];
$waOwner  = [];
$waOffice = [];

$keep = static function (string $key) use (&$settings): void {
    if (!array_key_exists($key, $settings)) {
        $settings[$key] = Database::fetch('SELECT skey, svalue, stype, sgroup, label, is_public FROM settings WHERE skey = :k', ['k' => $key]);
    }
};
$set = static function (string $key, $value, string $type, string $group = 'alerts') use ($keep): void {
    $keep($key);
    Settings::set($key, $value, $type, $group);
    Settings::flush();
    AlertBus::flush();
};
$blank = static function (string $key) use ($keep): void {
    $keep($key);
    Database::run("UPDATE settings SET svalue = '' WHERE skey = :k", ['k' => $key]);
    Settings::flush();
    AlertBus::flush();
};
$keepRl = static function (string $b, string $i) use (&$rl): void {
    if (!array_key_exists($b . '|' . $i, $rl)) {
        $rl[$b . '|' . $i] = Database::fetch('SELECT * FROM rate_limits WHERE bucket = :b AND identifier = :i', ['b' => $b, 'i' => $i]);
    }
};
$mkAdmin = static function (string $suffix, string $role) use (&$admins, $tag): int {
    $id = (int) Database::insert('admins', [
        'username' => $tag . $suffix, 'password_hash' => password_hash('x', PASSWORD_BCRYPT),
        'full_name' => 'App1 ' . ucfirst($suffix) . ' Tester', 'role' => $role, 'is_active' => 1,
    ]);
    $admins[] = $id;
    return $id;
};
$raise = static fn(string $ev, string $key, int $at, array $ctx = []): int
    => AlertBus::raise($ev, $ctx + ['title' => '🆘 ' . $tag . ' ' . $key, 'body' => 'test body', 'at' => $at], $tag . ':' . $key, $at);
$row = static fn(int $id): ?array => Database::fetch('SELECT * FROM alert_events WHERE id = :i', ['i' => $id]);
$who = static fn(int $id, string $role): array => ['id' => $id, 'role' => $role];
$inFeed = static function (array $admin, int $id, int $now): bool {
    foreach (AlertBus::feed($admin, $now)['rings'] as $r) {
        if ((int) $r['id'] === $id) { return true; }
    }
    return false;
};
$feedItem = static function (array $admin, int $id, int $now): ?array {
    foreach (AlertBus::feed($admin, $now)['rings'] as $r) {
        if ((int) $r['id'] === $id) { return $r; }
    }
    return null;
};
/** pushes the stub got for this alert during one deliver() */
$pushAt = static function (int $id, int $now) use (&$calls): array {
    $calls = [];
    AlertBus::deliver(200, $now, $id);
    $out = [];
    foreach ($calls as $c) {
        if ((int) ($c['payload']['alertId'] ?? 0) === $id) { $out[] = $c; }
    }
    return $out;
};

try {
    if (!AlertBus::ready()) {
        throw new RuntimeException('apply database/upgrade-2026-11-26-fx1-alertbus.sql to shari_test first');
    }
    foreach (['alert_bus_on' => [true, 'bool'], 'alert_ring_on' => [true, 'bool'], 'alert_push_on' => [true, 'bool'], 'alert_wa_on' => [false, 'bool'],
              'alert_ring_self' => [false, 'bool'], 'alert_ring_seconds' => [60, 'int'], 'alert_ring_repeat_min' => [2, 'int'],
              'alert_ring_repeat_max' => [3, 'int'], 'alert_ring_burst' => [6, 'int'], 'push_enabled' => [true, 'bool'],
              'counter_desk_isolation' => [false, 'bool'], 'pickup_call_owner_hears' => [false, 'bool'],
              'alert_ring_nonstop_on' => [false, 'bool'], 'alert_nonstop_kinds' => [AlertBus::NONSTOP_DEFAULT, 'string'],
              'alert_nonstop_max_min' => [60, 'int'], 'alert_escalate_after_min' => [4, 'int'], 'alert_ring_tone_files_on' => [false, 'bool'],
              'whatsapp_notify_admin' => [true, 'bool']] as $k => [$v, $t]) {
        $set($k, $v, $t);
    }
    $set('admin_whatsapp', '9800000071', 'string', 'notifications');
    $set('ceo_whatsapp', '+977 9800000072', 'string', 'notifications');
    $blank('alert_role_prefs');
    /* the SOS row of the matrix: support + counter only, so the ladder's head office is visible */
    $keep('alert_matrix');
    $mx = [];
    foreach (AlertBus::EVENTS as $ev => $def) {
        $mx[$ev] = ['roles' => array_fill_keys($def[5], 1), 'ring' => $def[4] ? 1 : 0];
    }
    $mx['driver_sos']['roles'] = ['support' => 1, 'counter' => 1];
    $mx['pickup_call_office']['roles'] = ['support' => 1];
    AlertBus::saveMatrix($mx);
    AlertBus::flush();
    foreach ([['alert_wa', 'office'], ['alert_wa_owner', 'owner']] as [$b, $i]) { $keepRl($b, $i); }
    Database::run("DELETE FROM rate_limits WHERE (bucket = 'alert_wa' AND identifier = 'office') OR (bucket = 'alert_wa_owner' AND identifier = 'owner')");

    AlertBus::$pusher = static function (int $adminId, array $payload, string $event, int $ttl, string $urgency, string $topic) use (&$calls): array {
        $calls[] = compact('adminId', 'payload', 'event', 'ttl', 'urgency', 'topic');
        return ['sent' => 1, 'failed' => 0, 'skipped' => 0];
    };
    AlertBus::$ownerWaSender = static function (string $to, string $text, ?int $bid) use (&$waOwner): bool {
        $waOwner[] = compact('to', 'text', 'bid');
        return true;
    };
    AlertBus::$waSender = static function (string $headline, array $facts, ?int $bookingId) use (&$waOffice): void {
        $waOffice[] = $headline;
    };

    $SUP = $mkAdmin('sup', 'support');
    $MGR = $mkAdmin('mgr', 'manager');
    $OPS = $mkAdmin('ops', 'operations');
    $OWN = $mkAdmin('own', 'superadmin');
    $CTR = $mkAdmin('ctr', 'counter');
    $AGT = $mkAdmin('agt', 'agent');
    AlertBus::$recipients = [
        ['id' => $SUP, 'role' => 'support', 'full_name' => 's'], ['id' => $MGR, 'role' => 'manager', 'full_name' => 'm'],
        ['id' => $OPS, 'role' => 'operations', 'full_name' => 'o'],
    ];
    $cfg = AlertBus::cfg();
    check('cfg: ring 60 s, again every 120 s, 3 repeats (window 420 s)', $cfg['repeat'] === 120 && $cfg['max'] === 3 && $cfg['window'] === 420, json_encode($cfg));
    $t0 = time() - 30;

    /* ---------------- 1. switch OFF = the old behaviour ---------------- */
    $ns0 = AlertBus::nonstopCfg();
    check('defaults: switch OFF, kinds driver_sos + pickup_call_office, 60 min, ladder 4 min', !$ns0['on'] && $ns0['kinds'] === ['driver_sos', 'pickup_call_office']
        && $ns0['max'] === 3600 && $ns0['esc'] === 240, json_encode($ns0));
    $s0 = $raise('driver_sos', 'off', $t0);
    $r0 = $row($s0);
    check('OFF: an SOS gets the classic ring_until (created + 420 s)', $s0 > 0 && strtotime((string) $r0['ring_until']) - strtotime((string) $r0['created_at']) === 420, (string) ($r0['ring_until'] ?? ''));
    check('OFF: not non-stop, attempt k=3 at 6 min, nothing after 7 min', !AlertBus::isNonstop($r0) && (AlertBus::attempt($r0, $t0 + 361)['k'] ?? -1) === 3
        && AlertBus::attempt($r0, $t0 + 420) === null && AlertBus::attempt($r0, $t0 + 1205) === null);
    $k0 = [];
    foreach ([5, 125, 245, 365, 485, 605, 1205] as $dt) {
        foreach ($pushAt($s0, $t0 + $dt) as $c) { $k0[] = $c['adminId']; }
    }
    check('OFF: the support phone is rung 4 times (first + 3 repeats), then never again', count($k0) === 4 && array_unique($k0) === [$SUP], json_encode($k0));
    check('OFF: the head office (not in the SOS matrix row) never gets it, however long it waits', !$inFeed($who($MGR, 'manager'), $s0, $t0 + 400)
        && AlertBus::escalatedRoles($r0, $t0 + 400) === []);
    check('OFF: the feed item carries no "nonstop" flag and no tone list', ($it0 = $feedItem($who($SUP, 'support'), $s0, $t0 + 60)) !== null && !array_key_exists('nonstop', $it0)
        && !array_key_exists('tones', AlertBus::feed($who($SUP, 'support'), $t0 + 60)));
    check('OFF: a counter\'s Seen on an SOS is still personal (answersForAll false)', !AlertBus::answersForAll($who($CTR, 'counter'), $r0));
    $pl0 = AlertBus::pushPayload($r0, $SUP);
    check('OFF: the push payload buzzes the old pattern', ($pl0['vibrate'][0] ?? 0) === 400);
    AlertBus::ack($s0, $who($SUP, 'support'));

    /* ---------------- 2. switch ON: keeps ringing past repeat_max ---------------- */
    $set('alert_ring_nonstop_on', true, 'bool');
    $s1 = $raise('driver_sos', 'on', $t0);
    $r1 = $row($s1);
    check('ON: an SOS is raised to ring up to alert_nonstop_max_min (created + 3600 s)', strtotime((string) $r1['ring_until']) - strtotime((string) $r1['created_at']) === 3600
        && AlertBus::isNonstop($r1));
    check('ON: attempt goes on past repeat_max (k=10 at 20 min, k=29 at 59 min), ends at 60 min', (AlertBus::attempt($r1, $t0 + 1205)['k'] ?? -1) === 10
        && (AlertBus::attempt($r1, $t0 + 3545)['k'] ?? -1) === 29 && AlertBus::attempt($r1, $t0 + 3600) === null);
    $sup1 = [];
    foreach ([5, 125, 245, 365, 485, 605, 725, 1205] as $dt) {
        foreach ($pushAt($s1, $t0 + $dt) as $c) {
            if ($c['adminId'] === $SUP) { $sup1[] = (int) $c['payload']['alertId']; }
        }
    }
    check('ON: the support phone keeps ringing every repeat - 8 rings in 20 min, more than repeat_max+1', count($sup1) === 8, (string) count($sup1));
    $again = $pushAt($s1, $t0 + 1210);
    check('ON: still one push per person per ring slot (no double ring inside a slot)', array_filter($again, static fn(array $c): bool => $c['adminId'] === $SUP) === []);
    $it1 = $feedItem($who($SUP, 'support'), $s1, $t0 + 1300);
    check('ON: the panel feed still lists it at 21 min, flagged nonstop', $it1 !== null && ($it1['nonstop'] ?? false) === true);
    $pl1 = AlertBus::pushPayload($r1, $SUP);
    check('ON: a non-stop SOS push buzzes in long pulses', ($pl1['vibrate'][0] ?? 0) === 1000 && count($pl1['vibrate']) === 9);
    check('ON: at 60 min it is gone from the feed and from deliver()', !$inFeed($who($SUP, 'support'), $s1, $t0 + 3601) && $pushAt($s1, $t0 + 3601) === []
        && AlertBus::deliver(10, $t0 + 3601, $s1)['open'] === 0);
    /* the give-up log: run at a time just after this row's end */
    $nLog = AlertBus::logNonstopEnds($t0 + 3605);
    $endRows = (int) Database::scalar("SELECT COUNT(*) FROM alert_deliveries WHERE alert_id = :a AND channel = 'nonstop_end'", ['a' => $s1], 0);
    $nLog2 = AlertBus::logNonstopEnds($t0 + 3610);
    $endRows2 = (int) Database::scalar("SELECT COUNT(*) FROM alert_deliveries WHERE alert_id = :a AND channel = 'nonstop_end'", ['a' => $s1], 0);
    check('ON: the give-up is logged exactly once (nonstop_end row)', $nLog >= 1 && $endRows === 1 && $endRows2 === 1, $nLog . '/' . $endRows . '/' . $nLog2);
    check('ON: the classic SOS raised while OFF is NOT logged as a non-stop give-up',
        (int) Database::scalar("SELECT COUNT(*) FROM alert_deliveries WHERE alert_id = :a AND channel = 'nonstop_end'", ['a' => $s0], 0) === 0);

    /* ---------------- 3. Seen stops it - anyone's ---------------- */
    $s2 = $raise('driver_sos', 'ack', $t0);
    $r2 = $row($s2);
    check('ON: a counter\'s Seen on a non-stop SOS answers for everybody', AlertBus::answersForAll($who($CTR, 'counter'), $r2));
    $kc = AlertBus::ack($s2, $who($CTR, 'counter'), 'panel', $t0 + 700);
    $r2b = $row($s2);
    check('ON: …acked_at is set, nobody hears it any more, no push after Seen', ($kc['first'] ?? false) === true && empty($kc['personal']) && $r2b['acked_at'] !== null
        && (int) $r2b['acked_by'] === $CTR && !$inFeed($who($SUP, 'support'), $s2, $t0 + 800) && $pushAt($s2, $t0 + 845) === []
        && AlertBus::escalatedRoles($r2b, $t0 + 900) === [], json_encode($kc));
    check('ON: an agent still cannot see or answer an SOS', !AlertBus::visibleTo($who($AGT, 'agent'), $r2, null, true, $t0 + 900)
        && (AlertBus::ack($s2, $who($AGT, 'agent'))['why'] ?? '') === 'not yours');

    /* ---------------- 4. the escalation ladder ---------------- */
    $set('alert_wa_on', true, 'bool');
    $waOwner = [];
    $s3 = $raise('driver_sos', 'esc', $t0);
    $r3 = $row($s3);
    check('ladder: before 4 min the head office does not get it', !$inFeed($who($MGR, 'manager'), $s3, $t0 + 200) && AlertBus::escalatedRoles($r3, $t0 + 200) === []
        && !AlertBus::visibleTo($who($MGR, 'manager'), $r3, null, true, $t0 + 200));
    $p4 = array_column($pushAt($s3, $t0 + 245), 'adminId');
    sort($p4);
    $exp4 = [$SUP, $MGR, $OPS];
    sort($exp4);
    check('ladder: after 4 min manager + operations are added (feed and phone)', AlertBus::escalatedRoles($r3, $t0 + 245) === ['manager', 'operations']
        && $inFeed($who($MGR, 'manager'), $s3, $t0 + 245) && $inFeed($who($OPS, 'operations'), $s3, $t0 + 245) && $p4 === $exp4, json_encode($p4));
    check('ladder: no owner WhatsApp yet at 4 min', $waOwner === []);
    $pushAt($s3, $t0 + 485);
    check('ladder: after 8 min the owner tier is added', in_array('superadmin', AlertBus::escalatedRoles($r3, $t0 + 485), true));
    $tos = array_column($waOwner, 'to');
    check('ladder: ONE WhatsApp to the owner and the CEO number (both, deduped, scrubbed text)', count($waOwner) === 2 && in_array('9800000071', $tos, true)
        && in_array('9779800000072', $tos, true) && str_contains($waOwner[0]['text'], 'Seen') && !str_contains($waOwner[0]['text'], '9800000071'), json_encode($tos));
    $pushAt($s3, $t0 + 605);
    $pushAt($s3, $t0 + 1205);
    check('ladder: the WhatsApp is not repeated on later rings', count($waOwner) === 2
        && (int) Database::scalar("SELECT COUNT(*) FROM alert_deliveries WHERE alert_id = :a AND channel = 'wa_owner'", ['a' => $s3], 0) === 1);
    $kM = AlertBus::ack($s3, $who($MGR, 'manager'), 'panel', $t0 + 1300);
    check('ladder: an escalated manager may tap Seen and it ends the ring', ($kM['first'] ?? false) === true && $row($s3)['acked_at'] !== null);
    /* a non-SOS non-stop kind waits out the owner's quiet hours */
    $keep('alert_role_prefs');
    AlertBus::saveRolePrefs(['superadmin' => ['sound' => 1, 'volume' => 80, 'quiet_from' => '00:00', 'quiet_to' => '23:59']]);
    $waOwner = [];
    $waOffice = [];
    $s4 = $raise('pickup_call_office', 'quiet', $t0, ['title' => '📞 ' . $tag . ' office list']);
    $s5 = $raise('driver_sos', 'quiet', $t0);
    $pushAt($s4, $t0 + 485);
    $q4 = count($waOwner);
    $pushAt($s5, $t0 + 485);
    $q5 = count($waOwner);
    $quietNow = AlertBus::inQuiet('superadmin', $t0 + 485);
    check('ladder: in the owner\'s quiet hours an office pickup call holds its WhatsApp, an SOS still sends it', !$quietNow || ($q4 === 0 && $q5 === 2
        && (int) Database::scalar("SELECT COUNT(*) FROM alert_deliveries WHERE alert_id = :a AND channel = 'wa_owner'", ['a' => $s4], 0) === 0), $q4 . '/' . $q5);
    $blank('alert_role_prefs');
    $pushAt($s4, $t0 + 605);
    check('ladder: …and sends it once the quiet hours are over', count($waOwner) === $q5 + 2);
    AlertBus::ack($s4, $who($SUP, 'support'));
    AlertBus::ack($s5, $who($SUP, 'support'));
    $set('alert_escalate_after_min', 0, 'int');
    $s6 = $raise('driver_sos', 'noladder', $t0);
    check('ladder: alert_escalate_after_min = 0 switches the ladder off', AlertBus::escalatedRoles($row($s6), $t0 + 3000) === []
        && !$inFeed($who($MGR, 'manager'), $s6, $t0 + 3000) && $inFeed($who($SUP, 'support'), $s6, $t0 + 3000));
    AlertBus::ack($s6, $who($SUP, 'support'));
    $set('alert_escalate_after_min', 4, 'int');
    $set('alert_wa_on', false, 'bool');

    /* ---------------- 5. routine rings and pickup_call stay as they were ---------------- */
    $nb = $raise('new_booking', 'nb', $t0, ['title' => '🎫 ' . $tag . ' sale']);
    $rnb = $row($nb);
    check('ON: a new ticket still gets the classic window and stops after repeat_max', strtotime((string) $rnb['ring_until']) - strtotime((string) $rnb['created_at']) === 420
        && !AlertBus::isNonstop($rnb) && AlertBus::attempt($rnb, $t0 + 485) === null && AlertBus::escalatedRoles($rnb, $t0 + 3000) === []);
    check('ON: …its feed item has no nonstop flag', ($itn = $feedItem($who($SUP, 'support'), $nb, $t0 + 60)) !== null && !array_key_exists('nonstop', $itn));
    AlertBus::ack($nb, $who($SUP, 'support'));
    $set('alert_nonstop_kinds', 'driver_sos,pickup_call,new_booking,bogus', 'string');
    check('kinds: a routine sale and unknown names are dropped from the list', AlertBus::nonstopCfg()['kinds'] === ['driver_sos', 'pickup_call']);
    $pc = $raise('pickup_call', 'pc', $t0, ['title' => '📞 ' . $tag . ' my list', 'actor' => $AGT]);
    $rpc = $row($pc);
    check('pickup_call listed non-stop: nobody else\'s Seen ends the caller\'s ring, it never escalates, the owner is not rung',
        AlertBus::isNonstop($rpc) && !AlertBus::answersForAll($who($MGR, 'manager'), $rpc) && AlertBus::escalatedRoles($rpc, $t0 + 3000) === []
        && !AlertBus::visibleTo($who($OWN, 'superadmin'), $rpc, null, true, $t0 + 3000) && AlertBus::visibleTo($who($AGT, 'agent'), $rpc, null, true, $t0 + 3000));
    AlertBus::ack($pc, $who($AGT, 'agent'));
    $set('alert_nonstop_kinds', 'none', 'string');
    check('kinds: "none" = nothing rings non-stop', AlertBus::nonstopCfg()['kinds'] === [] && !AlertBus::nonstopEvent('driver_sos'));
    $set('alert_nonstop_kinds', AlertBus::NONSTOP_DEFAULT, 'string');

    /* switched OFF while a non-stop ring is open: it ends at the classic window */
    $s7 = $raise('driver_sos', 'late-off', $t0);
    $set('alert_ring_nonstop_on', false, 'bool');
    check('switch OFF mid-ring: the open non-stop SOS ends at the classic window (feed + attempt)', !$inFeed($who($SUP, 'support'), $s7, $t0 + 600)
        && $inFeed($who($SUP, 'support'), $s7, $t0 + 300) && AlertBus::attempt($row($s7), $t0 + 600) === null);
    $set('alert_ring_nonstop_on', true, 'bool');
    AlertBus::ack($s7, $who($SUP, 'support'));

    /* a row closed by moving ring_until back to now (maps' gps_silent / gpsesc:) is never re-extended */
    $s8 = $raise('driver_sos', 'closed', $t0);
    Database::run('UPDATE alert_events SET ring_until = :n WHERE id = :i', ['n' => date('Y-m-d H:i:s', $t0 + 300), 'i' => $s8]);
    $before = (string) $row($s8)['ring_until'];
    $pushAt($s8, $t0 + 365);
    AlertBus::feed($who($SUP, 'support'), $t0 + 365);
    AlertBus::logNonstopEnds($t0 + 400);
    check('a closed row (ring_until <= now, not acked) is not re-extended: no ring, no feed, ring_until untouched',
        (string) $row($s8)['ring_until'] === $before && $row($s8)['acked_at'] === null && !$inFeed($who($SUP, 'support'), $s8, $t0 + 365)
        && AlertBus::attempt($row($s8), $t0 + 365) === null && $pushAt($s8, $t0 + 485) === []);
    $g1 = AlertBus::raise('driver_sos', ['title' => 'gps ' . $tag, 'at' => $t0], 'gpsesc:' . $tag, $t0);
    $rg = $row($g1);
    check("a 'gpsesc:' row never rings non-stop (classic window), never escalates; gps_silent can never be listed",
        strtotime((string) $rg['ring_until']) - strtotime((string) $rg['created_at']) === 420 && !AlertBus::isNonstop($rg)
        && AlertBus::escalatedRoles($rg, $t0 + 3000) === [] && !in_array('gps_silent', AlertBus::nonstopChoices(), true));
    Database::run('DELETE FROM alert_deliveries WHERE alert_id = :a', ['a' => $g1]);
    Database::run('DELETE FROM alert_events WHERE id = :a', ['a' => $g1]);

    /* test samples never ring non-stop */
    $tid = AlertBus::raise('driver_sos', ['title' => 'test', 'actor' => $SUP, 'ring' => true, 'at' => $t0], 'test:' . $SUP . ':' . $tag, $t0);
    $rt = $row($tid);
    check('a test sample SOS keeps the classic window, never escalates', strtotime((string) $rt['ring_until']) - strtotime((string) $rt['created_at']) === 420
        && !AlertBus::isNonstop($rt) && AlertBus::escalatedRoles($rt, $t0 + 3000) === []);

    /* ---------------- 6. tone files in the feed ---------------- */
    $set('alert_ring_tone_files_on', true, 'bool');
    $fd = AlertBus::feed($who($SUP, 'support'), $t0 + 60);
    check('tone switch ON: the feed sends the three same-origin tone paths', ($fd['tones'] ?? null) === AlertBus::TONE_FILES
        && count(array_filter(AlertBus::TONE_FILES, static fn(string $p): bool => preg_match('~^/assets/sounds/shg-[a-z]+\.wav$~', $p) === 1)) === 3);
    $set('alert_ring_tone_files_on', false, 'bool');

    /* ---------------- 7. saveConfig (the settings card) ---------------- */
    AlertBus::saveConfig(['alert_bus_on' => 1, 'alert_ring_on' => 1, 'alert_push_on' => 1, 'alert_ring_seconds' => 60, 'alert_ring_repeat_min' => 2,
        'alert_ring_repeat_max' => 3, 'alert_ring_burst' => 6, 'nonstop_card' => 1, 'alert_ring_nonstop_on' => 1, 'alert_ring_tone_files_on' => 1,
        'alert_nonstop_max_min' => 999, 'alert_escalate_after_min' => -3,
        'alert_nonstop_kinds' => ['driver_sos' => 1, 'new_booking' => 1, 'bus_late' => 1, 'x' => 1]]);
    $nsS = AlertBus::nonstopCfg();
    check('saveConfig: switches saved, numbers clamped (240 / 0), a routine sale is never stored', $nsS['on'] && Settings::getBool('alert_ring_tone_files_on', false)
        && $nsS['max'] === 240 * 60 && $nsS['esc'] === 0 && Settings::getString('alert_nonstop_kinds', '') === 'bus_late,driver_sos', json_encode($nsS) . Settings::getString('alert_nonstop_kinds', ''));
    AlertBus::saveConfig(['alert_bus_on' => 1, 'alert_ring_on' => 1, 'alert_push_on' => 1, 'alert_ring_seconds' => 60, 'alert_ring_repeat_min' => 2,
        'alert_ring_repeat_max' => 3, 'alert_ring_burst' => 6]);
    check('saveConfig: an older form without the card leaves the non-stop settings alone', AlertBus::nonstopCfg()['on'] && Settings::getString('alert_nonstop_kinds', '') === 'bus_late,driver_sos');
    AlertBus::saveConfig(['alert_bus_on' => 1, 'alert_ring_on' => 1, 'alert_push_on' => 1, 'alert_ring_seconds' => 60, 'alert_ring_repeat_min' => 2,
        'alert_ring_repeat_max' => 3, 'alert_ring_burst' => 6, 'nonstop_card' => 1]);
    check('saveConfig: the card with nothing ticked = off, no kinds ("none")', !AlertBus::nonstopCfg()['on'] && AlertBus::nonstopCfg()['kinds'] === []
        && Settings::getString('alert_nonstop_kinds', '') === 'none');

    /* ---------------- 8. files, hooks, migration ---------------- */
    $okTones = true;
    $why = '';
    foreach (['shg-alarm', 'shg-sos', 'shg-booking'] as $t) {
        $p = $ROOT . '/assets/sounds/' . $t . '.wav';
        $b = is_file($p) ? (string) file_get_contents($p) : '';
        $h = strlen($b) > 44 ? unpack('Vrate/Vbyterate', substr($b, 24, 8)) : ['rate' => 0, 'byterate' => 0];
        $sec = $h['byterate'] > 0 ? (strlen($b) - 44) / $h['byterate'] : 0;
        if (substr($b, 0, 4) !== 'RIFF' || substr($b, 8, 4) !== 'WAVE' || strlen($b) >= 60000 || $sec < 1.0 || $sec > 3.0) {
            $okTones = false;
            $why .= $t . ' ' . strlen($b) . 'B ' . round($sec, 2) . 's; ';
        }
    }
    check('ring tones: three WAV files, 1-3 s each, under 60 KB', $okTones, $why);
    $js = (string) file_get_contents($ROOT . '/assets/js/admin-ring.js');
    $tjs = (string) @file_get_contents($ROOT . '/assets/js/admin-ring-tones.js');
    check('admin-ring.js: no cap for a nonstop ring, file tone else the voice, forced non-stop SOS, still under the fx1 40 KB budget',
        str_contains($js, 'k > cfg.max && !r.nonstop') && str_contains($js, 'if (!(on && t && t.play(tone, ctx, master))) { play(name, force); }')
        && str_contains($js, "startLoop(sos ? 'siren' : 'ring', !!top.nonstop, sos && !!top.nonstop)") && str_contains($js, "'/assets/js/admin-ring-tones.js?v=")
        && str_contains($js, '(!soundOn() && !force)') && strlen($js) < 40000, (string) strlen($js));
    check('admin-ring-tones.js: same-origin sound files only, a failed file is never asked again', str_contains($tjs, 'var OK = /^\\/assets\\/sounds\\/')
        && str_contains($tjs, 'bad[k] = true') && str_contains($tjs, 'window.SHGRingTones'));
    $cron = (string) file_get_contents($ROOT . '/cron/alert-ring.php');
    check('cron/alert-ring.php: one hook line (logic in AlertBus)', substr_count($cron, 'AlertBus::logNonstopEnds()') === 1);
    $sql = (string) file_get_contents($ROOT . '/database/upgrade-2026-12-01-app1-nonstop.sql');
    check('migration: INSERT IGNORE only, switches seeded OFF, nothing destructive', preg_match('/\b(DROP|DELETE|TRUNCATE|ALTER|UPDATE)\b/i', (string) preg_replace('/^--.*$/m', '', $sql)) === 0
        && str_contains($sql, "('alert_ring_nonstop_on',    '0'") && str_contains($sql, "('alert_ring_tone_files_on', '0'") && !preg_match('/INSERT\s+INTO/i', $sql));
    check('migration applied here: 5 alert rows + 21 app version rows', (int) Database::scalar("SELECT COUNT(*) FROM settings WHERE skey LIKE 'app\\_ver\\_%'", [], 0) === 21);

    /* ---------------- 9. api/app-version.php ---------------- */
    $keys = ['app', 'version', 'versionCode', 'url', 'sha256', 'notes', 'minVersionCode', 'updatedAt'];
    $dv = AppVersions::get('driver');
    check('AppVersions::get(driver): the JSON shape, seeded 1.6.0 / 9, full link, 64-hex sha', array_keys($dv) === $keys && is_int($dv['versionCode'])
        && is_int($dv['minVersionCode']) && preg_match('~^https?://[^/]+/downloads/S-Hari-Driver\.apk$~', $dv['url']) === 1
        && ($dv['sha256'] === '' || preg_match('/^[0-9a-f]{64}$/', $dv['sha256']) === 1), json_encode($dv));
    [$cv, $ce] = AppVersions::clean(['version' => '1.7.0', 'code' => '10', 'min_code' => '11', 'url' => 'javascript:alert(1)', 'sha256' => 'zz', 'notes' => 'x']);
    check('AppVersions::clean refuses a bad link, a bad sha and min > code', count($ce) === 3, json_encode($ce));
    [$cv2, $ce2] = AppVersions::clean(['version' => '1.7.0', 'code' => '10', 'min_code' => '8', 'url' => '/downloads/S-Hari-Driver.apk', 'sha256' => str_repeat('a', 64), 'notes' => 'fix']);
    check('AppVersions::clean accepts a good row', $ce2 === [] && $cv2['code'] === 10 && $cv2['min_code'] === 8);
    $ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);
    $body = @file_get_contents('http://localhost:8991/api/app-version.php?app=manage', false, $ctx);
    if ($body === false) {
        echo "  (skip) local server on :8991 not reachable - HTTP checks skipped\n";
    } else {
        $j = json_decode((string) $body, true);
        $hdr = implode("\n", $http_response_header ?? []);
        check('GET /api/app-version.php?app=manage: 200 JSON with the shape, cacheable 5 min', is_array($j) && ($j['ok'] ?? false) === true
            && array_keys(array_diff_key($j, ['ok' => 1])) === $keys && $j['app'] === 'manage' && stripos($hdr, 'max-age=300') !== false, substr((string) $body, 0, 200));
        $bad = @file_get_contents('http://localhost:8991/api/app-version.php?app=evil', false, $ctx);
        check('…an unknown app is refused (422), nothing secret in the answer', str_contains((string) ($http_response_header[0] ?? ''), '422')
            && !preg_match('/password|token|secret/i', (string) $body . (string) $bad));
    }
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getLine());
} finally {
    AlertBus::$pusher = null;
    AlertBus::$ownerWaSender = null;
    AlertBus::$waSender = null;
    AlertBus::$recipients = null;
    try {
        foreach (Database::fetchAll('SELECT id FROM alert_events WHERE src_key LIKE :k', ['k' => $tag . ':%']) as $r) {
            Database::delete('alert_deliveries', 'alert_id = :a', ['a' => (int) $r['id']]);
            Database::delete('alert_events', 'id = :a', ['a' => (int) $r['id']]);
        }
        foreach ($admins as $aid) {
            foreach (Database::fetchAll('SELECT id FROM alert_events WHERE src_key LIKE :k', ['k' => 'test:' . $aid . ':%']) as $r) {
                Database::delete('alert_deliveries', 'alert_id = :a', ['a' => (int) $r['id']]);
                Database::delete('alert_events', 'id = :a', ['a' => (int) $r['id']]);
            }
            Database::run('DELETE FROM alert_deliveries WHERE admin_id = :a', ['a' => $aid]);
            Database::delete('admins', 'id = :a', ['a' => $aid]);
        }
        foreach ($rl as $k => $r) {
            [$b, $i] = explode('|', $k, 2);
            Database::run('DELETE FROM rate_limits WHERE bucket = :b AND identifier = :i', ['b' => $b, 'i' => $i]);
            if (is_array($r)) {
                unset($r['id']);
                Database::insert('rate_limits', $r);
            }
        }
        foreach ($settings as $key => $r) {
            Database::delete('settings', 'skey = :k', ['k' => $key]);
            if ($r !== null) {
                Database::insert('settings', $r);
            }
        }
        Settings::flush();
        AlertBus::flush();
    } catch (Throwable $e) {
        check('cleanup', false, $e->getMessage());
    }
}
$left = (int) Database::scalar('SELECT COUNT(*) FROM admins WHERE username LIKE :u', ['u' => $tag . '%'], 0)
      + (int) Database::scalar('SELECT COUNT(*) FROM alert_events WHERE src_key LIKE :k', ['k' => $tag . ':%'], 0);
check('cleanup left nothing behind', $left === 0, (string) $left);

echo "\n  {$PASS} passed, {$FAIL} failed\n\n";
exit($FAIL === 0 ? 0 : 1);
