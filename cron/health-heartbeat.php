<?php
/**
 * cron/health-heartbeat.php — notice when a scheduled job stops running.
 *
 * Recommended: hourly.
 *   crontab:   5 * * * * /usr/bin/php /var/www/shreehariglobal.in/public_html/cron/health-heartbeat.php
 *   or by URL: https://www.shreehariglobal.in/cron/health-heartbeat.php?token=CRON_TOKEN
 *
 * Why this exists: every other monitor in this system watches something that
 * FAILS. Nothing watched for something that simply STOPS. A crontab edited on
 * the VPS, a PHP fatal after a deploy, a full disk — the job vanishes, and the
 * only symptom is an absence: unpaid holds never released, the nightly brain
 * never thought, the backup never ran. Absences do not appear in logs.
 *
 * So: cron_done() stamps cron_runs on every run, and this job turns "no stamp
 * for longer than this job's interval allows" into an incident with a name.
 *
 * OBSERVE ONLY. It never runs another job, never repairs anything, never
 * sends. It writes incidents; a human (or the delivery sentinel) acts.
 *
 * THE ALERT CHANNEL IS NOT THE SUBSYSTEM UNDER TEST. When WhatsApp is the
 * thing that is broken, an alert sent over WhatsApp is not an alert. This job
 * only writes to health_incidents, which the owner's screen reads directly —
 * no outbound channel is involved in reporting that an outbound channel died.
 */
declare(strict_types=1);
require __DIR__ . '/_cron.php';
require_once INCLUDE_PATH . '/health.php';

/**
 * How often each job is expected to run, in minutes, and how much lateness is
 * normal before we call it late.
 *
 * `grace` is generous on purpose: a five-minute job that runs at 5m01s on a
 * busy box is not an incident, and an incident that cries wolf is one the
 * owner learns to scroll past. Only real silence — several missed cycles —
 * raises anything.
 *
 * A job NOT in this list is still heartbeat-recorded; it just is not policed,
 * because we have no expectation to compare against.
 *
 * @var array<string, array{every:int, grace:int, severity:string, what:string}>
 */
const EXPECTED = [
    'road-line.php'       => ['every' => 1440, 'grace' => 480,  'severity' => Health::INFO,
                              'what'  => 'The road lines of the routes are not being checked at night - a moved stop pin can leave ETAs on straight lines (map3).'],
    'expire.php'          => ['every' => 5,    'grace' => 25,   'severity' => Health::CRITICAL,
                              'what'  => 'Unpaid seat holds are not being released — seats stay stuck as "pending" and the bus looks full when it is not.'],
    'whatsapp-retry.php'  => ['every' => 15,   'grace' => 60,   'severity' => Health::WARN,
                              'what'  => 'Tickets whose WhatsApp failed are no longer being retried — the backlog will not drain by itself.'],
    'wa-fail-alert.php'   => ['every' => 5,    'grace' => 30,   'severity' => Health::WARN,
                              'what'  => 'The office is no longer told when a passenger\'s WhatsApp fails — failed tickets will go unnoticed until someone opens Tickets to hand over.'],
    'alerts.php'          => ['every' => 30,   'grace' => 90,   'severity' => Health::WARN,
                              'what'  => 'Capacity and low-seat alerts have stopped.'],
    'reminders.php'       => ['every' => 10,   'grace' => 50,   'severity' => Health::WARN,
                              'what'  => 'Departure reminders are no longer going out to passengers.'],
    'lifecycle.php'       => ['every' => 5,    'grace' => 25,   'severity' => Health::WARN,
                              'what'  => 'The trip lifecycle is not advancing — departed/arrived states, and the per-passenger trip messages that follow them, are frozen.'],
    'daily-schedule.php'  => ['every' => 1440, 'grace' => 480,  'severity' => Health::CRITICAL,
                              'what'  => 'The daily bus is not being created — future dates will have no schedule to sell.'],
    'brain-nightly.php'   => ['every' => 1440, 'grace' => 480,  'severity' => Health::INFO,
                              'what'  => 'The night brain has not run — the ready queue and predictions are stale. Selling is unaffected.'],
    'brain-digest.php'    => ['every' => 1440, 'grace' => 480,  'severity' => Health::INFO,
                              'what'  => 'The 06:00 morning brief has not been produced.'],
    'daily-summary.php'   => ['every' => 1440, 'grace' => 480,  'severity' => Health::INFO,
                              'what'  => 'The daily revenue/agent summary has not been produced.'],
    'backup.php'          => ['every' => 1440, 'grace' => 360,  'severity' => Health::CRITICAL,
                              'what'  => 'No database backup has been taken. A disk failure right now loses every booking since the last good backup.'],
    'backup-offsite.php'  => ['every' => 1440, 'grace' => 480,  'severity' => Health::CRITICAL,
                              'what'  => 'The nightly backup is no longer being sent off this server. If the server is lost, every booking since the last emailed backup is lost with it.'],
    /* pro1 (24 Dec 2026): these ring the office phones and call lists - nobody was told when they stopped */
    'alert-ring.php'      => ['every' => 1,    'grace' => 20,   'severity' => Health::CRITICAL,
                              'what'  => 'Office phones no longer ring for new bookings, cancel requests and SOS.'],
    'pickup-calls.php'    => ['every' => 5,    'grace' => 40,   'severity' => Health::WARN,
                              'what'  => 'The list of passengers to call before the bus is no longer made.'],
    'eta-alerts.php'      => ['every' => 3,    'grace' => 30,   'severity' => Health::WARN,
                              'what'  => 'The "bus is near your stop" check has stopped - waiting passengers are no longer told when the coach is close. Selling is unaffected.'],
    'data-audit.php'      => ['every' => 1440, 'grace' => 480,  'severity' => Health::WARN,
                              'what'  => 'The night data audit has not run — a double-sold bed, a ticket without a seat or an unreversed commission would go unnoticed. Selling is unaffected.'],
    /* WEEKLY on this box (crontab: Sunday 03:00), not daily. Checked against
       the live crontab rather than assumed — a daily expectation here would
       have raised a false "rotate.php has not run for 6 days" card on six
       days out of every seven, and a monitor that cries wolf is a monitor the
       owner learns to scroll past. */
    'rotate.php'          => ['every' => 10080, 'grace' => 1440, 'severity' => Health::WARN,
                              'what'  => 'Logs and old automation rows are not being pruned — the disk will fill.'],
];

