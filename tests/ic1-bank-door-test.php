<?php
/**
 * tests/ic1-bank-door-test.php (31 Dec 2026) - the bank's page is always reached from the registered address, and an
 * advance of any sum from the smallest one up is what the bank is asked to charge. The REAL payment pages over HTTP
 * against a pretend bank (tests/pg-fakebank-lib.php), with this server pretending to be the live one by Host name.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
$ROOT = dirname(__DIR__);
const DOOR_PHONE = '9000017791';
const WWW = 'www.shreehariglobal.in';
define('SHG_APP', true);
require_once $ROOT . '/includes/bootstrap.php';
if (!defined('DB_NAME') || preg_match('/^shari_test\d?$/', DB_NAME) !== 1) { echo "  SKIP  not a shari_test database\n"; exit(0); }
foreach (['fare', 'seats', 'qr', 'pdf', 'ticket', 'booking', 'payintents', 'advancepay', 'payadapter', 'secretbox'] as $f) { require_once INCLUDE_PATH . "/$f.php"; }
require_once __DIR__ . '/pg-fakebank-lib.php';
$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $x = ''): void {
    global $pass, $fail; $ok ? $pass++ : $fail++;
    echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . ($ok || $x === '' ? '' : ' - ' . mb_substr($x, 0, 400)) . "\n";
}
$keep = [];
function setKeep(string $k, string $v, string $t = 'string'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]); }
    Settings::set($k, $v, $t, 'payments', false); Settings::flush();
}
function cleanup(): void {
    global $keep;
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone = :p', ['p' => DOOR_PHONE]) as $r) {
        foreach (glob(TICKET_PATH . '/ticket_' . $r['pnr'] . '*') ?: [] as $f) { @unlink($f); }
        foreach (['payment_events', 'payment_reviews', 'notifications', 'message_logs', 'pay_intents'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $r['id']]); } catch (Throwable $e) {}
        }
        try { Database::delete('bookings', 'id = :i', ['i' => (int) $r['id']]); } catch (Throwable $e) {}
    }
    Database::run("DELETE FROM pay_intents WHERE ref LIKE 'SHLDOOR%'");
    Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'icici_initiate%'");
    foreach ($keep as $k => $row) {
        if ($row === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
        else { Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]); }
    }
    $keep = []; Settings::flush();
}
$why = FakeBank::install($ROOT);
if ($why !== '') { echo "  SKIP  $why\n"; exit(0); }
/* this server plays the live one: the registered address is www…in, and APP_URL says so before config does */
$cfg = $ROOT . '/payment/icici_config.php';
file_put_contents($cfg, str_replace("'http://localhost'", "'https://" . WWW . "'", (string) file_get_contents($cfg)));
$ini = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ic1-door-' . getmypid(); mkdir($ini);
file_put_contents("$ini/app.php", "<?php define('APP_URL', 'https://" . WWW . "');");
file_put_contents("$ini/x.ini", 'auto_prepend_file="' . str_replace('\\', '/', $ini) . "/app.php\"\n");
putenv('PHP_INI_SCAN_DIR=' . $ini);
cleanup();
register_shutdown_function(static function () use ($ini): void { cleanup(); @unlink("$ini/app.php"); @unlink("$ini/x.ini"); @rmdir($ini); });
foreach (['whatsapp_notify_customer', 'whatsapp_notify_admin', 'email_enabled'] as $k) { setKeep($k, '0', 'bool'); }
setKeep('pay_provider_autoconfirm_on', '1', 'bool'); setKeep('payment_gateway', 'icici');
setKeep('advance_pay_on', '1', 'bool'); setKeep('advance_pay_min', '500', 'int');
$S = FakeBank::serve($ROOT, 1)[0] ?? '';
if ($S === '') { echo '  FAIL  the server did not start ' . FakeBank::serverLog() . "\n"; exit(1); }
$get = static function (string $path, string $host, ?array $post = null) use ($S): array {
    $c = curl_init($S . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ['Host: ' . $host, 'X-Forwarded-Proto: https']]
        + ($post !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)] : []));
    $r = (string) curl_exec($c); $n = (int) curl_getinfo($c, CURLINFO_HEADER_SIZE); $h = substr($r, 0, $n);
    return ['code' => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'loc' => preg_match('/^Location:\s*(\S+)/mi', $h, $m) === 1 ? $m[1] : '', 'head' => $h, 'body' => substr($r, $n)];
};
$route = Database::fetch("SELECT * FROM routes WHERE coach_type='sleeper' AND is_active=1 ORDER BY id LIMIT 1");
$day = 140;
$mk = static function (?string $adv) use ($route, &$day): array {
    do { $d = date('Y-m-d', strtotime(todayISO() . ' +' . $day-- . ' days')); } while ((int) Database::scalar('SELECT COUNT(*) FROM booking_legs WHERE travel_date = :d', ['d' => $d], 0) > 0);
    Seats::schedule((int) $route['id'], $d);
    $r = BookingService::create(['routeId' => (int) $route['id'], 'travelDate' => $d, 'seats' => ['L22'], 'passengers' => [['name' => 'ZZTEST door', 'age' => 30, 'gender' => 'Male']],
        'contact' => ['phone' => DOOR_PHONE], 'bookingMode' => 'sharing', 'paymentMethod' => 'upi', 'isCod' => false, 'boarding' => ''] + ($adv !== null ? ['advance' => $adv] : []));
    return Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $r['pnr']]);
};
$go = static fn(array $b): string => '/payment/initiate_payment.php?pnr=' . rawurlencode((string) $b['pnr']) . '&k=' . rawurlencode(Ticket::downloadToken((string) $b['pnr']));

