<?php
/**
 * includes/counterform.php — the owner's two PAPER FORMS in the system (cc1, owner 1 Dec 2026).
 *
 * Owner (1 Dec, Nepali): "I made these PDFs. Make the counter collection system exactly like them.
 * It must also print BLANK. Date and the filler's name should be fillable. In the morning it must
 * open easily without login."
 *
 *   counter form  "DAILY COUNTER ACCOUNT / दैनिक काउन्टर हिसाब" - one sheet per counter + date (+ bus):
 *                 bus tick, seats (reserved / online / offline / sleeper / seater / total), pax x fare
 *                 = gross - discount = NET, 7 expense rows, the cash account (cash + online, discount,
 *                 less expenses, less handover, CASH LEFT WITH ME), given by / received by, filler's name.
 *                 Stored as typed (counter_forms.data) with the money columns copied out.
 *   HO report     "HEAD OFFICE DAILY COLLECTION REPORT / हेड अफिस दैनिक संकलन विवरण" - one per date
 *                 (+ bus): the counter rows read from the saved forms (the office may correct a cell),
 *                 location-wise pax, HO / en-route extra expenses, the summary
 *                 Remaining = Collection - Expenses - Handover, prepared -> checked -> approved.
 *
 * THREE MODES (counter-form.php, admin/counter-form.php, admin/counter-ho-report.php):
 *   blank      no data, prints for pen filling; anyone (no money figure is ever shown).
 *   fill       typed on a phone / PC, totals live, date AD + BS, filler's name, Save + Print.
 *   auto-fill  autofill(): the system's own figures for the counter + date (+ bus) - CounterBook
 *              (sold / taken), the day account's lines (BranchCash: expenses, handovers) and bus costs
 *              paid from the drawer (TripExpense) - put into the form for the counter to correct.
 *
 * WHO:
 *   - a signed-in counter / seller: its own desk (CounterShift::dayKeyFor), today or yesterday.
 *   - the office (BranchCash::mayViewBoard): any desk, any day up to today; HO report.
 *     Check / approve: BranchCash::mayCheck, never the person who prepared it.
 *   - the MORNING LINK (no login): counter-form.php?k=<desk>.<ver>.<hmac> - one counter, today or
 *     yesterday, fill + auto-fill + save. It cannot list saved forms: a save answers an edit key the
 *     same phone keeps. The office resets a counter's link (the old one stops). Switch
 *     counter_form_link_on; auto-fill through the link: counter_form_link_autofill_on.
 *   - a checked / approved form is read-only for the counter; the office approves via the HO report.
 *
 * Never writes a booking, a payment, a ledger row or the day account. Switch counter_form_on.
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once INCLUDE_PATH . '/counterdesk.php';
require_once INCLUDE_PATH . '/counterbook.php';
require_once INCLUDE_PATH . '/countershift.php';
require_once INCLUDE_PATH . '/branchcash.php';

/** cc1: a refusal the page shows as it is, with the HTTP status and a short machine reason. */
final class CounterFormError extends RuntimeException
{
    public function __construct(string $message, public readonly int $http = 422, public readonly string $why = '')
    {
        parent::__construct($message);
    }
}

final class CounterForm
{
    /** The four coaches on the owner's form, used when the fleet has no public codes: [code, name, phone]. */
    public const DEFAULT_BUSES = [
        ['JAE-01', 'JA EXPRESS', '+91 97129 01507'],
        ['GLB-02', 'GLOBAL EXPRESS', '+91 90817 01507'],
        ['KRN-03', 'KARNALI EXPRESS', '+91 97252 01507'],
        ['GUJ-04', 'GUJARAT EXPRESS', '+91 87340 01507'],
    ];

    /** HO report counter rows when counter_locations has no row: code => [name, phone]. */
    public const DEFAULT_DESKS = [
        'AMD' => ['AMD Counter', '91570 01507'],
        'MSA' => ['Mehsana HO', '91048 01507'],
        'SRT' => ['Surat Counter', '73593 01507'],
        'RJT' => ['Rajkot Counter', '94268 27507'],
        'BRD' => ['Baroda Counter', '87358 81507'],
        'EMB' => ['Ambli Bhupal Counter', '74869 79031'],
    ];

    public const HO_PHONE = '+91 91048 01507';
    public const WA_PHONE = '+91 97264 01507';

    /* cc2 (owner 2 Dec 2026, SHariGlobal_Daily_*_with_Demo.pdf): 6 expense lines, 6 counter rows,
       6 location boxes (= the rows' pax); the HO extra expenses print 2 lines, up to 4 when used. */
    public const EXP_ROWS    = 6;
    public const HO_EXP_ROWS = 4;
    public const HO_EXP_SHOW = 2;
    public const LOC_BOXES   = 6;
    public const HO_MIN_ROWS = 6;

    /** status => [icon, Nepali, English] */
    public const STATUS = [
        'saved'    => ['📝', 'बुझायो', 'Saved'],
        'checked'  => ['🔍', 'जाँचियो', 'Checked'],
        'approved' => ['🔒', 'स्वीकृत', 'Approved'],
        'prepared' => ['✍️', 'तयार', 'Prepared'],
    ];

    /** A typo guard per figure (₹), not a policy. */
    public const MAX_AMOUNT = 5000000.0;
    public const MAX_PAX    = 2000;

    private static ?bool $ready = null;

    public static function flush(): void
    {
        self::$ready = null;
    }

    public static function on(): bool
    {
        return Settings::getBool('counter_form_on', true);
    }

    public static function linkOn(): bool
    {
        return Settings::getBool('counter_form_link_on', true);
    }

    public static function linkAutofillOn(): bool
    {
        return Settings::getBool('counter_form_link_autofill_on', true);
    }

    /** cs1 (owner 3 Dec 2026): the morning link opens the SIMPLE form (people + money), the full sheet one tap away. */
    public static function simpleOn(): bool
    {
        return Settings::getBool('counter_simple_on', false);
    }

    /** 'NPR' for a Nepal counter (counter_locations.currency), else 'INR'. */
    public static function currencyOf(string $desk): string
    {
        return strtoupper(self::desk($desk)['currency']) === 'NPR' ? 'NPR' : 'INR';
    }

    /** ₹ 1,234 / रू 1,234 */
    public static function money(float $v, string $cur): string
    {
        return ($cur === 'NPR' ? 'रू ' : '₹') . number_format(round($v), 0);
    }

    /** The cc1 migration ran. */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                Database::query('SELECT id, data, client_uuid, version FROM counter_forms LIMIT 0');
                Database::query('SELECT id, data, version FROM counter_ho_reports LIMIT 0');
                self::$ready = true;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    private static function guard(): void
    {
        if (!self::ready()) {
            throw new CounterFormError('Not set up yet (database/upgrade-2026-12-01-cc1-counter-forms.sql).', 503, 'not_ready');
        }
        if (!self::on()) {
            throw new CounterFormError('काउन्टर फारम बन्द छ · Counter forms are switched off (counter_form_on).', 409, 'off');
        }
    }

    /* =================================================================
     *  Printed facts: buses, counters, phones
     * ================================================================= */

