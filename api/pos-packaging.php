<?php
/**
 * GET /api/pos-packaging.php?terminal_code=POS-KTM-01 — packaging check.
 *
 * Returns whether the terminal is correctly configured: licence, heartbeat,
 * version, settings. The POS client calls this on startup and shows any
 * errors before allowing sales.
 */

declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/pos.php';

Response::requireMethod('GET');

if (!Pos::enabled()) {
    Response::json(['ok' => false, 'errors' => ['Global POS is not enabled.'], 'warnings' => []], 503);
}

$code = Security::clean((string) ($_GET['terminal_code'] ?? ''), 20);
if ($code === '') {
    Response::invalid(['terminal_code' => 'terminal_code query param is required.']);
}

$result = Pos::packagingCheck($code);

Response::json($result);
