<?php
/** qr1-desk-qr-test.php (1 Jan 2027) - the bank's own QR at the counter: no ticket without the bank's "paid", one ticket per payment, no money lost; and an agent's own counter on the paper. Test databases only, pretend bank, starts its own server. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (stripos(DB_NAME, 'test') === false) { exit("Refusing: not a test database.\n"); }
foreach (['quickticket', 'deskpin', 'agentwallet', 'deskqr', 'slip80', 'soldvia', 'counterdesk'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
require_once __DIR__ . '/pg-fakebank-lib.php';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ok    ' : '  FAIL  ') . $n . ($ok || $x === '' ? '' : ' - ' . mb_substr(is_string($x) ? $x : (string) json_encode($x, 256 | 64), 0, 420)) . "\n"; }
final class Br { public string $jar; private string $tok = ''; public function __construct(private string $h) { $this->jar = (string) tempnam(sys_get_temp_dir(), 'qr1'); }
    public function get(string $p): array { return $this->go($p, null); } public function fresh(): void { $this->tok = ''; }
    public function post(string $p, array $b): array { if ($this->tok === '') { $this->tok = (string) ($this->go('/api/csrf.php', null)['data']['csrf'] ?? ''); } return $this->go($p, $b); }
    private function go(string $p, ?array $b): array { $c = curl_init($this->h . $p); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_TIMEOUT => 40]); if ($b !== null) { curl_setopt_array($c, [CURLOPT_POSTFIELDS => json_encode($b), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $this->tok]]); } $r = (string) curl_exec($c); $o = json_decode($r, true); $o = is_array($o) ? $o : ['raw' => $r]; $o['http'] = curl_getinfo($c, CURLINFO_RESPONSE_CODE); return $o; } }
$keep = []; $set = static function (string $k, string $v, string $t = 'string') use (&$keep): void { if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]); } Settings::set($k, $v, $t, 'payments', false); Settings::flush(); };
$why = FakeBank::install(dirname(__DIR__)); if ($why !== '') { exit("SKIP $why\n"); }
$clean = static function (): void {
    $ids = array_map('intval', array_column(Database::fetchAll("SELECT id FROM bookings WHERE contact_phone LIKE '%90000181__'"), 'id'));
    foreach ($ids as $i) { foreach (['pay_intents', 'notifications', 'message_logs', 'payment_events'] as $t) { try { Database::run("DELETE FROM $t WHERE booking_id = $i"); } catch (Throwable) {} } Database::run("DELETE FROM offline_requests WHERE booking_id = $i"); Database::run("DELETE FROM bookings WHERE id = $i"); }
    Database::run("UPDATE admins SET phone = NULL, is_active = 0, username = CONCAT('qr1-gone-', id) WHERE phone LIKE '%910004819_' OR (full_name IN ('Qr Company', 'Qr Agent', 'Qr Agent Two') AND username NOT LIKE 'qr1-gone-%')");
    Database::run("DELETE FROM pay_intents WHERE kind = 'desk_qr'"); Database::run("DELETE FROM kv_store WHERE kscope = 'desk_qr'"); Database::run("DELETE FROM seat_locks"); Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'pos%' OR bucket LIKE 'offline%' OR bucket LIKE '%unlock%' OR bucket LIKE 'easy%'"); Database::run("DELETE FROM notifications WHERE title LIKE '%SHL%'");
};
$A = Database::fetch("SELECT * FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1"); $prof = []; $desks = Database::fetchAll("SELECT id, name, phone FROM counter_locations WHERE code IN ('SRT', 'AMD', 'BRD')");
try {
    foreach (['SRT' => ['Surat', '+91 90000 18201'], 'AMD' => ['Ahmedabad — Paldi', '+91 90000 18202'], 'BRD' => ['Baroda (Vadodara)', '+91 90000 18203']] as $c => [$nm, $tel]) { Database::run('UPDATE counter_locations SET name = :n, phone = :p WHERE code = :c', ['n' => $nm, 'p' => $tel, 'c' => $c]); }
    $clean(); $set('payment_gateway', 'icici'); $set('icici_upi_qr_on', '1', 'bool'); $set('desk_bank_qr_on', '1', 'bool'); $set('offline_queue_on', '1', 'bool');
    foreach (['whatsapp_notify_customer', 'whatsapp_notify_admin', 'email_enabled'] as $k) { $set($k, '0', 'bool'); }
    DeskPin::set('AMD', '7392', (int) $A['id']); DeskPin::set('SRT', '8264', (int) $A['id']);
    $S = FakeBank::serve(dirname(__DIR__), 1)[0] ?? ''; if ($S === '') { exit('server did not start ' . FakeBank::serverLog()); }
    $b = new Br($S); $b->post('/api/pos-door.php', ['counter' => 'AMD', 'pin' => '7392']); $b->fresh(); $s = $b->get('/api/pos-setup.php')['data'] ?? [];
    check('the counter is told it has the bank\'s QR', ($s['bankQr'] ?? null) === true, $s['staff'] ?? $s);
    $n = new Br($S); check('not signed in: no QR', $n->post('/api/pos-qr.php', ['action' => 'make', 'amount' => '2200', 'name' => 'x', 'phone' => '9000018101'])['http'] === 401);

    for ($d = 30, $m = []; $d < 60; $d++) { $D = date('Y-m-d', strtotime("+$d days")); $m = $b->get("/api/pos-seats.php?date=$D&dir=toNepal&stops=1")['data'] ?? []; if (count(array_filter($m['seats'] ?? [], static fn($x) => $x['s'] === 'open')) > 12) { break; } }
    $sid = (int) $m['sid']; $fare = (float) $m['stops'][0]['fare']; $stop = $m['stops'][0]['name']; $open = array_keys(array_filter($m['seats'], static fn($x) => $x['s'] === 'open' && empty($x['w']))); 
    $units = []; foreach ($open as $x) { $units[$m['seats'][$x]['u']] ??= $x; } $beds = array_values($units);      // one berth a cabin: no gender rule in the way
    check('a bus with free berths', $sid > 0 && $fare > 0 && count($beds) > 6, [$sid, $fare, count($beds)]);
    $uu = static fn(): string => sprintf('%s-%s-4%s-8%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), substr(bin2hex(random_bytes(2)), 1), substr(bin2hex(random_bytes(2)), 1), bin2hex(random_bytes(6)));
    $sale = static fn(string $bed, string $ph, array $more = []): array => $more + ['uuid' => $uu(), 'name' => 'Qr Test', 'phone' => $ph, 'country' => 'IN', 'gender' => 'Male', 'seats' => 1, 'direction' => 'toNepal', 'date' => $D, 'boarding' => $stop, 'pay' => 'upi', 'cash' => $fare, 'part' => 0, 'desk' => 'AMD', 'disc' => 0, 'scheduleId' => $sid, 'seatNos' => [$bed], 'people' => [['name' => '', 'gender' => 'Male']], 'must' => 1, 'expect' => $fare, 'slip' => 1, 'share' => 1, 'agent' => '', 'note' => 't', 'takenAt' => date('c')];
    $sell = static fn(Br $w, array $i): array => $w->post('/api/offline-sync.php', ['items' => [$i]])['data']['results'][0] ?? ['none'];
    $make = static fn(Br $w, string $ph, string $bed = '', ?float $am = null): array => $w->post('/api/pos-qr.php', ['action' => 'make', 'amount' => number_format($am ?? $fare, 2, '.', ''), 'name' => 'Qr Test', 'phone' => $ph] + ($bed !== '' ? ['sid' => $sid, 'seatNos' => [$bed]] : []));
    $state = static function (Br $w, string $ref): string { Database::run('UPDATE pay_intents SET last_check_at = NULL WHERE ref = :r', ['r' => $ref]); return (string) ($w->post('/api/pos-qr.php', ['action' => 'state', 'ref' => $ref])['data']['state'] ?? 'none'); };
    $books = static fn(string $ph): int => (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE contact_phone LIKE :p AND status = 'confirmed'", ['p' => '%' . $ph], 0);

    echo "the whole way\n";
    $q = $make($b, '9000018101', $beds[0]); $ref = (string) ($q['data']['ref'] ?? '');
    check('a fresh QR of the bank, as a picture', preg_match('/^SHL[0-9A-Z]{8}$/', $ref) === 1 && str_starts_with((string) ($q['data']['qr'] ?? ''), 'data:image/png;base64,') && (float) $q['data']['amount'] === $fare, $q);
    $o = new Br($S); $o->post('/api/pos-door.php', ['counter' => 'SRT', 'pin' => '8264']); $o->fresh();
    $lk = (int) Database::scalar('SELECT MIN(TIMESTAMPDIFF(SECOND, NOW(), expires_at)) FROM seat_locks WHERE schedule_id = :s', ['s' => $sid], 0); $lf = (int) ($q['data']['left'] ?? 0);
    check('qh1: the QR can be paid for an hour and its berth is held at least as long', $lf > 3500 && $lf <= 3600 && $lk >= $lf, [$lf, $lk]);
    check('qh1: an hour of questions every 3 seconds is allowed, or money paid late is never seen', PayIntents::MAX_CHECKS * 3 > PayIntents::QR_SECONDS);
    check('meanwhile the berth is held: another counter cannot sell it', ($sell($o, $sale($beds[0], '9000018102', ['pay' => 'cash', 'desk' => 'SRT']))['status'] ?? '') === 'rejected' && $books('9000018102') === 0);
    check('another counter cannot look at or use this QR', $o->post('/api/pos-qr.php', ['action' => 'state', 'ref' => $ref])['http'] === 409);
    check('nobody has paid: open', $state($b, $ref) === 'open');
    $r = $sell($b, $sale($beds[0], '9000018101', ['bankRef' => $ref])); check('no ticket before the bank says paid', $r['status'] === 'rejected' && str_contains((string) $r['reason'], 'not confirmed') && $books('9000018101') === 0, $r);
    FakeBank::answer($ref, 'SUC', number_format($fare, 2, '.', '')); check('the bank says paid', $state($b, $ref) === 'paid');
    $r = $sell($o, $sale($beds[1], '9000018101', ['bankRef' => $ref, 'desk' => 'SRT'])); check('another counter cannot sell on this money', $r['status'] === 'rejected', $r);
    $r = $sell($b, $sale($beds[1], '9000018101', ['bankRef' => $ref, 'cash' => $fare - 100, 'part' => 1])); check('another amount: no ticket', $r['status'] === 'rejected' && $books('9000018101') === 0, $r);
    $r = $sell($b, $sale($beds[1], '9000018101', ['bankRef' => $ref, 'pay' => 'cash'])); check('a QR is never written down as cash', $r['status'] === 'rejected' && $books('9000018101') === 0, $r);
    Database::run("UPDATE pay_intents SET last_code = 'TAKEN', updated_at = NOW() WHERE ref = '$ref'"); $r = $sell($b, $sale($beds[1], '9000018101', ['bankRef' => $ref]));
    check('a sale is running on this money: a second one is refused and does not let it go', $r['status'] === 'rejected' && $books('9000018101') === 0 && PayIntents::byRef($ref)['last_code'] === 'TAKEN', $r); DeskQr::free($ref);
    $one = $sale($beds[0], '9000018101', ['bankRef' => $ref]); $r = $sell($b, $one); $bk = Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => (string) ($r['pnr'] ?? '')]);
    check('paid: the ticket is made and its paper comes with it', $r['status'] === 'ticketed' && str_contains((string) ($r['slip'] ?? ''), 'class="pnr"'), $r['reason'] ?? $r);
    check('the WhatsApp words, the link and the PDF come in the same answer', str_contains((string) ($r['share']['text'] ?? ''), (string) $r['pnr']) && str_contains((string) $r['share']['wa'], '9000018101') && str_starts_with((string) $r['share']['pdf'], '/'), $r['share'] ?? null);
    $p = Database::fetch('SELECT * FROM payments WHERE booking_id = :b ORDER BY id LIMIT 1', ['b' => (int) $bk['id']]); $i = PayIntents::byRef($ref);
    check('the payment carries the bank\'s own number', $p['status'] === 'verified' && str_starts_with((string) $p['utr_number'], 'ICICI-T') && $p['match_hint'] === 'icici_paid', $p);
    check('the QR belongs to that ticket', (int) $i['booking_id'] === (int) $bk['id'] && $i['state'] === 'paid', $i);
    $r2 = $sell($b, $one); check('the same sale sent again: the same ticket', $r2['pnr'] === $r['pnr'] && $books('9000018101') === 1, $r2);
    $r = $sell($b, $sale($beds[1], '9000018101', ['bankRef' => $ref])); check('one payment, one ticket', $r['status'] === 'rejected' && $books('9000018101') === 1, $r);

    echo "money never lost\n";
    $ref = (string) $make($b, '9000018103')['data']['ref']; FakeBank::answer($ref, 'SUC', number_format($fare, 2, '.', '')); $state($b, $ref);
    $r = $sell($b, $sale($beds[0], '9000018103', ['bankRef' => $ref])); check('paid, but the berth is sold: no ticket', $r['status'] === 'rejected' && $books('9000018103') === 0, $r);
    $q = $make($b, '9000018103', $beds[2]); check('the next try finds the money, no second QR', ($q['data']['ref'] ?? '') === $ref && $q['data']['state'] === 'paid', $q);
    check('another passenger never gets it', ($make($b, '9000018104')['data']['ref'] ?? '') !== $ref);
    $r = $sell($b, $sale($beds[2], '9000018103', ['bankRef' => $ref])); check('...and the other berth is sold on it', $r['status'] === 'ticketed', $r);

    $ref = (string) $make($b, '9000018105')['data']['ref']; $r = $sell($b, $sale($beds[3], '9000018105', ['bankRef' => $ref, 'bankSoft' => 1])); $id5 = (int) Database::scalar('SELECT id FROM bookings WHERE pnr = :p', ['p' => $r['pnr'] ?? ''], 0);
    check('the clerk saw the money themself: a ticket as before, no bank number', $r['status'] === 'ticketed' && (string) Database::scalar('SELECT COALESCE(utr_number, \'\') FROM payments WHERE booking_id = :b', ['b' => $id5]) === '', $r);
    FakeBank::answer($ref, 'SUC', number_format($fare, 2, '.', '')); Database::run("UPDATE pay_intents SET created_at = NOW() - INTERVAL 5 MINUTE WHERE ref = '$ref'"); DeskQr::sweep(); Database::run("UPDATE pay_intents SET updated_at = NOW() - INTERVAL 3 MINUTE WHERE ref = '$ref'"); DeskQr::sweep();
    check('later the bank says it too: joined to that ticket by itself', (int) PayIntents::byRef($ref)['booking_id'] === $id5, PayIntents::byRef($ref));

    $ref = (string) $make($b, '9000018106')['data']['ref']; FakeBank::answer($ref, 'SUC', number_format($fare, 2, '.', '')); Database::run("UPDATE pay_intents SET created_at = NOW() - INTERVAL 5 MINUTE WHERE ref = '$ref'"); DeskQr::sweep();
    check('the app was closed while the passenger paid: the cron finds it', PayIntents::byRef($ref)['state'] === 'paid');
    Database::run("UPDATE pay_intents SET updated_at = NOW() - INTERVAL 11 MINUTE WHERE ref = '$ref'"); DeskQr::sweep(); DeskQr::sweep();
    check('ten minutes and no ticket: the office is told, once', (int) Database::scalar("SELECT COUNT(*) FROM notifications WHERE title LIKE '%$ref%'") === 1);
    $ref = (string) $make($b, '9000018107')['data']['ref']; FakeBank::answer($ref, 'SUC', '1.00'); check('another amount at the bank: held, not paid', $state($b, $ref) === 'held' && ($sell($b, $sale($beds[4], '9000018107', ['bankRef' => $ref]))['status'] ?? '') === 'rejected');
    $ref = (string) $make($b, '9000018108')['data']['ref']; FakeBank::answer($ref, 'REJ'); check('declined: said so', $state($b, $ref) === 'failed');
    $ref = (string) $make($b, '9000018109')['data']['ref']; FakeBank::answer($ref, 'SUC', number_format($fare, 2, '.', '')); icici_apply_result(FakeBank::sign(['merchantId' => FakeBank::MERCHANT, 'merchantTxnNo' => $ref, 'responseCode' => '0000', 'amount' => '1']), 'ADVICE'); check("the bank's own notice closes it too", PayIntents::byRef($ref)['state'] === 'paid');
    $make($b, '9000018110', $beds[5]); $b->post('/api/pos-qr.php', ['action' => 'drop', 'sid' => $sid, 'seatNos' => [$beds[5]]]); check('the QR closed without a sale: the berth is free again', Seats::lockedSeats($sid) === [], Seats::lockedSeats($sid));
    $set('payment_gateway', ''); check('the bank off: no QR at the counter', ($b->get('/api/pos-setup.php')['data']['bankQr'] ?? null) === false && $make($b, '9000018111')['http'] === 409); $set('payment_gateway', 'icici');

    echo "an agent's own counter\n";
    AgentWallet::createAgent('Qr Company', '9100048190', 'org', '', '', 1); $ag = AgentWallet::createAgent('Qr Agent', '9100048191', 'person', '', '', 1); $ag2 = AgentWallet::createAgent('Qr Agent Two', '9100048192', 'person', '', '', 1); $prof = [$ag, $ag2]; AgentWallet::resequenceAgentCodes(1);
    AgentWallet::saveProfile($ag, ['counter_code' => 'SRT', 'counter_name' => 'Surat']); AgentWallet::saveProfile($ag2, ['counter_code' => '', 'counter_name' => 'parvat gau, Surat']);
    $srt = CounterDesk::slipFacts('SRT'); $amd = CounterDesk::slipFacts('AMD');
    foreach ([[$ag, $beds[4], '9000018112', 'their counter'], [$ag2, $beds[6], '9000018113', 'the town in their profile']] as [$id, $bed, $ph, $t]) {
        $r = $sell($b, $sale($bed, $ph, ['pay' => 'cash', 'agent' => AgentWallet::agentCodeLabel($id)])); $h = (string) ($r['slip'] ?? ''); $bk = Database::fetch('SELECT counter_code FROM bookings WHERE pnr = :p', ['p' => (string) ($r['pnr'] ?? '')]);
        check("cut at Ahmedabad for an agent of Surat: the paper says Surat ($t)", $srt['phone'] !== '' && str_contains($h, $srt['phone']) && !str_contains($h, $amd['phone']), $r['reason'] ?? strip_tags($h));
        check('...and the sale stays in the Ahmedabad book', ($bk['counter_code'] ?? '') === 'AMD', $bk);
    }
    AgentWallet::saveProfile($ag2, ['counter_name' => 'Baitadi']); check('a place that is no counter of ours: nothing is guessed', CounterDesk::agentFacts($ag2) === null);
    AgentWallet::saveProfile($ag2, ['counter_name' => 'Nepalgunj']); check('a town with two counters: nothing is guessed', count(array_filter(CounterDesk::all(true), static fn($d) => str_starts_with((string) $d['name'], 'Nepalgunj'))) < 2 || CounterDesk::agentFacts($ag2) === null);
    AgentWallet::saveProfile($ag2, ['counter_name' => 'Vadodara']); check('Vadodara is the Baroda counter', CounterDesk::get('BRD') === null || (CounterDesk::agentFacts($ag2)['code'] ?? '') === 'BRD', CounterDesk::agentFacts($ag2));
} catch (Throwable $e) { check('no error', false, $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine()); }
finally {
    $clean(); foreach ($desks as $x) { Database::run('UPDATE counter_locations SET name = :n, phone = :p WHERE id = :i', ['n' => $x['name'], 'p' => $x['phone'], 'i' => $x['id']]); } foreach ($prof as $i) { try { Database::run('DELETE FROM admin_profiles WHERE admin_id = :i', ['i' => $i]); Database::run('UPDATE admins SET is_active = 0 WHERE id = :i', ['i' => $i]); } catch (Throwable) {} }
    foreach ($keep as $k => $row) { $row === null ? Database::delete('settings', 'skey = :k', ['k' => $k]) : Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]); }
}
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
