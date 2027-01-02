<?php
/**
 * =====================================================================
 *  BookingService — the transactional heart of the system.
 *
 *  Creating a booking, verifying a payment, confirming, cancelling and
 *  refunding all live here so the rules are enforced in exactly one
 *  place. Every write runs inside a database transaction; a seat clash
 *  or a validation failure rolls the whole thing back rather than
 *  leaving a half-booked PNR behind.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

// Counter-agent wallet — confirm/reject/cancel and counterSale() all credit
// or reverse it, so it is a hard dependency of this service rather than
// something each entry point has to remember to include.
require_once __DIR__ . '/agentwallet.php';
// Every booking change below ends in TicketSync::afterBookingChange() (1 Oct
// 2026): the one place that re-mints the QR, redraws the PNG, voids a
// cancelled ticket, audits and tells the passenger - after the commit.
require_once __DIR__ . '/ticketsync.php';
require_once __DIR__ . '/bookgeo.php';   // 25 Nov 2026 cp1: where the ticket was cut

final class BookingService
{
    /**
     * Hours after a bus's SCHEDULED departure that an AGENT (valid SHG-NNN
     * code) may still record a NEW ticket on it through the customer app —
     * the "chuteko + 24 ghanta" late-booking window (owner ask, 3 Sep 2026).
     * Anonymous customers are never granted this. Mirrors the counter-side
     * TripStatus::COUNTER_LATE_HOURS.
     */
    public const LATE_BOOK_HOURS = 24;

    /**
     * Sentinel a client posts as `boarding` / `drop` to say "the passenger
     * typed their own point" (owner ask, 17 Sep 2026). The text then arrives
     * in boardingOther / dropOther — api/book.php for create(), $data for
     * counterSale(). Free text is accepted ONLY behind this sentinel; see the
     * "Other" pickup / drop block in create() and manualStop().
     */
    public const BOARDING_OTHER = '__other__';

    /**
     * Create a pending booking.
     *
     * The $request array is already-validated input from the API layer:
     *   routeId, travelDate, seats[], passengers[], contact{},
     *   bookingMode, sharingTier, couponCode, pointsRequested,
     *   referralCode, isCod, returnLeg{?}
     *
     * @param array<string, mixed> $request
     * @param array<string, mixed>|null $seller  Counter mode (3 Sep 2026): a signed-in
     *        staff member selling through the customer app. Keys: adminId,
     *        source (agent|counter|admin), paymentMethod (cash|upi|esewa|bank),
     *        discountType (flat|percent), discountValue, note. Only the API layer
     *        builds this, from the SESSION — never from the request body. When
     *        null (every anonymous customer) this function behaves exactly as before.
     * @return array<string, mixed> the created booking (with pnr)
     * @throws RuntimeException on any rule violation (message is user-safe)
     */
    /**
     * Does booking_passengers carry the special_need column yet? Checked once
     * per request so a live server that has not run the migration keeps
     * booking normally (the flag is simply not stored).
     */
    /**
     * WHERE this ticket was sold and WHICH COMPANY issued it, frozen onto the
     * booking, plus what the customer was quoted in their own money at an NPR
     * desk (4 Oct 2026; ported from the finish-20260927 line).
     *
     * The desk used to be read back at print time through the seller's
     * admin_profiles row - today's desk for that person, and for a clerk's
     * sale the row of the AGENT the sale is re-credited to a moment later
     * (attributeDeskSale). So this takes the CLERK's id, before that happens.
     * An online sale has no desk and stays NULL; a clerk nobody has put on a
     * desk stays NULL too - a wrong town on a ticket is worse than no town.
     * Empty until database/upgrade-2026-10-04-counter-desks.sql has run, so
     * the file may be deployed first.
     *
     * @return array<string,mixed> merged into the bookings insert
     */
    private static function deskStamp(?int $clerkAdminId, float $totalInr): array
    {
        /* 31 Oct 2026 (owner: "aafule kateko ticket"): who cut it, kept even after
           attributeDeskSale credits the sale to another agent code. */
        $out = $clerkAdminId !== null && $clerkAdminId > 0 && CounterDesk::hasColumn('bookings', 'booked_by_admin_id')
            ? ['booked_by_admin_id' => $clerkAdminId] : [];
        if (!CounterDesk::stampColumn()) {
            return $out;
        }
        $code = CounterDesk::codeForSale($clerkAdminId);
        if ($code === null) {
            return $out;
        }
        $out['counter_code'] = $code;
        if (CounterDesk::hasColumn('bookings', 'entity')) {
            $out['entity'] = CounterDesk::entity($code);
        }

        /* INR stays the currency the books run in. At an NPR desk we also
           freeze what the window said out loud, with the rate used at that
           second - a rate change tomorrow never rewrites this ticket. */
        $fx = CounterDesk::convert($totalInr, $code);
        if ($fx['currency'] !== 'INR' && CounterDesk::frozenColumns()['bookings']) {
            $out['fx_currency'] = $fx['currency'];
            $out['fx_rate']     = $fx['rate'];
            $out['fx_total']    = $fx['amount'];
        }

        return $out;
    }

    /**
     * 25 Nov 2026 (wx1, owner: "payment ma NPR ki INR choose garna milos"): a CUSTOMER
     * (no seller, so no desk code) who chose NPR on the SmartBook card gets the NPR total
     * frozen on the sale at today's company rate (npr_per_inr) - the same three columns an
     * NPR desk fills, so the ticket prints NPR as the main amount (Ticket::isNprSale).
     * INR stays the currency the books run in. Nothing without the fx columns
     * (upgrade-2026-10-04-counter-desks.sql) or with customer_currency_choice_on off.
     *
     * @param array<string, mixed> $request
     * @param array<string, mixed>|null $seller
     * @return array<string, mixed> merged into the bookings insert
     */
    private static function customerFxStamp(array $request, ?array $seller, float $totalInr): array
    {
        if ($seller !== null || strtoupper((string) ($request['payCurrency'] ?? '')) !== 'NPR'
            || !Settings::getBool('customer_currency_choice_on', true) || !CounterDesk::frozenColumns()['bookings']) {
            return [];
        }
        $rate = Settings::getFloat('npr_per_inr', defined('NPR_PER_INR') ? (float) NPR_PER_INR : 1.6);
        $rate = $rate > 0 ? round($rate, 4) : 1.6;

        return ['fx_currency' => 'NPR', 'fx_rate' => $rate, 'fx_total' => (float) round($totalInr * $rate)];
    }

    /**
     * wx1 (25 Nov 2026): a booking's frozen local total follows a new INR total
     * (a seat cancelled, a fare corrected) at the SAME frozen rate, so the ticket
     * and pay.php never ask for the NPR of the old fare. [] when nothing is frozen.
     * @param array<string,mixed> $row the bookings row (SELECT *)
     * @return array<string,mixed> merged into the bookings update
     */
    public static function fxFollow(array $row, float $newTotalInr): array
    {
        $cur  = strtoupper((string) ($row['fx_currency'] ?? ''));
        $rate = (float) ($row['fx_rate'] ?? 0);
        if ($cur === '' || $cur === 'INR' || $rate <= 0 || !array_key_exists('fx_total', $row)) {
            return [];
        }
        return ['fx_total' => (float) round($newTotalInr * $rate)];
    }

    /**
     * What the drawer physically received, when that is not rupees.
     * payments.amount stays the INR the ledger sums; local_amount is the NPR
     * the clerk counted, so a Nepalgunj day sheet balances in the money that
     * is actually in the box (OfficeReport::collected() already sums it).
     *
     * @return array<string,mixed> merged into the payments insert
     */
    private static function tenderStamp(?int $clerkAdminId, float $amountInr): array
    {
        if (!CounterDesk::frozenColumns()['payments']) {
            return [];
        }
        $code = CounterDesk::codeForSale($clerkAdminId);
        if ($code === null) {
            return [];
        }
        $out = CounterDesk::hasColumn('payments', 'entity') ? ['entity' => CounterDesk::entity($code)] : [];
        $fx  = CounterDesk::convert($amountInr, $code);
        if ($fx['currency'] !== 'INR') {
            $out['local_currency'] = $fx['currency'];
            $out['local_amount']   = $fx['amount'];
            $out['fx_rate']        = $fx['rate'];
        }

        return $out;
    }

    /**
     * A desk takes only the money it has somewhere to put. Enforced here, at
     * the register, not just by hiding a chip in the browser. A clerk with no
     * desk, or a desk with no rule, may take anything - as before.
     */
    private static function assertDeskTakes(?int $clerkAdminId, string $method): void
    {
        $code = CounterDesk::codeForSale($clerkAdminId);
        if ($code !== null && !CounterDesk::allowsMethod($code, $method)) {
            throw new RuntimeException(
                'This desk (' . $code . ') does not take ' . strtoupper($method) . ' - choose '
                . strtoupper(implode(' / ', CounterDesk::allowedMethods($code) ?? [])) . '.'
            );
        }
    }

    /**
     * 21 Nov 2026 (owner: "Nepali counter ma Rupaidiha to Gujarat matra ticket
     * katna milos"): a desk set to one run sells only that run - the Nepal
     * desks (default_direction toIndia) never cut a Gujarat -> Nepal ticket.
     * Until now the direction only chose which run the screen opened on.
     * Switch desk_one_way_on (default on). A desk with no direction, or a
     * clerk with no desk, sells both runs as before.
     */
    private static function assertDeskDirection(?int $clerkAdminId, int $routeId): void
    {
        if (!Settings::getBool('desk_one_way_on', true)) {
            return;
        }
        $code = CounterDesk::codeForSale($clerkAdminId);
        // Owner (21 Nov 2026): "only the Nepali counter" - an India desk (Rupaidiha too) keeps selling both ways.
        $nepalDesk = $code !== null && (CounterDesk::entity($code) === 'NP' || CounterDesk::currency($code) === 'NPR');
        $want = $nepalDesk ? CounterDesk::direction($code) : '';
        if ($want === '') {
            return;
        }
        $route = Database::fetch('SELECT from_city, to_city FROM routes WHERE id = :i', ['i' => $routeId]);
        if ($route === null) {
            return;
        }
        $dir = Boarding::routeDirection($route);
        if ($dir !== $want) {
            throw new RuntimeException($want === 'toIndia'
                ? 'यो काउन्टर (' . $code . ') ले रुपैडिहा → गुजरात टिकट मात्र काट्छ। · This desk sells Rupaidiha → Gujarat tickets only.'
                : 'यो काउन्टर (' . $code . ') ले गुजरात → नेपाल टिकट मात्र काट्छ। · This desk sells Gujarat → Nepal tickets only.');
        }
    }

    private static function paxSpecialColumn(): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = Database::fetch("SHOW COLUMNS FROM booking_passengers LIKE 'special_need'") !== null;
            } catch (Throwable $e) {
                $has = false;
            }
        }
        return $has;
    }

    /**
     * One passenger document field (id_type / id_number / nationality) as it
     * is stored: the traveller's own value, else $fallback (the contact's
     * document for the primary passenger), cleaned to the column width and
     * NULL when both are blank — so an untouched row reads as "not given",
     * never as an empty string the manifest would print. 17 Sep 2026.
     */
    private static function paxIdField(mixed $own, mixed $fallback): ?string
    {
        $v = Security::clean((string) (is_scalar($own) ? $own : ''), 60);
        if ($v === '') {
            $v = Security::clean((string) (is_scalar($fallback) ? $fallback : ''), 60);
        }
        return $v !== '' ? $v : null;
    }

    /** 13 Nov 2026 (mg20): the part of the last create()'s desk discount that is the seller's own (above any running offer). */
    private static float $deskCharge = 0.0;

    public static function deskCharge(): float
    {
        return self::$deskCharge;
    }

    /** 15 Nov 2026: the desk's note for the ticket — one line, at most 80 characters, '' when blank. */
    public static function ticketNoteClean(string $raw): string
    {
        $one = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $raw) ?? '';
        $one = trim(preg_replace('/\s{2,}/u', ' ', $one) ?? '');
        return mb_substr(Security::clean($one, 100), 0, 80);
    }

    /**
     * 19 Nov 2026 (blueprint "पैसा कहिले? · When will they pay"): a desk's
     * optional cash note, cleaned to {when: full|partial|later, amount?, date?, note?}.
     * Null when nothing usable was sent. Never invents a value: a partial
     * without a positive amount, or a date that is not a real Y-m-d, is dropped.
     *
     * @return array<string, mixed>|null
     */
    public static function cashNoteClean(mixed $raw): ?array
    {
        if (is_string($raw) && $raw !== '') {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw)) {
            return null;
        }
        $when = strtolower(trim((string) ($raw['when'] ?? '')));
        if (!in_array($when, ['full', 'partial', 'later'], true)) {
            return null;
        }
        $out = ['when' => $when];
        if ($when === 'partial') {
            $amt = is_numeric($raw['amount'] ?? null) ? round((float) $raw['amount'], 2) : 0.0;
            if ($amt <= 0 || $amt > 1000000) {
                return null;   // "part paid" with no amount says nothing
            }
            $out['amount'] = $amt;
        }
        if ($when !== 'full') {
            $d = trim((string) ($raw['date'] ?? ''));
            if ($d !== '' && Security::isValidDate($d)) {
                $out['date'] = $d;
            }
        }
        $note = self::ticketNoteClean((string) ($raw['note'] ?? ''));
        if ($note !== '') {
            $out['note'] = $note;
        }
        return $out;
    }

    /** Most extra luggage pieces / lap infants one desk ticket may carry (P8-3f / P4-4d). */
    public const LUGGAGE_MAX = 5;
    public const INFANT_MAX  = 4;

    /**
     * 16 Nov 2026 (P8-3f / P4-4d): what the desk added to this ticket, as the
     * bookings columns it is stored in. Read from a SELLER context only
     * (luggagePieces / infantCount, put there by the desk's own API), each
     * behind its owner switch and its column:
     *   luggage  luggage_fee_per_piece > 0 (0 = off); 0..LUGGAGE_MAX pieces
     *   infant   infant_seat_on (off by default); 0..INFANT_MAX and never more
     *            infants than passengers (one lap each), infant_seat_fare each
     *            (default 0 = free)
     * Everything is 0 while a switch is off or a column is missing.
     *
     * @param array<string, mixed> $seller
     * @return array{luggage_pieces: int, luggage_fee: float, infant_count: int, infant_fee: float}
     */
    public static function deskExtras(array $seller, int $paxCount): array
    {
        $out = ['luggage_pieces' => 0, 'luggage_fee' => 0.0, 'infant_count' => 0, 'infant_fee' => 0.0];
        $fee = max(0, Settings::getInt('luggage_fee_per_piece', 0));
        $pcs = max(0, min(self::LUGGAGE_MAX, (int) (is_scalar($seller['luggagePieces'] ?? null) ? $seller['luggagePieces'] : 0)));
        if ($fee > 0 && $pcs > 0 && CounterDesk::hasColumn('bookings', 'luggage_pieces') && CounterDesk::hasColumn('bookings', 'luggage_fee')) {
            $out['luggage_pieces'] = $pcs;
            $out['luggage_fee']    = (float) ($pcs * $fee);
        }
        $inf = max(0, min(self::INFANT_MAX, $paxCount, (int) (is_scalar($seller['infantCount'] ?? null) ? $seller['infantCount'] : 0)));
        if ($inf > 0 && Settings::getBool('infant_seat_on', false)
            && CounterDesk::hasColumn('bookings', 'infant_count') && CounterDesk::hasColumn('bookings', 'infant_fee')) {
            $out['infant_count'] = $inf;
            $out['infant_fee']   = (float) ($inf * max(0, Settings::getInt('infant_seat_fare', 0)));
        }
        return $out;
    }

    /**
     * P8-3f / P4-4d: the part of a booking's total that is desk extras (luggage +
     * lap infants), never commissionable - commission engines take it off
     * total_amount before working out a percent. 0 for every booking without them.
     *
     * @param array<string, mixed> $booking a bookings row
     */
    public static function extrasTotal(array $booking): float
    {
        return round(max(0.0, (float) ($booking['luggage_fee'] ?? 0)) + max(0.0, (float) ($booking['infant_fee'] ?? 0)), 2);
    }

    public static function create(array $request, ?array $seller = null): array
    {
        self::$deskCharge = 0.0;
        $routeId    = (int) $request['routeId'];
        $travelDate = (string) $request['travelDate'];
        $seats      = array_values(array_unique(array_map('strval', $request['seats'] ?? [])));
        $passengers = $request['passengers'] ?? [];
        $contact    = $request['contact'] ?? [];
        $token      = Auth::lockToken();

        /* ---- Shape validation ------------------------------------- */
        if ($seats === []) {
            throw new RuntimeException('Please select at least one seat.');
        }

        // 5 Sep 2026 (bulk booking): a staff sale ($seller present — counter
        // mode, seatmap walk-in, agent) may hold up to counter_max_seats_per_
        // booking (default 20) in ONE booking — a party travelling under one
        // name. Anonymous customers keep the public max_seats_per_booking cap.
        // 7 Oct 2026 (owner): an admin / counter / agent signed in and selling
        // through the PUBLIC flow (agent code, no counter payment) is staff too -
        // the 6-seat customer cap was stopping a party of 7-20 at the desk.
        $maxSeats = self::maxSeatsFor($seller !== null || Auth::isSellingStaff());
        if (count($seats) > $maxSeats) {
            throw new RuntimeException('A single booking may hold at most ' . $maxSeats . ' seats.');
        }

        if (count($passengers) !== count($seats)) {
            throw new RuntimeException('Please enter details for every selected seat.');
        }

        $phone = normalisePhone((string) ($contact['phone'] ?? ''));
        if ($seller !== null && $phone === '') {
            // A walk-in sold from the seat map may have no phone at all — the old
            // counterSale() stored this placeholder; keep the manifest honest.
            $phone = '0000000000';
        } elseif (!Security::isValidPhone($phone, $seller !== null)) {
            // Staff get the 8-15 range the counter UI has always promised.
            throw new RuntimeException('Please enter a valid mobile number.');
        }

        $route = Database::fetch('SELECT * FROM routes WHERE id = :id AND is_active = 1 LIMIT 1', ['id' => $routeId]);
        if ($route === null) {
            throw new RuntimeException('That route is no longer available.');
        }

        /* ---- Which departure (Bus Calendar, 5 Sep 2026) ---------------
           The daily bus is slot 1, resolved by route + date exactly as before.
           An extra bus the office added for the date has its own schedules.id,
           which the app sends as scheduleId; it must belong to this route and
           date or the request is refused. */
        $scheduleIdReq  = (int) ($request['scheduleId'] ?? 0);
        $chosenSchedule = null;
        if ($scheduleIdReq > 0) {
            $chosenSchedule = Database::fetch('SELECT * FROM schedules WHERE id = :id LIMIT 1', ['id' => $scheduleIdReq]);
            if ($chosenSchedule === null || (int) $chosenSchedule['route_id'] !== $routeId || (string) $chosenSchedule['travel_date'] !== $travelDate) {
                throw new RuntimeException('That departure is no longer available — please search again.');
            }
        }

        /* ---- Agent-code resolution + late-booking window --------------
           Resolved UP FRONT — before the sales-window / departed / boarding
           gates — so a counter AGENT (a valid SHG-NNN code typed on the app
           checkout) can record a ticket for a bus that has ALREADY LEFT, for up
           to LATE_BOOK_HOURS after its scheduled departure. The resolver refuses
           disabled / locked / unknown codes and returns null, so $agentOverride
           is false for every anonymous customer and each gate below behaves
           exactly as it always has. The window itself (Boarding::agentGraceOpen)
           requires the bus to have actually departed AND still be inside 24h —
           it can never open a future/未-departed or a long-past trip. */
        $referralCodeClean = strtoupper(Security::clean($request['referralCode'] ?? '', 20));
        if ($referralCodeClean === 'OTHER') { $referralCodeClean = ''; }   // legacy "no agent" sentinel = direct sale
        $soldByAdminId     = $referralCodeClean !== ''
            ? AgentWallet::resolveAgentCodeFromString($referralCodeClean)
            : null;
        /* AG-4 (19 Nov 2026, owner: "agent le aafno naam ma matra ticket katna
           paune"): an AGENT session sells on its own code only. A different
           agent / staff code from an agent - a stale page, a picked list item,
           a crafted request - is refused, never silently re-credited. Staff,
           counter clerks and the office keep choosing any agent. */
        $agentSelf = $seller !== null
            ? (AgentWallet::isAgentRow((int) ($seller['adminId'] ?? 0)) ? (int) $seller['adminId'] : 0)
            : (Auth::isCounterAgent() ? (int) (Auth::admin()['id'] ?? 0) : 0);
        if ($agentSelf > 0 && $referralCodeClean !== '') {
            $codeOwner = AgentWallet::resolveDeskCode($referralCodeClean);
            if ($codeOwner !== null && $codeOwner !== $agentSelf) {
                Logger::warning('Agent tried to sell on another code', ['agent' => $agentSelf, 'code' => $referralCodeClean]);
                throw new RuntimeException('आफ्नै कोडमा मात्र टिकट काट्न मिल्छ — ' . $referralCodeClean
                    . ' अर्को एजेन्टको कोड हो। / You can sell only on your own agent code.', 403);
            }
        }
        // SmartBook v5 D1 (15 Oct 2026): a code typed or carried by a CUSTOMER
        // still credits the agent, but only a signed-in selling-staff session
        // may book a bus that has already left (agent mode on the .network door).
        $agentOverride = $soldByAdminId !== null
            && Auth::isSellingStaff()
            && Boarding::agentGraceOpen($routeId, $travelDate, self::LATE_BOOK_HOURS);

        /* ---- Counter mode (3 Sep 2026) --------------------------------
           ONE booking function for every role. A seller context changes only
           attribution (sold_by / source), the payment record (money already
           taken at the counter -> confirmed + verified now) and the counter
           discount. Pricing, seat rules, gender lock, boarding cut-off and the
           ticket are the same code path a customer runs, so a 5-seat family
           pays the same at the counter as online. */
        $sellerId = null; $sellerSource = 'web'; $counterMethod = null; $counterNote = ''; $deskAgentCode = '';
        if ($seller !== null) {
            $sellerId = (int) ($seller['adminId'] ?? 0);
            if ($sellerId <= 0) {
                throw new RuntimeException('Counter sale needs a signed-in staff member.');
            }
            $sellerSource  = in_array($seller['source'] ?? '', ['agent', 'counter', 'admin'], true) ? (string) $seller['source'] : 'counter';
            $counterMethod = in_array($seller['paymentMethod'] ?? '', ['cash', 'upi', 'esewa', 'bank'], true) ? (string) $seller['paymentMethod'] : 'cash';
            $counterNote   = Security::clean((string) ($seller['note'] ?? ''), 255);
            $deskAgentCode = $referralCodeClean;   // office/counter desk: credited after the sale (attributeDeskSale)
            $referralCodeClean = '';           // the seller IS the agent; a typed code is ignored
            $soldByAdminId     = $sellerId;
            $agentOverride     = Boarding::agentGraceOpen($routeId, $travelDate, self::LATE_BOOK_HOURS);
            // Route restriction + daily cap: the same choke point counterSale uses,
            // BEFORE the transaction so a refusal costs no lock.
            AgentWallet::assertMaySell($sellerId, $routeId);
            self::assertDeskTakes($sellerId, $counterMethod);
            self::assertDeskDirection($sellerId, $routeId);
        }

        /* ---- Any-date sales for staff (6 Sep 2026) ----------------
           A selling staff member (admin / counter / agent — the same rule
           counter mode's canSell uses) may record a ticket for any travel
           date: a paper ticket from three days ago, a group two months
           out. This lifts the CUSTOMER-only gates below — the today floor,
           the 30-day horizon, "bus already departed" and the pickup
           cut-off. It does NOT lift the inaugural floor (no bus existed
           before booking_open_from), a cancelled trip, or a per-date OFF.
           Requires BOTH a seller context and a real selling session, so a
           bare $seller array from a stray caller does not get it. */
        $staffAnyDate = $seller !== null && Auth::isSellingStaff();

        /* ---- Master switch (4 Sep 2026) ----------------------------
           Admin → Buses → "Daily service" OFF pauses selling for everyone —
           the app, the counter and the agent panel alike — until the office
           switches it back on. Checked before any lock or row is written. */
        if (!Settings::getBool('daily_service_on', true)) {
            $note = trim(Settings::getString('daily_service_note', ''));
            throw new RuntimeException(
                'Booking is paused — the daily service is switched off for now. / बुकिङ अहिले बन्द छ — दैनिक सेवा रोकिएको छ।'
                . ($note !== '' ? ' ' . $note : '')
            );
        }

        /* ---- Sales window -----------------------------------------
           Service is inaugurated 2 Sep 2026; nothing may be sold for an
           earlier travel date, and sales stay within the rolling horizon.
           Server-enforced so no client (or stale cache) can slip past. */
        $window = bookingWindow();
        // Staff any-date keeps exactly one hard floor: the day the service
        // began. A ticket dated before the first bus is not a booking, it is
        // fictional data.
        $openFrom = Settings::getString('booking_open_from', '2026-09-02');
        if ($staffAnyDate && Security::isValidDate($openFrom) && $travelDate < $openFrom) {
            throw new RuntimeException('No service ran before ' . formatDate($openFrom) . ' — the inaugural departure. / ' . formatDate($openFrom) . ' अघि सेवा थिएन।');
        }
        if ($travelDate < $window['from'] && !$agentOverride && !$staffAnyDate) {
            throw new RuntimeException('Booking opens for travel from ' . formatDate($window['from']) . ' — the inaugural departure.');
        }
        if ($travelDate > $window['to'] && !$staffAnyDate) {
            throw new RuntimeException('Booking is open up to ' . formatDate($window['to']) . ' for now. Later dates open soon.');
        }

        /* ---- Duplicate-booking guard ------------------------------ */
        // Not for counter sales: an office phone legitimately books several
        // separate parties on the same coach in a row (counterSale never had it).
        if ($seller === null) {
            self::assertNoDuplicate($phone, $routeId, $travelDate, $seats);
            if (!Auth::isSellingStaff()) {
                require_once __DIR__ . '/salecode.php';
                SaleCode::brake($phone, $soldByAdminId !== null);      // qc1: unpaid bookings per number, browser and chat
            }
        }

        /* ---- Schedule status gate ---------------------------------
           A schedule row that has been advanced past 'scheduled' — the
           coach for the day has already departed, arrived, or been
           cancelled — must refuse the whole checkout up front, before
           any seat lock, payment, or state mutation. The per-pickup
           Boarding cut-off below still runs on top of this: this is
           the day-level gate, that is the pickup-level one. Only an
           EXISTING row is inspected (never lazily materialised here),
           so a fresh future date passes straight through, and the
           check is safely idempotent on a retry. */
        $scheduleRow = $chosenSchedule ?? Database::fetch(
            'SELECT status, is_blocked FROM schedules WHERE route_id = :r AND travel_date = :d AND slot = 1 LIMIT 1',
            ['r' => $routeId, 'd' => $travelDate]
        );
        if ($scheduleRow !== null) {
            $schedStatus = (string) $scheduleRow['status'];
            // Per-date OFF (Bus Calendar, 5 Sep 2026): a blocked departure is
            // hidden from search AND refuses a checkout that still holds it —
            // before this, only search knew about is_blocked.
            if ((int) ($scheduleRow['is_blocked'] ?? 0) === 1) {
                throw new RuntimeException('Booking closed — this service is not running on this date. / बुकिङ बन्द छ — यो मितिमा सेवा छैन।');
            }
            // Cancelled ALWAYS blocks — the grace never resurrects a void trip.
            if ($schedStatus === 'cancelled') {
                throw new RuntimeException('Booking closed — this service is cancelled for the day. / बुकिङ बन्द छ — यो सेवा आजका लागि रद्द भएको छ।');
            }
            // Departed / arrived blocks the anonymous customer, but a valid
            // agent inside the 24h window may still record the ticket.
            /* tix1 (24 Dec 2026): 'departed' is written by cron/lifecycle.php 5 minutes after the FIRST town (Surat 13:00).
               It shut every customer out of Vadodara 17:00 .. Nana Chiloda 23:00 too - not one same-day online ticket
               was sold after 13:05 in 60 days. The pickup cut-off below decides, as its own comment always said.
               Switch sell_after_origin_on (default on). 'arrived' still refuses. */
            $leftOrigin = $schedStatus === 'departed' && $travelDate === todayISO() && !$agentOverride && !$staffAnyDate && Settings::getBool('sell_after_origin_on', true);
            if (in_array($schedStatus, ['departed', 'arrived'], true) && !$leftOrigin && !$agentOverride && !$staffAnyDate) {
                throw new RuntimeException('Booking closed — this bus has already departed for the day. / बुकिङ बन्द छ — आजको बस पहिले नै छुटिसकेको छ।');
            }
        }

        /* ---- Pickup cut-off ---------------------------------------
           A coach keeps selling for hours after it leaves its first town,
           so the rule is per PICKUP, not per route: Mehsana at 23:00 is
           still sellable at 20:00, while Surat at 13:00 is long gone.
           Checked here, before any row is written, and from the server's
           own route_stops times rather than the submitted label.

           Boarding-stop backfill: an empty payload used to save '' into
           booking_legs.boarding_stop, which made the ticket PDF fall
           back to routes.from_city (Surat) and routes.dep_time (13:00)
           for every passenger — including customers who searched for a
           later town like Ahmedabad. When the label arrives empty we
           reconstruct it from the server's own route_stops rows: an
           optional client-supplied `originTown` hint picks the right
           one; otherwise we default to the first still-open stop, so a
           ticket never says the wrong pickup. (SHG-2026-00056 fix.) */
        /* "Other" pickup / drop (owner ask, 17 Sep 2026) -------------
           Contract: boarding === self::BOARDING_OTHER ('__other__') AND
           boardingOther = the text the passenger typed (same pair for
           drop / dropOther). Only behind that sentinel is free text
           accepted: trimmed, cleaned to 120 chars, at least 3 characters
           (manualStop), and saved as plain text into the SAME
           booking_legs.boarding_stop / drop_stop columns a configured stop
           uses — so the ticket, manifest, chalani and CSV print it with no
           change. Without the sentinel the label takes exactly the path it
           always has, and boardingOther / dropOther are ignored. The
           cut-off for a manual pickup is judged by the town the passenger
           SEARCHED from (originTown → that stop's own time, the same stop
           the dropdown would have defaulted to), else by the route's
           departure — never later than the configured stop they could have
           picked instead. */
        $boardingIsOther = (string) ($request['boarding'] ?? '') === self::BOARDING_OTHER;
        $dropIsOther     = (string) ($request['drop'] ?? '') === self::BOARDING_OTHER;
        $originTown      = Security::clean($request['originTown'] ?? '', 80);
        /* 25 Nov 2026 (wx1, owner): from Nepal a CUSTOMER boards only at the route's
           own pickups (Nepalgunj office, Rupaidiha border parking) - no free-text
           "Other". Staff sales ($seller / a signed-in selling staff) keep it.
           Switch nepal_pickup_two_only (default on). */
        if ($boardingIsOther && $seller === null && !Auth::isSellingStaff()
            && Settings::getBool('nepal_pickup_two_only', true)
            && Boarding::isNepalTown((string) ($route['from_city'] ?? '')) && Boarding::routeDirection($route) === 'toIndia') {
            throw new RuntimeException('नेपालबाट चढ्ने ठाउँ सूचीबाट मात्र छान्नुहोस्। / From Nepal, please choose a pickup from the list.');
        }
        if ($boardingIsOther) {
            $boardingStop = self::manualStop($request['boardingOther'] ?? '', 'boarding');
        } else {
            $boardingStop = Security::clean($request['boarding'] ?? '', 191);
            if ($boardingStop === '') {
                $boardingStop = self::defaultBoardingStop(
                    $routeId,
                    $travelDate,
                    $originTown,
                    (string) ($route['from_city'] ?? '')
                );
            }
        }
        $dropStop = $dropIsOther
            ? self::manualStop($request['dropOther'] ?? '', 'drop')
            : Security::clean($request['drop'] ?? '', 191);
        /* Admin-managed pickups (owner ask, 1 Oct 2026): a configured label
           must name a stop of THIS route that is switched ON in Admin ->
           Routes. Before this any non-empty text was accepted and quietly
           priced and timed as the route origin. A route with no stop rows of
           that type, the route's own endpoint city and the "Other" sentinel
           keep working exactly as before (Boarding::labelStatus). Every
           channel — website, counter, agent, QuickTicket, TicketBot, WhatsApp
           and the AI — books through here, so all of them inherit the gate. */
        if (!$boardingIsOther && Boarding::labelStatus($route, $boardingStop, 'boarding') !== 'ok') {
            throw new RuntimeException('This pickup is not available for this route. / यो चढ्ने ठाउँ यो रुटमा उपलब्ध छैन — अर्को ठाउँ छान्नुहोस्।');
        }
        if (!$dropIsOther && $dropStop !== '' && Boarding::labelStatus($route, $dropStop, 'drop') !== 'ok') {
            throw new RuntimeException('This drop point is not available for this route. / यो ओर्लने ठाउँ यो रुटमा उपलब्ध छैन — अर्को ठाउँ छान्नुहोस्।');
        }
        // The stop that prices the seat (Fare::stopFare): an "Other" pickup is
        // priced by the town the passenger searched from, when that is a stop.
        $fareBoarding = $boardingIsOther ? $originTown : $boardingStop;
        $fareDrop     = $dropIsOther ? '' : $dropStop;
        // A manual pickup has no time of its own: the searched town's configured
        // stop time (what the cut-off below is judged by) is stamped on the leg
        // so the ticket prints THAT pickup time, not the route origin's departure.
        // Null when the town matches no stop — the ticket then falls back as before.
        $boardingTime = ($boardingIsOther && $originTown !== '') ? self::configuredStopTime($routeId, $originTown) : null;
        $cutoff       = Boarding::status($routeId, $travelDate, ($boardingIsOther && $originTown !== '') ? $originTown : $boardingStop);
        // An extra bus with its own (later) departure sells until IT leaves —
        // the route's stop cut-offs describe the daily bus, not this one.
        if ($chosenSchedule !== null && (int) ($chosenSchedule['slot'] ?? 1) > 1 && !empty($chosenSchedule['dep_time_override'])) {
            $extraDep = strtotime($travelDate . ' ' . (string) $chosenSchedule['dep_time_override']);
            $cutoff   = [
                'open'   => $extraDep !== false && $extraDep > time(),
                'reason' => 'Booking closed — this extra bus has already departed. / बुकिङ बन्द छ — यो थप बस छुटिसक्यो।',
            ];
        }
        // A valid agent inside the 24h window may record a passenger whose
        // pickup has already passed (they actually boarded); the customer path
        // still refuses a gone pickup.
        if (!$cutoff['open'] && !$agentOverride && !$staffAnyDate) {
            throw new RuntimeException($cutoff['reason']);
        }
        // tix1: the bus is on the road - only a listed pickup whose own time is known and still ahead can be sold online.
        if (!empty($leftOrigin) && ($boardingIsOther || ($cutoff['time'] ?? null) === null)) {
            throw new RuntimeException('बस हिँडिसक्यो — अगाडिको चढ्ने ठाउँ सूचीबाट छान्नुहोस्, वा भोलिको बस लिनुहोस्। / The bus has departed from its first stop. Please choose a later pickup from the list, or tomorrow\'s bus.');
        }

        /* ---- Sales closing clock (19 Nov 2026, NP-3) ------------------
           Today's r7 closes 17:00 Nepal time for every non-office channel;
           today's r2 closes 19:00 IST for ONLINE customers (setting
           sales_close_clock). superadmin / manager are never blocked. It is
           a ceiling on top of the pickup cut-off above, so it also ends the
           agent's after-departure grace for that day. An extra bus (slot 2+)
           with its own departure keeps its own rule. */
        if (!($chosenSchedule !== null && (int) ($chosenSchedule['slot'] ?? 1) > 1)) {
            $clockChannel = $seller !== null
                ? Boarding::salesChannel($sellerId)
                : (Auth::admin() !== null
                    ? Boarding::salesChannel(null)
                    : (in_array($request['salesChannel'] ?? '', ['whatsapp', 'ai'], true) ? (string) $request['salesChannel'] : 'online'));
            $clock = Boarding::clockClose($route, $travelDate, $clockChannel);
            if ($clock !== null && $clock['closed']) {
                throw new RuntimeException($clock['reason']);
            }
            /* tc1 (6 Dec 2026): the town's own counter closing time (NPJ 18:00 Nepal,
               AMD 22:00, Surat 15:00) also binds agents / counters, whose per-pickup
               cut-off is lifted above. The office is never blocked. */
            if ($clockChannel !== 'office' && method_exists('Boarding', 'townClose')) {
                $town = Boarding::townClose(($boardingIsOther && $originTown !== '') ? $originTown : $boardingStop, $travelDate);
                if ($town !== null && $town['closed']) {
                    throw new RuntimeException($town['reason']);
                }
            }
            /* tc1b: the seller's OWN counter closes (a login on desk SRT stops selling
               today's bus at 15:00, NPJ at 18:00 Nepal time) - every pickup. */
            if ($clockChannel !== 'office' && method_exists('Boarding', 'deskClose')) {
                $deskSeller = $sellerId !== null && (int) $sellerId > 0 ? (int) $sellerId : (int) (Auth::admin()['id'] ?? 0);
                $desk = Boarding::deskClose($deskSeller, $route, $travelDate);
                if ($desk !== null && $desk['closed']) {
                    throw new RuntimeException($desk['reason']);
                }
            }
        }

        $bookingMode = in_array($request['bookingMode'] ?? '', ['sharing', 'private'], true)
            ? (string) $request['bookingMode'] : null;
        $isCod = !empty($request['isCod']) && Settings::getBool('allow_cod', true) && $seller === null;
        /* 25 Nov 2026 (op5-credit): an AGENT session booking pay-at-boarding through the
           public flow is a credit sale on the agent's code - the same credit limit / hold
           as the counter. A booking paid online first is never refused. */
        if ($isCod && Auth::isCounterAgent()) {
            require_once INCLUDE_PATH . '/agentcredit.php';
            AgentCredit::assertRoom((int) (Auth::admin()['id'] ?? 0));
        }

        /* ---- Agent-code resolution ---------------------------------
           $referralCodeClean / $soldByAdminId were resolved up front (above
           the departed/boarding gates, so an agent's code can open the 24h
           late-booking window). They are stamped onto bookings.sold_by_admin_id
           below so the agent's dashboard, wallet and commission engine
           (AgentWallet::accrue) pick this booking up like a walk-in counter
           sale. An invalid code resolved to null and never blocked checkout. */

        // Only a super-admin may sell a staff / emergency-reserved berth, and only
        // as a seller (the old counterSale() rule); customers never can.
        $allowStaffSeats = $seller !== null && Auth::isSuperadmin();

        /* ---- Everything below is atomic --------------------------- */
        $booking = Database::transaction(function () use (
            $route, $routeId, $travelDate, $scheduleIdReq, $seats, $passengers,
            $contact, $phone, $bookingMode, $isCod, $request, $token, $boardingStop, $dropStop, $boardingTime,
            $fareBoarding, $fareDrop,
            $referralCodeClean, $soldByAdminId,
            $seller, $sellerId, $sellerSource, $counterMethod, $counterNote, $allowStaffSeats
        ): array {

            // The chosen departure: an extra bus by id, else the daily bus.
            $schedule   = $scheduleIdReq > 0 ? Seats::scheduleById($scheduleIdReq) : Seats::schedule($routeId, $travelDate);
            $scheduleId = (int) $schedule['id'];

            // Final availability check under the transaction. The booking mode
            // is passed so a mode-aware emergency berth (Private Sleeper -> L3)
            // is rejected for a normal customer; sharing/seater are unaffected.
            Seats::assertAvailable($scheduleId, $seats, $token, $allowStaffSeats, $bookingMode);

            // Gender-aware shared-cabin rule (Part 2 · Feature A), enforced in
            // this same transaction so online and agent bookings can never race
            // into a mixed cabin. Gender is aligned to $seats by index (create()
            // has already validated the two counts match). This writes each
            // cabin's lock state; if the claim below loses a race the whole
            // transaction — this write included — rolls back.
            $seatGenders = [];
            foreach ($seats as $i => $seatNo) {
                $seatGenders[$i] = $passengers[$i]['gender'] ?? null;
            }
            // The coach THIS departure runs — an extra bus may carry its own
            // layout (4 Sep 2026); identical to the route's type otherwise.
            $legCoach = Seats::effectiveCoach($schedule, $route);
            Seats::assertGenderAllowed($scheduleId, $legCoach, $bookingMode, $seats, $seatGenders);

            /* Women-only seats (4 Sep 2026): the operator's female_seats list
               (Admin → seat map) is now ENFORCED, not just painted — a male
               passenger cannot be booked on one by a customer. Sharing and
               seater only: a private cabin is the whole cabin. Counter staff
               may override (the brief's "staff override allowed"); a passenger
               who left gender blank is not blocked. */
            if ($seller === null && $bookingMode !== 'private') {
                $femPhys = Seats::toPhysical(Seats::femaleSeats($legCoach), 'sharing', $legCoach);
                if ($femPhys !== []) {
                    foreach ($seats as $i => $seatNo) {
                        if (($seatGenders[$i] ?? null) !== 'Male') {
                            continue;
                        }
                        if (array_intersect(Seats::physicalSeats((string) $seatNo, $bookingMode ?? 'sharing', $legCoach), $femPhys) !== []) {
                            $seatLbl = Seats::displayLabel((string) $seatNo, $legCoach, $bookingMode ?? 'sharing');
                            throw new RuntimeException(
                                'Seat ' . $seatLbl . ' is reserved for women — please choose another seat. / सिट ' . $seatLbl . ' महिलाका लागि आरक्षित छ।'
                            );
                        }
                    }
                }
            }

            /* ---- Price it (server-authoritative) ------------------ */
            $pricing = self::priceBooking($route, $seats, $bookingMode, $request, $phone, $schedule, $fareBoarding, $fareDrop);

            // Counter discount (flat or % off the pre-discount base), clamped to
            // the admin-set cap — the same rule the old counter form applied.
            // Stored in coupon_discount so booking-view / invoice show it
            // without any new column. Never negative, never above the payable.
            if ($seller !== null) {
                $discType = in_array($seller['discountType'] ?? '', ['flat', 'percent'], true) ? (string) $seller['discountType'] : null;
                $discVal  = max(0.0, (float) ($seller['discountValue'] ?? 0));
                if ($discType !== null && $discVal > 0 && (float) $pricing['base'] > 0) {
                    $raw    = $discType === 'percent' ? round((float) $pricing['base'] * $discVal / 100, 2) : round($discVal, 2);
                    $maxPct = max(0.0, Settings::getFloat('counter_max_discount_pct', 15.0));
                    $cap    = round((float) $pricing['base'] * $maxPct / 100, 2);
                    $cd     = min($raw, $cap, (float) $pricing['total']);
                    /* 13 Nov 2026 (mg20, owner: "agent le pani discount dina paos — commission bata
                       katiyos"): an agent's own discount is never more than the commission this
                       sale earns them (SmartBook::withDeskDiscount does the same sum for the quote). */
                    $fromComm = (int) ($seller['discountFromCommission'] ?? 0);
                    if ($fromComm > 0) {
                        $cd = min($cd, AgentWallet::commissionForBooking((float) $pricing['total'], $fromComm, count($seats)));
                    }
                    /* 6 Oct 2026: the clerk's discount and the office's running offer
                       (Dashain 10%) never stack - the passenger gets the BIGGER one,
                       as the desk form (counterSale) already did. Stacked, a 15%
                       desk cap plus a 10% offer let a sale go out at 25% off. A counter
                       sale carries no typed code (api/book.php), so couponDiscount here
                       is only the automatic offer. */
                    /* 16 Nov 2026 (owner: "thik j thik lagchha gara"): the return-journey
                       discount (P4-5d) is an automatic discount too, so it joins the offer
                       in that rule - desk discount OR (offer + return), whichever is bigger. */
                    $offerCut = (float) ($pricing['couponDiscount'] ?? 0) + (float) ($pricing['returnDiscount'] ?? 0);
                    if ($cd > 0 && $offerCut > 0) {
                        if ($cd > $offerCut) {
                            $pricing['total']          = round((float) $pricing['total'] + $offerCut - $cd, 2);
                            $pricing['couponDiscount'] = round($cd, 2);
                            $pricing['couponCode']     = null;      // the offer was not used: not redeemed
                            $pricing['returnDiscount'] = 0.0;       // nor the return discount: nothing to stamp
                            self::$deskCharge          = round($cd - $offerCut, 2);   // only what went beyond the offer
                        }
                    } elseif ($cd > 0) {
                        $pricing['couponDiscount'] = round((float) $pricing['couponDiscount'] + $cd, 2);
                        $pricing['total']          = round((float) $pricing['total'] - $cd, 2);
                        self::$deskCharge          = round($cd, 2);
                    }
                }
            }

            /* ---- Insert the booking header ------------------------ */
            $pnr    = nextTicketNo((string) $route['route_code']);
            $userId = Auth::user()['id'] ?? null;
            /* A session may outlive its users row (account deleted or
               merged by the office). Booking as a guest is right; failing
               every sale on the foreign key with a raw SQL error is not. */
            if ($userId !== null && !Database::exists('SELECT 1 FROM users WHERE id = :u', ['u' => (int) $userId])) {
                $userId = null;
            }

            /* Which country's dialing code the ticket WhatsApp/SMS must use. The
               10-digit number the customer gave is valid in both India and
               Nepal, so it carries no country of its own — we take the
               picker/prefix the checkout resolved into $contact['country'], and
               fall back to the country on their account when it was left blank.
               Stamped on the booking so Notify never has to guess (that guess
               was sending Nepali tickets to strangers in India). */
            $contactCountryCode = countryDialCode(resolvePhoneCountry(
                (string) ($contact['country'] ?? ''),
                (string) ($contact['phone'] ?? '')
            ));
            if ($contactCountryCode === '' && $userId !== null) {
                $accCc = preg_replace('/\D/', '', (string) Database::scalar(
                    'SELECT country_code FROM users WHERE id = :id',
                    ['id' => (int) $userId]
                )) ?? '';
                if ($accCc === '977' || $accCc === '91') {
                    $contactCountryCode = $accCc;
                }
            }

            // op5 (25 Nov 2026): never longer than the owner's hold window (seat_hold_autorelease_on).
            require_once __DIR__ . '/holdrelease.php';
            $expiryMinutes = HoldRelease::pendingMinutes();

            /* A second WhatsApp number (4 Oct 2026): the other country's SIM, so
               the ticket reaches India and Nepal. Kept only when it is a real
               10-digit mobile different from the main one. */
            $altStamp = [];
            $altRaw = substr(preg_replace('/\D/', '', (string) ($contact['altPhone'] ?? '')) ?? '', -10);
            if (strlen($altRaw) === 10 && preg_match('/^[6-9]/', $altRaw) && $altRaw !== $phone
                && CounterDesk::hasColumn('bookings', 'alt_phone')) {
                /* 19 Nov 2026: the second number's own country ('IN'/'NP', or 91/977).
                   Left blank, it is the OTHER country of the main number (that is
                   what a second SIM is here) - before, blank always meant Nepal,
                   so an Indian second number on an Indian booking went to +977. */
                $altCc = strtoupper(trim((string) ($contact['altCountry'] ?? '')));
                $altCc = in_array($altCc, ['IN', '91'], true) ? 'IN'
                    : (in_array($altCc, ['NP', '977'], true) ? 'NP' : ($contactCountryCode === '977' ? 'IN' : 'NP'));
                $altStamp = ['alt_phone' => $altRaw, 'alt_country_code' => countryDialCode($altCc)];
            }

            /* 19 Nov 2026 (blueprint): on a desk / agent CASH sale the seller may
               note when the money comes - paid in full, part paid (₹) or later
               (date + note). A note only: it never changes the payment's status
               (a person still confirms every payment). Stored where the column
               exists (database/upgrade-2026-11-19-u4-desk.sql). */
            if ($seller !== null && $counterMethod === 'cash' && CounterDesk::hasColumn('bookings', 'cash_note')) {
                $cn = self::cashNoteClean($seller['cashNote'] ?? null);
                if ($cn !== null) {
                    $altStamp['cash_note'] = json_encode($cn, JSON_UNESCAPED_UNICODE);
                }
            }

            /* 15 Nov 2026 (owner: "customer lai discount / note ticket ma lekhna milos"): a short
               note the DESK writes for the passenger, printed on the ticket. Only a signed-in
               seller carries one (api/smartbook.php builds $seller from the session); stored
               only where the column exists (database/upgrade-2026-11-15-ticket-note.sql). */
            $tnote = $seller !== null ? self::ticketNoteClean((string) ($seller['ticketNote'] ?? '')) : '';
            if ($tnote !== '' && CounterDesk::hasColumn('bookings', 'ticket_note')) {
                $altStamp['ticket_note'] = $tnote;
            }

            /* 16 Nov 2026 (P4-5d): the return-journey discount the quote took off.
               Fare::returnDiscount() is 0 without the column, so it is always storable. */
            if ((float) ($pricing['returnDiscount'] ?? 0) > 0 && CounterDesk::hasColumn('bookings', 'return_discount')) {
                $altStamp['return_discount'] = round((float) $pricing['returnDiscount'], 2);
            }

            /* 16 Nov 2026 (P8-3f / P4-4d): the desk's extras - extra luggage pieces x
               luggage_fee_per_piece and infants on the lap x infant_seat_fare. A SELLER
               only (a customer's request never carries them), each behind its owner
               switch (0 / off = nothing), added to the total AFTER the desk discount and
               its commission cap, so neither is ever worked out on them. */
            $extras = $seller !== null ? self::deskExtras($seller, count($seats)) : self::deskExtras([], 0);
            foreach ($extras as $col => $val) {
                if ($val > 0) {
                    $altStamp[$col] = $val;
                }
            }
            $extraAmt = round($extras['luggage_fee'] + $extras['infant_fee'], 2);
            if ($extraAmt > 0) {
                $pricing['total'] = round((float) $pricing['total'] + $extraAmt, 2);
            }

            /* adv1 (20 Dec 2026): an online passenger may pay only an advance (>= advance_pay_min) now to hold
               the seat; the booking is pending like any UPI sale and its one money row asks for the advance.
               includes/advancepay.php. Never for pay-at-boarding or a desk sale. */
            $advance = null;
            if (!$isCod && $seller === null && isset($request['advance']) && strtoupper((string) ($request['payCurrency'] ?? '')) !== 'NPR') {   // India (₹) only - owner 19 Dec
                require_once __DIR__ . '/advancepay.php';
                $advance = AdvancePay::accept($request['advance'], (float) $pricing['total']);
            }

            /* app1226: the desk took only a part of the fare. The sale is confirmed as always; the part is the verified row
               and the rest a cod_pending one, exactly what an online advance becomes when the office verifies it. */
            $deskAdv = null;
            if ($seller !== null) {
                require_once __DIR__ . '/advancepay.php';
                $deskAdv = AdvancePay::acceptDesk($seller['advance'] ?? null, self::cashNoteClean($seller['cashNote'] ?? null), (float) $pricing['total']);
                $advance = $deskAdv;
            }

            $bookingId = Database::insert('bookings', BookGeo::stamp() + $altStamp + self::deskStamp($seller !== null ? $sellerId : null, (float) $pricing['total'])
                + self::customerFxStamp($request, $seller, (float) $pricing['total']) + ($advance !== null ? ['advance_amount' => $advance] : []) + [
                'pnr'             => $pnr,
                'user_id'         => $userId,
                'trip_type'       => !empty($request['returnLeg']) ? 'round' : 'oneway',
                'booking_mode'    => $bookingMode,
                'cabin_type'      => $request['cabinType'] ?? null,
                'sharing_tier'    => $request['sharingTier'] ?? null,
                'cabin_label'     => $pricing['cabinLabel'],
                'contact_phone'   => $phone,
                'contact_country_code' => $contactCountryCode !== '' ? $contactCountryCode : null,
                'contact_email'   => Security::email($contact['email'] ?? ''),
                'id_type'         => Security::clean($contact['idType'] ?? '', 60),
                'id_number'       => Security::clean($contact['idNum'] ?? '', 60),
                'fare_per_seat'   => $pricing['perSeat'],
                'base_total'      => $pricing['base'],
                'group_discount'  => $pricing['groupDiscount'],
                'tier_discount'   => $pricing['tierDiscount'],
                'tier_name'       => $pricing['tierName'],
                'coupon_code'     => $pricing['couponCode'],
                'coupon_discount' => $pricing['couponDiscount'],
                'points_used'     => $pricing['pointsUsed'],
                'points_value'    => $pricing['pointsValue'],
                'booking_fee'     => $pricing['fee'],
                'tax_amount'      => $pricing['tax'],
                'total_amount'    => $pricing['total'],
                'currency'        => 'INR',
                'referral_code'   => $referralCodeClean !== '' ? $referralCodeClean : null,
                // Stamp the counter agent when the typed SHG-NNN resolved. The
                // referral_code stays populated even when null-resolved so the
                // legacy Fare::referralCommission users.ref_code path can still
                // fire for SHGXXXX (letters) affiliate codes — the two engines
                // never overlap because resolveAgentCodeFromString only matches
                // the digit-suffix SHG-NNN pattern.
                'sold_by_admin_id'=> $soldByAdminId,
                'status'          => ($isCod || $seller !== null) ? 'confirmed' : 'pending',
                'confirmed_at'    => ($isCod || $seller !== null) ? date('Y-m-d H:i:s') : null,
                'is_cod'          => $isCod || $deskAdv !== null ? 1 : 0,
                'source'          => $sellerSource,
                'ip_address'      => Security::clientIp(),
                'user_agent'      => Security::userAgent(),
                // COD is confirmed on submit, so it never auto-expires; unpaid
                // UPI/eSewa bookings still get the pending-hold expiry window.
                'expires_at'      => ($isCod || $seller !== null) ? null : date('Y-m-d H:i:s', time() + $expiryMinutes * 60),
            ]);

            /* Redeem the coupon WITH the booking, in the same transaction.
               Fare::couponDiscount() checked usage_limit and per_user_limit
               against coupons.used_count and coupon_redemptions — and nothing
               ever wrote either, so a "first 50 bookings" or "once per
               customer" coupon was unlimited. */
            if ((string) ($pricing['couponCode'] ?? '') !== '' && (float) ($pricing['couponDiscount'] ?? 0) > 0) {
                $couponRow = Database::fetch('SELECT id FROM coupons WHERE code = :c LIMIT 1', ['c' => (string) $pricing['couponCode']]);
                if ($couponRow !== null) {
                    Database::run('UPDATE coupons SET used_count = used_count + 1 WHERE id = :id', ['id' => (int) $couponRow['id']]);
                    Database::insert('coupon_redemptions', [
                        'coupon_id'  => (int) $couponRow['id'],
                        'booking_id' => $bookingId,
                        'user_phone' => (string) Database::scalar('SELECT contact_phone FROM bookings WHERE id = :id', ['id' => $bookingId], ''),
                        'amount'     => round((float) $pricing['couponDiscount'], 2),
                    ]);
                }
            }

            /* ---- Outbound leg ------------------------------------- */
            $legRow = [
                'booking_id'    => $bookingId,
                'schedule_id'   => $scheduleId,
                'leg_type'      => 'outbound',
                'travel_date'   => $travelDate,
                // Exactly the value the cut-off above was checked against —
                // or the passenger's own "Other" text, resolved up there too.
                'boarding_stop' => $boardingStop,
                'drop_stop'     => $dropStop,
                'fare_per_seat' => $pricing['perSeat'],
                'seat_count'    => count($seats),
                'leg_total'     => $pricing['base'],
            ];
            if ($boardingTime !== null) {
                $legRow['boarding_time'] = $boardingTime;   // "Other" pickup only (see above)
            }
            $legId = Database::insert('booking_legs', $legRow);

            /* ---- Claim seats (throws on a lost race) -------------- */
            Seats::claim($scheduleId, $seats, $bookingId, $legId);

            /* ---- Passengers --------------------------------------- */
            foreach ($passengers as $index => $pax) {
                $seatNo = $seats[$index] ?? ($pax['seat'] ?? '');

                $paxRow = [
                    'booking_id'    => $bookingId,
                    'leg_id'        => $legId,
                    'passenger_ref' => generatePassengerRef(),
                    'seat_no'       => strtoupper(Security::clean($seatNo, 10)),
                    'full_name'     => Security::clean($pax['name'] ?? '', 120),
                    'age'           => isset($pax['age']) ? (int) $pax['age'] : null,
                    'gender'        => in_array($pax['gender'] ?? '', ['Male', 'Female', 'Other'], true) ? $pax['gender'] : null,
                    'is_primary'    => $index === 0 ? 1 : 0,
                ];
                /* Per-passenger document (17 Sep 2026): booking_passengers has
                   carried id_type / id_number / nationality since day one, but
                   only the admin edit form ever filled them — the manifest and
                   customer book showed blanks for every online/counter sale.
                   Each traveller's own document wins; the primary passenger
                   inherits the CONTACT's document when none was typed for them,
                   so the existing checkout (contact-level ID only) keeps
                   working with zero JS change. Blank stays NULL, not ''. */
                $paxRow['id_type']     = self::paxIdField($pax['idType'] ?? '', $index === 0 ? ($contact['idType'] ?? '') : '');
                $paxRow['id_number']   = self::paxIdField($pax['idNum'] ?? '', $index === 0 ? ($contact['idNum'] ?? '') : '');
                $paxRow['nationality'] = self::paxIdField($pax['nationality'] ?? '', '');
                // Patient / birami mode (4 Sep 2026): priority-boarding flag,
                // written only where the column exists (guarded migration
                // database/upgrade-2026-09-passenger-special.sql).
                $special = in_array($pax['special'] ?? '', ['patient', 'senior', 'pregnant'], true) ? (string) $pax['special'] : null;
                if ($special !== null && self::paxSpecialColumn()) {
                    $paxRow['special_need'] = $special;
                }
                Database::insert('booking_passengers', $paxRow);
            }

            /* ---- Payment record ----------------------------------- */
            $paymentMethod = self::normaliseMethod($request['paymentMethod'] ?? 'upi');

            Database::insert('payments', $seller !== null
                ? self::tenderStamp($sellerId, $deskAdv ?? (float) $pricing['total']) + [ // counter sale: the money is already in hand -> verified now, by the seller
                    'booking_id'  => $bookingId,
                    'payment_ref' => generatePaymentRef(),
                    'method'      => $counterMethod,
                    'mode'        => 'offline',
                    'amount'      => $deskAdv ?? $pricing['total'],
                    'currency'    => 'INR',
                    'payer_name'  => Security::clean((string) ($passengers[0]['name'] ?? ''), 120),
                    'payer_phone' => $phone,
                    'status'      => 'verified',
                    'verified_by' => $sellerId,
                    'verified_at' => date('Y-m-d H:i:s'),
                    'admin_note'  => $counterNote !== '' ? $counterNote : null,
                ]
                : [
                    'booking_id'  => $bookingId,
                    'payment_ref' => generatePaymentRef(),
                    'method'      => $isCod ? 'cod' : $paymentMethod,
                    'mode'        => $isCod ? 'offline' : 'utr',
                    'amount'      => $advance ?? $pricing['total'],   // adv1: the advance, when one was chosen
                    'currency'    => 'INR',
                    'payer_phone' => $phone,
                    'status'      => $isCod ? 'cod_pending' : 'pending',
                ]);

            if ($deskAdv !== null) {   // app1226: the balance row comes second - the newest row is what the whole system reads as "still to collect"
                AdvancePay::openBalance(['id' => $bookingId, 'pnr' => $pnr, 'advance_amount' => $deskAdv, 'total_amount' => $pricing['total'],
                    'contact_phone' => $phone, 'is_cod' => 1], (int) $sellerId);
            }

            /* ---- Release this visitor's holds --------------------- */
            Seats::releaseAll($token);

            /* ---- Spend loyalty points now (refunded if rejected) -- */
            if ($pricing['pointsUsed'] > 0 && $userId !== null) {
                self::adjustPoints((int) $userId, -$pricing['pointsUsed'], 'Redeemed at checkout ' . $pnr, $bookingId);
            }

            /* ---- Notify admin ------------------------------------- */
            self::notifyAdmin(
                '🎫',
                'New booking ' . $pnr,
                ($seller !== null ? 'Counter sale · CONFIRMED' . ($deskAdv !== null ? ' · advance ' . inr($deskAdv) . ', balance ' . inr((float) $pricing['total'] - $deskAdv) : '') : ($isCod ? 'Pay-at-counter · CONFIRMED' : 'Awaiting payment')) . ' · ' . count($seats) . ' seat(s) · ' . inr($pricing['total']),
                $bookingId
            );

            if ($seller !== null) {
                Logger::audit('booking.counter', 'booking', $pnr, null,
                    ['seats' => implode(',', $seats), 'amount' => $pricing['total'], 'source' => $sellerSource, 'method' => $counterMethod]
                    + ($deskAdv !== null ? ['advance' => $deskAdv] : [])
                    + array_filter($extras, static fn($v): bool => $v > 0),   // P8-3f / P4-4d: luggage / infant extras, when any
                    'counter sale (app) by admin #' . $sellerId . ($counterNote !== '' ? ' · ' . $counterNote : ''));
            } else {
                Logger::audit('booking.create', 'booking', $pnr, null, null, count($seats) . ' seats, ' . inr($pricing['total']) . ($isCod ? ' | COD auto-confirmed' : ''));
            }

            $booking = Database::fetch('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]);
            if ($booking) {
                $booking['payment_method'] = $seller !== null ? $counterMethod : ($isCod ? 'cod' : $paymentMethod);
            }

            return $booking ?? [];
        });

        /* ---- Post-commit side effects -------------------------------
           Deliberately OUTSIDE the transaction above. Issuing the ticket and
           sending the WhatsApp/e-mail both reach outside this connection —
           Twilio fetches the ticket PDF back over a separate HTTP request,
           which cannot see rows that have not been committed yet, and holding
           a write transaction open across an outbound network call invites
           lock contention and timeouts. Neither may break a booking that is
           already safely stored, so both are individually guarded. */
        if ($booking !== []) {
            $isCodBooking = !empty($booking['is_cod']);
            $isCounter    = $seller !== null;

            /* Counter sale: paid + confirmed in one step, so the ticket is issued
               now and the seller's wallet is credited (idempotent, never throws)
               — exactly what counterSale() does for the paper-ticket register. */
            if ($isCounter) {
                try { Ticket::issue((int) $booking['id']); }
                catch (Throwable $e) { Logger::error('Ticket::issue (counter) failed', ['e' => $e->getMessage()]); }
                if ((float) ($booking['advance_amount'] ?? 0) > 0) {
                    AgentWallet::holdAdvance($booking, (int) $sellerId);   // app1226: only the cash in hand; commission comes with the balance
                } else {
                    AgentWallet::accrue($booking);
                }
                // Before the WhatsApp fan-out, so the ticket sent already names the agent.
                if ($sellerSource !== 'agent' && !AgentWallet::isAgentRow((int) $sellerId)) {
                    $booking = self::attributeDeskSale($booking, $deskAgentCode, (int) $sellerId);
                }
            }

            /* COD does NOT queue for payment verification — it is confirmed on
               submit (see the insert above) so the ticket unlocks immediately.
               Cash is still collected by the crew before departure, so the
               payment row stays 'cod_pending' and loyalty / referral commission
               are intentionally NOT accrued here — those fire from settleCod()
               once the money is actually in hand. */
            if ($isCodBooking) {
                try { Ticket::issue((int) $booking['id']); }
                catch (Throwable $e) { Logger::error('Ticket::issue (COD) failed', ['e' => $e->getMessage()]); }
            }

            // All messaging fans out through the EventBus listeners
            // (includes/events.php): online → admin "verify" ping + customer
            // ack; COD → the confirmed-ticket delivery. emit() never throws.
            EventBus::emit('booking.created', ['booking' => $booking]);
            if ($isCodBooking || $isCounter) {
                EventBus::emit('booking.approved', ['booking' => $booking, 'via' => $isCounter ? 'counter' : 'cod_create']);
            }
        }

        return $booking;
    }

    /**
     * Every office/counter sale belongs to an agent: the one picked at the
     * desk, else the company's own code (setting company_agent_code, default
     * SHG-0001) for "Other" / blank / unknown. Goes through reassignSeller,
     * so only commission moves — the cash stays with the staff who took it.
     * Never fails a sale that is already made.
     *
     * @param array<string,mixed> $booking
     * @return array<string,mixed>
     */
    private static function attributeDeskSale(array $booking, string $code, int $by): array
    {
        try {
            $code    = strtoupper(trim($code));
            $agentId = ($code !== '' && $code !== 'OTHER') ? AgentWallet::resolveDeskCode($code) : null;   // an agent or (30 Oct) a staff code
            if ($agentId === null) {
                $agentId = AgentWallet::resolveAgentCodeFromString(Settings::getString('company_agent_code', 'SHG-0001'));
            }
            if ($agentId === null || $agentId === (int) ($booking['sold_by_admin_id'] ?? 0)) {
                return $booking;
            }
            $row = Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => (int) ($booking['id'] ?? 0)]);
            if ($row === null) {
                return $booking;
            }
            AgentWallet::reassignSeller($row, $agentId, $by, true);   // at sale: not a correction
            $booking['sold_by_admin_id'] = $agentId;
        } catch (Throwable $e) {
            Logger::warning('Desk sale agent attribution failed', [
                'pnr' => (string) ($booking['pnr'] ?? ''), 'code' => $code, 'e' => $e->getMessage(),
            ]);
        }
        return $booking;
    }

    /**
     * Sell seats across a counter — the agent / walk-in / phone path.
     *
     * Money has already changed hands by the time this runs, so the
     * booking is created CONFIRMED with a verified payment and the ticket
     * is issued immediately. It still goes through the same availability
     * and shared-cabin checks as an online booking, in the same kind of
     * transaction, so a counter sale can never double-book a berth or
     * break the gender rule.
     *
     * Since 3 Sep 2026 ONLY the offline paper-ticket register uses this: a
     * historical entry with a known collected amount, possibly no phone and
     * possibly a past date. Every LIVE counter sale — the seat map's one-seat
     * form and the app's counter mode — goes through create($request, $seller)
     * so customers, agents and admins share one booking path.
     *
     * @param array<string, mixed> $route  routes row
     * @param array<int, string>   $seats  one or more seat numbers
     * @param array<string, mixed> $data   name, phone, gender, amount, paymentMethod, note, passengers
     * @return array<string, mixed> the booking row
     */
    public static function counterSale(
        array $route,
        int $scheduleId,
        string $date,
        array $seats,
        array $data,
        int $adminId,
        string $source = 'counter'
    ): array {
        $seats = array_values(array_unique(array_map(
            static fn($s): string => strtoupper(trim((string) $s)),
            $seats
        )));
        if ($seats === []) {
            throw new RuntimeException('Choose at least one seat for the counter sale.');
        }
        // Staff cap (5 Sep 2026): the paper register is always a staff sale,
        // so it shares the counter bulk cap, not the public customer one.
        $maxSeatsCounter = self::maxSeatsFor(true);
        if (count($seats) > $maxSeatsCounter) {
            throw new RuntimeException('A single booking may hold at most ' . $maxSeatsCounter . ' seats.');
        }

        $name = Security::clean((string) ($data['name'] ?? ''), 120);
        if ($name === '') {
            throw new RuntimeException('Enter the passenger name for the counter booking.');
        }

        $phone  = normalisePhone((string) ($data['phone'] ?? ''));
        // Which country the counter clerk's typed number belongs to, so the
        // ticket WhatsApp is routed correctly (India and Nepal share 10-digit
        // mobiles). Taken from an explicit country field or a +91/+977 prefix
        // on what was typed; blank when neither, and the notifier defaults.
        $counterCountryCode = countryDialCode(resolvePhoneCountry(
            (string) ($data['country'] ?? ''),
            (string) ($data['phone'] ?? '')
        ));
        $gender = in_array($data['gender'] ?? '', ['Male', 'Female', 'Other'], true) ? (string) $data['gender'] : null;
        // The coach THIS departure runs (4 Sep 2026) — an extra bus may carry
        // its own layout; the route's type for every ordinary row.
        $coach  = Seats::coachForSchedule($scheduleId);
        // Sleeper counter sales default to sharing so the gender rule applies.
        $bookingMode = $coach === 'sleeper' ? 'sharing' : null;

        /* One passenger per seat. A caller that knows every traveller passes
           them in; the seat map only knows the buyer, so the rest of the
           party is numbered after them rather than left blank on the manifest. */
        $passengers = [];
        $given      = is_array($data['passengers'] ?? null) ? $data['passengers'] : [];
        foreach ($seats as $i => $seatNo) {
            $p = $given[$i] ?? [];
            $passengers[] = [
                'seat'   => $seatNo,
                'name'   => Security::clean((string) ($p['name'] ?? ($i === 0 ? $name : $name . ' (' . ($i + 1) . ')')), 120),
                'age'    => isset($p['age']) && $p['age'] !== '' ? (int) $p['age'] : null,
                'gender' => in_array($p['gender'] ?? '', ['Male', 'Female', 'Other'], true)
                    ? (string) $p['gender']
                    : ($i === 0 ? $gender : null),
                // Per-passenger document (17 Sep 2026); the first traveller
                // inherits the register's contact-level idType/idNum.
                'idType'      => self::paxIdField($p['idType'] ?? '', $i === 0 ? ($data['idType'] ?? '') : ''),
                'idNum'       => self::paxIdField($p['idNum'] ?? '', $i === 0 ? ($data['idNum'] ?? '') : ''),
                'nationality' => self::paxIdField($p['nationality'] ?? '', ''),
            ];
        }

        /* Fare: what was actually collected when the caller knows it (the
           paper-ticket register does), otherwise the route's own price. */
        $perSeat = (float) $route['base_fare'];
        if ($coach === 'sleeper') {
            // Pass the destination so the sharing fare is priced by direction
            // — the authoritative rates in Fare::dirFares() are toNepal 2000
            // (Gujarat→Rupaidiha) / toIndia 1800 (return). Without $toCity,
            // cabinFare() defaulted to the toIndia rate, mispricing every
            // toNepal counter sale by ₹200 (M1).
            // The pickup's own fare (Admin -> Routes, 1 Oct 2026) when the
            // register names a configured stop; else the direction default.
            $cfStop = Fare::stopFare(
                (int) $route['id'],
                (string) (($data['boarding'] ?? '') !== '' && ($data['boarding'] ?? '') !== self::BOARDING_OTHER ? $data['boarding'] : ($data['originTown'] ?? '')),
                (string) ($data['drop'] ?? '')
            );
            $cf = Fare::cabinFare('single', 'sharing', 1, false, (string) ($route['to_city'] ?? ''), 4, $cfStop);
            if (($cf['perPerson'] ?? 0) > 0) {
                $perSeat = (float) $cf['perPerson'];
            }
        }
        // A per-departure price set on the Bus Calendar (schedules.fare_override)
        // wins over the route / direction fare for this bus (4 Sep 2026).
        $schedOverride = self::scheduleFareOverride(
            Database::fetch('SELECT id, fare_override FROM schedules WHERE id = :id', ['id' => $scheduleId])
        );
        if ($schedOverride !== null) {
            $perSeat = $schedOverride;
        }
        // Base fare (pre-discount): a manual amount override wins, else the
        // route/cabin price × seat count.
        $base = isset($data['amount']) && (float) $data['amount'] > 0
            ? round((float) $data['amount'], 2)
            : round($perSeat * count($seats), 2);

        // Counter discount (Task 9): a flat ₹ amount OR a % of the base, entered
        // by the admin/agent, clamped to the admin-set maximum so agents cannot
        // discount without limit. Same flat/percent + cap shape as
        // Fare::couponDiscount(). // TODO: confirm max discount % with owner.
        $discType = in_array($data['discountType'] ?? '', ['flat', 'percent'], true) ? (string) $data['discountType'] : null;
        $discVal  = max(0.0, (float) ($data['discountValue'] ?? 0));
        $discount = 0.0;
        if ($discType !== null && $discVal > 0 && $base > 0) {
            $raw    = $discType === 'percent' ? round($base * $discVal / 100, 2) : round($discVal, 2);
            $maxPct = max(0.0, Settings::getFloat('counter_max_discount_pct', 15.0));
            $cap    = round($base * $maxPct / 100, 2);
            $discount = min($raw, $cap, $base);   // never negative, never above the cap or the fare
        }

        // The office's running offer (Admin → Offers, auto-apply) reaches the
        // desk form too — but never a register line that typed the amount
        // actually collected, and never on top of a clerk's own discount.
        $offerCode = null;
        $amountTyped = isset($data['amount']) && (float) $data['amount'] > 0;
        // 7 Oct 2026: the BIGGER of the two wins (as create() does). Before,
        // any clerk discount — even ₹50 — silently replaced a 10% offer.
        if (!$amountTyped && $base > 0) {
            $auto = Fare::autoOffer($base, $phone, (int) $route['id'], Fare::departTs(['id' => $scheduleId], $route));
            if (!empty($auto['ok'])) {
                $offerCut = min(round((float) $auto['amount'], 2), $base);
                if ($offerCut > $discount) {
                    $discount  = $offerCut;
                    $offerCode = (string) $auto['code'];
                }
            }
        }

        $total   = round($base - $discount, 2);
        $perSeat = round($total / count($seats), 2);   // post-discount, per seat

        $method = in_array($data['paymentMethod'] ?? '', ['cash', 'upi', 'esewa', 'bank'], true)
            ? (string) $data['paymentMethod'] : 'cash';
        self::assertDeskTakes($adminId ?: null, $method);
        self::assertDeskDirection($adminId ?: null, (int) $route['id']);
        $note = Security::clean((string) ($data['note'] ?? ''), 255);

        // Only a super-admin may sell a staff/emergency-reserved berth; every
        // other staff role (incl. ticketing agents) is refused by assertAvailable.
        $allowStaffSeats = Auth::isSuperadmin();

        // A counter agent may be restricted to certain routes and to a number
        // of sales per day. Checked here — the one choke point every counter
        // and agent sale passes through — and BEFORE the transaction opens, so
        // a refusal costs no lock and the agent gets a message telling them
        // what to do next. Unrestricted agents and non-agent staff pass
        // straight through.
        AgentWallet::assertMaySell($adminId, (int) $route['id']);

        /* "Other" pickup (owner ask, 17 Sep 2026): $data['boarding'] =
           self::BOARDING_OTHER plus $data['boardingOther'] = the typed text
           (the create() contract) stores that text verbatim; any other label
           is matched to a configured stop below exactly as before. Resolved
           here, outside the transaction, so a too-short text costs no lock. */
        $boardingOther = (string) ($data['boarding'] ?? '') === self::BOARDING_OTHER
            ? self::manualStop($data['boardingOther'] ?? '', 'boarding')
            : null;

        /* Drop point + the contact's government ID (1 Oct 2026, R3f G7): the
           full desk form (admin/new-booking.php) used to write these with a
           post-sale UPDATE — after the ticket was issued and the WhatsApp /
           email had gone out carrying the default stop. They are part of the
           sale now, so the first render is the right one. Same 'drop' /
           'dropOther' contract as create(); a plain label is stored as typed. */
        $dropStop = (string) ($data['drop'] ?? '') === self::BOARDING_OTHER
            ? self::manualStop($data['dropOther'] ?? '', 'drop')
            : (Security::clean((string) ($data['drop'] ?? ''), 191) ?: null);
        $contactIdType = self::paxIdField($data['idType'] ?? '', '');
        $contactIdNum  = self::paxIdField($data['idNum'] ?? '', '');

        /* The closure reads $data for the boarding hint (boarding / originTown)
           it hands defaultBoardingStop() below, so $data MUST be in its use-list.
           It was not, and because `??` also swallows an undefined variable no
           warning ever showed: the hint was silently '' and every counter ticket
           took the first open stop instead of the caller's town (18 Sep 2026;
           tests/boarding-other-test.php case 5c). */
        $booking = Database::transaction(function () use (
            $route, $scheduleId, $date, $seats, $passengers, $name, $phone, $gender,
            $coach, $bookingMode, $perSeat, $base, $discount, $total, $method, $note, $adminId, $source, $allowStaffSeats,
            $counterCountryCode, $boardingOther, $data, $dropStop, $contactIdType, $contactIdNum, $offerCode
        ): array {
            Seats::assertAvailable($scheduleId, $seats, 'admin-counter-' . $adminId, $allowStaffSeats, $bookingMode);
            Seats::assertGenderAllowed(
                $scheduleId, $coach, $bookingMode, $seats,
                array_map(static fn(array $p) => $p['gender'], $passengers)
            );

            $pnr = nextTicketNo((string) $route['route_code']);
            $bid = Database::insert('bookings', BookGeo::stamp() + self::deskStamp($adminId ?: null, (float) $total) + [
                'pnr'           => $pnr,
                'trip_type'     => 'oneway',
                'booking_mode'  => $bookingMode,
                'contact_phone' => $phone !== '' ? $phone : '0000000000',
                'contact_country_code' => $counterCountryCode !== '' ? $counterCountryCode : null,
                'fare_per_seat' => $perSeat,
                'base_total'    => $base,
                // Counter discount is stored in coupon_discount so it flows,
                // with no extra plumbing, to the booking-view breakdown and the
                // invoice line-items. total_amount is the post-discount payable.
                'coupon_code'     => $offerCode,
                'coupon_discount' => $discount,
                'total_amount'  => $total,
                'currency'      => 'INR',
                'status'        => 'confirmed',
                'confirmed_at'  => date('Y-m-d H:i:s'),
                'source'        => in_array($source, ['agent', 'counter', 'admin'], true) ? $source : 'counter',
                // Who sold it — powers the agent panel and the wallet ledger.
                // Older rows stay NULL (unattributed history).
                'sold_by_admin_id' => $adminId ?: null,
                'id_type'       => $contactIdType,
                'id_number'     => $contactIdNum,
                'ip_address'    => Security::clientIp(),
            ]);

            /* The paper register deliberately keeps the DATE floor and the
               pickup cut-off lifted — it records a sale that already happened,
               often after the bus has gone. What it must NOT do is record one
               against a departure that is not running at all: this path had no
               trip-status gate whatsoever, and AgentWallet's caller even
               materialises the schedule row on its way in, so a ticket could be
               written onto a CANCELLED or per-date-OFF bus. */
            $schedRow = Database::fetch(
                'SELECT status, is_blocked FROM schedules WHERE id = :s LIMIT 1',
                ['s' => $scheduleId]
            );
            if ($schedRow !== null
                && ((string) ($schedRow['status'] ?? '') === 'cancelled' || (int) ($schedRow['is_blocked'] ?? 0) === 1)) {
                throw new RuntimeException('That departure is cancelled or switched off — it cannot take a ticket.');
            }

            /* boarding_stop was never written here, so a ticket issued from
               this path printed the ROUTE ORIGIN rather than the passenger's
               own pickup unless a caller patched the row afterwards. create()
               resolves it through this same helper. */
            $lid = Database::insert('booking_legs', [
                'booking_id'    => $bid,
                'schedule_id'   => $scheduleId,
                'leg_type'      => 'outbound',
                'travel_date'   => $date,
                'boarding_stop' => $boardingOther ?? self::defaultBoardingStop(
                    (int) $route['id'],
                    $date,
                    (string) ($data['boarding'] ?? $data['originTown'] ?? ''),
                    (string) ($route['from_city'] ?? '')
                ),
                'drop_stop'     => $dropStop,
                'fare_per_seat' => $perSeat,
                'seat_count'    => count($seats),
                'leg_total'     => $total,
            ]);

            Seats::claim($scheduleId, $seats, $bid, $lid);

            if ($offerCode !== null) {
                $couponRow = Database::fetch('SELECT id FROM coupons WHERE code = :c LIMIT 1', ['c' => $offerCode]);
                if ($couponRow !== null) {
                    Database::run('UPDATE coupons SET used_count = used_count + 1 WHERE id = :id', ['id' => (int) $couponRow['id']]);
                    Database::insert('coupon_redemptions', [
                        'coupon_id'  => (int) $couponRow['id'],
                        'booking_id' => $bid,
                        'user_phone' => $phone !== '' ? $phone : '0000000000',
                        'amount'     => $discount,
                    ]);
                }
            }

            foreach ($passengers as $i => $pax) {
                Database::insert('booking_passengers', [
                    'booking_id'    => $bid,
                    'leg_id'        => $lid,
                    'passenger_ref' => generatePassengerRef(),
                    'seat_no'       => $pax['seat'],
                    'full_name'     => $pax['name'],
                    'age'           => $pax['age'],
                    'gender'        => $pax['gender'],
                    'id_type'       => $pax['idType'] ?? null,
                    'id_number'     => $pax['idNum'] ?? null,
                    'nationality'   => $pax['nationality'] ?? null,
                    'is_primary'    => $i === 0 ? 1 : 0,
                ]);
            }

            Database::insert('payments', self::tenderStamp($adminId ?: null, (float) $total) + [
                'booking_id'  => $bid,
                'payment_ref' => generatePaymentRef(),
                'method'      => $method,
                'mode'        => 'offline',
                'amount'      => $total,
                'currency'    => 'INR',
                'payer_name'  => $name,
                'payer_phone' => $phone,
                'status'      => 'verified',
                'verified_by' => $adminId ?: null,
                'verified_at' => date('Y-m-d H:i:s'),
                'admin_note'  => $note !== '' ? $note : null,
            ]);

            // Best-effort ticket, like the COD path — never fail the sale on it.
            try { Ticket::issue($bid); }
            catch (Throwable $e) { Logger::error('Counter ticket issue failed', ['e' => $e->getMessage()]); }

            $booking = Database::fetch('SELECT * FROM bookings WHERE id = :id', ['id' => $bid]) ?? [];

            // Credit the seller's wallet. Never throws — see AgentWallet.
            AgentWallet::accrue($booking);

            Logger::audit('booking.counter', 'booking', $pnr, null,
                array_filter([
                    'seats' => implode(',', $seats), 'amount' => $total, 'source' => $source,
                    'drop_stop' => $dropStop, 'id_type' => $contactIdType, 'id_number' => $contactIdNum,
                ], static fn($v): bool => $v !== null && $v !== ''),
                'counter sale by admin #' . $adminId . ($note !== '' ? ' · ' . $note : ''));

            return $booking;
        });

        // Post-commit (never inside the transaction — see create()): the
        // sale is paid + confirmed in one step, so 'approved' delivers the
        // customer's ticket (when a real phone was captured) and the
        // agent's commission WhatsApp.
        if ($booking !== []) {
            EventBus::emit('booking.created', ['booking' => $booking]);
            EventBus::emit('booking.approved', ['booking' => $booking, 'via' => 'counter']);
        }

        return $booking;
    }

    /**
     * Reschedule an existing booking's OUTBOUND leg to a DIFFERENT date on
     * the SAME ROUTE (change-date / change-trip), optionally onto different
     * seats — keeping the SAME booking / PNR / payment / commission. The
     * continuity-preserving alternative to cancel+rebook.
     *
     * v1 scope (deliberately narrow for safety): SAME ROUTE only, so the
     * direction + stopCount — and therefore the fare — are identical and no
     * money is recomputed, refunded or re-collected; the seat COUNT is fixed.
     * A different route / direction would change the fare and is out of scope
     * (use cancel + rebook). Every seat move goes through the transactional
     * Seats core (UNIQUE double-booking firewall + shared-cabin gender rule),
     * never a direct write; the signed ticket QR is re-minted so it validates
     * to the new trip at the gate.
     *
     * @param array<int,string> $newSeatNos seats on the new schedule (same count)
     * @param string $legType 'outbound' (default, every historic caller) or
     *                        'return' — which booking_legs row is moved. Added
     *                        17 Sep 2026 so a round trip's second leg can be
     *                        rescheduled once return legs are sold; the
     *                        default keeps today's behaviour byte-for-byte.
     * @param bool $notify false = the ticket is redrawn but no change message goes out; the
     *                     audit row says so and staff tell the passenger (BusMove, 25 Dec 2026)
     * @return array{booking: array<string,mixed>, changed: bool}
     */
    public static function rebookLeg(int $bookingId, int $newScheduleId, array $newSeatNos, string $newDate, int $actorAdminId, string $reason = '', string $legType = 'outbound', bool $counter = false, bool $notify = true): array
    {
        /* ---- Pre-transaction gates (no locks held) -------------------- */
        if (!in_array($legType, ['outbound', 'return'], true)) {
            throw new RuntimeException('Invalid leg type — choose outbound or return.');
        }
        $booking = Database::fetch('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]);
        if ($booking === null) { throw new RuntimeException('Booking not found.'); }
        $status = (string) $booking['status'];
        if (!in_array($status, ['confirmed', 'pending'], true)) {
            throw new RuntimeException('Only a pending or confirmed booking can be rescheduled (this one is “' . $status . '”).');
        }

        // Agent scoping: an agent may only reschedule bookings they sold; a
        // manager / superadmin (scope null) may reschedule any.
        $scope = Auth::bookingScopeAdminId();
        if (($scope !== null && (int) ($booking['sold_by_admin_id'] ?? 0) !== $scope) || !CounterDesk::bookingVisible((int) $booking['id'])) {
            throw new RuntimeException('You can only reschedule bookings you sold.');
        }

        $leg = Database::fetch(
            'SELECT * FROM booking_legs WHERE booking_id = :b AND leg_type = :lt ORDER BY id LIMIT 1',
            ['b' => $bookingId, 'lt' => $legType]
        );
        if ($leg === null) { throw new RuntimeException('This booking has no ' . $legType . ' leg to move.'); }
        $legId         = (int) $leg['id'];
        $oldScheduleId = (int) $leg['schedule_id'];
        $oldDate       = (string) $leg['travel_date'];
        $seatCount     = (int) $leg['seat_count'];

        $newSeatNos = array_values(array_unique(array_map(
            static fn($s) => strtoupper(Security::clean((string) $s, 10)),
            $newSeatNos
        )));
        if ($newSeatNos === []) { throw new RuntimeException('Choose the new seat(s).'); }
        if (count($newSeatNos) !== $seatCount) {
            throw new RuntimeException('Pick exactly ' . $seatCount . ' seat(s) — the seat count cannot change on a reschedule.');
        }
        if (!Security::isValidDate($newDate)) { throw new RuntimeException('Invalid target date.'); }
        if ($newScheduleId === $oldScheduleId) {
            throw new RuntimeException('Choose a different date / trip — this is the current one.');
        }

        // Resolve the NEW schedule + route, and enforce SAME-ROUTE (fare identity).
        $newSchedule = Database::fetch(
            'SELECT s.id, s.route_id, s.travel_date,
                    COALESCE(s.coach_type_override, r.coach_type) AS coach_type
               FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :id',
            ['id' => $newScheduleId]
        );
        if ($newSchedule === null) { throw new RuntimeException('Target trip not found.'); }
        if ((string) $newSchedule['travel_date'] !== $newDate) {
            throw new RuntimeException('The chosen date does not match the target trip.');
        }
        $oldRouteId = (int) Database::scalar('SELECT route_id FROM schedules WHERE id = :id', ['id' => $oldScheduleId], 0);
        // 31 Oct 2026: any bus of the rotation going the same way (Fleet::siblingRoutes).
        if (!in_array((int) $newSchedule['route_id'], Fleet::siblingRoutes($oldRouteId), true)) {
            throw new RuntimeException('Reschedule is limited to buses going the same way (a different route would change the fare — cancel + rebook instead).');
        }
        $coach       = (string) $newSchedule['coach_type'];
        $bookingMode = (string) ($booking['booking_mode'] ?? 'sharing');

        // Trip-state gates: can't move a departed source; target must be bookable.
        // tix1 (24 Dec 2026): a trip the COMPANY cancelled is exactly the one its passengers must be moved off.
        require_once __DIR__ . '/tripstatus.php';
        $srcGate = TripStatus::editableFor($oldScheduleId);
        if (!($srcGate['editable'] ?? false) && ($srcGate['state'] ?? '') !== TripStatus::STATE_CANCELLED && !Auth::isSuperadmin()) {
            throw new RuntimeException('This booking’s trip is ' . ($srcGate['label'] ?? 'closed') . ' — it can no longer be moved.');
        }
        // tix1: the desk page ($counter) may move onto any bus it could SELL a seat on (one that is boarding now).
        $dstGate = TripStatus::editableFor($newScheduleId);
        $dstOk   = ($dstGate['bookable'] ?? false) || ($counter && ($dstGate['counterBookable'] ?? false));
        if (!$dstOk && !Auth::isSuperadmin()) {
            throw new RuntimeException('The target trip is ' . ($dstGate['label'] ?? 'not bookable') . '.');
        }

        /* tix1: a bus on the road still counts as bookable (it is only "delayed" to TripStatus). Every caller, the
           AI correction included, could move a Surat passenger onto a bus that left Surat hours ago. */
        $stop = trim((string) ($leg['boarding_stop'] ?? ''));
        $at   = Auth::isSuperadmin() ? null : self::pickupGone($newScheduleId, $stop);
        if ($at !== null) {
            throw new RuntimeException('यो बस ' . Boarding::stopDisplay($stop)['name'] . ' बाट ' . date('H:i', $at) . ' मा गइसक्यो — अर्को मिति छान्नुहोस् · That bus has already passed this pickup.');
        }

        $allowStaffSeats = Auth::isSuperadmin();

        return self::performLegMove(
            $bookingId, $legId, $oldScheduleId, $oldDate,
            $newScheduleId, $newDate, $newSeatNos, $coach, $bookingMode,
            $allowStaffSeats, $actorAdminId,
            'booking.reschedule',
            'rescheduled by admin #' . $actorAdminId,
            $notify ? [] : ['notice' => 'manual'],
            $reason,
            $notify
        );
    }

    /**
     * When that trip's bus left this pickup - null = it has not, or nobody can say. An extra bus (slot 2+) has its
     * own clock and a pickup without a known time is left to the desk.
     */
    public static function pickupGone(int $newScheduleId, string $stop): ?int
    {
        $stop = trim($stop);
        $dst  = Database::fetch('SELECT route_id, travel_date, slot, delay_minutes FROM schedules WHERE id = :i', ['i' => $newScheduleId]);
        if ($stop === '' || $dst === null || (int) $dst['slot'] !== 1 || Boarding::stopRow((int) $dst['route_id'], $stop) === null) {
            return null;
        }
        $at = Boarding::stopAt((int) $dst['route_id'], (string) $dst['travel_date'], $stop);
        if ($at !== null) { $at += max(0, (int) ($dst['delay_minutes'] ?? 0)) * 60; }   // declared late: still standing there
        return $at !== null && $at <= time() ? $at : null;
    }

    /**
     * tix1 (24 Dec 2026): the pickup / drop of a leg rewritten for ANOTHER bus line that calls at the same town at its
     * own hour - the ticket kept the old bus's time. [] = nothing to change (same line, own typed pickup, unknown town).
     * tix2 (25 Dec 2026): also between the daily bus and an extra bus of one line - online sales write the extra bus's
     * own hour on the label (api/search.php). A stored pickup time that is only the old timetable's own hour for that
     * stop (agentpro-edit) follows the new bus. A place somebody typed ("Mehsana, Modhera Chowk") keeps its words, only
     * the hour changes. Any other stored time is moved by the same minutes on the same line - and stays, to be agreed
     * again (keptTime), when the line is another one or the old bus had its own departure.
     *
     * @return array<string, ?string>
     */
    public static function legStopsOn(int $oldScheduleId, int $newScheduleId, int $legId): array
    {
        $trip = static fn(int $s): array => Database::fetch('SELECT s.route_id, s.slot, s.dep_time_override, r.dep_time FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :i', ['i' => $s])
            ?? ['route_id' => 0, 'slot' => 1, 'dep_time_override' => null, 'dep_time' => null];
        $src  = $trip($oldScheduleId);
        $dst  = $trip($newScheduleId);
        $from = (int) $src['route_id'];
        $to   = (int) $dst['route_id'];
        $leg  = Database::fetch('SELECT * FROM booking_legs WHERE id = :i', ['i' => $legId]);
        $dep  = static fn(array $t): string => substr((string) (($t['dep_time_override'] ?? '') ?: $t['dep_time']), 0, 5);
        if ($leg === null || $to <= 0 || ($to === $from && $dep($src) === $dep($dst) && (int) $src['slot'] <= 1 && (int) $dst['slot'] <= 1)) {
            return [];
        }
        /* an extra bus carries its own hour on the label; the daily bus keeps the timetable's (Boarding::pickupTs reads both) */
        $a = Boarding::hmToMin((string) $dst['dep_time']);
        $z = Boarding::hmToMin((string) ($dst['dep_time_override'] ?? ''));
        $shift = (int) $dst['slot'] > 1 && $a !== null && $z !== null ? $z - $a : 0;
        $hour  = static fn(string $t): string => $shift !== 0 && ($m = Boarding::hmToMin($t)) !== null ? Boarding::minToHm($m + $shift) : $t;
        /* sold = the label is the listed stop's own (it has a pin, or is its name with or without the landmark) */
        $sold = static function (string $text, string $type) use ($from, $to): bool {
            if (preg_match('/\[[^\]]*\]\s*$/u', $text) === 1) { return true; }
            $words = trim((string) preg_replace('/\s*@\s*\d{1,2}:\d{2}\s*$/u', '', $text));
            foreach ([$from, $to] as $r) {
                $s = Boarding::stopRow($r, $words, $type);
                if ($s !== null && (strcasecmp($s['name'], $words) === 0 || strcasecmp($s['name'] . ' · ' . trim((string) $s['landmark']), $words) === 0)) { return true; }
            }
            return false;
        };
        $retime = static fn(string $text, string $hm): string => (string) preg_replace('/@\s*\d{1,2}:\d{2}\s*$/u', '@ ' . substr($hm, 0, 5), $text);
        /* the label as api/search.php writes it: name · landmark @ HH:MM [lat,lng] - the Directions button reads the pin from it */
        $label = static function (array $row, string $hm): string {
            $s    = Database::fetch('SELECT landmark, latitude, longitude FROM route_stops WHERE id = :i', ['i' => (int) $row['id']]) ?? [];
            $lm   = trim((string) ($s['landmark'] ?? ''));
            $time = $hm !== '' ? ' @ ' . substr($hm, 0, 5) : '';
            $pin  = (string) ($s['latitude'] ?? '') !== '' && (string) ($s['longitude'] ?? '') !== '' ? ' [' . (float) $s['latitude'] . ',' . (float) $s['longitude'] . ']' : '';
            $full = $row['name'] . ($lm !== '' ? ' · ' . $lm : '') . $time . $pin;
            return mb_strlen($full) <= 190 ? $full : $row['name'] . $time . $pin;
        };
        $upd = [];
        $b   = trim((string) ($leg['boarding_stop'] ?? ''));
        $set = trim((string) ($leg['boarding_time'] ?? ''));
        $was = $set !== '' && $b !== '' ? Boarding::stopRow($from, $b) : null;
        $own = $was !== null && strcasecmp($was['name'], $b) === 0 && $was['time'] !== null && substr($set, 0, 5) === substr((string) $was['time'], 0, 5);
        $row = $b !== '' && ($set === '' || $own) ? Boarding::stopRow($to, $b) : null;
        if ($row !== null && $row['active']) {
            $at  = $hour((string) Boarding::timeForStop($to, $row['name']));
            $new = $own || $sold($b, 'boarding') ? $label($row, $at) : $retime($b, $at);
            if ($new !== $b) { $upd['boarding_stop'] = $new; }
            if ($own) { $upd['boarding_time'] = null; }
        } elseif ($set !== '' && !$own && $to === $from && $dep($src) === substr((string) $src['dep_time'], 0, 5)) {
            $m = Boarding::hmToMin($set); $x = Boarding::hmToMin($dep($src)); $y = Boarding::hmToMin($dep($dst));
            if ($m !== null && $x !== null && $y !== null && $x !== $y) { $upd['boarding_time'] = Boarding::minToHm($m + $y - $x) . ':00'; }
        }
        $d   = trim((string) ($leg['drop_stop'] ?? ''));
        $row = $d !== '' ? Boarding::stopRow($to, $d, 'drop') : null;
        if ($row !== null && $row['active'] && $row['time'] !== null && $row['time'] !== '') {
            $new = $sold($d, 'drop') ? $label($row, $hour((string) $row['time'])) : $retime($d, $hour((string) $row['time']));
            if ($new !== $d) { $upd['drop_stop'] = $new; }
        }
        return $upd;
    }

    /** @var array<int, string> bookings moved in this request whose stored pickup time still belongs to the old bus */
    private static array $keptTime = [];

    /** Would this stored pickup time be wrong on the new bus? (legStopsOn did not touch it, and the bus has other hours) */
    public static function timeIsOld(int $oldScheduleId, int $newScheduleId): bool
    {
        $t = static fn(int $s): array => Database::fetch('SELECT s.route_id, COALESCE(s.dep_time_override, r.dep_time) AS dep FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :i', ['i' => $s]) ?? ['route_id' => 0, 'dep' => ''];
        [$a, $b] = [$t($oldScheduleId), $t($newScheduleId)];
        return (int) $a['route_id'] !== (int) $b['route_id'] || substr((string) $a['dep'], 0, 5) !== substr((string) $b['dep'], 0, 5);
    }

    /**
     * tix1 (24 Dec 2026): after a move onto another bus line - does that bus call at this passenger's pickup and drop?
     * '' = yes; else one sentence for the desk (the label stays as sold until someone who spoke to the passenger edits it).
     */
    public static function stopWarning(int $bookingId, string $legType = 'outbound'): string
    {
        $l = Database::fetch('SELECT l.boarding_stop, l.drop_stop, r.* FROM booking_legs l JOIN schedules s ON s.id = l.schedule_id JOIN routes r ON r.id = s.route_id
                               WHERE l.booking_id = :b AND l.leg_type = :t ORDER BY l.id LIMIT 1', ['b' => $bookingId, 't' => $legType]);
        if ($l === null) {
            return '';
        }
        $time = isset(self::$keptTime[$bookingId]) ? ' ⚠️ टिकटमा पुरानो बसको चढ्ने समय (' . self::$keptTime[$bookingId] . ') छ — यात्रुसँग समय मिलाएर टिकटमा सच्याउनुहोस् · The ticket still has the old bus\'s pickup time: agree the new one and correct it.' : '';
        $bad = [];
        foreach (['boarding' => 'boarding_stop', 'drop' => 'drop_stop'] as $type => $col) {
            $label = trim((string) $l[$col]);
            if ($label !== '' && Boarding::labelStatus($l, $label, $type) !== 'ok') {
                $bad[] = Boarding::stopDisplay($label)['name'];
            }
        }
        return $time . ($bad === [] ? '' : ' ⚠️ यो बस ' . implode(', ', $bad) . ' रोकिँदैन — यात्रुलाई सोधेर टिकटमा ठाउँ बदल्नुहोस् · This bus does not call there: ask the passenger and change the stop on the ticket.');
    }

    /**
     * Hours after the ORIGINAL scheduled departure that a passenger who
     * missed their bus may still be moved onto a later same-route service
     * without a fresh sale (Point 11 — "missed bus" grace). Admin-tunable.
     */
    public const MISSED_GRACE_HOURS = 24;

    /**
     * "Missed bus" 24-hour grace rebooking (Point 11).
     *
     * A passenger who MISSES their booked departure keeps a usable ticket:
     * staff (or the selling agent) may move them onto the next available
     * same-route service within {@see MISSED_GRACE_HOURS} of the ORIGINAL
     * departure, instead of the ticket going to waste. Same PNR / fare /
     * payment / commission — it is a seat move, not a new sale.
     *
     * This is deliberately a SEPARATE method from rebookLeg() rather than a
     * relaxed flag on it: rebookLeg() refuses to move a booking whose source
     * trip has already departed (a live-trip safety guard). A missed bus HAS
     * departed — exactly the case rebookLeg blocks — so the missed-bus gate is
     * the inverse: the source trip must have departed AND we must still be
     * inside the grace window. Everything downstream (release → claim →
     * gender rule → ticket re-mint) reuses the identical transactional core.
     *
     * Who may call it: a manager / superadmin (any booking) OR the counter
     * AGENT who sold it (their own bookings only — same sold_by_admin_id
     * scoping rebookLeg already uses). Customers can never reach it.
     *
     * @param array<int,string> $newSeatNos seats on the new schedule (same count)
     * @param string $legType 'outbound' (default) or 'return' — see rebookLeg().
     * @return array{booking: array<string,mixed>, changed: bool}
     */
    public static function rebookMissedLeg(int $bookingId, int $newScheduleId, array $newSeatNos, string $newDate, int $actorAdminId, string $legType = 'outbound'): array
    {
        /* ---- Pre-transaction gates (no locks held) -------------------- */
        if (!in_array($legType, ['outbound', 'return'], true)) {
            throw new RuntimeException('Invalid leg type — choose outbound or return.');
        }
        $booking = Database::fetch('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]);
        if ($booking === null) { throw new RuntimeException('Booking not found.'); }
        $pnr    = (string) $booking['pnr'];
        $status = (string) $booking['status'];
        if (!in_array($status, ['confirmed', 'pending'], true)) {
            throw new RuntimeException('Only a pending or confirmed booking can be moved (this one is “' . $status . '”).');
        }

        // Agent scoping: an agent may only rebook the bookings they sold; a
        // manager / superadmin (scope null) may rebook any. This is the exact
        // rule rebookLeg uses — it is what lets the SELLING AGENT record a late
        // missed-bus entry under their own login (Point 11's agent clause).
        $scope = Auth::bookingScopeAdminId();
        if (($scope !== null && (int) ($booking['sold_by_admin_id'] ?? 0) !== $scope) || !CounterDesk::bookingVisible((int) $booking['id'])) {
            throw new RuntimeException('You can only rebook the bookings you sold.');
        }

        $leg = Database::fetch(
            'SELECT * FROM booking_legs WHERE booking_id = :b AND leg_type = :lt ORDER BY id LIMIT 1',
            ['b' => $bookingId, 'lt' => $legType]
        );
        if ($leg === null) { throw new RuntimeException('This booking has no ' . $legType . ' leg to move.'); }
        $legId         = (int) $leg['id'];
        $oldScheduleId = (int) $leg['schedule_id'];
        $oldDate       = (string) $leg['travel_date'];
        $seatCount     = (int) $leg['seat_count'];

        $newSeatNos = array_values(array_unique(array_map(
            static fn($s) => strtoupper(Security::clean((string) $s, 10)),
            $newSeatNos
        )));
        if ($newSeatNos === []) { throw new RuntimeException('Choose the new seat(s).'); }
        if (count($newSeatNos) !== $seatCount) {
            throw new RuntimeException('Pick exactly ' . $seatCount . ' seat(s) — the seat count cannot change on a rebooking.');
        }
        if (!Security::isValidDate($newDate)) { throw new RuntimeException('Invalid target date.'); }
        if ($newScheduleId === $oldScheduleId) {
            throw new RuntimeException('Choose a different trip — this is the one they missed.');
        }

        // Resolve the NEW schedule + route, and enforce SAME-ROUTE (fare identity).
        $newSchedule = Database::fetch(
            'SELECT s.id, s.route_id, s.travel_date,
                    COALESCE(s.coach_type_override, r.coach_type) AS coach_type
               FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :id',
            ['id' => $newScheduleId]
        );
        if ($newSchedule === null) { throw new RuntimeException('Target trip not found.'); }
        if ((string) $newSchedule['travel_date'] !== $newDate) {
            throw new RuntimeException('The chosen date does not match the target trip.');
        }
        $oldRouteId = (int) Database::scalar('SELECT route_id FROM schedules WHERE id = :id', ['id' => $oldScheduleId], 0);
        if (!in_array((int) $newSchedule['route_id'], Fleet::siblingRoutes($oldRouteId), true)) {
            throw new RuntimeException('A missed-bus rebooking stays on a bus going the same way (a different route changes the fare — cancel + rebook instead).');
        }
        $coach       = (string) $newSchedule['coach_type'];
        $bookingMode = (string) ($booking['booking_mode'] ?? 'sharing');

        /* ---- Missed-bus window gate (the inverse of rebookLeg's) ------
           The source (missed) trip must have DEPARTED, and NOW must still be
           within MISSED_GRACE_HOURS of the ORIGINAL scheduled departure. The
           original departure is the FIRST missed leg's time — read back from an
           earlier missed_rebook audit if this booking was already moved once,
           so a second miss does not silently reset the 24h clock. Superadmin
           bypasses the window for genuine edge cases. */
        $srcDep  = self::scheduledDepartureTs($oldScheduleId, $oldDate);
        $origDep = self::originalMissedDepartureTs($pnr) ?? $srcDep;
        if (!Auth::isSuperadmin()) {
            if ($srcDep === null) {
                throw new RuntimeException('Cannot determine the departure time of the missed trip.');
            }
            if (time() < $srcDep) {
                throw new RuntimeException('That bus has not departed yet — use Reschedule to change the date, not the missed-bus grace.');
            }
            if ($origDep !== null && time() > $origDep + self::MISSED_GRACE_HOURS * 3600) {
                throw new RuntimeException('The ' . self::MISSED_GRACE_HOURS . '-hour missed-bus window has passed (original departure ' . date('d M, H:i', $origDep) . '). Please cancel + rebook as a new sale.');
            }
        }

        // Target trip must still accept a counter booking (wider than the
        // online gate — the next service may already be boarding/running when a
        // late entry is made). Superadmin bypasses.
        require_once __DIR__ . '/tripstatus.php';
        $dstGate = TripStatus::editableFor($newScheduleId);
        if (!($dstGate['counterBookable'] ?? false) && !Auth::isSuperadmin()) {
            throw new RuntimeException('The target trip is ' . ($dstGate['label'] ?? 'not bookable') . ' and can no longer take a booking.');
        }

        $allowStaffSeats = Auth::isSuperadmin();
        $agentCode = AgentWallet::agentCodeLabel((int) ($booking['sold_by_admin_id'] ?? 0));

        return self::performLegMove(
            $bookingId, $legId, $oldScheduleId, $oldDate,
            $newScheduleId, $newDate, $newSeatNos, $coach, $bookingMode,
            $allowStaffSeats, $actorAdminId,
            'booking.missed_rebook',
            'missed-bus rebooking by admin #' . $actorAdminId
                . ($agentCode !== '' ? ' (agent ' . $agentCode . ')' : ''),
            [
                'reason'       => 'missed_bus',
                'agent_code'   => $agentCode,
                'original_dep' => $origDep !== null ? date('Y-m-d H:i:s', $origDep) : null,
                'missed_dep'   => $srcDep !== null ? date('Y-m-d H:i:s', $srcDep) : null,
            ]
        );
    }

    /**
     * UI helper (Point 11): is a booking eligible for a missed-bus rebooking
     * right now, and how much of the grace window is left? Keeps the window
     * math in one place so admin/missed-bus.php stays a thin view. Never
     * throws — returns a self-describing status array.
     *
     * @return array{ok:bool,reason:string,departed:bool,withinWindow:bool,
     *   srcDep:?int,origDep:?int,deadline:?int,remainingSec:int}
     */
    public static function missedGraceStatus(int $bookingId): array
    {
        $out = ['ok' => false, 'reason' => '', 'departed' => false, 'withinWindow' => false,
                'srcDep' => null, 'origDep' => null, 'deadline' => null, 'remainingSec' => 0];

        $booking = Database::fetch('SELECT id, pnr, status FROM bookings WHERE id = :id', ['id' => $bookingId]);
        if ($booking === null) { $out['reason'] = 'not_found'; return $out; }
        if (!in_array((string) $booking['status'], ['confirmed', 'pending'], true)) {
            $out['reason'] = 'bad_status'; return $out;
        }
        $leg = Database::fetch(
            "SELECT schedule_id, travel_date FROM booking_legs WHERE booking_id = :b AND leg_type='outbound' ORDER BY id LIMIT 1",
            ['b' => $bookingId]
        );
        if ($leg === null) { $out['reason'] = 'no_leg'; return $out; }

        $srcDep = self::scheduledDepartureTs((int) $leg['schedule_id'], (string) $leg['travel_date']);
        $origDep = self::originalMissedDepartureTs((string) $booking['pnr']) ?? $srcDep;
        $out['srcDep']  = $srcDep;
        $out['origDep'] = $origDep;
        if ($srcDep === null) { $out['reason'] = 'no_dep_time'; return $out; }

        $now = time();
        $out['departed'] = $now >= $srcDep;
        if ($origDep !== null) {
            $deadline = $origDep + self::MISSED_GRACE_HOURS * 3600;
            $out['deadline']     = $deadline;
            $out['withinWindow'] = $now <= $deadline;
            $out['remainingSec'] = max(0, $deadline - $now);
        }
        if (!$out['departed'])       { $out['reason'] = 'not_departed'; return $out; }
        if (!$out['withinWindow'])   { $out['reason'] = 'window_passed'; return $out; }
        $out['ok'] = true; $out['reason'] = 'eligible';
        return $out;
    }

    /**
     * Scheduled (effective) departure UNIX ts for a schedule on a given
     * travel date — a per-schedule dep_time_override wins over the route's
     * default, matching TripStatus. Null if the row or time can't be resolved.
     */
    private static function scheduledDepartureTs(int $scheduleId, string $travelDate): ?int
    {
        $row = Database::fetch(
            "SELECT COALESCE(s.dep_time_override, r.dep_time) AS dep_time
               FROM schedules s JOIN routes r ON r.id = s.route_id
              WHERE s.id = :id",
            ['id' => $scheduleId]
        );
        $time = (string) ($row['dep_time'] ?? '');
        if ($travelDate === '' || $time === '') { return null; }
        $ts = strtotime($travelDate . ' ' . $time);
        return $ts === false ? null : $ts;
    }

    /**
     * The ORIGINAL scheduled departure of a booking that has already been
     * missed-rebooked once — read from the FIRST booking.missed_rebook audit
     * row for this PNR so the 24h grace is always measured from the true first
     * departure, not from each successive rebooking. Null if never missed
     * before (the caller then uses the current leg's departure).
     */
    private static function originalMissedDepartureTs(string $pnr): ?int
    {
        try {
            $raw = Database::scalar(
                "SELECT new_value FROM audit_logs
                  WHERE action = 'booking.missed_rebook' AND entity_type = 'booking' AND entity_id = :p
                  ORDER BY id ASC LIMIT 1",
                ['p' => $pnr],
                null
            );
        } catch (Throwable $e) {
            return null;
        }
        if (!is_string($raw) || $raw === '') { return null; }
        $j = json_decode($raw, true);
        $orig = is_array($j) ? (string) ($j['original_dep'] ?? '') : '';
        if ($orig === '') { return null; }
        $ts = strtotime($orig);
        return $ts === false ? null : $ts;
    }

    /**
     * Shared transactional core for moving an outbound leg's seats from one
     * schedule/date to another on the SAME route. Both rebookLeg() (normal
     * date-change) and rebookMissedLeg() (24h missed-bus grace) funnel through
     * here so the double-booking firewall, shared-cabin gender rule and signed
     * ticket re-mint live in exactly ONE place. Callers own their own
     * pre-gates (status / scope / trip-state / window) and hand in an audit
     * descriptor. Assumes $newSeatNos is already cleaned + count-matched.
     *
     * @param array<int,string> $newSeatNos
     * @param array<string,mixed> $auditExtraNew merged into the audit new_value
     * @return array{booking: array<string,mixed>, changed: bool}
     */
    private static function performLegMove(
        int $bookingId, int $legId, int $oldScheduleId, string $oldDate,
        int $newScheduleId, string $newDate, array $newSeatNos,
        string $coach, string $bookingMode, bool $allowStaffSeats, int $actorAdminId,
        string $auditAction, string $auditDetail, array $auditExtraNew = [], string $reason = '', bool $notify = true
    ): array {
        /* ---- Transaction: release old leg → claim new → reissue -------- */
        $result = Database::transaction(function () use (
            $bookingId, $legId, $oldScheduleId, $oldDate, $newScheduleId, $newDate,
            $newSeatNos, $coach, $bookingMode, $allowStaffSeats, $actorAdminId,
            $auditAction, $auditDetail, $auditExtraNew, $reason, $notify
        ): array {
            // Lock the booking row to serialise against confirm / cancel / settleCod.
            $locked = Database::fetchForUpdate('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId])[0] ?? null;
            if ($locked === null) { throw new RuntimeException('Booking not found.'); }
            // tix2: the caller read status and trip before this lock - a cancel or a second tap may have come between.
            if (!in_array((string) $locked['status'], ['confirmed', 'pending'], true)) {
                throw new RuntimeException('यो टिकट अब सक्रिय छैन · This ticket is no longer active.');
            }
            $legNow = Database::fetchForUpdate('SELECT schedule_id FROM booking_legs WHERE id = :l', ['l' => $legId])[0] ?? null;
            if ($legNow === null || (int) $legNow['schedule_id'] !== $oldScheduleId) {
                throw new RuntimeException('यो टिकट भर्खरै सारिसकियो · This ticket was moved just now.');
            }
            // tix2 (25 Dec 2026): a list mark ("on board", ticket not scanned) belongs to the OLD bus; a scan is left as it was.
            $tk = Database::fetchForUpdate('SELECT scanned_at, scan_count FROM tickets WHERE booking_id = :b', ['b' => $bookingId])[0] ?? null;
            $dropMark = $newScheduleId !== $oldScheduleId && ($tk === null || ($tk['scanned_at'] === null && (int) $tk['scan_count'] === 0));

            // Re-read the leg's current seats + passengers INSIDE the txn — the
            // closure can be retried on deadlock, so never trust pre-txn reads.
            $oldSeats = pluck(Database::fetchAll(
                'SELECT seat_no FROM booking_seats WHERE booking_id = :b AND leg_id = :l ORDER BY seat_no',
                ['b' => $bookingId, 'l' => $legId]
            ), 'seat_no');
            $pax = Database::fetchAll(
                'SELECT * FROM booking_passengers WHERE booking_id = :b AND leg_id = :l ORDER BY id',
                ['b' => $bookingId, 'l' => $legId]
            );
            if (count($pax) !== count($newSeatNos)) {
                throw new RuntimeException('Passenger / seat count mismatch — move aborted.');
            }
            $genders = array_map(static fn($p) => (string) ($p['gender'] ?? ''), $pax);

            // 1) Release the OLD leg's seats (leg-scoped — never booking-wide,
            //    so a round trip keeps its return seats).
            Seats::releaseLeg($bookingId, $legId);

            // 2) Validate + gender-gate the NEW seats on the NEW schedule.
            //    assertAvailable is the only enforcement of exists-on-coach /
            //    sold / blocked / held / staff; it MUST run before claim.
            Seats::assertAvailable($newScheduleId, $newSeatNos, 'reschedule-' . $actorAdminId, $allowStaffSeats, $bookingMode);
            // tix2: that call locked the trip row, so its status cannot change any more - nobody lands on a bus cancelled a second ago.
            $dstNow = Database::fetchForUpdate('SELECT status FROM schedules WHERE id = :i', ['i' => $newScheduleId])[0] ?? null;
            if ($dstNow === null || (string) $dstNow['status'] === 'cancelled') {
                throw new RuntimeException('त्यो बस रद्द भइसकेको छ — अर्को बस छान्नुहोस् · That bus is cancelled, choose another one.');
            }
            Seats::assertGenderAllowed($newScheduleId, $coach, $bookingMode, $newSeatNos, $genders);

            // 3) Move the leg row — SAME leg id, fare untouched.
            $legStops = self::legStopsOn($oldScheduleId, $newScheduleId, $legId);
            $legWas   = (array) Database::fetch('SELECT boarding_stop, drop_stop, boarding_time FROM booking_legs WHERE id = :i', ['i' => $legId]);
            /* a stored pickup time that stays is written down too: BusMove::moved() asks for it to be agreed again */
            $oldStops = array_intersect_key($legWas, $legStops) + (($legWas['boarding_time'] ?? null) !== null ? ['boarding_time' => $legWas['boarding_time']] : []);
            $keeps = ($legWas['boarding_time'] ?? null) !== null && !array_key_exists('boarding_time', $legStops);
            unset(self::$keptTime[$bookingId]);
            if ($keeps && self::timeIsOld($oldScheduleId, $newScheduleId)) { self::$keptTime[$bookingId] = substr((string) $legWas['boarding_time'], 0, 5); }
            Database::update('booking_legs', $legStops + [
                'schedule_id' => $newScheduleId,
                'travel_date' => $newDate,
                'seat_count'  => count($newSeatNos),
            ], 'id = :id', ['id' => $legId]);

            // 4) Claim the NEW seats through the double-booking firewall.
            Seats::claim($newScheduleId, $newSeatNos, $bookingId, $legId);

            // 5) Re-point this leg's passengers onto the new seats, by index —
            //    critical so a later reject→re-approve reclaims the NEW seats.
            //    tix1 (24 Dec 2026): "did not come" was said about the OLD bus. It
            //    goes, or the new bus's crew list opens with the person already
            //    marked absent and the office is never told they are missing.
            $oldNoShow = [];
            $oldBoarded = [];
            foreach ($pax as $i => $p) {
                $clear = [];
                if ($dropMark && ($p['boarded_at'] ?? null) !== null) {
                    $clear['boarded_at'] = null;
                    $oldBoarded[] = (string) $p['boarded_at'];
                }
                if (array_key_exists('no_show_at', $p) && $p['no_show_at'] !== null) {
                    $clear['no_show_at'] = null;
                    $oldNoShow[] = (string) $p['no_show_at'];
                }
                Database::update('booking_passengers', ['seat_no' => $newSeatNos[$i]] + $clear, 'id = :id', ['id' => (int) $p['id']]);
            }

            // 6) Ticket: new signed QR, PNG redrawn, one audit row and the
            //    passenger's change notice — ONE hook. TicketSync parks itself
            //    on Database::afterCommit() while this transaction is open, so
            //    it runs right after the COMMIT: a deadlock retry cannot bump
            //    REV twice and a rollback never deletes a rendered ticket.
            $tsKind = $auditAction === 'booking.missed_rebook' ? 'missed_rebook' : 'reschedule';
            $tsLbl  = static fn(array $list): array => array_map(
                static fn($s): string => Seats::displayLabel((string) $s, $coach, $bookingMode), $list);
            TicketSync::afterBookingChange($bookingId, $tsKind, [
                'oldDate'  => $oldDate,
                'newDate'  => $newDate,
                'seats'    => $tsLbl($newSeatNos),
                'oldSeats' => $tsLbl($oldSeats),
            ], ['reason' => $reason] + ($notify ? [] : ['notify' => false]));

            $newAudit = [
                'schedule' => $newScheduleId, 'date' => $newDate, 'seats' => implode(',', $newSeatNos),
            ] + $auditExtraNew;
            Logger::audit($auditAction, 'booking', (string) $locked['pnr'],
                ['schedule' => $oldScheduleId, 'date' => $oldDate, 'seats' => implode(',', $oldSeats)]
                    + ($oldNoShow !== [] ? ['no_show_at' => implode(',', $oldNoShow)] : [])
                    + ($oldBoarded !== [] ? ['boarded_at' => implode(',', $oldBoarded)] : []) + $oldStops,
                $newAudit + $legStops + ($keeps ? ['boarding_time' => $legWas['boarding_time']] : []),
                $auditDetail,
                $reason);

            $fresh = Database::fetch('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]) ?? $locked;
            return ['booking' => $fresh, 'changed' => true];
        });

        // The ticket work (QR, PNG, audit, passenger notice) already ran in
        // the afterCommit flush above; the PDF re-renders on its next open.
        return $result;
    }

    /**
     * Attach a payment proof (UTR and/or screenshot) to a booking.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function submitPaymentProof(string $pnr, array $data): array
    {
        $booking = self::findByPnr($pnr);
        if ($booking === null) {
            throw new RuntimeException('Booking not found.');
        }

        /* Terminal states cannot take new proof. 'expired' and 'completed' are
           included deliberately: an expired booking's seats were released by
           the cron sweep and may already be resold, so accepting proof there
           would take money for a seat the passenger no longer holds. */
        if (in_array($booking['status'], ['cancelled', 'expired', 'completed'], true)) {
            throw new RuntimeException('This booking is no longer active. Please make a new booking.');
        }

        /* bank1 (30 Nov 2026): a transfer an agent already reported as their deposit to the company
           (agent_deposits, any spelling) is not also this ticket's payment - the same money never counts
           twice. Checked before a rejected booking is re-opened, so a refused proof changes nothing. */
        $utrIn = Security::clean($data['utr'] ?? '', 60);
        if ($utrIn !== '') {
            if (!class_exists('AgentDeposits') && is_file(__DIR__ . '/agentdeposits.php')) {
                require_once __DIR__ . '/agentdeposits.php';
            }
            if (!class_exists('ModuleOrders') && is_file(__DIR__ . '/servicemodules.php')) {
                require_once __DIR__ . '/servicemodules.php';
            }
            if ((class_exists('AgentDeposits') && AgentDeposits::depositWithUtr($utrIn) > 0)
                || (class_exists('ModuleOrders') && ModuleOrders::refOnOrder($utrIn) !== '')) {   // mod1: or a service order's (parcel) proof
                throw new RuntimeException('यो UTR पहिले नै अर्को भुक्तानीमा प्रयोग भइसकेको छ — अफिसमा सम्पर्क गर्नुहोस् · This UTR has already been used for another payment. Please contact the office.');
            }
            /* fp1 (1 Dec 2026, review): a reference a bank / Fonepay credit already PAID another ticket with. The
               proof on that ticket reads GIME-<id>, so the pay page's own duplicate check no longer sees the id the
               customer typed - one payment must never be claimed on a second booking (any spelling). */
            if (!class_exists('PayCredits') && is_file(__DIR__ . '/paycredits.php')) {
                require_once __DIR__ . '/paycredits.php';
            }
            if (class_exists('PayCredits') && ($paidPnr = PayCredits::creditPaidElsewhere($utrIn, (int) $booking['id'])) !== '') {
                Logger::audit('payment.dup_utr_refused', 'booking', $pnr, null, ['utr_tail' => substr($utrIn, -4), 'also_on' => $paidPnr, 'via' => 'bank_credit'],
                    'Reference already paid another ticket through a bank credit');
                throw new RuntimeException('यो UTR पहिले नै अर्को भुक्तानीमा प्रयोग भइसकेको छ — अफिसमा सम्पर्क गर्नुहोस् · This UTR has already been used for another payment. Please contact the office.');
            }
        }

        /* p1 (14 Dec 2026, P2-4 + P2-1): the proof rules that must hold whoever calls this, run under a MySQL
           named lock on the reference's normalised key (PayCredits::refKey), so two claims of the same UTR racing
           on two bookings cannot both be stored. The callers' early checks stay (they answer first, in their own
           words); this is the one check nobody can skip (the staff upload, a WhatsApp screenshot, a race). */
        $proofLock = $utrIn !== '' ? self::proofLockName($utrIn) : '';
        /* The BOOKING's lock first (two different references on one booking: a typed UTR against the bank's proof, or two
           ICICI payments from two tabs), then the reference's. Always in that order, so the two can never deadlock. */
        $bkLock = 'proof_bk_' . (int) $booking['id'];
        $proofBusy = (int) Database::scalar('SELECT GET_LOCK(:n, 10)', ['n' => $bkLock], 0) !== 1;
        if (!$proofBusy && $proofLock !== '' && (int) Database::scalar('SELECT GET_LOCK(:n, 10)', ['n' => $proofLock], 0) !== 1) {
            $proofBusy = true;
            Database::scalar('SELECT RELEASE_LOCK(:n)', ['n' => $bkLock], 0);
        }
        if ($proofBusy) {
            throw new RuntimeException('अहिले अर्को भुक्तानी जाँच हुँदैछ — एकछिनपछि फेरि प्रयास गर्नुहोस् · Another payment check is running - please try again in a moment.');
        }
        $replacedUtr = '';
        try {
            if ($utrIn !== '') {
                $replacedUtr = self::proofRules($booking, $pnr, $utrIn, $data);
            }

            /* A REJECTED booking may re-submit proof (§3) — but only if that
               actually re-opens it. Rejection released the seats and the admin
               verify queue only lists 'pending', so without this the new proof
               would be written to a dead row and the customer would wait forever
               for a review that can never happen. Re-claim the seats first; if
               they were resold, Seats::claim throws a user-safe message rather
               than reviving a booking with no seats behind it. */
            if ($booking['status'] === 'rejected') {
                $bid = (int) $booking['id'];
                Database::transaction(static function () use ($bid, $booking): void {
                    if (!Database::exists('SELECT 1 FROM booking_seats WHERE booking_id = :b', ['b' => $bid])) {
                        self::reclaimSeatsFor($bid);
                    }
                    Database::update('bookings', [
                        'status'        => 'pending',
                        'cancel_reason' => null,
                        'expires_at'    => date('Y-m-d H:i:s', time() + Settings::getInt('booking_expiry_minutes', 120) * 60),
                    ], 'id = :id', ['id' => $bid]);
                    Logger::audit('booking.reopen', 'booking', (string) $booking['pnr'],
                        ['status' => 'rejected'], ['status' => 'pending'],
                        'Customer re-submitted payment proof');
                });
            }

            $payment = Database::fetch(
                'SELECT * FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1',
                ['b' => $booking['id']]
            );
            if ($payment === null) {
                throw new RuntimeException('No payment record for this booking.');
            }
            /* adv1 review 2: a confirmed advance booking that was rejected has TWO rows (advance, balance). The new
               proof is for the advance the pay page asks again, so it goes on the advance row - never on the
               balance row, where approve would leave it as cash to collect. */
            if ((float) ($booking['advance_amount'] ?? 0) > 0 && (int) ($booking['is_cod'] ?? 0) === 1 && (string) $payment['status'] === 'rejected') {
                $advP = Database::fetch("SELECT * FROM payments WHERE booking_id = :b AND method <> 'cod' ORDER BY id ASC LIMIT 1", ['b' => $booking['id']]);
                if ($advP !== null && in_array((string) $advP['status'], ['rejected', 'pending'], true)) {
                    $payment = $advP;
                }
            }

            /* Already paid: a second proof (a re-tap on the pay page, a screenshot
               sent twice, or a stranger who knows the PNR) used to write
               payments.status back to 'pending' on a CONFIRMED, verified booking,
               dropping a paid ticket into the verify queue and letting a reject
               there cancel it. Money that is in hand stays verified. */
            if (in_array((string) $payment['status'], ['verified', 'settled'], true)) {
                throw new RuntimeException('This booking is already paid and confirmed — no more proof is needed. / यो टिकटको भुक्तानी पहिले नै पुष्टि भइसक्यो।');
            }

            $utr        = Security::clean($data['utr'] ?? '', 60);
            $payerName  = Security::clean($data['payerName'] ?? '', 120);
            $method     = self::normaliseMethod($data['method'] ?? $payment['method']);

            $payUpd = [
                'utr_number' => $utr !== '' ? $utr : $payment['utr_number'],
                'payer_name' => $payerName !== '' ? $payerName : $payment['payer_name'],
                'method'     => $method,
                'mode'       => !empty($data['hasScreenshot']) ? 'both' : 'utr',
                'status'     => 'pending',
            ];
            /* 9 Oct 2026: the amount the customer says they paid (optional field
               on the proof form) - the risk score compares it with the fare. Only
               a plausible positive number is kept; nothing is decided on it. */
            $claimed = $data['claimedAmount'] ?? null;
            if ($claimed !== null && $claimed !== '' && is_numeric($claimed) && (float) $claimed > 0 && (float) $claimed < 10000000) {
                try {
                    require_once __DIR__ . '/paymentrisk.php';
                    if (PaymentRisk::hasCol('payments', 'claimed_amount')) {
                        $payUpd['claimed_amount'] = round((float) $claimed, 2);
                    }
                } catch (Throwable $e) {
                }
            }
            /* A rejected ICICI / UAT-test proof followed by a typed reference: the row no longer holds the bank's proof, so
               its mark goes too - else a REAL payment would stay "UAT test money" and could never be approved. */
            if ($utr !== '' && !str_starts_with($utr, 'ICICI-') && str_starts_with((string) ($payment['match_hint'] ?? ''), 'icici_')) {
                $payUpd['match_hint'] = null;
            }
            Database::update('payments', $payUpd, 'id = :id', ['id' => $payment['id']]);
        } finally {
            foreach ([$proofLock, $bkLock] as $lk) {
                if ($lk === '') { continue; }
                try {
                    Database::scalar('SELECT RELEASE_LOCK(:n)', ['n' => $lk], 0);
                } catch (Throwable $e) {
                    // the lock ends with the connection anyway
                }
            }
        }

        /* p1 (P2-1): the bank's own proof replaced a reference the customer had typed - the typed one may be a
           SECOND payment (UPI and card). It stays on the row's note, and the office is told once. */
        if ($replacedUtr !== '') {
            self::proofKeepReplaced((int) $booking['id'], $pnr, (int) $payment['id'], $replacedUtr, $utr);
        }

        /* The customer has paid and told us so -- from here the booking waits
           on the admin, not on them, so it must stop auto-expiring. Read the
           proof back from the database rather than trusting $data, so a blank
           submit cannot park a seat. */
        if (self::hasPaymentProof((int) $booking['id'])) {
            self::holdForAdminReview(
                (int) $booking['id'],
                $pnr,
                'Payment proof received - awaiting admin verification'
            );
        }

        self::notifyAdmin('💳', 'Payment proof · ' . $pnr, 'UTR ' . ($utr ?: '—') . ' submitted for verification.', (int) $booking['id']);

        /* p1 (P3-4): the trail keeps what the row held before and what it holds now (it was null / null) */
        Logger::audit('payment.proof', 'booking', $pnr,
            ['utr' => (string) ($payment['utr_number'] ?? ''), 'method' => (string) ($payment['method'] ?? ''), 'status' => (string) ($payment['status'] ?? '')],
            ['utr' => (string) $payUpd['utr_number'], 'method' => (string) $payUpd['method'], 'status' => (string) $payUpd['status']]
                + ($replacedUtr !== '' ? ['replaced_utr' => $replacedUtr] : []),
            'UTR ' . $utr);

        // Outside any transaction here — the listener WhatsApps the admin
        // and reassures the customer (deduped hourly per booking, so the
        // UTR + screenshot pair from one checkout pings once).
        EventBus::emit('booking.payment_uploaded', ['booking' => $booking, 'kind' => $utr !== '' ? 'UTR' : 'screenshot']);

        /* fp1 (1 Dec 2026): a bank / Fonepay alert that already came with THIS transaction id (the RRN
           the customer just typed or sent in a screenshot) and is still waiting for a person is looked
           at again now that the customer named their booking - PayCredits::claimArrived (every money
           rule still applies there; a proof the system writes itself, GIME-…, never triggers it). */
        if ($utr !== '') {
            try {
                if (!class_exists('PayCredits') && is_file(__DIR__ . '/paycredits.php')) {
                    require_once __DIR__ . '/paycredits.php';
                }
                if (class_exists('PayCredits')) {
                    PayCredits::claimArrived((int) $booking['id'], $utr);
                }
            } catch (Throwable $e) {
                Logger::warning('PayCredits: claim re-check failed', ['pnr' => $pnr, 'err' => $e->getMessage()], 'payment');
            }
        }

        return Database::fetch('SELECT * FROM payments WHERE id = :id', ['id' => $payment['id']]) ?? [];
    }

    /* -----------------------------------------------------------------
     *  p1 (14 Dec 2026): proof rules inside submitPaymentProof
     *  P2-1  a typed UTR and the bank's ICICI proof never silently replace each other
     *  P2-4  one payment reference is stored on one booking only (any spelling)
     * ----------------------------------------------------------------- */

    /** A reference as letters and digits, upper-case - the same key PayCredits uses (refKey). */
    private static function proofRefKey(string $s): string
    {
        self::proofLoadPayCredits();
        if (class_exists('PayCredits')) {
            return PayCredits::refKey($s);
        }
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $s));
    }

    /** A proof the system wrote itself (ICICI-…, GIME-…, INBANK-…, UPIAPI-…, BANK-…). */
    private static function proofIsSystemRef(string $s): bool
    {
        self::proofLoadPayCredits();
        return class_exists('PayCredits') ? PayCredits::isSystemRef($s) : preg_match('/^\s*(?:GIME|UPIAPI|INBANK|ICICI|BANK)-/i', $s) === 1;
    }

    private static function proofLoadPayCredits(): void
    {
        if (!class_exists('PayCredits') && is_file(__DIR__ . '/paycredits.php')) {
            require_once __DIR__ . '/paycredits.php';
        }
    }

    /** The part every spelling of one reference shares: its longest run of 6+ digits ("UTR 1234…" = "1234…"), else the whole key. */
    private static function proofRefCore(string $key): string
    {
        $core = $key;
        if (preg_match_all('/\d{6,}/', $key, $m) && $m[0] !== []) {
            $core = '';
            foreach ($m[0] as $run) {
                if (strlen($run) > strlen($core)) {
                    $core = $run;
                }
            }
        }
        return $core;
    }

    /** MySQL named-lock name for one reference ('' = too short to be a reference: no lock, no dedupe). */
    private static function proofLockName(string $utr): string
    {
        $key = self::proofRefKey($utr);
        return strlen($key) < 6 ? '' : 'utr_' . substr(self::proofRefCore($key), 0, 59);
    }

    /** Is $a the same reference as $b in any spelling PayCredits::refSame accepts, either way round ("UTR 1234…" / "1234…")? */
    private static function proofRefSameSpelling(string $a, string $b): bool
    {
        if (self::proofRefKey($a) === self::proofRefKey($b)) {
            return true;
        }
        if (self::proofIsSystemRef($a) || self::proofIsSystemRef($b) || !class_exists('PayCredits')) {
            return false;
        }
        return PayCredits::refSame($a, $b) || PayCredits::refSame($b, $a);
    }

    /**
     * The PNR of ANOTHER booking that already carries this reference - '' when none:
     *  - the same letters and digits (PayCredits::refKey) on a payment (any status) or part-payment share:
     *    always (what pay.php / api/payment.php already refuse, now for every caller and under the lock);
     *  - another spelling PayCredits::refSame accepts ("RRN 1234…" vs "1234…") only where that money is
     *    already COUNTED (payment verified / settled, share verified). Two PENDING claims in two spellings
     *    stay possible on purpose: fp1's "several bookings - a person chooses" rule (PayCredits) is built on it.
     * A system proof (ICICI-…) only ever matches the very same proof.
     */
    private static function proofRefOnOtherBooking(string $utr, int $bookingId): string
    {
        $key = self::proofRefKey($utr);
        if (strlen($key) < 6) {
            return '';
        }
        $sys  = self::proofIsSystemRef($utr);
        $norm = static fn(string $c): string => "UPPER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE($c, ''), ' ', ''), '-', ''), '.', ''), '/', ''), ':', ''))";
        foreach ([
            "SELECT p.utr_number AS u, p.status IN ('verified', 'settled') AS counted, b.pnr FROM payments p JOIN bookings b ON b.id = p.booking_id
              WHERE p.booking_id <> :b AND " . $norm('p.utr_number') . ' LIKE :lk ORDER BY p.id DESC LIMIT 50',
            "SELECT s.utr AS u, s.status = 'verified' AS counted, b.pnr FROM payment_shares s JOIN bookings b ON b.id = s.booking_id
              WHERE s.booking_id <> :b AND " . $norm('s.utr') . ' LIKE :lk ORDER BY s.id DESC LIMIT 50',
        ] as $sql) {
            try {
                $rows = Database::fetchAll($sql, ['b' => $bookingId, 'lk' => '%' . self::proofRefCore($key) . '%']);
            } catch (Throwable $e) {
                continue;                                        // no payment_shares table on this database
            }
            foreach ($rows as $r) {
                $u = (string) ($r['u'] ?? '');
                if (self::proofRefKey($u) === $key) {
                    return (string) $r['pnr'];
                }
                if (!$sys && (int) ($r['counted'] ?? 0) === 1 && self::proofRefSameSpelling($u, $utr)) {
                    return (string) $r['pnr'];
                }
            }
        }
        return '';
    }

    /**
     * Runs under the reference's lock, before anything is stored. Throws (nothing stored) when:
     *  - the booking's payment already holds the bank's own ICICI proof and a typed reference arrives (P2-1);
     *  - the reference is already on another booking (P2-4), unless the caller passes $data['dupOverride']
     *    (a reason, audited) - a person's deliberate choice, never the customer's.
     * Returns the typed reference the bank's ICICI proof is about to replace ('' = none).
     *
     * @param array<string, mixed> $booking
     * @param array<string, mixed> $data
     */
    private static function proofRules(array $booking, string $pnr, string $utrIn, array $data): string
    {
        $bid    = (int) $booking['id'];
        $cur    = Database::fetch('SELECT id, utr_number, method, status, match_hint, payer_name FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => $bid]);
        $curUtr = trim((string) ($cur['utr_number'] ?? ''));
        $inBank = str_starts_with($utrIn, 'ICICI-');
        $before = $cur !== null ? ['utr' => $curUtr, 'method' => (string) ($cur['method'] ?? ''), 'status' => (string) ($cur['status'] ?? '')] : null;

        $rowBank = $cur !== null && str_starts_with($curUtr, 'ICICI-')
            && !in_array((string) ($cur['status'] ?? ''), ['rejected', 'refunded'], true)
            /* the ICICI bridge writes its mark a moment AFTER the proof: until then its payer tag says whose row it is */
            && ($inBank || in_array((string) ($cur['match_hint'] ?? ''), ['icici_paid', 'icici_uat_test'], true)
                || str_starts_with((string) ($cur['payer_name'] ?? ''), 'ICICI '));
        /* A second, DIFFERENT ICICI proof is refused too: the bridge then holds that money and tells the office. */
        if ($rowBank && (!$inBank || self::proofRefKey($curUtr) !== self::proofRefKey($utrIn))) {
            Logger::audit('payment.proof_refused', 'booking', $pnr, $before, ['utr_tail' => substr($utrIn, -4)],
                ($inBank ? 'A second ICICI reference' : 'A typed reference') . ' was refused: an online bank payment (ICICI) is already recorded on this booking (nothing stored)');
            throw new RuntimeException('यो बुकिङको अनलाइन बैंक भुक्तानी पहिले नै प्राप्त भइसकेको छ — फेरि भुक्तानी नगर्नुहोस् · An online bank payment is already recorded for this booking - do not pay again.');
        }

        /* the booking sending the reference it ALREADY carries (a re-tap, return + webhook) adds no duplicate */
        $own   = $curUtr !== '' && self::proofRefKey($curUtr) === self::proofRefKey($utrIn);
        $other = $own ? '' : self::proofRefOnOtherBooking($utrIn, $bid);
        if ($other !== '') {
            $why = trim((string) ($data['dupOverride'] ?? ''));
            if (mb_strlen($why) < 3) {
                Logger::audit('payment.dup_utr_refused', 'booking', $pnr, null, ['utr_tail' => substr($utrIn, -4), 'also_on' => $other, 'via' => 'proof_core'],
                    'A payment reference already on another booking was refused (nothing stored)');
                try {
                    self::notifyAdmin('⚠️', 'Duplicate UTR refused · ' . $pnr,
                        'दोहोरो UTR: …' . substr($utrIn, -4) . ' पहिले नै ' . $other . ' मा छ — ' . $pnr . ' मा राखिएन। · Duplicate UTR: …' . substr($utrIn, -4)
                        . ' is already on ' . $other . ' - it was not stored on ' . $pnr . '. Check with the passenger.', $bid);
                } catch (Throwable $e) {
                    // the audit row is the record
                }
                throw new RuntimeException('यो UTR पहिले नै अर्को भुक्तानीमा प्रयोग भइसकेको छ — अफिसमा सम्पर्क गर्नुहोस् · This UTR has already been used for another payment. Please contact the office.');
            }
            Logger::audit('payment.dup_utr_override', 'booking', $pnr, ['also_on' => $other], ['utr' => $utrIn],
                'A payment reference already on ' . $other . ' was stored on purpose', mb_substr($why, 0, 255));
        }

        return ($inBank && $curUtr !== '' && $curUtr !== $utrIn && !str_starts_with($curUtr, 'ICICI-')) ? $curUtr : '';
    }

    /** P2-1: the typed reference the bank proof replaced stays on the row's note, and the office is told once. */
    private static function proofKeepReplaced(int $bookingId, string $pnr, int $paymentId, string $oldUtr, string $bankRef): void
    {
        try {
            Database::run(
                "UPDATE payments SET match_note = LEFT(CONCAT_WS(' · ', NULLIF(match_note, ''), :n), 255) WHERE id = :i",
                ['n' => 'customer also sent UTR ' . $oldUtr, 'i' => $paymentId]
            );
        } catch (Throwable $e) {
            Logger::warning('Proof: keeping the replaced UTR failed', ['pnr' => $pnr, 'err' => $e->getMessage()], 'payment');
        }
        try {
            $title = 'Double payment? · ' . $pnr;
            if (!Database::exists(
                "SELECT 1 FROM notifications WHERE audience = 'admin' AND booking_id = :b AND title = :t AND created_at > NOW() - INTERVAL 1 DAY",
                ['b' => $bookingId, 't' => Security::clean($title, 191)]
            )) {
                self::notifyAdmin('⚠️', $title,
                    'ग्राहकले UTR ' . $oldUtr . ' पनि पठाएका थिए — दोहोरो भुक्तानी भयो कि जाँच गर्नुहोस्। · customer also sent UTR ' . $oldUtr
                    . ', check for double payment (the bank proof ' . $bankRef . ' is now on the booking; if both were paid, refund one by hand).', $bookingId);
            }
        } catch (Throwable $e) {
            Logger::warning('Proof: double-payment alert failed', ['pnr' => $pnr, 'err' => $e->getMessage()], 'payment');
        }
    }

    /**
     * Store an uploaded screenshot against the latest payment.
     *
     * @param array<string, mixed> $file $_FILES entry
     */
    public static function attachScreenshot(string $pnr, array $file): array
    {
        $booking = self::findByPnr($pnr);
        if ($booking === null) {
            throw new RuntimeException('Booking not found.');
        }

        /* Refuse terminal bookings BEFORE anything touches the disk. This runs
           ahead of submitPaymentProof(), so without the check an upload for a
           dead PNR would already be written to uploads/ and recorded against
           the payment row before the request failed — orphan files plus a
           corrupted audit trail. 'rejected' is intentionally NOT terminal:
           re-submitting proof re-opens it (see submitPaymentProof). */
        if (in_array($booking['status'], ['cancelled', 'expired', 'completed'], true)) {
            throw new RuntimeException('This booking is no longer active. Please make a new booking.');
        }

        $check = Security::validateUpload($file);
        if (!$check['ok']) {
            throw new RuntimeException($check['error'] ?? 'Upload failed.');
        }

        $payment = Database::fetch('SELECT * FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => $booking['id']]);
        if ($payment === null) {
            throw new RuntimeException('No payment record for this booking.');
        }

        $subDir = UPLOAD_PATH . '/' . date('Y') . '/' . date('m');
        ensureDir($subDir);

        $filename = Security::safeFilename((string) $check['ext']);
        $absolute = $subDir . '/' . $filename;
        $relative = date('Y') . '/' . date('m') . '/' . $filename;

        if (!move_uploaded_file((string) $file['tmp_name'], $absolute)) {
            throw new RuntimeException('Could not save the uploaded file.');
        }

        /* 9 Oct 2026 (anti-fake): a 64-bit look-alike hash and the photo
           editor named inside the file (Photoshop, PicsArt ...), for the
           payment risk score. Best effort - fingerprint() never throws and
           the columns are written only once the migration has added them, so
           an upload can never fail because of this. */
        $shotRow = [
            'payment_id'    => $payment['id'],
            'booking_id'    => $booking['id'],
            'file_path'     => $relative,
            'original_name' => Security::clean($file['name'] ?? '', 191),
            'mime_type'     => (string) $check['mime'],
            'file_size'     => (int) $check['size'],
            'sha256'        => hash_file('sha256', $absolute) ?: null,
            'uploaded_ip'   => Security::clientIp(),
        ];
        try {
            require_once __DIR__ . '/paymentrisk.php';
            $fp = PaymentRisk::fingerprint($absolute, (string) $check['mime']);
            if ($fp['phash'] !== null && PaymentRisk::hasCol('payment_screenshots', 'phash')) {
                $shotRow['phash'] = $fp['phash'];
            }
            if ($fp['editTool'] !== null && PaymentRisk::hasCol('payment_screenshots', 'edit_tool')) {
                $shotRow['edit_tool'] = $fp['editTool'];
            }
        } catch (Throwable $e) {
            // the proof matters more than its fingerprint
        }
        Database::insert('payment_screenshots', $shotRow);

        Database::update('payments', ['mode' => 'both'], 'id = :id', ['id' => $payment['id']]);

        /* A screenshot is proof by itself: customers often upload it and never
           come back to type the UTR. Without this the upload path left the
           expiry clock running and the sweep still took their seats. */
        self::holdForAdminReview(
            (int) $booking['id'],
            (string) $booking['pnr'],
            'Payment screenshot uploaded - awaiting admin verification'
        );

        // Screenshot-only uploads are the common case and used to reach no
        // admin channel at all. Deduped against the UTR ping (same hourly
        // claim key) so a UTR+screenshot checkout alerts once.
        EventBus::emit('booking.payment_uploaded', ['booking' => $booking, 'kind' => 'screenshot']);

        return ['file' => $relative];
    }

    /**
     * Take a booking off the unpaid auto-expiry clock once the customer has
     * actually sent proof of payment.
     *
     * A pending booking carries expires_at = now + booking_expiry_minutes so
     * an abandoned checkout eventually hands its seats back (cron/expire.php).
     * That clock guards against customers who never pay -- but it kept running
     * after they DID pay. Someone who transferred the fare and submitted a UTR
     * at minute 10 was still expired by the sweep at minute 120 if no admin had
     * looked yet: seats released and resellable, money already sent, and
     * 'expired' is terminal so their re-submitted proof was refused as well.
     *
     * Once real proof exists the booking is waiting on US, not on the customer,
     * so it must sit in pending until an admin accepts or rejects it. Clearing
     * expires_at -- status deliberately stays 'pending' -- is what does that.
     *
     * Deliberately NOT called for an empty submit: without the proof test any
     * visitor could park a seat forever by posting a blank UTR.
     */
    private static function holdForAdminReview(int $bookingId, string $pnr, string $why): void
    {
        $affected = Database::query(
            "UPDATE bookings
                SET expires_at = NULL
              WHERE id = :id AND status = 'pending' AND expires_at IS NOT NULL",
            ['id' => $bookingId]
        )->rowCount();

        if ($affected > 0) {
            Logger::audit('booking.await_review', 'booking', $pnr, null, null, $why);
        }
    }

    /** True when this booking already carries a UTR or an uploaded screenshot. */
    private static function hasPaymentProof(int $bookingId): bool
    {
        $utr = (string) Database::scalar(
            "SELECT COALESCE(utr_number, '') FROM payments
              WHERE booking_id = :b ORDER BY id DESC LIMIT 1",
            ['b' => $bookingId],
            ''
        );

        if (trim($utr) !== '') {
            return true;
        }

        return Database::exists(
            'SELECT 1 FROM payment_screenshots WHERE booking_id = :b LIMIT 1',
            ['b' => $bookingId]
        );
    }

    /**
     * THE approval door for a payment proof (9 Oct 2026, anti-fake).
     *
     * Every place a person approves a payment - the verify queue (one row or
     * bulk), the booking page and the WhatsApp office assistant - comes here,
     * so the risk gate cannot be side-stepped by using another screen.
     * PaymentRisk::assertApprovable() decides what the reviewer still has to
     * do (tick the bank-statement box, write a reason, or wait for a second
     * person); only then does confirm() run. The risk the reviewer saw is
     * stored with the decision (payment_reviews + audit 'payment.review').
     *
     * Never rejects, cancels or refunds anything (owner rule): a refused gate
     * throws PaymentRiskGate and the booking stays exactly as it was.
     *
     * @param array<string,mixed> $admin {id, role}
     * @param array<string,mixed> $opts  note, reasonCode, bankChecked, amountSeen, via (queue|booking|bulk|whatsapp)
     * @return array{state:string, booking:array<string,mixed>, risk:array<string,mixed>, first:?array<string,mixed>}
     *         state = 'confirmed' | 'awaiting_second' (first of two approvals recorded, nothing else changed)
     */
    public static function approveReviewed(int $bookingId, array $admin, array $opts = []): array
    {
        require_once __DIR__ . '/paymentrisk.php';
        $gate = PaymentRisk::assertApprovable($bookingId, $admin, $opts);
        $note = Security::clean((string) ($opts['note'] ?? ''), 255);

        if ($gate['step'] === 'approve1') {
            PaymentRisk::recordReview($bookingId, 'approve1', $gate['risk'], $admin, $opts);
            self::notifyAdmin('👥', 'Second approval needed · ' . ($gate['risk']['pnr'] ?? ''),
                'HIGH-risk payment: first approval given. A super-admin, manager or accountant must approve it within 24 h.', $bookingId);
            return [
                'state'   => 'awaiting_second',
                'booking' => Database::fetch('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]) ?? [],
                'risk'    => $gate['risk'],
                'first'   => null,
            ];
        }

        $confirmNote = $note;
        if ($gate['first'] !== null) {
            $who = (string) (($gate['first']['full_name'] ?? '') ?: ($gate['first']['username'] ?? ('#' . $gate['first']['admin_id'])));
            $confirmNote = mb_substr('2nd approval (1st: ' . $who . ')' . ($note !== '' ? ' · ' . $note : ''), 0, 255);
        }
        $booking = self::confirm($bookingId, (int) ($admin['id'] ?? 0), $confirmNote);
        PaymentRisk::recordReview($bookingId, 'approve', $gate['risk'], $admin, $opts);

        return ['state' => 'confirmed', 'booking' => $booking, 'risk' => $gate['risk'], 'first' => $gate['first']];
    }

    /**
     * reject() with the risk snapshot kept (9 Oct 2026). Same arguments and
     * return as reject(); a person always presses this - nothing calls it
     * on its own. $opts: reasonCode, note, via.
     *
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public static function rejectReviewed(int $bookingId, int $adminId, string $reason, array $opts = []): array
    {
        require_once __DIR__ . '/paymentrisk.php';
        $risk = null;
        try {
            $risk = PaymentRisk::score($bookingId);
        } catch (Throwable $e) {
            $risk = null;
        }
        $booking = self::reject($bookingId, $adminId, $reason);
        $role = (string) Database::scalar('SELECT role FROM admins WHERE id = :i', ['i' => $adminId], '');
        PaymentRisk::recordReview($bookingId, 'reject', $risk ?? ['score' => 0, 'level' => 'low', 'codes' => '', 'pnr' => (string) ($booking['pnr'] ?? '')],
            ['id' => $adminId, 'role' => $role], ['note' => $opts['note'] ?? $reason, 'reasonCode' => $opts['reasonCode'] ?? '', 'via' => $opts['via'] ?? 'queue']);
        return $booking;
    }

    /**
     * Verify a payment and confirm the booking. Issues the ticket,
     * awards loyalty points and records referral commission.
     */
    public static function confirm(int $bookingId, int $adminId, string $note = ''): array
    {
        /* The closure returns {booking, changed} rather than the bare row:
           the post-commit emitter below must be able to tell a real
           pending→confirmed transition from the idempotent noop (double
           click / UI retry), or every re-click would WhatsApp the customer
           and agent again. */
        $result = Database::transaction(function () use ($bookingId, $adminId, $note): array {
            // Lock the row: a plain read takes the transaction's snapshot, so two
            // admins approving the same booking in the same instant would BOTH
            // see 'pending', both take the changed=true path and both emit
            // booking.approved (a duplicate customer/agent WhatsApp). FOR UPDATE
            // makes the loser block until the winner commits, then read
            // 'confirmed' and fall into the noop below — same guard markBoarded
            // already uses.
            $booking = Database::fetchForUpdate('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId])[0] ?? null;
            if ($booking === null) {
                throw new RuntimeException('Booking not found.');
            }
            $old = (string) $booking['status'];
            if ($old === 'confirmed') {
                /* Already in the target state — nothing changes, but record the
                   attempt so a re-submitted decision (double click, retry after
                   a UI freeze) still leaves a trace in the audit trail. */
                Logger::audit('booking.confirm.noop', 'booking', (string) $booking['pnr'],
                    ['status' => $old], ['status' => 'confirmed'], 'Already confirmed — no change applied');
                return ['booking' => $booking, 'changed' => false]; // idempotent
            }
            /* Only a pending or rejected booking may be approved. Never resurrect a
               cancelled booking here — cancellation carries its own refund/void state
               (refund_amount, cancelled_at, voided commission) this path does not
               reverse, so re-confirming it would pay the refund a second time (§4). */
            if (!in_array($old, ['pending', 'rejected'], true)) {
                throw new RuntimeException('Only a pending or rejected booking can be approved (this one is “' . $old . '”).');
            }

            /* Reversal safety (§4): if the seats were released (this booking was
               rejected/cancelled and is now being re-approved), re-claim them
               first. If a seat has been resold since, Seats::claim throws and
               the whole transition rolls back — no double-sell. */
            $hasSeats = Database::exists('SELECT 1 FROM booking_seats WHERE booking_id = :b', ['b' => $bookingId]);
            if (!$hasSeats) {
                self::reclaimSeatsFor($bookingId);
            }

            /* A COD booking owes cash on delivery. Approving it — or re-approving
               one a staffer mistakenly rejected — must leave its payment
               'cod_pending', NOT 'verified': marking uncollected cash as paid
               drops the fare off admin/payments.php's cash-owed queue, prints
               PAID on the ticket and (below) pays commission on money nobody
               has. settleCod() stays the single "cash in hand" verify step.
               Online payments are genuinely verified at this point. */
            $isCod = (int) ($booking['is_cod'] ?? 0) === 1;
            /* adv1: an advance booking verifies its open advance row only - never a row already settled */
            $advRow = false;
            $advAgain = 0;   // adv1 review: the advance row of a RE-approval (balance already open, is_cod = 1)
            if ((float) ($booking['advance_amount'] ?? 0) > 0) {
                require_once __DIR__ . '/advancepay.php';
                if (!$isCod) {
                    $advRow = true;
                } else {
                    /* reject / superadmin reset and approve again: the advance came in before - its row (the
                       sale's first row) goes back to verified, only the other rows wait for cash */
                    $advAgain = (int) (Database::fetch("SELECT MIN(id) AS id FROM payments WHERE booking_id = :b AND method <> 'cod'", ['b' => $bookingId])['id'] ?? 0);
                }
            }
            Database::update('payments', $isCod
                ? [
                    'status'      => 'cod_pending',
                    'verified_by' => null,
                    'verified_at' => null,
                    'admin_note'  => $note !== '' ? Security::clean($note, 255) : null,
                  ]
                : [
                    'status'      => 'verified',
                    'verified_by' => $adminId,
                    'verified_at' => date('Y-m-d H:i:s'),
                    'admin_note'  => $note !== '' ? Security::clean($note, 255) : null,
                  ], 'booking_id = :b' . ($advRow ? " AND status IN ('pending','rejected')" : '') . ($advAgain > 0 ? ' AND id <> ' . $advAgain : ''), ['b' => $bookingId]);
            if ($advAgain > 0) {
                Database::query("UPDATE payments SET verified_by = IF(status = 'verified', verified_by, :a), verified_at = IF(status = 'verified', verified_at, NOW()), reject_reason = IF(status = 'verified', reject_reason, NULL), status = 'verified' WHERE id = :id",
                    ['a' => $adminId, 'id' => $advAgain]);
            }

            Database::update('bookings', [
                'status'        => 'confirmed',
                'confirmed_at'  => date('Y-m-d H:i:s'),
                'expires_at'    => null,
                'cancel_reason' => null,   // clear any prior rejection reason
            ], 'id = :id', ['id' => $bookingId]);

            /* adv1: the advance is in - the rest of the fare becomes pay-at-boarding (one new cod_pending row,
               is_cod = 1), payable in cash at boarding or online before departure. includes/advancepay.php */
            if ($advRow || $advAgain > 0) {
                AdvancePay::openBalance($booking, $adminId);
            }

            // Issue the ticket now that payment is confirmed (idempotent — reuses
            // the existing ticket when re-approving a reversed booking).
            //
            // This MUST NOT be able to roll the confirmation back. It runs inside
            // this transaction, so an unguarded throw here — a ticket-number
            // collision on the UNIQUE key, a QR/signing hiccup, a transient DB
            // error — used to undo the entire approval: the payment stayed
            // unverified and the booking fell back to 'pending'. That is exactly
            // the "approved but shows FAIL / stuck on PENDING" report. The
            // confirmed booking is the valuable record; the ticket row is derived
            // and self-heals, because every read path (pdfPath/invoicePath) calls
            // issue() again on the next download.
            $hadTicket = Database::exists('SELECT 1 FROM tickets WHERE booking_id = :b', ['b' => $bookingId]);
            try { Ticket::issue($bookingId); }
            catch (Throwable $e) {
                Logger::error(
                    'Ticket::issue failed after confirm — booking stays CONFIRMED, ticket re-issues on first download',
                    ['booking' => $bookingId, 'pnr' => (string) ($booking['pnr'] ?? ''), 'e' => $e->getMessage()],
                    'ticket'
                );
            }
            if ($hadTicket) {
                /* Re-approval (rejected → confirmed, or a superadmin reset to
                   pending): issue() returned the OLD row — voided by reject(),
                   or still caching the pre-reversal render. Lift the void and
                   redraw from the live rows after this commit. Silent: nothing
                   the passenger holds is being corrected, and booking.approved
                   below delivers the ticket, so no second message. */
                TicketSync::afterBookingChange($bookingId, 'reconfirm', [], ['silent' => true, 'notify' => false, 'reason' => $note]);
            }

            self::reconcileRedeemedPoints($booking, true); // re-charge points a prior reject refunded (§4)

            // Money-in-hand rewards fire only when money is actually in hand.
            // For online payments that is now; for COD it is settleCod() (which
            // create() already defers them to). Accruing them here for a COD
            // booking would pay loyalty + referral + counter-agent commission
            // against cash that has not been collected.
            /* adv1 review: an advance is not the fare - points, referral and counter commission wait for the
               balance like any pay-at-boarding ticket (settleCod runs them) */
            /* adv1 review 2: an "advance" that already covers the (corrected / smaller) fare opens no balance - the
               money is all in now, so the rewards are due now (settleCod will never run for it) */
            $advFull = $advRow && AdvancePay::verified($bookingId) + 0.009 >= (float) (Database::scalar('SELECT total_amount FROM bookings WHERE id = :id', ['id' => $bookingId], 0));
            if (!$isCod && (!$advRow || $advFull)) {
                self::awardLoyalty($booking);      // idempotent — one award per booking
                self::recordCommission($booking);  // idempotent — one referral commission per booking

                // Counter-agent wallet: commission (and cash held) for the staff
                // member who sold it. Idempotent via UNIQUE(booking_id, entry_type),
                // so re-approving a reversed booking cannot pay twice.
                AgentWallet::accrue($booking);
            }

            self::notifyUser($booking, '✅', 'Booking confirmed', 'Your ticket for ' . $booking['pnr'] . ' is ready to download.');

            Logger::audit('booking.confirm', 'booking', (string) $booking['pnr'], ['status' => $old], ['status' => 'confirmed'], $note);

            return [
                'booking' => Database::fetch('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]) ?? [],
                'changed' => true,
            ];
        });

        /* Post-commit: the customer's ticket WhatsApp/email and the selling
           agent's commission ping. Used to run INSIDE the transaction above —
           an outbound Twilio call while holding row locks, and the provider
           fetches the ticket PDF over a separate HTTP request that cannot
           see uncommitted rows (the exact trap create() documents). */
        $booking = $result['booking'] ?? [];
        if (!empty($result['changed']) && $booking !== []) {
            EventBus::emit('booking.approved', ['booking' => $booking, 'via' => 'admin']);
        }

        return $booking;
    }

    /**
     * Settle a cash-on-delivery booking once the crew or counter has the
     * money in hand.
     *
     * COD is confirmed the moment it is submitted so the passenger's ticket
     * unlocks immediately, but the payment row deliberately stays
     * 'cod_pending' — the fare is still owed. Nothing moved it off that state,
     * so a COD sale could never be reconciled and the loyalty points, referral
     * commission and counter-agent wallet entry that create() defers ("those
     * fire on the verify path once real money is in hand") were never posted.
     * This is that verify path for cash.
     *
     * Idempotent: a payment already verified is returned untouched, so a
     * double-click at the counter cannot pay a commission twice.
     *
     * 17 Nov 2026 (S2, owner decision 2): $holder says who has the money —
     *   'office' (DEFAULT: the bus crew or the office took it; every office /
     *            chalani path) — an agent seller still earns the commission,
     *            but NO cash_due is put on them;
     *   'agent'  (the agent recorded their own cash on WhatsApp, or the office
     *            chose "एजेन्ट") — commission + cash_due, as before;
     *   'online' (UTR / UPI / eSewa into the company account) — no cash_due.
     * A row carrying the passenger's UTR claim (CodPayClaim) settles as
     * 'online' unless 'agent' is chosen explicitly. The holder is stamped on
     * the payment row (gateway_payload "cod_holder") and on the audit row.
     */
    public static function settleCod(int $bookingId, int $adminId, string $note = '', string $holder = 'office'): array
    {
        $holder = strtolower(trim($holder));
        if (!in_array($holder, ['office', 'agent', 'online'], true)) {
            $holder = 'office';
        }
        // {booking, changed} for the same reason as confirm(): the double-
        // click noop (payment already verified) must not re-message anyone.
        $result = Database::transaction(function () use ($bookingId, $adminId, $note, $holder): array {
            // Lock the row so two counter clicks cannot both pass the
            // "already verified" guard and both emit booking.cod_settled.
            $booking = Database::fetchForUpdate('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId])[0] ?? null;
            if ($booking === null) {
                throw new RuntimeException('Booking not found.');
            }
            if ((int) $booking['is_cod'] !== 1) {
                throw new RuntimeException('This is not a cash-on-delivery booking.');
            }
            if (in_array($booking['status'], ['cancelled', 'rejected'], true)) {
                throw new RuntimeException('This booking is no longer active, so no cash is due on it.');
            }

            $payment = Database::fetch(
                'SELECT * FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1',
                ['b' => $bookingId]
            );
            if ($payment === null) {
                throw new RuntimeException('No payment record for this booking.');
            }
            if ((string) $payment['status'] === 'verified') {
                return ['booking' => $booking, 'changed' => false]; // already settled
            }

            // S2: the passenger's online claim (a real UTR on the row) is company money.
            if ($holder === 'office' && preg_match('/[A-Za-z0-9]{6,}/', (string) ($payment['utr_number'] ?? '')) === 1) {
                $holder = 'online';
            }
            $payUpd = [
                'status'      => 'verified',
                'method'      => 'cod',
                'mode'        => 'offline',
                'verified_by' => $adminId,
                'verified_at' => date('Y-m-d H:i:s'),
                'admin_note'  => $note !== '' ? Security::clean($note, 255) : 'Cash collected',
            ];
            $gp = self::codHolderPayload((string) ($payment['gateway_payload'] ?? ''), $holder);
            if ($gp !== null) {
                $payUpd['gateway_payload'] = $gp;
            }
            /* app1226: a Nepal desk that collects the balance counts रू - stamped as at the sale (it was 0 NPR, India company) */
            if ($holder === 'office') {
                $payUpd += self::tenderStamp($adminId, (float) $payment['amount']);
            }
            Database::update('payments', $payUpd, 'id = :id', ['id' => $payment['id']]);

            /* The cached ticket PNG/PDF still carry the CASH-DUE pill and the
               codSettled WhatsApp promises the ticket "now shows PAID". One hook
               redraws it right after this commit — silently (collecting the fare
               is not a correction, so no CORRECTED · REV banner) and with no
               second message (booking.cod_settled below sends the receipt). It
               also gives the picture a new URL, so nothing cached is re-served. */
            TicketSync::afterBookingChange($bookingId, 'paid', [], ['silent' => true, 'notify' => false, 'reason' => $note]);

            // A COD booking is normally already confirmed; a counter sale that
            // was somehow left pending is confirmed here so the ticket issues.
            if ((string) $booking['status'] !== 'confirmed') {
                Database::update('bookings', [
                    'status'       => 'confirmed',
                    'confirmed_at' => date('Y-m-d H:i:s'),
                    'expires_at'   => null,
                ], 'id = :id', ['id' => $bookingId]);
                $booking['status'] = 'confirmed';
            }

            // Same rule as confirm(): cash is already in hand here, so a ticket
            // hiccup must never roll back the settlement and lose the payment.
            try { Ticket::issue($bookingId); }   // idempotent — reuses an issued ticket
            catch (Throwable $e) {
                Logger::error(
                    'Ticket::issue failed after COD settle — payment stays VERIFIED, ticket re-issues on first download',
                    ['booking' => $bookingId, 'pnr' => (string) ($booking['pnr'] ?? ''), 'e' => $e->getMessage()],
                    'ticket'
                );
            }
            self::awardLoyalty($booking);       // idempotent — one award per booking
            self::recordCommission($booking);   // idempotent — one referral commission
            // idempotent via UNIQUE(booking_id, entry_type); S2: cash_due only when the agent holds it
            AgentWallet::accrue($booking + ['_cod_holder' => $holder]);

            $holderWords = ['office' => 'office / bus crew holds the cash', 'agent' => 'agent holds the cash', 'online' => 'paid online to the company'][$holder];
            Logger::audit('booking.cod.settle', 'booking', (string) $booking['pnr'],
                ['payment' => $payment['status']], ['payment' => 'verified', 'holder' => $holder],
                'Cash collected ' . inr((float) ((float) ($booking['advance_amount'] ?? 0) > 0 ? ($payment['amount'] ?? $booking['total_amount']) : $booking['total_amount'])) . ' · ' . $holderWords . ($note !== '' ? ' · ' . $note : ''));

            return [
                'booking' => Database::fetch('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]) ?? [],
                'changed' => true,
            ];
        });

        // Post-commit: tell the customer their ticket now reads PAID and the
        // selling agent that the cash was settled against their wallet.
        $booking = $result['booking'] ?? [];
        if (!empty($result['changed']) && $booking !== []) {
            EventBus::emit('booking.cod_settled', ['booking' => $booking]);
        }

        return $booking;
    }

    /**
     * S2 (17 Nov 2026): the payment row's gateway_payload with "cod_holder"
     * added. Keys already there keep their place, so CodPayClaim's
     * {"pay_claim":{"method":…}} prefix (read by Ticket / CodPayClaim with a
     * LIKE / str_starts_with) is untouched. A payload that is not a JSON
     * object (a gateway's own text) is never rewritten — null.
     */
    private static function codHolderPayload(string $payload, string $holder): ?string
    {
        $payload = trim($payload);
        $j = [];
        if ($payload !== '') {
            if ($payload[0] !== '{') {
                return null;
            }
            $j = json_decode($payload, true);
            if (!is_array($j)) {
                return null;
            }
        }
        $j['cod_holder'] = $holder;
        $out = json_encode($j, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return is_string($out) ? $out : null;
    }

    /**
     * Reject a payment. Releases the seats so they sell again.
     */
    public static function reject(int $bookingId, int $adminId, string $reason): array
    {
        // {booking, changed} so the post-commit emitter skips the noop path.
        $result = Database::transaction(function () use ($bookingId, $adminId, $reason): array {
            // Lock the row so a double-reject cannot double-emit booking.rejected.
            $booking = Database::fetchForUpdate('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId])[0] ?? null;
            if ($booking === null) {
                throw new RuntimeException('Booking not found.');
            }
            $old = (string) $booking['status'];
            if ($old === 'rejected') {
                Logger::audit('booking.reject.noop', 'booking', (string) $booking['pnr'],
                    ['status' => $old], ['status' => 'rejected'], 'Already rejected — no change applied');
                return ['booking' => $booking, 'changed' => false]; // idempotent
            }
            if (!in_array($old, ['pending', 'confirmed'], true)) {
                throw new RuntimeException('Only a pending or confirmed booking can be rejected (this one is “' . $old . '”).');
            }

            Database::update('payments', [
                'status'        => 'rejected',
                'verified_by'   => $adminId,
                'verified_at'   => date('Y-m-d H:i:s'),
                'reject_reason' => Security::clean($reason, 255),
            ], 'booking_id = :b', ['b' => $bookingId]);

            Database::update('bookings', [
                'status'        => 'rejected',
                'cancel_reason' => Security::clean($reason, 255),
            ], 'id = :id', ['id' => $bookingId]);

            Seats::releaseBooking($bookingId);
            self::reconcileRedeemedPoints($booking, false); // refund redeemed points, reversibly (§4)
            AgentWallet::voidFor($booking, 'payment rejected'); // take the counter agent's commission back

            /* Void the referral-agent commissions row too (master-prompt §5).
               Symmetric with cancel() at line 1317. Without this, a rejected
               booking left a `commissions` row payable forever — permanent
               drift from bookings.status. Uses the same UPDATE-in-place the
               existing cancel path uses so the audit trail (added_at, status)
               stays consistent across the two engines. */
            Database::update(
                'commissions',
                ['status' => 'void'],
                'booking_id = :b AND status IN ("pending","confirmed")',
                ['b' => $bookingId]
            );

            self::notifyUser($booking, '❌', 'Payment not verified', 'Booking ' . $booking['pnr'] . ': ' . $reason);

            /* §4 safe slice — what reversing a CONFIRMED booking does
               automatically (above): releases the seats, re-locks the customer's
               ticket, refunds their redeemed loyalty points, reverses the
               counter agent's wallet commission (restored if re-approved), and
               voids the referral commission. The already-issued ticket PDF is
               still a document decision for a human, so flag that. */
            if ($old === 'confirmed') {
                self::notifyAdmin('↩️', 'Confirmed booking reversed · ' . $booking['pnr'],
                    'Seats released, ticket re-locked, redeemed points refunded, counter-agent commission reversed and referral commission voided automatically. '
                    . 'Still to check by hand: the issued ticket PDF.',
                    $bookingId);
            }

            // A rejected booking's ticket is voided (files gone, is_void = 1)
            // after this commit; confirm() lifts the void on a re-approval.
            TicketSync::afterBookingChange($bookingId, 'void', [], ['reason' => $reason]);

            Logger::audit('booking.reject', 'booking', (string) $booking['pnr'], ['status' => $old], ['status' => 'rejected'], $reason, $reason);

            return [
                'booking' => Database::fetch('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]) ?? [],
                'changed' => true,
            ];
        });

        // Post-commit: customer "re-submit your proof" message + agent copy.
        // (Was a Twilio call inside the open transaction before.)
        $booking = $result['booking'] ?? [];
        if (!empty($result['changed']) && $booking !== []) {
            EventBus::emit('booking.rejected', ['booking' => $booking, 'reason' => $reason]);
        }

        return $booking;
    }

    /**
     * Re-claim the seats for a booking whose seats were previously released
     * (e.g. a rejected booking now being re-approved). Throws if any seat has
     * since been resold, which rolls the caller's transaction back.
     */
    private static function reclaimSeatsFor(int $bookingId): void
    {
        $legs = Database::fetchAll('SELECT id, schedule_id FROM booking_legs WHERE booking_id = :b', ['b' => $bookingId]);
        foreach ($legs as $leg) {
            $rows  = Database::fetchAll(
                'SELECT seat_no, gender FROM booking_passengers WHERE booking_id = :b AND leg_id = :l',
                ['b' => $bookingId, 'l' => (int) $leg['id']]
            );
            $rows  = array_values(array_filter($rows, static fn($r) => (string) $r['seat_no'] !== ''));
            $seats = array_map(static fn($r) => (string) $r['seat_no'], $rows);
            if ($seats !== []) {
                $sid = (int) $leg['schedule_id'];

                /* Re-claiming is a SALE, so it goes through the same gate as
                   one. This used to call claim() directly, whose only guard is
                   booking_seats' UNIQUE(schedule_id, seat_no) — a LABEL-space
                   key that by construction cannot see a cross-mode clash, since
                   private cabin "L4" and sharing "L7" are different rows. A
                   rejected PRIVATE booking whose beds had meanwhile been resold
                   in sharing mode was therefore re-claimed cleanly, leaving two
                   live bookings on the same physical beds. Reachable from the
                   customer's own "resubmit payment proof" path and from admin
                   re-approval, i.e. by the passenger, not just by staff.
                   assertAvailable() also brings the FOR UPDATE serialisation,
                   the blocked-seat and staff-berth checks and the
                   exists-on-this-coach check, none of which claim() has. */
                $mode = (string) Database::scalar(
                    'SELECT booking_mode FROM bookings WHERE id = :b',
                    ['b' => $bookingId],
                    'sharing'
                );
                Seats::assertAvailable($sid, $seats, 'reclaim-' . $bookingId, false, $mode !== '' ? $mode : 'sharing');

                $coach = (string) Database::scalar(
                    'SELECT r.coach_type FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :s',
                    ['s' => $sid],
                    'sleeper'
                );
                /* 8 Oct 2026 (master prompt 2.0): gender is validated again at
                   payment confirmation. While these seats were released another
                   passenger may have taken the other berth of the cabin; a woman
                   must not be re-seated next to a man (or the reverse) just
                   because her payment was approved later. Same rule, same lock
                   row, as the original sale.
                   18 Nov 2026 (S1-cabin refix): the 17 Nov partner rule (a man on L4
                   beside a free women's L3) is NOT re-asked here - these are the
                   booking's OWN seats, legal when sold, and existing bookings are
                   not touched by that rule; the cabin gender lock above still is. */
                Seats::assertGenderAllowed($sid, $coach, $mode !== '' ? $mode : 'sharing', $seats,
                    array_map(static fn($r) => $r['gender'] ?? null, $rows), [], false);

                Seats::claim($sid, $seats, $bookingId, (int) $leg['id']);

                // Restore the shared-cabin gender locks now these passengers
                // occupy their cabins again (Part 2 · Feature A).
                $units = [];
                foreach ($seats as $seatNo) {
                    // $mode is this booking's own namespace (resolved above).
                    $units[Seats::unitKey($seatNo, $coach, $mode !== '' ? $mode : 'sharing')] = true;
                }
                foreach (array_keys($units) as $unitKey) {
                    Seats::recomputeUnitLock($sid, $unitKey, $coach);
                }
            }
        }
    }

    /* =================================================================
     *  Bulk cancel (4 Sep 2026)
     *
     *  Cancels many bookings in one action from the tickets register. Each
     *  PNR goes through the SAME cancel() path as a single cancel (own
     *  transaction, seat release, refund slab, commission void, WhatsApp),
     *  so a partial failure never leaves half a booking cancelled — the
     *  ones that failed are reported back by PNR and the rest stand.
     *
     *  Authorisation is per booking: Auth::mayCancelBooking() — an agent
     *  may only touch tickets they sold (sold_by_admin_id = self); a role
     *  holding bookings.cancel may touch any. A booking the actor may not
     *  cancel is skipped and reported, never cancelled.
     *
     *  One summary audit row (booking.bulk_cancel: who, how many, which
     *  PNRs, the reason) on top of the per-booking booking.cancel rows.
     * ================================================================= */

    public const BULK_CANCEL_MAX = 100;

    /**
     * @param array<int,int|string> $bookingIds bookings.id values (ints)
     * @return array{
     *   requested:int, cancelled:int, failed:int, skipped:int,
     *   results: array<int, array{id:int, pnr:string, ok:bool, error?:string, refund?:float}>
     * }
     */
    public static function bulkCancel(array $bookingIds, string $reason, int $actorAdminId): array
    {
        $ids = [];
        foreach ($bookingIds as $v) {
            $n = (int) $v;
            if ($n > 0) { $ids[$n] = $n; }
        }
        $ids = array_values($ids);
        if ($ids === []) {
            throw new RuntimeException('Select at least one ticket to cancel.');
        }
        if (count($ids) > self::BULK_CANCEL_MAX) {
            throw new RuntimeException('You can cancel at most ' . self::BULK_CANCEL_MAX . ' tickets in one go.');
        }
        $reason = Security::clean($reason, 255);
        if ($reason === '') {
            $reason = 'Cancelled by staff (bulk)';
        }

        $in   = implode(',', $ids);   // ints only — safe to inline
        $rows = Database::fetchAll(
            'SELECT id, pnr, status, sold_by_admin_id, total_amount FROM bookings WHERE id IN (' . $in . ')'
        );
        $byId = [];
        foreach ($rows as $r) { $byId[(int) $r['id']] = $r; }

        $results   = [];
        $cancelled = 0;
        $failed    = 0;
        $skipped   = 0;
        $donePnrs  = [];
        $skipPnrs  = [];

        foreach ($ids as $id) {
            $b = $byId[$id] ?? null;
            if ($b === null) {
                $results[] = ['id' => $id, 'pnr' => '', 'ok' => false, 'error' => 'Booking not found.'];
                $failed++;
                continue;
            }
            $pnr = (string) $b['pnr'];

            if (!Auth::mayCancelBooking($b)) {
                $results[] = ['id' => $id, 'pnr' => $pnr, 'ok' => false, 'error' => 'Not your ticket — only the seller or the office can cancel it.'];
                $skipped++;
                $skipPnrs[] = $pnr;
                continue;
            }
            if (!in_array((string) $b['status'], ['pending', 'confirmed'], true)) {
                $results[] = ['id' => $id, 'pnr' => $pnr, 'ok' => false, 'error' => 'Already ' . (string) $b['status'] . '.'];
                $skipped++;
                continue;
            }

            try {
                $res = self::cancel($pnr, $reason, false);
                $results[] = ['id' => $id, 'pnr' => $pnr, 'ok' => true, 'refund' => (float) ($res['refund']['amount'] ?? 0)];
                $cancelled++;
                $donePnrs[] = $pnr;
            } catch (Throwable $e) {
                $results[] = ['id' => $id, 'pnr' => $pnr, 'ok' => false, 'error' => $e->getMessage()];
                $failed++;
                Logger::warning('Bulk cancel: one PNR failed', ['pnr' => $pnr, 'err' => $e->getMessage(), 'by' => $actorAdminId]);
            }
        }

        Logger::audit(
            'booking.bulk_cancel',
            'booking',
            'bulk:' . count($ids),
            null,
            [
                'requested' => count($ids),
                'cancelled' => $cancelled,
                'failed'    => $failed,
                'skipped'   => $skipped,
                'pnrs'      => $donePnrs,
                'refused'   => $skipPnrs,
                'reason'    => $reason,
            ],
            'Bulk cancel by admin #' . $actorAdminId . ': ' . $cancelled . ' of ' . count($ids) . ' cancelled — ' . $reason
        );

        return [
            'requested' => count($ids),
            'cancelled' => $cancelled,
            'failed'    => $failed,
            'skipped'   => $skipped,
            'results'   => $results,
        ];
    }

    /**
     * Cancel a confirmed or pending booking and compute the refund.
     *
     * @param string $via '' for a normal cancel; 'undo' when a passenger undid a
     *                    QuickBot one-tap ticket inside its free window
     *                    (QuickTicket::customerUndo) — same release, same
     *                    commission void, but the office bell says "undone"
     *                    and the fan-out sends the short undo copy instead of
     *                    the "CANCELLED · refund ₹0" alerts (events.php).
     */
    public static function cancel(string $pnr, string $reason = '', bool $byCustomer = true, string $via = ''): array
    {
        $result = Database::transaction(function () use ($pnr, $reason, $byCustomer, $via): array {
            // Lock the row so two concurrent cancels cannot both pass the
            // already-cancelled guard and double-emit / double-void.
            $booking = Database::fetchForUpdate('SELECT * FROM bookings WHERE pnr = :p', ['p' => $pnr])[0] ?? null;
            if ($booking === null) {
                throw new RuntimeException('Booking not found.');
            }
            if (in_array($booking['status'], ['cancelled', 'rejected'], true)) {
                throw new RuntimeException('This booking is already cancelled.');
            }

            // Refund only applies to money actually COLLECTED. A COD booking is
            // 'confirmed' the moment it is placed (so the ticket unlocks), but
            // the cash is not in hand until settleCod() marks its payment
            // 'verified'. Gating the slab refund on a genuinely verified payment
            // — not merely on the confirmed status — stops a cancel from parking
            // a payable refund for money that never arrived (M2). Online
            // bookings set payment 'verified' at confirm(), so they are
            // unaffected; a COD booking whose cash was later collected
            // (settleCod → payment 'verified') still refunds correctly.
            $refund = ['amount' => 0.0, 'percent' => 0.0, 'reason' => 'No payment had been collected.'];

            $paymentCollected = Database::exists(
                "SELECT 1 FROM payments WHERE booking_id = :b AND status = 'verified'",
                ['b' => $booking['id']]
            );

            if ($booking['status'] === 'confirmed' && $paymentCollected) {
                $leg = Database::fetch(
                    'SELECT l.travel_date, COALESCE(s.dep_time_override, r.dep_time) AS dep_time
                       FROM booking_legs l JOIN schedules s ON s.id = l.schedule_id
                       JOIN routes r ON r.id = s.route_id
                      WHERE l.booking_id = :b AND l.leg_type = \'outbound\' LIMIT 1',
                    ['b' => $booking['id']]
                );

                $refund = Fare::refundFor(
                    (float) $booking['total_amount'],
                    (string) ($leg['travel_date'] ?? $booking['created_at']),
                    (string) ($leg['dep_time'] ?? '00:00:00')
                );
            }
            /* adv1 (owner 19 Dec): the advance is never refunded; only money paid above it follows the slab,
               and only up to what was really received. A suggestion for the refund desk, as always. */
            if ($booking['status'] === 'confirmed' && $paymentCollected && (float) ($booking['advance_amount'] ?? 0) > 0) {
                require_once __DIR__ . '/advancepay.php';
                $advBase = AdvancePay::refundBase($booking, AdvancePay::verified((int) $booking['id']));
                $refund  = $advBase > 0
                    ? Fare::refundFor($advBase, (string) ($leg['travel_date'] ?? $booking['created_at']), (string) ($leg['dep_time'] ?? '00:00:00'))
                    : ['amount' => 0.0, 'percent' => 0.0, 'reason' => 'Advance is non-refundable. / अग्रिम रकम फिर्ता हुँदैन।'];
            }

            /* 15 Oct 2026 (owner: refunds are settled by hand - a figure the
               refund desk shows must never silently vanish). A per-seat cancel
               (cancelSeat) PARKS its seat's refund in refund_amount; cancelling
               the rest used to OVERWRITE it with the slab of the remaining
               total, so the earlier seat's pending refund disappeared from
               admin/refunds.php - and a refund the owner had already PAID
               ('processed') flipped back to 'pending' with another amount.
               Now: a pending refund grows by this cancel's slab; a processed
               one stays processed and untouched, and the new remainder is
               written into the audit detail and the office bell for the owner
               to settle by hand. 'none' / 'denied' behave as before. Only the
               future changes - no stored row is rewritten. */
            $prevRefund = round((float) ($booking['refund_amount'] ?? 0), 2);
            $prevStatus = (string) ($booking['refund_status'] ?? 'none');
            $refundNote = '';
            if ($prevStatus === 'processed') {
                $newRefundAmount = $prevRefund;
                $newRefundStatus = 'processed';
                if ($refund['amount'] > 0) {
                    $refundNote = ' | earlier refund ' . inr($prevRefund) . ' already processed - remainder '
                        . inr($refund['amount']) . ' NOT added, settle by hand';
                }
            } elseif ($prevStatus === 'pending' && $prevRefund > 0) {
                $newRefundAmount = round($prevRefund + $refund['amount'], 2);
                $newRefundStatus = 'pending';
                $refundNote      = ' | added to the pending per-seat refund ' . inr($prevRefund) . ' = ' . inr($newRefundAmount);
            } else {
                $newRefundAmount = $refund['amount'];
                $newRefundStatus = $refund['amount'] > 0 ? 'pending' : 'none';
            }

            Database::update('bookings', [
                'status'        => 'cancelled',
                'cancel_reason' => Security::clean($reason, 255),
                'cancelled_at'  => date('Y-m-d H:i:s'),
                'refund_amount' => $newRefundAmount,
                'refund_status' => $newRefundStatus,
            ], 'id = :id', ['id' => $booking['id']]);

            /* 29 Oct 2026 audit: a pay-at-boarding ticket cancelled before the
               cash came in left its payment row 'cod_pending' for ever (61 on
               live, ₹2.37 lakh that read as money still to collect). Nothing
               was collected, so the open request is closed — 'rejected' is the
               ENUM's "not money" state. A cancelled booking is never revived
               (confirm() refuses it), so this cannot strand a live ticket.
               Verified payments are not touched: refunds stay manual. */
            Database::update('payments', [
                'status'        => 'rejected',
                'reject_reason' => 'Voided: ticket cancelled before the cash was collected',
            ], "booking_id = :b AND status = 'cod_pending'", ['b' => $booking['id']]);

            Seats::releaseBooking((int) $booking['id']);
            /* Cancel is terminal: return whatever redeemed points are still
               spent. The delta-based reconciler is used (not a flat refund)
               because a prior reject/re-approve cycle (§4) may already have
               refunded and re-charged these points — it posts only what is
               actually outstanding, so it can neither double-refund nor
               silently skip a refund that is still owed. */
            self::reconcileRedeemedPoints($booking, false);

            // Void any commission that was booked for this PNR — the
            // referral agent's row, and the counter agent's wallet entry.
            Database::update('commissions', ['status' => 'void'], 'booking_id = :b', ['b' => $booking['id']]);
            AgentWallet::voidFor($booking, $reason !== '' ? $reason : 'booking cancelled');

            $actor = $byCustomer ? 'customer' : 'admin';
            if ($via === 'undo' && $refund['amount'] <= 0) {
                self::notifyAdmin('↩️', 'Ticket undone · ' . $pnr, 'The passenger undid this QuickBot ticket inside the free window — seat released, nothing to refund.', (int) $booking['id']);
            } else {
                self::notifyAdmin('🚫', 'Booking cancelled · ' . $pnr, ucfirst($actor) . ' cancelled. Refund due: ' . inr($refund['amount']) . $refundNote, (int) $booking['id']);
            }

            // The ticket must stop looking live (R3f, G6): voided, rendered
            // PNG/PDF/invoice removed, audited — after this commit.
            TicketSync::afterBookingChange((int) $booking['id'], 'void', [], ['reason' => $reason, 'actor' => $actor]);

            // 15 Oct 2026: the trail keeps what the ticket WAS (status, amount,
            // refund) - it used to store null on both sides.
            Logger::audit('booking.cancel', 'booking', $pnr,
                ['status' => (string) $booking['status'], 'amount' => (float) $booking['total_amount'],
                 'refund_amount' => $prevRefund, 'refund_status' => $prevStatus],
                ['status' => 'cancelled', 'refund' => (float) $refund['amount'],
                 'refund_amount' => $newRefundAmount, 'refund_status' => $newRefundStatus],
                $reason . ' | refund ' . inr($refund['amount']) . $refundNote, $reason);

            return [
                'booking' => Database::fetch('SELECT * FROM bookings WHERE id = :id', ['id' => $booking['id']]),
                'refund'  => $refund,
            ];
        });

        // Post-commit: customer + admin WhatsApp with the refund figures and
        // the selling agent's "commission reversed" copy. (The customer
        // message used to be a Twilio call inside the transaction.)
        if (!empty($result['booking'])) {
            EventBus::emit('booking.cancelled', [
                'booking' => $result['booking'],
                'refund'  => $result['refund'] ?? [],
                'via'     => $via,
            ]);
        }

        /* P8-12e (16 Nov 2026): a cancel at or above helpdesk_cancel_escalate_inr
           (₹, 0 = off, the default) on which money is owed back opens one
           'refund' help-desk ticket for the office's refund follow-up — no
           customer message, refunds stay manual. The refund and $via go along:
           an unpaid / auto / undo / 0%-slab cancel owes nothing, opens nothing.
           After the commit and fenced: a help-desk failure never breaks a cancel. */
        if (!empty($result['booking'])) {
            try {
                if (Settings::getInt('helpdesk_cancel_escalate_inr', 0) > 0) {
                    require_once INCLUDE_PATH . '/helpdesk.php';
                    HelpDesk::cancelFollowUp((array) $result['booking'], (array) ($result['refund'] ?? []), $via);
                }
            } catch (Throwable $e) {
                Logger::warning('cancel follow-up skipped: ' . $e->getMessage(), ['pnr' => $pnr], 'helpdesk');
            }
        }

        return $result;
    }

    /**
     * One more line on an internal note column (bookings.admin_note is
     * VARCHAR(255)) - APPENDED, never replacing what is there (15 Oct 2026,
     * Quick Edit remarks; the per-seat cancel log shares the column). When
     * the column would overflow, the OLDEST lines are dropped first so the
     * newest remark always fits; a single line longer than the column is cut.
     */
    public static function appendNote(string $old, string $line, int $max = 255): string
    {
        $line = trim(str_replace(["\r", "\n"], ' ', $line));
        $note = trim(trim($old) . "\n" . $line);
        if (mb_strlen($note) <= $max) {
            return $note;
        }
        $lines = array_values(array_filter(explode("\n", $note), static fn(string $l): bool => trim($l) !== ''));
        while (count($lines) > 1 && mb_strlen(implode("\n", $lines)) > $max) {
            array_shift($lines);
        }
        return mb_substr(implode("\n", $lines), 0, $max);
    }

    /**
     * How many seats one booking may hold. THE definition.
     *
     * A desk (counter mode, seat-map walk-in, agent, QuickBot) may hold up to
     * counter_max_seats_per_booking — a party travelling under one name;
     * anonymous customers keep the public max_seats_per_booking.
     *
     * This existed four times on three different mode predicates, and the
     * fourth copy contradicted the others: admin/quick-ticket.php wrote
     * min(10, ...), a hard-coded ceiling that is not a setting, so with the
     * shipped default of 20 the desk rendered only chips 1-10 and a party of
     * twelve could not be sold from the screen built for exactly that.
     */
    public static function maxSeatsFor(bool $isStaff): int
    {
        return max(1, $isStaff
            ? Settings::getInt('counter_max_seats_per_booking', 20)
            : Settings::getInt('max_seats_per_booking', MAX_SEATS_BOOKING));
    }

    /**
     * Superadmin force-cancel: terminal, seats released, NO refund slab.
     *
     * This lived inline in admin/booking-view.php, where it had drifted from
     * cancel() in three ways that all cost the passenger or the office:
     *   · no fetchForUpdate row lock and no already-cancelled guard, so two
     *     clicks (or a click racing a customer cancel) both ran;
     *   · no reconcileRedeemedPoints(), so loyalty points redeemed at checkout
     *     stayed spent forever — the passenger paid points for a trip the
     *     office cancelled;
     *   · no EventBus::emit('booking.cancelled'), so nobody was told: no
     *     customer WhatsApp, no admin notification, no listener.
     * reconcileRedeemedPoints() is private, which is why the fix belongs here
     * rather than in the page — and it means force-cancel is now part of the
     * cancel engine instead of a second implementation of it.
     *
     * The deliberate difference from cancel() stays: refund_amount 0 and
     * refund_status 'none'. Force-cancel means "no refund policy applies —
     * handle any money by hand", which is why it is superadmin-only.
     *
     * @return array<string, mixed> the refreshed booking row
     */
    public static function forceCancel(int $bookingId, string $reason): array
    {
        $reason = Security::clean($reason, 255);
        if ($reason === '') {
            $reason = 'Force-cancelled by admin';
        }

        $booking = Database::transaction(static function () use ($bookingId, $reason): array {
            $booking = Database::fetchForUpdate('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId])[0] ?? null;
            if ($booking === null) {
                throw new RuntimeException('Booking not found.');
            }
            if (in_array($booking['status'], ['cancelled', 'rejected'], true)) {
                throw new RuntimeException('This booking is already cancelled.');
            }

            /* tix1 (24 Dec 2026): a seat refund already paid or waiting on this ticket is a record of real money -
               force-cancel adds no refund of its own, but it no longer wipes that one. */
            $keepRefund = in_array((string) ($booking['refund_status'] ?? 'none'), ['processed', 'pending'], true)
                && (float) ($booking['refund_amount'] ?? 0) > 0;
            Database::update('bookings', [
                'status'        => 'cancelled',
                'cancel_reason' => $reason,
                'cancelled_at'  => date('Y-m-d H:i:s'),
                'refund_amount' => $keepRefund ? (float) $booking['refund_amount'] : 0,
                'refund_status' => $keepRefund ? (string) $booking['refund_status'] : 'none',
                'updated_at'    => date('Y-m-d H:i:s'),
            ], 'id = :id', ['id' => $bookingId]);
            // As cancel(): nothing was collected on the open pay-on-the-bus row, so it is closed, not left "to collect".
            Database::update('payments', [
                'status'        => 'rejected',
                'reject_reason' => 'Voided: ticket cancelled before the cash was collected',
            ], "booking_id = :b AND status = 'cod_pending'", ['b' => $bookingId]);

            Seats::releaseBooking($bookingId);
            // Terminal, so any still-spent redeemed points come back. The
            // delta reconciler is used for the same reason cancel() uses it:
            // a prior reject/re-approve cycle may already have refunded and
            // re-charged them, and this posts only what is actually owed.
            self::reconcileRedeemedPoints($booking, false);

            Database::update('commissions', ['status' => 'void'], 'booking_id = :b', ['b' => $bookingId]);
            AgentWallet::voidFor($booking, $reason);

            self::notifyAdmin('🚫', 'Booking force-cancelled · ' . (string) $booking['pnr'],
                'Superadmin force-cancelled this booking. Seats released, commission voided, no refund computed.'
                . ($keepRefund ? ' An earlier refund of ' . inr((float) $booking['refund_amount']) . ' stays as recorded; any other money received is to be settled by hand (Refund desk).' : ''),
                $bookingId);

            TicketSync::afterBookingChange($bookingId, 'void', [], ['reason' => $reason, 'actor' => 'superadmin force-cancel']);

            Logger::audit('booking.force_cancel', 'booking', (string) $booking['pnr'],
                ['status' => (string) $booking['status']],
                ['status' => 'cancelled', 'reason' => $reason],
                'superadmin force-cancel', $reason);

            return (array) Database::fetch('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]);
        });

        // Post-commit, exactly as cancel() does it: the passenger is told their
        // trip is off, and the selling agent that the commission is reversed.
        if ($booking !== []) {
            EventBus::emit('booking.cancelled', [
                'booking' => $booking,
                'refund'  => ['amount' => 0.0, 'percent' => 0.0, 'reason' => 'Force-cancelled — no refund slab applied.'],
                'via'     => 'force',
            ]);
        }

        return $booking;
    }

    /* =================================================================
     *  Per-seat cancel  (Admin Panel Upgrade · Section C)
     *
     *  Cancels a SINGLE seat from a multi-seat booking, releasing it back
     *  into the pool and computing the proportional refund. If only one
     *  seat remains, delegates to the full cancel() path instead so the
     *  booking reaches a clean terminal state.
     * ================================================================= */

    /**
     * Cancel one seat within a multi-seat booking.
     *
     * @return array{booking: array, refund: array, cancelledSeat: string}
     * @throws RuntimeException on any rule violation (user-safe message)
     */
    public static function cancelSeat(int $bookingId, string $seatNo, int $adminId, string $reason = ''): array
    {
        $seatNo = strtoupper(trim($seatNo));

        /* ---- Pre-transaction validation --------------------------------- */
        $booking = Database::fetch('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]);
        if ($booking === null) {
            throw new RuntimeException('Booking not found.');
        }
        if (!in_array($booking['status'], ['confirmed', 'pending'], true)) {
            throw new RuntimeException('Seats can only be cancelled on a pending or confirmed booking (this one is "' . $booking['status'] . '").');
        }

        // Agent scoping: agents can only edit their own bookings.
        $scope = Auth::bookingScopeAdminId();
        if (($scope !== null && (int) ($booking['sold_by_admin_id'] ?? 0) !== $scope) || !CounterDesk::bookingVisible((int) $booking['id'])) {
            throw new RuntimeException('You can only cancel seats on bookings you sold.');
        }

        // Count live seats on this booking.
        $liveSeats = Database::fetchAll(
            'SELECT seat_no FROM booking_seats WHERE booking_id = :b AND released_at IS NULL',
            ['b' => $bookingId]
        );
        $liveSeatNos = array_map('strval', pluck($liveSeats, 'seat_no'));
        $seatCount   = count($liveSeatNos);

        if (!in_array($seatNo, $liveSeatNos, true)) {
            throw new RuntimeException('Seat ' . $seatNo . ' is not part of this booking.');
        }

        // If this is the LAST seat, delegate to the full cancel path.
        if ($seatCount <= 1) {
            $res = self::cancel((string) $booking['pnr'], $reason ?: 'Last seat cancelled', false);
            $res['cancelledSeat'] = $seatNo;
            return $res;
        }

        /* ---- Compute the per-seat share of fare and refund --------------- */
        /* 16 Nov 2026 (P8-3f / P4-4d): the desk's extras (luggage / lap infants) belong to
           the whole ticket, not to a seat - they stay on it and are never shared into a
           seat's refund. extrasTotal() is 0 for every booking without them. */
        $perSeatFare = round(max(0.0, (float) $booking['total_amount'] - self::extrasTotal($booking)) / $seatCount, 2);
        $newTotal    = round((float) $booking['total_amount'] - $perSeatFare, 2);

        // Refund only when a real payment is verified.
        $refund = ['amount' => 0.0, 'percent' => 0.0, 'reason' => 'No payment had been collected.'];

        $paymentCollected = Database::exists(
            "SELECT 1 FROM payments WHERE booking_id = :b AND status = 'verified'",
            ['b' => $bookingId]
        );

        if ((string) $booking['status'] === 'confirmed' && $paymentCollected) {
            $leg = Database::fetch(
                "SELECT l.travel_date, COALESCE(s.dep_time_override, r.dep_time) AS dep_time
                   FROM booking_legs l JOIN schedules s ON s.id = l.schedule_id
                   JOIN routes r ON r.id = s.route_id
                  WHERE l.booking_id = :b AND l.leg_type = 'outbound' LIMIT 1",
                ['b' => $bookingId]
            );
            /* adv1 review: on an advance booking only money above the advance can come back (owner: the
               advance is never refunded), shared over the seats; 0 = nothing to refund */
            $seatBase = $perSeatFare;
            if ((float) ($booking['advance_amount'] ?? 0) > 0) {
                require_once __DIR__ . '/advancepay.php';
                $seatBase = min($perSeatFare, round(AdvancePay::refundBase($booking, AdvancePay::verified($bookingId)) / max(1, $seatCount), 2));
            }
            $fullRefund = ($seatBase > 0 || (float) ($booking['advance_amount'] ?? 0) <= 0) ? Fare::refundFor(
                $seatBase,
                (string) ($leg['travel_date'] ?? $booking['created_at']),
                (string) ($leg['dep_time'] ?? '00:00:00')
            ) : ['amount' => 0.0, 'percent' => 0.0, 'reason' => 'Advance is non-refundable. / अग्रिम रकम फिर्ता हुँदैन।'];
            $refund = $fullRefund;
        }

        /* ---- Transaction: release seat, adjust totals, void commission -- */
        $result = Database::transaction(function () use (
            $bookingId, $seatNo, $booking, $newTotal, $perSeatFare, $refund, $adminId, $reason, $seatCount, $liveSeatNos
        ): array {
            // Lock the booking row.
            $locked = Database::fetchForUpdate('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId])[0] ?? null;
            if ($locked === null) { throw new RuntimeException('Booking not found.'); }
            /* tix1 (24 Dec 2026): the fare share and the refund above were worked out before this lock. If another
               desk changed the ticket in between, they are old numbers - stop, the page reloads with the new ones. */
            if ((string) $locked['status'] !== (string) $booking['status']
                || abs((float) $locked['total_amount'] - (float) $booking['total_amount']) > 0.004
                || (int) Database::scalar('SELECT COUNT(*) FROM booking_seats WHERE booking_id = :b AND released_at IS NULL', ['b' => $bookingId], 0) !== $seatCount) {
                throw new RuntimeException('यो टिकट भर्खरै अर्को ठाउँबाट बदलियो — पेज फेरि खोलेर गर्नुहोस् · This ticket was just changed elsewhere. Reload and try again.');
            }

            // 15 Oct 2026: who sat here, read BEFORE the row goes - the audit
            // below keeps the cancelled passenger's identity (it was lost).
            $gonePax = Database::fetch(
                'SELECT full_name, gender, age FROM booking_passengers WHERE booking_id = :b AND seat_no = :s LIMIT 1',
                ['b' => $bookingId, 's' => $seatNo]
            ) ?? [];

            // 1) Release the single seat.
            Seats::releaseSingleSeat($bookingId, $seatNo);

            // 2) Remove the passenger for this seat.
            Database::delete(
                'booking_passengers',
                'booking_id = :b AND seat_no = :s',
                ['b' => $bookingId, 's' => $seatNo]
            );

            // 3) Update booking totals.
            /* tix1 (24 Dec 2026): cancel()'s rule. A refund the owner has already PAID stays 'processed' with its own
               amount; the new seat's part is told to the office and settled by hand. It used to turn the paid one back
               to 'pending' with both added together. */
            $existingRefund = round((float) ($locked['refund_amount'] ?? 0), 2);
            $existingStatus = (string) ($locked['refund_status'] ?? 'none');
            $refundPaid     = $existingStatus === 'processed';
            if ($refundPaid) {
                $newRefundTotal  = $existingRefund;
                $newRefundStatus = 'processed';
            } elseif ($existingStatus === 'pending') {
                $newRefundTotal  = round($existingRefund + $refund['amount'], 2);
                $newRefundStatus = $newRefundTotal > 0 ? 'pending' : 'none';
            } else {
                $newRefundTotal  = $refund['amount'] > 0 ? (float) $refund['amount'] : $existingRefund;
                $newRefundStatus = $refund['amount'] > 0 ? 'pending' : $existingStatus;
            }
            if ($refundPaid && $refund['amount'] > 0) {
                self::notifyAdmin('💵', 'Seat refund to settle by hand · ' . (string) $locked['pnr'],
                    'Seat ' . $seatNo . ' cancelled. ' . inr($existingRefund) . ' was already refunded on this ticket; the new part is '
                    . inr((float) $refund['amount']) . '. पहिलेको फिर्ता दिइसकिएको छ — नयाँ सिटको हातले मिलाउनुहोस्।', $bookingId);
            }

            Database::update('bookings', self::fxFollow($locked, (float) $newTotal) + [
                'total_amount'  => $newTotal,
                'refund_amount' => $newRefundTotal,
                'refund_status' => $newRefundStatus,
                'updated_at'    => date('Y-m-d H:i:s'),
                // appendNote keeps the newest lines inside the 255-character
                // column (strict mode refused the whole cancel once it filled).
                'admin_note'    => self::appendNote((string) ($locked['admin_note'] ?? ''), 'Seat ' . $seatNo . ' cancelled' . ($reason !== '' ? ': ' . $reason : '')
                    . ($refundPaid && $refund['amount'] > 0 ? ' - ' . inr((float) $refund['amount']) . ' हातले मिलाउन बाँकी' : '') . ' [' . date('j M H:i') . ']'),
            ], 'id = :id', ['id' => $bookingId]);

            /* adv1 review: the open balance follows the new fare (total - money in). tix1 (24 Dec 2026): on EVERY
               pay-on-the-bus ticket, not only one with an advance - the crew's scan reads this row, so after one of
               two seats was cancelled it still said "collect" the fare of both. A row with an online claim (UTR) on
               it keeps the amount the passenger says was paid; the office checks that one. */
            $isAdvance = (float) ($locked['advance_amount'] ?? 0) > 0;
            $balRow    = Database::fetch("SELECT id, amount, utr_number FROM payments WHERE booking_id = :b AND status = 'cod_pending' ORDER BY id DESC LIMIT 1", ['b' => $bookingId]);
            if ($balRow !== null && ($isAdvance || trim((string) ($balRow['utr_number'] ?? '')) === '')) {
                require_once __DIR__ . '/advancepay.php';
                $newBal = max(0.0, round((float) $newTotal - AdvancePay::verified($bookingId), 2));
                Database::update('payments', ['amount' => $newBal], 'id = :id', ['id' => (int) $balRow['id']]);
                Logger::audit($isAdvance ? 'booking.advance_balance' : 'booking.balance', 'booking', (string) $locked['pnr'],
                    ['balance' => (float) $balRow['amount']], ['balance' => $newBal], 'Seat ' . $seatNo . ' cancelled');
            }

            // 4) Update the outbound leg's seat_count.
            Database::query(
                "UPDATE booking_legs SET seat_count = seat_count - 1
                  WHERE booking_id = :b AND leg_type = 'outbound' AND seat_count > 1",
                ['b' => $bookingId]
            );

            // 5) Void the per-seat share of agent commission.
            //    The commission was accrued as a lump sum; insert a proportional
            //    void entry so the agent's dashboard stays accurate.
            $soldBy = (int) ($locked['sold_by_admin_id'] ?? 0);
            /* 3 Oct 2026: reverse a share of the commission that was actually
               CREDITED — not today's rate, and nothing at all when none was
               credited (a pending or unsettled cash-on-delivery ticket used to
               get a negative row of its own). The void never exceeds it. */
            $credited = $soldBy > 0 && AgentWallet::enabled()
                ? Database::fetch("SELECT agent_admin_id, amount FROM agent_ledger WHERE booking_id = :b AND entry_type = 'commission' LIMIT 1", ['b' => $bookingId])
                : null;
            if ($credited !== null && (float) $credited['amount'] > 0) {
                $alreadyVoid = (float) Database::scalar("SELECT COALESCE(SUM(amount), 0) FROM agent_ledger WHERE booking_id = :b AND entry_type = 'commission_void'", ['b' => $bookingId], 0);
                $remaining   = round((float) $credited['amount'] + $alreadyVoid, 2);
                // what is still credited, shared over the seats still on the ticket
                $perSeatCommission = round($remaining / max(1, $seatCount), 2);
                $soldBy = (int) $credited['agent_admin_id'];
                if ($perSeatCommission > 0) {
                    try {
                        /* UNIQUE(booking_id, entry_type) allows ONE void row per
                           booking, so the second seat cancelled on a family
                           ticket used to throw a duplicate-key error that was
                           only logged — the agent kept that seat's commission.
                           A second void now tops up the first. */
                        $existingVoid = Database::fetch(
                            "SELECT id, amount, note FROM agent_ledger WHERE booking_id = :b AND entry_type = 'commission_void' LIMIT 1",
                            ['b' => $bookingId]
                        );
                        if ($existingVoid !== null) {
                            Database::update('agent_ledger', [
                                'amount' => round((float) $existingVoid['amount'] - $perSeatCommission, 2),
                                'note'   => (string) $existingVoid['note'] . '; seat ' . $seatNo . ' voided',
                            ], 'id = :id', ['id' => (int) $existingVoid['id']]);
                        } else {
                            Database::insert('agent_ledger', [
                                'agent_admin_id' => $soldBy,
                                'booking_id'     => $bookingId,
                                'account'        => 'commission',
                                'entry_type'     => 'commission_void',
                                'amount'         => -$perSeatCommission,
                                'note'           => 'Per-seat cancel: seat ' . $seatNo . ' voided',
                                'ref'            => $locked['pnr'] ?? '',
                                'created_by'     => $adminId,
                            ]);
                        }
                    } catch (Throwable $e) {
                        Logger::error('Per-seat commission void failed', ['e' => $e->getMessage()]);
                    }
                }
            }

            // 6) Ticket: the seat list changed, so the QR, the PNG and the
            //    passenger's copy must follow — one hook, run after this commit,
            //    with the refund slab in the notice (R3e).
            $tsMode  = (string) ($locked['booking_mode'] ?? 'sharing') ?: 'sharing';
            $tsSid   = (int) Database::scalar("SELECT schedule_id FROM booking_legs WHERE booking_id = :b AND leg_type = 'outbound' ORDER BY id LIMIT 1", ['b' => $bookingId], 0);
            $tsCoach = $tsSid > 0 ? Seats::coachForSchedule($tsSid) : 'sleeper';
            $tsLbl   = static fn(string $s): string => Seats::displayLabel($s, $tsCoach, $tsMode);
            TicketSync::afterBookingChange($bookingId, 'seat_cancelled', [
                'seat'   => $tsLbl($seatNo),
                'seats'  => array_map($tsLbl, array_values(array_diff($liveSeatNos, [$seatNo]))),
                'refund' => inr((float) $refund['amount']),
            ], ['reason' => $reason]);

            Logger::audit('booking.cancel_seat', 'booking', (string) $locked['pnr'],
                ['seat' => $seatNo, 'seats_before' => $seatCount, 'total_before' => (float) $locked['total_amount'],
                 'passenger' => $gonePax['full_name'] ?? null, 'gender' => $gonePax['gender'] ?? null, 'age' => $gonePax['age'] ?? null],
                ['seats_after' => $seatCount - 1, 'total_after' => $newTotal, 'refund' => $refund['amount']],
                'Per-seat cancel by admin #' . $adminId . ($reason !== '' ? ' · ' . $reason : ''), $reason);

            return [
                'booking'       => Database::fetch('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]) ?? [],
                'refund'        => $refund,
                'cancelledSeat' => $seatNo,
            ];
        });

        // Ticket QR / PNG / audit / notice ran in the afterCommit flush above.
        return $result;
    }

    /**
     * Mark a confirmed ticket as boarded at the gate, and refuse a second
     * boarding on the same ticket.
     *
     * Before this, scan.php only displayed a booking's status and never wrote
     * anything, so it flashed green "VALID" on every rescan — one paid QR
     * screenshot could board unlimited passengers (H2). This is the single
     * write path: it takes the ticket row FOR UPDATE so two gate scans of the
     * same PNR at once serialise, records every scan attempt in scan_count, and
     * stamps boarded_at on the passengers only on the FIRST successful board.
     *
     * tkt (22 Dec 2026): the driver app has no admin id ($adminId null); $by then names the crew in the audit.
     *
     * @return array{state:string, scannedAt:?string, scannedBy:?int, scanCount:int, pnr:string}
     *         state is 'boarded' (first time) | 'already' (re-scan)
     * @throws RuntimeException (user-safe) when the booking cannot board at all
     */
    public static function markBoarded(string $pnr, ?int $adminId, string $by = ''): array
    {
        return self::markBoardedRow($pnr, $adminId, $by);
    }

    /**
     * pro1 (24 Dec 2026): a wrong tap at the door. The booking is "not boarded" again and its ticket can be scanned again.
     * No money, seat or payment row changes; the audit log keeps both acts. Who may call it is the caller's decision
     * (the crew: own phone, 10 minutes - CrewBoard; the office: a reason - admin/booking-view.php).
     */
    public static function undoBoard(string $pnr, string $by, string $reason = ''): void
    {
        Database::transaction(static function () use ($pnr, $by, $reason): void {
            $b = self::findByPnr($pnr);
            if ($b === null) {
                throw new RuntimeException('Booking not found.');
            }
            $t = Database::fetchForUpdate('SELECT id, scanned_at, scan_count FROM tickets WHERE booking_id = :b ORDER BY id DESC LIMIT 1',
                ['b' => (int) $b['id']])[0] ?? null;
            if ($t === null || ($t['scanned_at'] === null && (int) $t['scan_count'] === 0)) {
                throw new RuntimeException('यो टिकट चढेको छैन · This ticket has not boarded.');
            }
            Database::update('tickets', ['scan_count' => 0, 'scanned_at' => null, 'scanned_by' => null], 'id = :id', ['id' => (int) $t['id']]);
            Database::update('booking_passengers', ['boarded_at' => null], 'booking_id = :b', ['b' => (int) $b['id']]);
            Logger::audit('ticket.board_undo', 'booking', $pnr, ['boarded_at' => (string) $t['scanned_at']], ['boarded' => 0],
                'Boarding taken back by ' . $by . ($reason !== '' ? ' — ' . $reason : ''));
        });
    }

    /** @return array<string,mixed> */
    private static function markBoardedRow(string $pnr, ?int $adminId, string $by): array
    {
        $result = Database::transaction(function () use ($pnr, $adminId, $by): array {
            $booking = self::findByPnr($pnr);
            if ($booking === null) {
                throw new RuntimeException('Booking not found.');
            }
            if ((string) $booking['status'] !== 'confirmed') {
                throw new RuntimeException('Only a confirmed ticket can board (this one is “' . $booking['status'] . '”).');
            }

            $rows   = Database::fetchForUpdate(
                'SELECT id, scanned_at, scanned_by, scan_count, is_void
                   FROM tickets WHERE booking_id = :b ORDER BY id DESC LIMIT 1',
                ['b' => (int) $booking['id']]
            );
            $ticket = $rows[0] ?? null;
            if ($ticket === null) {
                throw new RuntimeException('No ticket has been issued for this booking yet.');
            }
            if ((int) $ticket['is_void'] === 1) {
                throw new RuntimeException('This ticket has been voided and cannot board.');
            }

            $already   = $ticket['scanned_at'] !== null || (int) $ticket['scan_count'] > 0;
            $scanCount = (int) $ticket['scan_count'] + 1;

            // Always record the scan attempt; stamp the boarding identity only
            // on the first pass so a re-scan cannot overwrite who really boarded.
            Database::update('tickets', [
                'scan_count' => $scanCount,
                'scanned_at' => $already ? $ticket['scanned_at'] : date('Y-m-d H:i:s'),
                'scanned_by' => $already ? $ticket['scanned_by'] : $adminId,
            ], 'id = :id', ['id' => (int) $ticket['id']]);

            if ($already) {
                Logger::audit('ticket.rescan', 'booking', $pnr, null,
                    ['scan_count' => $scanCount],
                    'Re-scan attempt — already boarded at ' . (string) $ticket['scanned_at']);

                return [
                    'state'     => 'already',
                    'scannedAt' => (string) $ticket['scanned_at'],
                    'scannedBy' => $ticket['scanned_by'] !== null ? (int) $ticket['scanned_by'] : null,
                    'scanCount' => $scanCount,
                    'pnr'       => $pnr,
                ];
            }

            Database::update('booking_passengers',
                ['boarded_at' => date('Y-m-d H:i:s')],
                'booking_id = :b', ['b' => (int) $booking['id']]);

            Logger::audit('ticket.board', 'booking', $pnr, null, ['boarded' => 1],
                $by !== '' ? 'Boarded by ' . $by : 'Boarded at the gate by admin #' . $adminId);

            return [
                'state'     => 'boarded',
                'scannedAt' => date('Y-m-d H:i:s'),
                'scannedBy' => $adminId,
                'scanCount' => $scanCount,
                'pnr'       => $pnr,
            ];
        });

        // Post-commit journal entry — first boarding only, never the
        // 'already' re-scan branch. No outbound message; the automation_log
        // row is the point (live tracking / audits read it).
        if (($result['state'] ?? '') === 'boarded') {
            $boarded = self::findByPnr($pnr);
            if ($boarded !== null) {
                EventBus::emit('booking.boarded', ['booking' => $boarded]);
            }
        }

        return $result;
    }


    /* =================================================================
     *  Lookups
     * ================================================================= */

    /**
     * @return array<string, mixed>|null
     */
    public static function findByPnr(string $pnr): ?array
    {
        return Database::fetch('SELECT * FROM bookings WHERE pnr = :p LIMIT 1', ['p' => strtoupper(trim($pnr))]);
    }

    /**
     * Full booking detail for the ticket / status view.
     *
     * @return array<string, mixed>|null
     */
    public static function detail(string $pnr): ?array
    {
        $booking = self::findByPnr($pnr);
        if ($booking === null) {
            return null;
        }

        /* Selling agent — the interconnected "who sold this" record. Name +
           number let the desk (and the ticket) show the exact person behind a
           counter/agent sale, keyed on bookings.sold_by_admin_id, the same id
           the agent dashboard and commission ledger are scoped by. Null for a
           customer's own online booking. */
        $booking['agent'] = null;
        $soldById = (int) ($booking['sold_by_admin_id'] ?? 0);
        if ($soldById > 0) {
            $booking['agent'] = Database::fetch(
                'SELECT full_name, phone, username, role FROM admins WHERE id = :id',
                ['id' => $soldById]
            );
        }

        $booking['legs'] = Database::fetchAll(
            'SELECT l.*, r.from_city, r.to_city, r.route_code,
                    COALESCE(s.dep_time_override, r.dep_time) AS dep_time, r.dep_time AS route_dep_time,
                    r.arr_time, r.duration_text, r.crew_name, r.crew_phone,
                    s.slot AS schedule_slot, s.route_id AS schedule_route_id,
                    -- carried so the customer payload can say whether the journey
                    -- actually finished; the join is already here, so it is free.
                    s.status AS schedule_status,
                    -- the office delay (Admin -> Trips), for the app ticket (8 Oct 2026)
                    s.delay_minutes, s.delay_note,
                    b.bus_name, b.bus_number
               FROM booking_legs l
               JOIN schedules s ON s.id = l.schedule_id
               JOIN routes r ON r.id = s.route_id
               LEFT JOIN buses b ON b.id = COALESCE(s.bus_id, r.bus_id)
              WHERE l.booking_id = :b ORDER BY l.leg_type DESC',
            ['b' => $booking['id']]
        );

        // Seats per leg, matched by schedule. The flat booking-wide list
        // below stays for its existing callers, but a round trip needs to
        // know WHICH seats belong to WHICH direction — recovering such a
        // ticket from a new device otherwise shows outbound seats only.
        foreach ($booking['legs'] as &$leg) {
            $leg['bus_number'] = Fleet::publicNumber((string) ($leg['bus_number'] ?? ''));
            $leg['seats'] = array_map('strval', pluck(Database::fetchAll(
                'SELECT seat_no FROM booking_seats
                  WHERE booking_id = :b AND schedule_id = :s ORDER BY seat_no',
                ['b' => $booking['id'], 's' => (int) $leg['schedule_id']]
            ), 'seat_no'));
        }
        unset($leg);
        $booking['passengers'] = Database::fetchAll(
            'SELECT * FROM booking_passengers WHERE booking_id = :b ORDER BY id',
            ['b' => $booking['id']]
        );
        $booking['payment'] = Database::fetch(
            'SELECT method, mode, amount, utr_number, status FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1',
            ['b' => $booking['id']]
        );
        $booking['seats'] = array_map('strval', pluck(
            Database::fetchAll('SELECT seat_no FROM booking_seats WHERE booking_id = :b ORDER BY seat_no', ['b' => $booking['id']]),
            'seat_no'
        ));
        $booking['ticket_number'] = (string) Database::scalar(
            'SELECT ticket_number FROM tickets WHERE booking_id = :b ORDER BY id DESC LIMIT 1',
            ['b' => $booking['id']],
            ''
        );

        // Scan / boarding state, so the gate screen can show "already boarded"
        // instead of a green VALID on a re-scan (H2). scanned_by is resolved to
        // a staff name for the crew to see who boarded them.
        $booking['ticket'] = Database::fetch(
            'SELECT t.ticket_number, t.scanned_at, t.scanned_by, t.scan_count, t.is_void,
                    a.full_name AS scanned_by_name
               FROM tickets t
               LEFT JOIN admins a ON a.id = t.scanned_by
              WHERE t.booking_id = :b ORDER BY t.id DESC LIMIT 1',
            ['b' => $booking['id']]
        );

        return $booking;
    }


    /* =================================================================
     *  Internals
     * ================================================================= */

    /**
     * The office-set per-seat price for ONE departure (Bus Calendar → "Price",
     * schedules.fare_override), or null when that bus runs at the normal
     * route / direction fare. Only a positive value counts as an override.
     *
     * @param array<string,mixed>|null $schedule a schedules row (needs fare_override)
     */
    public static function scheduleFareOverride(?array $schedule): ?float
    {
        if ($schedule === null) {
            return null;
        }
        $v = $schedule['fare_override'] ?? null;
        if ($v === null || $v === '' || (float) $v <= 0) {
            return null;
        }
        return round((float) $v, 2);
    }

    /**
     * Price a booking authoritatively.
     *
     * @param array<string, mixed> $route
     * @param array<int, string>   $seats
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    /**
     * SmartBook v5 (15 Oct 2026): the ONE fare function, public. The card,
     * QuickBot, Sahayak, agent and counter quote with exactly the pricing
     * create() charges with, so a shown total can never differ from the
     * ticket. The client never sends a price.
     *
     * @param array<string, mixed> $route    routes row
     * @param array<string, mixed> $schedule schedules row
     * @param array<int, string>   $seats    labels in the booking mode
     * @return array<string, mixed> priceBooking()'s answer
     */
    public static function priceFor(array $route, array $schedule, array $seats, ?string $bookingMode, string $cabinType, string $boarding, string $phone, string $drop = ''): array
    {
        return self::priceBooking($route, $seats, $bookingMode, ['cabinType' => $cabinType], $phone, $schedule, $boarding, $drop !== '' ? $drop : null);
    }

    private static function priceBooking(array $route, array $seats, ?string $bookingMode, array $request, string $phone, ?array $schedule = null, ?string $boardingStop = null, ?string $dropStop = null): array
    {
        $seatCount = count($seats);
        $isSleeper = ($schedule !== null ? Seats::effectiveCoach($schedule, $route) : (string) $route['coach_type']) === 'sleeper';

        $cabinLabel = null;
        $perSeat    = (float) $route['base_fare'];

        // Per-departure price (4 Sep 2026, "add bus" with its own price):
        // schedules.fare_override is the per-seat sharing fare for THIS bus
        // when the office set one. Private cabins keep the cabin price list.
        $override = self::scheduleFareOverride($schedule);

        if ($isSleeper && $bookingMode !== null) {
            $cabinType = ($request['cabinType'] ?? 'single') === 'double' ? 'double' : 'single';
            /* Price precedence (1 Oct 2026): this bus's own fare_override >
               the passenger's pickup fare set in Admin -> Routes (Fare::stopFare
               — Emli/Bhupal + Ahmedabad 2000, other Gujarat pickups 2200) > the
               direction default (Admin -> Settings). Private cabins keep the
               cabin price list; cabinFare() ignores the stop fare for them. */
            $stopFare  = $bookingMode === 'sharing' ? Fare::stopFare((int) $route['id'], $boardingStop, $dropStop) : null;
            $cabin     = Fare::cabinFare($cabinType, $bookingMode, $seatCount, true, (string) ($route['to_city'] ?? ''), 4, $stopFare);
            if ($override !== null && $bookingMode === 'sharing') {
                $base    = round($override * $seatCount, 2);
                $perSeat = $override;
            } else {
                $base    = $cabin['total'];
                $perSeat = $seatCount > 0 ? round($base / $seatCount, 2) : $base;
            }
            $cabinLabel = $cabin['label'];
        } else {
            if ($override !== null) {
                $perSeat = $override;
            }
            $base = $perSeat * $seatCount;
        }

        // Loyalty context for a signed-in user.
        $lifetimePoints  = 0;
        $pointsAvailable = 0;
        $user = Auth::userRecord();
        if ($user !== null) {
            $lifetimePoints  = (int) $user['lifetime_points'];
            $pointsAvailable = (int) $user['loyalty_points'];
        }

        $quote = Fare::quote(
            $base,
            $seatCount,
            $lifetimePoints,
            (int) ($request['pointsRequested'] ?? 0),
            $pointsAvailable,
            (string) ($request['couponCode'] ?? ''),
            $phone,
            (int) $route['id'],
            Fare::departTs($schedule, $route),
            // P4-5d: the website checkout (api/book.php) sets this when its page never showed a return discount
            empty($request['skipReturnDiscount'])
        );

        return [
            'perSeat'         => $perSeat,
            'base'            => $quote['base'],
            'groupDiscount'   => $quote['groupDiscount'],
            'returnDiscount'  => (float) ($quote['returnDiscount'] ?? 0),
            // The code the fare engine actually applied: what the passenger
            // typed, or the running offer it picked for them.
            'couponCode'      => ((string) ($quote['couponCode'] ?? '')) !== '' && $quote['couponDiscount'] > 0
                ? strtoupper((string) $quote['couponCode'])
                : null,
            'couponDiscount'  => $quote['couponDiscount'],
            'tierDiscount'    => $quote['tierDiscount'],
            'tierName'        => $quote['tierName'],
            'pointsUsed'      => $quote['pointsUsed'],
            'pointsValue'     => $quote['pointsValue'],
            'fee'             => $quote['fee'],
            'tax'             => $quote['tax'],
            'total'           => $quote['total'],
            'cabinLabel'      => $cabinLabel,
        ];
    }

    /**
     * Reject an obvious duplicate: same phone, route, date and overlapping
     * seats submitted within the last few minutes.
     *
     * @param array<int, string> $seats
     */
    private static function assertNoDuplicate(string $phone, int $routeId, string $travelDate, array $seats): void
    {
        $recent = Database::fetchAll(
            'SELECT b.id, GROUP_CONCAT(bs.seat_no) AS seats
               FROM bookings b
               JOIN booking_legs l ON l.booking_id = b.id
               JOIN schedules s ON s.id = l.schedule_id
               JOIN booking_seats bs ON bs.booking_id = b.id
              WHERE b.contact_phone = :phone
                AND s.route_id = :route
                AND l.travel_date = :date
                AND b.status IN (\'pending\', \'confirmed\')
                AND b.created_at > (NOW() - INTERVAL 10 MINUTE)
              GROUP BY b.id',
            ['phone' => $phone, 'route' => $routeId, 'date' => $travelDate]
        );

        foreach ($recent as $row) {
            $existingSeats = explode(',', (string) $row['seats']);
            if (array_intersect($seats, $existingSeats) !== []) {
                throw new RuntimeException('You already have a booking for these seats. Check "My bookings" before trying again.');
            }
        }
    }

    private static function normaliseMethod(string $method): string
    {
        $method = strtolower(trim($method));
        return in_array($method, ['upi', 'esewa', 'cash', 'bank', 'wallet', 'cod'], true) ? $method : 'upi';
    }

    /**
     * The passenger's own "Other" pickup / drop text (owner ask, 17 Sep 2026),
     * made safe for the booking_legs.boarding_stop / drop_stop columns:
     * control characters gone, whitespace collapsed, trimmed, cut at 120
     * characters, and refused when fewer than 3 remain. A canonical-label
     * suffix ("@ 21:00", "[lat,lng]") is stripped so typed text can never
     * pose as a configured stop's time on the ticket. Stored as plain text —
     * booking_legs has no marker column and none is added here.
     */
    private static function manualStop(mixed $text, string $which): string
    {
        $s = Security::clean($text, 120);
        $s = (string) preg_replace('/\s*\[[^\]]*\]\s*$/u', '', $s);
        $s = (string) preg_replace('/\s*@\s*[0-2]?\d:\d{2}\s*$/u', '', $s);
        $s = trim((string) preg_replace('/\s+/u', ' ', $s));
        if ($s === self::BOARDING_OTHER || mb_strlen($s, 'UTF-8') < 3) {
            throw new RuntimeException($which === 'drop'
                ? 'Please type your drop point (at least 3 letters). / कृपया आफ्नो ओर्लने ठाउँ लेख्नुहोस् (कम्तीमा ३ अक्षर)।'
                : 'Please type your boarding point (at least 3 letters). / कृपया आफ्नो चढ्ने ठाउँ लेख्नुहोस् (कम्तीमा ३ अक्षर)।');
        }
        return $s;
    }

    /**
     * 'HH:MM:SS' of the configured pickup whose town matches $town, or null
     * when none does. Unlike Boarding::timeForStop() this never falls back
     * to the route's departure — a guess must not be written to the leg.
     */
    private static function configuredStopTime(int $routeId, string $town): ?string
    {
        $want = Boarding::townKey($town);
        if ($want === '') {
            return null;
        }
        foreach (Boarding::stopsFor($routeId) as $stop) {
            if ($stop['time'] !== null && Boarding::townKey((string) $stop['name']) === $want) {
                return (string) $stop['time'];
            }
        }
        return null;
    }

    /**
     * Build a canonical boarding-stop label ("Name @ HH:MM") for a booking
     * whose payload arrived without one. Prefer a route_stops row whose
     * town matches the customer's searched origin; fall back to the first
     * still-open pickup; last-resort, use routes.from_city so the ticket
     * never carries an empty string.
     *
     * Called from create() when the client posted boarding='' — see the
     * SHG-2026-00056 fix comment there.
     */
    private static function defaultBoardingStop(int $routeId, string $travelDate, string $originHint, string $fromCity): string
    {
        $canonical = static function (array $stop): string {
            $out = trim((string) ($stop['name'] ?? ''));
            $t   = $stop['time'] !== null ? (string) $stop['time'] : '';
            if ($t !== '') {
                $out .= ' @ ' . substr($t, 0, 5);
            }
            return $out;
        };

        $stops = Boarding::openStops($routeId, $travelDate);
        if ($stops === []) {
            // Route with no route_stops rows at all — return the route's
            // own from_city so the ticket header carries something real.
            return trim($fromCity);
        }

        if ($originHint !== '') {
            $hint = Boarding::townKey($originHint);
            if ($hint !== '') {
                foreach ($stops as $stop) {
                    if (Boarding::townKey((string) $stop['name']) === $hint) {
                        return $canonical($stop);
                    }
                }
            }
        }

        return $canonical($stops[0]);
    }

    private static function awardLoyalty(array $booking): void
    {
        if (empty($booking['user_id'])) {
            return;
        }

        // One trip-booked award per booking, so re-confirming a reversed
        // booking (§4) does not award loyalty points twice.
        if (Database::exists(
            'SELECT 1 FROM loyalty_transactions WHERE booking_id = :b AND points > 0 AND reason LIKE :r',
            ['b' => $booking['id'], 'r' => 'Trip booked%']
        )) {
            return;
        }

        $earned = Fare::pointsEarned((float) $booking['total_amount']);
        $bonus  = Settings::getInt('loyalty_trip_bonus', 10);
        $total  = $earned + $bonus;

        if ($total > 0) {
            self::adjustPoints((int) $booking['user_id'], $total, 'Trip booked ' . $booking['pnr'], (int) $booking['id']);
        }
    }

    /**
     * Give an offer use back when a booking that was never paid expires
     * (7 Oct 2026, owner: "hunx"). create() redeems the coupon/offer the
     * moment the PENDING booking is written, so an abandoned UPI checkout used
     * to eat a "once per customer" offer and a "first N bookings" slot for a
     * trip that never happened. Idempotent: no redemption row, nothing to undo.
     * Call inside the same transaction that moves the booking to 'expired'.
     */
    public static function releaseCoupon(int $bookingId): void
    {
        try {
            $rows = Database::fetchAll('SELECT id, coupon_id FROM coupon_redemptions WHERE booking_id = :b', ['b' => $bookingId]);
        } catch (Throwable $e) {
            return;   // table not migrated: nothing was ever redeemed
        }
        foreach ($rows as $r) {
            Database::run('DELETE FROM coupon_redemptions WHERE id = :id', ['id' => (int) $r['id']]);
            Database::run('UPDATE coupons SET used_count = GREATEST(used_count - 1, 0) WHERE id = :c', ['c' => (int) $r['coupon_id']]);
        }
    }

    /**
     * pay1 (30 Nov 2026): an unpaid booking that EXPIRED gives its redeemed loyalty points back -
     * the same reversible, idempotent refund cancel() uses (reconcileRedeemedPoints to "not spent").
     * create() spends the points the moment the PENDING booking is written, so an abandoned
     * checkout / WhatsApp / SmartBook hold used to keep the points for a trip that never happened.
     * A second call posts nothing (the ledger is already at its target). Call it from the expiry
     * sweep, in the transaction that moves the booking to 'expired' (as releaseCoupon).
     */
    public static function refundPointsOnExpire(int $bookingId): void
    {
        $b = Database::fetch('SELECT id, pnr, user_id, points_used, status FROM bookings WHERE id = :i', ['i' => $bookingId]);
        if ($b === null || (string) $b['status'] !== 'expired') {
            return;
        }
        if (!class_exists('Fare')) {
            require_once __DIR__ . '/fare.php';   // the tier maths of adjustPoints (cron/expire.php does not load it)
        }
        /* points GIVEN BACK are not points earned: lifetime (and so the tier discount) stays where it was,
           or a redeem-then-let-it-expire loop would climb the tiers without a paid trip */
        self::reconcileRedeemedPoints($b, false, false);
    }

    /**
     * Reconcile a booking's *redeemed* loyalty points to the state its status
     * implies, so the reversible review flow (§4) can't hand out a points-funded
     * discount for free. Confirmed ⇒ points stay spent (ledger net −points_used);
     * rejected ⇒ points refunded (net 0). Idempotent, and self-correcting across
     * reject⇄confirm cycles: it only ever posts the delta needed to hit the target,
     * so re-running for the same target is a no-op. Only touches the redeemed-points
     * ledger entries (checkout spend / refund / re-charge) — earned "Trip booked"
     * points are handled separately by awardLoyalty.
     */
    private static function reconcileRedeemedPoints(array $booking, bool $shouldStaySpent, bool $growLifetime = true): void
    {
        $used = (int) ($booking['points_used'] ?? 0);
        if ($used <= 0 || empty($booking['user_id'])) {
            return;
        }
        $net = (int) Database::scalar(
            "SELECT COALESCE(SUM(points), 0) FROM loyalty_transactions
              WHERE booking_id = :b
                AND (reason LIKE 'Redeemed at checkout%'
                  OR reason LIKE 'Refund of points%'
                  OR reason LIKE 'Re-charge of points%')",
            ['b' => (int) $booking['id']],
            0
        );
        $target = $shouldStaySpent ? -$used : 0;
        $delta  = $target - $net;
        if ($delta !== 0) {
            $reason = ($delta < 0 ? 'Re-charge of points ' : 'Refund of points ') . $booking['pnr'];
            self::adjustPoints((int) $booking['user_id'], $delta, $reason, (int) $booking['id'], $growLifetime);
        }
    }

    /**
     * Apply a points delta and keep the tier + balances in sync.
     * $growLifetime = false (pay1, the expiry refund): the balance moves, lifetime_points does not.
     */
    private static function adjustPoints(int $userId, int $delta, string $reason, ?int $bookingId = null, bool $growLifetime = true): void
    {
        $user = Database::fetch('SELECT loyalty_points, lifetime_points FROM users WHERE id = :id', ['id' => $userId]);
        if ($user === null) {
            return;
        }

        $newBalance  = max(0, (int) $user['loyalty_points'] + $delta);
        $newLifetime = (int) $user['lifetime_points'] + ($growLifetime ? max(0, $delta) : 0); // lifetime only grows

        $tier = Fare::tierForPoints($newLifetime);

        Database::update('users', [
            'loyalty_points'  => $newBalance,
            'lifetime_points' => $newLifetime,
            'loyalty_tier'    => $tier['name'],
        ], 'id = :id', ['id' => $userId]);

        Database::insert('loyalty_transactions', [
            'user_id'       => $userId,
            'booking_id'    => $bookingId,
            'points'        => $delta,
            'balance_after' => $newBalance,
            'reason'        => Security::clean($reason, 191),
        ]);
    }

    private static function recordCommission(array $booking): void
    {
        $seatCount = (int) Database::scalar('SELECT COUNT(*) FROM booking_seats WHERE booking_id = :b', ['b' => $booking['id']], 0);
        $calc      = Fare::referralCommission($booking, $seatCount);

        if ($calc['agent'] === null) {
            return;
        }

        // One commission per booking.
        if (Database::exists('SELECT 1 FROM commissions WHERE booking_id = :b', ['b' => $booking['id']])) {
            return;
        }

        Database::insert('commissions', [
            'booking_id'   => $booking['id'],
            'agent_id'     => $calc['agent']['id'],
            'agent_code'   => $calc['agent']['ref_code'],
            'amount'       => $calc['amount'],
            'rule_mode'    => $calc['mode'],
            'rule_value'   => $calc['value'],
            'status'       => $calc['withinWindow'] ? 'confirmed' : 'expired',
            'note'         => $calc['withinWindow'] ? '' : 'Confirmed after commission window',
            'confirmed_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private static function notifyAdmin(string $icon, string $title, string $body, ?int $bookingId = null): void
    {
        Database::insert('notifications', [
            'audience'   => 'admin',
            'booking_id' => $bookingId,
            'icon'       => $icon,
            'title'      => Security::clean($title, 191),
            'body'       => Security::clean($body, 500),
        ]);
    }

    private static function notifyUser(array $booking, string $icon, string $title, string $body): void
    {
        Database::insert('notifications', [
            'audience'   => 'user',
            'user_id'    => $booking['user_id'] ?? null,
            'booking_id' => $booking['id'] ?? null,
            'icon'       => $icon,
            'title'      => Security::clean($title, 191),
            'body'       => Security::clean($body, 500),
        ]);
    }
}
