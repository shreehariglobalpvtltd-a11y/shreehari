<?php
/**
 * POST /api/quick-ticket.php — ⚡ Quick Ticket (6 Sep 2026) for everyone.
 *
 * ONE engine (includes/quickticket.php → BookingService::create), THREE
 * doors, told apart by the SESSION never the payload:
 *
 *   STAFF (Auth::isSellingStaff — admin / counter / agent)
 *   { action: "plan", direction?, date?, boarding?, seats?, gender? }
 *       → what the desk would sell RIGHT NOW (read-only).
 *   { action: "sell", name, phone, country?, gender?, seats?, direction?,
 *     date?, boarding?, pay?, discountType?, discountValue?, note?, bot? }
 *       → a CONFIRMED counter / agent sale, ticket issued, PNG rendered,
 *         WhatsApp attempted. `bot` = the prefill the AI Ticket Bot
 *         proposed, so the outcome loop can score it.
 *   { action: "bot", text?, name?, phone?, seats?, date?, direction?,
 *     boarding?, gender?, pay? }
 *       → the AI Ticket Bot's proposal (includes/ticketbot.php): passenger
 *         memory + learned patterns merged under the explicit fields, then
 *         the live plan for it. Read-only.
 *
 *   CUSTOMER (guest or signed-in passenger — no staff session)
 *   { action: "customer_plan", direction?, date?, boarding?, seats?, gender? }
 *       → the next catchable bus / pickup / seat / fare under the PUBLIC
 *         caps (read-only): the one-click card. seats <= 0 = "not chosen".
 *         Default pickup = quick_ticket_customer_boarding (S Hari Parking).
 *         A SIGNED-IN passenger's own verified history fills the blanks
 *         (usual pickup / direction / party) — looked up by the session's
 *         number only; the response's `personal` says what was applied.
 *   { action: "customer_sell", name, phone, country?, gender?, seats?,
 *     direction?, date?, boarding?, expect?, bot? }
 *       → the passenger's own booking through the same create() the
 *         checkout uses: CONFIRMED + ticket (PNG & PDF) when pay-at-counter
 *         is allowed, else PENDING with the payment targets. `expect` =
 *         {date, direction, boardingCode, seats, total} the card showed —
 *         a drifted plan is refused 409 fields{code:'plan_changed', plan}.
 *         `bot` = what the card pre-filled, scored by the outcome loop.
 *         `country` = 'IN' | 'NP' (or '91' | '977'): where the WhatsApp
 *         ticket goes. 8 Oct 2026: the sale NO LONGER signs the passenger
 *         in (name + phone is never proof) — the PNR is bound to this
 *         browser session instead (Auth::rememberOwnPnr), so the ticket
 *         screen, its image and undo work for THIS ticket only. `customer` =
 *         the /api/track.php payload so the app opens its ticket screen;
 *         `undoMin` = the free-undo window.
 *   { action: "customer_undo", pnr }
 *       → the session that owns the ticket (it booked it here, or an
 *         OTP-verified owner) cancels a pay-on-boarding one-click ticket
 *         free inside quick_ticket_undo_min (QuickTicket::customerUndo).
 *
 * A staff session asking a customer_* action is refused: a desk sells
 * through "sell" so the sale is attributed and paid. A guest asking a
 * staff action is refused. "Not you?" in the app ends the passenger
 * session through api/otp.php {action:'logout'}.
 */

declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/quickticket.php';
require_once INCLUDE_PATH . '/ticketbot.php';

/** What the PASSENGER's card needs beside the plan itself: the advance box (adv1, India only, switch advance_pay_on) and
 *  the cancellation rule shown before the tap (pro1). One place, so a "plan changed" answer carries them too (tix1). */
function qt_customer_extras(array $plan): array
{
    require_once INCLUDE_PATH . '/advancepay.php';
    $plan['advance'] = AdvancePay::on() ? ['min' => AdvancePay::min(), 'note' => AdvancePay::NO_REFUND] : null;
    $plan['policy']  = Fare::refundPolicyLine('ne') . ' · ' . Fare::refundPolicyLine('en');
    return $plan;
}

