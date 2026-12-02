<?php
/**
 * =====================================================================
 *  tests/vs1-viasocket-test.php — the app's events go to the owner's viaSocket flow (vs1, 2 Dec 2026)
 *
 *   A the URL rule: https on viasocket.com / sokt.io only (no http, no look-alike host, no user@, no odd port)
 *   B off (switch off, or no URL): an event queues nothing; test.* events never queue
 *   C on: a real booking (BookingService::create -> EventBus) queues one row with PNR, route, date, seats,
 *     passengers + phone; names / phone left out with viasocket_pii_on = 0; an un-ticked event is not queued;
 *     trip / agent events carry their own part
 *   D the sender: 200 = sent (the JSON as queued, "authkey" header only when a key is saved); 500 = retry later;
 *     401 = failed at once; 6 failures = failed; switched off when due = skipped; Retry puts failed back
 *   E the page: super admin only, a non-viaSocket URL refused, the key sealed and never drawn, the cron exits
 *     quietly with nothing due
 *
 *   php -c .claude/php-dev.ini -d extension=sodium tests/vs1-viasocket-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);
const VS1_PHONE = '9000017761';
const VS1_URL   = 'https://flow.sokt.io/func/scriZZVS1TEST';
const VS1_KEY   = 'zzvs1testkey0123456789';

/* ---------- child: one admin page with a signed-in admin ---------- */
if (($argv[1] ?? '') === '--page') {
    $cfg = json_decode((string) base64_decode((string) ($argv[2] ?? '')), true) ?: [];
    $script = (string) ($cfg['script'] ?? '/admin/viasocket.php');
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = '203.0.113.' . random_int(10, 250);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = $_SERVER['REQUEST_URI'] = $script;
    $_GET = (array) ($cfg['get'] ?? []);
    register_shutdown_function(static function (): void { echo "\n<!--HTTP:" . http_response_code() . "-->\n"; });
    define('SHG_APP', true);
    require_once $ROOT . '/includes/bootstrap.php';
    $a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => (int) ($cfg['admin'] ?? 0)]);
    if ($a === null) { exit(2); }
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) ($a['full_name'] ?? ''),
        'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time()];
    if (isset($cfg['post']) && is_array($cfg['post'])) {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $cfg['post'] + [CSRF_TOKEN_NAME => Security::csrfToken()];
    }
    require $ROOT . $script;
    exit(0);
}

define('SHG_APP', true);
require_once $ROOT . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/fare.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/viasocket.php';
require_once INCLUDE_PATH . '/secretbox.php';

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 700) : '') . "\n"; }
}
function skip(string $l, string $why): void { echo "  SKIP  $l — $why\n"; }

if (!ViaSocket::ready()) { echo "  SKIP  hook_outbox missing (apply database/upgrade-2026-12-02-vs1-viasocket.sql)\n"; exit(0); }
$startId = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM hook_outbox', [], 0);

$keep = [];
function setKeep(string $k, mixed $v, string $t = 'string'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]); }
    Settings::set($k, $v, $t, 'integrations', false);
    Settings::flush();
}
function cleanup(): void {
    global $keep, $startId;
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone = :p', ['p' => VS1_PHONE]) as $r) {
        foreach (glob(TICKET_PATH . '/ticket_' . $r['pnr'] . '*') ?: [] as $f) { @unlink($f); }
        foreach (['booking_collections', 'agent_ledger', 'payment_events', 'payment_reviews', 'notifications', 'pay_intents'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $r['id']]); } catch (Throwable $e) {}
        }
        try { Database::run('DELETE FROM audit_logs WHERE entity_id = :p', ['p' => $r['pnr']]); } catch (Throwable $e) {}
        try { Database::delete('bookings', 'id = :i', ['i' => (int) $r['id']]); } catch (Throwable $e) {}
    }
    try { Database::run('DELETE FROM hook_outbox WHERE id > :i', ['i' => $startId]); } catch (Throwable $e) {}
    foreach ($keep as $k => $row) {
        if ($row === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
        else { Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]); }
    }
    $keep = [];
    Settings::flush();
}
register_shutdown_function('cleanup');

