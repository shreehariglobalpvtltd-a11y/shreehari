<?php
/**
 * CrewBoard (release tkt, 22 Dec 2026): the driver / conductor marks boarding from the
 * driver app - by scanning the ticket or from the passenger list - and marks who did not come.
 *
 *   - Only passengers of THIS phone's own departure; the gate rules are ScanGate's.
 *   - BookingService::markBoarded() stays the one write path for boarding.
 *   - A tap is queued on the phone with no signal and sent later, so every action here may
 *     arrive twice: the second time answers the same and writes nothing.
 *   - A no-show is a note for the office. It never cancels, refunds or frees a seat.
 *
 * tix2 (25 Dec 2026): two levels. A LIST MARK (listMark / listUndo: the office's boarding list, the
 * driver's "all on board") sets only booking_passengers.boarded_at of the named passengers on this
 * departure - no ticket, payment, seat or message. The TICKET SCAN stays BookingService::markBoarded():
 * a list-marked passenger still scans green the first time and is still asked for the cash.
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Direct access forbidden.'); }

require_once INCLUDE_PATH . '/scangate.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/boardcode.php';

final class CrewBoardRefused extends RuntimeException
{
    /** @var array<string, mixed> what the crew must confirm first: need id|cash, bid, name, cash label */
    public array $need = [];

    /** @param array<string, mixed> $need */
    public static function ask(string $msg, array $need): self
    {
        $e = new self($msg, 422);
        $e->need = $need;
        return $e;
    }
}

final class CrewBoard
{
    private static ?bool $noShowCol = null;

    public static function on(): bool
    {
        return Settings::getBool('driver_board_on', true);
    }

    /** tix2: marking from the list (office page + the driver's "all on board"). */
    public static function listOn(): bool
    {
        return Settings::getBool('board_list_on', true);
    }

    /** booking_passengers.no_show_at arrives with upgrade-2026-12-23-tkt.sql. */
    public static function noShowReady(): bool
    {
        if (self::$noShowCol === null) {
            try {
                self::$noShowCol = Database::fetchAll("SHOW COLUMNS FROM booking_passengers LIKE 'no_show_at'") !== [];
            } catch (Throwable $e) {
                self::$noShowCol = false;
            }
        }
        return self::$noShowCol;
    }

