<?php
/** ps1-pin-stay-test.php (31 Dec 2026) - a counter's PIN once: the device stays open after the session file is gone, no Sign out on its screen, the office can end it. Test databases only; needs --http=URL on the same database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (stripos(DB_NAME, 'test') === false) { exit("Refusing: not a test database.\n"); }
require_once INCLUDE_PATH . '/deskpin.php';
$H = ''; foreach ($argv as $a) { if (str_starts_with($a, '--http=')) { $H = substr($a, 7); } }
if ($H === '') { exit("needs --http=\n"); }
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ok    ' : '  FAIL  ') . $n . ($ok || $x === '' ? '' : ' - ' . mb_substr($x, 0, 300)) . "\n"; }
/** A browser with its own cookie list, so one cookie can be dropped. */
final class Br2 { public array $c = [];
    public function go(string $p, ?array $b = null, string $tok = ''): array { global $H; $set = [];
        $h = curl_init($H . $p); $k = []; foreach ($this->c as $n => $v) { $k[] = "$n=$v"; }
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIE => implode('; ', $k), CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0) Chrome/140',
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $tok],
            CURLOPT_HEADERFUNCTION => static function ($_, string $l) use (&$set): int { if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', $l, $m)) { $set[$m[1]] = $m[2]; } return strlen($l); }]);
        if ($b !== null) { curl_setopt($h, CURLOPT_POSTFIELDS, json_encode($b)); }
        $r = (string) curl_exec($h); $code = curl_getinfo($h, CURLINFO_RESPONSE_CODE); foreach ($set as $n => $v) { if ($v === '' || $v === 'deleted') { unset($this->c[$n]); } else { $this->c[$n] = $v; } }
        return ['http' => $code, 'raw' => $r, 'j' => json_decode($r, true)]; }
    public function pin(string $code, string $pin): array { return $this->go('/api/pos-door.php', ['counter' => $code, 'pin' => $pin], (string) ($this->go('/api/csrf.php')['j']['data']['csrf'] ?? '')); }
    public function desk(): string { return (string) ($this->go('/api/pos-setup.php')['j']['data']['desk']['code'] ?? '') . '/' . (string) ($this->go('/api/pos-setup.php')['j']['data']['staff']['role'] ?? ''); }
    public function dropSession(): void { foreach (array_keys($this->c) as $n) { if (!in_array($n, ['shg_rm', 'shg_dev'], true)) { unset($this->c[$n]); } } } }
Database::run("DELETE FROM rate_limits WHERE bucket IN ('pos_door','pos_door_ip','quick_unlock')");
$by = (int) Database::scalar("SELECT id FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1");
DeskPin::set('AMD', '739164', $by); $clerk = DeskPin::clerk('AMD');
$b = new Br2(); $o = $b->pin('AMD', '739164');
check('six digits open the counter', $o['http'] === 200 && $b->desk() === 'AMD/counter', $o['raw']);
check('the browser is remembered', isset($b->c['shg_rm'], $b->c['shg_dev']), json_encode(array_keys($b->c)));
$until = (string) Database::scalar('SELECT remember_until FROM admin_sessions WHERE admin_id = :a AND ended_at IS NULL ORDER BY id DESC LIMIT 1', ['a' => (int) $clerk['id']]);
echo "        remembered until $until\n";
$b->dropSession();
check('the session file gone: still open, no PIN asked', $b->desk() === 'AMD/counter');
/* two days asleep */
Database::run('UPDATE admin_sessions SET last_seen = NOW() - INTERVAL 2 DAY WHERE admin_id = :a AND ended_at IS NULL', ['a' => (int) $clerk['id']]);
$b->dropSession();
$two = $b->desk(); check('idle lock on (30 min): two days unused asks the PIN again', $two === '/', $two);
$b->dropSession(); $o = $b->pin('AMD', '739164'); check('...and the PIN opens it', $o['http'] === 200 && $b->desk() === 'AMD/counter', $o['raw']);
$ck = $b->go('/admin/bookings.php')['raw']; check('lock on: the page carries the idle timer', str_contains($ck, 'shg_last_act'));
Settings::set('staff_idle_lock_off_roles', '["counter","agent","scanner","superadmin"]', 'json', 'security'); Settings::flush();
Database::run('UPDATE admin_sessions SET last_seen = NOW() - INTERVAL 2 DAY WHERE admin_id = :a AND ended_at IS NULL', ['a' => (int) $clerk['id']]);
$b->dropSession(); $two = $b->desk(); check('counters let off the lock: two days unused, still open, no PIN', $two === 'AMD/counter', $two);
$pg = $b->go('/admin/bookings.php'); check('...and the page has no idle timer', $pg['http'] === 200 && !str_contains($pg['raw'], 'shg_last_act'));
check('counter and agent only: scanner, manager and superadmin keep the lock', array_map([AdminSessions::class, 'idleLockMin'], ['counter', 'agent', 'scanner', 'manager', 'superadmin']) === [0, 0, 30, 30, 30]);
 check('the office shell has no Sign out for a counter', $pg['http'] === 200 && !str_contains($pg['raw'], '/admin/logout.php"') , $pg['http'] . ' ' . substr_count($pg['raw'], 'logout.php'));
AdminSessions::endAll((int) $clerk['id'], $by, 'test'); 
sleep(32); $e1 = $b->desk(); $b->dropSession(); $e2 = $b->desk();
check('the office ends it: closed within half a minute, and it does not come back', $e1 === '/' && $e2 === '/', "$e1 $e2");
Database::delete('settings', "skey = 'staff_idle_lock_off_roles'", []); Settings::flush();
$_SESSION[ADMIN_SESSION_KEY] = ['id' => $by, 'role' => 'superadmin', 'rmf' => true, 'rm' => time() + 999]; check('the office keeps its Sign out', !AdminSessions::signOutHidden());
$_SESSION[ADMIN_SESSION_KEY] = ['id' => 1, 'role' => 'counter', 'rmf' => false, 'rm' => 0]; check('a counter that is not remembered keeps it too', !AdminSessions::signOutHidden());
echo "\n$pass ok, $fail failed\n"; exit($fail ? 1 : 0);