$beats = [];
foreach (Health::heartbeats() as $row) {
    $beats[(string) $row['job']] = $row;
}

$late    = 0;
$healthy = 0;
$never   = 0;

foreach (EXPECTED as $job => $spec) {
    $key = 'cron.overdue.' . $job;
    $row = $beats[$job] ?? null;

    if ($row === null) {
        /* No row at all. Either the job has never run since the heartbeat
           shipped, or it is not scheduled on this box. Both are worth ONE
           quiet card rather than a critical alarm: on the day this deploys,
           every job is legitimately unstamped until its next cycle. */
        $never++;
        Health::open(
            'cron_missing',
            $key,
            Health::INFO,
            'No heartbeat yet from ' . $job,
            $spec['what'] . ' This job has not reported since heartbeats were switched on. '
                . 'If it is scheduled, this clears by itself after its next run.',
            'Check the crontab on the VPS: crontab -l | grep ' . $job,
        );
        continue;
    }

    $ageMin = $row['age_min'];
    if ($ageMin === null) {
        continue;
    }

    $limit = $spec['every'] + $spec['grace'];

    if ($ageMin > $limit) {
        $late++;
        $hours = $ageMin >= 120 ? round($ageMin / 60, 1) . ' hours' : $ageMin . ' minutes';
        Health::open(
            'cron_overdue',
            $key,
            $spec['severity'],
            $job . ' has not run for ' . $hours,
            $spec['what'] . ' Expected every ' . $spec['every'] . ' minutes; last run was '
                . $hours . ' ago (' . (string) $row['last_run_at'] . ').',
            "1. On the VPS run: crontab -l | grep {$job}\n"
                . "2. If the line is missing, restore it from /root/crontab-*.bak\n"
                . "3. If the line is there, run the job by hand and read the error:\n"
                . "   /usr/bin/php /var/www/shreehariglobal.in/public_html/cron/{$job}\n"
                . "4. Check the disk is not full: df -h",
        );
    } else {
        $healthy++;
        Health::resolve($key);
    }

    /* A job that RUNS but keeps reporting failure is a different fault from a
       job that stopped, and needs its own card — otherwise a nightly brain
       that throws every night looks perfectly healthy from out here. */
    $failKey = 'cron.failing.' . $job;
    if ((int) ($row['fail_streak'] ?? 0) >= 3) {
        Health::open(
            'cron_failing',
            $failKey,
            $spec['severity'],
            $job . ' has failed ' . (int) $row['fail_streak'] . ' runs in a row',
            $spec['what'] . ' The job is running on schedule but reporting failure every time.',
            "Run it by hand and read the output:\n"
                . "   /usr/bin/php /var/www/shreehariglobal.in/public_html/cron/{$job}\n"
                . 'Then check logs/<today>.log for the "cron ' . $job . '" lines.',
        );
    } else {
        Health::resolve($failKey);
    }
}

