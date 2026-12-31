<?php
/**
 * =====================================================================
 *  /api/v2 Part 2 (cb1, 3 Dec 2026): search, seat hold, price, booking,
 *  booking detail, cancel REQUEST. Switch api_v2_book_on.
 *
 *  Wraps the engine that sells today - no copied money or seat rule:
 *    search   Seats::schedule / availabilityForSchedule, Boarding::*, Fare::dirFares,
 *             BookingService::scheduleFareOverride (read-only; the same candidate
 *             rule as api/search.php: endpoint city or a stop the coach calls at)
 *    hold     Seats::lock / Seats::release with the caller's lock token
 *             (ApiV2::lockToken: the bearer row's, else the session's)
 *    quote    BookingService::priceFor + Fare::quote (api/quote.php's call)
 *    booking  BookingService::create($request, null) - the website checkout's
 *             call (api/book.php) for a signed-in customer: own number, coupon,
 *             COD only where the engine allows it (allow_cod + CodOtp gate)
 *    cancel   TicketRequests::create kind cancel_seats - a REQUEST the owner
 *             settles by hand; the booking itself is never touched.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

// what api/_init.php loads for api/book.php (the engine's listeners may use any of them)
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/notify.php';
require_once INCLUDE_PATH . '/holdrelease.php';

/* ================================================================
 *  Shared helpers (also used by p2_pay.php)
 * ================================================================ */

/** An engine refusal as BOOKING_RULE (or SEAT_TAKEN when it is about a taken seat). */
function v2_p2_rule(Throwable $e, string $field = ''): never
{
    $msg = trim($e->getMessage());
    if (preg_match('/just been taken|currently booking|already been booked|not available any more/i', $msg) === 1) {
        ApiV2::fail('SEAT_TAKEN', $field !== '' ? [$field => mb_substr($msg, 0, 200)] : [], mb_substr($msg, 0, 300));
    }
    $ne = preg_match('/\p{Devanagari}/u', $msg) === 1 ? mb_substr($msg, 0, 300) : '';
    ApiV2::fail('BOOKING_RULE', [], mb_substr($msg, 0, 300), $ne);
}

/**
 * A step AFTER the booking row exists: run it, but a failure is logged and swallowed
 * (returns null) - a created booking must always answer 200 with its PNR.
 */
function v2_p2_soft(string $step, string $pnr, callable $fn): mixed
{
    try {
        return $fn();
    } catch (ApiV2Error $e) {
        throw $e;
    } catch (Throwable $e) {
        Logger::error('API v2 booking: step after create failed', ['step' => $step, 'pnr' => $pnr, 'error' => mb_substr($e->getMessage(), 0, 300)], 'api');
        return null;
    }
}

/** 'SHG-2026-00012' style PNR from the path, or 404. */
function v2_p2_pnr(array $ctx): string
{
    $pnr = strtoupper(Security::clean((string) ($ctx['params']['pnr'] ?? ''), 40));
    if (!Security::isValidPnr($pnr)) {
        ApiV2::fail('NOT_FOUND');
    }
    return $pnr;
}

/**
 * May this caller see / act on this booking? A bearer customer proved the number with a
 * code (same rule as /me/bookings): the account's bookings and the bookings on its number.
 * A cookie customer: Auth::customerMayOpen (this browser booked it, or the verified owner).
 * Staff: bookings.view (a counter clerk stays inside his desk under desk isolation).
 */
function v2_p2_canSee(array $booking, ?array $s): bool
{
    if ($s === null) {
        return false;
    }
    if ($s['kind'] === 'staff') {
        if (!Auth::can('bookings.view')) {
            return false;
        }
        // A counter agent opens only the tickets he sold (admin/booking-view.php's rule).
        $scope = Auth::bookingScopeAdminId();
        if ($scope !== null && (int) ($booking['sold_by_admin_id'] ?? 0) !== $scope) {
            return false;
        }
        return CounterDesk::bookingVisible((int) ($booking['id'] ?? 0), (string) ($booking['pnr'] ?? ''));   // own1: the one rule, old unstamped tickets too
    }
    if ($s['kind'] !== 'customer') {
        return false;
    }
    $contact = (string) ($booking['contact_phone'] ?? '');
    if (ApiV2::$carrier === 'bearer') {
        if ((int) ($booking['user_id'] ?? 0) > 0 && (int) $booking['user_id'] === (int) $s['id']) {
            return true;
        }
        if (isPlaceholderPhone($contact)) {
            return false;
        }
        $mine = normalisePhone((string) Database::scalar('SELECT phone FROM users WHERE id = :id', ['id' => (int) $s['id']], ''));
        return $mine !== '' && $mine === normalisePhone($contact);
    }
    return Auth::customerMayOpen($booking);
}

