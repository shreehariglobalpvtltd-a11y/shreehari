<?php
/**
 * =====================================================================
 *  /api/v2/auth/* — sign in for every role on both doors (av1, switch
 *  api_v2_auth_on). Wraps the existing primitives, never replaces them:
 *
 *    customer  Auth::issueOtp / verifyOtp on the 10-digit phone (api/otp.php),
 *              OtpService::deliver, Auth::loginUser, CustomerProfile
 *    staff     Auth::otpDoorAccountsFor + the agent-door OTP key
 *              (Auth::agentLoginStart / Verify / Pick in cookie mode)
 *    PIN       TrustedDevices::isTrusted + QuickUnlock::match
 *
 *  mode "token" (default, native apps): answers {tokens} from ApiTokens;
 *  nothing depends on a session between calls (a pick is a pick_token).
 *  mode "cookie" (same-origin web): opens the normal PHP session through
 *  the same Auth functions the old doors use.
 *
 *  A code is sent only while OtpService::activeFor() is true for the number
 *  (otp_on live, or an otp_test_phones number). APP_DEBUG + test phone =
 *  the code comes back as debug_code (local tests only), like api/otp.php.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once INCLUDE_PATH . '/apitokens.php';
require_once INCLUDE_PATH . '/otpservice.php';
require_once INCLUDE_PATH . '/trusteddevices.php';
require_once INCLUDE_PATH . '/loginevents.php';

/** @return array{mode:string, door:string, p10:string, intl:string, country:string} */
function v2_auth_who(array $b): array
{
    $mode = ApiV2::str($b, 'mode', 10) === 'cookie' ? 'cookie' : 'token';
    $door = ApiV2::str($b, 'door', 10) === 'staff' ? 'staff' : 'customer';
    $raw  = ApiV2::str($b, 'mobile', 20);
    $p10  = substr(normalisePhone($raw), -10);
    if (strlen($p10) !== 10 || !Security::isValidPhone($p10, $door === 'staff')) {
        ApiV2::fail('VALIDATION', ['mobile' => 'Enter a 10-digit mobile number.']);
    }
    $cc = preg_replace('/\D/', '', ApiV2::str($b, 'country', 4)) ?? '';
    $country = $cc === '977' ? 'NP' : 'IN';
    $intl = Auth::doorIntl($raw, ($cc === '977' ? '977' : ($cc === '91' ? '91' : '')) . $p10);
    if (str_starts_with($intl, '977')) {
        $country = 'NP';
    }
    if ($mode === 'cookie' && ApiV2::$carrier === 'bearer') {
        ApiV2::fail('BAD_REQUEST', [], 'Cookie sign-in is for the web page, not an app token.');
    }
    return ['mode' => $mode, 'door' => $door, 'p10' => $p10, 'intl' => $intl, 'country' => $country];
}

/** The device a token is bound to: X-SHG-Device (native) or the shg_dev cookie (web). */
function v2_auth_device_header(): void
{
    $h = (string) ($_SERVER['HTTP_X_SHG_DEVICE'] ?? '');
    if ($h !== '' && preg_match('/^[A-Za-z0-9_-]{16,64}$/', $h) === 1) {
        TrustedDevices::$deviceHashOverride = hash('sha256', 'v2dev:' . $h);
    }
}

function v2_auth_debug(string $intl, string $code): array
{
    return (APP_DEBUG && OtpService::isTestPhone($intl)) ? ['debug_code' => $code] : [];
}

/**
 * sec1 (3 Dec 2026): the OTP door's ceiling on code sends for the whole site
 * (otp_global_hourly_cap / otp_global_daily_cap, the same buckets api/otp.php
 * counts) - /api/v2 used to send past it.
 */
function v2_auth_global_cap(): void
{
    $capHour = max(1, Settings::getInt('otp_global_hourly_cap', 150));
    $capDay  = max(1, Settings::getInt('otp_global_daily_cap', 800));
    if (!Security::rateLimit('otp_send_global_h', 'global', $capHour, 3600)
        || !Security::rateLimit('otp_send_global_d', 'global', $capDay, 86400)) {
        Logger::warning('Login code NOT sent: global OTP ceiling reached (API v2)', ['hourCap' => $capHour, 'dayCap' => $capDay], 'otp');
        ApiV2::fail('OTP_UNAVAILABLE');
    }
}

