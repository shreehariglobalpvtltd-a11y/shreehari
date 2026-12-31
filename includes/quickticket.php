<?php
/**
 * =====================================================================
 *  QuickTicket — name + mobile in, confirmed ticket out (6 Sep 2026).
 *
 *  Owner ask: "only name and phone number, then in 30 seconds the ticket
 *  is automatic — analyse everything, make the PNG, send it on WhatsApp".
 *
 *  This class is the ANALYSE step. It decides, from the server's own data
 *  and clock, everything a checkout normally asks the customer:
 *
 *    • which bus      — the next catchable departure (today while a pickup
 *                        is still ahead, else the next running date), in
 *                        the desk's direction, or the soonest of the two
 *    • which pickup   — the desk's own town when the run calls there
 *                        (the value the desk sends, else the
 *                        quick_ticket_default_boarding setting), else the
 *                        first pickup still ahead
 *    • which seat     — the best free berth: lower deck first, women-only
 *                        berths kept for women, a shared cabin never mixed
 *                        against the gender rule, a party kept together
 *    • what it costs  — the same direction fare / per-bus override and
 *                        Fare::quote() the checkout charges
 *
 *  The SELL step is deliberately thin: it hands that plan to
 *  BookingService::create() with a $seller context — the ONE booking path
 *  every role shares — so double-booking protection, the gender lock,
 *  ticket issue, wallet accrual, the audit row and the WhatsApp / e-mail
 *  fan-out (EventBus 'booking.approved' → Notify::bookingConfirmed) are
 *  byte-for-byte what a counter sale gets. Nothing here writes a booking
 *  row itself. After the sale the PNG is rendered right away so the desk
 *  sees the ticket, and the WhatsApp outcome is read back from Notify's
 *  per-request journal so the screen can say "sent", or hand the clerk a
 *  one-tap click-to-chat link while the WhatsApp sender's KYC is pending.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/fare.php';
require_once __DIR__ . '/seats.php';
require_once __DIR__ . '/boarding.php';
require_once __DIR__ . '/qr.php';
require_once __DIR__ . '/pdf.php';
require_once __DIR__ . '/ticket.php';
require_once __DIR__ . '/ticketactions.php';
require_once __DIR__ . '/agentwallet.php';
require_once __DIR__ . '/booking.php';
require_once __DIR__ . '/notify.php';

/**
 * The fresh plan no longer matches what the passenger's card showed. Carries
 * the fresh plan so the app can re-render it and ask for one more tap.
 */
final class QuickTicketPlanChanged extends RuntimeException
{
    /** @var array<string, mixed> */
    public array $plan;

    /** @param array<string, mixed> $plan */
    public function __construct(string $message, array $plan)
    {
        parent::__construct($message);
        $this->plan = $plan;
    }
}

/**
 * tix1 (24 Dec 2026): the second tap after a lost answer. This BROWSER already holds a live ticket for the same bus and
 * day (its own session's PNR list, Auth::ownPnrs) - the card opens that ticket instead of refusing. Never thrown for a
 * booking somebody else made: rule R5, a PNR is told only to its holder.
 */
final class QuickTicketAlreadyYours extends RuntimeException
{
    public string $pnr;

    public function __construct(string $pnr)
    {
        parent::__construct('तपाईंको टिकट पहिल्यै बनेको छ · Your ticket is already made — PNR ' . $pnr);
        $this->pnr = $pnr;
    }
}

/** sf1: nothing was sold and nothing is stored; the desk can put it right and press again. */
final class PosRetry extends RuntimeException
{
    /** @param array<string,mixed> $data */
    public function __construct(public readonly string $why, string $message, public readonly array $data = [])
    {
        parent::__construct($message);
    }
}

final class QuickTicket
{
    /** Stamped into the payment note so the register can tell these sales apart. */
    public const NOTE = 'Quick Ticket';
    /** adv1: the refusal when a part payment is asked where it is not open (Nepal number / Nepal -> India). */
    public const ADV_ONLY = 'अग्रिम भुक्तानी भारतको नम्बरबाट, गुजरात → नेपाल यात्रामा मात्र · Part payment is only for India numbers, Gujarat → Nepal.';

    /** Stamped into the cancel reason by customerUndo(). */
    public const UNDO_NOTE = 'Undo (Quick Ticket)';

    /** How many days ahead the automatic date looks for a running departure. */
    private const LOOKAHEAD_DAYS = 14;

    /** Nepal-side town keys — a route ending at one of these is the outbound (toNepal) run. */
    private const NEPAL_KEYS = ['rupaidiha', 'nepalgunj', 'nepalganj', 'kohalpur', 'jamunaha', 'kathmandu', 'nepal'];

    /* =================================================================
     *  Routes
     * ================================================================= */

    /**
     * Active routes on an active (or not yet assigned) bus, each tagged with
     * its direction. Same NULL-safe bus guard as api/search.php: only an
     * explicitly deactivated bus hides its route.
     *
     * @return list<array<string, mixed>>
     */
    public static function routes(): array
    {
        $rows = Database::fetchAll(
            'SELECT r.*, b.bus_name AS bus, b.bus_number
               FROM routes r
          LEFT JOIN buses b ON b.id = r.bus_id
              WHERE r.is_active = 1
                AND (b.id IS NULL OR b.is_active = 1)
           ORDER BY r.sort_order, r.dep_time, r.id'
        );
        foreach ($rows as &$r) {
            $r['direction'] = self::directionOf($r);
        }
        unset($r);

        return $rows;
    }

    /** 'toNepal' (Gujarat → Rupaidiha) or 'toIndia' (the return run). */
    public static function directionOf(array $route): string
    {
        $to = (string) ($route['to_city'] ?? '');
        if (Fare::isNepalPoint($to)) {
            return 'toNepal';
        }
        $key = Boarding::townKey($to);
        foreach (self::NEPAL_KEYS as $k) {
            if ($key !== '' && str_contains($key, $k)) {
                return 'toNepal';
            }
        }

        return 'toIndia';
    }

    public static function directionLabel(string $direction): string
    {
        return $direction === 'toNepal'
            ? 'Going to Nepal · Gujarat → Rupaidiha'
            : 'Returning · Rupaidiha → Gujarat';
    }

    /* =================================================================
     *  Analyse
     * ================================================================= */

    /**
     * The departure, pickup, seats and fare a name + mobile ticket would be
     * sold on right now. Read-only apart from the schedule row that
     * Seats::schedule() materialises (exactly what a search does).
     *
     * @param array<string, mixed> $opts
     *   direction  'toNepal' | 'toIndia' | '' (auto)
     *   date       'Y-m-d' | '' (auto: today while catchable, else the next running day)
     *   boarding   a town / stop label the desk prefers, '' = setting, then first pickup ahead
     *   seats      how many berths (1 … counter_max_seats_per_booking)
     *   gender     'Male' | 'Female' | 'Other' | null
     *   exclude    seat ids to skip (a retry after a lost race)
     * @return array<string, mixed>
     * @throws RuntimeException with a desk-safe message when nothing can be sold
     */
    /**
     * 19 Nov 2026 (NP-3 fix): which sales-clock channel a plan() caller is.
     * An explicit opts['channel'] wins; a customer is 'online'; a seller id or a
     * signed-in admin is judged by its role; a staff caller with neither (a
     * WhatsApp / AI staff path, no web session) is 'staff', never 'online'.
     *
     * @param array<string, mixed> $opts
     */
    public static function clockChannel(array $opts, bool $customer): string
    {
        $explicit = (string) ($opts['channel'] ?? '');
        if (in_array($explicit, ['online', 'whatsapp', 'ai', 'agent', 'counter', 'staff', 'office'], true)) {
            return $explicit;
        }
        if ($customer) {
            return 'online';
        }
        $sellerId = (int) ($opts['sellerId'] ?? 0);
        if ($sellerId > 0) {
            return Boarding::salesChannel($sellerId);
        }
        $admin = class_exists('Auth') ? Auth::admin() : null;
        if ($admin !== null && (string) ($admin['role'] ?? '') !== '') {
            return Boarding::salesChannel(null);
        }
        return 'staff';
    }

    public static function plan(array $opts = []): array
    {
        if (!Settings::getBool('daily_service_on', true)) {
            $note = trim(Settings::getString('daily_service_note', ''));
            throw new RuntimeException(
                'Booking is paused — the daily service is switched off. / बुकिङ अहिले बन्द छ — दैनिक सेवा रोकिएको छ।'
                . ($note !== '' ? ' ' . $note : '')
            );
        }

        /* Customer mode (6 Sep 2026, "Quick Ticket for everyone"): the same
           analyse step a passenger runs from the app. It keeps the public
           caps the checkout has — max_seats_per_booking, today-onwards,
           the rolling horizon, never a departed run — so the plan can only
           ever propose what BookingService::create() would accept from a
           customer. Staff keep the counter caps and any-date rules. */
        $customer  = !empty($opts['customer']);
        $direction = in_array($opts['direction'] ?? '', ['toNepal', 'toIndia'], true) ? (string) $opts['direction'] : '';
        $wantDate  = Security::isValidDate((string) ($opts['date'] ?? '')) ? (string) $opts['date'] : '';
        $wantStop  = trim((string) ($opts['boarding'] ?? ''));
        if ($wantStop === '' && $customer) {
            /* One-click Quick Ticket (owner ask, 6 Sep 2026): a passenger's
               card comes up pre-filled with the company's own yard — S Hari
               Parking, Nana Chiloda, where 36 of 70 verified customer tickets
               board. A SEPARATE setting from the desks' default, so a Surat
               or Mehsana counter keeps its "first pickup ahead" behaviour. */
            $wantStop = trim(Settings::getString('quick_ticket_customer_boarding', 'S Hari Parking'));
        }
        if ($wantStop === '') {
            $wantStop = trim(Settings::getString('quick_ticket_default_boarding', ''));
        }
        $maxSeats = BookingService::maxSeatsFor(!$customer);   // one definition
        $count    = max(1, min((int) ($opts['seats'] ?? 1), $maxSeats));
        if ($customer && $wantDate !== '') {
            $window = bookingWindow();
            if ($wantDate < todayISO()) {
                throw new RuntimeException('Choose today or a later date. / आज वा पछिको मिति छान्नुहोस्।');
            }
            if ($wantDate > $window['to']) {
                throw new RuntimeException('Booking is open up to ' . formatDate($window['to']) . ' for now. / अहिले ' . formatDate($window['to']) . ' सम्म मात्र बुकिङ खुला छ।');
            }
        }
        $gender   = in_array($opts['gender'] ?? '', ['Male', 'Female', 'Other'], true) ? (string) $opts['gender'] : null;
        $exclude  = array_values(array_unique(array_map(
            static fn($s): string => strtoupper(trim((string) $s)),
            (array) ($opts['exclude'] ?? [])
        )));
        // Berths to try FIRST when free — "same as last time" (SHG AI BRAIN Phase 2,
        // 10 Sep 2026). Every seat rule still applies; an unavailable preference is skipped.
        $prefer   = array_values(array_unique(array_map(
            static fn($s): string => strtoupper(trim((string) $s)),
            (array) ($opts['prefer'] ?? [])
        )));

        /* sf1 (27 Dec 2026, owner: "sit number ma thichera ticket"): the POS sells the berths that were tapped, on that very bus. */
        $pin = is_array($opts['pin'] ?? null) && !$customer ? $opts['pin'] : null;
        $routes = self::routes();
        if ($pin !== null) {
            $pinRow = Seats::scheduleById((int) ($pin['scheduleId'] ?? 0));
            $routes = array_values(array_filter($routes, static fn(array $r): bool => (int) $r['id'] === (int) $pinRow['route_id']));
            $wantDate  = (string) $pinRow['travel_date'];
            $direction = '';
            $pin['row'] = $pinRow;
        }
        if ($routes === []) {
            throw new RuntimeException('No active bus to sell on. / बिक्रीका लागि कुनै बस सक्रिय छैन।');
        }
        /* ob1 (owner 5 Dec 2026): "Nepal bata kholexi Nepal -> India, India bata kholexi India -> Nepal;
           najik ko thau; default = badi aamdani hune thau". A passenger card with no pickup of its own
           (`auto`) may send where the phone is (`near` = "lat,lng"): with no direction chosen, the route
           whose pickup is nearest decides it, and the pickup itself is the nearest stop (within
           quick_ticket_near_km), else the stop that earned the most in 90 days. Switch: quick_ticket_auto_pick_on. */
        $hint = ['auto' => false, 'near' => null];
        if ($customer && trim((string) ($opts['boarding'] ?? '')) === '' && Settings::getBool('quick_ticket_auto_pick_on', true)) {
            $hint = ['auto' => true, 'near' => self::nearFrom((string) ($opts['near'] ?? ''))];
            /* the phone's pickup decides the direction only when one is close (quick_ticket_near_dir_km,
               150): Delhi is India -> Nepal even though Rupaidiha is its nearest pickup. A direction the
               card only guessed from the time zone (`dirAuto`) gives way; one the passenger tapped never. */
            if ($hint['near'] !== null && ($direction === '' || !empty($opts['dirAuto']))) {
                $nd = self::nearestDirection($routes, $hint['near'], (float) max(20, Settings::getInt('quick_ticket_near_dir_km', 150)));
                if ($nd !== '') {
                    $direction = $nd;
                }
            }
        }
        $hint['drop'] = $customer ? trim((string) ($opts['drop'] ?? '')) : '';   // ls1: where a passenger to India gets down
        /* 19 Nov 2026 (NP-3): the sales closing clock (Boarding::clockClose) is
           judged per channel: a passenger is 'online' (a WhatsApp / AI caller may
           say so), staff by their own role (sellerId, else the session).
           A staff caller with NEITHER (the WhatsApp agent desk, the AI staff
           tools, TicketBot on WhatsApp) is a seller, never 'online': it is
           judged as 'staff' (r7's "all" time applies, r2's online-only time
           does not) and BookingService::create() still judges the real role. */
        $channel = self::clockChannel($opts, $customer);

        // Every candidate route's next departure, seats included.
        $options = [];
        $why     = [];
        foreach ($routes as $route) {
            if ($direction !== '' && $route['direction'] !== $direction) {
                continue;
            }
            try {
                $opt = self::nextDeparture($route, $wantDate, $wantStop, $count, $gender, $exclude, $customer, $prefer,
                                           normalisePhone((string) ($opts['phone'] ?? '')), $channel, $hint, $pin);
            } catch (PosRetry $e) {
                throw $e;              // sf1: the tapped berth itself says no - never another bus instead
            } catch (RuntimeException $e) {
                $why[] = $e->getMessage();
                continue;
            }
            if ($opt !== null) {
                $options[] = $opt;
            }
        }
        if ($options === []) {
            throw new RuntimeException($why !== []
                ? $why[0]
                : 'No departure can be sold right now. / अहिले कुनै बस बिक्रीमा छैन।');
        }

        /* Which one: the desk's own pickup wins (a Rupaidiha desk sells the
           return bus, a Mehsana desk the outbound one), then the soonest
           boarding time. With an explicit direction there is one route. */
        usort($options, static function (array $a, array $b): int {
            if ($a['matchedDesk'] !== $b['matchedDesk']) {
                return $a['matchedDesk'] ? -1 : 1;
            }
            return ($a['boardingTs'] ?? PHP_INT_MAX) <=> ($b['boardingTs'] ?? PHP_INT_MAX);
        });
        $pick = $options[0];

        $pick['alternatives'] = [];
        foreach (array_slice($options, 1) as $alt) {
            $pick['alternatives'][] = [
                'direction'    => $alt['direction'],
                'label'        => self::directionLabel($alt['direction']),
                'route'        => $alt['from'] . ' → ' . $alt['to'],
                'date'         => $alt['date'],
                'dateLabel'    => $alt['dateLabel'],
                'depTime'      => $alt['depTime'],
                'boardingName' => $alt['boardingName'],
                'boardingTime' => $alt['boardingTime'],
                'seatsLeft'    => $alt['seatsLeft'],
            ];
        }
        // Directions the desk can switch to — both, when both runs are active.
        $pick['directions'] = array_values(array_unique(array_map(
            static fn(array $r): string => (string) $r['direction'],
            $routes
        )));
        // The dates a passenger may pick (the app's date control): today up to
        // the rolling horizon. Staff are not bound by it (any-date rule).
        $window          = bookingWindow();
        $pick['today']   = todayISO();
        $pick['window']  = ['from' => max((string) $window['from'], todayISO()), 'to' => (string) $window['to']];
        $pick['customer'] = $customer;

        return $pick;
    }