/** The bookings row of a PNR this caller may see, else 404 (never says whether it exists). */
function v2_p2_ownBooking(array $ctx): array
{
    $b = BookingService::findByPnr(v2_p2_pnr($ctx));
    if ($b === null || !v2_p2_canSee($b, $ctx['subject'])) {
        ApiV2::fail('NOT_FOUND');
    }
    return $b;
}

/** Seat labels from a body / query value (list or "L1,L2"), upper case, de-duplicated. @return list<string> */
function v2_p2_seats(mixed $raw): array
{
    $list = is_array($raw) ? $raw : (is_scalar($raw) ? explode(',', (string) $raw) : []);
    $out = [];
    foreach ($list as $s) {
        if (!is_scalar($s)) {
            continue;
        }
        $s = strtoupper(Security::clean((string) $s, 10));
        if ($s !== '' && !in_array($s, $out, true)) {
            $out[] = $s;
        }
    }
    return $out;
}

/** ap26 (3 Dec 2026): points belong to the account - spent only by a session that proved the
 *  number (bearer, or a cookie session past the WhatsApp code), the sec1 F4 rule. */
function v2_p2_proven(?array $s): bool
{
    if ($s === null || $s['kind'] !== 'customer') {
        return false;
    }
    require_once INCLUDE_PATH . '/customerprofile.php';
    return ApiV2::$carrier === 'bearer' || CustomerProfile::verifiedUserId() === (int) $s['id'];
}

function v2_p2_mode(mixed $raw): ?string
{
    return in_array($raw, ['sharing', 'private'], true) ? (string) $raw : null;
}

/** The schedule row (daily or extra bus) or 404; a blocked departure is not on sale. */
function v2_p2_schedule(int $sid): array
{
    if ($sid <= 0) {
        ApiV2::fail('VALIDATION', ['schedule_id' => 'Give the schedule_id from /search or /seats.']);
    }
    $row = Database::fetch('SELECT * FROM schedules WHERE id = :id', ['id' => $sid]);
    if ($row === null || (int) ($row['is_blocked'] ?? 0) === 1) {
        ApiV2::fail('NOT_FOUND', ['schedule_id' => 'That departure is not on sale.']);
    }
    return $row;
}

/* ================================================================
 *  GET /search?from&to&date
 * ================================================================ */

