<?php
/**
 * =====================================================================
 *  pay1-links-test.php — every link builder the one payment page moves
 *  (pay1, 30 Nov 2026), with pay_one_page_on OFF (exactly today's links)
 *  and ON (/pay.php, keyed only for the booking's own number / screens).
 *
 *   A  shg_pay_url(): /pay.php?pnr=… [&k=…], absolute (APP_URL) or "/…"
 *   B  shg_customer_pay_state() (My Tickets box): off = smartpay / pay.php /
 *      #/ticket as before; on = the keyed /pay.php for due / rejected / COD,
 *      a pay-on-boarding UTR claim = "being checked"
 *   C  SmartBook::book (Online): off = payPage /smartpay.php…, no payUrl;
 *      on = payPage /pay.php?pnr&k + payUrl = the same on the customer site
 *   D  Notify::bookingPlaced (the booking's own number): off = pay.php?pnr=
 *      (no key) / the gateway page when one is on; on = the keyed pay.php in
 *      the text, the "upload proof" line and the Pay button - a Nepal sale
 *      never gets the ₹ bank page
 *   E  api/book.php (real HTTP): bookFirst off = no payPage; on = payPage
 *      /pay.php?pnr&k; the same seats again from this browser = 409 with
 *      existingPnr + its pay page
 *
 *    php -c .claude/php-dev.ini tests/pay1-links-test.php
 *  Rows: phones 98766610xx / 90000663xx, PNR SHG-2099-663xx, idempotency
 *  keys pay1lk…; all removed, every setting restored.
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

define('META_ACCESS_TOKEN', 'PAY1_TEST_TOKEN');
define('META_PHONE_NUMBER_ID', '555000111000661');
define('META_WABA_ID', '555000111000662');
define('SHG_APP', true);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST']      = 'localhost';
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/smartbook.php';
require_once INCLUDE_PATH . '/notify.php';
require_once INCLUDE_PATH . '/waroute.php';
require_once INCLUDE_PATH . '/payadapter.php';
require_once INCLUDE_PATH . '/payqr.php';
require_once ROOT_PATH . '/whatsapp/api.php';
require_once __DIR__ . '/pay1-lib.php';
if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 500) : '') . "\n"; }
}
/** an in-process setting (this process only - the database is shared with other runs) */
function tset(string $k, mixed $v): void {
    Settings::get('__load__');
    $r = new ReflectionProperty(Settings::class, 'cache');
    $c = (array) $r->getValue();
    $type = is_bool($v) ? 'bool' : (is_float($v) ? 'float' : 'string');
    $c[$k] = ['value' => is_bool($v) ? ($v ? '1' : '0') : (string) $v, 'type' => $type, 'public' => false];
    $r->setValue(null, $c);
}
/** a stored setting (another process reads it), restored at the end */
$keep = [];
function dset(string $k, string $v, string $t = 'string'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
    Settings::set($k, $v, $t, 'payments', false);
    Settings::flush();
}

