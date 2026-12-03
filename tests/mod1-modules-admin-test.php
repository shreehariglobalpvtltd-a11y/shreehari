<?php
/**
 * =====================================================================
 *  mod1-modules-admin-test.php — Part 5 without a server (3 Dec 2026, mod1).
 *
 *    - the migration applies twice without an error (idempotent) and seeds
 *      bus (on, informational) + parcel / tour / truck (off) and modules_on = 0
 *    - every ModuleError code is in ApiV2::ERRORS and docs/api-v2/ERRORS.md;
 *      every Part 5 route is behind modules_on; easy-settings lists modules_on (def off)
 *    - quote maths on ServiceModules::quoteWith (pure): 0.5 kg steps, size / divisor,
 *      divisor empty = weight only, NPR rounding, max kg
 *    - the status table: every status has moves, delivered / cancelled are final
 *    - admin/modules.php: counter refused; modules_on OFF = nothing written; manager
 *      opens / closes a module (audited) but cannot set rates / terms; super-admin
 *      saves them (audited), a bad number is refused; no CSRF = nothing written
 *    - admin/orders.php: agent refused; counter sees the order, "paid" needs a
 *      transaction number, a typed one works (audited + event); counter cannot cancel
 *
 *  Local *test* database only. Every row / setting it touches is put back, also
 *  from a shutdown function. Nothing is sent anywhere.
 *
 *     php -c .claude/php-dev.ini tests/mod1-modules-admin-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

if (($argv[1] ?? '') === '--child') {
    $cfg  = json_decode((string) base64_decode((string) ($argv[2] ?? '')), true) ?: [];
    $post = (array) ($cfg['post'] ?? []);
    $page = (string) ($cfg['page'] ?? 'modules.php');
    $_SERVER['REQUEST_METHOD'] = $post === [] ? 'GET' : 'POST';
    $_SERVER['SCRIPT_NAME']    = '/admin/' . $page;
    $_SERVER['REQUEST_URI']    = '/admin/' . $page;
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_GET = (array) ($cfg['get'] ?? []);
    define('SHG_APP', true);
    require_once dirname(__DIR__) . '/includes/bootstrap.php';
    $a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => (int) ($cfg['admin'] ?? 0)]);
    if ($a === null) { fwrite(STDERR, "no admin\n"); exit(2); }
    $_SESSION[ADMIN_SESSION_KEY] = [
        'id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) ($a['full_name'] ?? ''),
        'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time(), 'qk_ok' => true,
    ];
    if ($post !== []) {
        $_POST = $post;
        if (empty($cfg['no_csrf'])) {
            $_POST[CSRF_TOKEN_NAME] = Security::csrfToken();
        }
    }
    require dirname(__DIR__) . '/admin/' . basename($page);
    exit(0);
}

define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/apiv2.php';
require_once INCLUDE_PATH . '/servicemodules.php';

echo "\n=== mod1 modules: migration, quote maths, admin pages ===\n\n";
if (!defined('DB_NAME') || !str_contains((string) DB_NAME, 'test') || (defined('APP_ENV') && APP_ENV === 'production')) {
    echo "  SKIP  needs a *test* database and a non-production APP_ENV\n0 passed, 0 failed\n";
    exit(0);
}
$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l\n"; } else { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 400) : '') . "\n"; }
}
function page(array $cfg): string {
    $ini = php_ini_loaded_file();
    $cmd = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__)
         . ' --child ' . escapeshellarg(base64_encode((string) json_encode($cfg)));
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) { return ''; }
    $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    return $out;
}
function setS(string $k, string $v, string $t = 'string'): void { Settings::set($k, $v, $t, $t === 'bool' ? 'api_v2' : 'modules', false); Settings::flush(); }
function sval(string $k): ?string { $v = Database::scalar('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k], null); return $v === null ? null : (string) $v; }
function modOn(string $c): int { return (int) Database::scalar('SELECT enabled FROM service_modules WHERE code = :c', ['c' => $c], -1); }

$ROOT = dirname(__DIR__);
$SQL  = 'database/upgrade-2026-12-03-mod1-modules-orders.sql';

/* ---------------- migration ---------------- */
$run = static function () use ($ROOT, $SQL): array {
    $ini = php_ini_loaded_file();
    $cmd = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg($ROOT . '/tests/apply-sql.php') . ' ' . escapeshellarg($ROOT . '/' . $SQL);
    exec($cmd . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
};
[$c1, $o1] = $run();
[$c2, $o2] = $run();
check('migration applies (1st run)', $c1 === 0 && !str_contains($o1, 'ERR'), $o1);
check('migration applies again (idempotent)', $c2 === 0 && !str_contains($o2, 'ERR'), $o2);
$sql = (string) file_get_contents($ROOT . '/' . $SQL);
check('migration starts with a -- ROLLBACK: block', str_starts_with($sql, '-- ROLLBACK:'));
$commentSemis = array_filter(preg_split('/\r?\n/', $sql), static fn(string $l): bool => str_starts_with(ltrim($l), '--') && str_contains($l, ';'));
check('no semicolon inside a comment (the applier splits on ;)', $commentSemis === [], implode(' | ', $commentSemis));
check('no DROP / ALTER / DELETE / UPDATE statement in the migration', preg_match('/^\s*(DROP|ALTER|DELETE|UPDATE|TRUNCATE)\b/mi', (string) preg_replace('/^\s*--.*$/m', '', $sql)) !== 1);
ServiceModules::ready();
$mods = array_column(ServiceModules::all(), null, 'code');
check('seeded: bus, parcel, tour, truck', isset($mods['bus'], $mods['parcel'], $mods['tour'], $mods['truck']));
check('modules_on row exists (bool, api_v2)', Database::exists("SELECT 1 FROM settings WHERE skey = 'modules_on' AND stype = 'bool' AND sgroup = 'api_v2'"));
foreach (['parcel_rate_base_inr', 'parcel_rate_per_kg_inr', 'parcel_rate_vol_divisor', 'parcel_rate_max_kg', 'parcel_terms_ne', 'parcel_terms_en'] as $k) {
    check("setting row $k exists", sval($k) !== null);
}
check('the migration seeds empty terms (never invented text)', preg_match("/\('parcel_terms_ne', ''/", $sql) === 1 && preg_match("/\('parcel_terms_en', ''/", $sql) === 1);

/* ---------------- contract bits ---------------- */
$errMd = (string) file_get_contents($ROOT . '/docs/api-v2/ERRORS.md');
foreach (ModuleError::CODES as $code) {
    check("ModuleError $code is in ApiV2::ERRORS + ERRORS.md", isset(ApiV2::ERRORS[$code]) && preg_match('/\|\s*`' . $code . '`\s*\|/', $errMd) === 1);
}
$routes = require $ROOT . '/api/v2/routes.d/p5-modules.php';
check('Part 5 routes file has 10 routes', count($routes) === 10);
check('every Part 5 route is behind modules_on', array_filter($routes, static fn(array $r): bool => ($r['switch'] ?? '') !== 'modules_on') === []);
check('money POSTs need an Idempotency-Key (create, payment)', !empty($routes['POST /orders']['idem']) && !empty($routes['POST /me/orders/{order_no}/payment']['idem']));
check('office routes need bookings.edit', ($routes['GET /staff/orders']['perm'] ?? '') === 'bookings.edit' && ($routes['POST /staff/orders/{id}/status']['perm'] ?? '') === 'bookings.edit');
$es = (string) file_get_contents($ROOT . '/admin/easy-settings.php');
/* ap26 (3 Dec 2026): Part 6 rows follow modules_on in the group now - look inside the group, any place */
$esGroup = preg_match("/'🧩 API v2 \/ Sajilo' => \[(.*?)\n    \],/s", $es, $esM) === 1 ? $esM[1] : '';
check('easy-settings lists modules_on in the API v2 / Sajilo group, def false',
    preg_match("/'modules_on'\s*=>\s*\[[^\n]*'def' => false\]\],/", $esGroup) === 1);

/* ---------------- quote maths (pure) ---------------- */
$R = ['base_inr' => 100.0, 'per_kg_inr' => 100.0, 'vol_divisor' => 5000.0, 'max_kg' => 0.0, 'npr_per_inr' => 1.6];
$qw = static fn(array $in, array $r = []): array => ServiceModules::quoteWith($in, $r + $R);
check('0.4 kg -> 0.5 kg = 150', $qw(['weight_kg' => 0.4])['chargeable_kg'] == 0.5 && $qw(['weight_kg' => 0.4])['amount'] == 150);
check('2.5 kg stays 2.5 kg', $qw(['weight_kg' => 2.5])['chargeable_kg'] == 2.5);
check('2.51 kg -> 3 kg', $qw(['weight_kg' => 2.51])['chargeable_kg'] == 3.0);
check('size heavier than weight wins (50x40x30 = 12 kg)', $qw(['weight_kg' => 3, 'length_cm' => 50, 'width_cm' => 40, 'height_cm' => 30])['chargeable_kg'] == 12.0);
check('divisor empty = weight only', $qw(['weight_kg' => 3, 'length_cm' => 50, 'width_cm' => 40, 'height_cm' => 30], ['vol_divisor' => 0.0])['chargeable_kg'] == 3.0);
check('NPR rounded: 350 x 1.6 = 560; 375 x 1.55 = 581', $qw(['weight_kg' => 2.5, 'currency' => 'NPR'])['amount'] == 560
    && $qw(['weight_kg' => 2.5, 'currency' => 'NPR'], ['base_inr' => 125.0, 'npr_per_inr' => 1.55])['amount'] == 581);
$thrown = static function (callable $f): string { try { $f(); return ''; } catch (ModuleError $e) { return $e->errCode . ':' . implode(',', array_keys($e->fields)); } };
check('over max kg -> VALIDATION weight_kg', $thrown(static fn() => $qw(['weight_kg' => 21], ['max_kg' => 20.0])) === 'VALIDATION:weight_kg');
check('size 301 cm -> VALIDATION length_cm', $thrown(static fn() => $qw(['weight_kg' => 1, 'length_cm' => 301, 'width_cm' => 1, 'height_cm' => 1])) === 'VALIDATION:length_cm');
check('weight missing -> VALIDATION weight_kg', $thrown(static fn() => $qw([])) === 'VALIDATION:weight_kg');

/* ---------------- status table ---------------- */
$tk = array_keys(ModuleOrders::TRANSITIONS); $sk = array_keys(ModuleOrders::STATUSES); sort($tk); sort($sk);
check('every status has a row in TRANSITIONS', $tk === $sk);
$okTargets = true;
foreach (ModuleOrders::TRANSITIONS as $to) { foreach ($to as $t) { $okTargets = $okTargets && isset(ModuleOrders::STATUSES[$t]); } }
check('every move goes to a known status', $okTargets);
check('delivered and cancelled are final', ModuleOrders::TRANSITIONS['delivered'] === [] && ModuleOrders::TRANSITIONS['cancelled'] === []);
check('nothing moves back to draft; cancel is super-admin / manager only', !in_array('draft', array_merge(...array_values(ModuleOrders::TRANSITIONS)), true)
    && ModuleOrders::CANCEL_ROLES === ['superadmin', 'manager']);
check('cancel_requested never goes straight to in_transit / delivered (the paid gate cannot be skipped)',
    !in_array('in_transit', ModuleOrders::TRANSITIONS['cancel_requested'], true) && !in_array('delivered', ModuleOrders::TRANSITIONS['cancel_requested'], true));

/* ---------------- admin pages ---------------- */
$KEYS = ['modules_on', 'upi_id', 'upi_name', 'npr_per_inr', 'parcel_rate_base_inr', 'parcel_rate_per_kg_inr', 'parcel_rate_vol_divisor',
    'parcel_rate_max_kg', 'parcel_terms_ne', 'parcel_terms_en'];
$SAVED = [];
foreach ($KEYS as $k) { $SAVED[$k] = Database::fetch('SELECT svalue, stype, sgroup FROM settings WHERE skey = :k', ['k' => $k]); }
$MODS = array_column(Database::fetchAll('SELECT code, enabled FROM service_modules'), 'enabled', 'code');
$AUDIT0 = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM audit_logs', [], 0);
$done = false;
$restore = static function () use (&$done, $SAVED, $MODS, $AUDIT0): void {
    if ($done) { return; }
    $done = true;
    foreach ($SAVED as $k => $row) {
        if ($row === null) { Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]); }
        else { Database::run('UPDATE settings SET svalue = :v, stype = :t, sgroup = :g WHERE skey = :k', ['v' => $row['svalue'], 't' => $row['stype'], 'g' => $row['sgroup'], 'k' => $k]); }
    }
    foreach ($MODS as $c => $en) { Database::run('UPDATE service_modules SET enabled = :e WHERE code = :c', ['e' => (int) $en, 'c' => (string) $c]); }
    $uid = (int) Database::scalar("SELECT id FROM users WHERE phone = '9812300084'", [], 0);
    if ($uid > 0) {
        foreach (Database::fetchAll('SELECT id FROM orders WHERE customer_user_id = :u', ['u' => $uid]) as $o) {
            Database::run('DELETE FROM order_events WHERE order_id = :o', ['o' => (int) $o['id']]);
            Database::run('DELETE FROM orders WHERE id = :o', ['o' => (int) $o['id']]);
        }
        Database::run('DELETE FROM users WHERE id = :u', ['u' => $uid]);
    }
    foreach (Database::fetchAll("SELECT id FROM admins WHERE username IN ('mod1a_super','mod1a_manager','mod1a_counter','mod1a_agent')") as $a) {
        try { Database::run('DELETE FROM admin_sessions WHERE admin_id = :a', ['a' => (int) $a['id']]); } catch (Throwable $e) {}
        Database::run('DELETE FROM admins WHERE id = :a', ['a' => (int) $a['id']]);
    }
    Database::run("DELETE FROM audit_logs WHERE id > :i AND action IN ('order.create','order.payment_proof','order.cancel_request','order.status','module.toggle','settings.parcel')", ['i' => $AUDIT0]);
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE pnr = 'SHG-2099-88501'") as $b) {
        foreach (['payments', 'payment_screenshots', 'notifications'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $b['id']]); } catch (Throwable $e) {}
        }
        Database::run('DELETE FROM bookings WHERE id = :b', ['b' => (int) $b['id']]);
    }
    Settings::flush();
};
register_shutdown_function($restore);

