<?php
/**
 * =====================================================================
 *  WaFaq — the everyday WhatsApp questions, answered on THIS VPS with no
 *  AI call (23 Sep 2026).
 *
 *  Owner: "95 % kam afai garne", "compact garera lekhne".
 *
 *  Most messages this number receives are the same handful: hello, how
 *  much, what time, is there an offer, what is the website, how do I reach
 *  the office, and the policy questions the knowledge base already answers.
 *  Every one of those answers is a database read. Sending them to Gemini
 *  cost 2–40 seconds, spent a free-tier quota that ran out under test load,
 *  and could — in principle — be phrased wrong. Here they are read straight
 *  from the same tables the booking engine and the fare board use, in the
 *  writer's language, in two or three lines.
 *
 *  It claims ONLY what it is sure of:
 *    - anything personal ("mero ticket…", a PNR, a complaint, a payment
 *      already made) is left to the assistant, which can read their booking;
 *    - a knowledge-base answer needs a strong match;
 *    - anything else returns null and the assistant answers as before.
 *
 *  Every answer given here joins the assistant's conversation memory (so a
 *  follow-up keeps its context) and is logged in ai_agent_calls as
 *  "local:<intent>", so Admin → AI Activity shows how much never needed AI.
 *  Switch: wa_faq_on.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class WaFaq
{
    /* "chhut" (discount) is also the start of "chhutcha" (the bus DEPARTS), so
       the short forms carry a trailing space: a whole word only. */
    private const OFFER = ['discount', 'offer', 'chhut ', 'chut ', 'chhoot', 'sasto', 'scheme', 'coupon', 'promo',
        'छुट ', 'छूट ', 'अफर', 'ऑफर', 'डिस्काउन्ट', 'सस्तो',
        'ડિસ્કાઉન્ટ', 'ઓફર', 'સસ્તું', 'છૂટ'];

    private const FARE = ['bhada', 'bhaada', 'bhara', 'kiraya', 'kiraaya', 'fare', 'price', 'rate', 'charge ', 'kati parcha',
        'kati parchha', 'kati lagcha', 'kati lagchha', 'kati paisa', 'kati rupaiya', 'kitna', 'kitne ka', 'kitne paise',
        'how much', 'भाडा', 'भाड़ा', 'किराया', 'कति पर्छ', 'कति लाग्छ', 'कितना',
        'ભાડું', 'કેટલા', 'કેટલું', 'ભાવ', 'ketla', 'ketlu'];

    private const TIME = ['kati baje', 'kati bajey', 'kati bje', 'kahile', 'kaile', 'kun time', 'kun samay', 'time', 'timing',
        'samay', 'departure', 'chhutcha', 'chutcha', 'chhutchha', 'chhutne', 'chutne', 'kab ', 'kitne baje', 'kitne bje',
        'schedule', 'बजे', 'कहिले', 'समय', 'छुट्छ', 'कब', 'कितने बजे',
        'ક્યારે', 'કેટલા વાગે', 'સમય', 'kyare', 'ketla vage'];

    private const WEBSITE = ['website', 'web site', 'webside', 'app', 'link', 'site', 'वेबसाइट', 'एप', 'लिंक', 'વેબસાઈટ', 'એપ'];

    /** The office asking for the day — answered with the chart, office numbers ONLY. */
    private const REPORT = ['report', 'bikri', 'sales', 'collection', 'revenue', 'kamai', 'hisab', 'daily report',
        'रिपोर्ट', 'बिक्री', 'कमाइ', 'कमाई', 'हिसाब', 'कलेक्सन'];

    /** "Is there a free seat / show me the seats" — answered with the coach picture. */
    private const SEATS = ['khali seat', 'seat khali', 'khali sit', 'sit khali', 'seat map', 'seatmap', 'seat herdeu', 'seat hernu',
        'seat dekhau', 'seat dekhaideu', 'seat dikhao', 'seat available', 'available seat', 'seat cha', 'seat chha', 'seat xa',
        'seat baki', 'seat bacheko', 'kati seat', 'kitni seat', 'seat kitni', 'free seat', 'seats free', 'seat photo',
        'खाली सिट', 'सिट खाली', 'सीट खाली', 'खाली सीट', 'सिट छ', 'कति सिट'];

    private const CONTACT = ['office', 'contact', 'sampark', 'phone number', 'contact number', 'office number', 'address',
        'thegana', 'counter', 'call', 'helpline', 'customer care', 'सम्पर्क', 'ठेगाना', 'कार्यालय', 'अफिस', 'काउन्टर',
        'સંપર્ક', 'ઓફિસ', 'કાઉન્ટર', 'ફોન નંબર'];

    /** Places people type, mapped to a word in the stop's own name. */
    private const PLACE_ALIASES = [
        'ahmedabad' => 'chiloda', 'amdavad' => 'chiloda', 'amd' => 'chiloda', 'naroda' => 'chiloda', 'chiloda' => 'chiloda',
        'hari parking' => 'chiloda', 'baroda' => 'vadodara', 'vadodara' => 'vadodara', 'surat' => 'surat', 'surath' => 'surat',
        'kamrej' => 'kamrej', 'ankleshwar' => 'ankleshwar', 'anklesvar' => 'ankleshwar', 'bharuch' => 'bharuch',
        'anand' => 'anand', 'nadiad' => 'nadiad', 'emli' => 'emli', 'bhupal' => 'emli',
        'rupaidiha' => 'rupaidiha', 'rupdia' => 'rupaidiha', 'rupaidha' => 'rupaidiha', 'rupediha' => 'rupaidiha',
        'rupaidiya' => 'rupaidiha', 'jamunaha' => 'rupaidiha', 'nepalgunj' => 'rupaidiha', 'nepalganj' => 'rupaidiha',
        'rajkot' => 'rajkot',
    ];

    public static function enabled(): bool
    {
        return Settings::getBool('wa_faq_on', false);
    }

    /** True while suggest() runs: nothing is remembered, logged or stamped. */
    private static bool $dry = false;

    /**
     * 16 Nov 2026 (P6-9b, admin/wa-inbox.php "Suggest reply"): the answer this
     * desk would give to $text, for the office to read, edit and send itself.
     * SIDE-EFFECT FREE — no conversation memory, no ai_agent_calls row, no
     * greeting stamp — and it never sends anything. Works with wa_faq_on off
     * (it is a draft for a person, not an automatic answer). null = no idea.
     */
    public static function suggest(string $fromRaw, string $text): ?string
    {
        $was = self::$dry;
        self::$dry = true;
        try {
            $r = self::answer($fromRaw, $text) ?? self::factAnswer($fromRaw, $text);
            $t = trim((string) ($r['text'] ?? ''));
            return $t !== '' ? $t : null;
        } catch (Throwable $e) {
            return null;
        } finally {
            self::$dry = $was;
        }
    }

    /**
     * @return array{text: string, media: ?string, intent: string}|null null = not sure, let the assistant answer
     */
    public static function answer(string $fromRaw, string $text): ?array
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 300 || (!self::enabled() && !self::$dry)) {
            return null;
        }
        $t0 = microtime(true);
        require_once INCLUDE_PATH . '/ticketbot.php';

        $t = ' ' . self::norm($text) . ' ';
        if (self::personal($t)) {
            return null;                        // their own ticket / money / number: the assistant reads it
        }
        $lang = self::lang($text);
        $who  = normalisePhone($fromRaw);

        $parts = [];
        $intents = [];
        $media  = null;
        $report = self::has($t, self::REPORT) ? self::report($fromRaw, $lang) : null;
        $seat   = $report === null && self::has($t, self::SEATS) ? self::seatPicture($text, $lang) : null;
        if ($report !== null) {
            $intents[] = 'report';
            $parts[]   = $report['text'];
            $media     = $report['media'];
        } elseif ($seat !== null) {
            $intents[] = 'seats';
            $parts[]   = $seat['text'];
            $media     = $seat['media'];
        } elseif (self::isGreeting($t)) {
            $intents[] = 'greeting';
            // A bare "namaste" / "hi" carries no language signal; the desk speaks Nepali first.
            $parts[]   = self::greeting($fromRaw, $who, $lang === 'en' ? 'ne' : $lang);
        } else {
            $isFare  = self::has($t, self::FARE);
            $isTime  = self::has($t, self::TIME);
            $isOffer = self::has($t, self::OFFER);
            if ($isFare) {
                $intents[] = 'fare';
                $parts[]   = self::fare($text, $lang, !$isOffer);
            }
            if ($isTime) {
                $intents[] = 'timing';
                $parts[]   = self::timing($t, $text, $lang);
            }
            if ($isOffer) {
                $intents[] = 'offers';
                $parts[]   = self::offers($lang);
            }
            if ($parts === [] && self::has($t, self::WEBSITE)) {
                $intents[] = 'website';
                $parts[]   = self::website($lang);
            }
            if ($parts === [] && self::has($t, self::CONTACT)) {
                $intents[] = 'contact';
                $parts[]   = self::contact($lang);
            }
            if ($parts === []) {
                $kb = self::knowledge($fromRaw, $text, $lang);
                if ($kb !== null) {
                    $intents[] = 'knowledge';
                    $parts[]   = $kb;
                }
            }
        }
        $parts = array_values(array_filter($parts, static fn($p): bool => is_string($p) && $p !== ''));
        if ($parts === []) {
            return null;
        }

        $reply  = implode("\n", $parts);
        $intent = implode('+', $intents);

        /* 5 Oct 2026 — a hello is answered with the ORDER MENU: three buttons
           (book / my ticket / office; a seller gets the seller's three). The
           text carries the same menu in words for a phone with no buttons. */
        $ui = null;
        if ($intent === 'greeting' && Settings::getBool('wa_order_menu_on', true)) {
            try {
                require_once INCLUDE_PATH . '/aitools.php';
                require_once INCLUDE_PATH . '/waorder.php';
                $role   = (string) (AiTools::whoIs($fromRaw)['role'] ?? 'customer');
                $mLang  = $lang === 'en' ? 'ne' : $lang;
                $ui     = WaOrder::menuUi($role, $mLang, $reply . "\n\n" . WaOrder::menuHead($mLang));
                $reply .= "\n\n" . WaOrder::menuText($role, $mLang);
            } catch (Throwable $e) {
                $ui = null;
            }
        }

        self::remember($who, $text, $reply);
        self::log($fromRaw, $who, $intent, $t0);

        return ['text' => $reply, 'media' => $media, 'intent' => $intent, 'ui' => $ui];
    }

    /**
     * 31 Oct 2026 (passenger sim: "Surat to Rupaidiha bhada kati ho?", "kal ki bus kitne baje hai Surat se" were
     * parked as a desk booking draft with a fixed Nepali "the desk will confirm" and no fare): the fare / timing
     * answer, with the wa_faq_on switch on OR off. includes/wabot.php asks this before it parks a draft, so a
     * question about the fare or the time is answered from the fare board and the timetable, in the writer's
     * language. Personal questions (their own ticket, money) still return null.
     *
     * @return array{text: string, media: ?string, intent: string}|null
     */
    public static function factAnswer(string $fromRaw, string $text): ?array
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 300) {
            return null;
        }
        $t0 = microtime(true);
        require_once INCLUDE_PATH . '/ticketbot.php';
        $t = ' ' . self::norm($text) . ' ';
        if (self::personal($t)) {
            return null;
        }
        $isFare = self::has($t, self::FARE);
        $isTime = self::has($t, self::TIME);
        $lang = self::lang($text);
        /* round 2 (passenger sim: "luggage kati kg samma lana milcha?", "bachha ko ticket lagcha?", "border ma k document
           chahincha?" were parked as a booking draft that promised a ticket): the answers the website's route pages
           already publish (RoutePages q1 / q6); for a child's fare, which is not published, the office — never a guess. */
        $other = self::commonAnswer($t, $lang);
        if ($other !== null && !$isFare && !$isTime) {
            $who = normalisePhone($fromRaw);
            self::remember($who, $text, $other['text']);
            self::log($fromRaw, $who, 'fact:' . $other['intent'], $t0);
            return ['text' => $other['text'], 'media' => null, 'intent' => $other['intent']];
        }
        // "Surat bata 2 jana ko 4400 lagcha?" — a fare stated as a question is a fare question (fare() confirms or corrects it)
        if (!$isFare && preg_match('/(?<![\d])\d{3,6}\s*(?:rs|₹|rupaya|rupees)?\s*(?:nai\s*)?(?:lagcha|lagchha|lagxa|parcha|parchha|lagega|lagta|lagti|hunchha|huncha|ho|hai|cha)(?![\p{L}])/u', TicketBot::asciiDigits($t)) === 1
            && (str_contains($text, '?') || preg_match('/(?<![\p{L}])(?:ho|hai|cha)\s*$/u', trim($t)) === 1)) {
            $isFare = true;
        }
        if (!$isFare && !$isTime) {
            return null;
        }
        $parts = [];
        $intents = [];
        if ($isFare) {
            $intents[] = 'fare';
            $parts[] = self::fare($text, $lang, true);
        }
        if ($isTime) {
            $intents[] = 'timing';
            $parts[] = self::timing($t, $text, $lang);
        }
        $parts = array_values(array_filter($parts, static fn($p): bool => is_string($p) && $p !== ''));
        if ($parts === []) {
            return null;
        }
        $reply = implode("\n", $parts);
        $who = normalisePhone($fromRaw);
        self::remember($who, $text, $reply);
        self::log($fromRaw, $who, 'fact:' . implode('+', $intents), $t0);
        return ['text' => $reply, 'media' => null, 'intent' => implode('+', $intents)];
    }

    /**
     * 25 Nov 2026 (mp3-bot, WaAnswer): ONLY the border-documents / luggage / child answer, for a question asked before
     * (or in the middle of) a booking — "luggage kati kg samma?", "border ma k document chahincha?". Same rules as
     * factAnswer (personal questions return null), remembered in the chat thread. null = none of these.
     *
     * @return array{text: string, media: null, intent: string}|null
     */
    public static function common(string $fromRaw, string $text): ?array
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 300) {
            return null;
        }
        $t0 = microtime(true);
        require_once INCLUDE_PATH . '/ticketbot.php';
        $t = ' ' . self::norm($text) . ' ';
        if (self::personal($t)) {
            return null;
        }
        $other = self::commonAnswer($t, self::lang($text));
        if ($other === null) {
            return null;
        }
        $who = normalisePhone($fromRaw);
        self::remember($who, $text, $other['text']);
        self::log($fromRaw, $who, 'fact:' . $other['intent'], $t0);
        return ['text' => $other['text'], 'media' => null, 'intent' => $other['intent']];
    }

    /**
     * Border documents / luggage (the route pages' published answers) and a child's fare (the office answers — it is
     * not published, so it is never guessed). null = none of these.
     *
     * @return array{text: string, intent: string}|null
     */
    private static function commonAnswer(string $t, string $lang): ?array
    {
        $re = static fn(string $w): bool => preg_match('/(?<![\p{L}\p{M}])(?:' . $w . ')(?![\p{L}\p{M}])/u', $t) === 1;
        $pageLang = in_array($lang, ['hi', 'ne'], true) ? $lang : 'en';
        $phone = Settings::officePhone();
        if (!is_file(INCLUDE_PATH . '/routepages.php')) {
            return null;
        }
        require_once INCLUDE_PATH . '/routepages.php';
        if ($re('document|documents|docs|kagaj|kagat|kaagaj|kagajat|id\s*proof|passport|voter\s*id|aadhar|aadhaar|citizenship|nagarikta|nagrikta|कागज|कागजात|पासपोर्ट|नागरिकता')
            && $re('border|chahincha|chahinchha|chahiye|chahiyo|chaiyo|lagcha|lagchha|kun|k|ke|kya|chaincha|lagega|chahiyega|lagenge|lagne|chahine|need|needed|needs|required|require|requirement|requirements|carry|bring|what|which|travel|travelling|traveling|लाग्छ|चाहिन्छ|चाहिए|बोर्डर|लाग्ने|चाहिने')) {
            $a = RoutePages::faqAnswer('a1', $pageLang);
            if ($a !== '') {
                return ['text' => '🪪 ' . str_replace(' /travel-info', ' ' . appUrl('travel-info'), $a) . "\n📞 " . $phone, 'intent' => 'documents'];
            }
        }
        if ($re('luggage|lugage|laguage|baggage|saman|samaan|saaman|bag|bags|jhola|kg|kilo|सामान|झोला')) {
            $a = RoutePages::faqAnswer('a6', $pageLang);
            if ($a !== '') {
                return ['text' => '🧳 ' . $a . "\n📞 " . $phone, 'intent' => 'luggage'];
            }
        }
        if ($re('bachha|bacha|baccha|bachcha|bacchako|bachhako|child|children|kid|kids|baby|infant|balak|balika|chhora|chhori|बच्चा|बच्चे|बालबालिका|केटाकेटी|छोरा|छोरी')
            && $re('ticket|tikat|bhada|bhaada|fare|kiraya|paisa|lagcha|lagchha|lagega|free|seat|sit|chahincha|chahiye|टिकट|भाडा|किराया|लाग्छ')) {
            return ['text' => self::t($lang,
                "👶 बच्चाको टिकट / भाडा अफिसले पक्का गरेर भन्छ — फोन / WhatsApp: " . $phone . "\nबोर्डरमा बच्चाको जन्म दर्ता वा फोटो भएको स्कुल ID साथमा राख्नुहोस्।",
                "👶 बच्चे का टिकट / किराया ऑफिस पक्का करके बताएगा — फ़ोन / WhatsApp: " . $phone . "\nबॉर्डर पर बच्चे का जन्म प्रमाणपत्र या फोटो वाला स्कूल ID साथ रखें।",
                "👶 The office confirms a child's ticket / fare — call or WhatsApp: " . $phone . "\nAt the border, carry the child's birth certificate or a school ID with a photo."),
                'intent' => 'child'];
        }
        return null;
    }

    /**
     * A QUESTION with no booking in it ("mausam kharab cha, bholi bus chalcha?"): the office answers — never the
     * "your ticket comes soon" desk draft (round 2, passenger sim). null = not a bare question (the draft may go on).
     */
    public static function questionFallback(string $text): ?string
    {
        $t = ' ' . self::norm($text) . ' ';
        $question = str_contains($text, '?') || str_contains($text, '？')
            || preg_match('/(?<![\p{L}\p{M}])(?:k|ke|kya|kati|kitna|kitne|kun|kaun|kasari|kaise|kahile|kab|kaha|kahan|kina|kyun|ho\s*ra|hola|milcha|milchha|milxa|milega|lagcha|lagchha|chalcha|chalchha|chalxa|chalegi|janchha|jancha|how|what|when|where|which|why|can|does|is\s*there)(?![\p{L}\p{M}])/u', $t) === 1;
        if (!$question) {
            return null;
        }
        $request = preg_match('/(?<![\p{L}\p{M}])(?:chahiyo|chahiye|chaiyo|chaiye|chahincha|book|booking|kaat\w*|katnu|katidinus|dinus|dinu|deu|pathaidinu|garidinus|garidinu|bana\w*|reserve|want|need|चाहियो|चाहिए|बुक)(?![\p{L}\p{M}])/u', $t) === 1
            || preg_match('/\d+\s*(?:seat|seats|sit|ticket|tickets|tikat|jana|jan|log|people|persons?|सिट|सीट|टिकट|जना)(?![\p{L}])/u', TicketBot::asciiDigits($t)) === 1;
        if ($request) {
            return null;
        }
        $lang = self::lang($text);
        $phone = Settings::officePhone();
        /* 25 Nov 2026 (mp3-bot): a question is not answered with "send the date and seats" (wa_answer_first_on). */
        if (Settings::getBool('wa_answer_first_on', true)) {
            return self::t($lang,
                "🙏 यसको पक्का जवाफ अफिसले दिन्छ — फोन / WhatsApp: " . $phone . "\nसोध्न मिल्छ: भाडा (\"bhada\") · समय (\"timetable\") · अफिसको नम्बर · मेरो टिकट (PNR)",
                "🙏 इसका पक्का जवाब ऑफिस देगा — फ़ोन / WhatsApp: " . $phone . "\nपूछ सकते हैं: किराया (\"kiraya\") · समय (\"timetable\") · ऑफिस का नंबर · मेरा टिकट (PNR)",
                "🙏 The office will answer this for sure — call or WhatsApp: " . $phone . "\nYou can ask: fare (\"fare\") · times (\"timetable\") · office number · my ticket (PNR)");
        }
        return self::t($lang,
            "🙏 यसको पक्का जवाफ अफिसले दिन्छ — फोन / WhatsApp: " . $phone . "\nटिकट चाहिए भने मिति, कति जना र कहाँबाट चढ्ने लेख्नुहोस्। (समय: \"timetable\" · भाडा: \"bhada\")",
            "🙏 इसका पक्का जवाब ऑफिस देगा — फ़ोन / WhatsApp: " . $phone . "\nटिकट चाहिए तो तारीख, कितने लोग और कहाँ से चढ़ना है, लिखिए। (समय: \"timetable\" · किराया: \"kiraya\")",
            "🙏 The office will answer this for sure — call or WhatsApp: " . $phone . "\nFor a ticket, write the date, how many people and your pickup. (Times: \"timetable\" · fares: \"fare\")");
    }

    /**
     * Today's figures + the 7-day chart, for an OFFICE number only (role
     * admin: superadmin / manager). Agents and customers get null here — an
     * agent's own "hisab" is the assistant's agent_day tool, scoped to them.
     *
     * @return array{text: string, media: ?string}|null
     */
    private static function report(string $fromRaw, string $lang): ?array
    {
        if (!Settings::getBool('wa_report_chart_on', false)) {
            return null;
        }
        try {
            require_once INCLUDE_PATH . '/aitools.php';
            if ((string) (AiTools::whoIs($fromRaw)['role'] ?? 'customer') !== 'admin') {
                return null;
            }
            require_once INCLUDE_PATH . '/reportchart.php';
            return ['text' => ReportChart::message(ReportChart::data(), $lang), 'media' => ReportChart::url()];
        } catch (Throwable $e) {
            Logger::warning('WaFaq report failed: ' . $e->getMessage(), [], 'whatsapp');
            return null;
        }
    }

    /**
     * Free berths on the next catchable bus (or the day / way they named),
     * with the coach picture. Null when the picture is switched off or the
     * departure cannot be read — the assistant then answers.
     *
     * @return array{text: string, media: ?string}|null
     */
    private static function seatPicture(string $text, string $lang): ?array
    {
        if (!Settings::getBool('wa_seat_photo_on', false)) {
            return null;
        }
        require_once INCLUDE_PATH . '/quickticket.php';
        require_once INCLUDE_PATH . '/seatmappng.php';
        $p = TicketBot::parse($text);
        try {
            $plan = QuickTicket::plan([
                'seats'     => max(1, (int) ($p['seats'] ?? 0)),
                'date'      => (string) ($p['date'] ?? ''),
                'direction' => (string) ($p['direction'] ?? ''),
                'boarding'  => (string) ($p['boarding'] ?? ''),
                'customer'  => true,
            ]);
        } catch (RuntimeException $e) {
            return ['text' => trim($e->getMessage()), 'media' => null];   // desk-safe, bilingual
        }
        $sid = (int) ($plan['scheduleId'] ?? 0);
        $sum = $sid > 0 ? SeatMapPng::summary($sid) : null;
        if ($sum === null) {
            return null;
        }
        $when  = (string) ($plan['dateLabel'] ?? $sum['date']);
        $route = $sum['from'] . ' → ' . $sum['to'];
        return [
            'text'  => '🪑 ' . $when . ' · ' . $route . "\n" . self::t($lang,
                $sum['total'] . ' मध्ये ' . $sum['free'] . ' सिट खाली (हरियो)। बुक गर्न नाम र कति जना भन्नुहोस्।',
                $sum['total'] . ' में से ' . $sum['free'] . ' सीट खाली (हरी)। बुक करने के लिए नाम और कितने लोग बताइए।',
                $sum['free'] . ' of ' . $sum['total'] . ' berths free (green). To book, tell me your name and how many people.'),
            'media' => SeatMapPng::url($sid),
        ];
    }

    /* =================================================================
     *  The answers
     * ================================================================= */

    private static function greeting(string $fromRaw, string $who, string $lang): string
    {
        $name  = '';
        $staff = false;
        try {
            require_once INCLUDE_PATH . '/aitools.php';
            $ctx   = AiTools::whoIs($fromRaw);
            $name  = self::firstName((string) ($ctx['name'] ?? ''));
            $staff = in_array((string) ($ctx['role'] ?? ''), ['staff', 'admin'], true);
        } catch (Throwable $e) {
        }
        $mantra = trim(Settings::getString('company_mantra', ''));
        $open   = ($mantra !== '' && !self::greetedRecently($who)) ? $mantra . "\n" : '';
        $hi     = self::t($lang, 'नमस्ते', 'नमस्ते', 'Namaste', 'નમસ્તે') . ($name !== '' ? ' ' . $name . ' ' . self::t($lang, 'जी', 'जी', 'ji', 'જી') : '') . '! ';

        if ($staff) {
            return $open . $hi . self::t($lang,
                'आजको बिक्री, report, यात्रु सूची वा टिकट — के चाहियो?',
                'आज की बिक्री, report, यात्री सूची या टिकट — क्या चाहिए?',
                "Today's sales, the report, the passenger list or a ticket — what do you need?",
                "આજનું વેચાણ, રિપોર્ટ, મુસાફર યાદી કે ટિકિટ — શું જોઈએ?");
        }
        // 6 Oct 2026: the running office offer, one line, under the hello.
        $offer = '';
        try {
            if (!class_exists('Fare')) {
                require_once INCLUDE_PATH . '/fare.php';
            }
            $o = Fare::runningOffers()[0] ?? null;
            if ($o !== null && (float) $o['value'] > 0) {
                $amt = $o['type'] === 'percent' ? rtrim(rtrim(number_format($o['value'], 2), '0'), '.') . '%' : inr($o['value']);
                $h   = (int) ($o['ahead'] ?? 0);
                $offer = "\n🪔 " . ($h > 0
                    ? self::t($lang, 'अफर: यात्रा भन्दा ' . $h . ' घण्टा अगाडि बुक गर्दा ' . $amt . ' छुट', 'ऑफ़र: यात्रा से ' . $h . ' घंटे पहले बुक करें, ' . $amt . ' छूट',
                                     'Offer: book ' . $h . '+ hours before departure, save ' . $amt, 'ઓફર: મુસાફરીના ' . $h . ' કલાક પહેલાં બુક કરો, ' . $amt . ' છૂટ')
                    : self::t($lang, 'अफर: ' . $amt . ' छुट', 'ऑफ़र: ' . $amt . ' छूट', 'Offer: ' . $amt . ' off', 'ઓફર: ' . $amt . ' છૂટ'))
                    . ($o['until'] !== '' ? ' (' . date('j M', (int) strtotime($o['until'])) . self::t($lang, ' सम्म)', ' तक)', ')', ' સુધી)') : '');
            }
        } catch (Throwable $e) {
            $offer = '';
        }
        /* 15 Oct 2026 (2A-hi): the hello already teaches the one-message
           booking line, so a customer can book in their very next message
           ("Ram, Surat, bholi, 2" - WaBooking reads it whole). Only while
           chat selling and the combined question are both on. */
        $book = '';
        if (Settings::getBool('wa_booking_on', true) && Settings::getBool('wa_book_combo_on', true)) {
            $book = "\n🎫 " . self::t($lang,
                'टिकट बुक गर्न एउटै सन्देश: नाम, चढ्ने ठाउँ, मिति, कति जना — जस्तै: Ram, Surat, bholi, 2',
                'टिकट बुक करने के लिए एक ही संदेश: नाम, चढ़ने की जगह, तारीख, कितने लोग — जैसे: Ram, Surat, kal, 2',
                'To book, one message: name, boarding point, date, how many — e.g. Ram, Surat, tomorrow, 2',
                'ટિકિટ બુક કરવા એક જ સંદેશ: નામ, ચઢવાની જગ્યા, તારીખ, કેટલા લોકો — દા.ત.: Ram, Surat, કાલે, 2');
        }
        return $open . $hi . self::t($lang,
            'म S Hari Global को सहायक हुँ। टिकट, भाडा, बसको समय वा आफ्नो टिकटबारे सोध्नुहोस्।',
            'मैं S Hari Global का सहायक हूँ। टिकट, किराया, बस का समय या अपने टिकट के बारे में पूछिए।',
            "I'm S Hari Global's assistant. Ask me about tickets, fares, bus times or your own ticket.",
            "હું S Hari Global નો સહાયક છું. ટિકિટ, ભાડું, બસનો સમય કે તમારી ટિકિટ વિશે પૂછો.") . $offer . $book;
    }

    private static function fare(string $text, string $lang, bool $withOffer): string
    {
        $p     = TicketBot::parse($text);
        $seats = max(1, (int) ($p['seats'] ?? 0));
        $dir   = (string) ($p['direction'] ?? '');
        /* 9 Oct 2026 (site facts): every number below is a row of Fare::board()
           - the price the checkout charges for that pickup / drop - instead of
           getInt('fare_to_*') (which skipped main_fares) and one flat return
           line (the return run is priced per DROP). */
        if (!class_exists('Fare')) {
            require_once __DIR__ . '/fare.php';
        }
        $board = Fare::board();
        $priv  = (int) round((float) $board['private']['single']);
        $per   = self::t($lang, '/जना', '/व्यक्ति', '/person');
        $want  = self::origin(' ' . self::norm($text) . ' ');
        if ($want === '') {
            $want = mb_strtolower(trim((string) ($dir === 'toIndia' ? ($p['drop'] ?? $p['boarding'] ?? '') : ($p['boarding'] ?? ''))));
        }
        $short = static fn(array $s): string => (string) (Boarding::stopDisplay((string) $s['name'])['name'] ?: $s['name']);

        /* One direction: a named stop gets its own number; else the price
           groups, cheapest first, each with its stops. */
        $shown = [];
        $side = static function (array $rows, float $default, string $label) use ($want, $short, $seats, $per, $lang, &$shown): array {
            $pick = null;
            if ($want !== '') {
                foreach ($rows as $s) {
                    $name = mb_strtolower((string) $s['name']);
                    if (str_contains($name, $want) || str_contains($want, Boarding::townKey((string) $s['name']))) {
                        $pick = $s;
                        break;
                    }
                }
            }
            $groups = [];
            foreach ($pick !== null ? [$pick] : $rows as $s) {
                $nm = $short($s);
                $amt = (int) round((float) $s['fare']);
                if (!in_array($nm, $groups[$amt] ?? [], true)) {
                    $groups[$amt][] = $nm;
                }
            }
            ksort($groups);
            if ($groups === []) {
                $groups[(int) round($default)] = [];
            }
            $multi = count($groups) > 1;
            $out = [];
            foreach ($groups as $amt => $names) {
                $shown[] = (int) $amt;
                $shown[] = (int) $amt * $seats;
                $out[] = $label . ': ' . inr($amt) . $per
                       . ($seats > 1 ? ' · ' . $seats . self::t($lang, ' जनाको ', ' लोगों का ', ' people: ') . inr($amt * $seats) : '')
                       . (($multi || $pick !== null) && $names !== [] ? ' — ' . implode(', ', $names) : '');
            }
            return $out;
        };

        $lines = [];
        if ($dir !== 'toIndia') {
            $lines = array_merge($lines, $side($board['go'], (float) $board['defaults']['toNepal'], 'Gujarat → Nepal (Rupaidiha)'));
        }
        if ($dir !== 'toNepal') {
            $lines = array_merge($lines, $side($board['back'], (float) $board['defaults']['toIndia'], 'Nepal (Rupaidiha) → Gujarat'));
        }
        $lines[] = self::t($lang, 'Private cabin ', 'Private cabin ', 'Private cabin from ') . inr($priv)
                 . self::t($lang, ' देखि। Online र counter मा भाडा उस्तै।', ' से। Online और counter पर किराया एक समान।', '. Same fare online and at the counter.');
        if ($withOffer) {
            $offer = self::offerLine();
            if ($offer !== '') {
                $lines[] = '🎁 ' . $offer;
            }
        }
        $lines[] = self::t($lang, 'मिति र कहाँबाट भन्नुहोस्, सिट हेरिदिन्छु।',
            'तारीख और कहाँ से, बताइए — सीट देख देता हूँ।', 'Tell me the date and your pickup, and I will check seats.');
        /* 31 Oct 2026 (passenger sim: "bhada ta 1500 matra ho ni Surat bata?" — owner: "galat cha bhane galat
           bhanne"): a fare the writer states that is not one of ours is corrected, politely, before the right one. */
        if (preg_match_all('/(?<![\d\/\-:.])(\d{3,5})(?![\d\/\-:])(?!\s*(?:jana|seat|sit|people|log|persons?|जना|सिट|लोग))/u', TicketBot::asciiDigits($text), $mm) > 0) {
            foreach ($mm[1] as $claimed) {
                $c = (int) $claimed;
                if ($c >= 300 && $c <= 50000 && !in_array($c, $shown, true)) {
                    array_unshift($lines, self::t($lang, 'ℹ️ भाडा ' . inr($c) . ' होइन — सही भाडा यो हो:', 'ℹ️ किराया ' . inr($c) . ' नहीं है — सही किराया यह है:',
                        'ℹ️ The fare is not ' . inr($c) . ' — here is the correct fare:'));
                    break;
                }
                if ($c >= 300 && $c <= 50000 && in_array($c, $shown, true)) {
                    // round 2: "Surat bata 2 jana ko 4400 lagcha?" — yes, that is right
                    array_unshift($lines, self::t($lang, '✅ हो — ' . inr($c) . ' ठीक हो:', '✅ हाँ — ' . inr($c) . ' सही है:', '✅ Yes — ' . inr($c) . ' is right:'));
                    break;
                }
            }
        }
        return implode("\n", $lines);
    }

    private static function timing(string $t, string $text, string $lang): string
    {
        $routes = self::routes();
        if ($routes === []) {
            return '';
        }
        $early = self::t($lang, 'चढ्ने ठाउँमा ६० मिनेट अगाडि पुग्नुहोस्।', 'चढ़ने की जगह पर 60 मिनट पहले पहुँचिए।',
            'Please reach the pickup 60 minutes early.');

        // Which stop did they name? The one written before "bata / se / from"
        // is where they board ("rupdia bata surat kahile aaune" boards at
        // Rupaidiha); else the parser; else the first place in the sentence.
        $want = self::origin($t);
        if ($want === '') {
            $want = mb_strtolower(trim((string) (TicketBot::parse($text)['boarding'] ?? '')));
        }
        if ($want === '') {
            $first = PHP_INT_MAX;
            foreach (self::PLACE_ALIASES as $alias => $key) {
                if (preg_match('/(?<![\p{L}])' . preg_quote($alias, '/') . '/u', $t, $m, PREG_OFFSET_CAPTURE) === 1
                    && $m[0][1] < $first) {
                    $first = $m[0][1];
                    $want  = $key;
                }
            }
        }
        if ($want !== '') {
            foreach ($routes as $r) {
                foreach ($r['board'] as $s) {
                    $name = mb_strtolower($s['name']);
                    if ($want === $name || str_contains($name, $want) || str_contains($want, $name)
                        || Boarding::stopDisplay($want)['code'] === Boarding::stopDisplay($s['name'])['code']) {
                        $at = self::short($s['name']);
                        require_once __DIR__ . '/rundays.php';
                        return self::t($lang,
                            $at . ' बाट ' . $r['to'] . ' जाने बस ' . RunDays::say('ne') . ' ' . self::clock($s['time']) . ' मा छुट्छ। ' . $early,
                            $at . ' से ' . $r['to'] . ' जाने वाली बस ' . RunDays::say('hi') . ' ' . self::clock($s['time']) . ' पर निकलती है। ' . $early,
                            'The bus from ' . $at . ' to ' . $r['to'] . ' leaves ' . RunDays::say('en') . ' at ' . self::clock($s['time']) . '. ' . $early)
                            . "\n" . self::bookLine($lang);
                    }
                }
            }
        }

        // No stop named: the whole timetable in two lines.
        $lines = [];
        foreach ($routes as $r) {
            $stops = array_map(static fn(array $s): string => self::short($s['name']) . ' ' . self::clock($s['time']), $r['board']);
            $lines[] = $r['from'] . ' → ' . $r['to'] . ': ' . implode(' · ', $stops);
        }
        $lines[] = self::t($lang, 'कुन ठाउँबाट चढ्नुहुन्छ?', 'आप कहाँ से चढ़ेंगे?', 'Where will you board?');
        $lines[] = self::bookLine($lang);
        return implode("\n", $lines);
    }

    /**
     * 16 Nov 2026 (P6-2a): one line under a timetable answer — where to book.
     * The same reply (free 24 h window), never a message of its own.
     */
    private static function bookLine(string $lang): string
    {
        return '🎫 ' . self::t($lang, 'अनलाइन बुक: ', 'ऑनलाइन बुक करें: ', 'Book online: ', 'ઓનલાઇન બુક: ') . appUrl('');
    }

    private static function offers(string $lang): string
    {
        $line = self::offerLine();
        if ($line !== '') {
            return '🎁 ' . $line . "\n" . self::t($lang, 'यो booking मा आफैं लाग्छ — छुट्टै code चाहिँदैन।',
                'यह booking पर अपने आप लगता है — अलग code नहीं चाहिए।', 'It is applied to your booking automatically — no code needed.');
        }
        return self::t($lang,
            'आज कुनै offer चलिरहेको छैन। भाडा online र counter मा उस्तै छ।',
            'आज कोई offer नहीं चल रहा। किराया online और counter पर एक समान है।',
            'No offer is running today. The fare is the same online and at the counter.');
    }

    private static function website(string $lang): string
    {
        $web = Settings::getString('company_web', 'shreehariglobal.in');
        return '🌐 https://' . $web . "\n"
             . self::t($lang, 'टिकट बुक: ', 'टिकट बुक: ', 'Book: ') . 'https://' . $web . '/#/'
             . self::t($lang, ' · मेरो टिकट: ', ' · मेरा टिकट: ', ' · My ticket: ') . 'https://' . $web . '/#/my'
             . self::t($lang, ' · बस कहाँ: ', ' · बस कहाँ: ', ' · Live bus: ') . 'https://' . $web . "/navigate.html\n"
             . self::t($lang, 'मोबाइल नम्बर र OTP मात्र — account चाहिँदैन।', 'मोबाइल नंबर और OTP ही — account नहीं चाहिए।',
                'Just your mobile number and an OTP — no account needed.');
    }

    private static function contact(string $lang): string
    {
        $c = Settings::company();
        return '📞 ' . self::t($lang, 'कार्यालय', 'ऑफिस', 'Office') . ': ' . $c['phone'] . ' (call / WhatsApp)' . "\n"
             . self::t($lang, 'काउन्टर', 'काउंटर', 'Counters') . ': ' . $c['counters'] . "\n"
             . '📍 ' . $c['address'];
    }

    /** A knowledge-base article, only on a strong and clear match. */
    private static function knowledge(string $fromRaw, string $text, string $lang): ?string
    {
        if (!Settings::getBool('ai_kb_on', false)) {
            return null;
        }
        try {
            require_once INCLUDE_PATH . '/aiknowledge.php';
            require_once INCLUDE_PATH . '/aitools.php';
            $role = (string) (AiTools::whoIs($fromRaw)['role'] ?? 'customer');
            $hits = AiKb::search($text, $role, 2);
        } catch (Throwable $e) {
            return null;
        }
        if (!self::kbSure($hits)) {
            return null;                        // not sure which article: the assistant decides
        }
        return AiKb::answer($hits[0], $lang === 'en' ? 'en' : $lang);
    }

    /**
     * 16 Nov 2026 (P7-3c) — re-calibrated for AiKb's rarity-weighted score:
     * the top article answers WITHOUT the assistant only when it scores 6+,
     * clearly beats the next one (1.3x), and matched two different TOPIC
     * words of the question (AiKb::STOP words such as "kati", "milcha",
     * "lana", "bus", "ticket" do not count), or is its exact title. Common
     * words alone ("bus ticket kati ho", "pet lana milcha?") never pass: on
     * the rarity scale a filler word can weigh as much as a topic word, and a
     * score of 20+ is reachable without the title.
     *
     * @param list<array<string,mixed>> $hits AiKb::search() output, best first
     */
    public static function kbSure(array $hits): bool
    {
        if ($hits === []) {
            return false;
        }
        $top    = (float) ($hits[0]['_score'] ?? 0);
        $second = (float) ($hits[1]['_score'] ?? 0);
        $topic  = (int) ($hits[0]['_topic'] ?? ($hits[0]['_words'] ?? 0));
        return $top >= 6.0 && $top >= 1.3 * $second && ($topic >= 2 || !empty($hits[0]['_title']));
    }

    /* =================================================================
     *  Helpers
     * ================================================================= */

    /**
     * Their own ticket, money, number or a complaint — never a canned answer.
     * Its own list, narrower than WaBooking's: "office kaha cha?" is a
     * question about US, while WaBooking (which guards a SALE) treats every
     * "kaha cha" as a reason not to sell.
     */
    private const PERSONAL = ['mero', 'mera', 'meri', 'my', 'hamro', 'hamaro', 'humara', 'हमारा', 'मेरो', 'मेरा', 'मेरी', 'हाम्रो',
        'admin', 'ticket kahile', 'ticket aau', 'ticket aun',
        'galat', 'galti', 'wrong', 'mistake', 'problem', 'samasya', 'error', 'aayena', 'aaena', 'ayena', 'aayeko chaina',
        'pugena', 'milena', 'nahi aaya', 'nahi aya', 'not received', 'cancel', 'radd', 'refund', 'paisa firta', 'paise wapas',
        'change', 'badal', 'sachya', 'sudhar', 'correct', 'reschedule', 'resend', 'pathaideu', 'harayo', 'lost',
        'payment gar', 'payment kiya', 'paisa tire', 'paid', 'katyo', 'kat gaya', 'complain', 'gunaso', 'ujuri',
        'गलत', 'गल्ती', 'आएन', 'पुगेन', 'मिलेन', 'समस्या', 'रद्द', 'क्यान्सिल', 'फिर्ता', 'रिफन्ड', 'बदल', 'सच्या', 'हरायो',
        'गुनासो', 'नहीं आया'];

    private static function personal(string $t): bool
    {
        if (preg_match('/shg[-\s]?[a-z0-9]/iu', $t) === 1) {
            return true;
        }
        foreach (self::PERSONAL as $w) {
            if (preg_match('/(?<![\p{L}\p{M}\p{N}])' . preg_quote($w, '/') . '/u', $t) === 1) {
                return true;
            }
        }
        return false;
    }

    /** 26 Nov 2026 (fx1): is this line a bare hello? WaBot's welcome shows the menu for it even with wa_faq_on off. */
    public static function greets(string $text): bool
    {
        return self::isGreeting(' ' . self::norm($text) . ' ');
    }

    private static function isGreeting(string $t): bool
    {
        $s = trim(preg_replace('/[!.,?🙏\s]+/u', ' ', $t) ?? $t);
        return preg_match('/^(namaste|namaskar|namaskaar|hello|hi|hii|hey|hlo|helo|jai shree ram|ram ram|good morning|good evening|'
            . 'k cha|ke cha|kasto cha|kasto chha|k xa|kem cho|kem chho|'
            // 16 Nov 2026 (B1): Gujarati "હેલો" (hello) beside the Hindi "हेलो" - a Gujarati hello got the menu, not the booking line
            . 'नमस्ते|नमस्कार|हेलो|राम राम|सुप्रभात|નમસ્તે|હેલો|કેમ છો)'
            . '( (ji|jee|dai|daju|bhai|sir|hajur|didi|saheb|જી|जी|दाइ|हजुर))?$/u', $s) === 1;
    }

    private static function has(string $t, array $words): bool
    {
        foreach ($words as $w) {
            if (preg_match('/(?<![\p{L}\p{M}])' . preg_quote($w, '/') . '/u', $t) === 1) {
                return true;
            }
        }
        return false;
    }

    /** @return list<array{from:string, to:string, board:list<array{name:string,time:string}>}> */
    private static function routes(): array
    {
        $out = [];
        try {
            foreach (Database::fetchAll('SELECT id, from_city, to_city FROM routes WHERE is_active = 1 ORDER BY sort_order, dep_time') as $r) {
                $board = [];
                foreach (Database::fetchAll(
                    "SELECT stop_name, stop_time FROM route_stops WHERE route_id = :r AND stop_type = 'boarding'" . Boarding::activeSql() . " ORDER BY sort_order, id",
                    ['r' => (int) $r['id']]) as $s) {
                    if ((string) ($s['stop_time'] ?? '') !== '') {
                        $board[] = ['name' => (string) $s['stop_name'], 'time' => (string) $s['stop_time']];
                    }
                }
                if ($board !== []) {
                    $out[] = ['from' => (string) $r['from_city'], 'to' => (string) $r['to_city'], 'board' => $board];
                }
            }
        } catch (Throwable $e) {
            return [];
        }
        return $out;
    }

    /** The place written right before "bata / se / from / बाट / से" — where they board. */
    private static function origin(string $t): string
    {
        foreach (self::PLACE_ALIASES as $alias => $key) {
            if (preg_match('/(?<![\p{L}])' . preg_quote($alias, '/') . '[\p{L}]*\s+(?:bata|baata|se|from|dekhi|बाट|से|देखि)(?![\p{L}])/u', $t) === 1) {
                return $key;
            }
        }
        return '';
    }

    private static function offerLine(): string
    {
        if (!class_exists('Fare')) {
            require_once INCLUDE_PATH . '/fare.php';
        }
        $offers = Fare::runningOffers();
        return $offers === [] ? '' : implode(' · ', array_map([Fare::class, 'offerLine'], $offers));
    }

    private static function clock(string $time): string
    {
        $ts = strtotime($time);
        return $ts === false ? $time : date('g:i A', $ts);
    }

    /** "S Hari Parking, Nana Chiloda (Amd)" -> "Ahmedabad (Nana Chiloda)" — what people call it. */
    private static function short(string $name): string
    {
        if (stripos($name, 'chiloda') !== false) {
            return 'Ahmedabad (Nana Chiloda)';
        }
        // round 2 (passenger sim: "Barauda बाट …" while every other reply says Baroda): the stop's display name
        try {
            require_once INCLUDE_PATH . '/boarding.php';
            $d = (string) (Boarding::stopDisplay($name)['name'] ?? '');
            return $d !== '' ? $d : $name;
        } catch (Throwable $e) {
            return $name;
        }
    }

    /** Lower-case, punctuation to spaces, one space between words. */
    private static function norm(string $text): string
    {
        $t = mb_strtolower(trim($text));
        $t = preg_replace('/[?？!.,;:।॥"\'()]+/u', ' ', $t) ?? $t;
        return trim(preg_replace('/\s+/u', ' ', $t) ?? $t);
    }

    private static function lang(string $text): string
    {
        $l = TicketBot::detectLang($text);
        if ($l === 'en') {
            // round 2 (passenger sim: "bachha ko ticket lagcha?" answered in English): romanised Nepali / Hindi words
            $low = mb_strtolower($text);
            $ne = preg_match_all('/(?<![a-z])(kaha|kata|kati|cha|xa|chha|ho|bata|dekhi|samma|lai|ko|hajur|garna|garne|garnu|k|dinus|bholi|aaja|baki|khali|tirne|lagcha|lagchha|parcha|milcha|chahincha|chahiyo|mero|malai|paryo|hunchha|jancha|janchha|chaina|bachha)(?![a-z])/u', $low);
            $hi = preg_match_all('/(?<![a-z])(kaise|kitna|kitne|kya|hai|hain|mujhe|mera|meri|chahiye|batao|kab|kahan|nahi|aap|kijiye|dijiye|lagega|milega|se|tak|ka|ki)(?![a-z])/u', $low);
            if ($ne > 0 || $hi > 0) {
                $l = $hi > $ne ? 'hi' : 'ne';
            }
        }
        return in_array($l, ['ne', 'hi', 'gu'], true) ? $l : 'en';
    }

    private static function t(string $lang, string $ne, string $hi, string $en, string $gu = ''): string
    {
        return match ($lang) { 'ne' => $ne, 'hi' => $hi, 'gu' => ($gu !== '' ? $gu : $en), default => $en };
    }

    private static function firstName(string $full): string
    {
        $full = trim($full);
        return $full === '' ? '' : (string) (preg_split('/\s+/u', $full)[0] ?? '');
    }

    /** The house mantra opens a conversation once, not every hello. */
    private static function greetedRecently(string $who): bool
    {
        if ($who === '') {
            return true;
        }
        try {
            $at = (int) Database::scalar("SELECT kvalue FROM kv_store WHERE kscope = 'wa_greet' AND kkey = :k", ['k' => $who], 0);
            if (self::$dry) {
                return $at > time() - 7200;     // a suggestion stamps nothing
            }
            Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('wa_greet', :k, :v, 'wafaq')
                           ON DUPLICATE KEY UPDATE kvalue = :v2", ['k' => $who, 'v' => (string) time(), 'v2' => (string) time()]);
            return $at > time() - 7200;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** A local answer joins the assistant's memory, so "ani bholi ko?" still has its context. */
    private static function remember(string $who, string $user, string $reply): void
    {
        if (self::$dry) {
            return;
        }
        try {
            require_once INCLUDE_PATH . '/aiagent.php';
            AiAgent::remember($who, $user, $reply);
        } catch (Throwable $e) {
        }
    }

    /** Admin → AI Activity counts these as "local:<intent>" — the share that never needed AI. */
    private static function log(string $fromRaw, string $who, string $intent, float $t0): void
    {
        if (self::$dry) {
            return;
        }
        try {
            require_once INCLUDE_PATH . '/aitools.php';
            $role = (string) (AiTools::whoIs($fromRaw)['role'] ?? 'customer');
            Database::insert('ai_agent_calls', [
                'created_at' => date('Y-m-d H:i:s'),
                'phone'      => $who,
                'role'       => in_array($role, ['customer', 'staff', 'admin'], true) ? $role : 'customer',
                'channel'    => 'whatsapp',
                'tool'       => mb_substr('local:' . $intent, 0, 40),
                'args'       => '{}',
                'ok'         => 1,
                'detail'     => 'answered on the VPS, no AI call',
                'booking_id' => null,
                'ms'         => (int) round((microtime(true) - $t0) * 1000),
            ]);
        } catch (Throwable $e) {
        }
    }
}
