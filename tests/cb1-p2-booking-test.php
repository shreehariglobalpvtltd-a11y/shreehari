<?php
/**
 * =====================================================================
 *  cb1-p2-booking-test.php — /api/v2 Part 2 over real HTTP (3 Dec 2026).
 *
 *  Customer booking, payment, ticket, cancel request, points, against a
 *  dev server on the LOCAL test DB (default APP_URL; argv[1] wins). Two
 *  throwaway customers sign in with test numbers (otp_test_phones, the
 *  code comes back as debug_code); nothing is sent anywhere (every sender
 *  switch is put to off, no provider keys are used), no real payment.
 *  Every booking, hold, coupon, user and setting it makes is removed /
 *  put back - also from a shutdown function.
 *
 *    switch OFF (api_v2_book_on / api_v2_loyalty_on) = 404 API_OFF
 *    search == the departures api/search.php lists, seats_left == /seats
 *    hold -> book with Idempotency-Key: replay = same answer, ONE booking;
 *      other body = 409 IDEMPOTENCY_MISMATCH; no key = 400
 *    a seat held / sold to someone else = 409 SEAT_TAKEN; double booking impossible
 *    UTR submit (proof stored, booking NOT confirmed), the same UTR on another
 *      booking = 409 UTR_USED; Fonepay QR refused for an India sale; ICICI off = 503
 *    COD where allow_cod allows it -> ticket links; cancel = a REQUEST only
 *    coupon applied at book time (redemption row) + /quote preview
 *    points + friend code read-only
 *    an agent (bearer) opens only the tickets he sold: 404 on another's PNR
 *    a cookie customer's POST /holds and /bookings without X-CSRF-Token = 419 CSRF
 *    a Nepal sale (रू chosen) gets the Fonepay QR
 *    points spent at booking only while api_v2_loyalty_on (+ audit api_v2.points_redeem)
 *    cod_otp_on: pay at boarding for another unproven number = 409 COD_OTP_REQUIRED
 *      (made with a live code + the resend gap, so nothing is ever sent)
 *
 *     php -c .claude/php-dev.ini -d extension=php_sodium.dll tests/cb1-p2-booking-test.php [base-url]
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/holdrelease.php';

if (!str_contains(strtolower((string) DB_NAME), 'test') || (defined('APP_ENV') && APP_ENV === 'production')) {
    echo "Refusing: this test runs only on a local *test* database outside production.\n";
    exit(1);
}
$BASE = rtrim($argv[1] ?? (getenv('SHG_V2_BASE') ?: APP_URL), '/');
$host = strtolower((string) parse_url($BASE, PHP_URL_HOST));
if (!in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
    echo "Refusing: base URL must be a local dev server (got $host).\n";
    exit(1);
}

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 600) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

const C1 = '9812300081';   // customer A (+977 test number)
const C2 = '9812300082';   // customer B
const DEV1 = 'cb1-test-device-000a';
const DEV2 = 'cb1-test-device-000b';
const COUPON = 'CB1TEST100';
const C3 = '9812300083';   // a third number: "for somebody else" (COD phone check)
const AGENT_USER = 'cb1_agent';

$JARS = [];
function jar(string $n): string { global $JARS; return $JARS[$n] ??= (string) tempnam(sys_get_temp_dir(), 'cb1jar'); }

/** @return array{0:int,1:string,2:?array,3:string} */
function http(string $method, string $url, ?array $body = null, array $hdr = [], ?string $jarName = null): array {
    $ch = curl_init($url);
    $h = array_merge(['Accept: application/json'], $hdr);
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90, CURLOPT_NOPROXY => '*', CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => true];
    if ($jarName !== null) { $opt[CURLOPT_COOKIEFILE] = jar($jarName); $opt[CURLOPT_COOKIEJAR] = jar($jarName); }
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
function v2(string $method, string $path, ?array $body = null, array $hdr = [], ?string $jar = null): array {
    global $BASE;
    return http($method, $BASE . '/api/v2' . $path, $body, $hdr, $jar);
}
function csrfOf(string $jarName, string $url): string {
    [, $body] = http('GET', $url, null, ['Accept: text/html'], $jarName);
    if (preg_match('/"csrf":"([a-f0-9]{64})"/', $body, $m)) { return $m[1]; }
    if (preg_match('/name="' . preg_quote(CSRF_TOKEN_NAME, '/') . '" value="([a-f0-9]{64})"/', $body, $m)) { return $m[1]; }
    return '';
}
function errCode(?array $j): string { return (string) ($j['error']['code'] ?? ''); }
function setS(string $k, mixed $v, string $t = 'bool'): void { Settings::set($k, $v, $t, 'general', false); Settings::flush(); }
function clearLimits(): void {
    Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'v2\\_%' OR bucket LIKE 'otp\\_%' OR bucket LIKE 'cod\\_otp%' OR bucket IN ('ticket_request_bk','coupon_try','payment_proof')");
}
function idem(string $k): string { return 'Idempotency-Key: ' . $k; }

