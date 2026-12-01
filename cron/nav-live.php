<?php
/**
 * cron/nav-live.php - SHARI NAV live (Phase 2, 22 Oct 2026). Every minute:
 *
 *   * the S Hari coaches on the road are pushed on channel "bus" every
 *     5 s - only while some phone listens (the hub writes its listener
 *     counts to /run/shg-live/stats.json)
 *   * at minute 17 of every hour: shared trips and expired road reports
 *     older than 24 h are deleted (NavLive::purge)
 *
 * crontab (root):  * * * * * /usr/bin/php …/cron/nav-live.php >> …/logs/nav-live.log 2>&1
 */
declare(strict_types=1);
require __DIR__ . '/_cron.php';
require_once INCLUDE_PATH . '/navlive.php';

$lock = fopen(sys_get_temp_dir() . '/shg-navlive-cron.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    cron_done(['skipped' => 'previous run still going']);
    return;
}

$out = ['pushed' => 0];
if ((int) date('i') === 17) {
    $out['purged'] = NavLive::purge();
    // 30 Nov 2026 (Map Wave 0, #99): trips past their duty window end (driver_duty_max_h; 0 = never)
    try {
        require_once INCLUDE_PATH . '/livetrips.php';
        $out['offDuty'] = LiveTrips::closeOffDuty();
    } catch (Throwable $e) {
        $out['offDuty'] = 'error';
    }
}
/* map_public_feed_on = 0 (kill switch): one empty answer a minute replaces the hub's replay copy,
   and nothing else is pushed. */
$feedOn = NavLive::publicFeedOn();
if (!$feedOn) {
    NavLive::publish('bus', NavLive::buses());
    $out['feedOff'] = true;
}
$t0 = time();
/* map2 (1 Dec 2026): the loop also runs with the public feed off - the passengers' own track maps (trk:<hash>,
   NavLive::trackSweep) do not depend on the public bus feed; nothing is done for a departure nobody watches. */
for ($i = 0; $i < 12; $i++) {
    $st = json_decode((string) @file_get_contents('/run/shg-live/stats.json'), true);
    $fresh = is_array($st) && time() - (int) ($st['t'] ?? 0) < 30;
    if ($feedOn && $fresh && (int) ($st['subs']['bus'] ?? 0) > 0) {
        @unlink(sys_get_temp_dir() . '/shg-navlive-bus-v3.json');      /* a fresh snapshot, not the 12 s cache */
        NavLive::publish('bus', NavLive::buses());
        $out['pushed']++;
    }
    if ($fresh && (int) ($st['subs']['trk'] ?? 0) > 0) {
        $out['trk'] = ($out['trk'] ?? 0) + NavLive::trackSweep();
    }
    $next = $t0 + ($i + 1) * 5;
    if ($i < 11 && $next > time()) {
        sleep($next - time());
    }
}
flock($lock, LOCK_UN);
cron_done($out);