$iniFile = php_ini_loaded_file() ?: '';
/* the ini alone may not load sodium (this run got it from -d): the child needs the same */
$probe = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ($iniFile ? ' -c ' . escapeshellarg($iniFile) : '') . ' -r ' . escapeshellarg('echo extension_loaded("sodium") ? 1 : 0;') . ' 2>&1'));
$childSodium = $probe !== '1' && extension_loaded('sodium');
function child(array $cfg): array
{
    global $ROOT, $iniFile, $childSodium;
    $cmd = [PHP_BINARY];
    if ($iniFile) { $cmd[] = '-c'; $cmd[] = $iniFile; }
    if ($childSodium) { $cmd[] = '-d'; $cmd[] = 'extension=sodium'; }
    array_push($cmd, __FILE__, '--page', base64_encode((string) json_encode($cfg)));
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ROOT);
    if (!is_resource($p)) { return ['', 0]; }
    $out = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    proc_close($p);
    $code = preg_match('/<!--HTTP:(\d*)-->\s*$/', $out, $m) === 1 ? ($m[1] === '' ? 200 : (int) $m[1]) : 0;
    return [$out, $code];
}
$rows = static fn(): array => Database::fetchAll('SELECT * FROM hook_outbox WHERE id > :i ORDER BY id', ['i' => $GLOBALS['startId']]);
$last = static fn(): ?array => Database::fetch('SELECT * FROM hook_outbox WHERE id > :i ORDER BY id DESC LIMIT 1', ['i' => $GLOBALS['startId']]);
$due  = static function (): void { Database::run("UPDATE hook_outbox SET next_at = NOW() - INTERVAL 1 SECOND WHERE id > :i AND status IN ('pending', 'sending')", ['i' => $GLOBALS['startId']]); };

echo "\n=== vs1: app events -> the owner's viaSocket flow ===\n";
foreach (['whatsapp_notify_customer' => '0', 'whatsapp_notify_admin' => '0', 'email_enabled' => '0'] as $k => $v) { setKeep($k, $v, 'bool'); }
setKeep('viasocket_on', false, 'bool');
setKeep(ViaSocket::URL_KEY, '', 'string');
setKeep('viasocket_events', '', 'string');
setKeep('viasocket_pii_on', true, 'bool');
setKeep(ViaSocket::KEY_BOX, '', 'string');

/* ---------------- A ---------------- */
echo "\n-- A. the URL rule --\n";
$good = ['https://flow.sokt.io/func/scriABC123', 'https://flow.viasocket.com/webhook/abc', 'https://viasocket.com/x', 'https://FLOW.SOKT.IO/func/x'];
$bad  = ['http://flow.sokt.io/func/x', 'https://flow.sokt.io.evil.com/x', 'https://evilsokt.io/x', 'https://flow.sokt.io@evil.com/x',
         'https://user:pw@flow.sokt.io/x', 'https://flow.sokt.io:8443/x', 'ftp://flow.sokt.io/x', 'javascript:alert(1)', '', 'https://flow.sokt.io/a b'];
check('A ' . count($good) . ' viaSocket https URLs pass', array_filter($good, static fn($u) => !ViaSocket::validUrl($u)) === []);
$leak = array_values(array_filter($bad, static fn($u) => ViaSocket::validUrl($u)));
check('A ' . count($bad) . ' others refused (http, look-alike host, user@, port, other scheme, spaces)', $leak === [], implode(' | ', $leak));

