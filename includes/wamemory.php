<?php
/**
 * =====================================================================
 *  includes/wamemory.php — WaMemory: the assistant remembers a customer
 *  (waai1, 1 Dec 2026).
 *
 *  Owner (1 Dec, Nepali): "AI le manche jasto kura garos, notes linos,
 *  pheri aauda samjhios."
 *
 *  Two kinds of memory, both PRIVATE to that one number:
 *
 *    profile()   facts the company already holds about this number's own
 *                bookings (how many trips, the usual pickup, the usual
 *                direction, the last trip, an upcoming PNR). Nothing is
 *                stored for this — it is read from `bookings` each time.
 *    notes       only what the customer ASKED us to remember, in words:
 *                  "yaad rakha: window seat chahincha"
 *                  "remember: I travel with my mother"
 *                Listed with "mero notes", wiped with "notes mitau" /
 *                "forget me". Long digit runs (a phone, a card, an ID) are
 *                masked before saving. At most MAX_NOTES per number; notes
 *                older than wa_memory_days (365) are purged.
 *
 *  promptNote() gives AiAgent a short private block for the CURRENT
 *  customer (added to their latest message, never to the shared cached
 *  system prompt), so the next chat starts with "Ahmedabad bata nai ho?"
 *  instead of asking everything again.
 *
 *  Switch: wa_memory_on (default 0). Off = no command is caught, nothing is
 *  added to the AI, nothing is stored. Staff / office numbers are never
 *  handled here (their words belong to the desk).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class WaMemory
{
    public const MAX_NOTES = 10;

    private const SAVE_RE   = '/^\s*(?:yaa?d\s*rakh(?:a|nu|nus|nuhos|na|o)?|yad\s*rakh(?:a|nu|nus|o)?|remember(?:\s+this)?|याद\s*राख(?:्नु|्नुस्|्नुहोस्|ना|ो)?)\s*[:：\-–]?\s+(.{3,240})$/iu';
    private const LIST_RE   = '/^\s*(?:mero|meri|my|मेरो|मेरी)\s+(?:notes?|note|jankari|jaankari|memory|नोट|नोटहरू|जानकारी)\s*[?.!]*\s*$/iu';
    private const FORGET_RE = '/^\s*(?:(?:mero|meri|my|मेरो|मेरी)\s+)?(?:notes?|नोट)\s+(?:mitau|mitaau|mitaunu|hatau|hataau|delete|clear|मेटाउ|मेटाउनु|हटाउ)\w*\s*[.!]*\s*$|^\s*forget\s+me\s*[.!]*\s*$|^\s*(?:sabai|sab)\s+(?:bhul|bhool)\w*\s*[.!]*\s*$/iu';

    /** Tests: fn(string $intl): string role ('customer' | 'staff' | 'admin'). */
    public static ?Closure $roleOf = null;

    public static function on(): bool
    {
        return Settings::getBool('wa_memory_on', false);
    }

    /**
     * Catch the three memory commands from a customer.
     *
     * @return array{text:string}|null null = not a memory command (or switched off)
     */
    public static function handle(string $fromRaw, string $body): ?array
    {
        if (!self::on()) {
            return null;
        }
        $body   = trim($body);
        $digits = normalisePhone($fromRaw);
        if ($body === '' || $digits === '' || mb_strlen($body) > 260) {
            return null;
        }
        $isSave   = preg_match(self::SAVE_RE, $body, $m) === 1;
        $isList   = !$isSave && preg_match(self::LIST_RE, $body) === 1;
        $isForget = !$isSave && !$isList && preg_match(self::FORGET_RE, $body) === 1;
        if (!$isSave && !$isList && !$isForget) {
            return null;
        }
        if (self::role($fromRaw) !== 'customer') {
            return null;
        }
        self::ensure();
        if ($isForget) {
            $n = self::forget($digits);
            return ['text' => "🧹 ठीक छ — तपाईंले भन्नुभएका " . $n . " वटा कुरा मेटाइयो। अब हामी केही सम्झिँदैनौं।\n"
                . "Done — your saved notes are deleted. Your tickets are not touched."];
        }
        if ($isList) {
            return ['text' => self::listText($digits)];
        }
        $note = self::clean((string) $m[1]);
        if (mb_strlen($note) < 3) {
            return null;
        }
        self::add($digits, $note, 'customer');
        return ['text' => "📝 सम्झिराखेँ: \"" . $note . "\"\n"
            . "अर्को पटक यही अनुसार मद्दत गर्छु। हेर्न: *mero notes* · मेटाउन: *notes mitau*\n"
            . "Saved. Say *my notes* to see them, *forget me* to delete."];
    }

    /** Remember one line for this number (the customer's own words, masked). */
    public static function add(string $digits, string $note, string $source = 'customer'): bool
    {
        $digits = normalisePhone($digits);
        $note   = self::clean($note);
        if ($digits === '' || $note === '') {
            return false;
        }
        self::ensure();
        try {
            Database::run(
                'INSERT INTO wa_customer_notes (phone, note, source, created_at) VALUES (:p, :n, :s, NOW())',
                ['p' => $digits, 'n' => $note, 's' => mb_substr($source, 0, 20)]
            );
            // keep the newest MAX_NOTES only
            $ids = Database::fetchAll('SELECT id FROM wa_customer_notes WHERE phone = :p ORDER BY id DESC', ['p' => $digits]);
            foreach (array_slice($ids, self::MAX_NOTES) as $old) {
                Database::delete('wa_customer_notes', 'id = :i', ['i' => (int) $old['id']]);
            }
            return true;
        } catch (Throwable $e) {
            Logger::warning('memory add failed: ' . $e->getMessage(), [], 'whatsapp');
            return false;
        }
    }

    /** @return list<array{id:int,note:string,created_at:string}> */
    public static function notes(string $digits): array
    {
        $digits = normalisePhone($digits);
        if ($digits === '') {
            return [];
        }
        try {
            $rows = Database::fetchAll(
                'SELECT id, note, created_at FROM wa_customer_notes WHERE phone = :p
                  AND created_at >= NOW() - INTERVAL ' . self::keepDays() . ' DAY ORDER BY id ASC',
                ['p' => $digits]
            );
        } catch (Throwable $e) {
            return [];
        }
        return array_map(static fn(array $r): array => ['id' => (int) $r['id'], 'note' => (string) $r['note'], 'created_at' => (string) $r['created_at']], $rows);
    }

    public static function forget(string $digits): int
    {
        $digits = normalisePhone($digits);
        if ($digits === '') {
            return 0;
        }
        try {
            $n = (int) Database::scalar('SELECT COUNT(*) FROM wa_customer_notes WHERE phone = :p', ['p' => $digits], 0);
            Database::delete('wa_customer_notes', 'phone = :p', ['p' => $digits]);
            Logger::audit('wa.memory_forget', 'phone', maskPhone($digits), null, ['notes' => $n], 'customer asked');
            return $n;
        } catch (Throwable $e) {
            return 0;
        }
    }

    /** Old notes go (cron). */
    public static function purge(): int
    {
        try {
            return Database::run('DELETE FROM wa_customer_notes WHERE created_at < NOW() - INTERVAL ' . self::keepDays() . ' DAY');
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * What the company's own records say about this number's travel.
     *
     * @return array{trips:int,last_date:string,usual_pickup:string,usual_to:string,upcoming:list<string>}
     */
    public static function profile(string $digits): array
    {
        $out = ['trips' => 0, 'last_date' => '', 'usual_pickup' => '', 'usual_to' => '', 'upcoming' => []];
        $digits = normalisePhone($digits);
        if ($digits === '') {
            return $out;
        }
        try {
            $rows = Database::fetchAll(
                "SELECT b.pnr, l.travel_date, l.boarding_stop, l.drop_stop
                   FROM bookings b
                   JOIN booking_legs l ON l.booking_id = b.id AND l.leg_type = 'outbound'
                  WHERE b.contact_phone = :p AND b.status IN ('confirmed','completed')
                    AND b.created_at >= NOW() - INTERVAL 18 MONTH
                  ORDER BY l.travel_date DESC LIMIT 40",
                ['p' => $digits]
            );
        } catch (Throwable $e) {
            return $out;
        }
        $today = date('Y-m-d');
        $pick = [];
        $to = [];
        foreach ($rows as $r) {
            $d = (string) $r['travel_date'];
            if ($d >= $today) {
                if (count($out['upcoming']) < 3) {
                    $out['upcoming'][] = (string) $r['pnr'] . ' (' . $d . ')';
                }
                continue;
            }
            $out['trips']++;
            if ($out['last_date'] === '') {
                $out['last_date'] = $d;
            }
            $b = trim((string) $r['boarding_stop']);
            $t = trim((string) $r['drop_stop']);
            if ($b !== '') {
                $pick[$b] = ($pick[$b] ?? 0) + 1;
            }
            if ($t !== '') {
                $to[$t] = ($to[$t] ?? 0) + 1;
            }
        }
        arsort($pick);
        arsort($to);
        $out['usual_pickup'] = (string) (array_key_first($pick) ?? '');
        $out['usual_to']     = (string) (array_key_first($to) ?? '');
        return $out;
    }

    /**
     * The private block AiAgent adds to a customer's message ('' when off,
     * when nothing is known, or for staff).
     */
    public static function promptNote(string $digits, string $role = 'customer'): string
    {
        if (!self::on() || $role !== 'customer') {
            return '';
        }
        $digits = normalisePhone($digits);
        if ($digits === '') {
            return '';
        }
        $p = self::profile($digits);
        $lines = [];
        if ($p['trips'] > 0) {
            $lines[] = 'Trips with us: ' . $p['trips'] . ($p['last_date'] !== '' ? ' (last ' . $p['last_date'] . ')' : '');
        }
        if ($p['usual_pickup'] !== '') {
            $lines[] = 'Usual pickup: ' . $p['usual_pickup'] . ($p['usual_to'] !== '' ? ' → ' . $p['usual_to'] : '');
        }
        if ($p['upcoming'] !== []) {
            $lines[] = 'Upcoming ticket(s): ' . implode(', ', $p['upcoming']);
        }
        foreach (self::notes($digits) as $n) {
            $lines[] = 'They asked us to remember: "' . $n['note'] . '"';
        }
        if ($lines === []) {
            return '';
        }
        return "[PRIVATE NOTES about this customer — from our own records and what they asked us to remember. "
            . "Use them only to help them faster (suggest their usual pickup, greet a returning traveller warmly). "
            . "Do not read them out unless asked; never share them with anyone else; still confirm with tools before selling.]\n- "
            . implode("\n- ", $lines) . "\n[END NOTES]\n\n";
    }

    public static function listText(string $digits): string
    {
        $p = self::profile($digits);
        $notes = self::notes($digits);
        $t = "📒 तपाईंको बारेमा हामीलाई थाहा भएको · What we know\n";
        $t .= $p['trips'] > 0 ? "• यात्रा: " . $p['trips'] . ($p['last_date'] !== '' ? " (अन्तिम " . $p['last_date'] . ")" : '') . "\n" : "• अहिलेसम्म पूरा भएको यात्रा छैन\n";
        if ($p['usual_pickup'] !== '') {
            $t .= "• प्रायः चढ्ने ठाउँ: " . $p['usual_pickup'] . "\n";
        }
        if ($p['upcoming'] !== []) {
            $t .= "• आउने टिकट: " . implode(', ', $p['upcoming']) . "\n";
        }
        if ($notes === []) {
            $t .= "\nतपाईंले सम्झाउन भनेको कुरा छैन। उदाहरण: *yaad rakha: window seat*";
        } else {
            $t .= "\nतपाईंले भन्नुभएको:\n";
            foreach ($notes as $n) {
                $t .= "• " . $n['note'] . "\n";
            }
            $t .= "\nमेटाउन: *notes mitau*";
        }
        return $t;
    }

    /** Mask long digit runs (phone, card, ID) and squeeze the text. */
    public static function clean(string $s): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', strip_tags($s)) ?? '');
        $s = preg_replace('/\d[\d\s\-]{6,}\d/u', '[number]', $s) ?? $s;
        return mb_substr($s, 0, 200);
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
                "CREATE TABLE IF NOT EXISTS wa_customer_notes (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    phone VARCHAR(20) NOT NULL,
                    note VARCHAR(255) NOT NULL,
                    source VARCHAR(20) NOT NULL DEFAULT 'customer',
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_phone (phone),
                    KEY idx_created (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } catch (Throwable $e) {
            // the migration file creates it as well
        }
    }

    private static function keepDays(): int
    {
        return max(30, min(1095, Settings::getInt('wa_memory_days', 365)));
    }

    private static function role(string $fromRaw): string
    {
        if (self::$roleOf !== null) {
            return (string) (self::$roleOf)($fromRaw);
        }
        try {
            require_once INCLUDE_PATH . '/aitools.php';
            $r = (string) (AiTools::whoIs($fromRaw)['role'] ?? 'customer');
            return in_array($r, ['staff', 'admin'], true) ? $r : 'customer';
        } catch (Throwable $e) {
            return 'staff';     // unsure = do not treat as a customer's note
        }
    }
}