/**
 * sec1 (3 Dec 2026): a number with no staff account gets the SAME answer as one that has
 * an account - the same per-number limits Auth::issueOtp() applies, and the same keys -
 * so the staff door does not tell a stranger which numbers belong to the team.
 */
function v2_auth_neutral_staff(string $intl): array
{
    $id = Security::clean(Auth::agentOtpKey($intl), 191);
    if (!Security::rateLimit('otp_send_login', $id, 1, OTP_RESEND_SECONDS)) {
        ApiV2::fail('RATE_LIMITED', [], 'Please wait a moment before requesting another code.');
    }
    if (!Security::rateLimit('otp_hourly_login', $id, 6, 3600) || !Security::rateLimit('otp_send_any', $id, 8, 3600)) {
        ApiV2::fail('RATE_LIMITED', [], 'Too many codes requested. Please try again in an hour.');
    }
    $order = OtpService::order();
    return ['sent' => true, 'channel' => (string) ($order[0] ?? 'whatsapp'), 'resend_in' => OTP_RESEND_SECONDS];
}

/** Tokens for a proven staff account (role must be an OTP-door role; never an office role - sec1). */
function v2_auth_issue_staff(array $admin, string $via, string $intl): array
{
    if (!ApiV2::tokenRoleOk((string) $admin['role'], 'staff')) {
        ApiV2::fail('ROLE_NOT_ALLOWED');
    }
    v2_auth_device_header();
    $dev = TrustedDevices::trust('staff', (int) $admin['id'], (string) $admin['role'], $via === 'pin' ? 'pin' : 'otp');
    $pair = ApiTokens::issue('staff', (int) $admin['id'], (string) $admin['role'], $dev, 'staff');
    LoginEvents::record('staff', (int) $admin['id'], $via === 'pin' ? 'pin' : 'otp', 'ok', $intl, '', (string) $admin['role']);
    Logger::audit('api.login', 'admin', (string) $admin['id'], null, ['via' => $via, 'token' => $pair['token_id'], 'device' => $dev], 'App token issued');
    unset($pair['token_id']);
    return ['signed_in' => true, 'mode' => 'token', 'tokens' => $pair,
        'subject' => ['kind' => 'staff', 'id' => (int) $admin['id'], 'role' => (string) $admin['role'],
            'name' => (string) $admin['full_name'], 'perms' => Auth::rolePermissions((string) $admin['role'])]];
}

/* ------------------------------------------------------------------ */

function v2_otpRequest(array $ctx): array
{
    $w = v2_auth_who(ApiV2::body());
    if (!Security::rateLimit('v2_otp_ip', Security::clientIp(), 10, 300)) {
        ApiV2::fail('RATE_LIMITED');
    }

    if ($w['door'] === 'staff') {
        if ($w['mode'] === 'cookie') {
            $r = Auth::agentLoginStart('', $w['p10'], $w['intl']);
            if (!empty($r['opened'])) {
                return ['sent' => false, 'signed_in' => true, 'mode' => 'cookie', 'devices_hold' => !empty($r['devices'])];
            }
            if (!$r['ok']) {
                // the neutral reply for "no such account" too: nothing about who exists
                return ['sent' => !empty($r['nomatch']), 'resend_in' => OTP_RESEND_SECONDS];
            }
            return ['sent' => true, 'resend_in' => (int) ($r['resend'] ?? OTP_RESEND_SECONDS)];
        }
        if (!OtpService::activeFor('staff', $w['intl'])) {
            ApiV2::fail('OTP_UNAVAILABLE');
        }
        v2_auth_global_cap();
        $list = Auth::otpDoorAccountsFor($w['p10'], $w['intl']);
        if ($list === []) {
            return v2_auth_neutral_staff($w['intl']);   // neutral: nothing about who exists (sec1: same keys, same limits)
        }
        $otp = Auth::issueOtp(Auth::agentOtpKey($w['intl']), 'login', 'whatsapp', OtpService::expiryMinutes());
        if (!$otp['ok']) {
            ApiV2::fail('RATE_LIMITED', [], (string) ($otp['error'] ?? ''));
        }
        $d = OtpService::deliver($w['intl'], (string) $otp['code'], 'staff', 'admin:' . (int) $list[0]['id']);
        Logger::audit('agent.otp.sent', 'admin', (string) $list[0]['id'], null, ['channel' => $d['channel'], 'api' => 'v2'], 'Login code issued (API v2)');
        if (!$d['sent'] && v2_auth_debug($w['intl'], '') === []) {
            ApiV2::fail('OTP_UNAVAILABLE');
        }
        return ['sent' => (bool) $d['sent'], 'channel' => (string) $d['channel'], 'resend_in' => OTP_RESEND_SECONDS]
            + v2_auth_debug($w['intl'], (string) $otp['code']);
    }

    // customer
    if (!OtpService::activeFor('customer', $w['intl'])) {
        ApiV2::fail('OTP_UNAVAILABLE');
    }
    v2_auth_global_cap();
    $otp = Auth::issueOtp($w['p10'], 'login', 'sms', OtpService::expiryMinutes());
    if (!$otp['ok']) {
        ApiV2::fail('RATE_LIMITED', [], (string) ($otp['error'] ?? ''));
    }
    $d = OtpService::deliver($w['intl'], (string) $otp['code'], 'customer', 'phone');
    if (!$d['sent'] && v2_auth_debug($w['intl'], '') === []) {
        ApiV2::fail('OTP_UNAVAILABLE');
    }
    return ['sent' => (bool) $d['sent'], 'channel' => (string) $d['channel'], 'resend_in' => OTP_RESEND_SECONDS]
        + v2_auth_debug($w['intl'], (string) $otp['code']);
}

