<?php
/**
 * =====================================================================
 *  otp1-test.php — one OTP system + registered devices (30 Nov 2026).
 *
 *  includes/otpservice.php, includes/trusteddevices.php and the staff
 *  new-device code step (Auth::holdForNewDevice via finishAdminSession)
 *  on the LOCAL shari_test database with a throwaway account (deleted
 *  before and after). The senders are replaced by OtpService::$sendHook,
 *  so nothing leaves this machine. Settings touched are put back.
 *
 *     php -c .claude/php-dev.ini tests/otp1-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/otpservice.php';
require_once INCLUDE_PATH . '/trusteddevices.php';

set_exception_handler(static function (Throwable $e): void {
    echo "\n  UNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n\nFAILED: 1 (uncaught)\n";
    exit(1);
});
ob_start();
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
register_shutdown_function(static function (): void { while (ob_get_level() > 0) { ob_end_flush(); } });

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

const U     = 'otp1_test_agent';
const SA    = 'otp1_test_super';
const PW    = 'Otp1-Test#2026';
const PHONE = '9812300001';     // Nepal mobile (+977)
const SAPH  = '9812300002';
const DEV_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const DEV_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

$KEYS = ['otp_on', 'otp_customer_on', 'otp_staff_on', 'otp_test_phones', 'otp_channel_order', 'otp_fail_open',
         'otp_staff_roles', 'otp_trust_days', 'otp_expiry_min', 'otp_trust_skips_2fa', 'sms_send_otp', 'login_default_pw_on'];
$saved = [];
foreach ($KEYS as $k) {
    $saved[$k] = Database::fetch('SELECT svalue, stype, sgroup FROM settings WHERE skey = :k', ['k' => $k]);
}
function setS(string $k, mixed $v, string $type = 'string'): void { Settings::set($k, $v, $type, 'security', false); Settings::flush(); }
function fresh(): void {
    $keep = $_SESSION[ADMIN_SESSION_KEY] ?? null;
    $_SESSION = [];
    Auth::resetNewDeviceFlags();
    Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'otp\\_%' OR bucket = 'otp_verify' OR bucket LIKE 'admin_login%' OR bucket LIKE 'admin_2fa%' OR bucket LIKE 'agent_otp%'");
}
function sid(): int { return (int) ($_SESSION[ADMIN_SESSION_KEY]['id'] ?? 0); }

/** The hook: records every attempt; $GLOBALS['ok'] lists the channels that "deliver". */
$SENT = [];
$GLOBALS['ok'] = ['meta'];
OtpService::$sendHook = static function (string $ch, string $intl, string $code) use (&$SENT): array {
    $SENT[] = ['ch' => $ch, 'to' => $intl, 'code' => $code];
    return in_array($ch, $GLOBALS['ok'], true) ? ['success' => true] : ['success' => false, 'error' => $ch . ' refused (test) code ' . $code];
};
function lastCode(): string { global $SENT; $l = end($SENT); return $l ? (string) $l['code'] : ''; }

$cleanup = static function (): void {
    foreach ([U, SA] as $u) {
        $id = (int) Database::scalar('SELECT id FROM admins WHERE username = :u', ['u' => $u], 0);
        if ($id > 0) {
            Database::run("DELETE FROM trusted_devices WHERE subject = 'staff' AND subject_id = :i", ['i' => $id]);
            Database::run('DELETE FROM otp_codes WHERE identifier IN (:i, :j)', ['i' => 'admin:' . $id, 'j' => 'agent:9779812300001']);
            Database::delete('admins', 'id = :id', ['id' => $id]);
        }
    }
    Database::run("DELETE FROM trusted_devices WHERE subject = 'customer' AND subject_id IN (SELECT id FROM users WHERE phone = '9812300003')");
    Database::run("DELETE FROM otp_codes WHERE identifier LIKE 'otp1test:%' OR identifier = 'agent:9779812300001'");
    Database::run("DELETE FROM otp_log WHERE subject LIKE 'otp1test%' OR phone_mask LIKE '%0001' OR phone_mask LIKE '%0002' OR phone_mask LIKE '%0003'");
};

