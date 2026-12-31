<?php
/**
 * own1-desk-scope-test.php (31 Dec 2026) - owner: "every counter sees only its own sales and passengers, the office sees all".
 * Two counters each sell one ticket on the SAME bus. Every page and read-only API is opened as counter A (and as a clerk with
 * no counter); the name or phone of B's passenger may appear on none of them. The office still finds both. Test databases only.
 *   php tests/own1-desk-scope-test.php          the rules + the pages a counter uses
 *   php tests/own1-desk-scope-test.php --all    every page of admin/ and api/ (slower)
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test')) { exit("Refusing to run: not a test database.\n"); }
foreach (['counterdesk', 'quickticket', 'booking', 'ticketactions', 'chalanipng', 'chalanistrip', 'buslink', 'opshub', 'customerbook', 'smartbook', 'ticketbot'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
$ROOT = dirname(__DIR__); $pass = $fail = 0;
function check(string $l, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . ($ok ? '' : ' - ' . substr(is_string($x) ? $x : (string) json_encode($x, JSON_UNESCAPED_UNICODE), 0, 900)) . "\n"; }
$A = ['pax' => 'Ownalpha Karki', 'ph' => '9100062801', 'desk' => 'OWA']; $B = ['pax' => 'Ownbravo Thapa', 'ph' => '9100062802', 'desk' => 'OWB'];
$login = static function (array $a): void { $_SESSION[ADMIN_SESSION_KEY] = ['id' => (int) $a['id'], 'username' => $a['username'], 'full_name' => $a['full_name'], 'role' => $a['role'], 'permissions' => [], 'last_seen' => time(), 'must_change_pw' => false, 'via_otp' => false]; };
$was = Settings::getBool('counter_desk_isolation', false); $adv = Settings::getBool('advance_desk_on', false);
$iso = static function (bool $on): void { Settings::set('counter_desk_isolation', $on ? '1' : '0', 'bool', 'agent'); Settings::flush(); };
$clean = static function (): void {
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE contact_phone LIKE '%91000628%'") as $x) { $i = (int) $x['id']; try { Seats::releaseBooking($i); } catch (Throwable) {}
        foreach (['agent_ledger', 'tickets', 'payments', 'booking_passengers', 'booking_seats', 'booking_legs'] as $t) { try { Database::delete($t, 'booking_id = :b', ['b' => $i]); } catch (Throwable) {} } Database::delete('bookings', 'id = :b', ['b' => $i]); }
    foreach (Database::fetchAll("SELECT id FROM admins WHERE username LIKE 'own1-%'") as $a) { try { Database::delete('admin_profiles', 'admin_id = :a', ['a' => (int) $a['id']]); Database::delete('admins', 'id = :a', ['a' => (int) $a['id']]); } catch (Throwable) {} }
    Database::run("DELETE FROM counter_locations WHERE code IN ('OWA','OWB')"); CounterDesk::flush(); CounterDesk::syncSettingsMirror(); CounterDesk::flush(); Settings::flush();
};
$harness = sys_get_temp_dir() . '/own1-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($harness, <<<'PHP'
<?php
$root = $argv[1]; $page = $argv[2]; $aid = (int) $argv[3]; parse_str($argv[4] ?? '', $_GET); $_REQUEST = $_GET;
$_SERVER['REQUEST_METHOD'] = isset($argv[5]) ? 'POST' : 'GET'; if (isset($argv[5])) { parse_str($argv[5], $_POST); $_REQUEST = $_POST; } $_SERVER['REQUEST_URI'] = '/' . $page . (($argv[4] ?? '') !== '' ? '?' . $argv[4] : ''); $_SERVER['SCRIPT_NAME'] = '/' . $page; $_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
register_shutdown_function(static function (): void { echo "\n##CODE=" . var_export(http_response_code(), true) . "\n"; });
require_once $root . '/includes/bootstrap.php';
$a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => $aid]);
if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
$_SESSION[ADMIN_SESSION_KEY] = ['id' => (int) $a['id'], 'username' => $a['username'], 'full_name' => $a['full_name'], 'role' => $a['role'], 'permissions' => [], 'last_seen' => time(), 'must_change_pw' => false, 'via_otp' => false];
if (isset($argv[5])) { $_POST[CSRF_TOKEN_NAME] = $_SERVER['HTTP_X_CSRF_TOKEN'] = Security::csrfToken(); }
$prev = set_error_handler(static function (int $n, string $m, string $f = '', int $l = 0) use (&$prev) { return str_contains($m, 'SHG_APP already defined') ? true : ($prev !== null ? $prev($n, $m, $f, $l) : false); });
chdir(dirname($root . '/' . $page)); require $root . '/' . $page;
PHP);
/** @param array<string,array{0:string,1:int,2:string}> $jobs @return array<string,string> six at a time */
$render = static function (array $jobs) use ($ROOT, $harness): array {
    $out = []; $run = []; $ini = (string) php_ini_loaded_file();
    while ($jobs !== [] || $run !== []) {
        while (count($run) < 6 && $jobs !== []) { $k = array_key_first($jobs); [$pg, $id, $q] = $jobs[$k]; unset($jobs[$k]); $tmp = tempnam(sys_get_temp_dir(), 'ow1');
            $p = proc_open(array_merge([PHP_BINARY], $ini !== '' ? ['-c', $ini] : [], [$harness, $ROOT, $pg, (string) $id, $q]), [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', $tmp, 'w'], 2 => ['file', $tmp, 'a']], $pp, $ROOT); $run[$k] = [$p, $tmp, time()]; }
        foreach ($run as $k => [$p, $tmp, $t0]) { $s = proc_get_status($p); if (!$s['running'] || time() - $t0 > 40) { if ($s['running']) { proc_terminate($p); } proc_close($p); $out[$k] = (string) file_get_contents($tmp) . ($s['running'] ? '##TIMEOUT' : ''); @unlink($tmp); unset($run[$k]); } }
        usleep(20000);
    }
    return $out;
};
$leak = static fn(string $h): bool => str_contains($h, 'Ownbravo') || str_contains($h, '9100062802') || str_contains($h, '91000 62802');
$clean();
try {
    Settings::set('advance_desk_on', '0', 'bool', 'booking'); $iso(true);
    foreach ([$A, $B] as $d) { CounterDesk::save(['code' => $d['desk'], 'name' => 'Own ' . $d['desk'], 'country' => 'IN', 'is_active' => 1, 'address' => 'Gate 1', 'phone' => '9100062809', 'allowed_methods' => 'cash']); }
    CounterDesk::flush();
    $mk = static function (string $n, string $role, string $desk = ''): array { $id = (int) Database::insert('admins', ['username' => 'own1-' . $n, 'password_hash' => 'x', 'full_name' => 'Own1 ' . $n, 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0]); if ($desk !== '') { Database::insert('admin_profiles', ['admin_id' => $id, 'counter_code' => $desk]); } return Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => $id]); };
    $ca = $mk('a', 'counter', 'OWA'); $ca2 = $mk('a2', 'counter', 'OWA'); $cb = $mk('b', 'counter', 'OWB'); $free = $mk('free', 'counter'); $boss = $mk('boss', 'manager');
    foreach ([[&$A, $ca], [&$B, $cb]] as $z) { $login($z[1]); $r = QuickTicket::sell(['name' => $z[0]['pax'], 'phone' => $z[0]['ph'], 'country' => 'IN', 'gender' => 'Male', 'seats' => 1, 'direction' => 'toNepal', 'date' => '', 'boarding' => 'Mehsana', 'pay' => 'cash', 'idem' => 'own1' . bin2hex(random_bytes(6))], $z[1]);
        $z[0]['b'] = Database::fetch("SELECT * FROM bookings WHERE contact_phone LIKE :p ORDER BY id DESC LIMIT 1", ['p' => '%' . $z[0]['ph']]); }
    unset($z);
    $sid = static fn(array $x): int => (int) Database::scalar('SELECT schedule_id FROM booking_legs WHERE booking_id = :b LIMIT 1', ['b' => (int) $x['b']['id']]);
    $S = $sid($A); $day = (string) Database::scalar('SELECT travel_date FROM schedules WHERE id = :s', ['s' => $S]);
    check('two counters, one bus, one ticket each, stamped with the counter', $S > 0 && $S === $sid($B) && $A['b']['counter_code'] === 'OWA' && $B['b']['counter_code'] === 'OWB', [$S, $sid($B), $A['b']['counter_code'] ?? null, $B['b']['counter_code'] ?? null]);
    $seat = static fn(array $x): string => (string) Database::scalar('SELECT seat_no FROM booking_seats WHERE booking_id = :b LIMIT 1', ['b' => (int) $x['b']['id']]);
    $coach = Seats::coachForSchedule($S);

    echo "\n-- the rules\n";
    $login($ca);
    check('A: own ticket yes, B\'s no', TicketActions::mayHandle($A['b']) && !TicketActions::mayHandle($B['b']) && Auth::mayCancelBooking($A['b']) && !Auth::mayCancelBooking($B['b']) && Auth::mayEditField($A['b'], 'name') && !Auth::mayEditField($B['b'], 'name'));
    $m = Seats::adminSeatMap($S, $coach); $sb = $m[$seat($B)] ?? []; $sa = $m[$seat($A)] ?? [];
    check('seat map: B\'s berth is taken with no name; A\'s has its name', ($sb['status'] ?? '') === 'booked' && $sb['passenger'] === null && $sb['pnr'] === null && $sa['passenger'] === $A['pax'], [$sb, $sa]);
    $no = static function (callable $f): string { try { $f(); return 'done'; } catch (Throwable $e) { return $e->getMessage(); } };
    $free1 = array_values(array_filter(array_keys($m), static fn($s): bool => $m[$s]['status'] === 'open'));
    check('A cannot move, or cancel a seat of, B\'s passenger', !str_contains($no(static fn() => Seats::transferSeat($S, $seat($B), (string) end($free1), (int) $ca['id'])), 'done') && $seat($B) !== '' && !str_contains($no(static fn() => BookingService::rebookLeg((int) $B['b']['id'], $S, [(string) end($free1)], $day, (int) $ca['id'], '', 'outbound', true)), 'done'));
    check('no whole-bus crew link, no public chalani link for a counter', !BusLink::mayMake('c') && BusLink::mayMake('p') && !OpsHub::crewLinkForViewer() && !OpsHub::publicLinkForViewer());
    check('typing B\'s number brings back nothing; its own does', (SmartBook::who($B['ph'], 'counter')['found'] ?? null) === false && (SmartBook::who($A['ph'], 'counter')['found'] ?? null) === true && (TicketBot::profile($B['ph'])['name'] ?? '') !== $B['pax'], [SmartBook::who($B['ph'], 'counter'), SmartBook::who($A['ph'], 'counter')]);
    $login($ca2); check('a second clerk at A sees A\'s ticket too', TicketActions::mayHandle($A['b']) && !TicketActions::mayHandle($B['b']));
    $login($free); check('a clerk with no counter: own sales only', !TicketActions::mayHandle($A['b']) && !TicketActions::mayHandle($B['b']) && !Auth::seesEveryone() && !Auth::isCounterAgent());
    require_once INCLUDE_PATH . '/ticketbrain.php'; $login($ca);
    check('the ready list, its badge and drafts answer for a counter', is_array(TicketBrain::queue(todayISO(), 5, $ca, false)) && is_array(TicketBrain::drafts(5)) && isset(TicketBrain::pending()['cards']));
    $post = static function (string $pg, array $a, array $in) use ($ROOT, $harness): string { $tmp = tempnam(sys_get_temp_dir(), 'ow1'); $ini = (string) php_ini_loaded_file();
        $p = proc_open(array_merge([PHP_BINARY], $ini !== '' ? ['-c', $ini] : [], [$harness, $ROOT, $pg, (string) $a['id'], '', http_build_query($in)]), [1 => ['file', $tmp, 'w'], 2 => ['file', $tmp, 'a']], $pp, $ROOT); proc_close($p); $o = (string) file_get_contents($tmp); @unlink($tmp); return $o; };
    $rg = $post('api/smartbook.php', $ca, ['action' => 'regulars']); $rb = $post('api/smartbook.php', $boss, ['action' => 'regulars']);
    check('the regular customers of a counter are its own', str_contains($rg, 'Ownalpha') && !$leak($rg) && $leak($rb), substr($rg, -400));
    $cx = $post('admin/manifest.php', $ca, ['mf_action' => 'cancel', 'pnr' => $B['b']['pnr'], 'reason' => 'x', 'sid' => $S]); $pd = $post('admin/manifest.php', $ca, ['mf_action' => 'paid', 'booking_id' => $B['b']['id'], 'mode' => 'Cash']); $rp = $post('admin/reschedule.php', $ca, ['action' => 'reschedule', 'pnr' => $B['b']['pnr'], 'new_date' => $day, 'new_schedule_id' => $S, 'seats' => ['L1']]);
    check('A cannot cancel, tick or move B\'s ticket by posting its number', (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => (int) $B['b']['id']]) === 'confirmed' && str_contains($cx, 'Another counter') && $seat($B) !== '' && !$leak($rp), [substr(strip_tags($cx), -200)]);
    $login($boss); $mb = Seats::adminSeatMap($S, $coach);
    check('the office sees both, and keeps its links', TicketActions::mayHandle($A['b']) && TicketActions::mayHandle($B['b']) && ($mb[$seat($B)]['passenger'] ?? '') === $B['pax'] && Auth::seesEveryone() && BusLink::mayMake('c'));
    $iso(false); $login($ca); check('switch off = as before', TicketActions::mayHandle($B['b']) && Auth::seesEveryone() && Auth::mayCancelBooking($B['b'])); $iso(true);

    echo "\n-- the pages\n";
    $pB = $B['b']['pnr']; $pA = $A['b']['pnr']; $n = 'Ownb'; $q1 = "date=$day&sid=$S";
    $see = [['admin/bookings.php', ''], ['admin/passengers.php', "date=$day"], ['admin/manifest.php', "sid=$S"], ['admin/manifest.php', "sid=$S&view=board"], ['admin/customer-lists.php', ''], ['admin/search.php', 'q=Own'], ['admin/api/search.php', 'q=Own'], ['api/pos-seats.php', "date=$day&dir=toNepal&sid=$S"], ['api/pos-report.php', '']];
    $not = [['admin/booking-view.php', "pnr=$pB"], ['admin/reschedule.php', "pnr=$pB"], ['admin/missed-bus.php', "pnr=$pB"], ['admin/customer-view.php', 'phone=91' . $B['ph']], ['admin/customers.php', "q=$n"], ['admin/customers.php', "ajax=find&q=$n"], ['admin/customer-ledger.php', ''], ['admin/customer-lists.php', "q=$n"],
        ['admin/search.php', "q=$n"], ['admin/api/search.php', "q=$n"], ['admin/manifest.php', "sid=$S&desk=OWB"], ['admin/manifest.php', "sid=$S&format=csv"], ['admin/manifest.php', "sid=$S&desk=OWB&format=csv"], ['admin/manifest.php', "sid=$S&format=chalani80"], ['admin/chalan.php', $q1], ['admin/challan.php', "sid=$S"], ['admin/seatmap.php', $q1], ['admin/seatmap.php', $q1 . '&json=1'],
        ['admin/api/seat-detail.php', "sid=$S&seat=" . $seat($B)], ['admin/bus-control.php', "date=$day"], ['admin/bus-control.php', "date=$day&tab=link"], ['admin/trip-dashboard.php', $q1], ['admin/map.php', ''], ['admin/extra-seats.php', "from=$day&to=$day"], ['admin/wa-queue.php', ''], ['admin/wa-inbox.php', ''], ['admin/wa-inbox.php', 'p=91' . $B['ph']], ['admin/messenger-inbox.php', ''], ['admin/support-inbox.php', ''], ['admin/refunds.php', ''],
        ['admin/payments.php', ''], ['admin/ticket-find.php', "q=$n"], ['admin/cash-book.php', ''], ['admin/office-box.php', ''], ['admin/home.php', ''], ['admin/hub.php', ''], ['admin/desk-day.php', ''], ['admin/desk-day.php', 'desk=OWB'], ['admin/day-close.php', ''], ['admin/pickup-calls.php', ''], ['admin/ticket-80mm.php', "pnr=$pB"], ['admin/trip-tickets.php', "sid=$S"], ['admin/export.php', ''], ['admin/nepal-counter.php', ''],
        ['api/pos-who.php', 'phone=' . $B['ph']], ['api/pos-seats.php', "wa=$pB"], ['api/pos-report.php', "wa=$pB"], ['api/track.php', "pnr=$pB"], ['api/ticket-live.php', "pnr=$pB"], ['verify-ticket.php', "pnr=$pB"], ['download-ticket.php', "pnr=$pB&format=html"]];
    if (in_array('--all', $argv, true)) {
        foreach (array_merge(glob($ROOT . '/admin/*.php'), glob($ROOT . '/admin/api/*.php'), glob($ROOT . '/api/*.php')) as $f) { $f = str_replace('\\', '/', substr($f, strlen($ROOT) + 1)); if (!preg_match('#/_|logout|cron|webhook|icici|callback|install|migrate#', $f)) { $not[] = [$f, "date=$day&sid=$S&from=" . todayISO() . "&to=$day&schedule=$S&trip=$S&id={$B['b']['id']}&booking_id={$B['b']['id']}"]; } }
    }
    $jobs = [];
    foreach ($see as $i => $x) { $jobs["sA$i"] = [$x[0], (int) $ca['id'], $x[1]]; $jobs["sO$i"] = [$x[0], (int) $boss['id'], $x[1]]; }
    foreach ($not as $i => $x) { $jobs["nA$i"] = [$x[0], (int) $ca['id'], $x[1]]; if ($i < 51) { $jobs["nF$i"] = [$x[0], (int) $free['id'], $x[1]]; $jobs["nO$i"] = [$x[0], (int) $boss['id'], $x[1]]; } }
    $t0 = microtime(true); $o = $render($jobs); echo '  (' . count($jobs) . ' pages in ' . round(microtime(true) - $t0) . " s)\n";
    foreach ($see as $i => $x) { $h = $o["sA$i"]; check("{$x[0]}?{$x[1]}: its own passenger, not B's", str_contains($h, 'Ownalpha') && !$leak($h), [str_contains($h, 'Ownalpha'), $leak($h), substr(trim(strip_tags($h)), -300)]); $h = $o["sO$i"]; if ($x[0] !== 'admin/customer-lists.php') check('   ... the office reads both', str_contains($h, 'Ownalpha') && $leak($h), substr(trim(strip_tags($h)), -300)); }
    $bad = $crash = $soft = []; $seen = 0;
    foreach ($o as $k => $h) { if ($k[0] !== 'n') { continue; } $x = $not[(int) substr($k, 2)]; $nm = $x[0] . '?' . $x[1]; if ($k[1] === 'O') { $seen += (int) $leak($h); } elseif ($leak($h)) { $bad[] = ($k[1] === 'F' ? '[no counter] ' : '') . $nm . ' :: ' . preg_replace('/\s+/', ' ', substr($h, max(0, (int) strpos($h, str_contains($h, 'Ownbravo') ? 'Ownbravo' : '62802') - 90), 170)); }
        if (preg_match('/Fatal error|Uncaught|SQLSTATE|Undefined variable|##TIMEOUT|##CODE=500/', $h, $mm)) { $crash[] = $k . ' ' . $nm . ' :: ' . $mm[0] . ' ' . substr($h, max(0, (int) strpos($h, $mm[0])), 260); } }
    check('B\'s passenger is on none of the other pages', $bad === [], implode("\n      ", $bad));
    check('no page broke', $crash === [], implode("\n      ", $crash)); foreach ($bad as $b1) { echo "      LEAK $b1\n"; } foreach ($crash as $c1) { echo "      BROKE $c1\n"; }
    check('the same pages do show it to the office (the test can see a leak)', $seen >= 15, $seen);
} catch (Throwable $e) { check('no crash', false, $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine()); }
finally { $clean(); $iso($was); Settings::set('advance_desk_on', $adv ? '1' : '0', 'bool', 'booking'); @unlink($harness); }
echo "$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
