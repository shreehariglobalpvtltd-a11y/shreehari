<?php
/**
 * =====================================================================
 *  PromoStrip — the home-screen offers / festival strip (wc1 MK2,
 *  2 Dec 2026).
 *
 *  Owner (1 Dec, Nepali): "app bhitra Nepali ma marketing - chadparva ko
 *  shubhakamana, sachai offer; jhuto chhut, jhuto countdown navaos."
 *
 *  The office writes short lines (Nepali first, <= 90 characters) in
 *  admin/promo-strip.php; the app shows today's lines on the home screen
 *  (assets/js/40-promo.js, via api/promos.php). Honesty rules:
 *    - a typed line may never promise money: no %, free, छुट, off,
 *      discount, guarantee. An 'offer' row links a RUNNING auto-apply
 *      coupon and the amount line is written here from that coupon
 *      (Fare::runningOffers), so the strip can never promise what the
 *      checkout does not give; a coupon that stopped running hides the row;
 *    - no seat counts, no "only today", no countdown or crowd-pressure words;
 *    - every number must be a real one (MkAutopilot::check: fares,
 *      departure times, the office phone), and no links.
 *  When festival_cal_on is on and B7's FestivalCal is present, a greeting
 *  for the festival that is near (FestivalCal::current) is added.
 *  promo_strip_on = 0: active() returns [] and nothing is shown.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class PromoStrip
{
    public const TEXT_MAX = 90;
    public const KINDS    = ['offer', 'festival', 'notice'];
    public const BS_MONTHS = ['बैशाख', 'जेठ', 'असार', 'साउन', 'भदौ', 'असोज', 'कार्तिक', 'मंसिर', 'पुष', 'माघ', 'फागुन', 'चैत'];

    /* Money words: the server writes the offer line itself from the coupon.
       छुट/छूट = discount, but छुट्छ / छुट्ने = "departs" (a vowel sign or
       halant follows), the same exception MkAutopilot::check makes. */
    private const MONEY = [
        '/%/u', '/\bfree\b/iu', '/फ्री|मुफ्त|निःशुल्क|निशुल्क/u', '/छ[ुू]ट(?![\x{093E}-\x{094D}])/u',
        '/discount|cashback|कैशबैक|guarantee|ग्यारेन्टी|गारंटी|\boff\b|\bsale\b|सेल/iu',
    ];
    /* No fake scarcity, no countdown, no rush (owner rule). */
    private const PRESSURE = [
        '/सि[टट]\s*(मात्र\s*)?बा[ँं]?की|सीट\s*बाकी|seats?\s*(are\s*)?left|only\s*\d+|last\s+(few\s+)?seats?|अन्तिम\s*सि[टट]/iu',
        '/limited|सीमित|भीड|hurry|जल्दी|छिटो\s*गर|countdown|ends?\s+(in|soon|today)|expir/iu',
        '/घण्टा\s*बा[ँं]?की|घंटे?\s*बाकी|दिन\s*बा[ँं]?की|दिन\s*बाकी|आज\s*मात्र|आज\s*ही|only\s+today|today\s+only|अहिले\s*नै|now\s+or\s+never/iu',
    ];
    /* Pad for MkAutopilot::check (it refuses lines under 30 characters, a
       WhatsApp rule): no digits, links or promise words in it. */
    private const PAD = ' · एस हरि ग्लोबल भारत नेपाल बस सेवा';

    private function __construct() {}

    public static function on(): bool
    {
        return Settings::getBool('promo_strip_on', false);
    }

    /* =================================================================
     *  Read: today's lines for the app
     * ================================================================= */

    /**
     * The lines the app shows today. country: 'IN' | 'NP' | '' (unknown =
     * only the rows meant for everyone).
     *
     * @return list<array<string,mixed>>
     */
    public static function active(?string $today = null, string $country = ''): array
    {
        if (!self::on()) {
            return [];
        }
        $today   = $today ?? todayISO();
        $country = in_array($country, ['IN', 'NP'], true) ? $country : '';
        try {
            $rows = Database::fetchAll(
                "SELECT * FROM promo_items
                  WHERE is_active = 1 AND start_date <= :d1 AND end_date >= :d2
                    AND (country = 'all' OR country = :c)
                  ORDER BY sort, id LIMIT 8",
                ['d1' => $today, 'd2' => $today, 'c' => $country === '' ? 'all' : $country]
            );
        } catch (Throwable $e) {
            return [];          // table not migrated yet: no strip
        }
        $running = self::runningById();
        $out = [];
        foreach ($rows as $r) {
            // Belt and braces: a row typed straight into the database is checked too.
            $bad = false;
            foreach (['text_ne', 'text_hi', 'text_en'] as $k) {
                if (self::wordsWhy((string) $r[$k], $r['coupon_id'] !== null) !== '') {
                    $bad = true;
                }
            }
            if ($bad || trim((string) $r['text_ne']) === '') {
                continue;
            }
            $offer = null;
            $until = (string) $r['end_date'];
            if ($r['coupon_id'] !== null) {
                $o = $running[(int) $r['coupon_id']] ?? null;
                if ($o === null) {
                    continue;   // the coupon stopped running: never promise it
                }
                $offer = [
                    'type' => $o['type'], 'amt' => $o['value'], 'max' => $o['max'], 'min' => $o['min'], 'ahead' => (int) ($o['ahead'] ?? 0),
                    'first' => (bool) ($o['first'] ?? false), 'perUser' => (int) ($o['perUser'] ?? 0), 'route' => (string) ($o['route'] ?? ''),
                ];
                if ($o['until'] !== '' && $o['until'] < $until) {
                    $until = $o['until'];
                }
            } elseif ((string) $r['kind'] === 'offer') {
                continue;       // an offer row without its coupon says nothing true
            }
            $out[] = [
                'id'      => (string) (int) $r['id'],
                'kind'    => (string) $r['kind'],
                'text'    => ['ne' => (string) $r['text_ne'], 'hi' => (string) $r['text_hi'], 'en' => (string) $r['text_en']],
                'sub'     => self::subLine($offer, $until),
                'until'   => $until,
                'untilBs' => self::bsLabel($until),
                'cta'     => (string) $r['cta'],
                'dir'     => (string) $r['dir'],
                'town'    => (string) $r['town'],
                'offer'   => $offer,
            ];
        }
        return array_merge(self::festivalGreeting($today), $out);
    }

    /**
     * The small second line, per language: the coupon's own amount (never a
     * typed one) and the plain end date ("माघ ५ सम्म") - no ticking timer.
     * Written here so the phone downloads no language tables.
     *
     * @param array<string,mixed>|null $o
     * @return array{ne:string, hi:string, en:string}
     */
    public static function subLine(?array $o, string $until): array
    {
        $out = ['ne' => [], 'hi' => [], 'en' => []];
        $inr = static fn ($n): string => '₹' . number_format((float) $n);
        if ($o !== null) {
            $amt = $o['type'] === 'percent' ? rtrim(rtrim(number_format((float) $o['amt'], 2), '0'), '.') . '%' : $inr($o['amt']);
            $ne = $amt . ' छुट';
            $hi = $amt . ' छूट';
            $en = $amt . ' off';
            if ($o['type'] === 'percent' && (float) $o['max'] > 0) {
                $ne .= ' (बढीमा ' . $inr($o['max']) . ')';
                $hi .= ' (अधिकतम ' . $inr($o['max']) . ')';
                $en .= ' (up to ' . $inr($o['max']) . ')';
            }
            if ((float) $o['min'] > 0) {
                $ne .= ' · ' . $inr($o['min']) . '+ को बुकिङमा';
                $hi .= ' · ' . $inr($o['min']) . '+ बुकिंग पर';
                $en .= ' · on ' . $inr($o['min']) . '+';
            }
            $h = (int) $o['ahead'];
            if ($h > 0) {
                $ne .= ' · यात्रा भन्दा ' . $h . ' घण्टा अगाडि बुक गर्दा';
                $hi .= ' · यात्रा से ' . $h . ' घंटे पहले बुक करने पर';
                $en .= ' · booked ' . $h . '+ h ahead';
            }
            /* The coupon's own limits, so nobody is shown a discount the
               checkout then refuses (Fare::couponDiscount). */
            $rt = (string) ($o['route'] ?? '');
            if ($rt !== '') {
                $ne .= ' · ' . $rt . ' बसमा मात्र';
                $hi .= ' · केवल ' . $rt . ' बस पर';
                $en .= ' · ' . $rt . ' bus only';
            }
            if (!empty($o['first'])) {
                $ne .= ' · पहिलो बुकिङमा मात्र';
                $hi .= ' · केवल पहली बुकिंग पर';
                $en .= ' · first booking only';
            }
            $pu = (int) ($o['perUser'] ?? 0);
            if ($pu > 0) {
                $ne .= ' · एक व्यक्तिलाई ' . ($pu === 1 ? 'एक' : (string) $pu) . ' पटक मात्र';
                $hi .= ' · प्रति व्यक्ति ' . ($pu === 1 ? 'एक' : (string) $pu) . ' बार';
                $en .= ' · ' . ($pu === 1 ? 'once' : $pu . ' times') . ' per person';
            }
            $out = ['ne' => [$ne], 'hi' => [$hi], 'en' => [$en]];
        }
        if ($until !== '' && ($t = strtotime($until)) !== false) {
            $ad = date('j M', $t);
            $bs = self::bsLabel($until);
            $out['ne'][] = ($bs !== '' ? $bs : $ad) . ' सम्म';
            $out['hi'][] = $ad . ' तक';
            $out['en'][] = 'till ' . $ad;
        }
        return ['ne' => implode(' · ', $out['ne']), 'hi' => implode(' · ', $out['hi']), 'en' => implode(' · ', $out['en'])];
    }

    /** Running auto-apply offers keyed by coupons.id (Fare::runningOffers gives codes only). */
    private static function runningById(): array
    {
        try {
            require_once __DIR__ . '/fare.php';
            $byCode = [];
            foreach (Fare::runningOffers() as $o) {
                $byCode[strtoupper($o['code'])] = $o;
            }
            if ($byCode === []) {
                return [];
            }
            $out = [];
            /* runningOffers() does not carry the coupon's own limits; the strip
               must say them (couponDiscount refuses the discount otherwise). */
            $rows = Database::fetchAll(
                'SELECT c.*, r.from_city AS r_from, r.to_city AS r_to
                   FROM coupons c LEFT JOIN routes r ON r.id = c.route_id
                  WHERE c.is_active = 1 AND c.auto_apply = 1'
            );
            foreach ($rows as $c) {
                $k = strtoupper((string) $c['code']);
                if (!isset($byCode[$k])) {
                    continue;
                }
                $route = '';
                if ($c['route_id'] !== null) {
                    $route = trim((string) ($c['r_from'] ?? '')) . ' → ' . trim((string) ($c['r_to'] ?? ''));
                    if (trim((string) ($c['r_from'] ?? '')) === '') {
                        continue;   // route gone: nobody can get it, so never show it
                    }
                }
                $out[(int) $c['id']] = $byCode[$k] + [
                    'first'   => !empty($c['first_booking_only']) || !empty($c['first_time']),
                    'perUser' => (int) ($c['per_user_limit'] ?? 0),
                    'route'   => $route,
                ];
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * B7's festival calendar (festival_cal_on): a plain greeting, no numbers,
     * no discount. Read defensively: FestivalCal may not be deployed yet.
     *
     * @return list<array<string,mixed>>
     */
    public static function festivalGreeting(string $today): array
    {
        if (!Settings::getBool('festival_cal_on', false)) {
            return [];
        }
        $file = __DIR__ . '/festivals.php';
        if (!class_exists('FestivalCal') && is_file($file)) {
            require_once $file;
        }
        if (!class_exists('FestivalCal') || !method_exists('FestivalCal', 'current')) {
            return [];
        }
        try {
            $cur = FestivalCal::current($today);
        } catch (Throwable $e) {
            return [];
        }
        if (!is_array($cur)) {
            return [];
        }
        $out = [];
        foreach (['go', 'back'] as $phase) {
            $f = $cur[$phase] ?? null;
            if (!is_array($f)) {
                continue;
            }
            $ne = trim((string) ($f['name_ne'] ?? $f['name'] ?? ''));
            if ($ne === '' || preg_match('/\d/u', $ne) === 1) {
                continue;
            }
            $hi = trim((string) ($f['name_hi'] ?? '')) ?: $ne;
            $en = trim((string) ($f['name_en'] ?? '')) ?: $ne;
            $text = $phase === 'go'
                ? ['ne' => $ne . ' आउँदैछ 🪔 घर जाने बस अनलाइन बुक गर्नुहोस्', 'hi' => $hi . ' आ रहा है 🪔 घर जाने की बस ऑनलाइन बुक करें', 'en' => $en . ' is near 🪔 book your bus home online']
                : ['ne' => $ne . 'को शुभकामना 🙏 गुजरात फर्कने बस अनलाइन बुक गर्नुहोस्', 'hi' => $hi . ' की शुभकामनाएँ 🙏 गुजरात लौटने की बस बुक करें', 'en' => 'Happy ' . $en . ' 🙏 book your bus back to Gujarat'];
            $out[] = [
                'id' => 'f' . (int) ($f['id'] ?? 0) . $phase, 'kind' => 'festival', 'text' => $text, 'sub' => ['ne' => '', 'hi' => '', 'en' => ''],
                'until' => '', 'untilBs' => '', 'cta' => 'book', 'dir' => $phase === 'go' ? 'go' : 'back', 'town' => '', 'offer' => null,
            ];
        }
        return $out;
    }

    /** "माघ ५" for an AD date ('' outside the BS table). */
    public static function bsLabel(string $iso): string
    {
        if ($iso === '') {
            return '';
        }
        require_once __DIR__ . '/bsdate.php';
        $b = BsDate::fromAd($iso);
        if ($b === null) {
            return '';
        }
        return self::BS_MONTHS[$b['m'] - 1] . ' ' . strtr((string) $b['d'], ['0' => '०', '1' => '१', '2' => '२', '3' => '३', '4' => '४', '5' => '५', '6' => '६', '7' => '७', '8' => '८', '9' => '९']);
    }

    /* =================================================================
     *  Write: the office's form
     * ================================================================= */

    /**
     * Why a typed line may not be shown ('' = fine). Words only, no DB:
     * also run on every read.
     */
    public static function wordsWhy(string $text, bool $hasCoupon): string
    {
        $t = trim($text);
        if ($t === '') {
            return '';
        }
        if (mb_strlen($t) > self::TEXT_MAX) {
            return 'धेरै लामो (' . mb_strlen($t) . '/' . self::TEXT_MAX . ') · too long';
        }
        foreach (self::MONEY as $rx) {
            if (preg_match($rx, $t, $m) === 1) {
                return '"' . $m[0] . '" लेख्न मिल्दैन — छुट कुपन छानेपछि सर्भरले आफैं लेख्छ · discount words come from the linked offer only';
            }
        }
        if (!$hasCoupon && preg_match('/₹|रु\.?\s*\d|\bRs\.?\b|\bINR\b|NPR/iu', $t, $m) === 1) {
            return '"' . $m[0] . '" — पैसाको रकम कुपनबिना लेख्न मिल्दैन · no amount without a linked offer';
        }
        foreach (self::PRESSURE as $rx) {
            if (preg_match($rx, $t, $m) === 1) {
                return '"' . $m[0] . '" — सिट संख्या / समय-सीमा / हतार गराउने शब्द मिल्दैन · no seat counts, countdowns or rush words';
            }
        }
        if (preg_match('~https?://|www\.|wa\.me~iu', $t) === 1) {
            return 'लिङ्क राख्न मिल्दैन · no links';
        }
        return '';
    }

    /**
     * The full check for a typed line: words, then MkAutopilot::check for
     * numbers (every number a real fare / departure time / office phone).
     */
    public static function textWhy(string $text, bool $hasCoupon, ?array $facts = null): string
    {
        $why = self::wordsWhy($text, $hasCoupon);
        if ($why !== '' || trim($text) === '') {
            return $why;
        }
        if (preg_match('/[0-9०-९]/u', $text) !== 1) {
            return '';      // nothing to check against the facts
        }
        try {
            require_once __DIR__ . '/mkautopilot.php';
            $facts = $facts ?? MkAutopilot::facts();
            $facts['offer'] = '';   // the strip never borrows the WhatsApp offer text's exemptions
            $w = '';
            if (MkAutopilot::check(trim($text) . self::PAD, $facts, $w) === '') {
                return 'अंक मिलेन (' . $w . ') — भाडा, छुट्ने समय वा अफिस फोन मात्र · numbers must be real fares / times / office phone';
            }
        } catch (Throwable $e) {
            return 'अंक जाँच्न सकिएन · could not check the numbers, remove them';
        }
        return '';
    }

    /**
     * Clean + check one form post. Returns the row to store, or null with
     * $errors filled (field => Nepali-first message).
     *
     * @param array<string,mixed> $in
     * @param array<string,string> $errors
     * @return array<string,mixed>|null
     */
    public static function validate(array $in, array &$errors, ?array $facts = null): ?array
    {
        $errors = [];
        $s = static fn (string $k, int $max): string => mb_substr(trim(is_scalar($in[$k] ?? null) ? (string) $in[$k] : ''), 0, $max + 40);
        $kind = in_array($in['kind'] ?? '', self::KINDS, true) ? (string) $in['kind'] : 'notice';
        $couponId = (int) ($in['coupon_id'] ?? 0);
        $coupon = null;
        if ($couponId > 0) {
            $coupon = Database::fetch(
                'SELECT id, code, valid_until FROM coupons WHERE id = :i AND is_active = 1 AND auto_apply = 1',
                ['i' => $couponId]
            );
            if ($coupon === null) {
                $errors['coupon_id'] = 'यो अफर चलिरहेको छैन (Admin → Offers मा auto-apply अन गर्नुहोस्) · not a running auto-apply offer';
            }
        }
        if ($kind === 'offer' && $coupon === null && !isset($errors['coupon_id'])) {
            $errors['coupon_id'] = 'अफर प्रकारमा चलिरहेको कुपन छान्नुहोस् · an offer row needs a running offer';
        }
        $row = [
            'kind'       => $kind,
            'text_ne'    => $s('text_ne', self::TEXT_MAX),
            'text_hi'    => $s('text_hi', self::TEXT_MAX),
            'text_en'    => $s('text_en', self::TEXT_MAX),
            'start_date' => (string) ($in['start_date'] ?? ''),
            'end_date'   => (string) ($in['end_date'] ?? ''),
            'coupon_id'  => $coupon !== null ? (int) $coupon['id'] : null,
            'festival_id' => (int) ($in['festival_id'] ?? 0) > 0 ? (int) $in['festival_id'] : null,
            'cta'        => ($in['cta'] ?? 'book') === 'none' ? 'none' : 'book',
            'dir'        => in_array($in['dir'] ?? '', ['go', 'back'], true) ? (string) $in['dir'] : '',
            'town'       => mb_substr(preg_replace('/[^\p{L}\p{N} .\-]/u', '', $s('town', 60)) ?? '', 0, 60),
            'country'    => in_array($in['country'] ?? '', ['IN', 'NP'], true) ? (string) $in['country'] : 'all',
            'push_ok'    => !empty($in['push_ok']) ? 1 : 0,
            'sort'       => max(-999, min(999, (int) ($in['sort'] ?? 0))),
        ];
        if ($row['text_ne'] === '') {
            $errors['text_ne'] = 'नेपाली पाठ चाहिन्छ · Nepali text is required';
        }
        foreach (['text_ne', 'text_hi', 'text_en'] as $k) {
            if (!isset($errors[$k]) && $row[$k] !== '') {
                $w = self::textWhy($row[$k], $coupon !== null, $facts);
                if ($w !== '') {
                    $errors[$k] = $w;
                }
            }
        }
        if (!Security::isValidDate($row['start_date'])) {
            $errors['start_date'] = 'सुरु मिति चाहिन्छ · start date';
        }
        if (!Security::isValidDate($row['end_date'])) {
            $errors['end_date'] = 'अन्तिम मिति चाहिन्छ · end date';
        } elseif (isset($row['start_date']) && Security::isValidDate($row['start_date'])) {
            if ($row['end_date'] < $row['start_date']) {
                $errors['end_date'] = 'अन्तिम मिति सुरु भन्दा पछि हुनुपर्छ · end before start';
            } elseif ($row['end_date'] > addDaysISO($row['start_date'], 120)) {
                $errors['end_date'] = 'बढीमा १२० दिन · at most 120 days';
            }
        }
        if ($coupon !== null && !isset($errors['end_date']) && (string) ($coupon['valid_until'] ?? '') !== ''
            && (string) $coupon['valid_until'] < $row['start_date']) {
            $errors['coupon_id'] = 'यो अफर सुरु मितिअघि नै सकिन्छ · the offer ends before this row starts';
        }
        return $errors === [] ? $row : null;
    }

    /**
     * Save (insert or update). Returns the id.
     *
     * @param array<string,mixed> $row from validate()
     */
    public static function save(array $row, int $id, int $by): int
    {
        if ($id > 0) {
            Database::update('promo_items', $row, 'id = :id', ['id' => $id]);
            return $id;
        }
        $row['created_by'] = $by > 0 ? $by : null;
        $row['is_active']  = 1;
        return Database::insert('promo_items', $row);
    }

    public static function setActive(int $id, bool $on): void
    {
        Database::update('promo_items', ['is_active' => $on ? 1 : 0], 'id = :id', ['id' => $id]);
    }

    /** @return list<array<string,mixed>> newest first, for the admin list */
    public static function all(): array
    {
        try {
            return Database::fetchAll(
                'SELECT p.*, c.code AS coupon_code, c.title AS coupon_title
                   FROM promo_items p LEFT JOIN coupons c ON c.id = p.coupon_id
                  ORDER BY p.is_active DESC, p.end_date DESC, p.sort, p.id DESC LIMIT 200'
            );
        } catch (Throwable $e) {
            return [];
        }
    }
}