function v2_otpVerify(array $ctx): array
{
    $b = ApiV2::body();
    $w = v2_auth_who($b);
    $code = Security::digits($b['code'] ?? '', OTP_LENGTH);
    if (strlen($code) !== OTP_LENGTH) {
        ApiV2::fail('VALIDATION', ['code' => 'Enter the ' . OTP_LENGTH . '-digit code.']);
    }

    if ($w['door'] === 'staff') {
        if ($w['mode'] === 'cookie') {
            $r = Auth::agentLoginVerify('', $w['p10'], $code, $w['intl']);
            if (!$r['ok']) {
                ApiV2::fail('OTP_INVALID', [], (string) ($r['error'] ?? ''));
            }
            if (!empty($r['choose'])) {
                return ['signed_in' => false, 'mode' => 'cookie', 'accounts' => $r['choose']];
            }
            $a = Auth::admin();
            return ['signed_in' => $a !== null, 'mode' => 'cookie', 'devices_hold' => !empty($r['devices']),
                'subject' => $a === null ? null : ['kind' => 'staff', 'id' => (int) $a['id'], 'role' => (string) $a['role']]];
        }
        if (!Security::rateLimit('agent_otp_verify', Security::clientIp(), 10, 600, LOGIN_LOCKOUT_MIN * 60)) {
            ApiV2::fail('RATE_LIMITED');
        }
        $list = Auth::otpDoorAccountsFor($w['p10'], $w['intl']);
        $check = Auth::verifyOtp(Auth::agentOtpKey($w['intl']), $code, 'login');
        if (!$check['ok'] || $list === []) {
            if ($list !== []) {
                LoginEvents::record('staff', (int) $list[0]['id'], 'otp', 'bad_code', $w['intl'], '', (string) $list[0]['role']);
            }
            ApiV2::fail(str_contains(strtolower((string) ($check['error'] ?? '')), 'expire') ? 'OTP_EXPIRED' : 'OTP_INVALID');
        }
        if (count($list) > 1) {
            $tok = bin2hex(random_bytes(16));
            Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('v2_pick', :k, :v, 'api')",
                ['k' => hash('sha256', $tok), 'v' => json_encode(['p' => $w['p10'], 'intl' => $w['intl'], 'exp' => time() + 300,
                    'ids' => array_map(static fn(array $a): int => (int) $a['id'], $list)])]);
            return ['signed_in' => false, 'mode' => 'token', 'pick_token' => $tok, 'accounts' => array_map(static fn(array $a): array => [
                'id' => (int) $a['id'], 'name' => (string) $a['full_name'], 'role' => (string) $a['role']], $list)];
        }
        OtpService::log('verified', 'staff', $w['intl'], '', 'api v2', 'admin:' . (int) $list[0]['id']);
        return v2_auth_issue_staff($list[0], 'otp', $w['intl']);
    }

    // customer: the same chain as api/otp.php verify
    $check = Auth::verifyOtp($w['p10'], $code, 'login');
    if (!$check['ok']) {
        OtpService::log('bad_code', 'customer', $w['intl'], '', (string) ($check['error'] ?? ''), 'phone');
        LoginEvents::record('customer', 0, 'otp', 'bad_code', $w['p10'], $w['country']);
        ApiV2::fail(str_contains(strtolower((string) ($check['error'] ?? '')), 'expire') ? 'OTP_EXPIRED' : 'OTP_INVALID');
    }
    $name = ApiV2::str($b, 'name', 120);
    $user = Auth::loginUser($w['p10'], $name, $w['country']);
    require_once INCLUDE_PATH . '/customerprofile.php';
    OtpService::log('verified', 'customer', $w['intl'], '', 'api v2', 'user:' . (int) $user['id']);
    $row = Database::fetch('SELECT * FROM users WHERE id = :id', ['id' => (int) $user['id']]) ?? $user;
    if ($w['mode'] === 'cookie') {
        CustomerProfile::markVerified((int) $user['id'], '', [], 'otp');   // remember-me + trust this browser
        $fin = CustomerProfile::finishProven($row, 'otp', $w['country']);
        return ['signed_in' => true, 'mode' => 'cookie', 'needs_name' => $fin['needsName'],
            'subject' => ['kind' => 'customer', 'id' => (int) $user['id'], 'role' => 'customer']];
    }
    // token: the session loginUser opened is never kept (no cookie goes back)
    ApiV2::detachSession();
    v2_auth_device_header();
    $dev = TrustedDevices::trust('customer', (int) $user['id'], 'customer', 'otp');
    $fin = CustomerProfile::finishProven($row, 'otp', $w['country']);
    $pair = ApiTokens::issue('customer', (int) $user['id'], 'customer', $dev, 'customer');
    Logger::audit('api.login', 'user', (string) $user['id'], null, ['via' => 'otp', 'token' => $pair['token_id'], 'device' => $dev], 'App token issued');
    unset($pair['token_id']);
    return ['signed_in' => true, 'mode' => 'token', 'needs_name' => $fin['needsName'], 'tokens' => $pair,
        'subject' => ['kind' => 'customer', 'id' => (int) $user['id'], 'role' => 'customer', 'name' => (string) ($row['full_name'] ?? '')]];
}

