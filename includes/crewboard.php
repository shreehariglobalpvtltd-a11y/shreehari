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
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Direct access forbidden.'); }

require_once INCLUDE_PATH . '/scangate.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/seats.php';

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
     * @return array{state:string, bid:int, pnr:string, name:string, seats:list<string>, repeat:bool}
     */
    public static function mark(array $driver, array $trip, array $in): array
    {
        if (!self::on()) {
            throw new CrewBoardRefused('यो सुविधा अफिसले बन्द गरेको छ · Switched off by the office.', 503);
        }
        $kind = is_string($in['kind'] ?? null) ? $in['kind'] : '';
        $sid  = (int) ($trip['schedule_id'] ?? 0);
        if (!in_array($kind, ['board', 'noshow', 'noshow_undo', 'board_undo'], true) || $sid < 1) {
            throw new CrewBoardRefused('ट्रिप भेटिएन · Trip not found.', 422);
        }
        $who = trim((string) ($driver['name'] ?? '')) ?: 'Crew #' . (int) $driver['driverId'];

        $qrState = null;
        $raw = is_string($in['qr'] ?? null) ? trim(mb_substr($in['qr'], 0, 400)) : '';
        if ($raw !== '') {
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
            'SELECT bp.seat_no, bp.full_name, bp.boarded_at' . (self::noShowReady() ? ', bp.no_show_at' : ', NULL AS no_show_at')
            . ' FROM booking_passengers bp JOIN booking_legs l ON l.id = bp.leg_id WHERE bp.booking_id = :b AND l.schedule_id = :s ORDER BY bp.id',
            ['b' => $bid, 's' => $sid]
        );
        if ($pax === []) {
            ScanGate::alert('wrong_bus', $pnr, $who, $sid);
            throw self::refuse('wrong_bus');
        }
        $out = ['state' => 'boarded', 'bid' => $bid, 'pnr' => $pnr, 'name' => explode(' ', trim((string) $pax[0]['full_name']))[0],
                'seats' => array_map(static fn(array $p): string => Seats::displayLabel((string) $p['seat_no'], 'sleeper', (string) (($b['booking_mode'] ?? '') ?: 'sharing')), $pax), 'repeat' => false];
        $isOn = $pax[0]['boarded_at'] !== null;

        if ($kind === 'board_undo') {
            return self::undo($isOn, $out, $who, $driver);
        }
        if ($kind !== 'board') {
            return self::noShow($kind === 'noshow', $isOn, $pax[0]['no_show_at'] !== null, $out, $sid, $who, $driver);
        }
        if ($isOn && $raw === '') {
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
        $r = BookingService::markBoarded($pnr, null, $who . ' (crew #' . (int) $driver['driverId'] . ', driver app' . $tap . ')');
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
        if (!Settings::getBool('board_undo_on', true)) {
            throw new CrewBoardRefused('यो सुविधा अफिसले बन्द गरेको छ · Switched off by the office.', 503);
        }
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

    /**
     * pro1: fares the crew ticked as collected and nobody has settled yet, newest bus first (switch crew_cash_box_on).
     * The rows are the crew's audit marks of 21 days whose payment is still cod_pending and whose passenger is still on board.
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
                    AND EXISTS (SELECT 1 FROM booking_passengers bp WHERE bp.booking_id = b.id AND bp.boarded_at IS NOT NULL)"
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