function v2_search(array $ctx): array
{
    $q = $ctx['query'];
    $from = Security::clean((string) ($q['from'] ?? ''), 80);
    $to   = Security::clean((string) ($q['to'] ?? ''), 80);
    $date = Security::clean((string) ($q['date'] ?? ''), 10);
    if ($from === '' || $to === '') {
        ApiV2::fail('VALIDATION', $from === '' ? ['from' => 'Choose where you board.'] : ['to' => 'Choose where you go.']);
    }
    if (!Security::isValidDate($date)) {
        ApiV2::fail('VALIDATION', ['date' => 'Use YYYY-MM-DD.']);
    }
    $window = bookingWindow();
    if ($date < todayISO() || $date < $window['from']) {
        ApiV2::fail('VALIDATION', ['date' => 'Choose a date from ' . max(todayISO(), $window['from']) . '.']);
    }
    if ($date > $window['to']) {
        ApiV2::fail('VALIDATION', ['date' => 'Booking is open up to ' . $window['to'] . '.']);
    }
    $base = ['date' => $date, 'from' => $from, 'to' => $to];
    if (!Settings::getBool('daily_service_on', true)) {
        return $base + ['service_off' => true, 'note' => Settings::getString('daily_service_note', ''), 'results' => []];
    }

    /* Rupaidiha (India-side border drop) and Nepalgunj are one endpoint (api/search.php). */
    $expand = static function (string $city): array {
        $pair = ['nepalgunj', 'rupaidiha'];
        return in_array(strtolower($city), $pair, true) ? $pair : [strtolower($city)];
    };
    $fromList = $expand($from);
    $toList   = $expand($to);
    $candidates = Database::fetchAll(
        'SELECT r.*, b.bus_name AS bus, b.bus_number AS route_bus_number
           FROM routes r
           LEFT JOIN buses b ON b.id = r.bus_id
          WHERE r.is_active = 1 AND (b.id IS NULL OR b.is_active = 1)
          ORDER BY r.sort_order, r.dep_time'
    );
    $matches = static function (array $route, string $side, array $wanted): bool {
        $col = $side === 'boarding' ? 'from_city' : 'to_city';
        foreach ($wanted as $town) {
            if (strcasecmp((string) $route[$col], $town) === 0 || Boarding::servesTown((int) $route['id'], $side, $town)) {
                return true;
            }
        }
        return false;
    };
    $routes = [];
    foreach ($candidates as $r) {
        if ($matches($r, 'boarding', $fromList) && $matches($r, 'drop', $toList)) {
            $routes[] = $r;
        }
    }
    /* A round-trip rotation route running the searched direction joins the board (api/search.php). */
    $rot = Fleet::rotation();
    if ($rot['enabled'] && $rot['mode'] === 'round_trip') {
        $slotRoutes = [];
        foreach ($rot['routes'] as $pair) {
            $slotRoutes[] = (int) $pair['out'];
            $slotRoutes[] = (int) $pair['back'];
        }
        $wantDir = Fare::isNepalPoint($to) ? 'toNepal' : (Fare::isNepalPoint($from) ? 'toIndia' : '');
        $have = array_map(static fn(array $r): int => (int) $r['id'], $routes);
        foreach ($candidates as $r) {
            $rid = (int) $r['id'];
            if ($wantDir !== '' && in_array($rid, $slotRoutes, true) && !in_array($rid, $have, true) && Fare::routeDir($r) === $wantDir) {
                $routes[] = $r;
            }
        }
    }

    $label = static fn(string $c): string => strcasecmp($c, 'Nepalgunj') === 0 ? 'Rupaidiha' : $c;
    $dirFares = Fare::dirFares();
    $results = [];
    foreach ($routes as $route) {
        $rid = (int) $route['id'];
        $rows = [Seats::schedule($rid, $date)];   // the daily bus row (made on first ask, as api/search.php does)
        foreach (Database::fetchAll("SELECT * FROM schedules WHERE route_id = :r AND travel_date = :d AND slot > 1 AND status = 'scheduled' ORDER BY slot",
            ['r' => $rid, 'd' => $date]) as $extra) {
            $rows[] = $extra;
        }
        foreach ($rows as $sch) {
            if ((int) ($sch['is_blocked'] ?? 0) === 1) {
                continue;
            }
            $slot = max(1, (int) ($sch['slot'] ?? 1));
            $ownTime = $slot > 1 && !empty($sch['dep_time_override']);
            if ($ownTime) {
                $dep = strtotime($date . ' ' . (string) $sch['dep_time_override']);
                $sellable = $dep !== false && $dep > time();
            } else {
                $sellable = Boarding::routeSellable($rid, $date);
            }
            if (!$sellable) {
                continue;
            }
            $a = Seats::availabilityForSchedule((int) $sch['id']);
            $boarding = [];
            foreach (Boarding::stopsFor($rid) as $st) {
                if ($ownTime || Boarding::isOpen($rid, $date, (string) $st['name'])) {
                    $boarding[] = ['name' => (string) $st['name'], 'time' => $st['time'], 'fare' => $st['fare']];
                }
            }
            $drop = [];
            foreach (Boarding::allStopsFor($rid, 'drop') as $st) {
                if (!empty($st['active'])) {
                    $drop[] = ['name' => (string) $st['name'], 'time' => $st['time'] ?? null, 'fare' => $st['fare'] ?? null];
                }
            }
            $dir = Fare::routeDir($route);
            $fareDefault = (float) ($dirFares[$dir] ?? 0);
            $priced = $dir === 'toNepal' ? $boarding : $drop;
            $fareFrom = $priced === [] ? $fareDefault
                : (float) min(array_map(static fn(array $s): float => $s['fare'] !== null && (float) $s['fare'] > 0 ? (float) $s['fare'] : $fareDefault, $priced));
            $override = BookingService::scheduleFareOverride($sch);
            $busRow = (int) ($sch['bus_id'] ?? 0) > 0 ? Database::fetch('SELECT bus_name, bus_number FROM buses WHERE id = :b', ['b' => (int) $sch['bus_id']]) : null;
            $clock = $slot > 1 ? null : Boarding::clockClose($route, $date, 'online');
            $results[] = [
                'schedule_id' => (int) $sch['id'], 'route_id' => $rid, 'route_code' => (string) $route['route_code'],
                'slot' => $slot, 'date' => $date,
                'from' => $label((string) $route['from_city']), 'to' => $label((string) $route['to_city']),
                'dep_time' => substr((string) ($sch['dep_time_override'] ?? $route['dep_time'] ?? ''), 0, 5),
                'arr_time' => (string) ($route['duration_text'] ?? '') === '' ? '' : substr((string) $route['arr_time'], 0, 5),
                'duration' => (string) ($route['duration_text'] ?? ''),
                'coach_type' => Seats::effectiveCoach($sch, $route),
                'bus_name' => (string) ($busRow['bus_name'] ?? ($route['bus'] ?? '')),
                'bus_number' => Fleet::publicNumber((string) ($busRow['bus_number'] ?? ($route['route_bus_number'] ?? ''))),
                'status' => (string) ($sch['status'] ?? 'scheduled'), 'delay_minutes' => (int) ($sch['delay_minutes'] ?? 0),
                'seats_left' => (int) $a['availableCount'], 'total_seats' => (int) $a['total'],
                'fare_default' => $fareDefault, 'fare_override' => $override, 'fare_from' => (float) ($override ?? $fareFrom),
                'currency' => 'INR', 'npr_per_inr' => Settings::getFloat('npr_per_inr', 1.6),
                'sales_closed' => $clock !== null && !empty($clock['closed']),
                'boarding' => $boarding, 'drop' => $drop,
                'hold_minutes' => HoldRelease::lockMinutes(),
            ];
        }
    }
    return $base + ['service_off' => false, 'count' => count($results), 'results' => $results];
}

