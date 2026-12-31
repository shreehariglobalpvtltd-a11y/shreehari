<?php
/**
 * =====================================================================
 *  tests/p1-pg-gate-test.php - the Phase 1 GATE (p1, 14 Dec 2026, P3-1)
 *
 *  The REAL payment pages over HTTP (initiate_payment, payment_return, payment_webhook) against a
 *  pretend bank (tests/pg-fakebank-lib.php). Nothing reaches a real bank, nobody is messaged.
 *
 *   1 success       return then advice: one ICICI proof, one ticket, confirmed once, no Set-Cookie
 *   2 failure       the bank says rejected: pg=fail, attempt failed, not confirmed; a bad hash stores nothing
 *   3 timeout       the bank is silent: pg=wait, nothing confirmed; the late advice still confirms it
 *   4 duplicate     return and advice at the same moment, then three replays: one proof, one ticket
 *   5 double click  Pay pressed again and again: capped; two PAID attempts (also at the same moment):
 *                   one is recorded, the other is held for the office
 *   6 amount tamper another amount in the URL, in the message, or charged at the bank: never confirmed
 *   7 UAT           test money is recorded as TEST, the booking stays pending, nobody can approve it
 *
 *   SHG_GATE=1: a SKIP is a failure (the release gate must really run).
 *   php -c .claude/php-dev.ini -d extension=php_sodium.dll tests/p1-pg-gate-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
$ROOT = dirname(__DIR__);
const GATE_PHONE = '9000017764';

$skip = static function (string $why): never {
    $bad = (string) getenv('SHG_GATE') === '1';
    echo '  ' . ($bad ? 'FAIL' : 'SKIP') . "  $why\n";
    exit($bad ? 1 : 0);
};
define('SHG_APP', true);
require_once $ROOT . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { $skip('not the shari_test database'); }
foreach (['fare', 'seats', 'qr', 'pdf', 'ticket', 'booking', 'payintents', 'paymentrisk'] as $f) { require_once INCLUDE_PATH . "/$f.php"; }
require_once __DIR__ . '/pg-fakebank-lib.php';

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? ' - ' . mb_substr($extra, 0, 500) : '') . "\n"; }
}
$keep = [];
function setKeep(string $k, string $v, string $t = 'string'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]); }
    Settings::set($k, $v, $t, 'payments', false);
    Settings::flush();
}
function cleanup(): void {
    global $keep;
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone = :p', ['p' => GATE_PHONE]) as $r) {
        foreach (glob(TICKET_PATH . '/ticket_' . $r['pnr'] . '*') ?: [] as $f) { @unlink($f); }
        foreach (['booking_collections', 'agent_ledger', 'payment_events', 'payment_reviews', 'notifications', 'message_logs', 'pay_intents'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $r['id']]); } catch (Throwable $e) {}
        }
        try { Database::run('DELETE FROM audit_logs WHERE entity_id = :p', ['p' => $r['pnr']]); } catch (Throwable $e) {}
        try { Database::delete('bookings', 'id = :i', ['i' => (int) $r['id']]); } catch (Throwable $e) {}
    }
    try { Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'icici_initiate%'"); } catch (Throwable $e) {}
    foreach ($keep as $k => $row) {
        if ($row === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
        else { Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]); }
    }
    $keep = [];
    Settings::flush();
}

echo "\n=== p1: the payment gate - the real pages, a pretend bank ===\n\n";
$why = FakeBank::install($ROOT);
if ($why !== '') { $skip($why); }
cleanup();
register_shutdown_function('cleanup');
foreach (['whatsapp_notify_customer', 'whatsapp_notify_admin', 'email_enabled'] as $k) { setKeep($k, '0', 'bool'); }
setKeep('pay_provider_autoconfirm_on', '1', 'bool');
setKeep('icici_strict_fields_on', '1', 'bool');
setKeep('payment_gateway', 'icici');
$srv = FakeBank::serve($ROOT, 2);
if ($srv === []) { echo "  FAIL  the two php -S servers did not start\n" . FakeBank::serverLog(); exit(1); }
[$S1, $S2] = $srv;

/* several requests, all at the same moment; each: [url, post-array | json-string | null] */
$http = static function (array $reqs): array {
    $mh = curl_multi_init(); $hs = [];
    foreach ($reqs as $i => [$url, $body]) {
        $c = curl_init($url);
        $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 90, CURLOPT_USERAGENT => 'p1-gate-test'];
        if ($body !== null) {
            $opt[CURLOPT_POST] = true;
            $opt[CURLOPT_POSTFIELDS] = is_array($body) ? http_build_query($body) : $body;
            if (!is_array($body)) { $opt[CURLOPT_HTTPHEADER] = ['Content-Type: application/json']; }
        }
        curl_setopt_array($c, $opt);
        curl_multi_add_handle($mh, $c); $hs[$i] = $c;
    }
    do { $st = curl_multi_exec($mh, $on); if ($on) { curl_multi_select($mh, 0.2); } } while ($on && $st === CURLM_OK);
    $out = [];
    foreach ($hs as $i => $c) {
        $raw = (string) curl_multi_getcontent($c); $hl = (int) curl_getinfo($c, CURLINFO_HEADER_SIZE);
        $head = substr($raw, 0, $hl);
        $out[$i] = ['code' => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'head' => $head, 'body' => substr($raw, $hl),
            'loc' => preg_match('/^Location:\s*(\S+)/mi', $head, $m) === 1 ? $m[1] : ''];
        curl_multi_remove_handle($mh, $c);
    }
    return $out;
};
$ret  = static fn(string $s, array $d): array => [$s . '/payment/payment_return.php', $d];
$hook = static fn(string $s, array $d): array => [$s . '/payment/payment_webhook.php', (string) json_encode($d)];

