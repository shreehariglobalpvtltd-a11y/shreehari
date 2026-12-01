<?php
/**
 * cron/pos-sweep.php — mark stale POS terminals offline, expire licences.
 *
 * Run every 1-2 minutes:
 *   * * * * * /usr/bin/php /var/www/shreehariglobal.in/public_html/cron/pos-sweep.php
 */

require __DIR__ . '/_cron.php';
require_once INCLUDE_PATH . '/pos.php';

if (!Pos::enabled()) {
    cron_done(['skipped' => 'pos_enabled=0']);
    return;
}

$offline = Pos::sweepOffline();
$expired = Pos::expireLicences();

cron_done(['swept_offline' => $offline, 'expired_licences' => $expired]);