/* ================================================================
 *  POST /holds   DELETE /holds/{schedule_id}
 * ================================================================ */

function v2_holdCreate(array $ctx): array
{
    $in = ApiV2::body();
    $sch = v2_p2_schedule(ApiV2::int($in, 'schedule_id'));
    $seats = v2_p2_seats($in['seats'] ?? []);
    if ($seats === []) {
        ApiV2::fail('VALIDATION', ['seats' => 'Pick at least one seat.']);
    }
    $mode = v2_p2_mode($in['mode'] ?? null);
    try {
        $r = Seats::lock((int) $sch['id'], $seats, ApiV2::lockToken(), false, $mode);
    } catch (PDOException $e) {
        throw $e;
    } catch (RuntimeException $e) {
        v2_p2_rule($e, 'seats');
    }
    if (!$r['ok']) {
        ApiV2::fail('SEAT_TAKEN', ['seats' => implode(', ', array_map('strval', $r['failed']))]);
    }
    $exp = strtotime((string) $r['expiresAt']);
    return [
        'schedule_id' => (int) $sch['id'],
        'hold_id' => (string) $sch['id'],
        'locked' => array_values(array_map('strval', $r['locked'])),
        'failed' => [],
        'expires_at' => $exp !== false ? date('c', $exp) : null,
        'expires_in' => (int) $r['expiresIn'],
    ];
}

/** Release the caller's own holds on one departure: body/query seats (all of mine when none). */
function v2_holdRelease(array $ctx): array
{
    $sid = (int) ($ctx['params']['schedule_id'] ?? 0);
    if ($sid <= 0 || !Database::exists('SELECT 1 FROM schedules WHERE id = :id', ['id' => $sid])) {
        ApiV2::fail('NOT_FOUND');
    }
    $in = ApiV2::body();
    $seats = v2_p2_seats($in['seats'] ?? ($ctx['query']['seats'] ?? []));
    $token = ApiV2::lockToken();
    if ($seats === []) {
        $n = Database::delete('seat_locks', 'schedule_id = :s AND lock_token = :t', ['s' => $sid, 't' => $token]);
    } else {
        $n = Seats::release($sid, $seats, $token, v2_p2_mode($in['mode'] ?? ($ctx['query']['mode'] ?? null)));
    }
    return ['schedule_id' => $sid, 'released' => $n];
}