/** tix1: one fixed word for a refusal, for the "where do buyers stop" count - the text itself is never recorded. */
function qt_reason(string $m): string
{
    foreach (['closed' => 'closed', 'already left' => 'left', 'no free seat' => 'full', 'was just made' => 'repeat', 'already have a ticket' => 'repeat',
        'already holds' => 'cap', 'cannot take another' => 'cap', 'not running' => 'norun', 'No bus' => 'nobus', 'Part payment' => 'advance'] as $has => $word) {
        if (stripos($m, $has) !== false) {
            return $word;
        }
    }
    return 'other';
}

try {
    Security::requirePost();
    Security::requireCsrf();

    $in     = Response::input();
    $action = (string) ($in['action'] ?? 'plan');
    $staff  = Auth::admin();

    $opts = [
        'direction' => Security::clean($in['direction'] ?? '', 10),
        'date'      => Security::clean($in['date'] ?? '', 10),
        'boarding'  => Security::clean($in['boarding'] ?? '', 191),
        'seats'     => (int) ($in['seats'] ?? 1),
        'gender'    => Security::clean($in['gender'] ?? '', 10),
        // "Same as last time" berths (SHG AI BRAIN Phase 2) — a hint the plan honours only when free.
        'prefer'    => array_values(array_filter(
            array_map(static fn($s): string => is_scalar($s) ? strtoupper(Security::clean((string) $s, 6)) : '', array_slice((array) ($in['prefer'] ?? []), 0, 6)),
            static fn(string $s): bool => $s !== '' && Security::isValidSeat($s)
        )),
    ];

    /* ------------------------------------------------------------------
     *  Customer door
     * ---------------------------------------------------------------- */
    if ($action === 'customer_plan' || $action === 'customer_sell' || $action === 'customer_undo' || $action === 'customer_seats') {
        if ($staff !== null && Auth::isSellingStaff()) {
            Response::forbidden('Staff sell through the Quick Ticket desk so the sale is attributed. / Staff ले desk बाट बेच्नुहोस्।');
        }
        if (!Settings::getBool('quick_ticket_customer_on', true)) {
            Response::error('Quick Ticket is available at our desks only right now. / Quick Ticket अहिले desk मा मात्र छ।', 503);
        }
        /* Public buckets, per IP. Every home view now plans itself and each
           chip re-plans, and many passengers share one carrier NAT address,
           so the plan bucket is generous; a sale or an undo is rare and
           bounded (a busy family phone still gets a dozen in five minutes). */
        Security::requireRateLimit('quick_ticket_plan', Security::clientIp(), 240, 300);
        require_once INCLUDE_PATH . '/seatwatch.php';   // sw1: the office hears of it; decides nothing here
        if ($action === 'customer_seats') {      // ls1: the berths of the planned bus, for the ticket link
            SeatWatch::note((int) ($in['scheduleId'] ?? 0), 'open');
            Response::success(QuickTicket::customerBerths((int) ($in['scheduleId'] ?? 0), max(1, min(6, $opts['seats'])), in_array($opts['gender'], ['Male', 'Female'], true) ? $opts['gender'] : null));
        }
        if ($action !== 'customer_plan') {
            Security::requireRateLimit('quick_ticket_public', Security::clientIp(), 12, 300);
        }

        if ($action === 'customer_undo') {
            /* Free undo of a one-click ticket by the session that owns the
               number, inside quick_ticket_undo_min — see QuickTicket::customerUndo. */
            $pnr = Security::clean($in['pnr'] ?? '', 40);
            if (!Security::isValidPnr($pnr)) {
                Response::invalid(['pnr' => 'Enter a valid booking reference.']);
            }
            Response::success(QuickTicket::customerUndo($pnr, Auth::user()), 'Ticket undone — nothing owed. / टिकट रद्द भयो — केही तिर्नु पर्दैन।');
        }

        if ($action === 'customer_plan') {
            /* QuickBot (7 Sep 2026): ONE merge engine for passengers and desks
               — TicketBot::suggest(). The smart line ("Ram 9876543210, 2 seats,
               Mehsana tomorrow") is parsed, explicit chips win over it, a
               SIGNED-IN passenger's own verified history fills the blanks
               (looked up by the SESSION's number only — `sessionPhone`; a
               typed number never reveals another phone's habits; gender and
               the date are never taken from history), then the public plan
               (S Hari Parking default, cut-off parity, seat cap). `seats` <= 0
               from the app means "not chosen yet". */
            $me = Auth::user();
            /* 8 Oct 2026: the passenger's history (usual pickup, party, NAME)
               only for a session that proved its number with the WhatsApp
               code — a typed name + mobile session would otherwise read a
               stranger's name and habits straight off the card. */
            if ($me !== null) {
                require_once INCLUDE_PATH . '/customerprofile.php';
                if (CustomerProfile::verifiedUserId() !== (int) ($me['id'] ?? 0)) {
                    $me = null;
                }
            }
            $s  = TicketBot::suggest([
                'text'         => Security::clean($in['text'] ?? '', 300),
                'name'         => Security::clean($in['name'] ?? '', 120),
                'phone'        => Security::clean($in['phone'] ?? '', 20),
                'seats'        => (int) ($in['seats'] ?? 0),
                'date'         => $opts['date'],
                'direction'    => $opts['direction'],
                'boarding'     => $opts['boarding'],
                'gender'       => $opts['gender'],
                'agentCode'    => Security::clean($in['agentCode'] ?? '', 20),
                'sessionPhone' => $me !== null ? (string) ($me['phone'] ?? '') : '',
                'lang'         => Security::clean($in['lang'] ?? '', 2),   // the app's UI language — the question's fallback language
                'prefer'       => $opts['prefer'],
                'near'         => Security::clean($in['near'] ?? '', 40),   // ob1: phone location -> nearest pickup
                'dirAuto'      => !empty($in['dirAuto']),                   // ob1: direction from the time zone only
                'drop'         => is_scalar($in['drop'] ?? null) ? Security::clean((string) $in['drop'], 191) : '',   // ls1
            ], null);
            if (!is_array($s['plan'] ?? null)) {
                $why = (string) ($s['planError'] ?? 'No bus can be sold right now. / अहिले कुनै बस बिक्रीमा छैन।');
                Response::error($why, 409, ['code' => 'no_plan', 'reason' => qt_reason($why)]);
            }
            $plan = $s['plan'];
            // What the card shows and sends back: the parsed line, the
            // proposal (with sources / reasons), and the passenger's memory summary.
            $applied = [];
            foreach (['boarding', 'direction', 'seats'] as $f) {
                if (($s['fields'][$f]['source'] ?? '') === 'history') {
                    $applied[$f] = true;
                }
            }
            if (isset($applied['boarding']) && empty($plan['matchedDesk'])) {
                unset($applied['boarding']);   // the bus does not call there on this run — the plan chose the first pickup
            }
            $prof = $s['profile'] ?? null;
            $plan['personal'] = $prof !== null
                ? ['name' => (string) $prof['name'], 'trips' => (int) $prof['trips'], 'lastTrip' => (string) $prof['lastTrip'], 'applied' => $applied]
                : null;
            $plan['parsed']   = $s['parsed'];
            $plan['prefill']  = $s['prefill'];
            $plan['fields']   = $s['fields'];
            $plan['why']      = $s['reasons'];
            $plan['learning'] = (bool) $s['enabled'];
            // SHG AI BRAIN Phase 2: the ladder — one clarifying question, the auto-filled facts, "same as last time".
            $plan['lang']       = $s['lang'];
            $plan['ladder']     = $s['ladder'];
            $plan['missing']    = $s['missing'];
            $plan['ask']        = $s['ask'];
            $plan['sameAsLast'] = $s['sameAsLast'];
            Response::success(qt_customer_extras($plan));
        }
        // 'IN' / 'NP' from the card's picker ('91' / '977' accepted too);
        // anything else is '' and sellCustomer falls back (D4-05).
        $qtCountry = strtoupper(Security::clean($in['country'] ?? '', 3));
        $qtCountry = in_array($qtCountry, ['NP', '977'], true) ? 'NP' : (in_array($qtCountry, ['IN', '91'], true) ? 'IN' : '');
        $qtPick = null;
        if (is_array($in['pick'] ?? null)) {
            $ids    = array_values(array_unique(array_map(static fn($s): string => is_scalar($s) ? strtoupper(Security::clean((string) $s, 6)) : '', array_slice((array) ($in['pick']['seats'] ?? []), 0, 12))));
            if ($ids === [] || count($ids) !== $opts['seats'] || array_filter($ids, static fn(string $s): bool => $s === '' || !Security::isValidSeat($s)) !== []) {
                Response::invalid(['pick' => 'Choose one berth for each passenger. / जति जना, त्यति सिट छान्नुहोस्।']);
            }
            $qtPick = ['scheduleId' => (int) ($in['pick']['scheduleId'] ?? 0), 'seats' => $ids];
        }
        $input = $opts + [
            'name'       => $in['name'] ?? '',
            'phone'      => $in['phone'] ?? '',
            'country'    => $qtCountry,
            'passengers' => $in['passengers'] ?? null,
            // The facts the card showed — the sale is refused (409 plan_changed) if they drifted.
            'expect'     => is_array($in['expect'] ?? null) ? $in['expect'] : null,
            // Optional agent code (SHG-NNN); an unknown code is a direct sale, never a refusal.
            'agentCode'  => Security::clean($in['agentCode'] ?? '', 20),
            // ls1: where to get down (to India), and the berths tapped on the ticket link {scheduleId, seats}
            'drop'       => is_scalar($in['drop'] ?? null) ? Security::clean((string) $in['drop'], 191) : '',
            'pick'       => $qtPick,
            // pro1: a signed-in customer books for somebody else's number (shown on the card before the tap)
            'forOther'   => !empty($in['forOther']),
            // adv1: the part the passenger chose to pay now (₹, >= advance_pay_min) - QuickTicket::sellCustomer
            'advance'    => is_scalar($in['advance'] ?? null) ? Security::clean((string) $in['advance'], 10) : '',
            // tix1: what this browser itself booked (never from the request) + "one more ticket for my group"
            'ownPnrs'    => Auth::ownPnrs(),
            'more'       => is_string($in['more'] ?? null) ? strtoupper(Security::clean($in['more'], 40)) : '',   // the PNR they were shown
        ];
        /* app1 A3 (1 Dec 2026, cod_otp_on - default off): this one-tap sale is pay at boarding while
           allow_cod is on - the mobile is proven first (includes/codotp.php); never blocks when no
           code can be sent. A signed-in passenger books on their own number (sellCustomer's rule). */
        $codGate = null;
        if ($staff === null && Settings::getBool('allow_cod', true) && $input['advance'] === '') {   // adv1: an advance sale is not pay-at-boarding
            require_once INCLUDE_PATH . '/codotp.php';
            $qtMe    = Auth::user();
            $qtPhone = $qtMe !== null && normalisePhone((string) ($qtMe['phone'] ?? '')) !== '' ? (string) $qtMe['phone'] : (string) $input['phone'];
            $qtOther = $input['forOther'] && normalisePhone((string) $input['phone']) !== normalisePhone($qtPhone);   // the picked country is the other person's
            $qtCc    = ($qtCountry !== '' && !$qtOther) || $qtMe === null ? $qtCountry
                : ((string) Database::scalar('SELECT country_code FROM users WHERE id = :id', ['id' => (int) $qtMe['id']], '') === '977' ? 'NP' : '');
            $codGate = CodOtp::gate($qtPhone, $qtCc);
            if ($codGate['state'] === 'need_otp') {
                CodOtp::respondNeedOtp($codGate);
            }
        }
        $result = QuickTicket::sellCustomer($input, Auth::user());
        SeatWatch::booked((int) ($result['bookingId'] ?? 0));
        if ($codGate !== null) {
            CodOtp::stamp((int) ($result['bookingId'] ?? 0), $codGate);   // only an is_cod booking is marked
        }

        /* Passengers teach the bot too: what the one-click card proposed
           (`bot` = the pre-filled pickup / direction / party size) versus
           what was actually booked. Never blocks the sale. */
        if (is_array($in['bot'] ?? null) && TicketBot::enabled()) {
            try {
                TicketBot::feedback($in['bot'], [
                    'boarding'  => (string) $result['boarding'],
                    'direction' => (string) $result['direction'],
                    'seats'     => count((array) $result['seats']),
                ]);
            } catch (Throwable $e) {
                Logger::warning('TicketBot feedback (customer) failed', ['e' => $e->getMessage()]);
            }
        }

        /* 8 Oct 2026 (D4-03): the sale used to sign this browser in as the
           number typed on the card. A son booking for his mother, or one
           mistyped digit, then pulled that number's whole booking history
           into this phone and renamed the account. Now nobody is signed in:
           the new PNR is bound to THIS session instead, so the ticket
           screen's image / PDF, its verify page and the free undo work for
           this ticket and nothing else. "Save to my account" is the WhatsApp
           code (api/otp.php). No `user` key in the reply. */
        Auth::rememberOwnPnr((string) ($result['pnr'] ?? ''));
        unset($result['user']);
        /* tix1 (24 Dec 2026): the ad / campaign link that brought the buyer - the one-tap card never recorded it, only the
           seat-map checkout did (api/book.php). Never blocks the sale. */
        if (is_array($in['ad'] ?? null) && $in['ad'] !== []) {
            try {
                require_once INCLUDE_PATH . '/adattribution.php';
                AdAttribution::record((int) ($result['bookingId'] ?? 0), $in['ad']);
            } catch (Throwable $e) {
                Logger::warning('ad attribution failed (one-tap)', ['e' => $e->getMessage()]);
            }
        }
        /* ob1 (owner 5 Dec 2026): "auto send hos, navaye admin lai msg jaos" - the ticket did not
           leave on WhatsApp by itself: the office bell (and its ring) gets the name, number and PNR
           so someone forwards it by hand. Once per PNR. Switch quick_ticket_wa_alert_on. */
        if (empty($result['whatsapp']['sent']) && Settings::getBool('quick_ticket_wa_alert_on', true)) {
            try {
                require_once INCLUDE_PATH . '/adminalerts.php';
                $wpnr = (string) ($result['pnr'] ?? '');
                AdminAlerts::push('ticket_wa_unsent', '📲 WhatsApp गएन · Send ticket by hand · ' . $wpnr,
                    trim((string) ($result['name'] ?? '')) . ' · ' . ($qtCountry === 'NP' ? '+977 ' : '+91 ') . (string) ($result['phone'] ?? '')
                    . ' · ' . (string) ($result['route'] ?? '') . ' · ' . (string) ($result['dateLabel'] ?? '')
                    . ' — website one-tap ticket; WhatsApp did not go automatically.',
                    '/admin/booking-view.php?pnr=' . rawurlencode($wpnr), '📲', 'wa_unsent:' . $wpnr);
            } catch (Throwable $e) {
                Logger::warning('ob1 wa-unsent alert failed', ['e' => $e->getMessage()]);
            }
        }
        Response::success($result, 'Ticket issued. / टिकट जारी भयो।');
    }

    /* ------------------------------------------------------------------
     *  Staff door
     * ---------------------------------------------------------------- */
    if ($staff === null) {
        Response::unauthorized('Sign in as staff to use Quick Ticket. / Quick Ticket का लागि staff login गर्नुहोस्।');
    }
    if (!Auth::isSellingStaff()) {
        Response::forbidden('Your role can view tickets but not sell. / तपाईंको role ले टिकट बेच्न सक्दैन।');
    }
    // A desk issues tickets all day from one IP; still bounded.
    Security::requireRateLimit('quick_ticket', Security::clientIp(), 180, 300);

    if ($action === 'plan') {
        Response::success(QuickTicket::plan($opts));
    }

    if ($action === 'bot') {
        // QuickBot is the desk's ONE plan call now; with ai_bot_on OFF it still
        // parses the line and plans, it just brings no memory or patterns
        // (the response's `enabled` says so).
        Response::success(TicketBot::suggest([
            'text'      => Security::clean($in['text'] ?? '', 300),
            'name'      => Security::clean($in['name'] ?? '', 120),
            'phone'     => Security::clean($in['phone'] ?? '', 20),
            'country'   => Security::clean($in['country'] ?? '', 2),
            'seats'     => (int) ($in['seats'] ?? 0),
            'date'      => $opts['date'],
            'direction' => $opts['direction'],
            'boarding'  => $opts['boarding'],
            'gender'    => $opts['gender'],
            'pay'       => Security::clean($in['pay'] ?? '', 10),
            'lang'      => Security::clean($in['lang'] ?? '', 2),
            'prefer'    => $opts['prefer'],
        ], $staff));
    }

    /* ------------------------------------------------------------------
     *  QuickBot Passive Brain (7 Sep 2026) — what the night shift left.
     *
     *  Read-only for the desk: the queue, the requests that came in on
     *  their own, and the standing alerts. Confirming a card is not a new
     *  kind of sale — the desk sends the card's prefill straight back
     *  through `sell` with brainCard/brainDraft attached, so there is one
     *  sale path and one set of rules.
     * ---------------------------------------------------------------- */
    if ($action === 'brain_queue') {
        require_once INCLUDE_PATH . '/ticketbrain.php';
        $date = Security::isValidDate($opts['date']) ? $opts['date'] : date('Y-m-d');

        /* A counter agent may only ever see the passengers they sold
           themselves (Auth::bookingScopeAdminId is "an obligation to filter,
           not a hint"). Without this, one external SHG-NNN login could pull
           the whole company's passenger list — name, mobile, route, travel
           habits — out of the ready queue in a single POST. */
        $scope = Auth::bookingScopeAdminId();

        /* Standing intelligence is filtered by permission, not just by scope:
           revenue-against-target is an office number, and cancel_risk lists
           other customers' mobiles. Roles without dashboard.view / a company
           -wide booking view still get their own operational alerts. */
        $kinds = ['fill', 'demand_echo', 'departure'];
        if (Auth::can('dashboard.view')) {
            $kinds[] = 'revenue';
        }
        if ($scope === null && Auth::deskScopeCode() === null && Auth::can('bookings.view')) {
            $kinds[] = 'cancel_risk';
        }

        Response::success([
            'enabled'  => TicketBrain::enabled(),
            'ready'    => TicketBrain::ready(),
            'date'     => $date,
            // Cards carry a LIVE suggestion (bus, seat, fare) — never an
            // overnight snapshot of availability.
            'cards'    => TicketBrain::queue($date, (int) ($in['limit'] ?? 0), $staff, true, $scope),
            'drafts'   => TicketBrain::drafts(20, 'new', $scope),
            'alerts'   => TicketBrain::openAlerts($date, 12, $kinds),
            'pending'  => TicketBrain::pending($scope),
            'accuracy' => TicketBrain::accuracy(30),
        ]);
    }

    if ($action === 'brain_dismiss') {
        require_once INCLUDE_PATH . '/ticketbrain.php';
        $kind = Security::clean($in['kind'] ?? 'card', 10);
        $id   = (int) ($in['id'] ?? 0);
        if ($id < 1) {
            Response::invalid(['id' => 'Which card?']);
        }
        $adminId = (int) ($staff['id'] ?? 0);
        $ok = match ($kind) {
            'draft' => TicketBrain::resolveDraft($id, 'dismissed', null, $adminId),
            'alert' => TicketBrain::dismissAlert($id),
            default => TicketBrain::resolvePrediction($id, 'dismissed', null, $adminId),
        };
        Response::success(['ok' => $ok], $ok ? 'Cleared.' : 'Already handled.');
    }

    if ($action === 'sell') {
        $input = $opts + [
            'name'          => $in['name'] ?? '',
            'phone'         => $in['phone'] ?? '',
            'country'       => Security::clean($in['country'] ?? '', 2),
            'pay'           => Security::clean($in['pay'] ?? '', 10),
            'discountType'  => Security::clean($in['discountType'] ?? '', 10),
            'discountValue' => (float) ($in['discountValue'] ?? 0),
            'note'          => $in['note'] ?? '',
            'passengers'    => $in['passengers'] ?? null,
            'agentCode'     => Security::clean($in['agentCode'] ?? '', 20),
            // 16 Nov 2026 (P8-3f / P4-4d): the desk's extras; charged only behind their owner switches
            'luggagePieces' => (int) ($in['luggagePieces'] ?? 0),
            'infantCount'   => (int) ($in['infantCount'] ?? 0),
            /* 19 Nov 2026: "पैसा कहिले? · When will they pay" {when, amount?, date?, note?} -
               a note on a Cash sale only; BookingService::cashNoteClean() keeps what is real
               and it never confirms or changes a payment. */
            'cashNote'      => is_array($in['cashNote'] ?? null) ? $in['cashNote'] : null,
            'advance'       => is_scalar($in['advance'] ?? null) ? Security::clean((string) $in['advance'], 12) : '',   // app1226
            /* pro1 (24 Dec 2026): the one-tap card already sent what it showed (day, way, pickup, seats, fare); the desk door
               dropped it, so a fare changed while the card was open was sold silently at the new price. */
            'expect'        => is_array($in['expect'] ?? null) ? $in['expect'] : null,
        ];
        /* 5 Oct 2026 (owner): the agent is compulsory on Quick Ticket as well.
           The page already asks for it, but the server used to fall back to
           the company code silently when the browser check was skipped. An
           agent selling for himself is booked on his own code; "Other" still
           means a direct company sale. */
        if (trim((string) $input['agentCode']) === '' && !Auth::isCounterAgent()) {
            Response::invalid(['agentCode' => 'एजेन्ट छान्नुहोस् · Select the agent — required for every desk sale.']);
        }
        /* tkt (22 Dec 2026): a double tap / a retry after a lost answer gets the first ticket back */
        require_once INCLUDE_PATH . '/saleonce.php';
        $result = SaleOnce::run(
            (string) (is_string($in['idem'] ?? null) ? $in['idem'] : ''),
            (int) ($staff['id'] ?? 0),
            [mb_strtolower(trim((string) $input['name'])), normalisePhone((string) $input['phone']), (string) ($in['date'] ?? ''), (string) ($in['direction'] ?? '')],
            static fn(): array => QuickTicket::sell($input, $staff),
            /* chosen by the desk; never the berth numbers (a real retry is offered other berths) */
            [
                'seats' => (int) ($in['seats'] ?? 0), 'boarding' => mb_strtoupper(trim((string) $opts['boarding'])), 'pay' => $input['pay'],
                'disc' => $input['discountValue'] > 0 ? $input['discountType'] . ':' . $input['discountValue'] : '',
                'agent' => mb_strtoupper(trim((string) $input['agentCode'])), 'country' => strtoupper((string) $input['country']),
                'lug' => $input['luggagePieces'], 'inf' => $input['infantCount'],
            ] + ($input['advance'] !== '' ? ['adv' => $input['advance']] : [])
        );
        if (!empty($result['replayed'])) {
            Response::success($result, 'Ticket already issued. / टिकट पहिल्यै जारी भइसक्यो।');
        }
        if (!empty($in['viaWhatsapp'])) {
            BookingChannel::markWhatsappPnr((string) ($result['pnr'] ?? ''), 'ticked on Quick Ticket');
        }

        /* Outcome loop: what the bot proposed vs what was actually sold.
           Never blocks the sale — a failed write is logged and forgotten. */
        if (is_array($in['bot'] ?? null) && TicketBot::enabled()) {
            try {
                TicketBot::feedback($in['bot'], [
                    'name'      => (string) $result['name'],
                    'gender'    => $opts['gender'],
                    'boarding'  => (string) $result['boarding'],
                    'direction' => (string) $result['direction'],
                    'seats'     => count((array) $result['seats']),
                ]);
            } catch (Throwable $e) {
                Logger::warning('TicketBot feedback failed', ['e' => $e->getMessage()]);
            }
        }

        /* The card that predicted this sale is now spent. Marking it here —
           not in the nightly reconcile — links the exact booking and credits
           the desk that acted on it, which is what the accuracy figure is
           measured on. Never blocks the sale. */
        $brainCard  = (int) ($in['brainCard'] ?? 0);
        $brainDraft = (int) ($in['brainDraft'] ?? 0);
        if ($brainCard > 0 || $brainDraft > 0) {
            try {
                require_once INCLUDE_PATH . '/ticketbrain.php';
                $bookingId = ((int) ($result['bookingId'] ?? $result['id'] ?? 0)) ?: null;
                $adminId   = (int) ($staff['id'] ?? 0);
                if ($brainCard > 0) {
                    TicketBrain::resolvePrediction($brainCard, 'confirmed', $bookingId, $adminId);
                }
                if ($brainDraft > 0) {
                    TicketBrain::resolveDraft($brainDraft, 'confirmed', $bookingId, $adminId);
                }
            } catch (Throwable $e) {
                Logger::warning('TicketBrain resolve failed', ['e' => $e->getMessage()], 'brain');
            }
        }

        Response::success($result, 'Ticket issued. / टिकट जारी भयो।');
    }

    Response::invalid(['action' => 'Unknown action.']);
} catch (QuickTicketPlanChanged $e) {
    // The card is stale: hand the fresh plan back so the app re-renders it
    // and asks for one more tap instead of selling a bus never shown.
    // tix1: with the advance box and the cancellation line, as customer_plan sends it - without them the next tap
    // silently became a pay-on-bus sale.
    Response::error($e->getMessage(), 409, ['code' => 'plan_changed', 'plan' => ($action ?? '') === 'customer_sell' ? qt_customer_extras($e->plan) : $e->plan]);
} catch (QuickTicketAlreadyYours $e) {
    $mine = BookingService::detail($e->pnr);
    Response::error($e->getMessage(), 409, ['code' => 'yours', 'pnr' => $e->pnr, 'status' => (string) ($mine['status'] ?? ''),
        'customer' => $mine !== null ? shg_customer_payload($mine) : null]);
} catch (SaleAlreadyDone $e) {
    Response::error($e->getMessage(), 409, ['code' => 'already_sold', 'first' => $e->first]);
} catch (SaleBusy $e) {
    Response::error($e->getMessage(), 409, ['code' => 'sale_busy', 'age' => $e->age]);
} catch (SaleKeyUsed $e) {
    Response::error($e->getMessage(), 409, ['code' => 'key_used']);
} catch (PDOException $e) {
    // A database failure is a RuntimeException too — it must be logged and
    // answered generically, never shown to a passenger as raw SQL.
    Response::serverError($e);
} catch (RuntimeException $e) {
    // Rule refusals carry a desk-safe / passenger-safe bilingual message.
    Response::error($e->getMessage(), 409, ($action ?? '') === 'customer_sell' ? ['code' => 'refused', 'reason' => qt_reason($e->getMessage())] : []);
} catch (Throwable $e) {
    Response::serverError($e);
}
