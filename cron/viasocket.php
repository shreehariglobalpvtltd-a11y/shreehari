<?php
/**
 * cron/viasocket.php — send the app's queued events to the owner's viaSocket flow (vs1, 2 Dec 2026).
 *
 * Recommended: every minute.
 *   * * * * * /usr/bin/php /var/www/shreehariglobal.in/public_html/cron/viasocket.php >> .../logs/viasocket.log 2>&1
 *
 * Quick exit when the bridge is off and nothing waits. Old rows (30 days) are pruned once an hour.
 */
declare(strict_types=1);
require __DIR__ . '/_cron.php';
require_once INCLUDE_PATH . '/viasocket.php';

if (!ViaSocket::ready()) {
    cron_done(['skipped' => 'hook_outbox missing (run upgrade-2026-12-02-vs1-viasocket.sql)']);
    return;
}
$due = (int) Database::scalar(
    "SELECT COUNT(*) FROM hook_outbox WHERE target = :t AND status IN ('pending', 'sending') AND next_at <= NOW()",
    ['t' => ViaSocket::TARGET], 0
);
$pruned = (int) date('i') === 7 ? ViaSocket::prune() : 0;
if ($due === 0) {
    cron_done(['due' => 0, 'on' => ViaSocket::on() ? 1 : 0, 'pruned' => $pruned]);
    return;
}
$r = ViaSocket::flush(60);
cron_done($r + ['due' => $due, 'pruned' => $pruned]);
