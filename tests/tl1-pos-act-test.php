<?php
/** tl1-pos-act-test.php (27 Dec 2026) - api/pos-act.php as the office, a counter and an agent, through a real web server (CSRF, sessions, uploads). Test databases only. */
declare(strict_types=1);
if (PHP_SAPI === 'cli-server') {
    /* the test's own web server (php -S 127.0.0.1:8873 this-file): the API file, and a sign-in door that exists only here */
    require_once dirname(__DIR__) . '/api/_init.php';
    if (!str_contains(DB_NAME, 'test') || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') { http_response_code(404); exit; }
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($path === '/tl1-login') {
        $u = Database::fetch("SELECT id, username, full_name, role FROM admins WHERE id = :i AND username LIKE 'tl1act\\_%'", ['i' => (int) ($_GET['as'] ?? 0)]);
        $_SESSION[ADMIN_SESSION_KEY] = $u !== null ? $u + ['permissions' => [], 'last_seen' => time(), 'qk_ok' => true] : null;
        echo json_encode(['cookie' => session_name() . '=' . session_id(), 'csrf' => Security::csrfToken()]);
        exit;
    }
    if (!in_array($path, ['/api/pos-act.php', '/api/pos-move.php'], true)) { http_response_code(404); exit; }
    chdir(dirname(__DIR__) . '/api');
    require dirname(__DIR__) . $path;
    exit;
}
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test')) { exit("Refusing to run: not a test database.\n"); }
foreach (['fare', 'seats', 'qr', 'pdf', 'ticket', 'booking', 'notify', 'quickticket', 'offlinequeue', 'ticketlink', 'posact'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }

/* two presses in the same moment: `--pay PNR ADMIN` runs one of them in its own process */
if (($argv[1] ?? '') === '--pay') {
    $u = Database::fetch('SELECT id, username, full_name, role FROM admins WHERE id = :i', ['i' => (int) $argv[3]]);
    $_SESSION[ADMIN_SESSION_KEY] = $u + ['permissions' => [], 'last_seen' => time()];
    EventBus::hold();   // as the API does: the messages are not part of the race
    while (microtime(true) < (float) $argv[4]) { usleep(2000); }
    try { $r = PosAct::pay(PosAct::booking($argv[2]), $argv[5] ?? 'cash', $argv[6] ?? '', $u); echo $r['already'] ? 'ALREADY' : 'TOOK'; if (getenv('TL1T')) { fwrite(STDERR, round(microtime(true) - (float) $argv[4], 1) . 's '); } } catch (Throwable $e) { echo 'ERR ' . $e->getMessage(); }
    exit;
}

$pass = 0; $fail = 0; $t0 = microtime(true);
function check(string $l, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . (!$ok && $x !== '' ? ' - ' . (is_string($x) ? $x : json_encode($x, 256 | 64)) : '') . "\n"; }
function u4(): string { $d = random_bytes(16); $d[6] = chr((ord($d[6]) & 0x0f) | 0x40); $d[8] = chr((ord($d[8]) & 0x3f) | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4)); }
const PH = '90000087';
$WEB = 'http://127.0.0.1:8873'; $S = [];
$http = static function (string $as, string $method, array $q, bool $csrf = true, string $file = 'pos-act') use (&$S, $WEB): array {
    $c = curl_init($WEB . '/api/' . $file . '.php' . ($method === 'GET' ? '?' . http_build_query($q) : ''));
    $h = isset($S[$as]) ? ['Cookie: ' . $S[$as]['cookie']] : [];
    if ($method === 'POST') {
        if ($csrf && isset($S[$as])) { $h[] = 'X-CSRF-Token: ' . $S[$as]['csrf']; }
        $form = array_filter($q, static fn($v): bool => $v instanceof CURLFile) !== [];
        if (!$form) { $h[] = 'Content-Type: application/json'; }
        curl_setopt($c, CURLOPT_POSTFIELDS, $form ? $q : json_encode($q));
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60]);
    $o = (string) curl_exec($c); $code = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE); curl_close($c);
    $j = json_decode($o, true);
    return ['http' => $code, 'ok' => $j['ok'] ?? null, 'd' => $j['data'] ?? [], 'm' => (string) ($j['message'] ?? $j['error'] ?? substr($o, 0, 300))];
};
$get = static fn(string $as, array $q): array => $http($as, 'GET', $q);
$post = static fn(string $as, array $q): array => $http($as, 'POST', $q);
$mv   = static fn(string $as, array $q): array => $http($as, 'POST', $q, true, 'pos-move');   // the board's own door
$one = static fn(string $sql, array $p = []): mixed => Database::scalar($sql, $p);
$row = static fn(string $pnr): array => BookingService::findByPnr($pnr) ?? [];

