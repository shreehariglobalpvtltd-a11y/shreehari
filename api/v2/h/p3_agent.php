<?php
/**
 * =====================================================================
 *  Part 3 (ag1, 3 Dec 2026): the agent / counter staff app.
 *  Switch api_v2_agent_on. Wraps the v1 services, copies no rule:
 *
 *    POST /agent/quick-ticket/plan   QuickTicket::plan          (read-only)
 *    POST /agent/quick-ticket/sell   QuickTicket::sell          (idem) + chosen seats
 *                                    held first with Seats::lock under the caller's
 *                                    lock token (BookingService::create claims them)
 *    POST /agent/quickbot            TicketBot::suggest         (read-only; an agent
 *                                    never sees another number's history)
 *    GET  /agent/passengers          ChalaniPng::departureMoney (the manifest; an
 *                                    agent = own sales only)
 *    GET|POST /agent/kyc             AgentWallet::profile / saveKycDoc
 *    GET  /agent/card                AgentPro::member + ApCard::signedUrl
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/p3_lib.php';
require_once INCLUDE_PATH . '/quickticket.php';

/** The desk's plan options, the v1 shape (api/quick-ticket.php $opts). */
function p3_qt_opts(array $in): array
{
    $prefer = p3_in($in, 'prefer');
    return [
        'direction' => Security::clean((string) (is_scalar($v = p3_in($in, 'direction')) ? $v : ''), 10),
        'date'      => Security::clean((string) (is_scalar($v = p3_in($in, 'date')) ? $v : ''), 10),
        'boarding'  => Security::clean((string) (is_scalar($v = p3_in($in, 'boarding')) ? $v : ''), 191),
        'seats'     => (int) (is_scalar($v = p3_in($in, 'seats')) ? $v : 1),
        'gender'    => Security::clean((string) (is_scalar($v = p3_in($in, 'gender')) ? $v : ''), 10),
        'prefer'    => array_values(array_filter(
            array_map(static fn($s): string => is_scalar($s) ? strtoupper(Security::clean((string) $s, 6)) : '', array_slice((array) ($prefer ?? []), 0, 6)),
            static fn(string $s): bool => $s !== '' && Security::isValidSeat($s)
        )),
    ];
}

/**
 * Seats the desk picked by number (deferred from Part 1): schedule_id + seat_numbers[].
 * null = let the plan choose, as v1 does.
 *
 * @return array{sid:int, seats:list<string>, mode:?string, date:string, direction:string}|null
 */
function p3_chosen(array $in): ?array
{
    $raw = p3_in($in, 'seat_numbers');
    if ($raw === null || $raw === '' || $raw === []) {
        return null;
    }
    if (!is_array($raw)) {
        ApiV2::fail('VALIDATION', ['seat_numbers' => 'A list of seat numbers, e.g. ["L3","L4"].']);
    }
    $seats = [];
    foreach ($raw as $s) {
        $s = is_scalar($s) ? strtoupper(Security::clean((string) $s, 10)) : '';
        if ($s === '' || !Security::isValidSeat($s)) {
            ApiV2::fail('VALIDATION', ['seat_numbers' => 'Not a seat number: ' . mb_substr((string) (is_scalar($s) ? $s : '?'), 0, 10)]);
        }
        $seats[$s] = true;
    }
    $seats = array_keys($seats);
    $max = BookingService::maxSeatsFor(true);
    if (count($seats) > $max) {
        ApiV2::fail('VALIDATION', ['seat_numbers' => 'At most ' . $max . ' seats in one sale.']);
    }
    $sid = (int) (is_scalar($v = p3_in($in, 'schedule_id')) ? $v : 0);
    if ($sid <= 0) {
        ApiV2::fail('VALIDATION', ['schedule_id' => 'Which bus? schedule_id is needed with seat_numbers.']);
    }
    try {
        $sched = Seats::scheduleById($sid);
    } catch (RuntimeException $e) {
        ApiV2::fail('NOT_FOUND', ['schedule_id' => 'No such departure.']);
    }
    $route = null;
    foreach (QuickTicket::routes() as $r) {
        if ((int) $r['id'] === (int) $sched['route_id']) {
            $route = $r;
            break;
        }
    }
    if ($route === null) {
        ApiV2::fail('SALE_REFUSED', ['schedule_id' => 'This bus is not on sale.'], 'This bus is not on sale. / यो बस बिक्रीमा छैन।', 'यो बस बिक्रीमा छैन।');
    }
    $coach = Seats::effectiveCoach($sched, $route);
    return ['sid' => $sid, 'seats' => $seats, 'mode' => $coach === 'sleeper' ? 'sharing' : null,
        'date' => (string) $sched['travel_date'], 'direction' => (string) $route['direction']];
}

