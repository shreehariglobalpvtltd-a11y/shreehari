<?php
/** st1-self-ticket-test.php (28 Dec 2026) - the ticket link, the counter's WiFi and QR key, the family's page, taking a phone off a bus. Test databases only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test') && DB_NAME !== 'shari_pos') { exit("Refusing to run: not a test database.\n"); }
foreach (['fare', 'seats', 'boarding', 'ticket', 'booking', 'quickticket', 'counterdesk', 'agentwallet', 'gpstrackers', 'gpsloggerprofile', 'gpscenter'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
$pass = $fail = 0;
function check(string $l, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . ($ok ? '' : ' - ' . substr(is_string($x) ? $x : (string) json_encode($x, 256), 0, 400)) . "\n"; }
$port = 8961; $log = tempnam(sys_get_temp_dir(), 'st1');
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', dirname(__DIR__), dirname(__DIR__, 2) . '/shari-desktop/test/router.php'], [1 => ['file', $log, 'w'], 2 => ['file', $log, 'w']], $pipes);
$ses = [];
/** one browser per $who, with its cookies and its form token */
function hit(string $who, string $path, ?array $post = null, bool $form = false): array {
    global $ses, $port; $s = &$ses[$who]; $s ??= ['jar' => tempnam(sys_get_temp_dir(), 'stj'), 'csrf' => ''];
    $c = curl_init("http://127.0.0.1:$port$path"); $h = ['X-CSRF-Token: ' . $s['csrf']];
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $s['jar'], CURLOPT_COOKIEFILE => $s['jar'], CURLOPT_TIMEOUT => 60]);
    if ($post !== null) { if (!$form) { $h[] = 'Content-Type: application/json'; } curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $form ? http_build_query($post) : json_encode($post)]); }
    curl_setopt($c, CURLOPT_HTTPHEADER, $h); $b = (string) curl_exec($c); $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    return ['code' => $code, 'body' => $b, 'j' => (array) json_decode($b, true)];
}
$tok = static function (string $who): void { global $ses; $r = hit($who, '/api/csrf.php'); $ses[$who]['csrf'] = (string) ($r['j']['data']['csrf'] ?? ''); };
$wipe = static function (): void { Database::query('DELETE FROM rate_limits'); };
$PH = '91000611';
$tidy = static function () use ($PH): void {
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE contact_phone LIKE '%$PH%'") as $b) { try { Seats::releaseBooking((int) $b['id']); } catch (Throwable $e) {} Database::delete('bookings', 'id = :b', ['b' => (int) $b['id']]); }
    Database::query("DELETE FROM kv_store WHERE kscope = 'counter_wifi'"); Database::query("DELETE FROM gps_trackers WHERE label = 'Bus phone - OwnTracks' AND bus_id = (SELECT MIN(id) FROM buses WHERE is_active = 1)");
};
$advWas = Settings::getBool('advance_pay_on', false); $A = (int) Database::scalar("SELECT id FROM admins WHERE is_active = 1 AND role = 'superadmin' ORDER BY id LIMIT 1"); $AG = null;
$_SESSION[ADMIN_SESSION_KEY] = ['id' => $A, 'username' => 'x', 'full_name' => 'x', 'role' => 'superadmin', 'permissions' => [], 'last_seen' => time()];
if (!Database::exists("SELECT 1 FROM admins WHERE full_name = 'St Agent'")) { AgentWallet::createAgent('St Office', '9100061190', 'org', '', '', 1); AgentWallet::createAgent('St Agent', '9100061191', 'person', '', '', 1); AgentWallet::resequenceAgentCodes(1); }
$i = (int) Database::scalar("SELECT id FROM admins WHERE full_name = 'St Agent'", [], 0); $AG = $i > 0 ? ['id' => $i, 'code' => (string) AgentWallet::agentCodeLabel($i)] : null;
check('an agent with a code is there to test with', $AG !== null);
try {
    for ($i = 0; $i < 40 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(150000); }
    try { $wipe(); } catch (Throwable $e) { $wipe = static function (): void {}; }
    $tidy(); Settings::set('advance_pay_on', '0', 'bool'); Settings::flush();
    /* the page */
    $p = hit('c', '/b/MSA'); check('a counter\'s link opens, with the picture and words for Facebook', $p['code'] === 200 && str_contains($p['body'], 'og:image') && str_contains($p['body'], '"src":"link:msa"') && str_contains($p['body'], 'Mehsana'), $p['code'] . substr($p['body'], 0, 200));
    check('the plain link and an unknown code open too', hit('c', '/b')['code'] === 200 && str_contains(hit('c', '/b/NOPE9')['body'], '"src":"link:web"'));
    check('nothing from the address is written into the page', !str_contains(hit('c', '/b?c=' . rawurlencode('"><script>x1'))['body'], '<script>x1') && !str_contains(hit('c', '/b/MSA?name=Zebra%20Person')['body'], 'Zebra'));
    $tok('c'); $q = ['action' => 'customer_plan', 'direction' => 'toNepal', 'date' => '', 'boarding' => 'Mehsana', 'seats' => 1]; $r = hit('c', '/api/quick-ticket.php', $q); $P = $r['j']['data'] ?? [];
    check('a plan with nothing chosen: a day, a pickup, a price', $r['code'] === 200 && ($P['fare']['total'] ?? 0) > 0 && count($P['stops'] ?? []) > 0, $r['body']);
    $sell = static fn(string $who, array $x, array $P): array => hit($who, '/api/quick-ticket.php', $x + ['action' => 'customer_sell', 'country' => 'IN', 'seats' => 1, 'direction' => $P['direction'], 'date' => $P['date'], 'boarding' => explode(' @ ', (string) $P['boarding'])[0], 'expect' => ['date' => $P['date'], 'direction' => $P['direction'], 'boardingCode' => $P['boardingCode'], 'seats' => $P['seatCount'], 'total' => $P['fare']['total']]]);
    $s = $sell('c', ['name' => 'Link Pax', 'phone' => $PH . '01', 'ad' => ['src' => 'link:msa']], $P); $S = $s['j']['data'] ?? [];
    check('name and number: a ticket with a berth', $s['code'] === 200 && ($S['status'] ?? '') === 'confirmed' && count($S['seats'] ?? []) === 1, $s['body']);
    check('its own page and the family\'s link come with it', str_contains((string) ($S['ticketPage'] ?? ''), 'ticket/view.php?code=') && str_contains((string) ($S['familyLink'] ?? ''), 'track.php?pnr='), $S['ticketPage'] ?? '');
    check('without a name, or with a short number: refused', $sell('c', ['name' => '', 'phone' => $PH . '02'], $P)['code'] >= 400 && $sell('c', ['name' => 'Ab', 'phone' => '12345'], $P)['code'] >= 400);
    /* the POS sees it, and where it came from */
    hit('o', '/__as?id=' . $A); $b = hit('o', '/api/pos-seats.php?stops=1&date=' . $P['date'] . '&dir=' . $P['direction'] . '&sid=' . $P['scheduleId'])['j']['data'] ?? []; $me = array_values(array_filter($b['pax'] ?? [], static fn(array $x): bool => $x['pnr'] === ($S['pnr'] ?? '-')))[0] ?? [];
    check('the POS board shows it: online, by the link MSA, to pay', ($me['by'] ?? '') === 'online' && ($me['lnk'] ?? '') === 'MSA' && $me['due'] > 0, $me);
    /* an agent's link */
    if ($AG !== null) {
        $g = hit('g', '/b/' . $AG['code']); $tok('g'); preg_match('/"agent":"([^"]*)"/', $g['body'], $m); check('an agent\'s link knows the agent', $m[1] !== '', $m);
        $s2 = $sell('g', ['name' => 'Agent Pax', 'phone' => $PH . '03', 'agentCode' => $m[1], 'ad' => ['src' => 'link:x']], $P); $sold = (int) Database::scalar('SELECT sold_by_admin_id FROM bookings WHERE pnr = :p', ['p' => $s2['j']['data']['pnr'] ?? ''], 0); check('...and the ticket is that agent\'s', $sold === $AG['id'], [$sold, $AG, $s2['body']]);
        hit('a', '/__as?id=' . $AG['id']); $u = hit('a', '/api/pos-setup.php')['j']['data'] ?? []; check('the agent\'s POS gives the agent\'s own code, and no WiFi password', ($u['agentCode'] ?? '') === $m[1] && !str_contains((string) json_encode($u), '"wifi"'), $u['agentCode'] ?? '?');
    }
    /* somebody signed in on the website cuts a ticket for another number */
    $u = Database::fetch("SELECT id, phone FROM users WHERE phone REGEXP '^[6-9][0-9]{9}$' LIMIT 1");
    if ($u !== null) { $x = QuickTicket::sellCustomer(['name' => 'Mother Pax', 'phone' => $PH . '09', 'country' => 'IN', 'forOther' => true, 'seats' => 1, 'direction' => $P['direction'], 'date' => $P['date'], 'boarding' => explode(' @ ', (string) $P['boarding'])[0]], $u); check('...the ticket goes to the number typed', $x['phone'] === $PH . '09', $x['phone']); }
    check('the page says it may be for another', str_contains($p['body'], 'forOther: true'));
    /* the advance rule is the website's own */
    Settings::set('advance_pay_on', '1', 'bool'); Settings::flush(); $tok('d'); $P2 = hit('d', '/api/quick-ticket.php', $q)['j']['data'] ?? []; $s3 = $sell('d', ['name' => 'Advance Pax', 'phone' => $PH . '04', 'advance' => (string) ($P2['advance']['min'] ?? 0)], $P2)['j']['data'] ?? [];
    check('advance on: the berth waits for the money, with the pay page', ($s3['status'] ?? '') === 'pending' && ($s3['ticketPage'] ?? 'x') === '' && str_contains((string) ($s3['customer']['pay']['url'] ?? ''), 'pay'), $s3['customer']['pay'] ?? $s3);
    /* r1 (30 Dec 2026): the passenger chooses the sum on the link - what is asked, what is left, what is refused */
    $minWas = Settings::getInt('advance_pay_min', 100); Settings::set('advance_pay_min', '500', 'int'); Settings::flush();
    $row = static fn(string $ph): array => (array) Database::fetch("SELECT * FROM bookings WHERE contact_phone LIKE '%$ph' ORDER BY id DESC LIMIT 1"); $T = (float) $P2['fare']['total'];
    foreach (['500' => '11', '1000' => '12', '777' => '13'] as $a => $n) {
        $tok('v' . $n); $r = $sell('v' . $n, ['name' => 'Adv Pax', 'phone' => $PH . $n, 'advance' => (string) $a], $P2); $k = $row($PH . $n);
        $ask = $k ? (array) Database::fetchAll('SELECT amount FROM payments WHERE booking_id = :b', ['b' => $k['id']]) : [];
        check("advance $a: kept, and one money row asks for just that", $r['code'] === 200 && (float) ($k['advance_amount'] ?? 0) === (float) $a && count($ask) === 1 && (float) $ask[0]['amount'] === (float) $a && (float) $k['total_amount'] === $T, [$r['body'], $k, $ask]);
    }
    $tok('v14'); $r = $sell('v14', ['name' => 'Adv Pax', 'phone' => $PH . '14', 'advance' => '499'], $P2); check('advance 499 (under 500): refused, no booking', $r['code'] >= 400 && $row($PH . '14') === [], $r['body']);
    $tok('v15'); $r = $sell('v15', ['name' => 'Adv Pax', 'phone' => $PH . '15', 'advance' => (string) (int) $T], $P2); $k = $row($PH . '15'); $ask = $k ? Database::fetchAll('SELECT amount FROM payments WHERE booking_id = :b', ['b' => $k['id']]) : []; check('the whole fare: an ordinary full online sale', $r['code'] === 200 && (float) ($k['advance_amount'] ?? 0) === 0.0 && count($ask) === 1 && (float) $ask[0]['amount'] === $T, [$r['body'], $k, $ask]);
    $dbl = (int) Database::scalar('SELECT COUNT(*) FROM (SELECT s.schedule_id, s.seat_no FROM booking_seats s JOIN bookings k ON k.id = s.booking_id WHERE k.status IN (\'pending\',\'confirmed\') AND s.schedule_id = :s GROUP BY s.schedule_id, s.seat_no HAVING COUNT(*) > 1) x', ['s' => $P2['scheduleId']]); check('no berth of that bus is sold twice', $dbl === 0, $dbl);
    Settings::set('advance_pay_min', (string) $minWas, 'int');
    Settings::set('advance_pay_on', '0', 'bool'); Settings::flush();
    /* the family's page */
    $t = hit('f', (string) parse_url((string) $S['familyLink'], PHP_URL_PATH) . '?' . parse_url((string) $S['familyLink'], PHP_URL_QUERY) . '&lang=ne'); check('the family sees how many travel, no name and no number', $t['code'] === 200 && preg_match('/1 (जना|person|लोग)/u', $t['body']) === 1 && !str_contains($t['body'], 'Link Pax') && !str_contains($t['body'], $PH), $t['code'] . ' name:' . (int) str_contains($t['body'], 'Link Pax') . ' phone:' . (int) str_contains($t['body'], $PH) . ' ' . substr($t['body'], max(0, (int) strpos($t['body'], str_contains($t['body'], 'Link Pax') ? 'Link Pax' : 'जाने यात्रु') - 160), 330));
    $c = hit('o', '/api/pos-act.php?pnr=' . rawurlencode($S['pnr']))['j']['data']['share'] ?? []; check('the POS has the family\'s message, without the ticket\'s key', str_contains((string) ($c['family'] ?? ''), 'track.php') && !str_contains((string) $c['family'], 'view.php'), $c);
    /* the counter's WiFi */
    $tok('o'); $k = 'abcdef0123456789'; $w = hit('o', '/api/pos-desk.php', ['code' => 'MSA', 'wifi' => ['do' => 'first', 's' => 'SHG Guest', 'p' => 'pass;"word', 'k' => $k]]); check('the office saves a counter\'s WiFi', $w['code'] === 200 && CounterDesk::wifi('MSA') === ['s' => 'SHG Guest', 'p' => 'pass;"word', 'k' => $k], $w['body']);
    check('a short password and a wrong key are refused', hit('o', '/api/pos-desk.php', ['code' => 'MSA', 'wifi' => ['s' => 'x', 'p' => 'short', 'k' => $k]])['code'] === 422 && hit('o', '/api/pos-desk.php', ['code' => 'MSA', 'wifi' => ['s' => 'x', 'p' => '', 'k' => 'A B']])['code'] === 422);
    $sv = static fn(string $do, string $s, string $p, string $key): array => hit('o', '/api/pos-desk.php', ['code' => 'MSA', 'wifi' => ['do' => $do, 's' => $s, 'p' => $p, 'k' => $key]])['j']['data']['wifi'] ?? []; $k2 = 'zzzzzzzzzz111111';
    check('a second device with an old copy changes nothing', $sv('first', '', '', $k2) === CounterDesk::wifi('MSA') && CounterDesk::wifi('MSA')['s'] === 'SHG Guest' && CounterDesk::wifi('MSA')['k'] === $k);
    check('a WiFi edit keeps the poster\'s key; a new QR keeps the WiFi', $sv('edit', 'SHG 2', 'newpass99', $k2) === ['s' => 'SHG 2', 'p' => 'newpass99', 'k' => $k] && $sv('new', 'old', '', $k2) === ['s' => 'SHG 2', 'p' => 'newpass99', 'k' => $k2]); $sv('new', '', '', $k); $sv('edit', 'SHG Guest', 'pass;"word', $k);
    if ($AG !== null) { $tok('a'); check('an agent may not', hit('a', '/api/pos-desk.php', ['code' => 'MSA', 'wifi' => ['s' => 'evil', 'p' => '', 'k' => $k]])['code'] === 403 && CounterDesk::wifi('MSA')['s'] === 'SHG Guest'); }
    $st = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeee01'; hit('o', '/api/pos-jobs.php?desk=MSA&station=' . $st . '&kiosk=' . $k); $i = hit('q', '/api/pos-ask.php?c=MSA&k=' . $k); check('the passenger who scanned is told the WiFi', ($i['j']['data']['wifi'] ?? null) === ['s' => 'SHG Guest', 'p' => 'pass;"word'], $i['body']);
    $no = hit('q', '/api/pos-ask.php?c=MSA&k=' . strrev($k)); check('without the counter\'s code: nothing', $no['code'] === 503 && !str_contains($no['body'], 'Guest'), $no['body']);
    check('the public store does not give it', !str_contains(hit('q', '/api/kv.php?action=mget&keys=counter_wifi,MSA,settings')['body'], 'SHG Guest'));
    $id = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeee02'; Database::query("DELETE FROM pos_jobs WHERE uuid = '$id'"); $a1 = hit('q', '/api/pos-ask.php', ['c' => 'MSA', 'k' => $k, 'id' => $id, 'name' => 'Kiosk Pax', 'phone' => $PH . '05', 'dir' => 'toNepal', 'date' => $P['date'], 'stop' => 'Mehsana', 'seats' => 1]);
    hit('o', '/api/pos-jobs.php?desk=MSA&station=' . $st . '&kiosk=' . $k); hit('o', '/api/pos-jobs.php', ['action' => 'ask', 'uuid' => $id, 'desk' => 'MSA', 'ok' => true, 'pnr' => $S['pnr']]); $z = hit('q', '/api/pos-ask.php?c=MSA&id=' . $id); check('paid at the counter: the ticket opens on the same phone', $a1['code'] === 200 && ($z['j']['data']['state'] ?? '') === 'done' && str_contains((string) ($z['j']['data']['url'] ?? ''), 'ticket/view.php?code='), $a1['body'] . $z['body']);
    /* the bus's phone */
    $bus = (int) Database::scalar('SELECT MIN(id) FROM buses WHERE is_active = 1'); $con = GpsCenter::connect(['bus_id' => (string) $bus, 'kind' => 'phone'], $A, true, false); $qs = GpsLoggerProfile::query($con['trackerId']); $uid = (string) Database::scalar('SELECT device_uid FROM gps_trackers WHERE id = :i', ['i' => $con['trackerId']]);
    $h = hit('b', '/bus-phone.php?' . $qs); check('the phone\'s link opens and knows its bus', str_contains($h['body'], $uid), $h['code']); check('a changed link does not', !str_contains(hit('b', '/bus-phone.php?' . str_replace('sig=', 'sig=0', $qs))['body'], $uid));
    $gps = static fn(): array => hit('b', '/api/gps.php', ['id' => $uid, 'lat' => '23.588', 'lon' => '72.369', 'timestamp' => (string) time(), 'accuracy' => '12', 'speed' => '20'], true); check('its place is taken', $gps()['code'] === 200);
    $tok('o'); $d = hit('o', '/admin/gps-center.php', ['action' => 'detach', 'tracker_id' => $con['trackerId'], CSRF_TOKEN_NAME => $ses['o']['csrf']], true); $g2 = $gps(); check('taken off the bus: that phone is refused at once', $g2['code'] === 403, [$d['code'], $g2]);
    $con2 = GpsCenter::connect(['bus_id' => (string) $bus, 'kind' => 'phone'], $A, true, false); check('another phone gets another code', Database::scalar('SELECT device_uid FROM gps_trackers WHERE id = :i', ['i' => $con2['trackerId']]) !== $uid);
} catch (Throwable $e) { check('no crash', false, $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine()); }
finally { Settings::set('advance_pay_on', $advWas ? '1' : '0', 'bool'); try { $tidy(); } catch (Throwable $e) { echo '  tidy: ' . $e->getMessage() . "\n"; } proc_terminate($srv); foreach ($ses as $x) { @unlink($x['jar']); } }
echo "$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
