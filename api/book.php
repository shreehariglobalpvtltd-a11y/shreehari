<?php
/**
 * POST /api/book.php — create a pending booking.
 * Body: {
 *   routeId, travelDate, seats[], passengers[{seat,name,age,gender,special?,idType?,idNum?,nationality?}],
 *   contact{phone,email,idType,idNum}, bookingMode?, cabinType?,
 *   sharingTier?, boarding?, drop?, boardingOther?, dropOther?, couponCode?, pointsRequested?,
 *   referralCode?, agentCode?, paymentMethod?, isCod?
 * }
 *
 * `agentCode` is an alias of `referralCode` — the customer's optional
 * SHG-NNN input (master-prompt §3). Only the plain string leaves the
 * browser; the server resolves it to `sold_by_admin_id`. Invalid codes
 * never block the booking — the response's `agent.applied=false` tells
 * the client to show a small "booked as direct sale" note.
 */

declare(strict_types=1);
require_once __DIR__ . '/_init.php';

try {
    Security::requirePost();
    Security::requireCsrf();

    /* Counter mode (3 Sep 2026): a signed-in staff member who may sell books
       through this same endpoint. Detected from the SESSION, never from the
       payload — a guest that sends counterPayment is refused below. */
    $staff   = Auth::admin();
    $canSell = $staff !== null && (Auth::can('bookings.edit') || Auth::can('schedules.edit') || Auth::isSuperadmin());
    // An office counter books all day from one IP; the public limit stays as it was.
    Security::requireRateLimit('book_create', Security::clientIp(), $canSell ? 120 : 12, 300);

    $input = Response::input();

    // Normalise passengers into a predictable shape.
    $passengers = [];
    foreach ((array) ($input['passengers'] ?? []) as $pax) {
        if (!is_array($pax)) {
            continue;
        }
        $passengers[] = [
            'seat'   => Security::clean($pax['seat'] ?? '', 10),
            'name'   => Security::clean($pax['name'] ?? '', 120),
            'age'    => isset($pax['age']) ? (int) $pax['age'] : null,
            'gender' => in_array($pax['gender'] ?? '', ['Male', 'Female', 'Other'], true) ? $pax['gender'] : null,
            // Patient / birami mode (4 Sep 2026): a priority-boarding flag the
            // manifest and ticket show. Allow-listed; anything else is dropped.
            'special'=> in_array($pax['special'] ?? '', ['patient', 'senior', 'pregnant'], true) ? $pax['special'] : null,
            // Per-passenger document (17 Sep 2026): allow-listed keys only,
            // cleaned to the booking_passengers column width. Optional — a
            // client that sends none falls back to the contact's document
            // for the primary passenger inside BookingService::create().
            'idType'      => Security::clean($pax['idType'] ?? '', 60),
            'idNum'       => Security::clean($pax['idNum'] ?? '', 60),
            'nationality' => Security::clean($pax['nationality'] ?? '', 60),
        ];
    }

    foreach ($passengers as $index => $pax) {
        if ($pax['name'] === '') {
            Response::invalid(['passengers' => 'Enter a name for passenger ' . ($index + 1) . '.']);
        }
    }

    $request = [
        'routeId'         => (int) ($input['routeId'] ?? 0),
        'travelDate'      => Security::clean($input['travelDate'] ?? '', 10),
        // Extra bus on the same date (Bus Calendar, 5 Sep 2026); 0 = the daily bus.
        'scheduleId'      => (int) ($input['scheduleId'] ?? 0),
        'seats'           => array_map('strval', (array) ($input['seats'] ?? [])),
        'passengers'      => $passengers,
        'contact'         => [
            'phone'  => $input['contact']['phone'] ?? '',
            'email'  => $input['contact']['email'] ?? '',
            'idType' => $input['contact']['idType'] ?? '',
            'idNum'  => $input['contact']['idNum'] ?? '',
            // Country of the contact number ('IN'/'NP'/''): the picker value if
            // the customer chose one, else a +91/+977 prefix they typed. India
            // and Nepal share 10-digit mobiles, so this is the only reliable
            // way to route the ticket WhatsApp to the right country.
            'country'=> resolvePhoneCountry(
                (string) ($input['contact']['country'] ?? ''),
                (string) ($input['contact']['phone'] ?? '')
            ),
            // 4 Oct 2026: an optional second WhatsApp number (the other country).
            'altPhone'   => (string) ($input['contact']['altPhone'] ?? ''),
            'altCountry' => (string) ($input['contact']['altCountry'] ?? ''),
        ],
        'bookingMode'     => $input['bookingMode'] ?? null,
        'cabinType'       => $input['cabinType'] ?? null,
        'sharingTier'     => $input['sharingTier'] ?? null,
        'boarding'        => $input['boarding'] ?? '',
        'drop'            => $input['drop'] ?? '',
        // "Other" pickup / drop (owner ask, 17 Sep 2026). Contract: the
        // client posts boarding = '__other__' (BookingService::BOARDING_OTHER)
        // PLUS boardingOther = the text the passenger typed; same pair for
        // drop / dropOther. Only behind that sentinel does the server accept
        // free text (BookingService::create trims it, cleans it to 120 chars
        // and refuses fewer than 3), and it lands in the same
        // booking_legs.boarding_stop / drop_stop columns a configured stop
        // does. Without the sentinel these two fields are ignored.
        'boardingOther'   => Security::clean(is_scalar($input['boardingOther'] ?? null) ? $input['boardingOther'] : '', 120),
        'dropOther'       => Security::clean(is_scalar($input['dropOther'] ?? null) ? $input['dropOther'] : '', 120),
        // Search-origin hint the server uses to pick the right route_stops
        // row when 'boarding' arrives empty (a route with no visible
        // dropdown, or an old client). See BookingService::defaultBoardingStop.
        'originTown'      => $input['originTown'] ?? '',
        'couponCode'      => $input['couponCode'] ?? '',
        'pointsRequested' => (int) ($input['pointsRequested'] ?? 0),
        // referralCode is the historic field; agentCode is the new §3 input.
        // A non-empty agentCode wins; both go through the same server-side
        // resolver in BookingService::create.
        // 1 Oct 2026: 'OTHER' was the old "no agent" sentinel of the checkout
        // form; it is a direct sale and must never be stored as a code.
        'referralCode'    => (static function (string $c): string {
            return strtoupper(trim($c)) === 'OTHER' ? '' : $c;
        })((string) (($input['agentCode'] ?? '') !== '' ? $input['agentCode'] : ($input['referralCode'] ?? ''))),
        'paymentMethod'   => $input['paymentMethod'] ?? 'upi',
        'isCod'           => !empty($input['isCod']),
    ];

    $counterPay = in_array((string) ($input['counterPayment'] ?? ''), ['cash', 'upi', 'esewa', 'bank'], true)
        ? (string) $input['counterPayment'] : null;
    if ($counterPay !== null && !$canSell) {
        Response::forbidden('Counter sales need a signed-in staff member who may sell.');
    }

    /* 4 Sep 2026: name + mobile sign-in IS the identity. A signed-in customer
       books against their own number — the payload can no longer aim a
       booking (and its paid notifications) at somebody else's phone. Counter
       sales are exempt: the staff member types the passenger's number. A
       guest with no session keeps the old behaviour. */
    if ($counterPay === null) {
        $me = Auth::user();
        $myPhone = $me !== null ? normalisePhone((string) ($me['phone'] ?? '')) : '';
        /* 7 Oct 2026 (owner: "arko ko lagi ticket katna milne"): a signed-in
           customer may book for somebody else. The traveller's own number
           stays the contact (their ticket and bus updates go there), the
           booking stays on this account (user_id, My Bookings), and the
           account holder's number becomes the second WhatsApp number so the
           person who paid gets the ticket too. A guest could always type
           any number, so this opens nothing a guest could not already do. */
        $forOther = !empty($input['forOther'])
            && Security::isValidPhone(normalisePhone((string) $request['contact']['phone']))
            && normalisePhone((string) $request['contact']['phone']) !== $myPhone;
        if ($myPhone !== '' && $forOther) {
            if (trim((string) $request['contact']['altPhone']) === '') {
                $request['contact']['altPhone']   = $myPhone;
                $request['contact']['altCountry'] = (string) Database::scalar(
                    'SELECT country_code FROM users WHERE id = :id', ['id' => (int) $me['id']], '91'
                ) === '977' ? 'NP' : 'IN';
            }
        } elseif ($myPhone !== '') {
            $request['contact']['phone'] = $myPhone;
        }
    }
    $seller = null;
    if ($counterPay !== null) {
        /* 5 Oct 2026 (owner): at the counter the agent is COMPULSORY again —
           the clerk picks one from the list (a company code for a direct
           sale). An agent selling for himself is booked on his own code. */
        if (trim((string) $request['referralCode']) === '' && !Auth::isCounterAgent()) {
            Response::invalid(['agentCode' => 'एजेन्ट छान्नुहोस् · Select the agent — required for a counter sale.']);
        }
        $seller = [
            'adminId'       => (int) ($staff['id'] ?? 0),
            'source'        => Auth::isCounterAgent() ? 'agent' : 'counter',
            'paymentMethod' => $counterPay,
            'discountType'  => (string) ($input['discountType'] ?? ''),
            'discountValue' => (float) ($input['discountValue'] ?? 0),
            'note'          => (string) ($input['note'] ?? ''),
            // 19 Nov 2026: "पैसा कहिले? · When will they pay" on a cash sale (a note only)
            'cashNote'      => is_array($input['cashNote'] ?? null) ? $input['cashNote'] : null,
        ];
        /* 4 Dec 2026 (agd1, owner "yes fix it"): an AGENT's discount here is taken from their own
           commission, Cash only - the same rule as SmartBook and QuickTicket::sell. Before this an agent
           (even one with no code) gave a discount the company paid. Office / counter: unchanged. */
        $agentDiscId = 0;
        if (in_array($seller['discountType'], ['flat', 'percent'], true) && $seller['discountValue'] > 0
            && AgentWallet::isAgentRow((int) $seller['adminId'])) {
            if ($counterPay !== 'cash') {
                Response::invalid(['discountValue' => 'छुट Cash बिक्रीमा मात्र मिल्छ — Cash रोज्नुहोस् वा छुट हटाउनुहोस् · A discount works on Cash sales only — choose Cash or clear the discount.']);
            }
            $agentDiscId = (int) $seller['adminId'];
            $seller['discountFromCommission'] = $agentDiscId;
        }
        // Coupons / loyalty points are customer-app perks; the counter has its own discount.
        $request['couponCode']      = '';
        $request['pointsRequested'] = 0;
        $request['isCod']           = false;
    }
    // Selling staff (admin / counter / agent) may record a ticket for ANY
    // travel date, past or future (owner ask 6 Sep 2026 — the old
    // "yesterday" floor was refusing a paper ticket from three days ago with
    // "Choose a valid travel date"). BookingService::create() still refuses a
    // date before the inaugural departure, a cancelled trip and a per-date
    // OFF. Everyone else: today onwards, exactly as before.
    $validDate = Security::isValidDate($request['travelDate']);
    $tooEarly  = $seller === null && $request['travelDate'] < todayISO();
    if (!$validDate || $tooEarly) {
        Response::invalid(['travelDate' => 'Choose a valid travel date.']);
    }

    /* 16 Nov 2026 (P4-5d): this checkout takes the payment BEFORE the booking
       exists, so the return-journey discount (return_discount_pct, 0 = off) is
       given here only when the page showed it first - assets/js/07-checkout.js
       asks api/quote.php {returnCheck} and then sends returnSeen. Without it the
       passenger may already have paid the full amount on the screen. The server
       still decides whether the mobile qualifies; the flag only allows it. */
    $request['skipReturnDiscount'] = empty($input['returnSeen']);

    /* 25 Nov 2026 (wx1-a): the classic checkout's ₹ INR | रू NPR chips post cur:'NPR'.
       Same rule as SmartBook::payCurrency - a CUSTOMER only (never a desk sale) and the
       owner's switch customer_currency_choice_on - then BookingService::customerFxStamp
       freezes fx_currency/fx_rate/fx_total (it re-checks seller, switch and columns). */
    $request['payCurrency'] = $seller === null
        && strtoupper(trim(is_scalar($input['cur'] ?? null) ? (string) $input['cur'] : '')) === 'NPR'
        && Settings::getBool('customer_currency_choice_on', true) ? 'NPR' : '';

    /* app1226 (owner: "advance 500 jati haker seat book"): the seat-map checkout may ask for the advance too. A
       customer only, and by the one-tap card's own rule (QuickTicket::ADV_ONLY): refused when it is not possible,
       never quietly charged in full. The switch and the smallest sum are AdvancePay::accept()'s, inside create(). */
    $advAsk = $seller === null && is_scalar($input['advance'] ?? null) ? Security::clean((string) $input['advance'], 10) : '';
    if ($advAsk !== '') {
        require_once INCLUDE_PATH . '/quickticket.php';
        $advRoute = Database::fetch('SELECT from_city, to_city FROM routes WHERE id = :i', ['i' => (int) $request['routeId']]);
        if (!empty($request['isCod']) || $request['payCurrency'] === 'NPR' || $request['contact']['country'] === 'NP'
            || $advRoute === null || QuickTicket::directionOf($advRoute) !== 'toNepal') {
            Response::error(QuickTicket::ADV_ONLY, 409);
        }
        $request['advance'] = $advAsk;
    }

    /* AG-4 (19 Nov 2026): an AGENT session sells on its own code only. A blank
       code becomes the agent's own; a different agent's code is refused (403)
       by BookingService::create - staff, counter and office keep choosing. */
    if (Auth::isCounterAgent() && trim((string) $request['referralCode']) === '') {
        $request['referralCode'] = AgentWallet::agentCodeLabel((int) ($staff['id'] ?? 0));
    }

    /* app1 A3 (1 Dec 2026, cod_otp_on - default off): a customer's own CASH booking proves the
       mobile first (includes/codotp.php); never blocks when no code can be sent. */
    $codGate = null;
    if ($seller === null && $staff === null && !empty($request['isCod'])) {
        require_once INCLUDE_PATH . '/codotp.php';
        $codGate = CodOtp::gate((string) $request['contact']['phone'], (string) $request['contact']['country']);
        if ($codGate['state'] === 'need_otp') {
            CodOtp::respondNeedOtp($codGate);
        }
    }

    /* pay1 (30 Nov 2026, E1-b): with the app checkout booking first (pay_checkout_book_first_on under
       pay_one_page_on), a customer whose seats clash with THIS browser's own unpaid booking (a double
       tap, a reload after the booking was made) is sent to that booking's pay page, not "seat gone". */
    require_once INCLUDE_PATH . '/paypage.php';
    $bookFirst = $seller === null && PayPage::bookFirst();
    try {
        $booking = BookingService::create($request, $seller);
        require_once INCLUDE_PATH . '/seatwatch.php';
        SeatWatch::booked((int) ($booking['id'] ?? 0));      // sw1: a visitor's row only; staff are not watched
    } catch (RuntimeException $e) {
        if ($bookFirst && !($e instanceof PDOException) && $request['seats'] !== [] && Auth::ownPnrs() !== []) {
            $ownIn = [];
            $seatIn = [];
            $bind = ['r' => (int) $request['routeId'], 'd' => (string) $request['travelDate']];
            foreach (array_values(Auth::ownPnrs()) as $i => $p) { $ownIn[] = ':p' . $i; $bind['p' . $i] = $p; }
            foreach (array_values($request['seats']) as $i => $s) { $seatIn[] = ':s' . $i; $bind['s' . $i] = (string) $s; }
            $mine = (string) Database::scalar(
                "SELECT b.pnr FROM bookings b
                   JOIN booking_seats bs ON bs.booking_id = b.id AND bs.released_at IS NULL
                   JOIN schedules sc ON sc.id = bs.schedule_id AND sc.route_id = :r
                   JOIN booking_legs l ON l.booking_id = b.id AND l.schedule_id = bs.schedule_id AND l.travel_date = :d
                  WHERE b.status = 'pending' AND b.is_cod = 0 AND b.pnr IN (" . implode(',', $ownIn) . ')
                    AND bs.seat_no IN (' . implode(',', $seatIn) . ') LIMIT 1',
                $bind,
                ''
            );
            if ($mine !== '') {
                Response::error('These seats are on your booking ' . $mine . ' - open its pay page. / यी सिट तपाईंको बुकिङ ' . $mine . ' मा छन्।', 409,
                    ['existingPnr' => $mine, 'payPage' => shg_pay_url($mine, true, true)]);
            }
        }
        throw $e;
    }

    // agd1 (4 Dec 2026): the agent's discount comes off their commission (only the part above any running offer)
    if (!empty($agentDiscId) && BookingService::deskCharge() > 0) {
        AgentWallet::chargeDeskDiscount($agentDiscId, (int) ($booking['id'] ?? 0), (string) ($booking['pnr'] ?? ''), BookingService::deskCharge());
    }

    /* 8 Oct 2026: the browser that just booked may open THIS ticket (image,
       verify, My Bookings, undo/cancel) without a code — and nothing else on
       the number. Counter sales are the desk's, never the passenger's session. */
    if ($seller === null) {
        Auth::rememberOwnPnr((string) ($booking['pnr'] ?? ''));
    }
    if ($codGate !== null) {
        CodOtp::stamp((int) ($booking['id'] ?? 0), $codGate);   // app1 A3: "📞 call to confirm" when unproven
    }

    // 5 Oct 2026: the desk ticked "WhatsApp request" - this sale began as a
    // WhatsApp message, so it carries the WHATSAPP channel tag (never fails a sale).
    if ($seller !== null && !empty($input['viaWhatsapp'])) {
        BookingChannel::markWhatsapp((int) ($booking['id'] ?? 0), true, 'ticked at the counter');
    }

    // 5 Oct 2026: a customer who booked by themselves, with no agent code - one
    // line in the notification centre (Admin -> Notifications; can be switched off).
    if ($seller === null && trim((string) ($request['referralCode'] ?? '')) === '') {
        require_once dirname(__DIR__) . '/includes/adminalerts.php';
        AdminAlerts::onlineBooking($booking);
    }

    // 5 Oct 2026: an online booking remembers the ad / campaign link that brought
    // the visitor (Google Ads, Facebook, ?src=). Counter sales never carry one.
    if ($seller === null && !empty($input['ad'])) {
        require_once dirname(__DIR__) . '/includes/adattribution.php';
        AdAttribution::record((int) ($booking['id'] ?? 0), $input['ad']);
    }

    // Payment target details for the QR / instructions screen.
    $payInfo = [
        'upiId'    => Settings::getString('upi_id', ''),
        'upiName'  => Settings::getString('upi_name', ''),
        'esewaId'  => Settings::getString('esewa_id', ''),
        'esewaName'=> Settings::getString('esewa_name', ''),
        'upiLink'  => upiLink(
            Settings::getString('upi_id', ''),
            Settings::getString('upi_name', ''),
            (float) ($booking['advance_amount'] ?? 0) > 0 ? (float) $booking['advance_amount'] : (float) $booking['total_amount'],
            $booking['pnr']
        ),
    ];

    // Agent-code applied/rejected notice for the customer (§3). Only a display
    // label ("SHG-027") leaves the server — never the agent's name, branch or
    // admin id. An empty submission returns null so the client stays quiet.
    $agentNotice = null;
    if (($request['referralCode'] ?? '') !== '') {
        $soldBy = isset($booking['sold_by_admin_id']) ? (int) $booking['sold_by_admin_id'] : 0;
        $agentNotice = $soldBy > 0
            ? ['applied' => true,  'label' => AgentWallet::agentCodeLabel($soldBy) ?: 'Agent code applied']
            : ['applied' => false, 'label' => ''];
    }

    /* 19 Nov 2026 (u3 TK-5): the NPR a Nepal window froze on this sale (bookings.fx_*),
       so the app ticket (11-pdf-ticket.js fbMoney, 07-checkout.js tkGoldPay) prints the
       same NPR as the server ticket. Only a desk sale is ever frozen; '' / 0 otherwise. */
    $bkFx = ['fx_currency' => $booking['fx_currency'] ?? null, 'fx_total' => $booking['fx_total'] ?? null, 'fx_rate' => $booking['fx_rate'] ?? null];
    if ($seller !== null && $bkFx['fx_currency'] === null && CounterDesk::frozenColumns()['bookings']) {
        try {
            $bkFx = Database::fetch('SELECT fx_currency, fx_total, fx_rate FROM bookings WHERE pnr = :p LIMIT 1', ['p' => (string) $booking['pnr']]) ?? $bkFx;
        } catch (Throwable $e) {
            // display only: the INR ticket still prints
        }
    }

    Response::success([
        'pnr'        => $booking['pnr'],
        'total'      => (float) $booking['total_amount'],
        'advance'    => (float) ($booking['advance_amount'] ?? 0),   // app1226: this part now, the rest at boarding
        'fxCurrency' => strtoupper(trim((string) ($bkFx['fx_currency'] ?? ''))),
        'fxTotal'    => (float) ($bkFx['fx_total'] ?? 0),
        'fxRate'     => (float) ($bkFx['fx_rate'] ?? 0),
        'status'     => $booking['status'],
        'isCod'      => (bool) $booking['is_cod'],
        'payment'    => $payInfo,
        'verifyTime' => Settings::getString('verify_time_text', '1–3 minutes'),
        'agent'      => $agentNotice,
        // Counter mode: the app skips the payment screen and shows the ticket.
        'counter'    => $seller !== null,
        'adminUrl'   => $seller !== null ? '/admin/booking-view.php?pnr=' . rawurlencode((string) $booking['pnr']) : null,
    ] + ($bookFirst ? [
        // pay1 E1-b: the one payment page of this booking (this browser owns it: rememberOwnPnr above)
        'payPage' => (string) $booking['status'] === 'pending' && empty($booking['is_cod']) ? shg_pay_url((string) $booking['pnr'], true, true) : null,
    ] : []), $seller !== null ? 'Counter sale confirmed.' : 'Booking created. Please complete payment to confirm.');
} catch (PDOException $e) {
    // A database failure is a RuntimeException too (6 Sep 2026): it is
    // logged and answered generically, never shown to a passenger as raw SQL.
    Response::serverError($e);
} catch (RuntimeException $e) {
    // Rule violations carry a user-safe message (403: an agent selling on another code).
    Response::error($e->getMessage(), $e->getCode() === 403 ? 403 : 409);
} catch (Throwable $e) {
    Response::serverError($e);
}
