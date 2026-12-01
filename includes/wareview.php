<?php
/**
 * =====================================================================
 *  includes/wareview.php — WaReview: "how was your trip?" after arrival
 *  (waai1, 1 Dec 2026).
 *
 *  Owner (1 Dec): "thank-you ra review pani WhatsApp mai aafai jaos".
 *
 *  tick() (cron/reminders.php) — for every booking whose bus ARRIVED
 *  (trip_events 'arrived') between wa_review_delay_h (3) and 48 hours ago:
 *    - only between 09:00 and 20:59 (nothing is claimed at night; the 48 h
 *      look-back picks it up in the morning);
 *    - one ask per booking (wa_trip_reviews.booking_id UNIQUE = the claim),
 *      and one per number per 20 days (a family with 3 tickets hears once);
 *    - never a number that said STOP (mk_optout or wa_marketing_consents
 *      opted_out — CustomerDirectory::optedOut), never a placeholder, never
 *      a staff / agent / office number;
 *    - FREE first: inside the person's 24 h window it is a message with
 *      three buttons  ⭐ राम्रो · 🙂 ठीकै · 😞 नराम्रो  whose ids carry the
 *      REVIEW row id ("shg:rv 5 r123"), never the PNR (a PNR in the tapped
 *      text would make the ticket queue resend the ticket);
 *    - window closed: the approved UTILITY template named in
 *      aisensy_tpl_review (AiSensy, ~₹0.13 in India) when the owner set
 *      one; otherwise the ask is skipped (status 'skipped', never paid
 *      without a template the owner chose).
 *
 *  handle() — ONLY an unmistakable answer is taken as a rating:
 *    - our button ("rv N r<id>", kind interactive) for that same number, or
 *    - a template quick-reply (kind 'button') whose text is a rating title.
 *  A typed "2", "good", "acha" is NEVER a rating: within 72 h of an ask the
 *  same person is often choosing a seat count or a pickup in a new booking.
 *    4–5  thanks + the Google review link (google_review_url) when set
 *    3    thanks + "what could be better?"
 *    1–2  sorry + a HelpDesk ticket for the office, the office calls back.
 *  The one line after a 1–3 rating (30 min) is kept as the comment only when
 *  it reads like a comment (two words or more, no question, no code, no
 *  command word such as STOP / cancel / ho / a PNR); anything else carries
 *  on to the normal flow untouched. Never a refund promise.
 *
 *  Switch: wa_review_on (default 0).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class WaReview
{
    /** Tests: fn(string $intl, string $text, ?array $ui, string $purpose, ?int $bookingId): bool */
    public static ?Closure $send = null;
    /** Tests: fn(string $intl): bool */
    public static ?Closure $windowOpen = null;
    /** Tests: fn(string $intl, string $template, array $params): bool */
    public static ?Closure $template = null;
    /** Tests: fn(string $raw): string role ('customer' | 'staff' | 'admin') */
    public static ?Closure $roleOf = null;
    /** Tests: fn(): int the local hour 0-23 */
    public static ?Closure $hour = null;

    public const DAY_FROM = 9;
    public const DAY_TO   = 21;   // exclusive

    /* A word ANYWHERE in the line that means it is a command or a question for someone else, never a review
       comment (Nepali and Hindi put the verb last: "mero ticket cancel garnu paryo", "bus kati baje aaucha"). */
    private const COMMAND_WORDS = ['stop', 'band', 'बन्द', 'unsubscribe', 'cancel', 'cancle', 'radd', 'रद्द', 'क्यान्सल', 'refund', 'रिफन्ड',
        'ho', 'haa', 'han', 'yes', 'no', 'hoina', 'naya', 'new', 'book', 'booking', 'ticket', 'tickets', 'टिकट', 'seat', 'सिट', 'menu',
        'hi', 'hello', 'start', 'offers', 'login', 'otp', 'code', 'resend', 'status', 'track', 'pay', 'payment', 'paisa', 'upi',
        'badal', 'change', 'miti', 'date', 'naam', 'name', 'agent'];
    private const QUESTION_WORDS = ['kati', 'kahile', 'kaha', 'kahaa', 'kun', 'kina', 'ke', 'kasari', 'kya', 'kab', 'kahan', 'kaise', 'kitna',
        'kitne', 'kaun', 'what', 'when', 'where', 'which', 'why', 'how', 'कति', 'कहिले', 'कहाँ', 'कुन', 'किन', 'के', 'कसरी', 'क्या', 'कब', 'कहां', 'कैसे'];
    /* The exact titles of OUR review buttons and of the review template's quick-replies, after dropping emoji and dots. */
    private const BUTTON_TITLES = [
        'राम्रो good' => 5, 'ramro good' => 5, 'राम्रो' => 5,
        'ठीकै ok' => 3, 'thikai ok' => 3, 'ठीकै' => 3,
        'नराम्रो bad' => 1, 'naramro bad' => 1, 'नराम्रो' => 1,
    ];
    private const RV_RE = '/^rv\s+([1-5])\s+r(\d{1,10})$/i';

    public static function on(): bool
    {
        return Settings::getBool('wa_review_on', false);
    }

    /**
     * Send the asks that are due. Returns counts.
     *
     * @return array{asked:int,template:int,skipped:int}
     */
    public static function tick(int $limit = 40): array
    {
        $out = ['asked' => 0, 'template' => 0, 'skipped' => 0];
        if (!self::on()) {
            return $out;
        }
        $h = self::$hour !== null ? (int) (self::$hour)() : (int) date('G');
        if ($h < self::DAY_FROM || $h >= self::DAY_TO) {
            return $out;                         // nothing claimed at night
        }
        self::ensure();
        $delay = max(1, min(24, Settings::getInt('wa_review_delay_h', 3)));
        try {
            $rows = Database::fetchAll(
                "SELECT b.id, b.pnr, b.contact_phone, b.contact_country_code, b.status, b.source
                   FROM bookings b
                  WHERE b.id IN (
                        SELECT te.booking_id FROM trip_events te
                         WHERE te.event = 'arrived'
                           AND te.created_at <= NOW() - INTERVAL " . $delay . " HOUR
                           AND te.created_at >= NOW() - INTERVAL 48 HOUR)
                    AND b.status IN ('confirmed','completed')
                    AND NOT EXISTS (SELECT 1 FROM wa_trip_reviews r WHERE r.booking_id = b.id)
                  ORDER BY b.id ASC
                  LIMIT " . max(1, $limit)
            );
        } catch (Throwable $e) {
            Logger::warning('review tick failed: ' . $e->getMessage(), [], 'whatsapp');
            return $out;
        }
        if ($rows === []) {
            return $out;
        }
        require_once INCLUDE_PATH . '/waagentroute.php';
        $optedOut = [];
        try {
            require_once INCLUDE_PATH . '/customerdirectory.php';
            $optedOut = CustomerDirectory::optedOut();
        } catch (Throwable $e) {
            // mk_optout alone is checked again below
        }
        foreach ($rows as $b) {
            $intl = WaAgentRoute::customerIntl($b);
            // the claim: a second cron never asks twice
            $claimed = Database::run(
                "INSERT IGNORE INTO wa_trip_reviews (booking_id, pnr, phone, status, asked_at) VALUES (:b, :p, :ph, 'claim', NOW())",
                ['b' => (int) $b['id'], 'p' => (string) $b['pnr'], 'ph' => $intl]
            );
            if ($claimed < 1) {
                continue;
            }
            $rid = (int) Database::scalar('SELECT id FROM wa_trip_reviews WHERE booking_id = :b', ['b' => (int) $b['id']], 0);
            $why = self::skipReason($intl, (int) $b['id'], $optedOut);
            if ($why !== '') {
                self::setStatus((int) $b['id'], 'skipped', $why);
                $out['skipped']++;
                continue;
            }
            $pnr = (string) $b['pnr'];
            if (self::windowOpen($intl)) {
                $ok = self::sendFree($intl, self::askText($pnr), self::askUi($rid), (int) $b['id']);
                self::setStatus((int) $b['id'], $ok ? 'asked' : 'skipped', $ok ? 'free' : 'send failed');
                $ok ? $out['asked']++ : $out['skipped']++;
                continue;
            }
            $tpl = strtolower(trim(Settings::getString('aisensy_tpl_review', '')));
            if ($tpl === '') {
                self::setStatus((int) $b['id'], 'skipped', 'window closed, no template');
                $out['skipped']++;
                continue;
            }
            require_once INCLUDE_PATH . '/waroute.php';
            if (WaRoute::nepalRefusal($intl, $tpl, 'review') !== '') {
                self::setStatus((int) $b['id'], 'skipped', 'Nepal number: free window only');
                $out['skipped']++;
                continue;
            }
            $name = self::firstName((int) $b['id']);
            $ok = self::sendTemplate($intl, $tpl, [$name !== '' ? $name : 'यात्री', $pnr]);
            self::setStatus((int) $b['id'], $ok ? 'asked' : 'skipped', $ok ? 'template' : 'template failed');
            $ok ? $out['template']++ : $out['skipped']++;
        }
        return $out;
    }

    /**
     * The customer's answer.
     *
     * @return array{text:string}|null null = not a review answer (the message carries on as before)
     */
    public static function handle(string $fromRaw, string $body, string $kind = 'text'): ?array
    {
        $body = trim($body);
        if (!self::on()) {
            // an old review button tapped after the owner switched reviews off: a thank-you, never gibberish for the bot
            return preg_match(self::RV_RE, $body) === 1 ? ['text' => "🙏 धन्यवाद! · Thank you!"] : null;
        }
        require_once INCLUDE_PATH . '/waagentroute.php';
        $intl = WaAgentRoute::intl($fromRaw);
        if ($body === '' || $intl === '' || mb_strlen($body) > 400) {
            return null;
        }
        self::ensure();
        $stars = null;
        $open  = null;
        try {
            if (preg_match(self::RV_RE, $body, $m) === 1) {
                // our own button: that review row, that number
                $stars = (int) $m[1];
                $open = Database::fetch(
                    "SELECT * FROM wa_trip_reviews WHERE id = :i AND phone = :p AND asked_at >= NOW() - INTERVAL 7 DAY",
                    ['i' => (int) $m[2], 'p' => $intl]
                );
                if ($open === null) {
                    // a stale or foreign button: thank, never pass "rv 5 r12" on to the bot
                    return ['text' => "🙏 धन्यवाद! · Thank you!"];
                }
                if ((string) $open['status'] === 'rated') {
                    return ['text' => "🙏 धन्यवाद, तपाईंको रेटिङ पहिले नै आइसक्यो। · Thanks, we already have your rating."];
                }
            } elseif ($kind === 'button' && ($s = self::starsFromButton($body)) !== null) {
                // a quick-reply on the approved review template
                $stars = $s;
                $open = Database::fetch(
                    "SELECT * FROM wa_trip_reviews WHERE phone = :p AND status = 'asked' AND asked_at >= NOW() - INTERVAL 7 DAY
                      ORDER BY id DESC LIMIT 1",
                    ['p' => $intl]
                );
                if ($open === null) {
                    return null;
                }
            } else {
                return self::maybeComment($intl, $body, $kind);
            }
        } catch (Throwable $e) {
            return null;
        }
        if ((string) $open['status'] !== 'asked' || self::role($fromRaw) !== 'customer') {
            return null;
        }
        $won = Database::run(
            "UPDATE wa_trip_reviews SET stars = :s, status = 'rated', rated_at = NOW() WHERE id = :i AND status = 'asked'",
            ['s' => $stars, 'i' => (int) $open['id']]
        );
        if ($won < 1) {      // two taps at once: the first one counts, the second never opens a second complaint
            return ['text' => "🙏 धन्यवाद, तपाईंको रेटिङ पहिले नै आइसक्यो। · Thanks, we already have your rating."];
        }
        if ($stars >= 4) {
            $url = trim(Settings::getString('google_review_url', ''));
            return ['text' => "🙏 धेरै धन्यवाद! तपाईंको यात्रा राम्रो भयो, खुसी लाग्यो।\n"
                . ($url !== '' ? "२ सेकेन्ड दिनुहुन्छ भने Google मा ⭐ दिनुहोस्: " . $url . "\n" : '')
                . "Thank you for travelling with " . Settings::getString('company_name', APP_NAME) . "!"];
        }
        if ($stars === 3) {
            return ['text' => "🙏 धन्यवाद। अझ राम्रो के गर्न सक्थ्यौं? एक लाइनमा लेखिदिनुहोस्।\nThank you — what could we do better?"];
        }
        $ref = self::openTicket($fromRaw, (string) $open['pnr'], $stars, (int) $open['id']);
        return ['text' => "😔 माफ गर्नुहोस्, यात्रा राम्रो भएन। कार्यालयले तपाईंलाई छिट्टै फोन गर्छ"
            . ($ref !== '' ? " (उजुरी नं. " . $ref . ")" : '') . "।\nके भयो, एक लाइनमा लेखिदिनुहोस्।\n"
            . "Sorry about your trip — the office will call you."];
    }

    /**
     * The text of a tapped TEMPLATE quick-reply → stars (null = not one of OUR review titles). Exact titles only:
     * a bare "OK" / "Good" on some other template, or "Not good", is never a rating.
     */
    public static function starsFromButton(string $body): ?int
    {
        $t = mb_strtolower(trim($body));
        $t = trim(preg_replace('/[^\p{L}\p{M}\s]+/u', ' ', $t) ?? $t);   // drop emoji, stars, dots
        $t = preg_replace('/\s+/u', ' ', $t) ?? $t;
        return self::BUTTON_TITLES[$t] ?? null;
    }

    /** Is this line a plain comment (and not a command, a code, a PNR or a question)? */
    public static function looksLikeComment(string $body): bool
    {
        $t = trim($body);
        if (mb_strlen($t) < 6 || mb_strlen($t) > 400 || preg_match('/[?？]/u', $t) === 1) {
            return false;
        }
        if (preg_match('/\d/u', $t) === 1) {        // seat counts, dates, codes, PNRs, amounts: a booking line, not a comment
            return false;
        }
        $words = preg_split('/\s+/u', mb_strtolower($t)) ?: [];
        if (count($words) < 2) {
            return false;
        }
        foreach ($words as $w) {
            $w = preg_replace('/^[\p{P}\p{S}]+|[\p{P}\p{S}]+$/u', '', (string) $w) ?? (string) $w;   // multibyte-safe (never trim() a Devanagari danda)
            if (in_array($w, self::COMMAND_WORDS, true) || in_array($w, self::QUESTION_WORDS, true)) {
                return false;
            }
        }
        return true;
    }

    public static function askText(string $pnr): string
    {
        return "🙏 " . Settings::getString('company_name', APP_NAME) . " सँग यात्रा गर्नुभएकोमा धन्यवाद!\n"
            . "टिकट " . $pnr . " — यात्रा कस्तो रह्यो? तल थिच्नुहोस्।\n"
            . "How was your trip? Tap below.";
    }

    /** @return array<string,mixed> the ids carry the REVIEW row id, never the PNR */
    public static function askUi(int $reviewId): array
    {
        return ['kind' => 'buttons', 'buttons' => [
            ['id' => 'shg:rv 5 r' . $reviewId, 'title' => '⭐ राम्रो · Good'],
            ['id' => 'shg:rv 3 r' . $reviewId, 'title' => '🙂 ठीकै · OK'],
            ['id' => 'shg:rv 1 r' . $reviewId, 'title' => '😞 नराम्रो · Bad'],
        ]];
    }

    /** @return array{asked:int,rated:int,avg:float,low:int} last N days */
    public static function stats(int $days = 30): array
    {
        $s = ['asked' => 0, 'rated' => 0, 'avg' => 0.0, 'low' => 0];
        try {
            $r = Database::fetch(
                "SELECT SUM(status IN ('asked','rated')) AS asked, SUM(status = 'rated') AS rated,
                        AVG(CASE WHEN status = 'rated' THEN stars END) AS avg_s, SUM(status = 'rated' AND stars <= 2) AS low
                   FROM wa_trip_reviews WHERE asked_at >= NOW() - INTERVAL " . max(1, $days) . " DAY"
            );
            if ($r !== null) {
                $s = ['asked' => (int) $r['asked'], 'rated' => (int) $r['rated'], 'avg' => round((float) $r['avg_s'], 2), 'low' => (int) $r['low']];
            }
        } catch (Throwable $e) {
        }
        return $s;
    }

    public static function ensure(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            Database::run(
                "CREATE TABLE IF NOT EXISTS wa_trip_reviews (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    booking_id INT UNSIGNED NOT NULL,
                    pnr VARCHAR(40) NOT NULL DEFAULT '',
                    phone VARCHAR(20) NOT NULL DEFAULT '',
                    status VARCHAR(12) NOT NULL DEFAULT 'claim',
                    detail VARCHAR(60) NOT NULL DEFAULT '',
                    stars TINYINT UNSIGNED NULL,
                    comment VARCHAR(500) NOT NULL DEFAULT '',
                    ticket_id INT UNSIGNED NULL,
                    asked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    rated_at DATETIME NULL,
                    UNIQUE KEY uq_booking (booking_id),
                    KEY idx_phone (phone, asked_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } catch (Throwable $e) {
        }
    }

    /* ----------------------------------------------------------------- */

    /** The one line after a 1-3 rating: kept + thanked when it reads like a comment, otherwise left alone. */
    private static function maybeComment(string $intl, string $body, string $kind): ?array
    {
        if ($kind !== 'text') {
            return null;
        }
        $row = Database::fetch(
            "SELECT * FROM wa_trip_reviews WHERE phone = :p AND status = 'rated' AND stars <= 3 AND comment = ''
                AND rated_at >= NOW() - INTERVAL 30 MINUTE ORDER BY id DESC LIMIT 1",
            ['p' => $intl]
        );
        if ($row === null || !self::looksLikeComment($body)) {
            return null;
        }
        Database::run('UPDATE wa_trip_reviews SET comment = :c WHERE id = :i AND comment = \'\'',
            ['c' => mb_substr(WaMemoryClean::text($body), 0, 500), 'i' => (int) $row['id']]);
        if ((int) $row['stars'] <= 2 && (int) ($row['ticket_id'] ?? 0) > 0) {
            self::ticketNote((int) $row['ticket_id'], $body);
        }
        return ['text' => "🙏 धन्यवाद, तपाईंको कुरा कार्यालयसम्म पुर्‍याएँ। · Thank you, the office has your words."];
    }

    /** @param array<string,true> $optedOut 10-digit keys */
    private static function skipReason(string $intl, int $bookingId, array $optedOut): string
    {
        if ($intl === '') {
            return 'no number';
        }
        $d10 = substr($intl, -10);
        if (isset($optedOut[$d10])) {
            return 'opted out';
        }
        try {
            if (Database::exists('SELECT 1 FROM mk_optout WHERE phone IN (:a, :b)', ['a' => $d10, 'b' => $intl])) {
                return 'opted out';
            }
        } catch (Throwable $e) {
        }
        if (self::role('+' . $intl) !== 'customer') {
            return 'staff number';
        }
        try {
            if (Database::exists(
                "SELECT 1 FROM wa_trip_reviews WHERE phone = :p AND booking_id <> :b AND status IN ('asked','rated')
                    AND asked_at >= NOW() - INTERVAL 20 DAY",
                ['p' => $intl, 'b' => $bookingId]
            )) {
                return 'asked recently';
            }
        } catch (Throwable $e) {
        }
        return '';
    }

    private static function role(string $raw): string
    {
        if (self::$roleOf !== null) {
            return (string) (self::$roleOf)($raw);
        }
        return WaTeamNumber::role($raw);
    }

    private static function setStatus(int $bookingId, string $status, string $detail): void
    {
        try {
            Database::run('UPDATE wa_trip_reviews SET status = :s, detail = :d WHERE booking_id = :b',
                ['s' => $status, 'd' => mb_substr($detail, 0, 60), 'b' => $bookingId]);
        } catch (Throwable $e) {
        }
    }

    private static function windowOpen(string $intl): bool
    {
        if (self::$windowOpen !== null) {
            return (bool) (self::$windowOpen)($intl);
        }
        return WaAgentRoute::windowOpen($intl);
    }

    private static function sendFree(string $intl, string $text, ?array $ui, int $bookingId): bool
    {
        if (self::$send !== null) {
            return (bool) (self::$send)($intl, $text, $ui, 'trip_review', $bookingId);
        }
        $r = WaAgentRoute::send($intl, $text, null, $ui, 'trip_review', $bookingId);
        return !empty($r['success']);
    }

    /** @param list<string> $params */
    private static function sendTemplate(string $intl, string $template, array $params): bool
    {
        if (self::$template !== null) {
            return (bool) (self::$template)($intl, $template, $params);
        }
        try {
            require_once ROOT_PATH . '/whatsapp/aisensy.php';
            $r = AiSensyAPI::sendMessage('+' . $intl, $template, $params);
            return !empty($r['success']);
        } catch (Throwable $e) {
            Logger::warning('review template failed: ' . $e->getMessage(), [], 'whatsapp');
            return false;
        }
    }

    private static function firstName(int $bookingId): string
    {
        try {
            $n = (string) Database::scalar(
                'SELECT full_name FROM booking_passengers WHERE booking_id = :b ORDER BY is_primary DESC, id LIMIT 1',
                ['b' => $bookingId], ''
            );
        } catch (Throwable $e) {
            return '';
        }
        $first = preg_split('/\s+/u', trim($n))[0] ?? '';
        return mb_substr((string) $first, 0, 30);
    }

    private static function openTicket(string $fromRaw, string $pnr, int $stars, int $reviewId): string
    {
        try {
            require_once INCLUDE_PATH . '/helpdesk.php';
            $r = HelpDesk::open([
                'phone'       => $fromRaw,
                'pnr'         => $pnr,
                'category'    => 'other',
                'message'     => 'Trip review: ' . $stars . '/5 for ' . $pnr . ' (WhatsApp). Please call the passenger.',
                'source'      => 'whatsapp_ai',
                'system_note' => true,
                'ack'         => false,
            ]);
            if (!empty($r['ok']) && (int) ($r['id'] ?? 0) > 0) {
                Database::run('UPDATE wa_trip_reviews SET ticket_id = :t WHERE id = :i', ['t' => (int) $r['id'], 'i' => $reviewId]);
                return (string) ($r['ref'] ?? '');
            }
        } catch (Throwable $e) {
            Logger::warning('review ticket failed: ' . $e->getMessage(), [], 'whatsapp');
        }
        return '';
    }

    private static function ticketNote(int $ticketId, string $text): void
    {
        try {
            Database::insert('support_messages', [
                'ticket_id'   => $ticketId,
                'sender_type' => 'customer',
                'message'     => mb_substr(WaMemoryClean::text($text), 0, 1000),
            ]);
        } catch (Throwable $e) {
            // the comment is on the review row either way
        }
    }
}

