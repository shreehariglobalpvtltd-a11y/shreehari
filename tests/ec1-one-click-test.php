<?php
/**
 * ec1-one-click-test.php (2 Jan 2027) - one press for cash or online, man / woman read from the name, map links the office fills in,
 * changes and takes away, one place to cut a ticket, and the list the Windows app updates itself from. Test databases only.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test')) { exit("Refusing to run: not a test database.\n"); }
$pass = $fail = 0; function check(string $l, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . ($ok ? '' : ' - ' . json_encode($x, 256)) . "\n"; }
$root = dirname(__DIR__); $src = static fn(string $f): string => (string) file_get_contents($root . '/' . $f);
[$pos, $easy, $css, $html, $sw] = array_map($src, ['pos/pos.js', 'pos/easy.js', 'pos/pos.css', 'pos/index.html', 'pos/sw.js']);
check('two buttons: cash and online, each sells by itself', str_contains($pos, "sell(false, 'cash')") && str_contains($pos, "sell(false, 'upi')") && str_contains($html, 'id="sellUpi"'));
check('F9 still asks how the money came', str_contains($pos, "{ F8: 'cash', F9: '', F10: 'upi' }"));
check('the press decides the money step, nothing is guessed', str_contains($easy, 'if (way) return void go(way'));
check('a hand-set man / woman is never changed by the guess', substr_count($easy, "sexBy === 'hand'") === 2 && str_contains($easy, "sexBy !== 'hand'"));
preg_match_all('#/pos/([a-z]+\.(?:js|css))\?v=(\d+)#', $sw, $m, PREG_SET_ORDER);
foreach ($m as $x) { check("$x[1] has the same number on the page and in the worker", str_contains($html, "/pos/$x[1]?v=$x[2]")); }
foreach (['pos/pos.js', 'pos/easy.js', 'pos/board.js', 'pos/pos.css', 'pos/index.html'] as $f) { check("$f has one kind of line ending", !str_contains($src($f), "\r")); }
check('the word POS is not shown on the page', preg_match('/>[^<]*\bPOS\b[^<]*</', $html) === 0);

$port = 8963; $log = tempnam(sys_get_temp_dir(), 'ec1');
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root, dirname(__DIR__, 2) . '/shari-desktop/test/router.php'], [1 => ['file', $log, 'w'], 2 => ['file', $log, 'w']], $pp);
$jars = []; $go = static function (string $who, string $path, ?array $post = null, string $csrf = '') use (&$jars, $port): array {
    $jars[$who] ??= tempnam(sys_get_temp_dir(), 'ecj'); $c = curl_init("http://127.0.0.1:$port$path");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jars[$who], CURLOPT_COOKIEFILE => $jars[$who], CURLOPT_TIMEOUT => 40]);
    if ($post !== null) { curl_setopt_array($c, [CURLOPT_POSTFIELDS => json_encode($post), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]]); }
    $b = (string) curl_exec($c); $i = curl_getinfo($c); curl_close($c); return ['code' => $i['http_code'], 'to' => (string) $i['redirect_url'], 'j' => json_decode($b, true), 'b' => substr($b, 0, 300)]; };
$keep = Database::fetchAll('SELECT id, latitude, longitude FROM route_stops'); $keepD = Database::fetchAll('SELECT id, map_url, lat, lng FROM counter_locations');
try {
    foreach (['sell_one_door_on' => '1', 'offline_queue_on' => '1'] as $k => $v) { Settings::set($k, $v, 'bool'); } Settings::flush();
    for ($i = 0; $i < 40 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(150000); }
    $f = $go('x', '/api/pos-files.php')['j']['data'] ?? [];
    check('the update list: the page\'s number and every file\'s true hash', ($f['v'] ?? 0) >= 25 && count($f['files'] ?? []) === 15 && array_filter($f['files'], static fn($x) => hash_file('sha256', $root . $x['path']) !== $x['sha']) === [], $f['v'] ?? null);
    check('no installer on this server: none offered', ($f['app'] ?? null) === null);
    check('nobody signed in cannot see or change the links', $go('x', '/api/pos-pins.php')['code'] === 403);
    $ids = []; foreach (['superadmin', 'agent', 'counter'] as $r) { $ids[$r] = (int) Database::scalar("SELECT id FROM admins WHERE role = :r AND is_active = 1 ORDER BY id LIMIT 1", ['r' => $r], 0); if ($ids[$r]) { $go($r, '/__as?id=' . $ids[$r]); } }
    foreach (['agent', 'counter'] as $r) { if ($ids[$r]) { check("$r cannot either", $go($r, '/api/pos-pins.php')['code'] === 403); } }
    $t = (string) ($go('superadmin', '/api/csrf.php')['j']['data']['csrf'] ?? '');
    $l = $go('superadmin', '/api/pos-pins.php'); $s = $l['j']['data']['stops'] ?? []; check('the office sees every pickup once', count($s) > 3 && count($s) === count(array_unique(array_column($s, 'name'))), $l['b']);
    $n = (string) ($s[1]['name'] ?? ''); $of = static fn(array $r): string => (string) (array_column($r['j']['data']['stops'] ?? [], 'map', 'name')[$n] ?? '?');
    $p = static fn(array $b): array => $go('superadmin', '/api/pos-pins.php', $b, $t);
    $x = $p(['stop' => $n, 'map' => '']); check('taken away: no link left', $x['code'] === 200 && $of($x) === '', $x['b']);
    $x = $p(['stop' => $n, 'map' => 'https://www.google.com/maps/place/Golden/@22.34,73.25,17z/data=!3m1!4b1!4m6!3m5!1s0x0!8m2!3d22.3478!4d73.2591']); check('a pasted Google link: its own pin, not the camera', str_contains($of($x), '22.3478') && str_contains($of($x), '73.2591'), $x['b']);
    $x = $p(['stop' => $n, 'map' => '22.5, 72.9']); check('changed', str_contains($of($x), '22.5'), $x['b']);
    check('every run of that place has it', (int) Database::scalar('SELECT COUNT(*) FROM route_stops s JOIN routes r ON r.id = s.route_id WHERE r.is_active = 1 AND s.is_active = 1 AND s.stop_name = :n AND (s.latitude IS NULL OR s.latitude <> 22.5)', ['n' => $n]) === 0);
    foreach (['http://127.0.0.1/x?q=22.5,72.9', 'https://evil.example/?q=22.5,72.9', 'https://google.com.evil.example/?q=22.5,72.9', 'hello', 'https://www.google.com/maps?q=40.7,-74.0'] as $bad) { check("refused: $bad", $p(['stop' => $n, 'map' => $bad])['code'] === 422); }
    check('an unknown place is refused', $p(['stop' => 'No Such Place', 'map' => '22.5,72.9'])['code'] === 404);
    check('no change without the page\'s key', $go('superadmin', '/api/pos-pins.php', ['stop' => $n, 'map' => ''], 'wrong')['code'] >= 400);
    $c = (string) ($l['j']['data']['desks'][0]['code'] ?? ''); $x = $p(['desk' => $c, 'map' => '23.1,72.6']); $d = static fn(array $r): string => (string) (array_column($r['j']['data']['desks'] ?? [], 'map', 'code')[$c] ?? '?');
    check('a counter\'s link too', str_contains($d($x), '23.1'), $x['b']); $x = $p(['desk' => $c, 'map' => '']); check('and taken away', $d($x) === '', $x['b']);
    $g = static fn(string $w): string => (string) ($go('superadmin', '/api/smartbook.php', ['action' => 'guess', 'name' => $w], $t)['j']['data']['gender'] ?? '?');
    check('Sita Thapa is a woman, Ram Bahadur a man', $g('Sita Thapa') === 'Female' && $g('Ram Bahadur Thapa') === 'Male', [$g('Sita Thapa'), $g('Ram Bahadur Thapa')]); check('an unknown name is not guessed', $g('Xqz Wvk') === '', $g('Xqz Wvk'));
    check('the old ticket page opened bare is the ticket app', str_contains($go('superadmin', '/admin/smartbook.php')['to'], '/pos/index.html')); check('with a customer it still opens', $go('superadmin', '/admin/smartbook.php?cphone=9812345678')['code'] === 200);
} catch (Throwable $e) { check('no crash', false, $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine()); }
finally {
    foreach ($keep as $r) { Database::run('UPDATE route_stops SET latitude = :a, longitude = :g WHERE id = :i', ['a' => $r['latitude'], 'g' => $r['longitude'], 'i' => $r['id']]); }
    foreach ($keepD as $r) { Database::run('UPDATE counter_locations SET map_url = :m, lat = :a, lng = :g WHERE id = :i', ['m' => $r['map_url'], 'a' => $r['lat'], 'g' => $r['lng'], 'i' => $r['id']]); }
    proc_terminate($srv); foreach ($jars as $j) { @unlink($j); }
}
echo "$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
