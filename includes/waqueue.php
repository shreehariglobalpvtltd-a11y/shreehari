<?php
/**
 * includes/waqueue.php — the WhatsApp ticket by "hi" (4 Oct 2026).
 *
 * Owner: "AiSensy bata WhatsApp … Nepal India 2 tai number ma jane … customer
 * lai nagaye kun counter bata katyo tyaslai gayeni hunchha … free automatic
 * … ek choti hi lekhne bas, 24 free msg."
 *
 * HOW WHATSAPP CHARGES. A message the business starts needs an approved
 * template (paid, and ours are still PENDING). A message inside the 24 hours
 * after a person last wrote to us is free and needs no template. So:
 *
 *   1. Every confirmed ticket gets a row here for each number it should reach:
 *      the customer, the customer's second number (India / Nepal), and the
 *      counter or agent who sold it (a copy, so it is never lost).
 *   2. If that number's free window is open it goes NOW (the ticket picture).
 *      If not, the row WAITS.
 *   3. The moment that number writes anything ("hi") to the AiSensy number,
 *      whatsapp/aisensy-webhook.php opens its window here and every waiting
 *      ticket for it goes out, free, automatically.
 *   4. cron/wa-ticket-queue.php asks AiSensy what really happened to each
 *      sent message (an accepted send can still fail later): DELIVERED / READ
 *      are marked, a "no window" failure goes back to waiting, and a customer
 *      whose ticket failed gets the seller copy queued.
 *
 * Numbers are stored as international digits (91…, 977…): an Indian and a
 * Nepali mobile can share the same last 10 digits, so matching is always on
 * the full number. A ticket is only ever sent to a number written on that
 * booking (customer / second number) or to the staff member who sold it —
 * never to whoever types a PNR (PNRs are sequential).
 *
 * Never throws to its callers: every public entry point catches and logs.
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

if (!class_exists('AiSensyAPI')) {
    require_once dirname(__DIR__) . '/whatsapp/aisensy.php';
}

final class WaQueue
{
    /** The free window is 24 h; stay ten minutes clear of the edge. */
    public const WINDOW_MINUTES = 1430;

    /** A waiting ticket is dropped after this many days (or once travelled). */
    public const KEEP_DAYS = 7;

    /** Meta's "no open 24 h window" failures (re-engagement / unsupported in window): the ticket waits for a "hi". */
    public const WINDOW_CODES = [131047, 131051];

    /** via of a ticket Notify's Cloud API driver sent (afterNotify); starts with 'meta' so the webhook reaches it. */
    public const VIA_NOTIFY = 'meta notify';

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = Database::fetch("SHOW TABLES LIKE 'wa_ticket_queue'") !== null
                    && Database::fetch("SHOW TABLES LIKE 'wa_windows'") !== null;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready && Settings::getBool('wa_hi_queue_on', true);
    }

    /** The number customers send "hi" to, as digits. */
    public static function hiNumber(): string
    {
        /* 10 Oct 2026: the META number (SiteFacts::chatDigits) by default. Its
           webhook is live and its free 24 h window carries the ticket PNG
           (whatsapp/webhook.php → onInbound(…, 'meta')); the AiSensy number
           never had an inbound webhook, so a "hi" sent there reached nobody.
           wa_hi_meta = 0 (or wa_policy aisensy_only) goes back to AiSensy. */
        if (Settings::getBool('wa_hi_meta', true) && strtolower(Settings::getString('wa_policy', 'meta_first')) !== 'aisensy_only') {
            require_once INCLUDE_PATH . '/sitefacts.php';
            return SiteFacts::chatDigits();
        }
        $d = preg_replace('/\D+/', '', Settings::getString('aisensy_wa_number', '918735881507')) ?? '';
        return $d !== '' ? $d : '918735881507';
    }

    /** wa.me link that opens WhatsApp with "Hi <PNR>" typed, to the AiSensy number. */
    public static function hiLink(string $pnr = ''): string
    {
        $text = 'Hi' . ($pnr !== '' ? ' ' . $pnr : '');
        return 'https://wa.me/' . self::hiNumber() . '?text=' . rawurlencode($text);
    }

    /* -----------------------------------------------------------------
     *  Numbers
     * ----------------------------------------------------------------- */

    /** International digits for a raw number and a country hint (IN / NP / 91 / 977), or ''. */
    public static function intl(string $raw, string $hint = ''): string
    {
        $d = preg_replace('/\D+/', '', $raw) ?? '';
        if ($d === '') {
            return '';
        }
        if (str_starts_with($d, '00')) {
            $d = substr($d, 2);
        }
        $d = ltrim($d, '0');
        if (strlen($d) === 10) {
            $h = strtoupper(trim($hint));
            $cc = ($h === 'NP' || $h === '977') ? '977' : '91';
            $d = $cc . $d;
        }
        return AiSensyAPI::normalizePhone($d);
    }

    /**
     * Who should get this ticket, customer first, as [phone, role] pairs.
     * (A list, not a phone-keyed map: PHP turns a digit-string key into an
     * int, and a 13-digit int is not the string the queue stores.)
     *
     * @param array<string,mixed> $b a bookings row
     * @return list<array{0:string,1:string}>
     */
    public static function recipients(array $b): array
    {
        $map = self::recipientMap($b);
        $out = [];
        foreach ($map as $phone => $role) {
            $out[] = [(string) $phone, $role];
        }
        return $out;
    }

    /** The role this number has on the booking, or '' when it is not on it. */
    public static function roleOf(array $b, string $phone): string
    {
        foreach (self::recipients($b) as [$p, $role]) {
            if ($p === $phone) {
                return $role;
            }
        }
        return '';
    }

    /** @return array<string|int,string> */
    private static function recipientMap(array $b): array
    {
        $out = [];
        $cust = class_exists('Notify') ? Notify::whatsappNumberFor($b) : '';
        $cust = $cust !== '' ? AiSensyAPI::normalizePhone($cust) : self::intl((string) ($b['contact_phone'] ?? ''), (string) ($b['contact_country_code'] ?? ''));
        if ($cust !== '') {
            $out[$cust] = 'customer';
        }
        /* 19 Nov 2026 (WA-1): the second number's own country; when it was not
           stamped, the booking's (never a blind 91 for a Nepal booking). */
        $altHint = trim((string) ($b['alt_country_code'] ?? ''));
        if ($altHint === '' && trim((string) ($b['alt_phone'] ?? '')) !== '') {
            $altHint = class_exists('Notify') ? (string) (Notify::bookingCountryHint($b) ?? '') : (string) ($b['contact_country_code'] ?? '');
        }
        $alt = self::intl((string) ($b['alt_phone'] ?? ''), $altHint);
        if ($alt !== '' && preg_match('/^(91|977)0+$/', $alt) === 1) {
            $alt = '';        // the walk-in placeholder 0000000000 is nobody's number
        }
        if ($alt !== '' && !isset($out[$alt])) {
            $out[$alt] = 'alt';
        }
        if (Settings::getBool('wa_seller_copy_on', true)) {
            $s = self::sellerPhone($b);
            if ($s !== '' && !isset($out[$s])) {
                $out[$s] = 'seller';
            }
        }
        return $out;
    }

    /**
     * The WhatsApp of the person who CUT this ticket: for a desk sale the
     * clerk who took the money (the sale is re-credited to an agent right
     * after, so sold_by is not the clerk), else the selling agent.
     */
    public static function sellerPhone(array $b): string
    {
        $own = self::clerkPhone($b);
        return $own !== '' ? $own : self::deskPhone($b);
    }

    /** The clerk's / agent's own number for this sale, or ''. bk1: a copy to anybody else (counter, office) goes free only, never on a paid template. */
    public static function clerkPhone(array $b): string
    {
        $bid = (int) ($b['id'] ?? 0);
        $ids = [];
        try {
            $clerk = (int) Database::scalar(
                "SELECT verified_by FROM payments WHERE booking_id = :b AND verified_by IS NOT NULL ORDER BY id ASC LIMIT 1",
                ['b' => $bid], 0
            );
            if ($clerk > 0 && in_array((string) ($b['source'] ?? ''), ['counter', 'admin', 'agent'], true)) {
                $ids[] = $clerk;
            }
        } catch (Throwable $e) {
        }
        $sold = (int) ($b['sold_by_admin_id'] ?? 0);
        if ($sold > 0 && !in_array($sold, $ids, true)) {
            $ids[] = $sold;
        }
        foreach ($ids as $id) {
            try {
                $r = Database::fetch(
                    'SELECT a.phone, a.is_active, p.whatsapp, p.display_phone, p.country_code, p.counter_code
                       FROM admins a LEFT JOIN admin_profiles p ON p.admin_id = a.id
                      WHERE a.id = :i LIMIT 1',
                    ['i' => $id]
                );
            } catch (Throwable $e) {
                $r = null;
            }
            if ($r === null || (int) $r['is_active'] !== 1) {
                continue;
            }
            $hint = (string) ($r['country_code'] ?? '');
            if ($hint === '' && (string) ($r['counter_code'] ?? '') !== '' && class_exists('CounterDesk')) {
                $hint = (string) (CounterDesk::get((string) $r['counter_code'])['country'] ?? '');
            }
            foreach (['whatsapp', 'display_phone', 'phone'] as $col) {
                $n = self::intl((string) ($r[$col] ?? ''), $hint);
                if ($n !== '') {
                    return $n;
                }
            }
        }
        return '';
    }

    /**
     * bk1 (1 Jan 2027, owner: "kun counter bata kateko xa teshi number samma deliver gardeos"): the clerk
     * has no number of their own (a counter's PIN login never has one), so the copy goes to the counter
     * that cut the ticket - its WhatsApp, its in-charge, its phone - else to the office. '' for a sale no
     * desk made (website / bot). Switch: wa_desk_copy_on (default 1).
     */
    public static function deskPhone(array $b): string
    {
        $code = trim((string) ($b['counter_code'] ?? ''));
        if (!in_array((string) ($b['source'] ?? ''), ['counter', 'admin'], true) && $code === '') {
            return '';
        }
        if (!Settings::getBool('wa_desk_copy_on', true)) {
            return '';
        }
        try {
            require_once INCLUDE_PATH . '/counterdesk.php';
            $d = $code !== '' ? CounterDesk::get($code) : null;
            $d = (int) ($d['is_active'] ?? 0) === 1 ? $d : null;   // a closed counter's old number gets no passenger
            foreach (['whatsapp', 'incharge_phone', 'phone'] as $col) {
                $n = self::intl((string) ($d[$col] ?? ''), (string) ($d['country'] ?? ''));
                if ($n !== '' && preg_match('/^(91|977)0+$/', $n) !== 1) {
                    return $n;
                }
            }
        } catch (Throwable $e) {
            Logger::warning('desk number lookup failed', ['e' => $e->getMessage(), 'counter' => $code]);
        }
        return self::intl(Settings::officeWhatsApp());
    }

    /** The active counters whose own number this is (last 10 digits; deskPhone() then checks the full number). @return list<string> */
    private static function desksOf(string $last10): array
    {
        require_once INCLUDE_PATH . '/counterdesk.php';
        $out = [];
        foreach (CounterDesk::all(true) as $code => $d) {
            foreach (['whatsapp', 'incharge_phone', 'phone'] as $col) {
                if (substr(preg_replace('/\D+/', '', (string) ($d[$col] ?? '')) ?? '', -10) === $last10) {
                    $out[] = (string) $code;
                    break;
                }
            }
        }
        return $out;
    }

    /* -----------------------------------------------------------------
     *  The free 24 h window
     * ----------------------------------------------------------------- */

    public static function windowOpen(string $phone): bool
    {
        if (!self::ready() || $phone === '') {
            return false;
        }
        try {
            return Database::fetch(
                'SELECT 1 FROM wa_windows WHERE phone = :p AND last_in_at >= NOW() - INTERVAL ' . self::WINDOW_MINUTES . ' MINUTE',
                ['p' => $phone]
            ) !== null;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** A message FROM this number reached us: its free window starts now. */
    public static function touchWindow(string $phone, string $text = ''): void
    {
        if (!self::ready() || $phone === '') {
            return;
        }
        try {
            Database::run(
                'INSERT INTO wa_windows (phone, last_in_at, last_text) VALUES (:p, NOW(), :t)
                 ON DUPLICATE KEY UPDATE last_in_at = NOW(), last_text = :t2',
                ['p' => $phone, 't' => mb_substr($text, 0, 160), 't2' => mb_substr($text, 0, 160)]
            );
        } catch (Throwable $e) {
            Logger::warning('wa window touch failed', ['e' => $e->getMessage()]);
        }
    }

    /* -----------------------------------------------------------------
     *  Queue
     * ----------------------------------------------------------------- */

    /** Insert (or keep) the row for this ticket and number. Returns its id, 0 on failure. */
    public static function enqueue(int $bid, string $pnr, string $phone, string $role): int
    {
        if (!self::ready() || $bid <= 0 || $phone === '') {
            return 0;
        }
        try {
            Database::run(
                'INSERT IGNORE INTO wa_ticket_queue (booking_id, pnr, phone, role) VALUES (:b, :p, :ph, :r)',
                ['b' => $bid, 'p' => $pnr, 'ph' => $phone, 'r' => $role]
            );
            return (int) Database::scalar('SELECT id FROM wa_ticket_queue WHERE booking_id = :b AND phone = :ph', ['b' => $bid, 'ph' => $phone], 0);
        } catch (Throwable $e) {
            Logger::warning('wa queue insert failed', ['e' => $e->getMessage(), 'pnr' => $pnr]);
            return 0;
        }
    }

    /** Record a send done elsewhere (the approved template) so the cron can check it. */
    public static function recordSent(int $bid, string $pnr, string $phone, string $role, string $via, string $wamid): void
    {
        $id = self::enqueue($bid, $pnr, $phone, $role);
        if ($id > 0) {
            Database::run(
                "UPDATE wa_ticket_queue SET status = 'sent', via = :v, wamid = :w, sent_at = NOW(), attempts = attempts + 1, last_error = NULL, checked_at = NULL WHERE id = :i",
                ['v' => self::via($via), 'w' => $wamid !== '' ? $wamid : null, 'i' => $id]
            );
        }
    }

    /** qa1 (30 Nov 2026): via is VARCHAR(20) and live runs STRICT_TRANS_TABLES - a longer value
        failed the whole UPDATE (the row stayed 'pending'). Every writer goes through this. */
    public static function via(string $via): string
    {
        return mb_substr($via, 0, 20);
    }

    /**
     * Send this queued ticket now IF the number's free window is open
     * (or $force). Returns true when AiSensy accepted it.
     */
    public static function tryNow(int $rowId, bool $force = false): bool
    {
        if (!self::ready() || $rowId <= 0) {
            return false;
        }
        try {
            $q = Database::fetch('SELECT * FROM wa_ticket_queue WHERE id = :i', ['i' => $rowId]);
            if ($q === null || !in_array((string) $q['status'], ['pending', 'failed'], true)) {
                return false;
            }
            if (!$force && !self::windowOpen((string) $q['phone'])) {
                return false;
            }
            $b = Database::fetch('SELECT * FROM bookings WHERE id = :b', ['b' => (int) $q['booking_id']]);
            if ($b === null || !in_array((string) $b['status'], ['confirmed', 'completed'], true)) {
                Database::run("UPDATE wa_ticket_queue SET status = 'expired', last_error = 'booking not confirmed' WHERE id = :i", ['i' => $rowId]);
                return false;
            }
            return self::deliver($q, $b);
        } catch (Throwable $e) {
            Logger::warning('wa queue send failed', ['e' => $e->getMessage(), 'row' => $rowId]);
            return false;
        }
    }

    /**
     * Someone wrote to the AiSensy number: send every ticket waiting for that
     * number, plus any PNR they typed that belongs to them. Returns how many
     * tickets went out.
     */
    public static function onInbound(string $phone, string $text, string $sender = 'aisensy'): int
    {
        if (!self::ready() || $phone === '') {
            return 0;
        }
        $sent = 0;
        try {
            /* 9 Oct 2026: a "hi" to the META number opens a window THERE
               (recorded by whatsapp/webhook.php in kv wa_inbound, read by
               WaRoute); wa_windows stays the AiSensy number's own record. */
            if ($sender !== 'meta') {
                self::touchWindow($phone, $text);
            }

            // A PNR they typed, when this number is on that booking (or sold it).
            if (preg_match_all('/SHG-?\s?(\d{4})-?\s?(\d{3,6})/i', $text, $m, PREG_SET_ORDER)) {
                foreach (array_slice($m, 0, 3) as $hit) {
                    $pnr = 'SHG-' . $hit[1] . '-' . str_pad($hit[2], 5, '0', STR_PAD_LEFT);
                    $b = Database::fetch('SELECT * FROM bookings WHERE pnr = :p LIMIT 1', ['p' => $pnr]);
                    if ($b === null) {
                        continue;
                    }
                    $role = self::roleOf($b, $phone);
                    $id   = 0;
                    if ($role !== '') {
                        $id = self::enqueue((int) $b['id'], (string) $b['pnr'], $phone, $role);
                        Database::run("UPDATE wa_ticket_queue SET status = 'pending' WHERE id = :i AND status IN ('sent','delivered','read','failed','expired')", ['i' => $id]);
                    } else {
                        // Not on the booking by the tables, but a copy is waiting for this very number (a clerk's).
                        $id = (int) Database::scalar(
                            "SELECT id FROM wa_ticket_queue WHERE phone = :p AND pnr = :n AND status IN ('pending','failed') ORDER BY id DESC LIMIT 1",
                            ['p' => $phone, 'n' => (string) $b['pnr']], 0);
                    }
                    // A PNR asked for by name goes now, whoever they are on it (the Meta rule below sends only customer rows).
                    if ($sender === 'meta' && $id > 0 && self::tryNow($id, true)) {
                        $sent++;
                    }
                }
            }

            /* 9 Oct 2026 (owner: "passenger list magda sara ticket pathaidiyo -
               sensible hos"): on the META number an inbound is usually a
               question, not a request for tickets. So only the CUSTOMER's own
               waiting tickets go (newest 3) - a seller copy goes only when the
               seller typed that PNR (handled above). The AiSensy number keeps
               its old "hi = everything waiting" rule. */
            $meta = $sender === 'meta';
            $rows = Database::fetchAll(
                "SELECT id FROM wa_ticket_queue
                  WHERE phone = :p AND status IN ('pending','failed')" . ($meta ? " AND role IN ('customer','alt')" : '') . "
                    AND created_at >= NOW() - INTERVAL " . self::KEEP_DAYS . " DAY
                  ORDER BY id DESC LIMIT " . ($meta ? 3 : 10),
                ['p' => $phone]
            );
            foreach ($rows as $r) {
                if (self::tryNow((int) $r['id'], true)) {
                    $sent++;
                }
            }
            if ($meta) {
                $sent += self::sellerHi($phone);
            }
        } catch (Throwable $e) {
            Logger::warning('wa inbound flush failed', ['e' => $e->getMessage()]);
        }
        return $sent;
    }

    /** hi1: how far back an agent's "hi" collects tickets they cut, and how many go per message. */
    public const SELLER_HI_HOURS = 48;
    public const SELLER_HI_MAX   = 5;

    /**
     * hi1 (5 Dec 2026, owner: "hi lekhexi customer ya agent lai WhatsApp ma ticket jaos, baki ta
     * bot le garx, bot lai kei kharch nagarne"): an agent / counter clerk who writes anything to the
     * Meta number has just opened their free 24 h window, so every ticket THEY cut in the last
     * SELLER_HI_HOURS that has not reached their WhatsApp yet goes now, free, newest first, at most
     * SELLER_HI_MAX per message. Each ticket goes once (a sent row is never sent again). Only to the
     * number WaQueue::sellerPhone() names for that booking - never to whoever writes.
     * Switch wa_seller_hi_on (default 1). Returns how many went.
     */
    public static function sellerHi(string $phone): int
    {
        if ($phone === '' || !self::ready() || !Settings::getBool('wa_seller_hi_on', true)
            || !Settings::getBool('wa_seller_copy_on', true)) {
            return 0;
        }
        $last10 = substr(preg_replace('/\D+/', '', $phone) ?? '', -10);
        if (strlen($last10) < 10) {
            return 0;
        }
        $sent = 0;
        try {
            $ids = array_map('intval', array_column(Database::fetchAll(
                "SELECT a.id FROM admins a LEFT JOIN admin_profiles p ON p.admin_id = a.id
                  WHERE a.is_active = 1
                    AND (RIGHT(REGEXP_REPLACE(COALESCE(a.phone, ''), '[^0-9]', ''), 10) = :t1
                      OR RIGHT(REGEXP_REPLACE(COALESCE(p.whatsapp, ''), '[^0-9]', ''), 10) = :t2
                      OR RIGHT(REGEXP_REPLACE(COALESCE(p.display_phone, ''), '[^0-9]', ''), 10) = :t3)
                  LIMIT 5",
                ['t1' => $last10, 't2' => $last10, 't3' => $last10]
            ), 'id'));
            // bk1: a counter's own number collects that counter's tickets, the office number every desk ticket (sellerPhone() below decides each one)
            $or = [];
            $args = [];
            if ($ids !== []) {
                $in = implode(',', $ids);
                $or[] = "b.sold_by_admin_id IN ($in) OR b.id IN (SELECT pm.booking_id FROM payments pm WHERE pm.verified_by IN ($in))";
            }
            foreach (self::desksOf($last10) as $i => $code) {
                $or[] = 'b.counter_code = :d' . $i;
                $args['d' . $i] = $code;
            }
            if ($phone === self::intl(Settings::officeWhatsApp())) {
                $or[] = "b.source IN ('counter','admin') OR COALESCE(b.counter_code, '') <> ''";
            }
            if ($or === []) {
                return 0;
            }
            $books = Database::fetchAll(
                "SELECT b.* FROM bookings b
                  WHERE b.created_at >= NOW() - INTERVAL " . self::SELLER_HI_HOURS . " HOUR
                    AND b.status IN ('confirmed','completed')
                    AND (" . implode(' OR ', $or) . ")
                    AND NOT EXISTS (SELECT 1 FROM wa_ticket_queue q WHERE q.booking_id = b.id AND q.phone = :me AND q.status IN ('sent','delivered','read'))
                  ORDER BY b.id DESC LIMIT 400",
                $args + ['me' => $phone]
            );
            foreach ($books as $b) {
                if ($sent >= self::SELLER_HI_MAX) {
                    break;
                }
                $bid = (int) $b['id'];
                if ($bid <= 0 || (string) ($b['pnr'] ?? '') === '' || self::sellerPhone($b) !== $phone || self::alreadyHas($bid, $phone)) {
                    continue;
                }
                $id = self::enqueue($bid, (string) $b['pnr'], $phone, 'seller');
                if ($id <= 0) {
                    continue;
                }
                Database::run("UPDATE wa_ticket_queue SET status = 'pending' WHERE id = :i AND status IN ('failed','expired')", ['i' => $id]);
                if (self::tryNow($id, true)) {
                    $sent++;
                }
            }
        } catch (Throwable $e) {
            Logger::warning('wa seller hi failed', ['e' => $e->getMessage()]);
        }
        return $sent;
    }

    /**
     * The booking-confirmed hook (from AiSensyAPI::onBookingConfirmed).
     * $customerVia/$customerWamid: what the template step already did for
     * the customer ('' = nothing went out).
     */
    public static function onConfirmed(array $b, string $customerPhone, string $customerVia, string $customerWamid): void
    {
        if (!self::ready()) {
            return;
        }
        try {
            $bid = (int) ($b['id'] ?? 0);
            $pnr = (string) ($b['pnr'] ?? '');
            $who = self::recipients($b);
            if ($customerPhone !== '' && self::roleOf($b, $customerPhone) === '') {
                array_unshift($who, [$customerPhone, 'customer']);
            }
            $customerGot = false;
            foreach ($who as [$phone, $role]) {
                if ($role === 'customer' && $customerVia !== '') {
                    self::recordSent($bid, $pnr, $phone, $role, $customerVia, $customerWamid);
                    $customerGot = true;
                    continue;
                }
                $id = self::enqueue($bid, $pnr, $phone, $role);
                // The seller copy waits until we know the customer has not got it
                // (the cron reads the real delivery status and sends it then).
                if ($role === 'seller') {
                    continue;
                }
                /* One attempt now for the customer and the second number. If their
                   window is open it arrives; if not, AiSensy accepts it and it
                   fails a minute later (free), the cron sees that and puts the
                   ticket back to wait for their "hi". So a window we never saw
                   (a customer who wrote before the webhook existed) still works. */
                $fresh = $id > 0 && (int) Database::scalar('SELECT attempts FROM wa_ticket_queue WHERE id = :i', ['i' => $id], 0) === 0;
                if ($fresh && self::tryNow($id, true) && $role === 'customer') {   // once per ticket per number
                    $customerGot = true;
                }
            }
        } catch (Throwable $e) {
            Logger::warning('wa queue onConfirmed failed', ['e' => $e->getMessage(), 'pnr' => (string) ($b['pnr'] ?? '')]);
        }
    }

    /**
     * AiSensy is NOT the ticket sender (no key / aisensy_mode = off): only the
     * Meta number carries tickets, and AiSensyAPI::onBookingConfirmed() - the
     * old maker of this queue's rows - returns at once (19 Nov 2026, WA-1).
     */
    public static function metaOnly(): bool
    {
        try {
            return !(AiSensyAPI::enabled() && AiSensyAPI::mode() !== 'off');
        } catch (Throwable $e) {
            return true;
        }
    }

    /** This booking's ticket already went to this number (a row sent / delivered / read). */
    public static function alreadyHas(int $bid, string $phone): bool
    {
        if (!self::ready() || $bid <= 0 || $phone === '') {
            return false;
        }
        try {
            return Database::fetch(
                "SELECT 1 FROM wa_ticket_queue WHERE booking_id = :b AND phone = :p AND status IN ('sent','delivered','read')",
                ['b' => $bid, 'p' => $phone]
            ) !== null;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * WA-1 (19 Nov 2026): the booking.approved hook, right after
     * Notify::bookingConfirmed(), while AiSensy is off.
     *
     * Live 18 Nov: a Nepal customer's ticket failed at 22:42 (window closed,
     * the template answered 132001), the customer wrote at 22:43 and got the
     * bot's reply - but no ticket, because only AiSensy's hook ever made the
     * rows this queue flushes on an inbound message. Now Notify's journal for
     * THIS confirmation ($journalFrom = its length before bookingConfirmed)
     * decides, per number on the booking (customer, second number):
     *   - reached (free reply / template / Cloud API): recorded as sent, so a
     *     later "hi" does not send it again;
     *   - not reached: a 'pending' row - the number's next message to the
     *     Meta number (whatsapp/webhook.php -> onInbound(…, 'meta')) delivers
     *     it free, India or Nepal, within the queue's KEEP_DAYS;
     *   - 'idempotent' (sent on an earlier confirmation): nothing.
     * No customer number at all: the seller copy goes now (sellerNow, still
     * under wa_seller_copy_on). Switch: wa_queue_meta_on (default 1).
     *
     * @return array{customer: string, alt: string} what happened per role ('' = nothing to do)
     */
    public static function afterNotify(array $booking, int $journalFrom = 0): array
    {
        $out = ['customer' => '', 'alt' => ''];
        try {
            if (!Settings::getBool('wa_queue_meta_on', true) || !self::ready() || !self::metaOnly()
                || !Settings::getBool('whatsapp_notify_customer', true) || !class_exists('Notify')) {
                return $out;
            }
            $bid = (int) ($booking['id'] ?? 0);
            if ($bid <= 0) {
                return $out;
            }
            $b = Database::fetch('SELECT * FROM bookings WHERE id = :b', ['b' => $bid]) ?? $booking;
            $pnr = (string) ($b['pnr'] ?? '');
            if ($pnr === '' || !in_array((string) ($b['status'] ?? 'confirmed'), ['confirmed', 'completed'], true)) {
                return $out;
            }
            $journal = array_slice(Notify::whatsappJournal(), max(0, $journalFrom));

            $cust = Notify::usablePhone($b['contact_phone'] ?? '') !== '' ? Notify::whatsappNumberFor($b) : '';
            $cust = $cust !== '' ? AiSensyAPI::normalizePhone($cust) : '';
            if ($cust === '') {
                $out['customer'] = self::sellerNow($b) ? 'seller_copy' : 'no_number';
                return $out;
            }
            $out['customer'] = self::settleFromJournal($b, $cust, 'customer', $journal);

            if (Settings::getBool('wa_ticket_alt_on', true)) {
                foreach (self::recipients($b) as [$phone, $role]) {
                    if ($role === 'alt') {
                        $out['alt'] = self::settleFromJournal($b, (string) $phone, 'alt', $journal);
                    }
                }
            }
        } catch (Throwable $e) {
            Logger::warning('wa queue afterNotify failed', ['e' => $e->getMessage(), 'pnr' => (string) ($booking['pnr'] ?? '')]);
        }
        return $out;
    }

    /**
     * One number's outcome in Notify's journal -> its queue row.
     * @param list<array<string,mixed>> $journal
     */
    private static function settleFromJournal(array $b, string $phone, string $role, array $journal): string
    {
        $bid = (int) $b['id'];
        $pnr = (string) $b['pnr'];
        $hit = null;
        foreach ($journal as $j) {
            $to = preg_replace('/\D+/', '', (string) ($j['to'] ?? '')) ?? '';
            if ($to !== '' && $to === $phone) {
                $hit = $j;        // the last entry for this number wins
            }
        }
        if ($hit !== null && (string) ($hit['reason'] ?? '') === 'idempotent') {
            return 'already_sent';
        }
        if ($hit !== null && !empty($hit['ok'])) {
            $reason = (string) ($hit['reason'] ?? '');
            $driver = (string) ($hit['driver'] ?? 'sent');
            /* Every Cloud API send is a Meta send: its real fate comes later
               through whatsapp/webhook.php, which reaches onMetaFailed() only
               for a 'meta…' via (and checkStatuses() must not ask AiSensy
               about a Meta wamid). A free picture to a closed window is
               ACCEPTED (200 + wamid) and failed a minute later with 131047. */
            $via = $reason === 'meta_free' ? 'meta free'
                : ($reason === 'meta_template' ? 'meta template'
                : ($driver === 'cloud_api' ? self::VIA_NOTIFY : mb_substr($driver, 0, 20)));
            if (!self::alreadyHas($bid, $phone)) {
                self::recordSent($bid, $pnr, $phone, $role, $via, (string) ($hit['ref'] ?? ''));
            }
            return 'sent';
        }
        if (self::alreadyHas($bid, $phone)) {
            return 'already_sent';
        }
        $id = self::enqueue($bid, $pnr, $phone, $role);
        if ($id <= 0) {
            return 'queue_failed';
        }
        $why = $hit === null ? 'not attempted' : ('not reached (' . (string) ($hit['reason'] ?? '') . ')');
        Database::run(
            "UPDATE wa_ticket_queue SET status = 'pending', last_error = :e WHERE id = :i AND status IN ('pending','failed','expired')",
            ['e' => mb_substr('Meta: ' . $why . ' - waits for this number\'s next message', 0, 250), 'i' => $id]
        );
        return 'queued';
    }

    /**
     * The customer cannot be reached at all (no number / a number WhatsApp
     * cannot be): the seller's copy goes out now instead of waiting for a
     * customer failure that will never be reported. Once per ticket.
     */
    public static function sellerNow(array $b): bool
    {
        if (!self::ready() || !Settings::getBool('wa_seller_copy_on', true)) {
            return false;
        }
        try {
            $seller = self::sellerPhone($b);
            if ($seller === '') {
                return false;
            }
            $id = self::enqueue((int) ($b['id'] ?? 0), (string) ($b['pnr'] ?? ''), $seller, 'seller');
            if ($id <= 0 || (int) Database::scalar('SELECT attempts FROM wa_ticket_queue WHERE id = :i', ['i' => $id], 0) !== 0) {
                return false;
            }
            if (self::clerkPhone($b) === '') {   // bk1: the counter / office number: only inside its free window, else it waits for that number's next message
                require_once INCLUDE_PATH . '/waroute.php';
                if (!WaRoute::metaWindowOpen($seller)) {
                    return false;
                }
            }
            return self::tryNow($id, true);
        } catch (Throwable $e) {
            Logger::warning('wa queue sellerNow failed', ['e' => $e->getMessage(), 'pnr' => (string) ($b['pnr'] ?? '')]);
            return false;
        }
    }

    /**
     * Cron: ask AiSensy what happened to recent sends, expire old waits,
     * and queue the seller copy for a customer whose ticket failed.
     *
     * @return array<string,int>
     */
    public static function checkStatuses(int $limit = 30): array
    {
        $out = ['checked' => 0, 'delivered' => 0, 'failed' => 0, 'rewait' => 0, 'seller' => 0, 'expired' => 0];
        if (!self::ready()) {
            return $out;
        }
        try {
            $out['expired'] = (int) Database::run(
                "UPDATE wa_ticket_queue q JOIN booking_legs l ON l.booking_id = q.booking_id AND l.leg_type = 'outbound'
                    SET q.status = 'expired', q.last_error = 'travel date passed / waited too long'
                  WHERE q.status IN ('pending','failed')
                    AND (q.created_at < NOW() - INTERVAL " . self::KEEP_DAYS . " DAY OR l.travel_date < CURDATE() - INTERVAL 1 DAY)"
            );
            $rows = Database::fetchAll(
                "SELECT * FROM wa_ticket_queue
                  WHERE status = 'sent' AND wamid IS NOT NULL
                    AND sent_at < NOW() - INTERVAL 1 MINUTE AND sent_at > NOW() - INTERVAL 3 DAY
                    AND (checked_at IS NULL OR checked_at < NOW() - INTERVAL 10 MINUTE)
                  ORDER BY sent_at ASC LIMIT " . max(1, $limit)
            );
            foreach ($rows as $q) {
                // A Meta send reports its status through whatsapp/webhook.php, not AiSensy.
                if (str_starts_with((string) ($q['via'] ?? ''), 'meta')) {
                    Database::run('UPDATE wa_ticket_queue SET checked_at = NOW() WHERE id = :i', ['i' => (int) $q['id']]);
                    continue;
                }
                $st = AiSensyAPI::messageStatus((string) $q['wamid'], (string) $q['phone']);
                $out['checked']++;
                $s = strtoupper((string) ($st['status'] ?? ''));
                if ($s === 'DELIVERED' || $s === 'READ') {
                    Database::run("UPDATE wa_ticket_queue SET status = :s, checked_at = NOW() WHERE id = :i",
                        ['s' => strtolower($s) === 'read' ? 'read' : 'delivered', 'i' => (int) $q['id']]);
                    $out['delivered']++;
                    continue;
                }
                if ($s !== 'FAILED') {
                    Database::run('UPDATE wa_ticket_queue SET checked_at = NOW() WHERE id = :i', ['i' => (int) $q['id']]);
                    continue;
                }
                $err = mb_substr((string) ($st['error'] ?? 'failed'), 0, 250);
                // No open window (131047): wait for this number's "hi" instead.
                $rewait = str_contains($err, '131047') || str_contains($err, '131051') || stripos($err, 're-engage') !== false;
                Database::run("UPDATE wa_ticket_queue SET status = :s, last_error = :e, checked_at = NOW() WHERE id = :i",
                    ['s' => $rewait ? 'pending' : 'failed', 'e' => $err, 'i' => (int) $q['id']]);
                $out[$rewait ? 'rewait' : 'failed']++;

                if (in_array((string) $q['role'], ['customer', 'alt'], true) && Settings::getBool('wa_seller_copy_on', true)) {
                    $b = Database::fetch('SELECT * FROM bookings WHERE id = :b', ['b' => (int) $q['booking_id']]);
                    $seller = $b !== null ? self::sellerPhone($b) : '';
                    if ($seller !== '' && $seller !== (string) $q['phone']) {
                        $id = self::enqueue((int) $q['booking_id'], (string) $q['pnr'], $seller, 'seller');
                        // One attempt for the copy too; if the clerk's window is shut it waits for their "hi".
                        $first = (int) Database::scalar('SELECT attempts FROM wa_ticket_queue WHERE id = :i', ['i' => $id], 0) === 0;
                        if (self::tryNow($id, $first && self::clerkPhone($b) !== '')) {
                            $out['seller']++;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            Logger::warning('wa queue status check failed', ['e' => $e->getMessage()]);
        }
        /* 30 Oct 2026: this cron (every 5 min) also works the Cloud API outbox
           (includes/wasend.php) - one message at a time, wa_cloud_gap_sec
           apart - until a dedicated every-minute cron calls WaSend::drain(). */
        if (PHP_SAPI === 'cli' && Settings::getBool('wa_outbox_in_queue_cron', true)) {
            try {
                require_once INCLUDE_PATH . '/wasend.php';
                if (WaSend::cloudConfigured() && WaSend::fallbackOn()) {
                    $d = WaSend::drain(12, 50);
                    $out['outbox_sent'] = $d['sent'];
                    $out['outbox_failed'] = $d['failed'];
                }
            } catch (Throwable $e) {
                Logger::warning('wa outbox drain failed', ['e' => $e->getMessage()]);
            }
        }
        /* 14 Nov 2026: remind the office numbers before their free 24 h
           window closes, so reports keep arriving (includes/wakeepalive.php). */
        if (PHP_SAPI === 'cli') {
            try {
                require_once INCLUDE_PATH . '/wakeepalive.php';
                $k = WaKeepAlive::run();
                $out['keepalive_sent'] = $k['sent'];
            } catch (Throwable $e) {
                Logger::warning('wa keep-alive failed', ['e' => $e->getMessage()]);
            }
        }
        return $out;
    }

    /** AiSensy cannot send and the official Cloud API can: tickets go by WaSend (30 Oct 2026). */
    public static function cloudInstead(): bool
    {
        try {
            if (AiSensyAPI::enabled() && AiSensyAPI::mode() !== 'off') {
                return false;
            }
            require_once INCLUDE_PATH . '/wasend.php';
            return WaSend::fallbackOn() && WaSend::cloudConfigured();
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * This queue row's ticket through the Cloud API outbox. The outbox owns
     * the window / template choice, the pacing and the "never twice" rule
     * (one outbox row per ticket and number), so the "hi" queue and
     * Notify's own fallback can never send the same ticket twice.
     */
    private static function deliverCloud(array $q, array $b, bool $noFree = false): bool
    {
        $role = (string) $q['role'];
        // Sent once already (a PNR typed again, a send Meta failed later): a deliberate resend, else the first ticket.
        $resend = (string) ($q['wamid'] ?? '') !== '';
        $desk = $role === 'seller' && self::clerkPhone($b) === '';   // bk1: the counter / office number: free only
        $c = WaSend::ticket((string) $b['id'], [
            'to' => (string) $q['phone'], 'role' => $role === 'seller' ? 'seller' : 'customer', 'free_only' => $desk, 'again' => $resend,
            'purpose' => $desk ? 'desk_copy' : ($resend ? 'ticket_resend' : ($role === 'seller' ? 'seller_copy' : 'ticket')),
            'source' => 'hi_queue', 'no_free' => $noFree,
        ]);
        $ok = $c['state'] === 'sent';
        // On success WaSend::afterSent() already wrote via / wamid on this row (recordSent).
        if (!$ok) {
            Database::run(
                "UPDATE wa_ticket_queue SET status = :s, attempts = attempts + 1, last_error = :e, checked_at = NULL WHERE id = :i AND status NOT IN ('sent','delivered','read')",
                ['s' => in_array($c['state'], ['queued', 'waiting'], true) ? 'pending' : 'failed',
                 'e' => mb_substr('Cloud API outbox #' . $c['id'] . ': ' . $c['state'] . ($c['error'] !== '' ? ' - ' . $c['error'] : ''), 0, 250),
                 'i' => (int) $q['id']]
            );
        }
        return $ok;
    }

    /* -----------------------------------------------------------------
     *  Sending
     * ----------------------------------------------------------------- */

    /** Send the ticket picture (caption = the facts), text + link as the fallback. */
    private static function deliver(array $q, array $b): bool
    {
        // 30 Oct 2026: no AiSensy key - the official Cloud API outbox carries it (free in the window, else the template).
        if (self::cloudInstead()) {
            return self::deliverCloud($q, $b);
        }
        $pnr  = (string) $b['pnr'];
        $role = (string) $q['role'];
        if (!class_exists('Ticket')) {
            foreach (['qr', 'pdf', 'ticket'] as $f) {
                require_once INCLUDE_PATH . '/' . $f . '.php';
            }
        }
        $img = Ticket::imageUrl($pnr);
        $f   = AiSensyAPI::facts((int) $b['id']);
        $co  = Settings::companyFor((string) ($b['counter_code'] ?? ''), (string) ($b['entity'] ?? ''));

        $facts = 'PNR: ' . $pnr . "\n"
            . ($f['from'] !== '' ? $f['from'] . ' → ' . $f['to'] . "\n" : '')
            . ($f['date'] !== '' ? 'मिति / Date: ' . $f['date'] . "\n" : '')
            . ($f['seats'] !== '' ? 'सिट / Seat: ' . $f['seats'] . "\n" : '');
        if ($role === 'seller') {
            $phone = (string) ($b['contact_phone'] ?? '');
            $caption = "🧾 टिकट कपी · Ticket copy (you sold it)\n"
                . 'यात्रु / Passenger: ' . ($f['name'] !== '' ? $f['name'] : '-') . ($phone !== '' && $phone !== '0000000000' ? ' · ' . $phone : '') . "\n"
                . $facts
                . "यात्रुलाई फर्वार्ड गर्नुहोस् · Please forward to the passenger.\n"
                . 'यात्रुले +' . self::hiNumber() . ' मा "hi" पठाए टिकट आफैं पुग्छ।';
        } else {
            $caption = '✅ ' . (string) $co['name'] . " — तपाईंको टिकट · Your ticket\n"
                . 'नमस्ते ' . ($f['name'] !== '' ? $f['name'] : '') . "\n"
                . $facts
                . 'सहयोग / Help: ' . (string) $co['phone'];
        }

        /* 5 Oct 2026: the seller's copy on the approved template first. The
           free-form picture only lands inside a 24 h window, which a clerk or
           agent almost never has open - 14 copies waited, 1 was read. Off with
           setting wa_seller_template_on = 0. */
        $r = ['success' => false, 'message_id' => '', 'error' => ''];
        $via = '';
        /* 9 Oct 2026 (includes/waroute.php): the Meta number first, free, when
           this number wrote to it in the last 24 h — the PNG with the facts
           as its caption. WaRoute logs that row itself. */
        try {
            require_once INCLUDE_PATH . '/waroute.php';
            $free = WaRoute::freeFirst((string) $q['phone'], $caption, $img, $role === 'seller' ? 'seller_copy' : 'ticket', ['bookingId' => (int) $b['id']]);
            if ($free !== null && $free['success']) {
                $r   = $free;
                $via = 'meta free';
            }
        } catch (Throwable $e) {
            Logger::warning('wa queue meta-first failed: ' . $e->getMessage(), ['row' => (int) $q['id']]);
        }
        /* aisensy_scope = ticket_only: a seller copy never spends a template
           (AiSensyAPI::post refuses it); the free-form picture below still
           lands inside the clerk's window. */
        if (!$r['success'] && $role === 'seller' && self::clerkPhone($b) !== '' && Settings::getBool('wa_seller_template_on', true)) {
            $r = AiSensyAPI::ticketTemplate((string) $q['phone'], (int) $b['id'], $pnr,
                ($f['name'] !== '' ? $f['name'] : 'Passenger') . ' (agent copy - please forward)', false);
            $via = $r['how'];
        }
        $isCustomer = in_array($role, ['customer', 'alt'], true);
        if (!$r['success']) {
            $r = $isCustomer
                ? AiSensyAPI::asTicket(static fn(): array => AiSensyAPI::sendImage((string) $q['phone'], $img, $caption))
                : AiSensyAPI::sendImage((string) $q['phone'], $img, $caption);
            $via = 'image';
        }
        if (!$r['success']) {
            $r = $isCustomer
                ? AiSensyAPI::asTicket(static fn(): array => AiSensyAPI::sendText((string) $q['phone'], $caption . "\nटिकट / Ticket: " . $img))
                : AiSensyAPI::sendText((string) $q['phone'], $caption . "\nटिकट / Ticket: " . $img);
            $via = 'text';
        }
        Database::run(
            "UPDATE wa_ticket_queue SET status = :s, via = :v, wamid = :w, attempts = attempts + 1,
                    last_error = :e, sent_at = IF(:ok = 1, NOW(), sent_at), checked_at = NULL WHERE id = :i",
            ['s' => $r['success'] ? 'sent' : 'failed', 'v' => self::via($via), 'w' => $r['message_id'] !== '' ? $r['message_id'] : null,
             'e' => $r['success'] ? null : mb_substr((string) $r['error'], 0, 250), 'ok' => $r['success'] ? 1 : 0, 'i' => (int) $q['id']]
        );
        /* 10 Oct 2026: a free ticket in the passenger's open window is followed
           by the change buttons (name / date / agent / cancel, includes/waedit.php). */
        if ($r['success'] && $via === 'meta free' && $isCustomer) {
            try {
                require_once INCLUDE_PATH . '/waedit.php';
                WaEdit::afterTicket((int) $b['id'], (string) $q['phone']);
            } catch (Throwable $e) {
                Logger::warning('ticket buttons hook failed: ' . $e->getMessage(), ['pnr' => $pnr]);
            }
        }
        if (class_exists('Notify') && $via !== 'meta free') {
            Notify::logOutbound((string) $q['phone'], 'AiSensy ticket ' . $pnr . ' (' . $role . ', ' . $via . ')', $r['success'] ? 'sent' : 'failed', [
                'provider'  => 'aisensy',
                'bookingId' => (int) $b['id'],
                'sid'       => $r['message_id'],
                'purpose'   => $role === 'seller' ? 'seller_copy' : 'aisensy_ticket',
                'error'     => $r['success'] ? null : mb_substr((string) $r['error'], 0, 250),
            ]);
        }
        return (bool) $r['success'];
    }

    /**
     * The Meta number ACCEPTED a ticket and failed it later (whatsapp/
     * webhook.php, 9 Oct 2026): the window had closed after all, or the
     * number is unreachable there. The approved AiSensy template reaches a
     * cold number, so it goes out now — once per failure, never looping
     * back to Meta. Returns true when the template was accepted.
     */
    public static function onMetaFailed(string $wamid, int $code): bool
    {
        if (!self::ready() || $wamid === '') {
            return false;
        }
        try {
            $q = Database::fetch("SELECT * FROM wa_ticket_queue WHERE wamid = :w AND status = 'sent' ORDER BY id DESC LIMIT 1", ['w' => $wamid]);
            if ($q === null || !str_starts_with((string) ($q['via'] ?? ''), 'meta')) {
                return false;
            }
            $b = Database::fetch('SELECT * FROM bookings WHERE id = :b', ['b' => (int) $q['booking_id']]);
            if ($b === null || !in_array((string) $b['status'], ['confirmed', 'completed'], true)) {
                Database::run("UPDATE wa_ticket_queue SET status = 'expired', last_error = 'booking not confirmed' WHERE id = :i", ['i' => (int) $q['id']]);
                return false;
            }
            $windowShut = in_array($code, self::WINDOW_CODES, true);
            /* WA-1 (19 Nov 2026): Notify's own confirmation send (VIA_NOTIFY,
               recorded by afterNotify) already took its one template turn
               before the free picture went (WaRoute::metaTemplate). A closed
               window (131047) now puts the ticket back to wait: the number's
               next message to the Meta number delivers it free, India or
               Nepal - never a second template call for the same ticket.
               (The outbox's own free sends are 'meta cloud' and keep their
               WaSend::metaFailed template turn below.) */
            if ($windowShut && (string) ($q['via'] ?? '') === self::VIA_NOTIFY) {
                Database::run(
                    "UPDATE wa_ticket_queue SET status = 'pending', checked_at = NULL, last_error = :e WHERE id = :i",
                    ['e' => mb_substr('Meta failed it later (code ' . $code . ', window closed) - waits for this number\'s next message', 0, 250),
                     'i' => (int) $q['id']]
                );
                return false;
            }
            if ((string) $q['role'] === 'seller' && self::clerkPhone($b) === '') {   // bk1: the counter's copy is never sent again on a paid template
                Database::run('UPDATE wa_ticket_queue SET status = :s, checked_at = NULL, last_error = :e WHERE id = :i',
                    ['s' => $windowShut ? 'pending' : 'failed', 'e' => 'Meta failed it later (code ' . $code . ')', 'i' => (int) $q['id']]);
                if (Database::fetch("SHOW TABLES LIKE 'wa_outbox'") !== null) {   // its outbox row is over too
                    Database::run("UPDATE wa_outbox SET state = 'failed' WHERE wamid = :w AND state IN ('sent','delivered')", ['w' => $wamid]);
                }
                return false;
            }
            if (!class_exists('AiSensyAPI') && is_file(ROOT_PATH . '/whatsapp/aisensy.php')) {
                require_once ROOT_PATH . '/whatsapp/aisensy.php';
            }
            /* 30 Oct 2026: no AiSensy - the approved ticket template on the
               official Cloud API number instead (the window evidently closed,
               so never the free route again). Marked failed first so the
               outbox's "already sent" check does not see this dead send. */
            if (self::cloudInstead()) {
                Database::run("UPDATE wa_ticket_queue SET status = 'failed', last_error = :e WHERE id = :i",
                    ['e' => 'Meta failed it later (code ' . $code . ')', 'i' => (int) $q['id']]);
                $q['status'] = 'failed';
                // The outbox's own send: it decides (template once, never a loop).
                $own = WaSend::metaFailed($wamid, $code);
                if ($own !== null) {
                    return $own === 'sent';
                }
                $ok = self::deliverCloud($q, $b, true);
                if (!$ok && $windowShut) {
                    // The template did not go either: the number's next message delivers it free.
                    Database::run("UPDATE wa_ticket_queue SET status = 'pending' WHERE id = :i AND status = 'failed'", ['i' => (int) $q['id']]);
                }
                return $ok;
            }
            $f    = AiSensyAPI::facts((int) $b['id']);
            $role = (string) $q['role'];
            $r    = AiSensyAPI::ticketTemplate((string) $q['phone'], (int) $b['id'], (string) $b['pnr'],
                $role === 'seller' ? ($f['name'] !== '' ? $f['name'] : 'Passenger') . ' (agent copy - please forward)' : '', false);
            Database::run(
                "UPDATE wa_ticket_queue SET status = :s, via = :v, wamid = :w, attempts = attempts + 1,
                        last_error = :e, sent_at = IF(:ok = 1, NOW(), sent_at), checked_at = NULL WHERE id = :i",
                ['s' => $r['success'] ? 'sent' : ($windowShut ? 'pending' : 'failed'), 'v' => mb_substr('ais after ' . $code, 0, 20),   // via is VARCHAR(20)
                 'w' => $r['message_id'] !== '' ? $r['message_id'] : null,
                 'e' => $r['success'] ? null : mb_substr((string) $r['error'], 0, 250), 'ok' => $r['success'] ? 1 : 0, 'i' => (int) $q['id']]
            );
            if (class_exists('Notify')) {
                Notify::logOutbound((string) $q['phone'], 'AiSensy ticket ' . (string) $b['pnr'] . ' (' . $role . ', after Meta ' . $code . ')', $r['success'] ? 'sent' : 'failed', [
                    'provider'  => 'aisensy',
                    'bookingId' => (int) $b['id'],
                    'sid'       => $r['message_id'],
                    'purpose'   => $role === 'seller' ? 'seller_copy' : 'aisensy_ticket',
                    'error'     => $r['success'] ? null : mb_substr((string) $r['error'], 0, 250),
                ]);
            }
            return (bool) $r['success'];
        } catch (Throwable $e) {
            Logger::warning('wa queue meta-failed recovery failed', ['e' => $e->getMessage(), 'wamid' => $wamid]);
            return false;
        }
    }
}