    /**
     * @param array{driverId:int, name?:string} $driver
     * @param array<string, mixed> $trip live_trips row (schedule_id)
     * @param array<string, mixed> $in   kind board|noshow|noshow_undo|board_undo; qr (scanned / typed) or bid; cash, idok
     *                                   kind board_list: pax = passenger ids of this trip (no qr / bid)
     * @return array<string, mixed> state, bid, pnr, name, seats, repeat (board_list: state, list, name, seats, repeat, skipped)
     */
    public static function mark(array $driver, array $trip, array $in): array
    {
        if (!self::on()) {
            throw new CrewBoardRefused('यो सुविधा अफिसले बन्द गरेको छ · Switched off by the office.', 503);
        }
        $kind = is_string($in['kind'] ?? null) ? $in['kind'] : '';
        $sid  = (int) ($trip['schedule_id'] ?? 0);
        if (!in_array($kind, ['board', 'noshow', 'noshow_undo', 'board_undo', 'board_list'], true) || $sid < 1) {
            throw new CrewBoardRefused('ट्रिप भेटिएन · Trip not found.', 422);
        }
        $who = trim((string) ($driver['name'] ?? '')) ?: 'Crew #' . (int) $driver['driverId'];
        $crew = $who . ' (crew #' . (int) $driver['driverId'] . ', driver app';   // left open: the tap token and ")" follow

        if ($kind === 'board_list') {
            if (!self::listOn()) {
                throw new CrewBoardRefused('यो सुविधा अफिसले बन्द गरेको छ · Switched off by the office.', 503);
            }
            $r = self::listMark($crew, null, $sid, is_array($in['pax'] ?? null) ? $in['pax'] : [], true, self::tap($driver, $in));
            $n = count($r['done']) + count($r['already']);
            return ['state' => 'boarded', 'list' => true, 'name' => $n . ' जना', 'seats' => [], 'repeat' => $r['done'] === [], 'skipped' => $r['skipped']];
        }

        $qrState = null;
        $raw = is_string($in['qr'] ?? null) ? trim(mb_substr($in['qr'], 0, 400)) : '';
        /* bc1 (27 Dec 2026): the 4-digit boarding number the passenger says - good only on this phone's own departure. With bid
           (the crew saw the passenger's card first) it must be that ticket's number. */
        $byNo = '';
        if (BoardCode::looksLike($raw)) {
            $hit = BoardCode::find($sid, $raw, (int) ($in['bid'] ?? 0));
            if (count($hit) !== 1) {
                throw new CrewBoardRefused($hit === []
                    ? 'यो नम्बर यो बसमा छैन — टिकट फेरि हेर्नुहोस् · This number is not on this bus. Check the ticket again.'
                    : 'यो नम्बर दुई टिकटमा छ — सूचीबाट नाम छान्नुहोस् · Two tickets have this number: pick the name from the list.', 422);
            }
            $pnr  = $hit[0];
            $byNo = ', by boarding number';
        } elseif ($raw !== '') {
            [$pnr, $qrState] = ScanGate::classify($raw);
            if ($qrState === 'forged' || $qrState === 'foreign') {
                ScanGate::alert($qrState, $pnr, $who, $sid);
                throw self::refuse($qrState);
            }
        } else {
            $pnr = (string) Database::scalar(
                'SELECT b.pnr FROM bookings b JOIN booking_legs l ON l.booking_id = b.id WHERE b.id = :b AND l.schedule_id = :s LIMIT 1',
                ['b' => (int) ($in['bid'] ?? 0), 's' => $sid], ''
            );
        }
        $b = $pnr !== '' && Security::isValidPnr($pnr) ? BookingService::detail($pnr) : null;
        if ($b === null) {
            throw self::refuse('not_found');
        }
        $bid = (int) $b['id'];
        $pax = Database::fetchAll(
            'SELECT bp.id, bp.seat_no, bp.full_name, bp.boarded_at' . (self::noShowReady() ? ', bp.no_show_at' : ', NULL AS no_show_at')
            . ' FROM booking_passengers bp JOIN booking_legs l ON l.id = bp.leg_id WHERE bp.booking_id = :b AND l.schedule_id = :s ORDER BY bp.id',
            ['b' => $bid, 's' => $sid]
        );
        if ($pax === []) {
            ScanGate::alert('wrong_bus', $pnr, $who, $sid);
            throw self::refuse('wrong_bus');
        }
        $out = ['state' => 'boarded', 'bid' => $bid, 'pnr' => $pnr, 'name' => explode(' ', trim((string) $pax[0]['full_name']))[0],
                'seats' => array_map(static fn(array $p): string => Seats::displayLabel((string) $p['seat_no'], 'sleeper', (string) (($b['booking_mode'] ?? '') ?: 'sharing')), $pax), 'repeat' => false,
                'cut' => CutPlace::of($b)['code']];   // 25 Dec 2026: the counter that cut it
        /* tix2: one member of a party may be marked on the list, so no passenger speaks for the others any more */
        $scanned = !empty($b['ticket']['scanned_at']) || (int) ($b['ticket']['scan_count'] ?? 0) > 0;
        $left    = array_filter($pax, static fn(array $p): bool => $p['boarded_at'] === null);
        $gone    = array_filter($left, static fn(array $p): bool => $p['no_show_at'] !== null);
        $isOn    = $scanned || $left === [];

        if ($kind === 'board_undo') {
            $marked = array_column(array_filter($pax, static fn(array $p): bool => $p['boarded_at'] !== null), 'id');
            if (!$scanned && $marked !== []) {
                /* the tick stands on one passenger: only that one is taken back (an older phone page sends no ids = the whole party) */
                if (is_array($in['pax'] ?? null)) {
                    $marked = array_values(array_intersect(array_map('intval', $marked), self::paxIds($in['pax'])));
                    if ($marked === []) {
                        return ['state' => 'waiting', 'repeat' => true] + $out;
                    }
                    $out = self::only($out, array_filter($pax, static fn(array $p): bool => in_array((int) $p['id'], $marked, true)), $b);
                }
                self::undoOn();
                $r = self::listUndo($crew, null, $sid, $marked, null, false);
                if ($r['done'] === []) {   // somebody scanned the ticket in the meantime
                    throw new CrewBoardRefused('अब अफिसले मात्र फिर्ता गर्न सक्छ · Only the office can undo this now.', 422);
                }
                return ['state' => 'waiting'] + $out;
            }
            /* one member was meant, but the ticket has been scanned since: a scan is undone for the whole party only */
            if ($scanned && is_array($in['pax'] ?? null) && array_diff(array_map('intval', $marked), self::paxIds($in['pax'])) !== []) {
                throw new CrewBoardRefused('यो टिकट स्क्यान भइसक्यो, एक जना मात्र फिर्ता हुँदैन — अफिसलाई भन्नुहोस् · Ticket already scanned: one person cannot be taken back alone, tell the office.', 422);
            }
            return self::undo($scanned, $out, $who, $driver);
        }
        if ($kind !== 'board') {
            /* set: everybody still missing is marked already; take back: anybody is */
            $was = $kind === 'noshow' ? $left !== [] && count($gone) === count($left) : $gone !== [];
            $out = self::only($out, $kind === 'noshow' ? $left : $gone, $b);   // the bell names who is missing, not who is on the bus
            return self::noShow($kind === 'noshow', $isOn, $was, $out, $sid, $who, $driver);
        }
        if ($scanned && $raw === '') {
            return ['repeat' => true] + $out;   // the list tap sent again after a lost answer
        }
        /* the same tap again (its answer was lost): this phone's own tap time is kept with the boarding */
        $tap = self::tap($driver, $in);
        if ($isOn && $tap !== '' && Database::exists(
            "SELECT 1 FROM audit_logs WHERE entity_type = 'booking' AND entity_id = :p AND action = 'ticket.board' AND detail LIKE :t",
            ['p' => $pnr, 't' => '%' . $tap . ')%']
        )) {
            return ['repeat' => true] + $out;
        }
        $chk = ScanGate::check($b, $sid, $qrState === 'unsigned' ? 'unsigned' : null);
        if (!$chk['canBoard']) {
            if ($chk['outcome'] === 'already') {
                ScanGate::alert('already', $pnr, $who, $sid);
            }
            throw self::refuse($chk['outcome']);
        }
        if (in_array('trip_cancelled', $chk['flags'], true)) {
            throw self::refuse('trip_cancelled');
        }
        if ($chk['needId'] && empty($in['idok'])) {
            throw CrewBoardRefused::ask('परिचयपत्र हेर्नुहोस् · Check the photo ID first.',
                ['need' => 'id', 'bid' => $bid, 'name' => $out['name'], 'seats' => $out['seats'], 'cash' => $chk['cash'] > 0 ? inr($chk['cash']) : '']);
        }
        if ($chk['cash'] > 0 && empty($in['cash'])) {
            throw CrewBoardRefused::ask('पहिला ' . inr($chk['cash']) . ' नगद लिनुहोस् · Collect the cash first.',
                ['need' => 'cash', 'bid' => $bid, 'name' => $out['name'], 'seats' => $out['seats'], 'cash' => inr($chk['cash'])]);
        }
        $r = BookingService::markBoarded($pnr, null, $crew . $byNo . $tap . ')');
        if ($r['state'] !== 'boarded') {
            throw self::refuse('already');
        }
        if (self::noShowReady()) {
            Database::update('booking_passengers', ['no_show_at' => null], 'booking_id = :b', ['b' => $bid]);
        }
        if ($chk['cash'] > 0) {
            Logger::audit('ticket.board_cash', 'booking', $pnr, null, ['cash' => $chk['cash'], 'door' => 'driver app'],
                'Crew ticked cash collected (' . $who . ') — settle it in Payments → Cash Due');
            /* pro1 (24 Dec 2026): it stood in the audit log only, so nobody asked the crew for the money. The office still
               settles it by hand in Payments (nothing is marked paid here). */
            self::cashBell($pnr, $bid, $out['name'], $out['seats'], (float) $chk['cash'], $who);
        }
        return $out;
    }

