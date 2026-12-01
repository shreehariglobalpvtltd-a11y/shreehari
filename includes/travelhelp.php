<?php
/**
 * =====================================================================
 *  includes/travelhelp.php — AI travel help in the customer chat
 *  (app1 B1 / W2, 1 Dec 2026; switch ai_travel_guide_on, default OFF).
 *
 *  api/ai-chat.php asks TravelHelp::answerWeb() before the local brain
 *  (walocal) and the AI provider, for CUSTOMERS / guests only. When the
 *  message is one of five travel questions it answers here, from our own
 *  data, without calling any AI:
 *
 *    food        "khana kaha", "खाना", "nasta", "chiya", "જમવાનું"
 *                -> the meal / tea halts of the trip (route_halts, the
 *                   timetable the office keeps in Admin -> Routes) with the
 *                   approximate clock, + a Google Maps SEARCH button
 *                   "restaurants near <halt>" (labelled as a Google search)
 *    sight       "ghumna", "घुम्ने", "temple", "मन्दिर", "darshan"
 *                -> the owner's own list (travel_guide_places, Admin -> AI
 *                   travel help) and the /explore list (travel_places, near
 *                   stop = the town); none -> a labelled Google search
 *    directions  "bato", "बाटो", "kasari jane", "location"
 *                -> Google driving directions to our office / pickup pins
 *                   (SiteFacts::directionsUrl)
 *    bus_phone   "bus ko number", "driver number"
 *                -> the trip's public bus line (SiteFacts::publicBusForBooking)
 *                   or the public bus lines (SiteFacts::busLines); none -> null
 *                   so walocal's crew answer runs as before
 *    install     "app download", "install", "apk"
 *                -> /downloads/S-Hari-Travel.apk + iPhone Share -> Add to Home Screen
 *
 *  OWNER RULE "realistic only": no restaurant, temple, price, timing or
 *  phone is ever typed in this file. Anything not in our tables is a Google
 *  Maps search link that says it is a Google search, not our recommendation.
 *
 *  Anything else (or any error) -> null: the chat goes on exactly as before.
 * =====================================================================
 */

declare(strict_types=1);

final class TravelHelp
{
    public const KINDS = ['temple', 'sight', 'food', 'stay'];

    /** Halt kinds that are a chance to eat or drink, in route_halts' words. */
    private const FOOD_HALTS = ['meal', 'breakfast', 'lunch', 'dinner', 'tea', 'rest'];
    private const MEAL_HALTS = ['meal', 'breakfast', 'lunch', 'dinner'];

    /**
     * Other spellings of the towns on our corridor, so "नेपालगञ्जमा" or
     * "Nepalganj" finds the rows the owner typed as "Nepalgunj". Spellings
     * only - no fact about any town lives here.
     */
    private const ALIASES = [
        'Nepalgunj'  => ['nepalgunj', 'nepalganj', 'nepalgunja', 'npj', 'नेपालगञ्ज', 'नेपालगंज', 'नेपालगन्ज', 'નેપાળગંજ'],
        'Rupaidiha'  => ['rupaidiha', 'rupaideha', 'rupaidia', 'rupediha', 'रुपैडिहा', 'रुपईडीहा', 'रुपैडीहा', 'रूपईडीहा', 'रुपइडिहा', 'રૂપૈડીહા'],
        'Surat'      => ['surat', 'सुरत', 'सूरत', 'સુરત'],
        'Ahmedabad'  => ['ahmedabad', 'amdavad', 'ahmadabad', 'अहमदाबाद', 'અમદાવાદ'],
        'Rajkot'     => ['rajkot', 'राजकोट', 'રાજકોટ'],
        'Mehsana'    => ['mehsana', 'mahesana', 'मेहसाणा', 'महेसाणा', 'મહેસાણા'],
        'Vadodara'   => ['vadodara', 'baroda', 'वडोदरा', 'बड़ौदा', 'વડોદરા', 'બરોડા'],
        'Lucknow'    => ['lucknow', 'लखनऊ', 'लखनउ', 'લખનૌ'],
        'Kanpur'     => ['kanpur', 'कानपुर', 'કાનપુર'],
        'Jhansi'     => ['jhansi', 'झाँसी', 'झांसी', 'ઝાંસી'],
        'Kota'       => ['kota', 'कोटा', 'કોટા'],
        'Udaipur'    => ['udaipur', 'उदयपुर', 'ઉદયપુર'],
        'Bahraich'   => ['bahraich', 'बहराइच', 'બહરાઇચ'],
    ];

    /* ------------------------------------------------------------------
     *  Switch + entry
     * ------------------------------------------------------------------ */

    public static function on(): bool
    {
        try {
            return Settings::getBool('ai_travel_guide_on', false);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * The website / app chat: a local answer for a travel question, or null.
     *
     * @param array<string,mixed> $ctx AiTools::whoIsWeb()
     * @return array{text:string, actions:list<array{label:string,href:string}>, intent:string}|null
     */
    public static function answerWeb(array $ctx, string $text, string $appLang = ''): ?array
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 300 || !self::on()) {
            return null;
        }
        if (!in_array((string) ($ctx['role'] ?? 'customer'), ['customer', ''], true)) {
            return null;                                   // staff / office keep their own brain
        }
        if (preg_match('/shg[-\s]?\d{4}[-\s]?\d{3,}/iu', $text) === 1) {
            return null;                                   // a PNR question is the ticket brain's
        }
        $intent = self::intent($text);
        if ($intent === '') {
            return null;
        }
        try {
            $lang = self::langOf($text, $appLang);
            $trip = self::ownTrip($ctx);
            $r = match ($intent) {
                'food'       => self::food($text, $lang, $trip),
                'sight'      => self::sight($text, $lang, $trip),
                'directions' => self::directions($text, $lang, $trip),
                'bus_phone'  => self::busPhone($lang, $trip),
                'install'    => self::install($lang),
                default      => null,
            };
        } catch (Throwable $e) {
            Logger::warning('TravelHelp ' . $intent . ' failed: ' . $e->getMessage(), [], 'ai');
            return null;
        }
        if ($r === null || trim($r['text']) === '') {
            return null;
        }
        return ['text' => $r['text'], 'actions' => array_slice($r['actions'], 0, 4), 'intent' => 'travel_' . $intent];
    }

    /* ------------------------------------------------------------------
     *  Which question is it (en / hi / ne / gu, Roman + scripts)
     * ------------------------------------------------------------------ */