$made = $ids = []; $D = addDaysISO(todayISO(), 58); $D2 = addDaysISO(todayISO(), 1); $today = todayISO();
$keep = []; foreach (['advance_desk_on', 'agent_cancel_mode', 'ticket_edit_rules', 'passenger_docs_on', 'offline_queue_on'] as $k) { $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
$clean = static function () use (&$made, &$ids): void {
    foreach (Database::fetchAll("SELECT id, pnr FROM bookings WHERE contact_phone LIKE '%" . PH . "%'") as $b) {
        $i = ['b' => (int) $b['id']];
        foreach (['passenger_documents', 'payment_screenshots'] as $t) { foreach (Database::fetchAll("SELECT file_path FROM $t WHERE booking_id = :b", $i) as $f) { @unlink(UPLOAD_PATH . '/' . $f['file_path']); } Database::delete($t, 'booking_id = :b', $i); }
        try { Seats::releaseBooking($i['b']); } catch (Throwable $e) {}
        foreach (['agent_ledger', 'booking_collections', 'ticket_edit_audit', 'offline_requests'] as $t) { try { Database::delete($t, 'booking_id = :b', $i); } catch (Throwable $e) {} }
        Database::delete('audit_logs', "entity_type = 'booking' AND entity_id = :p", ['p' => $b['pnr']]); Database::query('DELETE FROM notifications WHERE booking_id = :b OR title LIKE :p OR body LIKE :q', ['b' => $i['b'], 'p' => '%' . $b['pnr'] . '%', 'q' => '%' . $b['pnr'] . '%']);
        foreach (['png', 'pdf'] as $x) { @unlink(TICKET_PATH . '/ticket_' . $b['pnr'] . '.' . $x); }
        Database::delete('bookings', 'id = :b', $i);
    }
    Database::query("DELETE FROM audit_logs WHERE actor_name LIKE 'tl1act\\_%'");
    foreach ($made as $u) { Database::delete('offline_requests', 'uuid = :u', ['u' => $u]); }
    foreach (Database::fetchAll("SELECT id FROM admins WHERE username LIKE 'tl1act\\_%'") as $a) { Database::delete('agent_ledger', 'agent_admin_id = :i', ['i' => (int) $a['id']]); Database::delete('admins', 'id = :i', ['i' => (int) $a['id']]); }
};
$rev0 = class_exists('BusLink') ? Settings::getArray(BusLink::REV_KEY, []) : [];
$srv = null; $log = tempnam(sys_get_temp_dir(), 'tl1'); $slots = [];
try {
    $clean(); EventBus::hold();   // the test sales tell nobody; the server's own answers do what they do
    foreach (['boss' => 'superadmin', 'desk' => 'counter', 'ag' => 'agent', 'ag2' => 'agent'] as $k => $role) {
        $ids[$k] = (int) Database::insert('admins', ['username' => 'tl1act_' . $k, 'password_hash' => password_hash(bin2hex(random_bytes(9)), PASSWORD_BCRYPT), 'full_name' => 'TL1 ' . $k, 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0]);
    }
    $A = static fn(string $k): array => Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => $ids[$k]]);
    Settings::set('advance_desk_on', '1', 'bool'); Settings::set('agent_cancel_mode', 'direct'); Settings::set('ticket_edit_rules', [], 'json'); Settings::set('passenger_docs_on', '1', 'bool'); Settings::flush();

    $srv = proc_open([PHP_BINARY, ...(class_exists('finfo') ? [] : ['-d', 'extension=fileinfo']), '-S', '127.0.0.1:8873', __FILE__], [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pp, dirname(__DIR__), null, ['bypass_shell' => true]);
    for ($i = 0; $i < 60; $i++) { $f = @fsockopen('127.0.0.1', 8873, $e1, $e2, 0.3); if ($f) { fclose($f); break; } usleep(100000); }
    foreach (array_keys($ids) as $k) { $S[$k] = json_decode((string) @file_get_contents($WEB . '/tl1-login?as=' . $ids[$k]), true); }
    check('the test server is up and four people are signed in', count(array_filter(array_column($S, 'csrf'))) === 4, (string) @file_get_contents($log));

    $R = array_values(array_filter(QuickTicket::routes(), static fn(array $r): bool => $r['direction'] === 'toNepal'))[0]; $rid = (int) $R['id'];
    $sid = (int) Seats::schedule($rid, $D)['id'];
    /* extra buses: tomorrow's for the refund slab, today's for the gate, so nobody else's daily bus is touched */
    $slot = static function (string $day, string $time) use ($rid, &$slots): int {
        return $slots[] = (int) Database::insert('schedules', ['route_id' => $rid, 'travel_date' => $day, 'slot' => 87, 'status' => 'scheduled', 'total_seats' => 72, 'dep_time_override' => $time, 'bus_id' => Database::scalar('SELECT bus_id FROM routes WHERE id = :r', ['r' => $rid])]);
    };
    $n = 10;
    $sell = static function (string $who, int $s, string $day, array $seats, float $part = 0, array $sex = []) use (&$n, &$made, $A): string {
        $u = u4(); $made[] = $u; $n++;
        $r = OfflineQueue::sync(['uuid' => $u, 'name' => 'TL ONE', 'phone' => PH . $n, 'country' => 'IN', 'gender' => $sex[0] ?? 'Male', 'seats' => count($seats), 'direction' => 'toNepal', 'date' => $day, 'boarding' => 'Surat', 'pay' => 'cash', 'takenAt' => date('c'), 'must' => 1, 'scheduleId' => $s, 'seatNos' => $seats,
            'people' => array_map(static fn(int $i): array => ['name' => 'TL P' . ($i + 1), 'gender' => $sex[$i] ?? 'Male'], array_keys($seats)), 'cash' => $part ?: 0, 'part' => $part > 0 ? 1 : 0], $A($who));
        if ($r['status'] !== 'ticketed') { throw new RuntimeException('no test ticket: ' . json_encode($r, 256)); }
        return (string) $r['pnr'];
    };

    echo "-- the door and the card\n";
    $p1 = $sell('desk', $sid, $D, ['L15'], 500); $pA = $sell('ag', $sid, $D, ['L21', 'L22'], 500); $pB = $sell('ag2', $sid, $D, ['L25']);
    $c = $get('desk', ['pnr' => $p1]); $d = $c['d']; $tot = (float) $row($p1)['total_amount'];
    check('the card: who, stored seat, printed seat, money, share, rights', $c['ok'] === true && $d['party'][0]['seat'] === 'L15' && $d['party'][0]['label'] === Seats::displayLabel('L15') && $d['money']['total'] == $tot && $d['money']['paid'] == 500 && $d['money']['due'] == $tot - 500 && $d['money']['cur'] === 'INR'
        && str_starts_with($d['share']['wa'], 'https://wa.me/') && str_contains($d['share']['text'], $d['share']['url']) && $d['can']['pay'] && $d['can']['move'] && $d['can']['cancel'] && $d['can']['note'] && $d['can']['photo'] && !$d['can']['board'], $c);
    check('nobody signed in: refused', $get('x', ['pnr' => $p1])['http'] === 401);
    check('a ticket that is not there: not found', $get('desk', ['pnr' => 'SHG-2020-99999'])['http'] === 404);
    $g = $get('ag', ['pnr' => $pA])['d'];
    check('an agent on the own ticket: seat and cancel yes, money no, office notes hidden', $g !== [] && !$g['can']['pay'] && $g['can']['move'] && $g['can']['cancel'] && !$g['can']['note'] && !$g['can']['photo'] && $g['note'] === '', $g);
    $no = []; foreach ([['pay', ['mode' => 'cash']], ['move', ['sid' => $sid, 'from' => 'L25', 'to' => 'L30']], ['quote', []], ['cancel', ['reason' => 'test only']], ['note', ['text' => 'x y z']], ['photo', ['kind' => 'id']]] as [$a, $x]) { $r = $post('ag', ['action' => $a, 'pnr' => $pB] + $x); $no[$a] = $r['http']; }
    check('another agent\'s ticket is "not found" for every action', $get('ag', ['pnr' => $pB])['http'] === 404 && array_unique(array_values($no)) === [404], $no);
    $r = $http('desk', 'POST', ['action' => 'pay', 'pnr' => $p1, 'mode' => 'cash'], false);
    check('without the page\'s token nothing is done', $r['http'] === 419 && (float) $get('desk', ['pnr' => $p1])['d']['money']['due'] === $tot - 500, $r);

    echo "-- pay\n";
    $r = $post('ag', ['action' => 'pay', 'pnr' => $pA, 'mode' => 'cash']);
    check('an agent does not take the balance', $r['http'] === 403, $r);
    check('no such way to pay: refused', $post('desk', ['action' => 'pay', 'pnr' => $p1, 'mode' => 'agent'])['http'] === 422);
    $r = $post('desk', ['action' => 'pay', 'pnr' => $p1, 'mode' => 'cash', 'ref' => 'x', 'amount' => 1]);
    $pp1 = Database::fetchAll('SELECT * FROM payments WHERE booking_id = :b ORDER BY id', ['b' => $row($p1)['id']]);
    check('cash: the whole balance, the amount said, the office holds it, a fresh slip', $r['ok'] === true && $r['d']['amount'] == $tot - 500 && !$r['d']['already'] && str_contains($r['m'], indianNumber($tot - 500)) && $r['d']['card']['money']['due'] == 0 && str_contains((string) $pp1[1]['gateway_payload'], '"cod_holder":"office"') && (float) $pp1[1]['amount'] === $tot - 500
        && str_contains($r['d']['slip'], $p1), $r['m'] . json_encode($pp1));
    $k = json_encode([Database::fetchAll('SELECT id, amount, status, utr_number FROM payments WHERE booking_id = :b', ['b' => $row($p1)['id']]), $one('SELECT COUNT(*) FROM agent_ledger WHERE booking_id = :b', ['b' => $row($p1)['id']]), $one('SELECT amount FROM booking_collections WHERE booking_id = :b', ['b' => $row($p1)['id']])]);
    $r = $post('desk', ['action' => 'pay', 'pnr' => $p1, 'mode' => 'upi', 'ref' => '412345670001']);
    $k2 = json_encode([Database::fetchAll('SELECT id, amount, status, utr_number FROM payments WHERE booking_id = :b', ['b' => $row($p1)['id']]), $one('SELECT COUNT(*) FROM agent_ledger WHERE booking_id = :b', ['b' => $row($p1)['id']]), $one('SELECT amount FROM booking_collections WHERE booking_id = :b', ['b' => $row($p1)['id']])]);
    check('pressed again: ok, "already paid", not one figure changed', $r['ok'] === true && $r['d']['already'] === true && $r['d']['amount'] == 0 && $k === $k2, [$r['m'], $k, $k2]);
    $p2 = $sell('desk', $sid, $D, ['U20'], 500); $old = (int) $one('SELECT id FROM payments WHERE booking_id = :b', ['b' => $row($p2)['id']]);
    $r = $post('boss', ['action' => 'pay', 'pnr' => $p2, 'mode' => 'upi', 'ref' => " 4123<b>45670002 " . str_repeat('9', 60)]);
    $rw = Database::fetchAll('SELECT id, utr_number, gateway_payload FROM payments WHERE booking_id = :b ORDER BY id', ['b' => $row($p2)['id']]);
    $want = array_values(array_filter($rw, static fn(array $x): bool => (int) $x['id'] === $old))[0];
    check('UPI: company money, the cleaned number on the row just settled only', $r['ok'] === true && (string) $want['utr_number'] === '' && preg_match('/^4123b45670002 9+$/', (string) $rw[1]['utr_number']) === 1 && mb_strlen((string) $rw[1]['utr_number']) <= 40 && str_contains((string) $rw[1]['gateway_payload'], '"cod_holder":"online"'), [$r['m'], $rw]);
    $p3 = $sell('desk', $sid, $D, ['U21'], 500);
    $post('boss', ['action' => 'pay', 'pnr' => $sell('desk', $sid, $D, ['U22'], 500), 'mode' => 'bank', 'ref' => '512345678901']);
    $r = $post('boss', ['action' => 'pay', 'pnr' => $p3, 'mode' => 'esewa', 'ref' => '512345678901']); $r2 = $post('boss', ['action' => 'pay', 'pnr' => $p3, 'mode' => 'upi', 'ref' => 'ICICI-123456']);
    check('a UTR of another ticket, or the bank\'s own kind, takes no money', $r['http'] === 422 && $r2['http'] === 422 && $get('desk', ['pnr' => $p3])['d']['money']['due'] > 0, [$r['m'], $r2['m']]);
    $r = $post('desk', ['action' => 'pay', 'pnr' => $pA, 'mode' => 'cash']); $bA = (int) $row($pA)['id'];
    check('an agent\'s ticket paid at the counter: the agent does not owe the balance', $r['ok'] === true && (float) $one("SELECT COALESCE(SUM(amount), 0) FROM agent_ledger WHERE booking_id = :b AND entry_type = 'cash_due'", ['b' => $bA]) <= 500.0, [$r['m'], Database::fetchAll('SELECT entry_type, amount FROM agent_ledger WHERE booking_id = :b', ['b' => $bA])]);
    /* two counters in the same instant (no proc_open there: a Windows CLI waits 12 s for the Nepali shaper's child) */
    $at = (string) (microtime(true) + 1.6); $ps = [];
    foreach (['boss', 'desk'] as $w) { $ps[] = [proc_open([PHP_BINARY, '-d', 'disable_functions=proc_open', __FILE__, '--pay', $p3, (string) $ids[$w], $at], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pi, null, null, ['bypass_shell' => true]), $pi]; }
    $o = []; foreach ($ps as [$pr, $pi]) { $o[] = trim((string) stream_get_contents($pi[1])); if (getenv('TL1T')) { echo '    ', stream_get_contents($pi[2]), "\n"; } proc_close($pr); } sort($o);
    check('two counters at the same moment: one takes it, one is told', $o === ['ALREADY', 'TOOK'] && (float) $one("SELECT SUM(amount) FROM payments WHERE booking_id = :b AND status = 'verified'", ['b' => $row($p3)['id']]) === (float) $row($p3)['total_amount'], $o);
    /* the office settles the balance on another page after this press has read it: hold the booking's row, let the press run into it, settle, let go */
    $pr = $sell('desk', $sid, $D, ['U34'], 500); $bR = (int) $row($pr)['id']; $wait = 0; Database::pdo()->beginTransaction(); Database::fetchForUpdate('SELECT id FROM bookings WHERE id = :i', ['i' => $bR]);
    $ps = proc_open([PHP_BINARY, '-d', 'disable_functions=proc_open', __FILE__, '--pay', $pr, (string) $ids['desk'], '0', 'upi', '812345678901'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pi, null, null, ['bypass_shell' => true]);
    while ($wait < 40 && (int) $one("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT'") === 0) { usleep(250000); $wait++; }   // InnoDB keeps that table for 0.1 s after each look
    Database::update('payments', ['status' => 'verified', 'verified_by' => $ids['boss'], 'verified_at' => date('Y-m-d H:i:s'), 'admin_note' => 'Cash collected'], "booking_id = :b AND status = 'cod_pending'", ['b' => $bR]); Database::pdo()->commit();
    $o = trim((string) stream_get_contents($pi[1])); proc_close($ps); $x = Database::fetchAll('SELECT amount, status, utr_number, verified_by FROM payments WHERE booking_id = :b ORDER BY id', ['b' => $bR]);
    check('settled on another page in the same moment: "already", and its row does not get this press\'s UTR', $wait < 40 && $o === 'ALREADY' && count($x) === 2 && (string) $x[1]['utr_number'] === '' && (int) $x[1]['verified_by'] === $ids['boss'], [$wait, $o, $x]);
    OpsHub::markDue((int) $row($p1)['id'], $A('boss')); $c = $get('desk', ['pnr' => $p1])['d']; $r = $post('desk', ['action' => 'pay', 'pnr' => $p1, 'mode' => 'cash']);
    check('a ticket the office marked due again: due, and one press takes the mark back', $c['money']['due'] == $tot && $c['can']['pay'] && $r['ok'] === true && $r['d']['card']['money']['due'] == 0 && (int) $one('SELECT COUNT(*) FROM payments WHERE booking_id = :b', ['b' => $row($p1)['id']]) === 2, [$c['money'], $r['m']]);

    $p4 = $sell('desk', $sid, $D, ['U33'], 500); OpsHub::markDue((int) $row($p4)['id'], $A('boss')); $c = $get('desk', ['pnr' => $p4])['d'];
    Database::update('payments', ['utr_number' => '712345678901'], "booking_id = :b AND status = 'cod_pending'", ['b' => $row($p4)['id']]); $r = $post('desk', ['action' => 'pay', 'pnr' => $p4, 'mode' => 'cash']); $due4 = $get('desk', ['pnr' => $p4])['d']['money']['due'];
    check('marked due: an advance that is in is not asked again', $c['money']['due'] == $c['money']['total'] - 500 && $c['money']['paid'] == 500, $c['money']);
    check('the passenger says the balance went online: cash is not taken on top of it', $r['http'] === 409 && $due4 == $c['money']['due'], $r);

    /* a website booking nobody has paid, settled at the counter */
    $web = static function (string $seat) use (&$n, $rid, $D, $sid): string {
        $n++; $_SESSION = [];
        return (string) BookingService::create(['routeId' => $rid, 'travelDate' => $D, 'seats' => [$seat], 'bookingMode' => 'sharing', 'passengers' => [['name' => 'TL WEB', 'age' => 30, 'gender' => 'Male']], 'contact' => ['phone' => PH . $n], 'paymentMethod' => 'upi', 'isCod' => false, 'boarding' => (string) (Boarding::stopsFor($rid)[0]['name'] ?? ''), 'referralCode' => ''])['pnr'];
    };
    $w1 = $web('U25'); $wp = static fn(string $p): array => Database::fetch('SELECT method, mode, utr_number, status FROM payments WHERE booking_id = :b', ['b' => $row($p)['id']]); $x = $wp($w1); $r = $post('desk', ['action' => 'pay', 'pnr' => $w1, 'mode' => 'cash']);
    check('an unpaid website booking: the payment-risk check is not skipped, its row stays as it was', $r['http'] === 409 && str_contains($r['m'], 'Payments') && $wp($w1) === $x && $row($w1)['status'] === 'pending', [$r, $wp($w1)]);
    $r = $post('desk', ['action' => 'pay', 'pnr' => $w1, 'mode' => 'upi', 'ref' => substr(date('Y'), -1) . str_pad((string) (date('z') + 1), 3, '0', STR_PAD_LEFT) . '45678123']); $x = $wp($w1);
    check('with a real UPI number it is confirmed, the number on its row', $r['ok'] === true && $row($w1)['status'] === 'confirmed' && $x['status'] === 'verified' && $x['method'] === 'upi' && str_ends_with((string) $x['utr_number'], '45678123') && $r['d']['slip'] !== '', [$r['m'], $x]);
    $w2 = $web('U26'); Database::update('payments', ['utr_number' => '612345678901'], 'booking_id = :b', ['b' => $row($w2)['id']]); $r = $post('desk', ['action' => 'pay', 'pnr' => $w2, 'mode' => 'cash']); $w = Database::fetch('SELECT method, status FROM payments WHERE booking_id = :b', ['b' => $row($w2)['id']]);
    check('with an online proof waiting, cash is not taken twice', $r['ok'] === false && $w['method'] === 'upi' && $w['status'] === 'pending' && $row($w2)['status'] === 'pending', [$r['m'], $w]);

    echo "-- move\n";
    $r = $post('desk', ['action' => 'move', 'pnr' => $p1, 'sid' => $sid, 'from' => 'L15', 'to' => 'L25']);
    check('to a sold seat: refused in Nepali, nothing moved', $r['ok'] === false && preg_match('/\p{Devanagari}/u', $r['m']) === 1 && $one('SELECT seat_no FROM booking_seats WHERE booking_id = :b', ['b' => $row($p1)['id']]) === 'L15', $r);
    $r = $post('desk', ['action' => 'move', 'pnr' => $p1, 'sid' => $sid, 'from' => 'L25', 'to' => 'L31']); $r2 = $post('desk', ['action' => 'move', 'pnr' => $p1, 'sid' => $sid + 99999, 'from' => 'L15', 'to' => 'L31']);
    check('a seat or a bus that is not this ticket\'s: refused', $r['http'] === 422 && $r2['http'] === 422 && $one('SELECT seat_no FROM booking_seats WHERE booking_id = :b', ['b' => $row($pB)['id']]) === 'L25', [$r['m'], $r2['m']]);
    $r = $post('desk', ['action' => 'move', 'pnr' => $p1, 'sid' => $sid, 'from' => 'L15', 'to' => 'L31']);
    check('the counter moves it: seat, passenger, slip, audit', $r['ok'] === true && $one('SELECT seat_no FROM booking_seats WHERE booking_id = :b', ['b' => $row($p1)['id']]) === 'L31' && $one('SELECT seat_no FROM booking_passengers WHERE booking_id = :b', ['b' => $row($p1)['id']]) === 'L31' && str_contains($r['d']['slip'], Seats::displayLabel('L31')) && Database::exists("SELECT 1 FROM audit_logs WHERE action = 'booking.seat_change' AND entity_id = :p", ['p' => $p1]), $r['m']);
    $r = $post('desk', ['action' => 'move', 'pnr' => $p1, 'sid' => $sid, 'from' => 'L15', 'to' => 'L31']); check('the same press again: already there', $r['ok'] === true && $r['d']['already'] === true, $r['m']);
    $r = $post('ag', ['action' => 'move', 'pnr' => $pA, 'sid' => $sid, 'from' => 'L22', 'to' => 'L33']); $r2 = $post('boss', ['action' => 'move', 'pnr' => $pA, 'sid' => $sid, 'from' => 'L33', 'to' => 'L22']);
    check('an agent on the own ticket, and the office', $r['ok'] === true && $r2['ok'] === true, [$r['m'], $r2['m']]);
    Settings::set('ticket_edit_rules', ['agent' => ['seat' => false], 'counter' => ['remark' => false]], 'json');
    $r = $post('ag', ['action' => 'move', 'pnr' => $pA, 'sid' => $sid, 'from' => 'L22', 'to' => 'L33']); $r2 = $post('desk', ['action' => 'note', 'pnr' => $p1, 'text' => 'not allowed']);
    check('the owner\'s field rules hold here too', $r['http'] === 403 && $r2['http'] === 403 && !$get('ag', ['pnr' => $pA])['d']['can']['move'], [$r, $r2]);
    Settings::set('ticket_edit_rules', [], 'json');
    $r = $mv('desk', ['pnr' => $p1, 'sid' => $sid, 'from' => 'L31', 'to' => 'L15']); $r2 = $mv('desk', ['pnr' => $p1, 'sid' => $sid, 'from' => 'L31', 'to' => 'L15']); $r3 = $mv('desk', ['pnr' => $p1, 'sid' => $sid, 'from' => 'L15', 'to' => 'L25']);
    check('the board\'s door is the same move: the new paper comes with it, a lost answer asked again is "already", with the paper too', $r['ok'] === true && !$r['d']['already'] && $r['d']['seat'] === Seats::displayLabel('L15') && str_contains($r['d']['slip'], 'class="pnr"') && str_contains($r['d']['slip'], Seats::displayLabel('L15')) && $r2['ok'] === true && $r2['d']['already'] === true && str_contains($r2['d']['slip'], 'class="pnr"'), [$r['m'], $r2['m']]);
    check('a sold berth is refused there too, in Nepali, by the name printed on it', $r3['http'] === 422 && preg_match('/\p{Devanagari}/u', $r3['m']) === 1 && !str_contains($r3['m'], 'L25') && $mv('ag', ['pnr' => $p1, 'sid' => $sid, 'from' => 'L15', 'to' => 'L31'])['http'] === 404 && $http('desk', 'POST', ['pnr' => $p1, 'sid' => $sid, 'from' => 'L15', 'to' => 'L31'], false, 'pos-move')['http'] === 419, $r3);
    /* an old two-way ticket: the same berth on both buses */
    $p7 = $sell('desk', $sid, $D, ['U27']); $b7 = (int) $row($p7)['id']; $s7 = $slot(addDaysISO($D, 6), '18:00:00');
    Database::run("INSERT INTO booking_legs (booking_id, schedule_id, leg_type, travel_date, boarding_stop, drop_stop, seat_count) SELECT booking_id, $s7, 'return', DATE_ADD(travel_date, INTERVAL 6 DAY), boarding_stop, drop_stop, 1 FROM booking_legs WHERE booking_id = :b", ['b' => $b7]); $l7 = (int) $one("SELECT id FROM booking_legs WHERE booking_id = :b AND leg_type = 'return'", ['b' => $b7]);
    Database::insert('booking_seats', ['schedule_id' => $s7, 'seat_no' => 'U27', 'booking_id' => $b7, 'leg_id' => $l7]); $x = json_encode(Database::fetchAll('SELECT seat_no, leg_id FROM booking_seats WHERE booking_id = :b ORDER BY id', ['b' => $b7]));
    $c = $get('boss', ['pnr' => $p7])['d']; $r = $mv('boss', ['pnr' => $p7, 'sid' => $s7, 'from' => 'U27', 'to' => 'U28']); $r2 = $post('boss', ['action' => 'move', 'pnr' => $p7, 'sid' => $sid, 'from' => 'U27', 'to' => 'U28']);
    check('the same berth both ways: no button, no move by either door, nothing changed', !$c['can']['move'] && $c['moveWhy'] !== '' && $r['http'] === 422 && $r2['http'] === 422 && $x === json_encode(Database::fetchAll('SELECT seat_no, leg_id FROM booking_seats WHERE booking_id = :b ORDER BY id', ['b' => $b7])), [$c['can'] ?? null, $r, $r2]);
    $pv = $sell('desk', $sid, $D, ['U29']); Database::update('bookings', ['booking_mode' => 'private'], 'id = :i', ['i' => $row($pv)['id']]);
    $r0 = $mv('boss', ['pnr' => $pv, 'sid' => $sid, 'from' => 'U29', 'to' => 'U30']); check('nor by the board\'s door', $r0['http'] === 422 && str_contains($r0['m'], 'क्याबिन'), $r0);
    $r = $post('boss', ['action' => 'move', 'pnr' => $pv, 'sid' => $sid, 'from' => 'U29', 'to' => 'U30']); $c = $get('boss', ['pnr' => $pv])['d'];
    check('a private cabin is not moved by a single berth: said plainly', $r['http'] === 422 && str_contains($r['m'], 'क्याबिन') && !$c['can']['move'] && $c['moveWhy'] !== '', $r);
    Database::update('bookings', ['booking_mode' => 'sharing'], 'id = :i', ['i' => $row($pv)['id']]);

    echo "-- quote and cancel\n";
    $snap = static fn(string $p): string => md5(json_encode([$row($p), Database::fetchAll('SELECT * FROM booking_seats WHERE booking_id = :b', ['b' => $row($p)['id']]), Database::fetchAll('SELECT * FROM payments WHERE booking_id = :b', ['b' => $row($p)['id']])]));
    $x = $snap($pA); $q = $post('ag', ['action' => 'quote', 'pnr' => $pA, 'seats' => ['L21']]); $q0 = $post('ag', ['action' => 'quote', 'pnr' => $pA]);
    check('a quote changes nothing', $q['ok'] === true && $q['d']['seats'] === ['L21'] && $q0['d']['whole'] === true && $x === $snap($pA), $q);
    foreach ([['L99'], ['L25'], 'L21', [['L21']], [21]] as $bad) { $r = $post('ag', ['action' => 'cancel', 'pnr' => $pA, 'seats' => $bad, 'reason' => 'test only']); if ($r['ok'] !== false) { check('bad seats ' . json_encode($bad), false, $r); } }
    $r = $post('ag', ['action' => 'cancel', 'pnr' => $pA, 'seats' => ['L21'], 'reason' => ' x ']);
    check('no reason, or seats that cannot be read: nothing is cancelled', $r['http'] === 422 && $x === $snap($pA), $r);
    $r = $post('ag', ['action' => 'cancel', 'pnr' => $pA, 'seats' => ['L21'], 'reason' => 'यात्रु बिरामी', 'expect' => $q['d']['refund'] + 100]);
    check('the refund shown is no longer the refund: nothing is cancelled, the new figure is said', $r['http'] === 409 && str_contains($r['m'], $q['d']['text']) && $x === $snap($pA), $r);
    $t = (float) $row($pA)['total_amount']; $r = $post('ag', ['action' => 'cancel', 'pnr' => $pA, 'seats' => ['L21'], 'reason' => 'यात्रु बिरामी', 'expect' => $q['d']['refund']]); $b = $row($pA);
    check('one seat of two: the other stays, and the refund is the quoted one', $r['ok'] === true && $r['d']['refund'] == $q['d']['refund'] && (float) $b['refund_amount'] == $q['d']['refund'] && $b['status'] === 'confirmed' && array_column(Database::fetchAll('SELECT seat_no FROM booking_seats WHERE booking_id = :b', ['b' => $b['id']]), 'seat_no') === ['L22'] && abs((float) $b['total_amount'] - $t / 2) < 0.02, [$q['d'], $r]);
    $r = $post('ag', ['action' => 'cancel', 'pnr' => $pA, 'seats' => ['L21'], 'reason' => 'यात्रु बिरामी']);
    check('the same press again does not cancel the other seat', $r['ok'] === false && $row($pA)['status'] === 'confirmed', $r);
    $was = (float) $row($pA)['refund_amount']; $q = $post('desk', ['action' => 'quote', 'pnr' => $pA, 'seats' => ['L22']]); $r = $post('desk', ['action' => 'cancel', 'pnr' => $pA, 'seats' => ['L22'], 'reason' => 'both stay home']); $b = $row($pA);
    check('the last seat is the whole ticket; the counter cancels, refunds add up', $r['ok'] === true && $q['d']['whole'] && $r['d']['refund'] == $q['d']['refund'] && $b['status'] === 'cancelled' && (float) $b['refund_amount'] == $was + $q['d']['refund'], [$q['d'], $r, $b['refund_amount']]);
    $r = $post('desk', ['action' => 'cancel', 'pnr' => $pA, 'reason' => 'again please']); $r2 = $post('desk', ['action' => 'pay', 'pnr' => $pA, 'mode' => 'cash']); $c = $get('desk', ['pnr' => $pA])['d'];
    check('a cancelled ticket: not again, no money; only the office note is left', $r['ok'] === false && $r2['ok'] === false && $c['status'] === 'cancelled' && $c['money']['due'] == 0 && array_keys(array_filter($c['can'])) === ['note'], [$r['m'], $r2['m'], $c['can'] ?? null]);
    $s2 = $slot($D2, '23:30:00');
    /* quote == refund written, over the ways money can lie on a ticket: full, advance only, advance + balance, unpaid; two of three seats or all; two slabs */
    $bad = []; $many = 0; $sum = 0.0;
    $free = static function (int $s, int $k): array { $a = Seats::availabilityForSchedule($s, 'sharing'); return array_slice(array_reverse(array_values(array_diff($a['available'], $a['female'] ?? []))), 0, $k); };
    foreach ([[$sid, $D], [$s2, $D2]] as [$bs, $bd]) {
        foreach ([[0, false], [700, false], [700, true]] as [$part, $rest]) {
            foreach ([[0, 1], null] as $cut) {
                $ss = $free($bs, 3);
                $p = $sell('desk', $bs, $bd, $ss, (float) $part);
                if ($rest) { $post('desk', ['action' => 'pay', 'pnr' => $p, 'mode' => 'upi']); }
                $list = $cut === null ? null : array_map(static fn(int $i): string => $ss[$i], $cut);
                $q = $post('desk', ['action' => 'quote', 'pnr' => $p, 'seats' => $list]); $r = $post('desk', ['action' => 'cancel', 'pnr' => $p, 'seats' => $list, 'reason' => 'refund check']);
                $many++; $sum += (float) ($q['d']['refund'] ?? 0);
                if (!($q['ok'] && $r['ok']) || $q['d']['refund'] != $r['d']['refund'] || $q['d']['pct'] != $r['d']['pct'] || (float) $row($p)['refund_amount'] != $q['d']['refund']) { $bad[] = [$bd, $part, $rest, $list, $q, $r, $row($p)['refund_amount'] ?? null]; }
                if ($list !== null) { $post('desk', ['action' => 'cancel', 'pnr' => $p, 'reason' => 'free the seats']); }
            }
        }
    }
    check("quote == the refund written down, $many tickets, " . round($sum) . ' rupees in all', $bad === [] && $many === 12 && $sum > 0, array_slice($bad, 0, 2));
    Settings::set('agent_cancel_mode', 'request');
    $p = $sell('ag', $sid, $D, ['L27', 'L28']); $x = $snap($p); $r = $post('ag', ['action' => 'cancel', 'pnr' => $p, 'seats' => ['L27'], 'reason' => 'one stays home']); $r2 = $post('ag', ['action' => 'cancel', 'pnr' => $p, 'seats' => ['L27'], 'reason' => 'one stays home']);
    $rq = Database::fetchAll("SELECT * FROM ticket_edit_audit WHERE booking_id = :b", ['b' => $row($p)['id']]);
    check('agent_cancel_mode = request: one office request like the booking page\'s, the ticket untouched', $r['ok'] === true && $r['d']['request'] > 0 && $r2['d']['already'] === true && count($rq) === 1 && $rq[0]['field_changed'] === 'cancel_request' && $rq[0]['new_value'] === 'seat L27' && $rq[0]['outcome'] === 'requested' && $x === $snap($p) && $get('ag', ['pnr' => $p])['d']['cancelAsk'], [$r, $r2['m'], $rq]);
    $r = $post('desk', ['action' => 'cancel', 'pnr' => $p, 'seats' => ['L27'], 'reason' => 'as the agent asked']);
    check('the counter is not bound by it, and its cancel answers the request', $r['ok'] === true && $r['d']['request'] === false && $one('SELECT outcome FROM ticket_edit_audit WHERE booking_id = :b', ['b' => $row($p)['id']]) === 'done', $r);
    Settings::set('agent_cancel_mode', 'direct');

    echo "-- note, photo\n";
    $r = $post('desk', ['action' => 'note', 'pnr' => $p1, 'text' => "झोला  दुईवटा\nछ"]); $r2 = $post('boss', ['action' => 'note', 'pnr' => $p1, 'text' => 'calls at 6']); $nt = (string) $row($p1)['admin_note'];
    check('notes add up with name and time', $r['ok'] && $r2['ok'] && preg_match('/झोला दुईवटा छ — TL1 desk \[\d+ \w+ \d\d:\d\d\]\ncalls at 6 — TL1 boss \[/u', $nt) === 1 && $get('desk', ['pnr' => $p1])['d']['note'] === $nt, $nt);
    $r = $post('desk', ['action' => 'note', 'pnr' => $p1, 'text' => str_repeat('क', 178)]);
    check('a full note box refuses; the old words stay', $r['http'] === 422 && $row($p1)['admin_note'] === $nt, $r);
    check('an agent may not write remarks (booking page\'s rule)', $post('ag', ['action' => 'note', 'pnr' => $p, 'text' => 'hello'])['http'] === 403);
    $im = imagecreatetruecolor(60, 40); $png = sys_get_temp_dir() . '/tl1act.png'; imagepng($im, $png); $txt = sys_get_temp_dir() . '/tl1act-bad.png'; file_put_contents($txt, '<?php echo 1;');
    $up = static fn(string $as, string $pn, string $k, string $f): array => $http($as, 'POST', ['action' => 'photo', 'pnr' => $pn, 'kind' => $k, 'file' => new CURLFile($f, 'image/png', 'id.png')]);
    $r = $up('desk', $p1, 'id', $png); $r2 = $up('desk', $p1, 'id', $png); $r3 = $up('desk', $p1, 'pay', $png); $dc = Database::fetchAll('SELECT kind, file_path FROM passenger_documents WHERE booking_id = :b ORDER BY id', ['b' => $row($p1)['id']]);
    check('ID photo front, back and a payment photo are kept', $r['ok'] && $r2['ok'] && $r3['ok'] && array_column($dc, 'kind') === ['id_front', 'id_back'] && str_starts_with($dc[0]['file_path'], 'passengers/') && is_file(UPLOAD_PATH . '/' . $dc[0]['file_path']) && array_column($r3['d']['photos'], 'kind') === ['id', 'id', 'pay'], [$r, $r3, $dc]);
    check('the answer never shows where a file lies', !str_contains(json_encode($r3), 'uploads') && !str_contains(json_encode($r3), (string) $dc[0]['file_path']));
    $r = $up('desk', $p1, 'id', $txt); check('a script named .png is refused', $r['http'] === 422 && count(Database::fetchAll('SELECT id FROM passenger_documents WHERE booking_id = :b', ['b' => $row($p1)['id']])) === 2, $r);
    check('an agent, and nobody\'s form without a token: refused', $up('ag', $p, 'id', $png)['http'] === 403 && $http('desk', 'POST', ['action' => 'photo', 'pnr' => $p1, 'kind' => 'id', 'file' => new CURLFile($png, 'image/png', 'id.png')], false)['http'] === 419);
    Settings::set('passenger_docs_on', '0', 'bool'); $r = $up('desk', $p1, 'id', $png); check('switched off in Settings: refused', $r['http'] === 403 && $get('desk', ['pnr' => $p1])['d']['photoKinds'] === ['pay'], $r); Settings::set('passenger_docs_on', '1', 'bool');

    echo "-- check and board\n";
    $s3 = $slot($today, date('H:i:00', min(time() + 5400, strtotime('today 23:58')))); $g1 = $sell('ag', $s3, $today, ['L15']); $g2 = $sell('ag2', $s3, $today, ['L21']); $g3 = $sell('desk', $s3, $today, ['L25'], 500); $g4 = $sell('desk', $s3, $today, ['L31']);
    $code = static fn(string $p): string => Ticket::scanCode((int) $row($p)['id'], TicketLive::securityCode($p)); $chk = static fn(string $as, string $c, int $s = 0): array => $post($as, ['action' => 'check', 'code' => $c, 'sid' => $s]);
    $x = $snap($g4); $r = $chk('desk', $code($g4), $s3);
    check('a good ticket: ok, who and where; the look changes nothing', $r['d']['verdict'] === 'ok' && $r['d']['tone'] === 'ok' && $r['d']['canBoard'] && $r['d']['pnr'] === $g4 && str_contains(implode(' ', $r['d']['lines']), Seats::displayLabel('L31')) && $x === $snap($g4) && !$one('SELECT scan_count FROM tickets WHERE booking_id = :b', ['b' => $row($g4)['id']]), $r);
    $bc = $code($g4); $fk = substr($bc, 0, -1) . ($bc[-1] === 'A' ? 'B' : 'A');
    check('a made-up code: fake; another shop\'s: unknown; a PNR that is not there: unknown', $chk('desk', $fk)['d']['verdict'] === 'fake' && $chk('desk', 'https://example.com/x')['d']['verdict'] === 'unknown' && $chk('desk', 'SHG-2020-99999')['d']['verdict'] === 'unknown');
    $n0 = (int) $one("SELECT COUNT(*) FROM audit_logs WHERE action = 'ticket.scan'"); $r = $chk('desk', 'https://maps.google.com/?q=21.19,72.83'); $r2 = $chk('desk', 'upi://pay?pa=x@y&am=10');
    check('the map QR and the pay QR: "scan the VERIFY code", no alarm', $r['d']['tone'] === 'warn' && str_contains($r['d']['lines'][0], 'VERIFY') && $r2['d']['tone'] === 'warn' && $n0 === (int) $one("SELECT COUNT(*) FROM audit_logs WHERE action = 'ticket.scan'"), $r);
    $bell = static fn(): int => (int) $one("SELECT COUNT(*) FROM notifications WHERE title LIKE '%NOT OUR TICKET%'"); $n1 = $bell(); $lq = TicketLink::forBooking((int) $row($g4)['id']); $r = $chk('desk', $lq); $r2 = $chk('ag', BusLink::url($s3, 'p')); $r3 = $chk('desk', str_replace((string) parse_url(APP_URL, PHP_URL_HOST), 'evil.example', $lq));
    check('our own LIVE QR beside VERIFY, and a bus link: yellow, "scan VERIFY", no bell, no audit, nothing told', str_contains($lq, 'ticket/view.php?code=') && $r['d']['tone'] === 'warn' && $r2['d']['tone'] === 'warn' && !$r['d']['canBoard'] && $r['d']['pnr'] === '' && str_contains($r['d']['lines'][0], 'VERIFY') && $n1 === $bell(), [$lq, $r, $r2]);
    check('the same address on a stranger\'s site is still not our ticket', $r3['d']['tone'] === 'bad' && $r3['d']['verdict'] === 'unknown', $r3);
    $r = $chk('ag', $g2); $r2 = $chk('ag', 'SHG-2020-99999'); $r3 = $post('ag', ['action' => 'board', 'pnr' => $g2]); $r4 = $chk('ag', $g2 . ' x');
    check('an agent typing a stranger\'s PNR learns nothing, not even that it exists', $r['http'] === 403 && $r2['http'] === 403 && $r['m'] === $r2['m'] && $r4['http'] === 403 && $r3['http'] === 403 && !str_contains($r['m'], 'TL'), [$r, $r2, $r3, $r4]);
    $r = $chk('ag', $code($g2)); $r2 = $post('ag', ['action' => 'board', 'pnr' => $g2]);
    check('with the signed code in hand the agent checks and boards it', $r['d']['canBoard'] === true && $r2['ok'] === true && (bool) $one('SELECT boarded_at FROM booking_passengers WHERE booking_id = :b', ['b' => $row($g2)['id']]), [$r, $r2]);
    $r = $chk('ag', $g1); $r2 = $post('ag', ['action' => 'board', 'pnr' => $g1]); $r3 = $post('ag', ['action' => 'board', 'pnr' => $g1]); $r4 = $post('desk', ['action' => 'board', 'pnr' => $g1]); $r5 = $chk('desk', $g1);
    check('own ticket boards once; a second press is no alarm, a second person is', $r['d']['verdict'] === 'ok' && $r2['ok'] && $r3['ok'] && $r3['d']['already'] && $r4['http'] === 409 && $r5['d']['verdict'] === 'used' && $r5['d']['tone'] === 'bad' && !$r5['d']['canBoard'] && $get('ag', ['pnr' => $g1])['d']['party'][0]['on'], [$r2, $r3, $r4, $r5]);
    $r = $chk('desk', $g3); $r2 = $post('desk', ['action' => 'board', 'pnr' => $g3]);
    check('money on the bus: unpaid with the amount, not boarded before it is taken', $r['d']['verdict'] === 'unpaid' && $r['d']['tone'] === 'warn' && $r['d']['due'] == (float) $row($g3)['total_amount'] - 500 && !$r['d']['canBoard'] && $r['d']['needs'] === ['cash'] && $r2['ok'] === false, [$r, $r2]);
    $post('desk', ['action' => 'pay', 'pnr' => $g3, 'mode' => 'cash']); check('paid, then boarded', $post('desk', ['action' => 'board', 'pnr' => $g3])['ok'] === true);
    $g5 = $sell('desk', $s3, $today, ['L27']); OpsHub::markDue((int) $row($g5)['id'], $A('boss')); $r = $chk('desk', $code($g5), $s3); $r2 = $post('desk', ['action' => 'board', 'pnr' => $g5]); $c = $get('desk', ['pnr' => $g5])['d'];
    check('settled, then marked due by the office: "money is due", not a green Valid, and it does not board', $r['d']['verdict'] === 'unpaid' && $r['d']['tone'] === 'warn' && $r['d']['needs'] === ['cash'] && !$r['d']['canBoard'] && $r['d']['due'] == (float) $row($g5)['total_amount'] && $r2['ok'] === false && !$c['can']['board'] && $c['can']['pay'] && $c['boardNeeds'] === ['cash'], [$r, $r2, $c['can'] ?? null]);
    $post('desk', ['action' => 'pay', 'pnr' => $g5, 'mode' => 'cash']); check('the money taken: green, and it boards', $chk('desk', $code($g5), $s3)['d']['verdict'] === 'ok' && $post('desk', ['action' => 'board', 'pnr' => $g5])['ok'] === true);
    $r = $chk('desk', $p1); $r2 = $chk('desk', $code($g4), $sid); $r3 = $post('desk', ['action' => 'board', 'pnr' => $p1]); $r4 = $chk('desk', $pA);
    check('another day: not yet; another bus; cancelled', $r['d']['verdict'] === 'notyet' && !$r['d']['canBoard'] && $r2['d']['verdict'] === 'wrongbus' && $r3['ok'] === false && $r4['d']['verdict'] === 'cancelled', [$r['d'], $r2['d'], $r3, $r4['d']]);
    $r = $chk('desk', $g4 . '|' . $today . '|x'); $r2 = $post('desk', ['action' => 'board', 'pnr' => $g4]); $r3 = $post('desk', ['action' => 'board', 'pnr' => $g4, 'idok' => 1]);
    check('an unsigned screen code: photo ID first', $r['d']['tone'] === 'warn' && $r['d']['needs'] === ['id'] && $r2['ok'] === false && $r3['ok'] === true, [$r['d'], $r2, $r3]);
    $r = $chk('desk', '4821'); $r2 = $chk('ag', '4821', $s3);
    check('a 4-digit number needs its bus; an agent guessing one learns nothing', $r['d']['tone'] === 'warn' && !$r['d']['canBoard'] && $r['d']['pnr'] === '' && $r2['http'] === 403, [$r, $r2]);
    if (is_file(INCLUDE_PATH . '/boardcode.php') && (require_once INCLUDE_PATH . '/boardcode.php') && BoardCode::on()) {      // bc1
        $g6 = $sell('desk', $s3, $today, ['L29']); $no = BoardCode::forBooking((int) $row($g6)['id']); $free = '1112'; while (BoardCode::find($s3, $free) !== []) { $free++; }
        $r = $chk('desk', $no, $s3); $r2 = $chk('desk', $no, $sid); $r3 = $chk('desk', (string) $free, $s3); $r4 = $chk('ag', $no, $s3); $r5 = $chk('ag', $g6);
        check('the boarding number opens its ticket on its own bus only', $no !== '' && $r['d']['pnr'] === $g6 && $r['d']['verdict'] === 'ok' && $r['d']['canBoard'] && $r2['d']['pnr'] === '' && $r3['d']['verdict'] === 'unknown' && !$r3['d']['canBoard'], [$no, $r, $r2, $r3]);
        check('an agent with a stranger\'s number: the same words as for a PNR', $r4['http'] === 403 && $r4['m'] === $r5['m'], [$r4, $r5]);
        check('and it boards', $post('desk', ['action' => 'board', 'pnr' => $g6, 'sid' => $s3])['ok'] === true);
    }
    check('the old checkers agree on the audit: every look and boarding is written', (int) $one("SELECT COUNT(*) FROM audit_logs WHERE action = 'ticket.board' AND entity_id IN ('$g1', '$g2', '$g3', '$g4')") === 4 && Database::exists("SELECT 1 FROM audit_logs WHERE action = 'ticket.board_idcheck' AND entity_id = :p", ['p' => $g4]));

    echo "-- the bus\n";
    if (class_exists('BusLink') && class_exists('BusWhere')) {
        $r = $get('desk', ['bus' => $sid]); $r2 = $get('ag', ['bus' => $sid]); $j = json_encode($r, 256);
        check('where it is and both links; no passenger in it', $r['ok'] === true && ($r['d']['where']['sid'] ?? 0) === $sid && str_contains($r['d']['links']['p']['text'], $r['d']['links']['p']['url']) && str_contains((string) $r['d']['links']['c']['url'], 'r=c') && !str_contains($j, 'TL ONE') && !str_contains($j, PH), $r);
        check('an agent gets no driver link, and cannot stop the old ones', $r2['ok'] === true && $r2['d']['links']['c'] === null && $r2['d']['links']['p'] !== null && $post('ag', ['action' => 'newlink', 'sid' => $sid])['http'] === 403, $r2);
        parse_str((string) parse_url($r['d']['links']['p']['url'], PHP_URL_QUERY), $q1); $r3 = $post('desk', ['action' => 'newlink', 'sid' => $sid]); parse_str((string) parse_url((string) ($r3['d']['p']['url'] ?? ''), PHP_URL_QUERY), $q2); Settings::flush();
        check('a new link: the old one is dead, the new one lives', $r3['ok'] === true && BusLink::check($q1) === null && BusLink::check($q2) !== null, [$r3, $q1]);
        check('the ticket card carries the live bus', str_contains($get('desk', ['pnr' => $p1])['d']['share']['track'], 'bus-live.php'));
        $tl = Database::fetch("SELECT * FROM settings WHERE skey = 'map_track_links_on'"); Settings::set('map_track_links_on', '0', 'bool'); $r = $get('desk', ['bus' => $sid]); $r2 = $get('desk', ['pnr' => $p1]);
        $tl === null ? Database::delete('settings', "skey = 'map_track_links_on'") : Database::update('settings', ['svalue' => $tl['svalue']], "skey = 'map_track_links_on'"); Settings::flush();
        check('public tracking paused: no family link is handed out, the driver\'s stays, the office still sees the bus', $r['ok'] === true && $r['d']['links']['p'] === null && $r['d']['links']['c'] !== null && ($r['d']['where']['sid'] ?? 0) === $sid && $r2['d']['share']['track'] === '' && $r2['d']['share']['url'] !== '', $r);
        check('no such bus: 404', $get('desk', ['bus' => 999999999])['http'] === 404);
    } else { echo "  SKIP  includes/buslink.php / buswhere.php are not there yet\n"; check('without them the bus says "not ready", the card still works', $get('desk', ['bus' => $sid])['http'] === 503 && $get('desk', ['pnr' => $p1])['ok'] === true); }
    $er = preg_grep('/PHP (Warning|Notice|Fatal|Deprecated)|Uncaught/', file($log) ?: []); check('the server log has no PHP warning', $er === [], array_values(array_slice($er, 0, 4)));
} catch (Throwable $e) { check('no error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()); }
finally {
    if (is_resource($srv)) { proc_terminate($srv); proc_close($srv); }
    $clean();
    if (isset($sid) && class_exists('BusLink')) { Settings::flush(); $rv = Settings::getArray(BusLink::REV_KEY, []); if (($rv[$sid] ?? 0) !== ($rev0[$sid] ?? 0)) { unset($rv[$sid]); $rv += isset($rev0[$sid]) ? [$sid => $rev0[$sid]] : []; Settings::set(BusLink::REV_KEY, (object) $rv, 'json', 'security', false); } }
    foreach ($slots as $x) { Database::delete('schedules', 'id = :i', ['i' => $x]); }
    foreach ($keep as $k => $r) { if ($r === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); } else { Database::update('settings', ['svalue' => $r['svalue']], 'skey = :k', ['k' => $k]); } }
    foreach ([$log, $png ?? '', $txt ?? ''] as $f) { if ($f !== '') { @unlink($f); } }
}
echo "\n$pass passed, $fail failed (" . round(microtime(true) - $t0) . " s)\n";
exit($fail === 0 ? 0 : 1);
