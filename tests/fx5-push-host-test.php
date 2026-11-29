<?php
/**
 * fx5-push-host-test.php — the server POSTs push only to real browser push services (fx5, 29 Nov 2026).
 *
 * The security review found the ring door (api/alert-push.php) was closed, but the other doors
 * that store a push subscription (api/push.php, admin/api/push.php, api/nav-share.php) still took
 * "any https URL" - so the server could be made to POST to an internal box (SSRF). Now:
 *   1. WebPush::isPushServiceUrl(): FCM / Mozilla / Apple / Windows pass; IPs, loopback,
 *      look-alikes, other ports, user@, backslash, spaces, made-up hosts fail.
 *   2. normaliseSubscription() refuses a non-push endpoint (every door goes through it).
 *   3. send() refuses one too (a row stored before the fix) - before any network call.
 *   4. push_host_check_on = 0 gives the old "any https" rule back (default ON when missing).
 *   5. AlertBus::pushEndpointOk() is the same rule (one list for the whole app).
 *   6. the three doors call normaliseSubscription() before WebPush::subscribe() (source).
 *
 * Settings go into Settings' in-memory cache only (reflection); nothing is written.
 *   php -c .claude/php-dev.ini tests/fx5-push-host-test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/webpush.php';
require_once INCLUDE_PATH . '/alertbus.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l\n"; }
    else     { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? " - $extra" : '') . "\n"; }
}

echo "\n=== fx5 · push only to real push services (SSRF) ===\n\n";
$ROOT = dirname(__DIR__);

$ref   = new ReflectionClass('Settings');
$cache = $ref->getProperty('cache');
$cache->setAccessible(true);
Settings::get('push_host_check_on');
$orig = $cache->getValue();
$setMem = static function (?string $v) use ($cache, $ref): void {
    $c = $cache->getValue() ?? [];
    if ($v === null) { unset($c['push_host_check_on']); }
    else { $c['push_host_check_on'] = ['value' => $v, 'type' => 'bool', 'public' => false]; }
    $cache->setValue(null, $c);
    if ($ref->hasProperty('decoded')) {
        $dec = $ref->getProperty('decoded');
        $dec->setAccessible(true);
        $dec->setValue(null, []);
    }
};

$ok  = ['https://fcm.googleapis.com/fcm/send/abc:APA91b', 'https://fcm.googleapis.com:443/wp/abc', 'https://updates.push.services.mozilla.com/wpush/v2/gAAA',
        'https://web.push.apple.com/QGx1', 'https://wns2-pn1p.notify.windows.com/w/?token=AwYAAA', 'https://jmt17.push.services.mozilla.com/x',
        'https://jmt17.google.com/fcm/send/abc', 'https://android.googleapis.com/gcm/send/abc'];
$bad = ['http://fcm.googleapis.com/x', 'https://10.0.0.5/internal', 'https://127.0.0.1/x', 'https://[::1]/x', 'https://localhost/x', 'https://169.254.169.254/latest',
        'https://push.invalid/x', 'https://fcm.googleapis.com.evil.example/x', 'https://evilfcm.googleapis.com/x', 'https://fcm.googleapis.com:8443/x',
        'https://user:pw@fcm.googleapis.com/x', 'https://fcm.googleapis.com:443@evil.example/x', 'https://evil.example\\@fcm.googleapis.com/x',
        'https://push.apple.com/x', 'https://notify.windows.com/x', 'https://fcm.googleapis.com /x', "https://fcm.googleapis.com/\n", 'https://fcm.googleapis.com./x', ''];

$okBad = array_values(array_filter($ok, static fn(string $e): bool => !WebPush::isPushServiceUrl($e)));
$badOk = array_values(array_filter($bad, static fn(string $e): bool => WebPush::isPushServiceUrl($e)));
check('1 real push services pass', $okBad === [], json_encode($okBad));
check('1 IPs, loopback, metadata IP, look-alikes, other ports, user@, backslash, spaces, made-up hosts fail', $badOk === [], json_encode($badOk));

$keys = ['p256dh' => WebPush::b64u("\x04" . str_repeat("\x07", 64)), 'auth' => WebPush::b64u(str_repeat("\x01", 16))];
$setMem(null);   // row missing -> default ON
check('4 switch missing = check ON', WebPush::endpointAllowed('https://push.invalid/x') === false && WebPush::endpointAllowed($ok[0]) === true);
$good = WebPush::normaliseSubscription(['endpoint' => $ok[0], 'keys' => $keys]);
check('2 normaliseSubscription keeps a real FCM subscription', is_array($good) && $good['endpoint'] === $ok[0]);
$refused = [];
foreach (['https://127.0.0.1:8443/x', 'https://10.0.0.5/x', 'https://push.invalid/x', 'https://evil.example/fcm.googleapis.com'] as $e) {
    if (WebPush::normaliseSubscription(['endpoint' => $e, 'keys' => $keys]) !== null) { $refused[] = $e; }
}
check('2 normaliseSubscription refuses internal / made-up endpoints (every door)', $refused === [], json_encode($refused));

$r = WebPush::send(['endpoint' => 'https://127.0.0.1:9/ssrf', 'p256dh' => $keys['p256dh'], 'auth' => $keys['auth']], ['title' => 't', 'body' => 'b']);
$sendSrc = (string) file_get_contents(INCLUDE_PATH . '/webpush.php');
$sendFn  = substr($sendSrc, (int) strpos($sendSrc, 'public static function send('));
check('3 send() refuses a stored non-push endpoint, and asks before curl_init',
    ($r['ok'] ?? true) === false && ($r['http'] ?? -1) === 0
    && (!WebPush::enabled() || ($r['error'] ?? '') === 'endpoint is not a browser push service')
    && strpos($sendFn, 'self::endpointAllowed($endpoint)') !== false && strpos($sendFn, 'self::endpointAllowed($endpoint)') < strpos($sendFn, 'curl_init('),
    json_encode($r));

$setMem('0');
check('4 push_host_check_on = 0 -> the old "any https" rule', WebPush::endpointAllowed('https://push.invalid/x') === true
    && WebPush::endpointAllowed('http://push.invalid/x') === false
    && is_array(WebPush::normaliseSubscription(['endpoint' => 'https://push.invalid/x', 'keys' => $keys])));
check('4 push_host_check_on = 0 is the ONE master rollback: the ring door\'s check is off with it', AlertBus::pushHostCheckOn() === false);
$setMem('1');
check('4 push_host_check_on = 1 -> the ring door checks again', AlertBus::pushHostCheckOn() === Settings::getBool('alert_push_host_check', true));
check('4 push_host_check_on = 1 -> checked', WebPush::endpointAllowed('https://push.invalid/x') === false);
$cache->setValue(null, $orig);

$same = [];
foreach (array_merge($ok, $bad) as $e) {
    if (AlertBus::pushEndpointOk($e) !== WebPush::isPushServiceUrl($e)) { $same[] = $e; }
}
check('5 AlertBus::pushEndpointOk() is the same rule (one list)', $same === [], json_encode($same));
check('5 AlertBus keeps no second host list', !str_contains((string) file_get_contents(INCLUDE_PATH . '/alertbus.php'), 'PUSH_HOST_SUFFIXES'));

$doors = ['api/push.php', 'admin/api/push.php', 'api/nav-share.php'];
$bare  = [];
foreach ($doors as $d) {
    $s = (string) file_get_contents($ROOT . '/' . $d);
    $n = strpos($s, 'normaliseSubscription(');
    $w = strpos($s, 'WebPush::subscribe(');
    if ($n === false || $w === false || $n > $w) { $bare[] = $d; }
}
check('6 api/push.php, admin/api/push.php, api/nav-share.php normalise before they store', $bare === [], json_encode($bare));

echo "\n  fx5-push-host: $PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