/** The plan's options pinned to the chosen bus and berths. */
function p3_pin_opts(array $opts, array $ch): array
{
    $opts['date'] = $ch['date'];
    $opts['direction'] = $ch['direction'];
    $opts['seats'] = count($ch['seats']);
    $opts['prefer'] = $ch['seats'];
    return $opts;
}

/** Did the plan land on exactly the chosen bus and berths? */
function p3_plan_matches(array $plan, array $ch): bool
{
    $a = array_map('strval', (array) ($plan['seats'] ?? []));
    $b = $ch['seats'];
    sort($a);
    sort($b);
    return (int) ($plan['scheduleId'] ?? 0) === $ch['sid'] && $a === $b;
}

function v2_agentQuickPlan(array $ctx): array
{
    $in = ApiV2::body();
    p3_selling();
    $opts = p3_qt_opts($in);
    $ch = p3_chosen($in);
    if ($ch !== null) {
        $opts = p3_pin_opts($opts, $ch);
    }
    try {
        $plan = QuickTicket::plan($opts);
    } catch (PDOException $e) {
        throw $e;
    } catch (RuntimeException $e) {
        p3_refuse('SALE_REFUSED', $e);
    }
    return ['plan' => $plan, 'seats_match' => $ch !== null ? p3_plan_matches($plan, $ch) : null];
}

