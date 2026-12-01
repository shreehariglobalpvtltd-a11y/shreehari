<?php
/**
 * POST /api/pos-licence.php — install a licence key on a terminal.
 *
 * Body (JSON):
 *   terminal_code  — required
 *   licence_key    — required
 *
 * Called by the POS client during first-run setup.
 */

declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/pos.php';

Response::requireMethod('POST');

if (!Pos::enabled()) {
    Response::json(['ok' => false, 'message' => 'Global POS is not enabled.'], 503);
}

$code = Security::clean((string) Response::field('terminal_code'), 20);
$key  = Security::clean((string) Response::field('licence_key'), 64);

if ($code === '' || $key === '') {
    Response::invalid(['terminal_code' => 'terminal_code and licence_key are required.']);
}

$result = Pos::installLicence($code, $key);

$status = $result['ok'] ? 200 : 400;
Response::json($result, $status);