$KEYS = ['api_v2_on', 'api_v2_auth_on', 'api_v2_book_on', 'api_v2_loyalty_on', 'otp_test_phones', 'whatsapp_notify_customer', 'whatsapp_notify_admin',
         'whatsapp_driver', 'aisensy_mode', 'sms_enabled', 'email_enabled', 'daily_service_on', 'allow_cod', 'cod_otp_on', 'payment_gateway',
         'friend_ref_on', 'ticket_requests_on', 'customer_currency_choice_on'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT svalue, stype FROM settings WHERE skey = :k', ['k' => $k]); }

$runId = bin2hex(random_bytes(4));
$testDate = date('Y-m-d', strtotime('+6 days'));
$schedBefore = array_map('intval', array_column(Database::fetchAll('SELECT id FROM schedules WHERE travel_date = :d', ['d' => $testDate]), 'id'));
$couponHad = Database::fetch('SELECT id FROM coupons WHERE code = :c', ['c' => COUPON]);
$unitLockMax = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM schedule_unit_locks', [], 0);

$cleanup = static function () use ($testDate, $schedBefore, $unitLockMax): void {
    /* a compartment's gender lock made by this run's bookings (this test DB is private to the run) */
    try { Database::run('DELETE FROM schedule_unit_locks WHERE id > :m AND locked_by_booking IS NULL', ['m' => $unitLockMax]); } catch (Throwable $e) {}
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone IN (:a, :b, :c) OR alt_phone IN (:a2, :b2, :c2)',
        ['a' => C1, 'b' => C2, 'c' => C3, 'a2' => C1, 'b2' => C2, 'c2' => C3]) as $r) {
        $bid = (int) $r['id'];
        /* the office bell line of a customer booking (AdminAlerts::onlineBooking) has no booking_id */
        try { Database::run('DELETE FROM notifications WHERE booking_id IS NULL AND (title LIKE :t OR link = :l)',
            ['t' => '%' . $r['pnr'], 'l' => '/admin/booking-view.php?pnr=' . rawurlencode((string) $r['pnr'])]); } catch (Throwable $e) {}
        try { Database::run('DELETE FROM alert_events WHERE booking_id = :b OR pnr = :p', ['b' => $bid, 'p' => $r['pnr']]); } catch (Throwable $e) {}
        try { Database::run('DELETE FROM automation_log WHERE dedupe_key LIKE :k OR dedupe_key LIKE :k2 OR data LIKE :d',
            ['k' => '%:' . $r['pnr'], 'k2' => 'proofalert:' . $bid . ':%', 'd' => '%"booking.pnr":"' . $r['pnr'] . '"%']); } catch (Throwable $e) {}
        foreach (['agent_ledger', 'tickets', 'payments', 'payment_screenshots', 'booking_passengers', 'booking_seats', 'booking_legs', 'notifications',
                  'coupon_redemptions', 'ticket_requests', 'loyalty_transactions', 'pay_intents', 'delivery_log'] as $t) {
            try { Database::delete($t, 'booking_id = :b', ['b' => $bid]); } catch (Throwable $e) {}
        }
        try { Database::delete('schedule_unit_locks', 'locked_by_booking = :b', ['b' => $bid]); } catch (Throwable $e) {}
        Database::delete('bookings', 'id = :i', ['i' => $bid]);
        @unlink(TICKET_PATH . '/ticket_' . $r['pnr'] . '.png');
        @unlink(TICKET_PATH . '/ticket_' . $r['pnr'] . '.pdf');
    }
    foreach ([C1, C2] as $p) {
        $uid = (int) Database::scalar('SELECT id FROM users WHERE phone = :p', ['p' => $p], 0);
        if ($uid > 0) {
            foreach (Database::fetchAll("SELECT lock_token FROM api_tokens WHERE subject_kind = 'customer' AND subject_id = :i", ['i' => $uid]) as $t) {
                Database::run('DELETE FROM seat_locks WHERE lock_token = :t', ['t' => (string) $t['lock_token']]);
            }
            foreach (["DELETE FROM trusted_devices WHERE subject = 'customer' AND subject_id = :i", "DELETE FROM login_events WHERE subject = 'customer' AND subject_id = :i",
                      "DELETE FROM api_tokens WHERE subject_kind = 'customer' AND subject_id = :i", 'DELETE FROM customer_sessions WHERE user_id = :i',
                      'DELETE FROM loyalty_transactions WHERE user_id = :i'] as $sql) {
                try { Database::run($sql, ['i' => $uid]); } catch (Throwable $e) {}
            }
            Database::run("DELETE FROM api_idempotency WHERE subject_key = :s", ['s' => 'customer:' . $uid]);
            Database::run('DELETE FROM users WHERE id = :i', ['i' => $uid]);
        }
        Database::run('DELETE FROM otp_codes WHERE identifier IN (:a, :b)', ['a' => $p, 'b' => '977' . $p]);
        try { Database::run('DELETE FROM friend_refs WHERE owner_phone10 = :p', ['p' => $p]); } catch (Throwable $e) {}
        foreach (['wa_outbox' => 'to_number', 'message_logs' => 'to_number'] as $t => $c) {
            try { Database::run("DELETE FROM {$t} WHERE {$c} LIKE :p", ['p' => '%' . $p . '%']); } catch (Throwable $e) {}
        }
        try { Database::run('DELETE FROM user_profiles WHERE phone = :p', ['p' => $p]); } catch (Throwable $e) {}
    }
    Database::run('DELETE FROM otp_codes WHERE identifier = :i', ['i' => 'cod:977' . C3]);
    foreach (Database::fetchAll('SELECT id FROM admins WHERE username = :u', ['u' => AGENT_USER]) as $a) {
        foreach (["DELETE FROM api_tokens WHERE subject_kind = 'staff' AND subject_id = :i", 'DELETE FROM admin_sessions WHERE admin_id = :i'] as $sql) {
            try { Database::run($sql, ['i' => (int) $a['id']]); } catch (Throwable $e) {}
        }
        Database::run('DELETE FROM api_idempotency WHERE subject_key = :s', ['s' => 'staff:' . (int) $a['id']]);
        Database::run('DELETE FROM admins WHERE id = :i', ['i' => (int) $a['id']]);
    }
    $cid = (int) Database::scalar('SELECT id FROM coupons WHERE code = :c', ['c' => COUPON], 0);
    if ($cid > 0) {
        Database::run('DELETE FROM coupon_redemptions WHERE coupon_id = :c', ['c' => $cid]);
        Database::run('DELETE FROM coupons WHERE id = :c', ['c' => $cid]);
    }
    foreach (Database::fetchAll('SELECT id FROM schedules WHERE travel_date = :d', ['d' => $testDate]) as $s) {
        $sid = (int) $s['id'];
        if (in_array($sid, $schedBefore, true) || Database::exists('SELECT 1 FROM booking_legs WHERE schedule_id = :s', ['s' => $sid])) { continue; }
        foreach (['seat_locks', 'schedule_unit_locks', 'booking_seats'] as $t) {
            try { Database::delete($t, 'schedule_id = :s', ['s' => $sid]); } catch (Throwable $e) {}
        }
        try { Database::delete('schedules', 'id = :s', ['s' => $sid]); } catch (Throwable $e) {}
    }
};
$restore = static function () use (&$saved, $cleanup): void {
    static $done = false;
    if ($done) { return; }
    $done = true;
    global $JARS;
    foreach ($JARS as $jf) { @unlink($jf); }
    try { $cleanup(); } catch (Throwable $e) { echo "  cleanup: " . $e->getMessage() . "\n"; }
    foreach ($saved as $k => $row) {
        if ($row === null) { Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]); }
        else { Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]); }
    }
    Settings::flush();
    clearLimits();
};
register_shutdown_function($restore);