echo "\n=== otp1: one OTP system + registered devices ===\n\n";
$cleanup();
try {
    $aid = (int) Database::insert('admins', [
        'username' => U, 'password_hash' => password_hash(PW, PASSWORD_DEFAULT), 'full_name' => 'OTP Test Agent',
        'role' => 'agent', 'phone' => '+977 ' . PHONE, 'is_active' => 1, 'must_change_pw' => 0,
    ]);
    $said = (int) Database::insert('admins', [
        'username' => SA, 'password_hash' => password_hash(PW, PASSWORD_DEFAULT), 'full_name' => 'OTP Test Super',
        'role' => 'superadmin', 'phone' => '+977 ' . SAPH, 'is_active' => 1, 'must_change_pw' => 0,
    ]);
    setS('otp_on', false, 'bool'); setS('otp_test_phones', ''); setS('otp_staff_on', true, 'bool');
    setS('otp_customer_on', true, 'bool'); setS('otp_channel_order', 'aisensy,meta,free');
    setS('otp_fail_open', true, 'bool'); setS('otp_staff_roles', [], 'json'); setS('otp_trust_days', 60, 'int');
    setS('otp_expiry_min', 5, 'int'); setS('otp_trust_skips_2fa', false, 'bool'); setS('sms_send_otp', false, 'bool');

    section('numbers');
    check('India bare 10 digits -> 91…', OtpService::intl('9876543210') === '919876543210');
    check('Nepal with country NP -> 977…', OtpService::intl('9812345678', 'NP') === '9779812345678');
    check('+977 typed -> 977…', OtpService::intl('+977 981-2345678') === '9779812345678');
    check('00 91 prefix -> 91…', OtpService::intl('0091 9876543210') === '919876543210');
    check('junk -> empty', OtpService::intl('12345') === '');
    check('mask hides the middle', OtpService::mask('9779812345678') === '97798••••5678', OtpService::mask('9779812345678'));

    section('switches (ship OFF)');
    check('master off by default here', OtpService::masterOn() === false);
    check('off: not active for customers', !OtpService::activeFor('customer', '919876543210'));
    check('off: not active for staff', !OtpService::activeFor('staff', '977' . PHONE));
    setS('otp_test_phones', '+977 ' . PHONE . ', junk');
    check('test number: active while master off', OtpService::activeFor('staff', '977' . PHONE));
    check('  only that number', !OtpService::activeFor('staff', '977' . SAPH));
    check('  junk entries dropped', OtpService::testPhones() === ['977' . PHONE], json_encode(OtpService::testPhones()));
    setS('otp_test_phones', '');
    setS('otp_on', true, 'bool');
    check('master on: active for both', OtpService::activeFor('customer', '919876543210') && OtpService::activeFor('staff', ''));
    setS('otp_staff_on', false, 'bool');
    check('staff switch off: staff not active', !OtpService::activeFor('staff', '977' . PHONE));
    setS('otp_staff_on', true, 'bool');
    setS('otp_channel_order', 'meta, bogus ,aisensy,meta');
    check('order: unknown + duplicate dropped', OtpService::order() === ['meta', 'aisensy'], implode(',', OtpService::order()));
    setS('otp_channel_order', 'aisensy,meta,free');

    section('delivery order + log never holds the code');
    $SENT = []; $GLOBALS['ok'] = ['meta'];
    $d = OtpService::deliver('9779812300001', '482611', 'customer', 'otp1test');
    check('AiSensy refused -> Meta carried it', $d['sent'] && $d['channel'] === 'meta', json_encode($d['tried']));
    check('  tried in order aisensy, meta (stopped there)', array_column($SENT, 'ch') === ['aisensy', 'meta']);
    $SENT = []; $GLOBALS['ok'] = [];
    $d = OtpService::deliver('9779812300001', '482612', 'customer', 'otp1test');
    check('nothing delivered -> sent false', !$d['sent'] && count($d['tried']) === 3);
    $leak = (int) Database::scalar("SELECT COUNT(*) FROM otp_log WHERE CONCAT_WS('|', detail, subject, phone_mask, channel) LIKE '%48261%'");
    check('otp_log holds no code (even in an error text that had one)', $leak === 0);
    $d = OtpService::deliver('12', '1', 'customer', 'otp1test');
    check('bad number -> not sent, nothing tried', !$d['sent'] && $d['tried'] === []);
    $SENT = []; $GLOBALS['ok'] = ['free'];
    $d = OtpService::deliver('9779812300001', '111222', 'test', 'otp1test', true, ['free']);
    check('test button: one channel only', $d['sent'] && array_column($SENT, 'ch') === ['free']);

    section('code expiry while on');
    fresh();
    $o = Auth::issueOtp('otp1test:exp', 'login', 'whatsapp', OtpService::expiryMinutes());
    check('issueOtp with ttl 5 -> expires in ~5 min', abs((int) $o['expires'] - (time() + 300)) <= 2);
    Database::run('DELETE FROM otp_codes WHERE identifier = :i', ['i' => 'otp1test:exp']);
    fresh();
    $o = Auth::issueOtp('otp1test:exp', 'login', 'whatsapp');
    check('issueOtp without ttl -> the old expiry', abs((int) $o['expires'] - (time() + OTP_EXPIRY_MINUTES * 60)) <= 2);
    Database::run('DELETE FROM otp_codes WHERE identifier = :i', ['i' => 'otp1test:exp']);

    section('trusted devices');
    TrustedDevices::$deviceHashOverride = hash('sha256', DEV_A);
    check('not trusted before', !TrustedDevices::isTrusted('staff', $aid));
    $tid = TrustedDevices::trust('staff', $aid, 'agent', 'otp');
    check('trust() makes a row', $tid > 0);
    check('trusted on the same device', TrustedDevices::isTrusted('staff', $aid));
    check('  not for another person', !TrustedDevices::isTrusted('staff', $said));
    check('  not as a customer of the same id', !TrustedDevices::isTrusted('customer', $aid));
    TrustedDevices::$deviceHashOverride = hash('sha256', DEV_B);
    check('not trusted on another device', !TrustedDevices::isTrusted('staff', $aid));
    TrustedDevices::$deviceHashOverride = hash('sha256', DEV_A);
    $list = TrustedDevices::listFor('staff', $aid);
    check('list shows it as THIS device, without the hash', count($list) === 1 && $list[0]['current'] === true && !isset($list[0]['device_hash']));
    Database::run('UPDATE trusted_devices SET last_seen_at = :t WHERE id = :id', ['t' => date('Y-m-d H:i:s', time() - 61 * 86400), 'id' => $tid]);
    check('idle past otp_trust_days -> not trusted (and revoked)', !TrustedDevices::isTrusted('staff', $aid)
        && Database::scalar('SELECT revoked_at FROM trusted_devices WHERE id = :id', ['id' => $tid]) !== null);
    TrustedDevices::trust('staff', $aid, 'agent', 'otp');
    check('re-trust brings the same row back', TrustedDevices::isTrusted('staff', $aid)
        && (int) Database::scalar("SELECT COUNT(*) FROM trusted_devices WHERE subject='staff' AND subject_id = :i", ['i' => $aid]) === 1);
    check('revoke by another person refused', !TrustedDevices::revoke($tid, 'x', 'test', 'staff', $said));
    check('revoke by the owner works', TrustedDevices::revoke($tid, 'x', 'test', 'staff', $aid) && !TrustedDevices::isTrusted('staff', $aid));
    TrustedDevices::trust('staff', $aid, 'agent', 'otp');
    TrustedDevices::$deviceHashOverride = hash('sha256', DEV_B);
    TrustedDevices::trust('staff', $aid, 'agent', 'otp');
    $n = TrustedDevices::revokeAll('staff', $aid, 'x', 'test', true);
    check('revokeAll keeping this one: 1 removed, this stays', $n === 1 && TrustedDevices::isTrusted('staff', $aid));
    Database::run("DELETE FROM trusted_devices WHERE subject = 'staff' AND subject_id = :i", ['i' => $aid]);

    section('staff: OTP OFF = exactly as before');
    setS('otp_on', false, 'bool');
    fresh(); TrustedDevices::$deviceHashOverride = hash('sha256', DEV_A); $SENT = [];
    $r = Auth::adminLogin(U, PW);
    check('password opens the session', ($r['ok'] ?? false) === true && empty($r['devices']) && sid() === $aid);
    check('  no code sent, nothing held', $SENT === [] && empty($_SESSION['admin_2fa_pending']));

    section('staff: OTP ON, new device -> one WhatsApp code');
    setS('otp_on', true, 'bool');
    fresh(); $SENT = []; $GLOBALS['ok'] = ['meta'];
    $r = Auth::adminLogin(U, PW);
    check('password accepted but held (nothing open)', sid() === 0 && Auth::newDeviceHold(), json_encode($r));
    check('  held this request (login page shows the code step)', Auth::newDeviceHeldThisRequest());
    check('  code went to the +977 number via meta', ($SENT[1]['to'] ?? '') === '977' . PHONE && ($SENT[1]['ch'] ?? '') === 'meta');
    $code = lastCode();
    $bad = Auth::adminLogin2faVerify('000000' === $code ? '111111' : '000000');
    check('wrong code refused, still held', empty($bad['ok']) && !empty($bad['twofa']) && sid() === 0);
    Auth::resetNewDeviceFlags();
    $v = Auth::adminLogin2faVerify($code);
    check('right code opens the session', ($v['ok'] ?? false) === true && sid() === $aid, json_encode($v));
    check('  this device is now registered', TrustedDevices::isTrusted('staff', $aid, false));
    check('  logged as verified', (int) Database::scalar("SELECT COUNT(*) FROM otp_log WHERE event='verified' AND subject = :s", ['s' => 'admin:' . $aid]) >= 1);

    fresh(); $SENT = [];
    $r = Auth::adminLogin(U, PW);
    check('same device next time: straight in, no code', ($r['ok'] ?? false) === true && sid() === $aid && $SENT === []);

    fresh(); $SENT = []; TrustedDevices::$deviceHashOverride = hash('sha256', DEV_B);
    Auth::adminLogin(U, PW);
    check('another device: held again', sid() === 0 && Auth::newDeviceHold() && count($SENT) >= 1);

    section('staff: no lockout when no channel works');
    fresh(); $SENT = []; $GLOBALS['ok'] = [];
    Database::run("DELETE FROM trusted_devices WHERE subject = 'staff' AND subject_id = :i", ['i' => $aid]);
    $r = Auth::adminLogin(U, PW);
    check('fail-open: signed in with password alone', ($r['ok'] ?? false) === true && sid() === $aid);
    check('  logged fail_open', (int) Database::scalar("SELECT COUNT(*) FROM otp_log WHERE event='fail_open' AND subject = :s", ['s' => 'admin:' . $aid]) >= 1);
    check('  device NOT registered by a fail-open', !TrustedDevices::isTrusted('staff', $aid, false));
    setS('otp_fail_open', false, 'bool');
    fresh(); $SENT = [];
    Auth::adminLogin(U, PW);
    check('fail-open off: held at the code step', sid() === 0 && Auth::newDeviceHold());
    setS('otp_fail_open', true, 'bool');
    $GLOBALS['ok'] = ['meta'];

    section('staff: role list + superadmin always');
    setS('otp_staff_roles', ['manager'], 'json');
    fresh(); $SENT = [];
    $r = Auth::adminLogin(U, PW);
    check('agent not in the role list: no code', ($r['ok'] ?? false) === true && sid() === $aid && $SENT === []);
    fresh(); $SENT = [];
    Auth::adminLogin(SA, PW);
    check('superadmin new device: held even when not listed', sid() === 0 && Auth::newDeviceHold() && count($SENT) >= 1);
    setS('otp_staff_roles', [], 'json');

    section('staff: a number whose country is unknown is never guessed as +91');
    $bareIntl = Auth::staffIntl(['id' => $aid, 'role' => 'agent', 'phone' => PHONE]);
    check('bare 98… with no country: not sent to the +91 twin', $bareIntl !== '91' . PHONE, $bareIntl);

    section('staff: WhatsApp-proven door registers the device');
    fresh(); $SENT = [];
    TrustedDevices::$deviceHashOverride = hash('sha256', 'c' . substr(DEV_A, 1));
    $s = Auth::agentLoginStart('', PHONE, '977' . PHONE);
    check('mobile + WhatsApp code door: code sent through OtpService', ($s['ok'] ?? false) === true && ($SENT[1]['ch'] ?? '') === 'meta', json_encode($s));
    $v = Auth::agentLoginVerify('', PHONE, lastCode(), '977' . PHONE);
    check('  right code opens, no second code', ($v['ok'] ?? false) === true && sid() === $aid && count($SENT) === 2, json_encode($v));
    check('  and registers this device', TrustedDevices::isTrusted('staff', $aid, false));

    section('customer device rows');
    $uid = (int) Database::scalar("SELECT id FROM users WHERE phone = '9812300003'", [], 0);
    if ($uid <= 0) {
        $uid = (int) Database::insert('users', ['phone' => '9812300003', 'full_name' => 'OTP Test Customer', 'country_code' => '977']);
    }
    TrustedDevices::$deviceHashOverride = hash('sha256', DEV_A);
    require_once INCLUDE_PATH . '/customerprofile.php';
    $_SESSION = [];
    CustomerProfile::markVerified($uid, '', [], 'otp');
    check('a proven customer door registers the phone while on', TrustedDevices::isTrusted('customer', $uid, false));
    setS('otp_on', false, 'bool');
    Database::run("DELETE FROM trusted_devices WHERE subject = 'customer' AND subject_id = :i", ['i' => $uid]);
    CustomerProfile::markVerified($uid, '', [], 'otp');
    check('  OFF: nothing registered (live users unchanged)', !TrustedDevices::isTrusted('customer', $uid, false));
    Database::run('DELETE FROM users WHERE id = :id', ['id' => $uid]);
} finally {
    $cleanup();
    foreach ($saved as $k => $row) {
        if ($row === null) {
            Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        } else {
            Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]);
        }
    }
    Settings::flush();
    OtpService::$sendHook = null;
    TrustedDevices::$deviceHashOverride = null;
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
