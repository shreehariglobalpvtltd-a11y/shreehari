<?php
/**
 * admin/api/agent-earn.php — what THIS ticket would earn the signed-in agent, before the
 * sale (wc1 AE2, 2 Dec 2026; assets/js/agent-earn.js on admin/smartbook.php).
 *
 *   POST {total, seats, desk?}  ->  {ok, data:{earn, cut, net, note, staff, headline, sub, short}}
 *
 * total = the quote's price.total (already after any discount; the desk's luggage /
 * infant extras are not in it - never commissioned), seats = passengers, desk = the
 * desk discount the quote applied. The commission is worked out HERE with the very
 * function that pays it (AgentWallet::commissionForBooking) - no rate logic in the
 * browser - and the discount cut is capped at it, the mg20 rule. It is an ESTIMATE
 * (≈): the ledger written at the sale is final. Read-only: nothing is stored.
 *
 * Only an agent login (admins.role = 'agent') for self: the id comes from the
 * session, never from the body. POST + CSRF (X-CSRF-Token) + a per-agent rate
 * limit + a 4 KB body cap. Switch agent_earn_preview_on (default 0).
 */
declare(strict_types=1);

require dirname(__DIR__) . '/_guard.php';
$admin = admin_boot('bookings.view');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

function aeOut(array $payload, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function aeErr(string $error, int $code = 400, string $why = ''): never
{
    aeOut(['ok' => false, 'error' => $error, 'code' => $code] + ($why !== '' ? ['why' => $why] : []), $code);
}

if (!Settings::getBool('agent_earn_preview_on', false)) {
    aeErr('कमिसन अनुमान बन्द छ · Commission preview is switched off.', 403, 'off');
}
$me = (int) ($admin['id'] ?? 0);
if (!Auth::isCounterAgent() || !AgentWallet::isAgentRow($me)) {
    aeErr('यो एजेन्टको लागि मात्र हो · For agents only.', 403, 'role');
}
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    aeErr('POST only.', 405);
}
if (!Security::verifyCsrf()) {
    aeErr('सेसन सकियो — पेज रिलोड गर्नुहोस् · Session expired, reload the page.', 419);
}
// the card asks at most once per quote change (debounced); 90 a minute is plenty
if (!Security::rateLimit('agent_earn', 'admin:' . $me, 90, 60)) {
    aeErr('एकछिन पर्खनुहोस् · Too many in a minute, wait a moment.', 429);
}

Response::$maxInputBytes = 4 * 1024;
$in    = Response::input();
$num   = static fn($v): float => is_numeric($v) ? (float) $v : 0.0;
$total = round(max(0.0, min(1000000.0, $num($in['total'] ?? 0))), 2);
$seats = max(1, min(60, (int) $num($in['seats'] ?? 1)));
$desk  = round(max(0.0, min($total + 100000.0, $num($in['desk'] ?? 0))), 2);

try {
    $staff = AgentWallet::staffCommissionOff($me);
    $earn  = $staff ? 0.0 : AgentWallet::commissionForBooking($total, $me, $seats);
    $note  = AgentWallet::commissionNoteFor($me, $seats, $total);
    $cut   = round(min($desk, $earn), 2);          // mg20: a discount is taken from commission, never more than it
    $net   = round($earn - $cut, 2);

    if ($staff) {
        $headline = '👥 जना मात्र · passenger count only';
        $sub      = $seats . ' जना · कमिसन लाग्दैन · no commission';
        $short    = 'जना मात्र · count only';
    } else {
        $headline = '💰 तपाईंको कमिसन ≈ ' . inr($net);
        $sub      = ($cut > 0.004 ? inr($earn) . ' − छुट ' . inr($cut) . ' (कमिसनबाट) · ' : '') . $note
                  . ' · अनुमान, लेजर अन्तिम · estimate, the ledger is final';
        $short    = '≈ ' . inr($net) . ($cut > 0.004 ? ' (' . inr($earn) . ' − ' . inr($cut) . ')' : '');
    }
    aeOut(['ok' => true, 'data' => [
        'earn' => $earn, 'cut' => $cut, 'net' => $net, 'note' => $note, 'staff' => $staff,
        'headline' => $headline, 'sub' => $sub, 'short' => $short,
    ]]);
} catch (Throwable $e) {
    Logger::error('agent-earn failed', ['agent' => $me, 'e' => $e->getMessage()]);
    aeErr('अहिले हिसाब मिलेन · Could not work it out right now.', 500);
}
