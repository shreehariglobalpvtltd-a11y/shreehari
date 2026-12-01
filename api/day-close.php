<?php
/**
 * api/day-close.php — one desk's day account (ops2, owner 30 Nov 2026; includes/branchcash.php).
 *
 *   GET  ?day=YYYY-MM-DD[&desk=KEY]                 {state}  (desk: the office only; a counter always gets its own)
 *   POST {action:'save', day, desk?, lines:[{client_uuid, kind, category|method, amount, schedule_id?, to?, note?}],
 *         removed:[lineId]}                         the phone's offline draft in one go -> {result, state}
 *   POST {action:'submit', day, desk?, client_uuid, base_version, counted, counted_npr?, opening?, denoms?, note?, signed}
 *                                                   -> {row, duplicate, state}
 *   POST {action:'line_add', day, desk?, client_uuid?, kind, category|method, amount, schedule_id?, to?, to_admin_id?, note?}
 *   POST {action:'line_remove', id}
 *   POST {action:'verify'|'approve'|'return', day_key, version, reason?}   head office only (BranchCash::mayCheck)
 *
 * Every POST: CSRF (X-CSRF-Token) + a per-person rate limit + a 64 KB body cap. Scope and rules live in
 * BranchCash: a counter / agent reads and writes ONLY its own line (today / yesterday), the maker never
 * checks, an approved day is read-only. Answers {ok, data} or {ok:false, error, code, why}.
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    define('SHG_APP', true);
}
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/branchcash.php';

/** @param array<string,mixed> $data */
function dcOut(array $data, int $code = 200): never
{
    Response::json(['ok' => true, 'data' => $data], $code);
}
function dcErr(string $error, int $code = 400, string $why = ''): never
{
    Response::json(['ok' => false, 'error' => $error, 'code' => $code] + ($why !== '' ? ['why' => $why] : []), $code);
}

$admin = Auth::requireAdmin();   // signed in; what they may do is decided below
$me    = (int) ($admin['id'] ?? 0);
$isChk = BranchCash::mayCheck($admin);
$field = Auth::can('bookings.view') || $isChk;   // the day account is for people who take money

if (!BranchCash::ready()) {
    dcErr('Not set up on this server yet (database/upgrade-2026-11-30-ops2-branch-cash.sql).', 503, 'not_ready');
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
try {
    if ($method === 'GET') {
        if (!$field) {
            dcErr('तपाईंको भूमिकाले मिल्दैन · Not for your role.', 403, 'role');
        }
        if (!Security::rateLimit('day_close_get', 'admin:' . $me, 120, 60)) {
            dcErr('एकछिन पर्खनुहोस् · Too many in a minute, wait a moment.', 429);
        }
        $desk = isset($_GET['desk']) ? (string) $_GET['desk'] : null;
        dcOut(['state' => BranchCash::state($admin, (string) ($_GET['day'] ?? ''), $desk)]);
    }
    if ($method !== 'POST') {
        dcErr('GET or POST only.', 405);
    }
    if (!Security::verifyCsrf()) {
        dcErr('सेसन सकियो — पेज रिलोड गर्नुहोस् · Session expired, reload the page.', 419, 'csrf');
    }
    if (!Security::rateLimit('day_close', 'admin:' . $me, 60, 60)) {
        dcErr('एकछिन पर्खनुहोस् · Too many in a minute, wait a moment.', 429);
    }
    Response::$maxInputBytes = 64 * 1024;
    $in     = Response::input();
    $action = (string) ($in['action'] ?? '');
    $day    = (string) ($in['day'] ?? '');
    $desk   = isset($in['desk']) && $in['desk'] !== '' ? (string) $in['desk'] : null;

    if (in_array($action, ['verify', 'approve', 'return'], true)) {
        $ver = isset($in['version']) && $in['version'] !== '' && $in['version'] !== null ? (int) $in['version'] : null;
        $row = BranchCash::check($admin, $action, (string) ($in['day_key'] ?? ''), $ver, (string) ($in['reason'] ?? ''));
        dcOut(['status' => (string) ($row['status'] ?? ''), 'version' => (int) ($row['version'] ?? 0), 'dayKey' => (string) ($row['day_key'] ?? '')]);
    }
    if (!$field) {
        dcErr('तपाईंको भूमिकाले मिल्दैन · Not for your role.', 403, 'role');
    }
    switch ($action) {
        case 'save':
            $res = BranchCash::save($admin, $day, $desk, is_array($in['lines'] ?? null) ? $in['lines'] : [],
                is_array($in['removed'] ?? null) ? $in['removed'] : []);
            dcOut(['result' => $res, 'state' => BranchCash::state($admin, $day, $desk)]);
            // no break: dcOut() ends the request
        case 'submit':
            $r = BranchCash::submit($admin, $day, $desk, $in);
            dcOut(['row' => ['dayKey' => (string) ($r['row']['day_key'] ?? ''), 'status' => (string) ($r['row']['status'] ?? ''),
                             'version' => (int) ($r['row']['version'] ?? 0), 'variance' => (float) ($r['row']['variance'] ?? 0)],
                   'duplicate' => $r['duplicate'], 'state' => BranchCash::state($admin, $day, $desk)]);
        case 'line_add':
            $l = BranchCash::addLine($admin, $day, $desk, $in);
            dcOut(['line' => $l, 'state' => BranchCash::state($admin, $day, $desk)]);
        case 'line_remove':
            $w = BranchCash::removeLine($admin, (int) ($in['id'] ?? 0));
            dcOut(['removed' => (int) ($in['id'] ?? 0), 'state' => BranchCash::state($admin, $w['day'], $isChk ? $w['desk'] : null)]);
        default:
            dcErr('Unknown action.', 400, 'action');
    }
} catch (BranchCashError $e) {
    dcErr($e->getMessage(), $e->http, $e->why);
} catch (RuntimeException $e) {
    dcErr($e->getMessage(), 422, 'rule');   // a rule of closeDay / TripExpense, already in words a clerk can read
} catch (Throwable $e) {
    Logger::error('day-close api failed', ['e' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()]);
    dcErr('अहिले सेभ भएन, फेरि प्रयास गर्नुहोस् · Could not save right now. Try again.', 500);
}
