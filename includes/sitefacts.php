<?php
/**
 * =====================================================================
 *  SiteFacts — ONE answer to "what does the website say about us?"
 *  (9 Oct 2026, owner: "price haru name haru update hun sath update hune
 *  system bandinu paryo").
 *
 *  Before this, the company name, the CEO, the office list, the phones and
 *  every fare summary were typed again in ~11 places (the SPA markup,
 *  CONFIG, the router, the JSON-LD, the WhatsApp FAQ, the AI prompt, the
 *  offer caption, the route pages, the refund page …) and had drifted
 *  (Surat 73593 vs 73059, "one flat fare" while pickups paid 2,000–2,200).
 *
 *  Now everything is READ, per request, from the helpers the tickets and
 *  the checkout already trust:
 *
 *      brand / head office   Settings::company()
 *      CEO                   company_ceo (+ company_ceo_ne / company_operator_ne),
 *                            phone = Settings::nepalTeam() 'ceo'
 *      offices               CounterDesk::publicOffices()
 *      Nepal office / team   Settings::nepalOfficePlace(), nepalTeam()
 *      fares                 Fare::board() — the numbers perSeatFor() charges
 *
 *      channels / mailbox    company_youtube … company_tiktok, ceo_facebook,
 *                            company_email_alt (10 Oct 2026) - shown only
 *                            when the office has typed a valid value
 *
 *  all()     the full facts, memoised per request
 *  boot()    the public subset for SHG_BOOT.facts (no secrets: no payment
 *            ids, no staff data — nothing here is not already public)
 *  tokens()  {{f:path}} => HTML-escaped value, for index.php's template pass
 *  apply()   strtr() with tokens() + strip any unknown {{f:…}} token, so a
 *            typo renders empty and never ships literally
 *
 *  Change a fare, a phone, an office or the CEO in Admin and every surface
 *  follows on its next load — no deploy, no second copy.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/fare.php';

/* The 24×7 helpline the website has always published (owner's poster, Aug
   2026) - used only while no `support_phone` row exists (Admin -> Company
   details -> Website facts). */
const SITE_SUPPORT_PHONE_DISPLAY = '+91 91734 01507';
/* The WhatsApp number customers chat with (the order bot) - the same
   default includes/waorder.php uses for `wa_order_number`. */
const SITE_SUPPORT_CHAT_DIGITS = '918735881507';

final class SiteFacts
{
    /** The WhatsApp number customers chat with (the Meta number, `wa_order_number`), as digits. */
    public static function chatDigits(): string
    {
        $d = preg_replace('/\D/', '', Settings::getString('wa_order_number', SITE_SUPPORT_CHAT_DIGITS)) ?? '';
        return $d !== '' ? $d : SITE_SUPPORT_CHAT_DIGITS;
    }

    /** D9: the Gujarat ⇄ Rupaidiha distance the site states (setting `route_distance_km`). */
    public const ROUTE_KM_DEFAULT = 1375;

    /**
     * The one corridor distance every page, ticket and bot prints.
     *
     * 29 Oct 2026 audit: the site said 1,375 km (this setting, copied onto
     * every route) while the timetable of the route that actually runs
     * (Surat -> Rupaidiha) measures 1,688 km to its last stop, and the map
     * line 1,869 km. The timetable wins: the highest stop km of the first
     * active route, the same figure fares and stops are built on. The
     * setting is only the fallback when no active route has stop distances.
     */
    public static function routeKm(): int
    {
        static $km = null;
        if ($km !== null) {
            return $km;
        }
        try {
            $fromStops = (float) Database::scalar(
                'SELECT MAX(rs.km_from_origin)
                   FROM route_stops rs JOIN routes r ON r.id = rs.route_id
                  WHERE r.is_active = 1 AND rs.is_active = 1
                    AND r.id = (SELECT id FROM routes WHERE is_active = 1 ORDER BY sort_order, id LIMIT 1)',
                [], 0
            );
        } catch (Throwable $e) {
            $fromStops = 0.0;
        }
        /* 20 Nov 2026 (px3, owner: "exact km 13-something xa, app ma 16-hundred dekhaucha - Nana Chiloda
           bata Rupaidiha samma count gara"): the figure the site states is counted from the
           Ahmedabad hub (the stop whose name holds route_km_from_stop, default "Nana Chiloda") to the
           last stop, both from the same timetable - 1,688 - 316 = 1,372 km on 20 Nov. An empty setting,
           or no such stop, keeps the whole-route figure. route_distance_km stays the fallback. */
        $fromName = trim(Settings::getString('route_km_from_stop', 'Nana Chiloda'));
        if ($fromStops >= 100 && $fromName !== '') {
            try {
                $hubKm = Database::scalar(
                    'SELECT rs.km_from_origin FROM route_stops rs
                      WHERE rs.is_active = 1 AND rs.km_from_origin IS NOT NULL AND rs.stop_name LIKE :n
                        AND rs.route_id = (SELECT id FROM routes WHERE is_active = 1 ORDER BY sort_order, id LIMIT 1)
                      ORDER BY rs.sort_order LIMIT 1',
                    ['n' => '%' . $fromName . '%'], null
                );
                if ($hubKm !== null && (float) $hubKm > 0 && $fromStops - (float) $hubKm >= 100) {
                    $fromStops -= (float) $hubKm;
                }
            } catch (Throwable $e) {
                // keep the whole-route figure
            }
        }
        $km = $fromStops >= 100 ? (int) round($fromStops)
            : (int) round(Settings::getFloat('route_distance_km', (float) self::ROUTE_KM_DEFAULT));
        return $km = $km > 0 ? $km : self::ROUTE_KM_DEFAULT;
    }

    /**
     * Gujarat -> Rupaidiha journey in hours, rounded to the half hour, from
     * the active outbound route's timetable (dep_time -> arr_time + day_offset).
     * 30 only when no active route has a usable clock.
     */
    public static function journeyHours(): float
    {
        static $h = null;
        if ($h !== null) {
            return $h;
        }
        $h = 30.0;
        try {
            require_once INCLUDE_PATH . '/boarding.php';
            $rows = Database::fetchAll(
                "SELECT to_city, dep_time, arr_time, day_offset FROM routes
                  WHERE is_active = 1 ORDER BY (to_city LIKE '%Rupaidiha%') DESC, sort_order, id"
            );
            foreach ($rows as $r) {
                $min = Boarding::durationMin((string) $r['dep_time'], (string) $r['arr_time'], (int) $r['day_offset']);
                if ($min !== null) {
                    $h = round($min / 30) / 2;
                    break;
                }
            }
        } catch (Throwable $e) {
            // keep the default
        }
        return $h;
    }

