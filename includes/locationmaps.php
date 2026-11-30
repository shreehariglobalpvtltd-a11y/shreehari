<?php
/**
 * =====================================================================
 *  LocationMaps — the road from the Nepalgunj office to our Rupaidiha
 *  parking as a Nepali + English step-by-step guide (21-22 Nov 2026;
 *  pictures removed 30 Nov 2026, Map Wave 0).
 *
 *  Owner 21 Nov: "Nepalgunj office bata direct hamro parking samma map
 *  herna milos - offline ma; NPJ bata Rupaidiha samma pani."
 *  Owner 22 Nov: "... Nepali ma guide gardinus."
 *
 *  30 Nov 2026 (MAP-100 #93, licences): the stitched satellite pictures
 *  (close / area / road / approach JPGs under uploads/locations/) were
 *  made from a third-party imagery service whose terms do not allow
 *  saving and re-serving its tiles. They are no longer made, and no page
 *  links them: pic() answers '' while the setting locmap_pictures_on is
 *  off (the default; 1 = ROLLBACK, shows pictures made before 30 Nov while
 *  their files still exist). The files on the server are removed by the
 *  deployer by hand (storedPictures() lists them). What stays is built
 *  only from OUR routing engine (includes/navengine.php):
 *    guide     the steps as text (Nepali + English: turns, km, the border
 *              crossing), with km and minutes - on /offices, the Nepal
 *              counter page and admin/locations.php.
 *  The Nepalgunj office row and our Rupaidiha parking carry the guide.
 *
 *  Never invents a coordinate: the place's own Google Maps link gives the
 *  pin (!3d!4d, q=, @, or a maps.app.goo.gl link followed). Rupaidiha with
 *  no pin = the public "Immigration Checkpost Rupaidiha" (OSM way
 *  586178937). Saved in settings 'locmap_<id>'.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/companylocations.php';
require_once __DIR__ . '/routegeo.php';
require_once __DIR__ . '/navengine.php';

final class LocationMaps
{
    /** Public point used for Rupaidiha until our own parking has a pin (OSM way 586178937). */
    public const BORDER = ['lat' => 28.0174538, 'lng' => 81.5990318, 'name' => 'Rupaidiha border (Indian immigration checkpost)'];
    public const DIR    = 'uploads/locations';
    /** The old picture files (made before 30 Nov 2026) - only these names, never a place photo. */
    public const PICTURE_RE = '#^uploads/locations/(sat|area|route|approach)-[0-9a-f]{16}\.jpg$#';
    private const PICTURE_KEYS = ['sat', 'area', 'route', 'approach'];

    /** Test hook: when set, expand() never goes to the network. */
    public static $fetch = null;
    /** Test hook: fn(array $stops): array like router() answers (ok, pts, routerKm, maneuvers?, seconds?). */
    public static $router = null;

    /* ------------------------------------------------------------------
     *  Coordinates from a map link
     * ---------------------------------------------------------------- */

    /** @return array{lat:float,lng:float}|null */
    public static function coords(string $map): ?array
    {
        $map = trim(rawurldecode($map));
        if ($map === '') {
            return null;
        }
        $pats = [
            '/!3d(-?\d{1,2}\.\d+)!4d(-?\d{1,3}\.\d+)/',            // the place's own pin
            '/[?&](?:q|query|ll|destination)=(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)/',
            '/@(-?\d{1,2}\.\d+),(-?\d{1,3}\.\d+)/',                // the camera
            '/^(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)$/',
        ];
        foreach ($pats as $re) {
            if (preg_match($re, $map, $m) === 1) {
                $lat = (float) $m[1];
                $lng = (float) $m[2];
                if (abs($lat) <= 85 && abs($lng) <= 180 && ($lat != 0.0 || $lng != 0.0)) {
                    return ['lat' => $lat, 'lng' => $lng];
                }
            }
        }
        return null;
    }

    /** A short Google link (maps.app.goo.gl / goo.gl) followed to its long form; else as given. */
    public static function expand(string $map): string
    {
        $host = strtolower((string) parse_url($map, PHP_URL_HOST));
        if (!preg_match('/(^|\.)(goo\.gl|g\.co)$/', $host) || self::$fetch !== null) {
            return $map;
        }
        $url = $map;
        for ($i = 0; $i < 4; $i++) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_USERAGENT => 'Mozilla/5.0 (SHG maps)']);
            curl_exec($ch);
            $next = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            curl_close($ch);
            if ($next === '') {
                break;
            }
            $url = $next;
            if (self::coords($url) !== null) {
                return $url;
            }
        }
        return $url;
    }

    /** @return array{lat:float,lng:float}|null */
    public static function placeCoords(array $p): ?array
    {
        return $p['map'] !== '' ? self::coords(self::expand($p['map'])) : null;
    }

    /* ------------------------------------------------------------------
     *  Saved rows
     * ---------------------------------------------------------------- */

    /** @return array{pin?:array{0:float,1:float}, km?:float, min?:int, to?:string, guide?:list<array{ne:string,en:string}>, at?:string, sat?:string, area?:string, route?:string, approach?:string} (picture keys: only rows made before 30 Nov 2026) */
    public static function saved(int $id): array
    {
        $j = json_decode(Settings::getString('locmap_' . $id, ''), true);
        return is_array($j) ? $j : [];
    }

    /** Replace a place's saved row (no stale guide of an older build survives). */
    private static function store(int $id, array $data): void
    {
        Settings::set('locmap_' . $id, (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'string', 'locations');
        Settings::flush();
    }

    /** The Nepalgunj office row (kind office, town Nepalgunj), or null. */
    public static function nepalOffice(): ?array
    {
        foreach (CompanyLocations::all() as $p) {
            if ($p['kind'] === 'office' && stripos($p['town'], 'nepalgunj') !== false) {
                return $p;
            }
        }
        return null;
    }

    private static function isRupaidiha(array $p): bool
    {
        return stripos($p['town'] . ' ' . $p['name'], 'rupaidiha') !== false;
    }

    /** Our Rupaidiha parking with a pin (where passengers board for Gujarat), else the border checkpost. */
    private static function rupaidihaTarget(array $places): array
    {
        foreach ($places as $p) {
            if (self::isRupaidiha($p) && in_array($p['kind'], ['parking', 'pickup'], true) && ($c = self::placeCoords($p)) !== null) {
                return $c + ['name' => $p['name'], 'nameNe' => $p['nameNe'], 'id' => $p['id']];
            }
        }
        return self::BORDER + ['nameNe' => 'रुपैडिहा बोर्डर (भारतीय अध्यागमन चेकपोस्ट)', 'id' => 0];
    }

    /** "Name — detail" -> "Name" (pictures keep the short name). */
    private static function short(string $name): string
    {
        return trim((string) preg_split('/\s+[—–]\s+/u', $name)[0]);
    }

    /**
     * Build what can be built (see the header): every place's pin is
     * checked, and the Nepalgunj office row and our Rupaidiha place get the
     * road guide from our own routing engine. No picture is made.
     *
     * Pictures made before 30 Nov stay named in a row (hidden while
     * locmap_pictures_on is off) unless the place's pin has changed since.
     *
     * @return list<string> one line per place, for the office
     */
    public static function buildAll(?int $onlyId = null): array
    {
        $out = [];
        $places = CompanyLocations::all();
        $office = self::nepalOffice();
        $officeAt = $office !== null ? self::placeCoords($office) : null;
        $target = self::rupaidihaTarget($places);
        $road = null;   // one road build serves the office row and the Rupaidiha row
        $roadFor = static function () use (&$road, $officeAt, $target): ?array {
            if ($road === null && $officeAt !== null) {
                $road = self::road($officeAt, $target,
                    ['ne' => 'नेपालगञ्ज कार्यालय', 'en' => 'Nepalgunj office'],
                    ['ne' => self::short($target['nameNe'] !== '' ? $target['nameNe'] : $target['name']), 'en' => self::latin(self::short($target['name']))]);
            }
            return $road;
        };
        foreach ($places as $p) {
            $isOffice = $office !== null && $p['id'] === $office['id'];
            $isTarget = $target['id'] > 0 && $p['id'] === $target['id'];
            if ($onlyId !== null && $onlyId !== $p['id'] && !(($isOffice || $isTarget) && in_array($onlyId, [$office['id'] ?? -1, $target['id']], true))) {
                continue;
            }
            $at = self::placeCoords($p);
            if ($at === null) {
                $out[] = '✍️ ' . $p['name'] . ': no pin in the map link yet - नक्सा link हाल्नुहोस्';
                continue;
            }
            try {
                $pin = [round($at['lat'], 6), round($at['lng'], 6)];
                $old = self::saved($p['id']);
                $data = ['pin' => $pin, 'at' => date('Y-m-d H:i')];
                // pictures from before 30 Nov: kept named only for the rollback switch, and only while the pin is the same
                if (!isset($old['pin']) || $old['pin'] === $pin) {
                    foreach (self::PICTURE_KEYS as $k) {
                        if (isset($old[$k]) && is_string($old[$k]) && preg_match(self::PICTURE_RE, $old[$k]) === 1) {
                            $data[$k] = $old[$k];
                        }
                    }
                }
                if (($isOffice || $isTarget) && $officeAt !== null) {
                    $r = $roadFor();
                    $data += ['km' => $r['km'], 'min' => $r['min'], 'to' => $target['name'], 'guide' => $r['guide']];
                }
                self::store($p['id'], $data);
                $out[] = '✅ ' . $p['name'] . ': pin OK' . (isset($data['guide']) ? ' + road guide from Nepalgunj office (' . $data['km'] . ' km, Nepali steps)' : '');
            } catch (Throwable $e) {
                $out[] = '⚠️ ' . $p['name'] . ': ' . $e->getMessage();
            }
        }
        return $out;
    }

    /* ------------------------------------------------------------------
     *  The road + Nepali guide
     * ---------------------------------------------------------------- */

    /** Nepali digits. */
    public static function nd(string $s): string
    {
        return strtr($s, ['0' => '०', '1' => '१', '2' => '२', '3' => '३', '4' => '४', '5' => '५', '6' => '६', '7' => '७', '8' => '८', '9' => '९']);
    }

    private static function distNe(float $km): string
    {
        return $km < 1 ? self::nd((string) (int) (round($km * 1000 / 10) * 10)) . ' मि.' : self::nd(number_format($km, 1)) . ' कि.मि.';
    }

    private static function distEn(float $km): string
    {
        return $km < 1 ? ((int) (round($km * 1000 / 10) * 10)) . ' m' : number_format($km, 1) . ' km';
    }

    /** Road names as people say them. */
    private static function streetNe(string $s): string
    {
        static $map = ['Ratna Rajmarg' => 'रत्न राजमार्ग', 'Bus Park Road' => 'बसपार्क रोड', 'Jamunaha Gurudwara Road' => 'जमुनहा गुरुद्वारा रोड'];
        return $map[$s] ?? $s;
    }

    /**
     * Valhalla maneuvers -> Nepali + English steps. A border crossing is
     * added where the road passes the Indian immigration checkpost.
     *
     * @param list<array<string,mixed>> $man
     * @param list<array{0:float,1:float}> $pts
     * @return list<array{ne:string,en:string}>
     */
    public static function guide(array $man, array $pts, string $destNe, string $destEn): array
    {
        $borderAt = null;
        $best = 0.6;   // km
        foreach ($pts as $i => $p) {
            $d = EtaAlerts::haversineKm($p[0], $p[1], self::BORDER['lat'], self::BORDER['lng']);
            if ($d < $best) {
                $best = $d;
                $borderAt = $i;
            }
        }
        $steps = [];
        $borderDone = false;
        $n = count($man);
        for ($i = 0; $i < $n; $i++) {
            $m = $man[$i];
            $type = (int) ($m['type'] ?? 0);
            $streets = array_values(array_filter((array) ($m['street_names'] ?? []), 'is_string'));
            $stEn = $streets !== [] ? implode(' / ', array_slice($streets, 0, 2)) : '';
            $stNe = $streets !== [] ? implode(' / ', array_map([self::class, 'streetNe'], array_slice($streets, 0, 2))) : '';
            $len = (float) ($m['length'] ?? 0);
            if ($borderAt !== null && !$borderDone && (int) ($m['begin_shape_index'] ?? 0) > $borderAt) {
                $steps[] = ['ne' => '🛂 नेपाल–भारत बोर्डर (जमुनहा / रुपैडिहा नाका) — भन्सार र अध्यागमन जाँचपछि भारततर्फ।',
                            'en' => '🛂 Nepal–India border (Jamunaha / Rupaidiha) — customs and immigration check, then into India.'];
                $borderDone = true;
            }
            if ($type === 27) {   // leaving a roundabout: the roundabout step already said it
                continue;
            }
            if (in_array($type, [4, 5, 6], true)) {
                $side = $type === 5 ? ['दायाँ', 'on the right'] : ($type === 6 ? ['बायाँ', 'on the left'] : ['', '']);
                $steps[] = ['ne' => '🅿️ ' . $destNe . ' आइपुग्यो' . ($side[0] !== '' ? ' — ' . $side[0] . 'पट्टि' : '') . '।',
                            'en' => '🅿️ ' . $destEn . ($side[1] !== '' ? ' ' . $side[1] : '') . '.'];
                continue;
            }
            $then = $len > 0.02 ? [' — ' . self::distNe($len) . ' जानुहोस्', ' — go ' . self::distEn($len)] : ['', ''];
            $at = $stNe !== '' ? $stNe . 'मा ' : '';
            $onEn = $stEn !== '' ? ' onto ' . $stEn : '';
            [$ne, $en] = match (true) {
                in_array($type, [1, 2, 3], true) => ['🚩 कार्यालयबाट निस्केर' . ($stNe !== '' ? ' ' . $stNe . ' हुँदै' : '') . ' सुरु गर्नुहोस्', 'Start' . ($stEn !== '' ? ' on ' . $stEn : '')],
                $type === 10 => ['↱ ' . $at . 'दायाँ मोडिनुहोस्', 'Turn right' . $onEn],
                $type === 15 => ['↰ ' . $at . 'बायाँ मोडिनुहोस्', 'Turn left' . $onEn],
                $type === 9 => ['↗ ' . $at . 'अलिकति दायाँ लाग्नुहोस्', 'Bear right' . $onEn],
                $type === 16 => ['↖ ' . $at . 'अलिकति बायाँ लाग्नुहोस्', 'Bear left' . $onEn],
                $type === 11 => ['↱ ' . $at . 'तीखो दायाँ मोडिनुहोस्', 'Sharp right' . $onEn],
                $type === 14 => ['↰ ' . $at . 'तीखो बायाँ मोडिनुहोस्', 'Sharp left' . $onEn],
                in_array($type, [12, 13], true) => ['↩ ' . $at . 'यू-टर्न गर्नुहोस्', 'U-turn' . $onEn],
                $type === 26 => ['⟳ गोलचक्करबाट ' . self::nd((string) max(1, (int) ($m['roundabout_exit_count'] ?? 1))) . ' औं निकासमा निस्कनुहोस्' . ($stNe !== '' ? ' (' . $stNe . ')' : ''),
                                 'Roundabout: exit ' . max(1, (int) ($m['roundabout_exit_count'] ?? 1)) . $onEn],
                in_array($type, [18, 20, 23], true) => ['↗ दायाँपट्टिको बाटो लिनुहोस्' . ($stNe !== '' ? ' (' . $stNe . ')' : ''), 'Keep right' . $onEn],
                in_array($type, [19, 21, 24], true) => ['↖ बायाँपट्टिको बाटो लिनुहोस्' . ($stNe !== '' ? ' (' . $stNe . ')' : ''), 'Keep left' . $onEn],
                $type === 25 => ['⤵ मूल सडकमा मिसिनुहोस्' . ($stNe !== '' ? ' (' . $stNe . ')' : ''), 'Merge' . $onEn],
                default => ['⬆ ' . ($stNe !== '' ? $stNe . 'मै ' : '') . 'सिधा', 'Straight' . ($stEn !== '' ? ' on ' . $stEn : '')],
            };
            // a "straight on the same road" right after the same road adds nothing - fold its km in
            $prev = $steps !== [] ? $steps[count($steps) - 1] : null;
            if ($prev !== null && str_starts_with($ne, '⬆') && isset($prev['_st']) && $prev['_st'] === $stEn && $stEn !== '') {
                $steps[count($steps) - 1]['_km'] += $len;
                continue;
            }
            $steps[] = ['ne' => $ne, 'en' => $en, '_km' => $len, '_st' => $stEn];
        }
        if ($borderAt !== null && !$borderDone) {
            array_splice($steps, max(0, count($steps) - 1), 0, [[
                'ne' => '🛂 नेपाल–भारत बोर्डर (जमुनहा / रुपैडिहा नाका) — भन्सार र अध्यागमन जाँचपछि भारततर्फ।',
                'en' => '🛂 Nepal–India border (Jamunaha / Rupaidiha) — customs and immigration check, then into India.']]);
        }
        return array_map(static function (array $s): array {
            if (isset($s['_km'])) {
                if ($s['_km'] > 0.02) {
                    $s['ne'] .= ' — ' . self::distNe($s['_km']) . ' जानुहोस्।';
                    $s['en'] .= ' — ' . self::distEn($s['_km']) . '.';
                } else {
                    $s['ne'] .= '।';
                    $s['en'] .= '.';
                }
            }
            return ['ne' => $s['ne'], 'en' => $s['en']];
        }, $steps);
    }

    /** Our own routing engine (includes/navengine.php) with turn steps. */
    private static function router(array $stops): array
    {
        if (is_callable(self::$router)) {
            return (self::$router)($stops);
        }
        $body = (string) json_encode([
            'locations' => array_map(static fn(array $s): array => ['lat' => round((float) $s['lat'], 6), 'lon' => round((float) $s['lng'], 6), 'type' => 'break'], $stops),
            'costing' => 'bus', 'directions_options' => ['units' => 'kilometers', 'language' => 'en-US'],
        ], JSON_UNESCAPED_SLASHES);
        [$http, $raw] = NavEngine::request('/route', $body, 30, [NavEngine::class, 'outsideMap']);
        $j = $raw !== '' ? json_decode($raw, true) : null;
        $leg = is_array($j) ? ($j['trip']['legs'][0] ?? null) : null;
        if ($http === 200 && is_array($leg)) {
            return ['ok' => true, 'pts' => RouteGeo::decode((string) ($leg['shape'] ?? '')), 'routerKm' => (float) ($j['trip']['summary']['length'] ?? 0),
                    'seconds' => (float) ($j['trip']['summary']['time'] ?? 0), 'maneuvers' => (array) ($leg['maneuvers'] ?? [])];
        }
        return ['ok' => false, 'pts' => [], 'error' => 'the route engine did not answer'];
    }

    /**
     * The road from A to B as text: km, minutes and the Nepali + English
     * steps (no picture since 30 Nov 2026).
     *
     * @param array{lat:float,lng:float} $from
     * @param array{lat:float,lng:float} $to
     * @param array{ne:string,en:string} $fromName
     * @param array{ne:string,en:string} $toName
     * @return array{km:float, min:int, guide:list<array{ne:string,en:string}>}
     */
    public static function road(array $from, array $to, array $fromName, array $toName): array
    {
        $r = self::router([['lat' => $from['lat'], 'lng' => $from['lng']], ['lat' => $to['lat'], 'lng' => $to['lng']]]);
        if (empty($r['ok']) || count($r['pts'] ?? []) < 2) {
            throw new RuntimeException((string) ($r['error'] ?? 'no road found'));
        }
        $pts = $r['pts'];
        $cum = RouteGeo::cumulativeKm($pts);
        $km = round((float) (($r['routerKm'] ?? 0) > 0 ? $r['routerKm'] : $cum[count($cum) - 1]), 1);
        $min = (int) max(1, round(((float) ($r['seconds'] ?? 0) > 0 ? (float) $r['seconds'] : $km / 30 * 3600) / 60));
        $guide = self::guide((array) ($r['maneuvers'] ?? []), $pts, $toName['ne'], $toName['en']);
        if ($guide === []) {
            $guide = [['ne' => '🚩 ' . $fromName['ne'] . 'बाट सुरु — ' . self::distNe($km) . ' सडकबाट।', 'en' => 'Start at ' . $fromName['en'] . ' — ' . self::distEn($km) . ' by road.'],
                      ['ne' => '🅿️ ' . $toName['ne'] . ' आइपुग्यो।', 'en' => '🅿️ ' . $toName['en'] . '.']];
        }
        return ['km' => $km, 'min' => $min, 'guide' => $guide];
    }

    /** The ASCII part of a name (the English line of the guide). */
    public static function latin(string $s): string
    {
        $s = str_replace(['—', '–', '·', '→'], ['-', '-', '|', '->'], $s);
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\x20-\x7E]/', '', $s)));
    }

    /* ------------------------------------------------------------------
     *  The old pictures (made before 30 Nov 2026)
     * ---------------------------------------------------------------- */

    /** ROLLBACK switch: 1 shows pictures made before 30 Nov 2026 again. Default off. */
    public static function picturesOn(): bool
    {
        return Settings::getBool('locmap_pictures_on', false);
    }

    /**
     * The old picture files still on this server (for the deployer, who
     * removes them by hand; a place photo or office photo is never listed).
     *
     * @return list<string> paths relative to the web root
     */
    public static function storedPictures(): array
    {
        $out = [];
        foreach (glob(ROOT_PATH . '/' . self::DIR . '/*.jpg') ?: [] as $f) {
            $rel = self::DIR . '/' . basename($f);
            if (preg_match(self::PICTURE_RE, $rel) === 1) {
                $out[] = $rel;
            }
        }
        sort($out);
        return $out;
    }

    /* ------------------------------------------------------------------
     *  On the page
     * ---------------------------------------------------------------- */

    /**
     * A saved picture path that is really ours and on disk; '' otherwise and
     * always '' while locmap_pictures_on is off (30 Nov 2026: no page links
     * the old third-party imagery).
     */
    public static function pic(array $lm, string $key): string
    {
        if (!self::picturesOn()) {
            return '';
        }
        $f = (string) ($lm[$key] ?? '');
        return $f !== '' && preg_match(self::PICTURE_RE, $f) === 1 && is_file(ROOT_PATH . '/' . $f) ? $f : '';
    }

    /**
     * The Nepali step-by-step guide (and, only with the rollback switch on,
     * the old pictures with Save links), for /offices, the Nepal counter
     * page and admin/locations.php.
     */
    public static function html(array $lm, string $lang = 'ne'): string
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $en = $lang === 'en';
        $caps = [
            'sat'      => $en ? 'Close view (satellite)' : 'नजिकबाट (स्याटेलाइट)',
            'area'     => $en ? 'Area around it' : 'वरिपरिको इलाका',
            'route'    => ($en ? 'Road from our Nepalgunj office' : 'नेपालगञ्ज कार्यालयबाट बाटो')
                          . (isset($lm['km']) ? ' · ' . ($en ? $lm['km'] . ' km' : self::nd((string) $lm['km']) . ' कि.मि.') : '')
                          . (isset($lm['min']) ? ' · ' . ($en ? '~' . $lm['min'] . ' min' : 'करिब ' . self::nd((string) $lm['min']) . ' मिनेट') : ''),
            'approach' => $en ? 'Arriving (last 700 m)' : 'पुग्ने बेला (अन्तिम ७०० मि.)',
        ];
        $save = $en ? 'Save (opens offline)' : 'सेभ गर्नुहोस् (नेट बिना खुल्छ)';
        $out = '';
        foreach (['route', 'approach', 'sat', 'area'] as $k) {
            $f = self::pic($lm, $k);
            if ($f === '') {
                continue;
            }
            $out .= '<figure class="lm-fig"><a href="/' . $e($f) . '" target="_blank" rel="noopener"><img src="/' . $e($f) . '" alt="' . $e($caps[$k]) . '" loading="lazy" decoding="async"></a>'
                . '<figcaption><span>🛰️ ' . $e($caps[$k]) . '</span><a href="/' . $e($f) . '" download>⬇️ ' . $e($save) . '</a></figcaption></figure>';
        }
        $guide = is_array($lm['guide'] ?? null) ? $lm['guide'] : [];
        if ($guide !== []) {
            // the guide is always Nepali (owner); an English page adds the English line under it
            $howFar = (isset($lm['km']) ? ' · ' . self::nd((string) $lm['km']) . ' कि.मि.' : '')
                . (isset($lm['min']) ? ' · करिब ' . self::nd((string) $lm['min']) . ' मिनेट' : '');
            $out .= '<details class="lm-guide" open><summary>🧭 बाटो — चरण चरण (नेपालगञ्ज कार्यालयबाट' . $howFar . ')'
                . ($en ? ' · Directions, step by step' . (isset($lm['km']) ? ' (' . $lm['km'] . ' km' . (isset($lm['min']) ? ', ~' . $lm['min'] . ' min' : '') . ')' : '') : '') . '</summary><ol>';
            foreach ($guide as $s) {
                $out .= '<li>' . $e($s['ne'] ?? '') . ($en && ($s['en'] ?? '') !== '' ? '<br><small style="opacity:.75">' . $e($s['en']) . '</small>' : '') . '</li>';
            }
            $out .= '</ol></details>';
        }
        return $out === '' ? '' : '<div class="lm-box">' . $out . '</div>';
    }

    /** Styles for html() (both pages). */
    public static function css(): string
    {
        return '<style>.lm-box{display:grid;gap:12px;margin:0 0 12px}.lm-fig{margin:0}.lm-fig img{width:100%;height:auto;border-radius:12px;display:block}'
            . '.lm-fig figcaption{display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;font-size:13px;margin-top:4px}.lm-fig figcaption a{min-height:32px;display:inline-flex;align-items:center}'
            . '.lm-guide{border:1px solid rgba(127,127,127,.3);border-radius:12px;padding:10px 12px}.lm-guide summary{cursor:pointer;font-weight:700;min-height:32px}'
            . '.lm-guide ol{margin:8px 0 0;padding-left:22px;display:grid;gap:6px;font-size:15px;line-height:1.5}</style>';
    }
}