    public static function intent(string $text): string
    {
        $t = ' ' . mb_strtolower(trim((string) preg_replace('/[?？!.,;:।॥"\'()]+/u', ' ', $text))) . ' ';
        $w = static fn(string $alts): bool => preg_match('/(?<![\p{L}\p{M}])(?:' . $alts . ')(?![\p{L}\p{M}])/u', $t) === 1;
        $s = static fn(string $alts): bool => preg_match('/(?:' . $alts . ')/u', $t) === 1;

        // A complaint about the food / bus is the office's, not a travel tip.
        if ($w('kharab|kharaab|kharap|complain|complaint|ramro\s+thiena|ramro\s+chhaina|ramro\s+chaina|bekar|refund|cancel')
            || $s('खराब|बेकार|गुनासो|शिकायत|ખરાબ|ફરિયાદ')) {
            return '';
        }

        $appWord = $w('app|apk|application|aap') || $s('एप|ऐप|એપ');
        if ($w('install|instal|apk|play\s*store|playstore') || $s('इन्स्टल|इंस्टॉल|इन्स्टल|ઇન્સ્ટોલ')
            || ($appWord && ($w('download|downlod|link|chahiyo|chahiye|chaiyo|kaha|kahan|kasari|kaise|rakhne|halne|kholne') || $s('डाउनलोड|लिंक|कहाँ|कहां|कसरी|कैसे|राख्ने|ડાઉનલોડ|લિંક|ક્યાં')))) {
            if (!$w('ticket|tikat|pdf') && !$s('टिकट|ટિકિટ')) {
                return 'install';
            }
        }

        $who = $w('bus|bas|driver|drivar|conductor|kandaktar|staff|helper|khalasi|chalak|crew') || $s('बस|ड्राइभर|ड्राइवर|चालक|कन्डक्टर|कंडक्टर|खलासी|બસ|ડ્રાઇવર|કંડક્ટર');
        $num = $w('number|numbar|nambar|nmbr|no|phone|fon|mobile|contact|call') || $s('नम्बर|नंबर|फोन|मोबाइल|सम्पर्क|संपर्क|નંબર|ફોન|મોબાઇલ');
        if ($who && $num && !$w('seat|sit|pnr|ticket|tikat|berth') && !$s('सिट|सीट|टिकट|સીટ|ટિકિટ')) {
            return 'bus_phone';
        }

        if ($w('khana|khaana|khane|khaane|khanu|bhojan|dhaba|dhabha|nasta|nashta|naasta|nasto|khaja|chiya|chiyaa|chai|chay|tea|breakfast|lunch|dinner|meal|meals|food|eat|eating|restaurant|restaurants|jamvanu|jamva|jaman|bhat')
            || $s('खाना|खाने|भोजन|ढाबा|नास्ता|नाश्ता|खाजा|चिया|चाय|जमवा|જમવા|જમવાનું|ભોજન|નાસ્તો|ખાવા|ખાવાનું|ધાબા|ઢાબા') || $w('ચા')) {
            return 'food';
        }

        $sight = $w('ghumna|ghumne|ghumnu|ghumn|ghoomna|ghumne\w*|ghumna\w*|ghumfir|ghumfirr|farva|pharva|temple|temples|mandir|mandira|mandeer|darshan|dharshan|sightseeing|tourist|tourism|attraction|attractions|gumba|monastery|tirth|dham|visit\w*')
            || $s('घुम्न|घुम्ने|घूमने|घुमने|घुमफिर|मन्दिर|मंदिर|दर्शन|तीर्थ|धाम|पर्यटन|गुम्बा|ફરવા|મંદિર|દર્શન|જોવાલાયક|ફરવાલાયક|યાત્રાધામ')
            || str_contains($t, 'places to visit') || str_contains($t, 'place to visit') || str_contains($t, 'sight seeing');
        $officeWord = self::officeWord($t);
        if ($sight && !$officeWord) {
            return 'sight';
        }

        if ($w('bato|baato|location|locaton|lokesan|direction|directions|address|thegana|naksa|naksha|map|route\s+to')
            || preg_match('/(?<![\p{L}\p{M}])(?:kasari|kasri|kaise|kese|kevi\s+rite)\s+(?:jane|janu|jaane|pugne|pugnu|jau|jaun|jayen|jaye|jaaye|jana|pahunche|pahuche|pahunchu|javu|jvu)(?![\p{L}\p{M}])/u', $t) === 1
            || $s('बाटो|कसरी\s*जाने|कसरी\s*पुग्ने|कसरी\s*जानु|कैसे\s*जा|कैसे\s*पहुँच|कैसे\s*पहुंच|लोकेसन|लोकेशन|ठेगाना|नक्सा|नक्शा|દિશા|રસ્તો|કેવી\s*રીતે\s*જ|સરનામું|લોકેશન|નકશો')
            // "office kaha cha", "ऑफिस का पता", "ઓફિસ ક્યાં છે": where our office / pickup is
            || ($officeWord && ($w('kaha|kahaan|kahan|kata|where') || $s('कहाँ|कहां|कता|पता|ક્યાં')))) {
            return 'directions';
        }
        if ($sight) {
            return 'sight';
        }
        return '';
    }

    private static function officeWord(string $t): bool
    {
        return preg_match('/(?<![\p{L}\p{M}])(?:office|ofis|offis|karyalaya|karyalay|counter|pickup|pick\s*up|boarding|chadne|chadhne|parking)/u', $t) === 1
            || preg_match('/कार्यालय|ऑफिस|अफिस|काउन्टर|पिकअप|बोर्डिङ|बोर्डिंग|चढ्ने|चढ़ने|ઓફિસ|કાર્યાલય|પિકઅપ/u', $t) === 1;
    }

    /** ne | hi | en | gu: the message's own language, the app's when a Roman line gives no clue. */
    public static function langOf(string $text, string $appLang = ''): string
    {
        $d = 'en';
        try {
            require_once INCLUDE_PATH . '/ticketbot.php';
            require_once INCLUDE_PATH . '/walocal.php';
            $d = WaLocal::replyLang($text);
        } catch (Throwable $e) {
            $d = 'en';
        }
        if ($d === 'en' && in_array($appLang, ['ne', 'hi', 'gu'], true)
            && preg_match('/(?<![a-z])(where|what|how|when|which|near|eat|food|visit|places|the|is|are|to|please|download|install|number|phone)(?![a-z])/i', $text) !== 1) {
            return $appLang;
        }
        return in_array($d, ['ne', 'hi', 'en', 'gu'], true) ? $d : 'en';
    }

