<?php
/**
 * =====================================================================
 *  ops2-phone-setup-test.php - "📱 फोन तयार गर्नुहोस् · Phone setup" (ops2, owner 30 Nov 2026):
 *  admin/phone-setup.php (+ class StaffPhoneSetup at its top), api/alert-push.php actions 'test' /
 *  'setup_skip' / GET ?setup=1, the readiness board on admin/alert-settings.php, the nudge in
 *  assets/js/admin-ring.js, database/upgrade-2026-11-30-ops2-phone-setup.sql.
 *  On the test database only, with its own staff, all removed afterwards:
 *
 *    1. who gets rings (eligible) - the alert-push door: never a viewer / plain scanner
 *    2. GET ?setup=1: own status + need; a colleague's status = the office only (403 / 404)
 *    3. the test ring through the API: CSRF (419 without / with a wrong token), rings ONLY that
 *       person (src_key test:, AlertBus::visibleTo / feed), office-only for a colleague (403),
 *       3 per 10 min per colleague (429), recorded + audited; "don't ask for 7 days"
 *    4. Seen -> answered -> ready only with a ringing phone; missed; a changed password pauses
 *    5. only the requester is rung - the every-minute sender offered to everyone still rings
 *       only that person; no phone number in the push text (a sender name made of digits is scrubbed)
 *    6. need(): once per sign-in, switch phone_setup_on, skip, ready / not eligible
 *    7. the readiness board: who is listed, desk, phones, ready, not-ready first, no phone numbers
 *    8. the pages (own process each): setup page per role, safe "next", the board per role,
 *       their inline JS + admin-ring.js pass node --check
 *    9. the migration runs again cleanly (idempotent)
 *
 *    php -c .claude/php-dev.ini tests/ops2-phone-setup-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- runner: one page / endpoint in its own process (the tests/journey1-pickup-test.php harness) ---- */
if (($argv[1] ?? '') === '--run') {
    // php this.php --run <page> <post> <get> <role> <id> <csrf ok|none|bad>  (JSON as base64: Windows escapeshellarg drops ")
    $arg  = static fn(int $i): array => json_decode((string) base64_decode((string) ($argv[$i] ?? ''), true), true) ?: [];
    $page = (string) $argv[2];
    $post = $arg(3);
    $get  = $arg(4);
    $role = (string) ($argv[5] ?? 'superadmin');
    $id   = (int) ($argv[6] ?? 1);
    $csrf = (string) ($argv[7] ?? 'ok');
    $root = dirname(__DIR__);
    /* an /api/ endpoint boots through api/_init.php (its own define is not guarded) */
    require_once $root . (str_starts_with($page, 'api/') ? '/api/_init.php' : '/includes/bootstrap.php');
    if (DB_NAME !== 'shari_test') { fwrite(STDERR, "refusing: not shari_test\n"); exit(2); }
    $who = Database::fetch('SELECT username, full_name FROM admins WHERE id = :i', ['i' => $id]) ?? ['username' => 'ops2ps', 'full_name' => 'Ops2'];
    $_SESSION = [];
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => $id, 'username' => (string) $who['username'], 'full_name' => (string) $who['full_name'], 'role' => $role,
        'permissions' => [], 'last_seen' => time(), 'qk_ok' => true];
    $tok = Security::csrfToken();
    $_SERVER['REQUEST_METHOD'] = $post !== [] ? 'POST' : 'GET';
    $_SERVER['SCRIPT_NAME']    = '/' . $page;
    $_SERVER['REQUEST_URI']    = '/' . $page . ($get !== [] ? '?' . http_build_query($get) : '');
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_GET  = $get;
    $_POST = $post;
    if ($post !== [] && $csrf !== 'none') {
        $_POST[CSRF_TOKEN_NAME] = $csrf === 'bad' ? str_repeat('0', 64) : $tok;
    }
    register_shutdown_function(static function (): void {
        $err = error_get_last();
        echo "\n@@META@@" . json_encode(['http' => http_response_code() ?: 200,
            'err' => $err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true) ? $err['message'] : null]);
    });
    try {
        require $root . '/' . $page;
    } catch (Throwable $e) {
        http_response_code(500);
        echo "\nUNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
    }
    exit(0);
}
/** @return array{http:int, body:string, err:string, json:mixed} */
function page(string $page, array $post = [], array $get = [], string $role = 'superadmin', int $id = 1, string $csrf = 'ok'): array {
    $ini = php_ini_loaded_file() ?: '';
    $cmd = escapeshellarg(PHP_BINARY) . ($ini !== '' ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__)
         . ' --run ' . escapeshellarg($page) . ' ' . base64_encode((string) json_encode($post)) . ' ' . base64_encode((string) json_encode($get))
         . ' ' . escapeshellarg($role) . ' ' . $id . ' ' . escapeshellarg($csrf);
    $out  = (string) shell_exec($cmd . ' 2>&1');
    $meta = ['http' => 0, 'err' => null];
    $p = strrpos($out, '@@META@@');
    if ($p !== false) {
        $meta = json_decode(substr($out, $p + 8), true) ?: $meta;
        $out  = substr($out, 0, $p);
    }
    $unc = preg_match('/UNCAUGHT [^\n]+/', $out, $u) ? $u[0] : '';
    return ['http' => (int) ($meta['http'] ?? 0), 'body' => $out, 'err' => $unc . (string) ($meta['err'] ?? ''), 'json' => json_decode(trim($out), true)];
}
/** node --check one piece of JavaScript ('' = fine, else node's complaint; 'skip' = no node here). */
function nodeCheck(string $js): string {
    $node = trim((string) shell_exec((PHP_OS_FAMILY === 'Windows' ? 'where node' : 'command -v node') . ' 2>&1'));
    if ($node === '' || stripos($node, 'not find') !== false || stripos($node, 'not found') !== false) {
        return 'skip';
    }
    $f = tempnam(sys_get_temp_dir(), 'ops2ps') . '.js';
    file_put_contents($f, $js);
    $out = trim((string) shell_exec('node --check ' . escapeshellarg($f) . ' 2>&1'));
    @unlink($f);
    @unlink(substr($f, 0, -3));
    return $out;
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/alertbus.php';
require_once INCLUDE_PATH . '/webpush.php';
define('SHG_PHONE_SETUP_LIB', true);
require_once dirname(__DIR__) . '/admin/phone-setup.php';

if (DB_NAME !== 'shari_test') { exit("Refusing to run: DB_NAME is not shari_test.\n"); }

const PS_USERS   = ['ops2ps_agent_a', 'ops2ps_agent_b', 'ops2ps_counter', 'ops2ps_manager', 'ops2ps_support', 'ops2ps_ops', 'ops2ps_scanner'];
const PS_DESK    = 'OPSPD';
const PS_PHONE_A = '9812345670';     // agent A's own number in admins.phone: must never show anywhere here
const PS_DIGITS  = '9812345678';     // the manager's "name" is a number: the push text must scrub it

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 500) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

