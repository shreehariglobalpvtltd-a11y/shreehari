<?php
/**
 * admin/api/agent-locations.php - every field agent on duty and their last
 * place (30 Nov 2026, crew1; includes/stafflocation.php). Polled every 15 s
 * by admin/map.php. Read-only.
 *
 *   GET  {ok, data:{agents:[{adminId, name, code, phone, lat, lng, acc, kmh, batt, ageSec, live, since}], at}}
 *
 * Permission: staff.location (operations, manager, super-admin by default) -
 * NOT schedules.view, which every agent holds: an agent must never see where
 * the other agents are. StaffLocation::mayView() also refuses a field role
 * (agent / counter / scanner / viewer) even if a custom tick gave it to one.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/_guard.php';
$admin = admin_boot('staff.location');
require_once INCLUDE_PATH . '/stafflocation.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

if (!StaffLocation::mayView()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Not allowed.']);
    exit;
}

try {
    echo json_encode(['ok' => true, 'data' => [
            'agents' => StaffLocation::board(),
            'on'     => StaffLocation::enabled(),
            'at'     => date('c'),
        ]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    Logger::error('agent-locations failed', ['e' => $e->getMessage()]);
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not read the agents right now.']);
}
