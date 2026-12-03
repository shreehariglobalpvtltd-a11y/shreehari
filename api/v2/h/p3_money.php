<?php
/**
 * =====================================================================
 *  Part 3 (ag1, 3 Dec 2026): the member's own money. Switch api_v2_agent_on.
 *
 *    GET  /agent/wallet         AgentWallet::netPosition + summary + what can be asked for
 *    GET  /agent/wallet/ledger  agent_ledger, newest first, keyset paged (?cursor=)
 *    GET  /agent/commission     AgentEarnings (today / week / month / last month)
 *    POST /agent/deposits       "I paid the company": AgentDeposits::create (status pending)
 *                               - the office confirms it on admin/agent-deposits.php
 *    POST /agent/payouts        "pay me my commission": AgentWallet::requestPayout
 *                               (status open) - the office approves and pays BY HAND
 *
 *  Nothing here moves money: a deposit / payout is a REQUEST row the office
 *  decides. Both services write their audit_logs row (agent.deposit_reported,
 *  agentpro.deposit_request, agent.payout_request). An agent reads only its
 *  own wallet; ?agent_id= is for an office login with commissions.view.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/p3_lib.php';

/** One ledger row for the app (no internal ids beyond the row's own). */
function p3_ledger_row(array $r): array
{
    return [
        'id' => (int) $r['id'], 'account' => (string) $r['account'], 'type' => (string) $r['entry_type'],
        'amount' => round((float) $r['amount'], 2), 'pnr' => $r['pnr'] !== null ? (string) $r['pnr'] : null,
        'ref' => (string) ($r['ref'] ?? ''), 'note' => (string) ($r['note'] ?? ''), 'at' => (string) $r['created_at'],
    ];
}

function v2_agentWallet(array $ctx): array
{
    $id = p3_whose($ctx);
    $net = AgentWallet::netPosition($id);
    $sum = AgentWallet::summary($id);
    $open = [];
    foreach (AgentWallet::payoutRequests($id, 10) as $r) {
        $open[] = ['id' => (int) $r['id'], 'amount' => round((float) $r['amount'], 2), 'status' => (string) $r['status'],
            'method' => (string) ($r['pay_method'] ?? ''), 'at' => (string) $r['created_at'], 'decided_at' => $r['decided_at'] ?? null,
            'note' => (string) ($r['decided_note'] ?? '')];
    }
    $deposits = [];
    if (is_file(INCLUDE_PATH . '/agentdeposits.php')) {
        require_once INCLUDE_PATH . '/agentdeposits.php';
        foreach (AgentDeposits::listFor($id, 10) as $d) {
            $deposits[] = ['id' => (int) $d['id'], 'ref' => AgentDeposits::refOf((int) $d['id']), 'currency' => (string) $d['currency'],
                'amount' => round((float) $d['amount'], 2), 'amount_inr' => round((float) $d['amount_inr'], 2), 'status' => (string) $d['status'],
                'label' => AgentDeposits::statusLabel((string) $d['status']), 'paid_on' => (string) $d['paid_on'], 'at' => (string) $d['created_at']];
        }
    }
    $methods = [];
    foreach (AgentWallet::PAYOUT_METHODS as $m) {
        try {
            $t = AgentWallet::payoutTarget($id, $m);
            $methods[] = ['method' => $m, 'to' => $t['to']];
        } catch (RuntimeException $e) {
            // not saved: not offered
        }
    }
    return [
        'agent_id' => $id,
        'code' => AgentWallet::agentCodeLabel($id),
        'commission_due' => $net['commission'],
        'cash_held' => $net['cash'],
        'net' => $net['net'],
        'net_means' => $net['net'] > 0 ? 'you_owe_company' : ($net['net'] < 0 ? 'company_owes_you' : 'settled'),
        'available_to_withdraw' => p3_available($id),
        'payout_verified' => AgentWallet::payoutVerified($id),
        'payout_methods' => $methods,
        'summary' => [
            'earned' => $sum['earned'], 'reversed' => $sum['reversed'], 'paid_out' => $sum['paidOut'],
            'collected' => $sum['collected'], 'handed_over' => $sum['handedOver'], 'earned_month' => $sum['earnedMonth'],
        ],
        'payout_requests' => $open,
        'deposits' => $deposits,
    ];
}

