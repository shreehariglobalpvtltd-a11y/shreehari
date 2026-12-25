<?php
/**
 * tests/tix2-names-test.php - release tix2 (25 Dec 2026): the names of the other people on one ticket.
 *
 *   A  the desk: a typed name goes to its own person, a blank one stays "Buyer (2)", junk never refuses a sale;
 *      people[] = who sits where, with the printed seat
 *   B  the customer: a companion name changes neither the berths nor the fare nor the status
 *   C  a berth lost at the last moment: the same people on the new berths
 *   D  one tap = one ticket (SaleOnce) with names
 *   E  a failed read of the names never costs the ticket
 *   F  the edit link after the sale: both names in one Save = one correction
 *   G  the pages load and send it; the browser side runs in tests/tix2-pals-check.js (node)
 *
 * Rows of its own, removed at the end. Test database only.
 *   php -c .claude/php-dev.ini tests/tix2-names-test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* child mode: admin/booking-view.php as the superadmin (POST = the Quick Edit form) */
if (($argv[1] ?? '') === '--child') {
    $cfg = json_decode((string) base64_decode((string) ($argv[2] ?? '')), true) ?: [];
    $_GET = ['pnr' => (string) ($cfg['pnr'] ?? '')];
    $_SERVER['REQUEST_METHOD'] = empty($cfg['post']) ? 'GET' : 'POST';
    $_SERVER['SCRIPT_NAME'] = $_SERVER['REQUEST_URI'] = '/admin/booking-view.php';
    $_SERVER['HTTP_HOST'] = 'localhost';
    define('SHG_APP', true);
    require_once dirname(__DIR__) . '/includes/bootstrap.php';
    if (DB_NAME !== 'shari_test') { fwrite(STDERR, "not the test database\n"); exit(2); }
    $a = Database::fetch("SELECT * FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1");
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) $a['full_name'], 'role' => 'superadmin', 'permissions' => [], 'last_seen' => time()];
    if (!empty($cfg['post'])) { $_POST = (array) $cfg['post']; $_POST[CSRF_TOKEN_NAME] = Security::csrfToken(); $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded'; }
    require dirname(__DIR__) . '/admin/booking-view.php';
    exit(0);
}

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = 'localhost';
require_once dirname(__DIR__) . '/includes/bootstrap.php';
foreach (['quickticket', 'ticketactions', 'boarding', 'saleonce'] as $f) { require_once INCLUDE_PATH . "/$f.php"; }
if (DB_NAME !== 'shari_test') { exit("Refusing to run: not the test database.\n"); }

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $x = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $l . ($ok || $x === '' ? '' : " - $x") . "\n";
}
function refusal(callable $fn): string { try { $fn(); return ''; } catch (Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); } }
function js(mixed $v): string { return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); }
function child(array $cfg): string
{
    $ini = php_ini_loaded_file();
    $ext = '';
    foreach (['sodium', 'intl'] as $x) { if (PHP_OS_FAMILY === 'Windows' && extension_loaded($x)) { $ext .= ' -d extension=php_' . $x . '.dll'; } }
    $cmd = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . $ext . ' ' . escapeshellarg(__FILE__) . ' --child ' . escapeshellarg(base64_encode((string) json_encode($cfg)));
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes);
    if (!is_resource($p)) { return ''; }
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]); proc_close($p);
    return $out;
}

const TN_PHONE = '91000475';
$root = dirname(__DIR__);
$D    = addDaysISO(todayISO(), 53);
$pins = ['allow_cod' => ['1', 'bool'], 'quick_ticket_customer_on' => ['1', 'bool'], 'counter_close_times' => ['{}', 'json'], 'sales_close_clock' => ['{}', 'json'], 'cod_otp_on' => ['0', 'bool'],
         'boarding_cutoff_minutes' => ['0', 'int'], 'advance_pay_on' => ['0', 'bool'], 'quick_ticket_max_open' => ['20', 'int'], 'booking_horizon_days' => ['60', 'int'], 'daily_service_on' => ['1', 'bool'],
         'notify_ticket_edit' => ['1', 'bool']];
