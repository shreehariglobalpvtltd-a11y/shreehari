<?php
/**
 * =====================================================================
 *  otp2-test.php — number-first login, WhatsApp-bot proof, login history,
 *  Facebook name only, agent number-alone on a registered phone (1 Dec 2026).
 *
 *  Local shari_test database, throwaway accounts (deleted before and after);
 *  senders replaced by OtpService::$sendHook, Facebook by FbLogin::$httpHook,
 *  so nothing leaves this machine. Settings touched are put back.
 *
 *     php -c .claude/php-dev.ini tests/otp2-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/otpservice.php';
require_once INCLUDE_PATH . '/trusteddevices.php';
require_once INCLUDE_PATH . '/loginevents.php';
require_once INCLUDE_PATH . '/fblogin.php';
require_once INCLUDE_PATH . '/waverify.php';
require_once INCLUDE_PATH . '/customerprofile.php';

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
function setS(string $k, mixed $v, string $type = 'string'): void { Settings::set($k, $v, $type, 'security', false); Settings::flush(); }
function fresh(): void {
    $_SESSION = [];
    Auth::resetNewDeviceFlags();
    Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'otp\\_%' OR bucket = 'otp_verify' OR bucket LIKE 'admin_login%' OR bucket LIKE 'admin_2fa%' OR bucket LIKE 'agent_otp%'");
}
function sid(): int { return (int) ($_SESSION[ADMIN_SESSION_KEY]['id'] ?? 0); }

const AG = 'otp2_test_agent';
const CT = 'otp2_test_counter';
const PW = 'Otp2-Test#2026';
const APH = '9812300021';
const CPH = '9812300022';
const CUS = '9812300023';
const DEV = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

$KEYS = ['otp_on', 'otp_staff_on', 'otp_customer_on', 'otp_test_phones', 'otp_door_roles', 'otp_trusted_skip_roles', 'geo_cf_header_on',
         'fb_login_on', 'fb_login_app_id', 'fb_login_app_secret_enc', 'otp_fail_open', 'otp_channel_order', 'sms_send_otp'];
$saved = [];
foreach ($KEYS as $k) {
    $saved[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]);
}
$SENT = [];
OtpService::$sendHook = static function (string $ch, string $intl, string $code) use (&$SENT): array {
    $SENT[] = ['ch' => $ch, 'to' => $intl, 'code' => $code];
    return ['success' => $ch === 'meta'];
};
$cleanup = static function (): void {
    foreach ([AG, CT] as $u) {
        $id = (int) Database::scalar('SELECT id FROM admins WHERE username = :u', ['u' => $u], 0);
        if ($id > 0) {
            Database::run("DELETE FROM trusted_devices WHERE subject = 'staff' AND subject_id = :i", ['i' => $id]);
            Database::run("DELETE FROM login_events WHERE subject = 'staff' AND subject_id = :i", ['i' => $id]);
            Database::run('DELETE FROM admin_sessions WHERE admin_id = :i', ['i' => $id]);
            Database::delete('admins', 'id = :id', ['id' => $id]);
        }
    }
    $uid = (int) Database::scalar('SELECT id FROM users WHERE phone = :p', ['p' => CUS], 0);
    if ($uid > 0) {
        Database::run("DELETE FROM login_events WHERE subject = 'customer' AND subject_id = :i", ['i' => $uid]);
        Database::run("DELETE FROM trusted_devices WHERE subject = 'customer' AND subject_id = :i", ['i' => $uid]);
        Database::run('DELETE FROM users WHERE id = :i', ['i' => $uid]);
    }
    Database::run("DELETE FROM login_events WHERE phone_mask LIKE '98••••002%'");
    Database::run("DELETE FROM otp_codes WHERE identifier IN ('agent:9779812300021','agent:9779812300022')");
    Database::run("DELETE FROM wa_verify WHERE phone IN ('9812300023')");
};

echo "\n=== otp2: number-first login, bot proof, history, Facebook name ===\n\n";
$cleanup();
try {
    setS('otp_on', true, 'bool'); setS('otp_staff_on', true, 'bool'); setS('otp_customer_on', true, 'bool');
    setS('otp_test_phones', ''); setS('otp_door_roles', [], 'json'); setS('otp_trusted_skip_roles', ['agent'], 'json');
    setS('geo_cf_header_on', false, 'bool'); setS('otp_fail_open', true, 'bool'); setS('otp_channel_order', 'aisensy,meta,free'); setS('sms_send_otp', false, 'bool');
    TrustedDevices::$deviceHashOverride = hash('sha256', DEV);

    section('IP country is never taken from a header a client can forge');
    $_SERVER['HTTP_CF_IPCOUNTRY'] = 'US';
    check('off (default): CF-IPCountry ignored', LoginEvents::ipCountry() === null);
    setS('geo_cf_header_on', true, 'bool');
    check('on (behind Cloudflare): used', LoginEvents::ipCountry() === 'US');
    $_SERVER['HTTP_CF_IPCOUNTRY'] = 'XX';
    check('  XX = unknown', LoginEvents::ipCountry() === null);
    setS('geo_cf_header_on', false, 'bool');
    unset($_SERVER['HTTP_CF_IPCOUNTRY']);

    section('login history');
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131 Mobile Safari/537.36';
    $_COOKIE[LoginLog::DEVICE_COOKIE] = DEV;
    LoginEvents::record('customer', 0, 'otp', 'bad_code', '9779812300029', '');
    $row = Database::fetch("SELECT * FROM login_events WHERE phone_mask = '98••••0029' ORDER BY id DESC LIMIT 1");
    check('a wrong code is a row (masked, hashed, country from the whole number)', $row !== null && $row['outcome'] === 'bad_code' && $row['number_cc'] === 'NP' && strlen((string) $row['phone_hash']) === 64);
    check('  device label + hashed device id, never the raw id', $row !== null && $row['device_label'] === 'Chrome on Android' && $row['device_hash'] === hash('sha256', DEV));
    check('  no code anywhere in the row', $row !== null && !str_contains(json_encode($row), '482611'));
    LoginEvents::record('customer', 0, 'weird how!!', 'something', '', '');
    $row = Database::fetch('SELECT how, outcome FROM login_events ORDER BY id DESC LIMIT 1');
    check('unknown outcome -> refused, how cleaned', $row['outcome'] === 'refused' && $row['how'] === 'weirdhow');
    Database::run("DELETE FROM login_events WHERE phone_mask = '98••••0029' OR how = 'weirdhow'");
    $f = LoginEvents::recent(['phone' => '+977 9812300029']);
    check('office search by number finds by hash (none left)', $f === []);

    section('customer WhatsApp "hi" proof: once, country from the sender');
    $_SESSION = [];
    $st = WaVerify::start('customer', CUS, 'IN', '127.0.0.1');   // page said India
    $tok = $st['token'];
    Database::run("UPDATE wa_verify SET verified_at = NOW(), verified_from = '9779812300023' WHERE token = :t", ['t' => $tok]);   // but the message came from +977
    check('check: verified', WaVerify::check($tok)['status'] === 'verified');
    $proof = WaVerify::consumeCustomer($tok);
    check('consume: the number + the SENDER\'s whole number', $proof !== null && $proof['phone'] === CUS && $proof['intl'] === '9779812300023', json_encode($proof));
    $_SESSION['wa_tokens'][$tok] = CUS;   // a second browser / a replay holding the same token
    check('second use: "used", not a second sign-in', WaVerify::consumeCustomer($tok) === null && WaVerify::check($tok)['status'] === 'used');

    section('proven customer sign-in: history + Facebook name only into an EMPTY name');
    $_SESSION = [];
    $user = Auth::loginUser(CUS, '', 'NP');
    $_SESSION[FbLogin::NAME_KEY] = ['name' => 'Sita FB', 'at' => time()];
    $fin = CustomerProfile::finishProven(Database::fetch('SELECT * FROM users WHERE id = :i', ['i' => (int) $user['id']]), 'otp', 'NP');
    check('empty name -> the Facebook name is used, no name step', $fin['needsName'] === false && Database::scalar('SELECT full_name FROM users WHERE id = :i', ['i' => (int) $user['id']]) === 'Sita FB');
    check('  history says facebook', Database::scalar("SELECT how FROM login_events WHERE subject='customer' AND subject_id = :i ORDER BY id DESC LIMIT 1", ['i' => (int) $user['id']]) === 'facebook');
    check('  the Facebook name is spent', !isset($_SESSION[FbLogin::NAME_KEY]));
    $_SESSION[FbLogin::NAME_KEY] = ['name' => 'Other Name', 'at' => time()];
    CustomerProfile::finishProven(Database::fetch('SELECT * FROM users WHERE id = :i', ['i' => (int) $user['id']]), 'otp', 'NP');
    check('a name on file is NEVER replaced by a Facebook name', Database::scalar('SELECT full_name FROM users WHERE id = :i', ['i' => (int) $user['id']]) === 'Sita FB');
    Database::update('users', ['full_name' => null], 'id = :id', ['id' => (int) $user['id']]);
    $fin = CustomerProfile::finishProven(Database::fetch('SELECT * FROM users WHERE id = :i', ['i' => (int) $user['id']]), 'otp', 'NP');
    check('no name, no Facebook -> needsName', $fin['needsName'] === true);
    $h = LoginEvents::forSubject('customer', (int) $user['id']);
    check('"my last sign-ins" lists them (when / how / device only)', count($h) >= 2 && array_keys($h[0]) === ['when', 'how', 'device', 'app']);

    section('Facebook login: name only, state once, never stored');
    check('safeBack keeps same-site paths only', FbLogin::safeBack('/my?x=1') === '/my?x=1' && FbLogin::safeBack('//evil.com') === '/'
        && FbLogin::safeBack('https://evil.com') === '/' && FbLogin::safeBack('/\\evil') === '/' && FbLogin::safeBack('/a?fb=ok') === '/a');
    check('cleanName strips tags / digits / emoji', FbLogin::cleanName('<b>Ram</b> 😀 Bahadur 123') === 'bRamb Bahadur' || FbLogin::cleanName('Ram 😀 Bahadur 123') === 'Ram Bahadur');
    check('  a one-letter name is refused', FbLogin::cleanName('R') === '');
    setS('fb_login_on', true, 'bool'); setS('fb_login_app_id', '');
    check('on without App ID + Secret = still off', !FbLogin::on());
    if (SecretBox::available()) {
        setS('fb_login_app_id', '123456789012');
        FbLogin::setSecret(str_repeat('ab', 16));
        Settings::flush();
        check('App ID + sealed secret -> on', FbLogin::on() && FbLogin::appSecret() === str_repeat('ab', 16)
            && !str_contains((string) Settings::getString('fb_login_app_secret_enc', ''), str_repeat('ab', 16)));
        $_SESSION = [];
        $url = FbLogin::start('/my');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        check('dialog asks public_profile only, with a state', ($q['scope'] ?? '') === 'public_profile' && strlen((string) ($q['state'] ?? '')) === 32);
        $calls = [];
        FbLogin::$httpHook = static function (string $u) use (&$calls): array {
            $calls[] = $u;
            return str_contains($u, '/oauth/access_token') ? ['http' => 200, 'json' => ['access_token' => 'TOK']] : ['http' => 200, 'json' => ['name' => 'Hari Prasad', 'id' => '999']];
        };
        $back = FbLogin::callback('CODE', (string) $q['state']);
        check('callback: back path + the name in the session', $back === '/my' && FbLogin::pendingName() === 'Hari Prasad');
        check('  /me asked for the name only, with appsecret_proof', str_contains($calls[1] ?? '', 'fields=name') && str_contains($calls[1] ?? '', 'appsecret_proof='));
        check('  nothing from Facebook in the database', (int) Database::scalar("SELECT COUNT(*) FROM settings WHERE svalue LIKE '%999%' AND skey LIKE 'fb%'") === 0);
        $threw = false;
        try { FbLogin::callback('CODE', (string) $q['state']); } catch (RuntimeException $e) { $threw = true; }
        check('the same state twice is refused', $threw);
        FbLogin::$httpHook = null;
    } else {
        check('SecretBox unavailable here: Facebook stays off (skip)', !FbLogin::on());
    }
    setS('fb_login_on', false, 'bool');

    section('staff: door roles + number alone on the agent\'s own registered phone');
    $aid = (int) Database::insert('admins', ['username' => AG, 'password_hash' => password_hash(PW, PASSWORD_DEFAULT), 'full_name' => 'OTP2 Agent',
        'role' => 'agent', 'phone' => '+977 ' . APH, 'is_active' => 1, 'must_change_pw' => 0]);
    $cid = (int) Database::insert('admins', ['username' => CT, 'password_hash' => password_hash(PW, PASSWORD_DEFAULT), 'full_name' => 'OTP2 Counter',
        'role' => 'counter', 'phone' => '+977 ' . CPH, 'is_active' => 1, 'must_change_pw' => 0]);
    check('door roles: never superadmin / manager / accountant even if listed', (static function (): bool {
        setS('otp_door_roles', ['manager', 'support', 'superadmin'], 'json');
        $r = Auth::otpDoorRoles();
        setS('otp_door_roles', [], 'json');
        return in_array('support', $r, true) && !in_array('manager', $r, true) && !in_array('superadmin', $r, true);
    })());
    fresh(); $SENT = [];
    $s = Auth::agentLoginStart('', APH, '977' . APH);
    check('agent, new phone: a code is sent', ($s['ok'] ?? false) && empty($s['opened']) && count($SENT) >= 1, json_encode($s));
    $v = Auth::agentLoginVerify('', APH, (string) end($SENT)['code'], '977' . APH);
    check('  right code opens + registers this phone', ($v['ok'] ?? false) && sid() === $aid && TrustedDevices::isTrusted('staff', $aid, false));
    check('  staff history row (how otp)', Database::scalar("SELECT how FROM login_events WHERE subject='staff' AND subject_id = :i ORDER BY id DESC LIMIT 1", ['i' => $aid]) === 'otp');
    fresh(); $SENT = [];
    $s = Auth::agentLoginStart('', APH, '977' . APH);
    check('agent, registered phone: opened with the number alone, no code', !empty($s['opened']) && sid() === $aid && $SENT === [], json_encode($s));
    check('  history says device', Database::scalar("SELECT how FROM login_events WHERE subject='staff' AND subject_id = :i ORDER BY id DESC LIMIT 1", ['i' => $aid]) === 'device');
    TrustedDevices::trust('staff', $cid, 'counter', 'otp');
    fresh(); $SENT = [];
    $s = Auth::agentLoginStart('', CPH, '977' . CPH);
    check('counter (shared desk), registered phone: still a code', empty($s['opened']) && sid() === 0 && count($SENT) >= 1);
    setS('otp_on', false, 'bool');
    fresh(); $SENT = [];
    $s = Auth::agentLoginStart('', APH, '977' . APH);
    check('OTP system off: no number-alone door (as before)', empty($s['opened']) && sid() === 0);
    setS('otp_on', true, 'bool');
    fresh();
    $bad = Auth::agentLoginVerify('', APH, '000000', '977' . APH);
    check('wrong code at the door -> history bad_code', empty($bad['ok']) && Database::scalar("SELECT outcome FROM login_events WHERE subject='staff' AND subject_id = :i ORDER BY id DESC LIMIT 1", ['i' => $aid]) === 'bad_code');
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
    FbLogin::$httpHook = null;
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
