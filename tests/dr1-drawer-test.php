<?php
/** dr1-drawer-test.php (31 Dec 2026) - api/pos-drawer.php: who may write, what is kept. Test databases only; needs --http=URL. The drawer itself: shari-desktop/test/drawer.mjs. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (stripos(DB_NAME, 'test') === false) { exit("Refusing: not a test database.\n"); }
require_once INCLUDE_PATH . '/deskpin.php';
$H = ''; foreach ($argv as $a) { if (str_starts_with($a, '--http=')) { $H = substr($a, 7); } } if ($H === '') { exit("needs --http=\n"); }
$pass = 0; $fail = 0; function check(string $n, bool $ok, string $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ok    ' : '  FAIL  ') . $n . ($ok ? '' : ' - ' . mb_substr($x, 0, 300)) . "\n"; }
$jar = (string) tempnam(sys_get_temp_dir(), 'dr1'); $go = static function (string $p, ?array $b = null, string $t = '') use ($H, &$jar): array { $c = curl_init($H . $p); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $t]]); if ($b !== null) { curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($b)); } $r = json_decode((string) curl_exec($c), true) ?: []; $r['http'] = curl_getinfo($c, CURLINFO_RESPONSE_CODE); unset($c); return $r; };
$tok = static fn(): string => (string) ($go('/api/csrf.php')['data']['csrf'] ?? '');
$ev = static fn(array $x = []): array => $x + ['id' => 'dr:' . sprintf('%s-%s-4%s-8%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), substr(bin2hex(random_bytes(2)), 1), substr(bin2hex(random_bytes(2)), 1), bin2hex(random_bytes(6))), 'at' => date('c'), 'why' => 'sale', 'reason' => '', 'no' => 'X1', 'pnr' => 'SHG-1', 'amt' => 2200, 'cur' => 'INR', 'cc' => 'SRT', 'op' => "a\nb", 'res' => 'open'];
Database::run("DELETE FROM rate_limits WHERE bucket IN ('pos_door','pos_door_ip','quick_unlock','easy_login_ip','easy_login_acct','pos_drawer')");
check('nobody signed in: refused', $go('/api/pos-drawer.php', ['events' => [$ev()]], $tok())['http'] === 403);
$by = (int) Database::scalar("SELECT id FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1"); DeskPin::set('AMD', '739164', $by);
$o = $go('/api/pos-door.php', ['counter' => 'AMD', 'pin' => '739164'], $tok()); check('the counter signs in', $o['http'] === 200, json_encode($o));
$e = $ev(); $r = $go('/api/pos-drawer.php', ['events' => [$e, $e]], $tok()); $row = Database::fetch("SELECT * FROM audit_logs WHERE entity_id = :i", ['i' => $e['id']]); $v = json_decode((string) ($row['new_value'] ?? ''), true) ?: [];
check('kept once though sent twice', $r['http'] === 200 && (int) Database::scalar('SELECT COUNT(*) FROM audit_logs WHERE entity_id = :i', ['i' => $e['id']]) === 1, json_encode($r));
check('a counter cannot write another counter\'s name', ($v['counter'] ?? '') === 'AMD', json_encode($v));
$m = $ev(['why' => 'manual', 'reason' => 'change', 'amt' => 0]); $go('/api/pos-drawer.php', ['events' => [$m]], $tok()); check('by hand: the reason is kept', Database::scalar('SELECT reason FROM audit_logs WHERE entity_id = :i', ['i' => $m['id']]) === 'change');
$old = $ev(['at' => '2030-01-01T00:00:00Z']); $go('/api/pos-drawer.php', ['events' => [$old]], $tok()); $w = json_decode((string) Database::scalar('SELECT new_value FROM audit_logs WHERE entity_id = :i', ['i' => $old['id']]), true) ?: []; check('a clock from the future is not believed', str_starts_with((string) ($w['at'] ?? ''), date('Y-m-d')), json_encode($w));
check('no key: refused', $go('/api/pos-drawer.php', ['events' => [$ev()]])['http'] >= 400);
$ag = Database::fetch("SELECT id FROM admins WHERE role = 'agent' AND is_active = 1 AND must_change_pw = 0 ORDER BY id LIMIT 1"); Database::update('admins', ['password_hash' => Security::hashPassword('Dr1-test-pass')], 'id = :i', ['i' => (int) $ag['id']]); require_once INCLUDE_PATH . '/agentwallet.php';
$jar = (string) tempnam(sys_get_temp_dir(), 'dr1'); $l = $go('/api/pos-door.php', ['id' => AgentWallet::agentCodeLabel((int) $ag['id']), 'password' => 'Dr1-test-pass'], $tok()); $x = $go('/api/pos-drawer.php', ['events' => [$ev()]], $tok());
check('an agent signs in but cannot write here', $l['http'] === 200 && $x['http'] === 403, json_encode([$l, $x]));
echo "$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