$prior = [];
foreach (array_keys($pins) as $k) { $prior[$k] = Database::fetch('SELECT svalue, stype FROM settings WHERE skey = :k', ['k' => $k]); }
$staff  = Database::fetch("SELECT * FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1");
$rid    = (int) Database::scalar("SELECT id FROM routes WHERE route_code = 'r2'");
$hadDay = Database::fetch('SELECT id, seats_booked FROM schedules WHERE route_id = :r AND travel_date = :d ORDER BY slot LIMIT 1', ['r' => $rid, 'd' => $D]);
$audit0 = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM audit_logs', [], 0);
$run    = 'tix2t' . bin2hex(random_bytes(6));
$fresh  = static function (): void {
    Settings::flush(); Boarding::flush();
    if (method_exists('Boarding', 'resetCounterClose')) { Boarding::resetCounterClose(); }
};
$drop = static function (string $like): void {
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone LIKE :p', ['p' => $like]) as $b) {
        foreach (glob(TICKET_PATH . '/ticket_' . $b['pnr'] . '*') ?: [] as $f) { @unlink($f); }
        Seats::releaseBooking((int) $b['id']);   // recounts the bus and opens a shared cabin again
        foreach (['payment_reviews', 'agent_ledger', 'booking_collections', 'refunds', 'payments', 'tickets', 'message_logs', 'notifications', 'booking_seats', 'booking_passengers', 'booking_legs'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $b['id']]); } catch (Throwable $e) {}
        }
        Database::delete('bookings', 'id = :i', ['i' => (int) $b['id']]);
    }
};
$ghost = [];   // [schedule, seat, booking] of section C
$cleanup = static function () use ($drop, $prior, $hadDay, $rid, $D, $fresh, $audit0, $run, &$ghost): void {
    /* the switches first: a crash further down must not leave them pinned for the other tests */
    foreach ($prior as $k => $row) {
        if ($row === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
        else { Database::update('settings', ['svalue' => $row['svalue'], 'stype' => $row['stype']], 'skey = :k', ['k' => $k]); }
    }
    foreach ($ghost as [$s, $n, $b]) { Database::run('DELETE FROM booking_seats WHERE schedule_id = :s AND seat_no = :n AND booking_id = :b', ['s' => $s, 'n' => $n, 'b' => $b]); }
    $ghost = [];
    $drop(TN_PHONE . '%');
    Database::run('DELETE FROM smartbook_requests WHERE idem_key LIKE :k', ['k' => $run . '%']);
    Database::run("DELETE FROM audit_logs WHERE id > :i AND action = 'booking.edit_passenger' AND new_value LIKE '%Tix2%'", ['i' => $audit0]);
    if ($hadDay === null) {
        foreach (Database::fetchAll('SELECT id FROM schedules WHERE route_id = :r AND travel_date = :d', ['r' => $rid, 'd' => $D]) as $s) {
            foreach (['schedule_unit_locks', 'seat_locks'] as $t) { try { Database::run("DELETE FROM $t WHERE schedule_id = :s", ['s' => (int) $s['id']]); } catch (Throwable $e) {} }
            try { Database::delete('schedules', 'id = :i', ['i' => (int) $s['id']]); } catch (Throwable $e) {}
        }
    }
    $fresh();
};
register_shutdown_function($cleanup);
$drop(TN_PHONE . '%');
foreach ($pins as $k => [$v, $t]) { Settings::set($k, $v, $t, 'booking', false); }
$fresh();

$n = 0;
$asStaff = static function () use ($staff): void { $_SESSION[ADMIN_SESSION_KEY] = ['id' => (int) $staff['id'], 'username' => $staff['username'], 'full_name' => $staff['full_name'], 'role' => 'superadmin', 'permissions' => [], 'last_seen' => time()]; };
$desk = static function (string $name, int $seats, mixed $pax = null, array $more = []) use (&$n, $D, $staff, $asStaff): array {
    $asStaff();
    return QuickTicket::sell($more + ['name' => $name, 'phone' => TN_PHONE . sprintf('%02d', ++$n), 'country' => 'IN', 'date' => $D, 'direction' => 'toNepal', 'seats' => $seats, 'pay' => 'cash', 'passengers' => $pax], $staff);
};
$web = static function (string $phone, int $seats, string $gender, mixed $pax) use ($D): array {
    unset($_SESSION[ADMIN_SESSION_KEY]);
    return QuickTicket::sellCustomer(['name' => 'Tix2 Buyer', 'phone' => $phone, 'country' => 'IN', 'date' => $D, 'direction' => 'toNepal', 'seats' => $seats, 'gender' => $gender, 'passengers' => $pax], null);
};
$rows  = static fn(array $r): array => Database::fetchAll('SELECT id, full_name, seat_no, gender, is_primary FROM booking_passengers WHERE booking_id = :b ORDER BY id', ['b' => (int) $r['bookingId']]);
$names = static fn(array $r): array => array_map('strval', array_column($rows($r), 'full_name'));

try {
    /* few sales on purpose: each one makes a real ticket, and the whole file must stay far under the 280 s of one turn */
    echo "\nA  the desk\n";
    $a  = $desk('Tix2 Buyer', 3, [['name' => ''], ['name' => 'Sita (2) Thapa'], ['name' => '']]);
    $ra = $rows($a);
    check('3 people, the second one typed: it is on person 2, the third stays "Buyer (3)"', $names($a) === ['Tix2 Buyer', 'Sita (2) Thapa', 'Tix2 Buyer (3)'], js($names($a)));
    check('one row per berth, no ♂/♀ made up for the others', count(array_unique(array_column($ra, 'seat_no'))) === 3 && $ra[1]['gender'] === null && $ra[2]['gender'] === null && (int) $ra[0]['is_primary'] === 1);
    check('what the desk screen gets back: people[], one per berth, with the printed seat', count($a['people']) === 3 && array_column($a['people'], 'seat') === QuickTicket::seatLabels(array_column($ra, 'seat_no')) && array_diff(array_column($a['people'], 'seat'), $a['seatLabels']) === [], js($a['people']));
    check('... filler only for a name that ends in "(number)"', array_column($a['people'], 'filler') === [false, false, true], js($a['people']));
    $c = $desk('Tix2 Buyer', 1, [['name' => ''], ['name' => 'Too Many']]);
    check('1 seat with an extra name: one passenger', $names($c) === ['Tix2 Buyer'], js($names($c)));
    $junk = [['the buyer = one digit', '7'], ['one letter', 'S'], ['digits only', '12345'], ['signs only', '-- . --'], ['a list', ['Ram']], ['broken UTF-8', "Ram\xC3\x28"], ['true', true]];
    $j = null; $e = refusal(static function () use (&$j, $desk, $junk): void {
        $j = $desk('Tix2 Buyer', 9, array_merge(array_map(static fn(array $x): array => ['name' => $x[1]], $junk), [['name' => "  सीता \t थापा "], ['name' => str_repeat('क', 500)]]));
    });
    $nj = $j === null ? [] : $names($j);
    check('junk never refuses the sale', count($nj) === 9, $e);
    foreach ($junk as $k => [$what, $bad]) { check("... $what is not printed", ($nj[$k] ?? '') === 'Tix2 Buyer' . ($k ? ' (' . ($k + 1) . ')' : ''), js($nj[$k] ?? null)); }
    check('Devanagari is kept as typed (spaces tidied); 500 letters are cut to 120', ($nj[7] ?? '') === 'सीता थापा' && mb_strlen($nj[8] ?? '') === 120, js(array_slice($nj, 7)));
    $drop(TN_PHONE . '%');

    echo "\nB  the customer\n";
    foreach (['Male' => 'a man', 'Female' => 'a woman'] as $sex => $who) {
        $facts = [];
        foreach ([null, [['name' => ''], ['name' => 'Ram Thapa']]] as $pax) {
            $r = $web(TN_PHONE . '80', 2, $sex, $pax);
            $facts[] = [$r['status'], $r['total'], $r['seats'], $names($r)[1], array_column($rows($r), 'gender')];
            $drop(TN_PHONE . '80');
        }
        check("$who buying 2 seats: same status, fare, berths and ♂/♀ with and without the name", array_slice($facts[0], 0, 3) === array_slice($facts[1], 0, 3) && $facts[0][4] === $facts[1][4] && $facts[1][4] === [$sex, null], js($facts));
        check('... only the name differs', $facts[0][3] === 'Tix2 Buyer (2)' && $facts[1][3] === 'Ram Thapa');
    }

    echo "\nC  a berth lost at the last moment\n";
    $other = $desk('Tix2 Other', 2, 'Ram, Sita');
    check('names that are not a list are ignored', $names($other) === ['Tix2 Other', 'Tix2 Other (2)'], js($names($other)));
    $probe = QuickTicket::plan(['date' => $D, 'direction' => 'toNepal', 'seats' => 3, 'phone' => TN_PHONE . '50']);
    /* a row the seat map reads as free (released) still fails the claim: the same refusal another desk's sale gives */
    Database::insert('booking_seats', ['schedule_id' => (int) $probe['scheduleId'], 'seat_no' => (string) $probe['seats'][1], 'booking_id' => (int) $other['bookingId'],
        'leg_id' => (int) Database::scalar('SELECT id FROM booking_legs WHERE booking_id = :b LIMIT 1', ['b' => (int) $other['bookingId']], 0), 'released_at' => date('Y-m-d H:i:s')]);
    $ghost[] = [(int) $probe['scheduleId'], (string) $probe['seats'][1], (int) $other['bookingId']];
    $c1 = null; $e = refusal(static function () use (&$c1, $desk): void { $c1 = $desk('Tix2 Buyer', 3, [['name' => ''], ['name' => 'Sita Thapa'], ['name' => 'Gita Rai']]); });
    check('the first try lost a berth: other berths were sold', $c1 !== null && !in_array((string) $probe['seats'][1], $c1['seats'], true), $e . js([$probe['seats'], $c1['seats'] ?? null]));
    check('... to the same people, in the same order', $c1 !== null && $names($c1) === ['Tix2 Buyer', 'Sita Thapa', 'Gita Rai'] && count(array_unique(array_column($rows($c1), 'seat_no'))) === 3);
    foreach ($ghost as [$s, $sn, $bk]) { Database::run('DELETE FROM booking_seats WHERE schedule_id = :s AND seat_no = :n AND booking_id = :b', ['s' => $s, 'n' => $sn, 'b' => $bk]); }
    $ghost = [];
    $drop(TN_PHONE . '%');

    echo "\nD  one tap = one ticket\n";
    $sold = 0;
    $tap = static function (string $key, int $seats, mixed $pax) use (&$sold, $desk, $run, $staff): array {
        return SaleOnce::run($run . $key, (int) $staff['id'], ['tix2', $key], static function () use (&$sold, $desk, $seats, $pax): array { $sold++; return $desk('Tix2 Buyer', $seats, $pax); }, ['seats' => $seats]);
    };
    $with = [['name' => ''], ['name' => 'Sita Thapa']];
    $s1 = $tap('aaaa', 2, $with); $s2 = $tap('aaaa', 2, $with);
    check('same tap twice: the first ticket, with its people', $sold === 1 && $s1['pnr'] === $s2['pnr'] && !empty($s2['replayed']) && $s2['people'] === $s1['people'] && $s1['people'][1]['name'] === 'Sita Thapa', js($s2['people'] ?? null));
    $sold = 0; $t1 = $tap('bbbb', 3, null); $t2 = null;
    check('no names sent: exactly as before', $names($t1) === ['Tix2 Buyer', 'Tix2 Buyer (2)', 'Tix2 Buyer (3)'], js($names($t1)));
    $e = refusal(static function () use (&$t2, $tap, $with): void { $t2 = $tap('bbbb', 3, $with); });
    check('the name typed only after a lost answer: still the first ticket, never "another one?"', $e === '' && $sold === 1 && $t2['pnr'] === $t1['pnr'] && $t2['people'][1]['filler'] === true, $e);
    $x = null; try { $tap('aaaa', 3, $with); } catch (SaleAlreadyDone $ex) { $x = $ex; }
    check('another seat count: the desk is told who is on the first ticket', $x !== null && array_column($x->first['people'] ?? [], 'name') === ['Tix2 Buyer', 'Sita Thapa'] && !isset($x->first['phone']), js($x->first ?? null));

    echo "\nE  reading the names back never costs the ticket\n";
    $list = new ReflectionMethod('QuickTicket', 'people'); $list->setAccessible(true);
    check('the read is on its own: a booking without passengers = an empty list', $list->invoke(null, 0, '', '') === []);
    $pdoP = null; foreach ((new ReflectionClass('Database'))->getProperties(ReflectionProperty::IS_STATIC) as $rp) { $rp->setAccessible(true); if ($rp->isInitialized() && $rp->getValue() instanceof PDO) { $pdoP = $rp; } }
    if ($pdoP === null) { echo "  (skipped: a failed read - no handle to swap)\n"; }
    else {
        $real = $pdoP->getValue(); $pdoP->setValue(null, (new ReflectionClass('PDO'))->newInstanceWithoutConstructor());
        try { $broken = $list->invoke(null, (int) $t1['bookingId'], '', ''); } catch (Throwable $ex) { $broken = get_class($ex) . $ex->getMessage(); } finally { $pdoP->setValue(null, $real); }
        check('a failed read gives an empty list, never an error after the sale', $broken === [], js($broken));
    }

    echo "\nF  the edit link after the sale\n";
    $f = $t1; $rf = $rows($f); $fid = (int) $f['bookingId'];
    $view = child(['pnr' => $f['pnr']]);
    check('the link target is there: the name box of the first passenger', substr_count($view, 'id="qe-name"') === 1 && str_contains($view, 'value="Tix2 Buyer (2)"'), substr(trim(strip_tags($view)), 0, 160));
    $rev0 = (int) Database::scalar('SELECT reissue_count FROM tickets WHERE booking_id = :b', ['b' => $fid], 0);
    $msg0 = (int) Database::scalar('SELECT COUNT(*) FROM message_logs WHERE booking_id = :b', ['b' => $fid], 0);
    $post = static fn(string $two, string $three): array => ['action' => 'edit_passenger', 'booking_id' => (string) $fid, 'reason' => '', 'pax' => [
        $rf[0]['id'] => ['name' => 'Tix2 Buyer'], $rf[1]['id'] => ['name' => $two], $rf[2]['id'] => ['name' => $three]]];
    $o = child(['pnr' => $f['pnr'], 'post' => $post('Tix2 Sita', 'Tix2 Gita')]);
    $aud = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE id > :i AND action = 'booking.edit_passenger' AND entity_id = :p", ['i' => $audit0, 'p' => $f['pnr']], 0);
    $rev = (int) Database::scalar('SELECT reissue_count FROM tickets WHERE booking_id = :b', ['b' => $fid], 0) - $rev0;
    $msg = (int) Database::scalar('SELECT COUNT(*) FROM message_logs WHERE booking_id = :b', ['b' => $fid], 0) - $msg0;
    check('two names in one Save: both stored', $names($f) === ['Tix2 Buyer', 'Tix2 Sita', 'Tix2 Gita'], js($names($f)) . substr(trim(strip_tags($o)), 0, 200));
    check('... one audit row, one corrected ticket, at most one notice', $aud === 1 && $rev === 1 && $msg <= 1, "audit $aud rev $rev msg $msg");
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
}

echo "\nG  the pages\n";
$src = static fn(string $f): string => str_replace("\r", '', (string) file_get_contents($root . '/' . $f));
$tpl = $src('app.template.html'); $gd = $src('admin/_guard.php'); $qp = $src('admin/quick-ticket.php'); $so = $src('includes/saleonce.php'); $ta = $src('assets/js/45-ticket-acts.js');
$i46 = strpos($tpl, '<script defer src="/assets/js/46-pals.js?v='); $i43 = strpos($tpl, '<script defer src="/assets/js/43-onetap.js?v=');
check('the customer page loads 46-pals.js before the card, same stamp', $i46 !== false && $i46 < $i43 && substr($tpl, $i46 + 43, 9) === substr($tpl, $i43 + 45, 9), substr($tpl, (int) $i46, 60));
check('every staff page loads it in the head', str_contains($gd, "admin_asset_url('assets/js/46-pals.js')"));
check('Quick Ticket reads SHGPals only inside palsBox() and draws the row when the file is there', substr_count($qp, 'window.SHGPals') === 2 && str_contains($qp, "if (!pals && window.SHGPals && \$('#qtPals'))") && str_contains($qp, "document.addEventListener('DOMContentLoaded', summary);") && str_contains($qp, '<div id="qtPals"></div>'));
check('... sends, shows, drops and empties the names', str_contains($qp, 'passengers: palRows() || undefined') && str_contains($qp, "'साथी · With: ' + withThem.join(', ')") && str_contains($qp, 'pals.drop(j.fields.first.people)') && substr_count($qp, 'if (pals) pals.clear();') === 2 && str_contains($qp, "esc(d.adminUrl + '#qe-name')"));
$key = substr($ta, (int) strpos($ta, 'function saleKey('), 300);
$api = $src('api/quick-ticket.php'); $det = substr($api, (int) strpos($api, 'chosen by the desk; never the berth numbers'), 700);
check('names are neither in the sale key nor in what makes "another sale"', !str_contains($key, 'passengers') && $det !== '' && !str_contains($det, 'passengers'));
$css = $src('assets/css/onetap.css');
check('the row goes away once the ticket is out', str_contains($css, '.ot.is-done .ot-pals{display:none!important}'));

$node = trim((string) @shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));
$node = $node === '' ? '' : (string) strtok($node, "\r\n");
if ($node === '') { echo "\n  (skipped: no node - tests/tix2-pals-check.js)\n"; }
else {
    $o = []; $rc = 1;
    exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/tix2-pals-check.js') . ' 2>&1', $o, $rc);
    foreach ($o as $line) { if (str_starts_with($line, '  FAIL')) { echo $line . "\n"; } }
    check('the browser side (tests/tix2-pals-check.js)', $rc === 0, trim((string) end($o)));
    echo '        ' . trim((string) end($o)) . "\n";
}

echo "\n" . ($fail === 0 ? 'ALL PASS' : 'FAILED') . " - $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
