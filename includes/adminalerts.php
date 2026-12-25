<?php
/**
 * includes/adminalerts.php — the panel's notification centre and its alert
 * rules (5 Oct 2026, owner's Point 9).
 *
 * The `notifications` table has been written since August (every new booking
 * and cancellation) but nothing ever read it. This class is the reader - the
 * bell in the top bar, admin/notifications.php - and the writer for the money
 * and activity alerts the owner asked for:
 *
 *   cash_holding    an agent holds more ticket cash than ₹X for more than N days
 *   settlement_due  an agent's commission has been unpaid for more than N days
 *   advance_limit   an agent's outstanding advance is above ₹X
 *   low_bookings    yesterday had fewer bookings than N
 *   cancel_spike    today's cancellations are above N % of the day's bookings
 *   agent_inactive  active agents who have sold nothing for N days (or never
 *                   sold, once the account is N days old — 15 Oct 2026)
 *   online_booking  a customer booked on the website with no agent in between
 *
 * 15 Nov 2026 (fleet watch, fleetWatch()): the coach on the road -
 *   driver_sos      a driver's SOS / breakdown still not marked handled N minutes
 *                   after the driver app rang it (TripEvents::alertOffice) - top of the bell
 *   gps_silent      a running trip whose newest GPS fix is older than N minutes
 *   overspeed       3+ fixes above N km/h in the last 15 minutes
 *   route_deviation the newest fix is more than N km from the route's road line
 *
 * Every rule has an on/off switch and its own numbers (settings rows
 * alert_<rule>_on / alert_<rule>_<param>, edited on the notifications page;
 * a rule may name its own setting key per number in RULES[rule][4]).
 * An alert is a READ of the ledger and the bookings - it never changes money.
 * Each one is stored once per agent per week (or per day for the day rules),
 * claimed through EventBus so a cron that runs every 30 minutes cannot repeat it.
 * WhatsApp to the admin is a separate switch (alert_whatsapp_on, off by default).
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class AdminAlerts
{
    /** rule => [label, what it watches, default on, [param => [label, default]]] */
    public const RULES = [
        'cash_holding'   => ['Ticket cash held too long', 'An agent, a counter or the office account holds more ticket cash than the amount, for longer than the days.', true,
                             ['amount' => ['More than ₹', 50000], 'days' => ['for more than (days)', 3]]],
        'settlement_due' => ['Commission unpaid', 'An agent has been owed commission for longer than this.', true,
                             ['days' => ['Unpaid for more than (days)', 15]]],
        'advance_limit'  => ['Advance above the limit', 'An agent\'s outstanding advance / loan is above this amount.', true,
                             ['limit' => ['Outstanding above ₹', 25000]]],
        'low_bookings'   => ['Low bookings', 'Yesterday had fewer bookings than this.', true,
                             ['min' => ['Fewer than (bookings in the day)', 5]]],
        'cancel_spike'   => ['Cancellation spike', 'Today\'s cancellations pass this share of the day\'s bookings.', true,
                             ['pct' => ['More than (%)', 20], 'min' => ['only when the day has at least (bookings)', 5]]],
        'agent_inactive' => ['Agent inactive', 'An active agent has sold nothing for this long — or has never sold since joining that long ago.', true,
                             ['days' => ['No sale for more than (days)', 7]]],
        'online_booking' => ['New online customer 🎉', 'A customer booked on the website by themselves, no agent in between.', true, []],
        /* 29 Oct 2026 (management upgrade 3.4). */
        'not_boarded'    => ['Passengers not boarded', 'This many minutes after a pickup\'s own time (with the delay the office set), confirmed passengers of that pickup are still not marked boarded. Only for a pickup where boarding is being marked (at least one passenger there), so a stop nobody marks stays quiet. One bell a pickup.', true,
                             ['minutes' => ['Minutes after the pickup time', 20]]],
        'trip_late'      => ['Bus running late', 'A departure today has a delay of more than this many minutes. If you also set the second number, its passengers are told on WhatsApp once the delay reaches it (once per 30 minutes of delay; 0 = never, the default).', true,
                             ['minutes' => ['Delay above (minutes)', 30], 'auto' => ['WhatsApp passengers at (minutes, 0 = never)', 0]]],
        'task_due'       => ['Office task due', 'An office task (Office work page) is due today or overdue — one bell a day per task.', true, []],
        'agent_low_target' => ['Agent behind target', 'From the 15th of the month, active agents whose sales are below this share of their monthly target (their own, else the company target) — one list a week.', true,
                             ['pct' => ['Below (% of target)', 50]]],
        'challan_stale'  => ['Challan out of date', 'A trip today or tomorrow gained or lost a ticket after its challan picture was drawn — reprint and resend it to the driver.', true, []],
        /* 15 Nov 2026 (fleet watch). The fifth element names the setting each number lives in. */
        'driver_sos'     => ['Driver SOS / breakdown still open 🆘', 'The driver app rings the bell (and the owner\'s WhatsApp) the moment SOS or breakdown is pressed. This rings it once more, on top of the bell, when nobody has marked it handled after this many minutes.', true,
                             ['min' => ['Still open after (minutes)', 15]]],
        'gps_silent'     => ['Bus GPS silent', 'A running trip (the bus should have left) whose newest GPS position is older than this. The phone may be off, out of signal or the app closed.', true,
                             ['min' => ['Silent for more than (minutes)', 10]], ['min' => 'gps_silent_alert_min']],
        'overspeed'      => ['Over-speed', 'A running coach sent 3 or more positions above this speed, spread over at least a minute, in the last 15 minutes (impossible GPS jumps are ignored).', true,
                             ['kmh' => ['Above (km/h)', 90]], ['kmh' => 'overspeed_kmh']],
        'route_deviation' => ['Bus off its route', 'A running coach\'s newest position is further than this from the route\'s road line. Routes without a road line are skipped.', true,
                             ['km' => ['More than (km)', 3]], ['km' => 'route_deviation_km']],
        /* 30 Nov 2026 (pg3-21, night cover). Not part of evaluate(): cron/alert-ring.php runs proofWatch()
           every minute. Switch alert_proof_waiting_on, number alert_proof_waiting_min. */
        'proof_waiting'  => ['Payment proof waiting (night cover) 💳', 'A customer sent a payment proof (UTR / screenshot) and nobody has approved or rejected it for this long: the owner\'s phone rings (Ring on this phone) with the PNR\'s last 4 characters and the amount. Again every 30 minutes, at most 3 times a night per proof. It never approves, rejects or cancels anything.', true,
                             ['min' => ['Waiting more than (minutes)', 10]]],
        /* 1 Dec 2026 (map1 #47, no-GPS escalation). Not part of evaluate(): cron/alert-ring.php runs
           gpsSilentWatch() every minute. Switch alert_gps_escalate_on, numbers alert_gps_escalate_min / _max. */
        'gps_escalate'   => ['Bus GPS still silent — ring the owner 📡', 'A "Bus GPS silent" bell nobody has opened for this long, while that bus is still on a running trip and still sends no position: the owner\'s phone rings (Ring on this phone) with the bus and the route. Again every 30 minutes, at most 3 times per silence, and never more than the second number in one night for all buses together. Opening the bell, tapping Seen or the GPS coming back stops it. Quiet hours are kept. It never changes a trip.', true,
                             ['min' => ['Bell unopened for more than (minutes)', 15], 'max' => ['At most rings a night, all buses', 6]]],
    ];

    /** map1 #47: the gps_silent bell's link carries its trip (…?silent_trip=<live_trips.id>) so the escalation can find it. */
    public const GPS_SILENT_LINK = '/admin/map.php?silent_trip=';

    /** map1 #47: a silent bus rings the owner again after this long … */
    public const GPS_REPEAT_SEC = 1800;

    /** … and at most this many times per silence (one bell). */
    public const GPS_MAX_RINGS = 3;

    /** pg3-21: a waiting proof rings again after this long … */
    public const PROOF_REPEAT_SEC = 1800;

    /** … and at most this many times a night (noon to noon) per proof. */
    public const PROOF_MAX_RINGS = 3;

    /** The driver app's SOS / breakdown / delay rows (includes/tripevents.php, TripEvents::TABLE). Tests point it at a fixture. */
    public static string $eventsTable = 'driver_events';

    /** A press of the same kind on the same trip this soon after another is that emergency again (= TripEvents::ALERT_REPEAT_SEC). */
    private const SOS_REPEAT_SEC = 300;

    /** @var array<string, bool> table => has the incident columns */
    private static array $eventsReady = [];

    /** The setting row behind one number of one rule. */
    private static function paramKey(string $rule, string $p): string
    {
        return (string) (self::RULES[$rule][4][$p] ?? 'alert_' . $rule . '_' . $p);
    }

    /**
     * The saved switches and numbers, defaults filled in.
     *
     * @return array<string, array<string, bool|int>>
     */
    public static function prefs(): array
    {
        $out = [];
        foreach (self::RULES as $rule => [, , $defOn, $params]) {
            $out[$rule] = ['on' => Settings::getBool('alert_' . $rule . '_on', $defOn)];
            foreach ($params as $p => [, $def]) {
                $out[$rule][$p] = max(0, Settings::getInt(self::paramKey($rule, $p), (int) $def));
            }
        }
        return $out;
    }

    /** Save the preferences form (rule => [on, param…]). Returns the number of values changed. */
    public static function savePrefs(array $in, bool $whatsapp): int
    {
        $changed = 0;
        $old     = self::prefs();
        foreach (self::RULES as $rule => [, , , $params]) {
            $on = !empty($in[$rule]['on']);
            if ($on !== $old[$rule]['on']) {
                Settings::set('alert_' . $rule . '_on', $on, 'bool', 'alerts');
                $changed++;
            }
            foreach ($params as $p => [, $def]) {
                $v = max(0, min(100000000, (int) ($in[$rule][$p] ?? $def)));
                if ($v !== $old[$rule][$p]) {
                    Settings::set(self::paramKey($rule, $p), $v, 'int', 'alerts');
                    $changed++;
                }
            }
        }
        if ($whatsapp !== Settings::getBool('alert_whatsapp_on', false)) {
            Settings::set('alert_whatsapp_on', $whatsapp, 'bool', 'alerts');
            $changed++;
        }
        Settings::flush();
        return $changed;
    }

    /**
     * Store one notification for the office. With a $dedupeKey the alert is
     * stored only the first time that key is seen. Returns the new row id, or
     * 0 when it was a repeat (or could not be stored) - never throws.
     */
    public static function push(string $type, string $title, string $body, string $link = '', string $icon = '🔔', ?string $dedupeKey = null): int
    {
        try {
            if ($dedupeKey !== null && $dedupeKey !== '' && !EventBus::claim('alert:' . $dedupeKey, 'admin_alert')) {
                return 0;
            }
            /* Only a link into the panel is kept - an alert is never a way off the site. */
            if (!preg_match('~^/admin/[A-Za-z0-9_.\-/]+(\?[A-Za-z0-9_.\-=&%+]*)?$~', $link)) {
                $link = '';
            }
            $id = Database::insert('notifications', [
                'audience' => 'admin',
                'icon'     => mb_substr($icon, 0, 4),
                'title'    => Security::clean($title, 191),
                'body'     => Security::clean($body, 500),
                'link'     => $link !== '' ? $link : null,
            ]);
            /* 26 Nov 2026 (fx1): the call-style ring. A cancel / date-change request, a driver SOS
               and a late bus are handed to the alert bus, which decides who hears it (role matrix)
               and rings until someone taps Seen. Its own try/catch: the bell row is already stored
               and the id below is what every caller relies on. */
            if ($id > 0) {
                try {
                    if (!class_exists('AlertBus') && is_file(INCLUDE_PATH . '/alertbus.php')) {
                        require_once INCLUDE_PATH . '/alertbus.php';
                    }
                    if (class_exists('AlertBus')) {
                        AlertBus::fromBell($type, $id, $title, $body, $link, $icon);
                    }
                } catch (Throwable $ignored) {
                }
            }
            return $id;
        } catch (Throwable $e) {
            try {
                Logger::warning('AdminAlerts::push failed', ['type' => $type, 'error' => $e->getMessage()]);
            } catch (Throwable $ignored) {
            }
            return 0;
        }
    }

    public static function unreadCount(): int
    {
        try {
            return (int) Database::scalar("SELECT COUNT(*) FROM notifications WHERE audience = 'admin' AND is_read = 0", [], 0);
        } catch (Throwable $e) {
            return 0;
        }
    }

    /** @return list<array<string, mixed>> newest first */
    public static function recent(int $limit = 100, bool $unreadOnly = false): array
    {
        try {
            return Database::fetchAll(
                "SELECT n.id, n.icon, n.title, n.body, n.link, n.is_read, n.created_at, b.pnr
                   FROM notifications n LEFT JOIN bookings b ON b.id = n.booking_id
                  WHERE n.audience = 'admin'" . ($unreadOnly ? ' AND n.is_read = 0' : '') . '
                  ORDER BY n.id DESC LIMIT ' . max(1, min(500, $limit))
            );
        } catch (Throwable $e) {
            return [];
        }
    }

    public static function markRead(int $id): void
    {
        Database::run("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = :i AND audience = 'admin' AND is_read = 0", ['i' => $id]);
    }

    public static function markAllRead(): int
    {
        return Database::run("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE audience = 'admin' AND is_read = 0");
    }

    /** Called right after a self-booked website sale (api/book.php). Never throws. */
    public static function onlineBooking(array $booking): void
    {
        try {
            if (!Settings::getBool('alert_online_booking_on', true)) {
                return;
            }
            $pnr = (string) ($booking['pnr'] ?? '');
            if ($pnr === '') {
                return;
            }
            self::push('online_booking', '🎉 New online customer · ' . $pnr,
                'Booked on the website by the customer — no agent. ' . inr((float) ($booking['total_amount'] ?? $booking['total'] ?? 0)),
                '/admin/booking-view.php?pnr=' . rawurlencode($pnr), '🎉', 'online:' . $pnr);
        } catch (Throwable $e) {
        }
    }

    /**
     * Read the books and say what needs the owner. Returns the alerts found;
     * with $store they are also written to the notification centre (once each).
     *
     * @param  array<string, array<string, mixed>>|null $prefs null = the saved preferences
     * @param  int|null $now  the fleet-watch clock (tests); the day rules keep today's date
     * @return list<array{type: string, key: string, title: string, body: string, link: string, icon: string, new: bool}>
     */
    public static function evaluate(?array $prefs = null, bool $store = true, ?int $now = null): array
    {
        $prefs ??= self::prefs();
        $on    = static fn(string $rule): bool => !empty($prefs[$rule]['on']);
        $num   = static fn(string $rule, string $p): int => (int) ($prefs[$rule][$p] ?? (self::RULES[$rule][3][$p][1] ?? 0));
        $today = todayISO();
        $week  = date('o-\WW');
        /* 15 Nov 2026: the coach on the road. A driver's SOS / breakdown leads
           the list (the WhatsApp digest takes the first eight); the GPS rules
           join at the end. */
        $watch = self::fleetWatch($prefs, $now);
        $found = array_values(array_filter($watch, static fn(array $a): bool => $a['type'] === 'driver_sos'));
        $watch = array_values(array_filter($watch, static fn(array $a): bool => $a['type'] !== 'driver_sos'));
        $add   = static function (string $type, string $key, string $title, string $body, string $link, string $icon) use (&$found): void {
            $found[] = ['type' => $type, 'key' => $key, 'title' => $title, 'body' => $body, 'link' => $link, 'icon' => $icon, 'new' => false];
        };

        /* --- agents: commission owed and ticket cash held, from the ledger --- */
        if ($on('cash_holding') || $on('settlement_due')) {
            require_once INCLUDE_PATH . '/agentsettlement.php';
            foreach (AgentSettlement::pending() as $p) {
                $who = $p['name'] . ($p['code'] !== '' ? ' (' . $p['code'] . ')' : '');
                if ($on('settlement_due') && $p['commission'] > 0.009 && $p['days'] > $num('settlement_due', 'days') && $p['open'] === null) {
                    $add('settlement_due', 'settle:' . $p['id'] . ':' . $week, 'Commission unpaid ' . $p['days'] . ' days · ' . $who,
                        inr($p['commission']) . ' is owed' . ($p['lastPaid'] !== '' ? ', last paid ' . formatDate($p['lastPaid']) : ', never paid yet') . '. Open a settlement.',
                        '/admin/settlements.php?new=' . $p['id'], '⏰');
                }
                if ($on('cash_holding') && $p['cash'] > $num('cash_holding', 'amount') && $p['cashDays'] > $num('cash_holding', 'days')) {
                    $isAgent = $p['role'] === 'agent';
                    $add('cash_holding', 'cash:' . $p['id'] . ':' . $week, 'Holding ' . inr($p['cash']) . ' ticket cash · ' . $who . ($isAgent ? '' : ' [' . $p['role'] . ']'),
                        'No cash handed over for ' . $p['cashDays'] . ' days. ' . ($isAgent ? 'Collect it or net it off in a settlement.' : 'Record the handover so the books show what is really outstanding.'),
                        $isAgent ? '/admin/agent-360.php?agent=' . $p['id'] : '/admin/settlements.php?tab=pending', '💰');
                }
            }
        }

        /* --- advances outstanding --- */
        if ($on('advance_limit')) {
            try {
                foreach (Database::fetchAll(
                    "SELECT l.agent_admin_id AS id, a.full_name, a.username, SUM(l.principal - l.recovered) AS outstanding
                       FROM agent_loans l JOIN admins a ON a.id = l.agent_admin_id
                      WHERE l.status = 'open'
                      GROUP BY l.agent_admin_id, a.full_name, a.username
                     HAVING outstanding > :lim",
                    ['lim' => $num('advance_limit', 'limit')]
                ) as $r) {
                    $add('advance_limit', 'adv:' . (int) $r['id'] . ':' . date('Y-m'), 'Advance ' . inr((float) $r['outstanding']) . ' outstanding · ' . ($r['full_name'] ?: $r['username']),
                        'Above the ' . inr((float) $num('advance_limit', 'limit')) . ' limit. Recover it from the next settlement.',
                        '/admin/agent-360.php?agent=' . (int) $r['id'], '🏦');
                }
            } catch (Throwable $e) {
            }
        }

        /* --- the day's bookings --- */
        try {
            if ($on('low_bookings')) {
                $yday = addDaysISO($today, -1);
                $n    = (int) Database::scalar('SELECT COUNT(*) FROM bookings WHERE created_at >= :a AND created_at < :b', ['a' => $yday, 'b' => $today], 0);
                if ($n < $num('low_bookings', 'min')) {
                    $add('low_bookings', 'low:' . $yday, 'Only ' . $n . ' booking' . ($n === 1 ? '' : 's') . ' on ' . formatDate($yday, 'j M'),
                        'Below the ' . $num('low_bookings', 'min') . ' a day you set. Check the seat fill and remind the agents.',
                        '/admin/analytics.php?range=yesterday', '📉');
                }
            }
            if ($on('cancel_spike')) {
                $n = (int) Database::scalar('SELECT COUNT(*) FROM bookings WHERE created_at >= :a', ['a' => $today], 0);
                $c = (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE status = 'cancelled' AND cancelled_at >= :a", ['a' => $today], 0);
                if ($n >= max(1, $num('cancel_spike', 'min')) && $c * 100 > $num('cancel_spike', 'pct') * $n) {
                    $add('cancel_spike', 'cancel:' . $today, 'Cancellations today: ' . $c . ' against ' . $n . ' bookings (' . (int) round($c * 100 / $n) . '%)',
                        'Above the ' . $num('cancel_spike', 'pct') . '% you set. See who cancelled and why.',
                        '/admin/bookings.php?status=cancelled&from=' . $today . '&to=' . $today, '🚫');
                }
            }
            if ($on('agent_inactive')) {
                /* 15 Oct 2026: LEFT JOIN, so an active agent who has NEVER sold
                   is caught too (the plain JOIN only saw agents with a sale).
                   A brand-new account gets the same grace — it must be older
                   than the inactivity days before it counts. */
                $cut  = addDaysISO($today, -$num('agent_inactive', 'days')) . ' 00:00:00';
                $idle = Database::fetchAll(
                    "SELECT a.id, a.full_name, a.username, MAX(b.created_at) AS last_sale
                       FROM admins a LEFT JOIN bookings b ON b.sold_by_admin_id = a.id
                      WHERE a.role = 'agent' AND a.is_active = 1 AND a.created_at < :cut1
                      GROUP BY a.id, a.full_name, a.username
                     HAVING last_sale IS NULL OR last_sale < :cut2
                      ORDER BY last_sale",
                    ['cut1' => $cut, 'cut2' => $cut]
                );
                if ($idle !== []) {
                    $names = array_map(static fn(array $r): string => (string) ($r['full_name'] ?: $r['username']) . ($r['last_sale'] === null ? ' (never sold)' : ''), array_slice($idle, 0, 6));
                    $add('agent_inactive', 'idle:' . $week, count($idle) . ' agent' . (count($idle) === 1 ? ' has' : 's have') . ' not sold for ' . $num('agent_inactive', 'days') . '+ days',
                        implode(', ', $names) . (count($idle) > 6 ? ' …' : '') . '. A call or an offer may bring them back.',
                        '/admin/agents.php', '😴');
                }
            }
        } catch (Throwable $e) {
            try {
                Logger::warning('AdminAlerts day rules failed', ['error' => $e->getMessage()]);
            } catch (Throwable $ignored) {
            }
        }

        /* --- 29 Oct 2026 (management upgrade 3.5): office tasks due --- */
        if ($on('task_due') && is_file(INCLUDE_PATH . '/officetasks.php')) {
            require_once INCLUDE_PATH . '/officetasks.php';
            foreach (OfficeTasks::due($today) as $t) {
                $late = (string) $t['due_date'] < $today;
                $add('task_due', 'task:' . (int) $t['id'] . ':' . $today, ($late ? 'Overdue task · ' : 'Task due today · ') . ($t['assignee_name'] ?: 'office') . ': ' . $t['title'],
                    ($late ? 'Was due ' . formatDate((string) $t['due_date'], 'j M') . '. ' : '') . ($t['priority'] === 'high' ? 'High priority. ' : '') . 'Mark it done on the Office work page when finished.',
                    '/admin/office-ops.php', '📝');
            }
        }

        /* --- 29 Oct 2026 (management upgrade 4.5): agents behind target --- */
        if ($on('agent_low_target') && (int) date('j') >= 15 && is_file(INCLUDE_PATH . '/agenttargets.php')) {
            require_once INCLUDE_PATH . '/agenttargets.php';
            try {
                $ym  = date('Y-m');
                $pct = max(1, min(100, $num('agent_low_target', 'pct')));
                $behind = [];
                foreach (AgentTargets::salesBoard($ym) as $agentId => $money) {
                    $t = AgentTargets::targetFor((int) $agentId, $ym);
                    if ($t['amount'] > 0 && $money < $t['amount'] * $pct / 100) {
                        $nm = (string) Database::scalar('SELECT COALESCE(NULLIF(full_name, \'\'), username) FROM admins WHERE id = :i', ['i' => (int) $agentId], '#' . $agentId);
                        $behind[] = $nm . ' ' . (int) floor($money * 100 / $t['amount']) . '%';
                    }
                }
                if ($behind !== []) {
                    $add('agent_low_target', 'lowtgt:' . $week, count($behind) . ' agent' . (count($behind) === 1 ? ' is' : 's are') . ' under ' . $pct . '% of the monthly target',
                        implode(', ', array_slice($behind, 0, 8)) . (count($behind) > 8 ? ' …' : '') . '. A call or an offer may help before the month ends.',
                        '/admin/agent-ranking.php', '📉');
                }
            } catch (Throwable $e) {}
        }

        /* --- 29 Oct 2026 (management upgrade 4.5): challan out of date --- */
        if ($on('challan_stale')) {
            try {
                foreach (Database::fetchAll(
                    "SELECT x.schedule_id, x.made, s.travel_date, r.from_city, r.to_city, COALESCE(s.dep_time_override, r.dep_time) AS dep
                       FROM (SELECT c.schedule_id, MAX(c.generated_at) AS made FROM challan_reports c
                              WHERE c.report_date BETWEEN :d0 AND :d1 GROUP BY c.schedule_id) x
                       JOIN schedules s ON s.id = x.schedule_id JOIN routes r ON r.id = s.route_id
                      WHERE s.status <> 'cancelled' AND EXISTS (
                            SELECT 1 FROM booking_legs bl JOIN bookings b ON b.id = bl.booking_id
                             WHERE bl.schedule_id = x.schedule_id
                               AND (b.confirmed_at > x.made OR (b.status = 'cancelled' AND b.cancelled_at > x.made)))",
                    ['d0' => $today, 'd1' => addDaysISO($today, 1)]
                ) as $r) {
                    $add('challan_stale', 'chstale:' . (int) $r['schedule_id'] . ':' . (string) $r['made'], 'Challan out of date · ' . $r['from_city'] . ' → ' . $r['to_city'] . ' ' . substr((string) $r['dep'], 0, 5) . ' · ' . formatDate((string) $r['travel_date'], 'j M'),
                        'A ticket was confirmed or cancelled after the challan was drawn at ' . substr((string) $r['made'], 11, 5) . '. Reprint it and send it to the driver again.',
                        '/admin/chalan.php?sid=' . (int) $r['schedule_id'], '📋');
                }
            } catch (Throwable $e) {}
        }

        /* --- 29 Oct 2026 (management upgrade 3.4): boarding and delays --- */
        try {
            if ($on('not_boarded')) {
                $mins = max(5, $num('not_boarded', 'minutes'));
                require_once INCLUDE_PATH . '/crewboard.php';
                require_once INCLUDE_PATH . '/boarding.php';
                require_once INCLUDE_PATH . '/tripevents.php';
                /* tix2 (25 Dec 2026): per PICKUP. Measured from the bus's departure, Mehsana's people "were missing" while the
                   coach had not reached them, and the overnight pickups were never looked at. */
                $clock = $now ?? time();
                $stops = [];
                foreach (Database::fetchAll(
                    "SELECT s.id, s.travel_date, s.slot, s.route_id, s.delay_minutes, r.from_city, r.to_city, r.dep_time AS route_dep,
                            COALESCE(s.dep_time_override, r.dep_time) AS dep, bl.boarding_stop, bl.boarding_time, bp.full_name, bp.boarded_at"
                    . (CrewBoard::noShowReady() ? ', bp.no_show_at' : ', NULL AS no_show_at') . "
                       FROM schedules s
                       JOIN routes r ON r.id = s.route_id
                       JOIN booking_legs bl ON bl.schedule_id = s.id
                       JOIN bookings b ON b.id = bl.booking_id AND b.status = 'confirmed'
                       JOIN booking_passengers bp ON bp.booking_id = b.id AND bp.leg_id = bl.id
                      WHERE s.status <> 'cancelled' AND s.travel_date BETWEEN :d0 AND :d1
                      ORDER BY s.id, LENGTH(bp.seat_no), bp.seat_no",
                    ['d0' => addDaysISO($today, -1), 'd1' => $today]
                ) as $r) {
                    $label = (string) ($r['boarding_stop'] ?? '');
                    $town  = mb_substr(Boarding::townKey($label), 0, 60);
                    $pick  = Boarding::pickupTs((string) $r['travel_date'], $label, $r['boarding_time'] !== null ? (string) $r['boarding_time'] : null,
                        (string) ($r['dep'] ?? ''), (string) ($r['route_dep'] ?? ''), (int) ($r['slot'] ?? 1), (int) $r['route_id']);
                    if ($pick <= 0) {
                        continue;
                    }
                    $pick += (int) ($r['delay_minutes'] ?? 0) * 60;
                    $key = (int) $r['id'] . ':' . substr(md5($town), 0, 10);
                    $stops[$key] ??= ['trip' => $r, 'name' => TripEvents::stopShort($label), 'ts' => $pick, 'boarded' => 0, 'missing' => []];
                    $stops[$key]['ts'] = min($stops[$key]['ts'], $pick);
                    if ($r['boarded_at'] !== null) {
                        $stops[$key]['boarded']++;
                    } elseif ($r['no_show_at'] === null) {   // pro1: a "did not come" is answered (its own bell)
                        $stops[$key]['missing'][] = (string) $r['full_name'];
                    }
                }
                foreach ($stops as $key => $st) {
                    $miss = count($st['missing']);
                    if ($miss === 0 || $st['boarded'] === 0 || $clock < $st['ts'] + $mins * 60 || $clock > $st['ts'] + 6 * 3600) {
                        continue;
                    }
                    $r = $st['trip'];
                    $add('not_boarded', 'board:' . $key, $miss . ' जना चढेका छैनन् · ' . $miss . ' passenger' . ($miss === 1 ? '' : 's') . ' not boarded · ' . ($st['name'] !== '' ? $st['name'] : $r['from_city']) . ' ' . date('H:i', $st['ts']) . ' · ' . $r['from_city'] . ' → ' . $r['to_city'],
                        implode(', ', array_slice($st['missing'], 0, 6)) . ($miss > 6 ? ' …' : '') . ' — ' . $st['boarded'] . ' boarded. फोन गर्नुहोस् वा चढाउने सूचीमा चिन्ह लगाउनुहोस् · Call them or mark them on the boarding list.',
                        '/admin/manifest.php?sid=' . (int) $r['id'] . '&date=' . $r['travel_date'] . '&view=board', '🧍');
                }
            }
            if ($on('trip_late')) {
                $mins   = max(5, $num('trip_late', 'minutes'));
                $autoAt = max(0, $num('trip_late', 'auto'));
                foreach (Database::fetchAll(
                    "SELECT s.id, s.travel_date, s.status, s.delay_minutes, s.delay_note, r.from_city, r.to_city,
                            COALESCE(s.dep_time_override, r.dep_time) AS dep
                       FROM schedules s JOIN routes r ON r.id = s.route_id
                      WHERE s.travel_date = :d AND s.status = 'scheduled' AND s.delay_minutes > :m",
                    ['d' => $today, 'm' => $mins]
                ) as $r) {
                    $dm = (int) $r['delay_minutes'];
                    // One alert per 30-minute step, so a delay that grows is reported again.
                    $add('trip_late', 'late:' . (int) $r['id'] . ':' . intdiv($dm, 30), 'Running ' . $dm . ' min late · ' . $r['from_city'] . ' → ' . $r['to_city'] . ' ' . substr((string) $r['dep'], 0, 5),
                        ((string) ($r['delay_note'] ?? '') !== '' ? (string) $r['delay_note'] . '. ' : '') . ($autoAt > 0 && $dm >= $autoAt ? 'Passengers are told on WhatsApp automatically.' : 'Tell the passengers from the trips board.'),
                        '/admin/trips.php?date=' . $r['travel_date'], '⏱️');
                    /* Opt-in (the rule's second number, 0 = off): tell the
                       passengers once per 30-minute step of delay, through the
                       same TripNotify::notifyDelay the trips board's button uses.
                       Only from the cron ($store), never from a page view. */
                    if ($store && $autoAt > 0 && $dm >= $autoAt
                        && EventBus::claim('delaynotify:' . (int) $r['id'] . ':' . intdiv($dm, 30), 'delay_auto_notify')) {
                        try {
                            require_once INCLUDE_PATH . '/tripnotify.php';
                            TripNotify::notifyDelay((int) $r['id'], $dm, (string) ($r['delay_note'] ?? ''), 0);
                        } catch (Throwable $e) {
                            Logger::warning('auto delay notice failed', ['schedule' => (int) $r['id'], 'error' => $e->getMessage()]);
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            try {
                Logger::warning('AdminAlerts trip rules failed', ['error' => $e->getMessage()]);
            } catch (Throwable $ignored) {
            }
        }

        foreach ($watch as $a) {
            $found[] = $a;
        }

        if ($store) {
            /* The bell lists newest first (ORDER BY id DESC): an SOS is stored
               LAST in the run, so it is the row on top. */
            $order = array_keys($found);
            usort($order, static fn(int $x, int $y): int => [(int) ($found[$x]['type'] === 'driver_sos'), $x] <=> [(int) ($found[$y]['type'] === 'driver_sos'), $y]);
            foreach ($order as $i) {
                $a = $found[$i];
                $found[$i]['new'] = self::push($a['type'], $a['title'], $a['body'], $a['link'], $a['icon'], $a['key']) > 0;
            }
        }
        return $found;
    }

    /* =================================================================
     *  15 Nov 2026 - fleet watch: the coach on the road
     * ================================================================= */

    /**
     * The driver's SOS / breakdown rows and the GPS rules. Reads only
     * (the incident table, live_trips, trip_locations, gps_trackers,
     * route_geometry); a missing table or column is "nothing to say". In-app
     * only - nothing here ever reaches a passenger.
     *
     *   gps_silent       status 'running', the bus due on the road
     *                    (departure_at passed), newest fix - trip_locations,
     *                    the trip's own last_ping_at or the bus's tracker -
     *                    older than the minutes. Once per silence (the key
     *                    carries the last fix's time).
     *   overspeed        3+ fixes above the km/h in the last 15 minutes: the
     *                    stored speed, else derived from the fix before;
     *                    coarse fixes (> LiveTrips::MOVE_MAX_ACC_M) and
     *                    anything implying > LiveTrips::MAX_JUMP_KMH are GPS
     *                    noise. Once per trip per clock hour.
     *   route_deviation  the trip's shown position (last_lat/lng, already
     *                    accuracy- and jump-checked by LiveTrips::ingest) more
     *                    than the km from the route's stored road line
     *                    (RouteGeo); no road line = skipped. Once per trip per
     *                    hour of the fix.
     *
     * @param  array<string, array<string, mixed>> $prefs  prefs() shape
     * @return list<array{type: string, key: string, title: string, body: string, link: string, icon: string, new: bool}>
     */
    public static function fleetWatch(array $prefs, ?int $now = null): array
    {
        $now ??= time();
        $on  = static fn(string $rule): bool => !empty($prefs[$rule]['on']);
        $num = static fn(string $rule, string $p): int => (int) ($prefs[$rule][$p] ?? (self::RULES[$rule][3][$p][1] ?? 0));
        $out = [];

        /* a) The driver app already rang the bell when it was pressed; this is
              the reminder for one nobody has closed. */
        if ($on('driver_sos')) {
            $after  = max(1, min(1440, $num('driver_sos', 'min')));
            $events = self::openIncidents();   // newest first
            /* The driver app rings ONE bell for a press repeated on the same
               trip within SOS_REPEAT_SEC of an earlier one (the same
               emergency, TripEvents::alertOffice); it gets no reminder of its
               own either - one emergency, one reminder. */
            $repeat = [];
            $prevAt = [];
            foreach (array_reverse($events) as $ev) {   // oldest first
                if ($ev['live_trip_id'] === null) {
                    continue;
                }
                $g  = (int) $ev['live_trip_id'] . ':' . (string) $ev['kind'];
                $at = (int) strtotime((string) $ev['created_at']);
                if (isset($prevAt[$g]) && $prevAt[$g] >= $at - self::SOS_REPEAT_SEC) {
                    $repeat[(int) $ev['id']] = true;
                }
                $prevAt[$g] = max($prevAt[$g] ?? 0, $at);
            }
            foreach ($events as $ev) {
                if (isset($repeat[(int) $ev['id']])) {
                    continue;
                }
                $age = $now - (int) strtotime((string) $ev['created_at']);
                if ($age >= $after * 60) {
                    $out[] = self::incidentAlert($ev, intdiv($age, 60));
                }
            }
        }
        if (!$on('gps_silent') && !$on('overspeed') && !$on('route_deviation')) {
            return $out;
        }

        try {
            require_once INCLUDE_PATH . '/routegeo.php';   // + etaalerts.php, livetrips.php
            if (!LiveTrips::available()) {
                return $out;
            }
            $trips = Database::fetchAll(
                "SELECT lt.id, lt.route_id, lt.departure_at, lt.started_at, lt.last_ping_at, lt.last_lat, lt.last_lng,
                        COALESCE(lt.bus_id, s.bus_id) AS bus_ref,
                        (SELECT MAX(tl.recorded_at) FROM trip_locations tl WHERE tl.trip_id = lt.id) AS last_fix,
                        r.from_city, r.to_city, COALESCE(s.dep_time_override, r.dep_time) AS dep,
                        b.bus_number, d.full_name AS driver_name, d.phone AS driver_phone
                   FROM live_trips lt
                   JOIN routes r ON r.id = lt.route_id
                   LEFT JOIN schedules s ON s.id = lt.schedule_id
                   LEFT JOIN buses b ON b.id = COALESCE(lt.bus_id, s.bus_id)
                   LEFT JOIN drivers d ON d.id = lt.driver_id
                  WHERE lt.status = 'running'
                    AND (s.id IS NULL OR s.status NOT IN ('arrived','cancelled'))
                    AND COALESCE(lt.last_ping_at, lt.started_at, lt.departure_at) >= :since
                  ORDER BY lt.id
                  LIMIT 200",
                ['since' => date('Y-m-d H:i:s', $now - LiveTrips::STALE_TRIP_H * 3600)]
            );
        } catch (Throwable $e) {
            try {
                Logger::warning('AdminAlerts fleet watch failed', ['error' => $e->getMessage()]);
            } catch (Throwable $ignored) {
            }
            return $out;
        }
        if ($trips === []) {
            return $out;
        }

        $ts   = static fn($v): int => $v === null || $v === '' ? 0 : (int) strtotime((string) $v);
        $name = static fn(array $t): string => ((string) ($t['bus_number'] ?? '') !== '' ? 'Bus ' . $t['bus_number'] . ' · ' : '')
            . trim($t['from_city'] . ' → ' . $t['to_city']) . ((string) ($t['dep'] ?? '') !== '' ? ' ' . substr((string) $t['dep'], 0, 5) : '');
        $crew = static fn(array $t): string => (string) ($t['driver_name'] ?? '') !== ''
            ? 'Driver ' . $t['driver_name'] . ((string) ($t['driver_phone'] ?? '') !== '' ? ' (' . $t['driver_phone'] . ')' : '') . '. '
            : '';
        $span = static fn(int $min): string => $min < 120 ? $min . ' min' : intdiv($min, 60) . ' h ' . ($min % 60) . ' min';
        $link = '/admin/map.php';   // the live GPS radar: driver phones, trackers, road lines

        /* --- b) GPS silent --- */
        if ($on('gps_silent')) {
            $limit   = max(2, min(1440, $num('gps_silent', 'min')));
            $tracker = [];
            try {
                foreach (Database::fetchAll(
                    'SELECT bus_id, MAX(last_fix_at) AS f FROM gps_trackers WHERE is_active = 1 AND last_fix_at IS NOT NULL GROUP BY bus_id'
                ) as $r) {
                    $tracker[(int) $r['bus_id']] = $ts($r['f']);
                }
            } catch (Throwable $e) {
                // no tracker table on this server: the trip's own fixes decide
            }
            foreach ($trips as $t) {
                $dep = $ts($t['departure_at']);
                if ($dep <= 0 || $dep > $now) {
                    continue;   // not due on the road yet
                }
                $last = max($ts($t['last_ping_at']), $ts($t['last_fix']), $tracker[(int) ($t['bus_ref'] ?? 0)] ?? 0);
                $ref  = $last > 0 ? $last : max($ts($t['started_at']), $dep);
                $mins = intdiv($now - $ref, 60);
                if ($ref <= 0 || $now - $ref <= $limit * 60) {
                    continue;
                }
                $out[] = ['type' => 'gps_silent', 'key' => 'gpssilent:' . (int) $t['id'] . ':' . $ref,
                    'title' => 'GPS silent ' . $span($mins) . ' · ' . $name($t),
                    'body'  => ($last > 0 ? 'Last position ' . date('j M H:i', $last) . '. ' : 'No GPS position since the trip started (' . date('j M H:i', $ref) . '). ')
                             . $crew($t) . 'The phone may be off, out of signal or the app closed — call the driver.',
                    'link' => self::GPS_SILENT_LINK . (int) $t['id'], 'icon' => '📡', 'new' => false];   // map1 #47: gpsSilentWatch() reads the trip back from it
            }
        }

        /* --- c) over-speed: the last 15 minutes of fixes --- */
        if ($on('overspeed')) {
            $limit = max(30, min(LiveTrips::MAX_JUMP_KMH, $num('overspeed', 'kmh')));
            $since = $now - 15 * 60;
            $ids   = array_map(static fn(array $t): int => (int) $t['id'], $trips);
            $byId  = array_combine($ids, $trips);
            $fixes = [];
            try {
                $in = implode(',', array_fill(0, count($ids), '?'));
                foreach (Database::fetchAll(
                    "SELECT trip_id, recorded_at, latitude, longitude, speed_kmh, accuracy_m FROM trip_locations
                      WHERE trip_id IN ($in) AND recorded_at >= ? AND recorded_at <= ?
                      ORDER BY trip_id, recorded_at, id",
                    array_merge($ids, [date('Y-m-d H:i:s', $since - 10 * 60), date('Y-m-d H:i:s', $now + 120)])
                ) as $f) {
                    $fixes[(int) $f['trip_id']][] = $f;
                }
            } catch (Throwable $e) {
            }
            foreach ($fixes as $tripId => $list) {
                $prev = null; $fast = 0; $top = 0.0; $topAt = 0; $firstFast = 0; $lastFast = 0;
                foreach ($list as $f) {
                    if ($f['accuracy_m'] !== null && (float) $f['accuracy_m'] > LiveTrips::MOVE_MAX_ACC_M) {
                        continue;   // too coarse to say anything
                    }
                    $pt  = ['lat' => (float) $f['latitude'], 'lng' => (float) $f['longitude'], 'ts' => $ts($f['recorded_at'])];
                    $kmh = $f['speed_kmh'] !== null ? (float) $f['speed_kmh'] : null;
                    if ($kmh === null && $prev !== null && $pt['ts'] - $prev['ts'] >= 10) {
                        $kmh = EtaAlerts::haversineKm($prev['lat'], $prev['lng'], $pt['lat'], $pt['lng']) / (($pt['ts'] - $prev['ts']) / 3600);
                        if ($kmh > LiveTrips::MAX_JUMP_KMH) {
                            continue;   // a jump no coach can make: this fix is noise, the one before stays the reference
                        }
                    }
                    $prev = $pt;
                    if ($pt['ts'] < $since || $kmh === null || $kmh > LiveTrips::MAX_JUMP_KMH) {
                        continue;
                    }
                    if ($kmh > $limit) {
                        $fast++;
                        $firstFast = $firstFast ?: $pt['ts'];
                        $lastFast  = $pt['ts'];
                        if ($kmh > $top) { $top = $kmh; $topAt = $pt['ts']; }
                    }
                }
                // 3+ fast fixes spread over at least a minute: a 1 Hz tracker's 3-second burst is not over-speeding.
                if ($fast >= 3 && $lastFast - $firstFast >= 60 && isset($byId[$tripId])) {
                    $t = $byId[$tripId];
                    $out[] = ['type' => 'overspeed', 'key' => 'speed:' . $tripId . ':' . date('YmdH', $now),
                        'title' => 'Over-speed ' . (int) round($top) . ' km/h · ' . $name($t),
                        'body'  => $fast . ' positions above ' . $limit . ' km/h in the last 15 minutes (fastest ' . (int) round($top) . ' km/h at ' . date('H:i', $topAt) . '). '
                                 . $crew($t) . 'Call the driver to slow down.',
                        'link' => $link, 'icon' => '🚨', 'new' => false];
                }
            }
        }

        /* --- d) off the road line --- */
        if ($on('route_deviation')) {
            $limit = max(1, min(50, $num('route_deviation', 'km')));
            foreach ($trips as $t) {
                $at = $ts($t['last_ping_at']);
                if ($t['last_lat'] === null || $t['last_lng'] === null || $at <= 0 || $at < $now - 2 * 3600 || $at > $now + 120
                    || $ts($t['departure_at']) > $now) {
                    continue;   // no recent position, or the bus is not due on the road yet (a depot off the line)
                }
                try {
                    $road = RouteGeo::load((int) $t['route_id']);
                    $pos  = $road !== null ? RouteGeo::locate($road, (float) $t['last_lat'], (float) $t['last_lng']) : null;
                } catch (Throwable $e) {
                    $pos = null;
                }
                if ($pos === null || $pos['off'] <= $limit) {
                    continue;
                }
                $out[] = ['type' => 'route_deviation', 'key' => 'offroute:' . (int) $t['id'] . ':' . date('YmdH', $at),
                    'title' => 'Off the route ' . number_format($pos['off'], 1) . ' km · ' . $name($t),
                    'body'  => 'Position at ' . date('H:i', $at) . ' is ' . number_format($pos['off'], 1) . ' km from the road line (about km '
                             . (int) round($pos['km']) . ' of the route). ' . $crew($t) . 'Check with the driver: a diversion, a wrong turn or a stop off the road.',
                    'link' => $link, 'icon' => '🧭', 'new' => false];
            }
        }
        return $out;
    }

    /**
     * Does the incident table carry the incident columns? A server without
     * database/upgrade-2026-11-15-trip-events.sql says no (as would the older
     * passenger-reminder `trip_events`, booking_id / event), and the SOS rule
     * stays quiet.
     */
    private static function incidentsReady(): bool
    {
        $t = self::$eventsTable;
        if (preg_match('/^[A-Za-z0-9_]+$/', $t) !== 1) {
            return false;
        }
        if (!array_key_exists($t, self::$eventsReady)) {
            try {
                Database::fetchAll("SELECT id, kind, live_trip_id, resolved_at FROM `$t` LIMIT 0");
                self::$eventsReady[$t] = true;
            } catch (Throwable $e) {
                self::$eventsReady[$t] = false;
            }
        }
        return self::$eventsReady[$t];
    }

    /**
     * Open SOS / breakdown rows (resolved_at NULL), newest first, with the
     * trip's route and bus and the driver who pressed it (driver_ref
     * 'D<drivers.id>', as TripEvents writes it) when those tables are there.
     *
     * @return list<array<string, mixed>>
     */
    private static function openIncidents(): array
    {
        if (!self::incidentsReady()) {
            return [];
        }
        $t     = self::$eventsTable;
        $where = "e.kind IN ('sos','breakdown') AND e.resolved_at IS NULL";
        try {
            return Database::fetchAll(
                "SELECT e.id, e.kind, e.live_trip_id, e.schedule_id, e.bus_label, e.driver_ref, e.stop_name, e.note, e.created_at,
                        r.from_city, r.to_city, COALESCE(s.dep_time_override, r.dep_time) AS dep,
                        b.bus_number, d.full_name AS driver_name, d.phone AS driver_phone
                   FROM `$t` e
                   LEFT JOIN live_trips lt ON lt.id = e.live_trip_id
                   LEFT JOIN schedules s ON s.id = COALESCE(e.schedule_id, lt.schedule_id)
                   LEFT JOIN routes r ON r.id = COALESCE(s.route_id, lt.route_id)
                   LEFT JOIN buses b ON b.id = COALESCE(lt.bus_id, s.bus_id)
                   LEFT JOIN drivers d ON e.driver_ref = CONCAT('D', d.id)
                  WHERE $where ORDER BY e.id DESC LIMIT 50"
            );
        } catch (Throwable $e) {
            try {   // live-tracking tables missing: the incident alone still rings the bell
                return Database::fetchAll(
                    "SELECT e.id, e.kind, e.live_trip_id, e.schedule_id, e.bus_label, e.driver_ref, e.stop_name, e.note, e.created_at
                       FROM `$t` e WHERE $where ORDER BY e.id DESC LIMIT 50"
                );
            } catch (Throwable $e2) {
                return [];
            }
        }
    }

    /** @param array<string, mixed> $ev  an openIncidents() row */
    private static function incidentAlert(array $ev, int $openMin): array
    {
        $sos   = (string) $ev['kind'] === 'sos';
        $at    = (int) strtotime((string) $ev['created_at']);
        $bus   = trim((string) (($ev['bus_number'] ?? '') !== '' ? $ev['bus_number'] : ($ev['bus_label'] ?? '')));
        $route = ($ev['from_city'] ?? null) !== null ? trim($ev['from_city'] . ' → ' . $ev['to_city']) . (($ev['dep'] ?? '') !== '' ? ' ' . substr((string) $ev['dep'], 0, 5) : '') : '';
        $ref   = trim((string) ($ev['driver_ref'] ?? ''));
        $who   = ($ev['driver_name'] ?? '') !== '' ? $ev['driver_name'] . (($ev['driver_phone'] ?? '') !== '' ? ' (' . $ev['driver_phone'] . ')' : '')
               : (preg_match('/^D\d+$/', $ref) === 1 ? '' : $ref);   // a bare id says nothing to the office
        $note  = trim((string) ($ev['note'] ?? ''));
        $stop  = trim((string) ($ev['stop_name'] ?? ''));
        $open  = $openMin < 120 ? $openMin . ' min' : intdiv($openMin, 60) . ' h ' . ($openMin % 60) . ' min';
        return [
            'type'  => 'driver_sos',
            'key'   => 'sos:' . (int) $ev['id'] . ':' . date('ymdHi', $at),
            'title' => ($sos ? '🆘 SOS' : '🛠️ Breakdown') . ' still open ' . $open . ($bus !== '' ? ' · Bus ' . $bus : '') . ($route !== '' ? ' · ' . $route : ''),
            'body'  => ($note !== '' ? $note . '. ' : '') . ($stop !== '' ? 'Near ' . $stop . '. ' : '') . ($who !== '' ? 'Driver ' . $who . '. ' : '')
                     . 'Pressed ' . date('j M H:i', $at) . ' and nobody has marked it handled. '
                     . ($sos ? 'Call the driver now.' : 'Arrange help for the coach.') . ' Mark it handled once dealt with.',
            'link'  => '/admin/map.php',
            'icon'  => $sos ? '🆘' : '🛠️',
            'new'   => false,
        ];
    }

    /**
     * pg3-21 night cover (30 Nov 2026). Live data, 1 Oct - 30 Nov: nobody watches at night, and the
     * screen promised "1-3 minutes". A customer's payment proof (UTR and / or screenshot - today's
     * proof form, later pg3-04) on a booking held for the office (BookingService::holdForAdminReview:
     * status pending, expires_at NULL, payment pending) that has waited alert_proof_waiting_min
     * minutes (10) rings the owner's phone through the alert bus (event proof_waiting, matrix
     * default: super admin). The ring carries the PNR's last 4 characters and the amount - no
     * name, no phone, no UTR. It rings ONCE per alert ('once'), again every PROOF_REPEAT_SEC (counted
     * from the newest ring of any night), at most PROOF_MAX_RINGS times a night (noon to noon) per
     * proof. While every role that hears it is inside its quiet hours (Notifications page) nothing
     * is raised or counted - the push would be skipped - so the rings start when the quiet hours end.
     * Waiting time is counted from the hold (audit booking.await_review), else from the payment
     * row's last change.
     *
     * Once the office decides (approved: confirmed / verified; rejected), the proof is no longer
     * waiting: nothing more rings, and a ring still showing is closed.
     *
     * It READS bookings / payments / audit and writes only alert rows. It never confirms, rejects,
     * cancels or refunds anything (refunds and cancels are manual - owner rule).
     *
     * @param  list<int>|null $onlyBookingIds tests: look at these bookings only
     * @return array{waiting: int, rang: int, closed: int, off?: bool, quiet?: bool}
     */
    public static function proofWatch(?int $now = null, ?array $onlyBookingIds = null): array
    {
        $now ??= time();
        $out = ['waiting' => 0, 'rang' => 0, 'closed' => 0];
        try {
            if (!Settings::getBool('alert_proof_waiting_on', true)) {
                return $out + ['off' => true];
            }
            if (!class_exists('AlertBus') && is_file(INCLUDE_PATH . '/alertbus.php')) {
                require_once INCLUDE_PATH . '/alertbus.php';
            }
            if (!class_exists('AlertBus') || !AlertBus::on()) {
                return $out + ['off' => true];
            }
            $scope = '';
            if ($onlyBookingIds !== null) {
                $ids = array_values(array_unique(array_filter(array_map('intval', $onlyBookingIds), static fn(int $i): bool => $i > 0)));
                if ($ids === []) {
                    return $out;
                }
                $scope = ' AND b.id IN (' . implode(',', $ids) . ')';   // ints only
            }
            $after = max(1, min(1440, Settings::getInt('alert_proof_waiting_min', 10))) * 60;
            $stamp = date('Y-m-d H:i:s', $now);

            /* a ring still showing for a proof the office has decided: close it */
            foreach (Database::fetchAll(
                "SELECT e.id, e.booking_id FROM alert_events e
                  WHERE e.event = 'proof_waiting' AND e.acked_at IS NULL AND e.ring_until > :n
                    AND NOT EXISTS (SELECT 1 FROM bookings b JOIN payments p ON p.booking_id = b.id
                                     WHERE b.id = e.booking_id AND b.status = 'pending' AND p.status = 'pending')"
                . ($scope !== '' ? str_replace('b.id', 'e.booking_id', $scope) : '') . ' LIMIT 50',
                ['n' => $stamp]
            ) as $o) {
                $out['closed'] += Database::run('UPDATE alert_events SET ring_until = :n WHERE id = :i AND acked_at IS NULL', ['n' => $stamp, 'i' => (int) $o['id']]);
            }

            $rows = Database::fetchAll(
                "SELECT b.id, b.pnr, b.total_amount, p.id AS pid, p.amount, p.currency, p.updated_at AS p_at,
                        (SELECT MAX(a.created_at) FROM audit_logs a
                          WHERE a.action = 'booking.await_review' AND a.entity_type = 'booking' AND a.entity_id = b.pnr) AS held_at
                   FROM bookings b
                   JOIN payments p ON p.id = (SELECT MAX(p2.id) FROM payments p2 WHERE p2.booking_id = b.id)
                  WHERE b.status = 'pending' AND b.expires_at IS NULL AND p.status = 'pending'
                    AND (COALESCE(p.utr_number, '') <> '' OR EXISTS (SELECT 1 FROM payment_screenshots s WHERE s.booking_id = b.id))"
                . $scope . ' ORDER BY b.id LIMIT 50'
            );
            $night = date('Ymd', $now - 43200);   // noon to noon: one evening and its morning
            /* A ring nobody's phone can sound is not one of the 3: while every role that hears proof_waiting
               (the owner always, plus the matrix) is inside its quiet hours, AlertBus::deliver() would skip
               the push - so do not raise (or count) it now; it rings once the quiet hours end. */
            $hear  = array_values(array_unique(array_merge(['superadmin'], AlertBus::matrix()['proof_waiting']['roles'] ?? [])));
            $prefs = AlertBus::rolePrefs();
            $allQuiet = true;
            foreach ($hear as $role) {
                if (!AlertBus::inQuiet((string) $role, $now, $prefs)) {
                    $allQuiet = false;
                    break;
                }
            }
            foreach ($rows as $r) {
                $since = strtotime((string) (($r['held_at'] ?? '') !== '' && $r['held_at'] !== null ? $r['held_at'] : $r['p_at']));
                if ($since === false || $now - $since < $after) {
                    continue;
                }
                $out['waiting']++;
                if ($allQuiet) {
                    $out['quiet'] = true;
                    continue;
                }
                $base   = 'proofwait:' . (int) $r['pid'] . ':';
                $prefix = $base . $night . ':';
                $n      = (int) Database::scalar('SELECT COUNT(*) FROM alert_events WHERE src_key LIKE :k', ['k' => $prefix . '%'], 0);
                /* the 30-minute gap counts from the newest ring of ANY night (11:59 then 12:00 is not two rings) */
                $last   = Database::scalar('SELECT MAX(created_at) FROM alert_events WHERE src_key LIKE :k', ['k' => $base . '%'], null);
                if ($n >= self::PROOF_MAX_RINGS
                    || ($last !== null && $now - (int) strtotime((string) $last) < self::PROOF_REPEAT_SEC)) {
                    continue;
                }
                $amount = (float) $r['amount'] > 0 ? (float) $r['amount'] : (float) $r['total_amount'];
                $money  = (string) ($r['currency'] ?? 'INR') === 'NPR' ? 'रू ' . number_format($amount, 0) : inr($amount);
                $last4  = substr((string) preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $r['pnr'])), -4);
                $mins   = intdiv($now - $since, 60);
                $id = AlertBus::raise('proof_waiting', [
                    'title'      => '💳 भुक्तानी प्रमाण ' . $mins . ' मिनेटदेखि पर्खिरहेको · Payment proof waiting ' . $mins . ' min',
                    'body'       => 'PNR …' . $last4 . ' · ' . $money . ' · ' . ($n + 1) . '/' . self::PROOF_MAX_RINGS
                                  . ' — अफिसले Approve / Reject गर्नुहोस् · approve or reject it in Payments',
                    'link'       => '/admin/payments.php',
                    'icon'       => '💳',
                    'booking_id' => (int) $r['id'],
                    'amount'     => $amount,
                    'at'         => $now,
                    'once'       => true,
                ], $prefix . ($n + 1), $now);
                if ($id > 0) {
                    $out['rang']++;
                }
            }
        } catch (Throwable $e) {
            try {
                Logger::warning('AdminAlerts::proofWatch failed', ['error' => $e->getMessage()]);
            } catch (Throwable $ignored) {
            }
        }
        return $out;
    }

    /**
     * map1 #47 (1 Dec 2026): no-GPS escalation. cron/alert-ring.php runs it every minute, after
     * AlertBus::sweep and before deliver, so the ring leaves in the same run.
     *
     * A "Bus GPS silent" bell (fleetWatch; its link is GPS_SILENT_LINK<trip id>) that nobody has
     * opened for alert_gps_escalate_min minutes rings the OWNER's phone (AlertBus event gps_silent,
     * raised 'once': one push, no repeats of its own) - only while that trip is still running and
     * due on the road AND still has nothing newer than the bell (driver phone, trip fixes, the
     * bus's tracker). Again every GPS_REPEAT_SEC, at most GPS_MAX_RINGS per bell, and at most
     * alert_gps_escalate_max a night (noon to noon) for all buses together. Quiet hours are kept:
     * a ring nobody's phone could sound is neither raised nor counted (as proofWatch).
     *
     * It stops - and closes a ring still showing - as soon as the bell is read, someone taps Seen
     * on one of its rings, the GPS comes back or the trip is over. Each ring is audited
     * (map.gps_escalate); a night the cap held rings back is audited once. Reads and alerts only:
     * never changes a trip. Never throws.
     *
     * @return array{bells: int, due: int, rang: int, closed: int, off?: bool, quiet?: bool, capped?: bool}
     */
    public static function gpsSilentWatch(?int $now = null): array
    {
        $now ??= time();
        $out = ['bells' => 0, 'due' => 0, 'rang' => 0, 'closed' => 0];
        try {
            if (!Settings::getBool('alert_gps_escalate_on', true)) {
                return $out + ['off' => true];
            }
            if (!class_exists('AlertBus') && is_file(INCLUDE_PATH . '/alertbus.php')) {
                require_once INCLUDE_PATH . '/alertbus.php';
            }
            if (!class_exists('AlertBus') || !isset(AlertBus::EVENTS['gps_silent']) || !AlertBus::on()) {
                return $out + ['off' => true];
            }
            if (!class_exists('LiveTrips')) {
                require_once INCLUDE_PATH . '/livetrips.php';
            }
            if (!LiveTrips::available()) {
                return $out;
            }
            $after = max(5, min(720, Settings::getInt('alert_gps_escalate_min', 15))) * 60;
            $cap   = max(0, min(50, Settings::getInt('alert_gps_escalate_max', 6)));
            $stamp = date('Y-m-d H:i:s', $now);
            $ts    = static fn($v): int => $v === null || $v === '' ? 0 : (int) strtotime((string) $v);
            $stale = $now - LiveTrips::STALE_TRIP_H * 3600;

            $bells = Database::fetchAll(
                "SELECT id, link, is_read, created_at FROM notifications
                  WHERE audience = 'admin' AND link LIKE :l AND created_at >= :since
                  ORDER BY id LIMIT 100",
                ['l' => self::GPS_SILENT_LINK . '%', 'since' => date('Y-m-d H:i:s', $stale)]   // '_' matches itself too; the exact link is checked below
            );
            if ($bells === []) {
                return $out;
            }
            $night   = date('Y-m-d', $now - 43200);   // noon to noon: one evening and its morning
            $tonight = (int) Database::scalar(
                "SELECT COUNT(*) FROM alert_events WHERE event = 'gps_silent' AND src_key LIKE 'gpsesc:%' AND created_at >= :n",
                ['n' => $night . ' 12:00:00'],
                0
            );
            $hear     = array_values(array_unique(array_merge(['superadmin'], AlertBus::matrix()['gps_silent']['roles'] ?? [])));
            $prefs    = AlertBus::rolePrefs();
            $allQuiet = true;
            foreach ($hear as $role) {
                if (!AlertBus::inQuiet((string) $role, $now, $prefs)) {
                    $allQuiet = false;
                    break;
                }
            }

            foreach ($bells as $bell) {
                $nid  = (int) $bell['id'];
                $trip = (int) substr((string) $bell['link'], strlen(self::GPS_SILENT_LINK));
                if ($trip <= 0 || (string) $bell['link'] !== self::GPS_SILENT_LINK . $trip) {
                    continue;
                }
                $out['bells']++;
                $key    = 'gpsesc:' . $nid . ':';
                $bellAt = $ts($bell['created_at']);
                $rings  = Database::fetchAll('SELECT id, created_at, ring_until, acked_at FROM alert_events WHERE src_key LIKE :k ORDER BY id', ['k' => $key . '%']);
                $t = Database::fetch(
                    "SELECT lt.id, lt.status, lt.departure_at, lt.started_at, lt.last_ping_at, COALESCE(lt.bus_id, s.bus_id) AS bus_ref,
                            s.status AS sched_status, r.from_city, r.to_city, COALESCE(s.dep_time_override, r.dep_time) AS dep,
                            b.bus_number, d.full_name AS driver_name,
                            (SELECT MAX(tl.recorded_at) FROM trip_locations tl WHERE tl.trip_id = lt.id) AS last_fix
                       FROM live_trips lt
                       JOIN routes r ON r.id = lt.route_id
                       LEFT JOIN schedules s ON s.id = lt.schedule_id
                       LEFT JOIN buses b ON b.id = COALESCE(lt.bus_id, s.bus_id)
                       LEFT JOIN drivers d ON d.id = lt.driver_id
                      WHERE lt.id = :t",
                    ['t' => $trip]
                );
                $last = 0;
                if ($t !== null) {
                    $last = max($ts($t['last_ping_at']), $ts($t['last_fix']));
                    if ((int) ($t['bus_ref'] ?? 0) > 0) {
                        try {
                            $last = max($last, $ts(Database::scalar(
                                'SELECT MAX(last_fix_at) FROM gps_trackers WHERE bus_id = :b AND is_active = 1',
                                ['b' => (int) $t['bus_ref']],
                                null
                            )));
                        } catch (Throwable $e) {
                            // no tracker table on this server: the trip's own fixes decide
                        }
                    }
                }
                $dep    = $t !== null ? $ts($t['departure_at']) : 0;
                $onRoad = $t !== null && (string) $t['status'] === 'running'
                    && !in_array((string) ($t['sched_status'] ?? ''), ['arrived', 'cancelled'], true)
                    && $dep > 0 && $dep <= $now
                    && max($ts($t['last_ping_at']), $ts($t['started_at']), $dep) >= $stale;
                $seen = false;
                foreach ($rings as $r) {
                    if ($r['acked_at'] !== null) {
                        $seen = true;
                        break;
                    }
                }
                if ((int) $bell['is_read'] === 1 || $seen || !$onRoad || $last > $bellAt) {
                    foreach ($rings as $r) {
                        if ($r['acked_at'] === null && $ts($r['ring_until']) > $now) {
                            $out['closed'] += Database::run('UPDATE alert_events SET ring_until = :n WHERE id = :i AND acked_at IS NULL', ['n' => $stamp, 'i' => (int) $r['id']]);
                        }
                    }
                    continue;
                }
                if ($now - $bellAt < $after) {
                    continue;
                }
                $out['due']++;
                if ($allQuiet) {
                    $out['quiet'] = true;
                    continue;
                }
                $n        = count($rings);
                $lastRing = $n > 0 ? $ts($rings[$n - 1]['created_at']) : 0;
                if ($n >= self::GPS_MAX_RINGS || ($lastRing > 0 && $now - $lastRing < self::GPS_REPEAT_SEC)) {
                    continue;
                }
                if ($tonight >= $cap) {
                    $out['capped'] = true;
                    if (class_exists('EventBus') && EventBus::claim('gpsesc-cap:' . $night, 'admin_alert')) {
                        Logger::audit('map.gps_escalate_capped', 'alert', 'gps_silent', null, ['cap' => $cap, 'night' => $night],
                            'GPS-silent rings held back: the nightly cap is reached');
                    }
                    continue;
                }
                $ref   = $last > 0 ? $last : max($ts($t['started_at']), $dep);
                $mins  = max(0, intdiv($now - $ref, 60));
                $span  = $mins < 120 ? $mins . ' min' : intdiv($mins, 60) . ' h ' . ($mins % 60) . ' min';
                $bus   = (string) ($t['bus_number'] ?? '') !== '' ? 'Bus ' . $t['bus_number'] : 'Bus';
                $route = trim($t['from_city'] . ' → ' . $t['to_city']) . ((string) ($t['dep'] ?? '') !== '' ? ' ' . substr((string) $t['dep'], 0, 5) : '');
                $id = AlertBus::raise('gps_silent', [
                    'title' => '📡 GPS बन्द ' . $span . ' · ' . $bus . ' · GPS silent',
                    'body'  => $route . ' · '
                             . ($last > 0 ? 'अन्तिम स्थान · last position ' . date('H:i', $last) : 'यात्रा सुरु भएदेखि स्थान छैन · no position since the start')
                             . ((string) ($t['driver_name'] ?? '') !== '' ? ' · ' . $t['driver_name'] : '')
                             . ' · ' . ($n + 1) . '/' . self::GPS_MAX_RINGS . ' — चालकलाई फोन गर्नुहोस् · call the driver',
                    'link'  => (string) $bell['link'],
                    'icon'  => '📡',
                    'at'    => $now,
                    'once'  => true,
                ], $key . ($n + 1), $now);
                if ($id > 0) {
                    $out['rang']++;
                    $tonight++;
                    Logger::audit('map.gps_escalate', 'live_trip', (string) $trip, null,
                        ['bell' => $nid, 'ring' => $n + 1, 'silent_min' => $mins, 'alert_id' => $id],
                        'GPS-silent bell unopened - owner rung');
                }
            }
        } catch (Throwable $e) {
            try {
                Logger::warning('AdminAlerts::gpsSilentWatch failed', ['error' => $e->getMessage()]);
            } catch (Throwable $ignored) {
            }
        }
        return $out;
    }

    /**
     * The cron entry: evaluate, store, and - only when the owner switched it on -
     * send ONE WhatsApp with the alerts that are new in this run.
     *
     * @return array{found: int, new: int, whatsapp: string}
     */
    public static function run(): array
    {
        $found = self::evaluate(null, true);
        $new   = array_values(array_filter($found, static fn(array $a): bool => $a['new']));
        $wa    = 'off';
        if ($new !== [] && Settings::getBool('alert_whatsapp_on', false)) {
            $wa = 'skipped';
            try {
                require_once INCLUDE_PATH . '/notify.php';
                if (Notify::adminWhatsappReady()) {
                    $facts = [];
                    foreach (array_slice($new, 0, 8) as $i => $a) {
                        $facts[($i + 1) . '. ' . $a['title']] = $a['body'];
                    }
                    Notify::adminNote('🔔 ' . count($new) . ' alert' . (count($new) === 1 ? '' : 's') . ' · ' . Settings::getString('company_name', 'S Hari Global'), $facts);
                    $wa = 'sent';
                }
            } catch (Throwable $e) {
                $wa = 'failed';
            }
        }
        return ['found' => count($found), 'new' => count($new), 'whatsapp' => $wa];
    }
}