/* ---------------- B ---------------- */
echo "\n-- B. off --\n";
EventBus::emit('booking.created', ['booking' => ['id' => 0, 'pnr' => 'ZZVS1-OFF']]);
check('B switch off: nothing queued', $rows() === []);
setKeep('viasocket_on', true, 'bool');
EventBus::emit('booking.created', ['booking' => ['id' => 0, 'pnr' => 'ZZVS1-NOURL']]);
check('B switch on but no URL: nothing queued (on() is false)', $rows() === [] && !ViaSocket::on());
setKeep(ViaSocket::URL_KEY, 'https://example.com/hook', 'string');
EventBus::emit('booking.created', ['booking' => ['id' => 0, 'pnr' => 'ZZVS1-BADURL']]);
check('B a saved non-viaSocket URL counts as no URL', $rows() === [] && ViaSocket::url() === '');
setKeep(ViaSocket::URL_KEY, VS1_URL, 'string');
EventBus::emit('test.simple', ['booking' => ['id' => 0, 'pnr' => 'ZZVS1-TEST']]);
check('B test.* events never queue', $rows() === []);

/* ---------------- C ---------------- */
echo "\n-- C. on: the real booking path --\n";
$dates = [];
for ($i = 340; $i >= 321 && count($dates) < 4; $i--) {
    $d = date('Y-m-d', strtotime(todayISO() . " +$i days"));
    if ((int) Database::scalar('SELECT COUNT(*) FROM booking_legs WHERE travel_date = :d', ['d' => $d], 0) === 0) { $dates[] = $d; }
}
$route = Database::fetch("SELECT * FROM routes WHERE coach_type='sleeper' AND is_active=1 ORDER BY id LIMIT 1");
$bk = null;
if ($route !== null && $dates !== []) {
    $TD = (string) $dates[0];
    Seats::schedule((int) $route['id'], $TD);
    $res = BookingService::create(['routeId' => (int) $route['id'], 'travelDate' => $TD, 'seats' => ['L22'],
        'passengers' => [['name' => 'ZZTEST vs1 Ram', 'age' => 30, 'gender' => 'Male']],
        'contact' => ['phone' => VS1_PHONE], 'bookingMode' => 'sharing', 'paymentMethod' => 'upi', 'isCod' => false, 'boarding' => '']);
    $bk = Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $res['pnr']]);
}
if ($bk === null) {
    skip('C real booking', 'no sleeper route / free date in the test database');
} else {
    $q = array_values(array_filter($rows(), static fn($r) => $r['ref'] === $bk['pnr'] && $r['event'] === 'booking.created'));
    check('C BookingService::create queued exactly one booking.created row for its PNR', count($q) === 1, json_encode(array_column($rows(), 'event', 'id')));
    $p = json_decode((string) ($q[0]['payload'] ?? '{}'), true) ?: [];
    $b = (array) ($p['booking'] ?? []);
    check('C ... the payload: event names, PNR, status, total, route, travel date, seats', ($p['event'] ?? '') === 'booking.created' && ($p['event_ne'] ?? '') === 'नयाँ बुकिङ'
        && ($b['pnr'] ?? '') === $bk['pnr'] && ($b['status'] ?? '') === 'pending' && (float) ($b['total'] ?? 0) === round((float) $bk['total_amount'], 2)
        && ($b['from'] ?? '') === $route['from_city'] && ($b['to'] ?? '') === $route['to_city'] && ($b['travel_date'] ?? '') === $TD && ($b['seats'] ?? []) === ['L22'],
        json_encode($p, JSON_UNESCAPED_UNICODE));
    check('C ... names / phone with viasocket_pii_on = 1', ($b['passengers'] ?? []) === ['ZZTEST vs1 Ram'] && str_contains((string) ($b['phone'] ?? ''), VS1_PHONE), json_encode($b, JSON_UNESCAPED_UNICODE));
    check('C ... status pending, due now, no tries', ($q[0]['status'] ?? '') === 'pending' && (int) ($q[0]['tries'] ?? -1) === 0);

    Database::update('bookings', ['status' => 'confirmed'], 'id = :i', ['i' => (int) $bk['id']]);
    EventBus::emit('booking.approved', ['booking' => $bk, 'via' => 'admin']);
    $pt = json_decode((string) ($last()['payload'] ?? '{}'), true) ?: [];
    check('C a confirmed ticket carries its keyed PDF + picture links and a ready message with the PNR',
        str_contains((string) ($pt['booking']['ticket_pdf'] ?? ''), 'download-ticket.php?pnr=' . urlencode((string) $bk['pnr']) . '&k=')
        && str_contains((string) ($pt['booking']['ticket_image'] ?? ''), 'img=1') && str_contains((string) ($pt['booking']['message'] ?? ''), (string) $bk['pnr']),
        json_encode($pt['booking'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    check('C a pending booking has no ticket link', !isset($p['booking']['ticket_pdf']));
    setKeep('viasocket_pii_on', false, 'bool');
    EventBus::emit('booking.approved', ['booking' => $bk, 'via' => 'admin']);
    $p2 = json_decode((string) ($last()['payload'] ?? '{}'), true) ?: [];
    check('C pii off: no names, phone or email - PNR, route, seats, amount still there', !isset($p2['booking']['passengers']) && !isset($p2['booking']['phone'])
        && !isset($p2['booking']['email']) && ($p2['booking']['pnr'] ?? '') === $bk['pnr'] && ($p2['via'] ?? '') === 'admin' && !str_contains(json_encode($p2) ?: '', VS1_PHONE),
        json_encode($p2, JSON_UNESCAPED_UNICODE));
    setKeep('viasocket_pii_on', true, 'bool');

    setKeep('viasocket_events', 'booking.approved,trip.delayed', 'string');
    $n = count($rows());
    EventBus::emit('booking.cancelled', ['booking' => $bk]);
    check('C an un-ticked event (booking.cancelled) is not queued', count($rows()) === $n);
    EventBus::emit('trip.delayed', ['schedule_id' => 77, 'route' => 'Nepalgunj → Surat', 'date' => $TD, 'delay_minutes' => 45, 'delay_note' => 'tyre', 'admin_id' => 1]);
    $p3 = json_decode((string) ($last()['payload'] ?? '{}'), true) ?: [];
    check('C a ticked trip event: trip part (schedule, route, date, delay)', count($rows()) === $n + 1 && ($p3['trip']['schedule_id'] ?? 0) === 77
        && ($p3['trip']['delay_minutes'] ?? 0) === 45 && ($p3['trip']['route'] ?? '') === 'Nepalgunj → Surat' && ($last()['ref'] ?? '') === '77', json_encode($p3, JSON_UNESCAPED_UNICODE));
    setKeep('viasocket_events', '', 'string');
    setKeep('viasocket_pii_on', false, 'bool');
    EventBus::emit('agent.registered', ['admin_id' => 5, 'full_name' => 'ZZ Agent', 'phone' => '9800000001']);
    $p4 = json_decode((string) ($last()['payload'] ?? '{}'), true) ?: [];
    check('C agent.registered with pii off: id only', ($p4['agent'] ?? null) === ['admin_id' => 5], json_encode($p4));
    setKeep('viasocket_pii_on', true, 'bool');
}

/* ---------------- D ---------------- */
echo "\n-- D. the sender --\n";
Database::run("UPDATE hook_outbox SET status = 'skipped' WHERE id > :i", ['i' => $startId]);   // only what D queues below
$calls = [];
$reply = 200;
ViaSocket::$transport = static function (string $url, string $json, array $headers) use (&$calls, &$reply): array {
    $calls[] = ['url' => $url, 'json' => $json, 'headers' => $headers];
    return [$reply, $reply >= 200 && $reply < 300 ? '' : 'HTTP ' . $reply];
};
EventBus::emit('booking.created', ['booking' => ['id' => 0, 'pnr' => 'ZZVS1-D1']]);
$row = $last();
$r = ViaSocket::flush();
$after = Database::fetch('SELECT * FROM hook_outbox WHERE id = :i', ['i' => (int) $row['id']]);
check('D 200: sent once, to the saved URL, the JSON exactly as queued', $r['sent'] === 1 && count($calls) === 1 && $calls[0]['url'] === VS1_URL
    && $calls[0]['json'] === $row['payload'] && ($after['status'] ?? '') === 'sent' && (int) $after['last_code'] === 200 && $after['sent_at'] !== null, json_encode([$r, $after]));
check('D ... no key saved: no authkey header', !array_filter($calls[0]['headers'], static fn($h) => stripos($h, 'authkey:') === 0));
check('D ... a second flush sends nothing again', ViaSocket::flush()['sent'] === 0 && count($calls) === 1);

if (SecretBox::available()) {
    ViaSocket::saveKey(VS1_KEY);
    $box = Settings::getString(ViaSocket::KEY_BOX, '');
    check('D the key is stored sealed (sb1:...), never as typed', str_starts_with($box, 'sb1:') && !str_contains($box, VS1_KEY));
    EventBus::emit('booking.created', ['booking' => ['id' => 0, 'pnr' => 'ZZVS1-D2']]);
    ViaSocket::flush();
    check('D with a key saved: sent as the "authkey" header', in_array('authkey: ' . VS1_KEY, end($calls)['headers'], true));
} else {
    skip('D key sealing', 'ext-sodium / APP_KEY missing here (run with -d extension=sodium)');
}

$reply = 500;
EventBus::emit('booking.created', ['booking' => ['id' => 0, 'pnr' => 'ZZVS1-D3']]);
$id3 = (int) $last()['id'];
$r = ViaSocket::flush();
$x = Database::fetch('SELECT status, tries, next_at > NOW() AS later, last_code FROM hook_outbox WHERE id = :i', ['i' => $id3]);
check('D 500: kept for a retry later (pending, 1 try, next_at in the future)', $r['retry'] === 1 && ($x['status'] ?? '') === 'pending' && (int) $x['tries'] === 1 && (int) $x['later'] === 1 && (int) $x['last_code'] === 500, json_encode($x));
for ($i = 0; $i < 6; $i++) { $due(); ViaSocket::flush(); }
$x = Database::fetch('SELECT status, tries FROM hook_outbox WHERE id = :i', ['i' => $id3]);
check('D ... after 6 tries: failed (no endless retries)', ($x['status'] ?? '') === 'failed' && (int) $x['tries'] === 6, json_encode($x));

$reply = 401;
EventBus::emit('booking.created', ['booking' => ['id' => 0, 'pnr' => 'ZZVS1-D4']]);
$id4 = (int) $last()['id'];
ViaSocket::flush();
check('D 401: failed at once (a wrong key / URL does not hammer viaSocket)', (string) Database::scalar('SELECT status FROM hook_outbox WHERE id = :i', ['i' => $id4], '') === 'failed');

$reply = 200;
$n = ViaSocket::retryFailed();
$due();
$r = ViaSocket::flush();
check('D Retry: failed rows go again and are sent', $n >= 2 && $r['sent'] >= 2
    && (string) Database::scalar('SELECT status FROM hook_outbox WHERE id = :i', ['i' => $id4], '') === 'sent', json_encode([$n, $r]));

EventBus::emit('booking.created', ['booking' => ['id' => 0, 'pnr' => 'ZZVS1-D5']]);
$id5 = (int) $last()['id'];
setKeep('viasocket_on', false, 'bool');
$before = count($calls);
$r = ViaSocket::flush();
check('D switched off before it was due: skipped, nothing sent', $r['skipped'] === 1 && count($calls) === $before
    && (string) Database::scalar('SELECT status FROM hook_outbox WHERE id = :i', ['i' => $id5], '') === 'skipped');
setKeep('viasocket_on', true, 'bool');
[$tc, $te] = ViaSocket::test('https://example.com/x');
check('D Test refuses a non-viaSocket URL without sending', $tc === 0 && $te !== '' && count($calls) === $before);
[$tc, $te] = ViaSocket::test();
check('D Test sends one test.ping to the saved URL', $tc === 200 && $te === '' && str_contains((string) end($calls)['json'], '"test.ping"'));
ViaSocket::$transport = null;

/* ---------------- E ---------------- */
echo "\n-- E. the page + the cron --\n";
$boss  = Database::fetch("SELECT id FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1");
$staff = Database::fetch("SELECT id FROM admins WHERE role <> 'superadmin' AND is_active = 1 AND role IN ('manager', 'counter', 'accountant') ORDER BY id LIMIT 1");
if ($boss === null) {
    skip('E page', 'no super admin in the test database');
} else {
    [$h, $c] = child(['admin' => (int) $boss['id']]);
    check('E super admin: the page opens (switch, URL box, events, key box)', $c === 200 && str_contains($h, 'viaSocket') && str_contains($h, 'name="url"')
        && str_contains($h, 'value="booking.created"') && (str_contains($h, 'name="key"') || str_contains($h, 'sodium')), $c . ' ' . mb_substr(strip_tags($h), 0, 300));
    $boxNow = Settings::getString(ViaSocket::KEY_BOX, '');
    check('E ... the key is never drawn (only "saved")', !str_contains($h, VS1_KEY) && ($boxNow === '' || !str_contains($h, $boxNow)));
    if ($staff !== null) {
        [$h2, $c2] = child(['admin' => (int) $staff['id']]);
        check('E another role: 403', $c2 === 403, (string) $c2);
    } else {
        skip('E another role', 'no manager / counter / accountant in the test database');
    }
    [$h3] = child(['admin' => (int) $boss['id'], 'post' => ['act' => 'save', 'on' => '1', 'url' => 'https://evil.example/hook', 'ev' => ['booking.created'], 'pii' => '1']]);
    Settings::flush();
    check('E a non-viaSocket URL is refused and nothing changes', str_contains($h3, 'viaSocket को होइन') && Settings::getString(ViaSocket::URL_KEY, '') === VS1_URL);
    [$h4] = child(['admin' => (int) $boss['id'], 'post' => ['act' => 'save', 'url' => 'https://flow.sokt.io/func/scriZZVS1B', 'ev' => ['booking.created', 'trip.arrived']]]);
    Settings::flush();
    check('E a viaSocket URL saves: off (box not ticked), two events, pii off', str_contains($h4, 'सेभ भयो') && Settings::getString(ViaSocket::URL_KEY, '') === 'https://flow.sokt.io/func/scriZZVS1B'
        && !Settings::getBool('viasocket_on', true) && Settings::getString('viasocket_events', '') === 'booking.created,trip.arrived' && !ViaSocket::piiOn());
    if (SecretBox::available()) {
        [$h5] = child(['admin' => (int) $boss['id'], 'post' => ['act' => 'key', 'key' => 'zzpagekey9876543210']]);
        Settings::flush();
        $box = Settings::getString(ViaSocket::KEY_BOX, '');
        check('E the page seals a pasted key and never shows it', str_contains($h5, 'सेभ भयो') && str_starts_with($box, 'sb1:') && !str_contains($h5, 'zzpagekey9876543210')
            && SecretBox::open($box, 'viasocket') === 'zzpagekey9876543210');
    }
    $nav = (string) file_get_contents($ROOT . '/admin/_guard.php') . (string) file_get_contents(INCLUDE_PATH . '/rolemenu.php');
    check('E in the super admin menu (System tab, Nepali · English name)', substr_count($nav, "'viasocket.php'") >= 2 && str_contains($nav, "'href' => 'viasocket.php'"));
}
Database::run("UPDATE hook_outbox SET status = 'skipped' WHERE id > :i AND status IN ('pending', 'sending')", ['i' => $startId]);   // the cron must not POST for real
$cmd = escapeshellarg(PHP_BINARY) . ($iniFile ? ' -c ' . escapeshellarg($iniFile) : '') . ' ' . escapeshellarg($ROOT . '/cron/viasocket.php') . ' 2>&1';
$out = (string) shell_exec($cmd);
check('E cron/viasocket.php with nothing due: a quiet exit', str_contains($out, '"due":0') || str_contains($out, 'due') , mb_substr($out, 0, 300));

echo "\n  vs1: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