    /** pro1: one bell a booking when the crew took the fare on the bus (all three scan doors). Never throws.
     *  @param list<string> $seats */
    public static function cashBell(string $pnr, int $bid, string $name, array $seats, float $cash, string $who): void
    {
            try {
                require_once INCLUDE_PATH . '/adminalerts.php';
                AdminAlerts::push('crew_cash', 'बसमा नगद लिइयो · Cash with the crew: ' . inr($cash),
                    $pnr . ' · ' . $name . ' · ' . implode(', ', $seats) . ' — ' . $who . '। पैसा बुझेपछि Payments → Cash Due मा मिलाउनुहोस् · Settle it when the crew hands it in.',
                    '/admin/payments.php?q=' . rawurlencode($pnr), '💵', 'crewcash:' . $bid);
            } catch (Throwable $e) {
            }
    }

    /**
     * pro1 (24 Dec 2026): "✓ चढ्नुभयो" tapped for the wrong passenger. Only the phone that tapped it, for 10 minutes; later it is
     * the office's (booking page). Money is not touched: cash the crew ticked must be handed back by hand.
     * @param array<string, mixed> $out @param array<string, mixed> $driver
     * @return array<string, mixed>
     */
    private static function undo(bool $isOn, array $out, string $who, array $driver): array
    {
        self::undoOn();
        $out['state'] = 'waiting';
        if (!$isOn) {
            return ['repeat' => true] + $out;
        }
        $last = Database::fetch(
            "SELECT detail, created_at FROM audit_logs WHERE entity_type = 'booking' AND entity_id = :p AND action = 'ticket.board'
                AND created_at >= NOW() - INTERVAL 10 MINUTE ORDER BY id DESC LIMIT 1", ['p' => $out['pnr']]);
        if ($last === null || !str_contains((string) $last['detail'], ', tap ' . (int) ($driver['deviceId'] ?? 0) . '-')) {
            throw new CrewBoardRefused('अब अफिसले मात्र फिर्ता गर्न सक्छ · Only the office can undo this now.', 422);
        }
        BookingService::undoBoard((string) $out['pnr'], $who . ' (crew #' . (int) $driver['driverId'] . ', driver app)', 'wrong tap');
        return $out;
    }

    private static function undoOn(): void
    {
        if (!Settings::getBool('board_undo_on', true)) {
            throw new CrewBoardRefused('यो सुविधा अफिसले बन्द गरेको छ · Switched off by the office.', 503);
        }
    }

    /**
     * tix2: these passengers are on the bus - marked on the list, the ticket not scanned, the cash not touched.
     *
     * @param string   $who      "Name (crew #7, driver app" - left open, the tap token and ")" are added here
     * @param int|null $sellerId only bookings this person sold (an agent), null = the whole bus
     * @param array<mixed> $paxIds booking_passengers.id, exactly the people shown on the screen
     * @param bool     $bulk     "all at this stop": leaves out whom the crew marked "did not come"; a single tap clears that mark
     * @param string   $tap      a phone's tap token (self::tap): the same tap again writes nothing, even after an undo
     * @return array{stamp:string, done:list<int>, already:list<int>, skipped:array<int,string>}
     *         skipped: pending | cancelled | void | noshow | not_here
     */
    public static function listMark(string $who, ?int $sellerId, int $sid, array $paxIds, bool $bulk, string $tap = ''): array
    {
        $ids = self::paxIds($paxIds);
        $s   = Database::fetch('SELECT status, travel_date FROM schedules WHERE id = :s', ['s' => $sid]);
        if ($s === null || (string) $s['status'] === 'cancelled' || !in_array((string) $s['travel_date'], self::listDays(), true)) {
            throw new CrewBoardRefused('यो बसको दिन होइन · Not this bus\'s day', 422);
        }
        $bids = self::bookingsOf($ids);
        return Database::transaction(static function () use ($who, $sellerId, $sid, $ids, $bids, $bulk, $tap): array {
            [$bk, $tk, $pax] = self::lockRows($bids, $ids, $sid);
            $out = ['stamp' => '', 'done' => [], 'already' => [], 'skipped' => []];
            $repeat = false;
            foreach ($tap !== '' ? $bk : [] as $b) {
                if (Database::exists(
                    "SELECT 1 FROM audit_logs WHERE entity_type = 'booking' AND entity_id = :p AND action = 'ticket.board_list' AND detail LIKE :t",
                    ['p' => (string) $b['pnr'], 't' => '%' . $tap . ')%']
                )) {
                    $repeat = true;
                    break;
                }
            }
            $byBooking = [];
            foreach ($ids as $id) {
                $p = $pax[$id] ?? null;
                $b = $p !== null ? ($bk[(int) $p['booking_id']] ?? null) : null;
                if ($p === null || $b === null || ($sellerId !== null && (int) ($b['sold_by_admin_id'] ?? 0) !== $sellerId) || !CounterDesk::bookingVisible((int) $b['id'])) {
                    $out['skipped'][$id] = 'not_here';
                } elseif ((string) $b['status'] !== 'confirmed') {
                    $out['skipped'][$id] = (string) $b['status'] === 'pending' ? 'pending' : 'cancelled';
                } elseif ((int) ($tk[(int) $b['id']]['is_void'] ?? 1) === 1) {
                    $out['skipped'][$id] = 'void';
                } elseif ($p['boarded_at'] !== null || $repeat) {
                    $out['already'][] = $id;
                } elseif ($bulk && $p['no_show_at'] !== null) {
                    $out['skipped'][$id] = 'noshow';
                } else {
                    $out['done'][] = $id;
                    $byBooking[(int) $b['id']][] = $id;
                }
            }
            if ($out['done'] === []) {
                return $out;
            }
            $out['stamp'] = date('Y-m-d H:i:s');
            Database::run('UPDATE booking_passengers SET boarded_at = :t' . (!$bulk && self::noShowReady() ? ', no_show_at = NULL' : '')
                . ' WHERE id IN (' . implode(',', $out['done']) . ') AND boarded_at IS NULL', ['t' => $out['stamp']]);
            foreach ($byBooking as $bid => $mine) {
                $ns = [];
                foreach ($mine as $i) {
                    if ((string) ($pax[$i]['no_show_at'] ?? '') !== '') { $ns[$i] = (string) $pax[$i]['no_show_at']; }
                }
                Logger::audit('ticket.board_list', 'booking', (string) $bk[$bid]['pnr'], $ns !== [] ? ['no_show_at' => $ns] : null,
                    ['pax' => $mine, 'schedule' => $sid, 'bulk' => $bulk ? 1 : 0, 'stamp' => $out['stamp']],
                    'Marked on the list by ' . $who . $tap . '). Ticket not scanned, cash not touched.');
            }
            return $out;
        });
    }

    /**
     * tix2: take a list mark back. A scanned ticket is never touched here (BookingService::undoBoard is for that).
     *
     * @param string|null $stamp  the office page: only the mark it made (this very boarded_at), at most 15 minutes old
     *                            unless $office; null = the crew at the door, any list mark on their running trip
     * @param array<mixed> $paxIds
     * @return array{done:list<int>, skipped:array<int,string>} skipped: scanned | changed | late | not_here
     */
    public static function listUndo(string $who, ?int $sellerId, int $sid, array $paxIds, ?string $stamp, bool $office): array
    {
        $ids  = self::paxIds($paxIds);
        $bids = self::bookingsOf($ids);
        return Database::transaction(static function () use ($who, $sellerId, $sid, $ids, $bids, $stamp, $office): array {
            [$bk, $tk, $pax] = self::lockRows($bids, $ids, $sid);
            $out = ['done' => [], 'skipped' => []];
            $byBooking = [];
            foreach ($ids as $id) {
                $p  = $pax[$id] ?? null;
                $b  = $p !== null ? ($bk[(int) $p['booking_id']] ?? null) : null;
                $t  = $b !== null ? ($tk[(int) $b['id']] ?? null) : null;
                $at = (string) ($p['boarded_at'] ?? '');
                if ($p === null || $b === null || ($sellerId !== null && (int) ($b['sold_by_admin_id'] ?? 0) !== $sellerId) || !CounterDesk::bookingVisible((int) $b['id'])) {
                    $out['skipped'][$id] = 'not_here';
                } elseif ($t !== null && ($t['scanned_at'] !== null || (int) $t['scan_count'] > 0)) {
                    $out['skipped'][$id] = 'scanned';
                } elseif ($at === '' || ($stamp !== null && $at !== $stamp)) {
                    $out['skipped'][$id] = 'changed';
                } elseif ($stamp !== null && !$office && time() - (int) strtotime($at) > self::UNDO_MIN * 60) {
                    $out['skipped'][$id] = 'late';
                } else {
                    $out['done'][] = $id;
                    $byBooking[(int) $b['id']][] = $id;
                }
            }
            if ($out['done'] === []) {
                return $out;
            }
            Database::run('UPDATE booking_passengers SET boarded_at = NULL WHERE id IN (' . implode(',', $out['done']) . ')');
            /* "did not come" was wiped by the wrong tap: it comes back with the undo, or the next "all on board" would board them */
            foreach (self::noShowReady() ? $byBooking : [] as $bid => $mine) {
                $rows = Database::fetchAll("SELECT old_value, new_value FROM audit_logs WHERE entity_type = 'booking' AND entity_id = :p AND action = 'ticket.board_list'
                                             AND old_value IS NOT NULL ORDER BY id DESC LIMIT 20", ['p' => (string) $bk[$bid]['pnr']]);
                foreach ($mine as $i) {
                    foreach ($rows as $r) {
                        $was = json_decode((string) $r['old_value'], true)['no_show_at'] ?? null;
                        if (is_array($was) && isset($was[$i]) && (string) (json_decode((string) $r['new_value'], true)['stamp'] ?? '') === (string) $pax[$i]['boarded_at']) {
                            Database::update('booking_passengers', ['no_show_at' => (string) $was[$i]], 'id = :i', ['i' => $i]);
                            break;
                        }
                    }
                }
            }
            foreach ($byBooking as $bid => $mine) {
                Logger::audit('ticket.board_list_undo', 'booking', (string) $bk[$bid]['pnr'],
                    ['boarded_at' => implode(',', array_unique(array_map(static fn(int $i): string => (string) $pax[$i]['boarded_at'], $mine)))],
                    ['pax' => $mine, 'schedule' => $sid], 'List mark taken back by ' . $who . ').');
            }
            return $out;
        });
    }

    /** Minutes the office page may take a list mark back without bookings.edit. */
    public const UNDO_MIN = 15;

    /** The travel dates a list may be marked for: today, and yesterday's bus still on the road. @return list<string> */
    public static function listDays(): array
    {
        return [todayISO(), addDaysISO(todayISO(), -1)];
    }

    /** @param array<mixed> $in @return list<int> 1 to 80 distinct ids */
    private static function paxIds(array $in): array
    {
        $ids = [];
        foreach ($in as $v) {
            if ((is_int($v) || (is_string($v) && ctype_digit($v))) && (int) $v > 0) {
                $ids[(int) $v] = (int) $v;
            }
        }
        if ($ids === [] || count($ids) > 80) {
            throw new CrewBoardRefused('यात्रु छान्नुहोस् · Choose the passengers.', 422);
        }
        return array_values($ids);
    }

    /** @param list<int> $ids @return list<int> */
    private static function bookingsOf(array $ids): array
    {
        $b = array_map('intval', array_column(Database::fetchAll(
            'SELECT DISTINCT booking_id FROM booking_passengers WHERE id IN (' . implode(',', $ids) . ') ORDER BY booking_id'), 'booking_id'));
        return $b !== [] ? $b : [0];
    }

    /**
     * The rows of a list mark, locked in the order every other writer takes them: booking, ticket, passengers.
     * @param list<int> $bids @param list<int> $ids
     * @return array{0:array<int,array<string,mixed>>, 1:array<int,array<string,mixed>>, 2:array<int,array<string,mixed>>}
     *         bookings by id, tickets by booking id, passengers of THIS departure by id
     */
    private static function lockRows(array $bids, array $ids, int $sid): array
    {
        $in = implode(',', $bids);
        $bk = array_column(Database::fetchForUpdate("SELECT id, pnr, status, sold_by_admin_id FROM bookings WHERE id IN ($in) ORDER BY id"), null, 'id');
        $tk = array_column(Database::fetchForUpdate("SELECT booking_id, is_void, scanned_at, scan_count FROM tickets WHERE booking_id IN ($in) ORDER BY booking_id"), null, 'booking_id');
        $px = array_column(Database::fetchForUpdate(
            'SELECT bp.id, bp.booking_id, bp.boarded_at' . (self::noShowReady() ? ', bp.no_show_at' : ', NULL AS no_show_at')
            . ' FROM booking_passengers bp JOIN booking_legs l ON l.id = bp.leg_id AND l.schedule_id = :s WHERE bp.id IN (' . implode(',', $ids) . ') ORDER BY bp.id',
            ['s' => $sid]
        ), null, 'id');
        return [$bk, $tk, $px];
    }

    /**
     * pro1: fares the crew ticked as collected and nobody has settled yet, newest bus first (switch crew_cash_box_on).
     * The rows are the crew's audit marks of 21 days whose payment is still cod_pending and whose passenger is still on board.
     * tix2: a boarding taken back after the tick = the cash went back too; a later list mark must not bring it here again.
     * @return list<array<string, mixed>>
     */
    public static function cashWithCrew(?string $scopeSql = null, array $scopeParams = []): array
    {
        if (!Settings::getBool('crew_cash_box_on', true)) {
            return [];
        }
        try {
            return Database::fetchAll(
                "SELECT b.pnr, (SELECT bp0.full_name FROM booking_passengers bp0 WHERE bp0.booking_id = b.id ORDER BY bp0.is_primary DESC, bp0.id LIMIT 1) AS contact_name, MAX(a.created_at) AS at, MAX(a.detail) AS detail, MAX(a.new_value) AS nv,
                        MAX(l.travel_date) AS travel_date, MAX(COALESCE(NULLIF(bs.public_code, ''), bs.bus_name, bs.bus_number)) AS bus
                   FROM audit_logs a
                   JOIN bookings b ON b.pnr = a.entity_id
                   JOIN booking_legs l ON l.booking_id = b.id AND l.leg_type = 'outbound'
                   LEFT JOIN schedules s ON s.id = l.schedule_id
                   LEFT JOIN buses bs ON bs.id = s.bus_id
                  WHERE a.action = 'ticket.board_cash' AND a.entity_type = 'booking' AND a.created_at >= NOW() - INTERVAL 21 DAY
                    AND b.is_cod = 1 AND b.status NOT IN ('cancelled','rejected')
                    AND EXISTS (SELECT 1 FROM payments p WHERE p.booking_id = b.id AND p.status = 'cod_pending')
                    AND EXISTS (SELECT 1 FROM booking_passengers bp WHERE bp.booking_id = b.id AND bp.boarded_at IS NOT NULL)
                    AND NOT EXISTS (SELECT 1 FROM audit_logs u WHERE u.entity_type = 'booking' AND u.entity_id = a.entity_id
                                      AND u.action = 'ticket.board_undo' AND u.id > a.id)"
                . ($scopeSql !== null ? ' AND ' . $scopeSql : '')
                . ' GROUP BY b.id, b.pnr ORDER BY travel_date DESC, at DESC LIMIT 200', $scopeParams);
        } catch (Throwable $e) {
            Logger::warning('crew cash list failed', ['error' => $e->getMessage()]);
            return [];
        }
    }

    /** @param array<string, mixed> $driver @param array<string, mixed> $in */
    private static function tap(array $driver, array $in): string
    {
        $dev = (int) ($driver['deviceId'] ?? 0);
        $t   = is_int($in['t'] ?? null) ? $in['t'] : 0;
        return $dev > 0 && $t > 1500000000000 ? ', tap ' . $dev . '-' . $t : '';
    }

    /**
     * The name and seats of these passengers only, not of the whole party.
     *
     * @param array<string, mixed> $out
     * @param array<array<string, mixed>> $pax
     * @param array<string, mixed> $b
     * @return array<string, mixed>
     */
    private static function only(array $out, array $pax, array $b): array
    {
        $pax = array_values($pax);
        if ($pax === []) {
            return $out;
        }
        return ['name' => explode(' ', trim((string) $pax[0]['full_name']))[0],
                'seats' => array_map(static fn(array $p): string => Seats::displayLabel((string) $p['seat_no'], 'sleeper', (string) (($b['booking_mode'] ?? '') ?: 'sharing')), $pax)] + $out;
    }

    /**
     * @param array<string, mixed> $out
     * @return array<string, mixed>
     */
    private static function noShow(bool $set, bool $isOn, bool $was, array $out, int $sid, string $who, array $driver): array
    {
        if (!self::noShowReady()) {
            throw new CrewBoardRefused('यो सुविधा अझै तयार छैन · Not ready yet: tell the office.', 503);
        }
        if ($set && $isOn) {
            throw new CrewBoardRefused('यो यात्रु चढिसकेको छ · This passenger has already boarded.', 422);
        }
        $out['state'] = $set ? 'noshow' : 'waiting';
        if ($set === $was) {
            return ['repeat' => true] + $out;
        }
        Database::run(
            'UPDATE booking_passengers bp JOIN booking_legs l ON l.id = bp.leg_id SET bp.no_show_at = ' . ($set ? 'NOW()' : 'NULL')
            . ' WHERE bp.booking_id = :b AND l.schedule_id = :s AND bp.boarded_at IS NULL',
            ['b' => $out['bid'], 's' => $sid]
        );
        Logger::audit($set ? 'ticket.no_show' : 'ticket.no_show_undo', 'booking', $out['pnr'], ['no_show' => $was ? 1 : 0], ['no_show' => $set ? 1 : 0],
            ($set ? 'Did not come' : 'No-show taken back') . ' — ' . $who . ' (crew #' . (int) $driver['driverId'] . ', driver app). No money or seat changed.');
        if ($set) {
            /* pro1 (24 Dec 2026): the crew's screen says "a note for the office" - the office never got it. One bell a booking. */
            try {
                require_once INCLUDE_PATH . '/adminalerts.php';
                AdminAlerts::push('no_show', 'यात्रु आएनन् · Did not come: ' . $out['name'] . ' · ' . implode(', ', $out['seats']),
                    $out['pnr'] . ' — crew ले चिन्ह लगायो। फोन गर्नुहोस्; पैसा र सिट जस्ताको तस्तै छ · Marked by the crew. Call them; money and seat are unchanged.',
                    '/admin/booking-view.php?pnr=' . rawurlencode((string) $out['pnr']), '🚷', 'noshow:' . $sid . ':' . $out['bid']);
            } catch (Throwable $e) {
            }
        }
        return $out;
    }

    private static function refuse(string $outcome): CrewBoardRefused
    {
        $w = ScanGate::WORDS[$outcome] ?? ['चढाउन मिल्दैन · Cannot board', 'Call the office.'];
        return new CrewBoardRefused('⛔ ' . $w[0] . ' — ' . $w[1], 422);
    }
}
