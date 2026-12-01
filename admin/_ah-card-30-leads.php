<?php
/**
 * admin/_ah-card-30-leads.php — 🔁 "N यात्रु फर्कन बाँकी" card on the agent home (wc1 AE4,
 * 2 Dec 2026). Included by the slot loader in admin/agent-home.php ($viewId, $q in
 * scope). Read-only, own customers only (includes/agentleads.php). Prints nothing
 * while agent_leads_on is 0.
 */
declare(strict_types=1);
if (!defined('SHG_APP') || !isset($viewId) || (int) $viewId <= 0) {
    return;
}
require_once INCLUDE_PATH . '/agentleads.php';
if (!AgentLeads::enabled()) {
    return;
}
$alxN = AgentLeads::count((int) $viewId);
$alxE = static fn($v): string => Security::e((string) $v);
?>
<a class="ah-card" id="ahLeads" href="/admin/agent-leads.php<?= $alxE($q) ?>" style="display:flex;align-items:center;gap:12px;text-decoration:none;color:var(--ink);min-height:64px<?= $alxN > 0 ? ';border-color:var(--orange)' : '' ?>">
  <span style="font-size:28px;line-height:1">🔁</span>
  <b style="flex:1 1 auto;min-width:0;font-size:15px">फर्कने यात्रु · <?= $alxN ?> जना फर्कन बाँकी<small style="display:block;font-size:12px;font-weight:600;color:var(--mut)">Return-trip leads · फोन / WhatsApp / फेरि काट्नुहोस्</small></b>
  <span style="min-width:44px;height:44px;border-radius:22px;display:flex;align-items:center;justify-content:center;font:900 20px/1 system-ui,sans-serif;<?= $alxN > 0 ? 'background:var(--orange);color:#fff' : 'background:var(--head);color:var(--mut)' ?>"><?= $alxN ?></span>
</a>
