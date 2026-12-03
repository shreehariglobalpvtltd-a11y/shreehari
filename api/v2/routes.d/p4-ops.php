<?php
/**
 * =====================================================================
 *  Part 4 routes - staff / admin operations (3 Dec 2026, op1, Session A).
 *  Same shape as api/v2/routes.php. Handlers: api/v2/h/p4_ops.php.
 *  Contract: docs/api-v2/paths.d/p4-ops.yaml (tests/av1-contract-test.php).
 *
 *  Switches: api_v2_ops_on (every route; the feature routes check it in the
 *  handler too), ops_expense_photo_on, ops_maintenance_on. All default OFF.
 *  Permissions are the existing ones (Auth::PERMISSION_CATALOG); an agent
 *  holds none of them. The refund list has NO write route on purpose.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

$p4ops = ['file' => 'p4_ops.php', 'auth' => 'staff'];

return [
    /* chalani / manifest per bus + date + place */
    'GET /ops/departures'          => $p4ops + ['fn' => 'opsDepartures', 'op' => 'listOpsDepartures', 'perm' => 'chalani.export', 'switch' => 'api_v2_ops_on', 'rate' => [60, 60]],
    'GET /ops/manifest'            => $p4ops + ['fn' => 'opsManifest', 'op' => 'getOpsManifest', 'perm' => 'chalani.export', 'switch' => 'api_v2_ops_on', 'rate' => [60, 60]],

    /* counter + head office collection reports (cc1 / cc2b forms, day close) - read only */
    'GET /ops/collections/forms'     => $p4ops + ['fn' => 'opsCounterForms', 'op' => 'listOpsCounterForms', 'perm' => 'reports.view', 'switch' => 'api_v2_ops_on', 'rate' => [60, 60]],
    'GET /ops/collections/ho'        => $p4ops + ['fn' => 'opsHoReport', 'op' => 'getOpsHoReport', 'perm' => 'reports.view', 'switch' => 'api_v2_ops_on', 'rate' => [60, 60]],
    'GET /ops/collections/day-close' => $p4ops + ['fn' => 'opsDayClose', 'op' => 'listOpsDayClose', 'perm' => 'reports.view', 'switch' => 'api_v2_ops_on', 'rate' => [60, 60]],

    /* refund list for the owner - READ ONLY (the owner settles by hand) */
    'GET /ops/refunds'             => $p4ops + ['fn' => 'opsRefunds', 'op' => 'listOpsRefunds', 'perm' => 'refunds.view', 'switch' => 'api_v2_ops_on', 'rate' => [60, 60]],

    /* daily expenses (desk / office day account + trip costs); a new one with a bill photo */
    'GET /ops/expenses'            => $p4ops + ['fn' => 'opsExpenses', 'op' => 'listOpsExpenses', 'perm' => 'payments.view', 'switch' => 'api_v2_ops_on', 'rate' => [60, 60]],
    'POST /ops/expenses'           => $p4ops + ['fn' => 'opsExpenseAdd', 'op' => 'addOpsExpense', 'perm' => 'payments.view', 'switch' => 'ops_expense_photo_on', 'rate' => [30, 600], 'status' => 201],
    'GET /ops/expenses/{id}/photo' => $p4ops + ['fn' => 'opsExpensePhoto', 'op' => 'getOpsExpensePhoto', 'perm' => 'payments.view', 'switch' => 'ops_expense_photo_on', 'rate' => [120, 60]],

    /* crew: who drives each departure, the roster; assign through the admin pages' own rule */
    'GET /ops/crew'                => $p4ops + ['fn' => 'opsCrew', 'op' => 'listOpsCrew', 'perm' => 'drivers.view', 'switch' => 'api_v2_ops_on', 'rate' => [60, 60]],
    'POST /ops/crew/assign'        => $p4ops + ['fn' => 'opsCrewAssign', 'op' => 'assignOpsCrew', 'perm' => 'schedules.manage', 'switch' => 'api_v2_ops_on', 'rate' => [30, 600]],
    'POST /ops/crew/bus'           => $p4ops + ['fn' => 'opsCrewBus', 'op' => 'setOpsCrewBus', 'perm' => 'drivers.edit', 'switch' => 'api_v2_ops_on', 'rate' => [30, 600]],

    /* bus maintenance log */
    'GET /ops/maintenance'              => $p4ops + ['fn' => 'opsMaintList', 'op' => 'listOpsMaintenance', 'perm' => 'buses.view', 'switch' => 'ops_maintenance_on', 'rate' => [60, 60]],
    'POST /ops/maintenance'             => $p4ops + ['fn' => 'opsMaintAdd', 'op' => 'addOpsMaintenance', 'perm' => 'buses.edit', 'switch' => 'ops_maintenance_on', 'rate' => [30, 600], 'status' => 201],
    'DELETE /ops/maintenance/{id}'      => $p4ops + ['fn' => 'opsMaintRemove', 'op' => 'removeOpsMaintenance', 'perm' => 'buses.edit', 'switch' => 'ops_maintenance_on', 'rate' => [30, 600]],
    'GET /ops/maintenance/{id}/photo'   => $p4ops + ['fn' => 'opsMaintPhoto', 'op' => 'getOpsMaintenancePhoto', 'perm' => 'buses.view', 'switch' => 'ops_maintenance_on', 'rate' => [120, 60]],
];
