<?php
/**
 * Router for the php -S server that tests/wc1-net-test.php starts (port 8996).
 * /__wc1_net_echo answers with what Response::input() decoded (gzip bodies,
 * wc1 SRV-4); every other path is served as usual. Only under php -S: on
 * nginx / FPM this file answers 403 and does nothing.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli-server') { http_response_code(403); exit; }

if (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) === '/__wc1_net_echo') {
    define('SHG_APP', true);
    require dirname(__DIR__) . '/includes/bootstrap.php';
    Response::$maxInputBytes = max(0, (int) ($_GET['cap'] ?? 0));
    Response::success(['in' => Response::input()]);
}
return false;
