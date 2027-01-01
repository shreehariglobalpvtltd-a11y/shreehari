<?php
/**
 * includes/offlinequeue.php — the counter keeps working when the internet dies.
 *
 * WHAT IT IS NOT: an offline ticket. A seat cannot be sold honestly without
 * the server — two desks with no signal would both sell L12. So with no
 * internet the desk writes a REQUEST (name, mobile, pickup, how many, cash
 * taken) and hands over a slip that says "seat on confirmation". When the
 * phone is online again the request comes here and is sold through the very
 * same door every desk sale uses, QuickTicket::sell() → BookingService — the
 * server picks the bus and the berth, every rule applies, nothing is bypassed.
 *
 * EXACTLY ONCE. The phone makes a UUID when the request is written and sends
 * it every time it retries. The row is claimed by INSERT IGNORE on that UUID
 * BEFORE the sale; a second arrival (retry, double tap, two tabs) finds the
 * row and is answered with the stored outcome — never a second ticket.
 *
 * NOTHING IS DROPPED SILENTLY. A request that cannot be seated (bus full,
 * service off, bad date) is kept as 'failed' with the reason. Cash was
 * taken for it, so it stays on the office's list until a person writes what
 * was done (re-seated by hand / money returned). A sale that crashed half
 * way is reconciled from the booking register, never retried blind.
 *
 * Staff only, and a desk only ever sees its own requests; the office
 * (dashboard.view) sees all. Switch: offline_queue_on (default off).
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/quickticket.php';

final class OfflineQueue
{
    public const MAX_BATCH = 20;

    public static function enabled(): bool
    {
        return Settings::getBool('offline_queue_on', false);
    }

    public static function validUuid(string $u): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $u) === 1;
    }

    /** The marker the sale carries so an interrupted attempt can be found again. */
    public static function tag(string $uuid): string
    {
        return 'Offline request ' . substr(strtolower($uuid), 0, 8);
    }

    /**
     * Take one request from a phone and seat it — once.
     *
     * @param array<string,mixed> $item  uuid, name, phone, country, gender, seats, direction, date, boarding, pay, cash, note, takenAt, part (1 = cash is an advance)
     * @param array<string,mixed> $staff Auth::admin()
     * @param callable(array,array):array|null $seller test seam; default QuickTicket::sell
     * @return array{uuid:string, status:string, pnr:?string, seats:list<string>, total:?float, reason:?string, repeat:bool}
     */
    public static function sync(array $item, array $staff, ?callable $seller = null): array
    {
        $uuid    = strtolower(trim((string) ($item['uuid'] ?? '')));
        $adminId = (int) ($staff['id'] ?? 0);
        if (!self::validUuid($uuid)) {
            throw new RuntimeException('This request has no valid id - write it again.');
        }
        if ($adminId <= 0) {
            throw new RuntimeException('Sign in again.');
        }

        $date    = (string) ($item['date'] ?? '');
        $taken   = (string) ($item['takenAt'] ?? '');
        $takenTs = $taken !== '' ? strtotime($taken) : false;

        /* sf1: the berths that were tapped. `must` = the passenger stands here and the net is up: exactly these or nothing.
           Without it (a bill written with no internet) they are only tried first, as the paper never promised a seat. */
        $tapped = array_slice(array_values(array_unique(array_filter(array_map(
            static fn($s): string => is_scalar($s) ? strtoupper(trim((string) $s)) : '', is_array($item['seatNos'] ?? null) ? $item['seatNos'] : []
        ), static fn(string $s): bool => preg_match('/^[A-Z0-9]{1,6}$/', $s) === 1))), 0, 20);
        $sid    = (int) (is_scalar($item['scheduleId'] ?? null) ? $item['scheduleId'] : 0);
        $must   = !empty($item['must']) && $sid > 0 && $tapped !== [];
        /* os1 (30 Dec 2026): the counter's own berths, promised on the paper with no internet. Exactly these; if one is gone all the
           same, the request stays on the office's list (a person decides) and is never quietly put on another berth. */
        require_once __DIR__ . '/offlineseats.php';
        $promised = !empty($item['own']) && $sid > 0 && $tapped !== [];
        $ownDesk  = $sid > 0 && $tapped !== [] ? OfflineSeats::deskFor($staff, $item['desk'] ?? null) : '';
        $ownDesk  = $ownDesk !== '' && OfflineSeats::holds($sid, $ownDesk, OfflineSeats::station($item['station'] ?? null)) ? $ownDesk : '';
        $people = [];
        foreach (is_array($item['people'] ?? null) ? array_slice(array_values($item['people']), 0, 20) : [] as $p) {
            $people[] = ['name' => is_scalar($p['name'] ?? null) ? (string) $p['name'] : '', 'gender' => is_scalar($p['gender'] ?? null) ? (string) $p['gender'] : ''];
        }

        $claimed = Database::insertIgnore('offline_requests', [
            'uuid'        => $uuid,
            'admin_id'    => $adminId,
            'name'        => Security::clean((string) ($item['name'] ?? ''), 120),
            'phone'       => Security::clean((string) ($item['phone'] ?? ''), 20) ?: null,
            'country'     => Security::clean((string) ($item['country'] ?? ''), 2) ?: null,
            'gender'      => Security::clean((string) ($item['gender'] ?? ''), 10) ?: null,
            'seats'       => $tapped !== [] ? count($tapped) : max(1, min(20, (int) ($item['seats'] ?? 1))),
            'direction'   => Security::clean((string) ($item['direction'] ?? ''), 10) ?: null,
            'travel_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null,
            'boarding'    => Security::clean((string) ($item['boarding'] ?? ''), 191) ?: null,
            'pay'         => Security::clean((string) ($item['pay'] ?? ''), 10) ?: null,
            'cash_taken'  => max(0, round((float) ($item['cash'] ?? 0), 2)),
            'note'        => Security::clean((string) ($item['note'] ?? ''), 255) ?: null,
            'taken_at'    => $takenTs !== false ? date('Y-m-d H:i:s', $takenTs) : null,
            'received_at' => date('Y-m-d H:i:s'),
            'status'      => 'received',
        ]);

        $row = Database::fetch('SELECT * FROM offline_requests WHERE uuid = :u', ['u' => $uuid]);
        if ($row === null) {
            throw new RuntimeException('The request could not be stored - it stays on the phone, try again.');
        }
        if ((int) $row['admin_id'] !== $adminId) {
            throw new RuntimeException('This request belongs to another desk.');
        }
        if ($claimed === 0) {
            /* Seen before. 'received' means an earlier attempt died between the
               claim and the outcome: look for the ticket it may have made rather
               than selling again. */
            if ((string) $row['status'] === 'received') {
                $row = self::reconcile($row);
            }
            return self::answer($row, true);
        }

        try {
            $input = [
                'name'      => (string) $row['name'],
                'phone'     => (string) ($row['phone'] ?? ''),
                'country'   => (string) ($row['country'] ?? ''),
                'gender'    => (string) ($row['gender'] ?? ''),
                'seats'     => (int) $row['seats'],
                'direction' => (string) ($row['direction'] ?? ''),
                'date'      => (string) ($row['travel_date'] ?? ''),
                'boarding'  => (string) ($row['boarding'] ?? ''),
                'pay'       => (string) ($row['pay'] ?? 'cash'),
                'prefer'    => $tapped,
                'passengers' => $people,
                'pin'       => $must || $promised ? ['scheduleId' => $sid, 'seats' => $tapped, 'genders' => array_map(static fn(int $i): ?string => ($people[$i]['gender'] ?? '') ?: ($i === 0 ? (string) ($row['gender'] ?? '') : null), array_keys($tapped))] : null,
                'expectTotal' => $must && is_numeric($item['expect'] ?? null) ? (float) $item['expect'] : null,
                'fast'      => true,
                /* pos2 (26 Dec 2026): the desk took only a part (the POS says so in `part`): the ticket must
                   show the balance, not PAID. Same rules as every desk sale (AdvancePay::acceptDesk). */
                'advance'   => !empty($item['part']) && (float) $row['cash_taken'] > 0 ? (string) $row['cash_taken'] : null,
                'agentCode' => is_scalar($item['agent'] ?? null) ? Security::clean((string) $item['agent'], 20) : '',
                /* mp27: a lower price the desk agreed to is a DISCOUNT on the books (the usual caps apply inside sell) */
                'discountType'  => (float) ($item['disc'] ?? 0) > 0 ? 'flat' : '',
                'discountValue' => max(0.0, round((float) ($item['disc'] ?? 0), 2)),
                'note'      => trim(self::tag($uuid) . ' · ' . (string) ($row['note'] ?? ''), " ·"),
            ];
            require_once __DIR__ . '/counterdesk.php';
            /* ar1: what the agent earns on this ticket, when the office agreed it here; from anyone else it is not even read */
            require_once __DIR__ . '/agentwallet.php';
            $rate  = is_numeric($item['agentRate'] ?? null) && $input['agentCode'] !== '' && AgentWallet::maySetRate() ? (float) $item['agentRate'] : null;
            $rated = $rate !== null ? (int) AgentWallet::resolveDeskCode($input['agentCode']) : 0;
            /* qr1: paid on the bank's own QR (includes/deskqr.php): no ticket on it unless the bank said "paid", and only one */
            require_once __DIR__ . '/deskqr.php';
            $bankRef  = is_scalar($item['bankRef'] ?? null) ? strtoupper(substr(trim((string) $item['bankRef']), 0, 20)) : '';
            $bankSure = $bankRef !== '' && empty($item['bankSoft']);
            if ($bankSure) {
                if ((string) ($row['pay'] ?? '') !== 'upi') {
                    throw new RuntimeException('QR को पैसा UPI मा मात्र लेखिन्छ · A bank QR is a UPI payment');
                }
                DeskQr::take($bankRef, $staff, (float) $row['cash_taken'], $uuid);
                $bankTaken = true;      // only the request that took it may let it go
            }
            /* the counter was still open when the paper was cut (at most 12 hours ago, for today's bus, by the device that holds the berth) */
            Boarding::$soldAt = $promised && $ownDesk !== '' && $takenTs !== false && $takenTs <= time() && $takenTs > time() - 43200 ? (int) $takenTs : null;
            $res = OfflineSeats::as($ownDesk, static fn(): mixed => AgentWallet::sellingAt($rated, $rate, $adminId, static fn(): mixed => CounterDesk::sellingFor($staff, $item['desk'] ?? null, static fn(): array => $seller !== null ? $seller($input, $staff) : QuickTicket::sell($input, $staff))));
            Boarding::$soldAt = null;
            if ($rated > 0 && $rate >= 0 && $rate <= AgentWallet::RATE_MAX && (int) ($res['bookingId'] ?? 0) > 0) {      // an advance earns only with its balance: the agreed rate waits with the ticket
                AgentWallet::keepTicketRate((int) $res['bookingId'], $rated, round($rate, 2), $adminId);
            }

            self::stampDesk((int) ($res['bookingId'] ?? 0), $item['desk'] ?? null, $staff);
            self::bankLink($bankRef, $bankSure, (int) ($res['bookingId'] ?? 0), $staff);
            $addr = trim((string) preg_replace('/\s+/u', ' ', Security::clean(is_scalar($item['address'] ?? null) ? (string) $item['address'] : '', 180)));
            if ($addr !== '' && (int) ($res['bookingId'] ?? 0) > 0) {
                try {      // pe1: the passenger's address; a ticket is never lost over it
                    Database::run('UPDATE bookings SET contact_address = :a WHERE id = :i', ['a' => $addr, 'i' => (int) $res['bookingId']]);
                } catch (Throwable $e) {
                    Logger::warning('POS address not saved', ['booking' => $res['bookingId'], 'e' => $e->getMessage()]);
                }
            }

            Database::update('offline_requests', [
                'status'       => 'ticketed',
                'booking_id'   => ((int) ($res['bookingId'] ?? 0)) ?: null,
                'pnr'          => ((string) ($res['pnr'] ?? '')) ?: null,
                'total_amount' => isset($res['total']) ? round((float) $res['total'], 2) : null,
            ], 'id = :i', ['i' => (int) $row['id']]);
        } catch (Throwable $e) {
            Boarding::$soldAt = null;
            /* sf1: was the ticket made all the same (something after the sale broke)? Then it is a ticket, not a refund. */
            $made = self::madeFor($row);
            if ($made !== null) {
                self::ticketed((int) $row['id'], $made);
                self::bankLink($bankRef ?? '', $bankSure ?? false, (int) $made['id'], $staff);
                Logger::error('POS sale finished with an error after the ticket', ['uuid' => $uuid, 'pnr' => $made['pnr'], 'e' => $e->getMessage()]);
                return self::answer(Database::fetch('SELECT * FROM offline_requests WHERE id = :i', ['i' => (int) $row['id']]) ?? $row, false);
            }
            if (!empty($bankTaken)) {
                DeskQr::free($bankRef);      // the money stays at the bank for this passenger's next try
            }
            $plain = $e instanceof RuntimeException && !($e instanceof PDOException);
            if ($must && $plain) {
                /* nothing was sold and the passenger is still at the counter: nothing to keep, the desk chooses again */
                Database::delete('offline_requests', "id = :i AND status = 'received' AND booking_id IS NULL", ['i' => (int) $row['id']]);
                return ['uuid' => $uuid, 'status' => 'rejected', 'code' => $e instanceof PosRetry ? $e->why : 'REFUSED', 'pnr' => null, 'seats' => [], 'labels' => [],
                        'total' => null, 'reason' => $e->getMessage(), 'repeat' => false] + ($e instanceof PosRetry ? ['data' => $e->data] : []);
            }
            Database::update('offline_requests', [
                'status'      => 'failed',
                'fail_reason' => mb_substr(($promised ? '⚠️ कागजमा दिएको सिट ' . implode(', ', $tapped) . ' मिलेन: ' : '') . ($plain ? $e->getMessage() : 'The server could not issue this ticket.'), 0, 255),
            ], 'id = :i', ['i' => (int) $row['id']]);
            if (!$plain) {
                Logger::error('offline request crashed', ['uuid' => $uuid, 'e' => $e->getMessage()]);
            }
        }

        $row = Database::fetch('SELECT * FROM offline_requests WHERE id = :i', ['i' => (int) $row['id']]) ?? $row;
        return self::answer($row, false);
    }

    /**
     * bp1 (27 Dec 2026, owner: "kun counter le kateko"): an office login that has no desk of its own
     * sold at the counter chosen on the POS. Only the counter's name is written, and only on a sale
     * that has none. A desk with other money or another company (Nepal) is never written here: its
     * rate and letterhead are fixed WHILE selling, so that login needs its own desk.
     */
    private static function stampDesk(int $bookingId, mixed $desk, array $staff): void
    {
        try {
            require_once __DIR__ . '/counterdesk.php';
            $code = is_string($desk) ? strtoupper(trim($desk)) : '';
            $row  = $code !== '' ? CounterDesk::get($code) : null;
            if ($bookingId <= 0 || $row === null || (int) ($row['is_active'] ?? 0) !== 1 || !CounterDesk::stampColumn()
                || (string) ($staff['role'] ?? '') === 'agent' || CounterDesk::forAdmin((int) ($staff['id'] ?? 0))['code'] !== ''
                || CounterDesk::currency($code) !== 'INR' || CounterDesk::entity($code) !== 'IN') {
                return;
            }
            Database::update('bookings', ['counter_code' => $code], "id = :i AND (counter_code IS NULL OR counter_code = '')", ['i' => $bookingId]);
        } catch (Throwable $e) {
            Logger::error('POS desk not stamped', ['booking' => $bookingId, 'e' => $e->getMessage()]);   // the ticket itself is fine
        }
    }

    /**
     * An attempt that never recorded its outcome: did it make a ticket? The
     * sale stamps the request tag into the payment note, so the register can
     * answer. Found → ticketed. Not found after two minutes → failed (a
     * person decides); younger than that → still 'received', the phone asks
     * again shortly.
     */
    private static function reconcile(array $row): array
    {
        $b = self::madeFor($row);
        if ($b !== null) {
            self::ticketed((int) $row['id'], $b);
        } elseif (time() - (int) strtotime((string) $row['received_at']) > 120) {
            Database::update('offline_requests', [
                'status'      => 'failed',
                'fail_reason' => 'The first attempt was interrupted and no ticket was found. Sell it again by hand if the passenger is still travelling.',
            ], 'id = :i', ['i' => (int) $row['id']]);
        }
        return Database::fetch('SELECT * FROM offline_requests WHERE id = :i', ['i' => (int) $row['id']]) ?? $row;
    }

    /**
     * The ticket this request made, if any. sf1: the desk's own sale is put on an agent's code right after it is made
     * (BookingService::attributeDeskSale), so the person is looked for on the payment they verified as well.
     */
    private static function madeFor(array $row): ?array
    {
        return Database::fetch(
            "SELECT b.id, b.pnr, b.total_amount
               FROM payments p JOIN bookings b ON b.id = p.booking_id
              WHERE b.created_at >= :f AND p.admin_note LIKE :t AND (b.sold_by_admin_id = :a OR p.verified_by = :a2)
              ORDER BY b.id DESC LIMIT 1",
            ['f' => date('Y-m-d H:i:s', (int) strtotime((string) $row['received_at']) - 300), 't' => '%' . self::tag((string) $row['uuid']) . '%', 'a' => (int) $row['admin_id'], 'a2' => (int) $row['admin_id']]
        );
    }

    /** qr1: the bank's payment goes onto the ticket; a ticket is never lost over it. @param array<string,mixed> $staff */
    private static function bankLink(string $ref, bool $sure, int $bookingId, array $staff): void
    {
        if ($ref === '' || $bookingId < 1) {
            return;
        }
        try {
            if (!$sure) {
                DeskQr::expectOn($ref, $bookingId, $staff);
            } elseif (!DeskQr::link($ref, $bookingId)) {
                Logger::error('Counter QR not joined to its ticket', ['ref' => $ref, 'booking' => $bookingId]);
            }
        } catch (Throwable $e) {
            Logger::error('Counter QR not joined to its ticket', ['ref' => $ref, 'booking' => $bookingId, 'e' => $e->getMessage()]);
        }
    }

    private static function ticketed(int $id, array $b): void
    {
        Database::update('offline_requests', [
            'status' => 'ticketed', 'booking_id' => (int) $b['id'], 'pnr' => (string) $b['pnr'], 'total_amount' => (float) $b['total_amount'],
        ], 'id = :i', ['i' => $id]);
    }

    /**
     * sf1 (27 Dec 2026, owner: "2-3 second ma ticket"): send the answer first, then the WhatsApp / push messages and the
     * ticket picture. The session is closed before, or the counter's next press would wait for them.
     * offline_requests.notified_at is the claim: cron/pos-notify.php sends for a sale whose worker died before it.
     *
     * @param list<int> $bookings
     */
    public static function afterReply(array $bookings): void
    {
        register_shutdown_function(static function () use ($bookings): void {
            try {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                ignore_user_abort(true);
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                } else {
                    while (ob_get_level() > 0) { ob_end_flush(); }
                    flush();
                }
                @set_time_limit(180);
                foreach ($bookings as $id) {
                    self::claimNotice($id);
                }
                EventBus::release();
                foreach (['fare', 'qr', 'pdf', 'ticket'] as $f) {
                    require_once INCLUDE_PATH . '/' . $f . '.php';
                }
                foreach ($bookings as $id) {
                    Ticket::pngPath($id);
                }
            } catch (Throwable $e) {
                Logger::error('POS after-reply work failed', ['bookings' => $bookings, 'e' => $e->getMessage()]);
            }
        });
    }

    /** The messages of sales whose worker died before it could send them (cron/lifecycle.php, every 5 minutes). */
    public static function sweepNotices(): int
    {
        require_once __DIR__ . '/counterdesk.php';
        if (!CounterDesk::hasColumn('offline_requests', 'notified_at')) {
            return 0;
        }
        $n = 0;
        foreach (Database::fetchAll(
            "SELECT booking_id FROM offline_requests WHERE status = 'ticketed' AND notified_at IS NULL AND booking_id IS NOT NULL AND received_at BETWEEN :a AND :b ORDER BY id LIMIT 20",
            ['a' => date('Y-m-d H:i:s', time() - 7200), 'b' => date('Y-m-d H:i:s', time() - 240)]
        ) as $r) {
            $id = (int) $r['booking_id'];
            $b  = Database::fetch("SELECT * FROM bookings WHERE id = :i AND status = 'confirmed'", ['i' => $id]);
            if ($b === null || !self::claimNotice($id)) {
                continue;
            }
            $b['payment_method'] = (string) Database::scalar('SELECT method FROM payments WHERE booking_id = :b ORDER BY id LIMIT 1', ['b' => $id], 'cash');
            EventBus::emit('booking.created', ['booking' => $b]);
            EventBus::emit('booking.approved', ['booking' => $b, 'via' => 'counter']);
            $n++;
        }
        return $n;
    }

    /** true = this caller sends the messages of that sale. */
    public static function claimNotice(int $bookingId): bool
    {
        try {
            return CounterDesk::hasColumn('offline_requests', 'notified_at') && Database::update('offline_requests', ['notified_at' => date('Y-m-d H:i:s')], 'booking_id = :b AND notified_at IS NULL', ['b' => $bookingId]) > 0;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** @return array{labels:list<string>, uuid:string, status:string, pnr:?string, seats:list<string>, total:?float, reason:?string, repeat:bool} */
    private static function answer(array $row, bool $repeat): array
    {
        $seats = [];
        if (!empty($row['booking_id'])) {
            $seats = array_map('strval', array_column(
                Database::fetchAll('SELECT seat_no FROM booking_seats WHERE booking_id = :b ORDER BY id', ['b' => (int) $row['booking_id']]),
                'seat_no'
            ));
        }
        /* pos2: the berth's name exactly as the ticket prints it (the stored L1..U36 is not what the bus shows) */
        $labels = $seats !== [] ? QuickTicket::berthNames((int) $row['booking_id'], $seats) : [];
        return [
            'labels' => $labels,
            'uuid'   => (string) $row['uuid'],
            'status' => (string) $row['status'],
            'pnr'    => $row['pnr'] !== null ? (string) $row['pnr'] : null,
            'seats'  => $seats,
            'total'  => $row['total_amount'] !== null ? (float) $row['total_amount'] : null,
            'reason' => $row['fail_reason'] !== null ? (string) $row['fail_reason'] : null,
            'repeat' => $repeat,
        ];
    }

    /**
     * Requests that still need a person: failed, or ticketed for a different
     * amount than the cash the desk took.
     *
     * @return list<array<string,mixed>>
     */
    public static function needingAttention(?int $scopeAdminId, int $limit = 100): array
    {
        $limit  = max(1, min(300, $limit));
        $scope  = $scopeAdminId !== null ? ' AND r.admin_id = :a' : '';
        $params = $scopeAdminId !== null ? ['a' => $scopeAdminId] : [];
        /* pos2 (26 Dec 2026): a part payment the ticket itself shows as an advance is not a mismatch */
        require_once __DIR__ . '/advancepay.php';
        $adv = AdvancePay::ready()
            ? ' AND NOT EXISTS (SELECT 1 FROM bookings ba WHERE ba.id = r.booking_id AND ba.advance_amount > 0 AND ABS(ba.advance_amount - r.cash_taken) <= 1)'
            : '';
        return Database::fetchAll(
            "SELECT r.*, a.full_name AS admin_name
               FROM offline_requests r LEFT JOIN admins a ON a.id = r.admin_id
              WHERE r.resolved_at IS NULL
                AND (r.status = 'failed'
                     OR (r.status = 'ticketed' AND r.cash_taken > 0 AND r.total_amount IS NOT NULL
                         AND ABS(r.cash_taken - r.total_amount) > 1{$adv}))
                    {$scope}
              ORDER BY r.received_at DESC
              LIMIT {$limit}",
            $params
        );
    }

    /** A person writes what was done about a failed / mismatched request. */
    public static function resolve(int $id, int $byAdminId, string $note): bool
    {
        if (mb_strlen(trim($note)) < 3) {
            throw new RuntimeException('Write what was done (re-seated by hand, money returned...).');
        }
        return Database::update('offline_requests', [
            'resolved_by'  => $byAdminId,
            'resolved_at'  => date('Y-m-d H:i:s'),
            'resolve_note' => mb_substr(trim($note), 0, 255),
        ], 'id = :i AND resolved_at IS NULL', ['i' => $id]) > 0;
    }
}
