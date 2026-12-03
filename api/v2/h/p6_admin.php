<?php
/**
 * =====================================================================
 *  POST /api/v2/auth/admin/token (sec1, 3 Dec 2026; switch api_v2_admin_bearer_on).
 *
 *  superadmin / manager / accountant never get an app token from the OTP or PIN
 *  doors (ApiV2::tokenRoleOk). This route is their only way, and only on top of
 *  an existing WEB sign-in (the cookie: password / PIN / pattern + every rule of
 *  the office door, 2FA included) plus a SECOND step now. A web session opened
 *  any other way (WhatsApp code alone, remember-me, trusted device, face, birth
 *  date, passkey) is refused with 403 ADMIN_2FA_REQUIRED before either step:
 *
 *    1. {"step":"code"}                  a WhatsApp code to the account's own number
 *       {"code":"123456"}                that code -> tokens
 *    2. {"passkey":{id, clientDataJSON, authenticatorData, signature}}
 *       an assertion of a passkey registered to this account (challenge from
 *       GET /api/team-passkey.php?op=login-options) -> tokens
 *
 *  The token is short: access ApiTokens::ADMIN_ACCESS_TTL (15 min), refresh
 *  ApiTokens::ADMIN_REFRESH_TTL (12 h, never extended by a refresh), door
 *  'admin2fa'. Switch OFF = 404 API_OFF here, and every admin2fa token stops
 *  working on its next call (ApiV2::tokenRoleOk).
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

/** Web sign-in doors that are a knowledge factor (a WhatsApp code is then a real second one). */
const V2_ADMIN_KNOW_DOORS = ['password', 'pin', 'pattern'];

function v2_admin_otp_id(int $adminId): string
{
    return 'v2admin:' . $adminId;
}

