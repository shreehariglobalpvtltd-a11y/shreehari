<?php
/**
 * includes/posact.php - what the ticket POS may do to ONE ticket or ONE bus (tl1, 27 Dec 2026; the door is api/pos-act.php).
 * The rules are the panel's own: money = OpsHub::markPaid, seat = Seats::transferSeat, cancel = BookingService::cancel /
 * cancelSeat or the office request, photo = PassengerDocs / attachScreenshot, gate = ScanGate + markBoarded. This file only
 * asks the same permission questions as admin/booking-view.php, admin/manifest.php and admin/scan.php and words the answer.
 * No amount ever comes from the device: every rupee here is read from the database.
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

foreach (['boarding', 'counterdesk', 'advancepay', 'opshub', 'ticketactions', 'ticketsync', 'ticketedit', 'passengerdocs', 'paymentrisk', 'chalanistrip', 'tripnotify', 'tripstatus', 'scangate', 'slip80', 'buslink', 'buswhere'] as $f) {
    if (is_file(INCLUDE_PATH . '/' . $f . '.php')) {
        require_once INCLUDE_PATH . '/' . $f . '.php';
    }
}

/** A refusal the person at the counter may read. */
final class PosActRefused extends RuntimeException
{
    public function __construct(string $message, public readonly int $http = 422)
    {
        parent::__construct($message);
    }
}

final class PosAct
{
    /** the POS button => [the name OpsHub knows (tickHolder: Cash = office, the rest = online), what the person reads] */
    private const MODES = ['cash' => ['Cash', 'नगद · Cash'], 'upi' => ['UPI', 'UPI'], 'esewa' => ['eSewa', 'eSewa'], 'bank' => ['Bank', 'बैंक · Bank']];
    private const NOTE_MAX = 255;   // bookings.admin_note
    private const LIVE = ['pending', 'confirmed'];

    private function __construct() {}

    /* ---------------- finding the ticket ---------------- */

    /** A ticket this person may handle. Somebody else's reads as "not found": saying it exists is itself a disclosure. */
    public static function booking(mixed $pnr): array
    {
        $p = strtoupper(trim(is_scalar($pnr) ? (string) $pnr : ''));
        $b = Security::isValidPnr($p) ? BookingService::findByPnr($p) : null;
        if ($b === null || !TicketActions::mayHandle($b)) {
            throw new PosActRefused('टिकट भेटिएन · Ticket not found', 404);
        }
        return $b;
    }

    /** The engine speaks English; the counter reads Nepali first. */
    public static function nepali(string $m): string
    {
        if (preg_match('/\p{Devanagari}/u', $m) === 1) {
            return $m;
        }
        $ne = match (true) {
            str_contains($m, 'just been taken')          => 'त्यो सिट भर्खर बिक्यो, अर्को छान्नुहोस्',
            str_contains($m, 'currently booking')        => 'त्यो सिट अरूले भर्खर छान्दैछ, अर्को छान्नुहोस्',
            str_contains($m, 'out of service'), str_contains($m, 'reserved for staff'), str_contains($m, 'do not exist') => 'त्यो सिट बिक्रीको होइन, अर्को छान्नुहोस्',
            preg_match('/women|female|male|gender/i', $m) === 1 => 'महिला / पुरुष सिटको नियमले मिल्दैन',
            str_contains($m, 'already cancelled')        => 'यो टिकट पहिल्यै रद्द भइसक्यो',
            preg_match('/\bfiles?\b|image|upload/i', $m) === 1 => 'फोटो राख्न मिलेन (JPG, PNG, WEBP वा PDF)',
            default                                      => 'यो काम भएन',
        };
        return $ne . ' · ' . $m;
    }

