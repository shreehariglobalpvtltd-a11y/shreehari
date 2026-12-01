<?php
/**
 * =====================================================================
 *  wc1-net-test.php - B1-net server side (2 Dec 2026): stateless public
 *  API (SRV-1), ETag / 304 (SRV-2), Retry-After on 429 (SRV-3), gzip
 *  request bodies with a hard cap (SRV-4), early session unlock (SRV-5).
 *
 *  Local shari_test database. Starts its own php -S on 127.0.0.1:8996
 *  (router tests/wc1-net-router.php) and stops it at the end. The six
 *  switches are put back to what they were; rate_limits rows it made are
 *  deleted.
 *
 *     php -c .claude/php-dev.ini tests/wc1-net-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/httpcache.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

const PORT = 8996;
const KEYS = ['api_stateless_on', 'api_etag_on', 'api_retry_after_on', 'driver_gzip_in_on', 'api_early_unlock_on', 'net_kit_on'];

$saved = [];
foreach (KEYS as $k) {
    $saved[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]);
}
function sw(string $k, bool $on): void {
    Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $on ? '1' : '0', 'k' => $k]);
}
$server = null;
$cleanup = static function () use (&$server, $saved): void {
    foreach ($saved as $k => $row) {
        if ($row !== null) {
            Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]);
        }
    }
    Database::run("DELETE FROM rate_limits WHERE bucket = 'nav_features' AND identifier = '127.0.0.1'");
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
        $server = null;
    }
};
register_shutdown_function($cleanup);

/** GET / POST against the local server: [status, headers(lowercase => value), body]. */
function http(string $method, string $path, array $headers = [], ?string $body = null): array {
    $ch = curl_init('http://127.0.0.1:' . PORT . $path);
    $hdrs = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$hdrs): int {
            $p = strpos($line, ':');
            if ($p !== false) {
                $name = strtolower(trim(substr($line, 0, $p)));
                $hdrs[$name] = isset($hdrs[$name]) ? $hdrs[$name] . "\n" . trim(substr($line, $p + 1)) : trim(substr($line, $p + 1));
            }
            return strlen($line);
        },
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $out = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$status, $hdrs, is_string($out) ? $out : ''];
}

/* ------------------------------------------------------------------ */
section('HttpCache tag + If-None-Match (unit)');
$tag = HttpCache::tagFor('{"ok":true}');
check('weak tag shape', (bool) preg_match('/^W\/"[0-9a-f]{20}"$/', $tag), $tag);
check('exact match', HttpCache::matches($tag, $tag));
check('strong form of the same tag matches (weak compare)', HttpCache::matches($tag, substr($tag, 2)));
check('one of a list matches', HttpCache::matches($tag, 'W/"aaaa", ' . $tag));
check('star matches', HttpCache::matches($tag, '*'));
check('other tag does not match', !HttpCache::matches($tag, 'W/"0000000000"'));
check('empty header does not match', !HttpCache::matches($tag, ''));

/* ------------------------------------------------------------------ */
section('start php -S on ' . PORT);
$root = dirname(__DIR__);
$ini = (string) php_ini_loaded_file();
$cmd = [PHP_BINARY];
if ($ini !== '') { $cmd[] = '-c'; $cmd[] = $ini; }
array_push($cmd, '-S', '127.0.0.1:' . PORT, '-t', $root, $root . '/tests/wc1-net-router.php');
$null = stripos(PHP_OS, 'WIN') === 0 ? 'NUL' : '/dev/null';
$server = proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, $root);
$up = false;
for ($i = 0; $i < 50 && !$up; $i++) {
    usleep(100000);
    $s = @fsockopen('127.0.0.1', PORT, $en, $es, 0.2);
    if ($s) { fclose($s); $up = true; }
}
check('server answers', $up);
if (!$up) { echo "\nFAILED: server did not start\n"; exit(1); }

