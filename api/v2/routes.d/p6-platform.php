<?php
/**
 * =====================================================================
 *  /api/v2 Part 6 routes (3 Dec 2026, sec1): security, monitoring, the
 *  read-only AI assistant. Same shape as api/v2/routes.php; every route
 *  names its own switch (all default OFF = 404 API_OFF).
 *
 *    POST /auth/admin/token  superadmin / manager / accountant: an app token after a
 *                            second step (WhatsApp code or passkey) on top of the web
 *                            sign-in - api_v2_admin_bearer_on
 *    POST /assistant         a short answer from the data the caller's role may see,
 *                            never sends, never changes anything - ai_agent_on
 *    GET  /admin/monitor     v2 error rate + slow answers of the last window - api_v2_monitor_on
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

return [
    'POST /auth/admin/token' => ['file' => 'p6_admin.php', 'fn' => 'adminToken', 'op' => 'authAdminToken', 'auth' => 'staff',
        'switch' => 'api_v2_admin_bearer_on', 'rate' => [10, 600]],
    'POST /assistant'        => ['file' => 'p6_assistant.php', 'fn' => 'assistant', 'op' => 'postAssistant', 'auth' => 'any',
        'switch' => 'ai_agent_on', 'rate' => [6, 300]],
    'GET /admin/monitor'     => ['file' => 'p6_monitor.php', 'fn' => 'monitor', 'op' => 'getAdminMonitor', 'auth' => 'staff', 'perm' => 'dashboard.view',
        'switch' => 'api_v2_monitor_on', 'rate' => [30, 60]],
];
