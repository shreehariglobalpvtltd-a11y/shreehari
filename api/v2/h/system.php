<?php
/**
 *  /api/v2/health (av1): db ping, the service-worker release of this tree, switches on.
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

function v2_health(array $ctx): array
{
    $t = microtime(true);
    try {
        $db = (int) Database::scalar('SELECT 1', [], 0) === 1;
    } catch (Throwable $e) {
        $db = false;
    }
    $sw = '';
    $swFile = ROOT_PATH . '/sw.js';
    if (is_file($swFile) && preg_match("/var VERSION\\s*=\\s*'([^']+)'/", (string) file_get_contents($swFile, false, null, 0, 4096), $m) === 1) {
        $sw = $m[1];
    }
    require_once INCLUDE_PATH . '/opshub.php';
    return [
        'status'   => $db ? 'ok' : 'degraded',
        'db'       => $db,
        'db_ms'    => (int) round((microtime(true) - $t) * 1000),
        'sw'       => $sw,
        'api'      => 'v2',
        'door'     => OpsHub::onStaffHost() ? 'staff' : 'customer',
        'switches' => ApiV2::switchesOn(),
        'time'     => date('c'),
    ];
}
