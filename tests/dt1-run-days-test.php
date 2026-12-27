<?php
/** dt1-run-days-test.php (27 Dec 2026) - which dates the bus runs (includes/rundays.php) and the pickup place colours. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test') && !in_array(DB_NAME, ['shari_pos', 'shari_bp1', 'shari_bp2'], true)) { exit("Refusing to run: not a test database.\n"); }
foreach (['fare', 'seats', 'boarding', 'fleet', 'schedulemaker', 'rundays'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . (!$ok && $x !== '' ? " - $x" : '') . "\n"; }
$today = todayISO(); $rid = (int) Database::scalar('SELECT id FROM routes WHERE is_active = 1 AND dep_time IS NOT NULL AND bus_id IS NOT NULL ORDER BY sort_order, id LIMIT 1', [], 0);
$keep = Settings::get(RunDays::KEY); $before = Database::fetchAll('SELECT id, is_blocked FROM schedules WHERE travel_date >= :t', ['t' => $today]);
$made = [];
$row = static fn(string $d): array => Database::fetch('SELECT * FROM schedules WHERE route_id = :r AND travel_date = :d AND slot = 1', ['r' => $rid, 'd' => $d]) ?? [];
$pick = static function (string $mode) use ($today): array { $o = []; for ($i = 0; $i < 62; $i++) { $d = addDaysISO($today, $i); if (RunDays::byMode($mode, $d)) { $o[] = $d; } } return $o; };
$snap = static fn(): string => md5((string) json_encode(Database::fetchAll('SELECT id, status, is_blocked, slot FROM schedules WHERE travel_date >= :t ORDER BY id', ['t' => $today])));
try {
    Database::delete('settings', 'skey = :k', ['k' => RunDays::KEY]); Settings::flush();
    check('no rule saved: the bus runs every day, as before', RunDays::rule()['mode'] === 'all' && RunDays::runs($today) && RunDays::runs('2027-02-14'));
    $plan0 = array_map(static fn(int $i): array => Fleet::planFor($rid, addDaysISO($today, $i)), range(0, 20));
    for ($i = 1; $i < 20; $i++) { $d = addDaysISO($today, $i); if ($row($d) === []) { $made[] = (int) Seats::schedule($rid, $d)['id']; } }
    $evens = array_values(array_filter(array_map(static fn(int $i): string => addDaysISO($today, $i), range(1, 19)), static fn(string $d): bool => (int) substr($d, 8) % 2 === 0));
    $odds  = array_values(array_filter(array_map(static fn(int $i): string => addDaysISO($today, $i), range(1, 19)), static fn(string $d): bool => (int) substr($d, 8) % 2 === 1));
    Database::update('schedules', ['is_blocked' => 0], 'route_id = :r AND travel_date > :t', ['r' => $rid, 't' => $today]);
    Database::update('schedules', ['is_blocked' => 1], 'id = :i', ['i' => (int) $row($odds[1])['id']]);     // the office closed one odd date by hand
    Database::update('schedules', ['is_blocked' => 1], 'id = :i', ['i' => (int) $row($evens[1])['id']]);    // and one even date
    $x = Database::insertIgnore('schedules', ['route_id' => $rid, 'travel_date' => $evens[0], 'slot' => 2, 'bus_id' => $row($evens[0])['bus_id'], 'total_seats' => 40, 'status' => 'scheduled', 'is_blocked' => 0]);
    $xId = (int) Database::scalar('SELECT id FROM schedules WHERE route_id = :r AND travel_date = :d AND slot = 2', ['r' => $rid, 'd' => $evens[0]], 0); if ($x > 0) { $made[] = $xId; }
    $s0 = $snap(); $bk0 = (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE status = 'confirmed'");

    $r = RunDays::save('odd', $pick('odd'), 62, 1);
    check('odd dates: every even date is closed, every odd one stays open', (int) $row($evens[0])['is_blocked'] === 1 && (int) $row($evens[2])['is_blocked'] === 1 && (int) $row($odds[0])['is_blocked'] === 0 && $r['closed'] > 0);
    check('an extra bus added by hand is left alone', (int) Database::scalar('SELECT is_blocked FROM schedules WHERE id = :i', ['i' => $xId]) === 0);
    check('nothing is cancelled and no ticket changes', (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE status = 'confirmed'") === $bk0 && (string) $row($evens[0])['status'] !== 'cancelled');
    $far = addDaysISO($today, 75); while ((int) substr($far, 8) % 2 === 1) { $far = addDaysISO($far, 1); }
    Database::delete('schedules', 'route_id = :r AND travel_date IN (:a, :b)', ['r' => $rid, 'a' => $far, 'b' => addDaysISO($far, 1)]);
    $f1 = Seats::schedule($rid, $far); $f2 = Seats::schedule($rid, addDaysISO($far, 1)); $made[] = (int) $f1['id']; $made[] = (int) $f2['id'];
    check('a date nobody has opened yet follows the rule when search makes it', (int) $f1['is_blocked'] === 1 && (int) $f2['is_blocked'] === ((int) substr($f2['travel_date'], 8) % 2 === 1 ? 0 : 1));
    Database::delete('schedules', 'id = :i', ['i' => (int) $f1['id']]);
    ScheduleMaker::ensureNextDays(Database::pdo(), 1, (int) round((strtotime($far) - strtotime($today)) / 86400));
    $n = $row($far); if ($n !== []) { $made[] = (int) $n['id']; }
    check('and so does the nightly job', (int) ($n['is_blocked'] ?? 0) === 1);
    foreach (Database::fetchAll('SELECT id FROM schedules WHERE travel_date = :d', ['d' => $far]) as $z) { $made[] = (int) $z['id']; }

    $p = $pick('odd'); $p[] = $evens[2]; $p = array_values(array_diff($p, [$odds[0]]));
    RunDays::save('odd', $p, 62, 1);
    check('single dates: one even date opened, one odd date closed', (int) $row($evens[2])['is_blocked'] === 0 && (int) $row($odds[0])['is_blocked'] === 1 && RunDays::rule()['on'] === [$evens[2]] && RunDays::rule()['off'] === [$odds[0]]);
    check('a date the office closed by hand stays closed', (int) $row($odds[1])['is_blocked'] === 1);
    RunDays::save('all', $pick('all'), 62, 1);
    Database::delete('schedules', 'travel_date >= :d AND id IN (' . implode(',', array_map('intval', array_slice($made, -20) ?: [0])) . ')', ['d' => $far]);
    check('back to every day: exactly the picture from before', $snap() === $s0);
    check('and the same bus on each date', array_map(static fn(int $i): array => Fleet::planFor($rid, addDaysISO($today, $i)), range(0, 20)) === $plan0);
    try { RunDays::save('weekly', [], 62, 1); check('an unknown pattern is refused', false); } catch (RuntimeException $e) { check('an unknown pattern is refused', true); }

    /* colours */
    $src = static fn(string $f): string => str_replace("\r", '', (string) file_get_contents(ROOT_PATH . '/' . $f));
    $css = []; foreach (Boarding::PLACE_COLOURS as $i => $c) { $css[] = str_contains(strtolower($src('admin/seatmap.php')), '.stop-c' . $i . '{--stop-c:' . strtolower($c[0])); }
    check('the chalani uses the seat map\'s own colours', !in_array(false, $css, true));
    check('eight places next to each other are eight colours', count(array_unique(array_column(array_map([Boarding::class, 'placeColour'], range(1, 8)), 0))) === 8 && Boarding::placeColour(9) === Boarding::placeColour(1) && Boarding::placeColour(0)[0] === '#475569');
    check('the picture never says PAID for an advance alone', str_contains($src('includes/chalanipng.php'), "(\$mode === 'boarding' ? 'ADV' : 'PAID')") && str_contains($src('includes/chalanipng.php'), "'DUE ' . number_format"));
    $lum = static function (string $h): float { $v = array_map(static fn(string $x): float => ($c = hexdec($x) / 255) <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4, str_split(substr($h, 1), 2)); return 0.2126 * $v[0] + 0.7152 * $v[1] + 0.0722 * $v[2]; };
    check('white on every strong colour and dark on every tint can be read (4.5 : 1)', array_filter(Boarding::PLACE_COLOURS, static fn(array $c): bool => 1.05 / ($lum($c[0]) + 0.05) < 4.5 || ($lum($c[1]) + 0.05) / ($lum('#101A2C') + 0.05) < 4.5) === [], json_encode(array_map(static fn(array $c): float => round(1.05 / ($lum($c[0]) + 0.05), 2), Boarding::PLACE_COLOURS)));
} catch (Throwable $e) { check('no error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()); }
finally {
    foreach (array_unique($made) as $i) { Database::delete('schedules', 'id = :i', ['i' => $i]); }
    foreach ($before as $b) { Database::update('schedules', ['is_blocked' => (int) $b['is_blocked']], 'id = :i', ['i' => (int) $b['id']]); }
    Database::delete('settings', 'skey = :k', ['k' => RunDays::KEY]); if (is_array($keep)) { Settings::set(RunDays::KEY, json_encode($keep), 'json', 'booking', false); }
}
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
