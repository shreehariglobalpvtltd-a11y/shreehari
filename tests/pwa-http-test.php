<?php
/**
 * =====================================================================
 *  tests/pwa-http-test.php — the PWA master upgrade over real HTTP
 *  (13 Sep 2026).
 *
 *      SHG_TEST_BASE=http://localhost:8931 php -c .claude/php-dev.ini tests/pwa-http-test.php
 *
 *  Proves, against a running server:
 *    · the page ships the push key, the PWA script and the new hosts; the
 *      manifest and the worker carry the install / offline / push pieces;
 *    · /api/push.php — key endpoint, CSRF and identity gates, a keyed ticket
 *      link may subscribe, resubscribe needs the OLD endpoint, unsubscribe;
 *    · /api/occupancy.php — a sane fill for each of the next days, capped;
 *    · split-pay — only the booking's own mobile opens the shares, the
 *      shares add up to the fare, a forged share key is refused, a claim
 *      records name + UTR and never confirms the ticket, the public share
 *      page renders the invalid / open / claimed states.
 *
 *  It creates ONE pending two-seat online booking, and releases its seats
 *  and deletes it at the end (every FK to bookings cascades or nulls).
 * =====================================================================
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* 16 Nov 2026: with SHG_TEST_BASE unset the suite starts its OWN php -S on a
   free port serving THIS checkout (same php + ini as this run) and stops it
   on exit - the battery passes no base, and :8899 is whichever checkout owns
   it (the manifest-test.php Y7 fix). SHG_TEST_BASE still wins. */