/** One mobile, several staff IDs: open the one picked (pick_token from /auth/otp/verify, 5 min, one try). */
function v2_pick(array $ctx): array
{
    $b  = ApiV2::body();
    $id = ApiV2::int($b, 'account_id');
    if (ApiV2::str($b, 'mode', 10) === 'cookie') {
        $r = Auth::agentLoginPick($id);
        if (!$r['ok']) {
            ApiV2::fail('AUTH_REQUIRED', [], (string) ($r['error'] ?? ''));
        }
        $a = Auth::admin();
        return ['signed_in' => $a !== null, 'mode' => 'cookie', 'devices_hold' => !empty($r['devices'])];
    }
    $tok = ApiV2::str($b, 'pick_token', 40);
    if (preg_match('/^[a-f0-9]{32}$/', $tok) !== 1) {
        ApiV2::fail('VALIDATION', ['pick_token' => 'Missing.']);
    }
    $k = hash('sha256', $tok);
    $row = Database::fetch("SELECT kvalue FROM kv_store WHERE kscope = 'v2_pick' AND kkey = :k", ['k' => $k]);
    // burn first: one try
    if ($row === null || Database::run("DELETE FROM kv_store WHERE kscope = 'v2_pick' AND kkey = :k", ['k' => $k]) !== 1) {
        ApiV2::fail('AUTH_REQUIRED', [], 'Sign in again.');
    }
    $p = json_decode((string) $row['kvalue'], true) ?: [];
    if ((int) ($p['exp'] ?? 0) < time() || !in_array($id, array_map('intval', (array) ($p['ids'] ?? [])), true)) {
        ApiV2::fail('AUTH_REQUIRED', [], 'Sign in again.');
    }
    foreach (Auth::otpDoorAccountsFor((string) $p['p'], (string) $p['intl']) as $a) {
        if ((int) $a['id'] === $id) {
            Logger::audit('agent.login.pick', 'admin', (string) $id, null, ['api' => 'v2'], 'Picked one of ' . count((array) $p['ids']) . ' IDs on one WhatsApp number');
            return v2_auth_issue_staff($a, 'otp', (string) $p['intl']);
        }
    }
    ApiV2::fail('AUTH_REQUIRED', [], 'That ID cannot be opened now: sign in again.');
}

