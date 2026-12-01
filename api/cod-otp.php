<?php
/**
 * POST /api/cod-otp.php — the code step of a customer's CASH booking
 * (1 Dec 2026, app1 A3; switch cod_otp_on, default OFF).
 *
 * phone + country are optional: without them the number is the one the
 * booking's need_otp answer was about (kept in the session by CodOtp::gate).
 *
 *   { action: "request", phone?, country? }   → resend the code
 *       { sent, resendIn, phone_masked } — sent:false = nothing could be
 *       delivered: the app sends the booking again and the server books it
 *       as "📞 call to confirm" (never blocks).
 *   { action: "verify", phone, country, code } → { verified: true } and a
 *       10-minute PhoneProof for this session; the app then re-sends the
 *       same booking. A wrong code: 401 (5 tries per code, Auth::verifyOtp).
 *
 * The first code is sent by the booking endpoint itself (CodOtp::gate);
 * this file never creates a booking. See includes/codotp.php.
 */

declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/codotp.php';

try {
    Security::requirePost();
    Security::requireCsrf();

    if (!CodOtp::on()) {
        Response::error('Not needed.', 404);
    }
    $in      = Response::input();
    $action  = (string) ($in['action'] ?? '');
    $country = strtoupper(Security::clean((string) ($in['country'] ?? ''), 4));
    $country = in_array($country, ['NP', '977'], true) ? 'NP' : (in_array($country, ['IN', '91'], true) ? 'IN' : '');
    $phone   = normalisePhone(Security::clean((string) ($in['phone'] ?? ''), 20));
    // no number sent = the one the booking just asked about (CodOtp::gate kept it in the session)
    $intl    = $phone !== '' ? OtpService::intl($phone, $country) : CodOtp::pending();
    $phone   = $intl !== '' ? substr($intl, -10) : '';
    if ($intl === '' && trim((string) ($in['phone'] ?? '')) === '') {
        // the session forgot which number (expired / new tab): the app sends the booking again
        Response::error('फेरि बुक गर्नुहोस् — नयाँ कोड आउँछ। / Please book again — a new code will come.', 410);
    }
    if ($intl === '' || !Security::isValidPhone($phone)) {
        Response::invalid(['phone' => 'Enter a valid mobile number.']);
    }

    if ($action === 'request') {
        $s = CodOtp::send($intl);
        if ($s['limited'] !== '' && CodOtp::liveCode($intl)) {
            Response::json([
                'ok'    => false,
                'error' => 'एकछिन पर्खनुहोस् — पहिलेको कोड अझै चल्छ। / Please wait — the code already sent still works.',
                'code'  => 429,
                'data'  => ['sent' => false, 'limited' => $s['limited'], 'resendIn' => $s['resendIn'], 'phone_masked' => OtpService::mask($intl)],
            ], 429);
        }
        Response::success([
            'sent'         => $s['sent'],
            'resendIn'     => $s['resendIn'],
            'phone_masked' => OtpService::mask($intl),
        ]);
    }

    if ($action === 'verify') {
        Security::requireRateLimit('cod_otp_verify_ip', Security::clientIp(), 30, 900);
        $r = CodOtp::verify($intl, Security::digits((string) ($in['code'] ?? ''), OTP_LENGTH));
        if (!$r['ok']) {
            Response::error((string) ($r['error'] ?? 'That code is incorrect.'), 401);
        }
        Response::success(['verified' => true], 'Verified.');
    }

    Response::error('Unknown action.', 400);
} catch (Throwable $e) {
    Response::serverError($e);
}
