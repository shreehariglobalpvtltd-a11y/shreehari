<?php
/**
 * =====================================================================
 *  otp3-test.php — WhatsApp bot code, permanent registered devices,
 *  automatic OTP template, password-free switch (1 Dec 2026).
 *
 *  Local shari_test database, throwaway accounts (deleted before and after);
 *  senders replaced by OtpService::$sendHook, Facebook by FbLogin::$httpHook,
 *  so nothing leaves this machine. Settings touched are put back.
 *
 *     php -c .claude/php-dev.ini tests/otp3-test.php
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

const BP  = '9812300031';
const DEV = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
$KEYS = ['otp_on', 'otp_customer_on', 'otp_staff_on', 'otp_test_phones', 'otp_bot_code_on', 'otp_trust_days', 'login_password_free_on',
         'otp_door_roles', 'aisensy_tpl_login_otp', 'otp_tpl_auto_state'];
$saved = [];
foreach ($KEYS as $k) {
    $saved[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]);
}
$cleanup = static function (): void {
    Database::run('DELETE FROM otp_codes WHERE identifier = :p', ['p' => BP]);
    Database::run("DELETE FROM rate_limits WHERE bucket = 'otp_bot_code' OR bucket LIKE 'otp\\_%'");
    Database::run("DELETE FROM trusted_devices WHERE subject = 'staff' AND subject_id = 987654321");
    Database::run("DELETE FROM otp_log WHERE phone_mask LIKE '%0031'");
};
$clearSend = static function (): void {
    Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'otp\\_send%' OR bucket LIKE 'otp\\_hourly%'");
};

echo "\n=== otp3: WhatsApp bot code, permanent devices, auto template, password-free ===\n\n";
$cleanup();
try {
    setS('otp_on', true, 'bool'); setS('otp_customer_on', true, 'bool'); setS('otp_staff_on', true, 'bool');
    setS('otp_test_phones', ''); setS('otp_bot_code_on', true, 'bool');

    section('WhatsApp bot answers "code" with a login code');
    check('other text: not for the bot-code door', WaVerify::botCode('9779812300031', 'hello, bus kati baje?') === null);
    $r = WaVerify::botCode('9779812300031', ' Code ');
    $m = [];
    preg_match('/(?<!\d)(\d{6})(?!\d)/', (string) $r, $m);
    check('"Code" -> a reply with a 6-digit code', $r !== null && isset($m[1]), (string) $r);
    check('  the code signs this number in (customer identifier = the 10 digits)', isset($m[1]) && (Auth::verifyOtp(BP, $m[1], 'login')['ok'] ?? false) === true);
    $clearSend();
    check('  "कोड" in Nepali works too', preg_match('/\d{6}/', (string) WaVerify::botCode('9779812300031', 'कोड')) === 1);
    $clearSend();
    WaVerify::botCode('9779812300031', 'otp');
    $r4 = (string) WaVerify::botCode('9779812300031', 'otp');
    check('more than 3 in 10 minutes: a wait message, no code', $r4 !== '' && preg_match('/(?<!\d)\d{6}(?!\d)/', $r4) !== 1, $r4);
    check('otp_log: sent via the bot, no code in it', (int) Database::scalar("SELECT COUNT(*) FROM otp_log WHERE channel = 'bot' AND phone_mask LIKE '%0031'") >= 1
        && (int) Database::scalar("SELECT COUNT(*) FROM otp_log WHERE phone_mask LIKE '%0031' AND detail REGEXP '[0-9]{6}'") === 0);
    setS('otp_on', false, 'bool');
    check('OTP system off: "code" goes to the normal bot (null)', WaVerify::botCode('9779812300031', 'code') === null);
    setS('otp_on', true, 'bool');
    setS('otp_bot_code_on', false, 'bool');
    check('otp_bot_code_on off: null', WaVerify::botCode('9779812300031', 'code') === null);
    setS('otp_bot_code_on', true, 'bool');

    section('staff "hi" login: YES is a tap button, होइन cancels');
    $_SESSION = [];
    $st = WaVerify::start('login', '9812300031', 'NP', '127.0.0.1');
    $rep = WaVerify::inbound('9779812300031', $st['text']);
    check('the hi is answered with the question + two tap buttons', $rep !== null && count(WaVerify::$replyButtons) === 2
        && WaVerify::$replyButtons[0]['id'] === 'shg:ho' && WaVerify::$replyButtons[1]['id'] === 'shg:hoina');
    check('  not proven yet (waiting for the tap)', WaVerify::check($st['token'])['status'] === 'confirm');
    $rep = WaVerify::inbound('9779812300031', 'ho');   // what the webhook reads from the "shg:ho" button
    check('tap "हो" -> approved, no buttons on that reply', $rep !== null && WaVerify::$replyButtons === [] && WaVerify::check($st['token'])['status'] === 'verified');
    $_SESSION = [];
    $st2 = WaVerify::start('login', '9812300031', 'NP', '127.0.0.1');
    WaVerify::inbound('9779812300031', $st2['text']);
    $rep = WaVerify::inbound('9779812300031', 'hoina');
    check('tap "होइन" -> cancelled, nothing opens', $rep !== null && str_contains($rep, 'Cancelled') && WaVerify::check($st2['token'])['status'] === 'expired');
    check('  "hoina" with nothing waiting goes to the normal bot (null)', WaVerify::inbound('9779812300031', 'hoina') === null);
    $_SESSION = [];
    $st3 = WaVerify::start('customer', '9812300031', 'NP', '127.0.0.1');
    WaVerify::inbound('9779812300031', $st3['text']);
    check('customer hi: one message, no buttons, proven at once', WaVerify::$replyButtons === [] && WaVerify::check($st3['token'])['status'] === 'verified');
    Database::run("DELETE FROM wa_verify WHERE phone = '9812300031'");

    section('registered device: permanent (0) or N days');
    TrustedDevices::$deviceHashOverride = hash('sha256', DEV);
    setS('otp_trust_days', 0, 'int');
    TrustedDevices::trust('staff', 987654321, 'agent', 'otp');
    Database::run("UPDATE trusted_devices SET last_seen_at = :t WHERE subject = 'staff' AND subject_id = 987654321", ['t' => date('Y-m-d H:i:s', time() - 900 * 86400)]);
    check('0 = permanent: unused for 900 days, still registered', TrustedDevices::trustDays() === 0 && TrustedDevices::isTrusted('staff', 987654321, false));
    check('  list shows ∞, expireIdle removes nothing', (TrustedDevices::listFor('staff', 987654321)[0]['expires'] ?? '') === '∞' && TrustedDevices::expireIdle() === 0);
    setS('otp_trust_days', 30, 'int');
    check('30 days: the same device is now past it', !TrustedDevices::isTrusted('staff', 987654321, false));
    TrustedDevices::$deviceHashOverride = null;

    section('AiSensy login template looks after itself');
    $created = [];
    $GLOBALS['TPL_LIST'] = [['name' => 'shg_ticket_image', 'status' => 'APPROVED', 'category' => 'UTILITY']];
    OtpService::$aisensyHook = static function (string $what, ?array $body) use (&$created): array {
        if ($what === 'create') {
            $created[] = $body;
            return ['http' => 200, 'response' => ['id' => 'x']];
        }
        return $GLOBALS['TPL_LIST'];
    };
    setS('aisensy_tpl_login_otp', 'shg_login_otp'); setS('otp_tpl_auto_state', '');
    $st = OtpService::autoTemplate(true);
    check('no auth template: asks AiSensy to create shg_login_otp (Meta AUTHENTICATION body)', $st['status'] === 'SUBMITTED' && count($created) === 1
        && ($created[0]['category'] ?? '') === 'AUTHENTICATION' && ($created[0]['components'][2]['buttons'][0]['otp_type'] ?? '') === 'COPY_CODE', json_encode($st));
    OtpService::autoTemplate(false);
    check('  not again within 6 hours', count($created) === 1);
    $GLOBALS['TPL_LIST'][] = ['name' => 'shg_login_otp', 'status' => 'PENDING', 'category' => 'AUTHENTICATION'];
    $st = OtpService::autoTemplate(true);
    check('pending: waits, no second create', $st['status'] === 'PENDING' && count($created) === 1, json_encode($st));
    $GLOBALS['TPL_LIST'] = [['name' => 'otp_verify_hindi', 'status' => 'APPROVED', 'category' => 'AUTHENTICATION']];
    $st = OtpService::autoTemplate(true);
    Settings::flush();
    check('any APPROVED authentication template is picked up and used', $st['status'] === 'APPROVED' && OtpService::aisensyTemplate() === 'otp_verify_hindi');
    OtpService::$aisensyHook = static fn(string $w, ?array $b): array => $w === 'create' ? ['http' => 400, 'response' => ['message' => 'Object with ID 123 does not exist']] : [];
    setS('aisensy_tpl_login_otp', 'shg_login_otp'); setS('otp_tpl_auto_state', '');
    $st = OtpService::autoTemplate(true);
    check('AiSensy / Meta refusing: FAILED with the reason kept for the admin page', $st['status'] === 'FAILED' && str_contains($st['error'], 'does not exist'), $st['error']);
    OtpService::$aisensyHook = null;

    section('password-free switch');
    setS('otp_door_roles', [], 'json'); setS('login_password_free_on', false, 'bool');
    check('off: superadmin / manager never on the mobile + code door', !in_array('superadmin', Auth::otpDoorRoles(), true) && !in_array('manager', Auth::otpDoorRoles(), true));
    setS('login_password_free_on', true, 'bool');
    check('on: every office role opens with mobile + code', in_array('superadmin', Auth::otpDoorRoles(), true) && in_array('accountant', Auth::otpDoorRoles(), true) && !in_array('viewer', Auth::otpDoorRoles(), true));
    setS('otp_on', false, 'bool');
    check('  works without the OTP master switch (the WhatsApp "hi" door needs no paid code)', in_array('superadmin', Auth::otpDoorRoles(), true));
    $tfa = (int) Database::insert('admins', ['username' => 'otp4_test_2fa', 'password_hash' => password_hash('Otp4-Test#2026', PASSWORD_DEFAULT),
        'full_name' => 'OTP4 2FA', 'role' => 'manager', 'phone' => '+977 9812300039', 'is_active' => 1, 'must_change_pw' => 0]);
    Auth::setAdmin2fa($tfa, true, 0); Settings::flush();
    $ids = array_map(static fn(array $a): int => (int) $a['id'], Auth::otpDoorAccounts('9812300039'));
    check('  a 2FA manager is on the WhatsApp door (the WhatsApp proof is the code)', in_array($tfa, $ids, true));
    setS('login_password_free_on', false, 'bool');
    $ids = array_map(static fn(array $a): int => (int) $a['id'], Auth::otpDoorAccounts('9812300039'));
    check('  switch off: the 2FA manager is NOT on the door (as before)', !in_array($tfa, $ids, true));
    Auth::setAdmin2fa($tfa, false, 0);
    Database::delete('admins', 'id = :id', ['id' => $tfa]);
    check('code channel: not "ready" locally (no AiSensy plan / Meta template)', OtpService::codeChannelReady() === false);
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
    OtpService::$aisensyHook = null;
    TrustedDevices::$deviceHashOverride = null;
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);

