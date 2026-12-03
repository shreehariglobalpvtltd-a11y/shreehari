<?php
/**
 *  Part 3 (ag1, 3 Dec 2026) shared helpers for the agent / counter handlers
 *  (p3_agent.php, p3_money.php, p3_scan.php, p3_counter.php, p3_offline.php).
 *  No v2_ functions here: nothing in this file is a route.
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/notify.php';
require_once INCLUDE_PATH . '/agentwallet.php';

/** The signed-in staff member's admins.id (the route is auth staff). */
function p3_me(array $ctx): int
{
    return (int) ($ctx['subject']['id'] ?? 0);
}

/** The Auth::admin() row the v1 services take as "the seller". */
function p3_staff(): array
{
    $a = Auth::admin();
    if ($a === null) {
        ApiV2::fail('AUTH_REQUIRED');
    }
    return $a;
}

/** Selling staff only (the v1 Quick Ticket / offline door rule: Auth::isSellingStaff). */
function p3_selling(): void
{
    if (!Auth::isSellingStaff()) {
        ApiV2::fail('FORBIDDEN', [], 'Your role can view tickets but not sell.', 'तपाईंको भूमिकाले टिकट बेच्न मिल्दैन।');
    }
}

/**
 * A service's RuntimeException as a stable v2 error. The services already
 * speak bilingual desk text; it rides in msg_en, and in msg_ne too when it
 * carries Nepali.
 */
function p3_refuse(string $code, Throwable $e, array $fields = []): never
{
    $msg = trim($e->getMessage());
    $ne  = preg_match('/\p{Devanagari}/u', $msg) === 1 ? $msg : '';
    ApiV2::fail($code, $fields, $msg, $ne);
}

/** A money figure from the body: digits and one dot, else 0. */
function p3_money(mixed $v): float
{
    if (is_int($v) || is_float($v)) {
        return round((float) $v, 2);
    }
    $s = preg_replace('/[^0-9.]/', '', is_scalar($v) ? (string) $v : '') ?? '';
    return $s === '' || !is_numeric($s) ? 0.0 : round((float) $s, 2);
}

/** First present key of $in (snake_case first, then the v1 camelCase name). */
function p3_in(array $in, string ...$keys): mixed
{
    foreach ($keys as $k) {
        if (array_key_exists($k, $in)) {
            return $in[$k];
        }
    }
    return null;
}

/**
 * Whose wallet / commission this request reads. Always the caller, except an
 * office login (commissions.view, not an agent) naming ?agent_id= of a real
 * agent. An agent naming anybody else = 403 (Auth::bookingScopeAdminId rule).
 */
function p3_whose(array $ctx): int
{
    $me   = p3_me($ctx);
    $want = (int) ($ctx['query']['agent_id'] ?? 0);
    if ($want <= 0 || $want === $me) {
        return $me;
    }
    if (Auth::bookingScopeAdminId() !== null || Auth::isCounterAgent() || !Auth::can('commissions.view')) {
        ApiV2::fail('FORBIDDEN', [], 'You can only see your own wallet.', 'आफ्नै वालेट मात्र हेर्न मिल्छ।');
    }
    if (!AgentWallet::isAgentRow($want)) {
        ApiV2::fail('NOT_FOUND');
    }
    return $want;
}

/**
 * Every wallet change must be in audit_logs. A sale's ledger rows (commission,
 * cash_due, a desk discount) are written by AgentWallet::accrue / insertEntry,
 * which do not audit each row; this writes ONE audit row naming them all.
 * Never fails the sale.
 */
function p3_audit_sale_ledger(int $bookingId, string $pnr, string $via): void
{
    if ($bookingId <= 0) {
        return;
    }
    try {
        $rows = Database::fetchAll(
            'SELECT id, agent_admin_id, account, entry_type, amount FROM agent_ledger WHERE booking_id = :b ORDER BY id',
            ['b' => $bookingId]
        );
        if ($rows === []) {
            return;
        }
        Logger::audit('agent.ledger_v2', 'booking', $pnr !== '' ? $pnr : (string) $bookingId, null, [
            'via' => $via,
            'entries' => array_map(static fn(array $r): array => [
                'id' => (int) $r['id'], 'agent' => (int) $r['agent_admin_id'], 'account' => (string) $r['account'],
                'type' => (string) $r['entry_type'], 'amount' => round((float) $r['amount'], 2),
            ], $rows),
        ], 'Wallet rows written by a sale through ' . $via);
    } catch (Throwable $e) {
        Logger::warning('ag1 ledger audit failed: ' . $e->getMessage(), ['booking' => $bookingId], 'api');
    }
}

/** What can be asked for now = commission due minus open requests (api/agentpro.php ap_available). */
function p3_available(int $id): float
{
    try {
        require_once INCLUDE_PATH . '/teamfinance.php';
        return (float) TeamFinance::available($id)['available'];
    } catch (Throwable $e) {
        return max(0.0, (float) (AgentWallet::balances($id)['commission'] ?? 0));
    }
}
