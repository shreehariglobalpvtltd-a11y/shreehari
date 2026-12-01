<?php
/**
 * cron/promo-push.php — offer push to phones that opted in (wc1 MK6, 2 Dec 2026).
 *
 * Every 10 minutes. Sends nothing unless promo_push_on; inside the window
 * promo_push_from..promo_push_to (10-19 IST) and after the WhatsApp autopilot
 * has planned (mk_auto_hour + 1). includes/promopush.php has the rules
 * (opt-in only, one promo per person per day via MkTouch, gap days, daily cap).
 *
 *   crontab (www-data):
 *     0-59/10 * * * * /usr/bin/php /var/www/shreehariglobal.in/public_html/cron/promo-push.php
 *
 *   php cron/promo-push.php --dry   counts only, sends nothing
 */
declare(strict_types=1);
require __DIR__ . '/_cron.php';
require_once INCLUDE_PATH . '/promopush.php';

$dry = PHP_SAPI === 'cli' && in_array('--dry', (array) ($argv ?? []), true);
if (!$dry && !PromoPush::on()) {
    cron_done(['skipped' => 'promo_push_on is off']);
    return;
}
$r = PromoPush::run($dry);
cron_done($r + ($dry ? ['dry' => 1] : []), !isset($r['error']));
