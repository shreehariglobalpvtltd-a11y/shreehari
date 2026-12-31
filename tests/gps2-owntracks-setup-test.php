<?php
/**
 * gps2-owntracks-setup-test.php (31 Dec 2026) - the bus phone's OwnTracks setup, start to end over HTTP: the signed page opens, the
 * settings file downloads, a phone using exactly that file reports its place, and the bus gets it. (Both pages answered 500 since
 * 31 Oct 2026: includes/owntracks.php never loaded the class that checks the link.) Test databases only.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test')) { exit("Refusing to run: not a test database.\n"); }
require_once INCLUDE_PATH . '/gpsloggerprofile.php';
$pass = $fail = 0;
function check(string $l, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . ($ok ? '' : ' - ' . substr(is_string($x) ? $x : (string) json_encode($x), 0, 300)) . "\n"; }
$port = random_int(20000, 40000); $ini = (string) php_ini_loaded_file(); $nul = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$srv = proc_open(array_merge([PHP_BINARY], $ini !== '' ? ['-c', $ini] : [], ['-S', "127.0.0.1:$port", '-t', dirname(__DIR__)]), [0 => ['file', $nul, 'r'], 1 => ['file', $nul, 'w'], 2 => ['file', $nul, 'w']], $pp);
$http = static function (string $p, ?string $body = null, string $auth = '') use ($port): array { $c = curl_init("http://127.0.0.1:$port/$p"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20] + ($body !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => ['Content-Type: application/json']] : []) + ($auth !== '' ? [CURLOPT_USERPWD => $auth] : [])); $b = (string) curl_exec($c); $r = [(int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), $b]; curl_close($c); return $r; };
$id = 0; $on = Settings::getBool('gps_trackers_on', false);
try {
    Settings::set('gps_trackers_on', '1', 'bool', 'gps'); Settings::flush();
    for ($i = 0; $i < 50 && $http('api/gps.php')[0] === 0; $i++) { usleep(100000); }
    $bus = (int) Database::scalar('SELECT MIN(id) FROM buses WHERE is_active = 1'); $uid = GpsTrackers::generateUid();
    $id = (int) Database::insert('gps_trackers', ['bus_id' => $bus, 'label' => 'gps2 test', 'device_uid' => $uid, 'kind' => 'phone', 'is_active' => 1]);
    $q = GpsLoggerProfile::query($id);
    [$c, $h] = $http('owntracks-setup.php?' . $q); check('the setup page opens and offers the import', $c === 200 && str_contains($h, 'owntracks:///config?inline='), [$c, substr($h, 0, 200)]);
    [$c, $j] = $http('api/owntracks-profile.php?' . $q); $f = json_decode($j, true); check('the settings file downloads', $c === 200 && ($f['_type'] ?? '') === 'configuration' && ($f['mode'] ?? 0) === 3 && ($f['username'] ?? '') === $uid && str_ends_with((string) ($f['url'] ?? ''), '/api/owntracks.php'), [$c, substr($j, 0, 200)]);
    preg_match('/inline=([^"]+)"/', $h, $m); check('the one-tap import carries the same settings', json_decode((string) base64_decode(rawurldecode($m[1] ?? '')), true) == $f);
    [$c] = $http('owntracks-setup.php?id=' . $id . '&e=' . (time() + 60) . '&sig=' . str_repeat('0', 64)); [$c2] = $http('api/owntracks-profile.php'); [$c3] = $http('owntracks-setup.php');
    check('a wrong or missing key: "link expired", not a broken page', [$c, $c2, $c3] === [404, 404, 404], [$c, $c2, $c3]);
    [$c] = $http('api/owntracks.php', json_encode(['_type' => 'location', 'lat' => 23.0225, 'lon' => 72.5714, 'tst' => time() - 2, 'vel' => 40, 'acc' => 8, 'batt' => 77]), $f['username'] . ':' . $f['password']);
    $t = Database::fetch('SELECT * FROM gps_trackers WHERE id = :i', ['i' => $id]);
    check('a phone set up with that file reports, and the bus has its place', $c === 200 && $t['last_seen'] !== null && abs((float) $t['last_lat'] - 23.0225) < 0.0001 && abs((float) $t['last_speed'] - 40) < 0.6 && (int) $t['last_batt'] === 77, [$c, $t]);
    [$c] = $http('api/owntracks.php', '{"_type":"location","lat":23,"lon":72}', 'SHGNOTAREALCODE:x'); check('an unknown phone is refused', $c === 401, $c);
    Database::run('UPDATE gps_trackers SET is_active = 0 WHERE id = :i', ['i' => $id]); check('a phone the office took off gets no page', $http('owntracks-setup.php?' . $q)[0] === 404);
    foreach (['bus-phone-setup.php', 'gpslogger-setup.php', 'bus-phone.php', 'api/gpslogger-profile.php'] as $p) { Database::run('UPDATE gps_trackers SET is_active = 1 WHERE id = :i', ['i' => $id]); [$c] = $http($p . '?' . $q); check("$p still opens", $c === 200, $c); }
} catch (Throwable $e) { check('no crash', false, $e->getMessage() . ':' . $e->getLine()); }
finally { proc_terminate($srv); if ($id > 0) { try { Database::run('DELETE FROM bus_locations WHERE created_at > NOW() - INTERVAL 5 MINUTE AND bus_id = :b', ['b' => $bus]); } catch (Throwable) {} Database::delete('gps_trackers', 'id = :i', ['i' => $id]); } Settings::set('gps_trackers_on', $on ? '1' : '0', 'bool', 'gps'); }
echo "$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