    /** 35.5 -> "35½", 30.0 -> "30". */
    public static function hoursText(float $h): string
    {
        $whole = (int) floor($h);
        return $whole . (($h - $whole) >= 0.5 ? '½' : '');
    }

    /** @var array<string,mixed>|null */
    private static ?array $memo = null;

    /** Drop the per-request memo (tests, long-running scripts after an edit). */
    public static function flush(): void
    {
        self::$memo = null;
        if (class_exists('CounterDesk', false)) {
            CounterDesk::flush();
        }
        Boarding::flush();
    }

    /**
     * Everything the website states about the company, its people, its
     * offices and its prices.
     *
     * @return array<string,mixed>
     */
    public static function all(): array
    {
        return self::facts();
    }

    /** rw1 (28 Dec 2026): how often the bus runs, in words ({{f:run.ne}} …); css hides the old "one daily service" note. @return array<string,string> */
    private static function runWords(): array
    {
        require_once __DIR__ . '/rundays.php';
        return ['ne' => RunDays::say('ne'), 'hi' => RunDays::say('hi'), 'en' => RunDays::say('en'), 'css' => RunDays::daily() ? '' : '.daily-service-note{display:none}'];
    }

    private static function facts(): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }
        $g  = static fn(string $k, string $d = ''): string => trim(Settings::getString($k, '')) !== '' ? trim(Settings::getString($k, '')) : $d;
        $co = Settings::company();

        /* Brand */
        $short = trim((string) preg_replace('/\s+(Pvt\.?\s*Ltd\.?|Private\s+Limited|Ltd\.?)$/i', '', $co['name']));
        /* 16 Oct 2026 (owner, the logo): the legal form on its own line under
           the name, letter-spaced, as the logo and the PNG ticket set it. The
           company logo spells it out, so "Pvt Ltd" is spelled out here too. */
        $suffix = $short !== '' && $short !== $co['name'] ? 'PRIVATE LIMITED' : '';
        $brand = [
            'name'    => $co['name'],
            'legal'   => $co['legal'],
            'legalNe' => $co['legalNe'],
            'short'   => $short !== '' ? $short : $co['name'],
            'suffix'  => $suffix,
            'web'     => $co['web'],
            'email'   => $co['email'],
            'cin'     => $co['cin'],
            'gstin'   => $g('company_gstin'),
            'tmNo'    => $g('company_tm_no'),
            'tagline' => $g('company_tagline'),
        ];
        /* Channels + the domain mailbox (10 Oct 2026, owner: "Gmail YouTube /
           Facebook sanga connect xa, mention gardeu; shreehariglobal.in ko
           email ni dekhaideu"). Every value is a Settings row the office fills
           in (Admin -> Settings -> Company); an empty or malformed one is
           simply not shown - a bare handle or an http: link never ships. */
        $brand['email2']       = self::emailOrEmpty($g('company_email_alt'));
        $brand['contactEmail'] = $brand['email2'] !== '' ? $brand['email2'] : $brand['email'];
        $brand['social']       = [];
        foreach (array_keys(self::SOCIAL) as $net) {
            $brand['social'][$net] = self::httpsUrlOrEmpty($g('company_' . $net));
        }

        /* CEO - company_ceo is the single website source; his phone is the
           Nepal team's CEO line (np_ceo_phone, else the published Director line). */
        $team = [];
        try {
            $team = Settings::nepalTeam();
        } catch (Throwable $e) {
            $team = [];
        }
        $ceoRow = null;
        foreach ($team as $p) {
            if (($p['key'] ?? '') === 'ceo') {
                $ceoRow = $p;
                break;
            }
        }
        $ceoName = $g('company_ceo', (string) ($ceoRow['name'] ?? $co['operator']));
        $ceoTel  = (string) ($ceoRow['tel'] ?? '');
        $ceo = [
            'name'    => $ceoName,
            'nameNe'  => $g('company_ceo_ne', $co['operatorNe']),
            'title'   => $g('company_ceo_title', 'Founder & CEO · Director'),
            'titleNe' => $g('company_ceo_title_ne', 'संस्थापक तथा प्रमुख कार्यकारी अधिकृत · निर्देशक'),
            'phone'   => (string) ($ceoRow['phone'] ?? ''),
            'tel'     => $ceoTel,
            'wa'      => $ceoTel,
            'country' => (string) ($ceoRow['country'] ?? ''),
            'photo'   => is_file(dirname(__DIR__) . '/assets/img/ceo.jpg') ? '/assets/img/ceo.jpg' : '',
            // 10 Oct 2026: his own profile (ceo_facebook) - the home footer used to carry it typed in
            'facebook' => self::httpsUrlOrEmpty($g('ceo_facebook')),
        ];

        /* Offices (the head office is the first row of the list) */
        $offices = [];
        try {
            $offices = CounterDesk::publicOffices();
        } catch (Throwable $e) {
            $offices = [];
        }
        /* 25 Nov 2026 (wx1, owner: "sab ko name euta - S Hari Global Pvt Ltd, Nepal ko matra Shree"):
           every office card's title is the company; the town / branch goes on the line under it.
           '' when office_brand_title_on is OFF (the old town titles come back). */
        foreach ($offices as $i => $o) {
            $offices[$i]['brand'] = self::officeBrand((string) ($o['country'] ?? 'IN'));
        }
        $headRow = null;
        foreach ($offices as $o) {
            if ($o['kind'] === 'head') {
                $headRow = $o;
                break;
            }
        }
        $head = [
            'code'      => (string) ($headRow['code'] ?? ''),
            'city'      => (string) ($headRow['city'] ?? self::cityFromAddress($co['address'])),
            'cityNe'    => (string) ($headRow['nameNe'] ?? ''),
            'address'   => $co['address'],
            'addressNe' => $co['addressNe'],
            'phone'     => $co['phone'],
            'tel'       => CounterDesk::dialDigits($co['phone'], 'IN') !== '' ? CounterDesk::dialDigits($co['phone'], 'IN') : $co['whatsapp'],
            'wa'        => $co['whatsapp'],
            'mapUrl'    => (string) ($headRow['mapUrl'] ?? ''),
            'lat'       => $headRow['lat'] ?? null,
            'lng'       => $headRow['lng'] ?? null,
        ];

        /* Nepal side */
        $npOffice = null;
        foreach ($team as $p) {
            if (($p['key'] ?? '') === 'office') {
                $npOffice = $p;
                break;
            }
        }
        $npPhone = $g('nepal_phone', (string) ($npOffice['phone'] ?? ''));
        /* 2 Dec 2026 (av1 contacts): no Nepal line in Settings -> the
           Nepalgunj row the office keeps on Admin -> Locations (no number is
           typed into the code). The tel is the FIRST number that dials, so
           "+977 97.. / 98.." (owner-setup invites two) never ships "tel:+". */
        if ($npPhone === '' && is_file(INCLUDE_PATH . '/companylocations.php')) {
            try {
                require_once INCLUDE_PATH . '/companylocations.php';
                $npRow   = CompanyLocations::publicPlaceForTown('Nepalgunj', 'phone');
                $npPhone = trim((string) ($npRow['phone'] ?? ''));
            } catch (Throwable $e) {
                $npPhone = '';
            }
        }
        $nepal = [
            'company'   => $g('nepal_company'),
            'companyNe' => $g('nepal_company_ne'),
            'office'    => Settings::nepalOfficePlace(),
            'officeNe'  => $g('nepal_office_ne'),
            'phone'     => $npPhone,
            'tel'       => CounterDesk::firstDial($npPhone, 'NP'),
            'team'      => array_values(array_map(static fn(array $p): array => [
                'key' => (string) $p['key'], 'role' => (string) $p['role'], 'roleNe' => (string) $p['roleNe'],
                'name' => (string) $p['name'], 'phone' => (string) $p['phone'], 'tel' => (string) $p['tel'],
                'country' => (string) ($p['country'] ?? ''),
            ], $team)),
        ];

        /* Support: the 24×7 helpline + the WhatsApp customers chat with */
        $supPhone = $g('support_phone', SITE_SUPPORT_PHONE_DISPLAY);
        $chat     = preg_replace('/\D/', '', $g('wa_order_number', SITE_SUPPORT_CHAT_DIGITS)) ?? '';
        $support = [
            'phone'     => $supPhone,
            'tel'       => CounterDesk::dialDigits($supPhone, 'IN'),
            'whatsapp'  => $chat !== '' ? $chat : SITE_SUPPORT_CHAT_DIGITS,
            'booking'   => Settings::bookingWhatsApp(),
        ];

        /* Fares - the board the checkout bills from */
        $board = Fare::board();
        $strip = static fn(array $rows): array => array_values(array_map(static fn(array $r): array => [
            'name' => $r['name'], 'time' => $r['time'], 'fare' => (float) $r['fare'], 'own' => (bool) $r['own'],
        ], $rows));
        $fares = [
            'go'       => $strip($board['go']),
            'back'     => $strip($board['back']),
            'range'    => $board['range'],
            'defaults' => $board['defaults'],
            'private'  => $board['private'],
            'nepal'    => $board['nepal'],
        ];

        require_once __DIR__ . '/imgsmall.php';
        $facts = [
            'brand'     => $brand,
            'ceo'       => $ceo,
            'head'      => $head,
            'buses'     => self::busLines(),       // crew1 (30 Nov 2026): bus staff phones, top of the customer home
            /* p2 (15 Dec 2026): small copies of the photos - the originals are 350-600 KB each */
            'offices'   => ImgSmall::rows($offices, 'officePhoto', 640),
            'places'    => ImgSmall::rows(self::pickupPlaces(), 'photo', 160),   // 25 Nov 2026 (wx1-c1): home "main pickup points" map links
            'expanding' => true,
            'nepal'     => $nepal,
            'run'       => self::runWords(),
            'support'   => $support,
            'npr'       => round(Settings::getFloat('npr_per_inr', defined('NPR_PER_INR') ? (float) NPR_PER_INR : 1.6), 4),
            'fares'     => $fares,
            'agent'     => [
                'direct' => (float) Settings::getFloat('agent_flat_direct', 200.0),
                'joint'  => (float) Settings::getFloat('agent_flat_joint', 400.0),
            ],
            /* D8 + D9 (15 Oct 2026, SmartBook v5): the one cancellation policy
               and the one corridor distance. Every page, the ticket, the bot
               and the AI print these - never a typed copy. */
            'policy'    => [
                'slabs' => Fare::refundSlabs(),
                'days'  => Fare::refundDays(),
                'line'  => [
                    'en' => Fare::refundPolicyLine('en'),
                    'hi' => Fare::refundPolicyLine('hi'),
                    'ne' => Fare::refundPolicyLine('ne'),
                    'gu' => Fare::refundPolicyLine('gu'),
                ],
                // 15 Oct 2026 (owner): rescheduling = the Terms' 96-hour rule everywhere
                'reschedule' => [
                    'en' => Fare::rescheduleLine('en'),
                    'hi' => Fare::rescheduleLine('hi'),
                    'ne' => Fare::rescheduleLine('ne'),
                    'gu' => Fare::rescheduleLine('gu'),
                ],
            ],
            'route'     => [
                'km'        => self::routeKm(),
                'kmText'    => number_format(self::routeKm()),
                // 15 Oct 2026 (owner: "yatra samay"): the journey time is the
                // timetable's (Admin -> Routes dep -> arr), never a typed "30 hours".
                'hours'     => self::journeyHours(),
                'hoursText' => self::hoursText(self::journeyHours()),
            ],
        ];
        $facts = ['v' => substr(md5((string) json_encode($facts)), 0, 10)] + $facts;

        return self::$memo = $facts;
    }

    /**
     * The public subset for the page boot (SHG_BOOT.facts). Everything in
     * all() is already public information; this only trims what the page
     * never reads (route ids, internal labels) to keep the payload small.
     *
     * @return array<string,mixed>
     */
    public static function boot(): array
    {
        $f = self::all();
        $f['offices'] = array_values(array_map(static function (array $o): array {
            unset($o['label']);
            return $o;
        }, $f['offices']));
        unset($f['nepal']['team']);     // the page already has it as SHG_BOOT.npTeam
        return $f;
    }

    /**
     * The company name an office card carries as its title (25 Nov 2026, wx1):
     * India offices "S Hari Global Pvt Ltd" (office_brand_in, else the
     * company_name setting), Nepal offices "Shree Hari Global Pvt Ltd"
     * (office_brand_np; never the "- NPJ Branch" suffix nepal_company has).
     * '' when office_brand_title_on is OFF = the old town titles.
     */
    public static function officeBrand(string $country): string
    {
        try {
            if (!Settings::getBool('office_brand_title_on', true)) {
                return '';
            }
            if (strtoupper(trim($country)) === 'NP') {
                $v = trim(Settings::getString('office_brand_np', ''));
                return $v !== '' ? $v : 'Shree Hari Global Pvt Ltd';
            }
            $v = trim(Settings::getString('office_brand_in', ''));
            if ($v === '') {
                $v = trim(Settings::getString('company_name', ''));
            }
            return $v !== '' ? $v : 'S Hari Global Pvt Ltd';
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * The main pickup points with a REAL saved map pin (25 Nov 2026, wx1-c1,
     * owner: "homepage ma main pickup point ko Google Maps link"). First the
     * company places the office filled and switched on (Admin -> Locations,
     * only those with a map link), then the active boarding stops of the
     * runs to Nepal that carry a latitude/longitude (Admin -> Routes). One row
     * per town; nothing typed here, nothing guessed: a stop with no pin is
     * simply not listed. Switch home_pickup_maps_on OFF = an empty list.
     *
     * crew1 (30 Nov 2026): each row also carries photo ('/uploads/…' or '') and
     * photoKind ('photo' | 'satellite' | '') - the page labels a satellite view.
     *
     * @return list<array{name:string,nameNe:string,kind:string,town:string,map:string,phone:string,tel:string,wa:string,photo:string,photoKind:string}>
     */
    public static function pickupPlaces(): array
    {
        try {
            if (!Settings::getBool('home_pickup_maps_on', true)) {
                return [];
            }
            $key  = static fn(string $s): string => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($s));
            // a town is its first word: "Mehsana Head Office - Silver Complex" and "Mehsana - SHG Head Office" are one place
            $first = static fn(string $s): string => (string) ((preg_split('/[\s,\x{2014}\x{2013}-]+/u', trim($s)) ?: [''])[0]);
            $out  = [];
            $seen = [];
            $placeWords = [];
            // crew1 (30 Nov): a small picture per pickup row - same switches as the office photos
            $photos = Settings::getBool('home_office_photo_on', true) && Settings::getBool('home_office_photo_fallback_on', true);
            // app1 (1 Dec, A4): the saved pin of each row (lat / lng) for the "Directions" button - switch place_directions_on
            $pins = Settings::getBool('place_directions_on', false);
            $dup  = static function (string $label, string $town) use (&$seen, $key): bool {
                $t = $key($town);
                $l = $key($label);
                foreach ($seen as $s) {
                    if (($t !== '' && $t === $s) || (mb_strlen($s) >= 4 && str_contains($l, $s))) {
                        return true;
                    }
                }
                return false;
            };
            if (is_file(INCLUDE_PATH . '/companylocations.php')) {
                require_once INCLUDE_PATH . '/companylocations.php';
                foreach (CompanyLocations::forPublic() as $p) {
                    $map = (string) $p['map'];
                    if ($map === '' || !str_starts_with(strtolower($map), 'https://')) {
                        continue;
                    }
                    $town = trim((string) $p['town']);
                    if ($dup((string) $p['name'], $town)) {
                        continue;
                    }
                    $country = (bool) preg_match('/nepal|banke|\+977/i', $p['town'] . ' ' . $p['address'] . ' ' . $p['phone']) ? 'NP' : 'IN';
                    $tel = CounterDesk::firstDial((string) $p['phone'], $country);
                    $wa  = CounterDesk::firstDial((string) $p['whatsapp'], $country);
                    // crew1 (30 Nov): the place's own photo, else its saved satellite view (labelled on the page)
                    [$pic, $picKind] = $photos ? CounterDesk::placePicture($p) : ['', ''];
                    $out[] = ['name' => (string) $p['name'], 'nameNe' => (string) $p['nameNe'], 'kind' => (string) $p['kind'],
                              'town' => $town, 'map' => $map, 'phone' => (string) $p['phone'], 'tel' => $tel, 'wa' => $wa,
                              'photo' => $pic !== '' ? '/' . $pic : '', 'photoKind' => $pic !== '' ? $picKind : ''];
                    if ($pins && ($pin = self::pinFromUrl($map)) !== null) {
                        $out[count($out) - 1] += $pin;
                    }
                    $seen[] = $key($first($town !== '' ? $town : (string) $p['name']));
                    /* only the spot words - after the first dash, before any comma: "Surat — Kamrej Char Rasta"
                       covers a "Kamrej" stop, but the city of "S Hari Parking — Nana Chiloda, Ahmedabad" (or
                       its town) never hides a different stop such as "Ahmedabad — Paldi Bus Stand" */
                    $parts = preg_split('/\s*[\x{2014}\x{2013}]\s*|\s+-\s+/u', (string) $p['name'], 2) ?: [];
                    $spot  = count($parts) === 2 ? explode(',', $parts[1])[0] : '';
                    foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($spot)) ?: [] as $wd) {
                        if (mb_strlen($wd) >= 4) {
                            $placeWords[$wd] = true;
                        }
                    }
                }
            }
            /* 25 Nov 2026 (wx1): a route stop whose town (or whole name) is a spot word of a
               company place (the part after its dash) is the same pickup - keep the company place. Switch home_pickup_dedupe_on. */
            $dedupe = Settings::getBool('home_pickup_dedupe_on', true);
            require_once INCLUDE_PATH . '/boarding.php';
            $routes = Database::fetchAll('SELECT id, from_city, to_city FROM routes WHERE is_active = 1 ORDER BY sort_order, id');
            foreach ($routes as $r) {
                if (Boarding::routeDirection($r) !== 'toNepal') {
                    continue;
                }
                $stops = Database::fetchAll(
                    "SELECT id, stop_name, latitude, longitude FROM route_stops
                      WHERE route_id = :r AND stop_type = 'boarding' AND latitude IS NOT NULL AND longitude IS NOT NULL"
                    . Boarding::activeSql() . ' ORDER BY sort_order, id',
                    ['r' => (int) $r['id']]
                );
                foreach ($stops as $s) {
                    $lat = (float) $s['latitude'];
                    $lng = (float) $s['longitude'];
                    if ($lat === 0.0 || $lng === 0.0 || abs($lat) > 90 || abs($lng) > 180) {
                        continue;
                    }
                    $name = trim((string) $s['stop_name']);
                    $town = $first(CounterDesk::townOf($name));
                    if ($name === '' || $dup($name, $town)) {
                        continue;
                    }
                    if ($dedupe && (isset($placeWords[$key($town)]) || isset($placeWords[$key($name)]))) {
                        continue;
                    }
                    /* crew1 (30 Nov): the stop's own saved satellite view (locmap_stop_<id>, Admin -> Locations
                       "Make all satellite maps"), else the picture of our office in that town */
                    $pic = '';
                    $picKind = '';
                    if ($photos) {
                        $sat = CounterDesk::savedSatellite('locmap_stop_' . (int) $s['id']);
                        if ($sat !== '') {
                            [$pic, $picKind] = ['/' . $sat, 'satellite'];
                        } else {
                            [$pic, $picKind] = CounterDesk::officePictureForTown($town);
                        }
                    }
                    $out[] = ['name' => $name, 'nameNe' => '', 'kind' => 'pickup', 'town' => $town,
                              'map' => 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode(sprintf('%.6f,%.6f', $lat, $lng)),
                              'phone' => '', 'tel' => '', 'wa' => '', 'photo' => $pic, 'photoKind' => $pic !== '' ? $picKind : ''];
                    if ($pins) {
                        $out[count($out) - 1] += ['lat' => round($lat, 6), 'lng' => round($lng, 6)];
                    }
                    $seen[] = $key($town);
                }
            }
            return array_slice($out, 0, 16);
        } catch (Throwable $e) {
            return [];   // never break the boot on the places
        }
    }

    /**
     * crew1 (owner 30 Nov 2026: "4 ota bus ko staff ko phone number customer app ko
     * sabai bhanda mathi"): the buses the office ticked "Show on website" in
     * Admin -> Buses with a bus phone typed, sorted by public_sort then id.
     * number = the registration only when it looks real (never "XXXX-02" /
     * "BUS-04"). tel / wa = country code + digits (CounterDesk::firstDial; a
     * Nepal SIM is typed with +977). [] when home_bus_lines_on is OFF, before
     * the migration, or on any error - never breaks the boot.
     *
     * @return list<array{name:string,number:string,phone:string,tel:string,wa:string}>
     */
    public static function busLines(): array
    {
        try {
            if (!Settings::getBool('home_bus_lines_on', true)
                || !CounterDesk::hasColumn('buses', 'show_public') || !CounterDesk::hasColumn('buses', 'public_phone')) {
                return [];
            }
            $waCol = CounterDesk::hasColumn('buses', 'public_wa') ? 'public_wa' : "''";
            $sort  = CounterDesk::hasColumn('buses', 'public_sort') ? 'public_sort, ' : '';
            $codeCol = CounterDesk::hasColumn('buses', 'public_code') ? 'public_code' : "''";
            $rows  = Database::fetchAll(
                "SELECT id, bus_name, bus_number, public_phone, {$waCol} AS public_wa, {$codeCol} AS public_code FROM buses
                  WHERE is_active = 1 AND show_public = 1 AND public_phone IS NOT NULL AND public_phone <> ''
                  ORDER BY {$sort}id LIMIT 8"
            );
            $out = [];
            foreach ($rows as $r) {
                $phone = trim((string) $r['public_phone']);
                $tel   = CounterDesk::firstDial($phone, 'IN');
                if ($tel === '') {
                    continue;   // a typo never shows as a dead Call button
                }
                $wa = CounterDesk::firstDial(trim((string) ($r['public_wa'] ?? '')), 'IN');
                $out[] = [
                    /* crew1 (owner's table): 'JAE-01' - capitals, digits and '-' only */
                    'code'   => substr((string) preg_replace('/[^A-Z0-9-]/', '', strtoupper((string) ($r['public_code'] ?? ''))), 0, 12),
                    'name'   => trim((string) $r['bus_name']),
                    'number' => self::realBusNumber((string) $r['bus_number']),
                    'phone'  => $phone,
                    'tel'    => $tel,
                    'wa'     => $wa !== '' ? $wa : $tel,
                ];
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * crew1: a bus number as customers may see it - only a real-looking
     * registration (GJ-02-T-4127, Lu 1 Kha 1234, लु १ ख १२३४); a placeholder
     * such as "XXXX-02", "BUS-04" or "TEST-1" gives ''.
     */
    public static function realBusNumber(string $n): string
    {
        $n = trim($n);
        if ($n === '' || preg_match('/x{2,}/i', $n) === 1 || preg_match('/^(?:bus|coach|test|tmp|temp|new|demo|dummy)\b/i', $n) === 1) {
            return '';
        }
        $letters = (int) preg_match_all('/\p{L}/u', $n);
        $digits  = (int) preg_match_all('/\p{Nd}/u', $n);
        return $letters >= 2 && $digits >= 4 ? $n : '';
    }

    /* ------------------------------------------------------------------
     * app1 (1 Dec 2026, A4): "बाटो देखाउ · Directions" on the home office /
     * pickup cards (switch place_directions_on) and "तपाईंको बस · Your bus"
     * on the customer's ticket (switch ticket_bus_line_on). Both default
     * OFF = every screen exactly as before.
     * ------------------------------------------------------------------ */

    /**
     * A saved map pin out of a Google Maps link: ?q= / ?query= / ?ll= /
     * ?destination= "lat,lng", "@lat,lng" or "!3dlat!4dlng". null when the
     * link only names a place (a text search is not a pin).
     *
     * @return array{lat:float,lng:float}|null
     */
    public static function pinFromUrl(string $url): ?array
    {
        $u = rawurldecode(trim($url));
        if ($u === '' || !str_starts_with(strtolower($u), 'https://')) {
            return null;
        }
        $num = '(-?\d{1,3}(?:\.\d+)?)';
        if (preg_match('/(?:[?&](?:q|query|ll|destination|daddr)=|@)' . $num . ',\s*' . $num . '(?![\d.])/', $u, $m) !== 1
            && preg_match('/!3d' . $num . '!4d' . $num . '/', $u, $m) !== 1) {
            return null;
        }
        $lat = (float) $m[1];
        $lng = (float) $m[2];
        if ($lat === 0.0 || $lng === 0.0 || abs($lat) > 90 || abs($lng) > 180) {
            return null;
        }
        return ['lat' => round($lat, 6), 'lng' => round($lng, 6)];
    }

    /** Google Maps driving directions to a pin; Google takes the origin from the phone's own location. */
    public static function directionsUrl(float $lat, float $lng): string
    {
        return 'https://www.google.com/maps/dir/?api=1&destination=' . sprintf('%.6f,%.6f', $lat, $lng) . '&travelmode=driving';
    }

    /** The "Your bus" ticket line is on (ticket_bus_line_on, default OFF). */
    public static function ticketBusLineOn(): bool
    {
        try {
            return Settings::getBool('ticket_bus_line_on', false);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * The coach a departure runs with - the bus the trip names, else the
     * route's own (the same COALESCE the ticket's coach name uses) - when the
     * office ticked it "Show on website" with a valid bus phone (Admin ->
     * Buses). null when the switch is OFF, no bus, a hidden / inactive bus,
     * no or a broken phone, before the crew1 migration, or on any error.
     *
     * @return array{code:string,name:string,number:string,phone:string,tel:string,wa:string}|null
     */
    public static function publicBusForSchedule(int $scheduleId): ?array
    {
        if ($scheduleId <= 0 || !self::ticketBusLineOn()) {
            return null;
        }
        try {
            if (!CounterDesk::hasColumn('buses', 'show_public') || !CounterDesk::hasColumn('buses', 'public_phone')) {
                return null;
            }
            $waCol   = CounterDesk::hasColumn('buses', 'public_wa') ? 'bu.public_wa' : "''";
            $codeCol = CounterDesk::hasColumn('buses', 'public_code') ? 'bu.public_code' : "''";
            $r = Database::fetch(
                "SELECT bu.bus_name, bu.bus_number, bu.public_phone, {$waCol} AS public_wa, {$codeCol} AS public_code
                   FROM schedules s
                   JOIN routes r ON r.id = s.route_id
                   JOIN buses bu ON bu.id = COALESCE(s.bus_id, r.bus_id)
                  WHERE s.id = :s AND bu.is_active = 1 AND bu.show_public = 1
                    AND bu.public_phone IS NOT NULL AND bu.public_phone <> ''",
                ['s' => $scheduleId]
            );
            if ($r === null) {
                return null;
            }
            $phone = trim((string) $r['public_phone']);
            $tel   = CounterDesk::firstDial($phone, 'IN');
            if ($tel === '' || preg_match('/^[1-9]\d{9,14}$/', $tel) !== 1) {
                return null;   // a typo never shows as a dead Call button
            }
            $wa = CounterDesk::firstDial(trim((string) ($r['public_wa'] ?? '')), 'IN');
            return [
                'code'   => substr((string) preg_replace('/[^A-Z0-9-]/', '', strtoupper((string) ($r['public_code'] ?? ''))), 0, 12),
                'name'   => trim((string) $r['bus_name']),
                'number' => self::realBusNumber((string) $r['bus_number']),
                'phone'  => $phone,
                'tel'    => $tel,
                'wa'     => preg_match('/^[1-9]\d{9,14}$/', $wa) === 1 ? $wa : $tel,
            ];
        } catch (Throwable $e) {
            return null;
        }
    }

    /** The bus line of a booking's OUTBOUND leg (publicBusForSchedule), null when none. */
    public static function publicBusForBooking(int $bookingId): ?array
    {
        if ($bookingId <= 0 || !self::ticketBusLineOn()) {
            return null;
        }
        try {
            $sid = (int) Database::scalar(
                "SELECT schedule_id FROM booking_legs WHERE booking_id = :b ORDER BY (leg_type = 'outbound') DESC, id ASC LIMIT 1",
                ['b' => $bookingId],
                0
            );
            return self::publicBusForSchedule($sid);
        } catch (Throwable $e) {
            return null;
        }
    }

    /** "JAE-01 Jayambe Express" - the code (when set) then the bus name. */
    public static function busLineLabel(array $bus): string
    {
        return trim(trim((string) ($bus['code'] ?? '')) . ' ' . trim((string) ($bus['name'] ?? '')));
    }

    /** "₹2,200" — money as the site prints it. */
    public static function money(float|int $amount): string
    {
        return inr((float) $amount);
    }

    /** "₹2,000–₹2,200" (or "₹2,000" when every row costs the same) for 'go' | 'back'. */
    public static function rangeText(string $side): string
    {
        $r = self::all()['fares']['range'][$side === 'back' ? 'back' : 'go'];
        return (float) $r['min'] === (float) $r['max']
            ? self::money($r['min'])
            : self::money($r['min']) . '–' . self::money($r['max']);
    }

    /**
     * {{f:path}} => HTML-escaped value. Every scalar of all() has a token by
     * its dotted path ({{f:brand.name}}, {{f:ceo.tel}} …); money paths render
     * "₹2,200"; {{f:npr}} renders "1.60"; plus a few composites:
     * {{f:fares.go.min}} / .max, {{f:fares.back.min}} / .max,
     * {{f:fares.go.range}}, {{f:fares.back.range}}, {{f:offices.count}},
     * {{f:html:offices}} (the home office list <li> rows, already escaped),
     * {{f:html:social}} / {{f:html:socialSymbols}} / {{f:html:ceoSocial}} /
     * {{f:html:emails}} (10 Oct 2026: channel icons, the CEO's profile and
     * the mailto links - '' when the office has set nothing).
     *
     * @return array<string,string>
     */
    public static function tokens(): array
    {
        $f   = self::all();
        $esc = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $out = [];
        $walk = static function (array $node, string $prefix) use (&$walk, &$out, $esc): void {
            foreach ($node as $k => $v) {
                if (is_int($k)) {
                    return;     // lists (offices, fare rows) have no scalar tokens
                }
                $path = $prefix === '' ? (string) $k : $prefix . '.' . $k;
                if (is_array($v)) {
                    $walk($v, $path);
                } elseif (is_scalar($v)) {
                    $out['{{f:' . $path . '}}'] = $esc(is_bool($v) ? ($v ? '1' : '') : $v);
                }
            }
        };
        $walk($f, '');

        $money = [
            'fares.go.min'           => $f['fares']['range']['go']['min'],
            'fares.go.max'           => $f['fares']['range']['go']['max'],
            'fares.back.min'         => $f['fares']['range']['back']['min'],
            'fares.back.max'         => $f['fares']['range']['back']['max'],
            'fares.range.go.min'     => $f['fares']['range']['go']['min'],
            'fares.range.go.max'     => $f['fares']['range']['go']['max'],
            'fares.range.back.min'   => $f['fares']['range']['back']['min'],
            'fares.range.back.max'   => $f['fares']['range']['back']['max'],
            'fares.private.single'   => $f['fares']['private']['single'],
            'fares.private.double'   => $f['fares']['private']['double'],
            'fares.defaults.toNepal' => $f['fares']['defaults']['toNepal'],
            'fares.defaults.toIndia' => $f['fares']['defaults']['toIndia'],
            'agent.direct'           => $f['agent']['direct'],
            'agent.joint'            => $f['agent']['joint'],
        ];
        foreach ($money as $path => $amount) {
            $out['{{f:' . $path . '}}'] = $esc(self::money((float) $amount));
        }
        $out['{{f:fares.go.range}}']   = $esc(self::rangeText('go'));
        $out['{{f:fares.back.range}}'] = $esc(self::rangeText('back'));
        $out['{{f:npr}}']              = $esc(number_format((float) $f['npr'], 2, '.', ''));
        $out['{{f:offices.count}}']    = (string) count($f['offices']);
        $out['{{f:html:offices}}']     = self::officeListHtml();
        $out['{{f:html:fares}}']       = self::faresHtml();
        /* 10 Oct 2026 (trust): the channel row, its sprite symbols, the CEO's
           profile link and the mailto list - each '' when nothing is set. */
        $out['{{f:html:social}}']        = self::socialHtml();
        $out['{{f:html:socialSymbols}}'] = self::socialSymbols();
        $out['{{f:html:ceoSocial}}']     = self::ceoSocialHtml();
        $out['{{f:html:emails}}']        = self::emailsHtml();

        return $out;
    }

    /* ------------------------------------------------------------------
     *  Channels + mailboxes (10 Oct 2026, the TRUST package)
     * ------------------------------------------------------------------ */

    /**
     * The four networks the office may link, in the order the row shows
     * them: the accessible name and a 24x24 stroke glyph drawn in the same
     * line style as the page sprite (fill none, stroke currentColor).
     *
     * @var array<string, array{0:string,1:string}>
     */
    public const SOCIAL = [
        'youtube'   => ['YouTube',   '<rect x="2.5" y="5" width="19" height="14" rx="4"/><path d="m10 9 5 3-5 3z"/>'],
        'facebook'  => ['Facebook',  '<path d="M13.5 21v-7h2.4l.4-3h-2.8V9.2c0-.9.3-1.5 1.5-1.5h1.5V5.1c-.3 0-1.2-.1-2.2-.1-2.2 0-3.7 1.3-3.7 3.8V11H8.2v3h2.4v7"/>'],
        'instagram' => ['Instagram', '<rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><path d="M17.5 6.5h.01"/>'],
        'tiktok'    => ['TikTok',    '<path d="M14 4v9.5a3.5 3.5 0 1 1-3.5-3.5"/><path d="M14 4c.3 2.7 2 4.3 4.5 4.5"/>'],
    ];

    /**
     * A full https:// link with a real host, else '' - a bare handle or
     * anything with spaces / quotes is not shown.
     *
     * 14 Oct 2026 (review): the office types links the way the WhatsApp bot
     * accepts them ("facebook.com/shreehariglobal", "www.youtube.com/@shg",
     * "http://…"). Such a value used to vanish silently; now a bare
     * host/path gets https:// in front and http:// becomes https:// (every
     * network listed serves https), then the same checks apply.
     */
    public static function httpsUrlOrEmpty(string $raw): string
    {
        $u = trim($raw);
        if ($u === '' || strlen($u) > 300 || preg_match('/[\s<>"\'\\\\]/', $u) === 1) {
            return '';
        }
        if (preg_match('#^http://#i', $u) === 1) {
            $u = 'https://' . substr($u, 7);
        } elseif (preg_match('#^[a-z0-9][a-z0-9.-]*\.[a-z]{2,}(?:[/?\#]|$)#i', $u) === 1) {
            $u = 'https://' . $u;   // a bare host (no scheme, no colon) - "javascript:" or "@handle" never match
        }
        if (!preg_match('#^https://#i', $u) || filter_var($u, FILTER_VALIDATE_URL) === false) {
            return '';
        }
        $host = strtolower((string) parse_url($u, PHP_URL_HOST));
        return (preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $host) === 1 && !str_contains($host, '..')) ? $u : '';
    }

    /** A well-formed mailbox, else ''. */
    public static function emailOrEmpty(string $raw): string
    {
        $e = trim($raw);
        return ($e !== '' && strlen($e) <= 190 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false) ? $e : '';
    }

    /**
     * The channel row: one 44 px link per network the office has set, the
     * network as its accessible name, opened in a new tab. '' when nothing
     * is set, so a footer shows no dead icons.
     *
     * $inline = true draws the glyph inside the link (a page without the
     * sprite: the content pages, help); false uses <use href="#i-…"> from the
     * page sprite ({{f:html:socialSymbols}} in app.template.html).
     *
     * @param array<string,string>|null $urls network => url (default: the live facts)
     */
    public static function socialHtml(bool $inline = false, ?array $urls = null): string
    {
        $urls = $urls ?? (array) (self::all()['brand']['social'] ?? []);
        $esc  = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $out  = '';
        foreach (self::SOCIAL as $net => [$label, $glyph]) {
            $url = self::httpsUrlOrEmpty((string) ($urls[$net] ?? ''));
            if ($url === '') {
                continue;
            }
            $svg = $inline
                ? '<svg class="ic" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . $glyph . '</svg>'
                : '<svg class="ic" aria-hidden="true" focusable="false"><use href="#i-' . $net . '"/></svg>';
            $out .= '<a class="soc soc-' . $net . '" href="' . $esc($url) . '" target="_blank" rel="noopener noreferrer me"'
                  . ' aria-label="' . $esc($label) . '" title="' . $esc($label) . '">' . $svg . '</a>';
        }
        return $out;
    }

    /** The four <symbol id="i-youtube"> … definitions for a page sprite. */
    public static function socialSymbols(): string
    {
        $out = '';
        foreach (self::SOCIAL as $net => [, $glyph]) {
            $out .= '<symbol id="i-' . $net . '" viewBox="0 0 24 24">' . $glyph . '</symbol>';
        }
        return $out;
    }

    /** The Director's own Facebook profile as a sprite icon link (home footer); '' when ceo_facebook is blank. */
    public static function ceoSocialHtml(): string
    {
        $f   = self::all();
        $url = (string) ($f['ceo']['facebook'] ?? '');
        if ($url === '') {
            return '';
        }
        $esc   = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $label = 'Facebook — ' . (string) $f['ceo']['name'];
        return '<a class="soc soc-facebook soc-ceo" href="' . $esc($url) . '" target="_blank" rel="noopener noreferrer"'
             . ' aria-label="' . $esc($label) . '" title="' . $esc($label) . '">'
             . '<svg class="ic" aria-hidden="true" focusable="false"><use href="#i-facebook"/></svg></a>';
    }

    /**
     * The mailboxes as mailto links: the domain address first when set, then
     * the Gmail - never the same one twice. The first carries data-fact-mail /
     * data-fact so 02-config.js hydrateFacts() refreshes it like a phone.
     */
    public static function emailsHtml(): string
    {
        $b    = self::all()['brand'];
        $esc  = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $list = array_values(array_unique(array_filter([(string) $b['email2'], (string) $b['email']], 'strlen')));
        $out  = [];
        foreach ($list as $i => $em) {
            $out[] = '<a href="mailto:' . $esc($em) . '"' . ($i === 0 ? ' data-fact-mail="brand.contactEmail" data-fact="brand.contactEmail"' : '') . '>' . $esc($em) . '</a>';
        }
        return implode(' · ', $out);
    }

    /**
     * Fill every {{f:…}} token in $html; an unknown token renders empty so a
     * typo can never ship "{{f:ceo.nmae}}" to a customer.
     */
    public static function apply(string $html): string
    {
        if (!str_contains($html, '{{f:')) {
            return $html;
        }
        $html = strtr($html, self::tokens());
        /* 2 Dec 2026 (av1): a phone fact with no number left 'href="tel:+"' (a
           dead Call link) - the link loses its href instead; 02-config.js
           hydrateFacts() puts it back once a number is set. */
        $html = (string) (preg_replace('/\{\{f:[A-Za-z0-9_.:\-]{1,80}\}\}/', '', $html) ?? $html);
        return str_replace([' href="tel:+"', ' href="tel:"'], '', $html);
    }

    /**
     * tkt (22 Dec 2026): today's fares at first paint, so the price and the pickup times are on the page
     * before any script (or without one). Same classes and Nepali words as 24-homeinfo.js renderFares(),
     * which redraws the card with its buttons after boot. '' = no fare known; the page keeps its skeleton.
     */
    public static function faresHtml(): string
    {
        $esc = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $f   = (array) (self::all()['fares'] ?? []);
        $out = '';
        foreach (['go' => ['नेपाल जाने', 'Gujarat → Rupaidiha'], 'back' => ['गुजरात फर्कने', 'Rupaidiha → Gujarat']] as $side => [$label, $route]) {
            $min = (float) ($f['range'][$side]['min'] ?? 0);
            $max = (float) ($f['range'][$side]['max'] ?? 0);
            if ($min <= 0) {
                continue;
            }
            $rows = array_values((array) ($f[$side] ?? []));
            usort($rows, static fn(array $a, array $b): int => strcmp((string) ($a['time'] ?? ''), (string) ($b['time'] ?? '')));
            $list = '';
            foreach ($rows as $r) {
                $t = strtotime((string) ($r['time'] ?? ''));
                $list .= '<li>' . $esc($r['name']) . (!empty($r['time']) && $t !== false ? ' · ' . date('g:i A', $t) : '')
                    . ((float) $r['fare'] > 0 ? ' · ' . self::money((float) $r['fare']) : '') . '</li>';
            }
            $out .= '<div class="hx-dir hx-dir-' . $side . '"><div class="hx-dir-top"><span class="hx-dir-lbl">' . $label . '</span></div>'
                . '<p class="hx-dir-route">' . $route . '</p><p class="hx-price"><span class="hx-price-v">' . self::money($min)
                . ($max > $min ? '<span class="hx-dash">–</span>' . self::money($max) : '') . '</span><span class="hx-price-u">प्रति व्यक्ति</span></p>'
                . ($list !== '' ? '<noscript><ul>' . $list . '</ul></noscript>' : '') . '</div>';
        }
        return $out !== '' ? $out : '<div class="hx-skel hx-skel-dir" aria-hidden="true"></div><div class="hx-skel hx-skel-dir" aria-hidden="true"></div>';
    }

    /**
     * The home office list as <li> rows — the same markup 05-router.js
     * renderOffices() draws, so the first paint and the live render agree
     * (#saOffices). Nepali labels at first paint (the site's default
     * language); the router re-localises on language change.
     */
    public static function officeListHtml(): string
    {
        /* Word for word the Nepali set of 05-router.js OFFICE_WORDS, so the
           live render after boot swaps nothing on a Nepali screen. */
        $esc  = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $rows = '';
        foreach (self::all()['offices'] as $o) {
            $np   = $o['country'] === 'NP';
            $head = $o['kind'] === 'head';
            $soon = $o['status'] !== 'open';
            $name = $o['nameNe'] !== '' ? $o['nameNe'] : $o['name'];
            $place = trim(explode(',', (string) $o['address'])[0]);
            $sub  = $soon ? 'छिट्टै खुल्दै'
                  : ($head ? 'प्रधान कार्यालय'
                  : ($o['kind'] === 'partner' || $np ? 'नेपाल कार्यालय' . ($place !== '' ? ' · ' . $place : '')
                  : ($o['kind'] === 'border' ? 'सीमा कार्यालय' : 'शाखा कार्यालय')));
            $cls  = 'th-o ' . ($np ? 'th-np' : 'th-in') . ($head ? ' th-head' : '') . ($soon ? ' th-soon' : '');
            $badge = $np ? '<span class="flg" data-flag="NP"></span>' : '<span aria-hidden="true">📍</span>';   // tkt: the town's first letter read as a stray "M मेहसाणा"
            $inner = '<span class="th-badge">' . $badge . '</span>'
                   . '<span class="th-l">' . $esc($name) . '</span>'
                   . '<span class="th-sub">' . ($head ? '<b class="th-tagk">HEAD</b>' : '') . $esc($sub) . '</span>'
                   . ($o['phone'] !== '' ? '<span class="th-n">' . $esc($o['phone']) . '</span><span class="th-call" aria-hidden="true">📞</span>' : '');
            $rows .= '<li class="' . $cls . '" data-office="' . $esc($o['code']) . '">'
                   . ($o['tel'] !== ''
                        ? '<a href="tel:+' . $esc($o['tel']) . '" aria-label="' . $esc('फोन गर्नुहोस् ' . $name . ' ' . $o['phone']) . '">' . $inner . '</a>'
                        : '<span class="th-a">' . $inner . '</span>')
                   . '</li>';
        }
        if (self::all()['expanding']) {
            $rows .= '<li class="th-o th-more"><a href="/ne/offices"><span class="th-badge">+</span>'
                   . '<span class="th-l">नयाँ कार्यालय छिट्टै</span><span class="th-sub">नेटवर्क विस्तार हुँदैछ · Network expanding</span>'
                   . '<span class="th-call" aria-hidden="true">→</span></a></li>';
        }
        return $rows;
    }

    /** "…, Mehsana – 384002, Gujarat, India" → "Mehsana". */
    private static function cityFromAddress(string $address): string
    {
        foreach (array_map('trim', explode(',', $address)) as $part) {
            if (preg_match('/^(.*?)\s*[\x{2013}\x{2014}-]?\s*\d{6}\b/u', $part, $m) === 1 && trim($m[1]) !== '') {
                return trim($m[1]);    // the part that carries the PIN code names the town
            }
        }
        return '';
    }
}
