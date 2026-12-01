<?php
declare(strict_types=1);
require dirname(__DIR__) . '/_guard.php';
$admin = admin_boot(Auth::can('buses.view') ? 'buses.view' : 'schedules.view');
require_once INCLUDE_PATH . '/gpsfleet.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
try {
    /* map1 #49 (1 Dec 2026): ?health=1 = the tracker-health list of admin/gps-center.php (same door, read-only) */
    if (($_GET['health'] ?? '') === '1') {
        require_once INCLUDE_PATH . '/gpshealth.php';
        $h = GpsHealth::read();
        echo json_encode(['ok' => true, 'data' => ['counts' => $h['counts'], 'html' => GpsHealth::html($h)]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    echo json_encode(['ok' => true, 'data' => GpsFleet::snapshot()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    Logger::error('GPS fleet read failed', ['e' => $e->getMessage()]);
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'GPS status is temporarily unavailable.']);
}
