<?php
/**
 * portal1 (25 Dec 2026) - the counter portals and the place in the ticket QR.
 *
 * includes/portal.php: mobile + password per counter, no WhatsApp code, no PIN; the office never
 * opens here; the starter password, a wrong counter and a locked account are refused. includes/
 * cutplace.php: where a ticket was cut, inside the signed QR; an older QR still verifies.
 * Throwaway accounts on the TEST database, removed before and after; settings are put back and the
 * booking rows are only changed inside a transaction that is rolled back.
 *
 *     php tests/portal1-counter-portal-test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/easylogin.php';
require_once INCLUDE_PATH . '/agentwallet.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/otpservice.php';
OtpService::$sendHook = static fn(string $ch, string $intl, string $code): array => ['success' => true];   // nothing leaves this machine
if (stripos((string) DB_NAME, 'test') === false) { exit("Refusing: not a test database.\n"); }

set_exception_handler(static function (Throwable $e): void {
    echo "\n  UNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n\nFAILED: 1 (uncaught)\n";
    exit(1);
});
ob_start();
if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
register_shutdown_function(static function (): void { while (ob_get_level() > 0) { ob_end_flush(); } });

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " - $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

const PW = 'kite-482-moss';
$KEYS  = ['portal_login_on', 'portal_no_otp_on', 'portal_no_pin_on', 'portal_desks', 'ticket_qr_counter_on', 'otp_on', 'otp_staff_on', 'quick_unlock_on', 'login_idle_lock_min'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT svalue, stype, sgroup FROM settings WHERE skey = :k', ['k' => $k]); }
function setS(string $k, mixed $v, string $t = 'bool'): void { Settings::set($k, $v, $t, 'login', false); Settings::flush(); }
/** A new browser: no session, no cookies, the IP counter at zero (account locks stay). */
function fresh(bool $locks = false): void {
    $_SESSION = [];
    $_COOKIE  = [];
    Auth::resetNewDeviceFlags();
    Database::run("DELETE FROM rate_limits WHERE bucket = 'easy_login_ip'" . ($locks ? " OR bucket = 'easy_login_acct'" : ''));
}
function sid(): int { return (int) ($_SESSION[ADMIN_SESSION_KEY]['id'] ?? 0); }
function why(string $door, string $m, string $pw): string { $r = CounterPortal::attempt($door, $m, $pw); return (string) ($r['why'] ?? '?'); }

const PH = ['npj' => '9812377001', 'rjt' => '9876577002', 'agent' => '9876577003', 'office' => '9876577004', 'scan' => '9876577005', 'npjd' => '9812377006', 'new' => '9876577007', 'def' => '9876577008'];
$cleanup = static function (): void {
    foreach (PH as $p) {
        foreach (Database::fetchAll('SELECT id FROM admins WHERE phone = :p', ['p' => $p]) as $r) {
            $id = (int) $r['id'];
            foreach (['admin_profiles' => 'admin_id', 'agent_wallets' => 'admin_id'] as $t => $c) {
                try { Database::run("DELETE FROM $t WHERE $c = :i", ['i' => $id]); } catch (Throwable) {}
            }
            Database::run("DELETE FROM rate_limits WHERE identifier = :i", ['i' => 'a:' . $id]);
            Database::delete('admins', 'id = :i', ['i' => $id]);
        }
    }
    Database::run("DELETE FROM rate_limits WHERE identifier LIKE 't:a:m98%77%'");
};

