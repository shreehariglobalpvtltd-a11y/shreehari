<?php
/**
 * cron/agent-payout-tell.php — tell the agent when the office decided a payout request
 * (wc1 AE3, 2 Dec 2026).
 *
 * Every 15 minutes: each request the office marked paid / declined since the
 * last run gets ONE line in the agent's payout chat thread ("✅ ₹X भुक्तानी भयो ·
 * Paid" / "❌ अस्वीकृत: <reason>"), so the agent stops phoning to ask. A message
 * only: it never pays, never decides, never writes agent_ledger and never sends
 * WhatsApp (no template cost). Rules in AgentEarnings::tellDecided(); at most 50
 * a run, exactly once each (EventBus::claim). Switch agent_payout_tell_on (default 0).
 *
 *   crontab (www-data, so the day's log stays writable):
 *     7-59/15 * * * * /usr/bin/php /var/www/shreehariglobal.in/public_html/cron/agent-payout-tell.php
 */
declare(strict_types=1);
require __DIR__ . '/_cron.php';
require_once INCLUDE_PATH . '/agentearnings.php';

try {
    cron_done(AgentEarnings::tellDecided(50));
} catch (Throwable $e) {
    Logger::error('cron agent-payout-tell failed', ['err' => $e->getMessage()]);
    cron_done(['error' => mb_substr($e->getMessage(), 0, 200)], false);
}
