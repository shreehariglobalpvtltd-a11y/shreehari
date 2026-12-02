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
$user     = Security::clean($input['admin_user'] ?? '', 60);
$pass     = (string) ($input['admin_pass'] ?? '');

if ($code === '' || $name === '') {
    Response::error('terminal_code and terminal_name are required.');
}
if ($user === '' || $pass === '') {
    Response::error('Admin username and password are required.', 401);
}

$admin = Database::fetch(
    "SELECT id, password_hash, role, is_active, locked_until FROM admins WHERE username = :u LIMIT 1",
    ['u' => $user]
);

$ok = $admin !== null
    && (int) $admin['is_active'] === 1
    && (empty($admin['locked_until']) || strtotime((string) $admin['locked_until']) <= time())
    && in_array($admin['role'], ['superadmin', 'manager'], true)
    && Security::verifyPassword($pass, (string) $admin['password_hash']);

if ($admin === null) {
    password_verify($pass, '$2y$11$usesomesillystringfoeu1f3.O0hOZ8W4l0sN2q7dPzYlXqR5Z8Vy');
}

if (!$ok) {
    Logger::warning('POS register: rejected admin credentials', ['username' => $user, 'ip' => $_SERVER['REMOTE_ADDR'] ?? '']);
    Response::error('Incorrect admin username or password.', 401);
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
        : 'Registration failed.';
    Response::error($msg);
}
