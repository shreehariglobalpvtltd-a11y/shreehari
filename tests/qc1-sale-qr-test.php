<?php
/** qc1-sale-qr-test.php (2 Jan 2027) - sealed ticket QR codes and the brake on unpaid bookings. Test databases only; --http=URL. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
foreach (['seats', 'agentwallet', 'counterdesk', 'salecode'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
if (stripos(DB_NAME, 'test') === false) { exit("Refusing: not a test database.\n"); }
$H = ''; foreach ($argv as $a) { if (str_starts_with($a, '--http=')) { $H = substr($a, 7); } } if ($H === '') { exit("needs --http=\n"); }
$pass = 0; $fail = 0; $PH = '91000818';
function check(string $n, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ok    ' : '  FAIL  ') . $n . ($ok ? '' : ' - ' . mb_substr(is_string($x) ? $x : (string) json_encode($x, 256), 0, 350)) . "\n"; }
function go(string $jar, string $p, ?array $in = null): array { global $H; static $t = []; if ($in !== null && !isset($t[$jar])) { $t[$jar] = (string) (json_decode(go($jar, '/api/csrf.php')[1], true)['data']['csrf'] ?? ''); } $c = curl_init($H . $p); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar, CURLOPT_TIMEOUT => 60] + ($in !== null ? [CURLOPT_POST => 1, CURLOPT_POSTFIELDS => json_encode($in), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $t[$jar]]] : [])); $r = (string) curl_exec($c); return [(int) curl_getinfo($c, CURLINFO_HTTP_CODE), $r]; }
$jar = static fn(): string => (string) tempnam(sys_get_temp_dir(), 'qc');
$tidy = static function () use ($PH): void { foreach (Database::fetchAll("SELECT id FROM bookings WHERE contact_phone LIKE '%$PH%'") as $b) { $i = ['b' => (int) $b['id']]; try { Seats::releaseBooking($i['b']); } catch (Throwable) {} foreach (['tickets', 'payments', 'booking_passengers', 'booking_seats', 'booking_legs'] as $t) { Database::delete($t, 'booking_id = :b', $i); } Database::delete('bookings', 'id = :b', $i); } Database::query('DELETE FROM rate_limits'); };
$keys = "'advance_pay_on','allow_cod','cod_otp_on','public_unpaid_hour','public_unpaid_day'"; $was = Database::fetchAll("SELECT * FROM settings WHERE skey IN ($keys)");
$sell = static function (string $j, string $ph, array $x = []): array { Database::query('DELETE FROM rate_limits'); $p = json_decode(go($j, '/api/quick-ticket.php', ['action' => 'customer_plan', 'direction' => 'toNepal', 'date' => '', 'boarding' => '', 'seats' => 1])[1], true)['data'];
    [$c, $r] = go($j, '/api/quick-ticket.php', $x + ['action' => 'customer_sell', 'name' => 'Qc Pax', 'phone' => $ph, 'country' => 'IN', 'seats' => 1, 'direction' => 'toNepal', 'date' => $p['date'], 'boarding' => explode(' @ ', $p['boarding'])[0], 'forOther' => true]); return [$c, json_decode($r, true)]; };
$id = 0;
try {
    $tidy(); foreach (['advance_pay_on' => '0', 'allow_cod' => '1', 'cod_otp_on' => '0'] as $k => $v) { Settings::set($k, $v, 'bool'); } Database::run("DELETE FROM settings WHERE skey LIKE 'public_unpaid%'"); Settings::flush();
    $ag = (int) Database::scalar("SELECT id FROM admins WHERE username = 'agent1'"); $code = (string) AgentWallet::agentCodeLabel($ag); $l = SaleCode::links($code, true); $path = static fn(string $u): string => (string) preg_replace('#^https?://[^/]+#', '', $u);
    $has = static fn(string $h): bool => str_contains($h, '"agent":"' . $code . '"');
    /* php -S has no /b/<code> rewrite: the page itself with ?c= is the same door */
    $b = '/b.php?c=' . $code; check('the sealed website code names its agent', $code !== '' && $has(go($jar(), $b . '&s=' . SaleCode::seal($code))[1]), $code);
    check('a wrong seal: the office, the page still sells', !$has($h = go($jar(), $b . '&s=0123456789')[1]) && str_contains($h, '"agent":""'), mb_substr($h, 0, 200)); check('an array for a seal: the office, no error', go($jar(), $b . '&s[]=x')[0] === 200);
    check('a link shared before (no seal) still works', $has(go($jar(), $b)[1]));
    check('another code under this seal: refused', !SaleCode::ok('SHG-0999', SaleCode::seal($code)));
    check('WhatsApp: the sealed code is in the text, a wrong one is not', str_contains(rawurldecode(go($jar(), $path($l['wa']) . '&go=0')[1]), $code) && !str_contains(go($jar(), '/wa.php?a=' . $code . '&s=bad&go=0')[1], $code));
    /* the brake */
    $r1 = $sell($jar(), $PH . '01'); $r2 = $sell($jar(), $PH . '01'); check('one number, another browser, the same bus: one ticket (the older rule)', $r1[0] === 200 && $r2[0] === 409);
    Settings::set('public_unpaid_hour', '1', 'int'); Settings::flush(); $x = ''; try { SaleCode::brake($PH . '01'); } catch (RuntimeException $q) { $x = $q->getMessage(); } check('the number\'s own hourly limit', str_contains($x, 'Too many unpaid') && !str_contains($x, $PH), $x); Database::run("DELETE FROM settings WHERE skey = 'public_unpaid_hour'"); Settings::flush();
    $j = $jar(); $codes = []; $more = ''; foreach (range(10, 14) as $i) { $r = $sell($j, $PH . $i, ['more' => $more]); $codes[] = $r[0]; $more = (string) ($r[1]['data']['pnr'] ?? $more); } check('one browser, a new number each time: the same limit', $codes === [200, 200, 200, 200, 409], [$codes, $r[1]['error'] ?? '']);
    Database::run("UPDATE payments p JOIN bookings b ON b.id = p.booking_id SET p.status = 'verified' WHERE b.contact_phone LIKE '%$PH%'"); $r = $sell($j, $PH . '15', ['more' => $more]); check('paid tickets do not count', $r[0] === 200, $r[1]['error'] ?? '');
} catch (Throwable $e) { check('no error', false, $e->getMessage() . ' @' . $e->getLine()); } finally { $tidy(); Database::run("DELETE FROM settings WHERE skey IN ($keys)"); foreach ($was as $w) { Database::insert('settings', $w); } Settings::flush(); }
echo "\n$pass ok, $fail failed\n"; exit($fail === 0 ? 0 : 1);