/* ------------------------------------------------------------------ */
section('SRV-1 stateless public API (api_stateless_on)');
foreach (KEYS as $k) { sw($k, false); }
[$st, $h, $b] = http('GET', '/api/routine.php');
check('switch off: routine 200', $st === 200, (string) $st);
check('switch off: a session cookie as before', isset($h['set-cookie']) && str_contains($h['set-cookie'], SESSION_NAME));
check('switch off: private cache as before', str_contains((string) ($h['cache-control'] ?? ''), 'private'), (string) ($h['cache-control'] ?? ''));
sw('api_stateless_on', true);
foreach (['/api/routine.php', '/api/app-version.php?app=driver', '/api/timetable.php', '/api/explore.php?what=featured',
          '/api/agent-directory.php', '/api/top-people.php', '/api/staff-list.php', '/api/occupancy.php?from=Surat&to=Rupaidiha&days=2'] as $p) {
    [$st, $h, $b] = http('GET', $p);
    $j = json_decode($b, true);
    check("on: $p 200 + ok", $st === 200 && is_array($j) && ($j['ok'] ?? null) === true, $st . ' ' . substr($b, 0, 80));
    check("on: $p no Set-Cookie", !isset($h['set-cookie']), (string) ($h['set-cookie'] ?? ''));
    check("on: $p public cache", str_contains((string) ($h['cache-control'] ?? ''), 'public'), (string) ($h['cache-control'] ?? ''));
}
[$st, $h] = http('GET', '/api/nav-features.php?bbox=bad');
check('on: nav-features answers (422 bad box) without a session', $st === 422 && !isset($h['set-cookie']), (string) $st);
[$st, $h] = http('GET', '/api/my-bookings.php');
check('a session endpoint still starts a session', isset($h['set-cookie']), (string) $st);
sw('api_stateless_on', false);

/* ------------------------------------------------------------------ */
section('SRV-2 ETag / 304 (api_etag_on)');
[$st, $h, $b] = http('GET', '/api/app-version.php?app=driver');
check('switch off: no ETag', !isset($h['etag']));
sw('api_etag_on', true);
[$st, $h, $b] = http('GET', '/api/app-version.php?app=driver');
$etag = (string) ($h['etag'] ?? '');
check('on: weak ETag sent', (bool) preg_match('/^W\/"[0-9a-f]{20}"$/', $etag), $etag);
check('on: tag is the hash of the exact body', $etag === HttpCache::tagFor($b));
[$st2, $h2, $b2] = http('GET', '/api/app-version.php?app=driver', ['If-None-Match: ' . $etag]);
check('on: matching If-None-Match -> 304', $st2 === 304, (string) $st2);
check('on: 304 has no body', $b2 === '', (string) strlen($b2));
[$st3, , $b3] = http('GET', '/api/app-version.php?app=driver', ['If-None-Match: W/"0000000000"']);
check('on: other tag -> full 200', $st3 === 200 && $b3 === $b);
[$st4, $h4] = http('GET', '/api/app-version.php?app=nope');
check('on: an error answer carries no ETag', $st4 === 422 && !isset($h4['etag']), (string) $st4);
[$st5, $h5] = http('GET', '/api/timetable.php');
check('on: timetable tagged too', $st5 === 200 && isset($h5['etag']));
sw('api_etag_on', false);

