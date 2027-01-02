<?php
/**
 * /api/pos-me.php - the signed-in agent's own figures for the ticket app (ag1, 2 Jan 2027): passengers and commission today and this
 * month, and what is still to settle with the company. The same numbers as "मेरो हिसाब" (AgentReport::home), read only.
 * An agent only, always themself; no id is taken. Nobody else's sale and no company share is in the answer.
 */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/agentwallet.php';
require_once INCLUDE_PATH . '/agentreport.php';
try {
    header('Cache-Control: no-store');
    $staff = Auth::staffActive();
    if ($staff === null || !Auth::isCounterAgent()) {
        Response::error('एजेन्टका लागि मात्र · For agents only', 403);
    }
    Security::requireRateLimit('pos_me', 'admin:' . (int) $staff['id'], 60, 300);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $h   = AgentReport::home((int) $staff['id']);
    $net = round((float) $h['net']['net'], 2);
    $of  = static fn(array $x): array => ['tickets' => $x['tickets'], 'heads' => $x['heads'], 'commission' => (float) $x['commission'] + 0.0];
    Response::success(['code' => $h['code'], 'rate' => $h['rate'], 'today' => $of($h['today']), 'month' => $of($h['month']),
        'give' => max(0.0, $net), 'get' => max(0.0, -$net), 'sure' => (bool) $h['balanced'], 'stop' => (string) ($h['refusal'] ?? '')]);
} catch (Throwable $e) {
    Response::serverError($e);
}
