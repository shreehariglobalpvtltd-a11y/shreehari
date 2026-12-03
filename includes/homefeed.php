<?php
/**
 * =====================================================================
 *  HomeFeed — the role home of /api/v2/home and /api/v2/admin/today
 *  (2 Dec 2026, av1). Also the data Session B's Sajilo screens print
 *  inline (window.SJ_HOME) - SajiloHome::build() returns the same array.
 *
 *  Only calls the classes the admin pages already use (CommandCenter,
 *  ReportChart, AgentPro::counts, AgentWallet, AgentEarnings, CounterShift,
 *  Health, TripEvents, EtaAlerts, TicketRequests). No copied SQL rules.
 *  Every figure is computed on its own: one failing source gives null for
 *  that figure, never a 500 for the screen.
 *
 *  An agent / counter / customer / driver never receives a company figure:
 *  company numbers are only in office() and only for dashboard.view.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class HomeFeed
{
    /** @param callable(): mixed $fn */
    private static function safe(callable $fn, mixed $fallback = null): mixed
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            Logger::warning('HomeFeed figure failed: ' . $e->getMessage(), [], 'api');
            return $fallback;
        }
    }

    /**
     * The home for one subject (ApiV2::subject() shape).
     *
     * @param array<string, mixed> $s
     * @return array<string, mixed>
     */
    public static function for(array $s): array
    {
        $kind = (string) $s['kind'];
        if ($kind === 'customer') {
            /* sec1 (3 Dec 2026): an unproven cookie session (api/otp.php "quick": name + any mobile,
               no code) sees only the tickets THIS browser booked - the rule of /me/bookings and
               api/my-bookings.php. It used to list every booking on the typed number. */
            require_once __DIR__ . '/customerprofile.php';
            $proven = (string) ($s['carrier'] ?? '') === 'bearer' || CustomerProfile::verifiedUserId() === (int) $s['id'];
            return ['role' => 'customer'] + self::customer((int) $s['id'], $proven ? null : Auth::ownPnrs());
        }
        if ($kind === 'driver') {
            return ['role' => 'driver'] + self::driver(ApiV2::$driver ?? []);
        }
        $role = (string) $s['role'];
        $out = ['role' => $role, 'name' => (string) $s['name'],
            'code' => self::safe(static function () use ($s): ?string {
                require_once __DIR__ . '/agentwallet.php';
                $c = AgentWallet::agentCodeLabel((int) $s['id']);
                return $c !== '' ? $c : null;
            }),
            'npr_per_inr' => self::safe(static fn(): float => Settings::getFloat('npr_per_inr', defined('NPR_PER_INR') ? (float) NPR_PER_INR : 1.6))];
        if ($role === 'agent') {
            return $out + self::agent((int) $s['id']);
        }
        if ($role === 'counter') {
            return $out + self::counter((int) $s['id']);
        }
        if (Auth::can('dashboard.view')) {
            return $out + ['today' => self::office()];
        }
        return $out + ['buses' => self::busesToday()];
    }

    /**
     * Customer: next departure + upcoming tickets. $onlyPnrs (sec1): null = every booking of the
     * account / number (a proven session); a list = only those PNRs (an unproven one, [] = none).
     *
     * @param list<string>|null $onlyPnrs
     * @return array<string, mixed>
     */
    public static function customer(int $userId, ?array $onlyPnrs = null): array
    {
        require_once __DIR__ . '/ticketrequests.php';
        $u = Database::fetch('SELECT phone FROM users WHERE id = :id', ['id' => $userId]);
        $phone = normalisePhone((string) ($u['phone'] ?? ''));
        $owner = '(b.user_id = :u OR b.contact_phone = :p)';
        $params = ['u' => $userId, 'p' => $phone];
        if ($onlyPnrs !== null) {
            $owner = '1 = 0';
            $params = [];
            $marks = [];
            foreach (array_values(array_slice($onlyPnrs, 0, 50)) as $i => $pnr) {
                $marks[] = ':own' . $i;
                $params['own' . $i] = (string) $pnr;
            }
            if ($marks !== []) {
                $owner = 'b.pnr IN (' . implode(', ', $marks) . ')';
            }
        }
        $rows = self::safe(static fn(): array => Database::fetchAll(
            "SELECT b.id, b.pnr, b.status FROM bookings b
              WHERE {$owner} AND b.status IN ('pending','confirmed')
                AND EXISTS (SELECT 1 FROM booking_legs bl WHERE bl.booking_id = b.id AND bl.travel_date >= CURDATE())
              ORDER BY b.id DESC LIMIT 10",
            $params
        ), []);
        $next = null;
        $tickets = [];
        foreach ($rows as $r) {
            $nd = self::safe(static fn(): ?array => TicketRequests::nextDeparture((int) $r['id']));
            if (is_array($nd) && ($next === null || (int) $nd['ts'] < (int) $next['ts'])) {
                $next = $nd + ['pnr' => (string) $r['pnr']];
            }
            $tickets[] = ['pnr' => (string) $r['pnr'], 'status' => (string) $r['status'],
                'departs' => is_array($nd) ? date('c', (int) $nd['ts']) : null];
        }
        return [
            'next_departure' => $next === null ? null : ['pnr' => $next['pnr'], 'date' => $next['travel_date'],
                'time' => $next['dep_time'], 'at' => date('c', (int) $next['ts'])],
            'my_tickets' => $tickets,
            'offers' => [],   // Part 2 (promo engine); the shape is fixed now so B can render it
        ];
    }

    /** Agent (mockup 1): wallet, today's commission + tickets, today's buses with free seats. */
    public static function agent(int $adminId): array
    {
        require_once __DIR__ . '/agentwallet.php';
        require_once __DIR__ . '/agentearnings.php';
        $d = todayISO();
        $span = self::safe(static fn(): array => AgentEarnings::span($adminId, $d, $d), []);
        $net = self::safe(static fn(): array => AgentWallet::netPosition($adminId), []);
        return [
            'wallet' => $net === [] ? null : [
                'commission' => (float) ($net['commission'] ?? 0), 'cash' => (float) ($net['cash'] ?? 0),
                // + = the agent owes the company, - = the company owes the agent (HomeBoard strip rule)
                'net' => (float) ($net['net'] ?? 0),
            ],
            'today' => [
                'commission' => self::safe(static fn(): float => AgentEarnings::commissionBetween($adminId, $d, $d)),
                'tickets' => isset($span['tickets']) ? (int) $span['tickets'] : null,
                'seats' => isset($span['heads']) ? (int) $span['heads'] : null,
                'sales' => isset($span['sales']) ? (float) $span['sales'] : null,
            ],
            'buses' => self::busesToday(),
        ];
    }

    /** Counter: the open drawer + today's takings (own, CounterShift rules). */
    public static function counter(int $adminId): array
    {
        require_once __DIR__ . '/countershift.php';
        $shift = self::safe(static fn(): ?array => CounterShift::current($adminId));
        $live = is_array($shift) ? self::safe(static fn(): array => CounterShift::live($shift), []) : [];
        $tot = self::safe(static fn(): array => CounterShift::totals($adminId, todayISO() . ' 00:00:00'), []);
        return [
            'drawer' => is_array($shift) ? ['shift_id' => (int) $shift['id'], 'opened_at' => (string) ($shift['opened_at'] ?? ''),
                'expected' => isset($live['expected']) ? (float) $live['expected'] : null] : null,
            'today' => ['tickets' => isset($tot['tickets']) ? (int) $tot['tickets'] : null,
                'cash' => isset($tot['cash']) ? (float) $tot['cash'] : null, 'upi' => isset($tot['upi']) ? (float) $tot['upi'] : null],
            'buses' => self::busesToday(),
        ];
    }

    /** Driver (mockup 4): the running trip of THIS phone, next stop, ETA. Read-only (never starts / ends a trip). */
    public static function driver(array $d): array
    {
        if (!isset($d['deviceId'])) {
            return ['trip' => null];
        }
        require_once __DIR__ . '/livetrips.php';
        require_once __DIR__ . '/tripevents.php';
        require_once __DIR__ . '/etaalerts.php';
        $trip = self::safe(static fn(): ?array => Database::fetch(
            "SELECT * FROM live_trips WHERE device_id = :dev AND status = 'running' ORDER BY id DESC LIMIT 1", ['dev' => (int) $d['deviceId']]));
        if (!is_array($trip)) {
            return ['trip' => null, 'next_stop' => null, 'eta_min' => null];
        }
        $nav = self::safe(static fn(): array => TripEvents::nav($trip), []);
        $next = $nav['next'] ?? null;
        $eta = null;
        if ($next !== null && $trip['schedule_id'] !== null) {
            $etas = self::safe(static function () use ($trip): array {
                $fix = EtaAlerts::fixForTrip((int) $trip['schedule_id'], (int) $trip['route_id'])[0];
                return EtaAlerts::stopEtas((int) $trip['route_id'], $fix);
            }, []);
            foreach ($etas as $e) {
                if (mb_strtolower((string) ($e['name'] ?? '')) === mb_strtolower((string) $next)) {
                    $eta = (int) $e['eta'];
                    break;
                }
            }
        }
        $stops = [];
        $passed = (int) ($nav['passedIdx'] ?? -1);
        foreach ((array) ($nav['stops'] ?? []) as $i => $st) {
            $stops[] = ['name' => (string) ($st['name'] ?? ''), 'done' => $i <= $passed];
        }
        $age = $trip['last_ping_at'] !== null ? max(0, time() - (int) strtotime((string) $trip['last_ping_at'])) : null;
        return [
            'gps_age_s' => $age,
            'stops' => $stops,
            'progress' => $stops !== [] ? round(max(0, $passed + 1) / count($stops), 3) : null,
            'trip' => ['trip_id' => (int) $trip['id'], 'schedule_id' => $trip['schedule_id'] !== null ? (int) $trip['schedule_id'] : null,
                'route_id' => (int) $trip['route_id'], 'started_at' => $trip['started_at'], 'last_ping_at' => $trip['last_ping_at']],
            'next_stop' => $next,
            'eta_min' => $eta,
            'maps_url' => (string) ($nav['mapsUrl'] ?? ''),
        ];
    }

    /** Today's departures with free seats (no company money in here). @return list<array<string, mixed>> */
    public static function busesToday(): array
    {
        $rows = self::safe(static fn(): array => Database::fetchAll(
            "SELECT s.id, s.route_id, r.from_city, r.to_city, COALESCE(s.dep_time_override, r.dep_time) AS dep_time, s.delay_minutes,
                    s.total_seats, b.bus_number
               FROM schedules s JOIN routes r ON r.id = s.route_id
               LEFT JOIN buses b ON b.id = COALESCE(s.bus_id, r.bus_id)
              WHERE s.travel_date = :d AND r.is_active = 1 AND s.is_blocked = 0 AND s.status <> 'cancelled'
              ORDER BY dep_time, s.id",
            ['d' => todayISO()]
        ), []);
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['schedule_id' => (int) $r['id'], 'route_id' => (int) $r['route_id'], 'from' => (string) $r['from_city'],
                'to' => (string) $r['to_city'], 'dep_time' => $r['dep_time'], 'delay_minutes' => (int) ($r['delay_minutes'] ?? 0),
                'total_seats' => $r['total_seats'] !== null ? (int) $r['total_seats'] : null, 'bus_no' => (string) ($r['bus_number'] ?? ''),
                'seats_left' => self::safe(static fn(): int => (int) (Seats::availabilityForSchedule((int) $r['id'])['availableCount'] ?? 0))];
        }
        return $out;
    }

    /**
     * Office (mockup 3, perm dashboard.view): 4 numbers with vs-yesterday + the to-do list.
     *
     * @return array<string, mixed>
     */
    public static function office(?string $day = null): array
    {
        require_once __DIR__ . '/commandcenter.php';
        require_once __DIR__ . '/reportchart.php';
        require_once __DIR__ . '/agentpro.php';
        require_once __DIR__ . '/health.php';
        $d = $day ?? todayISO();
        $y = date('Y-m-d', (int) strtotime($d . ' 12:00:00 -1 day'));
        $sales = self::safe(static fn(): float => (float) CommandCenter::revenue($d)['today']);
        $salesY = self::safe(static fn(): float => (float) CommandCenter::revenue($y)['today']);
        $days = self::safe(static fn(): array => ReportChart::data($d, 2)['days'] ?? [], []);
        $tk = isset($days[1]['tickets']) ? (int) $days[1]['tickets'] : null;
        $tkY = isset($days[0]['tickets']) ? (int) $days[0]['tickets'] : null;
        $counts = self::safe(static fn(): array => AgentPro::counts(), []);
        $late = self::safe(static fn(): int => (int) Database::scalar(
            "SELECT COUNT(*) FROM schedules s JOIN routes r ON r.id = s.route_id
              WHERE s.travel_date = :d AND r.is_active = 1 AND s.delay_minutes > 0 AND s.status <> 'cancelled'", ['d' => $d], 0));
        $health = self::safe(static fn(): array => Health::summary(), []);
        return [
            'date' => $d,
            'numbers' => [
                'sales' => ['value' => $sales, 'yesterday' => $salesY],
                'tickets' => ['value' => $tk, 'yesterday' => $tkY],
                'buses_running' => ['value' => self::safe(static fn(): int => AgentPro::liveBuses()), 'yesterday' => null],
                'active_agents' => ['value' => isset($counts['agents']) ? (int) $counts['agents'] : null, 'yesterday' => null],
            ],
            'todo' => [
                ['key' => 'payouts', 'n' => isset($counts['withdrawals']) ? (int) $counts['withdrawals'] : null, 'href' => '/admin/agent-payouts.php'],
                ['key' => 'deposits', 'n' => isset($counts['deposits']) ? (int) $counts['deposits'] : null, 'href' => '/admin/agent-deposits.php'],
                ['key' => 'kyc', 'n' => isset($counts['kycWaiting']) ? (int) $counts['kycWaiting'] : null, 'href' => '/admin/team.php?tab=agents&kyc=submitted'],
                ['key' => 'payments', 'n' => isset($counts['pendingPay']) ? (int) $counts['pendingPay'] : null, 'href' => '/admin/bookings.php?status=pending'],
                ['key' => 'late_buses', 'n' => $late, 'href' => '/admin/bus-control.php'],
                ['key' => 'health', 'n' => isset($health['total']) ? (int) $health['total'] : null,
                    'critical' => isset($health['critical']) ? (int) $health['critical'] : null, 'href' => '/admin/health.php'],
            ],
        ];
    }
}
