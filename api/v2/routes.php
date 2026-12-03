<?php
/**
 * =====================================================================
 *  /api/v2 route table (2 Dec 2026, av1). Doubles as the checklist
 *  against docs/api-v2/openapi.yaml: tests/av1-contract-test.php fails
 *  when a route here is missing from the yaml or the other way round.
 *
 *  'METHOD /path/{param}' => [
 *     'file'   handler file in api/v2/h/
 *     'fn'     handler function (prefixed v2_ in the file)
 *     'op'     operationId in openapi.yaml
 *     'auth'   public | any | customer | staff | driver
 *     'perm'   staff permission (Auth::can), '' = none
 *     'switch' settings switch that must be on besides api_v2_on
 *     'rate'   [max hits, window seconds] per caller (rate_limits, bucket v2_<route>)
 *     'idem'   true = Idempotency-Key required (money / booking POSTs, Part 2)
 *     'cache'  seconds a public 200 may be cached (+ ETag while api_etag_on)
 *     'stateless' true = no PHP session for this public GET (while api_stateless_on)
 *     'no_csrf' true = a cookie POST that needs no CSRF token (no session power used)
 *  ]
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

$v2Base = [
    /* ---------------- system ---------------- */
    'GET /health'      => ['file' => 'system.php', 'fn' => 'health', 'op' => 'getHealth', 'auth' => 'public', 'rate' => [60, 60], 'stateless' => true],

    /* ---------------- catalogue (read-only, wraps the booking engine) ---------------- */
    'GET /routes'      => ['file' => 'catalog.php', 'fn' => 'routes', 'op' => 'listRoutes', 'auth' => 'public', 'rate' => [120, 60], 'cache' => 60, 'stateless' => true],
    'GET /stops'       => ['file' => 'catalog.php', 'fn' => 'stops', 'op' => 'listStops', 'auth' => 'public', 'rate' => [120, 60], 'cache' => 60, 'stateless' => true],
    'GET /schedules'   => ['file' => 'catalog.php', 'fn' => 'schedules', 'op' => 'listSchedules', 'auth' => 'public', 'rate' => [120, 60], 'cache' => 15, 'stateless' => true],
    'GET /seats'       => ['file' => 'catalog.php', 'fn' => 'seats', 'op' => 'getSeats', 'auth' => 'public', 'rate' => [300, 60]],
    'GET /fares'       => ['file' => 'catalog.php', 'fn' => 'fares', 'op' => 'listFares', 'auth' => 'public', 'rate' => [120, 60], 'cache' => 60, 'stateless' => true],

    /* ---------------- me ---------------- */
    'GET /me'                 => ['file' => 'me.php', 'fn' => 'me', 'op' => 'getMe', 'auth' => 'any', 'rate' => [120, 60], 'allow_temp_pw' => true],
    'GET /me/bookings'        => ['file' => 'me.php', 'fn' => 'myBookings', 'op' => 'listMyBookings', 'auth' => 'customer', 'rate' => [60, 60]],
    'GET /me/devices'         => ['file' => 'auth.php', 'fn' => 'devices', 'op' => 'listMyDevices', 'auth' => 'any', 'switch' => 'api_v2_auth_on', 'rate' => [60, 60]],
    'DELETE /me/devices/{id}' => ['file' => 'auth.php', 'fn' => 'deviceRemove', 'op' => 'removeMyDevice', 'auth' => 'any', 'switch' => 'api_v2_auth_on', 'rate' => [20, 600], 'allow_temp_pw' => true],

    /* ---------------- sign in (both doors, every role) ---------------- */
    'POST /auth/otp/request' => ['file' => 'auth.php', 'fn' => 'otpRequest', 'op' => 'authOtpRequest', 'auth' => 'public', 'switch' => 'api_v2_auth_on', 'rate' => [10, 600], 'no_csrf' => true],
    'POST /auth/otp/verify'  => ['file' => 'auth.php', 'fn' => 'otpVerify', 'op' => 'authOtpVerify', 'auth' => 'public', 'switch' => 'api_v2_auth_on', 'rate' => [20, 600], 'no_csrf' => true],
    'POST /auth/pick'        => ['file' => 'auth.php', 'fn' => 'pick', 'op' => 'authPick', 'auth' => 'public', 'switch' => 'api_v2_auth_on', 'rate' => [20, 600], 'no_csrf' => true],
    'POST /auth/pin'         => ['file' => 'auth.php', 'fn' => 'pin', 'op' => 'authPin', 'auth' => 'public', 'switch' => 'api_v2_auth_on', 'rate' => [20, 600], 'no_csrf' => true],
    'POST /auth/refresh'     => ['file' => 'auth.php', 'fn' => 'refresh', 'op' => 'authRefresh', 'auth' => 'public', 'switch' => 'api_v2_auth_on', 'rate' => [30, 600], 'no_csrf' => true],
    'POST /auth/logout'      => ['file' => 'auth.php', 'fn' => 'logout', 'op' => 'authLogout', 'auth' => 'any', 'switch' => 'api_v2_auth_on', 'rate' => [30, 600], 'allow_temp_pw' => true],
    'GET /auth/accounts'     => ['file' => 'auth.php', 'fn' => 'accounts', 'op' => 'authAccounts', 'auth' => 'staff', 'switch' => 'api_v2_auth_on', 'rate' => [30, 600], 'allow_temp_pw' => true],
    'POST /auth/handoff'     => ['file' => 'auth.php', 'fn' => 'handoffCreate', 'op' => 'authHandoffCreate', 'auth' => 'staff', 'switch' => 'api_v2_auth_on', 'rate' => [10, 600]],
    'GET /auth/handoff/{code}' => ['file' => 'auth.php', 'fn' => 'handoffRedeem', 'op' => 'authHandoffRedeem', 'auth' => 'public', 'switch' => 'api_v2_auth_on', 'rate' => [10, 600]],

    /* ---------------- role home ---------------- */
    'GET /home'        => ['file' => 'home.php', 'fn' => 'home', 'op' => 'getHome', 'auth' => 'any', 'switch' => 'api_v2_home_on', 'rate' => [60, 60]],
    'GET /admin/today' => ['file' => 'home.php', 'fn' => 'adminToday', 'op' => 'getAdminToday', 'auth' => 'staff', 'perm' => 'dashboard.view', 'switch' => 'api_v2_home_on', 'rate' => [60, 60]],

    /* ---------------- driver (X-Driver-Token, the 1.7.0 APK token) ---------------- */
    'GET /driver/me'    => ['file' => 'driver.php', 'fn' => 'driverMe', 'op' => 'getDriverMe', 'auth' => 'driver', 'rate' => [60, 60]],
    'GET /driver/trip'  => ['file' => 'driver.php', 'fn' => 'driverTrip', 'op' => 'getDriverTrip', 'auth' => 'driver', 'rate' => [60, 600]],
    'POST /driver/ping' => ['file' => 'driver.php', 'fn' => 'driverPing', 'op' => 'driverPing', 'auth' => 'driver', 'rate' => [40, 60]],
    'POST /driver/event' => ['file' => 'driver.php', 'fn' => 'driverEvent', 'op' => 'driverEvent', 'auth' => 'driver', 'rate' => [60, 600]],
];

/* Parts 2-6 (3 Dec 2026): each part keeps its routes in api/v2/routes.d/<part>.php,
   a file that returns the same shape as above. Loaded in name order; a key already
   defined above is never replaced (+). */
foreach (glob(__DIR__ . '/routes.d/*.php') ?: [] as $v2RouteFile) {
    $v2Part = require $v2RouteFile;
    if (is_array($v2Part)) {
        $v2Base += $v2Part;
    }
}
return $v2Base;