/** Trusted device + PIN / pattern (staff). The device must have proved the number with a code before. */
function v2_pin(array $ctx): array
{
    require_once INCLUDE_PATH . '/quickunlock.php';
    $b = ApiV2::body();
    $b['door'] = 'staff';
    $w = v2_auth_who($b);
    $kind = ApiV2::str($b, 'kind', 10) === 'pattern' ? 'pattern' : 'pin';
    $value = ApiV2::str($b, 'value', 40);
    v2_auth_device_header();
    $ids = [];
    foreach (Auth::otpDoorAccountsFor($w['p10'], $w['intl']) as $a) {
        if (TrustedDevices::isTrusted('staff', (int) $a['id'])) {
            $ids[] = (int) $a['id'];
        }
    }
    if ($ids === []) {
        ApiV2::fail('DEVICE_NOT_TRUSTED');
    }
    $m = QuickUnlock::match($ids, $kind, $value);
    if (empty($m['ok']) || empty($m['admin'])) {
        $err = (string) ($m['error'] ?? '');
        ApiV2::fail(stripos($err, 'many') !== false || stripos($err, 'lock') !== false ? 'PIN_LOCKED' : 'PIN_INVALID');
    }
    $admin = $m['admin'];
    if ($w['mode'] === 'cookie') {
        try {
            Auth::openAdminWithoutPassword($admin, $kind);
        } catch (RuntimeException $e) {
            ApiV2::fail('FORBIDDEN', [], $e->getMessage());
        }
        return ['signed_in' => Auth::admin() !== null, 'mode' => 'cookie'];
    }
    if (Auth::admin2faEnabled((int) $admin['id'])) {
        ApiV2::fail('ROLE_NOT_ALLOWED', [], 'This account uses 2FA: sign in on the office page.');
    }
    return v2_auth_issue_staff($admin, 'pin', $w['intl']);
}

function v2_refresh(array $ctx): array
{
    $pair = ApiTokens::refresh(ApiV2::str(ApiV2::body(), 'refresh_token', 60));
    // the account is re-checked on every refresh, not only on use
    if ($pair['subject_kind'] === 'staff') {
        $a = Database::fetch('SELECT is_active, role, locked_until FROM admins WHERE id = :id', ['id' => $pair['subject_id']]);
        $ok = $a !== null && (int) $a['is_active'] === 1
            && !(!empty($a['locked_until']) && strtotime((string) $a['locked_until']) > time());
        /* sec1 fix: an active account whose role / door may not hold an app token (an office admin2fa
           token after api_v2_admin_bearer_on went OFF) is not an inactive account: say so, in the audit
           trail and in the answer: ROLE_NOT_ALLOWED (the code GET /me gives such a token), as a 401 so the
           app drops both tokens and shows the sign-in screen, like any failed refresh. */
        if ($ok && !ApiV2::tokenRoleOk((string) $a['role'], (string) ($pair['door'] ?? ''))) {
            ApiTokens::revoke((int) $pair['token_id'], (string) ($pair['door'] ?? '') === 'admin2fa' ? 'office tokens switched off' : 'role not allowed on app tokens');
            ApiV2::fail('ROLE_NOT_ALLOWED', [], '', '', 401);
        }
    } else {
        $ok = (int) Database::scalar('SELECT COUNT(*) FROM users WHERE id = :id AND is_blocked = 0', ['id' => $pair['subject_id']], 0) === 1;
    }
    if (!$ok) {
        ApiTokens::revoke((int) $pair['token_id'], 'account inactive');
        ApiV2::fail('ACCOUNT_INACTIVE', [], '', '', 401);
    }
    unset($pair['token_id'], $pair['subject_kind'], $pair['subject_id'], $pair['role'], $pair['door']);
    return ['tokens' => $pair];
}

function v2_logout(array $ctx): array
{
    $s = $ctx['subject'];
    if (ApiV2::$carrier === 'bearer' && ApiV2::$tokenRow !== null) {
        ApiTokens::revoke((int) ApiV2::$tokenRow['id'], 'signed out');
        return ['signed_out' => true];
    }
    if ($s['kind'] === 'staff') {
        Auth::adminLogout();
    } elseif ($s['kind'] === 'customer') {
        Auth::logoutUser();
    }
    return ['signed_out' => true];
}