function v2_agentQuickSell(array $ctx): array
{
    $in = ApiV2::body();
    p3_selling();
    $staff = p3_staff();

    $opts = p3_qt_opts($in);
    $pay = strtolower(Security::clean((string) (is_scalar($v = p3_in($in, 'pay')) ? $v : ''), 10));
    if ($pay !== '' && !in_array($pay, ['cash', 'upi', 'esewa', 'bank'], true)) {
        ApiV2::fail('VALIDATION', ['pay' => 'cash, upi, esewa or bank.']);
    }
    $agentCode = Security::clean((string) (is_scalar($v = p3_in($in, 'agent_code', 'agentCode')) ? $v : ''), 20);
    /* v1 rule (5 Oct 2026, owner): the agent is compulsory on a desk sale; an agent selling is booked on its own code. */
    if (trim($agentCode) === '' && !Auth::isCounterAgent()) {
        ApiV2::fail('VALIDATION', ['agent_code' => 'एजेन्ट छान्नुहोस् · Select the agent — required for every desk sale.']);
    }
    $ch = p3_chosen($in);
    if ($ch !== null) {
        $opts = p3_pin_opts($opts, $ch);
    }
    $passengers = p3_in($in, 'passengers');
    $cashNote = p3_in($in, 'cash_note', 'cashNote');
    $expect = p3_in($in, 'expect');
    $input = $opts + [
        'name'          => (string) (is_scalar($v = p3_in($in, 'name')) ? $v : ''),
        'phone'         => (string) (is_scalar($v = p3_in($in, 'phone')) ? $v : ''),
        'country'       => Security::clean((string) (is_scalar($v = p3_in($in, 'country')) ? $v : ''), 2),
        'pay'           => $pay,
        'discountType'  => Security::clean((string) (is_scalar($v = p3_in($in, 'discount_type', 'discountType')) ? $v : ''), 10),
        'discountValue' => (float) (is_numeric($v = p3_in($in, 'discount_value', 'discountValue')) ? $v : 0),
        'note'          => (string) (is_scalar($v = p3_in($in, 'note')) ? $v : ''),
        'passengers'    => is_array($passengers) ? $passengers : null,
        'agentCode'     => $agentCode,
        'luggagePieces' => (int) (is_numeric($v = p3_in($in, 'luggage_pieces', 'luggagePieces')) ? $v : 0),
        'infantCount'   => (int) (is_numeric($v = p3_in($in, 'infant_count', 'infantCount')) ? $v : 0),
        'cashNote'      => is_array($cashNote) ? $cashNote : null,
        'expect'        => is_array($expect) ? $expect : null,
        /* chosen berths: sell() sells exactly these or refuses (no re-pick on a clash) */
        'exactSeats'    => $ch !== null ? ['scheduleId' => $ch['sid'], 'seats' => $ch['seats']] : null,
    ];

    $token = ApiV2::lockToken();
    $held = false;
    try {
        if ($ch !== null) {
            /* Hold the picked berths under THIS caller's lock token first: nobody else can take
               them now, BookingService::create() sees them as ours and claims them. */
            try {
                $lk = Seats::lock($ch['sid'], $ch['seats'], $token, false, $ch['mode']);
            } catch (PDOException $e) {
                throw $e;
            } catch (RuntimeException $e) {
                p3_refuse('SALE_REFUSED', $e);
            }
            $held = $lk['locked'] !== [];
            if ($lk['failed'] !== []) {
                ApiV2::fail('SEAT_TAKEN', ['seat_numbers' => implode(', ', $lk['failed'])]);
            }
            try {
                $plan = QuickTicket::plan($opts + ['sellerId' => (int) ($staff['id'] ?? 0)]);   // as sell() plans it
            } catch (PDOException $e) {
                throw $e;
            } catch (RuntimeException $e) {
                p3_refuse('SALE_REFUSED', $e);
            }
            if (!p3_plan_matches($plan, $ch)) {
                ApiV2::fail('SEAT_NOT_SELLABLE', ['seat_numbers' => 'The desk rules give ' . implode(', ', (array) ($plan['seats'] ?? []))
                    . ' on departure #' . (int) ($plan['scheduleId'] ?? 0) . ' (women-only berth, cabin gender or another bus).']);
            }
        }
        $res = QuickTicket::sell($input, $staff);
    } catch (ApiV2Error $e) {
        throw $e;
    } catch (QuickTicketPlanChanged $e) {
        ApiV2::fail('PLAN_CHANGED', ['expect' => 'Plan again: ' . $e->getMessage()]);
    } catch (PDOException $e) {
        throw $e;
    } catch (RuntimeException $e) {
        if ($ch !== null && QuickTicket::isSeatClash($e->getMessage())) {
            ApiV2::fail('SEAT_TAKEN', ['seat_numbers' => implode(', ', $ch['seats'])]);
        }
        p3_refuse('SALE_REFUSED', $e);
    } finally {
        if ($ch !== null && $held) {
            try {
                Seats::release($ch['sid'], $ch['seats'], $token, $ch['mode']);   // sold = claimed already; refused = free again
            } catch (Throwable $e) {
                Logger::warning('ag1 seat release failed: ' . $e->getMessage(), [], 'api');
            }
        }
    }

    $bid = (int) ($res['bookingId'] ?? 0);
    p3_audit_sale_ledger($bid, (string) ($res['pnr'] ?? ''), 'api.v2 quick sell');
    $seats = array_map('strval', (array) ($res['seats'] ?? []));
    $asChosen = null;
    if ($ch !== null) {
        $x = $seats;
        $y = $ch['seats'];
        sort($x);
        sort($y);
        $asChosen = $x === $y;
    }
    $wa = (array) ($res['whatsapp'] ?? []);
    return [
        'pnr' => (string) ($res['pnr'] ?? ''), 'ticket_number' => (string) ($res['ticketNumber'] ?? ''), 'booking_id' => $bid,
        'status' => (string) ($res['status'] ?? ''), 'is_cod' => (bool) ($res['isCod'] ?? false), 'payment_method' => (string) ($res['paymentMethod'] ?? ''),
        'name' => (string) ($res['name'] ?? ''), 'phone' => (string) ($res['phone'] ?? ''),
        'seats' => $seats, 'seats_as_chosen' => $asChosen,
        'total' => (float) ($res['total'] ?? 0), 'total_label' => (string) ($res['totalLabel'] ?? ''),
        'date' => (string) ($res['date'] ?? ''), 'date_label' => (string) ($res['dateLabel'] ?? ''), 'dep_time' => (string) ($res['depTime'] ?? ''),
        'route' => (string) ($res['route'] ?? ''), 'direction' => (string) ($res['direction'] ?? ''),
        'boarding' => (string) ($res['boarding'] ?? ''), 'boarding_name' => (string) ($res['boardingName'] ?? ''),
        'boarding_code' => (string) ($res['boardingCode'] ?? ''), 'boarding_time' => (string) ($res['boardingTime'] ?? ''),
        'image_url' => $res['imageUrl'] ?? null, 'pdf_url' => $res['pdfUrl'] ?? null, 'print_url' => $res['printUrl'] ?? null,
        'whatsapp' => ['sent' => (bool) ($wa['sent'] ?? false), 'to' => (string) ($wa['to'] ?? ''), 'link' => (string) ($wa['link'] ?? '')],
    ];
}

