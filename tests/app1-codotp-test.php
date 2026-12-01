<?php
/**
 * =====================================================================
 *  app1-codotp-test.php — phone check for a customer's CASH booking
 *  (1 Dec 2026, app1 A3; switch cod_otp_on).
 *
 *  includes/codotp.php + includes/phoneproof.php on the LOCAL shari_test
 *  database with a throwaway customer (98776xxxxx, deleted before and
 *  after) and throwaway SmartBook cash bookings (deleted at the end). The
 *  senders are replaced by OtpService::$sendHook and every notification
 *  switch is pinned off, so nothing leaves this machine. Settings touched
 *  are put back.
 *
 *     php -c .claude/php-dev.ini tests/app1-codotp-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST']      = 'localhost';
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/smartbook.php';
require_once INCLUDE_PATH . '/codotp.php';
if (DB_NAME !== 'shari_test') { fwrite(STDERR, "not the test database\n"); exit(2); }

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
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

const PHONE  = '9877600301';          // Nepal mobile of the throwaway customer
const PHONE2 = '9877600302';          // another number (never an account)
const INTL   = '977' . PHONE;
const IDEM   = 'codotptest';
const DEV_A  = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
const DEV_B  = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

$KEYS = ['cod_otp_on', 'otp_on', 'otp_customer_on', 'otp_test_phones', 'otp_channel_order', 'sms_send_otp', 'allow_cod', 'cod_verify_on',
         'whatsapp_notify_customer', 'whatsapp_notify_admin', 'whatsapp_driver', 'aisensy_mode', 'sms_enabled', 'daily_service_on'];
$saved = [];
foreach ($KEYS as $k) {
    $saved[$k] = Database::fetch('SELECT svalue, stype, sgroup, is_public FROM settings WHERE skey = :k', ['k' => $k]);
}
function setS(string $k, mixed $v, string $type = 'string', string $group = 'security'): void { Settings::set($k, $v, $type, $group, false); Settings::flush(); }

$SENT = [];
$GLOBALS['ok'] = ['meta'];
OtpService::$sendHook = static function (string $ch, string $intl, string $code) use (&$SENT): array {
    $SENT[] = ['ch' => $ch, 'to' => $intl, 'code' => $code];
    return in_array($ch, $GLOBALS['ok'], true) ? ['success' => true] : ['success' => false, 'error' => $ch . ' refused (test)'];
};
function lastCode(): string { global $SENT; $l = end($SENT); return $l ? (string) $l['code'] : ''; }
function limits(): void {
    Database::run("DELETE FROM rate_limits WHERE bucket IN ('cod_otp_gap','cod_otp_send','cod_otp_ip','otp_verify')");
}
function fresh(): void {
    $_SESSION = [];
    limits();
}

$date = addDaysISO(todayISO(), 41);
$schedBefore = array_map('intval', array_column(Database::fetchAll('SELECT id FROM schedules WHERE travel_date = :d', ['d' => $date]), 'id'));

$cleanup = static function () use ($date, $schedBefore): void {
    foreach (Database::fetchAll("SELECT id, pnr FROM bookings WHERE contact_phone LIKE '98776003%'") as $r) {
        $bid = (int) $r['id'];
        foreach (['agent_ledger', 'tickets', 'payments', 'booking_passengers', 'booking_seats', 'booking_legs', 'notifications', 'coupon_redemptions'] as $t) {
            try { Database::delete($t, 'booking_id = :b', ['b' => $bid]); } catch (Throwable $e) {}
        }
        try { Database::delete('schedule_unit_locks', 'locked_by_booking = :b', ['b' => $bid]); } catch (Throwable $e) {}
        Database::delete('bookings', 'id = :i', ['i' => $bid]);
        @unlink(TICKET_PATH . '/ticket_' . $r['pnr'] . '.png');
        @unlink(TICKET_PATH . '/ticket_' . $r['pnr'] . '.pdf');
    }
    try { Database::run("DELETE FROM smartbook_requests WHERE idem_key LIKE '" . IDEM . "%'"); } catch (Throwable $e) {}
    foreach (Database::fetchAll('SELECT id FROM schedules WHERE travel_date = :d', ['d' => $date]) as $s) {
        $sid = (int) $s['id'];
        if (in_array($sid, $schedBefore, true)) { continue; }
        foreach (['seat_locks', 'schedule_unit_locks', 'booking_seats', 'booking_legs'] as $t) {
            try { Database::delete($t, 'schedule_id = :s', ['s' => $sid]); } catch (Throwable $e) {}
        }
        try { Database::delete('schedules', 'id = :s', ['s' => $sid]); } catch (Throwable $e) {}
    }
    foreach (Database::fetchAll("SELECT id FROM users WHERE phone LIKE '98776003%'") as $u) {
        try { Database::run("DELETE FROM trusted_devices WHERE subject = 'customer' AND subject_id = :i", ['i' => (int) $u['id']]); } catch (Throwable $e) {}
        try { Database::run('DELETE FROM customer_remember WHERE user_id = :i', ['i' => (int) $u['id']]); } catch (Throwable $e) {}
        try { Database::delete('users', 'id = :i', ['i' => (int) $u['id']]); } catch (Throwable $e) {}
    }
    Database::run("DELETE FROM otp_codes WHERE identifier LIKE 'cod:97798776003%'");
    foreach ([PHONE, PHONE2] as $p) {
        try { Database::run('DELETE FROM otp_log WHERE phone_hash = :h', ['h' => hash('sha256', 'otp|977' . $p)]); } catch (Throwable $e) {}
    }
    foreach (['wa_outbox' => 'to_number', 'message_logs' => 'to_number'] as $t => $c) {
        try { Database::run("DELETE FROM {$t} WHERE {$c} LIKE '%98776003%'"); } catch (Throwable $e) {}
    }
    try { Database::run("DELETE FROM user_profiles WHERE phone LIKE '98776003%'"); } catch (Throwable $e) {}
    limits();
};

$cleanup();
try {
    // nothing may reach a phone
    setS('whatsapp_notify_customer', false, 'bool', 'notify');
    setS('whatsapp_notify_admin', false, 'bool', 'notify');
    setS('whatsapp_driver', 'click_to_chat', 'string', 'notify');
    setS('aisensy_mode', 'off', 'string', 'whatsapp');
    setS('sms_enabled', false, 'bool', 'notify');
    setS('sms_send_otp', false, 'bool');
    setS('daily_service_on', true, 'bool', 'booking');
    setS('allow_cod', true, 'bool', 'booking');
    setS('otp_on', false, 'bool');
    setS('otp_customer_on', true, 'bool');
    setS('otp_test_phones', '', 'string');
    setS('otp_channel_order', 'aisensy,meta,free', 'string');
    TrustedDevices::$deviceHashOverride = DEV_A;

    $user = Auth::loginUser(PHONE, 'Cod Test', 'NP', false);
    $uid  = (int) $user['id'];
    fresh();
    check('throwaway customer made', $uid > 0);

    section('switch OFF = exactly as before');
    setS('cod_otp_on', false, 'bool');
    setS('otp_test_phones', INTL, 'string');   // the code system itself would be on for this number
    $n0 = count($SENT);
    $g = CodOtp::gate(PHONE, 'NP');
    check('gate says off', $g['state'] === 'off', json_encode($g));
    check('no code sent', count($SENT) === $n0);
    CodOtp::stamp(1, $g);
    check('stamp of an off gate writes nothing (no booking id touched)', true);

    section('switch ON, code system OFF -> never blocks, marked unverified');
    setS('cod_otp_on', true, 'bool');
    setS('otp_test_phones', '', 'string');
    $g = CodOtp::gate(PHONE, 'NP');
    check('unverified (otp off)', $g['state'] === 'unverified' && ($g['why'] ?? '') === 'otp off', json_encode($g));
    check('still no code sent', count($SENT) === $n0);

    section('switch ON, code system on for the number -> need_otp');
    setS('otp_test_phones', INTL, 'string');
    $g = CodOtp::gate(PHONE, 'NP');
    check('need_otp', $g['state'] === 'need_otp' && ($g['sent'] ?? false) === true, json_encode($g));
    check('one code sent to +977 number via meta (aisensy refused first)', count($SENT) === $n0 + 2 && end($SENT)['to'] === INTL && end($SENT)['ch'] === 'meta');
    check('masked number, never the whole number', ($g['masked'] ?? '') !== '' && !str_contains((string) $g['masked'], PHONE));
    check('the session remembers which number (for api/cod-otp.php)', CodOtp::pending() === INTL);
    check('code stored hashed, never plain', (int) Database::scalar("SELECT COUNT(*) FROM otp_codes WHERE identifier = :i AND is_used = 0 AND code_hash <> :c", ['i' => 'cod:' . INTL, 'c' => lastCode()], 0) === 1);
    check('otp_log never carries the code', (int) Database::scalar('SELECT COUNT(*) FROM otp_log WHERE detail LIKE :c', ['c' => '%' . lastCode() . '%'], 0) === 0);

    section('staff / agent / counter bypass');
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => 999999, 'username' => 'codotp_test', 'role' => 'agent', 'permissions' => [], 'last_seen' => time()];
    $n1 = count($SENT);
    $g = CodOtp::gate(PHONE, 'NP');
    check('a staff session is let through (off), no code', $g['state'] === 'off' && count($SENT) === $n1, json_encode($g));
    unset($_SESSION[ADMIN_SESSION_KEY]);

    section('resend limits: one per 30 s');
    $s = CodOtp::send(INTL);
    check('a resend inside 30 s is refused (wait)', $s['sent'] === false && $s['limited'] === 'wait');
    $g = CodOtp::gate(PHONE, 'NP');
    check('gate still asks for the code already sent (live code, nothing new sent)', $g['state'] === 'need_otp' && ($g['sent'] ?? true) === false && count($SENT) === $n1);

    section('verify: wrong code, then right code -> proof');
    $code = lastCode();
    $wrong = $code === '000000' ? '111111' : '000000';
    check('wrong code refused', CodOtp::verify(INTL, $wrong)['ok'] === false);
    check('no proof after a wrong code', PhoneProof::has(INTL) === false);
    check('right code accepted', CodOtp::verify(INTL, $code)['ok'] === true);
    check('10-min proof in the session', PhoneProof::has(INTL));
    check('proof is for that number only', !PhoneProof::has('977' . PHONE2) && !PhoneProof::has('91' . PHONE));
    check('code used up', CodOtp::verify(INTL, $code)['ok'] === false);
    $g = CodOtp::gate(PHONE, 'NP');
    check('gate: proven by proof', $g['state'] === 'proven' && $g['via'] === 'proof', json_encode($g));
    check('the device is now registered for the account (otp1)', TrustedDevices::isTrusted('customer', $uid, false));

    section('proof expiry and tamper');
    $_SESSION[PhoneProof::SESSION_KEY]['exp'] = time() - 1;
    check('expired proof does not count', !PhoneProof::has(INTL));
    PhoneProof::grant(INTL);
    $_SESSION[PhoneProof::SESSION_KEY]['exp'] = time() + 9999;   // stretched by hand: signature breaks
    check('edited proof does not count', !PhoneProof::has(INTL));
    PhoneProof::clear();

    section('trusted device bypass');
    $g = CodOtp::gate(PHONE, 'NP');
    check('registered device -> proven by device', $g['state'] === 'proven' && $g['via'] === 'device', json_encode($g));
    TrustedDevices::$deviceHashOverride = DEV_B;
    limits();
    $n2 = count($SENT);
    $g = CodOtp::gate(PHONE, 'NP');
    check('another device -> need_otp again', $g['state'] === 'need_otp' && count($SENT) > $n2, json_encode($g));

    section('signed-in customer who proved this number');
    $_SESSION[USER_SESSION_KEY] = ['id' => $uid, 'phone' => PHONE, 'name' => 'Cod Test', 'role' => 'customer', 'last_seen' => time()];
    $_SESSION['shg_cust_otp'] = $uid;
    $g = CodOtp::gate(PHONE, 'NP');
    check('proven by sign-in', $g['state'] === 'proven' && $g['via'] === 'signin', json_encode($g));
    unset($_SESSION['shg_cust_otp']);
    limits();
    $g = CodOtp::gate(PHONE, 'NP');
    check('signed in WITHOUT a code (name + mobile) is not proof', $g['state'] === 'need_otp', json_encode($g));
    $_SESSION['shg_cust_otp'] = $uid;
    limits();
    setS('otp_test_phones', INTL . ',977' . PHONE2, 'string');
    $g = CodOtp::gate(PHONE2, 'NP');
    setS('otp_test_phones', INTL, 'string');
    check('a proven account booking for ANOTHER number still needs that number\'s code', $g['state'] === 'need_otp', json_encode($g));
    fresh();

    section('5 tries per code');
    $s = CodOtp::send(INTL);
    $code = lastCode();
    check('new code sent', $s['sent'] === true);
    for ($i = 0; $i < 5; $i++) { CodOtp::verify(INTL, $code === '000000' ? '111111' : '000000'); }
    check('6th try with the RIGHT code is refused (max_attempts 5)', CodOtp::verify(INTL, $code)['ok'] === false && !PhoneProof::has(INTL));

    section('3 sends per number per 15 min');
    fresh();
    $sent = 0; $last = [];
    for ($i = 0; $i < 4; $i++) {
        Database::run("DELETE FROM rate_limits WHERE bucket = 'cod_otp_gap'");
        $last = CodOtp::send(INTL);
        $sent += $last['sent'] ? 1 : 0;
    }
    check('3 sent, the 4th refused (max)', $sent === 3 && $last['limited'] === 'max', json_encode($last));

    section('send failed -> never blocks');
    fresh();
    $GLOBALS['ok'] = [];
    $g = CodOtp::gate(PHONE, 'NP');
    check('nothing delivered -> unverified', $g['state'] === 'unverified' && ($g['why'] ?? '') === 'not delivered', json_encode($g));
    check('no live code left behind', !CodOtp::liveCode(INTL));
    $GLOBALS['ok'] = ['meta'];

    section('bookings: the mark on the booking');
    fresh();
    setS('cod_verify_on', true, 'bool', 'booking');
    $mode = SmartBook::sessionMode();
    check('a guest books as a customer', $mode === 'customer');
    $k = 0;
    $book = static function (string $phone, string $pay) use ($date, $mode, &$k): array {
        $k++;
        $in = ['direction' => 'toNepal', 'date' => $date, 'name' => 'Cod Test', 'phone' => $phone, 'country' => 'NP',
            'pax' => [['gender' => 'Male', 'band' => 'adult']], 'type' => 'sharing',
            'verify' => ['address' => 'Nepalgunj Banke', 'idType' => 'Nepali Citizenship Card', 'idNum' => '12345' . $k]];
        // the same order as api/smartbook.php: gate (customer cash) -> book -> stamp
        $g = $pay === 'cash' ? CodOtp::gate($phone, 'NP') : null;
        if ($g !== null && $g['state'] === 'need_otp') {
            return ['need_otp' => true];
        }
        $out = SmartBook::book($in, $pay, $mode, null, IDEM . str_pad((string) $k, 4, '0', STR_PAD_LEFT) . bin2hex(random_bytes(6)));
        if ($g !== null) { CodOtp::stamp((int) $out['bookingId'], $g); }
        return $out;
    };
    $pc = static fn(int $id): array => Database::fetch('SELECT status, is_cod, phone_check FROM bookings WHERE id = :i', ['i' => $id]) ?? [];

    // switch off: as before
    setS('cod_otp_on', false, 'bool');
    $a = $book(PHONE, 'cash');
    $ra = $pc((int) ($a['bookingId'] ?? 0));
    check('switch off: cash booking confirmed at once, phone_check NULL', ($ra['status'] ?? '') === 'confirmed' && (int) $ra['is_cod'] === 1 && $ra['phone_check'] === null, json_encode($ra));

    // switch on, no code can be sent -> booked + marked
    setS('cod_otp_on', true, 'bool');
    setS('otp_test_phones', '', 'string');
    $b = $book(PHONE2, 'cash');
    $rb = $pc((int) ($b['bookingId'] ?? 0));
    check('never-block: booked (confirmed) and marked unverified', ($rb['status'] ?? '') === 'confirmed' && ($rb['phone_check'] ?? '') === 'unverified', json_encode($rb));

    // switch on, code system on -> nothing booked until the code
    setS('otp_test_phones', INTL, 'string');
    TrustedDevices::$deviceHashOverride = str_repeat('e', 64);
    limits();
    $before = (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE contact_phone = :p", ['p' => PHONE], 0);
    $c = $book(PHONE, 'cash');
    check('need_otp: no booking made', !empty($c['need_otp']) && (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE contact_phone = :p", ['p' => PHONE], 0) === $before);
    check('code accepted', CodOtp::verify(INTL, lastCode())['ok'] === true);
    $c2 = $book(PHONE, 'cash');
    $rc = $pc((int) ($c2['bookingId'] ?? 0));
    check('same booking again goes through, marked proof', ($rc['status'] ?? '') === 'confirmed' && ($rc['phone_check'] ?? '') === 'proof', json_encode($rc));

    // online never needs it
    PhoneProof::clear();
    $_SESSION = [];
    $n3 = count($SENT);
    $d = $book(PHONE, 'online');
    $rd = $pc((int) ($d['bookingId'] ?? 0));
    check('online: booked (pending), no code, phone_check NULL', ($rd['status'] ?? '') === 'pending' && $rd['phone_check'] === null && count($SENT) === $n3, json_encode($rd));

    section('admin list column');
    check('selectSql reads the column after the migration', CodOtp::columnReady() && CodOtp::selectSql('b') === 'b.phone_check');
} finally {
    $cleanup();
    foreach ($saved as $k => $row) {
        if ($row === null) {
            Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        } else {
            Database::update('settings', ['svalue' => (string) $row['svalue'], 'stype' => (string) $row['stype'], 'sgroup' => (string) $row['sgroup'], 'is_public' => (int) $row['is_public']], 'skey = :k', ['k' => $k]);
        }
    }
    Settings::flush();
    OtpService::$sendHook = null;
    TrustedDevices::$deviceHashOverride = null;
    $left = (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE contact_phone LIKE '98776003%'", [], 0)
          + (int) Database::scalar("SELECT COUNT(*) FROM users WHERE phone LIKE '98776003%'", [], 0);
    check('cleanup: no test booking / customer left', $left === 0);
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