    /* ------------------------------------------------------------------
     *  The trip: the signed-in, VERIFIED customer's own next / current one
     * ------------------------------------------------------------------ */

    /**
     * @param array<string,mixed> $ctx
     * @return array<string,mixed>|null {bookingId, pnr, routeId, scheduleId, date, dep, from, to, boarding, drop}
     */
    public static function ownTrip(array $ctx): ?array
    {
        $phone = (string) ($ctx['phone'] ?? '');             // set by whoIsWeb only when verified
        $uid   = !empty($ctx['verified']) ? (int) ($ctx['userId'] ?? 0) : 0;
        if (($phone === '' || isPlaceholderPhone($phone)) && $uid <= 0) {
            return null;
        }
        $where = [];
        $p     = ['a' => date('Y-m-d', strtotime('-1 day')), 'z' => date('Y-m-d', strtotime('+60 days'))];
        if ($phone !== '' && !isPlaceholderPhone($phone)) {
            $where[] = 'b.contact_phone = :p OR b.alt_phone = :p2';
            $p['p']  = $phone;
            $p['p2'] = $phone;
        }
        if ($uid > 0) {
            $where[] = 'b.user_id = :u';
            $p['u']  = $uid;
        }
        try {
            $r = Database::fetch(
                "SELECT b.id, b.pnr, bl.schedule_id, bl.travel_date, bl.boarding_stop, bl.drop_stop,
                        s.route_id, COALESCE(s.dep_time_override, r.dep_time) AS dep, r.from_city, r.to_city
                   FROM bookings b
                   JOIN booking_legs bl ON bl.booking_id = b.id
                   JOIN schedules s ON s.id = bl.schedule_id
                   JOIN routes r ON r.id = s.route_id
                  WHERE (" . implode(' OR ', $where) . ")
                    AND b.status IN ('confirmed', 'completed')
                    AND bl.travel_date BETWEEN :a AND :z
                  ORDER BY (bl.travel_date < CURDATE()), bl.travel_date, b.id DESC
                  LIMIT 1",
                $p
            );
        } catch (Throwable $e) {
            return null;
        }
        if ($r === null) {
            return null;
        }
        return [
            'bookingId'  => (int) $r['id'],
            'pnr'        => (string) $r['pnr'],
            'routeId'    => (int) $r['route_id'],
            'scheduleId' => (int) $r['schedule_id'],
            'date'       => (string) $r['travel_date'],
            'dep'        => substr((string) $r['dep'], 0, 5),
            'from'       => trim((string) $r['from_city']),
            'to'         => trim((string) $r['to_city']),
            'boarding'   => trim((string) ($r['boarding_stop'] ?? '')),
            'drop'       => trim((string) ($r['drop_stop'] ?? '')),
        ];
    }

    /* ------------------------------------------------------------------
     *  1. Food: the meal / tea halts of the trip
     * ------------------------------------------------------------------ */

    /**
     * The eat-and-drink halts of one route in travel order, with the clock
     * from the timetable: {name, kind, clock, day (0 = departure day),
     * haltMin, approx, landmark}.
     *
     * @return list<array<string,mixed>>
     */
    public static function foodHalts(int $routeId, string $depTime): array
    {
        require_once INCLUDE_PATH . '/boarding.php';
        $line = Boarding::journeyLine(Boarding::lineStops($routeId), Boarding::haltsFor($routeId), $depTime);
        $dep  = Boarding::hmToMin($depTime);
        $out  = [];
        foreach ($line as $it) {
            if (($it['kind'] ?? '') !== 'halt' || !in_array((string) ($it['halt'] ?? ''), self::FOOD_HALTS, true)) {
                continue;
            }
            $off   = $it['offMin'] ?? null;
            $out[] = [
                'name'     => trim((string) $it['name']),
                'kind'     => (string) $it['halt'],
                'clock'    => $off !== null && $dep !== null ? Boarding::minToHm($dep + (int) $off) : (string) ($it['time'] ?? ''),
                'day'      => isset($it['dayPlus']) && $it['dayPlus'] !== null ? (int) $it['dayPlus'] : null,
                'haltMin'  => (int) ($it['haltMin'] ?? 0),
                'approx'   => !empty($it['approx']),
                'landmark' => trim((string) ($it['landmark'] ?? '')),
            ];
        }
        return $out;
    }

    /** The route a food question is about: the trip's, a route the message names, else the first route with halts. */
    private static function routeFor(string $text, ?array $trip): ?array
    {
        if ($trip !== null && $trip['routeId'] > 0) {
            return ['id' => $trip['routeId'], 'dep' => $trip['dep'], 'from' => $trip['from'], 'to' => $trip['to'], 'date' => $trip['date']];
        }
        $rows = Database::fetchAll(
            'SELECT r.id, r.from_city, r.to_city, r.dep_time FROM routes r
              WHERE r.is_active = 1 AND EXISTS (SELECT 1 FROM route_halts h WHERE h.route_id = r.id AND h.is_active = 1)
              ORDER BY r.sort_order, r.id'
        );
        if ($rows === []) {
            return null;
        }
        $low  = mb_strtolower($text);
        $best = $rows[0];
        $bestScore = 0;
        foreach ($rows as $r) {
            $score = 0;
            foreach (self::aliasesOf((string) $r['from_city']) as $a) {
                if ($a !== '' && preg_match('/' . preg_quote($a, '/') . '\s*(?:bata|baata|se|from|थी|बाट|से)/u', $low) === 1) {
                    $score += 3;
                } elseif ($a !== '' && str_contains($low, $a)) {
                    $score += 1;
                }
            }
            foreach (self::aliasesOf((string) $r['to_city']) as $a) {
                if ($a !== '' && str_contains($low, $a)) {
                    $score += 2;
                }
            }
            if ($score > $bestScore) {
                $best = $r;
                $bestScore = $score;
            }
        }
        return ['id' => (int) $best['id'], 'dep' => substr((string) $best['dep_time'], 0, 5),
                'from' => trim((string) $best['from_city']), 'to' => trim((string) $best['to_city']), 'date' => ''];
    }