function v2_agentLedger(array $ctx): array
{
    $id = p3_whose($ctx);
    $limit = ApiV2::limit(30);
    $after = ApiV2::afterId();
    $account = (string) ($ctx['query']['account'] ?? '');
    $where = 'l.agent_admin_id = :a';
    $p = ['a' => $id];
    if ($account !== '') {
        if (!in_array($account, ['commission', 'cash'], true)) {
            ApiV2::fail('VALIDATION', ['account' => 'commission or cash.']);
        }
        $where .= ' AND l.account = :acc';
        $p['acc'] = $account;
    }
    if ($after !== null) {
        $where .= ' AND l.id < :after';
        $p['after'] = $after;
    }
    $rows = Database::fetchAll(
        "SELECT l.id, l.account, l.entry_type, l.amount, l.ref, l.note, l.created_at, b.pnr
           FROM agent_ledger l LEFT JOIN bookings b ON b.id = l.booking_id
          WHERE $where ORDER BY l.id DESC LIMIT " . ($limit + 1),
        $p
    );
    return ['agent_id' => $id, 'entries' => array_map('p3_ledger_row', ApiV2::page($rows, $limit))];
}

function v2_agentCommission(array $ctx): array
{
    $id = p3_whose($ctx);
    require_once INCLUDE_PATH . '/agentearnings.php';
    $today = todayISO();
    $from = (string) ($ctx['query']['from'] ?? '');
    $to = (string) ($ctx['query']['to'] ?? '');
    $window = null;
    if ($from !== '' || $to !== '') {
        if (!Security::isValidDate($from) || !Security::isValidDate($to) || $from > $to) {
            ApiV2::fail('VALIDATION', ['from' => 'from and to as YYYY-MM-DD, from <= to.']);
        }
        if ((int) ((strtotime($to) - strtotime($from)) / 86400) > 366) {
            ApiV2::fail('VALIDATION', ['to' => 'At most one year at a time.']);
        }
        $window = AgentEarnings::span($id, $from, $to);
    }
    $out = [
        'agent_id' => $id,
        'today' => AgentEarnings::span($id, $today, $today),
        'month' => AgentEarnings::span($id, date('Y-m-01', (int) strtotime($today . ' 12:00:00')), $today),
        'window' => $window,
        /* the agent-home card (series, target, last month) only while its owner switch is on */
        'earnings_card' => null,
    ];
    if (AgentEarnings::enabled()) {
        $s = AgentEarnings::summary($id, $today);
        $out['earnings_card'] = ['week' => $s['week'], 'last_month' => $s['last'], 'change_pct' => $s['change'],
            'series' => $s['series'], 'link_bookings' => $s['link'], 'target' => $s['target']];
    }
    return $out;
}

/**
 * "I paid the company" (bank / UPI / Fonepay QR): one PENDING row, the office
 * checks the bank and confirms. JSON or multipart (proof = screenshot).
 * The ledger changes only when the office confirms (admin/agent-deposits.php).
 */