/**
 * QuickBot: the desk's one-line suggestion (TicketBot::suggest, rule-based, no paid AI call).
 * Read-only. The office / a counter gets the v1 desk view; an AGENT (booking scope) never
 * sees what another number's history filled in: those fields are blanked and the bus is
 * planned again without them.
 */
function v2_agentQuickBot(array $ctx): array
{
    $in = ApiV2::body();
    p3_selling();
    $staff = p3_staff();
    require_once INCLUDE_PATH . '/ticketbot.php';
    $opts = p3_qt_opts($in);
    $s = TicketBot::suggest([
        'text'      => Security::clean((string) (is_scalar($v = p3_in($in, 'text')) ? $v : ''), 300),
        'name'      => Security::clean((string) (is_scalar($v = p3_in($in, 'name')) ? $v : ''), 120),
        'phone'     => Security::clean((string) (is_scalar($v = p3_in($in, 'phone')) ? $v : ''), 20),
        'country'   => Security::clean((string) (is_scalar($v = p3_in($in, 'country')) ? $v : ''), 2),
        'seats'     => (int) (is_numeric($v = p3_in($in, 'seats')) ? $v : 0),
        'date'      => $opts['date'],
        'direction' => $opts['direction'],
        'boarding'  => $opts['boarding'],
        'gender'    => $opts['gender'],
        'pay'       => Security::clean((string) (is_scalar($v = p3_in($in, 'pay')) ? $v : ''), 10),
        'lang'      => Security::clean((string) (is_scalar($v = p3_in($in, 'lang')) ? $v : ''), 2),
        'prefer'    => $opts['prefer'],
    ], $staff);

    $fields = (array) ($s['fields'] ?? []);
    $prefill = (array) ($s['prefill'] ?? []);
    $plan = $s['plan'] ?? null;
    $planError = (string) ($s['planError'] ?? '');
    $reasons = (array) ($s['reasons'] ?? []);
    $desk = Auth::bookingScopeAdminId() === null;
    if (!$desk) {
        $hidden = false;
        foreach ($fields as $f => $d) {
            if (is_array($d) && ($d['source'] ?? '') === 'history') {
                $blank = $f === 'seats' ? 1 : ($f === 'gender' ? null : '');
                $fields[$f] = ['value' => $blank, 'source' => 'hidden', 'reason' => '', 'confidence' => 0.0, 'check' => false];
                if (array_key_exists($f, $prefill)) {
                    $prefill[$f] = $blank;
                }
                $hidden = true;
            }
        }
        $reasons = [];
        foreach ($fields as $d) {
            if (is_array($d) && !in_array($d['source'] ?? '', ['input', 'hidden'], true) && (string) ($d['reason'] ?? '') !== '') {
                $reasons[] = (string) $d['reason'];
            }
        }
        if ($hidden) {
            try {
                $plan = QuickTicket::plan([
                    'direction' => (string) ($prefill['direction'] ?? ''), 'date' => (string) ($prefill['date'] ?? ''),
                    'boarding' => (string) ($prefill['boarding'] ?? ''), 'seats' => max(1, (int) ($prefill['seats'] ?? 1)),
                    'gender' => $prefill['gender'] ?? null, 'prefer' => $opts['prefer'], 'customer' => false,
                    'phone' => (string) ($prefill['phone'] ?? ''),
                ]);
                $planError = '';
            } catch (PDOException $e) {
                throw $e;
            } catch (RuntimeException $e) {
                $plan = null;
                $planError = $e->getMessage();
            }
        }
    }
    $out = [
        'ok' => $plan !== null, 'learning' => (bool) ($s['enabled'] ?? false), 'parsed' => $s['parsed'] ?? null,
        'prefill' => $prefill, 'fields' => $fields, 'plan' => $plan, 'plan_error' => $planError,
        'reasons' => array_values(array_unique($reasons)), 'confidence' => (float) ($s['confidence'] ?? 0),
        'ladder' => (string) ($s['ladder'] ?? ''), 'missing' => (array) ($s['missing'] ?? []), 'ask' => $s['ask'] ?? null,
        'lang' => (string) ($s['lang'] ?? 'en'),
    ];
    if ($desk) {
        $out['duplicate'] = $s['duplicate'] ?? null;
        $out['same_as_last'] = $s['sameAsLast'] ?? null;
    }
    return $out;
}

