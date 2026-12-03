<?php
/**
 * =====================================================================
 *  POST /api/v2/assistant (sec1, 3 Dec 2026; switch ai_agent_on).
 *  {"question":"..."} -> {"answer","ai","role"}. Read only: see includes/aiassistant.php.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once INCLUDE_PATH . '/aiassistant.php';

function v2_assistant(array $ctx): array
{
    $b = ApiV2::body();
    $q = $b['question'] ?? '';
    return AiAssistant::answer($ctx['subject'], is_scalar($q) ? (string) $q : '');
}
