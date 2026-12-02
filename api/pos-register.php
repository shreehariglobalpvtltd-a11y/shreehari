<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/pos.php';

if (!Pos::enabled()) {
    Response::error('POS is not enabled.', 503);
}

$input = json_decode(file_get_contents('php://input'), true) ?: [];

$code     = Security::clean($input['terminal_code'] ?? '', 20);
$name     = Security::clean($input['terminal_name'] ?? '', 100);
$location = Security::clean($input['location'] ?? '', 150);
$pass     = $input['admin_pass'] ?? '';

if ($code === '' || $name === '') {
    Response::error('terminal_code and terminal_name are required.');
}

$admin = Database::fetch(
    "SELECT id FROM admins WHERE is_active = 1 LIMIT 1"
);
if (!$admin) {
    Response::error('No active admin found.', 500);
}

try {
    $tid = Pos::register([
        'terminal_code' => $code,
        'terminal_name' => $name,
        'location'      => $location,
    ], (int) $admin['id']);

    Response::json([
        'ok'          => true,
        'terminal_id' => $tid,
        'message'     => 'Terminal registered.',
    ]);
} catch (Throwable $e) {
    $msg = str_contains($e->getMessage(), 'Duplicate')
        ? 'Terminal code already exists.'
        : $e->getMessage();
    Response::error($msg);
}