    /**
     * ONE route's next sellable departure, with the pickup and seats chosen.
     * Null when nothing inside the lookahead runs; throws only for an
     * explicit date that cannot be sold (so the desk gets the reason).
     */
    /* 16 Nov 2026 (P4-5d): $phone is the passenger's mobile, so the plan's fare is priced
       exactly like the sale (fareFor's per-passenger rules: offer limits, the return-journey
       discount). It was read from an $opts this function never had, so it was always ''. */
    private static function nextDeparture(array $route, string $wantDate, string $wantStop, int $count, ?string $gender, array $exclude, bool $customer = false, array $prefer = [], string $phone = '', string $channel = '', array $hint = [], ?array $pin = null): ?array
    {
        $coords   = self::stopCoords((int) $route['id']);   // ob1: stop name => [lat, lng]
        $clockNote = null;   // why today's bus was skipped by the sales closing clock
        $fullNote  = null;   // tix1: the first day skipped because this party did not fit
        $clockSoon = null;   // wx6: today's bus is still on sale - when its clock closes (shown before it does)
        $routeId  = (int) $route['id'];
        $today    = todayISO();
        $now      = Boarding::$soldAt ?? time();
        $stops    = Boarding::stopsFor($routeId);
        $openFrom = Settings::getString('booking_open_from', '2026-09-02');

        if ($wantDate !== '') {
            $dates = [$wantDate];
        } else {
            $dates = [];
            for ($i = 0; $i <= self::LOOKAHEAD_DAYS; $i++) {
                $dates[] = addDaysISO($today, $i);
            }
        }

        foreach ($dates as $date) {
            // Before the inaugural departure is not a booking, it is fiction — create() refuses it too.
            if (Security::isValidDate($openFrom) && $date < $openFrom) {
                if ($wantDate !== '') {
                    throw new RuntimeException('No service ran before ' . formatDate($openFrom) . ' — the inaugural departure.');
                }
                continue;
            }
            try {
                $schedule = $pin !== null ? $pin['row'] : Seats::schedule($routeId, $date);
            } catch (Throwable $e) {
                continue;
            }
            // Per-date OFF / cancelled: never offered (the checkout refuses them anyway).
            if ((int) ($schedule['is_blocked'] ?? 0) === 1 || (string) ($schedule['status'] ?? '') === 'cancelled') {
                if ($wantDate !== '') {
                    throw new RuntimeException('This bus is not running on ' . formatDate($date) . ' (cancelled / OFF). / ' . formatDate($date) . ' मा यो बस चल्दैन।');
                }
                continue;
            }
            /* 19 Nov 2026 (NP-3): today's bus closed by the clock for this channel -
               'बुकिङ बन्द · Booking closed 17:00' up front, never a failure at pay. */
            if ($channel !== '') {
                $clock = Boarding::clockClose($route, $date, $channel);
                /* tc1b: the seller's own counter (desk SRT 15:00, NPJ 18:00 Nepal) closes today's bus */
                if (($clock === null || !$clock['closed']) && !$customer && $channel !== 'office' && method_exists('Boarding', 'deskClose')) {
                    $deskSeller = (int) ($opts['sellerId'] ?? 0);
                    if ($deskSeller <= 0 && class_exists('Auth')) {
                        $deskSeller = (int) (Auth::admin()['id'] ?? 0);
                    }
                    $desk = Boarding::deskClose($deskSeller, $route, $date, $now);
                    if ($desk !== null && $desk['closed']) {
                        $clock = ['closed' => true, 'label' => 'काउन्टर बन्द · Counter closed ' . $desk['at'], 'at' => $desk['at'], 'tz' => $desk['tz'], 'reason' => $desk['reason'], 'closesAt' => $desk['closesAt']];
                    }
                }
                if ($clock !== null && $clock['closed']) {
                    if ($wantDate !== '') {
                        throw new RuntimeException($clock['reason']);
                    }
                    $clockNote = ['label' => $clock['label'], 'at' => $clock['at'], 'tz' => $clock['tz'], 'reason' => $clock['reason']];
                    continue;
                }
                if ($clock !== null && !$clock['closed']) {
                    /* 25 Nov 2026 (wx6, owner: "nepal ko samay anusaar saanjh 5 baje booking band"):
                       say it BEFORE it closes - the card counts down the last hour. */
                    $zoneNe = $clock['tz'] === 'Asia/Kathmandu' ? 'नेपाली समय' : ($clock['tz'] === 'Asia/Kolkata' ? 'भारतीय समय' : $clock['tz']);
                    $zoneEn = $clock['tz'] === 'Asia/Kathmandu' ? 'Nepal time' : ($clock['tz'] === 'Asia/Kolkata' ? 'India time' : $clock['tz']);
                    $clockSoon = ['at' => $clock['at'], 'tz' => $clock['tz'], 'closesAt' => $clock['closesAt'],
                        'label' => 'आजको बसको बुकिङ ' . $clock['at'] . ' (' . $zoneNe . ') मा बन्द हुन्छ · Booking for today’s bus closes at ' . $clock['at'] . ' ' . $zoneEn];
                }
            }
            $depTime = !empty($schedule['dep_time_override'])
                ? (string) $schedule['dep_time_override']
                : (string) ($route['dep_time'] ?? '');

            /* Pickups still ahead of the clock. Today that is a real filter; a
               future date keeps every stop. An EXPLICIT date keeps every stop
               as well — staff record a passenger who already boarded, and
               create() lifts the cut-off for selling staff. */
            $list = [];
            foreach ($stops as $s) {
                $t  = ($s['time'] !== null && $s['time'] !== '') ? (string) $s['time'] : $depTime;
                $ts = $t !== '' ? strtotime($date . ' ' . $t) : false;
                // 16 Nov 2026: the same clock BookingService::create() judges by (a past-midnight
                // pickup is the next day; a retimed slot-1 bus moves every stop)
                if ((int) ($route['id'] ?? 0) > 0 && method_exists('Boarding', 'stopAt')) {
                    $at = Boarding::stopAt((int) $route['id'], $date, (string) $s['name']);
                    if ($at !== null) {
                        $ts = $at;
                    }
                }
                $list[] = ['name' => (string) $s['name'], 'time' => $t, 'ts' => $ts === false ? null : $ts];
            }
            if ($list === [] && $depTime !== '') {
                // A route with no stop rows: its own origin + departure time.
                $ts     = strtotime($date . ' ' . $depTime);
                $list[] = ['name' => (string) ($route['from_city'] ?? ''), 'time' => $depTime, 'ts' => $ts === false ? null : $ts];
            }
            /* Plan / sale parity (one-click, 6 Sep 2026): a passenger's card
               must never offer a pickup BookingService::create() then refuses
               — create() closes each stop boarding_cutoff_minutes before its
               time (Boarding::status), so the customer plan closes it at the
               same minute. Staff keep the plain "still ahead" rule (their
               any-date path lifts the cut-off anyway). */
            $closeBy  = $customer ? Boarding::cutoffMinutes() * 60 : 0;
            /* tc1 (6 Dec 2026): a town with its own counter closing time (NPJ 18:00
               Nepal, AMD 22:00, Surat 15:00) is on sale until exactly then, for the
               customer and the desk alike - create() judges it the same way. The
               office (superadmin / manager) keeps the plain rule. */
            $useTown  = $channel !== 'office' && method_exists('Boarding', 'townClose');
            $ahead    = array_values(array_filter($list, static function (array $s) use ($closeBy, $now, $useTown, $date): bool {
                // tc1b: never after the bus has left the stop (customer: minus the cut-off)
                $town = $useTown ? Boarding::townClose((string) $s['name'], $date, $now, $s['ts'] !== null ? (int) $s['ts'] - $closeBy : null) : null;
                if ($town !== null) {
                    return !$town['closed'];
                }
                return $s['ts'] === null || ($s['ts'] - $closeBy) > $now;
            }));
            $departed = false;
            if ($ahead === []) {
                if ($wantDate === '') {
                    continue;          // the whole run is past — look at the next day
                }
                if ($customer) {
                    // A passenger cannot book a bus that has already left (create() refuses it too).
                    throw new RuntimeException('The bus for ' . formatDate($date) . ' has already left — choose a later date. / ' . formatDate($date) . ' को बस गइसक्यो — पछिको मिति छान्नुहोस्।');
                }
                $ahead    = $list;     // explicit date: the desk knows what it is recording
                $departed = true;
            }
            if ($ahead === []) {
                continue;
            }

            // The pickup: the desk's own town when the run calls there, else the first still ahead.
            $chosen  = null;
            $pickWhy = '';
            $nearKm  = null;
            if (!empty($hint['auto']) && $customer) {
                // ob1: the nearest stop still ahead, when the phone is close enough to one
                if (is_array($hint['near'] ?? null)) {
                    $best = null;
                    foreach ($ahead as $s) {
                        if (!isset($coords[$s['name']])) {
                            continue;
                        }
                        $km = self::km($hint['near'], $coords[$s['name']]);
                        if ($best === null || $km < $best) {
                            $best   = $km;
                            $chosen = $s;
                        }
                    }
                    if ($chosen !== null && $best > (float) max(5, Settings::getInt('quick_ticket_near_km', 120))) {
                        $chosen = null;
                    }
                    if ($chosen !== null) {
                        $pickWhy = 'near';
                        $nearKm  = round((float) $best, 1);
                    }
                }
                // ob1: else the stop that earned the most (90 days) among those still ahead
                if ($chosen === null) {
                    $pop  = self::popularStops($routeId);
                    $bestAmt = 0.0;
                    foreach ($ahead as $s) {
                        $amt = 0.0;
                        foreach ($pop as $label => $sum) {
                            if (self::stopMatches($s['name'], (string) $label)) {
                                $amt += $sum;
                            }
                        }
                        if ($amt > $bestAmt) {
                            $bestAmt = $amt;
                            $chosen  = $s;
                        }
                    }
                    if ($chosen !== null) {
                        $pickWhy = 'popular';
                    }
                }
            }
            if ($chosen === null && $wantStop !== '') {
                // Staff may name a pickup the bus has already passed (a late or
                // paper ticket from Surat after 13:00); create() lets staff past the cut-off.
                foreach (($customer ? $ahead : $list) as $s) {
                    if (self::stopMatches($s['name'], $wantStop)) {
                        $chosen = $s;
                        break;
                    }
                }
            }
            /* ob1: a 'popular' pick ranks like before (only when it is also the default stop), so a
               card with no direction still prefers the run that calls at the company's own yard */
            $matchedDesk = $chosen !== null && ($pickWhy !== 'popular'
                || ($wantStop !== '' && self::stopMatches($chosen['name'], $wantStop)));
            if ($chosen !== null && $pickWhy === '' && $customer) {
                $pickWhy = !empty($hint['auto']) ? 'default' : 'asked';
            }
            if ($chosen === null) {
                $chosen = $ahead[0];
                $pickWhy = $customer ? 'first' : '';
            }

            // Seats: the daily bus first, then any extra bus the office added for the date.
            $seatPick       = $pin !== null ? self::pinSeats($route, $schedule, $pin) : self::pickSeats($route, $schedule, $count, $gender, $exclude, $prefer);
            $chosenSchedule = $schedule;
            if ($seatPick['seats'] === []) {
                $extras = Database::fetchAll(
                    "SELECT * FROM schedules WHERE route_id = :r AND travel_date = :d AND slot > 1 AND status = 'scheduled' ORDER BY slot",
                    ['r' => $routeId, 'd' => $date]
                );
                foreach ($extras as $extra) {
                    if ((int) ($extra['is_blocked'] ?? 0) === 1) {
                        continue;
                    }
                    $try = self::pickSeats($route, $extra, $count, $gender, $exclude, $prefer);
                    if ($try['seats'] !== []) {
                        $seatPick       = $try;
                        $chosenSchedule = $extra;
                        break;
                    }
                }
            }
            if ($seatPick['seats'] === []) {
                /* tix1: "the bus is full" only when it is - a party that does not fit is told so */
                $tooMany = $count > 1 && (int) ($seatPick['seatsLeft'] ?? 0) > 0;
                $full = 'Bus ' . $route['from_city'] . ' → ' . $route['to_city'] . ' on ' . formatDate($date)
                      . ' has no free seat for ' . $count . ' passenger(s). / ' . formatDate($date)
                      . ($tooMany ? ' को बसमा ' . $count . ' जनालाई मिल्ने सिट पुगेन — जना घटाउनुहोस्, अर्को दिन हेर्नुहोस् वा अफिसमा फोन गर्नुहोस्।' : ' को बस भरिएको छ।');
                if ($wantDate !== '') {
                    throw new RuntimeException($full);
                }
                $fullNote ??= ['date' => $date, 'dateLabel' => formatDate($date), 'party' => $tooMany];
                continue;              // full — the next running date
            }

            $slot = max(1, (int) ($chosenSchedule['slot'] ?? 1));
            if ($slot > 1 && !empty($chosenSchedule['dep_time_override'])) {
                $depTime = (string) $chosenSchedule['dep_time_override'];
                /* sf1: an extra bus keeps its own clock at every stop, on the ticket too (as api/search.php shows it) */
                foreach ($list as $li => $ls) {
                    $own = trim((string) (array_column($stops, 'time', 'name')[$ls['name']] ?? ''));
                    if ($own !== '') {
                        $was = $ls['time'];
                        $list[$li]['time'] = Boarding::extraBusTime($own, (string) ($route['dep_time'] ?? ''), $depTime);
                        if ($chosen['name'] === $ls['name'] && $chosen['time'] === $was) {
                            $chosen['time'] = $list[$li]['time'];
                            $chosen['ts']   = Boarding::pickupTs($date, $chosen['name'] . ' @ ' . $chosen['time'], null, $depTime, null, $slot) ?: $chosen['ts'];
                        }
                    }
                }
            }
            // The canonical "Name @ HH:MM" label create() checks and prints.
            $boardLabel = trim($chosen['name']) . ($chosen['time'] !== '' ? ' @ ' . substr($chosen['time'], 0, 5) : '');
            $display    = Boarding::stopDisplay($boardLabel, (string) ($route['from_city'] ?? ''));
            /* ls1 (31 Dec 2026): to India the drop decides the fare (Fare::stopFare) and is printed on the ticket. */
            $drops = $customer && (string) $route['direction'] === 'toIndia' ? self::dropStops($routeId) : [];
            $drop  = in_array((string) ($hint['drop'] ?? ''), array_column($drops, 'name'), true) ? (string) $hint['drop'] : '';
            $fare       = self::fareFor($route, $chosenSchedule, $seatPick['bookingMode'], count($seatPick['seats']),
                                        $phone, $boardLabel, $drop);

            $aheadNames = array_map(static fn(array $s): string => $s['name'], $ahead);

            return [
                'routeId'        => $routeId,
                'routeCode'      => (string) ($route['route_code'] ?? ''),
                'scheduleId'     => (int) $chosenSchedule['id'],
                'slot'           => $slot,
                'extraBus'       => $slot > 1,
                'direction'      => (string) $route['direction'],
                'directionLabel' => self::directionLabel((string) $route['direction']),
                'from'           => (string) $route['from_city'],
                'to'             => (string) $route['to_city'],
                'busName'        => (string) ($route['bus'] ?? ''),
                'busNumber'      => (string) ($route['bus_number'] ?? ''),
                'coach'          => $seatPick['coach'],
                'bookingMode'    => $seatPick['bookingMode'],
                'date'           => $date,
                'dateLabel'      => formatDate($date),
                'isToday'        => $date === $today,
                'departed'       => $departed,
                'depTime'        => substr($depTime, 0, 5),
                'boarding'       => $boardLabel,
                'boardingName'   => (string) $display['name'],
                'boardingCode'   => (string) $display['code'],
                'boardingTime'   => $chosen['time'] !== '' ? substr($chosen['time'], 0, 5) : '',
                'boardingTs'     => $chosen['ts'],
                // ob1: where the pickup is (the ticket's map QR) and why the card chose it
                'boardingLat'    => $coords[$chosen['name']][0] ?? null,
                'boardingLng'    => $coords[$chosen['name']][1] ?? null,
                'pickWhy'        => $pickWhy,
                'nearKm'         => $nearKm,
                'departsInMin'   => $chosen['ts'] !== null ? (int) floor(($chosen['ts'] - $now) / 60) : null,
                'matchedDesk'    => $matchedDesk,
                'clockNote'      => $clockNote,   // set when today's bus was closed by the clock and this is a later day
                'fullNote'       => $fullNote,    // tix1: an earlier day was skipped - full, or too few seats for this party
                'clockSoon'      => $clockSoon,   // wx6: set while today's bus is still on sale and has a closing clock
                'seats'          => $seatPick['seats'],
                'seatLabels'     => self::seatLabels($seatPick['seats'], (string) $seatPick['coach'], (string) $seatPick['bookingMode']),
                'seatCount'      => count($seatPick['seats']),
                'seatsLeft'      => $seatPick['seatsLeft'],
                'fare'           => $fare,
                'drop'           => $drop,
                'dropName'       => $drop !== '' ? (string) (array_column($drops, 'short', 'name')[$drop] ?? $drop) : '',
                'drops'          => $drops,
                'stops'          => array_map(static function (array $s) use ($aheadNames, $coords): array {
                    $d = Boarding::stopDisplay($s['name'] . ($s['time'] !== '' ? ' @ ' . substr($s['time'], 0, 5) : ''));
                    return [
                        'name'  => $s['name'],
                        'short' => (string) $d['name'],
                        'code'  => (string) $d['code'],
                        'time'  => $s['time'] !== '' ? substr($s['time'], 0, 5) : '',
                        'ahead' => in_array($s['name'], $aheadNames, true),
                        'lat'   => $coords[$s['name']][0] ?? null,
                        'lng'   => $coords[$s['name']][1] ?? null,
                    ];
                }, $list),
            ];
        }

        return null;
    }