/* ================================================================
 *  POST /quote  - the price before booking (api/quote.php's call)
 * ================================================================ */

function v2_quote(array $ctx): array
{
    require_once INCLUDE_PATH . '/couponguard.php';
    $in = ApiV2::body();
    $sch = v2_p2_schedule(ApiV2::int($in, 'schedule_id'));
    $seats = v2_p2_seats($in['seats'] ?? []);
    if ($seats === []) {
        ApiV2::fail('VALIDATION', ['seats' => 'Pick at least one seat.']);
    }
    $coupon = ApiV2::str($in, 'coupon_code', 40);
    if ($coupon !== '' && !CouponGuard::allow($coupon)) {
        ApiV2::fail('RATE_LIMITED', ['coupon_code' => 'Too many promo codes tried. Wait 10 minutes.']);
    }
    $route = Database::fetch('SELECT * FROM routes WHERE id = :id', ['id' => (int) $sch['route_id']]);
    if ($route === null) {
        ApiV2::fail('NOT_FOUND');
    }
    $mode = v2_p2_mode($in['mode'] ?? null);
    $cabin = ($in['cabin'] ?? 'single') === 'double' ? 'double' : 'single';
    $s = $ctx['subject'];
    $phone = $s !== null && $s['kind'] === 'customer'
        ? normalisePhone((string) Database::scalar('SELECT phone FROM users WHERE id = :id', ['id' => (int) $s['id']], ''))
        : normalisePhone(ApiV2::str($in, 'phone', 20));
    $boarding = ApiV2::str($in, 'boarding', 191);
    $drop = ApiV2::str($in, 'drop', 191);
    $price = BookingService::priceFor($route, $sch, $seats, $mode, $cabin, $boarding, $phone, $drop);
    $points = Settings::getBool('api_v2_loyalty_on', false) && v2_p2_proven($s) ? max(0, ApiV2::int($in, 'points')) : 0;
    $user = $s !== null && $s['kind'] === 'customer' ? Auth::userRecord() : null;
    $quote = Fare::quote(
        (float) $price['base'], count($seats),
        (int) ($user['lifetime_points'] ?? 0), $points, (int) ($user['loyalty_points'] ?? 0),
        $coupon, $phone, (int) $route['id'], Fare::departTs($sch, $route), !empty($in['return_seen'])
    );
    $couponOut = null;
    if ($coupon !== '') {
        $c = Fare::couponDiscount($coupon, (float) $price['base'], $phone, (int) $route['id'], Fare::departTs($sch, $route));
        $couponOut = ['code' => strtoupper($coupon), 'ok' => (bool) $c['ok'] && (float) $quote['couponDiscount'] > 0,
            'discount' => (float) $quote['couponDiscount'], 'error' => $c['ok'] ? null : (string) ($c['error'] ?? '')];
    }
    return [
        'schedule_id' => (int) $sch['id'], 'seats' => $seats, 'per_seat' => (float) $price['perSeat'],
        'base' => (float) $quote['base'], 'group_discount' => (float) $quote['groupDiscount'],
        'return_discount' => (float) ($quote['returnDiscount'] ?? 0), 'coupon' => $couponOut,
        'tier_discount' => (float) $quote['tierDiscount'], 'tier' => (string) $quote['tierName'],
        'points_used' => (int) $quote['pointsUsed'], 'points_value' => (float) $quote['pointsValue'],
        'fee' => (float) $quote['fee'], 'tax' => (float) $quote['tax'], 'total' => (float) $quote['total'],
        'currency' => 'INR', 'npr_estimate' => nprEstimate((float) $quote['total']),
        'note' => 'Estimate. The booking answer is the price you pay.',
    ];
}

/* ================================================================
 *  POST /bookings  (Idempotency-Key)
 * ================================================================ */