    /** @return array{text:string, actions:list<array{label:string,href:string}>}|null */
    private static function food(string $text, string $lang, ?array $trip): ?array
    {
        $route = self::routeFor($text, $trip);
        $halts = $route !== null ? self::foodHalts((int) $route['id'], (string) $route['dep']) : [];
        if ($halts === []) {
            return self::officeHandoff($lang,
                'बाटोमा खाना रोकिने ठाउँ अहिले हाम्रो सूचीमा छैन।',
                'रास्ते में खाने के रुकने की जगह अभी हमारी सूची में नहीं है।',
                'The meal stops on the way are not in our list yet.',
                'રસ્તામાં જમવાના સ્ટોપ હજી અમારી યાદીમાં નથી.');
        }
        $lines = ['🍛 ' . self::t($lang, 'बाटोमा खाना / चिया रोकिने ठाउँ', 'रास्ते में खाना / चाय का रुकना', 'Meal / tea stops on the way', 'રસ્તામાં જમવા / ચા માટે રોકાણ')
            . ' — ' . $route['from'] . ' → ' . $route['to']
            . ($route['date'] !== '' ? ' · ' . formatDate((string) $route['date'], 'j M') : '')];
        $anyApprox = false;
        foreach ($halts as $h) {
            $when = '';
            if ($h['clock'] !== '') {
                $when = ($h['approx'] ? '~' : '') . $h['clock'] . ' ';
                if ($route['date'] !== '' && $h['day'] !== null) {
                    $when .= '(' . formatDate(date('Y-m-d', strtotime($route['date'] . ' +' . (int) $h['day'] . ' day')), 'j M') . ') ';
                } elseif ($h['day'] !== null) {
                    $when .= '(' . self::t($lang, 'दिन ', 'दिन ', 'day ', 'દિવસ ') . ((int) $h['day'] + 1) . ') ';
                }
            }
            $anyApprox = $anyApprox || $h['approx'];
            $lines[] = '• ' . $when . $h['name'] . ($h['landmark'] !== '' ? ' (' . $h['landmark'] . ')' : '')
                . ' — ' . self::haltWord($h['kind'], $lang)
                . ($h['haltMin'] > 0 ? ', ' . $h['haltMin'] . ' ' . self::t($lang, 'मिनेट', 'मिनट', 'min', 'મિનિટ') : '');
        }
        // the owner's own food rows for these towns (Admin -> AI travel help), when there are any
        $own = [];
        foreach ($halts as $h) {
            foreach (self::placesIn($h['name'], 'food', 2) as $p) {
                $own[] = $p;
            }
        }
        if ($own !== []) {
            $lines[] = '🍽 ' . self::t($lang, 'हाम्रो सूचीबाट:', 'हमारी सूची से:', 'From our list:', 'અમારી યાદીમાંથી:');
            foreach (array_slice($own, 0, 4) as $p) {
                $lines[] = '• ' . $p['name'] . ' (' . $p['city'] . ')' . ($p['note'] !== '' ? ' — ' . $p['note'] : '');
            }
        }
        if ($anyApprox) {
            $lines[] = '⏱ ' . self::t($lang, 'समय अनुमानित हो, बाटोको अवस्थाले फरक पर्न सक्छ।', 'समय अनुमानित है, रास्ते के हालात से बदल सकता है।',
                'Times are approximate and can change with the road.', 'સમય અંદાજિત છે, રસ્તાની સ્થિતિથી બદલાઈ શકે.');
        }
        $lines[] = '🔎 ' . self::googleNote($lang);

        // the buttons: meals first, then tea / rest, in travel order
        $pick = array_merge(
            array_values(array_filter($halts, static fn(array $h): bool => in_array($h['kind'], self::MEAL_HALTS, true))),
            array_values(array_filter($halts, static fn(array $h): bool => !in_array($h['kind'], self::MEAL_HALTS, true)))
        );
        $actions = [];
        $seen    = [];
        foreach ($pick as $h) {
            $k = mb_strtolower($h['name']);
            if (isset($seen[$k]) || $h['name'] === '') {
                continue;
            }
            $seen[$k] = true;
            $q = 'restaurants near ' . ($h['landmark'] !== '' ? $h['landmark'] . ', ' : '') . $h['name'];
            $actions[] = ['label' => '🔎 ' . $h['name'] . ' · ' . self::t($lang, 'खाना (Google)', 'खाना (Google)', 'food (Google)', 'જમવાનું (Google)'),
                          'href'  => self::googleSearchUrl($q)];
            if (count($actions) >= 4) {
                break;
            }
        }
        return ['text' => implode("\n", $lines), 'actions' => $actions];
    }

    private static function haltWord(string $kind, string $lang): string
    {
        return match ($kind) {
            'breakfast' => self::t($lang, 'नास्ता', 'नाश्ता', 'breakfast', 'નાસ્તો'),
            'lunch'     => self::t($lang, 'दिउँसोको खाना', 'दोपहर का खाना', 'lunch', 'બપોરનું ભોજન'),
            'dinner'    => self::t($lang, 'बेलुकाको खाना', 'रात का खाना', 'dinner', 'રાતનું ભોજન'),
            'meal'      => self::t($lang, 'खाना', 'खाना', 'meal', 'ભોજન'),
            'tea'       => self::t($lang, 'चिया', 'चाय', 'tea', 'ચા'),
            default     => self::t($lang, 'आराम', 'आराम', 'rest stop', 'આરામ'),
        };
    }

    /* ------------------------------------------------------------------
     *  2. Sightseeing: the owner's list, else a labelled Google search
     * ------------------------------------------------------------------ */

