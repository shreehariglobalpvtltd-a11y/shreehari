<?php
/** bk1-desk-copy-test.php (1 Jan 2027) - a ticket the passenger did not get goes to the counter that cut it. No network: every send is stubbed. Test databases only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
define('META_ACCESS_TOKEN', 'BK1'); define('META_PHONE_NUMBER_ID', '555000111000777'); define('META_WABA_ID', '555000111000666'); define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
foreach (['qr', 'pdf', 'ticket', 'notify', 'waroute', 'waqueue', 'waagentroute', 'counterdesk'] as $f) { require_once INCLUDE_PATH . "/$f.php"; }
if (stripos((string) DB_NAME, 'test') === false) { exit("Refusing: not a test database.\n"); }
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ok    ' : '  FAIL  ') . $n . ($ok || $x === '' ? '' : ' - ' . $x) . "\n"; }
function tset(string $k, mixed $v): void { Settings::get('__load__'); $r = new ReflectionProperty(Settings::class, 'cache'); $c = (array) $r->getValue(); $c[$k] = ['value' => is_bool($v) ? ($v ? '1' : '0') : (string) $v, 'type' => is_bool($v) ? 'bool' : 'string', 'public' => false]; $r->setValue(null, $c); }
$desks = [['BKA', 'IN', '9000055101', '9000055102', '9000055103'], ['BKB', 'NP', '', '9800055202', '9800055203'], ['BKC', 'IN', '', '', '']];
$clean = static function () use ($desks): void {
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE pnr LIKE 'SHG-2099-903%'") as $r) { foreach (['wa_ticket_queue', 'delivery_log', 'message_logs'] as $t) { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $r['id']]); } Database::run('DELETE FROM bookings WHERE id = :b', ['b' => (int) $r['id']]); }
    foreach ($desks as $d) { Database::run('DELETE FROM counter_locations WHERE code = :c', ['c' => $d[0]]); }
    foreach (Database::fetchAll("SELECT id FROM admins WHERE username IN ('bk1clerk','bk1own')") as $r) { Database::run('DELETE FROM admin_profiles WHERE admin_id = :i', ['i' => (int) $r['id']]); Database::run('DELETE FROM admins WHERE id = :i', ['i' => (int) $r['id']]); }
    Database::run("DELETE FROM kv_store WHERE kscope = 'wa_inbound' AND (kkey LIKE '%00055%' OR kkey = '919000055900')"); };
$clean();
try {
    foreach (['whatsapp_driver' => 'cloud_api', 'wa_policy' => 'meta_only', 'aisensy_mode' => 'off', 'wa_hi_queue_on' => true, 'wa_seller_copy_on' => true, 'wa_seller_hi_on' => true, 'wa_desk_copy_on' => true, 'wa_cloud_fallback_on' => false, 'wa_global_daily_cap' => '0', 'wa_route_on' => true, 'whatsapp_default_country' => '91', 'company_whatsapp' => '919000055900'] as $k => $v) { tset($k, $v); }
    $sent = [];
    WaRoute::$transport = static function (string $to, string $t, ?string $i) use (&$sent): array { $sent[] = [$to, $t]; return ['success' => true, 'message_id' => 'wamid.BK' . count($sent), 'error' => '']; };
    WaAgentRoute::$transport = static function (string $to, string $t, ?string $i, ?array $u) use (&$sent): array { $sent[] = [$to, $t]; return ['success' => true, 'message_id' => 'wamid.BR' . count($sent), 'error' => '']; };
    $GLOBALS['WA_GRAPH_HOOK'] = static function (string $to) use (&$sent): array { $sent[] = [$to, 'graph']; return ['success' => true, 'message_id' => 'wamid.BG' . count($sent), 'error' => '']; };
    WaAgentRoute::$pusher = static fn(): int => 0;
    foreach ($desks as $d) { Database::insert('counter_locations', ['code' => $d[0], 'name' => 'Bk ' . $d[0], 'country' => $d[1], 'whatsapp' => $d[2], 'incharge_phone' => $d[3], 'phone' => $d[4], 'is_active' => 1]); }
    CounterDesk::flush();
    $adm = static fn(string $u, ?string $ph): int => (int) Database::insert('admins', ['username' => $u, 'password_hash' => 'x', 'full_name' => $u, 'role' => 'counter', 'phone' => $ph, 'is_active' => 1]);
    $clerk = $adm('bk1clerk', null); $own = $adm('bk1own', '9000055301'); WaAgentRoute::reset();
    $n = 0; $mk = static function (string $code, string $src, ?int $sold, string $ph = '9000055401') use (&$n): array { $n++; $i = (int) Database::insert('bookings', ['pnr' => sprintf('SHG-2099-903%02d', $n), 'contact_phone' => $ph, 'contact_country_code' => '91', 'status' => 'confirmed', 'total_amount' => 2200, 'source' => $src, 'sold_by_admin_id' => $sold, 'counter_code' => $code]); return Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => $i]) ?? []; };
    $open = static fn(string $p) => Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('wa_inbound', :k, :v, 'bk1') ON DUPLICATE KEY UPDATE kvalue = VALUES(kvalue)", ['k' => $p, 'v' => (string) time()]);

    $a = $mk('BKA', 'counter', $clerk);
    check("clerk without a number: the counter's WhatsApp", WaQueue::sellerPhone($a) === '919000055101', WaQueue::sellerPhone($a));
    check("clerk with a number: still the clerk's own", WaQueue::sellerPhone($mk('BKA', 'counter', $own)) === '919000055301');
    check('a Nepal counter without WhatsApp: its in-charge, on +977', WaQueue::sellerPhone($mk('BKB', 'counter', $clerk)) === '9779800055202');
    $c = $mk('BKC', 'counter', $clerk); check('a counter without any number: the office', WaQueue::sellerPhone($c) === '919000055900', WaQueue::sellerPhone($c));
    check('a website sale: nobody', WaQueue::sellerPhone($mk('', 'web', null)) === '');
    tset('wa_desk_copy_on', false); check('switch off: as before', WaQueue::sellerPhone($a) === ''); tset('wa_desk_copy_on', true);

    $due = static function (array $b): void { WaAgentRoute::onConfirmed($b); Database::run('UPDATE delivery_log SET deadline_at = NOW() - INTERVAL 1 SECOND, created_at = NOW() - INTERVAL 1 HOUR WHERE booking_id = :b', ['b' => (int) $b['id']]); WaAgentRoute::tick(500); };
    $q = static fn(array $b, string $p): string => (string) Database::scalar('SELECT CONCAT(role, "/", status) FROM wa_ticket_queue WHERE booking_id = :b AND phone = :p', ['b' => (int) $b['id'], 'p' => $p], '');
    $sent = []; $due($a); check('closed window: nothing is sent, it waits for the counter', $sent === [] && $q($a, '919000055101') === 'seller/pending', json_encode($sent) . $q($a, '919000055101'));
    $open('919000055101'); $sent = []; $r = WaQueue::onInbound('919000055101', 'hi', 'meta'); check("the counter writes hi: its ticket comes, and only to it", $r >= 1 && $q($a, '919000055101') === 'seller/sent' && array_filter($sent, static fn($s) => $s[0] !== '919000055101') === [], $r . json_encode($sent));
    $sent = []; WaQueue::onInbound('919000055101', 'hi', 'meta'); check('a second hi repeats nothing', $sent === [], json_encode($sent));
    $b = $mk('BKA', 'counter', $clerk); $sent = []; $due($b); check('open window: the counter gets it at once, with the passenger number', count($sent) === 1 && $sent[0][0] === '919000055101' && str_contains($sent[0][1], '9000055401') && $q($b, '919000055101') === 'seller/sent', json_encode($sent));
    $sent = []; WaAgentRoute::exhaust($b); WaAgentRoute::tick(500); check('once per ticket', $sent === []);
    $open('9779800055202'); $sent = []; WaQueue::onInbound('9779800055202', 'hi', 'meta'); check("another counter's hi brings only its own ticket", count(array_unique(array_column($sent, 0))) === 1 && $sent[0][0] === '9779800055202', json_encode($sent));
    $open('919000055999'); $sent = []; check('a stranger gets nothing', WaQueue::onInbound('919000055999', 'hi', 'meta') === 0 && $sent === []);
    $x = $mk('BKA', 'counter', $clerk, '0000000000'); $sent = []; WaQueue::sellerNow($x); check('no passenger number: the counter copy goes now', count($sent) === 1 && $sent[0][0] === '919000055101', json_encode($sent));
    /* review: never a paid template to a counter, a closed counter, a busy office */
    tset('wa_cloud_fallback_on', true); tset('whatsapp_template_name', 'shg_ticket_image'); Database::run("DELETE FROM kv_store WHERE kscope = 'wa_inbound' AND kkey = '919000055101'");
    $y = $mk('BKA', 'counter', $clerk, '0000000000'); $sent = []; WaQueue::sellerNow($y); check('closed window: nothing paid goes to the counter, it waits', $sent === [] && $q($y, '919000055101') === 'seller/pending' && !Database::exists('SELECT 1 FROM wa_outbox WHERE booking_id = :b', ['b' => (int) $y['id']]), json_encode($sent) . $q($y, '919000055101'));
    WaQueue::recordSent((int) $y['id'], (string) $y['pnr'], '919000055101', 'seller', 'meta free', 'wamid.BKFAIL'); $sent = []; check('Meta fails it later: back to waiting, no template', WaQueue::onMetaFailed('wamid.BKFAIL', 131047) === false && $sent === [] && $q($y, '919000055101') === 'seller/pending', json_encode($sent) . $q($y, '919000055101'));
    require_once INCLUDE_PATH . '/wasend.php'; $o = WaSend::ticket((string) $y['id'], ['to' => '919000055101', 'role' => 'seller', 'free_only' => true, 'purpose' => 'desk_copy', 'now' => false]); $or = Database::fetch('SELECT tpl_name, purpose, body FROM wa_outbox WHERE id = :i', ['i' => (int) $o['id']]);
    check('its outbox row has no paid template to fall back to', $or !== null && (string) $or['tpl_name'] === '' && !WaSend::genericAllowed((string) $or['purpose'], (string) $or['body']), json_encode($or)); Database::run('DELETE FROM wa_outbox WHERE booking_id = :b', ['b' => (int) $y['id']]);
    $g = []; WaSend::$http = static function (string $url, array $body) use (&$g): array { $g[] = (string) json_encode($body); return ['http' => 200, 'body' => json_encode(['messages' => [['id' => 'wamid.BKOB' . count($g)]]]), 'error' => '']; };
    $open('919000055101'); WaQueue::sellerHi('919000055101'); check("the counter's hi through the outbox: sent once, free, recorded", $q($y, '919000055101') === 'seller/sent' && count(array_filter($g, static fn($t) => str_contains($t, 'template'))) === 0, $q($y, '919000055101') . implode('', $g));
    $gn = count($g); $wm = (string) Database::scalar('SELECT wamid FROM wa_ticket_queue WHERE booking_id = :b AND role = \'seller\'', ['b' => (int) $y['id']], ''); Database::run("DELETE FROM kv_store WHERE kscope = 'wa_inbound' AND kkey = '919000055101'"); WaQueue::onMetaFailed($wm, 131047); WaSend::refresh(); WaSend::drain(5, 5);
    check('Meta fails it later: refresh and drain send nothing paid', count($g) === $gn && $q($y, '919000055101') === 'seller/pending', $q($y, '919000055101') . implode('', array_slice($g, $gn)));
    $open('919000055101'); WaQueue::sellerHi('919000055101'); check('the next hi brings it again', $q($y, '919000055101') === 'seller/sent', $q($y, '919000055101') . (string) Database::scalar('SELECT last_error FROM wa_ticket_queue WHERE booking_id = :b', ['b' => (int) $y['id']], '')); Database::run('DELETE FROM wa_outbox WHERE booking_id IN (SELECT id FROM bookings WHERE pnr LIKE \'SHG-2099-903%\')');
    tset('wa_cloud_fallback_on', false);
    $old = $mk('BKC', 'counter', $clerk); for ($i = 0; $i < 34; $i++) { $mk('BKA', 'counter', $clerk); }
    $open('919000055900'); $sent = []; WaQueue::onInbound('919000055900', 'hi', 'meta'); check("the office's hi reaches its ticket behind 34 newer ones", $q($old, '919000055900') === 'seller/sent' && array_filter($sent, static fn($s) => $s[0] !== '919000055900') === [], $q($old, '919000055900') . json_encode(array_column($sent, 0)));
    Database::run("UPDATE counter_locations SET is_active = 0 WHERE code = 'BKA'"); CounterDesk::flush(); check('a closed counter: the office, not the old number', WaQueue::sellerPhone($a) === '919000055900', WaQueue::sellerPhone($a));
} catch (Throwable $e) { check('no error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()); }
$clean(); echo "\n$pass ok, $fail failed\n"; exit($fail ? 1 : 0);
