<?php
/**
 *  /api/v2/home (any role) and /api/v2/admin/today (dashboard.view) - av1, switch api_v2_home_on.
 *  The numbers come from HomeFeed (includes/homefeed.php), which calls the admin pages' own classes.
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once INCLUDE_PATH . '/homefeed.php';

function v2_home(array $ctx): array
{
    return HomeFeed::for($ctx['subject']);
}

function v2_adminToday(array $ctx): array
{
    $d = (string) ($ctx['query']['date'] ?? '');
    return HomeFeed::office(Security::isValidDate($d) ? $d : null);
}
