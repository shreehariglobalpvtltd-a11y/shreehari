<?php
/**
 * cron/rotate.php — prune old log files and stale rate-limit rows.
 * Recommended: daily.
 */
declare(strict_types=1);
require __DIR__ . '/_cron.php';

$logsRemoved = Logger::rotate(Settings::getInt('log_keep_days', 60));

// Rate-limit counters older than a day are dead weight.
$rlPurged = Database::query(
    'DELETE FROM rate_limits
      WHERE window_start < DATE_SUB(NOW(), INTERVAL 1 DAY)
        AND (blocked_until IS NULL OR blocked_until < NOW())'
)->rowCount();

// Verified/used OTP codes and anything expired can go too.
$otpPurged = Database::query(
    'DELETE FROM otp_codes WHERE expires_at < DATE_SUB(NOW(), INTERVAL 1 DAY)'
)->rowCount();

// Sign-in history past its retention window (Settings -> login_history_days,
// default 180). Kept far longer than the other rows here on purpose: this is
// the security record, and it is the one thing you want still to exist when
// somebody finally asks how an account was accessed.
$loginsPurged = LoginLog::prune();

// Automation journal + exactly-once claims (Settings -> automation_log_days,
// default 30). Most claim keys are date/schedule-scoped and safe to prune, but
// 'pending-alert:<booking_id>' is booking-scoped and its "one reminder ever"
// only holds while the row survives: a proof-uploaded booking left unreviewed
// has expires_at NULL, so it never auto-expires and can outlive the window
// while still matching the pending sweep. Keep such a claim until its booking
// is no longer 'pending' — after that the alert can never fire again, so the
// row is safe to drop at any age. Table may not be migrated yet — degrade
// quietly like the rest of this file's best-effort work.
$autoPurged = 0;
try {
    $autoPurged = Database::query(
        "DELETE al FROM automation_log al
          WHERE al.created_at < DATE_SUB(NOW(), INTERVAL " . max(7, Settings::getInt('automation_log_days', 30)) . " DAY)
            AND (
                 al.dedupe_key IS NULL
                 OR al.dedupe_key NOT LIKE 'pending-alert:%'
                 OR NOT EXISTS (
                       SELECT 1 FROM bookings b
                        WHERE b.id = CAST(SUBSTRING(al.dedupe_key, 15) AS UNSIGNED)
                          AND b.status = 'pending'
                    )
            )"
    )->rowCount();
} catch (Throwable $e) {
    // automation_log missing — nothing to prune.
}

// Product beacon rows (Settings -> events_retention_days, default 90). This
// is the promise api/events.php makes in its own header, kept here where the
// pruning actually happens: the beacon collects redacted behaviour, and it
// forgets it on a schedule. A retention window that only exists in a comment
// is not a retention window.
$eventsPurged = 0;
try {
    $eventsPurged = Database::query(
        'DELETE FROM app_events WHERE created_at < DATE_SUB(NOW(), INTERVAL '
            . max(7, min(730, Settings::getInt('events_retention_days', 90))) . ' DAY)'
    )->rowCount();
} catch (Throwable $e) {
    // app_events missing — nothing to prune.
}