echo "\n=== ic1: the door to the bank ===\n";
$b = $mk('700');
check('an advance of ₹700 (more than the smallest) is taken as asked', (float) $b['advance_amount'] === 700.0, (string) json_encode($b['advance_amount']));
$r = $get($go($b), 'shreehariglobal.network');
check('.network: brought to the registered address, with the booking\'s key', $r['code'] === 303 && $r['loc'] === 'https://' . WWW . $go($b), $r['code'] . ' ' . $r['loc'] . ' ' . strip_tags($r['body']));
check('  …and nothing was started at the bank yet', FakeBank::sales() === [] && (int) Database::scalar('SELECT COUNT(*) FROM pay_intents WHERE booking_id = :b', ['b' => $b['id']], 0) === 0);
$r = $get($go($b), WWW);
check('registered address: a page of ours that goes on to the bank, not a bare redirect', $r['code'] === 200 && $r['loc'] === '' && str_contains($r['body'], 'href="https://pgpayuat.icici.bank.in/pg/showPayPage?tranCtx=ctx"')
    && str_contains($r['body'], 'location.replace('), $r['code'] . ' ' . $r['loc'] . ' ' . strip_tags($r['body']));
check('  …that lets the bank see where the visit comes from', !str_contains($r['body'], 'no-referrer') && !str_contains(strtolower($r['head']), 'no-referrer') && !str_contains($r['body'], 'noreferrer'));
check('  …and is never kept by the browser', stripos($r['head'], 'no-store') !== false);
$sale = FakeBank::sales()[0] ?? [];
check('the bank is asked for exactly ₹700.00', ($sale['amount'] ?? '') === '700.00', (string) json_encode($sale['amount'] ?? null));
$r = $get(str_replace('&k=', '&k=x', $go($b)), 'shreehariglobal.network');
check('a wrong key on .network gets no key and no door', $r['code'] === 404 && $r['loc'] === '', $r['code'] . ' ' . $r['loc']);
$txn = (string) ($sale['merchantTxnNo'] ?? '');
FakeBank::answer($txn, 'SUC', '700.00');
$r = $get('/payment/payment_return.php', WWW, FakeBank::sign(['merchantId' => FakeBank::MERCHANT, 'merchantTxnNo' => $txn, 'responseCode' => '0000', 'txnID' => 'T' . substr(md5($txn), 0, 10), 'amount' => '700.00']));
$b2 = Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => $b['id']]);
$p  = Database::fetchAll('SELECT method, status, amount FROM payments WHERE booking_id = :b ORDER BY id', ['b' => $b['id']]);
check('₹700 paid: the seat is confirmed by itself, the rest is owed at boarding', (string) $b2['status'] === 'confirmed' && count($p) === 2 && $p[0]['status'] === 'verified' && (float) $p[0]['amount'] === 700.0
    && $p[1]['status'] === 'cod_pending' && abs((float) $p[1]['amount'] - ((float) $b['total_amount'] - 700)) < 0.01, $b2['status'] . ' ' . json_encode($p));