    /**
     * Active places of a town from the owner's list (travel_guide_places),
     * then the /explore list (travel_places whose near stop is the town).
     * $kind '' = every kind.
     *
     * @return list<array{name:string,city:string,kind:string,note:string,url:string}>
     */
    public static function placesIn(string $city, string $kind = '', int $limit = 6, string $lang = 'ne'): array
    {
        $aliases = self::aliasesOf($city);
        if ($aliases === []) {
            return [];
        }
        $ph = [];
        $pp = [];
        foreach ($aliases as $i => $a) {
            $ph[] = ':c' . $i;
            $pp['c' . $i] = $a;
        }
        $out = [];
        try {
            $rows = Database::fetchAll(
                'SELECT name, city, kind, note_ne, note_en, lat, lng, maps_url FROM travel_guide_places
                  WHERE is_active = 1 AND LOWER(city) IN (' . implode(',', $ph) . ')'
                . ($kind !== '' ? ' AND kind = :k' : '') . ' ORDER BY sort, id LIMIT ' . max(1, min(20, $limit)),
                $kind !== '' ? $pp + ['k' => $kind] : $pp
            );
        } catch (Throwable $e) {
            $rows = [];                                     // before the migration
        }
        foreach ($rows as $r) {
            $note = trim((string) ($lang === 'en' || $lang === 'gu' ? ($r['note_en'] ?: $r['note_ne']) : ($r['note_ne'] ?: $r['note_en'])));
            $out[] = ['name' => trim((string) $r['name']), 'city' => trim((string) $r['city']), 'kind' => (string) $r['kind'],
                      'note' => mb_substr($note, 0, 160), 'url' => self::placeUrl($r['maps_url'] ?? '', $r['lat'] ?? null, $r['lng'] ?? null, $r['name'] . ', ' . $r['city'])];
        }
        if ($kind === '' || $kind === 'temple' || $kind === 'sight') {
            try {
                $more = Database::fetchAll(
                    'SELECT name_en, name_ne, name_hi, category, blurb_en, blurb_ne, lat, lng, near_stop FROM travel_places
                      WHERE is_active = 1 AND LOWER(near_stop) IN (' . implode(',', $ph) . ')'
                    . ($kind === 'temple' ? " AND category = 'pilgrimage'" : '') . '
                      ORDER BY is_featured DESC, sort_order, id LIMIT 4',
                    $pp
                );
            } catch (Throwable $e) {
                $more = [];
            }
            foreach ($more as $r) {
                $name = trim((string) (($lang === 'ne' && $r['name_ne']) ? $r['name_ne'] : (($lang === 'hi' && $r['name_hi']) ? $r['name_hi'] : $r['name_en'])));
                $note = trim((string) (($lang === 'ne' && $r['blurb_ne']) ? $r['blurb_ne'] : $r['blurb_en']));
                $out[] = ['name' => $name, 'city' => trim((string) $r['near_stop']), 'kind' => (string) $r['category'] === 'pilgrimage' ? 'temple' : 'sight',
                          'note' => mb_substr($note, 0, 120), 'url' => self::placeUrl('', $r['lat'] ?? null, $r['lng'] ?? null, (string) $r['name_en'])];
            }
        }
        return array_slice($out, 0, max(1, $limit));
    }

    /** @return array{text:string, actions:list<array{label:string,href:string}>}|null */
    private static function sight(string $text, string $lang, ?array $trip): ?array
    {
        $city = self::cityIn($text);
        if ($city === '' && $trip !== null) {
            $city = self::canonical(CounterDesk::townOf($trip['drop'] !== '' ? $trip['drop'] : $trip['to']));
        }
        $low    = mb_strtolower($text);
        $temple = preg_match('/temple|mandir|darshan|dham|tirth|मन्दिर|मंदिर|दर्शन|धाम|तीर्थ|મંદિર|દર્શન/u', $low) === 1;
        if ($city === '') {
            $towns = self::listedTowns();
            if ($towns === []) {
                $towns = self::routeTowns();
            }
            return ['text' => '🧭 ' . self::t($lang,
                    'कुन सहरको घुम्ने ठाउँ? सहरको नाम लेख्नुहोस्, जस्तै: ',
                    'किस शहर में घूमने की जगह? शहर का नाम लिखिए, जैसे: ',
                    'Places to visit in which town? Write the town, e.g. ',
                    'કયા શહેરમાં ફરવાની જગ્યા? શહેરનું નામ લખો, જેમ કે: ') . implode(', ', array_slice($towns, 0, 5)),
                'actions' => []];
        }
        $rows = self::placesIn($city, '', 6, $lang);
        if ($temple) {
            usort($rows, static fn(array $a, array $b): int => ($b['kind'] === 'temple') <=> ($a['kind'] === 'temple'));
        }
        $gq   = ($temple ? 'temples in ' : 'tourist attractions in ') . $city;
        $glab = '🔎 ' . $city . ' · ' . ($temple ? self::t($lang, 'मन्दिर (Google खोज)', 'मंदिर (Google खोज)', 'temples (Google search)', 'મંદિર (Google શોધ)')
                                                 : self::t($lang, 'घुम्ने ठाउँ (Google खोज)', 'घूमने की जगह (Google खोज)', 'places (Google search)', 'ફરવાની જગ્યા (Google શોધ)'));
        if ($rows === []) {
            return ['text' => '📍 ' . self::t($lang,
                    $city . ' का घुम्ने ठाउँ हाम्रो सूचीमा अहिले छैनन्।',
                    $city . ' में घूमने की जगहें अभी हमारी सूची में नहीं हैं।',
                    'Places to visit in ' . $city . ' are not in our list yet.',
                    $city . 'માં ફરવાની જગ્યાઓ હજી અમારી યાદીમાં નથી.')
                    . "\n🔎 " . self::googleNote($lang),
                'actions' => [['label' => $glab, 'href' => self::googleSearchUrl($gq)]]];
        }
        $lines   = ['📍 ' . $city . ' — ' . self::t($lang, 'घुम्ने ठाउँ (हाम्रो सूची):', 'घूमने की जगहें (हमारी सूची):', 'places to visit (our list):', 'ફરવાની જગ્યાઓ (અમારી યાદી):')];
        $actions = [];
        foreach ($rows as $p) {
            $lines[] = '• ' . $p['name'] . ' (' . self::kindWord($p['kind'], $lang) . ')' . ($p['note'] !== '' ? ' — ' . $p['note'] : '');
            if (count($actions) < 3) {
                $actions[] = ['label' => '📍 ' . mb_substr($p['name'], 0, 28), 'href' => $p['url']];
            }
        }
        $lines[]   = '🔎 ' . self::t($lang, 'अरू ठाउँ: Google खोज (हाम्रो सिफारिस होइन)।', 'और जगहें: Google खोज (हमारी सिफारिश नहीं)।',
            'More: a Google search (not our recommendation).', 'વધુ: Google શોધ (અમારી ભલામણ નથી).');
        $actions[] = ['label' => $glab, 'href' => self::googleSearchUrl($gq)];
        return ['text' => implode("\n", $lines), 'actions' => $actions];
    }

    private static function kindWord(string $kind, string $lang): string
    {
        return match ($kind) {
            'temple' => self::t($lang, 'मन्दिर', 'मंदिर', 'temple', 'મંદિર'),
            'food'   => self::t($lang, 'खाना', 'खाना', 'food', 'જમવાનું'),
            'stay'   => self::t($lang, 'बस्ने', 'ठहरना', 'stay', 'રોકાણ'),
            default  => self::t($lang, 'घुम्ने', 'घूमने', 'sight', 'જોવાલાયક'),
        };
    }

    /* ------------------------------------------------------------------
     *  3. Directions to our offices / pickups
     * ------------------------------------------------------------------ */

