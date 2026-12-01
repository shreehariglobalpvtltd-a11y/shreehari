<?php
/**
 * cron/campaigns.php — the campaign worker (5 Oct 2026).
 *
 * Every minute: starts scheduled campaigns whose time has come, sends the
 * next rate_per_min messages of each running automatic campaign (WhatsApp
 * template / SMS) outside quiet hours and under the daily cap, and reads
 * delivered / read back from AiSensy. includes/campaigns.php has the rules.
 *
 *   crontab (www-data):
 *     * * * * * /usr/bin/php /var/www/shreehariglobal.in/public_html/cron/campaigns.php
 */
declare(strict_types=1);
require __DIR__ . '/_cron.php';
require_once INCLUDE_PATH . '/campaigns.php';

if (!Campaigns::ready()) {
    cron_done(['skipped' => 'campaign tables not installed']);
    return;
}
/* 6 Oct 2026: the AI autopilot plans + queues the day's marketing once a day
   (includes/mkautopilot.php), and the assistant drafts articles for the
   questions customers asked that it could not answer (includes/ailearn.php).
   Both before the worker, so a campaign queued now starts sending this minute. */
$auto = [];
try {
    require_once INCLUDE_PATH . '/mkautopilot.php';
    $auto = MkAutopilot::tick();
} catch (Throwable $e) {
    Logger::exception($e, 'marketing');
    $auto = ['autopilot' => 'error'];
}
try {
    require_once INCLUDE_PATH . '/ailearn.php';
    $auto += AiLearn::tick();
} catch (Throwable $e) {
    Logger::exception($e, 'ai');
}
/* 1 Dec 2026 (waai1): the WhatsApp AI agent's own small jobs, each in its own try and each OFF by
   default - the "payment due" line half way through an unpaid hold (wa_pay_nudge_on, free window only)
   and the nightly purge of old customer notes (wa_memory_on). */
try {
    require_once INCLUDE_PATH . '/wapaynudge.php';
    $nudge = WaPayNudge::tick();
    if ($nudge['sent'] > 0 || $nudge['skipped'] > 0) {
        $auto['pay_nudge'] = $nudge;
    }
} catch (Throwable $e) {
    Logger::exception($e, 'whatsapp');
}
if ((int) date('i') === 17 && (int) date('G') === 3) {
    try {
        require_once INCLUDE_PATH . '/wamemory.php';
        $auto['memory_purged'] = WaMemory::purge();
    } catch (Throwable $e) {
        Logger::exception($e, 'whatsapp');
    }
}
$r = Campaigns::work() + $auto;
cron_done($r, !isset($r['error']));
