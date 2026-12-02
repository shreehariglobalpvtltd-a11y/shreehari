<?php
/**
 * =====================================================================
 *  /api/v2/driver/* (av1) — thin calls into api/driver.php, the code the
 *  native S-Hari-Driver.apk 1.7.0 uses. Nothing is copied: the v1 file
 *  runs in-process with the matching action, and its v1 answer
 *  {ok,data,…} / {ok:false,error,code} is re-wrapped in the v2 envelope
 *  on the way out (status code unchanged). So /driver/me can still end an
 *  off-duty trip or auto-start the crew's bus, exactly like action=me,
 *  and the APK's shapes never change.
 *
 *  Auth: X-Driver-Token (or the same token as Authorization: Bearer).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

/** v1 HTTP status -> stable v2 code. */
function v2_drv_code(int $status): string
{
    return match ($status) {
        400 => 'BAD_REQUEST', 401 => 'AUTH_REQUIRED', 403 => 'FORBIDDEN', 404 => 'NOT_FOUND',
        405 => 'METHOD_NOT_ALLOWED', 409 => 'CONFLICT', 413 => 'TOO_LARGE', 415 => 'UNSUPPORTED_ENCODING',
        422 => 'VALIDATION', 429 => 'RATE_LIMITED', 503 => 'DRIVER_OFF', default => 'INTERNAL',
    };
}

/** Run api/driver.php with $action and turn its v1 answer into the v2 envelope. */
function v2_drv_run(string $action): never
{
    $sent = ApiV2::body()['action'] ?? null;
    if ($sent !== null && $sent !== $action) {
        ApiV2::fail('BAD_REQUEST', ['action' => 'The path names the action; leave it out of the body.']);
    }
    $_GET['action'] = $action;
    $reqId = ApiV2::reqId();
    ob_start(static function (string $buf) use ($reqId): string {
        $j = json_decode($buf, true);
        if (!is_array($j) || !array_key_exists('ok', $j)) {
            return $buf;
        }
        if ($j['ok'] === true) {
            return (string) json_encode(['ok' => true, 'data' => $j['data'] ?? null, 'req_id' => $reqId],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
        $status = (int) ($j['code'] ?? 500);
        $code = v2_drv_code($status);
        $msg = (string) ($j['error'] ?? '');
        $def = ApiV2::ERRORS[$code] ?? ApiV2::ERRORS['INTERNAL'];
        $err = ['code' => $code, 'msg_ne' => $msg !== '' ? $msg : $def[1], 'msg_en' => $msg !== '' ? $msg : $def[2]];
        if (!empty($j['fields']) && is_array($j['fields'])) {
            $err['fields'] = $j['fields'];
        }
        return (string) json_encode(['ok' => false, 'error' => $err, 'req_id' => $reqId],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    });
    require ROOT_PATH . '/api/driver.php';
    exit;   // driver.php always ends in Response::json (exit); this is only a guard
}

function v2_driverMe(array $ctx): array
{
    v2_drv_run('me');
}

function v2_driverTrip(array $ctx): array
{
    v2_drv_run('trip');
}

function v2_driverPing(array $ctx): array
{
    v2_drv_run('ping');
}

function v2_driverEvent(array $ctx): array
{
    v2_drv_run('event');
}
