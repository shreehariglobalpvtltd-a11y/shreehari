<?php
/**
 * POST /api/search.php  — find buses for a route + date.
 * Body: { from, to, date }
 */

declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/tripstatus.php';

try {
    $from = Security::clean(Response::field('from', ''), 80);
    $to   = Security::clean(Response::field('to', ''), 80);
    $date = Security::clean(Response::field('date', ''), 10);

    if ($from === '' || $to === '') {
        Response::invalid(['from' => 'Choose your route.']);
    }
    if (!Security::isValidDate($date)) {
        Response::invalid(['date' => 'Choose a valid travel date.']);
    }

    // Agent context (owner ask, 3 Sep 2026): a VALID SHG-NNN agent code lets the
    // search surface a bus that has already departed — up to 24h after its
    // scheduled departure — so the agent can still book it from the customer
    // app. Anonymous callers (no / invalid code) keep every refusal below
    // byte-for-byte; the per-route grace test (routeSellableForAgent) bounds
    // how far back an agent can actually reach.
    require_once INCLUDE_PATH . '/agentwallet.php';
    $agentCodeRaw = strtoupper(Security::clean((string) (Response::field('agentCode', '') ?: Response::field('referralCode', '')), 20));
    // SmartBook v5 D1: a typed code alone no longer opens departed buses to a customer session.
    $agentMode    = ($agentCodeRaw !== '' && Auth::isSellingStaff() && AgentWallet::resolveAgentCodeFromString($agentCodeRaw) !== null)
        // Counter mode (3 Sep 2026): signed-in staff who may sell see the same
        // departed-within-24h buses the agent panel does, without typing a code.
        || (Auth::admin() !== null && (Auth::can('bookings.edit') || Auth::can('schedules.edit') || Auth::isSuperadmin()));

    /* wc1 SRV-5 (2 Dec 2026): the sign-in reads above are the last session WRITES this
       answer makes (Auth::admin's last_seen / re-check). Later Auth reads and
       Seats::availability's lock token only read $_SESSION, which stays readable after
       the close - so release the session-file lock and let the app's parallel calls
       (seats, timetable, occupancy) stop queueing behind this one. */
    if (session_status() === PHP_SESSION_ACTIVE && Settings::getBool('api_early_unlock_on', false)) {
        session_write_close();
    }

    if ($date < todayISO() && !$agentMode) {
        Response::invalid(['date' => 'Travel date cannot be in the past.']);
    }

    // Inauguration is 2 Sep 2026 — nothing is sold for earlier travel, and
    // sales stay inside the rolling horizon (both settings-driven).
    $window = bookingWindow();
    if ($date < $window['from'] && !$agentMode) {
        Response::invalid(['date' => 'Booking opens for travel from ' . formatDate($window['from']) . ' — the inaugural departure. Choose a date from there on.']);
    }
    // Selling staff (6 Sep 2026) are not held to the 30-day horizon either —
    // a group booking two months out is recorded at the counter today.
    if ($date > $window['to'] && !Auth::isSellingStaff()) {
        Response::invalid(['date' => 'Booking is currently open up to ' . formatDate($window['to']) . '. Later dates open soon.']);
    }

    Security::requireRateLimit('search', Security::clientIp(), 60, 60);

    /* Master switch (4 Sep 2026): Admin → Buses → "Daily service" OFF empties
       the board for everyone and the app shows the office's note instead of
       "no buses found". Bookings are refused server-side as well. */
    if (!Settings::getBool('daily_service_on', true)) {
        Response::success([
            'date'          => $date,
            'requestedDate' => $date,
            'nextAvailable' => false,
            'from'          => $from,
            'to'            => $to,
            'count'         => 0,
            'results'       => [],
            'serviceOff'    => true,
            'note'          => Settings::getString('daily_service_note', ''),
        ]);
    }

    /* Rupaidiha (the India-side border drop) and Nepalgunj are the SAME
       Nepal-side endpoint of this corridor. The buses are stored as
       Ahmedabad<->Nepalgunj, but the ticketed drop is Rupaidiha and the search
       boxes now say "Rupaidiha", so treat the two names as equivalent when
       matching — a search for either still finds the routes and no booking is
       lost to the label change. */
    $expand = static function (string $city): array {
        $pair = ['nepalgunj', 'rupaidiha'];
        return in_array(strtolower($city), $pair, true) ? $pair : [strtolower($city)];
    };
    $fromList = $expand($from);
    $toList   = $expand($to);
    $params   = [];
    $fromPh   = [];
    $toPh     = [];
    foreach ($fromList as $i => $v) { $k = 'f' . $i; $fromPh[] = ':' . $k; $params[$k] = $v; }
    foreach ($toList as $i => $v)   { $k = 't' . $i; $toPh[]   = ':' . $k; $params[$k] = $v; }

    /* A BOARDING POINT IS A STOP ON THE RUN, NOT A SEPARATE ROUTE.
       Matching only `routes.from_city` meant the daily Gujarat -> Rupaidiha
       coach was findable as "Ahmedabad" and nowhere else, so picking Surat,
       Baroda, S Hari Parking or Nana Chiloda returned NO buses
       even though that same bus stops at every one of them. A town now
       matches a route when it is the endpoint city OR a stop the coach
       actually calls at — boarding side for where you get on, drop side for
       where you get off. Town names are compared through Boarding::townKey(),
       the same normaliser the pickup cut-off uses, so the decorated labels
       ("Mehsana @ 23:00 [...]") still match. */
    // A DEACTIVATED / under-maintenance bus stops selling immediately (Point 3:
    // "changes apply instantly to the customer booking page"). The guard is
    // NULL-safe on purpose: a route with no bus assigned yet (b.id IS NULL) must
    // keep selling — only an EXPLICITLY deactivated bus (is_active = 0) hides
    // its route. A naive `AND b.is_active = 1` would evaluate NULL for every
    // unassigned route and wrongly kill all of them.
    $candidates = Database::fetchAll(
        'SELECT r.*, b.bus_name AS bus, b.bus_number, b.amenities AS bus_amenities
           FROM routes r
           LEFT JOIN buses b ON b.id = r.bus_id
          WHERE r.is_active = 1
            AND (b.id IS NULL OR b.is_active = 1)
          ORDER BY r.sort_order, r.dep_time'
    );

    /** Does this town name an ON stop of the given type on the route? (Admin ON/OFF, 1 Oct 2026) */
    $servesTown = static fn(int $routeId, string $type, string $town): bool => Boarding::servesTown($routeId, $type, $town);

    /** Either endpoint city, or a stop the coach calls at. */
    $matches = static function (array $route, string $side, array $wanted) use ($servesTown): bool {
        $cityCol = $side === 'boarding' ? 'from_city' : 'to_city';
        foreach ($wanted as $town) {
            if (strcasecmp((string) $route[$cityCol], $town) === 0) {
                return true;
            }
            if ($servesTown((int) $route['id'], $side, $town)) {
                return true;
            }
        }
        return false;
    };

    $routes = [];
    foreach ($candidates as $route) {
        if ($matches($route, 'boarding', $fromList) && $matches($route, 'drop', $toList)) {
            $routes[] = $route;
        }
    }

    /* Bus routine (31 Oct 2026): the website searches the corridor as
       "Surat ⇄ Rupaidiha", but BUS 03 starts in Rajkot and never calls at
       Surat, so it could not be found online. A round-trip rotation route
       running the searched DIRECTION joins the board too — on any date only
       that day's bus is unblocked (blocked rows are skipped below), so this
       adds exactly the one coach the routine sends, with its own pickups. */
    $rotNow = Fleet::rotation();
    if ($rotNow['enabled'] && $rotNow['mode'] === 'round_trip') {
        $slotRoutes = [];
        foreach ($rotNow['routes'] as $pair) {
            $slotRoutes[] = (int) $pair['out'];
            $slotRoutes[] = (int) $pair['back'];
        }
        $wantDir = Fare::isNepalPoint($to) ? 'toNepal' : (Fare::isNepalPoint($from) ? 'toIndia' : '');
        $have    = array_map(static fn(array $r): int => (int) $r['id'], $routes);
        foreach ($candidates as $route) {
            $rid = (int) $route['id'];
            if ($wantDir !== '' && in_array($rid, $slotRoutes, true) && !in_array($rid, $have, true)
                && Fare::routeDir($route) === $wantDir) {
                $routes[] = $route;
            }
        }
    }
    unset($params, $fromPh, $toPh);

    /* Display the India-side border endpoint as "Rupaidiha" wherever the
       corridor is named, even though the bus row still stores the onward city
       Nepalgunj. Booking still uses routeId, so this is display-only. */
    $label = static fn(string $c): string => strcasecmp($c, 'Nepalgunj') === 0 ? 'Rupaidiha' : $c;

    /* Build the board for a given travel date. Extracted into a closure so
       Task 1 can call it again for the NEXT available date when the searched
       pickup's departure has already left. $date is the parameter; everything
       else (matched routes, agent mode, the label + rupaidiha helpers) is
       captured unchanged. */
    $buildResults = static function (string $date) use ($routes, $agentMode, $label, $from, $to): array {
        $results = [];

        /* One result card per SCHEDULE ROW (Bus Calendar, 5 Sep 2026): the
           daily bus (slot 1, resolved by route + date exactly as before) and
           any extra buses the office added for the date (slot 2+). $buildOne
           renders one row; the loop after it drives it. */
        $buildOne = static function (array $route, array $schedule) use (&$results, $date, $agentMode, $label, $from, $to): void {
        $routeId  = (int) $route['id'];
        $slot     = max(1, (int) ($schedule['slot'] ?? 1));
        $ownTime  = $slot > 1 && !empty($schedule['dep_time_override']);   // an extra bus with its own departure

        // Admin "block this trip" gate — a schedule row flagged is_blocked
        // never surfaces to customers even though the underlying route is
        // still active. Admin screens (trip-dashboard, trips.php,
        // live-status) still see the row so the block is visible in-house.
        if ((int) ($schedule['is_blocked'] ?? 0) === 1) {
            return;
        }

        $availability = Seats::availability($routeId, $date, 'sharing', (int) $schedule['id']);

        // Only the stops switched ON in Admin -> Routes (1 Oct 2026), each
        // with its own fare (NULL = the direction default).
        $stops = Database::fetchAll(
            'SELECT stop_type, stop_name, landmark, stop_time, latitude, longitude, is_border, is_meal_halt, '
              . (Boarding::hasStopControls() ? 'fare' : 'NULL AS fare') . '
               FROM route_stops WHERE route_id = :r' . Boarding::activeSql() . ' ORDER BY stop_type, sort_order, id',
            ['r' => $routeId]
        );

        $boarding = array_values(array_filter($stops, static fn(array $s): bool => $s['stop_type'] === 'boarding'));
        $drop     = array_values(array_filter($stops, static fn(array $s): bool => $s['stop_type'] === 'drop'));

        /* Today's run keeps selling only the pickups it has not reached yet.
           Offering a departed pickup would take money for a bus that is
           hours down the road. Booking re-checks this independently — the
           browser is never the authority. */
        // Anonymous: drop the pickups the run has already reached. Agent
        // late-booking: keep every pickup (the passenger already boarded
        // somewhere) so the agent can pick the correct one for the ticket.
        if (!$agentMode && !$ownTime) {
            $boarding = array_values(array_filter(
                $boarding,
                static fn(array $s): bool => Boarding::isOpen($routeId, $date, (string) $s['stop_name'])
            ));
        }

        /* Serialize each stop as the canonical single-string label the whole
           downstream pipeline understands: parseBP() in the browser, the
           checkout POST payload, boarding_stop in booking_legs, the ticket
           PDF renderer, WhatsApp/email/ICS templates. The format is:
               "Name · Landmark @ HH:MM [lat,lng]"
           with Landmark, @time and [coords] each optional. Before this fix
           search.php returned raw DB rows (associative objects) which the
           `<option>` fill treated as strings — String({stop_name:...}) →
           "[object Object]" — so the dropdown never held a real value, the
           select posted "" to /book.php, and the ticket PDF fell back to
           routes.from_city ("Surat") and routes.dep_time ("13:00") for a
           passenger who actually boarded Emli Bhupal at 19:00. (SHG-2026-
           00056 · 29 Aug 2026 · owner-reported.) */
        // An extra bus with its own departure shifts every printed pickup
        // time by the same delta (a 21:00 second bus reaches each stop 8h
        // after the 13:00 daily bus does).
        $deltaSec = 0;
        if ($ownTime && !empty($route['dep_time'])) {
            $a = strtotime('2000-01-01 ' . (string) $route['dep_time']);
            $b = strtotime('2000-01-01 ' . (string) $schedule['dep_time_override']);
            if ($a !== false && $b !== false) { $deltaSec = $b - $a; }
        }
        $encodeStop = static function (array $s) use ($deltaSec): string {
            $out = trim((string) ($s['stop_name'] ?? ''));
            $lm  = trim((string) ($s['landmark'] ?? ''));
            if ($lm !== '') {
                $out .= ' · ' . $lm;
            }
            $t = (string) ($s['stop_time'] ?? '');
            if ($t !== '') {
                if ($deltaSec !== 0) {
                    $ts = strtotime('2000-01-01 ' . $t);
                    if ($ts !== false) { $t = date('H:i:s', $ts + $deltaSec); }
                }
                $out .= ' @ ' . substr($t, 0, 5);
            }
            if ($s['latitude'] !== null && $s['longitude'] !== null
                && $s['latitude'] !== '' && $s['longitude'] !== '') {
                $out .= ' [' . (float) $s['latitude'] . ',' . (float) $s['longitude'] . ']';
            }
            return $out;
        };
        /* Per-pickup fares (owner ask, 1 Oct 2026), index-aligned with the
           boarding / drop label lists: the number the office set on that stop
           in Admin -> Routes, or null = the direction default (fareDefault).
           Only the priced side carries them — the boarding stops going to
           Nepal, the drop stops coming back — exactly as Fare::stopFare()
           charges, so the seat page can quote the real price per pickup. */
        $pricedSide    = Fare::routeDir($route) === 'toNepal' ? 'boarding' : 'drop';
        $fareOf        = static fn(array $s): ?float => $s['fare'] !== null && (float) $s['fare'] > 0 ? round((float) $s['fare'], 2) : null;
        $boardingFares = $pricedSide === 'boarding' ? array_map($fareOf, $boarding) : array_fill(0, count($boarding), null);
        $dropFares     = $pricedSide === 'drop' ? array_map($fareOf, $drop) : array_fill(0, count($drop), null);
        $fareDefault   = (float) Fare::dirFares()[Fare::routeDir($route)];
        $priced        = $pricedSide === 'boarding' ? $boardingFares : $dropFares;
        $fareFrom      = $priced === [] ? $fareDefault
            : (float) min(array_map(static fn(?float $f): float => $f ?? $fareDefault, $priced));

        $boarding = array_map($encodeStop, $boarding);
        $drop     = array_map($encodeStop, $drop);

        /* Pick the boarding / drop the customer's SEARCHED town points at —
           the client will auto-select this option so a distracted "Continue"
           tap can't print a wrong pickup on the ticket. Match uses
           Boarding::townKey() (same normaliser the cut-off logic uses) so a
           search for "Ahmedabad" lands on "Emli Bhupal · @ 19:00" and a
           search for "Nana Chiloda" lands on "S Hari Parking, Nana Chiloda".
           -1 means "no explicit match" — the client keeps the browser
           default (first option), same as before. */
        $indexMatching = static function (array $labels, string $wanted): int {
            $target = Boarding::townKey($wanted);
            if ($target === '') {
                return -1;
            }
            foreach ($labels as $i => $label) {
                if (Boarding::townKey((string) $label) === $target) {
                    return $i;
                }
            }
            return -1;
        };
        $boardingIdx = $indexMatching($boarding, $from);
        $dropIdx     = $indexMatching($drop,     $to);

        /* Whether the RUN is over is a separate question from whether this
           list is empty. Most routes here carry no route_stops rows at all,
           so an "empty means departed" test hid 7 of 13 buses on every date.
           routeSellable() falls back to the route's own dep_time when a route
           has no stop rows, and only reports false once the run is genuinely
           past. */
        if ($ownTime) {
            // An extra bus sells until ITS OWN departure (the route's stop
            // cut-offs describe the daily bus).
            $extraDep = strtotime($date . ' ' . (string) $schedule['dep_time_override']);
            $sellable = Auth::isSellingStaff() || ($extraDep !== false && $extraDep > time());
        } else {
            // Staff any-date (6 Sep 2026): the run being over does not hide it
            // from the counter — a late or back-dated ticket is exactly what
            // they are here to record. Cancelled / OFF departures are still
            // filtered out above, and create() refuses them again.
            $sellable = Auth::isSellingStaff()
                || ($agentMode
                    ? Boarding::routeSellableForAgent($routeId, $date)
                    : Boarding::routeSellable($routeId, $date));
        }
        if (!$sellable) {
            return;
        }

        // The coach THIS departure runs: an extra bus, or (31 Oct 2026) the
        // rotation's bus for the daily departure, which need not be the
        // route's default coach.
        $busRow = null;
        if ((int) ($schedule['bus_id'] ?? 0) > 0) {
            $busRow = Database::fetch('SELECT bus_name, bus_number FROM buses WHERE id = :b', ['b' => (int) $schedule['bus_id']]);
        }

        /* Unified TripStatus so the customer results carry the same
           idea of "state" the admin does — but only the safe subset:
           we never leak internal timestamps or post-departure labels
           to the public API. When the derived state falls outside the
           allowed set, expose null and let the client draw a plain
           availability chip. */
        $totalSeats = (int) $availability['total'];
        $availCount = (int) $availability['availableCount'];
        $seatsBooked = max(0, $totalSeats - $availCount);

        // Effective scheduled dep_time: a per-schedule dep_time_override
        // (Phase 5+ delay-workflow reschedule) wins over the printed
        // route timetable. delay_minutes is layered separately by
        // TripStatus::compute() — it stays a distinct delta and is not
        // folded into dep_time here.
        $effDepTime = $schedule['dep_time_override'] ?? ($route['dep_time'] ?? null);

        $stInfo = TripStatus::compute([
            'id'            => (int) $schedule['id'],
            'travel_date'   => $date,
            'dep_time'      => $effDepTime,
            'arr_time'      => $route['arr_time'] ?? null,
            'day_offset'    => (int) ($route['day_offset'] ?? 1),
            'status'        => $schedule['status'] ?? 'scheduled',
            'delay_minutes' => (int) ($schedule['delay_minutes'] ?? 0),
            'delay_note'    => $schedule['delay_note'] ?? null,
            'total_seats'   => $totalSeats,
            'seats_booked'  => $seatsBooked,
        ]);
        $safeStates = [
            TripStatus::STATE_UPCOMING, TripStatus::STATE_DEPARTING,
            TripStatus::STATE_BOARDING, TripStatus::STATE_SOLD_OUT,
            TripStatus::STATE_DELAYED,  TripStatus::STATE_CANCELLED,
        ];
        $publicState = in_array($stInfo['state'], $safeStates, true) ? $stInfo['state'] : null;

        // Belt-and-braces: a sold-out trip must never advertise open
        // seats even if a race between availability() and compute()
        // widened the gap by a berth.
        $seatsLeft = $publicState === TripStatus::STATE_SOLD_OUT ? 0 : $availCount;

        /* 19 Nov 2026 (u9, owner's blueprint "seats-left urgency"): the same availability
           number, no extra query - 1..search_low_seats_at (6) free berths carry the bilingual
           badge text the result card prints. 0 = sold out (its own card state), never "low". */
        $lowAt    = max(0, Settings::getInt('search_low_seats_at', 6));
        $seatsLow = $lowAt > 0 && $seatsLeft > 0 && $seatsLeft <= $lowAt;

        /* 19 Nov 2026 (NP-3, u4 request): the sales closing clock, judged the way
           BookingService::create() judges the sale - a signed-in staff member by their
           role (Boarding::salesChannel, the same answer QuickTicket::clockChannel gives),
           anyone else as an online customer; an extra bus (slot 2+) keeps its own
           departure rule. Display only: the card says 'बुकिङ बन्द · Booking closed 17:00'
           and create() still refuses the sale on its own. */
        $clock       = $slot > 1 ? null
            : Boarding::clockClose($route, $date, Auth::admin() !== null ? Boarding::salesChannel(null) : 'online');
        $salesClosed = $clock !== null && !empty($clock['closed']);

        $results[] = [
            'routeId'      => $routeId,
            'routeCode'    => $route['route_code'],
            'scheduleId'   => (int) $schedule['id'],
            // 1 = the daily bus; 2+ = an extra bus the office added for the
            // date (its own card, its own seats). Clients that don't know the
            // field keep showing the daily bus only.
            'slot'         => $slot,
            'extraBus'     => $slot > 1,
            'from'         => $label((string) $route['from_city']),
            'to'           => $label((string) $route['to_city']),
            'busName'      => $busRow['bus_name'] ?? ($route['bus'] ?? $route['bus_name'] ?? ''),
            // '' until the office enters the real plate (XXXX placeholder).
            'busNumber'    => Fleet::publicNumber($busRow['bus_number'] ?? ($route['bus_number'] ?? '')),
            // This departure's own coach (4 Sep 2026) — an extra bus may run a
            // different layout; identical to the route's type for the daily bus.
            'coachType'    => Seats::effectiveCoach($schedule, $route),
            // Customer-facing depTime uses the effective scheduled time
            // (override wins over the timetable). delay_minutes stays a
            // separate field consumed by the state / delay pill.
            'depTime'      => substr((string) $effDepTime, 0, 5),
            // duration_text '' = arrival deliberately blanked (see the
            // one-daily-bus migration) — show no clock rather than a wrong one.
            'arrTime'      => (string) ($route['duration_text'] ?? '') === '' ? '' : substr((string) $route['arr_time'], 0, 5),
            'duration'     => $route['duration_text'],
            'dayOffset'    => (string) ($route['duration_text'] ?? '') === '' ? 0 : (int) $route['day_offset'],
            'fare'         => (float) $route['base_fare'],
            // Per-departure price (4 Sep 2026): when the office gave THIS bus
            // its own fare on the Bus Calendar, that is the per-seat price the
            // server will charge, and the board must show the same number.
            // 0 = the normal route / direction fare, which is every daily bus.
            'fareOverride' => (float) (BookingService::scheduleFareOverride($schedule) ?? 0),
            'amenities'    => jsonColumn($route['amenities']),
            'crewName'     => $route['crew_name'],
            'crewPhone'    => $route['crew_phone'],
            'seatsLeft'    => $seatsLeft,
            'seatsLow'     => $seatsLow,
            'seatsLowLabel'=> $seatsLow ? 'केवल ' . $seatsLeft . ' सिट बाँकी · Only ' . $seatsLeft . ' seat' . ($seatsLeft === 1 ? '' : 's') . ' left' : '',
            'salesClosed'  => $salesClosed,
            'clockLabel'   => $salesClosed ? (string) $clock['label'] : '',
            'clockReason'  => $salesClosed ? (string) $clock['reason'] : '',
            'totalSeats'   => $totalSeats,
            'boarding'     => $boarding,
            'drop'         => $drop,
            'boardingFares'=> $boardingFares,
            'dropFares'    => $dropFares,
            // Sharing per-seat: the direction default (a stop with no fare of
            // its own) and the lowest pickup fare on this bus ("from ₹…").
            'fareDefault'  => $fareDefault,
            'fareFrom'     => (float) (BookingService::scheduleFareOverride($schedule) ?? $fareFrom),
            'boardingIdx'  => $boardingIdx,
            'dropIdx'      => $dropIdx,
            'status'       => $schedule['status'],
            'delayMinutes' => (int) $schedule['delay_minutes'],
            'state'        => $publicState,
            // The travel date these results are for — usually the searched date,
            // but the NEXT available date when Task 1 rolls a spent departure
            // forward. The client adopts it as Flow.date when the customer picks
            // this bus, so seats + checkout + ticket all use the right date.
            'date'         => $date,
        ];
        };   // end $buildOne

        foreach ($routes as $route) {
            $routeId = (int) $route['id'];
            $buildOne($route, Seats::schedule($routeId, $date));
            // Extra buses the office added for this date (Bus Calendar, 5 Sep 2026).
            $extras = Database::fetchAll(
                "SELECT * FROM schedules WHERE route_id = :r AND travel_date = :d AND slot > 1 AND status = 'scheduled' ORDER BY slot",
                ['r' => $routeId, 'd' => $date]
            );
            foreach ($extras as $extra) {
                $buildOne($route, $extra);
            }
        }
        return $results;
    };

    // Board for the date the customer actually searched.
    $results = $buildResults($date);

    /* SURAT 24×7 (Task 1). If an anonymous customer searched a pickup whose
       departure has ALREADY left for the requested date, don't hand them an
       empty board — roll forward to the next date this daily service runs and
       flag it as the "next available departure" (next day, same 1 PM slot). No
       booking gate is weakened: the effective travel date is a future one whose
       cut-off passes naturally. The agent "book a departed bus with a code" path
       is untouched — it keeps every pickup and never rolls forward. */
    $nextAvailable = false;
    $effectiveDate = $date;
    $nextRouteId   = 0;   // P4-2f: the bus the board rolled to, for the stop's own time
    if (!$agentMode) {
        $fromOpenToday = false;
        foreach ($routes as $route) {
            if (Boarding::isOpen((int) $route['id'], $date, $from)) { $fromOpenToday = true; break; }
        }
        if (!$fromOpenToday) {
            $probe = $date;
            for ($i = 0; $i < 35; $i++) {
                $probe = addDaysISO($probe, 1);
                if ($probe > $window['to']) { break; }
                $anyOpen = false;
                $openId  = 0;
                foreach ($routes as $route) {
                    if (Boarding::routeSellable((int) $route['id'], $probe)
                        && Boarding::isOpen((int) $route['id'], $probe, $from)) { $anyOpen = true; $openId = (int) $route['id']; break; }
                }
                if ($anyOpen) {
                    $rolled = $buildResults($probe);
                    if ($rolled !== []) {
                        $results       = $rolled;
                        $nextAvailable = true;
                        $effectiveDate = $probe;
                        /* Prefer a bus that is really on the rolled board (an
                           extra/rotation route can be blocked that day). */
                        $onBoard = array_map(static fn(array $r): int => (int) $r['routeId'], $rolled);
                        $nextRouteId = in_array($openId, $onBoard, true) ? $openId : (int) ($onBoard[0] ?? $openId);
                    }
                    break;
                }
            }
        }
    }

    /* P4-2f (16 Nov 2026): the searched stop's own pickup time on the bus the board
       rolled to ('HH:MM'), so the banner stops saying 1:00 PM for Rupaidiha (18:00)
       and every later Gujarat pickup. '' when nothing rolled or no time is known. */
    $nextTime = '';
    if ($nextAvailable && $nextRouteId > 0) {
        $tm = Boarding::timeForStop($nextRouteId, $from);
        if ($tm !== null && preg_match('/^\d{2}:\d{2}/', $tm) === 1) {
            $nextTime = substr($tm, 0, 5);
        }
    }

    Response::success([
        'date'              => $effectiveDate,
        'requestedDate'     => $date,
        'nextAvailable'     => $nextAvailable,
        'nextAvailableStop' => $nextAvailable ? $from : '',
        'nextAvailableTime' => $nextTime,
        'from'              => $from,
        'to'                => $to,
        'count'             => count($results),
        'results'           => $results,
    ]);
} catch (Throwable $e) {
    Response::serverError($e);
}