    /**
     * The coach tick boxes, in fleet order: the buses with a public code (JAE-01 ...), else the owner's four.
     *
     * @return list<array{code:string,name:string,phone:string,busId:int,busNo:string}>
     */
    public static function buses(): array
    {
        $out = [];
        try {
            foreach (Database::fetchAll(
                "SELECT id, bus_number, bus_name, public_code, public_phone FROM buses
                  WHERE is_active = 1 AND COALESCE(public_code, '') <> ''
                  ORDER BY COALESCE(public_sort, 999), public_code LIMIT 8") as $b) {
                $out[] = ['code' => strtoupper((string) $b['public_code']), 'name' => mb_strtoupper(trim((string) $b['bus_name'])),
                    'phone' => trim((string) ($b['public_phone'] ?? '')), 'busId' => (int) $b['id'], 'busNo' => (string) $b['bus_number']];
            }
        } catch (Throwable $e) {
            $out = [];
        }
        if ($out === []) {
            foreach (self::DEFAULT_BUSES as [$c, $n, $p]) {
                $out[] = ['code' => $c, 'name' => $n, 'phone' => $p, 'busId' => 0, 'busNo' => ''];
            }
        }
        return $out;
    }

    public static function busByCode(string $code): ?array
    {
        $code = strtoupper(trim($code));
        foreach (self::buses() as $b) {
            if ($b['code'] === $code) {
                return $b;
            }
        }
        return null;
    }

    /** A desk key from a request: a counter code or AG:<id>; '' when malformed. */
    public static function cleanKey(mixed $v): string
    {
        $v = strtoupper(trim((string) $v));
        return preg_match('/^(AG:\d{1,10}|[A-Z0-9_-]{1,16})$/', $v) === 1 ? $v : '';
    }

    /**
     * The printed counter facts: number (code), name, mobile. Public office facts only.
     *
     * @return array{key:string,no:string,name:string,mobile:string,currency:string}
     */
    public static function desk(string $key): array
    {
        $key = self::cleanKey($key);
        if ($key === '') {
            return ['key' => '', 'no' => '', 'name' => '', 'mobile' => '', 'currency' => 'INR'];
        }
        if (str_starts_with($key, 'AG:')) {
            $a = Database::fetch('SELECT full_name, username, phone FROM admins WHERE id = :i', ['i' => (int) substr($key, 3)]);
            $n = trim((string) ($a['full_name'] ?? '')) !== '' ? trim((string) $a['full_name']) : trim((string) ($a['username'] ?? ''));
            return ['key' => $key, 'no' => $key, 'name' => $n, 'mobile' => trim((string) ($a['phone'] ?? '')), 'currency' => 'INR'];
        }
        $d    = CounterDesk::get($key);
        $name = trim((string) ($d['name'] ?? ''));
        $ph   = trim((string) ($d['phone'] ?? ''));
        if ($d === null && isset(self::DEFAULT_DESKS[$key])) {
            [$name, $ph] = self::DEFAULT_DESKS[$key];
        }
        return ['key' => $key, 'no' => $key, 'name' => $name, 'mobile' => $ph, 'currency' => (string) ($d['currency'] ?? 'INR')];
    }

    /**
     * cc1c (owner 1 Dec 2026: "pickup thau matra rakhdinus"): places that are only bus pickup points,
     * not counters that keep a day account. They stay as pickups everywhere else; the counter form
     * gives them no morning link, no "हिसाब" answer and no row in the office link list.
     * Setting counter_form_pickup_only (comma list); default Godhra, Himatnagar, Nepalgunj Dhamboji.
     *
     * @return list<string>
     */
    public static function pickupOnly(): array
    {
        $out = [];
        foreach (explode(',', Settings::getString('counter_form_pickup_only', 'GDH,HMT,NPJD')) as $k) {
            $k = self::cleanKey($k);
            if ($k !== '' && !in_array($k, $out, true)) {
                $out[] = $k;
            }
        }
        return $out;
    }

    /** A counter that fills the form: an active desk that is not a pickup point only. */
    public static function formDesk(string $code): bool
    {
        $code = self::cleanKey($code);
        if ($code === '' || in_array($code, self::pickupOnly(), true)) {
            return false;
        }
        $d = CounterDesk::get($code);
        return $d !== null && (int) ($d['is_active'] ?? 1) === 1;
    }

    /** The counters that may get a morning link: active desks, pickup points left out. @return list<array<string,string>> */
    public static function linkDesks(): array
    {
        $out = [];
        foreach (CounterDesk::all() as $code => $d) {
            if (self::formDesk((string) $code)) {
                $out[] = self::desk((string) $code);
            }
        }
        return $out;
    }

    /** HO report rows in the owner's order (counter_form_ho_desks). @return list<string> */
    public static function hoDesks(): array
    {
        $out = [];
        foreach (explode(',', Settings::getString('counter_form_ho_desks', implode(',', array_keys(self::DEFAULT_DESKS)))) as $k) {
            $k = self::cleanKey($k);
            if ($k !== '' && !in_array($k, $out, true)) {
                $out[] = $k;
            }
        }
        return $out;
    }

    /** "AMD Counter" style short name for the HO table. */
    public static function hoName(string $key): string
    {
        /* cc2: the new sheet prints "AMD", "Mehsana HO", "Surat" ... (no " Counter") */
        if (isset(self::DEFAULT_DESKS[$key])) {
            return (string) preg_replace('/\s*Counter$/i', '', self::DEFAULT_DESKS[$key][0]);
        }
        $n = self::desk($key)['name'];
        $n = trim((string) preg_replace('/\s*[—–-].*$/u', '', $n));
        $n = trim((string) preg_replace('/\s*Counter$/i', '', $n));
        return $n !== '' ? $n : $key;
    }

    /** "+91 91570 01507" / "919157001507" -> "91570 01507"; anything else (a Nepal number) as written. */
    public static function shortPhone(string $p): string
    {
        $p = trim($p);
        $d = (string) preg_replace('/\D/', '', $p);
        if (strlen($d) === 12 && str_starts_with($d, '91')) {
            $d = substr($d, 2);
        }
        return strlen($d) === 10 && !str_starts_with($p, '+977') ? substr($d, 0, 5) . ' ' . substr($d, 5) : $p;
    }

    /** "(91570 01507)" as the HO table prints it; '' stays ''. */
    public static function paren(string $p): string
    {
        return $p === '' ? '' : '(' . $p . ')';
    }

    /** "मंसिर १५, २०८३" or ''. */
    public static function bs(string $day): string
    {
        return Security::isValidDate($day) ? BranchCash::bsLabel($day) : '';
    }

    /* =================================================================
     *  The morning link (no login)
     * ================================================================= */

    /** @return array<string,int> */
    private static function linkVersions(): array
    {
        $v = Settings::getArray('counter_form_link_ver', []);
        $out = [];
        foreach ($v as $k => $n) {
            if (is_string($k) && self::cleanKey($k) !== '') {
                $out[self::cleanKey($k)] = max(1, (int) $n);
            }
        }
        return $out;
    }

    public static function linkVersion(string $desk): int
    {
        return self::linkVersions()[self::cleanKey($desk)] ?? 1;
    }

    private static function sig(string $desk, int $ver): string
    {
        return substr(hash_hmac('sha256', 'cform|' . $desk . '|' . $ver, APP_KEY), 0, 24);
    }

    /** "AMD.1.<24 hex>" - counters only (never AG:<id>). */
    public static function linkToken(string $desk): string
    {
        $desk = self::cleanKey($desk);
        if ($desk === '' || str_starts_with($desk, 'AG:')) {
            throw new CounterFormError('काउन्टर मात्र · Counters only.', 422, 'desk');
        }
        $ver = self::linkVersion($desk);
        return $desk . '.' . $ver . '.' . self::sig($desk, $ver);
    }

    public static function linkUrl(string $desk, string $base = ''): string
    {
        $base = rtrim($base !== '' ? $base : (defined('APP_URL') ? (string) APP_URL : ''), '/');
        return $base . '/counter-form.php?k=' . rawurlencode(self::linkToken($desk));
    }

    /** The desk a link opens, or null (bad / old / switched off / unknown desk). */
    public static function parseLink(string $token): ?string
    {
        if (!self::linkOn() || preg_match('/^([A-Z0-9_-]{1,16})\.(\d{1,6})\.([0-9a-f]{24})$/', trim($token), $m) !== 1) {
            return null;
        }
        $desk = $m[1];
        $ver  = (int) $m[2];
        if ($ver !== self::linkVersion($desk) || !hash_equals(self::sig($desk, $ver), $m[3])) {
            return null;
        }
        return self::formDesk($desk) ? $desk : null;
    }

    /** The office makes a counter's old link stop; answers the new URL. */
    public static function resetLink(array $admin, string $desk): string
    {
        if (!BranchCash::mayCheck($admin)) {
            throw new CounterFormError('अफिसले मात्र · Head office only.', 403, 'role');
        }
        $desk = self::cleanKey($desk);
        if ($desk === '' || str_starts_with($desk, 'AG:') || CounterDesk::get($desk) === null) {
            throw new CounterFormError('यो काउन्टर भेटिएन · Unknown counter.', 404, 'desk');
        }
        $all = self::linkVersions();
        $all[$desk] = ($all[$desk] ?? 1) + 1;
        Settings::set('counter_form_link_ver', $all, 'json', 'counter', false);
        Settings::flush();
        Logger::audit('counterform.link_reset', 'counter_forms', $desk, null, ['ver' => $all[$desk]], 'Counter form link reset by admin #' . (int) ($admin['id'] ?? 0));
        return self::linkUrl($desk);
    }

    /** The words a counter sends to our WhatsApp for its form link (the whole message, any case). */
    public const BOT_WORDS = ['hisab', 'hisaab', 'hishab', 'हिसाब', 'हिसाब फारम', 'दैनिक हिसाब', 'काउन्टर हिसाब', 'hisab form', 'counter form', 'form', 'फारम'];

    /**
     * The counters a WhatsApp number belongs to: the counter's own phone / WhatsApp / in-charge phone
     * (counter_locations), or an active staff member with that phone whose profile names a counter.
     * Matched on the last 10 digits. @return list<string> desk codes
     */
    public static function desksForPhone(string $digits): array
    {
        $d = (string) preg_replace('/\D/', '', $digits);
        if (strlen($d) < 10) {
            return [];
        }
        $p10 = substr($d, -10);
        $clean = static fn(string $col): string => "REPLACE(REPLACE(REPLACE(REPLACE(COALESCE($col, ''), ' ', ''), '-', ''), '+', ''), '(', '')";
        $out = [];
        try {
            foreach (Database::fetchAll(
                'SELECT code FROM counter_locations WHERE is_active = 1 AND (' . $clean('phone') . ' LIKE :a OR ' . $clean('whatsapp') . ' LIKE :b OR '
                . $clean('incharge_phone') . ' LIKE :c) ORDER BY sort_order, code', ['a' => '%' . $p10, 'b' => '%' . $p10, 'c' => '%' . $p10]) as $r) {
                $out[] = (string) $r['code'];
            }
        } catch (Throwable $e) {
            // an older counter_locations without whatsapp / incharge_phone: phone only
            foreach (Database::fetchAll('SELECT code FROM counter_locations WHERE is_active = 1 AND ' . $clean('phone') . ' LIKE :a', ['a' => '%' . $p10]) as $r) {
                $out[] = (string) $r['code'];
            }
        }
        foreach (Database::fetchAll(
            'SELECT DISTINCT ap.counter_code FROM admins a JOIN admin_profiles ap ON ap.admin_id = a.id
              WHERE a.is_active = 1 AND COALESCE(ap.counter_code, \'\') <> \'\' AND ' . $clean('a.phone') . ' LIKE :a', ['a' => '%' . $p10]) as $r) {
            $out[] = strtoupper((string) $r['counter_code']);
        }
        $ok = [];
        foreach (array_unique($out) as $k) {
            if (self::formDesk($k)) {
                $ok[] = $k;
            }
        }
        return array_slice($ok, 0, 3);
    }

    /**
     * cc1b (owner 1 Dec: "आफ्नो नम्बरले लिंक"): a counter writes "हिसाब" (hisab / form …) to our WhatsApp
     * from ITS OWN registered number -> the bot answers with that counter's morning link. The message
     * proves the number; the answer lands in the window they just opened (free). null = not a counter's
     * number or not this word: the bot carries on as before (a customer's "form" is untouched).
     * Switch counter_form_bot_on (default on); needs counter_form_link_on.
     */
    public static function botLink(string $fromDigits, string $text): ?string
    {
        try {
            $words = mb_strtolower(trim((string) preg_replace('/[\s.!?।]+/u', ' ', $text)));
            if (!in_array($words, self::BOT_WORDS, true) || !self::ready() || !self::on()
                || !Settings::getBool('counter_form_bot_on', true)) {
                return null;
            }
            $desks = self::desksForPhone($fromDigits);
            if ($desks === []) {
                return null;
            }
            $from = (string) preg_replace('/\D/', '', $fromDigits);
            if (!self::linkOn()) {
                return "🔒 काउन्टर फारमको लिंक अहिले बन्द छ - हेड अफिस (" . self::HO_PHONE . ") लाई सोध्नुहोस्।\nCounter form links are switched off - ask the head office.";
            }
            if (!Security::rateLimit('cform_bot', $from, 5, 600)) {
                return "⏳ धेरै पटक माग्नुभयो - १० मिनेटपछि फेरि 'हिसाब' पठाउनुहोस्।\nToo many requests - send 'hisab' again in 10 minutes.";
            }
            $base = 'https://www.shreehariglobal.in';
            if (defined('APP_URL') && preg_match('#^https?://#', (string) APP_URL) === 1 && !str_contains((string) APP_URL, '.network')) {
                $base = rtrim((string) APP_URL, '/');
            }
            $lines = [];
            foreach ($desks as $k) {
                $lines[] = '🧾 ' . self::desk($k)['name'] . ' (' . $k . "):\n" . self::linkUrl($k, $base);
            }
            Logger::audit('counterform.bot_link', 'counter_forms', implode(',', $desks), null, ['from' => substr($from, 0, -4) . '****'], 'Counter form link sent on WhatsApp');
            return "S Hari Global - दैनिक काउन्टर हिसाब फारम (लगइन चाहिँदैन):\n\n" . implode("\n\n", $lines)
                . "\n\n👉 बस ✓ → ⚡ सिस्टमबाट भर्ने → मिलाउने → \"फारम भर्ने\" मा नाम → 💾 सेभ → 🖨️ प्रिन्ट।"
                . "\n🔒 यो लिंक अरूलाई नदिनुहोस्। · Do not share this link.";
        } catch (Throwable $e) {
            return null;
        }
    }

    /** The edit key a link-saved form answers (only that phone can reopen it). */
    public static function editKey(int $id, string $desk): string
    {
        return substr(hash_hmac('sha256', 'cfedit|' . $id . '|' . $desk, APP_KEY), 0, 24);
    }

    /* =================================================================
     *  Who: an "actor" is a signed-in admin or a morning link
     * ================================================================= */

    /** @return array{kind:string,admin:?array,desk:string,office:bool,id:int} */
    public static function actorAdmin(array $admin): array
    {
        return ['kind' => 'admin', 'admin' => $admin, 'desk' => '', 'office' => BranchCash::mayViewBoard($admin), 'id' => (int) ($admin['id'] ?? 0)];
    }

    /** @return array{kind:string,admin:?array,desk:string,office:bool,id:int} */
    public static function actorLink(string $desk): array
    {
        return ['kind' => 'link', 'admin' => null, 'desk' => $desk, 'office' => false, 'id' => 0];
    }

    /** The desk this actor works on; the office may name another. */
    public static function deskFor(array $actor, ?string $asked = null): string
    {
        $asked = self::cleanKey($asked ?? '');
        if ($actor['kind'] === 'link') {
            if ($asked !== '' && $asked !== $actor['desk']) {
                throw new CounterFormError('आफ्नै काउन्टरको मात्र · Your own counter only.', 403, 'scope');
            }
            return (string) $actor['desk'];
        }
        $own = CounterShift::dayKeyFor((int) $actor['id']);
        if ($asked === '' || $asked === $own) {
            if ($own === '') {
                throw new CounterFormError('फेरि लगइन गर्नुहोस् · Sign in again.', 401, 'login');
            }
            return $own;
        }
        if (!$actor['office']) {
            throw new CounterFormError('आफ्नै काउन्टरको मात्र · Your own counter only.', 403, 'scope');
        }
        if (!str_starts_with($asked, 'AG:') && CounterDesk::get($asked) === null) {
            throw new CounterFormError('यो काउन्टर भेटिएन · Unknown counter.', 404, 'desk');
        }
        return $asked;
    }

    /** A valid day: the office any day up to today; a counter / link today or yesterday. */
    public static function dayFor(array $actor, string $day): string
    {
        if (!Security::isValidDate($day)) {
            $day = todayISO();
        }
        if ($day > todayISO()) {
            throw new CounterFormError('आज वा अघिको दिन छान्नुहोस् · Pick a day up to today.', 422, 'day');
        }
        if (!$actor['office'] && $day < addDaysISO(todayISO(), -1)) {
            throw new CounterFormError('आज वा हिजोको मात्र · Only today or yesterday - ask the office for an older day.', 403, 'day');
        }
        return $day;
    }

    /* =================================================================
     *  Numbers and the form's own arithmetic (the server is the truth)
     * ================================================================= */

    /** "1,250.50" / "₹ 300" -> float; null for blank; refuses a negative, garbage or a typo-sized figure. */
    public static function num(mixed $v, float $max = self::MAX_AMOUNT): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_int($v) || is_float($v)) {
            $f = (float) $v;
        } else {
            $s = trim(str_replace([',', ' ', '₹', 'रू', 'Rs', 'rs'], '', (string) $v));
            $s = strtr($s, ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9']);
            if ($s === '') {
                return null;
            }
            if (preg_match('/^\d+(\.\d{1,2})?$/', $s) !== 1) {
                throw new CounterFormError('रकम मिलेन · A number looks wrong: ' . mb_substr((string) $v, 0, 20), 422, 'amount');
            }
            $f = (float) $s;
        }
        if (!is_finite($f) || $f < 0) {
            throw new CounterFormError('रकम ० वा बढी हुनुपर्छ · Numbers must be zero or more.', 422, 'amount');
        }
        if ($f > $max) {
            throw new CounterFormError('रकम धेरै ठूलो भयो · A number is too large - check for a typo.', 422, 'amount');
        }
        return round($f, 2);
    }

    private static function txt(mixed $v, int $max = 80): string
    {
        $s = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($v ?? '')));
        return mb_substr($s, 0, $max);
    }

    /** null -> 0.0 for sums */
    private static function z(?float $f): float
    {
        return $f ?? 0.0;
    }

    /**
     * The counter form's canonical data from what the phone sent: every field cleaned, the totals
     * computed again. An "auto" figure the person typed over stays as typed (the paper allows it);
     * the four arithmetic results (net, expense total, cash + online, cash left) are always computed.
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public static function normalize(array $in): array
    {
        $g = static fn(array $a, string $k): mixed => $a[$k] ?? null;
        $seats = is_array($in['seats'] ?? null) ? $in['seats'] : [];
        $fare  = is_array($in['fare'] ?? null) ? $in['fare'] : [];
        $pay   = is_array($in['pay'] ?? null) ? $in['pay'] : [];
        $given = is_array($in['given'] ?? null) ? $in['given'] : [];
        $recv  = is_array($in['received'] ?? null) ? $in['received'] : [];
        $man   = is_array($in['manual'] ?? null) ? $in['manual'] : [];
        $isMan = static fn(string $k): bool => in_array($k, $man, true) || (($man[$k] ?? false) === true);

        $bus = strtoupper(self::txt($in['bus'] ?? '', 16));
        if ($bus !== '' && self::busByCode($bus) === null) {
            $bus = '';
        }

        $s = [];
        foreach (['reserved', 'online', 'offline', 'sleeper', 'seater', 'total'] as $k) {
            $s[$k] = self::num($g($seats, $k), self::MAX_PAX);
        }
        /* cc2b (owner 2 Dec 2026, latest sheet): no Sleeper / Seater boxes any more -
           TOTAL PAX = Reserved + Online + Offline (the demo: 4 + 10 + 18 = 32) */
        $autoTotal = ($s['reserved'] !== null || $s['online'] !== null || $s['offline'] !== null)
            ? self::z($s['reserved']) + self::z($s['online']) + self::z($s['offline']) : null;
        $s['sleeper'] = null;
        $s['seater']  = null;
        if (!$isMan('seats.total') || $s['total'] === null) {
            $s['total'] = $autoTotal;
        }

        $f = [];
        foreach (['pax', 'rate', 'gross', 'discount'] as $k) {
            $f[$k] = self::num($g($fare, $k), $k === 'pax' ? (float) self::MAX_PAX : self::MAX_AMOUNT);
        }
        if (!$isMan('fare.pax') || $f['pax'] === null) {
            $f['pax'] = $s['total'];
        }
        if (!$isMan('fare.gross') || $f['gross'] === null) {
            $f['gross'] = ($f['pax'] !== null && $f['rate'] !== null) ? round($f['pax'] * $f['rate'], 2) : $f['gross'];
        }
        $f['net'] = ($f['gross'] !== null || $f['discount'] !== null) ? round(self::z($f['gross']) - self::z($f['discount']), 2) : null;

        /* cc2: the new sheet has ONE "Expense / खर्च" column - an old type + detail pair reads as
           "type – detail"; used lines move up, and more than 6 fold into the last as "अन्य · Others". */
        $used = [];
        $rows = is_array($in['exp'] ?? null) ? array_values($in['exp']) : [];
        foreach (array_slice($rows, 0, 40) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $t  = self::txt($r['type'] ?? '', 40);
            $dt = self::txt($r['detail'] ?? '', 120);
            $label = $t !== '' && $dt !== '' && $t !== $dt ? $t . ' – ' . $dt : ($t !== '' ? $t : $dt);
            $a = self::num($r['amount'] ?? null);
            if ($label !== '' || $a !== null) {
                $used[] = ['type' => '', 'detail' => mb_substr($label, 0, 120), 'amount' => $a];
            }
        }
        if (count($used) > self::EXP_ROWS) {
            $rest = array_slice($used, self::EXP_ROWS - 1);
            $used = array_slice($used, 0, self::EXP_ROWS - 1);
            $used[] = ['type' => '', 'detail' => 'अन्य · Others (' . count($rest) . ')',
                'amount' => round(array_sum(array_map(static fn(array $x): float => (float) ($x['amount'] ?? 0), $rest)), 2)];
        }
        $exp = [];
        $expTot = 0.0;
        $anyExp = false;
        for ($i = 0; $i < self::EXP_ROWS; $i++) {
            $r = $used[$i] ?? ['type' => '', 'detail' => '', 'amount' => null];
            $exp[] = $r;
            if ($r['amount'] !== null) {
                $expTot += $r['amount'];
                $anyExp = true;
            }
        }

        $p = [];
        foreach (['cash', 'online', 'discount', 'expenses', 'handover'] as $k) {
            $p[$k] = self::num($g($pay, $k));
        }
        if (!$isMan('pay.discount') || $p['discount'] === null) {
            $p['discount'] = $f['discount'];
        }
        if (!$isMan('pay.expenses') || $p['expenses'] === null) {
            $p['expenses'] = $anyExp ? round($expTot, 2) : $p['expenses'];
        }
        $p['total'] = ($p['cash'] !== null || $p['online'] !== null) ? round(self::z($p['cash']) + self::z($p['online']), 2) : null;
        $p['left']  = ($p['cash'] !== null || $p['expenses'] !== null || $p['handover'] !== null)
            ? round(self::z($p['cash']) - self::z($p['expenses']) - self::z($p['handover']), 2) : null;

        $gv = ['name' => self::txt($g($given, 'name')), 'amount' => self::num($g($given, 'amount'))];
        $rv = ['name' => self::txt($g($recv, 'name')), 'amount' => self::num($g($recv, 'amount'))];
        if (!$isMan('given.amount') || $gv['amount'] === null) {
            $gv['amount'] = $p['handover'];
        }
        if (!$isMan('received.amount') || $rv['amount'] === null) {
            $rv['amount'] = $p['handover'];
        }

        $keepMan = [];
        foreach (['seats.total', 'fare.pax', 'fare.gross', 'pay.discount', 'pay.expenses', 'given.amount', 'received.amount'] as $k) {
            if ($isMan($k)) {
                $keepMan[] = $k;
            }
        }
        $date = (string) ($in['date'] ?? '');
        return [
            'counter_no'  => self::txt($in['counter_no'] ?? '', 20),
            'counter_mob' => self::txt($in['counter_mob'] ?? '', 24),
            'bus'         => $bus,
            'date'        => Security::isValidDate($date) ? $date : '',
            'bs'          => Security::isValidDate($date) ? self::bs($date) : self::txt($in['bs'] ?? '', 30),
            'route'       => self::txt($in['route'] ?? '', 60),
            'counter_name' => self::txt($in['counter_name'] ?? '', 60),
            'bus_no'      => self::txt($in['bus_no'] ?? '', 24),
            'driver'      => self::txt($in['driver'] ?? '', 60),
            'chalani_no'  => self::txt($in['chalani_no'] ?? '', 40),
            'seats'       => $s,
            'fare'        => $f,
            'exp'         => $exp,
            'exp_total'   => $anyExp ? round($expTot, 2) : null,
            'pay'         => $p,
            'given'       => $gv,
            'received'    => $rv,
            'filled_by'   => self::txt($in['filled_by'] ?? '', 80),
            'checked_by'  => self::txt($in['checked_by'] ?? '', 60),
            'note'        => self::txt($in['note'] ?? '', 200),
            'manual'      => $keepMan,
        ] + (($in['kind'] ?? '') === 'simple' ? ['kind' => 'simple'] : []);   // cs1: filled on the simple form
    }

    /** An empty form with the counter's printed facts (blank print, a new sheet). */
    public static function emptyData(string $desk = '', string $day = '', string $bus = ''): array
    {
        $d = self::desk($desk);
        $data = self::normalize(['bus' => $bus, 'date' => $day]);
        $data['counter_no']   = $d['no'];
        $data['counter_mob']  = $d['mobile'];
        $data['counter_name'] = $d['name'];
        if ($day === '') {
            $data['bs'] = '';
        }
        return $data;
    }

    /* =================================================================
     *  Auto-fill from the system
     * ================================================================= */

    /**
     * The system's figures for one counter + date (+ bus) as form data, for the counter to correct.
     * With a bus: that coach's run on the date (schedules.travel_date) and the tickets THIS counter
     * sold on it; without: the counter's whole day book (sold / taken that day). Expenses: the day
     * account's expense lines (+ bus costs paid from this drawer); handover: its handover lines.
     *
     * @return array{data:array<string,mixed>,hints:list<string>,schedule:?int}
     */
    public static function autofill(array $actor, string $day, ?string $desk, string $bus = ''): array
    {
        self::guard();
        if ($actor['kind'] === 'link' && !self::linkAutofillOn()) {
            throw new CounterFormError('लिंकबाट सिस्टम भराइ बन्द छ · Auto-fill through the link is off - type the figures.', 403, 'link_autofill');
        }
        $day  = self::dayFor($actor, $day);
        $key  = self::deskFor($actor, $desk);
        $info = self::desk($key);
        $b    = $bus !== '' ? self::busByCode($bus) : null;
        $hints = [];
        $in = [
            'counter_no' => $info['no'], 'counter_mob' => $info['mobile'], 'counter_name' => $info['name'],
            'date' => $day, 'bus' => $b['code'] ?? '', 'seats' => [], 'fare' => [], 'pay' => [], 'exp' => [], 'manual' => [],
        ];
        $sid = null;

        if ($b !== null) {
            $in['bus_no'] = $b['busNo'];
            $sched = $b['busId'] > 0 ? Database::fetch(
                "SELECT s.*, r.route_code, r.from_city, r.to_city, r.coach_type AS route_coach, r.crew_name,
                        COALESCE(d.full_name, d2.full_name) AS driver_name
                   FROM schedules s
                   JOIN routes r ON r.id = s.route_id
                   LEFT JOIN drivers d  ON d.id = s.driver_id
                   LEFT JOIN buses bu ON bu.id = s.bus_id
                   LEFT JOIN drivers d2 ON d2.id = bu.default_driver_id
                  WHERE s.bus_id = :b AND s.travel_date = :d AND COALESCE(s.status, '') <> 'cancelled'
                  ORDER BY s.id LIMIT 1", ['b' => $b['busId'], 'd' => $day]) : null;
            if ($sched === null) {
                $hints[] = 'यो मितिमा यो बसको यात्रा भेटिएन · No run of this bus on this date - only the counter and expenses are filled.';
            } else {
                $sid = (int) $sched['id'];
                $in['route']  = trim((string) $sched['from_city']) . ' → ' . trim((string) $sched['to_city']);
                $in['driver'] = trim((string) ($sched['driver_name'] ?? '')) !== '' ? trim((string) $sched['driver_name']) : trim((string) ($sched['crew_name'] ?? ''));
                try {
                    require_once INCLUDE_PATH . '/challanpng.php';
                    $in['chalani_no'] = ChallanPng::challanNo($sched);
                } catch (Throwable $e) {
                    $in['chalani_no'] = '';
                }
                $t = self::busSales($sid, $key);
                $in['seats'] = ['online' => $t['online'], 'offline' => $t['offline']];   // cc2b: online + offline = the run's pax
                $in['fare']  = ['rate' => $t['rate'], 'gross' => $t['gross'], 'discount' => $t['discount']];
                if ($t['gross'] !== null && $t['rate'] !== null && abs($t['gross'] - $t['pax'] * $t['rate']) > 0.009) {
                    $in['manual'][] = 'fare.gross';   // mixed fares: keep the real gross, not pax x one rate
                    $hints[] = 'भाडा फरक-फरक छ: जम्मा भाडा टिकटबाट राखियो · Fares differ: gross is the tickets\' real total.';
                }
                $in['pay'] = ['cash' => $t['cash'], 'online' => $t['online_money']];
            }
            $lines = self::dayLines($key, $day, $sid);
            $in['exp'] = $lines['exp'];
            $dayHand = self::dayLines($key, $day, null)['handover'];
            if ($dayHand > 0) {
                $hints[] = 'आजको जम्मा हस्तान्तरण ₹' . number_format($dayHand, 2) . ' (सबै बस) · Today\'s handover, all buses: ₹' . number_format($dayHand, 2)
                    . ' - write it on ONE sheet only.';
            }
        } else {
            $line = CounterBook::line($day, $key);
            $pax  = (int) ($line['pax'] ?? 0);
            $disc = round((float) ($line['discount'] ?? 0), 2);
            $inr  = round((float) ($line['inr'] ?? 0), 2);
            $in['seats'] = ['offline' => $pax];
            $in['fare']  = ['gross' => $inr + $disc > 0 ? round($inr + $disc, 2) : null, 'discount' => $disc > 0 ? $disc : null];
            $in['manual'][] = 'fare.gross';
            $in['pay']   = ['cash' => round((float) ($line['cash'] ?? 0), 2), 'online' => round((float) ($line['online'] ?? 0), 2)];
            $lines = self::dayLines($key, $day, null);
            $in['exp'] = $lines['exp'];
            $in['pay']['handover'] = $lines['handover'] > 0 ? $lines['handover'] : null;
            $hints[] = 'बस नछानी: पूरा दिनको बिक्री · No bus picked: the whole day\'s sales of this counter.';
        }
        if (count($in['exp']) > self::EXP_ROWS) {
            $rest = array_slice($in['exp'], self::EXP_ROWS - 1);
            $in['exp'] = array_slice($in['exp'], 0, self::EXP_ROWS - 1);
            $in['exp'][] = ['type' => 'अन्य · Others', 'detail' => count($rest) . ' खर्च · items', 'amount' => round(array_sum(array_column($rest, 'amount')), 2)];
        }
        if ($actor['kind'] === 'link') {
            Logger::audit('counterform.autofill', 'counter_forms', $key . '|' . $day, null, ['bus' => $in['bus'], 'ip' => Security::clientIp()], 'Counter form auto-fill via morning link');
        }
        return ['data' => self::normalize($in), 'hints' => $hints, 'schedule' => $sid];
    }

    /**
     * Tickets THIS counter sold on one run: pax split by who booked (a person at the desk = offline,
     * no seller = online), the most common fare, gross, discount, and their verified money.
     *
     * @return array{pax:int,online:int,offline:int,rate:?float,gross:?float,discount:?float,cash:float,online_money:float}
     */
    /** acct1: the money of one desk's tickets on one run (busSales), for DayAccount's system check. @return array{cash:float,online:float} */
    public static function busMoney(int $sid, string $key): array
    {
        $b = self::busSales($sid, $key);
        return ['cash' => (float) $b['cash'], 'online' => (float) $b['online_money']];
    }

    private static function busSales(int $sid, string $key): array
    {
        $hasStamp = CounterDesk::stampColumn();
        $codeExpr = $hasStamp ? "COALESCE(NULLIF(b.counter_code,''), ap.counter_code, '')" : "COALESCE(ap.counter_code, '')";
        $params   = ['s' => $sid];
        if (str_starts_with($key, 'AG:')) {
            $who = 'b.sold_by_admin_id = :a AND ' . $codeExpr . " = ''";
            $params['a'] = (int) substr($key, 3);
        } else {
            $who = $codeExpr . ' = :k';
            $params['k'] = $key;
        }
        $discParts = [];
        foreach (['coupon_discount', 'group_discount', 'return_discount', 'tier_discount'] as $dc) {
            if (CounterDesk::hasColumn('bookings', $dc)) {
                $discParts[] = 'GREATEST(COALESCE(b.' . $dc . ', 0), 0)';
            }
        }
        $disc = $discParts !== [] ? implode(' + ', $discParts) : '0';
        $rows = Database::fetchAll(
            "SELECT b.id, b.sold_by_admin_id, b.fare_per_seat, b.total_amount, ($disc) AS disc,
                    (SELECT COUNT(*) FROM booking_passengers bp WHERE bp.booking_id = b.id) AS pax,
                    (SELECT COUNT(*) FROM booking_seats bs2 WHERE bs2.booking_id = b.id AND bs2.schedule_id = :s2) AS seats
               FROM bookings b
               LEFT JOIN admin_profiles ap ON ap.admin_id = b.sold_by_admin_id
              WHERE b.status IN ('confirmed','completed')
                AND EXISTS (SELECT 1 FROM booking_seats bs WHERE bs.booking_id = b.id AND bs.schedule_id = :s)
                AND $who", $params + ['s2' => $sid]);
        $pax = 0; $on = 0; $off = 0; $gross = 0.0; $discount = 0.0; $fares = []; $ids = [];
        foreach ($rows as $r) {
            $n = max((int) $r['pax'], (int) $r['seats'], 1);
            $pax += $n;
            if ((int) ($r['sold_by_admin_id'] ?? 0) > 0) { $off += $n; } else { $on += $n; }
            $gross    += (float) $r['total_amount'] + (float) $r['disc'];
            $discount += (float) $r['disc'];
            $fk = number_format((float) $r['fare_per_seat'], 2, '.', '');
            if ((float) $r['fare_per_seat'] > 0) {
                $fares[$fk] = ($fares[$fk] ?? 0) + $n;
            }
            $ids[] = (int) $r['id'];
        }
        arsort($fares);
        $cash = 0.0; $online = 0.0;
        if ($ids !== []) {
            foreach (Database::fetchAll('SELECT method, COALESCE(SUM(amount), 0) AS amt FROM payments
                                          WHERE status = \'verified\' AND booking_id IN (' . implode(',', $ids) . ') GROUP BY method') as $p) {
                $m = strtolower((string) $p['method']);
                if ($m === 'cash' || $m === 'cod') { $cash += (float) $p['amt']; } else { $online += (float) $p['amt']; }
            }
        }
        return ['pax' => $pax, 'online' => $on, 'offline' => $off,
            'rate' => $fares !== [] ? (float) array_key_first($fares) : null,
            'gross' => $pax > 0 ? round($gross, 2) : null, 'discount' => $discount > 0 ? round($discount, 2) : null,
            'cash' => round($cash, 2), 'online_money' => round($online, 2)];
    }

    /**
     * The day account's lines for a desk-day (rupees): expenses (one row each, + bus costs this drawer
     * paid that no line points at) and the handover sum. With a schedule: only that run's bus costs.
     *
     * @return array{exp:list<array<string,mixed>>,handover:float}
     */
    private static function dayLines(string $key, string $day, ?int $sid): array
    {
        $exp = [];
        $hand = 0.0;
        try {
            foreach (Database::fetchAll(
                'SELECT kind, category, amount_inr, schedule_id, note, handover_to FROM counter_day_lines
                  WHERE desk_key = :k AND business_date = :d AND deleted_at IS NULL ORDER BY id', ['k' => $key, 'd' => $day]) as $l) {
                if ((string) $l['kind'] === 'handover') {
                    $hand += (float) $l['amount_inr'];
                    continue;
                }
                if ($sid !== null && (int) ($l['schedule_id'] ?? 0) > 0 && (int) $l['schedule_id'] !== $sid) {
                    continue;
                }
                $c = BranchCash::CATEGORIES[(string) $l['category']] ?? BranchCash::CATEGORIES['other'];
                $exp[] = ['type' => $c[1] . ' · ' . $c[2], 'detail' => (string) ($l['note'] ?? ''), 'amount' => round((float) $l['amount_inr'], 2)];
            }
            foreach (BranchCash::orphanTripCosts($key, $day) as $te) {
                if ($sid !== null && (int) ($te['schedule_id'] ?? 0) !== $sid) {
                    continue;
                }
                $cat = (string) ($te['category'] ?? 'other');
                $exp[] = ['type' => $cat, 'detail' => (string) ($te['note'] ?? ''), 'amount' => round((float) ($te['total'] ?? 0), 2)];
            }
        } catch (Throwable $e) {
            // the day account is not set up here: nothing to bring
        }
        return ['exp' => $exp, 'handover' => round($hand, 2)];
    }

    /* =================================================================
     *  Read
     * ================================================================= */

    /** @return array<string,mixed>|null */
    public static function get(int $id): ?array
    {
        $r = Database::fetch('SELECT f.*, a.full_name AS by_name, c.full_name AS checker_name, p.full_name AS approver_name
                                FROM counter_forms f
                                LEFT JOIN admins a ON a.id = COALESCE(f.updated_by, f.created_by)
                                LEFT JOIN admins c ON c.id = f.checked_by
                                LEFT JOIN admins p ON p.id = f.approved_by
                               WHERE f.id = :i AND f.deleted_at IS NULL', ['i' => $id]);
        if ($r === null) {
            return null;
        }
        $r['data'] = json_decode((string) $r['data'], true) ?: [];
        return $r;
    }

    /** One form as the page needs it (data + who / status). */
    public static function view(array $r): array
    {
        $st = (string) $r['status'];
        return [
            'id' => (int) $r['id'], 'day' => (string) $r['form_date'], 'desk' => (string) $r['desk_key'], 'bus' => (string) $r['bus_code'],
            'data' => $r['data'], 'version' => (int) $r['version'], 'status' => $st,
            'statusNe' => self::STATUS[$st][1] ?? $st, 'statusEn' => self::STATUS[$st][2] ?? $st,
            'filledBy' => (string) $r['filled_by'], 'via' => (string) $r['via'], 'source' => (string) $r['source'],
            'byName' => (string) ($r['by_name'] ?? ''), 'updatedAt' => (string) $r['updated_at'],
            'checkedBy' => (string) ($r['checker_name'] ?? ''), 'approvedBy' => (string) ($r['approver_name'] ?? ''),
            'pax' => (int) $r['pax'], 'cash' => (float) $r['cash'], 'online' => (float) $r['online'], 'net' => (float) $r['net_fare'],
            'expenses' => (float) $r['expenses'], 'handover' => (float) $r['handover'], 'left' => (float) $r['cash_left'],
        ];
    }

    /** Saved forms of a day (one desk, or all). @return list<array<string,mixed>> */
    public static function listDay(string $day, ?string $desk = null): array
    {
        $sql = 'SELECT f.*, a.full_name AS by_name, c.full_name AS checker_name, p.full_name AS approver_name
                  FROM counter_forms f
                  LEFT JOIN admins a ON a.id = COALESCE(f.updated_by, f.created_by)
                  LEFT JOIN admins c ON c.id = f.checked_by
                  LEFT JOIN admins p ON p.id = f.approved_by
                 WHERE f.form_date = :d AND f.deleted_at IS NULL';
        $p = ['d' => $day];
        if ($desk !== null) {
            $sql .= ' AND f.desk_key = :k';
            $p['k'] = $desk;
        }
        $out = [];
        foreach (Database::fetchAll($sql . ' ORDER BY f.desk_key, f.bus_code, f.id', $p) as $r) {
            $r['data'] = json_decode((string) $r['data'], true) ?: [];
            $out[] = self::view($r);
        }
        return $out;
    }

    /** May this actor open this saved form? (link: with the edit key the save answered) */
    public static function mayOpen(array $actor, array $row, string $editKey = ''): bool
    {
        if ($actor['kind'] === 'link') {
            return (string) $row['desk_key'] === $actor['desk'] && $editKey !== ''
                && hash_equals(self::editKey((int) $row['id'], (string) $row['desk_key']), $editKey)
                && (string) $row['form_date'] >= addDaysISO(todayISO(), -1);
        }
        if ($actor['office']) {
            return true;
        }
        return (string) $row['desk_key'] === CounterShift::dayKeyFor((int) $actor['id']);
    }

    /* =================================================================
     *  Write
     * ================================================================= */

    /**
     * Save one counter form (new, or an update of `id` at `version`). A repeated client_uuid answers
     * the form already saved. The filler's name is required.
     *
     * @param array<string,mixed> $in id?, version?, client_uuid?, desk?, edit?, source?, data{...}
     * @return array{form:array<string,mixed>,duplicate:bool,edit:string}
     */
    public static function save(array $actor, array $in): array
    {
        self::guard();
        $data = self::normalize(is_array($in['data'] ?? null) ? $in['data'] : []);
        if ($data['filled_by'] === '') {
            throw new CounterFormError('भर्नेको नाम लेख्नुहोस् · Write the name of the person filling the form.', 422, 'filled_by');
        }
        $day  = self::dayFor($actor, $data['date'] !== '' ? $data['date'] : todayISO());
        $data['date'] = $day;
        $data['bs']   = self::bs($day);
        $id   = (int) ($in['id'] ?? 0);
        $uuid = BranchCash::uuid($in['client_uuid'] ?? '');
        $src  = in_array(($in['source'] ?? ''), ['auto', 'manual'], true) ? (string) $in['source'] : 'manual';
        $by   = $actor['kind'] === 'admin' ? (int) $actor['id'] : null;
        $ip   = mb_substr(Security::clientIp(), 0, 45);

        if ($id > 0) {
            $row = Database::fetch('SELECT * FROM counter_forms WHERE id = :i AND deleted_at IS NULL', ['i' => $id]);
            if ($row === null || !self::mayOpen($actor, $row, (string) ($in['edit'] ?? ''))) {
                throw new CounterFormError('यो फारम खोल्न मिलेन · This form cannot be opened from here.', 404, 'form');
            }
            if ((string) $row['status'] === 'approved' || ((string) $row['status'] === 'checked' && !$actor['office'])) {
                throw new CounterFormError('अफिसले जाँचिसकेको फारम बदल्न मिल्दैन · The office has already checked this form - it is read-only.', 409, 'readonly');
            }
            if (isset($in['version']) && (int) $in['version'] !== (int) $row['version']) {
                throw new CounterFormError('अर्कोले यो फारम बदलिसक्यो - फेरि खोल्नुहोस् · Someone changed this form meanwhile - reopen it.', 409, 'version');
            }
            $key = (string) $row['desk_key'];
            if ($key !== self::deskFor($actor, $key)) {
                throw new CounterFormError('आफ्नै काउन्टरको मात्र · Your own counter only.', 403, 'scope');
            }
            $n = Database::query(
                'UPDATE counter_forms SET form_date = :d, bus_code = :bus, data = :data, pax = :pax, gross_fare = :g, discount = :di, net_fare = :n,
                        cash = :c, online = :o, expenses = :e, handover = :h, cash_left = :l, filled_by = :fb, source = :src,
                        updated_by = :ub, ip = :ip, version = version + 1
                  WHERE id = :i AND version = :v AND deleted_at IS NULL',
                self::cols($data) + ['d' => $day, 'bus' => $data['bus'], 'data' => self::json($data), 'fb' => $data['filled_by'], 'src' => $src,
                    'ub' => $by, 'ip' => $ip, 'i' => $id, 'v' => (int) $row['version']])->rowCount();
            if ($n !== 1) {
                throw new CounterFormError('अर्कोले यो फारम बदलिसक्यो - फेरि खोल्नुहोस् · Someone changed this form meanwhile - reopen it.', 409, 'version');
            }
            Logger::audit('counterform.update', 'counter_forms', (string) $id, null, ['desk' => $key, 'day' => $day, 'via' => $actor['kind']],
                'Counter form updated' . ($by ? ' by admin #' . $by : ' via morning link'));
            $view = self::view(self::get($id));
            self::waHook('form', $view, $actor, $row);   // acct1 (owner 1 Dec): the office hears a money change on WhatsApp
            return ['form' => $view, 'duplicate' => false, 'edit' => self::editKey($id, $key)];
        }

        $key = self::deskFor($actor, (string) ($in['desk'] ?? ''));
        if ($uuid !== null) {
            $dup = Database::fetch('SELECT id, desk_key FROM counter_forms WHERE client_uuid = :u', ['u' => $uuid]);
            if ($dup !== null) {
                if ((string) $dup['desk_key'] !== $key) {
                    throw new CounterFormError('यो फारम अर्को काउन्टरको हो · This form belongs to another counter.', 409, 'uuid');
                }
                return ['form' => self::view(self::get((int) $dup['id'])), 'duplicate' => true, 'edit' => self::editKey((int) $dup['id'], $key)];
            }
        }
        Database::query(
            'INSERT INTO counter_forms (form_date, desk_key, bus_code, schedule_id, data, pax, gross_fare, discount, net_fare, cash, online,
                    expenses, handover, cash_left, filled_by, via, source, created_by, updated_by, status, client_uuid, ip)
             VALUES (:d, :k, :bus, :sid, :data, :pax, :g, :di, :n, :c, :o, :e, :h, :l, :fb, :via, :src, :cb, :ub, \'saved\', :u, :ip)',
            self::cols($data) + ['d' => $day, 'k' => $key, 'bus' => $data['bus'], 'sid' => ($s = (int) ($in['schedule_id'] ?? 0)) > 0 ? $s : null,
                'data' => self::json($data), 'fb' => $data['filled_by'], 'via' => $actor['kind'] === 'link' ? 'link' : 'login', 'src' => $src,
                'cb' => $by, 'ub' => $by, 'u' => $uuid, 'ip' => $ip]);
        $newId = (int) Database::pdo()->lastInsertId();
        Logger::audit('counterform.save', 'counter_forms', (string) $newId, null, ['desk' => $key, 'day' => $day, 'bus' => $data['bus'], 'via' => $actor['kind']],
            'Counter form saved' . ($by ? ' by admin #' . $by : ' via morning link'));
        $view = self::view(self::get($newId));
        self::waHook('form', $view, $actor, null);   // acct1 (owner 1 Dec): office WhatsApp + the filler's receipt
        return ['form' => $view, 'duplicate' => false, 'edit' => self::editKey($newId, $key)];
    }

    /** @return array<string,mixed> the money columns */
    private static function cols(array $data): array
    {
        return [
            'pax' => (int) round(self::z($data['fare']['pax'] ?? null)), 'g' => self::z($data['fare']['gross'] ?? null),
            'di' => self::z($data['pay']['discount'] ?? null), 'n' => self::z($data['fare']['net'] ?? null),
            'c' => self::z($data['pay']['cash'] ?? null), 'o' => self::z($data['pay']['online'] ?? null),
            'e' => self::z($data['pay']['expenses'] ?? null), 'h' => self::z($data['pay']['handover'] ?? null),
            'l' => self::z($data['pay']['left'] ?? null),
        ];
    }

    private static function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Soft-delete a form: its own counter (not yet checked) or the office. */
    public static function remove(array $actor, int $id, string $editKey = ''): void
    {
        self::guard();
        $row = Database::fetch('SELECT * FROM counter_forms WHERE id = :i AND deleted_at IS NULL', ['i' => $id]);
        if ($row === null || !self::mayOpen($actor, $row, $editKey)) {
            throw new CounterFormError('यो फारम भेटिएन · Form not found.', 404, 'form');
        }
        if ((string) $row['status'] !== 'saved' && !($actor['admin'] !== null && BranchCash::mayCheck($actor['admin']))) {
            throw new CounterFormError('अफिसले जाँचिसकेको फारम हटाउन मिल्दैन · A checked form cannot be removed.', 409, 'readonly');
        }
        Database::query('UPDATE counter_forms SET deleted_at = NOW(), updated_by = :b WHERE id = :i', ['b' => $actor['id'] ?: null, 'i' => $id]);
        Logger::audit('counterform.remove', 'counter_forms', (string) $id, null, ['desk' => $row['desk_key'], 'day' => $row['form_date']], 'Counter form removed');
    }

    /* =================================================================
     *  Head office daily collection report
     * ================================================================= */

    /** @return array<string,mixed>|null */
    public static function hoRow(string $day, string $bus): ?array
    {
        $r = Database::fetch('SELECT h.*, a.full_name AS preparer_name, c.full_name AS checker_name, p.full_name AS approver_name
                                FROM counter_ho_reports h
                                LEFT JOIN admins a ON a.id = h.prepared_by
                                LEFT JOIN admins c ON c.id = h.checked_by
                                LEFT JOIN admins p ON p.id = h.approved_by
                               WHERE h.report_date = :d AND h.bus_code = :b', ['d' => $day, 'b' => $bus]);
        if ($r !== null) {
            $r['data'] = json_decode((string) $r['data'], true) ?: [];
        }
        return $r;
    }

    /**
     * The HO table from the saved counter forms of the day (+ bus): one row per counter in the owner's
     * order, then any other counter that filed, padded to 7 rows; location boxes = counters with pax.
     *
     * @return array<string,mixed> HO data (same shape the page saves)
     */
    public static function hoFromForms(string $day, string $bus = ''): array
    {
        $agg = [];
        $forms = 0;
        $driver = '';
        $busNo = '';
        $route = '';
        foreach (self::listDay($day) as $f) {
            if ($bus !== '' && $f['bus'] !== $bus) {
                continue;
            }
            if (self::currencyOf((string) $f['desk']) === 'NPR') {
                continue;   // cs1: a Nepal counter's रू is its own account (mainHisab 'NP'), never added to the ₹ sheet
            }
            $forms++;
            $k = $f['desk'];
            $agg[$k] ??= ['pax' => 0.0, 'cash' => 0.0, 'online' => 0.0, 'discount' => 0.0, 'expenses' => 0.0, 'handover' => 0.0, 'n' => 0];
            $d = $f['data'];
            $agg[$k]['pax']      += self::z(isset($d['fare']['pax']) ? (float) $d['fare']['pax'] : null);
            $agg[$k]['cash']     += $f['cash'];
            $agg[$k]['online']   += $f['online'];
            $agg[$k]['discount'] += self::z(isset($d['pay']['discount']) ? (float) $d['pay']['discount'] : null);
            $agg[$k]['expenses'] += $f['expenses'];
            $agg[$k]['handover'] += $f['handover'];
            $agg[$k]['n']++;
            $driver = $driver !== '' ? $driver : (string) ($d['driver'] ?? '');
            $busNo  = $busNo !== '' ? $busNo : (string) ($d['bus_no'] ?? '');
            $route  = $route !== '' ? $route : (string) ($d['route'] ?? '');
        }
        $keys = self::hoDesks();
        foreach (array_keys($agg) as $k) {
            if (!in_array($k, $keys, true)) {
                $keys[] = $k;
            }
        }
        $rows = [];
        foreach ($keys as $k) {
            $a = $agg[$k] ?? null;
            $info = self::desk($k);
            $rows[] = [
                'desk' => $k, 'name' => self::hoName($k), 'phone' => self::paren(self::shortPhone($info['mobile'] !== '' ? $info['mobile'] : (self::DEFAULT_DESKS[$k][1] ?? ''))),
                'forms' => $a['n'] ?? 0,
                'pax' => $a !== null ? round($a['pax'], 2) : null, 'cash' => $a !== null ? round($a['cash'], 2) : null,
                'online' => $a !== null ? round($a['online'], 2) : null, 'discount' => $a !== null ? round($a['discount'], 2) : null,
                'expenses' => $a !== null ? round($a['expenses'], 2) : null, 'handover' => $a !== null ? round($a['handover'], 2) : null,
            ];
        }
        $locs = [];
        foreach ($rows as $r) {
            if (($r['pax'] ?? 0) > 0 && count($locs) < self::LOC_BOXES) {
                $locs[] = ['name' => $r['name'], 'pax' => $r['pax']];
            }
        }
        $b = $bus !== '' ? self::busByCode($bus) : null;
        return self::hoNormalize([
            'date' => $day, 'bus' => $bus, 'bus_no' => $busNo !== '' ? $busNo : (string) ($b['busNo'] ?? ''),
            'route' => $route !== '' ? $route : 'Gujarat → Nepal', 'driver' => $driver, 'rows' => $rows, 'locs' => $locs, 'forms' => $forms,
        ]);
    }

    /**
     * cs1 (owner 3 Dec 2026: "एक काउन्टरले भरेपछि अटोमेटिक मुख्य हिसाबमा जोडियोस्, २ वटा हिसाब"):
     * the day's saved forms summed per counter, in TWO accounts that are never added together -
     * 'IN' (₹, India counters) and 'NP' (रू, Nepal counters). Each: rows + tot.
     *
     * @return array{IN:array{cur:string,rows:list<array<string,mixed>>,tot:array<string,float|int>},NP:array{cur:string,rows:list<array<string,mixed>>,tot:array<string,float|int>}}
     */
    public static function mainHisab(string $day): array
    {
        $blank = static fn(): array => ['forms' => 0, 'pax' => 0, 'cash' => 0.0, 'online' => 0.0, 'expenses' => 0.0, 'handover' => 0.0, 'left' => 0.0];
        $out = ['IN' => ['cur' => 'INR', 'rows' => [], 'tot' => $blank()], 'NP' => ['cur' => 'NPR', 'rows' => [], 'tot' => $blank()]];
        $by = [];
        foreach (self::ready() ? self::listDay($day) : [] as $f) {
            $k = (string) $f['desk'];
            $acct = self::currencyOf($k) === 'NPR' ? 'NP' : 'IN';
            $by[$acct][$k] ??= ['desk' => $k, 'name' => self::hoName($k), 'by' => []] + $blank();
            $r = &$by[$acct][$k];
            $r['forms']++;
            $r['pax'] += (int) $f['pax'];
            foreach (['cash', 'online', 'expenses', 'handover', 'left'] as $m) {
                $r[$m] = round($r[$m] + (float) $f[$m], 2);
            }
            if (trim((string) $f['filledBy']) !== '' && !in_array($f['filledBy'], $r['by'], true)) {
                $r['by'][] = (string) $f['filledBy'];
            }
            unset($r);
        }
        foreach ($by as $acct => $rows) {
            foreach ($rows as $r) {
                $r['total'] = round($r['cash'] + $r['online'], 2);
                $out[$acct]['rows'][] = $r;
                foreach (['forms', 'pax', 'cash', 'online', 'expenses', 'handover', 'left'] as $m) {
                    $out[$acct]['tot'][$m] = is_int($out[$acct]['tot'][$m]) ? $out[$acct]['tot'][$m] + (int) $r[$m] : round($out[$acct]['tot'][$m] + $r[$m], 2);
                }
            }
        }
        foreach ($out as $acct => $a) {
            $out[$acct]['tot']['total'] = round($a['tot']['cash'] + $a['tot']['online'], 2);
        }
        return $out;
    }

    /** The blank HO sheet: the counter names and phones printed, no figure. */
    public static function hoBlank(): array
    {
        $rows = [];
        foreach (self::hoDesks() as $k) {
            $info = self::desk($k);
            $rows[] = ['desk' => $k, 'name' => self::hoName($k),
                'phone' => self::paren(self::shortPhone($info['mobile'] !== '' ? $info['mobile'] : (self::DEFAULT_DESKS[$k][1] ?? ''))), 'forms' => 1];
        }
        return self::hoNormalize(['rows' => $rows, 'route' => 'Gujarat → Nepal']);
    }

    /**
     * The HO report's canonical data: rows cleaned, every total computed again.
     *   row total   = cash + online (the row's collection)
     *   collection  = total cash + total online
     *   expenses    = counters' expenses + HO / en-route extra expenses
     *   remaining   = collection - expenses - handover      (the owner's printed formula)
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public static function hoNormalize(array $in): array
    {
        $date = (string) ($in['date'] ?? '');
        $bus  = strtoupper(self::txt($in['bus'] ?? '', 16));
        if ($bus !== '' && self::busByCode($bus) === null) {
            $bus = '';
        }
        $rows = [];
        $tot  = ['pax' => null, 'cash' => null, 'online' => null, 'discount' => null, 'expenses' => null, 'handover' => null, 'total' => null];
        $add  = static function (?float $acc, ?float $v): ?float {
            return $v === null ? $acc : round(($acc ?? 0.0) + $v, 2);
        };
        $inRows = is_array($in['rows'] ?? null) ? array_values($in['rows']) : [];
        foreach (array_slice($inRows, 0, 20) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $row = ['desk' => self::cleanKey($r['desk'] ?? ''), 'name' => self::txt($r['name'] ?? '', 40), 'phone' => self::txt($r['phone'] ?? '', 20),
                'forms' => max(0, (int) ($r['forms'] ?? 0))];
            foreach (['pax', 'cash', 'online', 'discount', 'expenses', 'handover'] as $k) {
                $row[$k] = self::num($r[$k] ?? null, $k === 'pax' ? (float) self::MAX_PAX : self::MAX_AMOUNT);
                $tot[$k] = $add($tot[$k], $row[$k]);
            }
            $row['total'] = ($row['cash'] !== null || $row['online'] !== null) ? round(self::z($row['cash']) + self::z($row['online']), 2) : null;
            $tot['total'] = $add($tot['total'], $row['total']);
            $rows[] = $row;
        }
        while (count($rows) < self::HO_MIN_ROWS) {
            $rows[] = ['desk' => '', 'name' => '', 'phone' => '', 'forms' => 0, 'pax' => null, 'cash' => null, 'online' => null,
                'discount' => null, 'expenses' => null, 'handover' => null, 'total' => null];
        }
        /* cc2: "PASSENGERS BY LOCATION" = the first six counter rows' pax; TOTAL PAX = the table's pax */
        $locs = [];
        foreach (array_slice($rows, 0, self::LOC_BOXES) as $r) {
            $locs[] = ['name' => self::locName($r['name']), 'pax' => $r['pax']];
        }
        $locTot = $tot['pax'];
        $extra = [];
        $extraTot = null;
        $inEx = is_array($in['extra'] ?? null) ? array_values($in['extra']) : [];
        for ($i = 0; $i < self::HO_EXP_ROWS; $i++) {
            $e = is_array($inEx[$i] ?? null) ? $inEx[$i] : [];
            $a = self::num($e['amount'] ?? null);
            $t = self::txt($e['type'] ?? '', 60);
            $w = self::txt($e['where'] ?? '', 40);
            if ($w !== '' && $t !== '' && !str_contains($t, $w)) {
                $t = mb_substr($t . ' (' . $w . ')', 0, 60);   // the old "Where" column folds into the label
            } elseif ($t === '') {
                $t = $w;
            }
            $extra[] = ['type' => $t, 'where' => '', 'by' => self::txt($e['by'] ?? '', 40), 'amount' => $a];
            $extraTot = $add($extraTot, $a);
        }
        $person = static function (mixed $p): array {
            $p = is_array($p) ? $p : [];
            return ['name' => self::txt($p['name'] ?? '', 80), 'amount' => self::num($p['amount'] ?? null)];
        };
        $coll = ($tot['cash'] !== null || $tot['online'] !== null) ? round(self::z($tot['cash']) + self::z($tot['online']), 2) : null;
        $expAll = ($tot['expenses'] !== null || $extraTot !== null) ? round(self::z($tot['expenses']) + self::z($extraTot), 2) : null;
        $remain = ($coll !== null || $expAll !== null || $tot['handover'] !== null)
            ? round(self::z($coll) - self::z($expAll) - self::z($tot['handover']), 2) : null;
        $sig = is_array($in['sign'] ?? null) ? $in['sign'] : [];
        return [
            'date' => Security::isValidDate($date) ? $date : '', 'bs' => Security::isValidDate($date) ? self::bs($date) : '',
            'bus' => $bus, 'bus_no' => self::txt($in['bus_no'] ?? '', 24), 'route' => self::txt($in['route'] ?? '', 60), 'driver' => self::txt($in['driver'] ?? '', 60),
            'rows' => $rows, 'tot' => $tot, 'locs' => $locs, 'loc_total' => $locTot, 'extra' => $extra, 'extra_total' => $extraTot,
            'sum' => ['cash' => $tot['cash'], 'online' => $tot['online'], 'collection' => $coll, 'discount' => $tot['discount'],
                'expenses' => $expAll, 'handover' => $tot['handover'], 'remaining' => $remain],
            'sign' => ['prepared' => self::txt($sig['prepared'] ?? '', 60), 'prepared_amount' => self::num($sig['prepared_amount'] ?? null),
                'checked' => self::txt($sig['checked'] ?? '', 60), 'approved' => self::txt($sig['approved'] ?? '', 60)],
            'given' => $person($in['given'] ?? null), 'received' => $person($in['received'] ?? null),
            'forms' => max(0, (int) ($in['forms'] ?? 0)),
        ];
    }

    /** "Mehsana HO" -> "Mehsana" for the location boxes. */
    public static function locName(string $name): string
    {
        return trim((string) preg_replace('/\s*(Counter|HO)$/i', '', trim($name)));
    }

    /* =================================================================
     *  cc2: the owner's DEMO sheets ("नमूना - यसरी भर्नुहोस्"), the figures of his PDFs
     * ================================================================= */

    /** @return array<string,mixed> */
    public static function demoCounter(): array
    {
        $bus = self::buses()[0]['code'] ?? 'JAE-01';
        return self::normalize([
            'bus' => $bus, 'date' => '2026-12-02', 'counter_no' => 'AMD', 'counter_name' => 'AMD Counter', 'counter_mob' => '91570 01507',
            'bus_no' => 'GJ 02 XX 1234', 'driver' => 'राम बहादुर', 'chalani_no' => '1021 – 1052',
            'seats' => ['reserved' => 4, 'online' => 10, 'offline' => 18],
            'fare' => ['rate' => 3500, 'discount' => 2000],
            'exp' => [['detail' => 'चिया / नास्ता', 'amount' => 300], ['detail' => 'Auto भाडा', 'amount' => 200],
                ['detail' => 'टिकट Print', 'amount' => 150], ['detail' => 'Mobile Recharge', 'amount' => 250]],
            'pay' => ['cash' => 70000, 'online' => 40000, 'handover' => 65000],
            'given' => ['name' => 'सुरेश थापा (AMD)'], 'received' => ['name' => 'दिलिप सुनार (HO)'],
            'filled_by' => 'S.Thapa', 'checked_by' => 'Dileep',
        ]);
    }

    /** @return array<string,mixed> */
    public static function demoHo(): array
    {
        $fig = [
            'AMD' => [32, 70000, 40000, 900, 65000], 'MSA' => [8, 18000, 10000, 300, null], 'SRT' => [6, 12000, 9000, 200, 10000],
            'RJT' => [4, 9000, 5000, null, 8000], 'BRD' => [5, 10500, 7000, 150, 9000], 'EMB' => [3, 7000, 3500, 100, 6000],
        ];
        $rows = [];
        foreach ($fig as $k => [$pax, $cash, $online, $exp, $ho]) {
            $rows[] = ['desk' => $k, 'name' => self::hoName($k), 'forms' => 1, 'pax' => $pax, 'cash' => $cash, 'online' => $online,
                'expenses' => $exp, 'handover' => $ho];
        }
        return self::hoNormalize([
            'date' => '2026-12-02', 'bus_no' => 'GJ 02 XX 1234', 'driver' => 'राम बहादुर', 'rows' => $rows,
            'extra' => [['type' => 'Toll Tax (बाटोमा)', 'by' => 'राम बहादुर (Driver)', 'amount' => 1200],
                ['type' => 'Staff खाना', 'by' => 'Head Office', 'amount' => 800]],
            'given' => ['name' => 'सुरेश थापा (AMD)', 'amount' => 65000], 'received' => ['name' => 'दिलिप सुनार (HO)', 'amount' => 65000],
            'sign' => ['prepared' => 'Dileep', 'checked' => 'Accounts', 'approved' => 'Sher B.'],
        ]);
    }

    /**
     * The report as the page opens it: the saved one (with who / status), else a fresh one from the forms.
     *
     * @return array<string,mixed>
     */
    public static function hoState(string $day, string $bus = ''): array
    {
        $row = self::ready() ? self::hoRow($day, $bus) : null;
        $fresh = self::ready() ? self::hoFromForms($day, $bus) : self::hoNormalize(['date' => $day, 'bus' => $bus]);
        $data = $row !== null ? self::hoNormalize(array_merge($row['data'], ['date' => $day, 'bus' => $bus])) : $fresh;
        $st = $row !== null ? (string) $row['status'] : 'none';
        return [
            'day' => $day, 'bus' => $bus, 'data' => $data, 'fresh' => $fresh, 'saved' => $row !== null,
            'formsChanged' => $row !== null && json_encode($fresh['rows']) !== json_encode(self::hoNormalize(['rows' => $row['data']['rows'] ?? []])['rows']),
            'status' => $st, 'statusNe' => self::STATUS[$st][1] ?? 'सुरु भएको छैन', 'statusEn' => self::STATUS[$st][2] ?? 'Not started',
            'version' => $row !== null ? (int) $row['version'] : 0,
            'preparedBy' => (int) ($row['prepared_by'] ?? 0), 'preparerName' => (string) ($row['preparer_name'] ?? ''),
            'checkerName' => (string) ($row['checker_name'] ?? ''), 'approverName' => (string) ($row['approver_name'] ?? ''),
            'checkedAt' => (string) ($row['checked_at'] ?? ''), 'approvedAt' => (string) ($row['approved_at'] ?? ''),
        ];
    }

    /** Save the HO report (prepare). An approved report is read-only. */
    public static function hoSave(array $admin, string $day, string $bus, array $in, ?int $version): array
    {
        self::guard();
        if (!BranchCash::mayViewBoard($admin)) {
            throw new CounterFormError('अफिसले मात्र · Head office only.', 403, 'role');
        }
        $day = Security::isValidDate($day) && $day <= todayISO() ? $day : todayISO();
        $data = self::hoNormalize(array_merge($in, ['date' => $day, 'bus' => strtoupper(trim($bus))]));
        $bus = $data['bus'];
        $me = (int) ($admin['id'] ?? 0);
        if ($data['sign']['prepared'] === '') {
            $data['sign']['prepared'] = trim((string) ($admin['full_name'] ?? $admin['username'] ?? ''));
        }
        $row = self::hoRow($day, $bus);
        if ($row === null) {
            Database::query('INSERT INTO counter_ho_reports (report_date, bus_code, data, extra_expenses, status, prepared_by, prepared_at)
                             VALUES (:d, :b, :data, :x, \'prepared\', :p, NOW())',
                ['d' => $day, 'b' => $bus, 'data' => self::json($data), 'x' => self::z($data['extra_total']), 'p' => $me]);
        } else {
            if ((string) $row['status'] === 'approved') {
                throw new CounterFormError('स्वीकृत रिपोर्ट बदल्न मिल्दैन · An approved report is read-only.', 409, 'readonly');
            }
            if ($version !== null && $version !== (int) $row['version']) {
                throw new CounterFormError('अर्कोले रिपोर्ट बदलिसक्यो - फेरि खोल्नुहोस् · Someone changed this report meanwhile - reopen it.', 409, 'version');
            }
            Database::query('UPDATE counter_ho_reports SET data = :data, extra_expenses = :x, status = \'prepared\', prepared_by = :p, prepared_at = NOW(),
                                    checked_by = NULL, checked_at = NULL, version = version + 1 WHERE id = :i',
                ['data' => self::json($data), 'x' => self::z($data['extra_total']), 'p' => $me, 'i' => (int) $row['id']]);
        }
        Logger::audit('counterform.ho_save', 'counter_ho_reports', $day . '|' . $bus, null, ['remaining' => $data['sum']['remaining']], 'HO collection report prepared by admin #' . $me);
        return self::hoState($day, $bus);
    }

    /** Check or approve the HO report (never the preparer); approve also locks the day's counter forms. */
    public static function hoMark(array $admin, string $day, string $bus, string $action, ?int $version): array
    {
        self::guard();
        if (!BranchCash::mayCheck($admin)) {
            throw new CounterFormError('जाँच्ने अधिकार छैन · Only the office checkers may check / approve.', 403, 'role');
        }
        if (!in_array($action, ['check', 'approve'], true)) {
            throw new CounterFormError('Unknown action.', 422, 'action');
        }
        $me  = (int) ($admin['id'] ?? 0);
        $row = Security::isValidDate($day) ? self::hoRow($day, strtoupper(trim($bus))) : null;
        if ($row === null) {
            throw new CounterFormError('पहिले रिपोर्ट सेभ गर्नुहोस् · Save the report first.', 404, 'none');
        }
        if ((int) $row['prepared_by'] === $me && (string) ($admin['role'] ?? '') !== 'superadmin') {
            throw new CounterFormError('तयार पार्नेले आफैं जाँच्न मिल्दैन · The person who prepared it cannot check it.', 403, 'maker');
        }
        if ($version !== null && $version !== (int) $row['version']) {
            throw new CounterFormError('अर्कोले रिपोर्ट बदलिसक्यो - फेरि खोल्नुहोस् · Someone changed this report meanwhile - reopen it.', 409, 'version');
        }
        if ((string) $row['status'] === 'approved') {
            throw new CounterFormError('पहिले नै स्वीकृत · Already approved.', 409, 'readonly');
        }
        $name = trim((string) ($admin['full_name'] ?? $admin['username'] ?? ''));
        $data = $row['data'];
        $data['sign'] = (is_array($data['sign'] ?? null) ? $data['sign'] : []);
        if ($action === 'check') {
            $data['sign']['checked'] = ($data['sign']['checked'] ?? '') !== '' ? $data['sign']['checked'] : $name;
            Database::query('UPDATE counter_ho_reports SET status = \'checked\', checked_by = :m, checked_at = NOW(), data = :data, version = version + 1 WHERE id = :i',
                ['m' => $me, 'data' => self::json($data), 'i' => (int) $row['id']]);
            $formSt = 'checked';
        } else {
            $data['sign']['approved'] = ($data['sign']['approved'] ?? '') !== '' ? $data['sign']['approved'] : $name;
            Database::query('UPDATE counter_ho_reports SET status = \'approved\', approved_by = :m, approved_at = NOW(),
                                    checked_by = COALESCE(checked_by, :m2), checked_at = COALESCE(checked_at, NOW()), data = :data, version = version + 1 WHERE id = :i',
                ['m' => $me, 'm2' => $me, 'data' => self::json($data), 'i' => (int) $row['id']]);
            $formSt = 'approved';
        }
        $busSql = (string) $row['bus_code'] !== '' ? ' AND bus_code = :b' : '';
        $p = ['d' => (string) $row['report_date'], 'm' => $me] + ((string) $row['bus_code'] !== '' ? ['b' => (string) $row['bus_code']] : []);
        Database::query(
            'UPDATE counter_forms SET status = \'' . $formSt . '\', ' . ($formSt === 'checked' ? 'checked_by = :m, checked_at = NOW()' : 'approved_by = :m, approved_at = NOW()')
            . ', version = version + 1 WHERE form_date = :d AND deleted_at IS NULL AND status <> \'approved\'' . $busSql, $p);
        Logger::audit('counterform.ho_' . $action, 'counter_ho_reports', $row['report_date'] . '|' . $row['bus_code'], null, [], 'HO collection report ' . $action . ' by admin #' . $me);
        $st = self::hoState((string) $row['report_date'], (string) $row['bus_code']);
        self::waHook($action, $st, ['kind' => 'admin', 'id' => $me, 'admin' => $admin], ['status' => (string) $row['status']]);   // acct1 (owner 1 Dec): preparer / counters / office on WhatsApp
        return $st;
    }

    /**
     * acct1 (owner 1 Dec 2026: "auto WhatsApp send"): the messages of a save / check / approve
     * (includes/dayaccount.php). Called after the write; never throws and never changes the form.
     */
    private static function waHook(string $what, array $view, array $actor, ?array $before): void
    {
        try {
            if ($view === [] || !is_file(INCLUDE_PATH . '/dayaccount.php')) {
                return;
            }
            require_once INCLUDE_PATH . '/dayaccount.php';
            if ($what === 'form') {
                DayAccount::onFormSaved($view, $actor, $before);
            } else {
                DayAccount::onHoMarked($view, $what, (array) ($actor['admin'] ?? []), (string) ($before['status'] ?? 'prepared'));
            }
        } catch (Throwable $e) {
            Logger::warning('counter form WhatsApp hook: ' . $e->getMessage());
        }
    }
}
