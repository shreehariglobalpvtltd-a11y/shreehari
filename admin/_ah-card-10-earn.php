<?php
/**
 * admin/_ah-card-10-earn.php — 💰 मेरो कमाइ card on the agent home (wc1 AE1, 2 Dec 2026).
 *
 * Included by the slot loader in admin/agent-home.php (inside its scope: $viewId,
 * $isOwn, $q). Read-only: AgentEarnings repeats the statement's commission rule,
 * so the month figure here is the home tile's figure. Switch agent_earnings_on
 * (default 0): off = this file prints nothing.
 */
declare(strict_types=1);
if (!defined('SHG_APP') || !isset($viewId) || (int) $viewId <= 0) {
    return;
}
require_once INCLUDE_PATH . '/agentearnings.php';
if (!AgentEarnings::enabled()) {
    return;
}
$aeE = static fn($v): string => Security::e((string) $v);
try {
    $aeS = AgentEarnings::summary((int) $viewId);
} catch (Throwable $aeX) {
    Logger::error('agent-home earnings card failed', ['agent' => (int) $viewId, 'e' => $aeX->getMessage()]);
    return;
}
[$aeChg, $aeCls] = AgentEarnings::changeLabel($aeS['change']);
echo AgentEarnings::css();
?>
<div class="ah-card" id="ahEarn">
  <div class="ah-k">💰 <?= $isOwn ? 'मेरो कमाइ' : 'कमाइ' ?> · <?= $isOwn ? 'My earnings' : 'Earnings' ?> — यो हप्ता · this week</div>
  <div class="ah-v" data-ah="week-commission"><?= $aeE(inr($aeS['week']['commission'])) ?></div>
  <div class="ah-s"><?= (int) $aeS['week']['tickets'] ?> टिकट · <?= (int) $aeS['week']['heads'] ?> जना · this week<?php if ($aeS['staff']): ?> · यात्रु गन्ती मात्र · passenger count only<?php endif; ?></div>
  <?= AgentEarnings::barsHtml($aeS['series'], (float) $aeS['max']) ?>
  <div class="ae-g">
    <div><span>आज · Today</span><b><?= $aeE(inr($aeS['today']['commission'])) ?></b></div>
    <div><span>यो महिना · Month</span><b><?= $aeE(inr($aeS['month']['commission'])) ?></b></div>
    <div><span>गत महिना यति बेला · Last month, same days</span><b><?= $aeE(inr($aeS['last']['commission'])) ?></b><em class="<?= $aeCls !== '' ? 'ae-' . $aeCls : '' ?>"><?= $aeE($aeChg) ?></em></div>
  </div>
  <a class="ae-link" href="/admin/agent-earnings.php<?= $aeE($q) ?>">📈 पूरा कमाइ हेर्नुहोस् <small>Full earnings →</small></a>
</div>
