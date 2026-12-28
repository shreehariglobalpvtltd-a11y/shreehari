<?php
/** op1-one-pos-test.php (28 Dec 2026) - every sign-in, menu and old address opens the POS; the old pages stay. Test databases only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test') && DB_NAME !== 'shari_pos') { exit("Refusing to run: not a test database.\n"); }
foreach (['rolemenu', 'homeboard', 'easylogin', 'portal'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
$pass = $fail = 0; function check(string $l, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . ($ok ? '' : ' - ' . json_encode($x, 256)) . "\n"; }
$port = 8962; $log = tempnam(sys_get_temp_dir(), 'op1'); $srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', dirname(__DIR__), dirname(__DIR__, 2) . '/shari-desktop/test/router.php'], [1 => ['file', $log, 'w'], 2 => ['file', $log, 'w']], $pp);
$jars = []; $go = static function (string $who, string $path) use (&$jars, $port): array { $jars[$who] ??= tempnam(sys_get_temp_dir(), 'opj'); $c = curl_init("http://127.0.0.1:$port$path"); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $jars[$who], CURLOPT_COOKIEFILE => $jars[$who], CURLOPT_TIMEOUT => 40]); $b = (string) curl_exec($c); $r = ['code' => (int) curl_getinfo($c, CURLINFO_HTTP_CODE), 'to' => preg_match('/^Location:\s*(\S+)/mi', $b, $m) ? $m[1] : '', 'body' => $b]; curl_close($c); return $r; };
try {
    foreach (['sell_one_door_on' => '1', 'offline_queue_on' => '1', 'sell_first_home' => '1'] as $k => $v) { Settings::set($k, $v, 'bool'); } Settings::flush(); unset($_SESSION['shg_old_desk_app']);
    foreach (['agent', 'counter', 'superadmin', 'manager'] as $r) { check("$r starts on the POS", Auth::homeUrl(['role' => $r]) === '/pos/index.html', Auth::homeUrl(['role' => $r])); }
    check('a scanner does not', !str_contains(Auth::homeUrl(['role' => 'scanner']), '/pos/'));
    Settings::set('offline_queue_on', '0', 'bool'); Settings::flush(); check('the POS switched off: the old page, for everybody', Auth::homeUrl(['role' => 'agent']) === '/admin/smartbook.php' && RoleMenu::url('quick-ticket.php') === '/admin/smartbook.php'); Settings::set('offline_queue_on', '1', 'bool'); Settings::flush();
    for ($i = 0; $i < 40 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(150000); }
    foreach (['superadmin', 'agent', 'counter'] as $r) {
        $id = (int) Database::scalar("SELECT id FROM admins WHERE role = :r AND is_active = 1 ORDER BY id LIMIT 1", ['r' => $r], 0); if ($id === 0) { echo "  --    no $r in this copy\n"; continue; }
        $go($r, "/__as?id=$id"); $l = $go($r, '/admin/login.php'); check("$r signed in: the login page leads to the POS", str_contains($l['to'], 'pos/index.html'), [$l['code'], $l['to']]);
        $q = $go($r, '/admin/quick-ticket.php'); check("$r: the quick ticket address too", $q['to'] === '/pos/index.html', $q['to']); $n = $go($r, '/admin/new-booking.php'); check("$r: \"new booking\" too", str_contains($n['to'], 'pos/index.html'), $n['to']);
        $o = $go($r, '/admin/smartbook.php'); check("$r: the old page still opens", $o['code'] === 200, [$o['code'], $o['to']]);
        $c = $go($r, '/admin/new-booking.php?cphone=9812345678&cname=Ram'); check("$r: a customer filled in goes to the old page, not lost", str_contains($c['to'], 'smartbook.php?cphone='), $c['to']);
        $h = $go($r, '/admin/home.php'); check("$r: home has the POS and the old page apart", str_contains($h['body'], '/pos/index.html') && str_contains($h['body'], 'पुरानो ticket पाना'), $h['code']);
    }
    $go('superadmin', '/admin/login.php?app=1'); $w = $go('superadmin', '/admin/quick-ticket.php'); check('a Windows app not updated yet keeps the old page in its Portal tab', $w['to'] === '/admin/smartbook.php', $w['to']);
    $go('superadmin', '/admin/login.php?app=2'); check('the new one opens the POS', $go('superadmin', '/admin/quick-ticket.php')['to'] === '/pos/index.html');
} catch (Throwable $e) { check('no crash', false, $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine()); }
finally { proc_terminate($srv); foreach ($jars as $j) { @unlink($j); } }
echo "$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