/** Other IDs on the signed-in staff member's own WhatsApp number (account switcher). */
function v2_accounts(array $ctx): array
{
    $s = $ctx['subject'];
    $a = Database::fetch('SELECT id, phone FROM admins WHERE id = :id', ['id' => (int) $s['id']]);
    $p10 = substr(normalisePhone((string) ($a['phone'] ?? '')), -10);
    if (strlen($p10) !== 10) {
        return ['accounts' => []];
    }
    require_once INCLUDE_PATH . '/teamportal.php';
    $intl = TeamPortal::intlFor($p10, $a);
    $out = [];
    foreach ($intl !== '' ? Auth::otpDoorAccountsFor($p10, $intl) : [] as $row) {
        $out[] = ['id' => (int) $row['id'], 'name' => (string) $row['full_name'], 'role' => (string) $row['role'], 'current' => (int) $row['id'] === (int) $s['id']];
    }
    return ['accounts' => $out];
}

function v2_devices(array $ctx): array
{
    $s = $ctx['subject'];
    if ($s['kind'] === 'driver') {
        ApiV2::fail('FORBIDDEN');
    }
    v2_auth_device_header();
    $kind = $s['kind'] === 'staff' ? 'staff' : 'customer';
    $mine = ApiV2::$tokenRow !== null ? (int) (ApiV2::$tokenRow['trusted_device_id'] ?? 0) : 0;
    $out = [];
    foreach (TrustedDevices::listFor($kind, (int) $s['id']) as $d) {
        $out[] = [
            'id' => (int) $d['id'], 'label' => (string) ($d['label'] ?? ''), 'app' => (string) ($d['app'] ?? ''),
            'last_seen_at' => (string) ($d['last_seen_at'] ?? ''), 'created_at' => (string) ($d['created_at'] ?? ''),
            'expires' => (string) ($d['expires'] ?? ''),
            'this_device' => ($mine > 0 && (int) $d['id'] === $mine) || !empty($d['current']),
        ];
    }
    return ['devices' => $out, 'trust_days' => TrustedDevices::trustDays()];
}

function v2_deviceRemove(array $ctx): array
{
    $s = $ctx['subject'];
    if ($s['kind'] === 'driver') {
        ApiV2::fail('FORBIDDEN');
    }
    $id = (int) ($ctx['params']['id'] ?? 0);
    $kind = $s['kind'] === 'staff' ? 'staff' : 'customer';
    $by = ($kind === 'staff' ? 'admin:' : 'customer:') . (int) $s['id'];
    if ($id <= 0 || !TrustedDevices::revoke($id, $by, 'removed by owner (app)', $kind, (int) $s['id'])) {
        ApiV2::fail('NOT_FOUND');
    }
    $n = ApiTokens::revokeDevice($id, 'device removed');
    return ['removed' => true, 'tokens_ended' => $n];
}

/* ---------------- .in -> .network hand-off (TWO-DOORS.md) ---------------- */

/** A signed-in staff member on the customer door asks for a one-time link to the staff door. */
function v2_handoffCreate(array $ctx): array
{
    require_once INCLUDE_PATH . '/opshub.php';
    $s = $ctx['subject'];
    if (ApiV2::$carrier !== 'cookie') {
        ApiV2::fail('BAD_REQUEST', [], 'The hand-off is for the web page.');
    }
    $code = ApiTokens::handoffCreate((int) $s['id']);
    Logger::audit('api.handoff.create', 'admin', (string) $s['id'], null, null, 'One-time link to the staff door');
    return ['url' => rtrim(OpsHub::staffBase(), '/') . '/api/v2/auth/handoff/' . $code, 'expires_in' => ApiTokens::HANDOFF_TTL];
}

/** Opened on the staff door: the code (60 s, once) opens the same account there, then the staff home. */
function v2_handoffRedeem(array $ctx): array
{
    $code = (string) ($ctx['params']['code'] ?? '');
    $id = ApiTokens::handoffRedeem($code);
    $admin = $id !== null ? Database::fetch('SELECT * FROM admins WHERE id = :id', ['id' => $id]) : null;
    if ($admin === null) {
        ApiV2::fail('HANDOFF_INVALID');
    }
    try {
        Auth::openAdminWithoutPassword($admin, 'handoff');
    } catch (RuntimeException $e) {
        ApiV2::fail('FORBIDDEN', [], $e->getMessage());
    }
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('Location: /admin/home.php', true, 302);
    }
    exit;
}
