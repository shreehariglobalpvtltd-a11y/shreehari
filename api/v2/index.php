<?php
/**
 * =====================================================================
 *  /api/v2 front controller (2 Dec 2026, av1 Session A Part 1).
 *
 *  Reached two ways, same code:
 *    https://www.shreehariglobal.in/api/v2/health      (root index.php hands
 *        any /api/v2/* path here - no nginx change)
 *    https://www.shreehariglobal.in/api/v2/index.php?r=/health   (fallback)
 *
 *  Switch api_v2_on OFF (the default) = every path answers 404 API_OFF and
 *  touches nothing else. See includes/apiv2.php for the envelope and auth.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    define('SHG_APP', true);
}

require_once dirname(__DIR__, 2) . '/includes/apiv2.php';

$v2Routes = require __DIR__ . '/routes.php';
ApiV2::reqId();
$v2Path   = ApiV2::path();
$v2Method = ApiV2::method();
$v2Match  = ApiV2::match($v2Routes, $v2Method, $v2Path);

/* A token request (Authorization / X-Driver-Token) and a stateless public GET ask
   bootstrap for no session (honoured while api_stateless_on); a token request then
   drops whatever session did start, unsaved and without a cookie. */
$v2TokenRequest = ApiV2::wantsStateless();
if (!defined('SHG_STATELESS') && ($v2TokenRequest
        || ($v2Match !== null && $v2Match[0] !== '__405' && !empty($v2Match[1]['stateless'])
            && empty($_COOKIE)))) {
    define('SHG_STATELESS', true);
}

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/fare.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/booking.php';

if ($v2TokenRequest) {
    ApiV2::detachSession();
}
ApiV2::startHeaders();

if ($v2Method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

try {
    if (!Settings::getBool('api_v2_on', false)) {
        ApiV2::fail('API_OFF');
    }
    if ($v2Match === null) {
        ApiV2::fail('NOT_FOUND');
    }
    if ($v2Match[0] === '__405') {
        ApiV2::fail('METHOD_NOT_ALLOWED');
    }
    [$v2Key, $v2Route, $v2Params] = $v2Match;
    $v2Switch = (string) ($v2Route['switch'] ?? '');
    if ($v2Switch !== '' && !Settings::getBool($v2Switch, false)) {
        ApiV2::fail('API_OFF');
    }
    $v2Subject = ApiV2::authorize($v2Route, $v2Method);
    ApiV2::rate($v2Key, $v2Route);
    if (!empty($v2Route['idem'])) {
        ApiV2::$idemRow = ApiV2::idemBegin($v2Key);
    }

    require_once __DIR__ . '/h/' . basename((string) $v2Route['file']);
    $v2Fn = 'v2_' . (string) $v2Route['fn'];
    $v2Data = $v2Fn([
        'subject' => $v2Subject,
        'params'  => $v2Params,
        'query'   => $_GET,
        'route'   => $v2Route,
        'key'     => $v2Key,
    ]);
    ApiV2::sendOk($v2Data, $v2Route, (int) ($v2Route['status'] ?? 200));
} catch (ApiV2Error $e) {
    ApiV2::sendError($e);
} catch (Throwable $e) {
    Logger::exception($e, 'api');
    $d = ApiV2::ERRORS['INTERNAL'];
    ApiV2::sendError(new ApiV2Error('INTERNAL', 500, $d[1], APP_DEBUG ? $d[2] . ' (' . $e->getMessage() . ')' : $d[2]));
}