function shg_test_base(): string
{
    $env = trim((string) getenv('SHG_TEST_BASE'));
    if ($env !== '') {
        return rtrim($env, '/');
    }
    $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($probe === false) {
        return 'http://localhost:8899';
    }
    $name = (string) stream_socket_get_name($probe, false);
    fclose($probe);
    $port = (int) substr($name, (int) strrpos($name, ':') + 1);
    $ini  = (string) php_ini_loaded_file();
    $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $cmd  = array_merge([PHP_BINARY], $ini !== '' ? ['-c', $ini] : [], ['-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__)]);
    $proc = @proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, dirname(__DIR__));
    if (!is_resource($proc)) {
        return 'http://localhost:8899';
    }
    register_shutdown_function(static function () use ($proc): void {
        @proc_terminate($proc);
        @proc_close($proc);
    });
    for ($i = 0; $i < 100; $i++) {   // up to ~10 s for the server to answer
        $c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
        if ($c !== false) { fclose($c); break; }
        usleep(100000);
    }
    return 'http://127.0.0.1:' . $port;
}
define('BASE', shg_test_base());
const APP_NAME_CUSTOMER = 'S Hari Travel';   // the customer app's name since the two-apps split (13 Nov 2026)
const PWA_EMAIL         = 'pwa@example.com';
const PWA_PAX           = 'PWA Split Tester';

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/fare.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/webpush.php';

$PASS = 0;
$FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void
{
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

$JAR  = sys_get_temp_dir() . '/shg_pwa_' . getmypid() . '.cookies';
$JAR2 = sys_get_temp_dir() . '/shg_pwa2_' . getmypid() . '.cookies';
@unlink($JAR);
@unlink($JAR2);

/** @return array{code:int, body:string, err:string, json:mixed} */
function req(string $method, string $path, array $opt = []): array
{
    global $JAR;
    $jar = $opt['jar'] ?? $JAR;
    $ch  = curl_init(BASE . $path);
    $headers = $opt['headers'] ?? [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 30,
    ]);
    if (isset($opt['json'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($opt['json']));
        $headers[] = 'Content-Type: application/json';
    }
    if ($headers !== []) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    return ['code' => $code, 'body' => (string) $body, 'err' => $err, 'json' => json_decode((string) $body, true)];
}

/** The boot payload a page load hands the browser. */
function bootOf(string $html): array
{
    preg_match('/window\.SHG_BOOT = (\{.*?\});/s', $html, $m);
    $b = $m ? json_decode($m[1], true) : null;
    return is_array($b) ? $b : [];
}

/** A browser-shaped push subscription with a real P-256 key. fx5 (29 Nov 2026): the endpoint is on
    a real push host (push_host_check_on refuses any other); this suite never sends to it. */
function fakeSub(): array
{
    $pair = WebPush::generateKeyPair();
    return [
        'endpoint' => 'https://fcm.googleapis.com/fcm/send/shg-http-test-' . bin2hex(random_bytes(10)),
        'keys'     => ['p256dh' => WebPush::b64u($pair['pub']), 'auth' => WebPush::b64u(random_bytes(16))],
    ];
}

/* Rate buckets from earlier local runs must not fail this one (test DB only).
   16 Nov 2026: only the buckets this suite's requests fill, for this
   machine - the whole table went before, which reset the counters of any
   rate-limit suite running against the same database at that moment. */
try {
    Database::query("DELETE FROM rate_limits WHERE identifier IN ('127.0.0.1', '::1')
                       AND bucket IN ('push', 'split_pay', 'book_create', 'search', 'seats', 'occupancy', 'pay_share')");
} catch (Throwable $e) {}

/* One booking per run, removed at the end with every row that points at it
   without a foreign key (message / delivery logs, the ticket link, the
   audit trail) and its ticket files; a run that died before its cleanup is
   swept on the next run (same guest name + e-mail, over an hour old). */
function pwaRemoveBooking(int $id, string $pnr): void {
    if ($id <= 0) { return; }
    $row = Database::fetch('SELECT contact_phone, created_at FROM bookings WHERE id = :i', ['i' => $id]);
    try { Seats::releaseBooking($id); } catch (Throwable $e) {}
    foreach (['message_logs', 'delivery_log', 'ticket_links', 'wa_outbox', 'wa_ticket_queue', 'msg_ledger', 'payment_events', 'push_log'] as $t) {
        try { Database::delete($t, 'booking_id = :b', ['b' => $id]); } catch (Throwable $e) {}
    }
    try { Database::query("DELETE FROM audit_logs WHERE entity_type = 'booking' AND entity_id IN (:p, :i)", ['p' => $pnr, 'i' => (string) $id]); } catch (Throwable $e) {}
    pwaForgetPnr($pnr);
    Database::delete('bookings', 'id = :i', ['i' => $id]);   // shares, seats, legs, payments, tickets cascade
    if ($row !== null) {
        pwaForgetProfile((string) $row['contact_phone'], (string) $row['created_at']);
    }
    if ($pnr !== '') {
        foreach (glob(dirname(__DIR__) . '/tickets/ticket_' . $pnr . '.*') ?: [] as $f) { @unlink($f); }
    }
}
/* Rows that name the PNR without a foreign key (16 Nov 2026): the guest
   booking rings the office bell "New online customer · <PNR>"
   (AdminAlerts::onlineBooking - a notifications row with booking_id NULL,
   so deleting the booking does not cascade to it, plus its automation_log
   claim alert:online:<PNR>), and the EventBus journal names the PNR in the
   booking.created row's `data`. */
function pwaForgetPnr(string $pnr): void {
    if ($pnr === '') { return; }
    try { Database::query('DELETE FROM automation_log WHERE data LIKE :d OR dedupe_key LIKE :k1 OR dedupe_key LIKE :k2',
        ['d' => '%"' . $pnr . '"%', 'k1' => '%:' . $pnr, 'k2' => '%:' . $pnr . ':%']); } catch (Throwable $e) {}
    try { Database::query('DELETE FROM notifications WHERE booking_id IS NULL AND (link LIKE :l1 OR link LIKE :l2)',
        ['l1' => '%pnr=' . $pnr, 'l2' => '%pnr=' . $pnr . '&%']); } catch (Throwable $e) {}
}
/* The customer-master row (user_profiles) the booking opened for its contact
   number - only one the booking itself created (not older than the booking)
   and only when no other booking is on that number. */
function pwaForgetProfile(string $phone, string $bookedAt): void {
    if ($phone === '' || $bookedAt === '') { return; }
    try { Database::query('DELETE FROM user_profiles WHERE phone = :p AND created_at >= :c - INTERVAL 1 MINUTE
                            AND NOT EXISTS (SELECT 1 FROM bookings WHERE contact_phone = :p2)', ['p' => $phone, 'p2' => $phone, 'c' => $bookedAt]); } catch (Throwable $e) {}
}
foreach (Database::fetchAll(
    "SELECT DISTINCT b.id, b.pnr FROM bookings b JOIN booking_passengers p ON p.booking_id = b.id
      WHERE b.contact_email = :e AND p.full_name = :n AND b.created_at < NOW() - INTERVAL 1 HOUR",
    ['e' => PWA_EMAIL, 'n' => PWA_PAX]) as $stale) {
    try { pwaRemoveBooking((int) $stale['id'], (string) $stale['pnr']); } catch (Throwable $e) {}
}

echo "\n=== PWA master upgrade — over HTTP (" . BASE . ") ===\n\n";

$bookingId = 0;
$endpoints = [];

try {
    /* ---- 1. the page, the manifest, the worker --------------------- */
    $home = req('GET', '/');
    check('GET / answers 200', $home['code'] === 200, 'HTTP ' . $home['code'] . ($home['err'] !== '' ? ' ' . $home['err'] : ''));
    if ($home['code'] !== 200) {
        throw new RuntimeException('server not reachable at ' . BASE);
    }
    $boot    = bootOf($home['body']);
    $csrf    = (string) ($boot['csrf'] ?? '');
    $pushKey = (string) ($boot['push']['key'] ?? '');
    $rawKey  = WebPush::b64uDecode($pushKey);
    check('boot payload parses with a CSRF token', $boot !== [] && $csrf !== '');
    check('push is on and the VAPID public key reaches the page',
        ($boot['push']['on'] ?? false) === true && strlen($rawKey) === 65 && $rawKey[0] === "\x04", strlen($pushKey) . ' chars');
    /* speed1 (1 Dec 2026): the page names a script by its content - /assets/m/<hash>-17-pwa.js (includes/assetpipe.php) */
    check('the PWA script is on the page', preg_match('~(/assets/js/|/assets/m/[0-9a-f]{10}-)17-pwa\.js\?v=~', $home['body']) === 1);
    /* 12-13 Nov 2026 (20a9f067 / 45695000, two apps): the customer app is
       "S Hari Travel" (the staff app is "S Hari Manage"), so the iOS title and
       the manifest name are checked against that - and against each other. */
    check('iOS home-screen title is S Hari Travel', str_contains($home['body'], 'name="apple-mobile-web-app-title" content="' . APP_NAME_CUSTOMER . '"'));
    /* 22 Oct 2026 (a1517459, "AI map only"): the in-page route guide
       (#snRouteGuide, SHGRoute + IndexedDB) was removed with the old #/nav
       map - route + stops now live in SHARI NAV (/navigate.html). The UPI app
       host is unchanged; the route view is checked where it now lives. */
    check('UPI app host is in the markup, and the route + stops map (SHARI NAV) is linked',
        str_contains($home['body'], 'id="upiApps"') && str_contains($home['body'], 'href="/navigate.html"'));
    $nav = req('GET', '/navigate.html');
    check('  ...and /navigate.html is served', $nav['code'] === 200, 'HTTP ' . $nav['code']);

    $man = req('GET', '/manifest.webmanifest');
    $mj  = is_array($man['json']) ? $man['json'] : [];
    check('manifest: S Hari Travel, standalone, portrait, start /',
        ($mj['short_name'] ?? '') === APP_NAME_CUSTOMER && ($mj['display'] ?? '') === 'standalone'
        && ($mj['orientation'] ?? '') === 'portrait' && ($mj['start_url'] ?? '') === '/', json_encode(array_intersect_key($mj, array_flip(['short_name', 'display', 'orientation', 'start_url']))));
    $maskable = false;
    foreach ((array) ($mj['icons'] ?? []) as $ic) {
        if (str_contains((string) ($ic['purpose'] ?? ''), 'maskable')) { $maskable = true; }
    }
    check('manifest: a maskable icon exists', $maskable);

    $sw = req('GET', '/sw.js');
    check('sw.js: push, notificationclick and pushsubscriptionchange handlers',
        str_contains($sw['body'], "addEventListener('push'") && str_contains($sw['body'], "addEventListener('notificationclick'")
        && str_contains($sw['body'], "addEventListener('pushsubscriptionchange'"));
    check('sw.js: precaches the PWA script and the offline page',
        str_contains($sw['body'], "'/assets/js/17-pwa.js?v=' + ASSET_VER") && str_contains($sw['body'], "'/offline.html'"));

    $off = req('GET', '/offline.html');
    check('offline.html is served and reads the saved tickets', $off['code'] === 200 && str_contains($off['body'], 'shg:bookings'));

    /* ---- 2. push endpoint gates ------------------------------------ */
    $k = req('GET', '/api/push.php?action=key');
    check('push key endpoint matches the page', ($k['json']['ok'] ?? false) === true && ($k['json']['data']['key'] ?? '') === $pushKey);

    $sub1 = fakeSub();
    $endpoints[] = $sub1['endpoint'];
    $r = req('POST', '/api/push.php', ['json' => ['action' => 'subscribe', 'subscription' => $sub1]]);
    check('subscribe without the CSRF token is refused (419)', $r['code'] === 419, 'HTTP ' . $r['code']);
    $r = req('POST', '/api/push.php', ['headers' => ['X-CSRF-Token: ' . $csrf], 'json' => ['action' => 'subscribe', 'subscription' => $sub1]]);
    check('a guest with no ticket cannot subscribe (401)', $r['code'] === 401, 'HTTP ' . $r['code']);
    check('  ...and nothing was stored', (int) Database::scalar('SELECT COUNT(*) FROM push_subscriptions WHERE endpoint_hash = :h', ['h' => sha1($sub1['endpoint'])], 0) === 0);

    /* ---- 3. seat fill ---------------------------------------------- */
    $route = Database::fetch('SELECT from_city, to_city FROM routes WHERE is_active = 1 ORDER BY id LIMIT 1');
    $from  = (string) ($route['from_city'] ?? 'Surat');
    $to    = (string) ($route['to_city'] ?? 'Rupaidiha');
    $o     = req('GET', '/api/occupancy.php?from=' . rawurlencode($from) . '&to=' . rawurlencode($to) . '&days=7');
    $days  = $o['json']['data']['days'] ?? [];
    check('occupancy answers for ' . $from . ' → ' . $to,
        ($o['json']['ok'] ?? false) === true && is_array($days) && count($days) >= 1 && count($days) <= 7, count((array) $days) . ' days');
    $sane = true;
    $anySeats = false;
    foreach ((array) $days as $d) {
        if (!isset($d['pct'], $d['total'], $d['left']) || $d['pct'] < 0 || $d['pct'] > 100 || $d['left'] > $d['total']) { $sane = false; }
        if (($d['total'] ?? 0) > 0) { $anySeats = true; }
    }
    check('every day carries a 0–100 % fill with left <= total', $sane);
    check('at least one day has a bus with seats', $anySeats);
    $o2 = req('GET', '/api/occupancy.php?from=' . rawurlencode($from) . '&to=' . rawurlencode($to) . '&days=99');
    check('days is capped at 14', count((array) ($o2['json']['data']['days'] ?? [])) <= 14);

    /* ---- 4. a pending two-seat online booking to split -------------- */
    $date = date('Y-m-d', strtotime('+4 days'));
    $s    = req('POST', '/api/search.php', ['json' => ['from' => $from, 'to' => $to, 'date' => $date]]);
    $res  = $s['json']['data']['results'][0] ?? null;
    check('search finds a bus to book against', is_array($res), 'HTTP ' . $s['code'] . ' ' . substr($s['body'], 0, 160));
    if (!is_array($res)) {
        throw new RuntimeException('no bus to book');
    }
    $date = (string) ($s['json']['data']['date'] ?? $date);
    $av   = req('POST', '/api/seats.php', ['json' => ['routeId' => $res['routeId'], 'date' => $date]]);
    $free = (array) ($av['json']['data']['available'] ?? []);
    $fem  = (array) ($av['json']['data']['female'] ?? []);
    $pick = [];
    foreach ($free as $cand) {
        if (!in_array($cand, $fem, true)) { $pick[] = $cand; }
        if (count($pick) === 2) { break; }
    }
    check('two free berths that are not women-reserved', count($pick) === 2, json_encode($pick));
    if (count($pick) !== 2) {
        throw new RuntimeException('not enough free berths');
    }

    /* 16 Nov 2026: a number nobody has yet (no booking, account or customer
       profile), so the profile the booking opens is this run's own to remove. */
    do {
        $phone = '97' . random_int(10000000, 99999999);
    } while ((int) Database::scalar('SELECT (SELECT COUNT(*) FROM bookings WHERE contact_phone = :a) + (SELECT COUNT(*) FROM users WHERE phone = :b)
                                      + (SELECT COUNT(*) FROM user_profiles WHERE phone = :c)', ['a' => $phone, 'b' => $phone, 'c' => $phone], 0) > 0);
    $isSleeper = ($res['coachType'] ?? '') === 'sleeper';
    $bk = req('POST', '/api/book.php', [
        'headers' => ['X-CSRF-Token: ' . $csrf],
        'json'    => [
            'routeId'    => $res['routeId'], 'travelDate' => $date, 'seats' => $pick,
            'passengers' => [
                ['seat' => $pick[0], 'name' => PWA_PAX, 'age' => 31, 'gender' => 'Male'],
                ['seat' => $pick[1], 'name' => 'PWA Split Friend', 'age' => 29, 'gender' => 'Male'],
            ],
            'contact'       => ['phone' => $phone, 'email' => PWA_EMAIL, 'idType' => 'Voter ID', 'idNum' => 'GJPWA0001'],
            'bookingMode'   => $isSleeper ? 'sharing' : null,
            'boarding'      => is_string($res['boarding'][0] ?? null) ? $res['boarding'][0] : $from,
            'drop'          => is_string($res['drop'][0] ?? null) ? $res['drop'][0] : $to,
            'paymentMethod' => 'upi',
            'isCod'         => false,
        ],
    ]);
    $pnr = (string) ($bk['json']['data']['pnr'] ?? '');
    check('a guest two-seat UPI booking is created', $pnr !== '', 'HTTP ' . $bk['code'] . ' ' . substr($bk['body'], 0, 240));
    if ($pnr === '') {
        throw new RuntimeException('booking failed');
    }
    $row = Database::fetch('SELECT id, status, is_cod, total_amount FROM bookings WHERE pnr = :p', ['p' => $pnr]) ?? [];
    $bookingId = (int) ($row['id'] ?? 0);
    check('  ...pending, not cash', ($row['status'] ?? '') === 'pending' && (int) ($row['is_cod'] ?? 1) === 0, json_encode($row));

    /* ---- 5. split-pay ------------------------------------------------ */
    $h2    = req('GET', '/', ['jar' => $JAR2]);           // a stranger's fresh session
    $csrf2 = (string) (bootOf($h2['body'])['csrf'] ?? '');
    $H2    = ['X-CSRF-Token: ' . $csrf2];

    $r = req('POST', '/api/split-pay.php', ['jar' => $JAR2, 'json' => ['action' => 'plan', 'pnr' => $pnr, 'phone' => $phone]]);
    check('split-pay without the CSRF token is refused (419)', $r['code'] === 419, 'HTTP ' . $r['code']);
    $r = req('POST', '/api/split-pay.php', ['jar' => $JAR2, 'headers' => $H2, 'json' => ['action' => 'plan', 'pnr' => $pnr, 'phone' => '9000000001']]);
    check('a stranger with the wrong mobile cannot open the shares (403)', $r['code'] === 403, 'HTTP ' . $r['code']);
    $r = req('POST', '/api/split-pay.php', ['jar' => $JAR2, 'headers' => $H2, 'json' => ['action' => 'plan', 'pnr' => $pnr, 'phone' => $phone]]);
    $shares = (array) ($r['json']['data']['shares'] ?? []);
    check('the booking mobile opens one share per seat', ($r['json']['ok'] ?? false) === true && count($shares) === 2,
        'HTTP ' . $r['code'] . ' ' . substr($r['body'], 0, 200));
    $sum = array_sum(array_map(static fn($x): float => (float) ($x['amount'] ?? 0), $shares));
    check('  ...the shares add up to the fare exactly', abs($sum - (float) ($row['total_amount'] ?? 0)) < 0.01, $sum . ' vs ' . ($row['total_amount'] ?? '?'));
    req('POST', '/api/split-pay.php', ['jar' => $JAR2, 'headers' => $H2, 'json' => ['action' => 'plan', 'pnr' => $pnr, 'phone' => $phone]]);
    check('  ...a second plan reuses the same rows',
        (int) Database::scalar('SELECT COUNT(*) FROM payment_shares WHERE booking_id = :b', ['b' => $bookingId], 0) === 2);

    $key1 = substr(Security::sign('split|' . $pnr . '|1'), 0, 20);
    $key2 = substr(Security::sign('split|' . $pnr . '|2'), 0, 20);
    check('the share link carries the signed key', str_contains((string) ($shares[0]['link'] ?? ''), 'k=' . $key1));

    $claim = static fn(array $extra): array => req('POST', '/api/split-pay.php', ['jar' => $JAR2, 'headers' => $H2,
        'json' => array_merge(['action' => 'claim', 'pnr' => $pnr, 's' => 1, 'k' => $key1, 'name' => 'Share Friend', 'utr' => '425600001111'], $extra)]);
    $r = $claim(['k' => 'forged00000000000000']);
    check('a forged share key is refused (403)', $r['code'] === 403, 'HTTP ' . $r['code']);
    $r = $claim(['s' => 2]);
    check('a key for share 1 cannot claim share 2 (403)', $r['code'] === 403, 'HTTP ' . $r['code']);
    $r = $claim(['utr' => '12']);
    check('a claim needs a real UTR (422)', $r['code'] === 422, 'HTTP ' . $r['code']);
    $r = $claim([]);
    check('a friend records their share with name + UTR', ($r['json']['data']['share']['status'] ?? '') === 'claimed',
        'HTTP ' . $r['code'] . ' ' . substr($r['body'], 0, 200));
    $db = Database::fetch('SELECT status, payer_name, utr FROM payment_shares WHERE booking_id = :b AND share_no = 1', ['b' => $bookingId]) ?? [];
    check('  ...stored on the share row', ($db['status'] ?? '') === 'claimed' && ($db['utr'] ?? '') === '425600001111' && ($db['payer_name'] ?? '') === 'Share Friend');
    check('  ...and the ticket is still pending (a claim never confirms)',
        (string) Database::scalar('SELECT status FROM bookings WHERE id = :b', ['b' => $bookingId], '') === 'pending');

    $pg = req('GET', '/pay-share.php?pnr=' . rawurlencode($pnr) . '&s=1&k=bad', ['jar' => $JAR2]);
    check('share page: a bad key says the link is not valid', $pg['code'] === 200 && str_contains($pg['body'], 'not valid'));
    $pg2 = req('GET', '/pay-share.php?pnr=' . rawurlencode($pnr) . '&s=2&k=' . $key2, ['jar' => $JAR2]);
    check('share page: an open share shows its amount and the pay form',
        $pg2['code'] === 200 && str_contains($pg2['body'], 'id="claimForm"') && str_contains($pg2['body'], 'share 2 of 2'));
    $pg1 = req('GET', '/pay-share.php?pnr=' . rawurlencode($pnr) . '&s=1&k=' . $key1, ['jar' => $JAR2]);
    check('share page: a claimed share says who paid', str_contains($pg1['body'], 'Recorded as paid'));

    /* ---- 6. a keyed ticket link may subscribe this phone ------------ */
    $sub2 = fakeSub();
    $endpoints[] = $sub2['endpoint'];
    $r = req('POST', '/api/push.php', ['jar' => $JAR2, 'headers' => $H2,
        'json' => ['action' => 'subscribe', 'subscription' => $sub2, 'pnr' => $pnr, 'k' => 'wrongkey000000000000']]);
    check('a wrong ticket key cannot subscribe (401)', $r['code'] === 401, 'HTTP ' . $r['code']);
    $evil = ['endpoint' => 'https://127.0.0.1:8443/shg-http-test/' . bin2hex(random_bytes(6))] + $sub2;
    $endpoints[] = $evil['endpoint'];
    $r = req('POST', '/api/push.php', ['jar' => $JAR2, 'headers' => $H2,
        'json' => ['action' => 'subscribe', 'subscription' => $evil, 'pnr' => $pnr, 'k' => Ticket::downloadToken($pnr), 'lang' => 'ne']]);
    check('fx5: an endpoint that is not a browser push service is refused (422), nothing stored', $r['code'] === 422
        && (int) Database::scalar('SELECT COUNT(*) FROM push_subscriptions WHERE endpoint_hash = :h', ['h' => sha1($evil['endpoint'])], 0) === 0
        || Settings::getBool('push_host_check_on', true) === false, 'HTTP ' . $r['code']);
    $r = req('POST', '/api/push.php', ['jar' => $JAR2, 'headers' => $H2,
        'json' => ['action' => 'subscribe', 'subscription' => $sub2, 'pnr' => $pnr, 'k' => Ticket::downloadToken($pnr), 'lang' => 'ne']]);
    check('the keyed ticket link subscribes this phone', ($r['json']['ok'] ?? false) === true, 'HTTP ' . $r['code'] . ' ' . substr($r['body'], 0, 200));
    $ps = Database::fetch('SELECT booking_id, phone, lang FROM push_subscriptions WHERE endpoint_hash = :h', ['h' => sha1($sub2['endpoint'])]) ?? [];
    /* 8 Oct 2026 (api/push.php "WHO MAY SUBSCRIBE"): a phone-tied
       subscription gets a delay on EVERY ticket of that number, so the phone
       is stored only for a session that passed the WhatsApp code; a keyed
       ticket link subscribes that ONE booking. This asserted the booking's
       mobile was stored too - the hand-over the rule now forbids. */
    check('  ...tied to that booking only, never to its mobile (no WhatsApp code)',
        (int) ($ps['booking_id'] ?? 0) === $bookingId && ($ps['phone'] ?? null) === '' && ($ps['lang'] ?? '') === 'ne', json_encode($ps));
    check('  ...so a delay alert for this ticket reaches it', count(WebPush::forBooking($bookingId)) === 1);
    $st = req('POST', '/api/push.php', ['jar' => $JAR2, 'headers' => $H2, 'json' => ['action' => 'status', 'endpoint' => $sub2['endpoint']]]);
    check('status reports it registered without echoing the full mobile',
        ($st['json']['data']['registered'] ?? false) === true && !str_contains((string) ($st['json']['data']['phone'] ?? ''), $phone));

    $sub3 = fakeSub();
    $endpoints[] = $sub3['endpoint'];
    $r = req('POST', '/api/push.php', ['json' => ['action' => 'resubscribe', 'oldEndpoint' => 'https://push.example.invalid/never-seen', 'subscription' => $sub3]]);
    check('resubscribe with an unknown old endpoint is refused (404)', $r['code'] === 404, 'HTTP ' . $r['code']);
    $r = req('POST', '/api/push.php', ['json' => ['action' => 'resubscribe', 'oldEndpoint' => $sub2['endpoint'], 'subscription' => $sub3]]);
    check('the worker can move a rotated subscription (no CSRF, old endpoint proves it)',
        ($r['json']['ok'] ?? false) === true
        && (int) Database::scalar('SELECT booking_id FROM push_subscriptions WHERE endpoint_hash = :h AND is_active = 1', ['h' => sha1($sub3['endpoint'])], 0) === $bookingId,
        'HTTP ' . $r['code']);
    check('  ...and the old endpoint is retired',
        (int) Database::scalar('SELECT is_active FROM push_subscriptions WHERE endpoint_hash = :h', ['h' => sha1($sub2['endpoint'])], 1) === 0);
    $r = req('POST', '/api/push.php', ['jar' => $JAR2, 'headers' => $H2, 'json' => ['action' => 'unsubscribe', 'endpoint' => $sub3['endpoint']]]);
    check('unsubscribe turns alerts off for the ticket', ($r['json']['data']['ok'] ?? false) === true && count(WebPush::forBooking($bookingId)) === 0);
} catch (Throwable $e) {
    check('suite ran to the end', false, $e->getMessage());
} finally {
    foreach ($endpoints as $ep) {
        try {
            $id = (int) Database::scalar('SELECT id FROM push_subscriptions WHERE endpoint_hash = :h', ['h' => sha1($ep)], 0);
            if ($id > 0) {
                Database::delete('push_log', 'subscription_id = :i', ['i' => $id]);
                Database::delete('push_subscriptions', 'id = :i', ['i' => $id]);
            }
        } catch (Throwable $e) {}
    }
    if ($bookingId > 0) {
        try {
            pwaRemoveBooking($bookingId, (string) ($pnr ?? ''));
        } catch (Throwable $e) {
            echo "  (cleanup: booking {$bookingId} not removed: {$e->getMessage()})\n";
        }
        $pnrNow = (string) ($pnr ?? '');
        $leftBy = [
            'booking'       => (int) Database::scalar('SELECT COUNT(*) FROM bookings WHERE id = :i', ['i' => $bookingId], 0),
            'shares'        => (int) Database::scalar('SELECT COUNT(*) FROM payment_shares WHERE booking_id = :i', ['i' => $bookingId], 0),
            'push'          => (int) Database::scalar('SELECT COUNT(*) FROM push_subscriptions WHERE booking_id = :i', ['i' => $bookingId], 0),
            // 16 Nov 2026: the rows that name the run without a foreign key
            'profile'       => (int) Database::scalar('SELECT COUNT(*) FROM user_profiles WHERE phone = :p', ['p' => (string) ($phone ?? '')], 0),
            'event journal' => $pnrNow === '' ? 0 : (int) Database::scalar('SELECT COUNT(*) FROM automation_log WHERE data LIKE :d OR dedupe_key LIKE :k', ['d' => '%"' . $pnrNow . '"%', 'k' => '%:' . $pnrNow . '%'], 0),
            'office bell'   => $pnrNow === '' ? 0 : (int) Database::scalar('SELECT COUNT(*) FROM notifications WHERE link LIKE :l', ['l' => '%pnr=' . $pnrNow . '%'], 0),
        ];
        check('cleanup: the run\'s booking, its shares and push rows (+ its bell / journal rows and customer profile) are gone',
            array_sum($leftBy) === 0, json_encode(array_filter($leftBy)));
    }
    @unlink($JAR);
    @unlink($JAR2);
}

echo "\n  {$PASS} passed, {$FAIL} failed\n\n";
exit($FAIL === 0 ? 0 : 1);