    private static function fresh(array $b): array
    {
        return Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => (int) $b['id']]) ?? $b;
    }

    private static function who(array $staff): string
    {
        return (string) (($staff['full_name'] ?? '') ?: ($staff['username'] ?? ('#' . (int) $staff['id'])));
    }

    private static function mode(array $b): string
    {
        return (string) (($b['booking_mode'] ?? '') ?: 'sharing');
    }

    /** @return list<array<string,mixed>> the buses of this ticket, the way out first */
    private static function legs(array $b): array
    {
        return Database::fetchAll(
            'SELECT l.id, l.schedule_id AS sid, l.leg_type, l.travel_date, COALESCE(s.dep_time_override, r.dep_time) AS dep_time, r.from_city, r.to_city FROM booking_legs l
               JOIN schedules s ON s.id = l.schedule_id JOIN routes r ON r.id = s.route_id WHERE l.booking_id = :b ORDER BY l.leg_type = \'outbound\' DESC, l.id',
            ['b' => (int) $b['id']]
        );
    }

    /** @return list<array{seat_no:string,schedule_id:int}> */
    private static function seatRows(array $b): array
    {
        return Database::fetchAll('SELECT seat_no, schedule_id FROM booking_seats WHERE booking_id = :b AND released_at IS NULL ORDER BY id', ['b' => (int) $b['id']]);
    }

    private static function label(string $seat, int $sid, array $b): string
    {
        return $seat === '' ? '' : Seats::displayLabel($seat, $sid > 0 ? Seats::coachForSchedule($sid) : 'sleeper', self::mode($b));
    }

    /**
     * Fare, money in, money still to take (INR; a Nepal sale's own rupees are in `text`). The office's "Mark due" on a
     * settled ticket counts as due, as on the chalani.
     */
    private static function money(array $b): array
    {
        $bid   = (int) $b['id'];
        $total = round((float) $b['total_amount'], 2);
        $paid  = AdvancePay::verified($bid);
        $live  = in_array((string) $b['status'], self::LIVE, true);
        $tick  = OpsHub::collections([$bid])[$bid] ?? null;
        $off   = $live && $paid > 0 && $total - $paid <= 0.009 && $tick !== null && (string) $tick['status'] === 'due';   // an advance that is in stays in: only its balance is due
        $due   = !$live ? 0.0 : ($off ? $total : max(0.0, round($total - $paid, 2)));
        $say   = static fn(float $v): string => Ticket::money($b, $v);
        return ['total' => $total, 'paid' => $off ? 0.0 : $paid, 'due' => $due, 'cur' => 'INR', 'text' => ['total' => $say($total), 'paid' => $say($off ? 0.0 : $paid), 'due' => $say($due)], 'marked' => $off];
    }

    /* ---------------- GET ?pnr= ---------------- */

    public static function card(array $b): array
    {
        $bid   = (int) $b['id'];
        $legs  = array_column(self::legs($b), null, 'id');
        $first = $legs !== [] ? reset($legs) : null;
        $party = [];
        $name  = '';
        foreach (Database::fetchAll('SELECT id, leg_id, seat_no, full_name, is_primary, boarded_at FROM booking_passengers WHERE booking_id = :b ORDER BY is_primary DESC, id', ['b' => $bid]) as $p) {
            $leg     = $legs[(int) $p['leg_id']] ?? $first;
            $sid     = (int) ($leg['sid'] ?? 0);
            $name    = $name !== '' ? $name : (string) $p['full_name'];
            $party[] = ['pax' => (int) $p['id'], 'name' => (string) $p['full_name'], 'seat' => (string) $p['seat_no'], 'label' => self::label((string) $p['seat_no'], $sid, $b), 'on' => !empty($p['boarded_at']), 'sid' => $sid, 'date' => (string) ($leg['travel_date'] ?? '')];
        }
        $m     = self::money($b);
        $l     = TicketActions::links($b);
        $share = ['url' => $l['share'] ?? '', 'text' => $l['text'] ?? '', 'wa' => $l['wa'] ?? '', 'png' => $l['png'] ?? '', 'pdf' => $l['pdf'] ?? '', 'track' => ''];
        if ($l !== null && $first !== null && class_exists('BusLink') && self::familyLink()) {
            $share['track'] = BusLink::url((int) $first['sid'], 'p');
        }
        /* st1: for the family: the bus, how many travel and the news of the journey, never the ticket's own files */
        if ($share['track'] !== '' && in_array((string) $b['status'], self::LIVE, true)) {
            $share['family'] = implode("\n", ['🚌 ' . Settings::getString('company_name', APP_NAME), $name . (count($party) > 1 ? ' +' . (count($party) - 1) : '') . ' को बस कहाँ पुग्यो, यहाँ हेर्नुहोस् · Follow the journey', Ticket::trackUrl((string) $b['pnr'])]);
        }
        $stop  = self::moveStop($b, (int) ($first['sid'] ?? 0));
        $kinds = self::photoKinds();
        return [
            'id' => $bid, 'pnr' => (string) $b['pnr'], 'status' => (string) $b['status'], 'name' => $name,
            'phone' => isPlaceholderPhone((string) $b['contact_phone']) ? '' : (string) $b['contact_phone'],
            'addr' => (string) ($b['contact_address'] ?? ''),
            'note' => self::mayReadNote($b) ? trim((string) ($b['admin_note'] ?? '')) : '',   // internal remarks: not an agent's to read (booking-view)
            'ref' => (string) Database::scalar("SELECT utr_number FROM payments WHERE booking_id = :b AND COALESCE(utr_number, '') <> '' ORDER BY id DESC LIMIT 1", ['b' => $bid], ''),
            'party' => $party, 'money' => $m, 'share' => $share, 'photos' => self::photos($b), 'photoKinds' => $kinds,
            'can' => [
                'pay'    => OpsHub::canTick() && $m['due'] > 0.009 && self::payStop($b, $m) === '',
                'move'   => $stop === '',
                'cancel' => in_array((string) $b['status'], self::LIVE, true) && Auth::mayCancelBooking($b),
                'edit'   => in_array((string) $b['status'], self::LIVE, true) && self::editStop($b) === '',
                'note'   => self::noteStop($b) === '',
                'photo'  => $kinds !== [] && in_array((string) $b['status'], self::LIVE, true),
                'board'  => self::mayScan($b) && self::plainBoard($chk = self::gate($b)),
            ],
            'moveWhy' => $stop, 'cancelAsk' => self::cancelIsRequest(), 'boardNeeds' => self::needs($chk ?? self::gate($b)),
        ];
    }

    /* ---------------- GET ?bus= , newlink ---------------- */

    /** Where the bus is, and its links. The driver's one shows passengers, so only whoever may export the chalani gets it. */
    public static function bus(int $sid): array
    {
        $s = self::trip($sid);
        return ['where' => BusWhere::of($sid), 'links' => self::links($s)];
    }

    private static function trip(int $sid): array
    {
        $s = $sid > 0 ? Database::fetch('SELECT s.id, s.travel_date, r.from_city, r.to_city FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :i', ['i' => $sid]) : null;
        if ($s === null) {
            throw new PosActRefused('बस भेटिएन · Bus not found', 404);
        }
        if (!class_exists('BusLink') || !class_exists('BusWhere')) {
            throw new PosActRefused('यो सुविधा server मा तयार छैन · Not ready on the server', 503);
        }
        return $s;
    }

    /** Not while the office has paused public tracking: the link would only say so. */
    private static function familyLink(): bool
    {
        return BusLink::mayMake('p') && WhereIs::linksOn();
    }

    private static function links(array $s): array
    {
        $sid  = (int) $s['id'];
        $head = '🚌 ' . Settings::getString('company_name', APP_NAME);
        $trip = $s['from_city'] . ' → ' . $s['to_city'] . ' · ' . formatDate((string) $s['travel_date']);
        $say  = static fn(string $url, string $line): array => ['url' => $url, 'text' => implode("\n", [$head, $line, $trip, $url])];
        return [
            'p' => self::familyLink() ? $say(BusLink::url($sid, 'p'), 'बस कहाँ पुग्यो, यहाँ हेर्नुहोस् · See where the bus is') : null,
            'c' => BusLink::mayMake('c') ? $say(BusLink::url($sid, 'c'), 'ड्राइभर / सहयोगीलाई मात्र: यात्रु र सिट। यात्रा सुरु गर्दा यो खोलेर 📍 यात्रा सुरु थिच्नुहोस्, बसको ठाउँ आफैं जान्छ। अरूलाई नपठाउनुहोस् · Driver and helper only: open it and press Start, do not forward') : null,
        ];
    }

    /** Every older link of this bus stops working - for the whole office, so never an agent. */
    public static function newLink(int $sid): array
    {
        $s = self::trip($sid);
        if (!BusLink::mayMake('c')) {
            throw new PosActRefused('नयाँ लिङ्क अफिस / काउन्टरले मात्र बनाउँछ · Only the office or a counter makes a new link', 403);
        }
        BusLink::rotate($sid);                                                // writes its own audit row
        return self::links($s);
    }

    /* ---------------- pay ---------------- */

    /** Why the balance cannot be taken here ('' = it can). */
    private static function payStop(array $b, array $m): string
    {
        if (!in_array((string) $b['status'], self::LIVE, true)) {
            return 'यो टिकट चालु छैन, पैसा लिनु पर्दैन · This ticket is not active, nothing to collect';
        }
        $p = Database::fetch('SELECT status FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => (int) $b['id']]);
        $s = (string) ($p['status'] ?? '');
        if ($m['marked'] && $s === 'verified') {
            return '';                                                        // the office's "Mark due", taken back by a tick
        }
        $open = (int) $b['is_cod'] === 1 ? in_array($s, ['cod_pending', 'pending'], true) : ($s === 'pending' && (string) $b['status'] === 'pending');
        return $open ? '' : 'यो टिकटको भुक्तानी Payments पेजबाट मिलाउनुहोस् · Settle this one on the Payments page';
    }

    /** UTR / transaction id: letters, digits and - _ / . only, 40 at most. */
    private static function cleanRef(string $ref): string
    {
        return mb_substr(trim((string) preg_replace('/[^\p{L}\p{M}\p{N}\-_\/. ]+/u', '', Security::clean($ref, 120))), 0, 40);
    }

    /** The staff-typed reference rules of booking-view (bv_staff_utr_check); here a repeat is refused, not overridden. */
    private static function refStop(string $ref, int $bid): string
    {
        if ($ref === '') {
            return '';
        }
        if (PaymentRisk::isIciciRef($ref)) {
            return PaymentRisk::ICICI_REF_REFUSED;
        }
        $hit = PaymentRisk::utrElsewhere($ref, $bid);
        return $hit['kind'] === '' ? '' : 'यो UTR ' . $hit['pnr'] . ' मा प्रयोग भइसक्यो। फेरि हेर्नुहोस्, साँच्चै एउटै हो भने बुकिङ पेजबाट गर्नुहोस् · This UTR is already on ' . $hit['pnr'] . '. If it really is one payment, use the booking page.';
    }

    /**
     * Take the WHOLE balance, once. A second press, or a retry after a lost answer, is told "already paid": the state is read
     * again under a lock of this booking, so two counters pressing together collect one time.
     */
    public static function pay(array $b, string $mode, string $ref, array $staff): array
    {
        if (!OpsHub::canTick()) {
            throw new PosActRefused('पैसा अफिस / काउन्टरले मात्र बुझ्छ · Only the office or a counter takes the balance', 403);
        }
        if (!isset(self::MODES[$mode])) {
            throw new PosActRefused('नगद, UPI, eSewa वा बैंक छान्नुहोस् · Choose how it was paid');
        }
        [$known, $words] = self::MODES[$mode];
        $bid  = (int) $b['id'];
        $ref  = self::cleanRef($ref);
        $lock = 'posact_pay_' . $bid;
        if ((int) Database::scalar('SELECT GET_LOCK(:n, 10)', ['n' => $lock], 0) !== 1) {
            throw new PosActRefused('यही टिकटको पैसा अर्को ठाउँबाट लिँदैछ, एकछिनपछि हेर्नुहोस् · This ticket is being paid elsewhere, look again in a moment', 409);
        }
        try {
            $b = self::fresh($b);
            $m = self::money($b);
            if (in_array((string) $b['status'], self::LIVE, true) && $m['due'] <= 0.009) {
                if ($m['paid'] <= 0.009) {
                    throw new PosActRefused('तिर्न बाँकी केही छैन · Nothing is due');
                }
                return ['already' => true, 'amount' => 0.0, 'mode' => $mode, 'ref' => '', 'booking' => $b, 'message' => 'पैसा पहिल्यै आइसकेको छ, फेरि नलिनुहोस् · Already paid (' . $m['text']['paid'] . ')'];
            }
            $why = self::payStop($b, $m) ?: ($mode !== 'cash' ? self::refStop($ref, $bid) : '');
            if ($why !== '') {
                throw new PosActRefused($why);
            }
            $ids    = static fn(): array => array_map('intval', array_column(Database::fetchAll("SELECT id FROM payments WHERE booking_id = :b AND status = 'verified'", ['b' => $bid]), 'id'));
            $before = $ids();
            $undo   = self::nameWay($b, $mode, $ref);
            try {
                $r = OpsHub::markPaid($bid, $known, $m['marked'] ? $m['due'] : null, 'POS' . ($ref !== '' ? ' · ' . $ref : ''), $staff);
            } catch (Throwable $e) {
                $undo();
                if ($e instanceof PaymentRiskGate) {                          // its checks (bank statement, a written reason) are asked on the panel, never skipped here
                    throw new PosActRefused('वेबसाइटको बुकिङ हो, Payments पेजमा जाँचेर पक्का गर्नुहोस् · A website booking: check and approve it on the Payments page. ' . $e->getMessage(), 409);
                }
                throw $e;
            }
            if (!$r['ok']) {
                throw new PosActRefused('जोखिम धेरै: पहिलो स्वीकृति भयो, दोस्रो व्यक्तिले Payments मा गर्नुपर्छ · ' . $r['msg'], 409);
            }
            $b    = self::fresh($b);
            $left = self::money($b);
            if ($left['due'] > 0.009) {
                Logger::error('POS pay: still due after the tick', ['pnr' => $b['pnr'], 'due' => $left['due']]);
                throw new PosActRefused('पैसा पूरा मिलेन, Payments पेजमा हेर्नुहोस् · Not settled in full, look on the Payments page', 409);
            }
            $new = array_values(array_diff($ids(), $before));
            if (!$m['marked'] && !self::settledHere($new, (int) $staff['id'])) {
                /* the office pressed on another page between our look and the engine's lock: its money, its row */
                Logger::warning('POS pay: settled elsewhere in the same moment', ['pnr' => $b['pnr'], 'by' => (int) $staff['id'], 'mode' => $mode]);
                return ['already' => true, 'amount' => 0.0, 'mode' => $mode, 'ref' => '', 'booking' => $b, 'message' => 'यो पैसा भर्खर अर्को ठाउँबाट लिइयो, फेरि नलिनुहोस् (लिइसक्नुभएको भए फिर्ता दिनुहोस्) · Just paid elsewhere (' . $left['text']['paid'] . '), do not take it again'];
            }
            if ($ref !== '' && $mode !== 'cash' && $new !== []) {
                self::storeRef(max($new), $ref, $b, $staff);                  // only the row this press settled, never an older one
            }
            return ['already' => false, 'amount' => $m['due'], 'mode' => $mode, 'ref' => $ref, 'booking' => $b, 'message' => '✅ ' . $m['text']['due'] . ' लियो (' . $words . ') · Paid in full'];
        } finally {
            Database::scalar('SELECT RELEASE_LOCK(:n)', ['n' => $lock], 0);
        }
    }

    /**
     * A website booking nobody has paid carries the way the passenger ONCE chose. Paid at the counter, its open row must say how
     * it really came in (cash is not "online" money), with the reference the risk check reads. With a proof already sent it is a
     * claim to be checked, not counter money.
     * @return callable():void puts the row back when the payment is then refused
     */
    private static function nameWay(array $b, string $mode, string $ref): callable
    {
        $none = static function (): void {};
        $cod  = (int) $b['is_cod'] === 1;
        $p    = Database::fetch("SELECT id, method, mode, utr_number FROM payments WHERE booking_id = :b AND status IN ('pending', 'cod_pending') ORDER BY id DESC LIMIT 1", ['b' => (int) $b['id']]);
        if ($p === null || (!$cod && (string) $b['status'] !== 'pending')) {
            return $none;
        }
        if (trim((string) $p['utr_number']) !== '' || (!$cod && Database::exists('SELECT 1 FROM payment_screenshots WHERE booking_id = :b', ['b' => (int) $b['id']]))) {
            if ($mode === 'cash') {
                throw new PosActRefused('यात्रुले अनलाइन तिरेको प्रमाण पठाएका छन्, पहिले Payments मा जाँच्नुहोस् · An online payment proof is waiting, check Payments first', 409);
            }
            return $none;
        }
        if ($cod) {
            return $none;                                                     // settleCod() writes who holds a boarding balance itself
        }
        $was = ['method' => $p['method'], 'mode' => $p['mode'], 'utr_number' => $p['utr_number']];
        $now = ['method' => $mode, 'mode' => $mode === 'cash' ? 'offline' : 'utr', 'utr_number' => $mode !== 'cash' && $ref !== '' ? $ref : $p['utr_number']];
        if ($was === $now) {
            return $none;
        }
        Database::update('payments', $now, 'id = :i', ['i' => (int) $p['id']]);
        Logger::audit('payment.edit', 'payment', (string) $p['id'], $was, $now, 'Paid at the counter on ' . $b['pnr'] . ' (POS)');
        return static function () use ($p, $was, $now, $b): void {
            if (Database::update('payments', $was, "id = :i AND status = 'pending'", ['i' => (int) $p['id']]) > 0) {
                Logger::audit('payment.edit', 'payment', (string) $p['id'], $now, $was, 'Put back, the payment was refused on ' . $b['pnr'] . ' (POS)');
            }
        };
    }

    /** Did THIS press settle the rows that turned verified while it ran? markPaid() says ok for a balance somebody else had just taken. */
    private static function settledHere(array $new, int $me): bool
    {
        return $new !== [] && Database::exists("SELECT 1 FROM payments WHERE id IN (" . implode(',', array_map('intval', $new)) . ") AND verified_by = :a AND admin_note LIKE '%Chalani tick%'", ['a' => $me]);
    }

    private static function storeRef(int $payId, string $ref, array $b, array $staff): void
    {
        $was = Database::fetch('SELECT utr_number, admin_note FROM payments WHERE id = :i', ['i' => $payId]) ?? [];
        $old = trim((string) ($was['utr_number'] ?? ''));
        if ($old === $ref) {
            return;
        }
        /* the passenger's own claim on the row stays; what the counter typed goes beside it */
        $set = $old === '' ? ['utr_number' => $ref] : ['admin_note' => BookingService::appendNote((string) ($was['admin_note'] ?? ''), 'POS ref ' . $ref)];
        Database::update('payments', $set, 'id = :i', ['i' => $payId]);
        Logger::audit('payment.edit', 'payment', (string) $payId, array_intersect_key($was, $set), $set, 'Reference typed at the POS on ' . $b['pnr'] . ' by admin #' . (int) $staff['id']);
    }

    /* ---------------- move ---------------- */

    /** Why this ticket's berth cannot be changed here ('' = it can). */
    private static function moveStop(array $b, int $sid): string
    {
        if (!in_array((string) $b['status'], self::LIVE, true)) {
            return 'यो टिकट चालु छैन · This ticket is not active';
        }
        if (!Auth::mayEditField($b, 'seat')) {
            return 'सिट सार्ने अनुमति छैन, अफिसलाई भन्नुहोस् · Your login may not move seats, ask the office';
        }
        if ($sid <= 0) {
            return 'यो टिकटमा बस छैन · This ticket has no bus';
        }
        /* a private cabin is stored as ONE label for two beds: "L4" there is beds L7+L8, not the berth L4 the board shows */
        if (self::mode($b) !== 'sharing' && Seats::coachForSchedule($sid) === 'sleeper') {
            return 'निजी क्याबिनको टिकट हो, दुई बेड सँगै सर्छ। बुकिङ पेजबाट सार्नुहोस् · A private cabin (two beds together): move it on the booking page';
        }
        $has = array_column(self::seatRows($b), 'seat_no');                   // transferSeat finds the passenger by the seat's name alone
        if (count($has) !== count(array_unique($has))) {
            return 'जाने र फर्किने दुवैमा एउटै सिट छ, अफिसबाट सार्नुहोस् · The same seat both ways: the office moves this one';
        }
        $t = TripStatus::editableFor($sid);
        return ($t['editable'] ?? false) || Auth::isSuperadmin() ? '' : 'बस ' . ($t['label'] ?? 'closed') . ', अब सिट सार्न मिल्दैन · The trip is closed for seat changes';
    }

    /** cs2: two sold berths change places (Seats::swapSeats). Both tickets must be ones this person may move. */
    public static function swap(array $a, array $b, int $sid, array $in, array $staff): array
    {
        foreach ([$a, $b] as $t) {
            if (!in_array($sid, array_map(static fn(array $l): int => (int) $l['sid'], self::legs($t)), true)) {
                throw new PosActRefused('यो टिकट त्यो बसको होइन · This ticket is not on that bus');
            }
            $why = self::moveStop($t, $sid);
            if ($why !== '') {
                throw new PosActRefused($why, Auth::mayEditField($t, 'seat') ? 422 : 403);
            }
        }
        foreach ([['paxA', $a], ['paxB', $b]] as [$k, $t]) {
            if (!Database::exists('SELECT 1 FROM booking_passengers WHERE id = :p AND booking_id = :b', ['p' => (int) ($in[$k] ?? 0), 'b' => (int) $t['id']])) {
                throw new PosActRefused('यात्रु मिलेन, फेरि छान्नुहोस् · Choose the passengers again');
            }
        }
        $coach = Seats::coachForSchedule($sid);
        try {
            $r = Seats::swapSeats($sid, (int) $in['paxA'], (string) ($in['seatA'] ?? ''), (int) $in['paxB'], (string) ($in['seatB'] ?? ''), $coach, (int) $staff['id']);
        } catch (PDOException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            $m = explode(' / ', $e->getMessage(), 2);
            throw new PosActRefused(trim($m[1] ?? $m[0]));
        }
        $l = static fn(string $s): string => Seats::displayLabel($s, $coach, 'sharing');
        return ['already' => $r['already'], 'tickets' => array_map(static fn(array $t): array => ['pnr' => (string) $t['pnr'], 'slip' => self::slip(self::fresh($t), $staff)], $a['id'] === $b['id'] ? [$a] : [$a, $b]),
            'message' => '✅ ' . $r['a']['name'] . ' → ' . $l($r['a']['to']) . ', ' . $r['b']['name'] . ' → ' . $l($r['b']['to'])];
    }

    /** The one seat move of the POS: api/pos-move.php (the board) and api/pos-act.php both come here. */
    public static function move(array $b, int $sid, string $from, string $to, array $staff): array
    {
        $from = strtoupper(trim($from));
        $to   = strtoupper(trim($to));
        if (!in_array($sid, array_map(static fn(array $l): int => (int) $l['sid'], self::legs($b)), true)) {
            throw new PosActRefused('यो टिकट त्यो बसको होइन · This ticket is not on that bus');
        }
        $why = self::moveStop($b, $sid);
        if ($why !== '') {
            throw new PosActRefused($why, Auth::mayEditField($b, 'seat') ? 422 : 403);
        }
        if (!Security::isValidSeat($to) || !Security::isValidSeat($from)) {
            throw new PosActRefused('सिट मिलेन · Unknown seat');
        }
        $here = static fn(): array => array_column(array_filter(self::seatRows($b), static fn(array $r): bool => (int) $r['schedule_id'] === $sid), 'seat_no');
        $say  = static fn(string $s): string => self::label($s, $sid, $b);
        /* the answer to a move that went through was lost: it is already where it should be */
        $done = static function () use ($here, $from, $to, $b, $staff, $say): ?array {
            $at = $here();
            return !in_array($from, $at, true) && in_array($to, $at, true) && Database::exists("SELECT 1 FROM audit_logs WHERE action = 'booking.seat_change' AND entity_id = :p AND actor_id = :a AND old_value LIKE :f AND new_value LIKE :t AND created_at > NOW() - INTERVAL 10 MINUTE",
                ['p' => (string) $b['pnr'], 'a' => (int) $staff['id'], 'f' => '%"' . $from . '"%', 't' => '%"' . $to . '"%'])
                ? ['already' => true, 'from' => $from, 'to' => $to, 'label' => $say($to), 'booking' => self::fresh($b), 'message' => 'सिट पहिल्यै सरिसक्यो: ' . $say($to) . ' · Already moved'] : null;
        };
        if (!in_array($from, $here(), true)) {
            if (($was = $done()) !== null) {
                return $was;
            }
            throw new PosActRefused('सिट ' . $say($from) . ' यो टिकटमा छैन · That seat is not on this ticket');
        }
        /* transferSeat holds the bus row, checks the berth and the women's rule, redraws the ticket and tells the passenger */
        try {
            $r = Seats::transferSeat($sid, $from, $to, Seats::coachForSchedule($sid), (int) $staff['id'], 'POS');
        } catch (PDOException $e) {
            throw $e;
        } catch (RuntimeException $e) {                                       // the engine names stored seats; the counter reads the printed ones
            if (($was = $done()) !== null) {                                  // the first press was still at work when this one came
                return $was;
            }
            throw new PosActRefused(self::nepali((string) preg_replace_callback('/\b[LU]([1-9]|[12]\d|3[0-6])\b/', static fn(array $x): string => $say($x[0]), $e->getMessage())));
        }
        Logger::audit('booking.seat_change', 'booking', (string) $b['pnr'], ['seat' => $r['from']], ['seat' => $r['to']], 'Seat changed at the POS by admin #' . (int) $staff['id']);
        $last = TicketSync::last((int) $b['id']);
        return ['already' => false, 'from' => $r['from'], 'to' => $r['to'], 'label' => $say((string) $r['to']), 'told' => !empty($last['notified']), 'booking' => self::fresh($b),
            'message' => '✅ सिट ' . $say((string) $r['from']) . ' → ' . $say((string) $r['to']) . '। नयाँ टिकट दिनुहोस् · Seat changed, give the new ticket'];
    }

    /* ---------------- quote, cancel ---------------- */

    /** Owner's agent_cancel_mode: an agent's cancel goes to the office as a request (bv_cancel_is_request). */
    private static function cancelIsRequest(): bool
    {
        return !Auth::can('bookings.cancel') && Auth::can('bookings.cancel_own') && Settings::getString('agent_cancel_mode', 'direct') === 'request';
    }

    /**
     * What is to be cancelled: [] = the whole ticket (none named, or all of them), else the named seats, men first - a man is
     * never left alone beside a women's berth half way through a couple.
     * @return list<string>
     */
    private static function cutList(array $b, mixed $seats): array
    {
        if (!in_array((string) $b['status'], self::LIVE, true)) {
            throw new PosActRefused((string) $b['status'] === 'cancelled' ? 'यो टिकट पहिल्यै रद्द भइसक्यो · Already cancelled' : 'यो टिकट चालु छैन · This ticket is not active');
        }
        if (!Auth::mayCancelBooking($b)) {
            throw new PosActRefused('यो टिकट रद्द गर्ने अनुमति छैन · Your login may not cancel this ticket', 403);
        }
        if ($seats === null || $seats === []) {
            return [];
        }
        /* anything unreadable stops here: it must never fall through to "the whole ticket" */
        if (!is_array($seats) || count($seats) > 80 || array_filter($seats, static fn($s): bool => !is_string($s) || !Security::isValidSeat(strtoupper(trim($s)))) !== []) {
            throw new PosActRefused('सिट मिलेन · Unknown seat');
        }
        $want = array_values(array_unique(array_map(static fn(string $s): string => strtoupper(trim($s)), $seats)));
        $has  = array_map('strval', array_column(self::seatRows($b), 'seat_no'));
        if (($bad = array_diff($want, $has)) !== []) {
            throw new PosActRefused('सिट ' . implode(', ', array_map(static fn(string $s): string => self::label($s, (int) (self::legs($b)[0]['sid'] ?? 0), $b), $bad)) . ' यो टिकटमा छैन · Not on this ticket');
        }
        if (array_diff($has, $want) === []) {
            return [];
        }
        if (count(self::legs($b)) > 1) {
            throw new PosActRefused('दुईतर्फी टिकटको एक सिट अफिसबाट रद्द हुन्छ · One seat of a return ticket is cancelled by the office');
        }
        $sex = array_column(Database::fetchAll('SELECT seat_no, gender FROM booking_passengers WHERE booking_id = :b', ['b' => (int) $b['id']]), 'gender', 'seat_no');
        usort($want, static fn(string $x, string $y): int => (int) (($sex[$x] ?? '') === 'Female') <=> (int) (($sex[$y] ?? '') === 'Female'));
        return $want;
    }

    /**
     * The refund cancel() / cancelSeat() will write down, worked out the same way and in the same order (they compute it only
     * while cancelling). tests/tl1-pos-act-test.php holds the two together.
     * @param list<string> $cut @return array{refund:float,pct:float}
     */
    private static function refund(array $b, array $cut): array
    {
        $out  = ['refund' => 0.0, 'pct' => 0.0];
        $paid = AdvancePay::verified((int) $b['id']);
        if ((string) $b['status'] !== 'confirmed' || !Database::exists("SELECT 1 FROM payments WHERE booking_id = :b AND status = 'verified'", ['b' => (int) $b['id']])) {
            return $out;
        }
        $leg   = null;
        foreach (self::legs($b) as $l) { if ($l['leg_type'] === 'outbound') { $leg = $l; break; } }
        $adv   = AdvancePay::of($b) > 0;
        $total = (float) $b['total_amount'];
        $n     = count(self::seatRows($b));
        $add   = static function (float $base) use (&$out, $adv, $leg, $b): void {
            if ($adv && $base <= 0) {
                return;                                                       // the advance never comes back
            }
            $r = Fare::refundFor($base, (string) ($leg['travel_date'] ?? $b['created_at']), (string) ($leg['dep_time'] ?? '00:00:00'));
            $out = ['refund' => round($out['refund'] + (float) $r['amount'], 2), 'pct' => (float) $r['percent']];
        };
        if ($cut === []) {
            $add($adv ? AdvancePay::refundBase($b, $paid) : $total);
            return $out;
        }
        foreach ($cut as $_) {
            $per  = round(max(0.0, $total - BookingService::extrasTotal($b)) / max(1, $n), 2);
            $add($adv ? min($per, round(AdvancePay::refundBase(['total_amount' => $total] + $b, $paid) / max(1, $n), 2)) : $per);
            $total = round($total - $per, 2);
            $n--;
        }
        return $out;
    }

    /** Looks only. */
    public static function quote(array $b, mixed $seats): array
    {
        $cut = self::cutList($b, $seats);
        $r   = self::refund($b, $cut);
        return $r + ['seats' => $cut !== [] ? $cut : array_values(array_unique(array_map('strval', array_column(self::seatRows($b), 'seat_no')))), 'whole' => $cut === [], 'request' => self::cancelIsRequest(), 'text' => Ticket::money($b, $r['refund'])];
    }

    /** $expect = the refund the person was shown; null = none was. */
    public static function cancel(array $b, mixed $seats, string $reason, array $staff, ?float $expect = null): array
    {
        $cut    = self::cutList($b, $seats);
        $reason = Security::clean($reason, 200);
        if (mb_strlen($reason) < 3 || preg_match('/\p{L}/u', $reason) !== 1) {
            throw new PosActRefused('रद्द गर्ने कारण लेख्नुहोस् (कम्तीमा ३ अक्षर) · Write why, at least 3 letters');
        }
        $q  = self::quote($b, $seats);
        if ($expect !== null && !$q['request'] && abs($expect - (float) $q['refund']) > 0.009) {
            throw new PosActRefused('फिर्ता रकम बदलियो, अहिले ' . $q['text'] . '। यात्रुलाई भनेर फेरि थिच्नुहोस् · The refund has changed, it is ' . $q['text'] . ' now. Tell the passenger and press again', 409);
        }
        $by = self::who($staff) . ' #' . (int) $staff['id'];
        if ($q['request']) {
            if (count($cut) > 1) {
                throw new PosActRefused('एक पटकमा एउटा सिट वा पूरै टिकट मात्र अनुरोध गर्न मिल्छ · Ask for one seat, or the whole ticket');
            }
            $seat = $cut[0] ?? '';
            foreach (TicketEdit::requests((int) $b['id']) as $o) {            // a second press is the same request
                if ((string) $o['field_changed'] === 'cancel_request' && strtoupper((string) $o['new_value']) === ($seat !== '' ? 'SEAT ' . $seat : 'CANCEL')) {
                    return ['request' => (int) $o['id'], 'already' => true, 'refund' => 0.0, 'pct' => 0.0, 'seats' => $q['seats'], 'status' => (string) $b['status'], 'message' => 'अनुरोध अफिसमा पुगिसकेको छ · Already asked, the office has it'];
                }
            }
            $id = TicketEdit::request($b, 'cancel_request', $seat, $reason, $staff);
            return ['request' => $id, 'refund' => 0.0, 'pct' => 0.0, 'seats' => $q['seats'], 'status' => (string) $b['status'], 'message' => 'रद्द गर्ने अनुरोध अफिसमा गयो। अफिसले नगरेसम्म टिकट चालु छ · Sent to the office; the ticket stays valid until they cancel it'];
        }
        if ($cut === []) {
            $res = BookingService::cancel((string) $b['pnr'], $reason, false);
            $sum = (float) ($res['refund']['amount'] ?? 0);
            $pct = (float) ($res['refund']['percent'] ?? 0);
            TicketEdit::closeOpenCancels((int) $b['id'], $by);
        } else {
            /* two of three seats: both go or neither does */
            [$sum, $pct] = Database::transaction(static function () use ($b, $cut, $staff, $reason): array {
                Database::fetchForUpdate('SELECT id FROM bookings WHERE id = :i', ['i' => (int) $b['id']]);
                $sum = $pct = 0.0;
                foreach ($cut as $s) {
                    $r   = BookingService::cancelSeat((int) $b['id'], $s, (int) $staff['id'], $reason);
                    $sum = round($sum + (float) ($r['refund']['amount'] ?? 0), 2);
                    $pct = (float) ($r['refund']['percent'] ?? 0);
                }
                return [$sum, $pct];
            });
            foreach ($cut as $s) { TicketEdit::closeOpenCancels((int) $b['id'], $by, $s); }
        }
        $now = self::fresh($b);
        return ['request' => false, 'refund' => $sum, 'pct' => $pct, 'seats' => $q['seats'], 'status' => (string) $now['status'], 'total' => (float) $now['total_amount'],
            'message' => ($cut === [] ? '✅ टिकट रद्द भयो · Ticket cancelled' : '✅ ' . count($cut) . ' सिट रद्द भयो · Seat cancelled') . '। फिर्ता · Refund: ' . Ticket::money($b, $sum) . ($sum > 0 ? ' (' . (int) $pct . '%), अफिसले मिलाउँछ · the office settles it' : '')];
    }

    /* ---------------- note ---------------- */

    /* ---------------- name, number, address (pe1, 28 Dec 2026) ---------------- */

    /** The panel's own rights (Auth::mayEditField) and trip window: an agent corrects only their own ticket, before the bus is gone. */
    private static function editStop(array $b): string
    {
        if (!Auth::mayEditField($b, 'name') || !Auth::mayEditField($b, 'phone')) {
            return 'सच्याउने अनुमति छैन · Your login may not correct this ticket';
        }
        if (Auth::isCounterAgent() && !(TripStatus::editableFor((int) (self::legs($b)[0]['sid'] ?? 0))['editable'] ?? false)) {
            return 'बस गइसक्यो, अफिसलाई भन्नुहोस् · The trip is closed, tell the office';
        }
        return '';
    }

    /** Correct the names, the number and the address. Seat, fare, payment and pickup are not touched; the ticket is drawn again (TicketSync). @param array<int|string,mixed> $names passenger id => name */
    public static function edit(array $b, array $names, string $phone, string $address, array $staff): array
    {
        $why = in_array((string) $b['status'], self::LIVE, true) ? self::editStop($b) : 'यो ticket अब चल्दैन · This ticket is not live';
        if ($why !== '') {
            throw new PosActRefused($why, 403);
        }
        $digits = substr((string) preg_replace('/\D/', '', $phone), -10);
        if (strlen($digits) !== 10) {
            throw new PosActRefused('मोबाइल नम्बर १० अंकको हुनुपर्छ · The number must have 10 digits');
        }
        $address = trim((string) preg_replace('/\s+/u', ' ', Security::clean($address, 180)));
        $bid = (int) $b['id'];
        $did = Database::transaction(static function () use ($bid, $b, $names, $digits, $address, $staff): array {
            $cur = Database::fetchForUpdate('SELECT contact_phone, contact_address FROM bookings WHERE id = :i', ['i' => $bid])[0] ?? null;
            if ($cur === null) {
                throw new PosActRefused('ticket भेटिएन · Ticket not found', 404);
            }
            $old = $new = [];
            foreach (Database::fetchForUpdate('SELECT id, full_name FROM booking_passengers WHERE booking_id = :b ORDER BY id', ['b' => $bid]) as $p) {
                $n = trim((string) preg_replace('/\s+/u', ' ', Security::clean(is_scalar($names[(string) $p['id']] ?? null) ? (string) $names[(string) $p['id']] : '', 120)));
                if ($n === '' || $n === (string) $p['full_name']) {
                    continue;
                }
                if (mb_strlen($n) < 2) {
                    throw new PosActRefused('यात्रुको नाम लेख्नुहोस् · Enter the name');
                }
                Database::run('UPDATE booking_passengers SET full_name = :n WHERE id = :i AND booking_id = :b', ['n' => $n, 'i' => (int) $p['id'], 'b' => $bid]);
                $old['pax ' . $p['id']] = (string) $p['full_name']; $new['pax ' . $p['id']] = $n;
            }
            $upd = [];
            if (substr((string) preg_replace('/\D/', '', (string) $cur['contact_phone']), -10) !== $digits) { $upd['contact_phone'] = $digits; }
            if ($address !== trim((string) ($cur['contact_address'] ?? ''))) { $upd['contact_address'] = $address !== '' ? $address : null; }
            if ($upd !== []) {
                Database::update('bookings', $upd, 'id = :i', ['i' => $bid]);
                if (isset($upd['contact_phone'])) { Database::update('payments', ['payer_phone' => $digits], 'booking_id = :b', ['b' => $bid]); }
                foreach ($upd as $k => $v) { $old[$k] = $cur[$k]; $new[$k] = $v; }
            }
            if ($new !== []) {
                Logger::audit('booking.edit_passenger', 'booking', (string) $b['pnr'], $old, $new, 'Corrected on the POS by ' . self::who($staff));
            }
            return $new;
        });
        if ($did !== []) {
            try {
                require_once INCLUDE_PATH . '/ticketsync.php';
                TicketSync::afterBookingChange($bid, isset($did['contact_phone']) ? 'contact' : 'passenger', ['name' => implode(', ', array_filter($did, static fn($k): bool => str_starts_with((string) $k, 'pax '), ARRAY_FILTER_USE_KEY))], ['notify' => false, 'reason' => 'Corrected on the POS']);
            } catch (Throwable $e) {
                Logger::error('ticket not redrawn after a POS edit', ['pnr' => $b['pnr'], 'e' => $e->getMessage()]);
            }
        }
        return ['changed' => count($did), 'booking' => self::booking($b['pnr']), 'message' => $did === [] ? 'केही फेरिएन · Nothing changed' : '✅ सच्चियो · Corrected'];
    }

    private static function mayReadNote(array $b): bool
    {
        return Auth::can('bookings.edit') || Auth::mayEditField($b, 'remark');
    }

    private static function noteStop(array $b): string
    {
        if (!Auth::mayEditField($b, 'remark')) {
            return 'टिप्पणी लेख्ने अनुमति छैन · Your login may not write remarks';
        }
        if (Auth::isCounterAgent()) {                                         // booking-view: an agent corrects only before the trip closes
            $t = TripStatus::editableFor((int) (self::legs($b)[0]['sid'] ?? 0));
            if (!($t['editable'] ?? false)) {
                return 'बस गइसक्यो, अफिसलाई भन्नुहोस् · The trip is closed, tell the office';
            }
        }
        return '';
    }

    /** One more line under the old ones. The panel drops the oldest line when the box is full; here it is refused instead. */
    public static function note(array $b, string $text, array $staff): array
    {
        $why = self::noteStop($b);
        if ($why !== '') {
            throw new PosActRefused($why, 403);
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', Security::clean($text, 180)));
        if ($text === '') {
            throw new PosActRefused('टिप्पणी लेख्नुहोस् · Write the note');
        }
        $line = $text . ' — ' . self::who($staff) . ' [' . date('j M H:i') . ']';
        $note = Database::transaction(static function () use ($b, $line, $text, $staff): string {
            $old = trim((string) (Database::fetchForUpdate('SELECT admin_note FROM bookings WHERE id = :i', ['i' => (int) $b['id']])[0]['admin_note'] ?? ''));
            if ($old === $line || str_ends_with($old, "\n" . $line)) {
                return $old;                                                  // pressed twice
            }
            $new = trim($old . "\n" . $line);
            if (($over = mb_strlen($new) - self::NOTE_MAX) > 0) {
                $left = mb_strlen($text) - $over;
                throw new PosActRefused($left > 2 ? 'टिप्पणी लामो भयो, ' . $left . ' अक्षरमा लेख्नुहोस् · Too long, ' . $left . ' letters are left' : 'टिप्पणीको ठाउँ भरियो। पुरानो मेटिँदैन, बुकिङ पेज हेर्नुहोस् · The note box is full and old notes are never dropped here');
            }
            Database::update('bookings', ['admin_note' => $new], 'id = :i', ['i' => (int) $b['id']]);
            Logger::audit('booking.edit_passenger', 'booking', (string) $b['pnr'], ['admin_note' => $old !== '' ? $old : null], ['admin_note' => $new], 'Edited remark at the POS by admin #' . (int) $staff['id']);
            return $new;
        });
        return ['note' => self::mayReadNote($b) ? $note : '', 'message' => '✅ टिप्पणी राखियो · Note saved'];
    }

    /* ---------------- photo ---------------- */

    /** @return list<string> which photos this login may add (the two forms of booking-view, each with its own right and switch) */
    private static function photoKinds(): array
    {
        return array_values(array_filter([Auth::can('bookings.edit') && PassengerDocs::enabled() ? 'id' : '', Auth::can('payments.verify') ? 'pay' : '']));
    }

    /** Never a file path: the two guarded readers of the panel. @return list<array<string,mixed>> */
    private static function photos(array $b): array
    {
        $out = [];
        foreach (PassengerDocs::listFor((int) $b['id']) as $pax => $docs) {
            foreach ($docs as $d) {
                $out[] = ['id' => (int) $d['id'], 'kind' => 'id', 'pax' => (int) $pax, 'what' => PassengerDocs::label((string) $d['kind']), 'url' => '/admin/passenger-doc.php?id=' . (int) $d['id']];
            }
        }
        if (Auth::can('payments.view')) {
            foreach (Database::fetchAll('SELECT id FROM payment_screenshots WHERE booking_id = :b ORDER BY id', ['b' => (int) $b['id']]) as $s) {
                $out[] = ['id' => (int) $s['id'], 'kind' => 'pay', 'what' => 'Payment proof', 'url' => '/admin/screenshot.php?id=' . (int) $b['id'] . '&sid=' . (int) $s['id']];
            }
        }
        return $out;
    }

    /** $pax 0 = the first passenger. A second ID photo of the same person is the back side. */
    public static function photo(array $b, string $kind, ?array $file, int $pax, array $staff): array
    {
        if (!in_array($kind, ['id', 'pay'], true)) {
            throw new PosActRefused('कस्तो फोटो हो, छान्नुहोस् · Choose ID or payment photo');
        }
        if (!in_array($kind, self::photoKinds(), true)) {
            throw new PosActRefused($kind === 'id' && Auth::can('bookings.edit') ? 'ID फोटो राख्ने सुविधा बन्द छ · ID photos are switched off' : 'यो फोटो राख्ने अनुमति छैन · Your login may not add this photo', 403);
        }
        if (!in_array((string) $b['status'], self::LIVE, true)) {
            throw new PosActRefused('यो टिकट चालु छैन · This ticket is not active');
        }
        if ($file === null || is_array($file['error'] ?? null) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new PosActRefused('पहिले फोटो छान्नुहोस् · Choose a photo first');
        }
        if ($kind === 'pay') {
            if (self::money($b)['due'] <= 0.009) {
                /* a paid ticket's photo is for our file: the passenger must not read "we are checking your payment" (its hourly key) */
                EventBus::claim('proofalert:' . (int) $b['id'] . ':' . date('YmdH'), 'booking.payment_uploaded');
            }
            $info = BookingService::attachScreenshot((string) $b['pnr'], $file);
            Logger::audit('payment.proof.staff_upload', 'booking', (string) $b['pnr'], null, ['file' => $info['file'] ?? null], 'Payment photo from the POS by admin #' . (int) $staff['id']);
        } else {
            $ids = array_map('intval', array_column(Database::fetchAll('SELECT id FROM booking_passengers WHERE booking_id = :b ORDER BY is_primary DESC, id', ['b' => (int) $b['id']]), 'id'));
            $pax = $pax > 0 ? $pax : ($ids[0] ?? 0);
            if (!in_array($pax, $ids, true)) {
                throw new PosActRefused('यात्रु यो टिकटमा छैन · That passenger is not on this ticket');
            }
            $have = array_column(PassengerDocs::listFor((int) $b['id'])[$pax] ?? [], 'kind');
            PassengerDocs::attach($pax, $file, in_array('id_front', $have, true) ? 'id_back' : 'id_front', (int) $staff['id']);   // its own MIME check, uploads/passengers, audit
        }
        return ['photos' => self::photos($b), 'message' => '✅ फोटो राखियो · Photo saved'];
    }

    /* ---------------- the door: check, board ---------------- */

    /** admin/scan.php's rule: an agent sees its own sale, or a ticket whose SIGNED code this login just scanned (30 minutes). */
    private static function mayScan(?array $b, ?string $state = null): bool
    {
        if (!Auth::can('tickets.scan')) {
            return false;
        }
        if (!Auth::isCounterAgent()) {
            return true;
        }
        if ($b === null) {
            return false;
        }
        $t = $_SESSION['scan_qr_ok'][(string) $b['pnr']] ?? 0;
        return $state === 'signed' || (int) ($b['sold_by_admin_id'] ?? 0) === Auth::bookingScopeAdminId() || (is_int($t) && $t > time() - 1800);
    }

    /**
     * ScanGate::check() of a ticket. It sees money only on an open balance row; what this POS calls due (the office's "Mark due"
     * on a settled ticket has no such row) must stop the door too.
     * @return array<string,mixed>
     */
    private static function gate(array $b, int $sid = 0, ?string $state = null): array
    {
        $chk = ScanGate::check(isset($b['ticket'], $b['legs']) ? $b : (BookingService::detail((string) $b['pnr']) ?? $b), $sid, $state);
        if ($chk['canBoard'] && $chk['cash'] <= 0 && ($due = self::money($b)['due']) > 0.009) {
            $chk['cash']    = $due;
            $chk['flags'][] = 'cod';
            if ($chk['outcome'] === 'valid') { [$chk['outcome'], $chk['tone']] = ['cod', 'amber']; }
        }
        return $chk;
    }

    /** What the person must still do before this ticket boards. @return list<string> note | id | cash */
    private static function needs(array $chk): array
    {
        return !$chk['canBoard'] ? [] : array_values(array_filter([$chk['needNote'] ? 'note' : '', $chk['needId'] ? 'id' : '', $chk['cash'] > 0 ? 'cash' : '']));
    }

    /** board {pnr} alone is enough. */
    private static function plainBoard(array $chk): bool
    {
        return $chk['canBoard'] && self::needs($chk) === [];
    }

    /** A code that is ours or harmless but not the ticket's: the pickup map, the pay QR. Nothing to alarm about. */
    private static function otherQr(string $raw): bool
    {
        return preg_match('~^(geo:|upi:|https?://([a-z0-9-]+\.)*(google\.[a-z.]+/maps|maps\.google\.[a-z.]+|maps\.app\.goo\.gl|goo\.gl/maps|maps\.apple\.com))~i', $raw) === 1;
    }

    /** The "LIVE · Online" QR printed beside VERIFY, or the link of a bus: ours, but a link anybody can forward proves nothing. */
    private static function liveQr(string $raw): bool
    {
        $host = strtolower((string) parse_url($raw, PHP_URL_HOST));
        $ours = strtolower((string) parse_url(APP_URL, PHP_URL_HOST));
        $bare = static fn(string $h): string => str_starts_with($h, 'www.') ? substr($h, 4) : $h;
        return $host !== '' && $bare($host) === $bare($ours) && preg_match('~/(ticket/view|bus-live|track)\.php$~', (string) parse_url($raw, PHP_URL_PATH)) === 1;
    }

    /**
     * Is this ticket good? Nothing on the booking changes; the look itself is audited like every gate scan.
     * A bare PNR is somebody typing, not proof. $sid = the bus at the door, 0 = not said.
     */
    public static function check(string $raw, int $sid, array $staff): array
    {
        if (!Auth::can('tickets.scan')) {
            throw new PosActRefused('टिकट जाँच्ने अनुमति छैन · Your login may not check tickets', 403);
        }
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > 2000) {
            throw new PosActRefused('टिकटको कोड वा PNR दिनुहोस् · Give the ticket code or the PNR');
        }
        $say = static fn(string $v, string $tone, string $title, array $lines, ?array $b = null, float $due = 0.0, bool $can = false, array $need = []): array
            => ['verdict' => $v, 'tone' => $tone, 'title' => $title, 'lines' => array_values(array_filter($lines, 'strlen')), 'pnr' => (string) ($b['pnr'] ?? ''), 'due' => $due, 'canBoard' => $can, 'needs' => $need];
        if (self::otherQr($raw)) {
            return $say('unknown', 'warn', 'यो नक्सा / भुक्तानीको QR हो · This is the map or pay QR', ['टिकटको ४ अंकको नम्बर वा PNR लेख्नुहोस्, वा VERIFY कोड स्क्यान गर्नुहोस् · Type the 4-digit number or the PNR, or scan the VERIFY code']);
        }
        if (self::liveQr($raw)) {
            return $say('unknown', 'warn', 'यो हाम्रै टिकटको LIVE QR हो · This is our ticket\'s LIVE QR', ['छेउको VERIFY कोड स्क्यान गर्नुहोस्, वा PNR लेख्नुहोस् · Scan the VERIFY code beside it, or type the PNR']);
        }
        /* bc1: the 4-digit boarding number on the paper. It means something on ONE bus only, and typing it proves no more than typing a PNR. */
        $no = preg_match('/^\d{4}$/', $raw) === 1;
        if ($no) {
            if ($sid < 1) {
                return $say('unknown', 'warn', 'कुन बसको नम्बर? · Which bus?', ['४ अंकको नम्बर एउटै बसभित्र मात्र चल्छ: माथि "यो बसको मात्र" छान्नुहोस्, वा PNR लेख्नुहोस् · The 4-digit number works for one bus: choose this bus above, or type the PNR']);
            }
            $hit = is_file(INCLUDE_PATH . '/boardcode.php') && (require_once INCLUDE_PATH . '/boardcode.php') ? BoardCode::find($sid, $raw) : [];
            if (!Auth::isCounterAgent() && count($hit) !== 1) {
                return $hit === [] ? $say('unknown', 'bad', 'यो नम्बर यो बसमा छैन · Not on this bus', ['टिकट फेरि हेर्नुहोस्, वा PNR लेख्नुहोस् · Read the ticket again, or type the PNR'])
                    : $say('unknown', 'warn', 'यो नम्बर दुई टिकटमा छ · Two tickets have it', ['PNR लेख्नुहोस् · Type the PNR']);
            }
            $raw = count($hit) === 1 ? $hit[0] : '-';
        }
        $typed = $no || Security::isValidPnr($raw);
        [$pnr, $state] = $typed ? [strtoupper($raw), null] : ScanGate::classify($raw);
        $b   = $pnr !== '' && Security::isValidPnr($pnr) && $state !== 'forged' ? BookingService::detail($pnr) : null;
        $who = self::who($staff);
        if (!in_array($state, ['forged', 'foreign'], true) && !self::mayScan($b, $state)) {
            /* no verdict, no bell, no audit row - and the same words whether that PNR exists or not */
            throw new PosActRefused('आफूले बेचेको टिकट मात्र खोज्न मिल्छ; अरू टिकटको कोड स्क्यान गर्नुहोस् · Agents check their own tickets; scan the code of any other', 403);
        }
        if ($b !== null && Auth::isCounterAgent() && $state === 'signed') {
            $_SESSION['scan_qr_ok'] = array_slice(array_filter((array) ($_SESSION['scan_qr_ok'] ?? []), static fn($t): bool => is_int($t) && $t > time() - 1800), -40, null, true);
            $_SESSION['scan_qr_ok'][$pnr] = time();
        }
        if ($b !== null) {                                                    // board {pnr} must know the code was not a signed one
            $_SESSION['pos_unsigned'] = array_slice(array_filter((array) ($_SESSION['pos_unsigned'] ?? []), static fn($t): bool => is_int($t) && $t > time() - 1800), -40, null, true);
            unset($_SESSION['pos_unsigned'][$pnr]);
            if ($state === 'unsigned') { $_SESSION['pos_unsigned'][$pnr] = time(); }
        }
        $chk = $b !== null ? self::gate($b, $sid, $state) : null;
        $out = $state === 'forged' || $state === 'foreign' ? $state : ($chk['outcome'] ?? 'not_found');
        Logger::audit('ticket.scan', 'booking', $pnr !== '' ? $pnr : '-', null, ['outcome' => $out, 'via' => $typed ? 'lookup' : 'qr', 'trip' => $sid, 'flags' => $chk['flags'] ?? [], 'door' => 'pos']
            + ($b !== null ? ['cut_at' => CutPlace::of($b)['code']] : []), 'Gate scan by ' . $who);
        ScanGate::alert($out, $pnr, $who, $sid);
        if ($chk === null) {
            return match ($out) {
                'forged'  => $say('fake', 'bad', '⛔ नक्कली टिकट · Fake ticket', ['कोडको छाप मिलेन, नचढाउनुहोस् · The signature does not match, do not board', 'अफिसलाई भन्नुहोस् · Tell the office']),
                'foreign' => $say('unknown', 'bad', 'यो हाम्रो टिकट होइन · Not our ticket', ['टिकटको VERIFY कोड वा PNR दिनुहोस् · Use the VERIFY code or the PNR']),
                default   => $say('unknown', 'bad', 'यस्तो टिकट भेटिएन · No such ticket', [$pnr, 'PNR फेरि हेर्नुहोस्; मिलेन भने नचढाउनुहोस् · Read the PNR again; if it is right, do not board']),
            };
        }
        $leg  = (array) $chk['leg'];
        $day  = (string) ($leg['travel_date'] ?? '');
        $lsid = (int) ($leg['schedule_id'] ?? 0);
        $due  = self::money($b)['due'];
        $lines = array_map(static fn(array $p): string => (string) $p['full_name'] . ((string) $p['seat_no'] !== '' ? ' · ' . self::label((string) $p['seat_no'], $lsid, $b) : ''),
            array_values(array_filter((array) $b['passengers'], static fn(array $p): bool => empty($p['leg_id']) || empty($leg['id']) || (int) $p['leg_id'] === (int) $leg['id'])));
        $lines[] = trim((string) ($leg['from_city'] ?? '') . ' → ' . (string) ($leg['to_city'] ?? '')) . ($day !== '' ? ' · ' . formatDate($day) . ' ' . substr((string) ($leg['dep_time'] ?? ''), 0, 5) : '');
        $lines[] = (string) ($leg['boarding_stop'] ?? '') !== '' ? 'चढ्ने · Pickup: ' . Boarding::stopDisplay((string) $leg['boarding_stop'])['name'] : '';
        $lines[] = $due > 0 ? 'बाँकी · Due: ' . Ticket::money($b, $due) : '';
        $lines[] = $typed ? ($no ? 'नम्बर' : 'PNR') . ' टाइप गरिएको: नाम मिलाउनुहोस् · Typed ' . ($no ? 'number' : 'PNR') . ', match the name' : '';
        $past = $day !== '' && $day < date('Y-m-d');
        [$v, $tone, $title, $first] = match ($out) {
            'valid'          => ['ok', 'ok', '✅ टिकट ठीक छ · Valid', ''],
            'cod'            => ['unpaid', 'warn', '💵 पैसा बाँकी छ · Money is due', 'पहिले पैसा लिनुहोस् · Collect it first'],
            'unsigned'       => ['ok', 'warn', '🪪 परिचयपत्र हेर्नुहोस् · Check photo ID', 'यो कोडमा छाप छैन, नाम परिचयपत्रसँग मिलाउनुहोस् · Unsigned code, match the name with an ID'],
            'already'        => ['used', 'bad', '⛔ पहिल्यै चढिसक्यो · Already boarded', !empty($b['ticket']['scanned_at']) ? formatDate((string) $b['ticket']['scanned_at'], 'j M, H:i') . ((string) ($b['ticket']['scanned_by_name'] ?? '') !== '' ? ' · ' . $b['ticket']['scanned_by_name'] : '') : ''],
            'not_confirmed'  => ['unpaid', 'bad', '⛔ टिकट पक्का भएको छैन · Not confirmed', 'भुक्तानी जाँच बाँकी, नचढाउनुहोस् · Payment not verified, do not board'],
            'cancelled'      => ['cancelled', 'bad', '⛔ रद्द टिकट · Cancelled', 'नचढाउनुहोस् · Do not board'],
            'voided'         => ['cancelled', 'bad', '⛔ पुरानो टिकट · Voided', 'नयाँ टिकट माग्नुहोस् · Ask for the new ticket'],
            'trip_cancelled' => ['cancelled', 'bad', '⛔ यो बस रद्द भएको छ · This trip is cancelled', ''],
            'wrong_bus'      => ['wrongbus', 'bad', '⛔ अर्को बसको टिकट · Another bus', ''],
            'wrong_date'     => $past ? ['wrongbus', 'bad', '⛔ बितेको दिनको टिकट · A past date', formatDate($day)] : ['notyet', 'warn', '📅 आजको टिकट होइन · Not today', formatDate($day)],
            default          => ['unknown', 'bad', ScanGate::WORDS[$out][0] ?? '?', ''],
        };
        return $say($v, $tone, $title, array_merge([$first], $lines), $b, $due, self::plainBoard($chk), self::needs($chk));
    }

    /**
     * Mark boarded. {pnr} is enough for a good ticket; the exceptions of the scan page are said, not skipped:
     * another day / bus / cancelled trip = note, an unsigned code = idok, money on the bus = cash (or take it with pay).
     * @param array{note?:string,idok?:bool,cash?:bool} $extra
     */
    public static function board(mixed $pnr, int $sid, array $extra, array $staff): array
    {
        if (!Auth::can('tickets.scan')) {
            throw new PosActRefused('चढेको चिन्ह लगाउने अनुमति छैन · Your login may not mark boarding', 403);
        }
        $p = strtoupper(trim(is_scalar($pnr) ? (string) $pnr : ''));
        $b = Security::isValidPnr($p) ? BookingService::detail($p) : null;
        if (!self::mayScan($b)) {
            throw new PosActRefused('पहिले टिकटको कोड स्क्यान गर्नुहोस् · Scan the code on this ticket first', 403);
        }
        if ($b === null) {
            throw new PosActRefused('टिकट भेटिएन · Ticket not found', 404);
        }
        $me   = (int) $staff['id'];
        $who  = self::who($staff);
        $u    = $_SESSION['pos_unsigned'][$p] ?? 0;
        $chk  = self::gate($b, $sid, is_int($u) && $u > time() - 1800 ? 'unsigned' : null);
        $note = Security::clean((string) ($extra['note'] ?? ''), 255);
        $t    = (array) ($b['ticket'] ?? []);
        if ($chk['outcome'] === 'already' && (int) ($t['scanned_by'] ?? 0) === $me && strtotime((string) ($t['scanned_at'] ?? '')) > time() - 120) {
            return ['already' => true, 'pnr' => $p, 'at' => (string) $t['scanned_at'], 'message' => '✅ भर्खर तपाईंले नै चढाउनुभयो · Boarded by you just now'];   // a second press, not a second passenger
        }
        if (!$chk['canBoard'] && $chk['outcome'] !== 'already') {
            throw new PosActRefused((ScanGate::WORDS[$chk['outcome']][0] ?? 'Cannot board') . ' — ' . (ScanGate::WORDS[$chk['outcome']][1] ?? ''));
        }
        if ($chk['needNote'] && mb_strlen($note) < 4) {
            throw new PosActRefused('अर्को दिन / बसको टिकट हो। किन चढाउने, लेख्नुहोस् · Another date or bus: write why you are boarding it');
        }
        if ($chk['needId'] && empty($extra['idok'])) {
            throw new PosActRefused('पहिले परिचयपत्र जाँच्नुहोस् · Check a photo ID first');
        }
        if ($chk['cash'] > 0 && empty($extra['cash'])) {
            throw new PosActRefused('पहिले ' . Ticket::money($b, (float) $chk['cash']) . ' लिनुहोस् · Collect the balance first');
        }
        $r = BookingService::markBoarded($p, $me);
        if ($r['state'] !== 'boarded') {
            ScanGate::alert('already', $p, $who, $sid);
            throw new PosActRefused('⛔ पहिल्यै चढिसक्यो (' . formatDate((string) $r['scannedAt'], 'j M, H:i') . ')। फेरि नचढाउनुहोस् · Already boarded, do not board again', 409);
        }
        if ($chk['needNote']) {
            Logger::audit('ticket.board_override', 'booking', $p, null, ['flags' => $chk['flags'], 'trip' => $sid, 'door' => 'pos'], $note);
        }
        if ($chk['cash'] > 0) {
            Logger::audit('ticket.board_cash', 'booking', $p, null, ['cash' => $chk['cash'], 'door' => 'pos'], 'Crew ticked cash collected at the gate (' . $who . ') — settle it in Payments → Cash Due');
            require_once INCLUDE_PATH . '/crewboard.php';
            CrewBoard::cashBell($p, (int) $b['id'], (string) ($b['passengers'][0]['full_name'] ?? ''), [], (float) $chk['cash'], $who);
        }
        if ($chk['needId']) {
            Logger::audit('ticket.board_idcheck', 'booking', $p, null, ['src' => 'unsigned', 'door' => 'pos'], 'Photo ID checked at the gate by ' . $who);
        }
        return ['already' => false, 'pnr' => $p, 'at' => (string) $r['scannedAt'], 'message' => '✅ चढ्यो · Boarded'];
    }

    /* ---------------- the paper ---------------- */

    /** The changed ticket on 80 mm, or '' (the POS then asks for the slip page). Counted as a copy, like the slip of a sale. */
    public static function slip(array $b, array $staff): string
    {
        if ((string) $b['status'] !== 'confirmed') {
            return '';
        }
        try {
            $h = Slip80::html($b, $staff);
            TicketActions::auditPrint((string) $b['pnr'], '80mm');
            return $h;
        } catch (Throwable $e) {
            Logger::error('POS slip not drawn', ['pnr' => $b['pnr'], 'e' => $e->getMessage()]);
            return '';
        }
    }
}
