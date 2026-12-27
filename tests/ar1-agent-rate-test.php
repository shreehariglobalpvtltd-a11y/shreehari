<?php
/** ar1-agent-rate-test.php (28 Dec 2026) - an agent's own rate, a rate for one ticket, advance, cancel, another agent. Test databases only; needs --http=URL of a server on the same database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (stripos(DB_NAME, 'test') === false && !str_starts_with(DB_NAME, 'shari_bp') && !str_starts_with(DB_NAME, 'shari_pos')) { exit("Refusing: not a test database.\n"); }
foreach (['quickticket', 'deskpin', 'agentwallet', 'posact', 'ledgercheck'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ok    ' : '  FAIL  ') . $n . ($ok || $x === '' ? '' : ' - ' . mb_substr($x, 0, 420)) . "\n"; }
$H = ''; foreach ($argv as $a) { if (str_starts_with($a, '--http=')) { $H = substr($a, 7); } }
if ($H === '') { exit("needs --http=\n"); }
final class Br { public string $jar; private string $tok = ''; public function __construct(private string $h) { $this->jar = (string) tempnam(sys_get_temp_dir(), 'pe1'); }
    public function get(string $p): array { return $this->go($p, null); } public function fresh(): void { $this->tok = ''; }
    public function post(string $p, array $b): array { if ($this->tok === '') { $this->tok = (string) ($this->go('/api/csrf.php', null)['data']['csrf'] ?? ''); } return $this->go($p, $b); }
    private function go(string $p, ?array $b): array { $c = curl_init($this->h . $p); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_TIMEOUT => 25]); if ($b !== null) { curl_setopt_array($c, [CURLOPT_POSTFIELDS => json_encode($b), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $this->tok]]); } $r = (string) curl_exec($c); $o = json_decode($r, true); $o = is_array($o) ? $o : ['raw' => $r]; $o['http'] = curl_getinfo($c, CURLINFO_RESPONSE_CODE); return $o; } }
$A = Database::fetch("SELECT * FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1");
$_SESSION['shg_admin'] = ['id' => (int) $A['id'], 'username' => $A['username'], 'full_name' => $A['full_name'], 'role' => 'superadmin', 'permissions' => [], 'last_seen' => time()];
try {
    foreach ([['agent_commission_mode', 'flat_per_seat', 'string'], ['offline_queue_on', '1', 'bool'], ['advance_desk_on', '1', 'bool']] as $x) { Settings::set($x[0], $x[1], $x[2], 'agent'); }
    AgentWallet::createAgent('Ar Company', '9100048190', 'org', '', '', 1); $g = AgentWallet::createAgent('Ar Gita', '9100048191', 'person', '', '', 1); $h = AgentWallet::createAgent('Ar Hari', '9100048192', 'person', '', '', 1); AgentWallet::resequenceAgentCodes(1);
    $gc = AgentWallet::agentCodeLabel($g); DeskPin::set('AMD', '7392', 1); $D = date('Y-m-d', strtotime('+33 days')); $D = (int) substr($D, 8) % 2 ? $D : addDaysISO($D, 1);
    $of = new Br($H); $of->get('/__as?id=' . (int) $A['id']); $cl = new Br($H); $cl->post('/api/pos-door.php', ['counter' => 'AMD', 'pin' => '7392']); $cl->fresh();
    $led = static fn(string $pnr): float => (float) Database::scalar("SELECT COALESCE(SUM(l.amount), 0) FROM agent_ledger l JOIN bookings b ON b.id = l.booking_id WHERE b.pnr = :p AND l.account = 'commission'", ['p' => $pnr], 0);
    $n = 0; $sell = static function (Br $b, array $x) use ($D, &$n): array { $n++; $r = $b->post('/api/offline-sync.php', ['items' => [$x + ['uuid' => sprintf('%08x-0000-4000-8000-%012x', random_int(1, 0x7fffffff), $n), 'name' => 'Ar Pax ' . $n, 'phone' => '91000482' . str_pad((string) $n, 2, '0', STR_PAD_LEFT), 'country' => 'IN', 'gender' => 'Male', 'seats' => 2, 'direction' => 'toNepal', 'date' => $D, 'boarding' => 'Surat', 'pay' => 'cash', 'cash' => 4400, 'part' => 0, 'desk' => 'AMD', 'takenAt' => date('c')]]]); return $r['data']['results'][0] ?? $r; };

    check('a counter cannot see or set rates', $cl->get('/api/pos-agent-rate.php')['http'] === 403 && $cl->post('/api/pos-agent-rate.php', ['id' => $g, 'rate' => '900'])['http'] === 403);
    check('nobody signed in: refused', (new Br($H))->get('/api/pos-agent-rate.php')['http'] === 403);
    $old = $sell($of, ['agent' => $gc]); check('before: 2 x 200', $led((string) $old['pnr']) === 400.0, json_encode($old, 256));
    $r = $of->post('/api/pos-agent-rate.php', ['id' => $g, 'rate' => '325']); $row = array_column($r['data']['agents'] ?? [], null, 'id')[$g] ?? [];
    check('the admin sets 325; it is said back', ($row['rate'] ?? 0) == 325 && ($row['own'] ?? false) === true, json_encode($r, 256));
    check('too much, or not a number, is refused', $of->post('/api/pos-agent-rate.php', ['id' => $g, 'rate' => '1500'])['http'] === 422 && $of->post('/api/pos-agent-rate.php', ['id' => $g, 'rate' => '-5'])['http'] === 422 && $of->post('/api/pos-agent-rate.php', ['id' => 1, 'rate' => '300'])['http'] === 404);
    $t2 = $sell($of, ['agent' => $gc]); check('a new ticket earns 2 x 325, the old one is as it was', $led((string) $t2['pnr']) === 650.0 && $led((string) $old['pnr']) === 400.0);
    $t3 = $sell($of, ['agent' => $gc, 'agentRate' => 380]); check('agreed for one ticket: 2 x 380', $led((string) $t3['pnr']) === 760.0, json_encode([$t3, $led((string) ($t3['pnr'] ?? ''))], 256));
    $t4 = $sell($of, ['agent' => $gc]); check('...and only for that one', $led((string) $t4['pnr']) === 650.0);
    $t5 = $sell($cl, ['agent' => $gc, 'agentRate' => 999]); check("a rate sent by a counter is not read", $led((string) $t5['pnr']) === 650.0, (string) $led((string) $t5['pnr']));
    $t6 = $sell($of, ['agent' => $gc, 'agentRate' => 0]); check('0 is a rate too', $led((string) $t6['pnr']) === 0.0 && $t6['status'] === 'ticketed');
    $t7 = $sell($of, ['agent' => $gc, 'agentRate' => 5000]); check('an impossible rate falls back to their own', $led((string) $t7['pnr']) === 650.0);
    /* an advance earns with the balance, at the agreed rate */
    $t8 = $sell($of, ['agent' => $gc, 'agentRate' => 250, 'part' => 1, 'cash' => 1000]); $e0 = $led((string) $t8['pnr']);
    PosAct::pay(PosAct::booking($t8['pnr']), 'cash', '', $A); check('an advance: nothing yet, 2 x 250 when the balance is in', $e0 === 0.0 && $led((string) $t8['pnr']) === 500.0, json_encode([$e0, $led((string) $t8['pnr'])]));
    /* another agent: their own rate; back to the first: the agreed one */
    $b3 = BookingService::findByPnr((string) $t3['pnr']); AgentWallet::reassignSeller($b3, $h, 1); check('moved to another agent: that agent earns their own', $led((string) $t3['pnr']) === 400.0, (string) $led((string) $t3['pnr']));
    AgentWallet::reassignSeller(BookingService::findByPnr((string) $t3['pnr']), $g, 1); check('...and back', $led((string) $t3['pnr']) === 760.0);
    BookingService::cancel((string) $t3['pnr'], 'TEST', false, 'test'); check('cancelled: the whole commission goes back', $led((string) $t3['pnr']) === 0.0, (string) $led((string) $t3['pnr']));
    $cash = (float) Database::scalar("SELECT SUM(total_amount) FROM bookings WHERE pnr IN (:a, :b)", ['a' => $t2['pnr'], 'b' => $t4['pnr']]); check('the passenger price never moves', $cash === 8800.0, (string) $cash);
    $r = $of->post('/api/pos-agent-rate.php', ['id' => $g, 'rate' => '']); $row = array_column($r['data']['agents'] ?? [], null, 'id')[$g] ?? []; check("empty: the company's rate again", ($row['rate'] ?? 0) == 200 && ($row['own'] ?? true) === false);
    check('every change is in the log', (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'agent.commission_override' AND entity_id = :g", ['g' => (string) $g]) === 2);
} catch (Throwable $e) {
    check('no error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
}
echo "$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
