<?php
/**
 * admin/_ah-card-20-payout.php — 💸 the latest payout request and its state on the agent
 * home (wc1 AE3, 2 Dec 2026). Included by the slot loader in admin/agent-home.php
 * ($viewId, $q in scope). Read-only: AgentWallet::payoutRequests(). Prints nothing
 * while agent_payouts_page_on is 0 or the agent never asked for a payout.
 */
declare(strict_types=1);
if (!defined('SHG_APP') || !isset($viewId) || (int) $viewId <= 0 || !Settings::getBool('agent_payouts_page_on', false)) {
    return;
}
$apLast = AgentWallet::payoutRequests((int) $viewId, 1)[0] ?? null;
if ($apLast === null) {
    return;
}
$apE  = static fn($v): string => Security::e((string) $v);
$apSt = (string) $apLast['status'];
[$apTxt, $apCol] = match ($apSt) {
    'paid'     => ['✅ भुक्तानी भयो · Paid', '#0a8b4b'],
    'declined' => ['❌ अस्वीकृत · Declined', '#c0392b'],
    default    => ['⏳ अफिसले हेर्दैछ · Waiting', 'var(--orange)'],
};
?>
<a class="ah-card" id="ahPayHist" href="/admin/agent-payouts.php<?= $apE($q) ?>" style="display:flex;align-items:center;gap:12px;text-decoration:none;color:var(--ink);min-height:64px">
  <span style="font-size:28px;line-height:1">💸</span>
  <b style="flex:1 1 auto;min-width:0;font-size:15px">भुक्तानी माग <?= $apE(inr((float) $apLast['amount'])) ?>
    <small style="display:block;font-size:12px;font-weight:600;color:var(--mut)">Last payout request · <?= $apE(formatDate(substr((string) $apLast['created_at'], 0, 10), 'j M')) ?><?= $apSt === 'declined' && (string) ($apLast['decided_note'] ?? '') !== '' ? ' · ' . $apE(mb_substr((string) $apLast['decided_note'], 0, 60)) : '' ?></small></b>
  <span style="flex:0 0 auto;padding:5px 10px;border-radius:99px;border:1px solid <?= $apCol ?>;color:<?= $apCol === 'var(--orange)' ? 'var(--ink)' : $apCol ?>;font-size:12.5px;font-weight:800"><?= $apE($apTxt) ?></span>
</a>
