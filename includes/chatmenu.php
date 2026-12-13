<?php
/**
 * =====================================================================
 *  includes/chatmenu.php — SHG सहायक, the number-menu chatbot (cb1, 12 Dec 2026).
 *
 *  Owner ask (12 Dec 2026): "yo 2-3 ota chatbot halidinu VPS ma — ticket,
 *  customer lai patta hune dekhi hisab-kitab WhatsApp ma chalaune — ready to
 *  use banaideu", with a blueprint of a tap-a-number navigator: 1 book,
 *  2 fare, 3 timetable, 4 booking status, 5 where is the bus, 6 agent /
 *  helpline, 7 FAQ, 8 language, and for staff 9 हिसाब-किताब. 0 = back.
 *
 *  ONE engine, two doors:
 *    - the website chat  (api/chatbot.php -> 16-lazy.js "📋 मेनु")
 *    - WhatsApp          (WaBot::reply -> ChatMenu::whatsapp(), "0" / "सहायक")
 *
 *  No AI and no new books. Every answer is read live from what the site
 *  already sells with: QuickTicket::routes / Boarding stops / Fare::perSeatFor
 *  and Fare::board / Seats availability / WaLocal (timetable, seats left, bus
 *  position, refund, pay, agents) / RoutePages FAQ / TravelGuide / TravelHelp
 *  meal halts / HisabBot (read-only staff accounts). Booking is never made
 *  here: the last step opens the real booking card filled in (website) or
 *  hands the same sentence to the WhatsApp sale engine (WaBooking), so every
 *  seat, price and payment rule stays the one the checkout enforces.
 *
 *  Privacy: a booking's names, seats and ticket picture are shown only to
 *  the number that booked it (WhatsApp sender, or the mobile typed in the
 *  web chat matching the booking); anyone else gets the status only - the
 *  same rule as api/track.php and WaBot.
 *
 *  Switches: chatmenu_on (website), chatmenu_wa_on (WhatsApp). Tables:
 *  chatbot_sessions, chatbot_messages, chatbot_faq
 *  (database/upgrade-2026-12-12-cb1-chatbot.sql).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(404);
    exit;
}

require_once INCLUDE_PATH . '/fare.php';
require_once INCLUDE_PATH . '/boarding.php';

final class ChatMenu
{
    public const LANGS = ['ne', 'hi', 'en', 'gu'];

    /** A WhatsApp menu session is "open" this long after the last tap. */
    private const WA_OPEN_MIN = 30;

    /** Lookups of a booking number per session per hour (enumeration guard). */
    private const LOOKUP_MAX = 12;

    /** Words that (re)open the main menu on any door. */
    private const START = ['menu', 'main menu', 'start', 'restart', 'home', 'sahayak', 'sahayak menu', 'full menu', 'puro menu', 'pura menu',
        'मेनु', 'मेनू', 'मेन्यु', 'सहायक', 'पूरा मेनु', 'पुरा मेनु', 'મેનુ', 'hi', 'hello', 'helo', 'namaste', 'namaskar', 'नमस्ते', 'नमस्कार', 'નમસ્તે', '#'];

    /** On WhatsApp only these open the number menu ("menu" stays WaOrder's buttons). */
    private const WA_START = ['0', '०', 'sahayak', 'सहायक', 'full menu', 'पूरा मेनु', 'पुरा मेनु', 'puro menu', 'pura menu', 'sahayak menu', 'menu 0', 'मेनु ०', 'shg sahayak'];

    private const NUMWORDS = ['ek' => 1, 'one' => 1, 'एक' => 1, 'dui' => 2, 'do' => 2, 'two' => 2, 'दुई' => 2, 'दो' => 2,
        'tin' => 3, 'teen' => 3, 'three' => 3, 'तीन' => 3, 'char' => 4, 'chaar' => 4, 'four' => 4, 'चार' => 4,
        'panch' => 5, 'paanch' => 5, 'five' => 5, 'पाँच' => 5, 'पांच' => 5, 'chha' => 6, 'chhe' => 6, 'six' => 6, 'छ' => 6, 'छह' => 6,
        'sat' => 7, 'saat' => 7, 'seven' => 7, 'सात' => 7, 'aath' => 8, 'eight' => 8, 'आठ' => 8, 'nau' => 9, 'nine' => 9, 'नौ' => 9,
        'shunya' => 0, 'sunya' => 0, 'zero' => 0, 'back' => 0, 'pachhadi' => 0, 'pachadi' => 0, 'पछाडि' => 0, 'पीछे' => 0];

    /* =================================================================
     *  Switches + storage
     * ================================================================= */

    public static function webOn(): bool
    {
        return Settings::getBool('chatmenu_on', true) && self::ready();
    }

    public static function waOn(): bool
    {
        return Settings::getBool('chatmenu_wa_on', false) && self::ready();
    }

    /** The tables exist (the migration ran). Cached per request. */
    public static function ready(): bool
    {
        static $ok = null;
        if ($ok === null) {
            try {
                Database::scalar('SELECT 1 FROM chatbot_sessions LIMIT 1');
                $ok = true;
            } catch (Throwable $e) {
                $ok = false;
            }
        }
        return $ok;
    }

    /** @return array{s:string, d:array<string,mixed>, back:list<string>, lang:string, at:int, n:int} */
    public static function load(string $sid): array
    {
        $blank = ['s' => '', 'd' => [], 'back' => [], 'lang' => '', 'at' => 0, 'n' => 0];
        if ($sid === '' || !self::ready()) {
            return $blank;
        }
        try {
            $row = Database::fetch('SELECT lang, current_state, state_data, last_active, messages_count FROM chatbot_sessions WHERE session_id = :s LIMIT 1', ['s' => $sid]);
        } catch (Throwable $e) {
            return $blank;
        }
        if ($row === null) {
            return $blank;
        }
        $d = json_decode((string) ($row['state_data'] ?? ''), true);
        $d = is_array($d) ? $d : [];
        return [
            's'    => (string) ($row['current_state'] ?? ''),
            'd'    => is_array($d['d'] ?? null) ? $d['d'] : [],
            'back' => array_values(array_filter((array) ($d['back'] ?? []), 'is_string')),
            'lang' => in_array((string) $row['lang'], self::LANGS, true) ? (string) $row['lang'] : '',
            'at'   => (int) (strtotime((string) $row['last_active']) ?: 0),
            'n'    => (int) $row['messages_count'],
        ];
    }

    public static function save(string $sid, string $source, array $st, string $phone = '', int $adminId = 0): void
    {
        if ($sid === '' || !self::ready()) {
            return;
        }
        $json = json_encode(['d' => $st['d'] ?? [], 'back' => array_slice((array) ($st['back'] ?? []), -12)], JSON_UNESCAPED_UNICODE);
        try {
            Database::run(
                'INSERT INTO chatbot_sessions (session_id, admin_id, phone, lang, current_state, state_data, last_active, messages_count, source, created_at)
                 VALUES (:s, :a, :p, :l, :c, :j, NOW(), 1, :src, NOW())
                 ON DUPLICATE KEY UPDATE admin_id = VALUES(admin_id), phone = IF(VALUES(phone) <> \'\', VALUES(phone), phone), lang = VALUES(lang),
                     current_state = VALUES(current_state), state_data = VALUES(state_data), last_active = NOW(), messages_count = messages_count + 1',
                ['s' => $sid, 'a' => $adminId > 0 ? $adminId : null, 'p' => mb_substr($phone, 0, 20), 'l' => in_array((string) ($st['lang'] ?? ''), self::LANGS, true) ? $st['lang'] : 'ne',
                 'c' => mb_substr((string) ($st['s'] ?? ''), 0, 50), 'j' => $json, 'src' => $source === 'whatsapp' ? 'whatsapp' : 'web']
            );
        } catch (Throwable $e) {
            Logger::warning('ChatMenu save failed: ' . $e->getMessage(), [], 'ai');
        }
    }

    /** One line of the local usage log (no cost, no AI). Old rows go after 120 days. */
    public static function log(string $sid, string $dir, string $type, string $content, string $state): void
    {
        if ($sid === '' || !self::ready()) {
            return;
        }
        try {
            Database::run('INSERT INTO chatbot_messages (session_id, direction, message_type, content, state_at, created_at) VALUES (:s, :d, :t, :c, :st, NOW())',
                ['s' => $sid, 'd' => $dir === 'out' ? 'out' : 'in', 't' => in_array($type, ['text', 'button', 'booking', 'call', 'system'], true) ? $type : 'text',
                 'c' => mb_substr($content, 0, 1000), 'st' => mb_substr($state, 0, 50)]);
            if (random_int(1, 400) === 1) {
                Database::run('DELETE FROM chatbot_messages WHERE created_at < NOW() - INTERVAL 120 DAY LIMIT 5000');
                Database::run('DELETE FROM chatbot_sessions WHERE last_active < NOW() - INTERVAL 120 DAY LIMIT 5000');
            }
        } catch (Throwable $e) {
            // a lost log line never stops the answer
        }
    }

    /* =================================================================
     *  Doors
     * ================================================================= */

    /**
     * The website chat. $ctx = AiTools::whoIsWeb(). $input '' / '__open' = show where we are (or the main menu).
     *
     * @return array{ok:bool, state:string, lang:string, msgs:list<array<string,mixed>>, miss:bool, act:?array}
     */
    public static function web(array $ctx, string $sid, string $input, string $lang = ''): array
    {
        $st = self::load($sid);
        if ($lang !== '' && in_array($lang, self::LANGS, true) && ($st['lang'] === '' || $input === '__lang')) {
            $st['lang'] = $lang;
        }
        $c = self::ctxWeb($ctx);
        // a session left for more than 2 hours starts again at the main menu
        if ($st['s'] !== '' && $st['at'] > 0 && $st['at'] < time() - 7200) {
            $st['s'] = '';
            $st['back'] = [];
            $st['d'] = [];
        }
        $r = self::step($c, $st, $input);
        self::save($sid, 'web', $r['st'], $c['phone'], $c['adminId']);
        if ($input !== '' && $input !== '__open' && $input !== '__lang') {
            self::log($sid, 'in', ctype_digit($input) ? 'button' : 'text', $input, (string) $st['s']);
        }
        foreach ($r['msgs'] as $m) {
            self::log($sid, 'out', isset($r['act']) && $r['act'] !== null ? 'booking' : 'text', (string) ($m['text'] ?? ''), (string) $r['st']['s']);
        }
        return ['ok' => true, 'state' => (string) $r['st']['s'], 'lang' => self::langOf($r['st']), 'msgs' => $r['msgs'],
                'miss' => (bool) ($r['miss'] ?? false), 'act' => $r['act'] ?? null];
    }

    /**
     * WhatsApp. Returns null when the number menu has nothing to say (WaBot carries on as before);
     * ['text'] = the reply; ['pass'] = hand this sentence to the sale engine instead (booking step).
     *
     * @param array<string,mixed>|null $who AiTools::whoIs()
     * @return array{text?:string, pass?:string}|null
     */
    public static function whatsapp(string $fromRaw, string $senderDigits, string $body, ?array $who): ?array
    {
        if (!self::waOn() || $senderDigits === '') {
            return null;
        }
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 160) {
            return null;
        }
        $sid  = 'wa:' . $senderDigits;
        $low  = self::norm($body);
        $st   = self::load($sid);
        $open = $st['s'] !== '' && $st['s'] !== 'idle' && $st['at'] >= time() - self::WA_OPEN_MIN * 60;
        // "0" inside an open menu is "back", not a fresh start
        $start = in_array($low, self::WA_START, true) && !($open && self::num($low) === 0);
        if (!$open && !$start) {
            return null;
        }
        if ($open && !$start) {
            // inside the menu: a number / a short menu word is ours, anything else goes on to the normal bot
            $n = self::num($low);
            $expectsText = in_array($st['s'], ['book_date_typed', 'status_pnr', 'status_phone'], true);
            if ($n === null && !$expectsText && self::jump($low, 'customer') === '' && !in_array($low, self::START, true)) {
                $st['s'] = 'idle';
                self::save($sid, 'whatsapp', $st, $senderDigits);
                return null;
            }
        }
        if ($st['lang'] === '') {
            $st['lang'] = self::guessLang($body);
        }
        $c = self::ctxWa($fromRaw, $senderDigits, $who);
        $r = self::step($c, $st, $start ? '' : $body);
        self::log($sid, 'in', ctype_digit($low) ? 'button' : 'text', $body, (string) $st['s']);
        if (isset($r['pass']) && is_string($r['pass']) && $r['pass'] !== '') {
            $r['st']['s'] = 'idle';                         // the sale engine owns the next replies
            self::save($sid, 'whatsapp', $r['st'], $senderDigits, $c['adminId']);
            self::log($sid, 'out', 'booking', 'pass: ' . $r['pass'], 'book_ready');
            return ['pass' => $r['pass']];
        }
        if (!empty($r['miss'])) {
            $r['st']['s'] = 'idle';
            self::save($sid, 'whatsapp', $r['st'], $senderDigits, $c['adminId']);
            return null;
        }
        self::save($sid, 'whatsapp', $r['st'], $senderDigits, $c['adminId']);
        $text = self::waText($r['msgs'], self::langOf($r['st']));
        self::log($sid, 'out', 'text', $text, (string) $r['st']['s']);
        $ui = self::waUi($r['msgs'], self::langOf($r['st']));
        return $ui !== null ? ['text' => $text, 'ui' => $ui] : ['text' => $text];
    }

    /** The one line WaOrder's welcome menu adds, so people find the number menu. */
    public static function waHint(string $lang): string
    {
        return self::t($lang, '📋 पूरा मेनु (भाडा, समय, सोधपुछ, एजेन्ट, हिसाब) — लेख्नुहोस्: 0',
            '📋 पूरा मेनू (किराया, समय, सवाल, एजेंट, हिसाब) — लिखें: 0',
            '📋 Full menu (fares, timings, FAQ, agents, accounts) — write: 0',
            '📋 પૂરું મેનુ (ભાડું, સમય, પ્રશ્નો, એજન્ટ, હિસાબ) — લખો: 0');
    }

    /* =================================================================
     *  Who is asking
     * ================================================================= */

    /** @return array<string,mixed> */
    private static function ctxWeb(array $ctx): array
    {
        $role = (string) ($ctx['role'] ?? 'customer');
        return [
            'channel'  => 'web',
            'role'     => in_array($role, ['staff', 'admin'], true) ? $role : 'customer',
            'phone'    => normalisePhone((string) ($ctx['phone'] ?? '')),
            // a signed-in customer's own number (OTP) may see their own bookings without typing it
            'own'      => $role === 'customer' && !empty($ctx['verified']) && normalisePhone((string) ($ctx['phone'] ?? '')) !== '',
            'admin'    => is_array($ctx['admin'] ?? null) ? $ctx['admin'] : null,
            'adminId'  => (int) ($ctx['adminId'] ?? 0),
            'name'     => trim((string) ($ctx['name'] ?? '')),
            'from'     => '',
            'raw'      => $ctx,
        ];
    }

    /** @return array<string,mixed> */
    private static function ctxWa(string $fromRaw, string $digits, ?array $who): array
    {
        $role = is_array($who) ? (string) ($who['role'] ?? 'customer') : 'customer';
        $raw  = is_array($who) ? $who : ['role' => 'customer', 'adminId' => 0, 'scopeAdminId' => null, 'name' => '', 'phone' => $digits];
        $raw['phone'] = $digits;
        return [
            'channel'  => 'wa',
            'role'     => in_array($role, ['staff', 'admin'], true) ? $role : 'customer',
            'phone'    => $digits,
            'own'      => true,                          // the sender's own WhatsApp number
            'admin'    => is_array($who['admin'] ?? null) ? $who['admin'] : null,
            'adminId'  => (int) ($who['adminId'] ?? 0),
            'name'     => trim((string) ($who['name'] ?? '')),
            'from'     => $fromRaw,
            'raw'      => $raw,
        ];
    }

    /* =================================================================
     *  The state machine
     * ================================================================= */

    /**
     * @param array<string,mixed> $c ctxWeb / ctxWa
     * @param array<string,mixed> $st load()
     * @return array{st:array<string,mixed>, msgs:list<array<string,mixed>>, miss?:bool, act?:?array, pass?:string}
     */
    public static function step(array $c, array $st, string $input): array
    {
        $st['d']    = is_array($st['d'] ?? null) ? $st['d'] : [];
        $st['back'] = is_array($st['back'] ?? null) ? $st['back'] : [];
        $lang = self::langOf($st);
        $raw  = trim($input);
        $low  = self::norm($raw);

        // open / restart
        if ($raw === '' || $raw === '__open' || $raw === '__lang' || in_array($low, self::START, true)) {
            if ($raw === '__open' && $st['s'] !== '' && $st['s'] !== 'idle') {
                return ['st' => $st, 'msgs' => [self::screen($st['s'], $c, $st, $lang)]];
            }
            $st['s'] = 'main';
            $st['back'] = [];
            $st['d'] = [];
            $hello = $raw === '__lang' ? '' : self::greeting($c, $lang);
            return ['st' => $st, 'msgs' => [self::screen('main', $c, $st, $lang, $hello)]];
        }
        if ($st['s'] === '' || $st['s'] === 'idle') {
            $st['s'] = 'main';
        }

        // the screens that wait for typed text
        if (in_array($st['s'], ['book_date_typed', 'status_pnr', 'status_phone'], true) && self::num($low) !== 0) {
            return self::typed($c, $st, $raw, $lang);
        }

        $n = self::num($low);
        if ($n === 0) {
            $prev = array_pop($st['back']);
            $st['s'] = is_string($prev) && $prev !== '' ? $prev : 'main';
            return ['st' => $st, 'msgs' => [self::screen($st['s'], $c, $st, $lang)]];
        }
        if ($n === null) {
            // a PNR typed anywhere is a status question
            if (preg_match('/SHG[-\s]?\d{4}[-\s]?\d{2,6}/iu', $raw, $pm) === 1) {
                $st['d']['pnr'] = self::pnrNorm($pm[0]);
                return self::afterPnr($c, $st, $lang);
            }
            $j = mb_strlen($low) <= 24 ? self::jump($low, $c['role']) : '';
            if ($j !== '') {
                return self::go($c, $st, $j, $lang);
            }
            return ['st' => $st, 'msgs' => [], 'miss' => true];
        }
        return self::pick($c, $st, $n, $lang);
    }

    /** Move to a screen, remembering where we came from. */
    private static function go(array $c, array $st, string $to, string $lang, string $head = ''): array
    {
        if ($st['s'] !== $to && $st['s'] !== '') {
            $st['back'][] = $st['s'];
        }
        $st['s'] = $to;
        return ['st' => $st, 'msgs' => [self::screen($to, $c, $st, $lang, $head)]];
    }

    private static function again(array $c, array $st, string $lang, string $why = ''): array
    {
        $why = $why !== '' ? $why : self::t($lang, '🙏 माफ गर्नुहोस्, बुझिएन। कृपया तलको नम्बर थिच्नुहोस्।', '🙏 माफ़ कीजिए, समझ नहीं आया। कृपया नीचे का नंबर दबाइए।',
            '🙏 Sorry, I did not get that. Please tap a number below.', '🙏 માફ કરશો, સમજાયું નહીં. કૃપા કરી નીચેનો નંબર દબાવો.');
        return ['st' => $st, 'msgs' => [self::screen($st['s'], $c, $st, $lang, $why)]];
    }

    /** A number tapped on the current screen. */
    private static function pick(array $c, array $st, int $n, string $lang): array
    {
        $s = (string) $st['s'];
        switch ($s) {
            case 'main':
                $map = [1 => 'book_dir', 2 => 'fare', 3 => 'sched', 4 => 'status', 5 => 'track', 6 => 'help', 7 => 'faq', 8 => 'lang'];
                if ($n === 9 && self::hisabOn($c)) {
                    return self::go($c, $st, 'hisab', $lang);
                }
                if (isset($map[$n])) {
                    if ($n === 1) {
                        $st['d'] = [];
                        $dirs = self::dirs();
                        if (count($dirs) === 1) {
                            $st['d']['dir'] = $dirs[0];
                            return self::go($c, $st, 'book_board', $lang);
                        }
                    }
                    return self::go($c, $st, $map[$n], $lang);
                }
                return self::again($c, $st, $lang);

            case 'lang':
                $l = [1 => 'ne', 2 => 'hi', 3 => 'en', 4 => 'gu'][$n] ?? '';
                if ($l === '') {
                    return self::again($c, $st, $lang);
                }
                $st['lang'] = $l;
                $st['s'] = 'main';
                $st['back'] = [];
                return ['st' => $st, 'msgs' => [self::screen('main', $c, $st, $l, self::t($l, '✅ भाषा: नेपाली', '✅ भाषा: हिन्दी', '✅ Language: English', '✅ ભાષા: ગુજરાતી'))]];

            case 'book_dir':
                $dirs = self::dirs();
                if (!isset($dirs[$n - 1])) {
                    return self::again($c, $st, $lang);
                }
                $st['d'] = ['dir' => $dirs[$n - 1]];
                return self::go($c, $st, 'book_board', $lang);

            case 'book_board':
                $opts = self::boardOpts((string) ($st['d']['dir'] ?? ''));
                if (!isset($opts[$n - 1])) {
                    return self::again($c, $st, $lang);
                }
                $st['d']['rid']   = (int) $opts[$n - 1]['rid'];
                $st['d']['board'] = (string) $opts[$n - 1]['name'];
                $st['d']['btime'] = (string) ($opts[$n - 1]['time'] ?? '');
                $drops = self::dropOpts((int) $st['d']['rid']);
                if (count($drops) === 1) {
                    $st['d']['drop'] = (string) $drops[0]['name'];
                    return self::go($c, $st, 'book_date', $lang);
                }
                return self::go($c, $st, 'book_drop', $lang);

            case 'book_drop':
                $drops = self::dropOpts((int) ($st['d']['rid'] ?? 0));
                if (!isset($drops[$n - 1])) {
                    return self::again($c, $st, $lang);
                }
                $st['d']['drop'] = (string) $drops[$n - 1]['name'];
                return self::go($c, $st, 'book_date', $lang);

            case 'book_date':
                $days = self::dateOpts($st);
                if ($n === count($days) + 1) {
                    return self::go($c, $st, 'book_date_typed', $lang);
                }
                if (!isset($days[$n - 1])) {
                    return self::again($c, $st, $lang);
                }
                $st['d']['date'] = $days[$n - 1];
                return self::go($c, $st, 'book_pax', $lang);

            case 'book_pax':
                if ($n < 1 || $n > 6) {
                    return self::again($c, $st, $lang);
                }
                $st['d']['pax'] = $n;
                return self::go($c, $st, 'book_ready', $lang);

            case 'book_ready':
                if ($n === 1) {
                    $line = self::bookingLine($st['d']);
                    if ($line === '') {
                        return self::again($c, $st, $lang);
                    }
                    if ($c['channel'] === 'wa') {
                        return ['st' => $st, 'msgs' => [], 'pass' => $line];
                    }
                    $msg = ['text' => self::t($lang, '🎫 बुकिङ फाराम खोल्दैछु — सिट, नाम र मोबाइल भरेर भुक्तानी गर्नुहोस्।',
                        '🎫 बुकिंग फॉर्म खोल रहा हूँ — सीट, नाम और मोबाइल भरकर भुगतान कीजिए।',
                        '🎫 Opening the booking form — fill the seat, name and mobile, then pay.',
                        '🎫 બુકિંગ ફોર્મ ખોલું છું — સીટ, નામ અને મોબાઇલ ભરી ચુકવણી કરો.'),
                        'links' => [['label' => self::t($lang, '🎫 बुकिङ फाराम खोल्ने', '🎫 बुकिंग फॉर्म खोलें', '🎫 Open the booking form', '🎫 બુકિંગ ફોર્મ ખોલો'), 'fill' => $line]],
                        'buttons' => [['n' => '0', 'label' => self::t($lang, '← पछाडि', '← पीछे', '← Back', '← પાછળ')]]];
                    return ['st' => $st, 'msgs' => [$msg], 'act' => ['type' => 'fill', 'text' => $line]];
                }
                if ($n === 2) {
                    return self::go($c, $st, 'help', $lang);
                }
                if ($n === 3) {
                    // back to the date screen, as if we had just arrived there
                    while ($st['back'] !== [] && end($st['back']) !== 'book_date') {
                        array_pop($st['back']);
                    }
                    array_pop($st['back']);
                    $st['s'] = '';
                    return self::go($c, $st, 'book_date', $lang);
                }
                return self::again($c, $st, $lang);

            case 'fare':
            case 'sched':
            case 'seats':
                if ($n === 1) {
                    $st['d'] = [];
                    $dirs = self::dirs();
                    if (count($dirs) === 1) {
                        $st['d']['dir'] = $dirs[0];
                        return self::go($c, $st, 'book_board', $lang);
                    }
                    return self::go($c, $st, 'book_dir', $lang);
                }
                $to = ['fare' => [2 => 'sched', 3 => 'help'], 'sched' => [2 => 'seats', 3 => 'fare'], 'seats' => [2 => 'fare', 3 => 'help']][$s][$n] ?? '';
                return $to !== '' ? self::go($c, $st, $to, $lang) : self::again($c, $st, $lang);

            case 'status':
                $mine = $c['own'] ? self::ownTickets((string) $c['phone']) : [];
                if ($mine !== [] && isset($mine[$n - 1])) {
                    $st['d']['pnr'] = (string) $mine[$n - 1]['pnr'];
                    $st['d']['ok'] = 1;
                    return self::go($c, $st, 'status_res', $lang);
                }
                if ($n === count($mine) + 1) {
                    return self::go($c, $st, 'status_pnr', $lang);
                }
                return self::again($c, $st, $lang);

            case 'status_res':
                if ($n === 3) {
                    unset($st['d']['pnr'], $st['d']['ok']);
                    $st['s'] = '';                       // "back" from the next result still goes to where the look-up began
                    return self::go($c, $st, 'status_pnr', $lang);
                }
                if ($n === 1) {
                    return self::go($c, $st, 'track', $lang);
                }
                if ($n === 2) {
                    return self::go($c, $st, 'help', $lang);
                }
                return self::again($c, $st, $lang);

            case 'track':
                return $n === 1 ? self::go($c, $st, 'status', $lang) : ($n === 2 ? self::go($c, $st, 'help', $lang) : self::again($c, $st, $lang));

            case 'help':
                return $n === 1 ? self::go($c, $st, 'agents', $lang) : ($n === 2 ? self::go($c, $st, 'faq', $lang) : self::again($c, $st, $lang));

            case 'agents':
                // cb2: with the office's own list split by town, the numbers are the towns
                $towns = self::agentTowns();
                if ($towns !== []) {
                    if (!isset($towns[$n - 1])) {
                        return self::again($c, $st, $lang);
                    }
                    $st['d']['town'] = $towns[$n - 1];
                    return self::go($c, $st, 'agents_town', $lang);
                }
                return $n === 1 ? self::go($c, $st, 'help', $lang) : self::again($c, $st, $lang);

            case 'agents_town':
                return $n === 1 ? self::go($c, $st, 'help', $lang) : self::again($c, $st, $lang);

            case 'faq':
                $items = self::faqItems($lang);
                if (!isset($items[$n - 1])) {
                    return self::again($c, $st, $lang);
                }
                $st['d']['faq'] = (string) $items[$n - 1]['key'];
                return self::go($c, $st, 'faq_ans', $lang);

            case 'faq_ans':
                return $n === 1 ? self::go($c, $st, 'help', $lang) : self::again($c, $st, $lang);

            case 'hisab':
            case 'hisab_ans':
                if (!self::hisabOn($c)) {
                    return self::again($c, $st, $lang);
                }
                $keys = array_keys(HisabBot::BUTTONS);
                if ($n === count($keys) + 1) {
                    $st['d']['hday'] = empty($st['d']['hday']) ? 1 : 0;   // today <-> yesterday
                    $st['s'] = 'hisab';
                    return ['st' => $st, 'msgs' => [self::screen('hisab', $c, $st, $lang)]];
                }
                if (!isset($keys[$n - 1])) {
                    return self::again($c, $st, $lang);
                }
                $st['d']['hk'] = $keys[$n - 1];
                if ($s === 'hisab_ans') {
                    return ['st' => $st, 'msgs' => [self::screen('hisab_ans', $c, $st, $lang)]];
                }
                return self::go($c, $st, 'hisab_ans', $lang);
        }
        return self::again($c, $st, $lang);
    }

    /** Typed text on the screens that ask for it. */
    private static function typed(array $c, array $st, string $raw, string $lang): array
    {
        $s = (string) $st['s'];
        if ($s === 'book_date_typed') {
            $d = self::parseDate($raw);
            if ($d === '') {
                return self::again($c, $st, $lang, self::t($lang, '📅 मिति बुझिएन। यसरी लेख्नुहोस्: 20 Dec वा 20-12-2026',
                    '📅 तारीख समझ नहीं आई। ऐसे लिखें: 20 Dec या 20-12-2026', '📅 I could not read the date. Write it like: 20 Dec or 20-12-2026',
                    '📅 તારીખ સમજાઈ નહીં. આમ લખો: 20 Dec અથવા 20-12-2026'));
            }
            $st['d']['date'] = $d;
            $st['back'] = array_values(array_filter($st['back'], static fn($x): bool => $x !== 'book_date_typed'));
            $st['s'] = 'book_date';
            return self::go($c, $st, 'book_pax', $lang);
        }
        if ($s === 'status_pnr') {
            $p = self::pnrNorm($raw);
            if ($p === '') {
                return self::again($c, $st, $lang, self::t($lang, '🔢 बुकिङ नम्बर यसरी लेख्नुहोस्: SHG-2026-00991', '🔢 बुकिंग नंबर ऐसे लिखें: SHG-2026-00991',
                    '🔢 Write the booking number like: SHG-2026-00991', '🔢 બુકિંગ નંબર આમ લખો: SHG-2026-00991'));
            }
            $st['d']['pnr'] = $p;
            return self::afterPnr($c, $st, $lang);
        }
        if ($s === 'status_phone') {
            $ph = normalisePhone($raw);
            if (strlen($ph) < 10) {
                return self::again($c, $st, $lang, self::t($lang, '📱 बुकिङ गर्दा दिएको १० अङ्कको मोबाइल नम्बर लेख्नुहोस्।', '📱 बुकिंग के समय दिया 10 अंकों का मोबाइल नंबर लिखें।',
                    '📱 Write the 10-digit mobile number given at booking.', '📱 બુકિંગ વખતે આપેલો 10 અંકનો મોબાઇલ નંબર લખો.'));
            }
            $b = self::bookingRow((string) ($st['d']['pnr'] ?? ''));
            $st['d']['ok'] = $b !== null && self::phoneMatches($b, $ph) ? 1 : 0;
            // "back" from the result goes to where the look-up started, not to the typing screens
            $st['back'] = array_values(array_filter($st['back'], static fn($x): bool => !in_array($x, ['status_pnr', 'status_phone'], true)));
            $st['s'] = '';
            return self::go($c, $st, 'status_res', $lang, $st['d']['ok'] ? '' : self::t($lang,
                '⚠️ यो मोबाइल नम्बर बुकिङसँग मिलेन — स्थिति मात्र देखाउँदैछु।', '⚠️ यह मोबाइल नंबर बुकिंग से मेल नहीं खाता — सिर्फ़ स्थिति दिखा रहा हूँ।',
                '⚠️ That mobile number does not match the booking — showing the status only.', '⚠️ આ મોબાઇલ નંબર બુકિંગ સાથે મેળ ખાતો નથી — માત્ર સ્થિતિ બતાવું છું.'));
        }
        return self::again($c, $st, $lang);
    }

    /** After a PNR is known: own number -> details; else ask the mobile (web) - with the enumeration guard. */
    private static function afterPnr(array $c, array $st, string $lang): array
    {
        $hour = (int) date('YmdH');
        if ((int) ($st['d']['lkh'] ?? 0) !== $hour) {
            $st['d']['lkh'] = $hour;
            $st['d']['lkn'] = 0;
        }
        $st['d']['lkn'] = (int) ($st['d']['lkn'] ?? 0) + 1;
        if ($st['d']['lkn'] > self::LOOKUP_MAX) {
            $st['s'] = 'help';
            return ['st' => $st, 'msgs' => [self::screen('help', $c, $st, $lang, self::t($lang, '⏳ धेरै खोजी भयो — कृपया अफिसमा फोन गर्नुहोस्।',
                '⏳ बहुत खोज हो गई — कृपया ऑफिस को फोन कीजिए।', '⏳ Too many look-ups — please call the office.', '⏳ ઘણી શોધ થઈ — કૃપા કરી ઓફિસને ફોન કરો.'))]];
        }
        $b = self::bookingRow((string) $st['d']['pnr']);
        $from = (string) $st['s'];
        if ($b === null) {
            if ($from !== 'status_pnr') {
                $st['back'][] = $from;
            }
            $st['s'] = 'status_pnr';
            return ['st' => $st, 'msgs' => [self::screen('status_pnr', $c, $st, $lang, self::t($lang,
                '❌ ' . $st['d']['pnr'] . ' नम्बरको बुकिङ भेटिएन। नम्बर जाँचेर फेरि लेख्नुहोस्।', '❌ ' . $st['d']['pnr'] . ' नंबर की बुकिंग नहीं मिली। नंबर जाँचकर फिर लिखें।',
                '❌ No booking ' . $st['d']['pnr'] . '. Check the number and write it again.', '❌ ' . $st['d']['pnr'] . ' બુકિંગ મળ્યું નહીં. નંબર તપાસી ફરી લખો.'))]];
        }
        if ($from === 'status_pnr') {
            $st['s'] = '';                               // the screen we came from is already on the back stack
        }
        if ($c['own'] && self::phoneMatches($b, (string) $c['phone'])) {
            $st['d']['ok'] = 1;
            return self::go($c, $st, 'status_res', $lang);
        }
        if ($c['role'] !== 'customer' && self::staffMaySee($c, $b)) {
            $st['d']['ok'] = 1;
            return self::go($c, $st, 'status_res', $lang);
        }
        if ($c['channel'] === 'wa') {
            $st['d']['ok'] = 0;                          // another number's booking: status only
            return self::go($c, $st, 'status_res', $lang);
        }
        return self::go($c, $st, 'status_phone', $lang);
    }

    /* =================================================================
     *  Screens
     * ================================================================= */

    /** @return array{text:string, buttons:list<array{n:string,label:string}>, calls:list<array{label:string,tel:string}>, links:list<array<string,string>>} */
    private static function screen(string $s, array $c, array $st, string $lang, string $head = ''): array
    {
        $m = ['text' => '', 'buttons' => [], 'calls' => [], 'links' => []];
        $back = ['n' => '0', 'label' => self::t($lang, '← पछाडि', '← पीछे', '← Back', '← પાછળ')];
        $home = self::t($lang, '← मुख्य मेनु', '← मुख्य मेनू', '← Main menu', '← મુખ્ય મેનુ');
        $txt = [];
        if ($head !== '') {
            $txt[] = $head;
            $txt[] = '';
        }
        try {
            switch ($s) {
                case 'main':
                    $txt[] = self::t($lang, '🚌 S Hari Global मा स्वागत छ! म SHG सहायक हुँ।', '🚌 S Hari Global में आपका स्वागत है! मैं SHG सहायक हूँ।',
                        '🚌 Welcome to S Hari Global! I am SHG Sahayak.', '🚌 S Hari Global માં આપનું સ્વાગત છે! હું SHG સહાયક છું.');
                    $txt[] = self::t($lang, 'तपाईंलाई के मद्दत चाहिन्छ? नम्बर थिच्नुहोस्।', 'आपको क्या मदद चाहिए? नंबर दबाइए।', 'How can I help? Tap a number.', 'આપને શું મદદ જોઈએ? નંબર દબાવો.');
                    $m['buttons'] = [
                        ['n' => '1', 'label' => self::t($lang, '🎫 टिकट बुक गर्ने', '🎫 टिकट बुक करें', '🎫 Book a ticket', '🎫 ટિકિટ બુક કરો')],
                        ['n' => '2', 'label' => self::t($lang, '💰 भाडा हेर्ने', '💰 किराया देखें', '💰 Check fares', '💰 ભાડું જુઓ')],
                        ['n' => '3', 'label' => self::t($lang, '🕐 बस समय तालिका', '🕐 बस समय सारणी', '🕐 Bus timetable', '🕐 બસ સમયપત્રક')],
                        ['n' => '4', 'label' => self::t($lang, '🔍 मेरो बुकिङ / PNR', '🔍 मेरी बुकिंग / PNR', '🔍 My booking / PNR', '🔍 મારું બુકિંગ / PNR')],
                        ['n' => '5', 'label' => self::t($lang, '📍 बस कहाँ छ?', '📍 बस कहाँ है?', '📍 Where is the bus?', '📍 બસ ક્યાં છે?')],
                        ['n' => '6', 'label' => self::t($lang, '📞 एजेन्ट / हेल्पलाइन', '📞 एजेंट / हेल्पलाइन', '📞 Agent / helpline', '📞 એજન્ટ / હેલ્પલાઇન')],
                        ['n' => '7', 'label' => self::t($lang, '❓ सामान्य प्रश्न', '❓ आम सवाल', '❓ FAQ', '❓ સામાન્ય પ્રશ્નો')],
                        ['n' => '8', 'label' => self::t($lang, '🗣️ भाषा बदल्ने', '🗣️ भाषा बदलें', '🗣️ Language', '🗣️ ભાષા બદલો')],
                    ];
                    if (self::hisabOn($c)) {
                        $m['buttons'][] = ['n' => '9', 'label' => self::t($lang, '📒 हिसाब-किताब', '📒 हिसाब-किताब', '📒 Accounts (हिसाब)', '📒 હિસાબ-કિતાબ')];
                    }
                    break;

                case 'lang':
                    $txt[] = '🗣️ भाषा छान्नुहोस् / भाषा चुनें / Select language / ભાષા પસંદ કરો';
                    $m['buttons'] = [['n' => '1', 'label' => '🇳🇵 नेपाली'], ['n' => '2', 'label' => '🇮🇳 हिन्दी'], ['n' => '3', 'label' => '🇬🇧 English'], ['n' => '4', 'label' => 'ગુજરાતી'], $back];
                    break;

                case 'book_dir':
                    $txt[] = self::t($lang, '🎫 टिकट बुक — कता जाने?', '🎫 टिकट बुक — कहाँ जाना है?', '🎫 Book a ticket — which way?', '🎫 ટિકિટ બુક — કઈ તરફ જવું છે?');
                    foreach (self::dirs() as $i => $dir) {
                        $m['buttons'][] = ['n' => (string) ($i + 1), 'label' => self::dirLabel($dir, $lang)];
                    }
                    $m['buttons'][] = $back;
                    break;

                case 'book_board':
                    $dir = (string) ($st['d']['dir'] ?? '');
                    $txt[] = self::dirLabel($dir, $lang);
                    $txt[] = self::t($lang, '📍 कहाँबाट चढ्ने?', '📍 कहाँ से चढ़ना है?', '📍 Where do you board?', '📍 ક્યાંથી બેસવું છે?');
                    foreach (self::boardOpts($dir) as $i => $o) {
                        $fare = $dir === 'toNepal' ? self::stopFare((int) $o['rid'], (string) $o['name'], null) : 0.0;
                        $m['buttons'][] = ['n' => (string) ($i + 1), 'label' => self::short((string) $o['name'])
                            . ((string) ($o['time'] ?? '') !== '' ? ' — ' . self::clock((string) $o['time']) : '')
                            . ($fare > 0 ? ' · ' . inr($fare) : '')];
                    }
                    if ($m['buttons'] === []) {
                        $txt[] = self::t($lang, 'अहिले यो दिशामा चढ्ने ठाउँ खुला छैन — अफिसमा फोन गर्नुहोस्।', 'अभी इस तरफ़ कोई बोर्डिंग खुला नहीं — ऑफिस को फोन कीजिए।',
                            'No boarding point is open this way right now — please call the office.', 'હમણાં આ તરફ કોઈ બોર્ડિંગ ખુલ્લું નથી — ઓફિસને ફોન કરો.');
                        $m['calls'] = self::officeCalls($lang, 1);
                    }
                    $m['buttons'][] = $back;
                    break;

                case 'book_drop':
                    $rid = (int) ($st['d']['rid'] ?? 0);
                    $txt[] = self::t($lang, '📍 कहाँ ओर्लने?', '📍 कहाँ उतरना है?', '📍 Where do you get off?', '📍 ક્યાં ઉતરવું છે?');
                    $toIndia = (string) ($st['d']['dir'] ?? '') === 'toIndia';
                    foreach (self::dropOpts($rid) as $i => $o) {
                        $fare = $toIndia ? self::stopFare($rid, (string) ($st['d']['board'] ?? ''), (string) $o['name']) : 0.0;
                        $m['buttons'][] = ['n' => (string) ($i + 1), 'label' => self::short((string) $o['name']) . ($fare > 0 ? ' · ' . inr($fare) : '')];
                    }
                    $m['buttons'][] = $back;
                    break;

                case 'book_date':
                    $txt[] = self::t($lang, '📅 कहिले जाने?', '📅 कब जाना है?', '📅 Which day?', '📅 ક્યારે જવું છે?');
                    $days = self::dateOpts($st);
                    $today = todayISO();
                    foreach ($days as $i => $d) {
                        $word = $d === $today ? self::t($lang, 'आज', 'आज', 'Today', 'આજે')
                            : ($d === addDaysISO($today, 1) ? self::t($lang, 'भोलि', 'कल', 'Tomorrow', 'આવતીકાલે')
                            : ($d === addDaysISO($today, 2) ? self::t($lang, 'पर्सि', 'परसों', 'Day after', 'પરમદિવસે') : ''));
                        $m['buttons'][] = ['n' => (string) ($i + 1), 'label' => trim($word . ' ' . formatDate($d, 'j M, D'))];
                    }
                    $m['buttons'][] = ['n' => (string) (count($days) + 1), 'label' => self::t($lang, '📅 अर्को मिति लेख्ने', '📅 दूसरी तारीख लिखें', '📅 Type another date', '📅 બીજી તારીખ લખો')];
                    $m['buttons'][] = $back;
                    break;

                case 'book_date_typed':
                    $txt[] = self::t($lang, '📅 मिति लेख्नुहोस् — जस्तै: 20 Dec वा 20-12-2026', '📅 तारीख लिखें — जैसे: 20 Dec या 20-12-2026',
                        '📅 Write the date — e.g. 20 Dec or 20-12-2026', '📅 તારીખ લખો — જેમ કે: 20 Dec અથવા 20-12-2026');
                    $m['buttons'][] = $back;
                    $m['input'] = 'text';
                    break;

                case 'book_pax':
                    $txt[] = self::t($lang, '👤 कति जना यात्रु?', '👤 कितने यात्री?', '👤 How many passengers?', '👤 કેટલા મુસાફરો?');
                    for ($i = 1; $i <= 6; $i++) {
                        $m['buttons'][] = ['n' => (string) $i, 'label' => $i . ' ' . self::t($lang, $i === 1 ? 'जना' : 'जना', $i === 1 ? 'यात्री' : 'यात्री', $i === 1 ? 'person' : 'people', 'મુસાફર')];
                    }
                    $m['buttons'][] = $back;
                    break;

                case 'book_ready':
                    return self::readyScreen($c, $st, $lang, $head);

                case 'fare':
                    $txt = array_merge($txt, self::fareLines($lang));
                    $m['buttons'] = [
                        ['n' => '1', 'label' => self::t($lang, '🎫 अहिले बुक गर्ने', '🎫 अभी बुक करें', '🎫 Book now', '🎫 હમણાં બુક કરો')],
                        ['n' => '2', 'label' => self::t($lang, '🕐 समय तालिका', '🕐 समय सारणी', '🕐 Timetable', '🕐 સમયપત્રક')],
                        ['n' => '3', 'label' => self::t($lang, '📞 एजेन्ट / अफिस', '📞 एजेंट / ऑफिस', '📞 Agent / office', '📞 એજન્ટ / ઓફિસ')],
                        $back,
                    ];
                    break;

                case 'sched':
                    $a = self::local($c, 'bus timetable', $lang);
                    $txt[] = $a !== '' ? $a : self::t($lang, 'समय तालिका अहिले पढ्न सकिएन — अफिसमा सोध्नुहोस्।', 'समय सारणी अभी पढ़ी नहीं जा सकी — ऑफिस से पूछें।',
                        'Could not read the timetable just now — please ask the office.', 'સમયપત્રક હમણાં વાંચી શકાયું નહીં.');
                    $m['buttons'] = [
                        ['n' => '1', 'label' => self::t($lang, '🎫 बुक गर्ने', '🎫 बुक करें', '🎫 Book', '🎫 બુક કરો')],
                        ['n' => '2', 'label' => self::t($lang, '💺 खाली सिट हेर्ने', '💺 खाली सीट देखें', '💺 Free seats', '💺 ખાલી સીટ જુઓ')],
                        ['n' => '3', 'label' => self::t($lang, '💰 भाडा', '💰 किराया', '💰 Fares', '💰 ભાડું')],
                        $back,
                    ];
                    break;

                case 'seats':
                    $a = self::local($c, 'khali seat cha?', $lang);
                    $txt[] = $a !== '' ? $a : self::t($lang, 'सिट अहिले पढ्न सकिएन — अफिसमा सोध्नुहोस्।', 'सीट अभी पढ़ी नहीं जा सकी — ऑफिस से पूछें।', 'Could not read the seats just now — please ask the office.', 'સીટ હમણાં વાંચી શકાઈ નહીં.');
                    $m['buttons'] = [
                        ['n' => '1', 'label' => self::t($lang, '🎫 बुक गर्ने', '🎫 बुक करें', '🎫 Book', '🎫 બુક કરો')],
                        ['n' => '2', 'label' => self::t($lang, '💰 भाडा', '💰 किराया', '💰 Fares', '💰 ભાડું')],
                        ['n' => '3', 'label' => self::t($lang, '📞 अफिस', '📞 ऑफिस', '📞 Office', '📞 ઓફિસ')],
                        $back,
                    ];
                    break;

                case 'status':
                    $txt[] = self::t($lang, '🔍 बुकिङ स्थिति', '🔍 बुकिंग स्थिति', '🔍 Booking status', '🔍 બુકિંગ સ્થિતિ');
                    $mine = $c['own'] ? self::ownTickets((string) $c['phone']) : [];
                    if ($mine !== []) {
                        $txt[] = self::t($lang, 'तपाईंका आउँदा टिकट:', 'आपकी आने वाली टिकटें:', 'Your coming tickets:', 'તમારી આવનારી ટિકિટો:');
                        foreach ($mine as $i => $r) {
                            $m['buttons'][] = ['n' => (string) ($i + 1), 'label' => '🎫 ' . $r['pnr'] . ' · ' . formatDate((string) $r['travel_date'], 'j M')
                                . ' · ' . ((string) $r['status'] === 'confirmed' ? '✅' : '⏳')];
                        }
                    } elseif ($c['own']) {
                        $txt[] = self::t($lang, 'यो नम्बरमा आउँदो टिकट छैन।', 'इस नंबर पर आगे की कोई टिकट नहीं है।', 'No coming ticket on this number.', 'આ નંબર પર આગળની કોઈ ટિકિટ નથી.');
                    }
                    $m['buttons'][] = ['n' => (string) (count($mine) + 1), 'label' => self::t($lang, '🔢 बुकिङ नम्बर (PNR) लेखेर खोज्ने', '🔢 बुकिंग नंबर (PNR) लिखकर खोजें',
                        '🔢 Search by booking number (PNR)', '🔢 બુકિંગ નંબર (PNR) થી શોધો')];
                    $m['buttons'][] = $back;
                    break;

                case 'status_pnr':
                    $txt[] = self::t($lang, '🔢 बुकिङ नम्बर लेख्नुहोस् — जस्तै SHG-2026-00991', '🔢 बुकिंग नंबर लिखें — जैसे SHG-2026-00991',
                        '🔢 Write the booking number — e.g. SHG-2026-00991', '🔢 બુકિંગ નંબર લખો — જેમ કે SHG-2026-00991');
                    $m['buttons'][] = $back;
                    $m['input'] = 'text';
                    break;

                case 'status_phone':
                    $txt[] = '🎫 ' . (string) ($st['d']['pnr'] ?? '');
                    $txt[] = self::t($lang, '📱 बुकिङ गर्दा दिएको मोबाइल नम्बर लेख्नुहोस् — पूरा टिकट देखाउँछु।', '📱 बुकिंग के समय दिया मोबाइल नंबर लिखें — पूरी टिकट दिखा दूँगा।',
                        '📱 Write the mobile number given at booking — I will show the full ticket.', '📱 બુકિંગ વખતે આપેલો મોબાઇલ નંબર લખો — આખી ટિકિટ બતાવીશ.');
                    $m['buttons'][] = $back;
                    $m['input'] = 'tel';
                    break;

                case 'status_res':
                    return self::statusScreen($c, $st, $lang, $head);

                case 'track':
                    $a = self::local($c, 'bus kaha pugyo live location', $lang);
                    $txt[] = $a !== '' ? $a : self::t($lang, '📍 अहिले चलिरहेको बसको जानकारी छैन।', '📍 अभी चल रही बस की जानकारी नहीं है।', '📍 No running bus to show right now.', '📍 હમણાં ચાલતી બસની માહિતી નથી.');
                    $m['links'][] = ['label' => self::t($lang, '🗺️ लाइभ नक्सा', '🗺️ लाइव नक्शा', '🗺️ Live map', '🗺️ લાઇવ નકશો'), 'url' => appUrl('#/nav')];
                    $m['buttons'] = [
                        ['n' => '1', 'label' => self::t($lang, '🔍 मेरो बुकिङ', '🔍 मेरी बुकिंग', '🔍 My booking', '🔍 મારું બુકિંગ')],
                        ['n' => '2', 'label' => self::t($lang, '📞 अफिस / ड्राइभर', '📞 ऑफिस / ड्राइवर', '📞 Office / driver', '📞 ઓફિસ / ડ્રાઇવર')],
                        $back,
                    ];
                    break;

                case 'help':
                    $txt[] = self::t($lang, '📞 एजेन्ट / हेल्पलाइन — थिचेर सिधै फोन गर्नुहोस्:', '📞 एजेंट / हेल्पलाइन — दबाकर सीधे फोन करें:',
                        '📞 Agent / helpline — tap to call:', '📞 એજન્ટ / હેલ્પલાઇન — દબાવીને સીધો ફોન કરો:');
                    $m['calls'] = self::officeCalls($lang);
                    $wa = self::chatDigits();
                    if ($wa !== '') {
                        $m['links'][] = ['label' => '💬 WhatsApp', 'url' => 'https://wa.me/' . $wa . '?text=' . rawurlencode('Hi')];
                    }
                    $m['buttons'] = [
                        ['n' => '1', 'label' => self::t($lang, '👥 नजिकको एजेन्ट सूची', '👥 एजेंट सूची', '👥 Agent list', '👥 એજન્ટ યાદી')],
                        ['n' => '2', 'label' => self::t($lang, '❓ सामान्य प्रश्न', '❓ आम सवाल', '❓ FAQ', '❓ પ્રશ્નો')],
                        $back,
                    ];
                    break;

                case 'agents':
                    // cb2: the office's own list (admin/chatbot.php) — all on one screen, or a town first when it is long
                    $rows = self::agentRows();
                    if ($rows !== []) {
                        $towns = self::agentTowns();
                        if ($towns !== []) {
                            $txt[] = self::t($lang, '👥 कुन ठाउँको एजेन्ट चाहियो? नम्बर थिच्नुहोस्।', '👥 किस जगह का एजेंट चाहिए? नंबर दबाइए।',
                                '👥 Agent in which town? Tap a number.', '👥 કયા સ્થળનો એજન્ટ જોઈએ? નંબર દબાવો.');
                            foreach ($towns as $i => $town) {
                                $cnt = count(array_filter($rows, static fn(array $r): bool => (string) $r['location'] === $town));
                                $m['buttons'][] = ['n' => (string) ($i + 1), 'label' => '📍 ' . self::short($town) . ' (' . $cnt . ')'];
                            }
                            $m['buttons'][] = $back;
                            break;
                        }
                        $txt[] = self::t($lang, '👥 हाम्रा एजेन्ट — थिचेर सिधै फोन गर्नुहोस्:', '👥 हमारे एजेंट — दबाकर सीधे फोन करें:',
                            '👥 Our agents — tap to call:', '👥 અમારા એજન્ટ — દબાવીને સીધો ફોન કરો:');
                        [$m['calls'], $m['links']] = self::agentCalls($rows);
                        $m['buttons'] = [['n' => '1', 'label' => self::t($lang, '📞 अफिस नम्बरहरू', '📞 ऑफिस नंबर', '📞 Office numbers', '📞 ઓફિસ નંબર')], $back];
                        break;
                    }
                    $a = self::local($c, 'agent list', $lang);
                    $txt[] = $a !== '' ? $a : self::t($lang, 'एजेन्ट सूची अहिले खाली छ — अफिसमा फोन गर्नुहोस्।', 'एजेंट सूची अभी खाली है — ऑफिस को फोन करें।', 'The agent list is empty right now — please call the office.', 'એજન્ટ યાદી હમણાં ખાલી છે.');
                    $m['buttons'] = [['n' => '1', 'label' => self::t($lang, '📞 अफिस नम्बरहरू', '📞 ऑफिस नंबर', '📞 Office numbers', '📞 ઓફિસ નંબર')], $back];
                    break;

                case 'agents_town':
                    $town = (string) ($st['d']['town'] ?? '');
                    $rows = array_values(array_filter(self::agentRows(), static fn(array $r): bool => (string) $r['location'] === $town));
                    if ($rows === []) {
                        $txt[] = self::t($lang, 'यो ठाउँमा अहिले एजेन्ट छैनन् — अफिसमा फोन गर्नुहोस्।', 'इस जगह अभी एजेंट नहीं हैं — ऑफिस को फोन करें।',
                            'No agent in this town right now — please call the office.', 'આ સ્થળે હમણાં એજન્ટ નથી — ઓફિસને ફોન કરો.');
                    } else {
                        $txt[] = '📍 ' . $town . ' — ' . self::t($lang, 'थिचेर सिधै फोन गर्नुहोस्:', 'दबाकर सीधे फोन करें:', 'tap to call:', 'દબાવીને સીધો ફોન કરો:');
                        [$m['calls'], $m['links']] = self::agentCalls($rows, false);
                    }
                    $m['buttons'] = [['n' => '1', 'label' => self::t($lang, '📞 अफिस नम्बरहरू', '📞 ऑफिस नंबर', '📞 Office numbers', '📞 ઓફિસ નંબર')], $back];
                    break;

                case 'faq':
                    $txt[] = self::t($lang, '❓ सामान्य प्रश्न — नम्बर थिच्नुहोस्:', '❓ आम सवाल — नंबर दबाइए:', '❓ Common questions — tap a number:', '❓ સામાન્ય પ્રશ્નો — નંબર દબાવો:');
                    foreach (self::faqItems($lang) as $i => $f) {
                        $m['buttons'][] = ['n' => (string) ($i + 1), 'label' => (string) $f['label']];
                    }
                    $m['buttons'][] = $back;
                    break;

                case 'faq_ans':
                    $txt[] = self::faqAnswer((string) ($st['d']['faq'] ?? ''), $c, $lang);
                    $m['buttons'] = [['n' => '1', 'label' => self::t($lang, '📞 अफिससँग कुरा', '📞 ऑफिस से बात', '📞 Talk to the office', '📞 ઓફિસ સાથે વાત')], $back];
                    break;

                case 'hisab':
                case 'hisab_ans':
                    if (!self::hisabOn($c)) {
                        $txt[] = self::t($lang, 'हिसाब स्टाफका लागि मात्र हो।', 'हिसाब सिर्फ़ स्टाफ के लिए है।', 'Accounts are for staff only.', 'હિસાબ ફક્ત સ્ટાફ માટે છે.');
                        $m['buttons'][] = $back;
                        break;
                    }
                    $who = self::hisabWho($c);
                    $yday = !empty($st['d']['hday']);
                    if ($s === 'hisab_ans') {
                        $day = $yday ? addDaysISO(todayISO(), -1) : todayISO();
                        $ans = HisabBot::answer((string) ($st['d']['hk'] ?? 'sales'), $who, $day);
                        $txt[] = HisabBot::text($ans);
                        if (is_array($ans['link'] ?? null) && (string) ($ans['link']['href'] ?? '') !== '') {
                            $href = (string) $ans['link']['href'];
                            $m['links'][] = ['label' => '📄 ' . (string) ($ans['link']['label'] ?? 'Statement'), 'url' => str_starts_with($href, 'http') ? $href : appUrl(ltrim($href, '/'))];
                        }
                        $txt[] = '';
                    }
                    $txt[] = '📒 ' . self::t($lang, 'हिसाब-किताब', 'हिसाब-किताब', 'Accounts', 'હિસાબ') . ' · ' . ($who['name'] !== '' ? $who['name'] : '')
                        . ' · ' . ($yday ? self::t($lang, 'हिजो', 'कल (बीता)', 'yesterday', 'ગઈકાલે') : self::t($lang, 'आज', 'आज', 'today', 'આજે'));
                    $i = 0;
                    foreach (array_keys(HisabBot::BUTTONS) as $k) {
                        $q = HisabBot::question($k, $who);
                        $m['buttons'][] = ['n' => (string) (++$i), 'label' => $q[0] . ' ' . ($lang === 'en' ? $q[2] : $q[1])];
                    }
                    $m['buttons'][] = ['n' => (string) (++$i), 'label' => $yday ? self::t($lang, '📅 आजको हेर्ने', '📅 आज का देखें', '📅 Show today', '📅 આજનું જુઓ')
                        : self::t($lang, '📅 हिजोको हेर्ने', '📅 कल (बीता) का देखें', '📅 Show yesterday', '📅 ગઈકાલનું જુઓ')];
                    $m['buttons'][] = $back;
                    break;

                default:
                    return self::screen('main', $c, $st, $lang, $head);
            }
        } catch (Throwable $e) {
            Logger::warning('ChatMenu screen ' . $s . ' failed: ' . $e->getMessage(), [], 'ai');
            $txt[] = self::t($lang, 'अहिले यो जानकारी पढ्न सकिएन — केही बेरमा फेरि प्रयास गर्नुहोस् वा अफिसमा फोन गर्नुहोस्।',
                'अभी यह जानकारी पढ़ी नहीं जा सकी — थोड़ी देर में फिर कोशिश करें या ऑफिस को फोन करें।',
                'Could not read this just now — try again shortly or call the office.', 'હમણાં આ માહિતી વાંચી શકાઈ નહીં — થોડી વારમાં ફરી પ્રયાસ કરો.');
            $m['calls'] = self::officeCalls($lang, 1);
            $m['buttons'] = [$back];
        }
        if ($s !== 'main') {
            $has0 = false;
            foreach ($m['buttons'] as $b) {
                $has0 = $has0 || $b['n'] === '0';
            }
            if (!$has0) {
                $m['buttons'][] = $back;
            }
            $m['home'] = $home;
        }
        $m['text'] = trim(implode("\n", $txt));
        return $m;
    }

    /** The booking summary: free berths, fare x people, and the way to book. */
    private static function readyScreen(array $c, array $st, string $lang, string $head): array
    {
        require_once INCLUDE_PATH . '/seats.php';
        $d     = $st['d'];
        $rid   = (int) ($d['rid'] ?? 0);
        $date  = (string) ($d['date'] ?? '');
        $pax   = max(1, (int) ($d['pax'] ?? 1));
        $route = Database::fetch('SELECT * FROM routes WHERE id = :r LIMIT 1', ['r' => $rid]);
        $back  = ['n' => '0', 'label' => self::t($lang, '← पछाडि', '← पीछे', '← Back', '← પાછળ')];
        if ($route === null || !Security::isValidDate($date)) {
            return ['text' => self::t($lang, 'बुकिङ विवरण अपूरो छ — फेरि सुरु गर्नुहोस्।', 'बुकिंग विवरण अधूरा है — फिर शुरू करें।', 'The booking details are incomplete — please start again.', 'બુકિંગ વિગત અધૂરી છે.'),
                    'buttons' => [$back], 'calls' => [], 'links' => []];
        }
        $txt = $head !== '' ? [$head, ''] : [];
        $txt[] = '🚌 ' . self::short((string) ($d['board'] ?? $route['from_city'])) . ' → ' . self::short((string) ($d['drop'] ?? $route['to_city']));
        $txt[] = '📅 ' . formatDate($date, 'D, j M Y') . ((string) ($d['btime'] ?? '') !== '' ? ' · ' . self::t($lang, 'चढ्ने ', 'चढ़ना ', 'board ', 'બેસવું ') . self::clock((string) $d['btime']) : '');
        $txt[] = '👤 ' . $pax . ' ' . self::t($lang, 'जना', 'यात्री', $pax === 1 ? 'person' : 'people', 'મુસાફર');
        $buttons = [];
        $noBus = false;
        try {
            $sch = Seats::scheduleFor($rid, $date);
            if (!empty($sch['is_blocked']) || (string) ($sch['status'] ?? '') === 'cancelled') {
                $noBus = true;
            } else {
                $av    = Seats::availabilityForSchedule((int) $sch['id']);
                $free  = (int) ($av['availableCount'] ?? count((array) ($av['available'] ?? [])));
                $total = (int) ($av['total'] ?? 0);
                $txt[] = '🛏️ ' . self::t($lang, 'खाली सिट: ' . $free . ' / ' . $total, 'खाली सीट: ' . $free . ' / ' . $total, 'Free berths: ' . $free . ' / ' . $total, 'ખાલી સીટ: ' . $free . ' / ' . $total);
                $per = (float) ($sch['fare_override'] ?? 0) > 0 ? (float) $sch['fare_override'] : Fare::perSeatFor($route, (string) ($d['board'] ?? ''), (string) ($d['drop'] ?? ''));
                $txt[] = '💰 ' . self::t($lang, 'भाडा: ', 'किराया: ', 'Fare: ', 'ભાડું: ') . inr($per) . ' × ' . $pax . ' = ' . inr($per * $pax)
                    . self::t($lang, ' (सेयरिङ स्लिपर)', ' (शेयरिंग स्लीपर)', ' (sharing sleeper)', ' (શેરિંગ સ્લીપર)');
                $txt[] = self::t($lang, 'अन्तिम रकम बुकिङ पेजमा देखिन्छ (छुट / अफर लागू हुन सक्छ)।', 'अंतिम रकम बुकिंग पेज पर दिखेगी (छूट / ऑफर लग सकते हैं)।',
                    'The final amount shows on the booking page (discounts / offers may apply).', 'અંતિમ રકમ બુકિંગ પેજ પર દેખાશે.');
                if ($free < $pax) {
                    $txt[] = '';
                    $txt[] = self::t($lang, '⚠️ यति सिट खाली छैन — अर्को मिति छान्नुहोस् वा अफिसमा फोन गर्नुहोस्।', '⚠️ इतनी सीट खाली नहीं — दूसरी तारीख चुनें या ऑफिस को फोन करें।',
                        '⚠️ Not that many berths free — pick another date or call the office.', '⚠️ એટલી સીટ ખાલી નથી — બીજી તારીખ પસંદ કરો.');
                } elseif ($free <= 10) {
                    $txt[] = self::t($lang, '⚠️ सिट कम छ, छिट्टै बुक गर्नुहोस्!', '⚠️ सीटें कम हैं, जल्दी बुक करें!', '⚠️ Few berths left — book soon!', '⚠️ સીટ ઓછી છે, જલ્દી બુક કરો!');
                }
                if ($free >= $pax) {
                    $buttons[] = ['n' => '1', 'label' => $c['channel'] === 'wa'
                        ? self::t($lang, '✅ यहीँ बुक गर्ने', '✅ यहीं बुक करें', '✅ Book here', '✅ અહીં બુક કરો')
                        : self::t($lang, '✅ बुक गर्ने र भुक्तानी', '✅ बुक करें और भुगतान', '✅ Book & pay', '✅ બુક કરો અને ચૂકવો')];
                }
            }
        } catch (Throwable $e) {
            Logger::warning('ChatMenu ready failed: ' . $e->getMessage(), [], 'ai');
            $txt[] = self::t($lang, 'सिट अहिले पढ्न सकिएन।', 'सीट अभी पढ़ी नहीं जा सकी।', 'Could not read the seats just now.', 'સીટ વાંચી શકાઈ નહીં.');
        }
        if ($noBus) {
            $txt[] = self::t($lang, '🚫 यो मितिमा बस छैन — अर्को मिति छान्नुहोस्।', '🚫 इस तारीख को बस नहीं है — दूसरी तारीख चुनें।', '🚫 No bus on this date — please pick another.', '🚫 આ તારીખે બસ નથી.');
        }
        $buttons[] = ['n' => '2', 'label' => self::t($lang, '📞 एजेन्टसँग बुक गर्ने', '📞 एजेंट से बुक करें', '📞 Book with an agent', '📞 એજન્ટ સાથે બુક કરો')];
        $buttons[] = ['n' => '3', 'label' => self::t($lang, '📅 अर्को मिति', '📅 दूसरी तारीख', '📅 Another date', '📅 બીજી તારીખ')];
        $buttons[] = $back;
        return ['text' => implode("\n", $txt), 'buttons' => $buttons, 'calls' => [], 'links' => [], 'home' => self::t($lang, '← मुख्य मेनु', '← मुख्य मेनू', '← Main menu', '← મુખ્ય મેનુ')];
    }

    /** One booking: status for anyone, the rest only for its own number (or staff who may see it). */
    private static function statusScreen(array $c, array $st, string $lang, string $head): array
    {
        $pnr  = (string) ($st['d']['pnr'] ?? '');
        $full = !empty($st['d']['ok']);
        $b    = self::bookingRow($pnr);
        $back = ['n' => '0', 'label' => self::t($lang, '← पछाडि', '← पीछे', '← Back', '← પાછળ')];
        $m    = ['text' => '', 'buttons' => [], 'calls' => [], 'links' => [], 'home' => self::t($lang, '← मुख्य मेनु', '← मुख्य मेनू', '← Main menu', '← મુખ્ય મેનુ')];
        $txt  = $head !== '' ? [$head, ''] : [];
        if ($b === null) {
            $txt[] = '❌ ' . $pnr;
            $m['text'] = implode("\n", $txt);
            $m['buttons'] = [$back];
            return $m;
        }
        $status = (string) $b['status'];
        $word = match ($status) {
            'confirmed' => self::t($lang, '✅ पक्का (Confirmed)', '✅ पक्की (Confirmed)', '✅ Confirmed', '✅ પાકી (Confirmed)'),
            'pending'   => (int) $b['is_cod'] === 1
                ? self::t($lang, '🟡 सिट राखिएको — भाडा चढ्दा तिर्ने', '🟡 सीट रखी — किराया चढ़ते समय', '🟡 Held — pay on boarding', '🟡 સીટ રાખી — ચઢતી વખતે ચૂકવો')
                : self::t($lang, '⏳ भुक्तानी बाँकी', '⏳ भुगतान बाकी', '⏳ Payment pending', '⏳ ચુકવણી બાકી'),
            'cancelled' => self::t($lang, '❌ रद्द', '❌ रद्द', '❌ Cancelled', '❌ રદ'),
            'expired'   => self::t($lang, '⌛ समय सकियो (भुक्तानी भएन)', '⌛ समय खत्म (भुगतान नहीं हुआ)', '⌛ Expired (not paid)', '⌛ સમય પૂરો'),
            default     => $status,
        };
        $txt[] = '🎫 ' . (string) $b['pnr'] . ' — ' . $word;
        if ((string) ($b['from_city'] ?? '') !== '') {
            $txt[] = '🚌 ' . self::short((string) ($b['boarding_stop'] ?: $b['from_city'])) . ' → ' . self::short((string) ($b['drop_stop'] ?: $b['to_city']));
        }
        if ((string) ($b['travel_date'] ?? '') !== '') {
            $txt[] = '📅 ' . formatDate((string) $b['travel_date'], 'D, j M Y')
                . ((string) ($b['boarding_time'] ?? '') !== '' ? ' · ' . self::clock((string) $b['boarding_time']) : '');
        }
        if ($full) {
            $pax = [];
            try {
                $pax = Database::fetchAll('SELECT full_name, seat_no FROM booking_passengers WHERE booking_id = :b ORDER BY is_primary DESC, id LIMIT 8', ['b' => (int) $b['id']]);
            } catch (Throwable $e) {
                $pax = [];
            }
            foreach ($pax as $p) {
                $txt[] = '👤 ' . trim((string) $p['full_name']) . ((string) ($p['seat_no'] ?? '') !== '' ? ' · ' . self::t($lang, 'सिट ', 'सीट ', 'seat ', 'સીટ ') . $p['seat_no'] : '');
            }
            $txt[] = '💳 ' . inr((float) $b['total_amount']) . ((string) $b['status'] === 'pending' && (int) $b['is_cod'] !== 1
                ? ' · ' . self::t($lang, 'तिर्न बाँकी', 'भुगतान बाकी', 'to pay', 'ચૂકવવાનું બાકી') : '');
            if ($status === 'pending' && (int) $b['is_cod'] !== 1) {
                $m['links'][] = ['label' => self::t($lang, '💳 अहिले तिर्ने', '💳 अभी भुगतान करें', '💳 Pay now', '💳 હમણાં ચૂકવો'), 'url' => appUrl('pay.php?pnr=' . rawurlencode((string) $b['pnr']))];
            }
            if ($status === 'confirmed') {
                try {
                    require_once INCLUDE_PATH . '/ticket.php';
                    $m['links'][] = ['label' => self::t($lang, '🧾 टिकट (फोटो)', '🧾 टिकट (फोटो)', '🧾 Ticket (picture)', '🧾 ટિકિટ (ફોટો)'), 'url' => Ticket::imageUrl((string) $b['pnr'])];
                } catch (Throwable $e) {
                    // the ticket picture is optional here
                }
            }
            $m['links'][] = ['label' => self::t($lang, '📍 मेरो यात्रा / बस ट्र्याक', '📍 मेरी यात्रा / बस ट्रैक', '📍 My trip / track the bus', '📍 મારી યાત્રા'),
                'url' => appUrl('#/my?pnr=' . rawurlencode((string) $b['pnr']))];
        } else {
            $txt[] = self::t($lang, '🔒 नाम, सिट र टिकट बुक गर्ने नम्बरलाई मात्र देखिन्छ।', '🔒 नाम, सीट और टिकट सिर्फ़ बुकिंग वाले नंबर को दिखते हैं।',
                '🔒 Names, seats and the ticket are shown to the booking\'s own number only.', '🔒 નામ, સીટ અને ટિકિટ ફક્ત બુકિંગના નંબરને દેખાય છે.');
        }
        $m['buttons'] = [
            ['n' => '1', 'label' => self::t($lang, '📍 बस कहाँ छ?', '📍 बस कहाँ है?', '📍 Where is the bus?', '📍 બસ ક્યાં છે?')],
            ['n' => '2', 'label' => self::t($lang, '📞 अफिससँग कुरा', '📞 ऑफिस से बात', '📞 Talk to the office', '📞 ઓફિસ સાથે વાત')],
            ['n' => '3', 'label' => self::t($lang, '🔢 अर्को PNR', '🔢 दूसरा PNR', '🔢 Another PNR', '🔢 બીજો PNR')],
            $back,
        ];
        $m['text'] = implode("\n", $txt);
        return $m;
    }

    /* =================================================================
     *  Live data
     * ================================================================= */

    /** 'toNepal' / 'toIndia' that have an active route, toNepal first. @return list<string> */
    private static function dirs(): array
    {
        require_once INCLUDE_PATH . '/quickticket.php';
        $have = [];
        foreach (QuickTicket::routes() as $r) {
            $have[(string) $r['direction']] = true;
        }
        return array_values(array_filter(['toNepal', 'toIndia'], static fn(string $d): bool => isset($have[$d])));
    }

    /** Boarding stops (ON) of every active route this way, in Admin order. @return list<array{rid:int,name:string,time:?string}> */
    private static function boardOpts(string $dir): array
    {
        require_once INCLUDE_PATH . '/quickticket.php';
        $out = [];
        $seen = [];
        foreach (QuickTicket::routes() as $r) {
            if ((string) $r['direction'] !== $dir) {
                continue;
            }
            foreach (Boarding::stopsFor((int) $r['id']) as $s) {
                $k = mb_strtolower(trim((string) $s['name']));
                if ($k === '' || isset($seen[$k])) {
                    continue;
                }
                $seen[$k] = true;
                $out[] = ['rid' => (int) $r['id'], 'name' => (string) $s['name'], 'time' => $s['time']];
            }
        }
        return array_slice($out, 0, 20);
    }

    /** Drop stops (ON) of one route. @return list<array{name:string}> */
    private static function dropOpts(int $rid): array
    {
        if ($rid <= 0) {
            return [];
        }
        $out = [];
        foreach (Boarding::allStopsFor($rid, 'drop') as $s) {
            if ($s['active'] && trim((string) $s['name']) !== '') {
                $out[] = ['name' => (string) $s['name']];
            }
        }
        if ($out === []) {
            $r = Database::fetch('SELECT to_city FROM routes WHERE id = :r', ['r' => $rid]);
            if ($r !== null) {
                $out[] = ['name' => (string) $r['to_city']];
            }
        }
        return array_slice($out, 0, 20);
    }

    /** Today (if the pickup has not passed), tomorrow, the day after. @return list<string> */
    private static function dateOpts(array $st): array
    {
        $today = todayISO();
        $out   = [];
        $bt    = (string) ($st['d']['btime'] ?? '');
        $okToday = true;
        if ($bt !== '' && preg_match('/^(\d{1,2}):(\d{2})/', $bt, $m) === 1) {
            $ts = strtotime($today . ' ' . sprintf('%02d:%02d:00', (int) $m[1], (int) $m[2]));
            $okToday = $ts !== false && $ts > time() + 1800;
        }
        if ($okToday) {
            $out[] = $today;
        }
        $out[] = addDaysISO($today, 1);
        $out[] = addDaysISO($today, 2);
        if (!$okToday) {
            $out[] = addDaysISO($today, 3);
        }
        return $out;
    }

    private static function parseDate(string $raw): string
    {
        $raw = trim(strtr($raw, ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9']));
        $d = '';
        if (preg_match('/^(\d{1,2})[\/\-.](\d{1,2})(?:[\/\-.](\d{2,4}))?$/', $raw, $m) === 1) {
            $y = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : (int) date('Y');
            $y = $y < 100 ? 2000 + $y : $y;
            if (checkdate((int) $m[2], (int) $m[1], $y)) {
                $d = sprintf('%04d-%02d-%02d', $y, (int) $m[2], (int) $m[1]);
            }
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            $d = $raw;
        } else {
            try {
                require_once INCLUDE_PATH . '/ticketbot.php';
                $p = TicketBot::parse($raw);
                $d = (string) ($p['date'] ?? '');
            } catch (Throwable $e) {
                $d = '';
            }
        }
        if ($d !== '' && preg_match('/^\d{1,2}[\/\-.]\d{1,2}$/', $raw) === 1 && $d < todayISO()) {
            $d = sprintf('%04d', (int) substr($d, 0, 4) + 1) . substr($d, 4);   // "5/1" in December = next January
        }
        if (!Security::isValidDate($d) || $d < todayISO() || $d > addDaysISO(todayISO(), 90)) {
            return '';
        }
        return $d;
    }

    /** The sentence the booking card / the WhatsApp sale engine reads. */
    private static function bookingLine(array $d): string
    {
        $date = (string) ($d['date'] ?? '');
        $pax  = (int) ($d['pax'] ?? 0);
        $board = trim((string) ($d['board'] ?? ''));
        if (!Security::isValidDate($date) || $pax < 1 || $board === '') {
            return '';
        }
        $drop = trim((string) ($d['drop'] ?? ''));
        return formatDate($date, 'j M Y') . ' ' . $pax . ' seat ' . self::short($board) . ' bata' . ($drop !== '' ? ' ' . self::short($drop) : '');
    }

    private static function stopFare(int $rid, ?string $board, ?string $drop): float
    {
        $route = Database::fetch('SELECT id, from_city, to_city FROM routes WHERE id = :r', ['r' => $rid]);
        return $route === null ? 0.0 : Fare::perSeatFor($route, $board, $drop);
    }

    /** @return list<string> */
    private static function fareLines(string $lang): array
    {
        $b = Fare::board();
        $out = [self::t($lang, '💰 भाडा (प्रति सिट, सेयरिङ AC स्लिपर)', '💰 किराया (प्रति सीट, शेयरिंग AC स्लीपर)', '💰 Fares (per berth, sharing AC sleeper)', '💰 ભાડું (પ્રતિ સીટ, શેરિંગ AC સ્લીપર)')];
        if ($b['go'] !== []) {
            $out[] = '';
            $out[] = '🚌 ' . self::dirLabel('toNepal', $lang);
            foreach (array_slice($b['go'], 0, 12) as $r) {
                $out[] = '• ' . self::short((string) $r['name']) . ((string) ($r['time'] ?? '') !== '' ? ' (' . self::clock((string) $r['time']) . ')' : '') . ' — ' . inr((float) $r['fare']);
            }
        }
        if ($b['back'] !== []) {
            $out[] = '';
            $out[] = '🚌 ' . self::dirLabel('toIndia', $lang) . ' — ' . self::t($lang, 'ओर्लने ठाउँ अनुसार', 'उतरने की जगह के हिसाब से', 'by drop point', 'ઉતરવાની જગ્યા મુજબ');
            foreach (array_slice($b['back'], 0, 12) as $r) {
                $out[] = '• ' . self::short((string) $r['name']) . ' — ' . inr((float) $r['fare']);
            }
        }
        if ($b['go'] === [] && $b['back'] === []) {
            $out[] = '• ' . self::dirLabel('toNepal', $lang) . ': ' . inr((float) $b['defaults']['toNepal']);
            $out[] = '• ' . self::dirLabel('toIndia', $lang) . ': ' . inr((float) $b['defaults']['toIndia']);
        }
        if ((float) $b['private']['single'] > 0 || (float) $b['private']['double'] > 0) {
            $out[] = '';
            $out[] = '🔒 ' . self::t($lang, 'प्राइभेट केबिन: ', 'प्राइवेट केबिन: ', 'Private cabin: ', 'પ્રાઇવેટ કેબિન: ')
                . ((float) $b['private']['single'] > 0 ? self::t($lang, '१ जना ', '1 यात्री ', '1 person ', '1 મુસાફર ') . inr((float) $b['private']['single']) : '')
                . ((float) $b['private']['double'] > 0 ? ' · ' . self::t($lang, '२ जना ', '2 यात्री ', '2 people ', '2 મુસાફર ') . inr((float) $b['private']['double']) : '');
        }
        $out[] = '';
        $out[] = self::t($lang, 'Online र काउन्टरमा भाडा उस्तै। छुट / अफर बुकिङ पेजमा देखिन्छ।', 'Online और काउंटर पर किराया एक जैसा। छूट / ऑफर बुकिंग पेज पर दिखते हैं।',
            'Same fare online and at the counter. Discounts / offers show on the booking page.', 'Online અને કાઉન્ટર પર ભાડું સરખું.');
        return $out;
    }

    /** An answer from the local brain (WaLocal), for the canned question. '' = none. */
    private static function local(array $c, string $question, string $lang): string
    {
        try {
            require_once INCLUDE_PATH . '/walocal.php';
            $ctx = (array) $c['raw'];
            $ctx['role'] = (string) $c['role'];
            $ctx['phone'] = (string) $c['phone'];
            $r = WaLocal::answerWeb($ctx, $question, $lang === 'gu' ? 'en' : $lang);
            $t = trim((string) ($r['text'] ?? ''));
            // the WhatsApp-style "write 'ticket'" tail is replaced by the menu's own buttons
            $t = (string) preg_replace('/\n*[^\n]*["“](?:ticket|khali seat[^"”]*)["”][^\n]*$/u', '', $t);
            return trim($t);
        } catch (Throwable $e) {
            Logger::warning('ChatMenu local failed: ' . $e->getMessage(), [], 'ai');
            return '';
        }
    }

    /** The office, the counters, the Nepal team and the 24-hour line, as tap-to-call rows. @return list<array{label:string,tel:string}> */
    private static function officeCalls(string $lang, int $max = 12): array
    {
        $co  = Settings::company();
        $out = [];
        $seen = [];
        $add = static function (string $label, string $phone) use (&$out, &$seen): void {
            $tel = self::telOf($phone);
            if ($tel === '' || isset($seen[$tel])) {
                return;
            }
            $seen[$tel] = true;
            $out[] = ['label' => $label, 'tel' => $tel, 'show' => trim($phone)];
        };
        $add(self::t($lang, '🏢 मुख्य कार्यालय', '🏢 मुख्य कार्यालय', '🏢 Head office', '🏢 મુખ્ય કાર્યાલય'), (string) $co['phone']);
        foreach (preg_split('/\s*·\s*|\s*\|\s*|\n/u', (string) $co['counters']) ?: [] as $part) {
            if (preg_match('/^(.*?)\s*(\+?[\d][\d\s\-]{8,})$/u', trim($part), $m) === 1) {
                $add('📍 ' . trim($m[1]), $m[2]);
            }
        }
        try {
            foreach (Settings::nepalTeam() as $r) {
                $np = str_starts_with(self::telOf((string) $r['phone']), '+977');
                $add(($np ? '🇳🇵 ' : '👤 ') . ($lang === 'ne' ? (string) $r['roleNe'] : (string) $r['role']) . ' — ' . (string) $r['name'], (string) $r['phone']);
            }
        } catch (Throwable $e) {
            // Nepal rows are optional
        }
        if ((string) ($co['phone247'] ?? '') !== '') {
            $add(self::t($lang, '🕐 २४ घण्टा लाइन', '🕐 24 घंटे लाइन', '🕐 24-hour line', '🕐 24 કલાક લાઇન'), (string) $co['phone247']);
        }
        return array_slice($out, 0, $max);
    }

    /**
     * cb2: the office's own agent list (chatbot_agents, admin/chatbot.php), available rows only.
     * [] when the table is missing or empty — the menu then keeps the old public directory answer.
     * @return list<array<string,mixed>>
     */
    public static function agentRows(bool $fresh = false): array
    {
        static $rows = null;
        if ($rows === null || $fresh) {
            try {
                $rows = Database::fetchAll('SELECT id, name, phone, whatsapp, location, location_code FROM chatbot_agents
                    WHERE is_available = 1 AND name <> \'\' AND phone <> \'\' ORDER BY sort_order, location, name LIMIT 200');
            } catch (Throwable $e) {
                $rows = [];
            }
        }
        return $rows;
    }

    /** cb2: the towns, in list order, when the list is long enough to ask for a town first (> 8 agents in 2+ towns). @return list<string> */
    private static function agentTowns(): array
    {
        $rows = self::agentRows();
        if (count($rows) <= 8) {
            return [];
        }
        $towns = [];
        foreach ($rows as $r) {
            $t = trim((string) $r['location']);
            if ($t !== '' && !in_array($t, $towns, true)) {
                $towns[] = $t;
            }
        }
        return count($towns) >= 2 ? array_slice($towns, 0, 9) : [];
    }

    /** cb2: tap-to-call rows (+ WhatsApp links) for agent rows. @return array{0:list<array<string,string>>,1:list<array<string,string>>} */
    private static function agentCalls(array $rows, bool $withTown = true): array
    {
        $calls = $links = [];
        foreach (array_slice($rows, 0, 12) as $r) {
            $tel = self::telOf((string) $r['phone']);
            if ($tel === '') {
                continue;
            }
            $calls[] = ['label' => ($withTown ? '📍 ' . self::short((string) $r['location']) . ' — ' : '👤 ') . trim((string) $r['name']), 'tel' => $tel, 'show' => trim((string) $r['phone'])];
            $wa = preg_replace('/\D/', '', self::telOf((string) ($r['whatsapp'] ?? ''))) ?? '';
            if ($wa !== '' && count($links) < 6) {
                $links[] = ['label' => '💬 ' . trim((string) $r['name']), 'url' => 'https://wa.me/' . $wa];
            }
        }
        return [$calls, $links];
    }

    /** "+91 91048 01507" -> "+919104801507"; a bare Nepali mobile gets +977, a bare 10-digit Indian +91. */
    private static function telOf(string $phone): string
    {
        $p = trim($phone);
        $d = preg_replace('/\D/', '', $p) ?? '';
        if ($d === '') {
            return '';
        }
        if (str_starts_with($p, '+')) {
            return '+' . $d;
        }
        if (strlen($d) === 10) {
            return (preg_match('/^9[78]/', $d) === 1 ? '+977' : '+91') . $d;
        }
        return strlen($d) >= 11 ? '+' . $d : '';
    }

    private static function chatDigits(): string
    {
        try {
            require_once INCLUDE_PATH . '/sitefacts.php';
            return SiteFacts::chatDigits();
        } catch (Throwable $e) {
            return preg_replace('/\D/', '', Settings::officeWhatsApp()) ?? '';
        }
    }

    /** @return list<array{key:string,label:string}> */
    private static function faqItems(string $lang): array
    {
        $items = [
            ['key' => 'docs',     'label' => self::t($lang, '🪪 बोर्डर कागजात', '🪪 बॉर्डर के कागज़', '🪪 Border documents', '🪪 બોર્ડર દસ્તાવેજ')],
            ['key' => 'luggage',  'label' => self::t($lang, '🧳 सामान नियम', '🧳 सामान नियम', '🧳 Luggage rules', '🧳 સામાન નિયમ')],
            ['key' => 'refund',   'label' => self::t($lang, '🔄 रद्द / फिर्ता नीति', '🔄 रद्द / रिफंड नीति', '🔄 Cancellation / refund', '🔄 રદ / રિફંડ')],
            ['key' => 'pay',      'label' => self::t($lang, '💳 भुक्तानी तरिका', '💳 भुगतान के तरीके', '💳 Ways to pay', '💳 ચુકવણી રીત')],
            ['key' => 'paynp',    'label' => self::t($lang, '🇳🇵 नेपालबाट तिर्ने', '🇳🇵 नेपाल से भुगतान', '🇳🇵 Paying from Nepal', '🇳🇵 નેપાળથી ચુકવણી')],
            ['key' => 'meals',    'label' => self::t($lang, '🍽️ खाना / रोकिने ठाउँ', '🍽️ खाना / रुकने की जगह', '🍽️ Meal halts', '🍽️ જમવાનું / રોકાણ')],
            ['key' => 'bus',      'label' => self::t($lang, '🛏️ बसमा के-के सुविधा', '🛏️ बस में सुविधाएँ', '🛏️ Bus amenities', '🛏️ બસ સુવિધા')],
            ['key' => 'women',    'label' => self::t($lang, '👩 महिला यात्रु सुरक्षा', '👩 महिला यात्री सुरक्षा', '👩 Women travelling alone', '👩 મહિલા સુરક્ષા')],
            ['key' => 'change',   'label' => self::t($lang, '✏️ नाम / मिति बदल्ने', '✏️ नाम / तारीख बदलना', '✏️ Change name / date', '✏️ નામ / તારીખ બદલો')],
            ['key' => 'nepal',    'label' => self::t($lang, '🏢 नेपाल कार्यालय', '🏢 नेपाल ऑफिस', '🏢 Nepal office', '🏢 નેપાળ ઓફિસ')],
        ];
        foreach (self::customFaq() as $f) {
            $q = (string) ($f['question_' . ($lang === 'gu' ? 'en' : $lang)] ?? '');
            $q = $q !== '' ? $q : (string) $f['question_ne'];
            $items[] = ['key' => 'c' . (int) $f['id'], 'label' => '💬 ' . mb_substr($q, 0, 60)];
        }
        return $items;
    }

    /** The office's own questions (admin/chatbot.php). @return list<array<string,mixed>> */
    private static function customFaq(): array
    {
        static $rows = null;
        if ($rows === null) {
            try {
                $rows = Database::fetchAll('SELECT * FROM chatbot_faq WHERE is_active = 1 ORDER BY sort_order, id LIMIT 15');
            } catch (Throwable $e) {
                $rows = [];
            }
        }
        return $rows;
    }

    private static function faqAnswer(string $key, array $c, string $lang): string
    {
        $pl = in_array($lang, ['hi', 'ne'], true) ? $lang : 'en';
        $page = static function (string $k) use ($pl): string {
            require_once INCLUDE_PATH . '/routepages.php';
            require_once INCLUDE_PATH . '/travelguide.php';
            $bag = TravelGuide::luggage();
            $a = RoutePages::faqAnswer($k, $pl);
            return str_replace(['{FREE}', '{CABIN}', ' /travel-info'], [(string) $bag['free'], (string) $bag['cabin'], ' ' . appUrl('travel-info')], $a);
        };
        $officeLine = "\n📞 " . Settings::officePhone();
        switch ($key) {
            case 'docs':
                $a = $page('a1');
                return $a !== '' ? '🪪 ' . $a . $officeLine : '';
            case 'luggage':
                $a = $page('a6');
                return $a !== '' ? '🧳 ' . $a . $officeLine : '';
            case 'paynp':
                $a = $page('a3');
                return $a !== '' ? '🇳🇵 ' . $a . $officeLine : self::local($c, 'payment kasari garne', $lang);
            case 'women':
                $a = $page('a4');
                return $a !== '' ? '👩 ' . $a . $officeLine : '';
            case 'change':
                $a = $page('a5');
                return $a !== '' ? '✏️ ' . $a . $officeLine : '';
            case 'refund':
                return self::local($c, 'refund policy', $lang);
            case 'pay':
                return self::local($c, 'payment kasari garne', $lang);
            case 'nepal':
                return self::local($c, 'nepal office number', $lang);
            case 'bus':
                require_once INCLUDE_PATH . '/travelguide.php';
                $f = TravelGuide::facilities();
                return '🛏️ ' . self::t($lang, 'बसमा:', 'बस में:', 'On the bus:', 'બસમાં:') . "\n• " . implode("\n• ", $f);
            case 'meals':
                return self::mealLines($lang);
        }
        if (str_starts_with($key, 'c')) {
            $id = (int) substr($key, 1);
            foreach (self::customFaq() as $f) {
                if ((int) $f['id'] === $id) {
                    $a = (string) ($f['answer_' . ($lang === 'gu' ? 'en' : $lang)] ?? '');
                    return '💬 ' . ($a !== '' ? $a : (string) $f['answer_ne']);
                }
            }
        }
        return self::t($lang, 'यसको जवाफ अफिसले दिन्छ:', 'इसका जवाब ऑफिस देगा:', 'The office answers this:', 'આનો જવાબ ઓફિસ આપશે:') . $officeLine;
    }

    private static function mealLines(string $lang): string
    {
        require_once INCLUDE_PATH . '/travelhelp.php';
        require_once INCLUDE_PATH . '/quickticket.php';
        $lines = [self::t($lang, '🍽️ खाना / चिया रोकिने ठाउँ (समय अनुमानित):', '🍽️ खाना / चाय रुकने की जगह (समय अनुमानित):', '🍽️ Meal / tea halts (times approximate):', '🍽️ જમવા / ચા રોકાણ:')];
        $done = [];
        foreach (QuickTicket::routes() as $r) {
            $dir = (string) $r['direction'];
            if (isset($done[$dir])) {
                continue;
            }
            $halts = TravelHelp::foodHalts((int) $r['id'], (string) $r['dep_time']);
            if ($halts === []) {
                continue;
            }
            $done[$dir] = true;
            $lines[] = '';
            $lines[] = '🚌 ' . self::dirLabel($dir, $lang);
            foreach (array_slice($halts, 0, 8) as $h) {
                $lines[] = '• ' . (string) $h['name'] . ((string) $h['clock'] !== '' ? ' ~' . self::clock((string) $h['clock']) : '')
                    . ((int) $h['haltMin'] > 0 ? ' (' . (int) $h['haltMin'] . ' ' . self::t($lang, 'मिनेट', 'मिनट', 'min', 'મિનિટ') . ')' : '');
            }
        }
        if (count($lines) === 1) {
            $lines[] = self::t($lang, 'बाटोमा खाना र चियाका लागि बस रोकिन्छ — ठाउँ ड्राइभर / अफिसले बताउँछ।', 'रास्ते में खाने और चाय के लिए बस रुकती है — जगह ड्राइवर / ऑफिस बताएगा।',
                'The bus stops on the way for meals and tea — the crew / office will tell you where.', 'રસ્તામાં જમવા માટે બસ રોકાય છે.');
        }
        return implode("\n", $lines);
    }

    /* ---- bookings ---- */

    private static function pnrNorm(string $raw): string
    {
        $t = strtoupper(trim(strtr($raw, ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9'])));
        if (preg_match('/SHG[-\s]?(\d{4})[-\s]?(\d{2,6})/', $t, $m) === 1) {
            return 'SHG-' . $m[1] . '-' . str_pad($m[2], 5, '0', STR_PAD_LEFT);
        }
        if (preg_match('/^\d{1,6}$/', $t) === 1) {
            return 'SHG-' . date('Y') . '-' . str_pad($t, 5, '0', STR_PAD_LEFT);
        }
        return '';
    }

    /** @return array<string,mixed>|null */
    private static function bookingRow(string $pnr): ?array
    {
        if ($pnr === '') {
            return null;
        }
        try {
            return Database::fetch(
                "SELECT b.id, b.pnr, b.status, b.is_cod, b.total_amount, b.contact_phone, b.alt_phone, b.sold_by_admin_id, b.booked_by_admin_id,
                        bl.travel_date, bl.boarding_stop, bl.drop_stop, bl.boarding_time, r.from_city, r.to_city
                   FROM bookings b
              LEFT JOIN booking_legs bl ON bl.id = (SELECT MIN(x.id) FROM booking_legs x WHERE x.booking_id = b.id)
              LEFT JOIN schedules s ON s.id = bl.schedule_id
              LEFT JOIN routes r ON r.id = s.route_id
                  WHERE b.pnr = :p LIMIT 1",
                ['p' => $pnr]
            );
        } catch (Throwable $e) {
            Logger::warning('ChatMenu booking read failed: ' . $e->getMessage(), [], 'ai');
            return null;
        }
    }

    private static function phoneMatches(array $b, string $phone): bool
    {
        $p = normalisePhone($phone);
        return $p !== '' && (normalisePhone((string) $b['contact_phone']) === $p || normalisePhone((string) ($b['alt_phone'] ?? '')) === $p);
    }

    /** The office sees every booking; an agent / counter only what they sold. */
    private static function staffMaySee(array $c, array $b): bool
    {
        if ($c['role'] === 'admin') {
            return true;
        }
        $me = (int) $c['adminId'];
        return $me > 0 && ((int) ($b['sold_by_admin_id'] ?? 0) === $me || (int) ($b['booked_by_admin_id'] ?? 0) === $me);
    }

    /** @return list<array{pnr:string,status:string,travel_date:string}> */
    private static function ownTickets(string $phone): array
    {
        $p = normalisePhone($phone);
        if ($p === '') {
            return [];
        }
        try {
            return Database::fetchAll(
                "SELECT b.pnr, b.status, MIN(bl.travel_date) AS travel_date
                   FROM bookings b JOIN booking_legs bl ON bl.booking_id = b.id
                  WHERE (b.contact_phone = :p OR b.alt_phone = :p2) AND b.status IN ('confirmed', 'pending') AND bl.travel_date >= :d
                  GROUP BY b.id, b.pnr, b.status ORDER BY travel_date ASC, b.id DESC LIMIT 5",
                ['p' => $p, 'p2' => $p, 'd' => todayISO()]
            );
        } catch (Throwable $e) {
            return [];
        }
    }

    /* ---- हिसाब ---- */

    private static function hisabOn(array $c): bool
    {
        if (!in_array((string) $c['role'], ['staff', 'admin'], true) || (int) $c['adminId'] <= 0) {
            return false;
        }
        if (!is_file(INCLUDE_PATH . '/hisabbot.php')) {
            return false;
        }
        require_once INCLUDE_PATH . '/hisabbot.php';
        return HisabBot::on() && Settings::getBool('chatmenu_hisab_on', true);
    }

    /** @return array<string,mixed> */
    private static function hisabWho(array $c): array
    {
        $admin = is_array($c['admin']) ? $c['admin'] : [];
        if ((int) ($admin['id'] ?? 0) <= 0) {
            $admin = Database::fetch('SELECT id, username, full_name, role FROM admins WHERE id = :i', ['i' => (int) $c['adminId']]) ?? [];
        }
        // the office = manager / superadmin (AiTools role 'admin'); an agent or a counter never
        return HisabBot::who($admin, (string) $c['role'] === 'admin');
    }

    /* =================================================================
     *  Words
     * ================================================================= */

    /** A short word that names a screen ("bhada", "समय", "हिसाब"). '' = none. */
    private static function jump(string $low, string $role): string
    {
        $map = [
            'book_dir' => ['ticket', 'tikat', 'book', 'booking', 'टिकट', 'बुक', 'बुकिङ', 'ટિકિટ'],
            'fare'     => ['bhada', 'bhaada', 'fare', 'fares', 'price', 'kiraya', 'भाडा', 'किराया', 'ભાડું'],
            'sched'    => ['time', 'samay', 'timetable', 'schedule', 'समय', 'टाइम', 'સમય'],
            'seats'    => ['seat', 'khali seat', 'seats', 'सिट', 'सीट', 'खाली सिट', 'ખાલી સીટ'],
            'status'   => ['pnr', 'status', 'mero ticket', 'my ticket', 'स्थिति', 'मेरो टिकट', 'मेरी टिकट'],
            'track'    => ['track', 'bus kaha', 'location', 'ट्र्याक', 'बस कहाँ'],
            'help'     => ['agent', 'call', 'phone', 'office', 'helpline', 'एजेन्ट', 'फोन', 'अफिस', 'હેલ્પલાઇન'],
            'faq'      => ['faq', 'prashna', 'प्रश्न', 'सवाल'],
            'lang'     => ['language', 'bhasa', 'bhasha', 'भाषा', 'ભાષા'],
        ];
        if (in_array($role, ['staff', 'admin'], true)) {
            $map = ['hisab' => ['hisab', 'hisaab', 'हिसाब', 'हिसाब किताब', 'હિસાબ']] + $map;
        }
        foreach ($map as $to => $words) {
            if (in_array($low, $words, true)) {
                return $to;
            }
        }
        return '';
    }

    /** "3", "३", "3️⃣", "teen" -> 3; null = not a number. */
    private static function num(string $low): ?int
    {
        $t = trim(strtr($low, ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9',
            '૦' => '0', '૧' => '1', '૨' => '2', '૩' => '3', '૪' => '4', '૫' => '5', '૬' => '6', '૭' => '7', '૮' => '8', '૯' => '9']));
        $t = (string) preg_replace('/[\x{FE0F}\x{20E3}]/u', '', $t);
        $t = trim($t, " .)-:");
        if ($t === '🔟') {
            return 10;
        }
        if (preg_match('/^\d{1,2}$/', $t) === 1) {
            return (int) $t;
        }
        return self::NUMWORDS[$t] ?? null;
    }

    private static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = (string) preg_replace('/[\s]+/u', ' ', $s);
        return trim($s, " \t\n\r\0\x0B?!।.,");
    }

    private static function langOf(array $st): string
    {
        $l = (string) ($st['lang'] ?? '');
        return in_array($l, self::LANGS, true) ? $l : 'ne';
    }

    private static function guessLang(string $text): string
    {
        if (preg_match('/\p{Gujarati}/u', $text) === 1) {
            return 'gu';
        }
        return 'ne';
    }

    private static function greeting(array $c, string $lang): string
    {
        $h = (int) date('G');
        $g = $h < 12 ? self::t($lang, 'शुभ प्रभात', 'सुप्रभात', 'Good morning', 'સુપ્રભાત')
            : ($h < 17 ? self::t($lang, 'शुभ दिन', 'नमस्ते', 'Good afternoon', 'નમસ્તે') : self::t($lang, 'शुभ सन्ध्या', 'शुभ संध्या', 'Good evening', 'શુભ સાંજ'));
        $name = trim((string) $c['name']);
        return '🙏 ' . $g . ($name !== '' ? ', ' . mb_substr($name, 0, 30) : '') . '!';
    }

    private static function dirLabel(string $dir, string $lang): string
    {
        return $dir === 'toNepal'
            ? self::t($lang, 'गुजरात → नेपाल (रुपैडिहा)', 'गुजरात → नेपाल (रुपईडीहा)', 'Gujarat → Nepal (Rupaidiha)', 'ગુજરાત → નેપાળ (રૂપૈડીહા)')
            : self::t($lang, 'नेपाल (रुपैडिहा) → गुजरात', 'नेपाल (रुपईडीहा) → गुजरात', 'Nepal (Rupaidiha) → Gujarat', 'નેપાળ (રૂપૈડીહા) → ગુજરાત');
    }

    private static function clock(string $time): string
    {
        if (preg_match('/^(\d{1,2}):(\d{2})/', $time, $m) !== 1) {
            return $time;
        }
        $h = (int) $m[1];
        return ($h % 12 === 0 ? 12 : $h % 12) . ':' . $m[2] . ($h < 12 ? ' AM' : ' PM');
    }

    /** "Surat - Kamrej Char Rasta (Hotel X)" -> the label as the office wrote it, capped. */
    private static function short(string $name): string
    {
        $n = trim($name);
        return mb_strlen($n) > 48 ? mb_substr($n, 0, 46) . '…' : $n;
    }

    private static function t(string $lang, string $ne, string $hi, string $en, string $gu = ''): string
    {
        return match ($lang) {
            'hi' => $hi,
            'en' => $en,
            'gu' => $gu !== '' ? $gu : $en,
            default => $ne,
        };
    }

    /* =================================================================
     *  WhatsApp rendering: numbers as keycaps, calls and links as lines
     * ================================================================= */

    /** @param list<array<string,mixed>> $msgs */
    public static function waText(array $msgs, string $lang): string
    {
        $caps = ['0' => '0️⃣', '1' => '1️⃣', '2' => '2️⃣', '3' => '3️⃣', '4' => '4️⃣', '5' => '5️⃣', '6' => '6️⃣', '7' => '7️⃣', '8' => '8️⃣', '9' => '9️⃣', '10' => '🔟'];
        $out = [];
        foreach ($msgs as $m) {
            $lines = [trim((string) ($m['text'] ?? ''))];
            foreach ((array) ($m['calls'] ?? []) as $cl) {
                $lines[] = $cl['label'] . ': ' . ($cl['show'] ?? $cl['tel']);
            }
            foreach ((array) ($m['links'] ?? []) as $l) {
                if (isset($l['url'])) {
                    $lines[] = $l['label'] . ': ' . $l['url'];
                }
            }
            $btn = [];
            $zero = '';
            foreach ((array) ($m['buttons'] ?? []) as $b) {
                $line = ($caps[$b['n']] ?? $b['n'] . '.') . ' ' . $b['label'];
                if ($b['n'] === '0') {
                    $zero = $line;
                } else {
                    $btn[] = $line;
                }
            }
            if ($btn !== []) {
                $lines[] = '';
                $lines = array_merge($lines, $btn);
            }
            if ($zero !== '') {
                $lines[] = $zero;
            }
            $lines[] = '';
            $lines[] = self::t($lang, '👆 नम्बर मात्र लेखेर पठाउनुहोस्। "0" = पछाडि / मेनु',
                '👆 सिर्फ़ नंबर लिखकर भेजें। "0" = पीछे / मेनू', '👆 Reply with the number only. "0" = back / menu', '👆 ફક્ત નંબર લખી મોકલો. "0" = પાછળ / મેનુ');
            $out[] = implode("\n", array_filter($lines, static fn($x): bool => $x !== null));
        }
        return trim(implode("\n\n", $out));
    }

    /**
     * cb3 (13 Dec 2026, owner: "WhatsApp ma ni button wala banaideu"): the last screen's choices as
     * WhatsApp tap keys for whatsapp/webhook.php (sendWhatsAppInteractive): up to 3 = reply buttons,
     * more = one "📋 छान्नुहोस्" key that opens a list (max 10). Each id is "shg:<number>", which the
     * webhook hands back exactly like the number typed, so the engine itself does not change.
     * body = the screen without the numbered lines (they are the keys now). null = no keys
     * (switch chatmenu_wa_buttons_on off, or a screen that waits for typed text); the numbered
     * text in waText() is still sent whenever WhatsApp refuses the keys.
     *
     * @param list<array<string,mixed>> $msgs
     * @return array<string,mixed>|null
     */
    public static function waUi(array $msgs, string $lang): ?array
    {
        if (!Settings::getBool('chatmenu_wa_buttons_on', true) || $msgs === []) {
            return null;
        }
        $last = $msgs[count($msgs) - 1];
        if (in_array((string) ($last['input'] ?? ''), ['text', 'tel'], true)) {
            return null;
        }
        $keys = [];
        foreach ((array) ($last['buttons'] ?? []) as $b) {
            if ((string) $b['n'] !== '0') {
                $keys[] = ['n' => (string) $b['n'], 'label' => (string) $b['label']];
            }
        }
        foreach ((array) ($last['buttons'] ?? []) as $b) {
            if ((string) $b['n'] === '0') {
                $keys[] = ['n' => '0', 'label' => (string) $b['label']];
            }
        }
        if (!empty($last['home'])) {
            $keys[] = ['n' => 'menu', 'label' => '🏠 ' . trim((string) preg_replace('/^←\s*/u', '', (string) $last['home']))];
        }
        if ($keys === []) {
            return null;
        }
        // the words: every message's text + call lines + links, but not the numbered lines
        $parts = [];
        foreach ($msgs as $m) {
            $lines = [trim((string) ($m['text'] ?? ''))];
            foreach ((array) ($m['calls'] ?? []) as $cl) {
                $lines[] = $cl['label'] . ': ' . ($cl['show'] ?? $cl['tel']);
            }
            foreach ((array) ($m['links'] ?? []) as $l) {
                if (isset($l['url'])) {
                    $lines[] = $l['label'] . ': ' . $l['url'];
                }
            }
            $parts[] = trim(implode("\n", array_filter($lines, static fn($x): bool => $x !== '')));
        }
        $body = trim(implode("\n\n", array_filter($parts, static fn($x): bool => $x !== '')));
        /* A long screen (the fare list ~950 chars, more when fares are added) would pass WhatsApp's 1024 limit for a
           key message and lose its keys: its words go first as their own message ('pre', sent by whatsapp/webhook.php),
           and the keys follow under one short line. */
        $pre = '';
        if (mb_strlen($body) > 760) {
            $pre  = $body;
            $body = self::t($lang, '👆 माथि हेर्नुहोस्।', '👆 ऊपर देखिए।', '👆 See above.', '👆 ઉપર જુઓ.');
        }
        $body .= "\n\n" . (count($keys) <= 3
            ? self::t($lang, '👇 तलको बटन थिच्नुहोस्', '👇 नीचे का बटन दबाइए', '👇 Tap a button below', '👇 નીચેનું બટન દબાવો')
            : self::t($lang, '👇 "📋 छान्नुहोस्" थिचेर रोज्नुहोस्', '👇 "📋 चुनें" दबाकर चुनिए', '👇 Tap "📋 Choose" to pick', '👇 "📋 પસંદ કરો" દબાવો'));
        $clip = static function (string $t, int $max): string {
            $t = trim((string) preg_replace('/\s+/u', ' ', $t));
            return mb_strlen($t) <= $max ? $t : rtrim(mb_substr($t, 0, $max - 1)) . '…';
        };
        $id = static fn(string $n): string => 'shg:' . $n;
        if (count($keys) <= 3) {
            $buttons = [];
            foreach ($keys as $k) {
                $buttons[] = ['id' => $id($k['n']), 'title' => $clip($k['label'], 20)];
            }
            return ['kind' => 'buttons', 'body' => $body, 'buttons' => $buttons] + ($pre !== '' ? ['pre' => $pre] : []);
        }
        $rows = [];
        foreach (array_slice($keys, 0, 10) as $k) {
            $title = ($k['n'] === '0' || $k['n'] === 'menu' ? '' : $k['n'] . '. ') . $k['label'];
            $row = ['id' => $id($k['n']), 'title' => $clip($title, 24)];
            if (mb_strlen(trim($title)) > 24) {
                $row['desc'] = $clip($k['label'], 72);
            }
            $rows[] = $row;
        }
        return ['kind' => 'list', 'body' => $body, 'rows' => $rows,
                'button' => self::t($lang, '📋 छान्नुहोस्', '📋 चुनें', '📋 Choose', '📋 પસંદ કરો')] + ($pre !== '' ? ['pre' => $pre] : []);
    }
}