function v2_adminToken(array $ctx): array
{
    $s = $ctx['subject'];
    if (ApiV2::$carrier !== 'cookie') {
        ApiV2::fail('BAD_REQUEST', [], 'Ask for an office app token from the signed-in web page.');
    }
    if (!in_array((string) $s['role'], ApiV2::ADMIN_BEARER_ROLES, true)) {
        ApiV2::fail('BAD_REQUEST', [], 'This route is for superadmin / manager / accountant. Other roles sign in with /auth/otp/verify or /auth/pin.');
    }
    $sess = Auth::admin() ?? [];
    $via = (string) ($sess['via'] ?? '');
    /* The password doors (admin/login.php, the agent / team password door, password + 2FA code) open
       the session with via '' and via_otp false - name them 'password'. A WhatsApp-code / device /
       remember-me / face / birth-date session keeps its own via and is refused below. */
    if ($via === '' && empty($sess['via_otp'])) {
        $via = 'password';
    }
    $id = (int) $s['id'];
    $a = Database::fetch('SELECT id, username, full_name, role, phone, is_active, locked_until FROM admins WHERE id = :id', ['id' => $id]);
    if ($a === null || (int) $a['is_active'] !== 1 || (!empty($a['locked_until']) && strtotime((string) $a['locked_until']) > time())) {
        ApiV2::fail('ACCOUNT_INACTIVE');
    }
    $b = ApiV2::body();

    /* The first factor must be a knowledge door (password / PIN / pattern) for BOTH second steps (sec1 review
       fix: the passkey step used to run before this check, so a remember-me / device / face / birth-date /
       WhatsApp-code-only session could mint an office token with a passkey alone). */
    if (!in_array($via, V2_ADMIN_KNOW_DOORS, true)) {
        Logger::audit('api.admin_token.refused', 'admin', (string) $id, null, ['why' => 'first sign-in not a password / PIN / pattern', 'via' => mb_substr($via, 0, 30)],
            'Office app token: web sign-in was not a password / PIN / pattern');
        ApiV2::fail('ADMIN_2FA_REQUIRED', [], 'Sign in on the web with your password, PIN or pattern first.');
    }

    /* ---- passkey ---- */
    if (is_array($b['passkey'] ?? null)) {
        require_once INCLUDE_PATH . '/passkeys.php';
        try {
            $row = Passkeys::assert((array) $b['passkey']);
        } catch (Throwable $e) {
            Logger::audit('api.admin_token.refused', 'admin', (string) $id, null, ['why' => 'passkey'], 'Office app token: passkey did not verify');
            ApiV2::fail('ADMIN_2FA_REQUIRED', [], 'The passkey did not verify.');
        }
        if ((string) ($row['owner_kind'] ?? '') !== 'admin' || (int) ($row['owner_id'] ?? 0) !== $id) {
            Logger::audit('api.admin_token.refused', 'admin', (string) $id, null, ['why' => 'passkey of another account'], 'Office app token: passkey of another account');
            ApiV2::fail('ADMIN_2FA_REQUIRED', [], 'That passkey belongs to another account.');
        }
        return v2_admin_issue($a, 'passkey', $via);
    }

    /* ---- WhatsApp code ---- */
    $intl = Auth::staffIntl($a);
    $code = Security::digits($b['code'] ?? '', OTP_LENGTH);
    if ($code === '') {
        if ($intl === '') {
            ApiV2::fail('OTP_UNAVAILABLE', [], 'This account has no WhatsApp number on file: use a passkey.');
        }
        $otp = Auth::issueOtp(v2_admin_otp_id($id), 'verify', 'whatsapp', OtpService::expiryMinutes());
        if (!$otp['ok']) {
            ApiV2::fail('RATE_LIMITED', [], (string) ($otp['error'] ?? ''));
        }
        $d = OtpService::deliver($intl, (string) $otp['code'], 'staff', 'admin:' . $id);
        Logger::audit('api.admin_token.code', 'admin', (string) $id, null, ['channel' => $d['channel']], 'Office app token: second-step code issued');
        $debug = (APP_DEBUG && OtpService::isTestPhone($intl)) ? ['debug_code' => (string) $otp['code']] : [];
        if (!$d['sent'] && $debug === []) {
            ApiV2::fail('OTP_UNAVAILABLE');
        }
        return ['step' => 'code', 'sent' => (bool) $d['sent'], 'to' => OtpService::mask($intl), 'resend_in' => OTP_RESEND_SECONDS] + $debug;
    }
    if (strlen($code) !== OTP_LENGTH) {
        ApiV2::fail('VALIDATION', ['code' => 'Enter the ' . OTP_LENGTH . '-digit code.']);
    }
    $check = Auth::verifyOtp(v2_admin_otp_id($id), $code, 'verify');
    if (!$check['ok']) {
        LoginEvents::record('staff', $id, 'otp', 'bad_code', $intl, '', (string) $a['role']);
        ApiV2::fail(str_contains(strtolower((string) ($check['error'] ?? '')), 'expire') ? 'OTP_EXPIRED' : 'OTP_INVALID');
    }
    return v2_admin_issue($a, 'otp', $via);
}

/** Mint the short office token (door admin2fa), bound to the X-SHG-Device install when given. */
function v2_admin_issue(array $a, string $second, string $first): array
{
    $h = (string) ($_SERVER['HTTP_X_SHG_DEVICE'] ?? '');
    if ($h !== '' && preg_match('/^[A-Za-z0-9_-]{16,64}$/', $h) === 1) {
        TrustedDevices::$deviceHashOverride = hash('sha256', 'v2dev:' . $h);
    }
    $id = (int) $a['id'];
    $dev = TrustedDevices::trust('staff', $id, (string) $a['role'], $second === 'passkey' ? 'passkey' : 'otp');
    $pair = ApiTokens::issue('staff', $id, (string) $a['role'], $dev, 'admin2fa', ApiTokens::ADMIN_ACCESS_TTL, ApiTokens::ADMIN_REFRESH_TTL);
    LoginEvents::record('staff', $id, $second, 'ok', Auth::staffIntl($a), '', (string) $a['role']);
    Logger::audit('api.admin_token', 'admin', (string) $id, null,
        ['first' => $first, 'second' => $second, 'token' => $pair['token_id'], 'device' => $dev], 'Office app token issued after a second step');
    unset($pair['token_id']);
    return ['signed_in' => true, 'mode' => 'token', 'tokens' => $pair,
        'subject' => ['kind' => 'staff', 'id' => $id, 'role' => (string) $a['role'], 'name' => (string) $a['full_name']]];
}
