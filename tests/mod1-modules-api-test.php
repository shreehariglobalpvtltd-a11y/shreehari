<?php
/**
 * =====================================================================
 *  mod1-modules-api-test.php — Part 5 over real HTTP (3 Dec 2026, mod1):
 *  service modules + orders + the parcel shop-to-Nepal pilot on /api/v2.
 *
 *    - switch OFF (api_v2_on or modules_on) = 404 API_OFF on every Part 5 route
 *    - module closed = MODULE_OFF; rates / terms missing = PARCEL_RATES_MISSING /
 *      PARCEL_TERMS_MISSING; terms not ticked = TERMS_NOT_ACCEPTED
 *    - quote maths (weight, size / divisor, 0.5 kg steps, max kg, NPR = INR x rate)
 *    - order create: server price (a client amount is ignored), UPI link + QR,
 *      Nepal QR only when the picture exists, Idempotency-Key replay + mismatch
 *    - payment proof: bad UTR refused, good one kept but the order stays
 *      awaiting_payment, the same UTR on another order refused
 *    - tracking needs the right last 4 digits (wrong = the same 404 as unknown),
 *      no phone / name / UTR in the public answer
 *    - office: agent + customer refused, counter moves the order (paid needs a
 *      transaction number, illegal moves 409, cancel = manager only), every move
 *      audited + a tracking event; customer cancel = a request only
 *    - bus untouched: the bus row closed does not change /api/v2/routes
 *
 *  Local test DB + dev server only (refuses otherwise). Test numbers only, nothing
 *  is sent anywhere, no payment gateway is called. Every setting / row it touches
 *  is put back, also from a shutdown function.
 *
 *     php -c .claude/php-dev.ini tests/mod1-modules-api-test.php [base-url]
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
$BASE = rtrim($argv[1] ?? (getenv('SHG_V2_BASE') ?: APP_URL), '/');
require_once INCLUDE_PATH . '/apiv2.php';
require_once INCLUDE_PATH . '/apitokens.php';
require_once INCLUDE_PATH . '/servicemodules.php';
require_once INCLUDE_PATH . '/qr.php';

echo "\n=== mod1 service modules + orders over HTTP ($BASE) ===\n\n";
$host = strtolower((string) parse_url($BASE, PHP_URL_HOST));
if (!defined('DB_NAME') || !str_contains((string) DB_NAME, 'test') || (defined('APP_ENV') && APP_ENV === 'production')
    || !in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
    echo "  SKIP  needs a *test* database, a non-production APP_ENV and a localhost server\n0 passed, 0 failed\n";
    exit(0);
}

set_exception_handler(static function (Throwable $e): void {
    echo "\n  UNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n\nFAILED: 1 (uncaught)\n";
    exit(1);
});
$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 600) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

const C1 = '9812300081';   // customer (test number)
const C2 = '9812300082';   // another customer
const RX = '9812300083';   // receiver
const ST_USERS = ['mod1_agent' => 'agent', 'mod1_counter' => 'counter', 'mod1_manager' => 'manager'];

/** @return array{0:int,1:string,2:?array,3:string} */
function http(string $method, string $url, ?array $body = null, array $hdr = []): array {
    $ch = curl_init($url);
    $h = array_merge(['Accept: application/json'], $hdr);
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_NOPROXY => '*', CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => true];
    if ($body !== null) { $opt[CURLOPT_POSTFIELDS] = json_encode($body); $h[] = 'Content-Type: application/json'; }
    $opt[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opt);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $bodyTxt = substr($raw, $hs);
    return [$code, $bodyTxt, json_decode($bodyTxt, true), substr($raw, 0, $hs)];
}
function v2(string $method, string $path, ?array $body = null, array $hdr = []): array {
    global $BASE;
    return http($method, $BASE . '/api/v2' . $path, $body, $hdr);
}
function bearer(string $t, string $idem = ''): array {
    $h = ['Authorization: Bearer ' . $t];
    if ($idem !== '') { $h[] = 'Idempotency-Key: ' . $idem; }
    return $h;
}
function errCode(?array $j): string { return (string) ($j['error']['code'] ?? ''); }
function setS(string $k, string $v, string $t = 'string'): void { Settings::set($k, $v, $t, $t === 'bool' ? 'api_v2' : 'modules', false); Settings::flush(); }
function setModule(string $code, int $on): void { Database::run('UPDATE service_modules SET enabled = :e WHERE code = :c', ['e' => $on, 'c' => $code]); }
/** Only this test's own budgets: the Part 5 routes + GET /routes (the bucket name ApiV2::rate builds). */
function clearLimits(): void {
    static $buckets = null;
    if ($buckets === null) {
        $keys = array_merge(array_keys((array) require dirname(__DIR__) . '/api/v2/routes.d/p5-modules.php'), ['GET /routes']);
        $buckets = array_map(static fn(string $k): string => 'v2_' . substr(trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($k)), '_'), 0, 60), $keys);
    }
    foreach ($buckets as $b) { Database::run('DELETE FROM rate_limits WHERE bucket = :b', ['b' => $b]); }
}