$dates = [];
for ($i = 139; $i >= 60 && count($dates) < 24; $i--) {
    $d = date('Y-m-d', strtotime(todayISO() . " +$i days"));
    if ((int) Database::scalar('SELECT COUNT(*) FROM booking_legs WHERE travel_date = :d', ['d' => $d], 0) === 0) { $dates[] = $d; }
}
$route = Database::fetch("SELECT * FROM routes WHERE coach_type='sleeper' AND is_active=1 ORDER BY id LIMIT 1");
if ($route === null || count($dates) < 20) { echo "  FAIL  no sleeper route / free dates in the test database\n"; exit(1); }
$mk = static function () use ($route, &$dates): array {
    $TD = (string) array_shift($dates);
    Seats::schedule((int) $route['id'], $TD);
    $res = BookingService::create(['routeId' => (int) $route['id'], 'travelDate' => $TD, 'seats' => ['L22'],
        'passengers' => [['name' => 'ZZTEST gate', 'age' => 30, 'gender' => 'Male']],
        'contact' => ['phone' => GATE_PHONE], 'bookingMode' => 'sharing', 'paymentMethod' => 'upi', 'isCod' => false, 'boarding' => '']);
    return Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $res['pnr']]);
};
$amt    = static fn(array $b): string => number_format((float) $b['total_amount'], 2, '.', '');
$status = static fn(array $b): string => (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => (int) $b['id']], '');
$pays   = static fn(array $b): array => Database::fetchAll('SELECT * FROM payments WHERE booking_id = :b ORDER BY id', ['b' => (int) $b['id']]);
$proofs = static fn(array $b): array => array_values(array_filter($pays($b), static fn($p) => str_starts_with((string) $p['utr_number'], 'ICICI-')));
$tickets = static fn(array $b): int => (int) Database::scalar('SELECT COUNT(*) FROM tickets WHERE booking_id = :b', ['b' => (int) $b['id']], 0);
$confirms = static fn(array $b): int => (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE entity_id = :p AND action = 'booking.confirm'", ['p' => (string) $b['pnr']], 0);
$alerts = static fn(array $b, string $like): int => (int) Database::scalar("SELECT COUNT(*) FROM notifications WHERE audience = 'admin' AND booking_id = :b AND title LIKE :t", ['b' => (int) $b['id'], 't' => $like . '%'], 0);
$intent = static fn(string $ref): array => Database::fetch('SELECT state, last_code FROM pay_intents WHERE ref = :r', ['r' => $ref]) ?? [];
/* the customer presses Pay on their own keyed link; the reference is the one OUR page sent the bank */
$press = static function (array $b, string $extra = '') use ($http, $S1): array {
    Database::run("DELETE FROM rate_limits WHERE bucket = 'icici_initiate'");      // per-IP bucket: every test request is 127.0.0.1
    $n = count(FakeBank::sales());
    $r = $http([[$S1 . '/payment/initiate_payment.php?pnr=' . rawurlencode((string) $b['pnr']) . '&k=' . rawurlencode(Ticket::downloadToken((string) $b['pnr'])) . $extra, null]])[0];
    $s = FakeBank::sales();
    return $r + ['sale' => count($s) > $n ? end($s) : [], 'ref' => count($s) > $n ? (string) end($s)['merchantTxnNo'] : ''];
};
$msg = static fn(string $ref, string $code, array $more = []): array => FakeBank::sign($more + ['responseCode' => $code, 'respDescription' => 'x',
    'merchantId' => FakeBank::MERCHANT, 'merchantTxnNo' => $ref, 'txnID' => 'T' . substr(md5($ref), 0, 10), 'paymentDateTime' => date('YmdHis'), 'paymentID' => '1234']);
$utrOf = static fn(string $ref): string => 'ICICI-T' . substr(md5($ref), 0, 10);
$rest = static function (): void { @unlink(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shg-icici-rest'); };
$rest();

/* ---------------- 1 success ---------------- */
echo "-- 1 success\n";
$b = $mk(); $p = $press($b);
/* ic1 (31 Dec 2026): the browser goes on from a page of ours (icici_bank_hop), not a bare 302 - the bank checks where a visit comes from */
$atBank = static fn(array $r): bool => $r['code'] === 200 && str_contains($r['body'], 'href="https://pgpayuat.icici.bank.in/');
check('1 Pay sends the browser to the bank (our last page, the bank\'s own https host)', $atBank($p), $p['code'] . ' ' . $p['loc'] . ' ' . strip_tags($p['body']));
check('1 the bank is asked to charge exactly the booking total', ($p['sale']['amount'] ?? '') === $amt($b), json_encode($p['sale']['amount'] ?? null));
check('1 the attempt is on record (open)', ($intent($p['ref'])['state'] ?? '') === 'open');
FakeBank::answer($p['ref'], 'SUC', $amt($b));
$r = $http([$ret($S1, $msg($p['ref'], '0000'))])[0];
check('1 the return goes on to the pay page: 303 pg=ok for this PNR', $r['code'] === 303 && str_contains($r['loc'], 'pg=ok') && str_contains($r['loc'], rawurlencode((string) $b['pnr'])), $r['code'] . ' ' . $r['loc']);
check('1 ... with no Set-Cookie (the customer\'s own session is kept) and no ticket key in the URL', stripos($r['head'], 'Set-Cookie:') === false && !str_contains($r['loc'], 'k='), $r['head']);
$w = $http([$hook($S2, $msg($p['ref'], '0000'))])[0];
check('1 the advice after it: 200 received', $w['code'] === 200 && str_contains($w['body'], 'received'), $w['code'] . ' ' . $w['body']);
$pr = $proofs($b);
check('1 exactly one payment row, the bank proof, marked icici_paid and verified', count($pays($b)) === 1 && count($pr) === 1 && $pr[0]['match_hint'] === 'icici_paid' && $pr[0]['status'] === 'verified', json_encode($pays($b)));
check('1 the booking is confirmed ONCE, with one ticket', $status($b) === 'confirmed' && $confirms($b) === 1 && $tickets($b) === 1, $status($b) . ' confirms=' . $confirms($b) . ' tickets=' . $tickets($b));
check('1 the attempt is closed as paid, with one audit row', ($intent($p['ref'])['state'] ?? '') === 'paid'
    && (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE entity_id = :p AND action = 'pay_intent.paid'", ['p' => (string) $b['pnr']], 0) === 1);

/* ---------------- 2 failure ---------------- */
echo "-- 2 failure\n";
$b = $mk(); $p = $press($b);
FakeBank::answer($p['ref'], 'REJ');
$r = $http([$ret($S1, $msg($p['ref'], '039'))])[0];
check('2 the bank says rejected: 303 pg=fail', $r['code'] === 303 && str_contains($r['loc'], 'pg=fail'), $r['code'] . ' ' . $r['loc']);
check('2 ... the attempt is failed, nothing recorded, the booking still waits', ($intent($p['ref'])['state'] ?? '') === 'failed' && $proofs($b) === [] && $status($b) === 'pending' && $tickets($b) === 0);
$rj = $press($b);
check('2 the customer can try again after a failure', $atBank($rj) && $rj['ref'] !== '' && $rj['ref'] !== $p['ref'], (string) $rj['code']);
$b = $mk(); $p = $press($b);
FakeBank::answer($p['ref'], 'SUC', $amt($b));
$bad = ['secureHash' => str_repeat('0', 64)] + $msg($p['ref'], '0000'); $n0 = FakeBank::asked();
[$r, $w] = $http([$ret($S1, $bad), $hook($S2, $bad)]);
check('2 a wrong signature: the return answers 400, the advice 403', $r['code'] === 400 && $w['code'] === 403, $r['code'] . '/' . $w['code']);
check('2 ... nothing stored, the bank not even asked', $proofs($b) === [] && $status($b) === 'pending' && FakeBank::asked() === $n0);

/* ---------------- 3 timeout ---------------- */
echo "-- 3 timeout\n";
$b = $mk(); $p = $press($b);
FakeBank::answer($p['ref'], 'NONE');
$r = $http([$ret($S1, $msg($p['ref'], '0000'))])[0];
check('3 the bank does not answer: 303 pg=wait - even though the browser says "success"', $r['code'] === 303 && str_contains($r['loc'], 'pg=wait'), $r['code'] . ' ' . $r['loc']);
check('3 ... nothing confirmed, the attempt stays open', $status($b) === 'pending' && $proofs($b) === [] && ($intent($p['ref'])['state'] ?? '') === 'open');
$n0 = FakeBank::asked();
$http([$ret($S1, $msg($p['ref'], '0000'))]);
check('3 ... a second return within a minute does not keep the customer waiting on the bank again', FakeBank::asked() === $n0);
FakeBank::answer($p['ref'], 'PENDING');
$w = $http([$hook($S2, $msg($p['ref'], '0000'))])[0];
check('3 "in process" at the bank: the advice is answered 200 and still nothing is confirmed', $w['code'] === 200 && $status($b) === 'pending' && $proofs($b) === []);
FakeBank::answer($p['ref'], 'SUC', $amt($b));
$w = $http([$hook($S2, $msg($p['ref'], '0000'))])[0];
check('3 the bank answers late: the advice alone (browser closed) confirms the ticket', $w['code'] === 200 && $status($b) === 'confirmed' && $tickets($b) === 1, $status($b));
$rest();

/* ---------------- 4 duplicate callback ---------------- */
echo "-- 4 duplicate callback\n";
for ($i = 1; $i <= 3; $i++) {
    $b = $mk(); $p = $press($b);
    FakeBank::answer($p['ref'], 'SUC', $amt($b));
    [$r, $w] = $http([$ret($S1, $msg($p['ref'], '0000')), $hook($S2, $msg($p['ref'], '0000'))]);
    check("4[$i] return + advice at the same moment: both answered (303 pg=ok / 200)", $r['code'] === 303 && str_contains($r['loc'], 'pg=ok') && $w['code'] === 200, $r['code'] . ' ' . $r['loc'] . ' / ' . $w['code'] . ' ' . $w['body']);
    check("4[$i] ... one proof, confirmed once, one ticket", count($pays($b)) === 1 && count($proofs($b)) === 1 && $status($b) === 'confirmed' && $confirms($b) === 1 && $tickets($b) === 1,
        'pays=' . count($pays($b)) . ' ' . $status($b) . ' confirms=' . $confirms($b) . ' tickets=' . $tickets($b));
    check("4[$i] ... and no false \"refund by hand\" alert", $alerts($b, 'ICICI') === 0, (string) json_encode(Database::fetchAll('SELECT title, body FROM notifications WHERE booking_id = :b', ['b' => (int) $b['id']])));
}
$before = $pays($b);
$codes = array_column($http([$hook($S1, $msg($p['ref'], '0000')), $hook($S2, $msg($p['ref'], '0000')), $hook($S1, $msg($p['ref'], '0000'))]), 'code');
check('4 three replays of the advice: all 200, the payment row untouched', $codes === [200, 200, 200] && $pays($b) === $before && $confirms($b) === 1 && $tickets($b) === 1, json_encode($codes));
$other = $mk();
$b36 = static fn(array $x): string => strtoupper(base_convert((string) $x['id'], 10, 36));
$swap = ['merchantTxnNo' => 'SH' . $b36($other) . substr($p['ref'], 2 + strlen($b36($b)))] + $msg($p['ref'], '0000');
$w = $http([$hook($S2, $swap)])[0];
check('4 a paid message pointed at another booking: refused, that booking untouched', $w['code'] === 403 && $status($other) === 'pending' && $proofs($other) === [], (string) $w['code']);

/* ---------------- 5 double click ---------------- */
echo "-- 5 double click\n";
$b = $mk();
$clicks = [];
for ($i = 0; $i < 5; $i++) { $clicks[] = $press($b); }
$opened = array_values(array_filter($clicks, $atBank));
/* today's rule is at most 3 open bank pages; "only one" waits for the owner (P2-3, a pinned bank file) */
check('5 Pay pressed 5 times: at most 3 bank pages, then 429', count($opened) === 3 && $clicks[3]['code'] === 429 && $clicks[4]['code'] === 429, json_encode(array_column($clicks, 'code')));
check('5 ... each with its own reference', count(array_unique(array_column($opened, 'ref'))) === 3);
foreach ($opened as $o) { FakeBank::answer($o['ref'], 'SUC', $amt($b)); }
$r1 = $http([$ret($S1, $msg($opened[0]['ref'], '0000'))])[0];
$r2 = $http([$ret($S1, $msg($opened[1]['ref'], '0000'))])[0];
check('5 two of them PAID: the first confirms, the second is held (pg=held, "do not pay again")', str_contains($r1['loc'], 'pg=ok') && str_contains($r2['loc'], 'pg=held'), $r1['loc'] . ' | ' . $r2['loc']);
$pr = $proofs($b);
check('5 ... the first proof stays on the ticket; the second money is marked HELD, one office alert', count($pays($b)) === 1 && ($pr[0]['utr_number'] ?? '') === $utrOf($opened[0]['ref'])
    && ($intent($opened[1]['ref'])['last_code'] ?? '') === 'HELD' && $alerts($b, 'ICICI second payment') === 1, json_encode([$pr, $intent($opened[1]['ref'])]));
for ($i = 1; $i <= 3; $i++) {
    $b = $mk(); $x = $press($b); $y = $press($b);
    foreach ([$x, $y] as $o) { FakeBank::answer($o['ref'], 'SUC', $amt($b)); }
    [$ra, $rb] = $http([$ret($S1, $msg($x['ref'], '0000')), $ret($S2, $msg($y['ref'], '0000'))]);
    $held = array_values(array_filter([$x, $y], static fn($o) => ($intent($o['ref'])['last_code'] ?? '') === 'HELD'));
    $win  = array_values(array_filter([$x, $y], static fn($o) => ($intent($o['ref'])['last_code'] ?? '') !== 'HELD'));
    $okUtr = (string) ($proofs($b)[0]['utr_number'] ?? '');
    check("5[$i] two different paid attempts at the same moment: one on the ticket, the other HELD - no money is lost", $status($b) === 'confirmed' && $tickets($b) === 1 && count($pays($b)) === 1
        && count($held) === 1 && count($win) === 1 && $okUtr === $utrOf($win[0]['ref']) && $alerts($b, 'ICICI') === 1,
        json_encode([$ra['loc'], $rb['loc'], $intent($x['ref']), $intent($y['ref']), $okUtr, $alerts($b, 'ICICI')]));
}

/* ---------------- 6 amount tamper ---------------- */
echo "-- 6 amount tamper\n";
$b = $mk(); $p = $press($b, '&amount=1&total=1');
check('6 &amount=1 in the URL: the bank is still asked for the real total', $atBank($p) && ($p['sale']['amount'] ?? '') === $amt($b), json_encode($p['sale']['amount'] ?? null));
FakeBank::answer($p['ref'], 'SUC', '1.00');
$r = $http([$ret($S1, $msg($p['ref'], '0000', ['amount' => $amt($b)]))])[0];
check('6 the bank charged 1.00 while the message says the full fare: held, NOT confirmed', str_contains($r['loc'], 'pg=held') && $status($b) === 'pending' && $tickets($b) === 0 && $proofs($b) === [], $r['loc'] . ' ' . $status($b));
check('6 ... the office is told once (amount mismatch)', $alerts($b, 'ICICI amount mismatch') === 1);
$b = $mk(); $p = $press($b);
FakeBank::answer($p['ref'], 'SUC', $amt($b));
$m = $msg($p['ref'], '0000', ['amount' => '1.00']); $m['amount'] = $amt($b);          // changed after signing
[$r, $w] = $http([$ret($S1, $m), $hook($S2, $m)]);
check('6 the amount edited after the bank signed: 400 / 403, nothing stored', $r['code'] === 400 && $w['code'] === 403 && $status($b) === 'pending' && $proofs($b) === [], $r['code'] . '/' . $w['code']);
FakeBank::answer($p['ref'], 'SUC', '');
$r = $http([$ret($S1, $msg($p['ref'], '0000'))])[0];
check('6 the bank does not state the amount: never auto-confirmed, a person decides', $status($b) === 'pending' && $tickets($b) === 0, $status($b) . ' ' . $r['loc']);
$b = $mk();
$r = $http([[$S1 . '/payment/initiate_payment.php?pnr=' . rawurlencode((string) $b['pnr']), null]])[0];
check('6 somebody who only knows the PNR cannot open a payment (404)', $r['code'] === 404, (string) $r['code']);

/* ---------------- 7 UAT ---------------- */
echo "-- 7 UAT test money\n";
$b = $mk(); $p = $press($b);
FakeBank::answer($p['ref'], 'SUC', $amt($b));
FakeBank::env('uat');
$r = $http([$ret($S1, $msg($p['ref'], '0000'))])[0];
$pr = $proofs($b);
check('7 UAT success: recorded as TEST money, the booking stays pending, no ticket', count($pr) === 1 && $pr[0]['match_hint'] === 'icici_uat_test' && $status($b) === 'pending' && $tickets($b) === 0, json_encode($pr));
$e7 = '';
try { PaymentRisk::assertApprovable((int) $b['id'], Database::fetch("SELECT * FROM admins WHERE role = 'superadmin' ORDER BY id LIMIT 1") ?? [], ['via' => 'queue']); } catch (Throwable $e) { $e7 = $e->getMessage(); }
check('7 ... and no person can approve it as real money', $e7 === PaymentRisk::UAT_REFUSED, $e7);
Database::run("DELETE FROM rate_limits WHERE bucket = 'icici_initiate'");
$u = $mk();
$r = $http([[$S1 . '/payment/initiate_payment.php?pnr=' . rawurlencode((string) $u['pnr']) . '&k=' . rawurlencode(Ticket::downloadToken((string) $u['pnr'])), null]])[0];
check('7 a customer never reaches the UAT bank page (409)', $r['code'] === 409, (string) $r['code']);

$log = FakeBank::serverLog();
check('no PHP fatal / warning on any payment page', !preg_match('/PHP (Fatal|Parse|Warning)/i', $log), preg_match('/PHP (Fatal|Parse|Warning)[^\n]*/i', $log, $mm) === 1 ? $mm[0] : '');
echo "\n  p1-pg-gate: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