echo "\n=== portal1: one door per counter + the place in the QR ===\n\n";
$cleanup();
try {
    setS('portal_login_on', true); setS('portal_no_otp_on', true); setS('portal_no_pin_on', true);
    setS('portal_desks', 'RJT,AMD,SRT,MSA,NPJ', 'string'); setS('otp_on', false); setS('otp_staff_on', true);
    setS('ticket_qr_counter_on', true); setS('quick_unlock_on', true);
    $by = (int) Database::scalar("SELECT id FROM admins WHERE role = 'superadmin' ORDER BY id LIMIT 1", [], 0);

    section('the five counters');
    $d = CounterPortal::desks();
    check('five doors, in the owner\'s order', array_keys($d) === ['rajkot', 'ahmedabad', 'surat', 'mehsana', 'nepalgunj'], implode(',', array_keys($d)));
    check('Nepalgunj is the Nepal desk', $d['nepalgunj']['code'] === 'NPJ' && $d['nepalgunj']['country'] === 'NP');
    check('Dhamboji (NPJD) opens at the Nepalgunj door', CounterPortal::slugFor('NPJD') === 'nepalgunj', CounterPortal::slugFor('NPJD'));
    check('a desk with no door has none', CounterPortal::slugFor('GDH') === '');
    setS('portal_desks', 'NPJ,XXX,GDH', 'string');
    check('the list is a setting; an unknown code is left out', array_keys(CounterPortal::desks()) === ['nepalgunj', 'godhra'], implode(',', array_keys(CounterPortal::desks())));
    setS('portal_desks', 'RJT,AMD,SRT,MSA,NPJ', 'string');

    section('the office makes the logins');
    $npj  = CounterPortal::createPerson('counter', 'Portal Nepal Counter', '+977 ' . PH['npj'], 'NPJ', PW, $by);
    $rjt  = CounterPortal::createPerson('counter', 'Portal Rajkot Counter', PH['rjt'], 'RJT', PW, $by);
    $npjd = CounterPortal::createPerson('counter', 'Portal Dhamboji Counter', PH['npjd'], 'NPJD', PW, $by);
    $ag   = CounterPortal::createPerson('agent', 'Portal Free Agent', PH['agent'], '', PW, $by);
    $sc   = CounterPortal::createPerson('scanner', 'Portal Gate Scanner', PH['scan'], 'AMD', PW, $by);
    check('a counter login is stored with its mobile and counter', (string) Database::scalar('SELECT phone FROM admins WHERE id = :i', ['i' => $npj]) === PH['npj'] && CounterDesk::forAdmin($npj)['code'] === 'NPJ');
    check('the agent got an SHG code', AgentWallet::agentCodeLabel($ag) !== '');
    $throws = static function (callable $f): bool { try { $f(); return false; } catch (RuntimeException) { return true; } };
    check('one mobile = one account', $throws(static fn() => CounterPortal::createPerson('counter', 'Second Person', PH['npj'], 'RJT', PW, $by)));
    check('a counter login needs a counter', $throws(static fn() => CounterPortal::createPerson('counter', 'No Desk', PH['new'], '', PW, $by)));
    check('FirstName@2026 is refused as a password', $throws(static fn() => CounterPortal::createPerson('counter', 'Ramesh Shah', PH['new'], 'RJT', EasyLogin::defaultFor('Ramesh Shah'), $by)));
    check('a short, a common and a mobile-number password are refused', CounterPortal::passwordProblem('ab1', 'X Y', '') !== '' && CounterPortal::passwordProblem('Password1', 'X Y', '') !== '' && CounterPortal::passwordProblem(PH['new'], 'X Y', PH['new']) !== '');
    check('an office role cannot be made here', $throws(static fn() => CounterPortal::createPerson('manager', 'Boss Person', PH['new'], '', PW, $by)));
    check('nothing was left behind by the refusals', !Database::exists('SELECT 1 FROM admins WHERE phone = :p', ['p' => PH['new']]));
    $made = CounterPortal::makePassword();
    check('a made password has the easy shape and passes', preg_match('/^[a-z]{3}-[2-9]{3}-[a-z]{3}$/', $made) === 1 && CounterPortal::passwordProblem($made, 'X Y', '') === '', $made);
    $off = (int) Database::insert('admins', ['username' => 'portal1.office', 'password_hash' => Security::hashPassword(PW), 'full_name' => 'Portal Office', 'phone' => PH['office'], 'role' => 'manager', 'is_active' => 1, 'must_change_pw' => 0]);
    $defPw = EasyLogin::defaultFor('Dinesh Starter');
    $def = (int) Database::insert('admins', ['username' => 'portal1.starter', 'password_hash' => Security::hashPassword($defPw), 'full_name' => 'Dinesh Starter', 'phone' => PH['def'], 'role' => 'agent', 'is_active' => 1, 'must_change_pw' => 0]);

    section('signing in: mobile + password, nothing else');
    fresh(true);
    $r = CounterPortal::attempt('nepalgunj', PH['npj'], PW);
    check('Nepalgunj counter opens on its ticket screen', $r['ok'] && sid() === $npj && $r['redirect'] === '/admin/smartbook.php?mode=counter', json_encode($r));
    check('no WhatsApp code is waiting', !Auth::newDeviceHold() && Auth::deviceHold() === null);
    check('the phone set-up page does not open by itself', !empty($_SESSION[ADMIN_SESSION_KEY]['ps_open']));
    check('no PIN / pattern set-up afterwards', !Auth::pinSetupNeeded($npj));
    foreach (['+977 ' . PH['npj'], '977-' . PH['npj'], '९८१२३७७००१'] as $typed) {
        fresh();
        check('  typed as ' . $typed, why('nepalgunj', $typed, PW) === 'in');
    }
    fresh(); check('Dhamboji staff open at Nepalgunj', why('nepalgunj', PH['npjd'], PW) === 'in');
    fresh(); $r = CounterPortal::attempt('agent', PH['agent'], PW);
    check('an agent with no counter opens at the agent door', $r['ok'] && sid() === $ag, json_encode($r));
    fresh(); $r = CounterPortal::attempt('ahmedabad', PH['scan'], PW);
    check('a scanner lands on the scanner', $r['ok'] && $r['redirect'] === '/admin/scan.php');

    section('refused');
    fresh(); $r = CounterPortal::attempt('rajkot', PH['npj'], PW);
    check('the right password at the wrong counter does not open; it names the right one', !$r['ok'] && $r['why'] === 'wrong_desk' && $r['go'] === 'nepalgunj' && sid() === 0);
    fresh(); $r = CounterPortal::attempt('rajkot', PH['agent'], PW);
    check('an agent with no counter is sent to the agent door', !$r['ok'] && $r['go'] === 'agent' && sid() === 0);
    fresh(); check('counter staff cannot use the agent door', why('agent', PH['rjt'], PW) === 'wrong_desk' && sid() === 0);
    fresh(); $o = CounterPortal::attempt('rajkot', PH['office'], PW); $u = CounterPortal::attempt('rajkot', '9876577999', PW); $b = CounterPortal::attempt('rajkot', PH['rjt'], 'wrong-password');
    check('an office account, an unknown number and a wrong password all look the same', $o === $u && $u === $b && !$o['ok'] && sid() === 0, json_encode([$o, $u, $b], JSON_UNESCAPED_UNICODE));
    fresh(true); check('the starter password does not open this door', ($r = CounterPortal::attempt('agent', PH['def'], $defPw))['why'] === 'default' && $r['go'] === 'code' && sid() === 0);
    check('  a guessed starter password on somebody else\'s own password says only "did not match"', why('nepalgunj', PH['npj'], EasyLogin::defaultFor('Portal Nepal Counter')) === 'bad');
    check('not a mobile / no password / unknown door', why('rajkot', '123', PW) === 'mobile' && why('rajkot', PH['rjt'], '') === 'empty' && why('kathmandu', PH['rjt'], PW) === 'door');
    fresh(true);
    for ($i = 0; $i < 5; $i++) { why('rajkot', PH['rjt'], 'wrong-' . $i); }
    check('5 wrong tries: even the right password waits', why('rajkot', PH['rjt'], PW) === 'locked' && sid() === 0);
    CounterPortal::setLogin($rjt, ['password' => 'lamp-593-reed'], $by);
    fresh(); check('  a new password from the office opens it at once', why('rajkot', PH['rjt'], 'lamp-593-reed') === 'in');
    fresh(); check('  and the old one is dead', why('rajkot', PH['rjt'], PW) === 'bad');
    Database::run('UPDATE admins SET is_active = 0 WHERE id = :i', ['i' => $rjt]);
    fresh(true); check('a disabled account does not open', why('rajkot', PH['rjt'], 'lamp-593-reed') === 'bad' && sid() === 0);
    Database::run('UPDATE admins SET is_active = 1 WHERE id = :i', ['i' => $rjt]);

    section('the office changes a login');
    check('moving to another counter moves the door', CounterPortal::setLogin($ag, ['phone' => PH['agent'], 'desk' => 'SRT'], $by) === ['desk'] && CounterDesk::forAdmin($ag)['code'] === 'SRT');
    fresh(true); check('  Surat opens now', why('surat', PH['agent'], PW) === 'in');
    check('same values = nothing changed', CounterPortal::setLogin($ag, ['phone' => PH['agent'], 'desk' => 'SRT', 'password' => ''], $by) === []);
    check('+977 typed later is kept with the number', CounterPortal::setLogin($npjd, ['phone' => '+977 ' . PH['npjd']], $by) === ['country']);
    check('  a new number without a country drops the old country', CounterPortal::setLogin($npjd, ['phone' => PH['new']], $by) === ['phone', 'country'] && (string) Database::scalar('SELECT country_code FROM admin_profiles WHERE admin_id = :i', ['i' => $npjd]) === '');
    check('an office account cannot be changed here', $throws(static fn() => CounterPortal::setLogin($off, ['password' => 'lamp-593-reed'], $by)));
    check('another person\'s mobile is refused', $throws(static fn() => CounterPortal::setLogin($ag, ['phone' => PH['npj']], $by)));
    $need = static fn(int $id): string => CounterPortal::missing(Database::fetch("SELECT a.*, p.counter_code FROM admins a LEFT JOIN admin_profiles p ON p.admin_id = a.id WHERE a.id = :i", ['i' => $id]) ?? []);
    check('ready / not ready', $need($npj) === '' && CounterPortal::missing(['phone' => '', 'password_hash' => 'x', 'role' => 'agent']) === 'phone' && CounterPortal::missing(['phone' => PH['new'], 'password_hash' => 'x', 'pw_is_default' => 1, 'role' => 'agent']) === 'password');

    section('the switches');
    fresh();
    check('a plain visit to the old login goes to the counters', CounterPortal::takesLogin([]));
    check('?office=1 stays on the office door', !CounterPortal::takesLogin(['office' => '1']));
    check('  and so do the steps after it', !CounterPortal::takesLogin([]));
    fresh(); $_COOKIE[CounterPortal::COOKIE] = 'office';
    check('a browser that uses the office door is left there', !CounterPortal::takesLogin([]));
    setS('portal_no_otp_on', false); setS('otp_on', true); fresh(true);
    $r = CounterPortal::attempt('nepalgunj', PH['npj'], PW);
    check('WhatsApp code switched back on: the sign-in is held for it', sid() === 0 && ($r['why'] ?? '') === 'held' && Auth::newDeviceHold() && $r['redirect'] === '/admin/login.php?step=admin_otp', json_encode($r));
    check('  (its country came from the +977 the office typed)', (string) Database::scalar('SELECT country_code FROM admin_profiles WHERE admin_id = :i', ['i' => $npj]) === '977' && Auth::staffIntl(['id' => $npj, 'phone' => PH['npj']]) === '977' . PH['npj']);
    setS('portal_no_otp_on', true); fresh(true);
    check('  off again (with the code system on): straight in', why('nepalgunj', PH['npj'], PW) === 'in' && !Auth::newDeviceHold());
    check('office roles keep the code and the PIN', !CounterPortal::skipsOtp('manager') && !CounterPortal::skipsOtp('superadmin') && !CounterPortal::noPin('manager'));
    setS('portal_login_on', false); fresh();
    check('master off: no portal, no exemption, the old login untouched', why('nepalgunj', PH['npj'], PW) === 'door' && !CounterPortal::skipsOtp('counter') && !CounterPortal::noPin('counter') && !CounterPortal::takesLogin([]));
    setS('portal_login_on', true);

    section('after the review');
    check('no plain seller role has office powers', !CounterPortal::hasOfficePower('agent', null) && !CounterPortal::hasOfficePower('counter', null) && !CounterPortal::hasOfficePower('scanner', null));
    check('a counter that may reset other logins keeps the WhatsApp code', !CounterPortal::skipsOtp('counter', '["staff.credentials"]') && !CounterPortal::skipsOtp('counter', ['settings.manage']) && CounterPortal::skipsOtp('counter', []));
    fresh(true); check('a NUL in the password is only a wrong password', why('rajkot', '9876577999', "a\0b") === 'bad' && why('rajkot', PH['rjt'], "a\0b") === 'bad');
    fresh(true); for ($i = 0; $i < 5; $i++) { why('rajkot', PH['rjt'], 'wrong-password'); }
    $r = CounterPortal::attempt('rajkot', PH['rjt'], PW);
    check('a locked person is offered the WhatsApp code', $r['why'] === 'locked' && $r['go'] === 'code', json_encode($r));
    fresh(true); for ($i = 0; $i < 6; $i++) { $o = why('rajkot', PH['office'], 'wrong-password'); $u = why('rajkot', '9876577999', 'wrong-password'); }
    check('an office number and an unknown one lock alike', $o === 'locked' && $u === 'locked', "$o $u");
    fresh(true); setS('portal_desks', 'RJT,AMD,SRT,MSA', 'string');
    check('a counter whose town has no door uses the agent door', why('agent', PH['npj'], PW) === 'in');
    fresh(true); $r = CounterPortal::attempt('rajkot', PH['npj'], PW);
    check('  and another town sends it there', $r['why'] === 'wrong_desk' && $r['go'] === CounterPortal::AGENT, json_encode($r));
    setS('portal_desks', 'RJT,AMD,SRT,MSA,NPJ', 'string'); fresh(true);
    check('a relock is not a choice of the office door', !CounterPortal::takesLogin(['relock' => '1']) && ($_COOKIE[CounterPortal::COOKIE] ?? '') !== 'office');
    fresh(true);

    section('passwords for everybody at once');
    $hash = static fn(int $i): string => (string) Database::scalar('SELECT password_hash FROM admins WHERE id = :i', ['i' => $i]);
    $was  = $hash($npj);
    Database::run('UPDATE admins SET pw_is_default = 1 WHERE id = :i', ['i' => $sc]);
    $offWas = $hash($off);
    $f = CounterPortal::fillPasswords($by);
    check('the one without a password of their own gets one', isset($f['done'][$sc]) && Security::verifyPassword($f['done'][$sc], $hash($sc)) && $f['failed'] === [], json_encode($f['failed']));
    check('  it opens their counter at once', why('ahmedabad', PH['scan'], $f['done'][$sc] ?? '') === 'in');
    check('somebody with their own password keeps it; an office account is never touched', !isset($f['done'][$npj]) && $hash($npj) === $was && !isset($f['done'][$off]) && $hash($off) === $offWas);
    check('every password is different', count(array_unique($f['done'])) === count($f['done']));
    $f = CounterPortal::fillPasswords($by);
    check('pressing it again changes nobody', $f === ['done' => [], 'failed' => []], json_encode(array_keys($f['done'])));
    fresh(true);

    section('the printer');
    require_once INCLUDE_PATH . '/posprinter.php';
    $w = PosPrinter::winApp(['id' => $npj], 'msedge');
    check('Windows app: this counter, no print window, its own profile', $w['file'] === 'SHari-Counter-nepalgunj.cmd' && str_contains($w['body'], 'start "" msedge --kiosk-printing') && str_contains($w['body'], '/counter/nepalgunj"') && str_contains($w['body'], '--user-data-dir="%LOCALAPPDATA%\\SHariCounter-msedge"'), $w['body']);
    $_SERVER['HTTP_HOST'] = 'evil.example"&calc';
    check('  a forged host never reaches the file', !str_contains(PosPrinter::winApp(['id' => $npj], 'x')['body'], 'evil'));
    unset($_SERVER['HTTP_HOST']);

    section('where the ticket was cut');
    $bk = (int) Database::scalar('SELECT b.id FROM bookings b JOIN booking_legs l ON l.booking_id = b.id ORDER BY b.id LIMIT 1', [], 0);
    check('a test booking exists', $bk > 0);
    $pdo = Database::pdo();
    $pdo->beginTransaction();
    try {
        $row = static fn(): array => Database::fetch('SELECT b.*, l.travel_date, r.from_city, r.to_city FROM bookings b JOIN booking_legs l ON l.booking_id = b.id JOIN schedules s ON s.id = l.schedule_id JOIN routes r ON r.id = s.route_id WHERE b.id = :i LIMIT 1', ['i' => $bk]) ?? [];
        $set = static fn(?string $desk, ?int $sold, string $src) => Database::run('UPDATE bookings SET counter_code = :c, sold_by_admin_id = :s, booked_by_admin_id = :b, source = :o WHERE id = :i', ['c' => $desk, 's' => $sold, 'b' => $sold, 'o' => $src, 'i' => $bk]);
        $set('NPJ', $npj, 'counter');
        $c = CutPlace::of($row());
        check('a counter sale: the counter, the town, the person', $c['kind'] === 'desk' && $c['code'] === 'NPJ' && $c['by'] === 'Portal Nepal Counter' && str_contains($c['qr'], 'NPJ Nepalgunj'), json_encode($c, JSON_UNESCAPED_UNICODE));
        $qr = Ticket::qrPayload($row(), ['5', '6']);
        check('the QR carries it', str_contains($qr, '|NPJ Nepalgunj|'), $qr);
        check('  and still verifies', Ticket::verifyQrPayload($qr) !== null);
        check('  an edited counter does not', Ticket::verifyQrPayload(str_replace('NPJ Nepalgunj', 'RJT Rajkot', $qr)) === null);
        check('the ticket link in the QR carries the code', CutPlace::urlTag($row()) === '&c=NPJ');
        CounterPortal::setLogin($npj, ['desk' => 'RJT'], $by);
        check('a person who later moves does not move the ticket', CutPlace::of($row())['code'] === 'NPJ');
        setS('ticket_qr_counter_on', false);
        $old = Ticket::qrPayload($row(), ['5', '6']);
        check('switch off: the QR as it was, and it verifies', !str_contains($old, 'Nepalgunj|') && Ticket::verifyQrPayload($old) !== null && CutPlace::urlTag($row()) === '');
        setS('ticket_qr_counter_on', true);
        check('an older QR still verifies with the switch on', Ticket::verifyQrPayload($old) !== null);
        $set(null, $ag, 'agent');
        $c = CutPlace::of($row());
        check('an agent sale with no counter: the agent code, no made-up town', $c['kind'] === 'agent' && $c['code'] === AgentWallet::agentCodeLabel($ag) && $c['town'] === '', json_encode($c, JSON_UNESCAPED_UNICODE));
        $set(null, null, 'web');
        check('a passenger\'s own booking: ONLINE', CutPlace::of($row())['code'] === 'ONLINE');
    } finally {
        $pdo->rollBack();
    }
} finally {
    $cleanup();
    Database::run("DELETE FROM admins WHERE username IN ('portal1.office', 'portal1.starter')");
    foreach ($saved as $k => $v) {
        if ($v === null) { Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]); }
        else { Database::run('UPDATE settings SET svalue = :v, stype = :t, sgroup = :g WHERE skey = :k', ['v' => $v['svalue'], 't' => $v['stype'], 'g' => $v['sgroup'], 'k' => $k]); }
    }
    Settings::flush();
}
echo "\n" . ($FAIL === 0 ? "ALL $PASS CHECKS PASSED" : "$PASS passed, FAILED: $FAIL") . "\n";
exit($FAIL === 0 ? 0 : 1);
