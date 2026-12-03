<?php
/**
 * =====================================================================
 *  /api/v2 Part 3 - agent / counter staff app (3 Dec 2026, ag1).
 *  Same shape as api/v2/routes.php; loaded by it in name order.
 *
 *  Switches (both default OFF = these paths answer 404 API_OFF):
 *    api_v2_agent_on    every /agent/* and /counter/* route
 *    api_v2_offline_on  /offline/* (offline sync v2 on the existing uuid rule)
 *
 *  Every route is staff-only. Money / booking / drawer POSTs need an
 *  Idempotency-Key. An agent only ever reads its own wallet, sales and
 *  passengers (Auth::bookingScopeAdminId, the v1 rule).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

$p3A = 'api_v2_agent_on';
$p3O = 'api_v2_offline_on';

return [
    /* ---------------- Quick Ticket + QuickBot (wraps api/quick-ticket.php's services) ---------------- */
    'POST /agent/quick-ticket/plan' => ['file' => 'p3_agent.php', 'fn' => 'agentQuickPlan', 'op' => 'agentQuickPlan', 'auth' => 'staff', 'switch' => $p3A, 'rate' => [120, 60]],
    'POST /agent/quick-ticket/sell' => ['file' => 'p3_agent.php', 'fn' => 'agentQuickSell', 'op' => 'agentQuickSell', 'auth' => 'staff', 'switch' => $p3A, 'rate' => [60, 300], 'idem' => true],
    'POST /agent/quickbot'          => ['file' => 'p3_agent.php', 'fn' => 'agentQuickBot', 'op' => 'agentQuickBot', 'auth' => 'staff', 'switch' => $p3A, 'rate' => [120, 60]],

    /* ---------------- wallet, commission, deposit, payout (own only) ---------------- */
    'GET /agent/wallet'         => ['file' => 'p3_money.php', 'fn' => 'agentWallet', 'op' => 'agentWallet', 'auth' => 'staff', 'switch' => $p3A, 'rate' => [60, 60]],
    'GET /agent/wallet/ledger'  => ['file' => 'p3_money.php', 'fn' => 'agentLedger', 'op' => 'agentLedger', 'auth' => 'staff', 'switch' => $p3A, 'rate' => [60, 60]],
    'GET /agent/commission'     => ['file' => 'p3_money.php', 'fn' => 'agentCommission', 'op' => 'agentCommission', 'auth' => 'staff', 'switch' => $p3A, 'rate' => [60, 60]],
    'POST /agent/deposits'      => ['file' => 'p3_money.php', 'fn' => 'agentDepositRequest', 'op' => 'agentDepositRequest', 'auth' => 'staff', 'switch' => $p3A, 'rate' => [12, 3600], 'idem' => true],
    'POST /agent/payouts'       => ['file' => 'p3_money.php', 'fn' => 'agentPayoutRequest', 'op' => 'agentPayoutRequest', 'auth' => 'staff', 'switch' => $p3A, 'rate' => [10, 3600], 'idem' => true],

    /* ---------------- passengers, boarding scan ---------------- */
    'GET /agent/passengers'     => ['file' => 'p3_agent.php', 'fn' => 'agentPassengers', 'op' => 'agentPassengers', 'auth' => 'staff', 'perm' => 'bookings.view', 'switch' => $p3A, 'rate' => [60, 60]],
    'POST /agent/scan'          => ['file' => 'p3_scan.php', 'fn' => 'agentScan', 'op' => 'agentScan', 'auth' => 'staff', 'perm' => 'tickets.scan', 'switch' => $p3A, 'rate' => [120, 60]],
    'POST /agent/scan/board'    => ['file' => 'p3_scan.php', 'fn' => 'agentScanBoard', 'op' => 'agentScanBoard', 'auth' => 'staff', 'perm' => 'tickets.scan', 'switch' => $p3A, 'rate' => [120, 60]],

    /* ---------------- KYC + ID card ---------------- */
    'GET /agent/kyc'            => ['file' => 'p3_agent.php', 'fn' => 'agentKyc', 'op' => 'agentKyc', 'auth' => 'staff', 'switch' => $p3A, 'rate' => [60, 60]],
    'POST /agent/kyc'           => ['file' => 'p3_agent.php', 'fn' => 'agentKycUpload', 'op' => 'agentKycUpload', 'auth' => 'staff', 'switch' => $p3A, 'rate' => [10, 3600]],
    'GET /agent/card'           => ['file' => 'p3_agent.php', 'fn' => 'agentCard', 'op' => 'agentCard', 'auth' => 'staff', 'switch' => $p3A, 'rate' => [30, 60]],

    /* ---------------- counter drawer: shift + cash count + day close ---------------- */
    'GET /counter/shift'        => ['file' => 'p3_counter.php', 'fn' => 'counterShift', 'op' => 'counterShift', 'auth' => 'staff', 'perm' => 'bookings.view', 'switch' => $p3A, 'rate' => [60, 60]],
    'POST /counter/shift/open'  => ['file' => 'p3_counter.php', 'fn' => 'counterShiftOpen', 'op' => 'counterShiftOpen', 'auth' => 'staff', 'perm' => 'bookings.view', 'switch' => $p3A, 'rate' => [20, 600], 'idem' => true],
    'POST /counter/shift/close' => ['file' => 'p3_counter.php', 'fn' => 'counterShiftClose', 'op' => 'counterShiftClose', 'auth' => 'staff', 'perm' => 'bookings.view', 'switch' => $p3A, 'rate' => [20, 600], 'idem' => true],
    'POST /counter/day-close'   => ['file' => 'p3_counter.php', 'fn' => 'counterDayClose', 'op' => 'counterDayClose', 'auth' => 'staff', 'perm' => 'bookings.view', 'switch' => $p3A, 'rate' => [20, 600], 'idem' => true],

    /* ---------------- offline sync v2 (uuid = the idempotency key of each item) ---------------- */
    'POST /offline/sync'        => ['file' => 'p3_offline.php', 'fn' => 'offlineSync', 'op' => 'offlineSync', 'auth' => 'staff', 'switch' => $p3O, 'rate' => [30, 60]],
    'GET /offline/requests'     => ['file' => 'p3_offline.php', 'fn' => 'offlineRequests', 'op' => 'offlineRequests', 'auth' => 'staff', 'switch' => $p3O, 'rate' => [60, 60]],
];
