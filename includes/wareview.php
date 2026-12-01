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
 *    - one ask per booking (wa_trip_reviews.booking_id UNIQUE = the claim),
 *      and one per number per 20 days (a family with 3 tickets hears once);
 *    - never a STOP / opted-out number (mk_optout), never a placeholder;
 *    - FREE first: inside the person's 24 h window it is a message with
 *      three buttons  ⭐ राम्रो · 🙂 ठीकै · 😞 नराम्रो ;
 *    - window closed: the approved UTILITY template named in
 *      aisensy_tpl_review (AiSensy, ~₹0.13 in India) when the owner set
 *      one; otherwise the ask is skipped (status 'skipped', never paid
 *      without a template the owner chose).
 *
 *  handle() — the answer: the button ("shg:rv 5 PNR") or, while an ask is
 *  open for that number (72 h), a plain 1–5 / "ramro" / "naramro":
 *    4–5  thanks + the Google review link (google_review_url) when set
 *    3    thanks + "what could be better?" (next line saved as a comment)
 *    1–2  sorry + a HelpDesk ticket for the office (category other,
 *         system note), the office calls back. Never a refund promise.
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

    private const GOOD_WORDS = ['ramro', 'raamro', 'badhiya', 'badiya', 'achha', 'accha', 'acha', 'good', 'great', 'excellent', 'nice', 'राम्रो', 'बढिया', 'अच्छा', '⭐'];
    /* not "ok" / "thik": those are how people acknowledge ANY message in the 72 h after the ask */
    private const OK_WORDS   = ['thikai', 'thikkai', 'average', 'ठीकै', '🙂'];
    private const BAD_WORDS  = ['naramro', 'naraamro', 'kharab', 'bekar', 'bad', 'poor', 'worst', 'नराम्रो', 'खराब', 'बेकार', '😞'];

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
        self::ensure();
        $delay = max(1, min(24, Settings::getInt('wa_review_delay_h', 3)));
        try {
            $rows = Database::fetchAll(
                "SELECT b.id, b.pnr, b.contact_phone, b.contact_country_code, b.status, b.source, MAX(te.created_at) AS arrived_at
                   FROM trip_events te
                   JOIN bookings b ON b.id = te.booking_id
                   LEFT JOIN wa_trip_reviews r ON r.booking_id = b.id
                  WHERE te.event = 'arrived'
                    AND te.created_at <= NOW() - INTERVAL " . $delay . " HOUR
                    AND te.created_at >= NOW() - INTERVAL 48 HOUR
                    AND b.status IN ('confirmed','completed')
                    AND r.id IS NULL
                  GROUP BY b.id
                  ORDER BY b.id ASC
                  LIMIT " . max(1, $limit)
            );
        } catch (Throwable $e) {
            Logger::warning('review tick failed: ' . $e->getMessage(), [], 'whatsapp');
            return $out;
        }
        require_once INCLUDE_PATH . '/waagentroute.php';
        foreach ($rows as $b) {
            $intl   = WaAgentRoute::customerIntl($b);
            $digits = normalisePhone((string) $b['contact_phone']);
            // the claim: a second cron never asks twice
            $claimed = Database::run(
                "INSERT IGNORE INTO wa_trip_reviews (booking_id, pnr, phone, status, asked_at) VALUES (:b, :p, :ph, 'claim', NOW())",
                ['b' => (int) $b['id'], 'p' => (string) $b['pnr'], 'ph' => $digits]
            );
            if ($claimed < 1) {
                continue;
            }
            $why = self::skipReason($intl, $digits, (int) $b['id']);
            if ($why !== '') {
                self::setStatus((int) $b['id'], 'skipped', $why);
                $out['skipped']++;
                continue;
            }
            $pnr = (string) $b['pnr'];
            if (self::windowOpen($intl)) {
                $ok = self::sendFree($intl, self::askText($pnr), self::askUi($pnr), (int) $b['id']);
                self::setStatus((int) $b['id'], $ok ? 'asked' : 'skipped', $ok ? 'free' : 'send failed');
                $ok ? $out['asked']++ : $out['skipped']++;
                continue;
            }
            $tpl = trim(Settings::getString('aisensy_tpl_review', ''));
            if ($tpl === '') {
                self::setStatus((int) $b['id'], 'skipped', 'window closed, no template');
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
     * @return array{text:string}|null null = not a review answer
     */
    public static function handle(string $fromRaw, string $body): ?array
    {
        if (!self::on()) {
            return null;
        }
        $body = trim($body);
        $digits = normalisePhone($fromRaw);
        if ($body === '' || $digits === '' || mb_strlen($body) > 400) {
            return null;
        }
        self::ensure();
        $stars = null;
        $pnr = '';
        if (preg_match('/^rv\s+([1-5])(?:\s+([A-Z0-9-]{4,40}))?$/i', $body, $m) === 1) {
            $stars = (int) $m[1];
            $pnr = strtoupper((string) ($m[2] ?? ''));
        }
        try {
            $open = Database::fetch(
                "SELECT * FROM wa_trip_reviews WHERE phone = :p AND asked_at >= NOW() - INTERVAL 72 HOUR
                    AND status IN ('asked','rated')" . ($pnr !== '' ? ' AND pnr = :pnr' : '') . "
                  ORDER BY id DESC LIMIT 1",
                $pnr !== '' ? ['p' => $digits, 'pnr' => $pnr] : ['p' => $digits]
            );
        } catch (Throwable $e) {
            return null;
        }
        if ($open === null) {
            return null;
        }
        // a comment after a 1-3 rating: kept, and the message carries on to the normal flow
        if ($stars === null && (string) $open['status'] === 'rated') {
            if ((int) $open['stars'] <= 3 && (string) ($open['comment'] ?? '') === ''
                && strtotime((string) $open['rated_at']) >= time() - 1800 && mb_strlen($body) >= 4) {
                Database::run('UPDATE wa_trip_reviews SET comment = :c WHERE id = :i',
                    ['c' => mb_substr(WaMemoryClean::text($body), 0, 500), 'i' => (int) $open['id']]);
                if ((int) $open['stars'] <= 2 && (int) ($open['ticket_id'] ?? 0) > 0) {
                    self::ticketNote((int) $open['ticket_id'], $body);
                }
                return ['text' => "🙏 धन्यवाद, तपाईंको कुरा कार्यालयसम्म पुर्‍याएँ। · Thank you, the office has your words."];
            }
            return null;
        }
        if ($stars === null) {
            $stars = self::starsFromWords($body);
        }
        if ($stars === null || (string) $open['status'] !== 'asked') {
            return null;
        }
        Database::run(
            "UPDATE wa_trip_reviews SET stars = :s, status = 'rated', rated_at = NOW() WHERE id = :i",
            ['s' => $stars, 'i' => (int) $open['id']]
        );
        if ($stars >= 4) {
            $url = trim(Settings::getString('google_review_url', ''));
            return ['text' => "🙏 धेरै धन्यवाद! तपाईंको यात्रा राम्रो भयो, खुसी लाग्यो।\n"
                . ($url !== '' ? "२ सेकेन्ड दिनुहुन्छ भने Google मा ⭐ दिनुहोस्: " . $url . "\n" : '')
                . "Thank you for travelling with " . Settings::getString('company_name', APP_NAME) . "!"];
        }
        if ($stars === 3) {
            return ['text' => "🙏 धन्यवाद। अझ राम्रो के गर्न सक्थ्यौं? एक लाइनमा लेखिदिनुहोस्।\nThank you — what could we do better?"];
        }
        $ref = self::openTicket($digits, $fromRaw, (string) $open['pnr'], $stars, (int) $open['id']);
        return ['text' => "😔 माफ गर्नुहोस्, यात्रा राम्रो भएन। कार्यालयले तपाईंलाई छिट्टै फोन गर्छ"
            . ($ref !== '' ? " (उजुरी नं. " . $ref . ")" : '') . "।\nके भयो, एक लाइनमा लेखिदिनुहोस्।\n"
            . "Sorry about your trip — the office will call you."];
    }

    public static function starsFromWords(string $body): ?int
    {
        $t = mb_strtolower(trim($body));
        if (preg_match('/^\s*([1-5])\s*(?:\/\s*5|star|stars|⭐)?\s*$/u', $t, $m) === 1) {
            return (int) $m[1];
        }
        $t = trim(preg_replace('/[!.।,]+/u', ' ', $t) ?? $t);
        $words = preg_split('/\s+/u', $t) ?: [];
        if (count($words) > 4) {
            return null;
        }
        // "naramro" contains "ramro": the bad words are read first
        foreach ($words as $w) {
            if (in_array($w, self::BAD_WORDS, true) || in_array($t, self::BAD_WORDS, true)) {
                return 1;
            }
        }
        foreach ($words as $w) {
            if (in_array($w, self::GOOD_WORDS, true)) {
                return 5;
            }
        }
        foreach ($words as $w) {
            if (in_array($w, self::OK_WORDS, true)) {
                return 3;
            }
        }
        return null;
    }

    public static function askText(string $pnr): string
    {
        return "🙏 " . Settings::getString('company_name', APP_NAME) . " सँग यात्रा गर्नुभएकोमा धन्यवाद!\n"
            . "टिकट " . $pnr . " — यात्रा कस्तो रह्यो? तल थिच्नुहोस्।\n"
            . "How was your trip? Tap below.";
    }

    /** @return array<string,mixed> */
    public static function askUi(string $pnr): array
    {
        return ['kind' => 'buttons', 'buttons' => [
            ['id' => 'shg:rv 5 ' . $pnr, 'title' => '⭐ राम्रो · Good'],
            ['id' => 'shg:rv 3 ' . $pnr, 'title' => '🙂 ठीकै · OK'],
            ['id' => 'shg:rv 1 ' . $pnr, 'title' => '😞 नराम्रो · Bad'],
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

    private static function skipReason(string $intl, string $digits, int $bookingId): string
    {
        if ($intl === '' || $digits === '') {
            return 'no number';
        }
        try {
            if (Database::exists('SELECT 1 FROM mk_optout WHERE phone IN (:a, :b)', ['a' => $digits, 'b' => $intl])) {
                return 'opted out';
            }
        } catch (Throwable $e) {
        }
        try {
            if (Database::exists(
                "SELECT 1 FROM wa_trip_reviews WHERE phone = :p AND booking_id <> :b AND status IN ('asked','rated')
                    AND asked_at >= NOW() - INTERVAL 20 DAY",
                ['p' => $digits, 'b' => $bookingId]
            )) {
                return 'asked recently';
            }
        } catch (Throwable $e) {
        }
        return '';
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

    private static function openTicket(string $digits, string $fromRaw, string $pnr, int $stars, int $reviewId): string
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

/** The same masking WaMemory uses, without loading its switch. */
final class WaMemoryClean
{
    public static function text(string $s): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', strip_tags($s)) ?? '');
        return preg_replace('/\d[\d\s\-]{8,}\d/u', '[number]', $s) ?? $s;
    }
}