if (!ServiceModules::ready()) {
    echo "  FAIL  tables missing - apply database/upgrade-2026-12-03-mod1-modules-orders.sql\n\nFAILED: 1\n";
    exit(1);
}

/* ---------------- snapshot + restore (also on a fatal) ---------------- */
$KEYS = ['api_v2_on', 'api_v2_auth_on', 'modules_on', 'login_password_free_on', 'api_v2_admin_bearer_on', 'upi_id', 'upi_name', 'npr_per_inr',
    'parcel_rate_base_inr', 'parcel_rate_per_kg_inr', 'parcel_rate_vol_divisor', 'parcel_rate_max_kg', 'parcel_terms_ne', 'parcel_terms_en'];
$SAVED = [];
foreach ($KEYS as $k) { $SAVED[$k] = Database::fetch('SELECT svalue, stype, sgroup FROM settings WHERE skey = :k', ['k' => $k]); }
$MODS = array_column(Database::fetchAll('SELECT code, enabled FROM service_modules'), 'enabled', 'code');
$AUDIT0 = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM audit_logs', [], 0);
$QRFILE = '';
$restored = false;
$restore = static function () use (&$restored, $SAVED, $MODS, $AUDIT0, &$QRFILE): void {
    if ($restored) { return; }
    $restored = true;
    foreach ($SAVED as $k => $row) {
        if ($row === null) { Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]); }
        else { Database::run('UPDATE settings SET svalue = :v, stype = :t, sgroup = :g WHERE skey = :k', ['v' => $row['svalue'], 't' => $row['stype'], 'g' => $row['sgroup'], 'k' => $k]); }
    }
    foreach ($MODS as $c => $en) { setModule((string) $c, (int) $en); }
    $uids = array_map('intval', array_column(Database::fetchAll('SELECT id FROM users WHERE phone IN (:a, :b)', ['a' => C1, 'b' => C2]), 'id'));
    $aids = array_map('intval', array_column(Database::fetchAll("SELECT id FROM admins WHERE username IN ('mod1_agent','mod1_counter','mod1_manager')"), 'id'));
    foreach ($uids as $u) {
        foreach (Database::fetchAll('SELECT id FROM orders WHERE customer_user_id = :u', ['u' => $u]) as $o) {
            Database::run('DELETE FROM order_events WHERE order_id = :o', ['o' => (int) $o['id']]);
            Database::run('DELETE FROM orders WHERE id = :o', ['o' => (int) $o['id']]);
        }
        Database::run("DELETE FROM api_tokens WHERE subject_kind = 'customer' AND subject_id = :u", ['u' => $u]);
        Database::run("DELETE FROM api_idempotency WHERE subject_key = :s", ['s' => 'customer:' . $u]);
        Database::run('DELETE FROM users WHERE id = :u', ['u' => $u]);
    }
    foreach ($aids as $a) {
        Database::run("DELETE FROM api_tokens WHERE subject_kind = 'staff' AND subject_id = :a", ['a' => $a]);
        Database::run("DELETE FROM api_idempotency WHERE subject_key = :s", ['s' => 'staff:' . $a]);
        try { Database::run('DELETE FROM admin_sessions WHERE admin_id = :a', ['a' => $a]); } catch (Throwable $e) {}
        Database::run('DELETE FROM admins WHERE id = :a', ['a' => $a]);
    }
    Database::run("DELETE FROM audit_logs WHERE id > :i AND action IN ('order.create','order.payment_proof','order.cancel_request','order.status','module.toggle','settings.parcel')", ['i' => $AUDIT0]);
    if ($QRFILE !== '' && is_file($QRFILE)) { @unlink($QRFILE); @rmdir(dirname($QRFILE)); @rmdir(dirname($QRFILE, 2)); }
    clearLimits();
    Settings::flush();
};
register_shutdown_function($restore);
$restore2 = $restore;   // keep a handle; the shutdown copy runs only if this one did not