$b = $mk(null);
$get($go($b), WWW);
check('no advance chosen: the whole fare is asked', (string) (FakeBank::sales()[1]['amount'] ?? '') === number_format((float) $b['total_amount'], 2, '.', ''));

echo "--- the Pay Lab's link (it lives on .network) ---\n";
$bank = 'https://pgpay.icici.bank.in/pg/api/v2/authRedirect?tranCtx=abc%2Bd';
$enc = rtrim(strtr(base64_encode($bank), '+/', '-_'), '=');
$sig = hash_hmac('sha256', 'bank_go|' . $bank, (string) APP_KEY);
$r = $get("/payment/bank_go.php?u=$enc&s=$sig", WWW);
check('our own signed link goes on to the bank', $r['code'] === 200 && str_contains($r['body'], 'href="' . $bank . '"'), $r['code'] . ' ' . strip_tags($r['body']));
check('a changed signature opens nothing', $get("/payment/bank_go.php?u=$enc&s=" . strrev($sig), WWW)['code'] === 404);
$bad = 'https://evil.example/?icici.bank.in'; $be = rtrim(strtr(base64_encode($bad), '+/', '-_'), '=');
check('another site, even signed, opens nothing', $get("/payment/bank_go.php?u=$be&s=" . hash_hmac('sha256', 'bank_go|' . $bad, (string) APP_KEY), WWW)['code'] === 404);
PayIntents::create(null, 'icici', 'lab_sale', 'SHLDOOR0001', 1.0, 'production', null, 900);
FakeBank::answer('SHLDOOR0001', 'SUC', '1.00');
$r = $get('/payment/payment_return.php', WWW, FakeBank::sign(['merchantId' => FakeBank::MERCHANT, 'merchantTxnNo' => 'SHLDOOR0001', 'responseCode' => '0000', 'txnID' => 'T1', 'amount' => '1.00']));
check('a ₹1 lab test is kept as paid on the way back, even when the owner is signed out', (string) Database::scalar("SELECT state FROM pay_intents WHERE ref = 'SHLDOOR0001'", [], '') === 'paid' && str_contains($r['loc'], 'pay-lab.php?ref=SHLDOOR0001'), $r['loc']);
PayIntents::create(null, 'icici', 'lab_sale', 'SHLDOOR0002', 1.0, 'production', null, 900);
FakeBank::answer('SHLDOOR0002', 'PENDING');
$get('/payment/payment_return.php', WWW, FakeBank::sign(['merchantId' => FakeBank::MERCHANT, 'merchantTxnNo' => 'SHLDOOR0002', 'responseCode' => '0000', 'txnID' => 'T2', 'amount' => '1.00']));
check('  …but never on the browser\'s word alone', (string) Database::scalar("SELECT state FROM pay_intents WHERE ref = 'SHLDOOR0002'", [], '') === 'open');

require_once $ROOT . '/payment/icici_booking.php';
check('which door: .network and the bare name are other doors, www is not, a copy elsewhere never moves',
    icici_other_door('shreehariglobal.network', 'https://' . WWW) === 'https://' . WWW && icici_other_door('shreehariglobal.in', 'https://' . WWW) === 'https://' . WWW
    && icici_other_door(WWW . ':443', 'https://' . WWW) === '' && icici_other_door('127.0.0.1:8899', 'http://127.0.0.1:8899') === '');
setKeep('icici_upi_qr_on', '0', 'bool');
check('with Instant UPI off the button says the bank page takes UPI', str_starts_with((new IciciAdapter())->label()['en'], 'UPI'));
if ($fail > 0) { echo mb_substr(FakeBank::serverLog(), -1500) . "\n"; }
echo "\n  $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