    /**
     * Our offices and pickup points with a pin where one is saved.
     *
     * @return list<array{name:string,town:string,lat:?float,lng:?float,map:string,tel:string,office:bool,country:string}>
     */
    public static function placesWithPins(string $lang = 'en'): array
    {
        require_once INCLUDE_PATH . '/sitefacts.php';
        $out  = [];
        $seen = [];
        foreach (SiteFacts::all()['offices'] ?? [] as $o) {
            $lat = isset($o['lat']) && $o['lat'] !== null ? (float) $o['lat'] : null;
            $lng = isset($o['lng']) && $o['lng'] !== null ? (float) $o['lng'] : null;
            if (($lat === null || $lng === null) && ($pin = SiteFacts::pinFromUrl((string) ($o['mapUrl'] ?? ''))) !== null) {
                [$lat, $lng] = [$pin['lat'], $pin['lng']];
            }
            $name  = (string) ($lang === 'ne' && ($o['nameNe'] ?? '') !== '' ? $o['nameNe'] : ($lang === 'hi' && ($o['nameHi'] ?? '') !== '' ? $o['nameHi'] : ($o['label'] ?? $o['name'] ?? '')));
            $out[] = ['name' => trim($name), 'town' => trim((string) ($o['city'] ?? $o['name'] ?? '')), 'lat' => $lat, 'lng' => $lng,
                      'map' => (string) ($o['mapUrl'] ?? ''), 'tel' => (string) ($o['tel'] ?? ''), 'office' => true,
                      'country' => strtoupper((string) ($o['country'] ?? 'IN'))];
            $seen[mb_strtolower(trim((string) ($o['city'] ?? '')))] = count($out) - 1;
        }
        foreach (SiteFacts::pickupPlaces() as $p) {
            $pin  = SiteFacts::pinFromUrl((string) $p['map']);
            $town = trim((string) $p['town']);
            $row  = ['name' => trim((string) ($lang === 'ne' && $p['nameNe'] !== '' ? $p['nameNe'] : $p['name'])), 'town' => $town,
                     'lat' => $pin['lat'] ?? null, 'lng' => $pin['lng'] ?? null, 'map' => (string) $p['map'], 'tel' => (string) $p['tel'],
                     'office' => in_array((string) $p['kind'], ['office', 'head', 'branch'], true),
                     'country' => str_starts_with((string) $p['tel'], '977') ? 'NP' : 'IN'];
            $k = mb_strtolower($town);
            // a company place that IS an office of a town already listed is the same office: one row,
            // with the pin when only this one has it. A plain pickup stays its own row (its own pin).
            if ($row['office'] && $k !== '' && isset($seen[$k])) {
                if ($out[$seen[$k]]['lat'] === null && $row['lat'] !== null) {
                    $out[$seen[$k]]['lat'] = $row['lat'];
                    $out[$seen[$k]]['lng'] = $row['lng'];
                }
                continue;
            }
            $out[] = $row;
        }
        return $out;
    }

    /** @return array{text:string, actions:list<array{label:string,href:string}>}|null */
    private static function directions(string $text, string $lang, ?array $trip): ?array
    {
        $low    = ' ' . mb_strtolower($text) . ' ';
        $all    = self::placesWithPins($lang);
        $city   = self::cityIn($text);
        $hits   = [];
        if ($city !== '') {
            $al = self::aliasesOf($city);
            foreach ($all as $p) {
                if (in_array(mb_strtolower($p['town']), $al, true) || self::mentions(mb_strtolower($p['name']), $al)) {
                    $hits[] = $p;
                }
            }
            // "Surat office kaha" -> the office row(s) of that town when there are any
            $offices = array_values(array_filter($hits, static fn(array $p): bool => $p['office']));
            if ($offices !== [] && self::officeWordOnly($low)) {
                $hits = $offices;
            }
        }
        $title = '';
        if ($hits === [] && $trip !== null && $trip['boarding'] !== '' && !self::officeWordOnly($low)) {
            $pin = self::stopPin($trip['routeId'], $trip['boarding']);
            $town = mb_strtolower(CounterDesk::townOf($trip['boarding']));
            if ($pin === null) {
                foreach ($all as $p) {
                    if ($p['lat'] !== null && mb_strtolower($p['town']) === $town) {
                        $pin = ['lat' => $p['lat'], 'lng' => $p['lng']];
                        break;
                    }
                }
            }
            $hits[] = ['name' => $trip['boarding'], 'town' => $town, 'lat' => $pin['lat'] ?? null, 'lng' => $pin['lng'] ?? null,
                       'map' => '', 'tel' => '', 'office' => false, 'country' => ''];
            $title = self::t($lang, 'तपाईंको चढ्ने ठाउँ', 'आपकी बैठने की जगह', 'Your pickup point', 'તમારું પિકઅપ') . ' (' . $trip['pnr'] . ')';
        }
        if ($hits === [] && self::officeWord($low)) {
            $wantOffice = preg_match('/office|ofis|offis|karyalay|counter|कार्यालय|ऑफिस|अफिस|काउन्टर|ઓફિસ|કાર્યાલય/u', $low) === 1;
            foreach ($all as $p) {
                if ($p['office'] === $wantOffice && ($p['lat'] !== null || $p['map'] !== '')) {
                    $hits[] = $p;
                }
            }
            // a Nepali speaker asking "office kaha" most likely means the Nepal side: those first
            if ($lang === 'ne') {
                usort($hits, static fn(array $a, array $b): int => ($b['country'] === 'NP') <=> ($a['country'] === 'NP'));
            }
        }
        if ($hits === []) {
            return null;                                   // a place we do not know: the AI / walocal answer it
        }
        $lines   = ['🧭 ' . ($title !== '' ? $title : self::t($lang, 'बाटो (Google Maps):', 'रास्ता (Google Maps):', 'Directions (Google Maps):', 'રસ્તો (Google Maps):'))];
        $actions = [];
        foreach (array_slice($hits, 0, 4) as $p) {
            $href = $p['lat'] !== null && $p['lng'] !== null ? SiteFacts::directionsUrl((float) $p['lat'], (float) $p['lng'])
                  : (str_starts_with(strtolower($p['map']), 'https://') ? $p['map'] : self::googleSearchUrl($p['name'] . ($p['town'] !== '' ? ', ' . $p['town'] : '')));
            $lines[]   = '• ' . $p['name'] . ($p['tel'] !== '' ? ' · 📞 +' . $p['tel'] : '');
            $actions[] = ['label' => '🧭 ' . mb_substr($p['name'], 0, 30), 'href' => $href];
        }
        $lines[] = self::t($lang, 'बटन थिच्नुहोस् — Google Maps ले तपाईं भएको ठाउँबाट बाटो देखाउँछ।', 'बटन दबाइए — Google Maps आपकी जगह से रास्ता दिखाएगा।',
            'Tap a button — Google Maps shows the way from where you are.', 'બટન દબાવો — Google Maps તમારી જગ્યાએથી રસ્તો બતાવશે.');
        return ['text' => implode("\n", $lines), 'actions' => $actions];
    }