echo "\n=== cb1 API v2 Part 2 over HTTP ($BASE) ===\n\n";
$cleanup();
clearLimits();
try {
    [$c] = http('GET', $BASE . '/api/csrf.php');
    if ($c === 0) { echo "  dev server not reachable at $BASE\n"; exit(1); }

    /* nothing may reach a phone or an inbox */
    setS('whatsapp_notify_customer', false); setS('whatsapp_notify_admin', false);
    setS('whatsapp_driver', 'click_to_chat', 'string'); setS('aisensy_mode', 'off', 'string');
    setS('sms_enabled', false); setS('email_enabled', false);
    setS('daily_service_on', true); setS('allow_cod', true); setS('cod_otp_on', false);
    setS('payment_gateway', '', 'string'); setS('ticket_requests_on', true); setS('friend_ref_on', false);

    /* ---------------- switch OFF ---------------- */
    section('switch OFF = 404 API_OFF');
    setS('api_v2_on', true); setS('api_v2_auth_on', true); setS('api_v2_book_on', false); setS('api_v2_loyalty_on', false);
    foreach (['GET /search?from=a&to=b&date=' . $testDate, 'POST /holds', 'DELETE /holds/1', 'POST /quote', 'POST /bookings', 'GET /bookings/SHG-2026-00001',
              'POST /bookings/SHG-2026-00001/cancel-request', 'GET /payments/SHG-2026-00001', 'POST /payments/SHG-2026-00001/fonepay-qr',
              'POST /payments/SHG-2026-00001/upi-utr', 'POST /payments/SHG-2026-00001/icici', 'GET /tickets/SHG-2026-00001',
              'GET /me/loyalty', 'GET /me/referral'] as $rk) {
        [$m, $p] = explode(' ', $rk, 2);
        [$c, , $j] = v2($m, $p, $m === 'GET' ? null : [], [idem('cb1-off-' . md5($rk))]);
        check("OFF: $rk -> 404 API_OFF", $c === 404 && errCode($j) === 'API_OFF', "$c " . json_encode($j));
    }
    setS('api_v2_on', false); setS('api_v2_book_on', true);
    [$c, , $j] = v2('GET', '/search?from=a&to=b&date=' . $testDate);
    check('api_v2_on OFF wins over api_v2_book_on ON', $c === 404 && errCode($j) === 'API_OFF');
    setS('api_v2_on', true);

    /* ---------------- sign in two customers ---------------- */
    section('two customers sign in (bearer)');
    setS('otp_test_phones', '977' . C1 . ',977' . C2, 'string');
    clearLimits();
    $tok = [];
    foreach ([[C1, DEV1], [C2, DEV2]] as [$ph, $dev]) {
        [$c, , $j] = v2('POST', '/auth/otp/request', ['mobile' => $ph, 'country' => '977', 'door' => 'customer']);
        $code = (string) ($j['data']['debug_code'] ?? '');
        [$c, , $j] = v2('POST', '/auth/otp/verify', ['mobile' => $ph, 'country' => '977', 'code' => $code, 'name' => 'Cb One ' . substr($ph, -1)], ['X-SHG-Device: ' . $dev]);
        $tok[$ph] = ['Authorization: Bearer ' . (string) ($j['data']['tokens']['access_token'] ?? ''), 'X-SHG-Device: ' . $dev];
        check("customer $ph signed in", $c === 200 && ($j['data']['subject']['kind'] ?? '') === 'customer', json_encode($j));
    }
    $A = $tok[C1]; $B = $tok[C2];
    $uidA = (int) Database::scalar('SELECT id FROM users WHERE phone = :p', ['p' => C1], 0);

    /* ---------------- search ---------------- */
    section('search');
    [$c, , $j] = v2('GET', '/routes');
    $route = null;
    foreach ($j['data']['routes'] ?? [] as $r) {
        if (Boarding::routeSellable((int) $r['id'], $testDate)) { $route = $r; break; }
    }
    check('a sellable route exists for the test date', $route !== null);
    $rid = (int) ($route['id'] ?? 0);
    [$c, , $j] = v2('GET', '/seats?route_id=' . $rid . '&date=' . $testDate);
    $sid = (int) ($j['data']['scheduleId'] ?? 0);
    $seatMap = $j['data'] ?? [];
    check('/seats gives the departure', $c === 200 && $sid > 0, json_encode($j));
    [$c, , $j] = v2('GET', '/search?from=' . rawurlencode((string) $route['from']) . '&to=' . rawurlencode((string) $route['to']) . '&date=' . $testDate);
    $res = $j['data']['results'] ?? [];
    $mine = array_values(array_filter($res, static fn(array $r): bool => (int) $r['schedule_id'] === $sid));
    check('search 200 lists the departure', $c === 200 && $mine !== [], "$c " . json_encode($j));
    check('search seats_left == /seats availableCount', $mine !== [] && (int) $mine[0]['seats_left'] === (int) ($seatMap['availableCount'] ?? -1),
        json_encode($mine[0] ?? null) . ' vs ' . ($seatMap['availableCount'] ?? '?'));
    check('search answer has fare_from + hold_minutes', $mine !== [] && (float) $mine[0]['fare_from'] > 0 && (int) $mine[0]['hold_minutes'] === HoldRelease::lockMinutes());
    [$c1, , $v1] = http('POST', $BASE . '/api/search.php', ['from' => (string) $route['from'], 'to' => (string) $route['to'], 'date' => $testDate]);
    if ($c1 === 200 && empty($v1['data']['nextAvailable'])) {
        $a = array_map('intval', array_column($v1['data']['results'] ?? [], 'scheduleId'));
        $b = array_map('intval', array_column($res, 'schedule_id'));
        sort($a); sort($b);
        check('search lists the same departures as api/search.php', $a === $b, json_encode($a) . ' vs ' . json_encode($b));
    } else {
        check('api/search.php answered (for the comparison)', $c1 === 200, (string) $c1);
    }
    [$c, , $j] = v2('GET', '/search?from=x&to=y&date=bad');
    check('search bad date 422 VALIDATION', $c === 422 && errCode($j) === 'VALIDATION');

    /* eight free, non-women berths */
    $free = array_values(array_diff(array_map('strval', $seatMap['available'] ?? []), array_map('strval', $seatMap['female'] ?? [])));
    check('8 free berths to test with', count($free) >= 8, json_encode($free));
    [$s1, $s2, $s3, $s4, $s5, $s6, $s7, $s8] = array_pad(array_slice($free, 0, 8), 8, 'ZZ');
    $pax = static fn(array $seats): array => array_map(static fn(string $s): array => ['seat' => $s, 'name' => 'Cb Test ' . $s, 'age' => 30, 'gender' => 'Male'], $seats);

    /* ---------------- holds ---------------- */
    section('holds');
    [$c, , $j] = v2('POST', '/holds', ['schedule_id' => $sid, 'seats' => [$s1, $s2]]);
    check('hold without sign-in 401', $c === 401 && errCode($j) === 'AUTH_REQUIRED');
    [$c, , $j] = v2('POST', '/holds', ['schedule_id' => $sid, 'seats' => [$s1, $s2]], $A);
    check('A holds two seats, expires_in from the server', $c === 200 && count($j['data']['locked'] ?? []) === 2
        && (int) ($j['data']['expires_in'] ?? 0) === HoldRelease::lockMinutes() * 60, json_encode($j));
    [$c, , $j] = v2('POST', '/holds', ['schedule_id' => $sid, 'seats' => [$s2]], $B);
    check('B cannot hold A\'s seat: 409 SEAT_TAKEN', $c === 409 && errCode($j) === 'SEAT_TAKEN', json_encode($j));
    $bookB2 = ['schedule_id' => $sid, 'seats' => [$s2], 'passengers' => $pax([$s2])];
    [$c, , $j] = v2('POST', '/bookings', $bookB2, array_merge($B, [idem('cb1-b-steal-' . $runId)]));
    check('B cannot book A\'s held seat: 409 SEAT_TAKEN', $c === 409 && errCode($j) === 'SEAT_TAKEN', json_encode($j));

    /* ---------------- booking + idempotency ---------------- */
    section('book with Idempotency-Key');
    $bodyA = ['schedule_id' => $sid, 'seats' => [$s1, $s2], 'passengers' => $pax([$s1, $s2])];
    [$c, , $j] = v2('POST', '/bookings', $bodyA, $A);
    check('no Idempotency-Key -> 400 IDEMPOTENCY_KEY_REQUIRED', $c === 400 && errCode($j) === 'IDEMPOTENCY_KEY_REQUIRED', json_encode($j));
    $keyA = 'cb1-a-book-' . $runId;
    [$c, $raw1, $j, $hd] = v2('POST', '/bookings', $bodyA, array_merge($A, [idem($keyA)]));
    $pnrA = (string) ($j['data']['pnr'] ?? '');
    check('A books: 200 PNR, pending, India sale -> upi_utr', $c === 200 && $pnrA !== '' && ($j['data']['status'] ?? '') === 'pending'
        && in_array('upi_utr', $j['data']['pay']['methods'] ?? [], true), $raw1);
    $bkA = Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $pnrA]);
    check('booking is on A\'s account and number', $bkA !== null && (int) $bkA['user_id'] === $uidA && (string) $bkA['contact_phone'] === C1, json_encode($bkA));
    [$c2, $raw2, , $hd2] = v2('POST', '/bookings', $bodyA, array_merge($A, [idem($keyA)]));
    check('same key + same body: the stored answer, byte for byte', $c2 === 200 && $raw2 === $raw1 && stripos($hd2, 'Idempotent-Replayed: true') !== false, $raw2);
    check('ONE booking only', (int) Database::scalar('SELECT COUNT(*) FROM bookings WHERE contact_phone = :p', ['p' => C1], 0) === 1);
    [$c, , $j] = v2('POST', '/bookings', $bodyA + ['coupon_code' => 'X'], array_merge($A, [idem($keyA)]));
    check('same key + other body -> 409 IDEMPOTENCY_MISMATCH', $c === 409 && errCode($j) === 'IDEMPOTENCY_MISMATCH', json_encode($j));
    [$c, , $j] = v2('POST', '/bookings', ['schedule_id' => $sid, 'seats' => [$s1], 'passengers' => $pax([$s1])], array_merge($B, [idem('cb1-b-dbl-' . $runId)]));
    check('double booking impossible: B books A\'s sold seat -> 409 SEAT_TAKEN', $c === 409 && errCode($j) === 'SEAT_TAKEN', json_encode($j));
    [$c, , $j] = v2('POST', '/holds', ['schedule_id' => $sid, 'seats' => [$s1]], $B);
    check('B cannot hold a sold seat', $c === 409 && errCode($j) === 'SEAT_TAKEN', json_encode($j));
    check('one live sale row per seat in the database', (int) Database::scalar(
        'SELECT COUNT(*) FROM booking_seats WHERE schedule_id = :s AND seat_no = :n', ['s' => $sid, 'n' => $s1], 0) === 1);
    check('A\'s holds were used by the booking', !Database::exists('SELECT 1 FROM seat_locks WHERE schedule_id = :s AND seat_no IN (:a, :b)', ['s' => $sid, 'a' => $s1, 'b' => $s2]));

    section('booking detail');
    [$c, , $j] = v2('GET', '/bookings/' . $pnrA, null, $A);
    check('owner reads the booking', $c === 200 && ($j['data']['pnr'] ?? '') === $pnrA && isset($j['data']['pay_state']['due']), json_encode($j));
    [$c, , $j] = v2('GET', '/bookings/' . $pnrA, null, $B);
    check('another customer: 404 (never says it exists)', $c === 404 && errCode($j) === 'NOT_FOUND');

    /* ---------------- payment ---------------- */
    section('payment');
    [$c, , $j] = v2('GET', '/payments/' . $pnrA, null, $A);
    check('pay options: India sale, state pay, upi_utr', $c === 200 && ($j['data']['nepal_sale'] ?? true) === false && ($j['data']['state'] ?? '') === 'pay'
        && ($j['data']['methods'] ?? []) === ['upi_utr'], json_encode($j));
    [$c, , $j] = v2('POST', '/payments/' . $pnrA . '/fonepay-qr', [], array_merge($A, [idem('cb1-a-fp-' . $runId)]));
    check('Fonepay QR refused for an India sale: 409 WRONG_PAY_METHOD', $c === 409 && errCode($j) === 'WRONG_PAY_METHOD', json_encode($j));
    [$c, , $j] = v2('POST', '/payments/' . $pnrA . '/icici', [], array_merge($A, [idem('cb1-a-ic-' . $runId)]));
    check('ICICI while payment_gateway is empty: 503 GATEWAY_OFF', $c === 503 && errCode($j) === 'GATEWAY_OFF', json_encode($j));
    [$c, , $j] = v2('POST', '/payments/' . $pnrA . '/upi-utr', ['utr' => '12345'], array_merge($A, [idem('cb1-a-utr0-' . $runId)]));
    check('bad UTR 422 VALIDATION', $c === 422 && errCode($j) === 'VALIDATION' && isset($j['error']['fields']['utr']), json_encode($j));
    $utr = '4' . substr(str_pad((string) random_int(0, PHP_INT_MAX), 11, '7'), 0, 11);
    $keyU = 'cb1-a-utr-' . $runId;
    [$c, $rawU, $j] = v2('POST', '/payments/' . $pnrA . '/upi-utr', ['utr' => $utr, 'payer_name' => 'Cb Test'], array_merge($A, [idem($keyU)]));
    check('UTR submitted', $c === 200 && ($j['data']['status'] ?? '') === 'submitted', $rawU);
    $pay = Database::fetch('SELECT * FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => (int) $bkA['id']]);
    check('UTR stored on the money row, waiting for the office', $pay !== null && (string) $pay['utr_number'] === $utr && (string) $pay['status'] === 'pending', json_encode($pay));
    check('the booking is NOT confirmed by a client claim', (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => (int) $bkA['id']]) !== 'confirmed');
    [$c, $rawU2] = v2('POST', '/payments/' . $pnrA . '/upi-utr', ['utr' => $utr, 'payer_name' => 'Cb Test'], array_merge($A, [idem($keyU)]));
    check('UTR retry with the same key = the stored answer', $c === 200 && $rawU2 === $rawU);
    check('audit row for the proof', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'payment.proof' AND entity_id = :p", ['p' => $pnrA]));
    [$c, , $j] = v2('GET', '/tickets/' . $pnrA, null, $A);
    check('pending booking: 409 TICKET_NOT_READY', $c === 409 && errCode($j) === 'TICKET_NOT_READY', json_encode($j));
    [$c, , $j] = v2('POST', '/bookings/' . $pnrA . '/cancel-request', ['reason' => 'test'], array_merge($A, [idem('cb1-a-cx-' . $runId)]));
    check('cancel request on an unpaid booking: 409 REQUEST_REFUSED (nothing changed)', $c === 409 && errCode($j) === 'REQUEST_REFUSED', json_encode($j));

    /* ---------------- COD (allow_cod) + ticket + cancel request ---------------- */
    section('pay at boarding, ticket, cancel request');
    [$c, , $j] = v2('POST', '/holds', ['schedule_id' => $sid, 'seats' => [$s3]], $B);
    check('B holds a seat', $c === 200, json_encode($j));
    [$c, $rawB, $j] = v2('POST', '/bookings', ['schedule_id' => $sid, 'seats' => [$s3], 'passengers' => $pax([$s3]), 'cod' => true],
        array_merge($B, [idem('cb1-b-cod-' . $runId)]));
    $pnrB = (string) ($j['data']['pnr'] ?? '');
    check('B books pay-at-boarding: confirmed, is_cod', $c === 200 && ($j['data']['status'] ?? '') === 'confirmed' && ($j['data']['is_cod'] ?? false) === true, $rawB);
    [$c, , $j] = v2('POST', '/payments/' . $pnrB . '/upi-utr', ['utr' => $utr], array_merge($B, [idem('cb1-b-utr-' . $runId)]));
    check('the same UTR on another booking: 409 UTR_USED', $c === 409 && errCode($j) === 'UTR_USED', json_encode($j));
    [$c, , $j] = v2('GET', '/payments/' . $pnrB, null, $B);
    check('COD booking: state board, methods cod + upi_utr', $c === 200 && ($j['data']['state'] ?? '') === 'board' && in_array('cod', $j['data']['methods'] ?? [], true), json_encode($j));
    [$c, , $j] = v2('GET', '/tickets/' . $pnrB . '?format=pdf', null, $B);
    check('ticket links (keyed): pdf url + png url', $c === 200 && str_contains((string) ($j['data']['url'] ?? ''), 'download-ticket.php')
        && str_contains((string) ($j['data']['png_url'] ?? ''), 'k=') && str_contains((string) ($j['data']['pdf_url'] ?? ''), 'k='), json_encode($j));
    $keyC = 'cb1-b-cx-' . $runId;
    [$c, $rawC, $j] = v2('POST', '/bookings/' . $pnrB . '/cancel-request', ['reason' => 'cb1 test'], array_merge($B, [idem($keyC)]));
    $rq = (int) ($j['data']['request_id'] ?? 0);
    check('cancel REQUEST recorded (status requested)', $c === 200 && $rq > 0 && ($j['data']['status'] ?? '') === 'requested', $rawC);
    [$c, $rawC2] = v2('POST', '/bookings/' . $pnrB . '/cancel-request', ['reason' => 'cb1 test'], array_merge($B, [idem($keyC)]));
    check('retry = same answer, one request row', $rawC2 === $rawC
        && (int) Database::scalar('SELECT COUNT(*) FROM ticket_requests WHERE pnr = :p', ['p' => $pnrB], 0) === 1);
    $bkB = Database::fetch('SELECT status, is_cod, total_amount FROM bookings WHERE pnr = :p', ['p' => $pnrB]);
    check('the booking itself is untouched (still confirmed, nothing refunded)', (string) ($bkB['status'] ?? '') === 'confirmed'
        && !Database::exists("SELECT 1 FROM payments p JOIN bookings b ON b.id = p.booking_id WHERE b.pnr = :p AND p.status = 'refunded'", ['p' => $pnrB]));
    [$c, , $j] = v2('POST', '/bookings/' . $pnrB . '/cancel-request', ['reason' => 'x'], array_merge($A, [idem('cb1-a-cxb-' . $runId)]));
    check('A cannot ask to cancel B\'s ticket: 404', $c === 404);

    /* ---------------- coupon ---------------- */
    section('coupon at book time');
    Database::insert('coupons', ['code' => COUPON, 'title' => 'cb1 test', 'discount_type' => 'flat', 'discount_value' => 100, 'min_amount' => 0,
        'per_user_limit' => 5, 'is_active' => 1, 'auto_apply' => 0]);
    [$c, , $j] = v2('POST', '/quote', ['schedule_id' => $sid, 'seats' => [$s4], 'coupon_code' => COUPON], $A);
    check('quote shows the coupon (ok, 100 off)', $c === 200 && ($j['data']['coupon']['ok'] ?? false) === true && (float) ($j['data']['coupon']['discount'] ?? 0) === 100.0, json_encode($j));
    $qTotal = (float) ($j['data']['total'] ?? 0);
    [$c, , $j] = v2('POST', '/holds', ['schedule_id' => $sid, 'seats' => [$s4]], $A);
    [$c, $rawK, $j] = v2('POST', '/bookings', ['schedule_id' => $sid, 'seats' => [$s4], 'passengers' => $pax([$s4]), 'coupon_code' => COUPON],
        array_merge($A, [idem('cb1-a-cpn-' . $runId)]));
    $pnrK = (string) ($j['data']['pnr'] ?? '');
    check('booking with the coupon: 100 off, total = the quote', $c === 200 && (float) ($j['data']['coupon']['discount'] ?? 0) === 100.0
        && abs((float) ($j['data']['total'] ?? 0) - $qTotal) < 0.01, $rawK . ' quote ' . $qTotal);
    check('coupon redemption row written by the engine', Database::exists(
        'SELECT 1 FROM coupon_redemptions r JOIN coupons c ON c.id = r.coupon_id JOIN bookings b ON b.id = r.booking_id WHERE c.code = :c AND b.pnr = :p',
        ['c' => COUPON, 'p' => $pnrK]));

    /* ---------------- hold release ---------------- */
    section('hold release');
    [$c, , $j] = v2('POST', '/holds', ['schedule_id' => $sid, 'seats' => [$s5]], $A);
    check('A holds one more', $c === 200, json_encode($j));
    [$c, , $j] = v2('DELETE', '/holds/' . $sid, ['seats' => [$s5]], $A);
    check('release -> released 1', $c === 200 && (int) ($j['data']['released'] ?? 0) === 1, json_encode($j));
    [$c, , $j] = v2('POST', '/holds', ['schedule_id' => $sid, 'seats' => [$s5]], $B);
    check('the released seat is free for B', $c === 200, json_encode($j));
    v2('DELETE', '/holds/' . $sid, null, $B);

    /* ---------------- points + friend code ---------------- */
    section('points + friend code');
    [$c, , $j] = v2('GET', '/me/loyalty', null, $A);
    check('loyalty OFF: 404 API_OFF', $c === 404 && errCode($j) === 'API_OFF');
    setS('api_v2_loyalty_on', true);
    [$c, , $j] = v2('GET', '/me/loyalty?limit=5', null, $A);
    check('my points: balance, tier, history, next_cursor', $c === 200 && is_int($j['data']['points'] ?? null) && isset($j['data']['tier']['name'])
        && is_array($j['data']['history'] ?? null) && array_key_exists('next_cursor', $j['meta'] ?? []), json_encode($j));
    [$c, , $j] = v2('GET', '/me/referral', null, $A);
    check('friend code while friend_ref_on is off: on false', $c === 200 && ($j['data']['on'] ?? null) === false, json_encode($j));
    setS('friend_ref_on', true);
    [$c, , $j] = v2('GET', '/me/referral?lang=en', null, $A);
    check('friend code F + 6 and a link', $c === 200 && preg_match('/^F[A-Z0-9]{6}$/', (string) ($j['data']['code'] ?? '')) === 1
        && str_contains((string) ($j['data']['link'] ?? ''), 'fr='), json_encode($j));
    [$c, , $j] = v2('GET', '/me/loyalty', null);
    check('points need sign-in: 401', $c === 401);

    /* ---------------- staff: agent scope ---------------- */
    section('staff: an agent opens only the tickets he sold');
    require_once INCLUDE_PATH . '/apitokens.php';
    $agId = (int) Database::insert('admins', ['username' => AGENT_USER, 'password_hash' => password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT),
        'full_name' => 'Cb1 Agent', 'role' => 'agent', 'phone' => '+977 9812300084', 'is_active' => 1, 'must_change_pw' => 0]);
    $agTok = ApiTokens::issue('staff', $agId, 'agent', 0, 'staff');
    $AG = ['Authorization: Bearer ' . $agTok['access_token']];
    check('the agent role has bookings.view (so only the scope stops him)', in_array('bookings.view', Auth::rolePermissions('agent'), true));
    foreach (['GET /bookings/' . $pnrA, 'GET /payments/' . $pnrA, 'GET /tickets/' . $pnrB, 'POST /payments/' . $pnrA . '/fonepay-qr'] as $rk) {
        [$m, $p] = explode(' ', $rk, 2);
        [$c, , $j] = v2($m, $p, $m === 'GET' ? null : [], array_merge($AG, [idem('cb1-ag-' . md5($rk) . $runId)]));
        check("agent, a PNR someone else sold: $m " . preg_replace('/SHG-[0-9-]+/', '{pnr}', $p) . ' -> 404', $c === 404 && errCode($j) === 'NOT_FOUND', "$c " . json_encode($j));
    }
    $soldWas = Database::scalar('SELECT sold_by_admin_id FROM bookings WHERE pnr = :p', ['p' => $pnrB]);
    Database::update('bookings', ['sold_by_admin_id' => $agId], 'pnr = :p', ['p' => $pnrB]);
    [$c, , $j] = v2('GET', '/bookings/' . $pnrB, null, $AG);
    check('agent, his own sale: GET /bookings/{pnr} 200', $c === 200 && ($j['data']['pnr'] ?? '') === $pnrB, json_encode($j));
    [$c, , $j] = v2('GET', '/tickets/' . $pnrB, null, $AG);
    check('agent, his own sale: GET /tickets/{pnr} 200', $c === 200 && ($j['data']['pnr'] ?? '') === $pnrB, json_encode($j));
    [$c] = v2('GET', '/bookings/' . $pnrA, null, $AG);
    check('… and still 404 on the other PNR', $c === 404);
    Database::update('bookings', ['sold_by_admin_id' => $soldWas], 'pnr = :p', ['p' => $pnrB]);

    /* ---------------- cookie customer: CSRF ---------------- */
    section('cookie customer: writes need X-CSRF-Token');
    clearLimits();
    $cs = csrfOf('W', $BASE . '/');
    [$c, , $j] = v2('POST', '/auth/otp/request', ['mobile' => C2, 'country' => '977', 'mode' => 'cookie'], ['X-CSRF-Token: ' . $cs], 'W');
    $code = (string) ($j['data']['debug_code'] ?? '');
    [$c, , $j] = v2('POST', '/auth/otp/verify', ['mobile' => C2, 'country' => '977', 'mode' => 'cookie', 'code' => $code], ['X-CSRF-Token: ' . $cs], 'W');
    check('B signed in by cookie (web page)', $c === 200 && ($j['data']['signed_in'] ?? false) === true, json_encode($j));
    $cs = csrfOf('W', $BASE . '/');
    [$c, , $j] = v2('POST', '/holds', ['schedule_id' => $sid, 'seats' => [$s5]], [], 'W');
    check('cookie POST /holds without X-CSRF-Token -> 419 CSRF, no hold', $c === 419 && errCode($j) === 'CSRF'
        && !Database::exists('SELECT 1 FROM seat_locks WHERE schedule_id = :s AND seat_no = :n', ['s' => $sid, 'n' => $s5]), "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/bookings', ['schedule_id' => $sid, 'seats' => [$s5], 'passengers' => $pax([$s5])], [idem('cb1-w-book-' . $runId)], 'W');
    check('cookie POST /bookings without X-CSRF-Token -> 419 CSRF, nothing booked', $c === 419 && errCode($j) === 'CSRF'
        && !Database::exists('SELECT 1 FROM booking_seats WHERE schedule_id = :s AND seat_no = :n', ['s' => $sid, 'n' => $s5]), "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/holds', ['schedule_id' => $sid, 'seats' => [$s5]], ['X-CSRF-Token: ' . $cs], 'W');
    check('with the token: hold 200', $c === 200 && count($j['data']['locked'] ?? []) === 1, "$c " . json_encode($j));
    [$c, , $j] = v2('DELETE', '/holds/' . $sid, ['seats' => [$s5]], ['X-CSRF-Token: ' . $cs], 'W');
    check('with the token: release 200', $c === 200 && (int) ($j['data']['released'] ?? 0) === 1, "$c " . json_encode($j));

    /* ---------------- Nepal sale: Fonepay QR ---------------- */
    section('Nepal sale (रू): Fonepay QR');
    setS('customer_currency_choice_on', true);
    [$c, $rawN, $j] = v2('POST', '/bookings', ['schedule_id' => $sid, 'seats' => [$s5], 'passengers' => $pax([$s5]), 'currency' => 'NPR'],
        array_merge($A, [idem('cb1-a-npr-' . $runId)]));
    $pnrN = (string) ($j['data']['pnr'] ?? '');
    check('रू booking: Nepal sale, method fonepay_qr only', $c === 200 && $pnrN !== '' && ($j['data']['pay']['nepal_sale'] ?? false) === true
        && ($j['data']['pay']['methods'] ?? []) === ['fonepay_qr'], $rawN);
    [$c, , $j] = v2('POST', '/payments/' . $pnrN . '/fonepay-qr', [], array_merge($A, [idem('cb1-a-fpn-' . $runId)]));
    // the QR image is whatever this database has set up (the ticket's resolver); a payee id or a QR must come back
    check('Fonepay QR for the Nepal sale: 200, QR or payee + NPR amount + PNR in the remarks', $c === 200 && (string) ($j['data']['kind'] ?? '') !== ''
        && ((string) ($j['data']['qr'] ?? '') !== '' || (string) ($j['data']['payee'] ?? '') !== '')
        && (float) ($j['data']['amount_npr'] ?? 0) > 0 && str_contains((string) ($j['data']['remarks'] ?? ''), $pnrN), "$c " . json_encode($j));
    check('the QR did not mark anything paid', (string) Database::scalar('SELECT status FROM bookings WHERE pnr = :p', ['p' => $pnrN]) === 'pending');

    /* ---------------- points at booking ---------------- */
    section('points at booking (api_v2_loyalty_on)');
    Database::update('users', ['loyalty_points' => 500], 'id = :i', ['i' => $uidA]);
    setS('api_v2_loyalty_on', false);
    [$c, $rawP0, $j] = v2('POST', '/bookings', ['schedule_id' => $sid, 'seats' => [$s6], 'passengers' => $pax([$s6]), 'points' => 200],
        array_merge($A, [idem('cb1-a-pt0-' . $runId)]));
    $pnrP0 = (string) ($j['data']['pnr'] ?? '');
    check('loyalty OFF: "points" ignored (points_used 0, balance kept)', $c === 200 && (int) ($j['data']['points_used'] ?? -1) === 0
        && (int) Database::scalar('SELECT loyalty_points FROM users WHERE id = :i', ['i' => $uidA], 0) === 500, $rawP0);
    setS('api_v2_loyalty_on', true);
    [$c, $rawP1, $j] = v2('POST', '/bookings', ['schedule_id' => $sid, 'seats' => [$s7], 'passengers' => $pax([$s7]), 'points' => 200],
        array_merge($A, [idem('cb1-a-pt1-' . $runId)]));
    $pnrP1 = (string) ($j['data']['pnr'] ?? '');
    check('loyalty ON: 200 points spent by the engine', $c === 200 && (int) ($j['data']['points_used'] ?? 0) === 200
        && (int) Database::scalar('SELECT loyalty_points FROM users WHERE id = :i', ['i' => $uidA], 0) === 300, $rawP1);
    check('audit row api_v2.points_redeem for that PNR', $pnrP1 !== '' && Database::exists(
        "SELECT 1 FROM audit_logs WHERE action = 'api_v2.points_redeem' AND entity_id = :p", ['p' => $pnrP1]));
    check('no points audit row for the OFF booking', $pnrP0 !== '' && !Database::exists(
        "SELECT 1 FROM audit_logs WHERE action = 'api_v2.points_redeem' AND entity_id = :p", ['p' => $pnrP0]));

    /* ---------------- COD phone check ---------------- */
    section('pay at boarding for an unproven number (cod_otp_on)');
    setS('cod_otp_on', true);
    setS('otp_test_phones', '977' . C1 . ',977' . C2 . ',977' . C3, 'string');
    /* a live code + the resend gap already used: the gate answers need_otp WITHOUT sending anything */
    Database::insert('otp_codes', ['identifier' => 'cod:977' . C3, 'channel' => 'whatsapp', 'purpose' => 'verify',
        'code_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_BCRYPT), 'expires_at' => date('Y-m-d H:i:s', time() + 300), 'ip_address' => '127.0.0.1']);
    Database::run("INSERT INTO rate_limits (bucket, identifier, hits, window_start, blocked_until) VALUES ('cod_otp_gap', :i, 1, :w, NULL)
                   ON DUPLICATE KEY UPDATE hits = 1, window_start = :w2, blocked_until = NULL",
        ['i' => 'cod:977' . C3, 'w' => date('Y-m-d H:i:s'), 'w2' => date('Y-m-d H:i:s')]);
    [$c, , $j] = v2('POST', '/bookings', ['schedule_id' => $sid, 'seats' => [$s8], 'passengers' => $pax([$s8]), 'cod' => true, 'for_other' => true,
        'contact' => ['phone' => C3, 'country' => 'NP']], array_merge($B, [idem('cb1-b-codotp-' . $runId)]));
    check('409 COD_OTP_REQUIRED, nothing booked', $c === 409 && errCode($j) === 'COD_OTP_REQUIRED'
        && !Database::exists('SELECT 1 FROM bookings WHERE contact_phone = :p', ['p' => C3]), "$c " . json_encode($j));
    check('no new code was made (nothing sent)', (int) Database::scalar('SELECT COUNT(*) FROM otp_codes WHERE identifier = :i', ['i' => 'cod:977' . C3], 0) === 1);
    setS('cod_otp_on', false);

    /* ---------------- OFF again ---------------- */
    section('switch OFF again = old behaviour');
    setS('api_v2_book_on', false);
    $countA = (int) Database::scalar('SELECT COUNT(*) FROM bookings WHERE contact_phone = :p', ['p' => C1], 0);
    [$c, , $j] = v2('POST', '/bookings', $bodyA, array_merge($A, [idem('cb1-a-off-' . $runId)]));
    check('book switch OFF: POST /bookings 404 API_OFF, nothing booked', $c === 404 && errCode($j) === 'API_OFF'
        && (int) Database::scalar('SELECT COUNT(*) FROM bookings WHERE contact_phone = :p', ['p' => C1], 0) === $countA);
    [$c, , $j] = v2('GET', '/bookings/' . $pnrA, null, $A);
    check('book switch OFF: GET /bookings/{pnr} 404 API_OFF', $c === 404 && errCode($j) === 'API_OFF');
} finally {
    $restore();
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
