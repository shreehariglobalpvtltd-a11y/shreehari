<?php
/**
 * /api/devices.php — "मेरा फोनहरू": the phones registered to the signed-in
 * traveller's number (30 Nov 2026, otp1; includes/trusteddevices.php).
 *
 *   GET                                   -> { devices: [...], trustDays, on }
 *   POST { action:'revoke', id }          remove one phone (it asks the code again)
 *   POST { action:'revoke_all' }          remove every OTHER phone (this one stays)
 *   POST { action:'forget_this' }         remove THIS phone too ("shared phone")
 *
 * Only a VERIFIED session (the WhatsApp code / a registered phone proved the
 * number): a name + mobile session sees nothing. The device id never leaves
 * the server — rows carry a label ("Chrome on Android"), dates and the app.
 */

declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/customerprofile.php';
require_once INCLUDE_PATH . '/otpservice.php';
require_once INCLUDE_PATH . '/trusteddevices.php';
require_once INCLUDE_PATH . '/loginevents.php';

try {
    $uid = CustomerProfile::verifiedUserId();
    if ($uid <= 0) {
        Response::error('पहिले WhatsApp कोडले प्रमाणित गर्नुहोस् · Please verify your number first.', 401);
    }
    $list = static function () use ($uid): array {
        return array_map(static fn(array $d): array => [
            'id'       => (int) $d['id'],
            'label'    => (string) ($d['label'] ?? ''),
            'app'      => (string) ($d['app'] ?? 'web'),
            'country'  => (string) ($d['ip_country'] ?? ''),
            'first'    => (string) $d['created_at'],
            'last'     => (string) $d['last_seen_at'],
            'expires'  => (string) $d['expires'],
            'current'  => (bool) $d['current'],
            'active'   => (bool) $d['active'],
        ], TrustedDevices::listFor('customer', $uid));
    };

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        Security::requireRateLimit('devices_get', Security::clientIp(), 60, 60);
        Response::success([
            'devices'   => $list(),
            'history'   => LoginEvents::forSubject('customer', $uid, 10),   // 1 Dec 2026 (otp2): my last sign-ins
            'trustDays' => TrustedDevices::trustDays(),
            'on'        => OtpService::masterOn() && OtpService::audienceOn('customer'),
        ]);
    }

    Security::requirePost();
    Security::requireCsrf();
    Security::requireRateLimit('devices_post', Security::clientIp(), 30, 300);
    $action = Security::clean(Response::field('action', ''), 20);

    if ($action === 'revoke') {
        $ok = TrustedDevices::revoke((int) Response::field('id', 0), 'customer:' . $uid, 'removed by the traveller', 'customer', $uid);
        Response::success(['removed' => $ok, 'devices' => $list()], $ok ? 'हटाइयो · Removed.' : 'भेटिएन · Not found.');
    }
    if ($action === 'revoke_all') {
        $n = TrustedDevices::revokeAll('customer', $uid, 'customer:' . $uid, 'all other phones removed by the traveller', true);
        Response::success(['removed' => $n, 'devices' => $list()], $n . ' हटाइयो · Removed.');
    }
    if ($action === 'forget_this') {
        $n = 0;
        foreach (TrustedDevices::listFor('customer', $uid) as $d) {
            if (!empty($d['current'])) {
                $n += TrustedDevices::revoke((int) $d['id'], 'customer:' . $uid, 'this phone forgotten by the traveller', 'customer', $uid) ? 1 : 0;
            }
        }
        Response::success(['removed' => $n, 'devices' => $list()], 'यो फोन बिर्सियो · This phone is forgotten.');
    }

    Response::error('Unknown action.', 400);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 400);
} catch (Throwable $e) {
    Response::serverError($e);
}