function v2_agentDepositRequest(array $ctx): array
{
    $id = p3_me($ctx);
    $in = ApiV2::body();
    $purpose = (string) (is_scalar($v = p3_in($in, 'purpose')) ? $v : 'handover');
    if ($purpose === 'security') {
        ApiV2::fail('REQUEST_REFUSED', ['purpose' => 'A security deposit is recorded by the office.'],
            'A security deposit is recorded by the office.', 'धरौटी (security deposit) अफिसले मात्र लेख्छ।');
    }
    $proof = isset($_FILES['proof']) && is_array($_FILES['proof']) ? $_FILES['proof'] : null;
    require_once INCLUDE_PATH . '/agentdeposits.php';
    try {
        if (AgentDeposits::merged()) {
            $did = AgentDeposits::create($id, [
                'amount'  => (string) (is_scalar($v = p3_in($in, 'amount')) ? $v : ''),
                'utr'     => (string) (is_scalar($v = p3_in($in, 'utr')) ? $v : ''),
                'paid_on' => (string) (is_scalar($v = p3_in($in, 'paid_on', 'paidOn')) ? $v : ''),
                'note'    => (string) (is_scalar($v = p3_in($in, 'note')) ? $v : ''),
            ], $proof, $id);
            return ['id' => $did, 'ref' => AgentDeposits::refOf($did), 'status' => 'pending',
                'label' => AgentDeposits::statusLabel('pending'), 'queue' => 'agent_deposits'];
        }
        /* the rollback path (ap_deposit_legacy_on = 1): the older ap_deposit_requests queue, status open */
        require_once INCLUDE_PATH . '/agentpro.php';
        $rid = AgentPro::requestDeposit($id, p3_money(p3_in($in, 'amount')), 'handover',
            (string) (is_scalar($v = p3_in($in, 'method')) ? $v : 'upi'), (string) (is_scalar($v = p3_in($in, 'utr')) ? $v : ''),
            $proof, (string) (is_scalar($v = p3_in($in, 'note')) ? $v : ''));
        return ['id' => $rid, 'ref' => null, 'status' => 'open', 'label' => null, 'queue' => 'ap_deposit_requests'];
    } catch (PDOException $e) {
        throw $e;
    } catch (ApiV2Error $e) {
        throw $e;
    } catch (RuntimeException $e) {
        p3_refuse('REQUEST_REFUSED', $e);
    }
}

/**
 * "Pay me my commission": one OPEN agent_payout_requests row (AgentWallet::requestPayout,
 * which audits agent.payout_request). The office approves and pays by hand
 * (TeamFinance::approve / pay); nothing here touches the ledger.
 */
function v2_agentPayoutRequest(array $ctx): array
{
    $id = p3_me($ctx);
    $in = ApiV2::body();
    $method = strtolower(preg_replace('/[^a-z]/i', '', (string) (is_scalar($v = p3_in($in, 'method')) ? $v : '')) ?? '');
    if ($method !== '' && !in_array($method, AgentWallet::PAYOUT_METHODS, true)) {
        ApiV2::fail('VALIDATION', ['method' => implode(', ', AgentWallet::PAYOUT_METHODS) . '.']);
    }
    $amount = p3_money(p3_in($in, 'amount'));
    $avail = p3_available($id);
    if ($amount > $avail + 0.009) {
        ApiV2::fail('REQUEST_REFUSED', ['amount' => 'Up to ' . number_format($avail, 2, '.', '')],
            'You can withdraw up to ' . inr($avail) . '.', inr($avail) . ' सम्म मात्र निकाल्न मिल्छ।');
    }
    try {
        $rid = AgentWallet::requestPayout($id, $amount, (string) (is_scalar($v = p3_in($in, 'note')) ? $v : ''), $method);
    } catch (PDOException $e) {
        throw $e;
    } catch (RuntimeException $e) {
        p3_refuse('REQUEST_REFUSED', $e);
    }
    $row = $rid > 0 ? Database::fetch('SELECT * FROM agent_payout_requests WHERE id = :i', ['i' => $rid]) : null;
    /* the v1 withdraw's office note (api/agentpro.php), best effort; off with whatsapp_notify_admin */
    try {
        $me = Auth::admin();
        Notify::adminNote('💸 Withdrawal request', ['Member' => (string) ($me['full_name'] ?? ''),
            'Amount' => inr((float) ($row['amount'] ?? $amount)), 'Pay to' => (string) ($row['pay_to'] ?? ''),
            'Open' => appUrl('admin/team.php?tab=money')]);
    } catch (Throwable $e) {
    }
    return [
        'id' => $rid, 'status' => (string) ($row['status'] ?? 'open'), 'amount' => round((float) ($row['amount'] ?? $amount), 2),
        'method' => (string) ($row['pay_method'] ?? ''), 'pay_to' => (string) ($row['pay_to'] ?? ''),
        'note' => 'The office checks and pays by hand. / अफिसले जाँचेर हातैले तिर्छ।',
    ];
}
