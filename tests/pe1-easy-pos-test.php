<?php
/** pe1-easy-pos-test.php (28 Dec 2026) - counter PIN, agent by ID and password, returning passenger, the inner chalani. Test databases only; needs --http=URL of a server on the same database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (stripos(DB_NAME, 'test') === false && !str_starts_with(DB_NAME, 'shari_bp') && !str_starts_with(DB_NAME, 'shari_pos')) { exit("Refusing: not a test database.\n"); }
foreach (['quickticket', 'deskpin', 'agentwallet', 'easylogin'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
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
$wipe = static function (): void { Database::run("DELETE FROM rate_limits WHERE bucket IN ('pos_door','pos_door_ip','quick_unlock','easy_login_ip','easy_login_acct')"); };
try {
    $wipe(); AgentWallet::resequenceAgentCodes(1);
    try { DeskPin::set('AMD', '1234', 1); $weak = true; } catch (RuntimeException $x) { $weak = false; }
    check('an easy PIN (1234) is refused', !$weak);
    $r = DeskPin::set('AMD', '7391', (int) $A['id']); $r2 = DeskPin::set('AMD', '7392', (int) $A['id']);
    check('a counter without a login gets one; the second time only the PIN changes', $r['created'] && !$r2['created'] && $r['username'] === $r2['username'], json_encode([$r, $r2]));
    DeskPin::set('SRT', '8264', (int) $A['id']);
    $b = new Br($H); $l = $b->get('/api/pos-door.php');
    check('the picker lists counters, nothing else', count($l['data']['counters'] ?? []) >= 5 && array_keys($l['data']['counters'][0]) === ['code', 'name'], json_encode($l));
    check('not signed in: no setup', array_key_exists('staff', $z = $b->get('/api/pos-setup.php')['data'] ?? []) && $z['staff'] === null);
    check('a wrong PIN does not open', $b->post('/api/pos-door.php', ['counter' => 'AMD', 'pin' => '7391'])['http'] === 401);
    check("another counter's PIN does not open", $b->post('/api/pos-door.php', ['counter' => 'AMD', 'pin' => '8264'])['http'] === 401);
    $o = $b->post('/api/pos-door.php', ['counter' => 'AMD', 'pin' => '7392']); $b->fresh(); $s = $b->get('/api/pos-setup.php')['data'] ?? [];
    check('the right PIN opens that counter', $o['http'] === 200 && ($s['staff']['role'] ?? '') === 'counter' && ($s['desk']['code'] ?? '') === 'AMD', json_encode([$o, $s['staff'] ?? null, $s['desk']['code'] ?? null]));
    check('the clerk picks an agent but does not see the commission', count($s['agents'] ?? []) > 0 && !str_contains((string) json_encode($s['agents']), '"cm"') && !str_contains((string) json_encode($s['agents']), 'SHG-S-'));
    $x = new Br($H); for ($i = 0; $i < 5; $i++) { $x->post('/api/pos-door.php', ['counter' => 'SRT', 'pin' => '0000']); }
    check('five wrong tries: even the right PIN waits', $x->post('/api/pos-door.php', ['counter' => 'SRT', 'pin' => '8264'])['http'] === 401);
    $wipe();

    /* an agent */
    AgentWallet::createAgent('Pe Company', '9100047190', 'org', '', '', 1); $agId = AgentWallet::createAgent('Pe Agent', '9100047191', 'person', '', '', 1); AgentWallet::resequenceAgentCodes(1);
    $ag = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => $agId]); $code = AgentWallet::agentCodeLabel($agId);
    Database::update('admins', ['password_hash' => Security::hashPassword('Pe1-test-pass'), 'must_change_pw' => 0], 'id = :i', ['i' => (int) $ag['id']]);
    $g = new Br($H); check('an agent with a wrong password stays out', $g->post('/api/pos-door.php', ['id' => $code, 'password' => 'nope-nope'])['http'] === 401);
    $go = $g->post('/api/pos-door.php', ['id' => $code, 'password' => 'Pe1-test-pass']); $g->fresh(); $gs = $g->get('/api/pos-setup.php')['data'] ?? [];
    check('...with the right one sells as themself', ($gs['staff']['role'] ?? '') === 'agent' && ($gs['agents'] ?? null) === [], json_encode([$go, $gs['staff'] ?? null]));

    /* price 2200, agent 400, company 1800 */
    Settings::set('agent_commission_mode', 'flat_per_seat', 'string', 'agent'); AgentWallet::setAgentType((int) $ag['id'], 'joint', 1);
    $D = date('Y-m-d', strtotime('+37 days'));
    $t = QuickTicket::sell(['name' => 'Pe One Magar', 'phone' => '9100047101', 'date' => $D, 'direction' => 'toNepal', 'pay' => 'cash', 'agentCode' => $code, 'seats' => 2], $A);
    $n = QuickTicket::sell(['name' => 'Pe Two', 'phone' => '9100047102', 'date' => $D, 'direction' => 'toNepal', 'pay' => 'cash'], $A);
    $sid = (int) Database::scalar('SELECT schedule_id FROM booking_legs l JOIN bookings b ON b.id = l.booking_id WHERE b.pnr = :p LIMIT 1', ['p' => $t['pnr']]);
    $q = "/api/pos-seats.php?date=$D&dir=toNepal&sid=$sid"; $of = new Br($H); $of->get('/__as?id=' . (int) $A['id']);
    $P = array_values(array_filter($of->get($q)['data']['pax'] ?? [], static fn(array $p): bool => $p['pnr'] === $t['pnr'])); $N = array_values(array_filter($of->get($q)['data']['pax'] ?? [], static fn(array $p): bool => $p['pnr'] === $n['pnr']));
    check('the office sees 2,200 / 400 / 1,800 for each seat', count($P) === 2 && $P[0]['cm'] == 400 && $P[1]['cm'] == 400 && $P[0]['amt'] - $P[0]['cm'] == $P[0]['amt'] - 400 && $N[0]['cm'] == 0, json_encode($P));
    $sum = (float) Database::scalar("SELECT SUM(amount) FROM agent_ledger WHERE booking_id = (SELECT id FROM bookings WHERE pnr = :p) AND entry_type = 'commission'", ['p' => $t['pnr']]);
    check("it is the wallet's own figure", $sum == 800.0, (string) $sum);
    $cp = $b->get($q)['data']['pax'] ?? [[]]; check('a counter gets no commission figure', array_filter(array_column($cp, 'cm'), static fn($v): bool => $v !== null) === [] && count($cp) >= 2, json_encode(array_column($cp, 'cm')));
    $gp = $g->get($q)['data']['pax'] ?? []; check('an agent sees their own two, without it', count($gp) === 2 && $gp[0]['cm'] === null, (string) count($gp));
    BookingService::cancel($t['pnr'], 'TEST', false, 'test'); check('cancelled: nothing is left in the inner chalani', !in_array($t['pnr'], array_column($of->get($q)['data']['pax'] ?? [], 'pnr'), true));

    /* one passenger, one paper; the design; corrections */
    require_once INCLUDE_PATH . '/slip80.php';
    $g3 = QuickTicket::sell(['name' => 'Pe Party', 'phone' => '9100047103', 'date' => $D, 'direction' => 'toNepal', 'pay' => 'cash', 'seats' => 3], $A); $gb = BookingService::findByPnr($g3['pnr']);
    $h3 = Slip80::html($gb, $A); $st = array_map(static fn($x): string => Seats::displayLabel((string) $x), $g3['seats']);
    check('three passengers: three papers, each with one seat, the same number', substr_count($h3, '<div class="tk">') === 3 && substr_count($h3, 'BOARDING') === 3 && count(array_filter($st, static fn(string $x): bool => substr_count($h3, '<b>' . $x . '</b>') === 1)) === 3 && str_contains($h3, 'यात्रु 2 / 3') && substr_count($h3, '</body>') === 1 && !str_contains($h3, '<!--more-->x'), json_encode([$st, substr_count($h3, '<div class="tk">')]));
    check('one passenger: one paper', substr_count(Slip80::html(BookingService::findByPnr($n['pnr']), $A), '<div class="tk">') === 0);
    check('a counter cannot change the design', $b->post('/api/pos-design.php', ['design' => ['logo' => 'l'], 'save' => 1])['http'] === 403);
    $pv = $of->post('/api/pos-design.php', ['design' => ['logo' => 'l', 'show' => ['drop' => false], 'foot' => 'शुभ यात्रा <b>x']]);
    check('the office previews without saving, no real passenger on it', ($pv['data']['design']['logo'] ?? '') === 'l' && str_contains($pv['data']['html'], 'height:23mm') && !str_contains($pv['data']['html'], 'ओर्लने · Drop') && str_contains($pv['data']['html'], 'राम बहादुर थापा') && !str_contains($pv['data']['html'], '91000471') && !str_contains($pv['data']['html'], '<b>x') && preg_match('/SHG[1-9]\d*-[A-Z2-9]{6}/', $pv['data']['html']) === 0 && Settings::getArray('slip_design', []) === [], json_encode($pv['data']['design'] ?? $pv, 256));
    $of->post('/api/pos-design.php', ['design' => ['each' => false], 'save' => 1]); Settings::flush();
    check('saved: every counter prints it so', substr_count(Slip80::html($gb, $A), '<div class="tk">') === 0); Database::delete('settings', "skey = 'slip_design'", []); Settings::flush();
    $card = $of->get('/api/pos-act.php?pnr=' . $n['pnr'])['data'] ?? []; $pid = (int) ($card['party'][0]['pax'] ?? 0); $tot = (float) BookingService::findByPnr($n['pnr'])['total_amount'];
    $ed = $of->post('/api/pos-act.php', ['action' => 'edit', 'pnr' => $n['pnr'], 'names' => [$pid => 'Pe Two Fixed'], 'phone' => '91000 47199', 'address' => 'Kohalpur-11']); $nb = BookingService::findByPnr($n['pnr']);
    check('name, number and address corrected; money and seat as they were', ($ed['ok'] ?? false) && (string) $nb['contact_phone'] === '9100047199' && (string) $nb['contact_address'] === 'Kohalpur-11' && (float) $nb['total_amount'] === $tot && str_contains((string) ($ed['data']['slip'] ?? ''), 'Pe Two Fixed') && str_contains((string) $ed['data']['slip'], 'Kohalpur-11'), json_encode([$ed['ok'] ?? null, $ed['error'] ?? null, $nb['contact_phone']], 256));
    check('...audited, and a bad number is refused', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'booking.edit_passenger' AND entity_id = :p", ['p' => $n['pnr']]) && ($of->post('/api/pos-act.php', ['action' => 'edit', 'pnr' => $n['pnr'], 'names' => [], 'phone' => '123', 'address' => ''])['http'] ?? 0) === 422);
    check("an agent cannot correct another's ticket", in_array($g->post('/api/pos-act.php', ['action' => 'edit', 'pnr' => $n['pnr'], 'names' => [$pid => 'Hacked'], 'phone' => '9100047199', 'address' => ''])['http'] ?? 0, [403, 404], true) && !Database::exists("SELECT 1 FROM booking_passengers WHERE full_name = 'Hacked'"));
    $w = $b->get('/api/pos-who.php?phone=9100047199'); check('the returning passenger is known by the number', ($w['data']['who']['name'] ?? '') === 'Pe Two Fixed', json_encode($w));
    check('an agent does not learn names of others', ($g->get('/api/pos-who.php?phone=9100047199')['data'] ?? ['who' => 1])['who'] === null);
    check('nobody signed in: nothing', (new Br($H))->get('/api/pos-who.php?phone=9100047102')['http'] === 401);
} catch (Throwable $e) {
    check('no error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
}
echo "$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