/* ------------------------------------------------------------------ */
section('SRV-3 Retry-After on 429 (api_retry_after_on)');
$block = static function (): void {
    Database::run("DELETE FROM rate_limits WHERE bucket = 'nav_features' AND identifier = '127.0.0.1'");
    Database::run("INSERT INTO rate_limits (bucket, identifier, hits, window_start, blocked_until)
                   VALUES ('nav_features', '127.0.0.1', 999, NOW(), DATE_ADD(NOW(), INTERVAL 5 MINUTE))");
};
$block();
[$st, $h] = http('GET', '/api/nav-features.php?bbox=bad');
check('switch off: 429 without Retry-After (as before)', $st === 429 && !isset($h['retry-after']), (string) $st);
sw('api_retry_after_on', true);
$block();
[$st, $h] = http('GET', '/api/nav-features.php?bbox=bad');
check('on: 429 says Retry-After: 60', $st === 429 && ($h['retry-after'] ?? '') === '60', (string) ($h['retry-after'] ?? '-'));
sw('api_retry_after_on', false);
Database::run("DELETE FROM rate_limits WHERE bucket = 'nav_features' AND identifier = '127.0.0.1'");

/* ------------------------------------------------------------------ */
section('SRV-4 gzip request bodies (driver_gzip_in_on)');
$json = json_encode(['ping' => 'gz', 'pts' => range(1, 50)]);
$gz = gzencode((string) $json);
$ct = ['Content-Type: application/json', 'Content-Encoding: gzip'];
[$st, , $b] = http('POST', '/__wc1_net_echo', $ct, $gz);
$j = json_decode($b, true);
check('switch off: gzip body decodes to [] as before', $st === 200 && ($j['data']['in'] ?? null) === [], substr($b, 0, 80));
sw('driver_gzip_in_on', true);
[$st, , $b] = http('POST', '/__wc1_net_echo', $ct, $gz);
$j = json_decode($b, true);
check('on: gzip body unzipped', $st === 200 && ($j['data']['in']['ping'] ?? '') === 'gz' && count($j['data']['in']['pts'] ?? []) === 50, substr($b, 0, 80));
[$st, , $b] = http('POST', '/__wc1_net_echo', ['Content-Type: application/json'], (string) $json);
$j = json_decode($b, true);
check('on: plain JSON still read', ($j['data']['in']['ping'] ?? '') === 'gz');
$bomb = gzencode(str_repeat('0', 3 * 1024 * 1024), 9);   // ~3 KB that unzips to 3 MB
[$st, , $b] = http('POST', '/__wc1_net_echo?cap=98304', $ct, $bomb);
check('on: over the endpoint cap -> 413', $st === 413, $st . ' (sent ' . strlen($bomb) . ' bytes)');
[$st] = http('POST', '/__wc1_net_echo', $ct, $bomb);
check('on: over the 1 MB default cap -> 413', $st === 413, (string) $st);
[$st] = http('POST', '/__wc1_net_echo?cap=98304', $ct, 'this is not gzip at all');
check('on: broken gzip -> 400', $st === 400, (string) $st);
$near = json_encode(['pad' => str_repeat('x', 90000)]);
[$st, , $b] = http('POST', '/__wc1_net_echo?cap=98304', $ct, gzencode((string) $near));
$j = json_decode($b, true);
check('on: just under the 96 KB cap is accepted', $st === 200 && strlen((string) ($j['data']['in']['pad'] ?? '')) === 90000, (string) $st);
sw('driver_gzip_in_on', false);

/* ------------------------------------------------------------------ */
section('SRV-5 early session unlock (api_early_unlock_on)');
sw('api_early_unlock_on', true);
[$st, , $b] = http('GET', '/api/search.php?from=Surat&to=Rupaidiha&date=' . todayISO());
$j = json_decode($b, true);
check('on: search still answers JSON', is_array($j) && array_key_exists('ok', $j), $st . ' ' . substr($b, 0, 100));
[$st, , $b] = http('GET', '/api/my-bookings.php');
check('on: my-bookings still asks to sign in', $st === 401, (string) $st);
sw('api_early_unlock_on', false);

$cleanup();
$back = true;
foreach ($saved as $k => $row) {
    $now = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]);
    $back = $back && (($row['svalue'] ?? null) === ($now['svalue'] ?? null));
}
check('switches put back', $back);

echo "\n" . ($FAIL === 0 ? "ALL PASS ($PASS)" : "FAILED: $FAIL (passed $PASS)") . "\n";
exit($FAIL === 0 ? 0 : 1);