/**
 * Passenger list: ?schedule_id= one bus, or ?date= every bus that day. An agent
 * (Auth::bookingScopeAdminId) gets only its own sales - the AGENT COPY of the chalani;
 * a counter / the office the whole bus (the manifest is shared, admin/manifest.php).
 */
function v2_agentPassengers(array $ctx): array
{
    require_once INCLUDE_PATH . '/chalanipng.php';
    $scope = Auth::bookingScopeAdminId();
    $q = $ctx['query'];
    $sid = (int) ($q['schedule_id'] ?? 0);
    $date = (string) ($q['date'] ?? '');
    $sids = [];
    if ($sid > 0) {
        if (!Database::exists('SELECT 1 FROM schedules WHERE id = :i', ['i' => $sid])) {
            ApiV2::fail('NOT_FOUND', ['schedule_id' => 'No such departure.']);
        }
        $sids = [$sid];
        $date = (string) Database::scalar('SELECT travel_date FROM schedules WHERE id = :i', ['i' => $sid], '');
    } elseif (Security::isValidDate($date)) {
        $sids = array_map('intval', array_column($scope !== null
            ? Database::fetchAll(
                "SELECT DISTINCT bl.schedule_id FROM booking_legs bl JOIN bookings b ON b.id = bl.booking_id
                  WHERE bl.travel_date = :d AND b.sold_by_admin_id = :a AND bl.schedule_id IS NOT NULL ORDER BY bl.schedule_id",
                ['d' => $date, 'a' => $scope])
            : Database::fetchAll("SELECT id AS schedule_id FROM schedules WHERE travel_date = :d AND status <> 'cancelled' ORDER BY id", ['d' => $date]),
            'schedule_id'));
    } else {
        ApiV2::fail('VALIDATION', ['schedule_id' => 'Give schedule_id or date (YYYY-MM-DD).']);
    }

    $buses = [];
    foreach (array_slice($sids, 0, 20) as $one) {
        $m = ChalaniPng::departureMoney($one, $scope, 'seat', (string) (Auth::deskScopeCode() ?? ''));
        $state = (array) ($m['state'] ?? []);
        $rows = [];
        foreach ((array) ($m['rows'] ?? []) as $r) {
            $bid = (int) ($r['booking_id'] ?? 0);
            $rows[] = [
                'pnr' => (string) $r['pnr'], 'seat' => (string) $r['seat_no'], 'name' => (string) $r['full_name'],
                'age' => $r['age'] !== null ? (int) $r['age'] : null, 'gender' => (string) ($r['gender'] ?? ''),
                'phone' => (string) ($r['contact_phone'] ?? ''), 'boarding' => (string) ($r['boarding_stop'] ?? ''),
                'drop' => (string) ($r['drop_stop'] ?? ''), 'status' => (string) ($r['booking_status'] ?? ''),
                'pay' => (string) ($state[$bid] ?? 'due'), 'is_cod' => (int) ($r['is_cod'] ?? 0) === 1,
                'boarded' => !empty($r['scanned_at']) || !empty($r['boarded_at']),
                'mine' => (int) ($r['sold_by_admin_id'] ?? 0) === p3_me($ctx),
            ];
        }
        $info = Database::fetch(
            "SELECT s.id, s.travel_date, COALESCE(s.dep_time_override, r.dep_time) AS dep_time, r.from_city, r.to_city
               FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :i", ['i' => $one]) ?? [];
        $buses[] = ['schedule_id' => $one, 'date' => (string) ($info['travel_date'] ?? ''), 'dep_time' => (string) ($info['dep_time'] ?? ''),
            'route' => trim((string) ($info['from_city'] ?? '') . ' → ' . (string) ($info['to_city'] ?? '')),
            'count' => count($rows), 'passengers' => $rows];
    }
    return ['date' => $date, 'own_sales_only' => !Auth::seesEveryone(), 'buses' => $buses];
}

/** @return array<string, mixed> */
function p3_kyc_view(int $id): array
{
    if (!AgentWallet::kycAvailable()) {
        return ['available' => false, 'status' => null];
    }
    $p = AgentWallet::profile($id);
    return [
        'available' => true,
        'status' => (string) ($p['kyc_status'] ?? 'none'),
        'note' => (string) ($p['kyc_note'] ?? ''),
        'doc1' => (string) ($p['kyc_doc_path'] ?? '') !== '',
        'doc2' => (string) ($p['kyc_doc2_path'] ?? '') !== '',
        'id_type' => (string) ($p['id_type'] ?? ''),
        'id_expires_on' => $p['id_expires_on'] ?? null,
        'verified_at' => $p['kyc_verified_at'] ?? null,
        'statuses' => AgentWallet::KYC_STATUSES,
    ];
}

function v2_agentKyc(array $ctx): array
{
    return p3_kyc_view(p3_me($ctx));
}

/** multipart/form-data: file (JPG / PNG / WEBP / PDF) + slot 1|2. The office verifies by hand. */
function v2_agentKycUpload(array $ctx): array
{
    $id = p3_me($ctx);
    if (!AgentWallet::kycAvailable()) {
        ApiV2::fail('FEATURE_OFF', [], 'KYC is not set up yet.');
    }
    $file = $_FILES['file'] ?? null;
    if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        ApiV2::fail('VALIDATION', ['file' => 'Choose a file (multipart field "file").']);
    }
    $in = ApiV2::body();
    $slot = (string) (is_scalar($v = p3_in($in, 'slot')) ? $v : '1') === '2' ? '2' : '1';
    try {
        AgentWallet::saveKycDoc($id, $file, $slot);
    } catch (PDOException $e) {
        throw $e;
    } catch (RuntimeException $e) {
        p3_refuse('REQUEST_REFUSED', $e, ['file' => 'Not saved.']);
    }
    return p3_kyc_view($id) + ['saved_slot' => $slot];
}