if (!StaffPhoneSetup::ready()) {
    check('migration applied (database/upgrade-2026-11-30-ops2-phone-setup.sql)', false);
    echo "\n  $PASS passed, $FAIL failed\n";
    exit(1);
}
if (!AlertBus::ready()) {
    check('alert bus tables exist (upgrade-2026-11-26-fx1-alertbus.sql)', false);
    echo "\n  $PASS passed, $FAIL failed\n";
    exit(1);
}

/* ---------------- settings this test changes: snapshot, put back exactly ---------------- */
$KEYS  = ['phone_setup_on'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT skey, svalue, stype, sgroup, label, is_public FROM settings WHERE skey = :k', ['k' => $k]); }
$restoreSettings = static function () use ($KEYS, $saved): void {
    foreach ($KEYS as $k) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        if ($saved[$k] !== null) { Database::insert('settings', $saved[$k]); }
    }
    Settings::flush();
};
foreach ($KEYS as $k) { Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]); }   // the code defaults
Settings::flush();

$cleanup = static function (): void {
    foreach (PS_USERS as $u) {
        foreach (Database::fetchAll('SELECT id FROM admins WHERE username = :u', ['u' => $u]) as $a) {
            $id = (int) $a['id'];
            foreach (Database::fetchAll('SELECT id FROM alert_events WHERE src_key LIKE :k', ['k' => 'test:' . $id . ':%']) as $al) {
                Database::delete('alert_deliveries', 'alert_id = :a', ['a' => (int) $al['id']]);
                Database::delete('alert_events', 'id = :a', ['a' => (int) $al['id']]);
            }
            Database::delete('alert_deliveries', 'admin_id = :a', ['a' => $id]);
            Database::delete('alert_push_optin', 'admin_id = :a', ['a' => $id]);
            Database::delete('push_subscriptions', 'admin_id = :a', ['a' => $id]);
            Database::delete('staff_phone_ready', 'admin_id = :a', ['a' => $id]);
            Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'alert_push%' AND identifier = :i", ['i' => 'admin:' . $id]);
            Database::run("DELETE FROM audit_logs WHERE action = 'alerts.phone_test' AND entity_id = :i", ['i' => (string) $id]);
            Database::run("DELETE FROM kv_store WHERE kscope = 'nav_use' AND kkey = :k", ['k' => 'a' . $id]);
            Database::delete('admin_profiles', 'admin_id = :a', ['a' => $id]);
            Database::delete('admins', 'id = :a', ['a' => $id]);
        }
    }
    Database::delete('counter_locations', 'code = :c', ['c' => PS_DESK]);
};

$cleanup();
$calls = [];
$stub  = static function (int $adminId, array $payload, string $event, int $ttl, string $urgency, string $topic) use (&$calls): array {
    $calls[] = ['admin' => $adminId, 'payload' => $payload, 'event' => $event];
    return ['sent' => 1, 'failed' => 0, 'skipped' => 0];
};

