<?php
/**
 * POST /api/pos-heartbeat.php — POS terminal heartbeat ping.
 *
 * Body (JSON):
 *   terminal_code  — required, the registered terminal code
 *   app_version    — optional, e.g. "1.0.3"
 *   meta           — optional, free-form device info object
 *
 * Returns the next ping interval and licence status.
 */

declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/pos.php';

Response::requireMethod('POST');

if (!Pos::enabled()) {
    Response::json(['ok' => false, 'message' => 'Global POS is not enabled.'], 503);
}

$code = Security::clean((string) Response::field('terminal_code'), 20);
if ($code === '') {
    Response::invalid(['terminal_code' => 'terminal_code is required.']);
}

$ip  = $_SERVER['REMOTE_ADDR'] ?? '';
$ua  = Security::clean((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 255);
$ver = Response::field('app_version');
$meta = Response::field('meta');

$result = Pos::heartbeat(
    $code,
    $ip,
    $ua,
    $ver !== null ? Security::clean((string) $ver, 30) : null,
    is_array($meta) ? $meta : null
);

$status = $result['ok'] ? 200 : 404;
Response::json($result, $status);