const LK_PH  = '98766610';   // + 2 digits
const LK_IDEM = 'pay1lk';
$date = addDaysISO(todayISO(), 47);
$schedBefore = array_map('intval', array_column(Database::fetchAll('SELECT id FROM schedules WHERE travel_date = :d', ['d' => $date]), 'id'));
$fixIds = [];
$srv = null;
$cleanup = static function () use ($date, $schedBefore, &$fixIds): void {
    $rows = Database::fetchAll("SELECT id, pnr FROM bookings WHERE contact_phone LIKE '" . LK_PH . "%' OR pnr LIKE 'SHG-2099-663%'");
    foreach ($rows as $r) {
        $bid = (int) $r['id'];
        foreach (['agent_ledger', 'tickets', 'payments', 'booking_passengers', 'booking_seats', 'booking_legs', 'notifications', 'coupon_redemptions', 'message_logs', 'pay_events', 'loyalty_transactions'] as $t) {
            try { Database::delete($t, 'booking_id = :b', ['b' => $bid]); } catch (Throwable $e) {}
        }
        try { Database::delete('schedule_unit_locks', 'locked_by_booking = :b', ['b' => $bid]); } catch (Throwable $e) {}
        Database::delete('bookings', 'id = :i', ['i' => $bid]);
        @unlink(TICKET_PATH . '/ticket_' . $r['pnr'] . '.png');
        @unlink(TICKET_PATH . '/ticket_' . $r['pnr'] . '.pdf');
    }
    try { Database::run("DELETE FROM smartbook_requests WHERE idem_key LIKE '" . LK_IDEM . "%'"); } catch (Throwable $e) {}
    foreach (Database::fetchAll('SELECT id FROM schedules WHERE travel_date = :d', ['d' => $date]) as $s) {
        $sid = (int) $s['id'];
        if (in_array($sid, $schedBefore, true)) { continue; }
        foreach (['seat_locks', 'schedule_unit_locks', 'booking_seats', 'booking_legs'] as $t) {
            try { Database::delete($t, 'schedule_id = :s', ['s' => $sid]); } catch (Throwable $e) {}
        }
        try { Database::delete('schedules', 'id = :s', ['s' => $sid]); } catch (Throwable $e) {}
    }
    foreach (['wa_outbox' => 'to_number', 'message_logs' => 'to_number'] as $t => $c) {
        try { Database::run("DELETE FROM {$t} WHERE {$c} LIKE :p", ['p' => '%' . LK_PH . '%']); } catch (Throwable $e) {}
        try { Database::run("DELETE FROM {$t} WHERE {$c} LIKE '%90000663%'"); } catch (Throwable $e) {}
    }
    try { Database::run("DELETE FROM kv_store WHERE kscope = 'wa_inbound' AND (kkey LIKE '%90000663%' OR kkey LIKE '%" . LK_PH . "%')"); } catch (Throwable $e) {}
    try { Database::run("DELETE FROM user_profiles WHERE phone LIKE '" . LK_PH . "%' AND user_id IS NULL"); } catch (Throwable $e) {}
    try { Database::run("DELETE FROM rate_limits WHERE identifier LIKE '198.18.%'"); } catch (Throwable $e) {}
};
$restore = static function () use (&$keep, &$srv): void {
    if ($srv instanceof Pay1Srv) { $srv->stop(); $srv = null; }
    foreach ($keep as $k => $row) {
        if ($row === null) { try { Database::delete('settings', 'skey = :k', ['k' => $k]); } catch (Throwable $e) {} }
        else { try { Database::update('settings', ['svalue' => (string) $row['svalue'], 'stype' => (string) $row['stype'], 'sgroup' => (string) $row['sgroup'], 'is_public' => (int) $row['is_public']], 'skey = :k', ['k' => $k]); } catch (Throwable $e) {} }
    }
    $keep = [];
    Settings::flush();
};
register_shutdown_function(static function () use ($cleanup, $restore): void { $cleanup(); $restore(); });
$cleanup();

foreach (['whatsapp_notify_customer' => false, 'whatsapp_notify_admin' => false, 'aisensy_mode' => 'off', 'sms_enabled' => false, 'sms_notify_customer' => false,
    'daily_service_on' => true, 'upi_id' => 'lk@upi', 'upi_name' => 'LK TEST', 'esewa_id' => 'lkesewa', 'npr_per_inr' => 1.6, 'payment_gateway' => '', 'bankapi_on' => false] as $k => $v) {
    tset($k, $v);
}