    /** Only an "office" question - the trip's pickup is not what is asked. */
    private static function officeWordOnly(string $low): bool
    {
        return preg_match('/office|ofis|offis|karyalay|कार्यालय|ऑफिस|अफिस|ઓફિસ|કાર્યાલય/u', $low) === 1;
    }

    /** @return array{lat:float,lng:float}|null the saved pin of a route's stop, by its name */
    private static function stopPin(int $routeId, string $stop): ?array
    {
        try {
            $r = Database::fetch(
                'SELECT latitude, longitude FROM route_stops WHERE route_id = :r AND stop_name = :n
                    AND latitude IS NOT NULL AND longitude IS NOT NULL LIMIT 1',
                ['r' => $routeId, 'n' => $stop]
            );
        } catch (Throwable $e) {
            return null;
        }
        if ($r === null || (float) $r['latitude'] === 0.0 || (float) $r['longitude'] === 0.0) {
            return null;
        }
        return ['lat' => round((float) $r['latitude'], 6), 'lng' => round((float) $r['longitude'], 6)];
    }

    /* ------------------------------------------------------------------
     *  4. The bus phone (office-approved public lines only)
     * ------------------------------------------------------------------ */

    /** @return array{text:string, actions:list<array{label:string,href:string}>}|null */
    private static function busPhone(string $lang, ?array $trip): ?array
    {
        require_once INCLUDE_PATH . '/sitefacts.php';
        if ($trip !== null) {
            $bus = SiteFacts::publicBusForBooking($trip['bookingId']);
            if ($bus === null) {
                return null;                               // walocal's crew answer (driver on the travel day) runs as before
            }
            $label = SiteFacts::busLineLabel($bus) . ($bus['number'] !== '' ? ' (' . $bus['number'] . ')' : '');
            return [
                'text' => '🚌 ' . self::t($lang, 'तपाईंको बस', 'आपकी बस', 'Your bus', 'તમારી બસ') . ' · ' . $trip['pnr'] . "\n" . $label . "\n📞 " . $bus['phone'],
                'actions' => [
                    ['label' => '📞 ' . self::t($lang, 'फोन', 'कॉल', 'Call', 'કૉલ'), 'href' => 'tel:+' . $bus['tel']],
                    ['label' => '💬 WhatsApp', 'href' => 'https://wa.me/' . $bus['wa']],
                ],
            ];
        }
        $lines = SiteFacts::busLines();
        if ($lines === []) {
            return null;
        }
        $txt     = ['🚌 ' . self::t($lang, 'हाम्रा बसका फोन:', 'हमारी बसों के फोन:', 'Our bus phones:', 'અમારી બસના ફોન:')];
        $actions = [];
        foreach (array_slice($lines, 0, 4) as $b) {
            $txt[]     = '• ' . SiteFacts::busLineLabel($b) . ($b['number'] !== '' ? ' (' . $b['number'] . ')' : '') . ' — ' . $b['phone'];
            $actions[] = ['label' => '📞 ' . mb_substr(SiteFacts::busLineLabel($b), 0, 24), 'href' => 'tel:+' . $b['tel']];
        }
        $txt[] = self::t($lang, 'आफ्नो टिकटको बस थाहा पाउन टिकट भएको नम्बरबाट साइन इन गर्नुहोस् (#/my)।',
            'अपने टिकट की बस जानने के लिए टिकट वाले नंबर से साइन इन करें (#/my)।',
            'To see your own bus, sign in with the number on your ticket (#/my).',
            'તમારી ટિકિટની બસ જોવા ટિકિટવાળા નંબરથી સાઇન ઇન કરો (#/my).');
        return ['text' => implode("\n", $txt), 'actions' => $actions];
    }

    /* ------------------------------------------------------------------
     *  5. Install the app
     * ------------------------------------------------------------------ */

    /** @return array{text:string, actions:list<array{label:string,href:string}>} */
    private static function install(string $lang): array
    {
        $apk     = is_file(ROOT_PATH . '/downloads/S-Hari-Travel.apk');
        $base    = defined('APP_URL') ? rtrim((string) APP_URL, '/') : '';
        $lines   = ['📲 ' . self::t($lang, 'हाम्रो एप:', 'हमारा ऐप:', 'Our app:', 'અમારી એપ:')];
        $lines[] = $apk
            ? '🤖 Android: ' . self::t($lang, 'तलको बटन थिच्नुहोस् → डाउनलोड → Install।', 'नीचे का बटन दबाएँ → डाउनलोड → Install।',
                'tap the button below → download → Install.', 'નીચેનું બટન દબાવો → ડાઉનલોડ → Install.')
            : '🤖 Android (Chrome): ⋮ → "Install app" / "Add to Home screen"';
        $lines[] = '🍏 iPhone: ' . self::t($lang, 'Safari मा खोल्नुहोस् → Share ⬆ → "Add to Home Screen"।', 'Safari में खोलें → Share ⬆ → "Add to Home Screen"।',
            'open in Safari → Share ⬆ → "Add to Home Screen".', 'Safari માં ખોલો → Share ⬆ → "Add to Home Screen".');
        $actions = $apk && preg_match('#^https?://#i', $base) === 1
            ? [['label' => '📲 Android app (APK)', 'href' => $base . '/downloads/S-Hari-Travel.apk']]
            : [];
        return ['text' => implode("\n", $lines), 'actions' => $actions];
    }

    /* ------------------------------------------------------------------
     *  Context for the AI provider (one line in AiAgent::systemPrompt)
     * ------------------------------------------------------------------ */