function v2_bookingCreate(array $ctx): array
{
    require_once INCLUDE_PATH . '/paypage.php';
    $s = $ctx['subject'];
    $in = ApiV2::body();
    $sch = v2_p2_schedule(ApiV2::int($in, 'schedule_id'));
    $seats = v2_p2_seats($in['seats'] ?? []);
    if ($seats === []) {
        ApiV2::fail('VALIDATION', ['seats' => 'Pick at least one seat.']);
    }
    $date = (string) $sch['travel_date'];
    if ($date < todayISO()) {
        ApiV2::fail('VALIDATION', ['schedule_id' => 'That departure is in the past.']);
    }

    /* passengers: the shape api/book.php builds (allow-listed keys, cleaned) */
    $pax = [];
    foreach ((array) ($in['passengers'] ?? []) as $i => $p) {
        if (!is_array($p)) {
            continue;
        }
        $g = (string) ($p['gender'] ?? '');
        $g = ['male' => 'Male', 'female' => 'Female', 'other' => 'Other'][strtolower($g)] ?? null;
        $row = [
            'seat'        => strtoupper(Security::clean((string) ($p['seat'] ?? ''), 10)),
            'name'        => Security::clean((string) ($p['name'] ?? ''), 120),
            'age'         => isset($p['age']) && is_numeric($p['age']) ? (int) $p['age'] : null,
            'gender'      => $g,
            'special'     => in_array($p['special'] ?? '', ['patient', 'senior', 'pregnant'], true) ? $p['special'] : null,
            'idType'      => Security::clean((string) ($p['id_type'] ?? ''), 60),
            'idNum'       => Security::clean((string) ($p['id_num'] ?? ''), 60),
            'nationality' => Security::clean((string) ($p['nationality'] ?? ''), 60),
        ];
        if ($row['name'] === '') {
            ApiV2::fail('VALIDATION', ['passengers' => 'Enter a name for passenger ' . ((int) $i + 1) . '.']);
        }
        $pax[] = $row;
    }

    $c = is_array($in['contact'] ?? null) ? $in['contact'] : [];
    $rawPhone = is_scalar($c['phone'] ?? null) ? (string) $c['phone'] : '';
    $contact = [
        'phone'      => $rawPhone,
        'email'      => is_scalar($c['email'] ?? null) ? (string) $c['email'] : '',
        'idType'     => is_scalar($c['id_type'] ?? null) ? (string) $c['id_type'] : '',
        'idNum'      => is_scalar($c['id_num'] ?? null) ? (string) $c['id_num'] : '',
        'country'    => resolvePhoneCountry(is_scalar($c['country'] ?? null) ? (string) $c['country'] : '', $rawPhone),
        'altPhone'   => is_scalar($c['alt_phone'] ?? null) ? (string) $c['alt_phone'] : '',
        'altCountry' => is_scalar($c['alt_country'] ?? null) ? (string) $c['alt_country'] : '',
    ];
    /* api/book.php 4 Sep / 7 Oct 2026: a signed-in customer books on their own number; "for
       somebody else" keeps the traveller's number and adds the account's as the second one. */
    $me = Database::fetch('SELECT phone, country_code FROM users WHERE id = :id', ['id' => (int) $s['id']]) ?? [];
    $myPhone = normalisePhone((string) ($me['phone'] ?? ''));
    $myCountry = (string) ($me['country_code'] ?? '') === '977' ? 'NP' : 'IN';
    $forOther = !empty($in['for_other']) && Security::isValidPhone(normalisePhone($rawPhone)) && normalisePhone($rawPhone) !== $myPhone;
    if ($myPhone !== '' && $forOther) {
        if (trim($contact['altPhone']) === '') {
            $contact['altPhone'] = $myPhone;
            $contact['altCountry'] = $myCountry;
        }
    } elseif ($myPhone !== '') {
        if (normalisePhone($rawPhone) !== $myPhone || $contact['country'] === '') {
            $contact['country'] = $myCountry;
        }
        $contact['phone'] = $myPhone;
    }

    $agent = ApiV2::str($in, 'agent_code', 20);
    $request = [
        'routeId'         => (int) $sch['route_id'],
        'travelDate'      => $date,
        'scheduleId'      => (int) $sch['id'],
        'seats'           => $seats,
        'passengers'      => $pax,
        'contact'         => $contact,
        'bookingMode'     => v2_p2_mode($in['mode'] ?? null),
        'cabinType'       => ($in['cabin'] ?? null) === 'double' ? 'double' : (isset($in['cabin']) ? 'single' : null),
        'sharingTier'     => is_scalar($in['sharing_tier'] ?? null) ? (string) $in['sharing_tier'] : null,
        'boarding'        => ApiV2::str($in, 'boarding', 191),
        'drop'            => ApiV2::str($in, 'drop', 191),
        'boardingOther'   => ApiV2::str($in, 'boarding_other', 120),
        'dropOther'       => ApiV2::str($in, 'drop_other', 120),
        'originTown'      => ApiV2::str($in, 'origin_town', 80),
        'couponCode'      => ApiV2::str($in, 'coupon_code', 40),
        // points are spent only while api_v2_loyalty_on (the engine's own redemption rule)
        'pointsRequested' => Settings::getBool('api_v2_loyalty_on', false) && v2_p2_proven($ctx['subject'] ?? null) ? max(0, ApiV2::int($in, 'points')) : 0,
        'referralCode'    => strtoupper($agent) === 'OTHER' ? '' : $agent,
        'paymentMethod'   => ($in['payment_method'] ?? '') === 'esewa' ? 'esewa' : 'upi',
        'isCod'           => !empty($in['cod']),
        // P4-5d: the return discount only when the app showed it first (returnSeen)
        'skipReturnDiscount' => empty($in['return_seen']),
        // wx1-a: रू NPR chosen by the customer, under customer_currency_choice_on
        'payCurrency'     => strtoupper(ApiV2::str($in, 'currency', 3)) === 'NPR' && Settings::getBool('customer_currency_choice_on', true) ? 'NPR' : '',
    ];

    /* app1 A3: a customer's own cash booking proves the mobile first (cod_otp_on). A bearer
       customer proved THIS number with the sign-in code (CodOtp::provenBy rule a). */
    $codGate = null;
    if ($request['isCod']) {
        require_once INCLUDE_PATH . '/codotp.php';
        if (ApiV2::$carrier === 'bearer' && normalisePhone((string) $contact['phone']) === $myPhone && CodOtp::on()) {
            $codGate = ['state' => 'proven', 'via' => 'signin'];
        } else {
            $codGate = CodOtp::gate((string) $contact['phone'], (string) $contact['country']);
        }
        if ($codGate['state'] === 'need_otp') {
            ApiV2::fail('COD_OTP_REQUIRED', ['cod' => 'A code was sent to ' . (string) ($codGate['masked'] ?? 'the number') . '. Pay online, or confirm the number on the website.']);
        }
    }

    /* A seat another caller holds or bought: SEAT_TAKEN before the engine (which re-checks
       everything under its own lock; the database UNIQUE(schedule_id, seat_no) is the last word). */
    $a = Seats::availabilityForSchedule((int) $sch['id'], $request['bookingMode'] ?? 'sharing');
    $taken = array_values(array_intersect($seats, array_map('strval', array_merge($a['booked'], $a['locked']))));
    if ($taken !== []) {
        ApiV2::fail('SEAT_TAKEN', ['seats' => implode(', ', $taken)]);
    }

    try {
        $booking = BookingService::create($request, null);
    } catch (PDOException $e) {
        if ((string) $e->getCode() === '23000') {
            ApiV2::fail('SEAT_TAKEN', ['seats' => implode(', ', $seats)]);
        }
        throw $e;
    } catch (ApiV2Error $e) {
        throw $e;
    } catch (RuntimeException $e) {
        v2_p2_rule($e, 'seats');
    }
    $pnr = (string) ($booking['pnr'] ?? '');
    /* The booking exists from here on: every later step is best-effort, so the client always
       gets its PNR (a 5xx would drop the idempotency row and a retry would hit its own seats). */
    v2_p2_soft('remember_pnr', $pnr, static fn () => Auth::rememberOwnPnr($pnr));   // api/book.php 8 Oct 2026
    if ($codGate !== null) {
        v2_p2_soft('cod_stamp', $pnr, static fn () => CodOtp::stamp((int) ($booking['id'] ?? 0), $codGate));
    }
    if (trim((string) $request['referralCode']) === '') {
        v2_p2_soft('admin_alert', $pnr, static function () use ($booking): void {
            require_once INCLUDE_PATH . '/adminalerts.php';
            AdminAlerts::onlineBooking($booking);   // the office bell line, as for a website booking
        });
    }
    $row = v2_p2_soft('reload', $pnr, static fn () => BookingService::findByPnr($pnr)) ?? $booking;
    if ((int) ($row['points_used'] ?? 0) > 0) {
        v2_p2_soft('points_audit', $pnr, static fn () => Logger::audit('api_v2.points_redeem', 'booking', $pnr, null,
            ['points' => (int) $row['points_used'], 'value' => (float) ($row['points_value'] ?? 0)],
            'Loyalty points spent at booking through API v2 (customer #' . (int) $s['id'] . ')'));
    }
    $agentNotice = null;
    if ($request['referralCode'] !== '') {
        $soldBy = (int) ($row['sold_by_admin_id'] ?? 0);
        $label = $soldBy > 0 ? (string) (v2_p2_soft('agent_label', $pnr, static fn () => AgentWallet::agentCodeLabel($soldBy)) ?? '') : '';
        $agentNotice = $soldBy > 0 ? ['applied' => true, 'label' => $label ?: 'Agent code applied'] : ['applied' => false, 'label' => ''];
    }
    $exp = !empty($row['expires_at']) ? strtotime((string) $row['expires_at']) : false;
    require_once __DIR__ . '/p2_pay.php';
    $pay = v2_p2_soft('pay_state', $pnr, static fn () => v2_p2_payState($row));
    return [
        'pnr' => $pnr,
        'status' => (string) $row['status'],
        'total' => (float) $row['total_amount'],
        'currency' => (string) ($row['currency'] ?? 'INR'),
        'fx' => ['currency' => strtoupper(trim((string) ($row['fx_currency'] ?? ''))), 'total' => (float) ($row['fx_total'] ?? 0), 'rate' => (float) ($row['fx_rate'] ?? 0)],
        'is_cod' => (int) ($row['is_cod'] ?? 0) === 1,
        'coupon' => ['code' => $row['coupon_code'] ?? null, 'discount' => (float) ($row['coupon_discount'] ?? 0)],
        'points_used' => (int) ($row['points_used'] ?? 0),
        'expires_at' => $exp !== false ? date('c', $exp) : null,
        'expires_in' => $exp !== false ? max(0, $exp - time()) : null,
        'agent' => $agentNotice,
        'pay' => $pay,   // null only if the pay screen could not be built: GET /payments/{pnr} again
    ];
}