try {
    /* ---------------- A ---------------- */
    echo "\n-- A. shg_pay_url --\n";
    $k = Ticket::downloadToken('SHG-2099-66301');
    check('A public absolute: APP_URL/pay.php?pnr=…', shg_pay_url('shg-2099-66301') === appUrl('pay.php?pnr=SHG-2099-66301'));
    check('A keyed absolute: …&k=<the ticket key>', shg_pay_url('SHG-2099-66301', true) === appUrl('pay.php?pnr=SHG-2099-66301&k=' . rawurlencode($k)));
    check('A keyed relative (in-app): /pay.php?pnr=…&k=…', shg_pay_url('SHG-2099-66301', true, true) === '/pay.php?pnr=SHG-2099-66301&k=' . rawurlencode($k));

    /* ---------------- B ---------------- */
    echo "\n-- B. the My Tickets pay box --\n";
    $mkB = static function (string $tail, array $extra) use (&$fixIds): array {
        $id = (int) Database::insert('bookings', $extra + ['pnr' => 'SHG-2099-663' . $tail, 'contact_phone' => '90000663' . $tail, 'contact_country_code' => '91',
            'status' => 'pending', 'total_amount' => 2200, 'source' => 'web']);
        $fixIds[] = $id;
        return (Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => $id]) ?? []) + ['payment' => []];
    };
    $pend = $mkB('11', []);
    $rej  = $mkB('12', ['status' => 'rejected']);
    $cod  = $mkB('13', ['status' => 'confirmed', 'is_cod' => 1]);
    Database::insert('payments', ['booking_id' => (int) $cod['id'], 'payment_ref' => 'LKC' . bin2hex(random_bytes(4)), 'method' => 'cod', 'amount' => 2200, 'status' => 'cod_pending']);
    $codC = $mkB('14', ['status' => 'confirmed', 'is_cod' => 1]);
    Database::insert('payments', ['booking_id' => (int) $codC['id'], 'payment_ref' => 'LKD' . bin2hex(random_bytes(4)), 'method' => 'cod', 'amount' => 2200, 'status' => 'cod_pending',
        'utr_number' => '446677889911', 'admin_note' => 'ONLINE CLAIM · UPI x']);
    $key = static fn(array $b): string => rawurlencode(Ticket::downloadToken((string) $b['pnr']));
    tset('pay_one_page_on', false);
    $o1 = shg_customer_pay_state($pend); $o2 = shg_customer_pay_state($rej); $o3 = shg_customer_pay_state($cod); $o4 = shg_customer_pay_state($codC);
    check('B off: pending -> /smartpay.php?pnr&k, rejected -> #/ticket/PNR, COD -> /pay.php?pnr&k (today\'s links)',
        ($o1['url'] ?? '') === '/smartpay.php?pnr=' . $pend['pnr'] . '&k=' . $key($pend) && ($o2['url'] ?? '') === '#/ticket/' . $rej['pnr']
        && ($o3['url'] ?? '') === '/pay.php?pnr=' . $cod['pnr'] . '&k=' . $key($cod), json_encode([$o1['url'] ?? null, $o2['url'] ?? null, $o3['url'] ?? null]));
    check('B off: a pay-on-boarding UTR claim still says "due" (today)', ($o4['state'] ?? '') === 'due');
    tset('pay_one_page_on', true);
    $n1 = shg_customer_pay_state($pend); $n2 = shg_customer_pay_state($rej); $n3 = shg_customer_pay_state($cod); $n4 = shg_customer_pay_state($codC);
    check('B on: pending / rejected / COD -> the keyed /pay.php (relative: myPayBox accepts only "/")',
        ($n1['url'] ?? '') === shg_pay_url((string) $pend['pnr'], true, true) && ($n2['url'] ?? '') === shg_pay_url((string) $rej['pnr'], true, true)
        && ($n3['url'] ?? '') === shg_pay_url((string) $cod['pnr'], true, true) && str_starts_with((string) ($n1['url'] ?? ''), '/pay.php?'), json_encode([$n1['url'] ?? null, $n2['url'] ?? null]));
    check('B on: a pay-on-boarding UTR claim waiting = "being checked"', ($n4['state'] ?? '') === 'checking');
    check('B on: states, amounts and labels otherwise unchanged', ($n1['state'] ?? '') === ($o1['state'] ?? 'x') && ($n2['state'] ?? '') === 'rejected' && ($n1['dueLabel'] ?? '') === ($o1['dueLabel'] ?? 'x'));

    /* ---------------- C ---------------- */
    echo "\n-- C. SmartBook Online --\n";
    unset($_SESSION[ADMIN_SESSION_KEY]);
    $mode = SmartBook::sessionMode();
    $n = 0;
    $book = static function (string $tail) use ($date, $mode, &$n): array {
        $n++;
        $in = ['direction' => 'toNepal', 'date' => $date, 'name' => 'Pay1 Link ' . $tail, 'phone' => LK_PH . $tail, 'country' => 'NP',
            'pax' => [['gender' => 'Male', 'band' => 'adult']], 'type' => 'sharing'];
        return SmartBook::book($in, 'online', $mode, null, LK_IDEM . str_pad((string) $n, 4, '0', STR_PAD_LEFT) . bin2hex(random_bytes(6)));
    };
    try {
        tset('pay_one_page_on', false);
        $a = $book('01');
        $pa = (string) ($a['pnr'] ?? '');
        check('C off: payPage = /smartpay.php?pnr&k, no payUrl (today\'s answer)', ($a['payPage'] ?? '') === '/smartpay.php?pnr=' . rawurlencode($pa) . '&k=' . rawurlencode(Ticket::downloadToken($pa))
            && !array_key_exists('payUrl', $a) && is_array($a['pay'] ?? null), json_encode(['payPage' => $a['payPage'] ?? null, 'keys' => array_keys($a)]));
        tset('pay_one_page_on', true);
        $b = $book('02');
        $pb = (string) ($b['pnr'] ?? '');
        check('C on: payPage = /pay.php?pnr&k (relative), payUrl = the same on the customer site (absolute)',
            ($b['payPage'] ?? '') === shg_pay_url($pb, true, true) && ($b['payUrl'] ?? '') === shg_pay_url($pb, true)
            && str_starts_with((string) ($b['payUrl'] ?? ''), rtrim(APP_URL, '/') . '/pay.php?'), json_encode(['payPage' => $b['payPage'] ?? null, 'payUrl' => $b['payUrl'] ?? null]));
        check('C on: the popup data (pay) is still sent - only the browser stops opening it', is_array($b['pay'] ?? null));
    } catch (Throwable $e) {
        check('C SmartBook sale ran (' . $e->getMessage() . ')', false);
    }

    /* ---------------- D ---------------- */
    echo "\n-- D. the booking-received WhatsApp --\n";
    foreach (['whatsapp_driver' => 'cloud_api', 'wa_policy' => 'meta_only', 'wa_meta_templates_on' => true, 'whatsapp_notify_customer' => true, 'notify_customer_on_create' => true,
        'wa_pay_cta_on' => true, 'wa_tpl_meta_on' => true, 'wa_global_daily_cap' => 0, 'wa_paid_daily_limit' => '', 'wa_nepal_no_upi_qr_on' => true] as $kk => $vv) {
        tset($kk, $vv);
    }
    $graph = [];
    $GLOBALS['WA_GRAPH_HOOK'] = static function (string $to, array $body, string $type) use (&$graph): array {
        $graph[] = ['to' => $to, 'type' => $type, 'body' => $body];
        return ['success' => true, 'message_id' => 'wamid.PAY1' . count($graph), 'error' => '', 'http' => 200, 'code' => 0];
    };
    $route = [];
    WaRoute::$transport = static function (string $to, string $text, ?string $image) use (&$route): array {
        $route[] = ['to' => $to, 'what' => $text, 'image' => $image];
        return ['success' => true, 'message_id' => 'wamid.PAY1R' . count($route), 'error' => ''];
    };
    $openWindow = static fn(string $intl) => Database::run(
        "INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('wa_inbound', :k, :v, 'pay1test') ON DUPLICATE KEY UPDATE kvalue = VALUES(kvalue)",
        ['k' => $intl, 'v' => (string) time()]);
    $inB = $mkB('21', []);
    $npB = $mkB('22', ['contact_phone' => '90000663' . '22', 'fx_currency' => 'NPR', 'fx_total' => 3520, 'fx_rate' => 1.6]);
    $openWindow('91' . $inB['contact_phone']);
    $openWindow('91' . $npB['contact_phone']);
    $send = static function (array $b) use (&$graph, &$route): array {
        $graph = []; $route = [];
        Notify::bookingPlaced($b);
        $c = array_values(array_filter($graph, static fn($x) => $x['type'] === 'interactive' && (($x['body']['interactive']['type'] ?? '') === 'cta_url')));
        $i = $c[0]['body']['interactive'] ?? [];
        return ['url' => (string) ($i['action']['parameters']['url'] ?? ''), 'text' => (string) ($i['body']['text'] ?? '')];
    };
    tset('pay_one_page_on', false);
    $d1 = $send($inB);
    check('D off: the Pay button and the text carry pay.php?pnr= with NO key (today)', $d1['url'] === appUrl('pay.php?pnr=' . urlencode((string) $inB['pnr']))
        && str_contains($d1['text'], appUrl('pay.php?pnr=' . urlencode((string) $inB['pnr']))) && !str_contains($d1['text'], '&k='), $d1['url']);
    check('D off: "upload the proof" points at the home page (today)', str_contains($d1['text'], "प्रमाण अपलोड गर्नुहोस्:\n" . appUrl('') . "\n"));
    tset('payment_gateway', 'icici');
    $d2 = $send($inB);
    check('D off + a gateway: the button opens the gateway page (today)', str_contains($d2['url'], 'payment/initiate_payment.php'), $d2['url']);
    tset('pay_one_page_on', true);
    $d3 = $send($inB);
    $keyed = shg_pay_url((string) $inB['pnr'], true);
    check('D on: the button, the pay-page line and the upload-proof line = the keyed pay.php (the booking\'s own number)',
        $d3['url'] === $keyed && substr_count($d3['text'], $keyed) === 2 && !str_contains($d3['text'], "अपलोड गर्नुहोस्:\n" . appUrl('') . "\n"), $d3['url']);
    check('D on: never the gateway page in the button (the page offers it where it fits)', !str_contains($d3['url'], 'initiate_payment'));
    $d4 = $send($npB);
    check('D on: a Nepal sale is never sent to the ₹ bank page (button = its keyed pay.php)', $d4['url'] === shg_pay_url((string) $npB['pnr'], true) && !str_contains($d4['url'], 'initiate_payment'), $d4['url']);
    tset('payment_gateway', '');
    unset($GLOBALS['WA_GRAPH_HOOK']);
    WaRoute::$transport = null;

    /* ---------------- E ---------------- */
    echo "\n-- E. api/book.php (real HTTP) --\n";
    foreach (['whatsapp_notify_customer' => '0', 'whatsapp_notify_admin' => '0', 'sms_enabled' => '0'] as $kk => $vv) { dset($kk, $vv, 'bool'); }
    dset('aisensy_mode', 'off');
    dset('whatsapp_driver', 'click_to_chat');
    dset('daily_service_on', '1', 'bool');
    dset('pay_one_page_on', '0', 'bool');
    dset('pay_checkout_book_first_on', '0', 'bool');
    $srv = Pay1Srv::start(ROOT_PATH);
    if ($srv === null) {
        check('E php -S started', false);
    } else {
        $csrf = 'pay1-lk-' . bin2hex(random_bytes(5));
        $sid  = $srv->session([CSRF_TOKEN_NAME => $csrf]);
        $api  = static function (string $path, array $body) use ($srv, $sid, $csrf): array {
            $r = $srv->req('POST', '/api/' . $path, ['sid' => $sid, 'post' => (string) json_encode($body),
                'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf, 'X-Requested-With: XMLHttpRequest']]);
            return ['code' => $r['code'], 'json' => json_decode($r['body'], true), 'body' => $r['body']];
        };
        $rt = Database::fetch('SELECT from_city, to_city FROM routes WHERE is_active = 1 ORDER BY id LIMIT 1');
        $sr = $api('search.php', ['from' => $rt['from_city'] ?? '', 'to' => $rt['to_city'] ?? '', 'date' => $date]);
        $route = $sr['json']['data']['results'][0] ?? null;
        $seats = [];
        if (is_array($route)) {
            $av = $api('seats.php', ['routeId' => $route['routeId'], 'date' => $date]);
            $fem = (array) ($av['json']['data']['female'] ?? []);
            foreach ((array) ($av['json']['data']['available'] ?? []) as $c) { if (!in_array($c, $fem, true)) { $seats[] = $c; } if (count($seats) >= 2) { break; } }
        }
        if ($route === null || count($seats) < 2) {
            echo "  SKIP  E no bookable route / seats on $date (search HTTP {$sr['code']})\n";
        } else {
            $first = static function ($st, string $fb): string {
                if (!is_array($st) || $st === []) { return $fb; }
                return is_string($st[0]) ? $st[0] : (string) ($st[0]['stop_name'] ?? $fb);
            };
            $req = static fn(string $seat, string $tail): array => ['routeId' => $route['routeId'], 'travelDate' => $date, 'seats' => [$seat],
                'passengers' => [['seat' => $seat, 'name' => 'Pay1 Book ' . $tail, 'age' => 30, 'gender' => 'Male']],
                'contact' => ['phone' => LK_PH . $tail, 'email' => '', 'idType' => 'Voter ID', 'idNum' => 'PAY1LK' . $tail, 'country' => 'NP'],
                'bookingMode' => ($route['coachType'] ?? '') === 'sleeper' ? 'sharing' : null,
                'boarding' => $first($route['boarding'] ?? [], (string) ($rt['from_city'] ?? '')), 'drop' => $first($route['drop'] ?? [], (string) ($rt['to_city'] ?? '')),
                'paymentMethod' => 'upi', 'isCod' => false];
            $b1 = $api('book.php', $req((string) $seats[0], '51'));
            check('E bookFirst off: booked, no payPage in the answer (today)', ($b1['json']['ok'] ?? false) === true && !array_key_exists('payPage', (array) ($b1['json']['data'] ?? [])),
                $b1['code'] . ' ' . mb_substr($b1['body'], 0, 200));
            dset('pay_one_page_on', '1', 'bool');
            dset('pay_checkout_book_first_on', '1', 'bool');
            $b2 = $api('book.php', $req((string) $seats[1], '52'));
            $p2 = (string) ($b2['json']['data']['pnr'] ?? '');
            check('E bookFirst on: payPage = this booking\'s keyed /pay.php', $p2 !== '' && ($b2['json']['data']['payPage'] ?? '') === shg_pay_url($p2, true, true),
                $b2['code'] . ' ' . mb_substr($b2['body'], 0, 200));
            $b3 = $api('book.php', $req((string) $seats[1], '53'));
            check('E the same seats again from this browser: 409 with existingPnr + its pay page (not "seat gone")', $b3['code'] === 409
                && ($b3['json']['fields']['existingPnr'] ?? '') === $p2 && ($b3['json']['fields']['payPage'] ?? '') === shg_pay_url($p2, true, true), $b3['code'] . ' ' . mb_substr($b3['body'], 0, 240));
            $sid2 = $srv->session([CSRF_TOKEN_NAME => $csrf]);
            $r4 = $srv->req('POST', '/api/book.php', ['sid' => $sid2, 'post' => (string) json_encode($req((string) $seats[1], '54')),
                'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]]);
            $j4 = json_decode($r4['body'], true);
            check('E …another browser gets the plain refusal (no foreign PNR, no pay page)', $r4['code'] === 409 && !isset($j4['fields']['existingPnr']), $r4['code'] . ' ' . mb_substr($r4['body'], 0, 200));
            dset('pay_checkout_book_first_on', '0', 'bool');
            dset('pay_one_page_on', '0', 'bool');
        }
    }
} catch (Throwable $e) {
    check('suite ran: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    unset($GLOBALS['WA_GRAPH_HOOK']);
    WaRoute::$transport = null;
    foreach ($fixIds as $id) {
        try { Database::delete('payments', 'booking_id = :b', ['b' => $id]); } catch (Throwable $e) {}
        try { Database::delete('message_logs', 'booking_id = :b', ['b' => $id]); } catch (Throwable $e) {}
        try { Database::delete('bookings', 'id = :i', ['i' => $id]); } catch (Throwable $e) {}
    }
    $cleanup();
    $restore();
}

echo "\n  $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