// Health incidents that were resolved a while ago. The open ones are never
// touched: an incident stays until the fault stops, however long that takes.
$incidentsPurged = 0;
try {
    $incidentsPurged = Database::query(
        "DELETE FROM health_incidents
          WHERE status = 'resolved'
            AND resolved_at < DATE_SUB(NOW(), INTERVAL "
            . max(7, min(365, Settings::getInt('incident_retention_days', 60))) . ' DAY)'
    )->rowCount();
} catch (Throwable $e) {
    // health_incidents missing — nothing to prune.
}

// Inbound WhatsApp attachments kept as handoff evidence (Settings ->
// wa_ops_media_keep_days, default 30). A file a support request still points
// at is never touched. Module or table missing — nothing to prune.
$mediaPurged = 0;
try {
    require_once INCLUDE_PATH . '/wamedia.php';
    $mediaPurged = WaMedia::sweep(Settings::getInt('wa_ops_media_keep_days', 30));
} catch (Throwable $e) {
    // best effort, like the rest of this file
}

// Chart PNGs the assistant drew for WhatsApp (Settings -> ai_chart_keep_days,
// default 3). A report picture is a moment's answer, not a record; the
// figures live in the register and can be drawn again on request.
$chartsPurged = 0;
try {
    require_once INCLUDE_PATH . '/aichart.php';
    $chartsPurged = AiChart::sweep(max(1, min(30, Settings::getInt('ai_chart_keep_days', 3))));
} catch (Throwable $e) {
    // nothing drawn yet — nothing to sweep
}

// 29 Oct 2026 - the master brief's data retention (section 10), OFF until
// the office sets data_retention_on: the assistant's tool log after
// ai_log_keep_days (default 90; rename / fix rows stay - the per-ticket caps
// count them), and WhatsApp message rows (outbound log + group log) after
// wa_log_keep_days (default 365). Bookings are never touched here.
$retention = ['on' => false];
if (Settings::getBool('data_retention_on', false)) {
    $retention = ['on' => true, 'aiCalls' => 0, 'waLogs' => 0, 'waGroup' => 0];
    $aiDays = max(30, min(730, Settings::getInt('ai_log_keep_days', 90)));
    $waDays = max(90, min(1825, Settings::getInt('wa_log_keep_days', 365)));
    try {
        $retention['aiCalls'] = Database::run(
            "DELETE FROM ai_agent_calls WHERE created_at < DATE_SUB(NOW(), INTERVAL {$aiDays} DAY)
                AND tool NOT IN ('rename_passenger', 'fix_ticket') LIMIT 20000"
        );
    } catch (Throwable $e) {
        // no tool log yet
    }
    try {
        $retention['waLogs'] = Database::run(
            "DELETE FROM message_logs WHERE channel = 'whatsapp' AND created_at < DATE_SUB(NOW(), INTERVAL {$waDays} DAY) LIMIT 20000"
        );
    } catch (Throwable $e) {
    }
    try {
        $retention['waGroup'] = Database::run(
            "DELETE FROM wa_group_log WHERE created_at < DATE_SUB(NOW(), INTERVAL {$waDays} DAY) LIMIT 20000"
        );
    } catch (Throwable $e) {
        // no group has written yet
    }
}

// 15 Nov 2026 - GPS history (includes/gpsretention.php): trip_locations
// rows, and finished live_trips that ended, older than gps_history_days.
// 0 = keep for ever (the default, OFF). A running or paused trip is never
// touched. Batches of 5000 through the (trip_id, recorded_at) index. The
// counts (points, trips) are logged with the job's result by cron_done().
$gpsRetention = ['on' => false];
try {
    require_once INCLUDE_PATH . '/gpsretention.php';
    $gpsRetention = GpsRetention::prune();
} catch (Throwable $e) {
    $gpsRetention = ['on' => true, 'error' => $e->getMessage()];
}
// 30 Nov 2026 (Map Wave 0, #99): where tickets were booked (booked_geo_keep_days,
// 0 = keep), and the old GPS forward key once its grace after a rotation ran out.
$bookedGeo = ['on' => false];
try {
    $bookedGeo = GpsRetention::pruneBookedGeo();
} catch (Throwable $e) {
    $bookedGeo = ['on' => true, 'error' => $e->getMessage()];
}
$fwdGraceCleared = false;
try {
    require_once INCLUDE_PATH . '/gpstrackers.php';
    $fwdGraceCleared = GpsTrackers::expireForwardGrace();
} catch (Throwable $e) {
    // no tracker tables on this database
}

// crew1 (owner 30 Nov): field agents' live location (includes/stafflocation.php). An agent with
// no fix for agent_loc_auto_off_h hours (12) goes Off duty and their last place is emptied; the
// on-duty trail older than agent_loc_keep_days (7, at least 1) is erased. Only counts are logged.
$agentLocation = ['on' => false];
try {
    require_once INCLUDE_PATH . '/stafflocation.php';
    $agentLocation = StaffLocation::prune();
} catch (Throwable $e) {
    $agentLocation = ['on' => true, 'error' => $e->getMessage()];
}

// av1 (2 Dec 2026): API v2 Idempotency-Key answers older than 48 h, burnt account picks.
$apiIdemPurged = 0;
try {
    require_once INCLUDE_PATH . '/apiv2.php';
    $apiIdemPurged = ApiV2::pruneIdempotency(48);
    Database::run("DELETE FROM kv_store WHERE kscope = 'v2_pick' AND updated_at < :t", ['t' => date('Y-m-d H:i:s', time() - 3600)]);
} catch (Throwable $e) {
    // tables not there yet
}

cron_done([
    'apiIdemPurged'    => $apiIdemPurged,
    'retention'        => $retention,
    'gpsRetention'     => $gpsRetention,
    'bookedGeo'        => $bookedGeo,
    'fwdGraceCleared'  => $fwdGraceCleared,
    'agentLocation'    => $agentLocation,
    'logFilesRemoved'  => $logsRemoved,
    'waMediaPurged'    => $mediaPurged,
    'chartsPurged'     => $chartsPurged,
    'rateLimitsPurged' => $rlPurged,
    'otpPurged'        => $otpPurged,
    'loginHistoryPurged' => $loginsPurged,
    'automationPurged' => $autoPurged,
    'eventsPurged'     => $eventsPurged,
    'incidentsPurged'  => $incidentsPurged,
]);