try {
    /* ================================================================= */
    section('0. test staff');
    $mk = static fn(string $u, string $role, string $name, ?string $phone = null): int => Database::insert('admins', ['username' => $u,
        'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT), 'full_name' => $name, 'role' => $role, 'is_active' => 1,
        'phone' => $phone]);
    $A = $mk('ops2ps_agent_a', 'agent', 'Ops2 Aama', PS_PHONE_A);
    $B = $mk('ops2ps_agent_b', 'agent', 'Ops2 Buba');
    $C = $mk('ops2ps_counter', 'counter', 'Ops2 Chhori');
    $M = $mk('ops2ps_manager', 'manager', PS_DIGITS . ' Mama');
    $S = $mk('ops2ps_support', 'support', 'Ops2 Sahayog');
    $O = $mk('ops2ps_ops', 'operations', 'Ops2 Operations');
    $X = $mk('ops2ps_scanner', 'scanner', 'Ops2 Scanner');
    Database::insert('counter_locations', ['code' => PS_DESK, 'name' => 'Ops2 test desk', 'is_active' => 1]);
    Database::insert('admin_profiles', ['admin_id' => $C, 'counter_code' => PS_DESK]);
    $row = static fn(int $id): array => Database::fetch('SELECT id, role, full_name, permissions FROM admins WHERE id = :i', ['i' => $id]);
    $who = static fn(int $id): array => ['id' => $id, 'role' => (string) $row($id)['role']];
    check('test staff made', $A > 0 && $X > 0);

    /* ================================================================= */
    section('1. who gets rings');
    check('eligible: agent, counter, manager, support, operations, owner',
        StaffPhoneSetup::eligible($row($A)) && StaffPhoneSetup::eligible($row($C)) && StaffPhoneSetup::eligible($row($M))
        && StaffPhoneSetup::eligible($row($S)) && StaffPhoneSetup::eligible($row($O)) && StaffPhoneSetup::eligible(['role' => 'superadmin']));
    check('not eligible: a plain scanner, a viewer, no role', !StaffPhoneSetup::eligible($row($X)) && !StaffPhoneSetup::eligible(['role' => 'viewer'])
        && !StaffPhoneSetup::eligible([]));
    check('a scanner given bookings.view as their own extra is eligible (same door as alert-push)',
        StaffPhoneSetup::eligible(['role' => 'scanner', 'permissions' => json_encode(['bookings.view'])])
        && StaffPhoneSetup::eligible(['role' => 'scanner', 'permissions' => ['payments.view']]));

    /* ================================================================= */
    section('2. GET ?setup=1 - own status, a colleague = the office only');
    $g = page('api/alert-push.php', [], ['setup' => 1], 'agent', $A);
    $s = $g['json']['data']['setup'] ?? [];
    check('agent A, own: 200, no phone, never tested, not ready, need = true, switch on', $g['http'] === 200 && ($s['state'] ?? '') === 'no_phone'
        && ($s['test'] ?? '') === 'none' && ($s['ready'] ?? null) === false && ($s['need'] ?? null) === true && ($s['on'] ?? null) === true, $g['err'] . mb_substr($g['body'], 0, 400));
    check('…the plain GET still answers enabled / publicKey (the subscribe flow)', array_key_exists('enabled', $g['json']['data'] ?? []) && array_key_exists('publicKey', $g['json']['data'] ?? []));
    check('…the nudge line text: Nepali first, then English, no digits', preg_match('/^📱 \p{Devanagari}/u', (string) ($s['say'] ?? '')) === 1
        && str_contains((string) ($s['say'] ?? ''), 'phone setup') && preg_match('/\d/', (string) ($s['say'] ?? '')) === 0, (string) ($s['say'] ?? ''));
    $g = page('api/alert-push.php', [], ['setup' => 1, 'for' => $B], 'agent', $A);
    check('agent A asking about agent B: 403', $g['http'] === 403, (string) $g['http']);
    $g = page('api/alert-push.php', [], ['setup' => 1, 'for' => $A], 'counter', $C);
    check('counter asking about agent A: 403', $g['http'] === 403, (string) $g['http']);
    $g = page('api/alert-push.php', [], ['setup' => 1, 'for' => $A], 'support', $S);
    check('support (no Settings / staff.manage) asking about agent A: 403', $g['http'] === 403, (string) $g['http']);
    $g = page('api/alert-push.php', [], ['setup' => 1, 'for' => $A], 'manager', $M);
    check('manager asking about agent A: 200, A\'s status, no "need", no phone number', $g['http'] === 200 && (int) ($g['json']['data']['setup']['id'] ?? 0) === $A
        && !array_key_exists('need', $g['json']['data']['setup'] ?? []) && !str_contains($g['body'], PS_PHONE_A), $g['err'] . mb_substr($g['body'], 0, 300));
    $g = page('api/alert-push.php', [], ['setup' => 1, 'for' => $A], 'operations', $O);
    check('operations (staff.manage) asking about agent A: 200', $g['http'] === 200, (string) $g['http']);
    $g = page('api/alert-push.php', [], ['setup' => 1, 'for' => $X], 'manager', $M);
    check('manager asking about the scanner (gets no rings): 404', $g['http'] === 404, (string) $g['http']);
    $g = page('api/alert-push.php', [], ['setup' => 1], 'scanner', $X);
    check('the scanner itself: 403 at the door (no bookings / payments)', $g['http'] === 403, (string) $g['http']);

    /* ================================================================= */
    section('3. the test ring through the API');
    $p = page('api/alert-push.php', ['action' => 'test'], [], 'counter', $C, 'none');
    check('POST test without the CSRF token: 419', $p['http'] === 419, (string) $p['http']);
    $p = page('api/alert-push.php', ['action' => 'test'], [], 'counter', $C, 'bad');
    check('POST test with a wrong CSRF token: 419', $p['http'] === 419, (string) $p['http']);
    check('…and nothing was raised', !Database::exists('SELECT 1 FROM alert_events WHERE src_key LIKE :k', ['k' => 'test:' . $C . ':%']));
    $p = page('api/alert-push.php', ['action' => 'test'], [], 'counter', $C);
    $d = $p['json']['data'] ?? [];
    $idC1 = (int) ($d['id'] ?? 0);
    check('counter C sends a test ring to self: 200, id, self, 0 phones (none rings yet)', $p['http'] === 200 && $idC1 > 0 && ($d['self'] ?? null) === true
        && ($d['phones'] ?? null) === 0, $p['err'] . mb_substr($p['body'], 0, 400));
    $al = Database::fetch('SELECT * FROM alert_events WHERE id = :i', ['i' => $idC1]) ?? [];
    $cfg = AlertBus::cfg();
    check('…the alert: src_key test:<C>:ps…, actor C, rings, the LOUD pickup ring, link = phone setup, no desk',
        str_starts_with((string) ($al['src_key'] ?? ''), 'test:' . $C . ':ps') && (int) ($al['actor_admin_id'] ?? 0) === $C && (int) ($al['ring'] ?? 0) === 1
        && ($al['event'] ?? '') === (isset(AlertBus::EVENTS['pickup_call']) ? 'pickup_call' : 'new_booking') && ($al['link'] ?? '') === '/admin/phone-setup.php'
        && ($al['desk_code'] ?? null) === null, json_encode($al, JSON_UNESCAPED_UNICODE));
    check('…a self test rings ONE slot (ring_until = created + repeat)', isset($al['ring_until'])
        && strtotime((string) $al['ring_until']) - strtotime((string) $al['created_at']) === $cfg['repeat'], json_encode([$al['created_at'] ?? '', $al['ring_until'] ?? '']));
    $owner = ['id' => 2000000001, 'role' => 'superadmin'];
    check('…only C may see / hear it: not agent A / B, not the manager, support, operations, not even the owner',
        AlertBus::visibleTo($who($C), $al) && !AlertBus::visibleTo($who($A), $al) && !AlertBus::visibleTo($who($B), $al) && !AlertBus::visibleTo($who($M), $al)
        && !AlertBus::visibleTo($who($S), $al) && !AlertBus::visibleTo($who($O), $al) && !AlertBus::visibleTo($owner, $al));
    $feedC = array_column(AlertBus::feed($who($C))['rings'], 'id');
    $feedM = array_column(AlertBus::feed($who($M))['rings'], 'id');
    $feedA = array_column(AlertBus::feed($who($A))['rings'], 'id');
    check('…the open panels: C\'s card rings it, the manager\'s and agent A\'s do not', in_array($idC1, $feedC, true) && !in_array($idC1, $feedM, true) && !in_array($idC1, $feedA, true));
    $spr = Database::fetch('SELECT * FROM staff_phone_ready WHERE admin_id = :a', ['a' => $C]) ?? [];
    check('…recorded for C: the newest test, sent by C', (int) ($spr['last_test_alert_id'] ?? 0) === $idC1 && (int) ($spr['last_test_sent_by'] ?? 0) === $C, json_encode($spr));
    check('…audited (alerts.phone_test, no phone number)', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'alerts.phone_test' AND entity_id = :i", ['i' => (string) $C])
        && !Database::exists("SELECT 1 FROM audit_logs WHERE action = 'alerts.phone_test' AND entity_id = :i AND new_value LIKE :p", ['i' => (string) $C, 'p' => '%98123456%']));

    $p = page('api/alert-push.php', ['action' => 'test', 'admin_id' => $B], [], 'agent', $A);
    check('agent A rings agent B: 403, nothing raised for B', $p['http'] === 403 && !Database::exists('SELECT 1 FROM alert_events WHERE src_key LIKE :k', ['k' => 'test:' . $B . ':%']), (string) $p['http']);
    $p = page('api/alert-push.php', ['action' => 'test', 'admin_id' => $C], [], 'support', $S);
    check('support rings counter C: 403', $p['http'] === 403, (string) $p['http']);
    $p = page('api/alert-push.php', ['action' => 'test', 'admin_id' => $X], [], 'manager', $M);
    check('manager rings the scanner (gets no rings): 404', $p['http'] === 404, (string) $p['http']);
    $p = page('api/alert-push.php', ['action' => 'test', 'admin_id' => $C], [], 'manager', $M);
    $idC2 = (int) ($p['json']['data']['id'] ?? 0);
    $al2 = Database::fetch('SELECT * FROM alert_events WHERE id = :i', ['i' => $idC2]) ?? [];
    check('the office (manager) rings counter C: 200, the alert is C\'s (actor C), says it is from the office, repeats like a real ring',
        $p['http'] === 200 && $idC2 > 0 && (int) ($al2['actor_admin_id'] ?? 0) === $C && str_contains((string) ($al2['title'] ?? ''), 'अफिस')
        && strtotime((string) ($al2['ring_until'] ?? '')) - strtotime((string) ($al2['created_at'] ?? '')) === $cfg['window'], $p['err'] . mb_substr($p['body'], 0, 300));
    check('…the manager who pressed it does not hear it', !AlertBus::visibleTo($who($M), $al2) && AlertBus::visibleTo($who($C), $al2));
    check('…recorded: sent by the manager', (int) Database::scalar('SELECT last_test_sent_by FROM staff_phone_ready WHERE admin_id = :a', ['a' => $C], 0) === $M);
    $p2 = page('api/alert-push.php', ['action' => 'test', 'admin_id' => $C], [], 'manager', $M);
    $p3 = page('api/alert-push.php', ['action' => 'test', 'admin_id' => $C], [], 'operations', $O);
    $p4 = page('api/alert-push.php', ['action' => 'test', 'admin_id' => $C], [], 'manager', $M);
    check('at most 3 office test rings per person in 10 minutes: the 4th is 429', $p2['http'] === 200 && $p3['http'] === 200 && $p4['http'] === 429,
        $p2['http'] . '/' . $p3['http'] . '/' . $p4['http']);
    $p = page('api/alert-push.php', ['action' => 'setup_skip'], [], 'agent', $B);
    $sk = (string) Database::scalar('SELECT skip_until FROM staff_phone_ready WHERE admin_id = :a', ['a' => $B], '');
    check('"don\'t ask for 7 days" (agent B): 200, skip_until about 7 days out', $p['http'] === 200 && $sk !== ''
        && abs(strtotime($sk) - (time() + 7 * 86400)) < 120, $sk . ' ' . mb_substr($p['body'], 0, 200));
    $p = page('api/alert-push.php', ['action' => 'nope'], [], 'agent', $B);
    check('an unknown action: 422', $p['http'] === 422, (string) $p['http']);

    /* ================================================================= */
    section('4. Seen, ringing phone, ready');
    $now = time();
    $st  = StaffPhoneSetup::status($C, $now);
    $newest = (int) $st['testId'];
    check('C: the newest test (from the office) still rings -> waiting; no phone -> state no_phone, not ready',
        $st['test'] === 'waiting' && $newest > 0 && $newest !== $idC1 && $st['state'] === 'no_phone' && !$st['ready'], json_encode($st));
    $ack = AlertBus::ack($newest, $who($C), 'panel');
    check('C taps Seen on it (panel): ok, first', $ack['ok'] && $ack['first'], json_encode($ack));
    $st = StaffPhoneSetup::status($C);
    check('…copied: test acked via panel, phone_ready_at set; still NOT ready (no phone rings)', $st['test'] === 'acked' && $st['ackVia'] === 'panel'
        && $st['readyAt'] !== null && !$st['ready'] && $st['state'] === 'no_phone', json_encode($st));
    check('agent A cannot answer C\'s first test', !AlertBus::ack($idC1, $who($A), 'panel')['ok']);
    /* close C's other open test rings BEFORE C gets a (made-up) ringing phone - nothing may ever push to it */
    Database::run('UPDATE alert_events SET ring_until = :n WHERE src_key LIKE :k AND acked_at IS NULL',
        ['n' => date('Y-m-d H:i:s', $now - 1), 'k' => 'test:' . $C . ':%']);
    $hashC = (string) Database::scalar('SELECT password_hash FROM admins WHERE id = :i', ['i' => $C], '');
    $addPhone = static function (int $id, string $hash, string $ep): void {
        Database::insert('push_subscriptions', ['endpoint' => $ep, 'endpoint_hash' => sha1($ep), 'p256dh' => str_repeat('A', 87), 'auth' => str_repeat('B', 22),
            'phone' => '', 'lang' => 'ne', 'ua' => 'ops2 test', 'is_active' => 1, 'admin_id' => $id]);
        Database::insert('alert_push_optin', ['endpoint_hash' => sha1($ep), 'admin_id' => $id, 'pw' => Auth::pwStamp($hash), 'created_at' => date('Y-m-d H:i:s')]);
    };
    $addPhone($C, $hashC, 'https://fcm.googleapis.com/fcm/send/ops2-test-' . bin2hex(random_bytes(8)));
    check('phoneCounts: C 1, A 0', StaffPhoneSetup::phoneCounts([$C, $A]) === [$C => 1], json_encode(StaffPhoneSetup::phoneCounts([$C, $A])));
    $st = StaffPhoneSetup::status($C);
    check('C: a ringing phone + the newest test answered = READY', $st['ready'] && $st['state'] === 'ready' && $st['phones'] === 1, json_encode($st));
    if (AlertBus::pushHostCheckOn()) {
        $addPhone($C, $hashC, 'https://push.example.invalid/ops2-' . bin2hex(random_bytes(4)));
        check('a stored endpoint that is no browser push service does not count', (StaffPhoneSetup::phoneCounts([$C])[$C] ?? 0) === 1);
    }
    Database::update('admins', ['password_hash' => password_hash('changed-' . bin2hex(random_bytes(4)), PASSWORD_DEFAULT)], 'id = :i', ['i' => $C]);
    $st = StaffPhoneSetup::status($C);
    check('C\'s password changed: the phone pauses (0) -> not ready', $st['phones'] === 0 && !$st['ready'], json_encode($st));
    Database::update('admins', ['password_hash' => $hashC], 'id = :i', ['i' => $C]);
    check('…password back: ready again', StaffPhoneSetup::status($C)['ready']);

    AlertBus::$pusher = $stub;
    $calls = [];
    $r = StaffPhoneSetup::sendTest($row($C), $row($M), $now);
    check('the office tests C again (stub sender): ok, pushed 1', $r['ok'] && $r['pushed'] === 1 && $r['phones'] === 1 && !$r['self'], json_encode($r, JSON_UNESCAPED_UNICODE));
    $st = StaffPhoneSetup::status($C, $now);
    check('…while it rings: waiting, but C stays ready (answered before)', $st['test'] === 'waiting' && $st['ready'] && $st['state'] === 'ready', json_encode($st));
    Database::run('UPDATE alert_events SET ring_until = :n WHERE id = :i', ['n' => date('Y-m-d H:i:s', $now - 1), 'i' => (int) $r['id']]);
    $st = StaffPhoneSetup::status($C, $now);
    check('…the ring ended with no Seen: missed -> NOT ready', $st['test'] === 'missed' && !$st['ready'] && $st['state'] === 'missed', json_encode($st));
    $r = StaffPhoneSetup::sendTest($row($C), $row($C), $now);
    $a = AlertBus::ack((int) $r['id'], $who($C), 'push');
    $st = StaffPhoneSetup::status($C, $now);
    check('C tests again and taps Seen on the phone: acked via push, ready', $a['ok'] && $st['test'] === 'acked' && $st['ackVia'] === 'push' && $st['ready'], json_encode($st));
    check('alertState: C\'s own test answered; nobody else\'s test, nor a foreign id', (StaffPhoneSetup::alertState((int) $r['id'], $C)['acked'] ?? false) === true
        && StaffPhoneSetup::alertState((int) $r['id'], $A) === null && StaffPhoneSetup::alertState(1, $C) === null);

    /* ================================================================= */
    section('5. only the requester is rung; no phone number in the push');
    $calls = [];
    $rB = StaffPhoneSetup::sendTest($row($B), $row($B), $now);
    check('agent B tests self (stub sender): ok, ONE push, to B, as alert_test', $rB['ok'] && count($calls) === 1 && $calls[0]['admin'] === $B
        && $calls[0]['event'] === 'alert_test', json_encode(array_column($calls, 'admin')));
    $selfPayload = $calls[0]['payload'] ?? [];
    $calls = [];
    $rO = StaffPhoneSetup::sendTest($row($B), $row($M), $now);
    check('the office (manager "' . PS_DIGITS . ' Mama") tests B: ONE push, to B', $rO['ok'] && count($calls) === 1 && $calls[0]['admin'] === $B);
    $officePayload = $calls[0]['payload'] ?? [];
    $calls = [];
    AlertBus::$recipients = [
        ['id' => $A, 'role' => 'agent', 'full_name' => 'a'], ['id' => $B, 'role' => 'agent', 'full_name' => 'b'], ['id' => $C, 'role' => 'counter', 'full_name' => 'c'],
        ['id' => $M, 'role' => 'manager', 'full_name' => 'm'], ['id' => $S, 'role' => 'support', 'full_name' => 's'], ['id' => $O, 'role' => 'operations', 'full_name' => 'o'],
        $owner + ['full_name' => 'owner'],
    ];
    try {
        AlertBus::deliver(20, $now + $cfg['repeat'] + 5, (int) $rO['id']);     // the every-minute sender, 2 minutes later, offered to everyone
    } finally {
        AlertBus::$recipients = null;
    }
    check('the repeat 2 minutes later, offered to everyone (owner too): only B is rung', count($calls) === 1 && $calls[0]['admin'] === $B,
        json_encode(array_column($calls, 'admin')));
    $txt = static fn(array $pl): string => (string) ($pl['title'] ?? '') . ' ' . (string) ($pl['body'] ?? '');
    check('push text: [TEST] + "Seen", link = the phone setup page', str_contains($txt($selfPayload), '[TEST]') && str_contains($txt($selfPayload), 'Seen')
        && ($selfPayload['url'] ?? '') === '/admin/phone-setup.php', $txt($selfPayload));
    check('push text: no phone number - the sender name "' . PS_DIGITS . ' Mama" is scrubbed', !str_contains(json_encode([$selfPayload, $officePayload, $calls], JSON_UNESCAPED_UNICODE), PS_DIGITS)
        && preg_match('/\d{9,}/', $txt($selfPayload) . ' ' . $txt($officePayload)) === 0 && str_contains($txt($officePayload), 'अफिस'), $txt($officePayload));
    check('the stored test rows carry no phone number either', !Database::exists('SELECT 1 FROM alert_events WHERE src_key LIKE :k AND (title LIKE :p OR body LIKE :p2)',
        ['k' => 'test:' . $B . ':%', 'p' => '%' . PS_DIGITS . '%', 'p2' => '%' . PS_DIGITS . '%']));
    Database::run('UPDATE alert_events SET ring_until = :n WHERE src_key LIKE :k AND acked_at IS NULL',
        ['n' => date('Y-m-d H:i:s', $now - 1), 'k' => 'test:' . $B . ':%']);
    AlertBus::$pusher = null;

    /* ================================================================= */
    section('6. need(): once per sign-in, switch, skip');
    $_SESSION = [ADMIN_SESSION_KEY => ['id' => $A, 'role' => 'agent']];
    check('agent A (no phone, never tested, not shown yet): need = true', StaffPhoneSetup::need($row($A)) === true);
    StaffPhoneSetup::markShown();
    check('…the page was shown in this sign-in: need = false', StaffPhoneSetup::need($row($A)) === false && !empty($_SESSION[ADMIN_SESSION_KEY]['ps_open']));
    unset($_SESSION[ADMIN_SESSION_KEY]['ps_open']);
    Settings::set('phone_setup_on', false, 'bool', 'alerts');
    Settings::flush();
    check('switch phone_setup_on = 0: need = false', StaffPhoneSetup::need($row($A)) === false && !StaffPhoneSetup::autoOn());
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'phone_setup_on']);
    Settings::flush();
    check('…default ON again: need = true', StaffPhoneSetup::need($row($A)) === true);
    $until = StaffPhoneSetup::skip($A);
    check('"don\'t ask for 7 days": need = false', $until !== null && StaffPhoneSetup::need($row($A)) === false);
    Database::update('staff_phone_ready', ['skip_until' => date('Y-m-d H:i:s', time() - 60)], 'admin_id = :a', ['a' => $A]);
    check('…after the 7 days: need = true', StaffPhoneSetup::need($row($A)) === true);
    $_SESSION = [ADMIN_SESSION_KEY => ['id' => $C, 'role' => 'counter']];
    check('counter C is ready: need = false', StaffPhoneSetup::need($row($C)) === false);
    check('the scanner: need = false', StaffPhoneSetup::need($row($X)) === false);
    $_SESSION = [];

    /* ================================================================= */
    section('7. the readiness board');
    $board = StaffPhoneSetup::board();
    $byId  = array_column($board, null, 'id');
    check('listed: A, B, C, the manager, support, operations - not the scanner', isset($byId[$A], $byId[$B], $byId[$C], $byId[$M], $byId[$S], $byId[$O]) && !isset($byId[$X]));
    check('C: counter, desk OPSPD + its name, 1 phone, answered, ready', ($byId[$C]['role'] ?? '') === 'counter' && ($byId[$C]['desk'] ?? '') === PS_DESK
        && ($byId[$C]['deskName'] ?? '') === 'Ops2 test desk' && ($byId[$C]['phones'] ?? 0) === 1 && ($byId[$C]['ready'] ?? false) === true
        && ($byId[$C]['ackLabel'] ?? '') !== '', json_encode($byId[$C] ?? null, JSON_UNESCAPED_UNICODE));
    check('A: no phone, not ready', ($byId[$A]['state'] ?? '') === 'no_phone' && ($byId[$A]['ready'] ?? true) === false);
    $firstReady = null; $lastNot = null;
    foreach ($board as $i => $b) { if ($b['ready'] && $firstReady === null) { $firstReady = $i; } if (!$b['ready']) { $lastNot = $i; } }
    check('not ready first (every not-ready row before every ready row)', $firstReady === null || $lastNot === null || $lastNot < $firstReady);
    check('no phone number on the board (rows carry no phone field)', !str_contains(json_encode($board), PS_PHONE_A) && !array_key_exists('phone', $byId[$A] ?? []));

    /* ================================================================= */
    section('8. the pages (each in its own process)');
    $pg = page('admin/phone-setup.php', [], [], 'agent', $A);
    check('setup page (agent): 200, the five steps incl. location, test button, Later', $pg['http'] === 200 && $pg['err'] === ''
        && str_contains($pg['body'], 'id="ps-notify"') && str_contains($pg['body'], 'id="ps-ring"') && str_contains($pg['body'], 'id="ps-sound"')
        && str_contains($pg['body'], 'id="ps-loc"') && str_contains($pg['body'], 'id="psTestBtn"') && str_contains($pg['body'], 'id="psLater" href="/admin/"'),
        $pg['err'] . mb_substr(strip_tags($pg['body']), 0, 300));
    check('…no phone number on it', !str_contains($pg['body'], PS_PHONE_A));
    $js = '';
    if (preg_match_all('~<script>(.*?)</script>~s', $pg['body'], $mm)) {
        foreach ($mm[1] as $blk) { if (str_contains($blk, 'psTestBtn')) { $js = $blk; } }
    }
    $nc = $js !== '' ? nodeCheck($js) : 'no script found';
    check('…its own script passes node --check', $nc === '' || $nc === 'skip', $nc);
    $pg = page('admin/phone-setup.php', [], ['next' => '/admin/bookings.php?x=1'], 'counter', $C);
    check('setup page (counter): 4 steps (no location); Later goes back where it came from', $pg['http'] === 200 && $pg['err'] === ''
        && !str_contains($pg['body'], 'id="ps-loc"') && str_contains($pg['body'], 'id="psLater" href="/admin/bookings.php?x=1"'), $pg['err']);
    $pg = page('admin/phone-setup.php', [], ['next' => 'https://evil.example/x'], 'counter', $C);
    $pg2 = page('admin/phone-setup.php', [], ['next' => '//evil.example/x'], 'counter', $C);
    check('…a "next" off this site is refused (Later -> /admin/)', str_contains($pg['body'], 'id="psLater" href="/admin/"') && str_contains($pg2['body'], 'id="psLater" href="/admin/"'));
    $pg = page('admin/phone-setup.php', [], [], 'scanner', $X);
    check('setup page (scanner): told there is nothing to do, no steps', $pg['http'] === 200 && str_contains($pg['body'], 'Your role does not get rings')
        && !str_contains($pg['body'], 'psTestBtn'), $pg['err']);
    $pg = page('admin/alert-settings.php', [], [], 'manager', $M);
    check('alert settings (manager): the readiness board with A and C, the desk, a test-ring button per person, the setup link', $pg['http'] === 200 && $pg['err'] === ''
        && str_contains($pg['body'], 'id="asReady"') && str_contains($pg['body'], 'Ops2 Aama') && str_contains($pg['body'], 'Ops2 Chhori')
        && str_contains($pg['body'], PS_DESK) && str_contains($pg['body'], 'data-ps-test="' . $C . '"') && str_contains($pg['body'], 'phone-setup.php?next='),
        $pg['err'] . mb_substr(strip_tags($pg['body']), 0, 300));
    check('…no phone number on the page', !str_contains($pg['body'], PS_PHONE_A));
    $js = '';
    if (preg_match_all('~<script>(.*?)</script>~s', $pg['body'], $mm)) {
        foreach ($mm[1] as $blk) { if (str_contains($blk, 'asRdList')) { $js = $blk; } }
    }
    $nc = $js !== '' ? nodeCheck($js) : 'no script found';
    check('…its script (board included) passes node --check', $nc === '' || $nc === 'skip', $nc);
    $pg = page('admin/alert-settings.php', [], [], 'support', $S);
    check('alert settings (support): no board, no test-ring buttons; the setup link stays', $pg['http'] === 200 && $pg['err'] === ''
        && !str_contains($pg['body'], 'id="asReady"') && !str_contains($pg['body'], 'data-ps-test') && !str_contains($pg['body'], 'Ops2 Aama')
        && str_contains($pg['body'], 'phone-setup.php?next='), $pg['err'] . (str_contains($pg['body'], 'data-ps-test') ? ' [data-ps-test found]' : ''));
    $pg = page('admin/alert-settings.php', [], [], 'operations', $O);
    check('alert settings (operations, staff.manage): the board', $pg['http'] === 200 && str_contains($pg['body'], 'id="asReady"'), $pg['err']);
    $ring = (string) file_get_contents(dirname(__DIR__) . '/assets/js/admin-ring.js');
    $nc = nodeCheck($ring);
    check('admin-ring.js passes node --check', $nc === '' || $nc === 'skip', $nc);
    check('admin-ring.js: one setup check per page, opens setup only on an untouched page, else ONE line once per tab, never on the setup page',
        str_contains($ring, 'function setupCheck(') && str_contains($ring, "PUSH + '?setup=1'") && str_contains($ring, 'location.pathname.indexOf(PS) === 0')
        && str_contains($ring, 's.need && !gestured') && str_contains($ring, "ss('shg_ps') !== me") && str_contains($ring, 'sayLine(s.say)')
        && str_contains($ring, 'pushHave === false') && substr_count($ring, 'setupCheck(me);') === 1);
    check('admin-ring.js stays inside the fx1 size budget (< 40000 bytes, tests/fx1-alertbus-test.php)', strlen($ring) < 40000, (string) strlen($ring));
    $api = (string) file_get_contents(dirname(__DIR__) . '/api/alert-push.php');
    check('endpoint: CSRF before every action; the office check for a colleague; per-colleague limit',
        strpos($api, 'Security::requireCsrf();') !== false && strpos($api, 'Security::requireCsrf();') < strpos($api, "\$action === 'test'")
        && str_contains($api, 'StaffPhoneSetup::mayManage()') && str_contains($api, "rateLimit('alert_push_test_to'"));

    /* ================================================================= */
    section('9. the migration runs again cleanly');
    $sql = (string) file_get_contents(dirname(__DIR__) . '/database/upgrade-2026-11-30-ops2-phone-setup.sql');
    $sql = (string) preg_replace('/^\s*--.*$/m', '', $sql);
    $err = '';
    foreach (preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: [] as $stmt) {
        if (trim($stmt) === '') { continue; }
        try { Database::pdo()->exec($stmt); } catch (Throwable $ex) { $err .= $ex->getMessage() . ' '; }
    }
    check('idempotent: CREATE TABLE IF NOT EXISTS + INSERT IGNORE run again without error', $err === '', $err);
    check('…one phone_setup_on row, ON', (int) Database::scalar("SELECT COUNT(*) FROM settings WHERE skey = 'phone_setup_on'", [], 0) === 1
        && (string) Database::scalar("SELECT svalue FROM settings WHERE skey = 'phone_setup_on'", [], '') === '1');
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    AlertBus::$pusher = null;
    AlertBus::$recipients = null;
    $_SESSION = [];
    $restoreSettings();
    $cleanup();
    $left = (int) Database::scalar("SELECT COUNT(*) FROM admins WHERE username LIKE 'ops2ps\\_%'", [], 0)
          + (int) Database::scalar('SELECT COUNT(*) FROM counter_locations WHERE code = :c', ['c' => PS_DESK], 0)
          + (int) Database::scalar("SELECT COUNT(*) FROM push_subscriptions WHERE endpoint LIKE '%ops2-test-%' OR ua = 'ops2 test'", [], 0);
    check('cleanup: no test rows left behind', $left === 0, (string) $left);
}

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