try {
    $A = [];
    foreach (['super' => 'superadmin', 'manager' => 'manager', 'counter' => 'counter', 'agent' => 'agent'] as $n => $role) {
        Database::run('DELETE FROM admins WHERE username = :u', ['u' => 'mod1a_' . $n]);
        $A[$n] = (int) Database::insert('admins', ['username' => 'mod1a_' . $n, 'password_hash' => password_hash('Mod1a-Test#2026', PASSWORD_DEFAULT),
            'full_name' => 'Mod1a ' . $n, 'role' => $role, 'phone' => '', 'is_active' => 1, 'must_change_pw' => 0]);
    }
    foreach (['parcel_rate_base_inr', 'parcel_rate_per_kg_inr', 'parcel_rate_max_kg', 'parcel_terms_ne', 'parcel_terms_en'] as $k) { setS($k, ''); }
    Database::run("UPDATE service_modules SET enabled = 0 WHERE code = 'parcel'");

    $h = page(['admin' => $A['counter']]);
    check('modules.php: a counter is refused (no settings.manage)', !str_contains($h, 'name="act" value="toggle"') && !str_contains($h, 'parcel_settings'), mb_substr($h, 0, 200));

    setS('modules_on', '0', 'bool');
    $h = page(['admin' => $A['manager'], 'post' => ['act' => 'toggle', 'code' => 'parcel', 'to' => '1']]);
    check('modules_on OFF: page says off and the toggle writes nothing', str_contains($h, 'modules_on = 0') && modOn('parcel') === 0);

    setS('modules_on', '1', 'bool');
    page(['admin' => $A['manager'], 'post' => ['act' => 'toggle', 'code' => 'parcel', 'to' => '1'], 'no_csrf' => true]);
    check('no CSRF token: nothing written', modOn('parcel') === 0);
    $h = page(['admin' => $A['manager'], 'post' => ['act' => 'toggle', 'code' => 'parcel', 'to' => '1']]);
    check('manager opens parcel', modOn('parcel') === 1 && str_contains($h, 'parcel'));
    check('… with a "coming soon" warning while rates / terms are empty', str_contains($h, 'coming soon'));
    check('audit module.toggle by the manager', Database::exists("SELECT 1 FROM audit_logs WHERE id > :i AND action = 'module.toggle' AND entity_id = 'parcel' AND actor_id = :a",
        ['i' => $AUDIT0, 'a' => $A['manager']]));
    $busWas = modOn('bus');
    $h = page(['admin' => $A['manager'], 'post' => ['act' => 'toggle', 'code' => 'bus', 'to' => $busWas === 1 ? '0' : '1']]);
    check('bus has no button and a forged post is refused (bus booking never reads the row anyway)', modOn('bus') === $busWas && str_contains($h, 'information only'));

    $h = page(['admin' => $A['manager'], 'post' => ['act' => 'parcel_settings', 'parcel_rate_base_inr' => '100', 'parcel_rate_per_kg_inr' => '90',
        'parcel_terms_ne' => 'x', 'parcel_terms_en' => 'y']]);
    check('manager cannot set rates / terms', sval('parcel_rate_base_inr') === '' && sval('parcel_terms_ne') === '' && str_contains($h, 'super-admin'));
    $h = page(['admin' => $A['super'], 'post' => ['act' => 'parcel_settings', 'parcel_rate_base_inr' => '100', 'parcel_rate_per_kg_inr' => 'abc']]);
    check('super-admin: a bad number is refused, nothing saved', sval('parcel_rate_per_kg_inr') === '' && str_contains($h, 'not a valid number'));
    $h = page(['admin' => $A['super'], 'post' => ['act' => 'parcel_settings', 'parcel_rate_base_inr' => '100', 'parcel_rate_per_kg_inr' => '90',
        'parcel_rate_vol_divisor' => '5000', 'parcel_rate_max_kg' => '25', 'parcel_terms_ne' => 'मालिकको परीक्षण नियम', 'parcel_terms_en' => 'Owner test terms']]);
    Settings::flush();
    check('super-admin saves rates + terms', sval('parcel_rate_per_kg_inr') === '90' && sval('parcel_terms_ne') === 'मालिकको परीक्षण नियम' && str_contains($h, 'Saved'));
    check('audit settings.parcel by the super-admin', Database::exists("SELECT 1 FROM audit_logs WHERE id > :i AND action = 'settings.parcel' AND actor_id = :a",
        ['i' => $AUDIT0, 'a' => $A['super']]));
    check('parcel state is now open', ServiceModules::parcelState() === 'open');

    /* orders.php */
    setS('upi_id', 'mod1test@upi'); setS('upi_name', 'Mod1 Test'); setS('npr_per_inr', '1.6', 'float');
    Database::run("DELETE FROM users WHERE phone = '9812300084'");
    $uid = (int) Database::insert('users', ['phone' => '9812300084', 'full_name' => 'Mod Admin Test']);
    $o = ModuleOrders::createParcel(['from_place' => 'Ahmedabad', 'to_place' => 'Nepalgunj', 'receiver_name' => 'Sita Test', 'receiver_phone' => '9812300085',
        'contents' => 'Books', 'weight_kg' => 3, 'pay_country' => 'IN', 'accept_terms' => true], ['id' => $uid, 'phone' => '9812300084', 'name' => 'Mod Admin Test']);
    check('service creates an order: 100 + 3 x 90 = 370 INR', (float) $o['amount'] == 370.0 && (string) $o['status'] === 'awaiting_payment');
    $no = (string) $o['order_no'];

    $h = page(['admin' => $A['agent'], 'page' => 'orders.php']);
    check('orders.php: an agent is refused', !str_contains($h, $no));
    $h = page(['admin' => $A['counter'], 'page' => 'orders.php', 'get' => ['q' => $no]]);
    $moves = preg_match('/<select name="to"[^>]*>(.*?)<\/select>/s', $h, $mm) === 1 ? $mm[1] : '';
    check('orders.php: the counter sees the order with its next moves (no cancel for a counter)', str_contains($h, $no)
        && str_contains($moves, 'value="paid"') && str_contains($moves, 'value="cancel_requested"') && !str_contains($moves, 'value="cancelled"'), $moves);
    $h = page(['admin' => $A['counter'], 'page' => 'orders.php', 'post' => ['act' => 'status', 'id' => (int) $o['id'], 'to' => 'paid']]);
    check('"paid" with no transaction number is refused', (string) ModuleOrders::byId((int) $o['id'])['status'] === 'awaiting_payment' && str_contains($h, 'Txn'));
    $utr = '7' . str_pad((string) random_int(0, 99999999999), 11, '3', STR_PAD_LEFT);
    page(['admin' => $A['counter'], 'page' => 'orders.php', 'post' => ['act' => 'status', 'id' => (int) $o['id'], 'to' => 'paid', 'payment_ref' => $utr, 'note' => 'seen']]);
    $now = ModuleOrders::byId((int) $o['id']);
    check('a typed UTR: paid, ref stored', (string) $now['status'] === 'paid' && (string) $now['payment_ref'] === $utr);
    check('audit order.status by the counter', Database::exists("SELECT 1 FROM audit_logs WHERE id > :i AND action = 'order.status' AND entity_id = :n AND actor_id = :a",
        ['i' => $AUDIT0, 'n' => $no, 'a' => $A['counter']]));
    page(['admin' => $A['counter'], 'page' => 'orders.php', 'post' => ['act' => 'status', 'id' => (int) $o['id'], 'to' => 'cancel_requested', 'note' => 'customer phoned']]);
    page(['admin' => $A['counter'], 'page' => 'orders.php', 'post' => ['act' => 'status', 'id' => (int) $o['id'], 'to' => 'cancelled', 'note' => 'x']]);
    check('counter cannot cancel (a forged post)', (string) ModuleOrders::byId((int) $o['id'])['status'] === 'cancel_requested');
    check('one tracking event per move (placed, paid, cancel request)', (int) Database::scalar('SELECT COUNT(*) FROM order_events WHERE order_id = :o', ['o' => (int) $o['id']]) === 3);

    /* review fix: a cancel request must not let an unpaid order skip the paid gate, nor drop a verified payment */
    $newOrder = static function () use ($uid): array {
        return ModuleOrders::createParcel(['from_place' => 'Ahmedabad', 'to_place' => 'Nepalgunj', 'receiver_name' => 'Sita Test', 'receiver_phone' => '9812300085',
            'contents' => 'Books', 'weight_kg' => 1, 'pay_country' => 'IN', 'accept_terms' => true], ['id' => $uid, 'phone' => '9812300084', 'name' => 'Mod Admin Test']);
    };
    $ops = ['id' => $A['counter'], 'role' => 'operations', 'can_verify' => false];
    $ver = ['id' => $A['counter'], 'role' => 'counter', 'can_verify' => true];
    $err = static function (callable $f): string { try { $f(); return ''; } catch (ModuleError $e) { return $e->errCode; } };
    $u = $newOrder(); $uidO = (int) $u['id'];
    check('unpaid: a staff member without payments.verify cannot mark paid', $err(static fn() => ModuleOrders::setStatus($uidO, 'paid', $ops, ['payment_ref' => '712345678901'])) === 'FORBIDDEN');
    check('unpaid -> cancel_requested (office, with a reason)', $err(static fn() => ModuleOrders::setStatus($uidO, 'cancel_requested', $ops, ['note' => 'customer phoned'])) === '');
    check('… then in_transit is refused (ORDER_STATUS_INVALID)', $err(static fn() => ModuleOrders::setStatus($uidO, 'in_transit', $ops, ['place' => 'Rupaidiha'])) === 'ORDER_STATUS_INVALID');
    check('… and delivered is refused', $err(static fn() => ModuleOrders::setStatus($uidO, 'delivered', $ops, ['place' => 'Nepalgunj'])) === 'ORDER_STATUS_INVALID');
    $nx = ModuleOrders::nextFor(ModuleOrders::byId($uidO) ?? []);
    check('… next moves = back to awaiting_payment, paid (gated), cancelled', $nx === ['awaiting_payment', 'paid', 'cancelled'], json_encode($nx));
    check('… paid from the request still needs payments.verify', $err(static fn() => ModuleOrders::setStatus($uidO, 'paid', $ops, ['payment_ref' => '712345678902'])) === 'FORBIDDEN');
    check('… back to awaiting_payment works', $err(static fn() => ModuleOrders::setStatus($uidO, 'awaiting_payment', $ops)) === ''
        && (string) ModuleOrders::byId($uidO)['status'] === 'awaiting_payment' && ModuleOrders::byId($uidO)['payment_ref'] === null);
    $p = $newOrder(); $pidO = (int) $p['id'];
    $utrP = '7' . str_pad((string) random_int(0, 99999999999), 11, '4', STR_PAD_LEFT);
    ModuleOrders::setStatus($pidO, 'paid', $ver, ['payment_ref' => $utrP]);
    check('paid -> cancel_requested', $err(static fn() => ModuleOrders::setStatus($pidO, 'cancel_requested', $ops, ['note' => 'customer phoned'])) === '');
    $nx = ModuleOrders::nextFor(ModuleOrders::byId($pidO) ?? []);
    check('… a paid order may only go back to paid or be cancelled', $nx === ['paid', 'cancelled'], json_encode($nx));
    check('… awaiting_payment refused (a verified payment is never dropped)', $err(static fn() => ModuleOrders::setStatus($pidO, 'awaiting_payment', $ops)) === 'ORDER_STATUS_INVALID'
        && (string) ModuleOrders::byId($pidO)['status'] === 'cancel_requested');
    check('… staff view next moves match', ModuleOrders::staffView(ModuleOrders::byId($pidO) ?? [])['next'] === ['paid', 'cancelled']);
    check('… back to paid keeps the verified UTR, then in_transit is fine', $err(static fn() => ModuleOrders::setStatus($pidO, 'paid', $ver)) === ''
        && (string) ModuleOrders::byId($pidO)['payment_ref'] === $utrP
        && $err(static fn() => ModuleOrders::setStatus($pidO, 'in_transit', $ops, ['place' => 'Rupaidiha', 'note' => 'Call Ram 9812300099'])) === '');
    $tv = (string) json_encode(ModuleOrders::trackView(ModuleOrders::byId($pidO) ?? []), JSON_UNESCAPED_UNICODE);
    check('public tracking: no office note, no cancel reason, no UTR; place kept', !str_contains($tv, '9812300099') && !str_contains($tv, 'customer phoned')
        && !str_contains($tv, $utrP) && str_contains($tv, 'Rupaidiha') && str_contains($tv, 'Order placed'), $tv);
    $sv = (string) json_encode(ModuleOrders::staffView(ModuleOrders::byId($pidO) ?? [], true), JSON_UNESCAPED_UNICODE);
    check('office view still has the notes', str_contains($sv, '9812300099') && str_contains($sv, 'customer phoned'));

    /* review fix: one UTR, one use - both ways. A UTR first used on an order is refused on the ticket / agent side. */
    require_once INCLUDE_PATH . '/agentdeposits.php';
    require_once INCLUDE_PATH . '/wapayproof.php';
    require_once INCLUDE_PATH . '/booking.php';
    $pNo = (string) ModuleOrders::byId($pidO)['order_no'];
    $spaced = substr($utrP, 0, 4) . ' ' . substr($utrP, 4, 4) . '-' . substr($utrP, 8);
    check('ModuleOrders::refOnOrder finds the order (any spelling); a new UTR and the order itself = none',
        ModuleOrders::refOnOrder($utrP) === $pNo && ModuleOrders::refOnOrder($spaced) === $pNo
        && ModuleOrders::refOnOrder('7' . str_pad((string) random_int(0, 99999999999), 11, '5', STR_PAD_LEFT)) === ''
        && ModuleOrders::refOnOrder($utrP, $pidO) === '');
    check('ticket WhatsApp / pay page dup check names the order', WaPayProof::utrUsedElsewhere($spaced, 0) === $pNo);
    Database::run("DELETE FROM bookings WHERE pnr = 'SHG-2099-88501'");
    $bid = (int) Database::insert('bookings', ['pnr' => 'SHG-2099-88501', 'contact_phone' => '9000088501', 'contact_country_code' => '91',
        'status' => 'pending', 'total_amount' => 2200, 'source' => 'web']);
    Database::insert('payments', ['booking_id' => $bid, 'payment_ref' => 'MOD1R' . $bid, 'method' => 'upi', 'amount' => 2200, 'status' => 'pending']);
    $msg = '';
    try { BookingService::submitPaymentProof('SHG-2099-88501', ['utr' => $spaced, 'method' => 'upi']); } catch (Throwable $e) { $msg = $e->getMessage(); }
    check('a ticket proof (BookingService::submitPaymentProof) with an order\'s UTR is refused; the payment row stays empty',
        str_contains($msg, 'UTR') && (string) Database::scalar("SELECT COALESCE(utr_number, '') FROM payments WHERE booking_id = :b", ['b' => $bid], 'x') === '', $msg);
    $ap = (string) file_get_contents(INCLUDE_PATH . '/agentpro.php');
    $aw = (string) file_get_contents(INCLUDE_PATH . '/agentpro-wa.php');
    $pp = (string) file_get_contents($ROOT . '/pay.php');
    $iRef = strpos($pp, "ModuleOrders::refOnOrder((string) (\$_POST['utr'] ?? '')) !== ''");
    check('pay.php checks orders before the pay-at-boarding claim (CodPayClaim::submit)', $iRef !== false && $iRef < (int) strpos($pp, 'CodPayClaim::submit($booking'));
    $dev = strtr($utrP, ['0' => '०', '1' => '१', '2' => '२', '3' => '३', '4' => '४', '5' => '५', '6' => '६', '7' => '७', '8' => '८', '9' => '९']);
    check('… Nepali digits match too', ModuleOrders::refOnOrder($dev) === $pNo);
    check('the agent "I paid" request and the WhatsApp deposit report check orders too',
        str_contains($ap, "ModuleOrders::refOnOrder(\$utr) !== ''") && str_contains($aw, "ModuleOrders::refOnOrder(\$u) !== ''"));
    check('the bank-frozen files (agentdeposits.php, payadapter.php) are not edited for this', !str_contains((string) file_get_contents(INCLUDE_PATH . '/payadapter.php'), 'refOnOrder')
        && !str_contains((string) file_get_contents(INCLUDE_PATH . '/agentdeposits.php'), 'refOnOrder'));

    setS('modules_on', '0', 'bool');
    page(['admin' => $A['super'], 'page' => 'orders.php', 'post' => ['act' => 'status', 'id' => (int) $o['id'], 'to' => 'cancelled', 'note' => 'x']]);
    check('modules_on OFF: orders.php writes nothing', (string) ModuleOrders::byId((int) $o['id'])['status'] === 'cancel_requested');
} finally {
    $restore();
}
check('settings + module flags put back', (static function () use ($SAVED, $MODS): bool {
    foreach ($SAVED as $k => $row) {
        if (Database::fetch('SELECT svalue, stype, sgroup FROM settings WHERE skey = :k', ['k' => $k]) != $row) { return false; }
    }
    return array_column(Database::fetchAll('SELECT code, enabled FROM service_modules'), 'enabled', 'code') == $MODS;
})());

echo "\nmod1-modules-admin-test: $PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
