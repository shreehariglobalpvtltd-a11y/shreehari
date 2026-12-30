<?php
/** fb1-fare-book-test.php (30 Dec 2026) - fares up and down: the look, the Save, the history, sold tickets untouched, who may. Test databases only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test')) { exit("Refusing to run: not a test database.\n"); }
foreach (['farebook', 'booking', 'quickticket', 'counterdesk', 'agentwallet'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
$pass = $fail = 0;
function check(string $l, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . ($ok ? '' : ' - ' . substr(is_string($x) ? $x : (string) json_encode($x, JSON_UNESCAPED_UNICODE), 0, 400)) . "\n"; }
function refused(callable $f): bool { try { $f(); return false; } catch (RuntimeException $e) { return !($e instanceof PDOException); } }
$A = (int) Database::scalar("SELECT id FROM admins WHERE is_active = 1 AND role = 'superadmin' ORDER BY id LIMIT 1");
$_SESSION[ADMIN_SESSION_KEY] = ['id' => $A, 'username' => 'x', 'full_name' => 'x', 'role' => 'superadmin', 'permissions' => [], 'last_seen' => time()];
$put = static function (array $in) use ($A): int { return FareBook::save($in, FareBook::check($in)['token'], $A); };
$snapS = Database::fetchAll('SELECT id, fare FROM route_stops'); $snapT = Database::fetchAll("SELECT skey, svalue FROM settings WHERE skey IN ('fare_to_nepal','fare_to_india','main_fares','cabin_pricing')"); $snapD = Database::fetchAll('SELECT id, fare_override FROM schedules WHERE fare_override IS NOT NULL');
$money = static fn(): string => (string) json_encode([Database::fetch('SELECT COUNT(*) c, SUM(total_amount) s FROM bookings'), Database::fetch('SELECT COUNT(*) c, SUM(amount) s FROM payments')]);
$date = '';
try {
    $now = FareBook::now(); $s = $now['stops']['toNepal'][0]; $r = array_values(array_filter(QuickTicket::routes(), static fn(array $x): bool => $x['direction'] === 'toNepal'))[0]; $m0 = $money();
    check('the page knows the pickups and the fares', count($now['stops']['toNepal']) > 1 && $now['dir']['toNepal'] > 0 && $now['cabin']['single'] > 0, $now);
    $old = $s['fare'] ?? $now['dir']['toNepal']; $new = $old + 150.0; $stop = (string) Database::scalar('SELECT stop_name FROM route_stops WHERE id = :i', ['i' => $s['id']]);
    $in = ['stops' => [$s['id'] => (string) $new]]; $c = FareBook::check($in);
    check('looking shows old and new, and changes nothing', count($c['rows']) === 1 && $c['rows'][0]['new'] === $new && (float) (Fare::stopFare((int) $r['id'], $stop, null) ?? $now['dir']['toNepal']) === (float) $old, $c);
    check('a fare that is no fare is refused', refused(static fn() => FareBook::check(['stops' => [$s['id'] => '5']])) && refused(static fn() => FareBook::check(['stops' => [$s['id'] => 'abc']])) && refused(static fn() => FareBook::check(['dir' => ['toNepal' => '']])) && refused(static fn() => FareBook::check(['dir' => ['toNepal' => '-2200']])));
    check('220 for 2200 is asked about', FareBook::check(['stops' => [$s['id'] => '220']])['rows'][0]['big'] === true && $c['rows'][0]['big'] === false);
    check('nothing changed: refused', refused(static fn() => FareBook::save(['stops' => [$s['id'] => (string) ($s['fare'] ?? '')]], 'x', $A)));
    $put($in); check('saved: that pickup costs the new fare', Fare::stopFare((int) $r['id'], $stop, null) === $new, Fare::stopFare((int) $r['id'], $stop, null));
    check('the same Save twice is refused', refused(static fn() => FareBook::save($in, $c['token'], $A)));
    $h = FareBook::history(1)[0] ?? []; check('it is in the history, old and new', ($h['lines'][0]['new'] ?? 0) === $new, $h);
    $put(['stops' => [$s['id'] => '']]); check('emptied: the direction\'s fare again', Fare::stopFare((int) $r['id'], $stop, null) === null);
    $put(['dir' => ['toNepal' => (string) ($now['dir']['toNepal'] + 50)]]); check('the direction\'s fare, where the old override is read too', Fare::dirFares()['toNepal'] === $now['dir']['toNepal'] + 50 && Fare::dirFares()['toIndia'] === $now['dir']['toIndia'], Fare::dirFares());
    $put(['cabin' => ['single' => (string) ($now['cabin']['single'] + 100)]]); check('a private cabin, the other one stays', (float) Settings::getArray('cabin_pricing')['private']['single_1pax']['offline'] === $now['cabin']['single'] + 100 && (float) (Settings::getArray('cabin_pricing')['private']['double_2pax']['offline'] ?? 0) === $now['cabin']['double'], Settings::getArray('cabin_pricing')['private']);
    /* by date */
    for ($i = 3; $i < 60; $i++) { $d = addDaysISO(todayISO(), $i); $sc = Seats::schedule((int) $r['id'], $d); if ((int) $sc['is_blocked'] === 0 && $sc['status'] === 'scheduled') { $date = $d; break; } }
    check('a day with a bus to test on', $date !== '');
    $q = ['name' => 'Fare Pax', 'phone' => '9100061301', 'country' => 'IN', 'gender' => 'Male', 'seats' => 1, 'direction' => 'toNepal', 'date' => $date, 'boarding' => $stop, 'pay' => 'cash']; $staff = Auth::admin() ?? $_SESSION[ADMIN_SESSION_KEY];
    $one = QuickTicket::sell($q, $staff); $was = (float) $one['total'];
    $dy = ['days' => ['dir' => 'toNepal', 'from' => $date, 'to' => $date, 'fare' => '2750']]; $c = FareBook::check($dy); check('by date: it says how many berths are sold', ($c['rows'][0]['sold'] ?? 0) >= 1, $c);
    $put($dy); $two = QuickTicket::sell(['phone' => '9100061302'] + $q, $staff); check('the next ticket of that bus costs the new fare', (float) $two['total'] === 2750.0, $two['total']);
    check('the ticket sold before keeps its fare', (float) Database::scalar('SELECT total_amount FROM bookings WHERE id = :i', ['i' => $one['bookingId']]) === $was);
    $n = $sc = Seats::schedule((int) $r['id'], addDaysISO($date, 2)); check('another date is not touched', $n['fare_override'] === null);
    $st = FareBook::check(['days' => ['dir' => 'toNepal', 'from' => $date, 'to' => $date, 'fare' => '2600']]); QuickTicket::sell(['phone' => '9100061303'] + $q, $staff);
    check('a ticket sold between the look and the Save stops it', refused(static fn() => FareBook::save(['days' => ['dir' => 'toNepal', 'from' => $date, 'to' => $date, 'fare' => '2600']], $st['token'], $A)));
    $put(['days' => ['dir' => 'toNepal', 'from' => $date, 'to' => $date, 'fare' => '']]); check('emptied: normal again', Seats::scheduleById((int) $c['rows'][0]['id'])['fare_override'] === null);
    check('yesterday, and dates the wrong way round: refused', refused(static fn() => FareBook::check(['days' => ['from' => addDaysISO(todayISO(), -1), 'to' => $date, 'fare' => '2000']])) && refused(static fn() => FareBook::check(['days' => ['from' => $date, 'to' => todayISO(), 'fare' => '2000']])));
} catch (Throwable $e) { check('no crash', false, $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine()); }
finally {
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE contact_phone LIKE '%91000613%'") as $b) { try { Seats::releaseBooking((int) $b['id']); } catch (Throwable $e) {} Database::delete('bookings', 'id = :i', ['i' => $b['id']]); }
    foreach ($snapS as $x) { Database::update('route_stops', ['fare' => $x['fare']], 'id = :i', ['i' => $x['id']]); }
    foreach ($snapT as $x) { Database::update('settings', ['svalue' => $x['svalue']], 'skey = :k', ['k' => $x['skey']]); }
    Database::query('UPDATE schedules SET fare_override = NULL WHERE fare_override IS NOT NULL'); foreach ($snapD as $x) { Database::update('schedules', ['fare_override' => $x['fare_override']], 'id = :i', ['i' => $x['id']]); }
}
echo "$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
