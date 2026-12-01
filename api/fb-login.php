<?php
/**
 * /api/fb-login.php — "Continue with Facebook" (name only; includes/fblogin.php). 1 Dec 2026 (otp2).
 *
 *   GET ?start=1&back=/path   -> 302 to the facebook.com dialog (or back with ?fb=off)
 *   GET ?code=…&state=…       -> Facebook's return: 302 back with ?fb=ok | ?fb=err
 *   GET ?error=…              -> the person said no: 302 back with ?fb=err
 *   GET ?action=name          -> {name} waiting in this session for the WhatsApp code step
 *
 * Nothing from Facebook is stored in the database. The account is the mobile
 * number proven by the code; the Facebook name only fills an empty name.
 */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/fblogin.php';

$withFb = static function (string $back, string $v): never {
    $back = FbLogin::safeBack($back);
    Response::redirect(ltrim($back . (str_contains($back, '?') ? '&' : '?') . 'fb=' . $v, '/'));
};

try {
    if ((string) ($_GET['action'] ?? '') === 'name') {
        Security::requireRateLimit('fb_login_name', Security::clientIp(), 60, 300);
        Response::success(['name' => FbLogin::pendingName()]);
    }

    if (isset($_GET['start'])) {
        Security::requireRateLimit('fb_login_start', Security::clientIp(), 20, 600);
        $back = (string) ($_GET['back'] ?? '/');
        if (!FbLogin::on()) {
            $withFb($back, 'off');
        }
        // the session cookie is host-only: start on the host Facebook will come back to
        $want = (string) parse_url(FbLogin::redirectUri(), PHP_URL_HOST);
        $here = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($want !== '' && $here !== '' && strtolower($want) !== $here) {
            header('Location: https://' . $want . '/api/fb-login.php?start=1&back=' . rawurlencode(FbLogin::safeBack($back)), true, 302);
            exit;
        }
        header('Location: ' . FbLogin::start($back), true, 302);
        exit;
    }

    $back = (string) (($_SESSION[FbLogin::SESSION_KEY]['back'] ?? '/') ?: '/');
    if (isset($_GET['error'])) {
        unset($_SESSION[FbLogin::SESSION_KEY]);
        $withFb($back, 'err');
    }
    if (isset($_GET['code'])) {
        Security::requireRateLimit('fb_login_cb', Security::clientIp(), 20, 600);
        try {
            $back = FbLogin::callback((string) $_GET['code'], (string) ($_GET['state'] ?? ''));
        } catch (RuntimeException $e) {
            $withFb($back, 'err');
        }
        $withFb($back, 'ok');
    }
    Response::error('Unknown request.', 400);
} catch (Throwable $e) {
    Response::serverError($e);
}