    /** A short briefing for the web chat with a customer; '' when OFF, for staff, or on any error. */
    public static function aiBrief(array $ctx): string
    {
        try {
            if (!self::on() || (string) ($ctx['channel'] ?? '') !== 'web' || (string) ($ctx['role'] ?? 'customer') !== 'customer') {
                return '';
            }
            $route = self::routeFor('', self::ownTrip($ctx));
            $parts = [];
            if ($route !== null) {
                foreach (self::foodHalts((int) $route['id'], (string) $route['dep']) as $h) {
                    $parts[] = $h['name'] . ' ' . $h['kind'] . ($h['clock'] !== '' ? ' ~' . $h['clock'] : '');
                }
            }
            $towns = self::listedTowns();
            return "\nTRAVEL HELP (from our own tables)\n"
                . ($parts !== [] ? 'Meal/tea halts ' . $route['from'] . ' → ' . $route['to'] . ' (approx.): ' . implode('; ', array_slice($parts, 0, 8)) . ".\n" : '')
                . ($towns !== [] ? 'The office keeps a places-to-visit list for: ' . implode(', ', array_slice($towns, 0, 8)) . ".\n" : '')
                . "Never name a restaurant, temple, price, timing or phone that is not in this briefing or a tool. For anything else give a "
                . "Google Maps search link (https://www.google.com/maps/search/?api=1&query=...) and say it is a Google search, not our recommendation.\n";
        } catch (Throwable $e) {
            return '';
        }
    }

    /* ------------------------------------------------------------------
     *  Small helpers
     * ------------------------------------------------------------------ */

    public static function googleSearchUrl(string $q): string
    {
        return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode(trim($q));
    }

    private static function placeUrl(mixed $maps, mixed $lat, mixed $lng, string $name): string
    {
        $m = trim((string) $maps);
        if ($m !== '' && preg_match('#^https://(?:www\.)?(?:google\.[a-z.]+/maps|maps\.google\.[a-z.]+|maps\.app\.goo\.gl|goo\.gl/maps)#i', $m) === 1) {
            return $m;
        }
        if ($lat !== null && $lng !== null && (float) $lat !== 0.0 && (float) $lng !== 0.0) {
            return self::googleSearchUrl(sprintf('%.6f,%.6f', (float) $lat, (float) $lng));
        }
        return self::googleSearchUrl($name);
    }

    private static function googleNote(string $lang): string
    {
        return self::t($lang, 'बटन Google Maps खोज हो — हाम्रो सिफारिस होइन।', 'बटन Google Maps खोज है — हमारी सिफारिश नहीं।',
            'The button is a Google Maps search — not our recommendation.', 'બટન Google Maps શોધ છે — અમારી ભલામણ નથી.');
    }

    /** "office लाई जोड्छु" + the office WhatsApp, when we do not have the answer. */
    private static function officeHandoff(string $lang, string $ne, string $hi, string $en, string $gu): array
    {
        $wa = '';
        try {
            $wa = Settings::officeWhatsApp();
        } catch (Throwable $e) {
            $wa = '';
        }
        $text = self::t($lang, $ne, $hi, $en, $gu) . ' ' . self::t($lang, 'office लाई जोड्छु', 'office से जोड़ता हूँ', 'Let me connect you to the office', 'ઓફિસ સાથે જોડું છું')
            . ($wa !== '' ? ': https://wa.me/' . $wa : '.');
        return ['text' => $text, 'actions' => $wa !== '' ? [['label' => '💬 WhatsApp office', 'href' => 'https://wa.me/' . $wa]] : []];
    }

    /** The canonical town a message names ('' when none). */
    public static function cityIn(string $text): string
    {
        $low = mb_strtolower($text);
        foreach (self::cityIndex() as $alias => $town) {
            $q = preg_quote($alias, '/');
            $re = preg_match('/^[a-z0-9 .\-]+$/', $alias) === 1
                ? '/(?<![a-z])' . $q . '(?:ma|maa|ko|bata|baata|lai|me|mein|se|ni|thi)?(?![a-z])/u'
                : '/(?<![\p{L}\p{M}])' . $q . '/u';             // नेपालगञ्जमा: the postposition sticks to the name
            if (preg_match($re, $low) === 1) {
                return $town;
            }
        }
        return '';
    }

    /** @return array<string,string> alias (lower case, longest first) => town as shown */
    private static function cityIndex(): array
    {
        $idx = [];   // not kept between calls: a town the owner just added is found at once
        foreach (self::ALIASES as $town => $al) {
            foreach ($al as $a) {
                $idx[mb_strtolower($a)] = $town;
            }
            $idx[mb_strtolower($town)] = $town;
        }
        foreach (array_merge(self::listedTowns(), self::routeTowns()) as $town) {
            $k = mb_strtolower($town);
            if (mb_strlen($k) >= 3 && !isset($idx[$k])) {
                $idx[$k] = $town;
            }
        }
        uksort($idx, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        return $idx;
    }

    /** The canonical spelling of a town ("nepalganj" -> "Nepalgunj"); the input when unknown. */
    private static function canonical(string $town): string
    {
        $k = mb_strtolower(trim($town));
        return self::cityIndex()[$k] ?? trim($town);
    }

    /** @return list<string> every lower-case spelling of a town, itself included */
    private static function aliasesOf(string $town): array
    {
        $town = trim($town);
        if ($town === '') {
            return [];
        }
        $canon = self::canonical($town);
        $out   = [mb_strtolower($town), mb_strtolower($canon)];
        foreach (self::ALIASES[$canon] ?? [] as $a) {
            $out[] = mb_strtolower($a);
        }
        return array_values(array_unique($out));
    }

    /** @param list<string> $aliases */
    private static function mentions(string $haystack, array $aliases): bool
    {
        foreach ($aliases as $a) {
            if (mb_strlen($a) >= 3 && str_contains($haystack, $a)) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> towns the owner has places for */
    public static function listedTowns(): array
    {
        try {
            return array_values(array_filter(array_map('strval', array_column(
                Database::fetchAll('SELECT city FROM travel_guide_places WHERE is_active = 1 GROUP BY city ORDER BY MIN(sort), city LIMIT 20'), 'city'))));
        } catch (Throwable $e) {
            return [];
        }
    }

    /** @return list<string> the towns of our active routes and their halts */
    private static function routeTowns(): array
    {
        $out = [];
        try {
            foreach (Database::fetchAll('SELECT from_city, to_city FROM routes WHERE is_active = 1 ORDER BY sort_order, id') as $r) {
                $out[] = trim((string) $r['to_city']);
                $out[] = trim((string) $r['from_city']);
            }
            foreach (Database::fetchAll('SELECT DISTINCT name FROM route_halts WHERE is_active = 1') as $h) {
                $out[] = trim((string) $h['name']);
            }
        } catch (Throwable $e) {
            // keep what we have
        }
        return array_values(array_unique(array_filter($out, static fn(string $s): bool => $s !== '')));
    }

    private static function t(string $lang, string $ne, string $hi, string $en, string $gu = ''): string
    {
        return match ($lang) { 'ne' => $ne, 'hi' => $hi, 'gu' => ($gu !== '' ? $gu : $en), default => $en };
    }
}