/* ================================================================
 *  GET /bookings/{pnr}
 * ================================================================ */

function v2_bookingGet(array $ctx): array
{
    $b = v2_p2_ownBooking($ctx);
    $detail = BookingService::detail((string) $b['pnr']);
    if ($detail === null) {
        ApiV2::fail('NOT_FOUND');
    }
    require_once __DIR__ . '/p2_pay.php';
    return shg_customer_payload($detail) + ['pay_state' => v2_p2_payState($b)];
}

/* ================================================================
 *  POST /bookings/{pnr}/cancel-request  (Idempotency-Key)
 *  A REQUEST in ticket_requests - the owner settles by hand.
 * ================================================================ */

function v2_cancelRequest(array $ctx): array
{
    require_once INCLUDE_PATH . '/ticketrequests.php';
    $b = v2_p2_ownBooking($ctx);
    $in = ApiV2::body();
    $seats = v2_p2_seats($in['seats'] ?? []);
    $note = ApiV2::str($in, 'reason', 255);
    if (!Security::rateLimit('ticket_request_bk', (string) $b['id'], TicketRequests::RL_BOOKING[0], TicketRequests::RL_BOOKING[1])) {
        ApiV2::fail('RATE_LIMITED');
    }
    try {
        $r = TicketRequests::create($b, [
            'kind' => 'cancel_seats', 'seats' => $seats, 'whole' => $seats === [] ? '1' : '0',
            'note' => $note, 'contact_phone' => ApiV2::str($in, 'contact_phone', 20),
        ], Security::clientIp());
    } catch (TicketRequestRefused $e) {
        if ($e->getCode() === 422) {
            ApiV2::fail('VALIDATION', $e->fields, $e->getMessage());
        }
        ApiV2::fail('CANCEL_REFUSED', ['reason' => $e->reason], $e->getMessage(), $e->getMessage());
    }
    return [
        'request_id' => (int) $r['id'], 'pnr' => (string) $b['pnr'], 'kind' => 'cancel_seats',
        'seats' => $r['seats'] !== null ? explode(',', (string) $r['seats']) : [],
        'status' => 'requested',
        'note_ne' => 'अनुरोध पठाइयो। कार्यालयले फोन वा WhatsApp गर्छ - त्यतिन्जेल टिकट जस्ताको तस्तै रहन्छ।',
        'note_en' => 'Request sent. The office will call or WhatsApp you - your ticket stays as it is until then.',
    ];
}