    /* =================================================================
     *  ob1 (5 Dec 2026): where the passenger is -> direction + pickup
     * ================================================================= */

    /** "lat,lng" (the phone's GPS, sent by the one-tap card) -> [lat, lng], or null. */
    public static function nearFrom(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > 40
            || preg_match('/^(-?\d{1,2}(?:\.\d{1,7})?),\s*(-?\d{1,3}(?:\.\d{1,7})?)$/', $raw, $m) !== 1) {
            return null;
        }
        $lat = (float) $m[1];
        $lng = (float) $m[2];
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat === 0.0 && $lng === 0.0)) {
            return null;
        }
        return [$lat, $lng];
    }

    /** Great-circle distance in km. */
    public static function km(array $a, array $b): float
    {
        $p1 = deg2rad((float) $a[0]);
        $p2 = deg2rad((float) $b[0]);
        $dl = deg2rad((float) $b[1] - (float) $a[1]);
        $h  = sin(($p2 - $p1) / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2;
        return 2 * 6371.0 * asin(min(1.0, sqrt($h)));
    }

    /** @return array<string, array{0: float, 1: float}> a route's stop name => [lat, lng] (stops with a pin only) */
    public static function stopCoords(int $routeId): array
    {
        static $memo = [];
        if (isset($memo[$routeId])) {
            return $memo[$routeId];
        }
        $out = [];
        try {
            foreach (Boarding::lineStops($routeId) as $s) {
                if ($s['lat'] !== null && $s['lng'] !== null && !isset($out[$s['name']])) {
                    $out[(string) $s['name']] = [(float) $s['lat'], (float) $s['lng']];
                }
            }
        } catch (Throwable $e) {
            $out = [];
        }
        return $memo[$routeId] = $out;
    }

    /** The direction of the route whose pickup is nearest to the phone ('' when no pinned stop is within $maxKm). */
    public static function nearestDirection(array $routes, array $near, float $maxKm = 150.0): string
    {
        $best = null;
        $dir  = '';
        foreach ($routes as $route) {
            try {
                $stops = Boarding::lineStops((int) $route['id']);
            } catch (Throwable $e) {
                continue;
            }
            foreach ($stops as $s) {
                if ($s['type'] !== 'boarding' || $s['lat'] === null || $s['lng'] === null) {
                    continue;
                }
                $km = self::km($near, [(float) $s['lat'], (float) $s['lng']]);
                if ($best === null || $km < $best) {
                    $best = $km;
                    $dir  = (string) $route['direction'];
                }
            }
        }
        return $best !== null && $best <= $maxKm ? $dir : '';
    }

    /**
     * Money each pickup label brought on one route in the last N days (confirmed / completed
     * tickets) - "badi aamdani hune thau". Cached 30 min in APCu when present. @return array<string, float>
     */
    public static function popularStops(int $routeId): array
    {
        static $memo = [];
        if (isset($memo[$routeId])) {
            return $memo[$routeId];
        }
        $key  = 'qt_popular_' . $routeId;
        $out  = null;
        $apcu = function_exists('apcu_fetch') && (bool) ini_get('apc.enabled');
        if ($apcu) {
            $hit = apcu_fetch($key, $ok);
            if ($ok && is_array($hit)) {
                $out = $hit;
            }
        }
        if ($out === null) {
            $out = [];
            try {
                $days = max(7, min(365, Settings::getInt('quick_ticket_popular_days', 90)));
                foreach (Database::fetchAll(
                    "SELECT l.boarding_stop, SUM(b.total_amount) amt
                       FROM bookings b JOIN booking_legs l ON l.booking_id = b.id JOIN schedules s ON s.id = l.schedule_id
                      WHERE s.route_id = :r AND b.status IN ('confirmed','completed')
                        AND b.created_at > (NOW() - INTERVAL {$days} DAY)
                      GROUP BY l.boarding_stop ORDER BY amt DESC LIMIT 200",
                    ['r' => $routeId]
                ) as $row) {
                    $label = trim((string) preg_replace(['/\s*\[[^\]]*\]\s*/u', '/\s*@\s*\d{1,2}:\d{2}.*$/u'], ['', ''], (string) $row['boarding_stop']));
                    if ($label !== '') {
                        $out[$label] = ($out[$label] ?? 0.0) + (float) $row['amt'];
                    }
                }
            } catch (Throwable $e) {
                $out = [];
            }
            if ($apcu) {
                apcu_store($key, $out, 1800);
            }
        }
        return $memo[$routeId] = $out;
    }

    /**
     * Does a stop row name the town the desk asked for? Town-key equality,
     * either key containing the other ("Mehsana" vs "Mehsana Head Office"),
     * or the same short ticket code (MSN / AMD / STV …).
     */
    private static function stopMatches(string $stopName, string $wanted): bool
    {
        $a = Boarding::townKey($stopName);
        $b = Boarding::townKey($wanted);
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b || str_contains($a, $b) || str_contains($b, $a)) {
            return true;
        }
        $da = Boarding::stopDisplay($stopName);
        $db = Boarding::stopDisplay($wanted);

        return $da['code'] !== 'SHG' && $da['code'] === $db['code'];
    }

    /**
     * sf1: exactly the tapped berths, or PosRetry saying which one is gone. The hard rules (cabin gender, blocks,
     * double sale) are still BookingService::create()'s, inside its transaction; this only answers early and clearly.
     *
     * @param array{scheduleId:int,seats:list<string>,genders?:list<?string>,row:array<string,mixed>} $pin
     */
    private static function pinSeats(array $route, array $schedule, array $pin): array
    {
        $coach = Seats::effectiveCoach($schedule, $route);
        $mode  = $coach === 'sleeper' ? 'sharing' : null;
        $av    = Seats::availabilityForSchedule((int) $schedule['id'], $coach === 'sleeper' ? 'sharing' : 'seater');
        $free  = array_map('strval', $av['available'] ?? []);
        $want  = array_values(array_map('strval', $pin['seats']));
        $gone  = array_values(array_diff($want, $free));
        if ($gone !== []) {
            $names = implode(', ', self::seatLabels($gone, $coach, (string) $mode));
            throw new PosRetry('SEAT_TAKEN', "सिट $names भर्खर गयो, अर्को छान्नुहोस् · Seat $names is no longer free", ['taken' => $gone]);
        }
        $women = array_flip(array_map('strval', $av['female'] ?? []));
        $gen = [];
        foreach ($want as $i => $seat) { $gen[$seat] = (string) ($pin['genders'][$i] ?? ''); }
        foreach ($want as $seat) {
            /* a family that takes the whole cabin with a woman in it may sit there; a man alone, or beside a stranger, may not */
            $cabin  = Seats::unitSeats(Seats::unitKey($seat), $coach);
            $family = $cabin !== [] && array_diff($cabin, $want) === [] && array_filter($cabin, static fn(string $s): bool => ($gen[$s] ?? '') === 'Female') !== [];
            if (isset($women[$seat]) && $gen[$seat] !== 'Female' && !$family) {
                $n = implode('', self::seatLabels([$seat], $coach, (string) $mode));
                throw new PosRetry('SEAT_RULE', "सिट $n महिलाको मात्र हो · Seat $n is for women only", ['taken' => [$seat]]);
            }
        }
        return ['seats' => $want, 'seatsLeft' => count($free), 'coach' => $coach, 'bookingMode' => $mode];
    }

    /**
     * sf1: a day's running buses with their free berths, pickups and fares, for a passenger's own phone. No names, no sold counts.
     * @return array{date:string,dir:string,buses:list<array<string,mixed>>}
     */
    public static function freeBerths(string $date, string $dir): array
    {
        $out = ['date' => $date, 'dir' => $dir, 'buses' => []];
        if (!Security::isValidDate($date) || $date < todayISO() || $date > addDaysISO(todayISO(), 60)) {
            return $out;
        }
        foreach (self::routes() as $r) {
            if ($r['direction'] !== $dir) {
                continue;
            }
            Seats::schedule((int) $r['id'], $date);
            foreach (Database::fetchAll("SELECT * FROM schedules WHERE route_id = :r AND travel_date = :d AND is_blocked = 0 AND status IN ('scheduled', 'departed') ORDER BY slot", ['r' => (int) $r['id'], 'd' => $date]) as $s) {
                /* today: the bus may have left its first town and still be ahead of this one (the website sells it the same way) */
                $today = $date === todayISO();
                $slot1 = (int) $s['slot'] === 1;
                $depTs = (int) strtotime($date . ' ' . ($s['dep_time_override'] ?: $r['dep_time']));
                if (($s['status'] === 'departed' && (!$today || !$slot1 || !Settings::getBool('sell_after_origin_on', true))) || ($today && !$slot1 && $depTs <= time())) {
                    continue;
                }
                $coach = Seats::effectiveCoach($s, $r);
                $mode  = $coach === 'sleeper' ? 'sharing' : 'seater';
                $av    = Seats::availabilityForSchedule((int) $s['id'], $mode);
                $women = array_flip(array_map('strval', $av['female'] ?? []));
                $free  = [];
                foreach ($av['available'] ?? [] as $x) {
                    $x = (string) $x;
                    $free[] = ['id' => $x, 'l' => Seats::displayLabel($x, $coach, $mode)] + (isset($women[$x]) ? ['w' => 1] : []);
                }
                usort($free, static fn(array $a, array $b): int => strnatcmp($a['l'], $b['l']));
                $stops = [];
                foreach (Boarding::stopsFor((int) $r['id']) as $st) {
                    $n = trim((string) $st['name']);
                    if ($n !== '' && !isset($stops[$n]) && (!$today || !$slot1 || Boarding::isOpen((int) $r['id'], $date, $n))) {
                        $stops[$n] = ['name' => $n, 'time' => Boarding::stopTimeOnDay((int) $r['id'], $date, $n, (string) ($st['time'] ?? ''), (string) $r['dep_time'], $s['dep_time_override'], (int) $s['slot']), 'fare' => self::seatFare($r, $s, $n)];
                    }
                }
                if ($free !== [] && $stops !== []) {
                    $out['buses'][] = ['sid' => (int) $s['id'], 'from' => (string) $r['from_city'], 'to' => (string) $r['to_city'], 'dep' => substr((string) ($s['dep_time_override'] ?: $r['dep_time']), 0, 5), 'free' => $free, 'stops' => array_values($stops)];
                }
            }
        }
        return $out;
    }

    /**
     * ls1 (31 Dec 2026): the places a bus to India sets passengers down, as the website offers them.
     * @return list<array{name: string, short: string}>
     */
    private static function dropStops(int $routeId): array
    {
        static $seen = null;   // the column came with an upgrade
        $seen ??= Database::fetch("SHOW COLUMNS FROM route_stops LIKE 'visible_to'") !== null;
        return array_map(static fn(array $r): array => ['name' => (string) $r['stop_name'], 'short' => (string) Boarding::stopDisplay((string) $r['stop_name'])['name']],
            Database::fetchAll("SELECT stop_name FROM route_stops WHERE route_id = :r AND stop_type = 'drop' AND is_active = 1"
                . ($seen ? " AND FIND_IN_SET('customer', visible_to) > 0" : '') . ' ORDER BY sort_order, id', ['r' => $routeId]));
    }

    /**
     * ls1: the berths of one bus as a passenger may tap them on the ticket link. A berth is 'free' only when the sale itself
     * would take it for this party: a women's berth for one woman, a berth beside a stranger only when both are known to be
     * the same gender. Why a berth is closed is said, never who has it.
     *
     * @return array{scheduleId: int, decks: list<array{key: string, label: string, rows: list<array{left: list<string>, right: list<string>}>}>, seats: array<string, array{l: string, s: string}>}
     */
    public static function customerBerths(int $scheduleId, int $count, ?string $gender): array
    {
        $s     = Seats::scheduleById($scheduleId);
        $route = Database::fetch('SELECT * FROM routes WHERE id = :i AND is_active = 1', ['i' => (int) $s['route_id']]);
        if ($route === null || (int) ($s['is_blocked'] ?? 0) === 1 || (string) $s['status'] === 'cancelled' || (string) $s['travel_date'] < todayISO() || (string) $s['travel_date'] > (string) bookingWindow()['to']) {
            throw new RuntimeException('This bus is not on sale. / यो बसको टिकट अहिले बिक्रीमा छैन।');
        }
        $coach = Seats::effectiveCoach($s, $route);
        $mode  = $coach === 'sleeper' ? 'sharing' : 'seater';
        $av    = Seats::availabilityForSchedule($scheduleId, $mode);
        $free  = array_flip(array_map('strval', $av['available']));
        $women = array_flip(array_map('strval', $av['female'] ?? []));
        $busy  = array_flip(array_map('strval', array_merge($av['booked'] ?? [], $av['locked'] ?? [])));
        $safe  = Settings::getBool('gender_required_shared', true);
        $one   = $count === 1 ? $gender : null;      // a party's other passengers have no gender here
        $seats = [];
        foreach ($av['all'] as $id) {
            $id = (string) $id;
            $st = 'taken';
            if (isset($free[$id])) {
                $unit  = Seats::unitKey($id);
                $lock  = (string) ($av['units'][$unit]['lock'] ?? 'none');
                $near  = array_filter(Seats::unitSeats($unit, $coach), static fn($x): bool => (string) $x !== $id && isset($busy[(string) $x])) !== [];
                $fits  = $lock === 'none' ? !($near && $safe) : ($lock === 'female_only' && $one === 'Female') || ($lock === 'male_only' && $one === 'Male');
                $st    = isset($women[$id]) && $one !== 'Female' ? 'women' : ($fits ? 'free' : ($lock === 'female_only' ? 'women' : ($lock === 'male_only' ? 'men' : 'taken')));
            }
            $seats[$id] = ['l' => Seats::displayLabel($id, $coach, $mode), 's' => $st];
        }
        $flip  = ($av['layout']['singleSide'] ?? '') === 'left';
        $decks = array_map(static fn(array $d): array => ['key' => (string) $d['key'], 'label' => (string) $d['label'], 'rows' => array_map(static fn(array $r): array
            => $flip ? ['left' => $r['right'], 'right' => $r['left']] : ['left' => $r['left'], 'right' => $r['right']], $d['rows'])], $av['layout']['decks']);
        return ['scheduleId' => $scheduleId, 'decks' => $decks, 'seats' => $seats];
    }

    /** sf1: one passenger's fare from this pickup on this bus today - the figure the sale itself would charge. */
    public static function seatFare(array $route, array $schedule, string $boarding): float
    {
        $coach = Seats::effectiveCoach($schedule, $route);
        return (float) self::fareFor($route, $schedule, $coach === 'sleeper' ? 'sharing' : null, 1, '', $boarding)['total'];
    }

    /**
     * The best free seats on one schedule row, or none.
     *
     * @return array{seats: list<string>, seatsLeft: int, coach: string, bookingMode: ?string}
     */
    private static function pickSeats(array $route, array $schedule, int $count, ?string $gender, array $exclude, array $prefer = []): array
    {
        $coach = Seats::effectiveCoach($schedule, $route);
        $mode  = $coach === 'sleeper' ? 'sharing' : null;    // a sleeper sells as sharing; a seater has no mode
        $bt    = $coach === 'sleeper' ? 'sharing' : 'seater';
        $av    = Seats::availabilityForSchedule((int) $schedule['id'], $bt);
        $none  = ['seats' => [], 'seatsLeft' => 0, 'coach' => $coach, 'bookingMode' => $mode];

        $free = array_values(array_diff(array_map('strval', $av['available'] ?? []), $exclude));
        $left = count($free);
        if ($free === []) {
            return $none;
        }
        $none['seatsLeft'] = $left;

        // Women-only berths stay for women. A customer is refused on them; the
        // desk COULD override by hand, but an automatic pick must never.
        $female = array_map('strval', $av['female'] ?? []);
        if ($gender !== 'Female' && $female !== []) {
            $free = array_values(array_diff($free, $female));
        }
        // A shared cabin already holding one gender takes only that gender.
        $units = is_array($av['units'] ?? null) ? $av['units'] : [];
        $free  = array_values(array_filter($free, static function (string $seat) use ($units, $gender): bool {
            $u = $units[Seats::unitKey($seat)] ?? null;
            if ($u === null) {
                return true;
            }
            $lock = (string) ($u['lock'] ?? 'none');
            return $lock === 'none'
                || ($lock === 'female_only' && $gender === 'Female')
                || ($lock === 'male_only' && $gender === 'Male');
        }));
        if ($free === []) {
            return $none;
        }

        /* The passenger's usual berths first ("same as last time") — only those
           still free AND allowed by the gender / cabin rules above, which have
           already removed everything else from $free. Never more than asked. */
        $chosenPref = $prefer !== [] ? array_slice(array_values(array_intersect($prefer, $free)), 0, $count) : [];
        // Preference: lower deck before upper, then the seat number.
        usort($free, static fn(string $a, string $b): int => self::seatRank($a) <=> self::seatRank($b));
        // 8 Oct 2026: a woman is seated on a women-only berth first (safest),
        // then the ordinary walk — the same rule the seat page's Seat AI applies.
        if ($gender === 'Female' && $female !== []) {
            $femFirst = array_values(array_intersect($free, $female));
            $free     = array_merge($femFirst, array_values(array_diff($free, $femFirst)));
        }

        // Free seats grouped by cabin, in that same order.
        $byUnit = [];
        foreach ($free as $seat) {
            $byUnit[Seats::unitKey($seat)][] = $seat;
        }
        $unitSize = static function (string $unit) use ($coach): int {
            $n = count(Seats::unitSeats($unit, $coach));
            return $n > 0 ? $n : 1;
        };

        // Cabins that already hold somebody (booked, or held at a checkout).
        // The gender filter above has already kept only the compatible ones.
        $taken   = array_flip(array_map('strval', array_merge($av['booked'] ?? [], $av['locked'] ?? [])));
        $partial = static function (string $unit) use ($taken, $coach): bool {
            foreach (Seats::unitSeats($unit, $coach) as $s) {
                if (isset($taken[$s])) {
                    return true;
                }
            }
            return false;
        };

        /* 21 Nov 2026 (Seats gender_required_shared): never put a passenger next to a
           STRANGER when either gender is unknown - an unknown passenger (no gender, or a
           party's unnamed companions) gets an empty cabin, and nobody joins a stranger
           whose gender was not recorded (cabin still 'none' while someone sits there).
           Only when that leaves too few berths does the old list stay (the server then
           explains which gender to choose). */
        if (Settings::getBool('gender_required_shared', true)) {
            $unknown = $gender === null || $count > 1;
            $keepUnit = static function (string $unit) use ($partial, $units, $unknown): bool {
                if (!$partial($unit)) {
                    return true;
                }
                return !$unknown && (string) ($units[$unit]['lock'] ?? 'none') !== 'none';
            };
            $byUnitSafe = array_filter($byUnit, static fn(array $s, $unit): bool => $keepUnit((string) $unit), ARRAY_FILTER_USE_BOTH);
            if (count($byUnitSafe) > 0 && array_sum(array_map('count', $byUnitSafe)) >= $count) {
                $byUnit = $byUnitSafe;
                $free   = array_values(array_merge(...array_values($byUnit)));
                usort($free, static fn(string $a, string $b): int => self::seatRank($a) <=> self::seatRank($b));
            }
        }

        $chosen = [];
        $take   = static function (array $seats) use (&$chosen, $count): void {
            foreach ($seats as $s) {
                if (count($chosen) < $count && !in_array($s, $chosen, true)) {
                    $chosen[] = $s;
                }
            }
        };

        if ($chosenPref !== []) {
            $take($chosenPref);
            // A party keeps together: fill the preferred berths' OWN cabins (free mates
            // only) before the generic walk would seat the rest with a stranger.
            foreach ($chosenPref as $ps) {
                if (count($chosen) >= $count) {
                    break;
                }
                $take(array_values(array_intersect(Seats::unitSeats(Seats::unitKey($ps, $coach, 'sharing'), $coach), $free)));
            }
        }
        if ($count === 1) {
            // One passenger: complete a cabin that already has a traveller
            // (keeps whole cabins free for pairs), then the first EMPTY cabin,
            // then whatever berth is nearest the front.
            foreach ($byUnit as $unit => $seats) {
                if ($partial((string) $unit)) {
                    $take([$seats[0]]);
                    break;
                }
            }
            if ($chosen === []) {
                foreach ($byUnit as $unit => $seats) {
                    if (count($seats) === $unitSize((string) $unit)) {
                        $take([$seats[0]]);
                        break;
                    }
                }
            }
            if ($chosen === []) {
                $take([$free[0]]);
            }
        } else {
            // A party: whole empty cabins first so they travel together, then
            // whatever single berths remain, nearest the front.
            foreach ($byUnit as $unit => $seats) {
                if (count($chosen) >= $count) {
                    break;
                }
                $size = $unitSize((string) $unit);
                if (count($seats) === $size && $size <= $count - count($chosen)) {
                    $take($seats);
                }
            }
            foreach ($byUnit as $seats) {
                if (count($chosen) >= $count) {
                    break;
                }
                $take($seats);
            }
        }

        if (count($chosen) < $count) {
            return $none;
        }

        return ['seats' => $chosen, 'seatsLeft' => $left, 'coach' => $coach, 'bookingMode' => $mode];
    }

    /** Sort key: L1 … L36, then U1 … U36; seater 1A … 10D; anything else last. */
    private static function seatRank(string $seat): int
    {
        /* 8 Oct 2026 (master prompt 2.0): Admin -> Settings -> Seat AI. Rows walk
           rear-to-front by default (the higher berth number is further back),
           the first deck is seat_ai_default_deck — the same rules as the seat
           page's pickSeatsSmart. */
        $rear       = Settings::getString('seat_ai_row_order', 'rear') !== 'front';
        $upperFirst = Settings::getString('seat_ai_default_deck', 'L') === 'U';
        $seat = strtoupper($seat);
        if (preg_match('/^([LU])(\d+)$/', $seat, $m) === 1) {
            $n = (int) $m[2];
            return (($m[1] === 'U') === $upperFirst ? 0 : 1000) + ($rear ? 500 - $n : $n);
        }
        if (preg_match('/^(\d+)([A-D])$/', $seat, $m) === 1) {
            $row = (int) $m[1];
            return 2000 + ($rear ? 500 - $row : $row) * 10 + (ord($m[2]) - 64);
        }

        return 9000;
    }

    /** The names printed on the ticket ("E1"), in the order of the stored ids ("L29"). @return list<string> */
    public static function seatLabels(array $seats, string $coach = '', string $mode = ''): array
    {
        return array_values(array_map(static fn($s): string => Seats::displayLabel((string) $s, $coach ?: 'sleeper', $mode ?: 'sharing'), $seats));
    }

    /**
     * pos2 (26 Dec 2026): a sold booking's berths as its ticket names them (coach and mode read from the booking).
     * [] when they cannot be read - a blank is better than a wrong berth.
     *
     * @param list<string> $seats stored ids
     * @return list<string>
     */
    public static function berthNames(int $bookingId, array $seats): array
    {
        try {
            $leg = Database::fetch('SELECT l.schedule_id, b.booking_mode FROM booking_legs l JOIN bookings b ON b.id = l.booking_id WHERE l.booking_id = :b ORDER BY l.id LIMIT 1', ['b' => $bookingId]);

            return $leg === null ? [] : self::seatLabels($seats, Seats::coachForSchedule((int) $leg['schedule_id']), (string) $leg['booking_mode'] === 'private' ? 'private' : 'sharing');
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * What the checkout will charge — the same inputs BookingService's
     * pricing uses: direction fare (sleeper sharing) or the route's seat
     * fare, a per-bus override, then Fare::quote() (group discount, tax, fee).
     *
     * 23 Sep 2026: the passenger's phone is passed through, exactly as
     * BookingService::priceBooking() passes it, so an office offer with a
     * per-passenger limit ("first booking ₹100 off") is priced the SAME in the
     * quote and in the sale. Without it the quote showed the discount to a
     * repeat passenger, the sale refused it, and the totals no longer matched.
     * The offer that applied is returned so the bot can SAY it.
     *
     * @return array{perSeat: float, base: float, total: float, groupDiscount: float, tax: float, fee: float, label: string,
     *               couponDiscount: float, offerCode: string, offerTitle: string}
     */
    private static function fareFor(array $route, array $schedule, ?string $mode, int $count, string $phone = '', string $boarding = '', string $drop = ''): array
    {
        $perSeat = (float) ($route['base_fare'] ?? 0);
        $label   = 'Seat';
        if ($mode === 'sharing') {
            // The pickup's own fare (Admin -> Routes, 1 Oct 2026) — the same
            // stop price BookingService::priceBooking() charges at the sale.
            $cf = Fare::cabinFare('single', 'sharing', $count, true, (string) ($route['to_city'] ?? ''), 4,
                                  Fare::stopFare((int) $route['id'], $boarding, $drop));
            if (($cf['perPerson'] ?? 0) > 0) {
                $perSeat = (float) $cf['perPerson'];
            }
            $label = (string) ($cf['label'] ?? 'Sharing sleeper');
        }
        $override = BookingService::scheduleFareOverride($schedule);
        if ($override !== null) {
            $perSeat = $override;
        }
        $base  = round($perSeat * $count, 2);
        $quote = Fare::quote($base, $count, 0, 0, 0, '', $phone, (int) $route['id'], Fare::departTs($schedule, $route));

        // The office offer that applied, by its own title (breakdown label).
        $offerCut   = (float) ($quote['couponDiscount'] ?? 0);
        $offerTitle = '';
        if ($offerCut > 0) {
            foreach ((array) ($quote['breakdown'] ?? []) as $line) {
                if (abs((float) ($line['amount'] ?? 0) + $offerCut) < 0.01 && !str_starts_with((string) ($line['label'] ?? ''), 'Group')
                    && !str_starts_with((string) ($line['label'] ?? ''), 'फिर्ती छुट')) {   // P4-5d: never the return-journey line
                    $offerTitle = (string) $line['label'];
                    break;
                }
            }
        }

        return [
            'perSeat'        => $perSeat,
            'base'           => (float) $quote['base'],
            'total'          => (float) $quote['total'],
            'groupDiscount'  => (float) $quote['groupDiscount'],
            'returnDiscount' => (float) ($quote['returnDiscount'] ?? 0),   // P4-5d (16 Nov 2026), 0 while return_discount_pct is off
            'tax'            => (float) $quote['tax'],
            'fee'            => (float) $quote['fee'],
            'label'          => $label,
            'couponDiscount' => $offerCut,
            'offerCode'      => (string) ($quote['couponCode'] ?? ''),
            'offerTitle'     => $offerTitle,
        ];
    }

    /* =================================================================
     *  Sell
     * ================================================================= */

    /**
     * Name + mobile (+ the desk's options) → a confirmed booking with its
     * ticket issued, the PNG rendered and the WhatsApp attempted.
     *
     * @param array<string, mixed> $input name, phone, country (IN|NP), gender, seats,
     *        direction, date, boarding, pay (cash|upi|esewa|bank), discountType,
     *        discountValue, note, passengers[{name,age,gender}] (optional, per seat)
     * @param array<string, mixed> $staff the signed-in admins row (Auth::admin())
     * @return array<string, mixed>
     * @throws RuntimeException on any refusal (desk-safe message)
     */
    public static function sell(array $input, array $staff): array
    {
        $t0 = microtime(true);

        $name = Security::clean((string) ($input['name'] ?? ''), 120);
        if (mb_strlen($name) < 2) {
            throw new RuntimeException("Enter the passenger's name. / यात्रीको नाम लेख्नुहोस्।");
        }
        $rawPhone  = trim((string) ($input['phone'] ?? ''));
        $digitsAll = preg_replace('/\D/', '', $rawPhone) ?? '';
        $phone     = normalisePhone($rawPhone);

        /* NAME-ONLY IS A REAL SALE AT THE DESK (owner ask, point 9).
           A walk-in with no phone still gets a ticket: the office prints it and
           hands it over, and BookingService::create() stores the walk-in
           placeholder for a seller. This screen is the primary staff sale
           screen, and it was the one place that refused — $staff was already
           being passed in and simply never consulted here, so agent, counter
           AND superadmin were all told to "enter a valid mobile number" for a
           passenger standing at the counter with cash.
           A number that IS given still has to be a real one, at the desk's
           wider 8-15 range. Customers keep the strict rule: their ticket has
           nowhere else to go. */
        $deskSale = $staff !== [];
        if ($phone === '') {
            if (!$deskSale) {
                throw new RuntimeException('Enter a valid mobile number — the WhatsApp ticket goes there. / सही मोबाइल नम्बर लेख्नुहोस् — टिकट त्यही WhatsApp मा जान्छ।');
            }
        } elseif (!Security::isValidPhone($phone, $deskSale)) {
            throw new RuntimeException('Enter a valid mobile number — the WhatsApp ticket goes there. / सही मोबाइल नम्बर लेख्नुहोस् — टिकट त्यही WhatsApp मा जान्छ।');
        }
        /* Nepali number? A +977 prefix, or the desk's own choice. India and
           Nepal both use 10-digit mobiles, so this hint is what puts +977 in
           front when the ticket is sent (Notify::countryHint reads id_type). */
        $country = strtoupper((string) ($input['country'] ?? ''));
        if ($country !== 'NP' && $country !== 'IN') {
            $country = (str_starts_with($digitsAll, '977') && strlen($digitsAll) === 13) ? 'NP' : 'IN';
        }
        $idType = $country === 'NP' ? 'Nepali Citizenship' : '';
        $gender = in_array($input['gender'] ?? '', ['Male', 'Female', 'Other'], true) ? (string) $input['gender'] : null;

        $defaultPay = Settings::getString('quick_ticket_default_pay', 'cash');
        $pay = in_array($input['pay'] ?? '', ['cash', 'upi', 'esewa', 'bank'], true)
            ? (string) $input['pay']
            : (in_array($defaultPay, ['cash', 'upi', 'esewa', 'bank'], true) ? $defaultPay : 'cash');
        $note  = Security::clean((string) ($input['note'] ?? ''), 160);
        $given = is_array($input['passengers'] ?? null) ? array_values($input['passengers']) : [];
        $deskAgent = strtoupper(Security::clean((string) ($input['agentCode'] ?? ''), 20));

        $opts = [
            'direction' => (string) ($input['direction'] ?? ''),
            'date'      => (string) ($input['date'] ?? ''),
            'boarding'  => (string) ($input['boarding'] ?? ''),
            'seats'     => (int) ($input['seats'] ?? 1),
            'gender'    => $gender,
            'prefer'    => (array) ($input['prefer'] ?? []),
            'pin'       => is_array($input['pin'] ?? null) ? $input['pin'] : null,   // sf1: the POS's tapped berths
            'phone'     => $phone,      // priced like the sale: per-passenger offer limits
            // 19 Nov 2026 (NP-3): the sales closing clock judges the seller's own role
            'sellerId'  => (int) ($staff['id'] ?? 0),
        ];
        $seller = [
            // 19 Nov 2026: "पैसा कहिले?" on a cash sale (a note only; create() cleans it)
            'cashNote'      => $input['cashNote'] ?? null,
            // app1226: only a part was taken now (INR); create() keeps it inside AdvancePay::acceptDesk's rules
            'advance'       => is_scalar($input['advance'] ?? null) ? (string) $input['advance'] : null,
            'adminId'       => (int) ($staff['id'] ?? 0),
            /* Read the SELLER ROW first, and only then the session (20 Sep 2026).
               The row is already in hand and is the truth about who is selling;
               the session was the only source until the WhatsApp assistant began
               calling this with a staff record and no session, which would have
               filed an agent's sale as a counter sale. Same answer as before for
               every screen that does have a session. */
            'source'        => (((string) ($staff['role'] ?? '')) === 'agent' || Auth::isCounterAgent()) ? 'agent' : 'counter',
            'paymentMethod' => $pay,
            'discountType'  => in_array($input['discountType'] ?? '', ['flat', 'percent'], true) ? (string) $input['discountType'] : '',
            'discountValue' => (float) ($input['discountValue'] ?? 0),
            'note'          => self::NOTE . ($note !== '' ? ' · ' . $note : ''),
            /* 16 Nov 2026 (P8-3f / P4-4d): extra luggage pieces and lap infants the desk
               typed. create() charges them only behind luggage_fee_per_piece /
               infant_seat_on (both off by default) - BookingService::deskExtras(). */
            'luggagePieces' => max(0, (int) (is_scalar($input['luggagePieces'] ?? null) ? $input['luggagePieces'] : 0)),
            'infantCount'   => max(0, (int) (is_scalar($input['infantCount'] ?? null) ? $input['infantCount'] : 0)),
        ];
        /* 15 Nov 2026 (owner: "staff agent haru le ticket katda percentage ya amount ko
           hisab le discount"): the same rule as the SmartBook desk (api/smartbook.php,
           mg20). An AGENT's own discount works on Cash sales only, is capped at the
           commission this sale earns and is taken from it; an office / counter
           discount is capped at counter_max_discount_pct inside create(). Before this,
           an agent selling through this path gave a discount that no commission paid. */
        $agentDisc = 0;
        if ($seller['discountType'] !== '' && $seller['discountValue'] > 0) {
            require_once __DIR__ . '/agentwallet.php';
            if (AgentWallet::isAgentRow((int) ($staff['id'] ?? 0))) {
                if ($pay !== 'cash') {
                    throw new RuntimeException('छुट Cash बिक्रीमा मात्र मिल्छ — Cash रोज्नुहोस् वा छुट हटाउनुहोस् · A discount works on Cash sales only — choose Cash or clear the discount.');
                }
                $agentDisc = (int) $staff['id'];
                $seller['discountFromCommission'] = $agentDisc;
            }
        }

        $plan    = [];
        $booking = [];
        $exclude = [];
        // Only the WhatsApp assistant's staff sale sends a pin (29 Oct 2026);
        // every desk screen sells exactly as before.
        $expect  = is_array($input['expect'] ?? null) ? $input['expect'] : null;
        // 3 Dec 2026 (ag1): the staff app's CHOSEN berths ({scheduleId, seats}) are sold exactly
        // as chosen or not at all - no re-pick on a clash. Only /api/v2 sends it; every other
        // caller sells exactly as before.
        $exact   = is_array($input['exactSeats'] ?? null) ? $input['exactSeats'] : null;
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $plan    = self::plan($opts + ['exclude' => $exclude]);
            if ($attempt === 1 && $expect !== null) {
                self::assertPlanAsShown($plan, $expect);
            }
            if ($exact !== null) {
                self::assertExactSeats($plan, $exact);
            }
            /* sf1: the fare on the screen is the fare that is charged, or nothing is sold */
            if (isset($input['expectTotal']) && is_numeric($input['expectTotal']) && abs((float) $plan['fare']['total'] - (float) $input['expectTotal']) > 1) {
                throw new PosRetry('FARE', 'भाडा ' . inr((float) $plan['fare']['total']) . ' हो · The fare is ' . inr((float) $plan['fare']['total']), ['total' => (float) $plan['fare']['total']]);
            }
            $request = self::requestFor($plan, $name, $phone, $gender, $idType, $given, $deskAgent, $country);
            try {
                $booking = BookingService::create($request, $seller);
                break;
            } catch (RuntimeException $e) {
                // Lost the berth between plan and claim (another desk, an
                // online checkout): pick again once, skipping those seats.
                // Anything else is a real refusal and goes to the desk as is.
                if ($opts['pin'] !== null && self::isSeatClash($e->getMessage())) {
                    throw new PosRetry('SEAT_TAKEN', 'यो सिट भर्खर अर्कोले काट्यो, अर्को छान्नुहोस् · Just taken by someone else', ['taken' => $plan['seats']]);
                }
                if ($opts['pin'] !== null && !($e instanceof PDOException) && !($e instanceof PosRetry)) {
                    /* the rules speak of berths by their stored number (L29); the desk knows the printed one (E1) */
                    $co = (string) ($plan['coach'] ?? '');
                    throw new RuntimeException((string) preg_replace_callback('/\b(?:[LU]([1-9]|[12]\d|3[0-6]))\b/', static fn(array $m): string => Seats::displayLabel($m[0], $co, (string) ($plan['bookingMode'] ?? '')), $e->getMessage()), 0, $e);
                }
                if ($attempt === 1 && $exact === null && self::isSeatClash($e->getMessage())) {
                    $exclude = $plan['seats'];
                    continue;
                }
                throw $e;
            }
        }
        if ($booking === [] || empty($booking['id'])) {
            throw new RuntimeException('The ticket could not be issued — please try again. / टिकट बन्न सकेन, फेरि प्रयास गर्नुहोस्।');
        }
        // 15 Nov 2026: an agent's own discount is taken from their commission (the part above any running offer)
        if ($agentDisc > 0 && BookingService::deskCharge() > 0) {
            AgentWallet::chargeDeskDiscount($agentDisc, (int) $booking['id'], (string) ($booking['pnr'] ?? ''), BookingService::deskCharge());
        }

        /* sf1: the POS prints its own slip; the picture and the messages follow after the answer (OfflineQueue::afterReply) */
        if (!empty($input['fast'])) {
            return ['bookingId' => (int) $booking['id'], 'pnr' => (string) $booking['pnr'], 'total' => (float) ($booking['total_amount'] ?? 0)];
        }

        return self::result($booking, $plan, $name, $phone, $t0);
    }

    /**
     * The CUSTOMER's own Quick Ticket (6 Sep 2026, "for everyone"): name +
     * mobile from the app → the same plan → BookingService::create() with
     * NO seller — the identical path the app's checkout uses. With
     * pay-at-counter allowed (allow_cod, the way most passengers already
     * book) the ticket is CONFIRMED on the spot, issued, rendered as PNG and
     * PDF, and the WhatsApp fan-out fires; the fare is collected by the
     * crew before departure exactly like every other pay-at-counter ticket.
     * With allow_cod off the booking is created PENDING and the response
     * carries the UPI / eSewa payment targets so the app can walk the
     * passenger through payment on its normal ticket screen.
     *
     * Every customer rule still applies inside create(): the public seat
     * cap, today-onwards + horizon, the pickup cut-off, the duplicate-seat
     * guard, the women-only berths, the gender lock — nothing here lifts them.
     *
     * @param array<string, mixed>      $input name, phone, country (IN|NP), gender, seats, direction, date, boarding, passengers[]
     * @param array<string, mixed>|null $user  the signed-in customer session (Auth::user()) or null for a guest
     * @return array<string, mixed>
     * @throws RuntimeException with a passenger-safe bilingual message
     */
    public static function sellCustomer(array $input, ?array $user = null): array
    {
        $t0 = microtime(true);

        if (!Settings::getBool('quick_ticket_customer_on', true)) {
            throw new RuntimeException('Quick Ticket is available at our desks only right now — please book through the seat map. / Quick Ticket अहिले desk मा मात्र छ — कृपया सिट नक्साबाट बुक गर्नुहोस्।');
        }
        $name = Security::clean((string) ($input['name'] ?? ''), 120);
        if (mb_strlen($name) < 2) {
            throw new RuntimeException('Enter your name. / आफ्नो नाम लेख्नुहोस्।');
        }
        $rawPhone  = trim((string) ($input['phone'] ?? ''));
        $digitsAll = preg_replace('/\D/', '', $rawPhone) ?? '';
        $phone     = normalisePhone($rawPhone);
        /* A signed-in customer books against their own number (the api/book.php
           rule): the form cannot aim a ticket at somebody else's WhatsApp. */
        /* pro1 (24 Dec 2026): ...unless they say it is for somebody else (`forOther`, the api/book.php rule of the seat-map
           checkout): the ticket goes to the number they typed, stays on their account, and their own number is the
           second WhatsApp number. The card used to send a father's ticket to the son's phone without a word. */
        $forOther = '';
        $accPhone = $user !== null ? normalisePhone((string) ($user['phone'] ?? '')) : '';
        if ($accPhone !== '') {
            if (!empty($input['forOther']) && $phone !== $accPhone && Security::isValidPhone($phone)) {
                $forOther = $accPhone;
            } else {
                $phone = $accPhone;
            }
        }
        if ($phone === '' || !Security::isValidPhone($phone)) {
            throw new RuntimeException('Enter a valid 10-digit mobile number — the ticket goes to that WhatsApp. / सही १० अंकको मोबाइल नम्बर लेख्नुहोस् — टिकट त्यही WhatsApp मा जान्छ।');
        }
        /* Where the WhatsApp ticket goes (D4-05, 8 Oct 2026). India and Nepal
           share 10-digit mobiles, so: the country the passenger picked wins;
           else a signed-in account's own country (booked against its own
           number above — a +977 account was being stamped +91 here); else a
           typed +977 prefix; else India, as before. */
        $country = strtoupper(trim((string) ($input['country'] ?? '')));
        $country = in_array($country, ['NP', '977'], true) ? 'NP' : (in_array($country, ['IN', '91'], true) ? 'IN' : '');
        if ($country === '' && $user !== null && (int) ($user['id'] ?? 0) > 0) {
            $acc     = (string) Database::scalar('SELECT country_code FROM users WHERE id = :id LIMIT 1', ['id' => (int) $user['id']], '');
            $country = $acc === '977' ? 'NP' : ($acc === '91' ? 'IN' : '');
            if ($forOther !== '') {   // the account's country says nothing about the other person's number
                $country = '';
            }
        }
        if ($country === '') {
            $country = (str_starts_with($digitsAll, '977') && strlen($digitsAll) === 13) ? 'NP' : 'IN';
        }
        $idType = $country === 'NP' ? 'Nepali Citizenship' : '';
        $gender = in_array($input['gender'] ?? '', ['Male', 'Female', 'Other'], true) ? (string) $input['gender'] : null;
        $given  = is_array($input['passengers'] ?? null) ? array_values($input['passengers']) : [];
        $cod    = Settings::getBool('allow_cod', true);
        /* 5 Oct 2026 — the passenger may CHOOSE to pay by UPI now even where
           pay-at-counter is allowed (the WhatsApp order's payment buttons).
           Then the booking waits for the money like any UPI booking and the
           desk confirms it as always. Asking for 'cod' never turns it on
           where the office has switched it off. */
        if ((string) ($input['pay'] ?? '') === 'upi' && trim(Settings::getString('upi_id', '')) !== '') {
            $cod = false;
        }
        /* adv1 (owner 19-20 Dec 2026): "pay only ₹100+ now, the seat is held" - a pending UPI booking whose
           one money row asks for the advance (BookingService::create, includes/advancepay.php). India only. */
        $advance = trim((string) ($input['advance'] ?? ''));
        if ($advance !== '') {
            /* adv1 review: asked for and not possible = refused, never quietly turned into pay-at-boarding (the API
               skips the pay-at-boarding mobile code for an advance sale) */
            if ($country === 'NP' || (string) ($input['direction'] ?? '') === 'toIndia' || trim(Settings::getString('upi_id', '')) === '') {
                throw new RuntimeException(self::ADV_ONLY);
            }
            $cod = false;
        }

        $opts = [
            'direction' => (string) ($input['direction'] ?? ''),
            'date'      => (string) ($input['date'] ?? ''),
            'boarding'  => (string) ($input['boarding'] ?? ''),
            'seats'     => (int) ($input['seats'] ?? 1),
            'gender'    => $gender,
            'prefer'    => (array) ($input['prefer'] ?? []),
            'customer'  => true,
            'phone'     => $phone,      // priced like the sale: per-passenger offer limits
            'drop'      => (string) ($input['drop'] ?? ''),
        ];
        /* ls1 (31 Dec 2026): the berths the passenger tapped {scheduleId, seats[]}: exactly those on that bus, or nothing is sold. */
        $pick = is_array($input['pick'] ?? null) && ($input['pick']['seats'] ?? []) !== [] ? $input['pick'] : null;
        if ($pick !== null) {
            $pick['seats']  = array_values(array_unique(array_map('strval', (array) $pick['seats'])));
            $opts['prefer'] = $pick['seats'];
        }

        /* Optional agent code (QuickBot, 7 Sep 2026): "SHG-027" typed in the
           field or in the smart line. The booking engine resolves it exactly
           as the seat-map checkout does; an unknown or inactive code is
           simply a direct sale — it never blocks the passenger. */
        $agentCode = strtoupper(Security::clean((string) ($input['agentCode'] ?? ''), 20));

        $plan    = [];
        $booking = [];
        $exclude = [];
        $expect  = is_array($input['expect'] ?? null) ? $input['expect'] : null;
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $plan = self::plan($opts + ['exclude' => $exclude]);
            if ($attempt === 1) {
                /* Round 3 (31 Oct 2026, owner's rule R5 — safety review: a WhatsApp passenger who TYPED somebody else's
                   number was told "You already have a ticket … PNR SHG-…" — that person's PNR, which with the number
                   opens their booking on track.php): the PNR is named only to its own holder (a signed-in account, or
                   the WhatsApp sender booking for their own number). A ticket for a typed number is checked against
                   what THIS chat just sold (chatPnrs), so a family member's own ticket on that number never blocks it. */
                $sender = normalisePhone((string) ($input['sender'] ?? ''));
                $typedFor = $sender !== '' && $sender !== $phone;
                if ($typedFor) {
                    self::assertChatNotRepeating(array_map('strval', (array) ($input['chatPnrs'] ?? [])), (int) $plan['routeId'], (string) $plan['date']);
                } else {
                    self::assertCustomerNotRepeating($phone, (int) $plan['routeId'], (string) $plan['date'], ($user !== null && $forOther === '') || $sender === $phone,
                        $sender === '' ? array_map('strval', (array) ($input['ownPnrs'] ?? [])) : [], is_string($input['more'] ?? null) ? strtoupper(trim($input['more'])) : '');
                }
                if ($cod) {
                    self::assertCustomerOpenCap($phone, !$typedFor && $forOther === '');   // unpaid one-tap tickets per number
                }
                /* PINNED sale (one-click, 6 Sep 2026): the card showed a day, a
                   direction, a pickup, a party and a price. If the fresh plan
                   differs on any of them — the day rolled over, the pickup
                   closed, the fare changed — the tap must NOT quietly buy
                   something else. The app re-renders the fresh plan and asks
                   for one more tap. A retry after a seat clash keeps the pin
                   (same day / pickup / price, another berth). */
                if ($expect !== null) {
                    self::assertPlanAsShown($plan, $expect);
                }
                if ($advance !== '' && (string) ($plan['direction'] ?? '') === 'toIndia') {
                    throw new RuntimeException(self::ADV_ONLY);   // adv1 review: the plan's way, not only the asked one
                }
            }
            if ($pick !== null) {
                self::assertExactSeats($plan, $pick);
            }
            $request = self::requestFor($plan, $name, $phone, $gender, $idType, $given, $agentCode, $country);
            if ($forOther !== '') {
                $request['contact']['altPhone']   = $forOther;
                $request['contact']['altCountry'] = (string) Database::scalar('SELECT country_code FROM users WHERE id = :id LIMIT 1', ['id' => (int) ($user['id'] ?? 0)], '91') === '977' ? 'NP' : 'IN';
            }
            // Pay-at-counter when the office allows it (confirmed now); else the normal UPI-pending path.
            $request['isCod']         = $cod;
            $request['paymentMethod'] = $cod ? 'cod' : 'upi';
            if ($advance !== '') {
                $request['advance'] = $advance;
            }
            try {
                $booking = BookingService::create($request, null);
                break;
            } catch (RuntimeException $e) {
                if ($attempt === 1 && self::isSeatClash($e->getMessage())) {
                    $exclude = $plan['seats'];
                    continue;              // ls1: a tapped berth is not swapped - assertExactSeats() stops the second round
                }
                throw $e;
            }
        }
        if ($booking === [] || empty($booking['id'])) {
            throw new RuntimeException('The ticket could not be issued — please try again. / टिकट बन्न सकेन, फेरि प्रयास गर्नुहोस्।');
        }

        $out = self::result($booking, $plan, $name, $phone, $t0, true);
        // Agent-code notice, exactly what api/book.php tells the checkout: a
        // display label only — never the agent's name, branch or admin id.
        $out['agent'] = null;
        if ($agentCode !== '') {
            $soldBy = (int) ($booking['sold_by_admin_id'] ?? 0);
            $out['agent'] = $soldBy > 0
                ? ['applied' => true,  'label' => AgentWallet::agentCodeLabel($soldBy) ?: 'Agent code applied']
                : ['applied' => false, 'label' => ''];
        }

        return $out;
    }

    /**
     * Does the fresh plan still say what the card said? Compared on the
     * facts the passenger actually read: date, direction, pickup CODE
     * (label wording may differ), party size and the total. The berth
     * number is deliberately not compared — another passenger may take L7
     * between render and tap and L8 is the same ticket.
     *
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $expect date, direction, boardingCode, seats, total
     * @throws QuickTicketPlanChanged
     */
    private static function assertPlanAsShown(array $plan, array $expect): void
    {
        $diff = [];
        if (isset($expect['date']) && (string) $expect['date'] !== (string) $plan['date']) {
            $diff[] = 'date';
        }
        if (isset($expect['direction']) && (string) $expect['direction'] !== '' && (string) $expect['direction'] !== (string) $plan['direction']) {
            $diff[] = 'direction';
        }
        if (isset($expect['boardingCode']) && (string) $expect['boardingCode'] !== '' && strtoupper((string) $expect['boardingCode']) !== strtoupper((string) $plan['boardingCode'])) {
            $diff[] = 'boarding';
        }
        if (isset($expect['seats']) && (int) $expect['seats'] > 0 && (int) $expect['seats'] !== (int) $plan['seatCount']) {
            $diff[] = 'seats';
        }
        if (isset($expect['drop']) && (string) $expect['drop'] !== (string) ($plan['drop'] ?? '')) {
            $diff[] = 'drop';
        }
        if (isset($expect['total']) && abs((float) $expect['total'] - (float) $plan['fare']['total']) > 0.5) {
            $diff[] = 'total';
        }
        if ($diff !== []) {
            throw new QuickTicketPlanChanged(
                'The bus details changed since the card was shown (' . implode(', ', $diff) . ') — please check and tap again. / बसको विवरण बदलियो — फेरि हेरेर ट्याप गर्नुहोस्।',
                $plan
            );
        }
    }

    /**
     * Free undo (one-click safety, 6 Sep 2026): a passenger who tapped by
     * mistake may cancel their own pay-on-boarding Quick Ticket within
     * quick_ticket_undo_min minutes (default 10) at no charge — nothing has
     * been paid, so nothing is refunded and the seats simply go back. Only
     * a session that owns the ticket may do it — Auth::customerMayOpen():
     * the browser that booked it, or an OTP-verified owner (8 Oct 2026:
     * a typed name + mobile is never proof). A pending or already paid
     * booking, or one older than the window, goes through the normal
     * cancel flow with its refund slabs.
     *
     * @param array<string, mixed>|null $user Auth::user() (null for a guest who booked in this session)
     * @return array<string, mixed>
     * @throws RuntimeException with a passenger-safe message
     */
    public static function customerUndo(string $pnr, ?array $user): array
    {
        $pnr     = strtoupper(trim($pnr));
        $booking = BookingService::findByPnr($pnr);
        if ($booking === null || isPlaceholderPhone((string) ($booking['contact_phone'] ?? ''))) {
            throw new RuntimeException('That ticket is not on this mobile number. / यो टिकट यो नम्बरको होइन।');
        }
        if (!Auth::customerMayOpen($booking)) {
            $mine = $user !== null ? normalisePhone((string) ($user['phone'] ?? '')) : '';
            if ($mine === '') {
                throw new RuntimeException('Sign in with the WhatsApp code on the ticket\'s mobile number to undo it, or call the office. / टिकटको मोबाइल नम्बरमा आएको WhatsApp कोडले sign in गर्नुहोस् वा कार्यालयमा फोन गर्नुहोस्।');
            }
            if ($mine !== normalisePhone((string) ($booking['contact_phone'] ?? ''))) {
                throw new RuntimeException('That ticket is not on this mobile number. / यो टिकट यो नम्बरको होइन।');
            }
            throw new RuntimeException('Verify your number with the WhatsApp code to undo this ticket, or call the office. / यो टिकट undo गर्न WhatsApp कोडले नम्बर पुष्टि गर्नुहोस् वा कार्यालयमा फोन गर्नुहोस्।');
        }
        if ((string) $booking['status'] !== 'confirmed' || (int) ($booking['is_cod'] ?? 0) !== 1) {
            throw new RuntimeException('Only a pay-on-boarding ticket can be undone here — use Cancel on the ticket instead. / यो टिकट यहाँबाट undo हुँदैन — Cancel प्रयोग गर्नुहोस्।');
        }
        $window  = max(1, Settings::getInt('quick_ticket_undo_min', 10));
        $created = strtotime((string) ($booking['created_at'] ?? ''));
        if ($created === false || (time() - $created) > $window * 60) {
            throw new RuntimeException('The free undo window (' . $window . ' min) has passed — use Cancel on the ticket. / ' . $window . ' मिनेटको undo समय सकियो — Cancel प्रयोग गर्नुहोस्।');
        }
        $paid = Database::exists(
            "SELECT 1 FROM payments WHERE booking_id = :b AND status = 'verified' AND method <> 'cod'",
            ['b' => (int) $booking['id']]
        );
        if ($paid) {
            throw new RuntimeException('A paid ticket cannot be undone here — use Cancel on the ticket. / भुक्तानी भइसकेको टिकट Cancel बाट मात्र रद्द हुन्छ।');
        }
        // 'undo' (7 Sep 2026): the office bell reads "Ticket undone" and the
        // fan-out sends the passenger one short undo line instead of the
        // "CANCELLED · refund ₹0" pair — see BookingService::cancel().
        $result = BookingService::cancel($pnr, self::UNDO_NOTE, true, 'undo');

        return [
            'ok'           => true,
            'pnr'          => $pnr,
            'status'       => 'cancelled',
            'refundAmount' => (float) ($result['refund']['amount'] ?? 0),
            'windowMin'    => $window,
        ];
    }

    /**
     * How many pay-on-boarding tickets one number may hold unpaid at once
     * through the passenger door (7 Sep 2026). A QuickBot ticket confirms
     * on the spot with no money down, so nothing else stops one phone from
     * parking seats on every date of the month — a family booking out,
     * back and a cousin's trip is three, and that is the default cap
     * (`quick_ticket_max_open`, 0 = no cap). The desk sells on the office
     * phone all day and is not counted; a ticket the counter has settled
     * (payment 'verified') or that has departed no longer counts either.
     * The seat map stays open to the passenger regardless.
     */
    private static function assertCustomerOpenCap(string $phone, bool $own = true): void
    {
        $cap = Settings::getInt('quick_ticket_max_open', 3);
        if ($cap <= 0) {
            return;
        }
        $open = (int) Database::scalar(
            "SELECT COUNT(*) FROM bookings b
               JOIN booking_legs l ON l.booking_id = b.id AND l.leg_type = 'outbound'
              WHERE b.contact_phone = :p AND b.status = 'confirmed' AND b.is_cod = 1
                AND l.travel_date >= CURDATE()
                AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.booking_id = b.id AND p.status = 'verified')",
            ['p' => $phone]
        );
        if ($open >= $cap && !$own) {
            // round 3 (R5): a number somebody else typed — nothing about its tickets is told
            throw new RuntimeException('That number cannot take another pay-on-boarding ticket right now — choose UPI to pay now, or call the office. / त्यो नम्बरमा अहिले अर्को बसमा तिर्ने टिकट बन्न सक्दैन — UPI बाट तिर्नुहोस् वा अफिसमा फोन गर्नुहोस्।');
        }
        if ($open >= $cap) {
            throw new RuntimeException('This number already holds ' . $open . ' pay-on-boarding ticket' . ($open === 1 ? '' : 's') . ' not paid yet — pay one at the counter or cancel one first; the seat map is open for more. / यो नम्बरमा भुक्तानी बाँकी ' . $open . ' टिकट छन् — एउटा काउन्टरमा तिर्नुहोस् वा रद्द गर्नुहोस्; थप बुकिङ सिट नक्साबाट गर्न सकिन्छ।');
        }
    }

    /**
     * A passenger who already holds a live ticket on this bus and date
     * (made in the last hour) almost certainly double-tapped, or is
     * re-trying after a slow network. The desk sells many tickets to one
     * office phone all day, so this guard is customer-only.
     */
    private static function assertCustomerNotRepeating(string $phone, int $routeId, string $travelDate, bool $own = false, array $browserPnrs = [], string $more = ''): void
    {
        $find = static fn(): ?array => Database::fetch(
            "SELECT b.id, b.pnr, b.status, b.expires_at FROM bookings b
               JOIN booking_legs l ON l.booking_id = b.id AND l.leg_type = 'outbound'
               JOIN schedules s ON s.id = l.schedule_id
              WHERE b.contact_phone = :p AND s.route_id = :r AND l.travel_date = :d
                AND b.status IN ('pending','confirmed')
                AND b.created_at > (NOW() - INTERVAL 60 MINUTE)
           ORDER BY b.id DESC LIMIT 1",
            ['p' => $phone, 'r' => $routeId, 'd' => $travelDate]
        );
        $row = $find();
        /* tix1: this browser's own hold ran out and the 5-minute sweep has not come by yet - free it now (never one with a
           payment on its way), so "hold a seat again" does not answer "pay for the seat you just lost" */
        if ($row !== null && (string) $row['status'] === 'pending' && (string) ($row['expires_at'] ?? '') !== '' && strtotime((string) $row['expires_at']) < time()
            && in_array(strtoupper((string) $row['pnr']), $browserPnrs, true)) {
            require_once __DIR__ . '/holdrelease.php';
            HoldRelease::expireStale(1, [(int) $row['id']]);
            $row = $find();
        }
        /* tix1 (24 Dec 2026): made by this very browser - its own ticket is opened; "more" is the passenger's explicit
           "another ticket for the rest of my group" on that screen (the open-ticket cap still applies). It names the ticket
           they were shown: when the answer to that extra sale is lost, the next tap opens the extra ticket, never a third */
        if ($row !== null && in_array(strtoupper((string) $row['pnr']), $browserPnrs, true)) {
            if ($more !== '' && $more === strtoupper((string) $row['pnr'])) {
                return;
            }
            throw new QuickTicketAlreadyYours(strtoupper((string) $row['pnr']));
        }
        if ($row !== null && !$own) {
            // round 3 (R5): the number is not proven to be the requester's own — its PNR is never told
            throw new RuntimeException('A booking for this bus on ' . formatDate($travelDate) . ' was just made with this number. If you cannot see the ticket, please call the office. / यो नम्बरबाट ' . formatDate($travelDate) . ' को यही बसको बुकिङ भर्खरै भएको छ। टिकट नदेखिए अफिसमा फोन गर्नुहोस्।');
        }
        if ($row !== null) {
            throw new RuntimeException('You already have a ticket on this bus for ' . formatDate($travelDate) . ' — PNR ' . $row['pnr'] . '. Open My Bookings to see it. / यो बसमा ' . formatDate($travelDate) . ' को टिकट (PNR ' . $row['pnr'] . ') पहिले नै छ — My Bookings हेर्नुहोस्।');
        }
    }

    /**
     * Round 3 (R5): the double-tap guard for a ticket a WhatsApp chat makes for a number it TYPED — keyed on what this
     * chat itself sold in the last hour (its own PNRs, safe to name), never on the bookings that number already holds.
     *
     * @param list<string> $chatPnrs
     */
    private static function assertChatNotRepeating(array $chatPnrs, int $routeId, string $travelDate): void
    {
        $chatPnrs = array_values(array_filter($chatPnrs, static fn(string $p): bool => $p !== ''));
        if ($chatPnrs === []) {
            return;
        }
        $in = implode(',', array_fill(0, count($chatPnrs), '?'));
        $row = Database::fetch(
            "SELECT b.pnr FROM bookings b
               JOIN booking_legs l ON l.booking_id = b.id AND l.leg_type = 'outbound'
               JOIN schedules s ON s.id = l.schedule_id
              WHERE b.pnr IN ($in) AND s.route_id = ? AND l.travel_date = ?
                AND b.status IN ('pending','confirmed')
                AND b.created_at > (NOW() - INTERVAL 60 MINUTE)
           ORDER BY b.id DESC LIMIT 1",
            array_merge($chatPnrs, [$routeId, $travelDate])
        );
        if ($row !== null) {
            throw new RuntimeException('This chat just booked this bus for ' . formatDate($travelDate) . ' — PNR ' . $row['pnr'] . '. Send "book another" in words if you need one more. / यो च्याटबाट भर्खरै यही बसको ' . formatDate($travelDate) . ' को टिकट (PNR ' . $row['pnr'] . ') बनिसकेको छ।');
        }
    }

    public static function isSeatClash(string $message): bool
    {
        return preg_match('/just been taken|booked by someone else|currently booking these seats/i', $message) === 1;
    }

    /**
     * ag1 (3 Dec 2026): the plan must be exactly the chosen bus + berths, else nothing is sold.
     *
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $exact scheduleId, seats[]
     * @throws QuickTicketPlanChanged
     */
    private static function assertExactSeats(array $plan, array $exact): void
    {
        $got  = array_map('strval', (array) ($plan['seats'] ?? []));
        $want = array_map('strval', (array) ($exact['seats'] ?? []));
        sort($got);
        sort($want);
        if ($want === [] || $got !== $want || (int) ($plan['scheduleId'] ?? 0) !== (int) ($exact['scheduleId'] ?? 0)) {
            throw new QuickTicketPlanChanged(
                'The chosen seats can no longer be sold as chosen (' . implode(', ', $want) . ') — pick the seats again. / छानेको सिट अब मिलेन — फेरि सिट छान्नुहोस्।',
                $plan
            );
        }
    }

    /** The exact request shape api/book.php hands BookingService::create(). */
    private static function requestFor(array $plan, string $name, string $phone, ?string $gender, string $idType, array $given, string $referralCode = '', string $country = ''): array
    {
        $passengers = [];
        foreach ($plan['seats'] as $i => $seat) {
            $g       = is_array($given[$i] ?? null) ? $given[$i] : [];
            $paxName = self::paxName($g['name'] ?? '');
            $paxGen  = in_array($g['gender'] ?? '', ['Male', 'Female', 'Other'], true) ? (string) $g['gender'] : null;
            $passengers[] = [
                'seat'    => $seat,
                // A party under one name is numbered after the buyer, like the seat map does.
                'name'    => $paxName !== '' ? $paxName : ($i === 0 ? $name : $name . ' (' . ($i + 1) . ')'),
                'age'     => isset($g['age']) && $g['age'] !== '' ? (int) $g['age'] : null,
                'gender'  => $paxGen ?? ($i === 0 ? $gender : null),
                'special' => null,
            ];
        }

        return [
            'routeId'         => (int) $plan['routeId'],
            'travelDate'      => (string) $plan['date'],
            'scheduleId'      => (int) $plan['slot'] > 1 ? (int) $plan['scheduleId'] : 0,
            'seats'           => $plan['seats'],
            'passengers'      => $passengers,
            /* 24 Sep 2026: the country rides on the contact too, so
               bookings.contact_country_code is stamped (Notify's first
               choice) rather than inferred from the ID type alone. */
            'contact'         => ['phone' => $phone, 'email' => '', 'idType' => $idType, 'idNum' => '', 'country' => $country],
            'bookingMode'     => $plan['bookingMode'],
            'cabinType'       => $plan['bookingMode'] !== null ? 'single' : null,
            'sharingTier'     => null,
            'boarding'        => (string) $plan['boarding'],
            'drop'            => (string) ($plan['drop'] ?? ''),
            'originTown'      => (string) $plan['boardingName'],
            'couponCode'      => '',
            'pointsRequested' => 0,
            // A passenger's optional agent code (SHG-NNN): create() resolves it
            // to sold_by_admin_id; an unknown code never blocks the sale.
            'referralCode'    => $referralCode,
            'paymentMethod'   => 'cash',
            'isCod'           => false,
        ];
    }

    /** tix2: a typed passenger name, or '' when it is not one (a letter, digits only, a list): the name is optional, so junk never refuses a sale. */
    private static function paxName(mixed $raw): string
    {
        if (!is_scalar($raw)) {
            return '';
        }
        $n = trim((string) preg_replace('/\s+/u', ' ', Security::clean($raw, 120)));
        return mb_strlen($n) >= 2 && preg_match('/\p{L}/u', $n) === 1 ? $n : '';
    }

    /**
     * tix2: who the ticket names, in the order they were typed. filler = "Ram (2)", nobody gave that name.
     * The ticket is already sold here: a failed read may never turn into a failed sale.
     *
     * @return list<array{name: string, seat: string, filler: bool}>
     */
    private static function people(int $bookingId, string $coach, string $mode): array
    {
        try {
            return array_map(static fn(array $p): array => [
                'name'   => (string) $p['full_name'],
                'seat'   => (string) (self::seatLabels([(string) $p['seat_no']], $coach, $mode)[0] ?? ''),
                'filler' => preg_match('/\(\d+\)$/', (string) $p['full_name']) === 1,
            ], Database::fetchAll('SELECT full_name, seat_no FROM booking_passengers WHERE booking_id = :b ORDER BY id', ['b' => $bookingId]));
        } catch (Throwable $e) {
            Logger::error('QuickTicket passenger list failed', ['booking' => $bookingId, 'e' => $e->getMessage()]);
            return [];
        }
    }

    /** What the desk screen shows after the sale. */
    private static function result(array $booking, array $plan, string $name, string $phone, float $t0, bool $customer = false): array
    {
        $bid       = (int) $booking['id'];
        $pnr       = (string) $booking['pnr'];
        $confirmed = (string) ($booking['status'] ?? '') === 'confirmed';

        // The ticket image, rendered now: the desk sees it on screen and the
        // WhatsApp fetch (Twilio pulls the URL itself) never waits on a cold render.
        // A PENDING customer booking (pay-at-counter switched off) has no ticket
        // yet — download-ticket.php refuses it — so nothing is rendered.
        $png = '';
        if ($confirmed) {
            try {
                $png = Ticket::pngPath($bid);
            } catch (Throwable $e) {
                Logger::error('QuickTicket PNG render failed', ['pnr' => $pnr, 'e' => $e->getMessage()]);
            }
        }

        $ticket = Database::fetch('SELECT ticket_number FROM tickets WHERE booking_id = :b LIMIT 1', ['b' => $bid]);
        $seats  = array_map('strval', pluck(Database::fetchAll(
            'SELECT seat_no FROM booking_seats WHERE booking_id = :b AND released_at IS NULL ORDER BY seat_no',
            ['b' => $bid]
        ), 'seat_no'));
        $total = (float) ($booking['total_amount'] ?? 0);

        $out = [
            'ok'           => true,
            'pnr'          => $pnr,
            'ticketNumber' => (string) ($ticket['ticket_number'] ?? ''),
            'bookingId'    => $bid,
            'status'       => (string) ($booking['status'] ?? ''),
            'isCod'        => !empty($booking['is_cod']),
            'paymentMethod'=> (string) ($booking['payment_method'] ?? ''),
            'name'         => $name,
            'phone'        => $phone,
            'seats'        => $seats !== [] ? $seats : $plan['seats'],
            'seatLabels'   => self::seatLabels($seats !== [] ? $seats : $plan['seats'], (string) ($plan['coach'] ?? ''), (string) (($booking['booking_mode'] ?? '') ?: ($plan['bookingMode'] ?? ''))),
            'people'       => self::people($bid, (string) ($plan['coach'] ?? ''), (string) (($booking['booking_mode'] ?? '') ?: ($plan['bookingMode'] ?? ''))),
            'total'        => $total,
            'totalLabel'   => inr($total),
            'date'         => (string) $plan['date'],
            'dateLabel'    => (string) $plan['dateLabel'],
            'depTime'      => (string) $plan['depTime'],
            'route'        => $plan['from'] . ' → ' . $plan['to'],
            'direction'    => (string) $plan['direction'],
            'boarding'     => (string) $plan['boarding'],
            'boardingName' => (string) $plan['boardingName'],
            'boardingCode' => (string) $plan['boardingCode'],
            'boardingTime' => (string) $plan['boardingTime'],
            // ob1: the pickup's pin - the ticket's "where do I go" QR
            'boardingLat'  => $plan['boardingLat'] ?? null,
            'boardingLng'  => $plan['boardingLng'] ?? null,
            // Keyed links — the PNG (WhatsApp / phone) and the PDF (print).
            // Null while a booking is still pending: there is no ticket yet.
            'imageUrl'     => $confirmed ? Ticket::imageUrl($pnr) : null,
            'viewUrl'      => $confirmed ? Ticket::imageUrl($pnr) . '&view=1' : null,
            'pdfUrl'       => $confirmed ? Ticket::downloadUrl($pnr) : null,
            'printUrl'     => $confirmed ? Ticket::downloadUrl($pnr) . '&print=1' : null,
            'adminUrl'     => '/admin/booking-view.php?pnr=' . rawurlencode($pnr),
            'pngReady'     => $png !== '' && is_file($png),
            // tkt (22 Dec 2026): print A4 / 80 mm / PDF / PNG / share / copy, no WhatsApp API needed
            'acts'         => $confirmed && !$customer ? TicketActions::links($booking) : null,
            'whatsapp'     => self::whatsappStatus($booking, $phone),
            'elapsedMs'    => (int) round((microtime(true) - $t0) * 1000),
        ];

        /* app1226: the desk's card says what was taken and what the crew must still collect */
        if (!$customer && (float) ($booking['advance_amount'] ?? 0) > 0) {
            $out['advance'] = ['paid' => (float) $booking['advance_amount'], 'balance' => max(0.0, round($total - (float) $booking['advance_amount'], 2))];
        }
        $advNow = null;
        if ((float) ($booking['advance_amount'] ?? 0) > 0 && !$confirmed) {
            require_once __DIR__ . '/advancepay.php';
            $advNow = (float) $booking['advance_amount'];
        }
        if ($customer) {
            /* The app adopts the booking straight into its local store
               (bookingFromServer) and opens its normal ticket screen — the
               same payload /api/track.php and /api/my-bookings.php send. */
            $detail = null;
            try {
                $detail = BookingService::detail($pnr);
            } catch (Throwable $e) {
                Logger::error('QuickTicket detail failed', ['pnr' => $pnr, 'e' => $e->getMessage()]);
            }
            $out['customer'] = $detail !== null ? shg_customer_payload($detail) : null;
            // Payment targets for the pending (pay-at-counter OFF) path — what api/book.php returns.
            $out['payment'] = [
                'upiId'     => Settings::getString('upi_id', ''),
                'upiName'   => Settings::getString('upi_name', ''),
                'esewaId'   => Settings::getString('esewa_id', ''),
                'esewaName' => Settings::getString('esewa_name', ''),
                'upiLink'   => upiLink(Settings::getString('upi_id', ''), Settings::getString('upi_name', ''), $advNow ?? $total, $pnr),
            ];
            /* adv1: what the passenger pays now (the advance), what stays for boarding, and the owner's rule */
            $out['advance'] = $advNow !== null
                ? ['now' => $advNow, 'balance' => max(0.0, round($total - $advNow, 2)), 'note' => AdvancePay::NO_REFUND] : null;
            /* app1226: the bank confirms this one by itself - the card sends the passenger straight to that page */
            require_once __DIR__ . '/paypage.php';
            $out['instant']    = !$confirmed && PayPage::instantReady($booking);
            $out['verifyTime'] = Settings::getString('verify_time_text', '1–3 minutes');
            $out['adminUrl']   = null;
            /* st1: for the ticket link's page (b.php): the ticket's own page, and the one to forward to the family (no download key) */
            require_once __DIR__ . '/ticketlink.php';
            $out['ticketPage'] = $confirmed ? TicketLink::forBooking($bid) : '';
            $out['familyLink'] = $confirmed ? Ticket::trackUrl($pnr) : '';
            $out['acts']       = null;   // tkt: the desk's print / share links are staff only
            /* The passenger is told only whether their ticket went and to
               which number. Which provider the office uses, whether it is
               configured, the click-to-chat link the DESK sends by hand and —
               since 7 Sep 2026 — the provider's own refusal text are the
               office's business, not the buyer's. (The app reads `sent` and
               `to`; api/quick-ticket.php's staff door keeps the full block.) */
            $out['whatsapp'] = [
                'sent' => (bool) ($out['whatsapp']['sent'] ?? false),
                'to'   => (string) ($out['whatsapp']['to'] ?? ''),
            ];
            // Free undo window for a mistaken one-click tap (customerUndo).
            /* tix1 (24 Dec 2026): how long the unpaid seat really stays (seconds from now, so a wrong phone clock does not
               matter). Nobody was told; a buyer who paid after it had a released seat and a refused UTR. */
            $heldTs = !$confirmed ? strtotime((string) Database::scalar('SELECT expires_at FROM bookings WHERE id = :i', ['i' => $bid], '')) : false;
            $out['expiresIn'] = $heldTs !== false ? max(0, $heldTs - time()) : null;
            $out['undoMin']    = $confirmed && !empty($booking['is_cod']) ? max(1, Settings::getInt('quick_ticket_undo_min', 10)) : 0;
        }

        return $out;
    }

    /* =================================================================
     *  WhatsApp outcome
     * ================================================================= */

    /**
     * Did the automatic WhatsApp go? Read back from Notify's per-request
     * journal (bookingConfirmed ran inside create()'s post-commit fan-out).
     * Always carries a click-to-chat link so the desk can send by hand when
     * the sender is not live yet (Twilio WhatsApp KYC pending) or a send failed.
     *
     * @return array{attempted: bool, sent: bool, driver: string, configured: bool, to: string, link: string, reason: string, paused: bool, pausedUntil: string, pausedWhy: string}
     */
    public static function whatsappStatus(array $booking, string $phone): array
    {
        $driver     = Settings::getString('whatsapp_driver', 'click_to_chat');
        $configured = match ($driver) {
            'twilio'    => Settings::getString('twilio_account_sid', '') !== ''
                           && Settings::getString('twilio_auth_token', '') !== ''
                           && Settings::getString('twilio_whatsapp_from', '') !== '',
            'cloud_api' => Settings::getString('whatsapp_api_token', '') !== ''
                           && Settings::getString('whatsapp_phone_id', '') !== '',
            'aisensy'   => (static function (): bool { require_once ROOT_PATH . '/whatsapp/aisensy.php'; return AiSensyAPI::enabled(); })(),
            default     => false,
        };
        $to   = Notify::whatsappNumberFor($booking);
        $tail = substr(preg_replace('/\D/', '', $phone) ?? '', -8);
        $hit  = null;
        foreach (array_reverse(Notify::whatsappJournal()) as $j) {
            if ($tail !== '' && str_ends_with((string) ($j['to'] ?? ''), $tail)) {
                $hit = $j;
                break;
            }
        }
        $link = ($hit !== null && !empty($hit['link'])) ? (string) $hit['link'] : self::shareLink($booking, $to);
        /* Sender breaker (7 Sep 2026): Twilio is refusing the whole account
           (Trust Hub KYC pending, bad credentials), so automatic sends are
           paused and this ticket went out as a click-to-chat link. The desk
           reads the real reason and the time it resumes by itself, instead of
           "provider refused" on every sale. Only meaningful under the Twilio
           driver: a pause row left over from an earlier Twilio spell must not
           make a Cloud API failure read as "Twilio is refusing the account". */
        $pause = $driver === 'twilio' ? Notify::twilioPause() : null;

        /* 5 Oct 2026: since 3 Oct the ticket really goes out on AiSensy (the
           approved template, recorded in wa_ticket_queue / message_logs) while
           the Meta number above refuses everything - so the desk never saw
           "ticket sent on WhatsApp" for a ticket that had in fact gone. */
        $sent = $hit !== null && !empty($hit['ok']);
        $bid  = (int) ($booking['id'] ?? 0);
        if (!$sent && $bid > 0) {
            try {
                $sent = Database::exists(
                    "SELECT 1 FROM message_logs WHERE booking_id = :b AND provider = 'aisensy' AND status = 'sent'",
                    ['b' => $bid]
                ) || Database::exists(
                    "SELECT 1 FROM wa_ticket_queue WHERE booking_id = :b AND role = 'customer' AND status IN ('sent','delivered','read')",
                    ['b' => $bid]
                );
                if ($sent) {
                    $driver = 'aisensy';
                    $hit = ($hit ?? []) + ['reason' => ''];
                    $hit['reason'] = '';
                }
            } catch (Throwable $e) {
                // wa_ticket_queue missing on an older install - the Meta answer stands
            }
        }

        return [
            'attempted'   => $hit !== null,
            'sent'        => $sent,
            'driver'      => $driver,
            'configured'  => $configured,
            'to'          => $to !== '' ? '+' . $to : '',
            'link'        => $link,
            'reason'      => (string) ($hit['reason'] ?? ''),
            'paused'      => $pause !== null,
            'pausedUntil' => $pause !== null ? date('H:i', $pause['until']) : '',
            'pausedWhy'   => $pause !== null ? (string) $pause['message'] : '',
        ];
    }

    /** One-tap click-to-chat carrying the ticket image — the manual fallback. */
    public static function shareLink(array $booking, string $toDigits = ''): string
    {
        $pnr = (string) ($booking['pnr'] ?? '');
        if ($toDigits === '') {
            $toDigits = Notify::whatsappNumberFor($booking);
        }
        if ($toDigits === '' || $pnr === '') {
            return '';
        }
        $company = Settings::getString('company_name', APP_NAME);
        $text = "🚌 " . $company . "\n"
              . "टिकट confirm भयो ✅ / Ticket CONFIRMED\n"
              . "PNR: " . $pnr . "\n"
              . "जम्मा / Total: " . inr((float) ($booking['total_amount'] ?? 0)) . "\n"
              . "E-Ticket (image): " . Ticket::imageUrl($pnr) . "\n"
              . "धन्यवाद · " . $company;

        return whatsappLink($toDigits, $text);
    }
}