/** The member's own ID card: signed image links (24 h), the public verify page and the share card. */
function v2_agentCard(array $ctx): array
{
    $id = p3_me($ctx);
    require_once INCLUDE_PATH . '/agentpro.php';
    require_once INCLUDE_PATH . '/agentpro-card.php';
    if (!AgentPro::available()) {
        ApiV2::fail('FEATURE_OFF', [], 'ID cards are not set up yet.');
    }
    $m = AgentPro::member($id);
    if ($m === null) {
        ApiV2::fail('NOT_FOUND');
    }
    $ttl = 86400;
    $cards = [];
    foreach (ApCard::SIDES as $side) {
        $cards[$side] = ApCard::signedUrl($id, $side, $ttl);
    }
    $tok = (string) ($m['cardToken'] ?? '');
    return [
        'id_no' => (string) ($m['idNo'] ?? ''), 'name' => (string) ($m['name'] ?? ''), 'role' => (string) ($m['roleKey'] ?? ''),
        'role_label' => (string) ($m['roleLabel'] ?? ''), 'status' => (string) ($m['status'] ?? ''), 'card_status' => (string) ($m['cardStatus'] ?? ''),
        'valid_until' => (string) ($m['validUntil'] ?? ''), 'issued' => (string) ($m['cardIssued'] ?? ''),
        'has_photo' => (string) ($m['photo'] ?? '') !== '',
        'cards' => $cards, 'pdf' => ApCard::signedUrl($id, 'pdf', $ttl), 'links_expire_in' => $ttl,
        'verify_url' => $tok !== '' ? appUrl('id.php?c=' . rawurlencode($tok)) : null,
        'share_url' => $tok !== '' ? appUrl('c.php?u=' . rawurlencode($tok)) : null,
    ];
}
