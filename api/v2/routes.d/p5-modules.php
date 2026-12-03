<?php
/**
 * =====================================================================
 *  Part 5 routes (3 Dec 2026, mod1): service modules + orders + pilot
 *  parcel shop-to-Nepal. Same shape as api/v2/routes.php. Every route is
 *  behind modules_on (OFF = 404 API_OFF); the customer routes also need
 *  the module's own enabled flag (service_modules, else MODULE_OFF).
 *  Handlers: api/v2/h/p5_modules.php. Contract: docs/api-v2/paths.d/p5-modules.yaml.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

return [
    /* ---------------- modules (public) ---------------- */
    'GET /modules'      => ['file' => 'p5_modules.php', 'fn' => 'modulesList', 'op' => 'listModules', 'auth' => 'public', 'switch' => 'modules_on', 'rate' => [120, 60]],
    'POST /parcel/quote' => ['file' => 'p5_modules.php', 'fn' => 'parcelQuote', 'op' => 'parcelQuote', 'auth' => 'public', 'switch' => 'modules_on', 'rate' => [60, 60], 'no_csrf' => true],

    /* ---------------- customer orders ---------------- */
    'POST /orders'                       => ['file' => 'p5_modules.php', 'fn' => 'orderCreate', 'op' => 'createOrder', 'auth' => 'customer', 'switch' => 'modules_on', 'rate' => [10, 600], 'idem' => true, 'status' => 201],
    'GET /me/orders'                     => ['file' => 'p5_modules.php', 'fn' => 'myOrders', 'op' => 'listMyOrders', 'auth' => 'customer', 'switch' => 'modules_on', 'rate' => [60, 60]],
    'GET /me/orders/{order_no}'          => ['file' => 'p5_modules.php', 'fn' => 'myOrder', 'op' => 'getMyOrder', 'auth' => 'customer', 'switch' => 'modules_on', 'rate' => [60, 60]],
    'POST /me/orders/{order_no}/payment' => ['file' => 'p5_modules.php', 'fn' => 'orderPayment', 'op' => 'sendOrderPayment', 'auth' => 'customer', 'switch' => 'modules_on', 'rate' => [10, 600], 'idem' => true],
    'POST /me/orders/{order_no}/cancel-request' => ['file' => 'p5_modules.php', 'fn' => 'orderCancelRequest', 'op' => 'requestOrderCancel', 'auth' => 'customer', 'switch' => 'modules_on', 'rate' => [5, 600]],

    /* ---------------- public tracking (order no + last 4 digits of the sender's mobile) ---------------- */
    'POST /orders/track' => ['file' => 'p5_modules.php', 'fn' => 'orderTrack', 'op' => 'trackOrder', 'auth' => 'public', 'switch' => 'modules_on', 'rate' => [20, 600], 'no_csrf' => true],

    /* ---------------- office ---------------- */
    'GET /staff/orders'               => ['file' => 'p5_modules.php', 'fn' => 'staffOrders', 'op' => 'listStaffOrders', 'auth' => 'staff', 'perm' => 'bookings.edit', 'switch' => 'modules_on', 'rate' => [120, 60]],
    'POST /staff/orders/{id}/status'  => ['file' => 'p5_modules.php', 'fn' => 'staffOrderStatus', 'op' => 'setOrderStatus', 'auth' => 'staff', 'perm' => 'bookings.edit', 'switch' => 'modules_on', 'rate' => [60, 60]],
];