/* SHARI NAV's own routing engine (docker shg-valhalla-full on :8003). On
   17 Oct 2026 a disk clean-up removed the container and nobody noticed for
   3 days. Since 30 Nov 2026 (Map Wave 0) no public server stands in for it,
   so routes, speed limits, heights and road lines stop until it is back.
   Observe only. Checked once the engine is configured (nav_valhalla_url or
   the older nav_engine_url row). */
require_once INCLUDE_PATH . '/navengine.php';

/* pro1 (24 Dec 2026): the nightly job reports "skipped" as a normal run while the off-server copy is switched off, so this
   page called it healthy. One quiet card until a copy really leaves the server. Observe only. */
if (Settings::getBool('backup_offsite_on', false) || Settings::getBool('gdrive_auto', false)) {
    Health::resolve('backup.no_offsite');
} else {
    Health::open('backup_no_offsite', 'backup.no_offsite', Health::WARN, 'No backup copy leaves this server',
        'The database is backed up every night, but only on this same server. If the server is lost, the backups are lost with it.',
        'Admin -> Backups: switch on the off-site copy (e-mail or Google Drive).');
}
$navUrl = (Settings::getString('nav_valhalla_url', '') !== '' || Settings::getString('nav_engine_url', '') !== '') ? NavEngine::base() : '';
if ($navUrl !== '') {
    [$navHttp] = NavEngine::call($navUrl, '/status', null, 5);
    if ($navHttp === 200) {
        Health::resolve('nav.engine.down');
    } else {
        Health::open(
            'nav_engine_down',
            'nav.engine.down',
            Health::WARN,
            'SHARI NAV routing engine is not answering',
            'Our own route engine (' . $navUrl . ') answered HTTP ' . $navHttp . '. Navigator routes, speed limits, heights, '
                . 'road lines and the Nepali road guide wait until it is back (no public server stands in). Selling is unaffected.',
            "1. On the VPS: docker ps -a | grep shg-valhalla-full\n"
                . "2. Stopped: docker start shg-valhalla-full (it restarts by itself after a reboot)\n"
                . "3. Missing: rebuild it, see /srv/shg-nav/bin/02-build.sh valhalla (2-4 hours, run with the watchdog)",
        );
    }
}

/* 2 Dec 2026 (av1 item i): are both doors answering? One GET each (10 s,
   no redirects followed - a 3xx is an answer): the customer home page and the
   staff door's login page. Off the live box both URLs are APP_URL, so a dev
   run never calls the internet. Observe only: an incident card, nothing sent.
   The result rides in this job's own cron_runs row, which admin/health.php
   reads back for the "Two doors" card. Switch: setting door_check_on (default OFF - av1 rule: a new feature starts off). */
require_once INCLUDE_PATH . '/opshub.php';
$doors = [];
if (Settings::getBool('door_check_on', false)) {
    $prevDoors = [];
    foreach (OpsHub::doorStatus(array_values($beats)) as $d) {
        $prevDoors[$d['door']] = $d['ok'];
    }
    $doorNames = ['in' => 'customer site (.in)', 'network' => 'staff site (.network)'];
    foreach (OpsHub::checkDoors() as $door => $r) {
        $doors[$door] = $r;
        $key = 'door.down.' . $door;
        if ($r['ok']) {
            Health::resolve($key);
            continue;
        }
        $again = ($prevDoors[$door] ?? null) === false;   // down on the last check too
        $name  = $doorNames[$door] ?? $door;
        Health::open(
            'door_down',
            $key,
            $again ? Health::CRITICAL : Health::WARN,
            'The ' . $name . ' is not answering',
            $r['url'] . ' answered ' . ($r['status'] > 0 ? 'HTTP ' . $r['status'] : 'nothing (' . ($r['error'] !== '' ? $r['error'] : 'no connection') . ')')
                . ' after ' . $r['ms'] . ' ms.' . ($again ? ' It was also down on the check before this one.' : ' One more failed check makes this critical.'),
            "1. Open the address in a phone browser.\n"
                . "2. On the VPS: systemctl status nginx php8.3-fpm\n"
                . "3. Check the disk is not full: df -h\n"
                . "4. Check the certificate: curl -sI " . $r['url'],
        );
    }
} else {
    // switched off: an incident left open by an earlier failed check must not stay open for ever
    Health::resolve('door.down.in');
    Health::resolve('door.down.network');
}

cron_done([
    'checked' => count(EXPECTED),
    'healthy' => $healthy,
    'late'    => $late,
    'never'   => $never,
    'doors'   => OpsHub::doorsForBeat($doors),
]);