try {
    [$c] = http('GET', $BASE . '/api/csrf.php');
    if ($c === 0) { echo "  dev server not reachable at $BASE\n"; exit(1); }
    clearLimits();

    /* ---------------- fixtures ---------------- */
    foreach ([C1 => 'Mod One', C2 => 'Mod Two'] as $ph => $nm) {
        Database::run('DELETE FROM users WHERE phone = :p', ['p' => $ph]);
        Database::insert('users', ['phone' => $ph, 'full_name' => $nm]);
    }
    $u1 = (int) Database::scalar('SELECT id FROM users WHERE phone = :p', ['p' => C1]);
    $u2 = (int) Database::scalar('SELECT id FROM users WHERE phone = :p', ['p' => C2]);
    $t1 = ApiTokens::issue('customer', $u1, 'customer', 0, 'customer')['access_token'];
    $t2 = ApiTokens::issue('customer', $u2, 'customer', 0, 'customer')['access_token'];
    $staff = [];
    foreach (ST_USERS as $un => $role) {
        Database::run('DELETE FROM admins WHERE username = :u', ['u' => $un]);
        $id = (int) Database::insert('admins', ['username' => $un, 'password_hash' => password_hash('Mod1-Test#2026', PASSWORD_DEFAULT),
            'full_name' => 'Mod1 ' . ucfirst($role), 'role' => $role, 'phone' => '', 'is_active' => 1, 'must_change_pw' => 0]);
        /* ap26 (sec1): manager / accountant / superadmin tokens come from the office door ('admin2fa') */
        $door = in_array($role, ApiV2::ADMIN_BEARER_ROLES, true) ? 'admin2fa' : 'staff';
        $staff[$role] = ['id' => $id, 'tok' => ApiTokens::issue('staff', $id, $role, 0, $door)['access_token']];
    }
    setS('api_v2_auth_on', '1', 'bool');
    setS('login_password_free_on', '1', 'bool');   // lets the manager's app token through (Auth::otpDoorRoles)
    setS('api_v2_admin_bearer_on', '1', 'bool');   // ap26: sec1 - and the office-token switch
    setS('upi_id', 'mod1test@upi'); setS('upi_name', 'Mod1 Test'); setS('npr_per_inr', '1.6', 'float');
    foreach (['parcel_rate_base_inr', 'parcel_rate_per_kg_inr', 'parcel_rate_max_kg', 'parcel_terms_ne', 'parcel_terms_en'] as $k) { setS($k, ''); }
    setS('parcel_rate_vol_divisor', '5000');
    setModule('parcel', 0);

    $ALL = ['GET /modules', 'POST /parcel/quote', 'POST /orders', 'GET /me/orders', 'GET /me/orders/PC-000000-AAAAA',
        'POST /me/orders/PC-000000-AAAAA/payment', 'POST /me/orders/PC-000000-AAAAA/cancel-request', 'POST /orders/track',
        'GET /staff/orders', 'POST /staff/orders/1/status'];

    /* ---------------- OFF ---------------- */
    section('switches OFF = 404 API_OFF');
    setS('api_v2_on', '0', 'bool'); setS('modules_on', '1', 'bool');
    [$c, , $j] = v2('GET', '/modules');
    check('api_v2_on OFF (modules_on ON): /modules 404 API_OFF', $c === 404 && errCode($j) === 'API_OFF', "$c " . json_encode($j));
    setS('api_v2_on', '1', 'bool'); setS('modules_on', '0', 'bool');
    foreach ($ALL as $rk) {
        [$m, $p] = explode(' ', $rk, 2);
        [$c, , $j] = v2($m, $p, $m === 'POST' ? [] : null, bearer($t1, 'mod1-off-' . substr(md5($rk), 0, 8)));
        check("modules_on OFF: $rk -> 404 API_OFF", $c === 404 && errCode($j) === 'API_OFF', "$c " . json_encode($j));
    }
    check('nothing written while OFF', (int) Database::scalar('SELECT COUNT(*) FROM orders WHERE customer_user_id IN (:a, :b)', ['a' => $u1, 'b' => $u2]) === 0);

    /* ---------------- module closed ---------------- */
    section('modules_on ON, parcel closed');
    setS('modules_on', '1', 'bool');
    [$c, , $j] = v2('GET', '/modules');
    $byCode = array_column((array) ($j['data']['modules'] ?? []), null, 'code');
    check('/modules 200 lists bus, parcel, tour, truck', $c === 200 && isset($byCode['bus'], $byCode['parcel'], $byCode['tour'], $byCode['truck']), json_encode($j));
    check('parcel state closed, bus informational open', ($byCode['parcel']['state'] ?? '') === 'closed' && ($byCode['bus']['state'] ?? '') === 'open');
    [$c, , $j] = v2('POST', '/parcel/quote', ['weight_kg' => 5]);
    check('quote with parcel closed -> 404 MODULE_OFF', $c === 404 && errCode($j) === 'MODULE_OFF', "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/orders', ['weight_kg' => 5], bearer($t1, 'mod1-closed-0001'));
    check('order with parcel closed -> 404 MODULE_OFF', $c === 404 && errCode($j) === 'MODULE_OFF', "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/me/orders', null, bearer($t1));
    check('my orders with parcel closed -> 404 MODULE_OFF', $c === 404 && errCode($j) === 'MODULE_OFF', "$c " . json_encode($j));

    /* ---------------- rates / terms missing ---------------- */
    section('parcel open, rates / terms missing');
    setModule('parcel', 1);
    [$c, , $j] = v2('GET', '/modules');
    $byCode = array_column((array) ($j['data']['modules'] ?? []), null, 'code');
    check('parcel open but empty settings = coming_soon, no terms text', ($byCode['parcel']['state'] ?? '') === 'coming_soon' && ($byCode['parcel']['terms_ne'] ?? 'x') === '');
    [$c, , $j] = v2('POST', '/parcel/quote', ['weight_kg' => 5]);
    check('quote without rates -> 503 PARCEL_RATES_MISSING', $c === 503 && errCode($j) === 'PARCEL_RATES_MISSING', "$c " . json_encode($j));
    $good = ['from_place' => 'Surat', 'to_place' => 'Nepalgunj', 'receiver_name' => 'Ram Test', 'receiver_phone' => RX, 'contents' => 'Clothes',
        'pieces' => 1, 'weight_kg' => 5, 'pay_country' => 'IN', 'accept_terms' => true, 'amount' => 1];
    [$c, , $j] = v2('POST', '/orders', $good, bearer($t1, 'mod1-terms-0001'));
    check('order without terms -> 503 PARCEL_TERMS_MISSING (coming soon)', $c === 503 && errCode($j) === 'PARCEL_TERMS_MISSING', "$c " . json_encode($j));
    setS('parcel_terms_ne', 'परीक्षण नियम (test only)'); setS('parcel_terms_en', 'Test terms (test only)');
    [$c, , $j] = v2('POST', '/orders', $good, bearer($t1, 'mod1-rates-0001'));
    check('order with terms but no rates -> 503 PARCEL_RATES_MISSING', $c === 503 && errCode($j) === 'PARCEL_RATES_MISSING', "$c " . json_encode($j));
    setS('parcel_rate_base_inr', '100'); setS('parcel_rate_per_kg_inr', '0');
    [$c, , $j] = v2('POST', '/parcel/quote', ['weight_kg' => 5]);
    check('per-kg 0 counts as not set -> PARCEL_RATES_MISSING', errCode($j) === 'PARCEL_RATES_MISSING', "$c " . json_encode($j));

    /* ---------------- quote maths ---------------- */
    section('quote maths');
    setS('parcel_rate_per_kg_inr', '100'); setS('parcel_rate_max_kg', '30');
    $q = static function (array $in): array { [$c, , $j] = v2('POST', '/parcel/quote', $in); return [$c, $j]; };
    [$c, $j] = $q(['weight_kg' => 5]);
    check('5 kg INR: chargeable 5, 100 + 5 x 100 = 600', $c === 200 && ($j['data']['chargeable_kg'] ?? 0) == 5 && ($j['data']['amount'] ?? 0) == 600 && ($j['data']['currency'] ?? '') === 'INR', json_encode($j));
    [$c, $j] = $q(['weight_kg' => 5, 'currency' => 'NPR']);
    check('5 kg NPR = 600 x 1.6 = 960', $c === 200 && ($j['data']['amount'] ?? 0) == 960 && ($j['data']['amount_inr'] ?? 0) == 600, json_encode($j));
    [$c, $j] = $q(['weight_kg' => 2.2]);
    check('2.2 kg rounds up to 2.5 kg = 350', ($j['data']['chargeable_kg'] ?? 0) == 2.5 && ($j['data']['amount'] ?? 0) == 350, json_encode($j));
    [$c, $j] = $q(['weight_kg' => 2]);
    check('2.0 kg stays 2.0 kg = 300', ($j['data']['chargeable_kg'] ?? 0) == 2 && ($j['data']['amount'] ?? 0) == 300, json_encode($j));
    [$c, $j] = $q(['weight_kg' => 1, 'length_cm' => 40, 'width_cm' => 30, 'height_cm' => 20]);
    check('1 kg but 40x30x20 cm = 4.8 kg by size -> 5 kg = 600', ($j['data']['volume_kg'] ?? 0) == 4.8 && ($j['data']['chargeable_kg'] ?? 0) == 5 && ($j['data']['amount'] ?? 0) == 600, json_encode($j));
    [$c, $j] = $q(['weight_kg' => 31]);
    check('31 kg over the 30 kg limit -> 422 VALIDATION weight_kg', $c === 422 && isset($j['error']['fields']['weight_kg']), "$c " . json_encode($j));
    [$c, $j] = $q(['weight_kg' => 2, 'length_cm' => 40]);
    check('one size alone -> 422 width/height asked', $c === 422 && isset($j['error']['fields']['width_cm'], $j['error']['fields']['height_cm']), "$c " . json_encode($j));
    [$c, $j] = $q(['weight_kg' => 0]);
    check('0 kg -> 422', $c === 422 && isset($j['error']['fields']['weight_kg']));
    [$c, $j] = $q(['weight_kg' => 2, 'currency' => 'USD']);
    check('currency USD -> 422', $c === 422 && isset($j['error']['fields']['currency']));
    [$c, , $j] = v2('GET', '/modules');
    $byCode = array_column((array) ($j['data']['modules'] ?? []), null, 'code');
    check('parcel now open with the owner\'s terms text', ($byCode['parcel']['state'] ?? '') === 'open' && ($byCode['parcel']['terms_en'] ?? '') === 'Test terms (test only)');

    /* ---------------- create ---------------- */
    section('order create');
    [$c, , $j] = v2('POST', '/orders', $good, ['Idempotency-Key: mod1-anon-00001']);
    check('no sign-in -> 401 AUTH_REQUIRED', $c === 401 && errCode($j) === 'AUTH_REQUIRED', "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/orders', $good, bearer($t1));
    check('no Idempotency-Key -> 400 IDEMPOTENCY_KEY_REQUIRED', $c === 400 && errCode($j) === 'IDEMPOTENCY_KEY_REQUIRED', "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/orders', ['accept_terms' => false] + $good, bearer($t1, 'mod1-noterms-01'));
    check('terms not ticked -> 422 TERMS_NOT_ACCEPTED', $c === 422 && errCode($j) === 'TERMS_NOT_ACCEPTED', "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/orders', ['receiver_phone' => '12', 'contents' => '', 'pay_country' => 'US'] + $good, bearer($t1, 'mod1-badflds-01'));
    check('bad fields -> 422 VALIDATION receiver_phone + contents + pay_country', $c === 422 && errCode($j) === 'VALIDATION'
        && isset($j['error']['fields']['receiver_phone'], $j['error']['fields']['contents'], $j['error']['fields']['pay_country']), "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/orders', ['pay_country' => 'NP'] + $good, bearer($t1, 'mod1-npnoqr-01'));
    check('Nepal pay without a Nepal QR picture -> 503 PAYMENT_METHOD_UNAVAILABLE', $c === 503 && errCode($j) === 'PAYMENT_METHOD_UNAVAILABLE', "$c " . json_encode($j));
    check('refusals wrote no order', (int) Database::scalar('SELECT COUNT(*) FROM orders WHERE customer_user_id = :u', ['u' => $u1]) === 0);

    [$c, , $j, $hd] = v2('POST', '/orders', $good, bearer($t1, 'mod1-create-0001'));
    $o1 = (array) ($j['data']['order'] ?? []);
    $no1 = (string) ($o1['order_no'] ?? '');
    check('IN order 201, PC- number, awaiting_payment', $c === 201 && preg_match('/^PC-\d{6}-[A-Z2-9]{5}$/', $no1) === 1 && ($o1['status'] ?? '') === 'awaiting_payment', "$c " . json_encode($j));
    check('server price 600 INR (the client "amount: 1" ignored)', ($o1['amount'] ?? 0) == 600 && ($o1['currency'] ?? '') === 'INR');
    check('sender = the signed-in customer\'s number', ($o1['sender']['phone'] ?? '') === C1);
    $pay = (array) ($o1['payment'] ?? []);
    check('payment = UPI link for 600.00 with the order number + QR picture', ($pay['method'] ?? '') === 'upi_qr' && ($pay['available'] ?? false) === true
        && str_contains((string) ($pay['upi_uri'] ?? ''), 'am=600.00') && str_contains((string) ($pay['upi_uri'] ?? ''), 'tn=' . $no1)
        && str_starts_with((string) ($pay['qr_image'] ?? ''), 'data:image/png;base64,'), json_encode($pay));
    check('first tracking event = awaiting_payment', ($o1['events'][0]['status'] ?? '') === 'awaiting_payment');
    $row1 = ModuleOrders::byNo($no1) ?? [];
    $det = json_decode((string) ($row1['details'] ?? ''), true);
    check('details keep the quote, receiver and a terms fingerprint', ($det['quote']['amount_inr'] ?? 0) == 600 && ($det['receiver']['phone'] ?? '') === RX && strlen((string) ($det['terms_sha'] ?? '')) === 16);
    check('audit order.create', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'order.create' AND entity_id = :n", ['n' => $no1]));

    [$c, , $j, $hd] = v2('POST', '/orders', $good, bearer($t1, 'mod1-create-0001'));
    check('same key + same body = the stored answer replayed (same number)', $c === 201 && ($j['data']['order']['order_no'] ?? '') === $no1 && stripos($hd, 'Idempotent-Replayed: true') !== false, "$c " . json_encode($j));
    check('still one order', (int) Database::scalar('SELECT COUNT(*) FROM orders WHERE customer_user_id = :u', ['u' => $u1]) === 1);
    [$c, , $j] = v2('POST', '/orders', ['weight_kg' => 6] + $good, bearer($t1, 'mod1-create-0001'));
    check('same key + other body -> 409 IDEMPOTENCY_MISMATCH', $c === 409 && errCode($j) === 'IDEMPOTENCY_MISMATCH', "$c " . json_encode($j));

    /* Nepal order: the desk's Nepal QR picture (PayQr) must exist; this tree has no uploads, so draw one for the test */
    require_once INCLUDE_PATH . '/payadapter.php';
    $np = ManualQrAdapter::nepalQr(null);
    if ($np['file'] === '' && ($def = Database::fetch("SELECT file FROM pay_qr_codes WHERE country = 'NP' AND is_default = 1 AND is_active = 1 LIMIT 1")) !== null) {
        $abs = rtrim(ROOT_PATH, '/\\') . '/' . (string) $def['file'];
        if (!is_file($abs)) {
            @mkdir(dirname($abs), 0775, true);
            QrCode::png('mod1 test Fonepay QR', $abs, 4);
            $QRFILE = $abs;
        }
    }
    clearLimits();   // the steps above used up the 10-per-10-minutes create budget on purpose
    [$c, , $j] = v2('POST', '/orders', ['pay_country' => 'NP', 'weight_kg' => 5] + $good, bearer($t1, 'mod1-create-np01'));
    $o2 = (array) ($j['data']['order'] ?? []);
    $no2 = (string) ($o2['order_no'] ?? '');
    $NP_OK = $c === 201;
    if ($NP_OK) {
        check('NP order 201: 960 NPR, Fonepay QR way', ($o2['amount'] ?? 0) == 960 && ($o2['currency'] ?? '') === 'NPR' && ($o2['payment']['method'] ?? '') === 'fonepay_qr'
            && ($o2['payment']['available'] ?? false) === true && (string) ($o2['payment']['qr_image'] ?? '') !== '', json_encode($o2['payment'] ?? $j));
    } else {
        echo "  NOTE  no Nepal QR row in this DB - the NP order steps are skipped ($c " . errCode($j) . ")\n";
    }

    /* ---------------- my orders ---------------- */
    section('my orders');
    [$c, , $j] = v2('GET', '/me/orders?limit=1', null, bearer($t1));
    check('my orders: newest first, paged (limit 1 + next_cursor)', $c === 200 && count((array) ($j['data']['orders'] ?? [])) === 1
        && ($NP_OK ? (string) ($j['meta']['next_cursor'] ?? '') !== '' : true), json_encode($j));
    [$c, , $j] = v2('GET', '/me/orders', null, bearer($t2));
    check('another customer sees none of them', $c === 200 && ($j['data']['orders'] ?? null) === []);
    [$c, , $j] = v2('GET', '/me/orders/' . $no1, null, bearer($t2));
    check('another customer opening my order -> 404 NOT_FOUND', $c === 404 && errCode($j) === 'NOT_FOUND', "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/me/orders/' . $no1, null, bearer($t1));
    check('my order detail with events + payment block', $c === 200 && ($j['data']['order']['order_no'] ?? '') === $no1 && is_array($j['data']['order']['payment'] ?? null));

    /* ---------------- payment proof ---------------- */
    section('payment proof (never auto-confirms)');
    clearLimits();
    [$c, , $j] = v2('POST', '/me/orders/' . $no1 . '/payment', ['ref' => '123'], bearer($t1, 'mod1-pay-bad-01'));
    check('a 3-digit UTR -> 422 VALIDATION ref', $c === 422 && isset($j['error']['fields']['ref']), "$c " . json_encode($j));
    $utr = '6' . str_pad((string) random_int(0, 99999999999), 11, '7', STR_PAD_LEFT);
    [$c, , $j] = v2('POST', '/me/orders/' . $no1 . '/payment', ['ref' => substr($utr, 0, 4) . ' ' . substr($utr, 4, 4) . '-' . substr($utr, 8)], bearer($t1, 'mod1-pay-ok-001'));
    check('good UTR (typed with space / dash) kept, order STILL awaiting_payment', $c === 200 && ($j['data']['order']['payment_ref'] ?? '') === $utr
        && ($j['data']['order']['status'] ?? '') === 'awaiting_payment', "$c " . json_encode($j));
    check('audit order.payment_proof', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'order.payment_proof' AND entity_id = :n", ['n' => $no1]));
    if ($NP_OK) {
        [$c, , $j] = v2('POST', '/me/orders/' . $no2 . '/payment', ['ref' => $utr], bearer($t1, 'mod1-pay-dup-01'));
        check('the same number on another order -> 409 PAYMENT_REF_USED', $c === 409 && errCode($j) === 'PAYMENT_REF_USED', "$c " . json_encode($j));
    }
    $ticketUtr = (string) Database::scalar("SELECT utr_number FROM payments WHERE utr_number REGEXP '^[0-9]{12}$' LIMIT 1", [], '');
    if ($ticketUtr !== '' && $NP_OK) {
        [$c, , $j] = v2('POST', '/me/orders/' . $no2 . '/payment', ['ref' => $ticketUtr], bearer($t1, 'mod1-pay-tkt-01'));
        check('a UTR already on a ticket payment -> 409 PAYMENT_REF_USED', $c === 409 && errCode($j) === 'PAYMENT_REF_USED', "$c " . json_encode($j));
    }

    /* ---------------- tracking ---------------- */
    section('public tracking');
    [$c, , $j] = v2('POST', '/orders/track', ['order_no' => $no1, 'phone_last4' => '0000']);
    $wrong = [$c, errCode($j)];
    [$c, , $j] = v2('POST', '/orders/track', ['order_no' => 'PC-000000-ZZZZZ', 'phone_last4' => substr(C1, -4)]);
    check('wrong last 4 digits and unknown order give the same 404 NOT_FOUND', $wrong === [404, 'NOT_FOUND'] && $c === 404 && errCode($j) === 'NOT_FOUND');
    [$c, $raw, $j] = v2('POST', '/orders/track', ['order_no' => strtolower($no1), 'phone_last4' => substr(C1, -4)]);
    check('right digits: 200 with status + events', $c === 200 && ($j['data']['order']['status'] ?? '') === 'awaiting_payment' && count((array) ($j['data']['order']['events'] ?? [])) >= 2, "$c $raw");
    check('public answer has no phone, name or UTR', !str_contains($raw, C1) && !str_contains($raw, 'Mod One') && !str_contains($raw, $utr) && !str_contains($raw, RX), $raw);

    /* ---------------- office ---------------- */
    section('office status moves');
    clearLimits();
    [$c, , $j] = v2('GET', '/staff/orders', null, bearer($staff['agent']['tok']));
    check('agent (no bookings.edit) -> 403 FORBIDDEN', $c === 403 && errCode($j) === 'FORBIDDEN', "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/staff/orders', null, bearer($t1));
    check('customer token on the office list -> 403', $c === 403);
    [$c, , $j] = v2('GET', '/staff/orders?status=awaiting_payment&module=parcel&q=' . $no1, null, bearer($staff['counter']['tok']));
    $sv = (array) (($j['data']['orders'] ?? [])[0] ?? []);
    check('counter lists it (filter status + module + q), staff view has id + next moves', $c === 200 && ($sv['order_no'] ?? '') === $no1 && in_array('paid', (array) ($sv['next'] ?? []), true), "$c " . json_encode($j));
    $id1 = (int) ($sv['id'] ?? 0);
    $st = static function (string $who, int $id, array $body) use (&$staff): array { [$c, , $j] = v2('POST', "/staff/orders/$id/status", $body, bearer($staff[$who]['tok'])); return [$c, $j]; };
    [$c, $j] = $st('counter', $id1, ['status' => 'delivered']);
    check('awaiting_payment -> delivered refused 409 ORDER_STATUS_INVALID', $c === 409 && errCode($j) === 'ORDER_STATUS_INVALID', "$c " . json_encode($j));
    /* review fix: an unpaid order must not reach in_transit through a cancel request, and office notes stay private */
    [$c, $j] = $st('counter', $id1, ['status' => 'cancel_requested', 'note' => 'Ram called from 9812300099']);
    check('office: awaiting_payment -> cancel_requested', $c === 200 && ($j['data']['order']['status'] ?? '') === 'cancel_requested'
        && ($j['data']['order']['next'] ?? null) === ['awaiting_payment', 'paid', 'cancelled'], "$c " . json_encode($j));
    [$c, $j] = $st('counter', $id1, ['status' => 'in_transit', 'place' => 'Rupaidiha border']);
    check('cancel_requested -> in_transit on an unpaid order refused 409 (no skipping the paid gate)', $c === 409 && errCode($j) === 'ORDER_STATUS_INVALID', "$c " . json_encode($j));
    [$c, $raw] = v2('POST', '/orders/track', ['order_no' => $no1, 'phone_last4' => substr(C1, -4)]);
    check('public tracking hides the office note', $c === 200 && !str_contains($raw, '9812300099') && !str_contains($raw, 'Ram called'), "$c $raw");
    [$c, $j] = $st('counter', $id1, ['status' => 'awaiting_payment']);
    check('back to awaiting_payment', $c === 200 && ($j['data']['order']['status'] ?? '') === 'awaiting_payment', "$c " . json_encode($j));
    [$c, $j] = $st('counter', $id1, ['status' => 'paid', 'note' => 'UPI seen in bank app']);
    check('counter (payments.verify) marks paid with the customer\'s proof', $c === 200 && ($j['data']['order']['status'] ?? '') === 'paid', "$c " . json_encode($j));
    $a = Database::fetch("SELECT old_value, new_value, actor_id FROM audit_logs WHERE action = 'order.status' AND entity_id = :n ORDER BY id DESC LIMIT 1", ['n' => $no1]);
    check('audit order.status awaiting_payment -> paid by the counter', $a !== null && str_contains((string) $a['old_value'], 'awaiting_payment') && str_contains((string) $a['new_value'], '"paid"')
        && (int) $a['actor_id'] === $staff['counter']['id'], json_encode($a));
    [$c, $j] = $st('counter', $id1, ['status' => 'in_transit', 'place' => 'Rupaidiha border', 'lat' => 28.06, 'lng' => 81.62]);
    check('paid -> in_transit with a place + lat/lng', $c === 200 && ($j['data']['order']['status'] ?? '') === 'in_transit'
        && (array_slice((array) ($j['data']['order']['events'] ?? []), -1)[0]['place'] ?? '') === 'Rupaidiha border', "$c " . json_encode($j));
    [$c, $j] = $st('counter', $id1, ['status' => 'in_transit']);
    check('a place update with no place / note -> 422', $c === 422);
    [$c, $j] = $st('counter', $id1, ['status' => 'in_transit', 'lat' => 95, 'lng' => 81, 'place' => 'x']);
    check('lat out of range -> 422', $c === 422);
    [$c, , $j] = v2('POST', '/me/orders/' . $no1 . '/cancel-request', ['reason' => 'late'], bearer($t1));
    check('customer cancel request while in transit -> 409 ORDER_STATUS_INVALID', $c === 409 && errCode($j) === 'ORDER_STATUS_INVALID', "$c " . json_encode($j));
    [$c, $j] = $st('counter', $id1, ['status' => 'delivered', 'place' => 'Nepalgunj office']);
    check('in_transit -> delivered', $c === 200 && ($j['data']['order']['status'] ?? '') === 'delivered');
    [$c, , $j] = v2('POST', '/orders/track', ['order_no' => $no1, 'phone_last4' => substr(C1, -4)]);
    check('tracking shows delivered + the trail', ($j['data']['order']['status'] ?? '') === 'delivered' && count((array) ($j['data']['order']['events'] ?? [])) >= 7, json_encode($j));
    check('events in order_events (one per move)', (int) Database::scalar('SELECT COUNT(*) FROM order_events WHERE order_id = :o', ['o' => $id1]) === 7);

    if ($NP_OK) {
        $id2 = (int) (ModuleOrders::byNo($no2)['id'] ?? 0);
        [$c, $j] = $st('counter', $id2, ['status' => 'paid']);
        check('paid with no transaction number anywhere -> 422 VALIDATION payment_ref', $c === 422 && isset($j['error']['fields']['payment_ref']), "$c " . json_encode($j));
        [$c, , $j] = v2('POST', '/me/orders/' . $no2 . '/cancel-request', ['reason' => 'changed my mind'], bearer($t1));
        check('customer cancel = a request only (cancel_requested)', $c === 200 && ($j['data']['order']['status'] ?? '') === 'cancel_requested', "$c " . json_encode($j));
        check('audit order.cancel_request', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'order.cancel_request' AND entity_id = :n", ['n' => $no2]));
        [$c, $raw] = v2('POST', '/orders/track', ['order_no' => $no2, 'phone_last4' => substr(C1, -4)]);
        check('public tracking hides the customer\'s cancel reason', $c === 200 && str_contains($raw, 'cancel_requested') && !str_contains($raw, 'changed my mind'), "$c $raw");
        [$c, $j] = $st('counter', $id2, ['status' => 'cancelled', 'note' => 'asked']);
        check('counter may not cancel -> 403 FORBIDDEN', $c === 403 && errCode($j) === 'FORBIDDEN', "$c " . json_encode($j));
        [$c, $j] = $st('manager', $id2, ['status' => 'cancelled']);
        check('manager cancel without a reason -> 422', $c === 422);
        [$c, $j] = $st('manager', $id2, ['status' => 'cancelled', 'note' => 'customer asked, settled by hand']);
        check('manager cancels (no money moves)', $c === 200 && ($j['data']['order']['status'] ?? '') === 'cancelled', "$c " . json_encode($j));
        check('audit says no money moved', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'order.status' AND entity_id = :n AND detail LIKE '%no money moved%'", ['n' => $no2]));
        [$c, $j] = $st('manager', $id2, ['status' => 'awaiting_payment']);
        check('cancelled is final -> 409', $c === 409);
    }
    [$c, $j] = $st('counter', 999999999, ['status' => 'paid']);
    check('unknown order id -> 404', $c === 404);

    /* ---------------- bus untouched ---------------- */
    section('bus untouched');
    [$c1, $b1] = v2('GET', '/routes');
    setModule('bus', 0);
    [$c2, $b2] = v2('GET', '/routes');
    $strip = static fn(string $s): string => (string) preg_replace('/"req_id":"[a-f0-9]+"/', '', $s);
    check('the bus row closed: /api/v2/routes identical', $c1 === 200 && $c1 === $c2 && $strip($b1) === $strip($b2));
    setModule('bus', (int) ($MODS['bus'] ?? 1));

    section('switch OFF again');
    setS('modules_on', '0', 'bool');
    [$c, , $j] = v2('GET', '/me/orders', null, bearer($t1));
    check('modules_on OFF: my orders -> 404 API_OFF', $c === 404 && errCode($j) === 'API_OFF');
} finally {
    $restore2();
}
check('settings put back', (static function () use ($SAVED): bool {
    foreach ($SAVED as $k => $row) {
        $now = Database::fetch('SELECT svalue, stype, sgroup FROM settings WHERE skey = :k', ['k' => $k]);
        if ($now != $row) { return false; }
    }
    return true;
})());
check('module flags put back', array_column(Database::fetchAll('SELECT code, enabled FROM service_modules'), 'enabled', 'code') == $MODS);
check('test orders / users / admins removed', (int) Database::scalar("SELECT COUNT(*) FROM admins WHERE username LIKE 'mod1\\_%'") === 0
    && (int) Database::scalar('SELECT COUNT(*) FROM users WHERE phone IN (:a, :b)', ['a' => C1, 'b' => C2]) === 0);

echo "\nPASSED: $PASS  FAILED: $FAIL\n";
exit($FAIL === 0 ? 0 : 1);
