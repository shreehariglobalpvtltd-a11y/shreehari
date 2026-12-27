<?php
/**
 * =====================================================================
 *  EventBus — the automation backbone (in-process pub/sub).
 *
 *  Booking / trip / agent lifecycle code EMITS named events from
 *  post-commit positions (never inside a Database::transaction closure —
 *  see includes/db.php §"network side effects"), and the listeners
 *  registered at the bottom of this file fan out to WhatsApp / email /
 *  SMS through the Notify class.
 *
 *  Three hard rules, learned the expensive way:
 *
 *   1. emit() NEVER throws. Every handler runs inside its own try/catch;
 *      a broken WhatsApp send must never 500 a booking (production turns
 *      E_WARNING into a thrown ErrorException — the $boardingStop
 *      incident).
 *   2. Nothing here runs inside an open DB transaction. Emissions sit
 *      after commit at every call site; a deadlock retry must not
 *      re-send messages.
 *   3. Exactly-once sends use claim(): check the Settings toggle FIRST,
 *      then claim, then send — a claim taken while a channel is off
 *      would permanently eat the message (same contract as
 *      Notify::tripEventEnabled / trip_events).
 *
 *  Every emit is journalled into automation_log (best-effort: a missing
 *  table — migration not yet run on live — degrades to file logs only).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class EventBus
{
    /** @var array<string, list<callable>> */
    private static array $listeners = [];

    private static bool $registered = false;

    /** @var list<array{0:string,1:array<string,mixed>}>|null sf1: events waiting until the counter has its answer */
    private static ?array $held = null;

    /** sf1 (27 Dec 2026): keep what is emitted from here on, in order, until release(). Only the POS sale asks for it. */
    public static function hold(): void
    {
        self::$held ??= [];
    }

    public static function release(): void
    {
        $list = self::$held ?? [];
        self::$held = null;
        foreach ($list as [$event, $data]) {
            self::emit($event, $data);
        }
    }

    /** Subscribe a handler to one event name. */
    public static function on(string $event, callable $handler): void
    {
        self::$listeners[$event][] = $handler;
    }

    /**
     * Fire an event. Never throws; handler failures are logged to the
     * 'automation' channel and recorded on the automation_log row.
     *
     * @param array<string, mixed> $data
     */
    public static function emit(string $event, array $data = []): void
    {
        if (self::$held !== null) {
            self::$held[] = [$event, $data];
            return;
        }
        $errors = [];

        foreach (self::$listeners[$event] ?? [] as $handler) {
            try {
                $handler($data);
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
                try {
                    Logger::error('Event handler failed', [
                        'event' => $event,
                        'error' => $e->getMessage(),
                        'file'  => $e->getFile() . ':' . $e->getLine(),
                    ], 'automation');
                } catch (Throwable $ignored) {
                    // Logging must never take the request down either.
                }
            }
        }

        self::journal($event, $data, $errors === [] ? 'ok' : 'fail', implode(' | ', $errors));

        /* vs1 (2 Dec 2026, owner "viasocket ... sab ko lagi jodeu app ma"): the same event, as one outbox row
           for the owner's viaSocket flow (cron/viasocket.php sends it). Off = one cached settings read. */
        if (!str_starts_with($event, 'test.')) {
            try {
                if (!class_exists('ViaSocket') && is_file(__DIR__ . '/viasocket.php')) {
                    require_once __DIR__ . '/viasocket.php';
                }
                if (class_exists('ViaSocket')) {
                    ViaSocket::queue($event, $data);
                }
            } catch (Throwable $ignored) {
                // never a broken booking because of an automation
            }
        }
    }

    /**
     * Exactly-once claim. INSERT IGNORE against automation_log's UNIQUE
     * dedupe_key; only the winner (rowCount > 0) may send.
     *
     * Returns FALSE when the table is missing (migration pending on
     * live) — deliberately: "no dedupe ledger" must mean "no repeated
     * alert spam every cron tick", not "send freely".
     */
    public static function claim(string $dedupeKey, string $event): bool
    {
        try {
            $stmt = Database::query(
                'INSERT IGNORE INTO automation_log (event, dedupe_key, status) VALUES (:e, :k, :s)',
                ['e' => substr($event, 0, 50), 'k' => substr($dedupeKey, 0, 120), 's' => 'ok']
            );
            return $stmt->rowCount() > 0;
        } catch (Throwable $e) {
            try {
                Logger::warning('EventBus claim unavailable (run upgrade-2026-08-automation.sql?)', [
                    'key' => $dedupeKey, 'error' => $e->getMessage(),
                ], 'automation');
            } catch (Throwable $ignored) {
            }
            return false;
        }
    }

    /** Best-effort journal row; a missing table degrades silently. */
    private static function journal(string $event, array $data, string $status, string $error): void
    {
        try {
            // Keep the payload light: ids and scalars, never the whole row.
            $slim = [];
            foreach ($data as $k => $v) {
                if (is_array($v)) {
                    foreach (['id', 'pnr', 'status', 'sold_by_admin_id', 'total_amount'] as $col) {
                        if (isset($v[$col])) {
                            $slim[$k . '.' . $col] = $v[$col];
                        }
                    }
                } elseif (is_scalar($v) || $v === null) {
                    $slim[$k] = $v;
                }
            }
            Database::query(
                'INSERT INTO automation_log (event, data, status, error) VALUES (:e, :d, :s, :err)',
                [
                    'e'   => substr($event, 0, 50),
                    'd'   => substr(json_encode($slim, JSON_UNESCAPED_UNICODE) ?: '{}', 0, 2000),
                    's'   => $status,
                    'err' => $error !== '' ? substr($error, 0, 500) : null,
                ]
            );
        } catch (Throwable $ignored) {
            // Table not migrated yet — the file log from emit() still has it.
        }
    }

    /**
     * Register the automation listeners exactly once (bootstrap calls
     * this via the require of events.php below).
     */
    /**
     * 23 Sep 2026 (v3 brief §9): after a booking is confirmed or cancelled the
     * office / agent WhatsApp gets the live seat-status PNG of every departure
     * that booking sits on. Behind seat_status_wa_on (default OFF); a failure
     * here can never touch the sale - emit() already swallows, and this
     * swallows again so a drawing error is one log line, not a lost ticket.
     */
    private static function seatStatusCard(array $booking, string $reason): void
    {
        try {
            if (!Settings::getBool('seat_status_wa_on', false)) {
                return;
            }
            require_once INCLUDE_PATH . '/seatstatuspng.php';
            $bid = (int) ($booking['id'] ?? 0);
            foreach (SeatStatusPng::scheduleIdsFor($bid) as $sid) {
                SeatStatusPng::notify($sid, $reason, $bid > 0 ? $bid : null);
            }
        } catch (Throwable $e) {
            Logger::warning('Seat-status card hook failed', ['err' => $e->getMessage()]);
        }
    }

    public static function registerDefaultListeners(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        // Notify (and its ticket.php dependency) is NOT bootstrap-loaded —
        // pull it in lazily so plain page views never pay for it.
        $notify = static function (): bool {
            require_once __DIR__ . '/notify.php';
            return true;
        };

        // Same lazy treatment for the customer vault: a page view that emits
        // no booking event should not pay to load it.
        $vault = static function (): bool {
            require_once __DIR__ . '/gemvault.php';
            require_once __DIR__ . '/boarding.php';
            require_once __DIR__ . '/quickticket.php';
            return true;
        };

        /* ---------------- the customer vault ----------------
           Deliberately its own listener rather than a call inside
           BookingService::create(): emit() runs after the transaction has
           committed and swallows every handler exception, so a vault problem
           can neither roll back a sale nor 500 the checkout. The worst case
           is a missing profile row, which the nightly hygiene job rebuilds.

           TWO events, on purpose:
             · created  — capture the CONTACT the moment it exists, even for a
                          booking that is never paid for. A phone number that
                          reached us is an asset whether or not that particular
                          seat sold.
             · approved — re-learn the travel habits, which only a settled
                          booking is evidence of. */

        self::on('booking.created', static function (array $d) use ($vault): void {
            $booking = $d['booking'] ?? [];
            if ($booking === []) {
                return;
            }
            $vault();
            GemVault::upsert(
                (string) ($booking['contact_phone'] ?? ''),
                '',
                (string) ($booking['contact_country_code'] ?? ''),
                match ((string) ($booking['source'] ?? 'web')) {
                    'counter' => 'counter',
                    'agent'   => 'agent',
                    'admin'   => 'admin',
                    'app'     => 'app',
                    default   => 'web',
                },
                isset($booking['user_id']) && $booking['user_id'] !== null ? (int) $booking['user_id'] : null
            );
        });

        self::on('booking.approved', static function (array $d) use ($vault): void {
            $booking = $d['booking'] ?? [];
            if ($booking === []) {
                return;
            }
            $vault();
            GemVault::noteBooking($booking);
        });

        /* tix1 (24 Dec 2026): a ticket sold while the bus is already on the road - tell its crew (their list refreshes only
           every 5 minutes, on an open screen), or the office when no crew is set. No name, no phone. Once per ticket;
           can never fail a sale. */
        $lateSale = static function (array $d): void {
            try {
                $b = $d['booking'] ?? [];
                $id = (int) ($b['id'] ?? 0);
                if ($id <= 0) { return; }
                $l = Database::fetch(
                    "SELECT b.pnr, b.status, b.total_amount, b.booking_mode, l.boarding_stop, l.schedule_id, l.travel_date, l.seat_count
                       FROM bookings b JOIN booking_legs l ON l.booking_id = b.id AND l.leg_type = 'outbound' JOIN schedules s ON s.id = l.schedule_id
                      WHERE b.id = :i AND s.status = 'departed' LIMIT 1", ['i' => $id]);
                if ($l === null || (string) $l['status'] !== 'confirmed' || (string) $l['travel_date'] !== todayISO() || !self::claim('latesale:' . $l['pnr'], 'late_sale')) {
                    return;
                }
                foreach (['boarding', 'seats', 'advancepay', 'crewinbox', 'adminalerts'] as $f) { require_once __DIR__ . '/' . $f . '.php'; }
                $seats = array_map(static fn($s): string => Seats::displayLabel((string) $s, 'sleeper', (string) ($l['booking_mode'] ?: 'sharing')), pluck(Database::fetchAll(
                    'SELECT seat_no FROM booking_seats WHERE booking_id = :b AND released_at IS NULL ORDER BY seat_no', ['b' => $id]), 'seat_no'));
                $due  = max(0.0, round((float) $l['total_amount'] - AdvancePay::verified($id), 2));
                $text = trim((string) preg_replace('/\s*\[[^\]]*\]\s*$/u', '', (string) $l['boarding_stop'])) . ' · सिट ' . implode(', ', $seats) . ' · ' . (int) $l['seat_count'] . ' जना · ' . ($due > 0 ? 'पैसा लिनुहोस् ' . inr($due) : 'पैसा तिरेको');
                if (CrewInbox::send((int) $l['schedule_id'], 'system', '🎫 बाटोमा नयाँ यात्रु · New passenger', $text, null, false, null) === 0) {
                    AdminAlerts::push('late_sale', '🎫 हिँडिसकेको बसमा नयाँ टिकट — चालकलाई फोन गर्नुहोस्', (string) $l['pnr'] . ' · ' . $text,
                        '/admin/manifest.php?sid=' . (int) $l['schedule_id'], '🎫', 'latesale:' . $l['pnr']);
                }
            } catch (Throwable $e) {
                Logger::warning('late sale crew note: ' . $e->getMessage());
            }
        };
        self::on('booking.approved', $lateSale);
        self::on('booking.created', $lateSale);

        /* ---------------- booking lifecycle ---------------- */

        self::on('booking.created', static function (array $d) use ($notify): void {
            $booking = $d['booking'] ?? [];
            if ($booking === []) {
                return;
            }
            $notify();
            // 'admin' too: a sale keyed in by office staff is paid on the spot, so
            // the "verify this payment" ping and the pay-instructions ack are wrong.
            $counter = in_array((string) ($booking['source'] ?? 'web'), ['counter', 'agent', 'admin'], true);
            if (!$counter && empty($booking['is_cod'])) {
                // Online-payment bookings only: admin gets the "verify this"
                // ping, the customer an ack with payment instructions. COD
                // confirms instantly (bookingConfirmed via booking.approved)
                // and counter sales were made by staff themselves.
                Notify::bookingReceived($booking);
                Notify::bookingPlaced($booking);
            }
        });

        self::on('booking.payment_uploaded', static function (array $d) use ($notify): void {
            $booking = $d['booking'] ?? [];
            if ($booking === []) {
                return;
            }
            $notify();
            Notify::paymentProofUploaded($booking, (string) ($d['kind'] ?? ''));
        });

        self::on('booking.approved', static function (array $d) use ($notify): void {
            $booking = $d['booking'] ?? [];
            if ($booking === []) {
                return;
            }
            $notify();
            $journalFrom = count(Notify::whatsappJournal());
            Notify::bookingConfirmed($booking);
            // 3 Oct 2026: AiSensy ticket confirmation (whatsapp/aisensy.php).
            // Default mode 'fallback' = only when the main driver missed the
            // customer. Never allowed to break the confirmation fan-out.
            try {
                require_once dirname(__DIR__) . '/whatsapp/aisensy.php';
                AiSensyAPI::onBookingConfirmed($booking);
            } catch (Throwable $e) {
                Logger::warning('AiSensy hook failed', ['err' => $e->getMessage()], 'whatsapp');
            }
            /* 19 Nov 2026 (WA-1): with AiSensy off nothing queued a ticket the
               Meta number could not deliver, so a Nepal customer who wrote "hi"
               a minute later still got nothing. The "hi" queue now gets a row
               for every number on the booking the send did not reach
               (wa_queue_meta_on). Never breaks the fan-out. */
            try {
                require_once __DIR__ . '/waqueue.php';
                WaQueue::afterNotify($booking, $journalFrom);
            } catch (Throwable $e) {
                Logger::warning('wa queue after-notify hook failed', ['err' => $e->getMessage()], 'whatsapp');
            }
            // 10 Oct 2026: watch that the passenger really gets it; if not, the
            // route agent hands it over (includes/waagentroute.php, free only).
            try {
                require_once __DIR__ . '/waagentroute.php';
                WaAgentRoute::onConfirmed($booking);
            } catch (Throwable $e) {
                Logger::warning('agent route watch failed', ['err' => $e->getMessage()], 'whatsapp');
            }
            // 4 Oct 2026: ticket copy by email to the agent / counter who sold it.
            try {
                require_once __DIR__ . '/sellermail.php';
                SellerMail::ticketCopy($booking);
            } catch (Throwable $e) {
                Logger::warning('Seller ticket email hook failed', ['err' => $e->getMessage()], 'mail');
            }
            Notify::agentBookingApproved($booking);
            self::seatStatusCard($booking, 'approved');
        });

        self::on('booking.rejected', static function (array $d) use ($notify): void {
            $booking = $d['booking'] ?? [];
            if ($booking === []) {
                return;
            }
            $notify();
            Notify::paymentRejected($booking, (string) ($d['reason'] ?? ''));
            Notify::agentBookingRejected($booking, (string) ($d['reason'] ?? ''));
        });

        self::on('booking.cancelled', static function (array $d) use ($notify): void {
            $booking = $d['booking'] ?? [];
            if ($booking === []) {
                return;
            }
            $notify();
            self::seatStatusCard($booking, 'cancelled');
            $refund = (array) ($d['refund'] ?? []);
            /* A QuickBot one-tap ticket undone inside its free window: nothing
               was paid, so the passenger gets the short undo copy and the
               office is not paged for a ₹0 refund (bell + register still show
               it). The AMOUNT decides, not the label: if the desk had already
               taken the cash (settleCod marks the COD payment verified), a real
               refund is due and the ordinary cancel copy must go out to both —
               a quiet "nothing to pay" would strand the passenger's money. */
            if ((string) ($d['via'] ?? '') === 'undo' && (float) ($refund['amount'] ?? 0) <= 0.0) {
                Notify::bookingUndone($booking);
            } else {
                Notify::bookingCancelled($booking, $refund);
            }
            Notify::agentBookingCancelled($booking);
        });

        self::on('booking.cod_settled', static function (array $d) use ($notify): void {
            $booking = $d['booking'] ?? [];
            if ($booking === []) {
                return;
            }
            $notify();
            Notify::codSettled($booking);
        });

        /* ---------------- Office chat system lines (9 Oct 2026) ----------------
           When a ticket that already has an office <-> agent conversation is
           confirmed, rejected, cancelled or its cash collected, one grey line
           lands in that conversation, so both sides read the outcome where
           they asked. StaffMsg::system() never CREATES a thread, never pushes,
           and is a no-op on a database without the chat tables. The line
           states what happened - it decides nothing (refunds stay manual). */
        $chatLine = static function (array $d, string $text): void {
            $bid = (int) (($d['booking'] ?? [])['id'] ?? 0);
            if ($bid <= 0) {
                return;
            }
            require_once __DIR__ . '/staffmsg.php';
            StaffMsg::system($bid, $text);
        };
        self::on('booking.approved', static function (array $d) use ($chatLine): void {
            $chatLine($d, '✅ Payment verified — ticket confirmed · टिकट पक्का भयो');
        });
        self::on('booking.rejected', static function (array $d) use ($chatLine): void {
            $why = trim((string) ($d['reason'] ?? ''));
            $chatLine($d, '⛔ Payment not accepted by the office · भुक्तानी स्वीकार भएन' . ($why !== '' ? ' — ' . mb_substr($why, 0, 160) : ''));
        });
        self::on('booking.cancelled', static function (array $d) use ($chatLine): void {
            $chatLine($d, '❌ Ticket cancelled · टिकट रद्द — any refund is settled by the office by hand');
        });
        self::on('booking.cod_settled', static function (array $d) use ($chatLine): void {
            $chatLine($d, '💵 Cash collected (COD settled) · नगद बुझियो');
        });

        // booking.boarded / booking.expired / trip.* are journalled by
        // emit() itself; no outbound messages beyond what TripNotify
        // already sends per passenger.

        /* ---------------- agent lifecycle ---------------- */

        self::on('agent.registered', static function (array $d) use ($notify): void {
            $notify();
            Notify::agentWelcome(
                (int) ($d['admin_id'] ?? 0),
                (string) ($d['full_name'] ?? ''),
                (string) ($d['phone'] ?? '')
            );
        });

        /* ---------------- capacity alerts ---------------- */

        self::on('seats.low', static function (array $d) use ($notify): void {
            $notify();
            Notify::lowSeatAlert($d);
        });
    }
}

EventBus::registerDefaultListeners();