/**
 * Is this number one of OURS (staff, agent, counter, office)? AiTools::whoIs alone answers 'customer' for an
 * agent with two IDs on one mobile, a WhatsApp kept only in the profile, or an account still on a forced
 * password change (review waai1). So: whoIs, then the agent route book (WaAgentRoute::agents — whatsapp /
 * display_phone / phone of every active agent and counter), then ANY admins row with that phone. Unsure = staff.
 */
final class WaTeamNumber
{
    /** @var array<string,string> */
    private static array $memo = [];

    public static function role(string $raw): string
    {
        require_once INCLUDE_PATH . '/waagentroute.php';
        $intl = WaAgentRoute::intl($raw);
        if ($intl === '') {
            return 'staff';
        }
        if (isset(self::$memo[$intl])) {
            return self::$memo[$intl];
        }
        try {
            require_once INCLUDE_PATH . '/aitools.php';
            $r = (string) (AiTools::whoIs('+' . $intl)['role'] ?? 'customer');
            if (in_array($r, ['staff', 'admin'], true)) {
                return self::$memo[$intl] = $r;
            }
            if (isset(WaAgentRoute::agents()[$intl])) {
                return self::$memo[$intl] = 'staff';
            }
            $d10 = substr($intl, -10);
            if (Database::exists('SELECT 1 FROM admins WHERE phone IN (:a, :b, :c)', ['a' => $d10, 'b' => $intl, 'c' => '+' . $intl])) {
                return self::$memo[$intl] = 'staff';
            }
            return self::$memo[$intl] = 'customer';
        } catch (Throwable $e) {
            return 'staff';     // unsure = leave this number alone
        }
    }

    /** Tests: forget the per-request answers. */
    public static function reset(): void
    {
        self::$memo = [];
    }
}

/** The same masking WaMemory uses, without loading its switch. */
final class WaMemoryClean
{
    public static function text(string $s): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', strip_tags($s)) ?? '');
        return preg_replace('/\d(?:[\s\-.\/,]*\d){7,}/u', '[number]', $s) ?? $s;
    }
}
