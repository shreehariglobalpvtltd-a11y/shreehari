<?php
/** ag1-agent-me-test.php (2 Jan 2027) - an agent sees their own commission in the ticket app; nobody else may ask. Test databases only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
if (($argv[1] ?? '') === '--as') {      // the api as that person, in its own process
    $_SERVER += ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'ag1']; require_once dirname(__DIR__) . '/api/_init.php'; if (!str_contains(DB_NAME, 'test')) { exit; } if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
    $u = Database::fetch('SELECT id, username, full_name, role FROM admins WHERE id = :i', ['i' => (int) $argv[2]]); if ($u) { $_SESSION[ADMIN_SESSION_KEY] = $u + ['permissions' => [], 'last_seen' => time(), 'qk_ok' => true]; }
    require dirname(__DIR__) . '/api/pos-me.php'; exit;
}
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test')) { exit("Refusing to run: not a test database.\n"); }
require_once INCLUDE_PATH . '/agentwallet.php'; require_once INCLUDE_PATH . '/agentreport.php';
$pass = $fail = 0; function check(string $l, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . ($ok ? '' : ' - ' . json_encode($x, 256)) . "\n"; }
$as = static fn(int $id): ?array => json_decode((string) preg_replace('/^[^{]*/', '', (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --as ' . $id)), true);
$id = static fn(string $r): int => (int) Database::scalar('SELECT id FROM admins WHERE role = :r AND is_active = 1 ORDER BY id LIMIT 1', ['r' => $r], 0);
$a = $id('agent'); $note = 'ag1 test';
try {
    $b = $as($a); check('an agent gets their figures', ($b['ok'] ?? false) === true && isset($b['data']['today']['commission'], $b['data']['give']), $b);
    foreach ([700, -200] as $i => $v) { Database::insert('agent_ledger', ['agent_admin_id' => $a, 'booking_id' => null, 'account' => 'commission', 'entry_type' => $v > 0 ? 'commission' : 'commission_void', 'amount' => $v, 'note' => $note, 'ref' => "AG1-$i"]); }
    Database::insert('agent_ledger', ['agent_admin_id' => $a, 'booking_id' => null, 'account' => 'cash', 'entry_type' => 'cash_due', 'amount' => 9000, 'note' => $note, 'ref' => 'AG1-C']);
    $n = $as($a); $d = static fn(string $k): float => round($n['data'][$k]['commission'] - $b['data'][$k]['commission'], 2);
    check('₹700 earned, ₹200 taken back: ₹500 more today and this month', $d('today') === 500.0 && $d('month') === 500.0, [$b['data'] ?? 0, $n['data'] ?? 0]);
    $net = static fn(array $x): float => $x['data']['give'] - $x['data']['get']; check('cash in hand less commission is what is left to hand over', round($net($n) - $net($b), 2) === 8500.0, [$net($b), $net($n)]);
    check('the same as the agent\'s own page', round(AgentReport::home($a)['today']['commission'], 2) === round($n['data']['today']['commission'], 2));
    $z = (int) Database::scalar("SELECT a.id FROM admins a WHERE a.role = 'agent' AND a.is_active = 1 AND NOT EXISTS (SELECT 1 FROM agent_ledger l WHERE l.agent_admin_id = a.id) LIMIT 1", [], 0); if ($z) { check('nothing earned is 0, never -0', !str_contains(json_encode($as($z)), ':-0'), $as($z)); }
    check('no sale, no fare, no company share in the answer', array_diff(array_keys($n['data']), ['code', 'rate', 'today', 'month', 'give', 'get', 'sure', 'stop']) === [] && !isset($n['data']['today']['sales']), array_keys($n['data']));
    foreach (['superadmin', 'counter'] as $r) { $x = $as($id($r)); check("$r: refused", ($x['ok'] ?? true) === false, $x); } check('nobody signed in: refused', ($as(0)['ok'] ?? true) === false);
} finally { Database::delete('agent_ledger', 'note = :n', ['n' => $note]); }
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
