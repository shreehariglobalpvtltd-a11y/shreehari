<?php
/**
 * cron/pickup-calls.php - "३० मिनेट अगाडि यात्रुलाई फोन" (journey1, owner 30 Nov 2026, #56a).
 * includes/pickupcalls.php has the rules. CLI only.
 *
 * Every 3 minutes: for each bus about pickup_call_minutes from a pickup town (live GPS of that coach
 * when fresh, else the timetable + its delay - always labelled), make the call list for the agent /
 * desk / office, ring them (AlertBus 'pickup_call', LOUD) and, on the timetable basis, push the
 * passenger "about N min, by the timetable". Closes lists that are answered or whose stop is passed.
 * ops2 (owner 30 Nov): an agent's / desk's list with no mark for pickup_call_escalate_min (10) minutes,
 * the bus not yet at the stop, rings the office once ('pickup_call_office', escalated).
 * Then sends the rings that are due at once (AlertBus::deliver - claim-based, safe next to
 * cron/alert-ring.php), so a ring does not wait for the next minute.
 *
 *   crontab (every 3 minutes; minute field = star-slash-3, not written literally here because that
 *   pair of characters would close this comment):
 *     php /var/www/shreehariglobal.in/public_html/cron/pickup-calls.php
 *
 * Switch: settings.pickup_call_on. Tables: database/upgrade-2026-11-30-journey1-pickup-calls.sql.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}
require __DIR__ . '/_cron.php';
require_once INCLUDE_PATH . '/pickupcalls.php';

Settings::flush();
try {
    $out = PickupCalls::run();
    if ((int) ($out['rang'] ?? 0) + (int) ($out['escalated'] ?? 0) > 0 && AlertBus::on()) {   // ops2: an escalation rings at once too
        $out['deliver'] = AlertBus::deliver(40);
    }
    cron_done($out);
} catch (Throwable $e) {
    Logger::exception($e);
    cron_done(['error' => mb_substr($e->getMessage(), 0, 200)], false);
}
