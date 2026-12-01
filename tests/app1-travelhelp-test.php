<?php
/**
 * =====================================================================
 *  app1-travelhelp-test.php — app1 B1 / W2 (1 Dec 2026)
 *
 *  AI travel help in the customer chat (includes/travelhelp.php, switch
 *  ai_travel_guide_on, admin/travel-places.php):
 *    1. wiring + switch default OFF
 *    2. intent detection in en / hi / ne / gu (Roman + scripts) and the negatives
 *    3. food: the trip's real halt rows (a throwaway ZZTEST halt on the default
 *       route), approximate clock, Google "restaurants near" search buttons
 *    4. sightseeing: no rows -> labelled Google search; owner rows -> the rows
 *       (a hidden row never shows); the /explore list is read, never written
 *    5. directions: Google directions URL format to our pins
 *    6. bus phone / install / staff role / PNR
 *    7. api/ai-chat.php over HTTP (local dev server, when reachable): switch OFF
 *       = exactly as before (no travel answer), ON = local travel answer, no AI
 *
 *  No AI provider is ever called: the travel answers are local, and the OFF
 *  checks only look at what the endpoint answers before any provider (this
 *  machine has no AI key). LOCAL shari_test only; every throwaway row and
 *  setting is put back at the end.
 *
 *     php -c .claude/php-dev.ini tests/app1-travelhelp-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/sitefacts.php';
require_once INCLUDE_PATH . '/travelhelp.php';

set_exception_handler(static function (Throwable $e): void {
    echo "\n  UNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n\nFAILED: 1 (uncaught)\n";
    exit(1);
});

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }
function setS(string $k, bool $v): void { Settings::set($k, $v, 'bool', 'general', false); Settings::flush(); }

$W     = ROOT_PATH;
$KEYS  = ['ai_travel_guide_on'];
$saved = [];
foreach ($KEYS as $k) {
    $saved[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]);
}
$guest = ['role' => 'customer', 'name' => '', 'phone' => '', 'userId' => 0, 'verified' => false, 'channel' => 'web'];
$haltIds = [];
$placeIds = [];

try {
    section('1. wiring + switch default OFF');
    $mig = (string) file_get_contents($W . '/database/upgrade-2026-12-01-app1-travelguide.sql');
    check('migration seeds ai_travel_guide_on OFF', preg_match("/\\('ai_travel_guide_on',\\s*'0'/", $mig) === 1);
    check('migration creates travel_guide_places (no seed rows)', str_contains($mig, 'CREATE TABLE IF NOT EXISTS travel_guide_places') && stripos($mig, 'INSERT INTO travel_guide_places') === false && stripos($mig, 'INSERT IGNORE INTO travel_guide_places') === false);
    check('table exists locally and the old /explore travel_places is untouched', Database::exists("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'travel_guide_places'")
        && in_array('slug', array_column(Database::fetchAll('SHOW COLUMNS FROM travel_places'), 'Field'), true));
    $chat = (string) file_get_contents($W . '/api/ai-chat.php');
    check('ai-chat.php: travel block gated by getBool(ai_travel_guide_on, false)', str_contains($chat, "Settings::getBool('ai_travel_guide_on', false)") && str_contains($chat, 'TravelHelp::answerWeb('));
    check('ai-chat.php: travel block sits before the walocal block, skips src=nav', strpos($chat, 'TravelHelp::answerWeb(') < strpos($chat, 'WaLocal::answerWeb(') && substr_count($chat, "!== 'nav'") >= 2);
    $agent = (string) file_get_contents($W . '/includes/aiagent.php');
    check('aiagent.php: one-line AI brief hook, gated by the switch', substr_count($agent, 'TravelHelp::aiBrief($ctx)') === 1 && str_contains($agent, "Settings::getBool('ai_travel_guide_on', false) && (require_once INCLUDE_PATH . '/travelhelp.php')"));
    $old = (string) file_get_contents($W . '/includes/travelguide.php');
    check('the older includes/travelguide.php (onward / luggage) still has its own class', str_contains($old, 'final class TravelGuide') && str_contains($old, 'public static function luggage('));
    check('admin page + menu entries', is_file($W . '/admin/travel-places.php')
        && str_contains((string) file_get_contents($W . '/admin/_guard.php'), "'href' => 'travel-places.php'")
        && str_contains((string) file_get_contents($W . '/includes/rolemenu.php'), "'travel-places.php' => ['AI यात्रा सहायता', 'AI travel help']"));
    setS('ai_travel_guide_on', false);
    check('switch OFF: answerWeb gives null', TravelHelp::answerWeb($guest, 'खाना कहाँ खाने?', 'ne') === null);
    check('switch OFF: aiBrief is empty', TravelHelp::aiBrief($guest) === '');
    setS('ai_travel_guide_on', true);

    section('2. intent detection (4 languages)');
    $cases = [
        'खाना कहाँ खाने?' => 'food', 'khana kaha khane' => 'food', 'bus kaha rokcha nasta garna' => 'food', 'chiya kaha painxa' => 'food',
        'खाना कहां मिलेगा' => 'food', 'dhaba kaha hai' => 'food', 'where can we eat on the way' => 'food', 'જમવાનું ક્યાં?' => 'food', 'નાસ્તો ક્યાં મળશે' => 'food',
        'Nepalgunj ma ghumna kaha jane' => 'sight', 'नेपालगञ्जमा घुम्ने ठाउँ' => 'sight', 'मंदिर दर्शन लखनऊ' => 'sight', 'places to visit in Lucknow' => 'sight',
        'temple near Rupaidiha' => 'sight', 'ફરવા જેવી જગ્યા' => 'sight', 'मन्दिर कहाँ छ' => 'sight',
        'office ko location' => 'directions', 'bato kasari jane' => 'directions', 'बाटो देखाउनुस्' => 'directions', 'Surat office kaha cha' => 'directions',
        'ऑफिस का पता' => 'directions', 'pickup point kasari pugne' => 'directions', 'ઓફિસ ક્યાં છે' => 'directions', 'ऑफिस कैसे जाएं' => 'directions',
        'bus ko number' => 'bus_phone', 'driver number dinus' => 'bus_phone', 'ड्राइवर का नंबर' => 'bus_phone', 'बसको फोन नम्बर' => 'bus_phone', 'ડ્રાઇવર નંબર' => 'bus_phone',
        'app download' => 'install', 'app kaha download garne' => 'install', 'install' => 'install', 'एप डाउनलोड' => 'install', 'ऐप कैसे डाउनलोड करें' => 'install', 'એપ ડાઉનલોડ' => 'install',
        // negatives: not travel questions, or another brain's
        'ticket download' => '', 'टिकट डाउनलोड' => '', 'khana ramro thiena' => '', 'खाना खराब था' => '', 'seat number kati ho' => '',
        'what time does the bus leave' => '', 'malai 2 seat chahiyo' => '', 'refund kahile aaucha' => '', 'hello' => '',
    ];
    $bad = [];
    foreach ($cases as $q => $want) {
        $got = TravelHelp::intent($q);
        if ($got !== $want) {
            $bad[] = "'$q' => '$got' (want '$want')";
        }
    }
    check('intent of ' . count($cases) . ' phrases', $bad === [], implode('; ', $bad));
    $langs = ['खाना कहाँ खाने?' => 'ne', 'खाना कहां मिलेगा' => 'hi', 'where to eat' => 'en', 'જમવાનું ક્યાં?' => 'gu', 'Nepalgunj ma ghumna kaha jane' => 'ne', 'khana kaha milega' => 'hi'];
    $bad = [];
    foreach ($langs as $q => $want) {
        if (($got = TravelHelp::langOf($q, '')) !== $want) {
            $bad[] = "'$q' => $got";
        }
    }
    check('reply language follows the message', $bad === [], implode('; ', $bad));
    check('a Roman line with no clue takes the app language', TravelHelp::langOf('khana', 'gu') === 'gu' && TravelHelp::langOf('where to eat', 'ne') === 'en');

    section('3. food: real halt rows');
    $def = Database::fetch('SELECT r.id, r.from_city, r.to_city, r.dep_time FROM routes r WHERE r.is_active = 1
        AND EXISTS (SELECT 1 FROM route_halts h WHERE h.route_id = r.id AND h.is_active = 1) ORDER BY r.sort_order, r.id LIMIT 1');
    if ($def === null) {
        $def = Database::fetch('SELECT id, from_city, to_city, dep_time FROM routes WHERE is_active = 1 ORDER BY sort_order, id LIMIT 1');
    }
    check('a default route exists', $def !== null);
    $rid = (int) $def['id'];
    $dep = substr((string) $def['dep_time'], 0, 5);
    $haltIds[] = (int) Database::insert('route_halts', ['route_id' => $rid, 'sort_order' => 990, 'name' => 'ZZTEST Dhaba Halt', 'kind' => 'lunch',
        'clock_time' => null, 'offset_min' => 300, 'halt_min' => 25, 'km_from_origin' => 1.5, 'landmark' => 'ZZTEST Chowk', 'note' => null, 'is_approx' => 1, 'is_active' => 1]);
    $haltIds[] = (int) Database::insert('route_halts', ['route_id' => $rid, 'sort_order' => 991, 'name' => 'ZZTEST Fuel Only', 'kind' => 'fuel',
        'clock_time' => null, 'offset_min' => 320, 'halt_min' => 10, 'km_from_origin' => 2.0, 'landmark' => null, 'note' => null, 'is_approx' => 1, 'is_active' => 1]);
    $haltIds[] = (int) Database::insert('route_halts', ['route_id' => $rid, 'sort_order' => 992, 'name' => 'ZZTEST Hidden Halt', 'kind' => 'dinner',
        'clock_time' => null, 'offset_min' => 340, 'halt_min' => 10, 'km_from_origin' => 2.5, 'landmark' => null, 'note' => null, 'is_approx' => 1, 'is_active' => 0]);
    $fh = TravelHelp::foodHalts($rid, $dep);
    $mine = array_values(array_filter($fh, static fn(array $h): bool => str_starts_with($h['name'], 'ZZTEST')));
    $want = Boarding::minToHm((int) Boarding::hmToMin($dep) + 300);
    check('foodHalts: the throwaway lunch halt, clock = departure + offset', count($mine) === 1 && $mine[0]['name'] === 'ZZTEST Dhaba Halt' && $mine[0]['clock'] === $want && $mine[0]['haltMin'] === 25,
        json_encode($mine));
    check('foodHalts: a fuel halt and an OFF halt are left out', !in_array('ZZTEST Fuel Only', array_column($fh, 'name'), true) && !in_array('ZZTEST Hidden Halt', array_column($fh, 'name'), true));
    $realCount = (int) Database::scalar("SELECT COUNT(*) FROM route_halts WHERE route_id = :r AND is_active = 1 AND kind IN ('meal','breakfast','lunch','dinner','tea','rest')", ['r' => $rid]);
    check('foodHalts: every eat/drink halt of the route, nothing more', count($fh) === $realCount, count($fh) . ' vs ' . $realCount);
    $r = TravelHelp::answerWeb($guest, 'खाना कहाँ खाने?', 'ne');
    check('food answer (guest, Nepali): local, intent travel_food', $r !== null && $r['intent'] === 'travel_food');
    check('food answer names the route and the halt with ~clock and minutes', $r !== null && str_contains($r['text'], trim((string) $def['from_city']) . ' → ' . trim((string) $def['to_city']))
        && str_contains($r['text'], '~' . $want) && str_contains($r['text'], 'ZZTEST Dhaba Halt (ZZTEST Chowk) — दिउँसोको खाना, 25 मिनेट'), $r['text'] ?? '');
    check('food answer says the buttons are a Google search, not our recommendation', $r !== null && str_contains($r['text'], 'Google Maps खोज') && str_contains($r['text'], 'सिफारिस होइन'));
    $gUrl = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode('restaurants near ZZTEST Chowk, ZZTEST Dhaba Halt');
    check('food buttons: Google Maps search URLs, max 4, meals first', $r !== null && count($r['actions']) <= 4 && in_array($gUrl, array_column($r['actions'], 'href'), true)
        && array_reduce($r['actions'], static fn(bool $c, array $a): bool => $c && str_starts_with($a['href'], 'https://www.google.com/maps/search/?api=1&query=restaurants%20near%20'), true));
    $en = TravelHelp::answerWeb($guest, 'where can we eat on the way', 'ne');
    check('food answer in English for an English question', $en !== null && str_contains($en['text'], 'Meal / tea stops on the way') && str_contains($en['text'], 'lunch, 25 min'));
    $gu = TravelHelp::answerWeb($guest, 'જમવાનું ક્યાં?', '');
    check('food answer in Gujarati for a Gujarati question', $gu !== null && str_contains($gu['text'], 'બપોરનું ભોજન'));

    section('4. sightseeing');
    $city = 'Nepalgunj';
    $had  = (int) Database::scalar("SELECT COUNT(*) FROM travel_guide_places WHERE is_active = 1 AND LOWER(city) IN ('nepalgunj','nepalganj','नेपालगञ्ज','नेपालगंज')")
          + (int) Database::scalar("SELECT COUNT(*) FROM travel_places WHERE is_active = 1 AND LOWER(near_stop) IN ('nepalgunj','nepalganj','नेपालगञ्ज','नेपालगंज')");
    if ($had === 0) {
        $s = TravelHelp::answerWeb($guest, 'Nepalgunj ma ghumna kaha jane', '');
        check('no rows: "not in our list" + labelled Google search', $s !== null && $s['intent'] === 'travel_sight' && str_contains($s['text'], 'हाम्रो सूचीमा अहिले छैनन्') && str_contains($s['text'], 'सिफारिस होइन'), $s['text'] ?? '');
        check('no rows: the button is tourist attractions in Nepalgunj', $s !== null && ($s['actions'][0]['href'] ?? '') === 'https://www.google.com/maps/search/?api=1&query=tourist%20attractions%20in%20Nepalgunj');
        $t = TravelHelp::answerWeb($guest, 'नेपालगञ्जमा मन्दिर', '');
        check('no rows, temple question (Devanagari town + postposition): temples in Nepalgunj', $t !== null && ($t['actions'][0]['href'] ?? '') === 'https://www.google.com/maps/search/?api=1&query=temples%20in%20Nepalgunj');
    } else {
        check('no rows case skipped (owner already has Nepalgunj rows locally)', true);
    }
    $placeIds[] = (int) Database::insert('travel_guide_places', ['city' => 'ZZTestpur', 'name' => 'ZZTEST Sight One', 'kind' => 'sight', 'note_ne' => 'ZZ नोट', 'note_en' => 'ZZ note',
        'lat' => 27.1234567, 'lng' => 81.7654321, 'maps_url' => null, 'is_active' => 1, 'sort' => 2]);
    $placeIds[] = (int) Database::insert('travel_guide_places', ['city' => 'ZZTestpur', 'name' => 'ZZTEST Temple Two', 'kind' => 'temple', 'note_ne' => null, 'note_en' => null,
        'lat' => null, 'lng' => null, 'maps_url' => 'https://www.google.com/maps?q=27.5,81.5', 'is_active' => 1, 'sort' => 5]);
    $placeIds[] = (int) Database::insert('travel_guide_places', ['city' => 'ZZTestpur', 'name' => 'ZZTEST Hidden Place', 'kind' => 'sight', 'note_ne' => null, 'note_en' => null,
        'lat' => null, 'lng' => null, 'maps_url' => null, 'is_active' => 0, 'sort' => 1]);
    $rows = TravelHelp::placesIn('ZZTestpur');
    check('placesIn: the active rows in sort order, the hidden one never', array_column($rows, 'name') === ['ZZTEST Sight One', 'ZZTEST Temple Two']);
    $s2 = TravelHelp::answerWeb($guest, 'ZZTestpur ma ghumna kaha jane', '');
    check('with rows: the rows are the answer ("our list") with notes', $s2 !== null && str_contains($s2['text'], 'ZZTEST Sight One') && str_contains($s2['text'], 'ZZ नोट')
        && str_contains($s2['text'], 'ZZTEST Temple Two') && !str_contains($s2['text'], 'ZZTEST Hidden Place'), $s2['text'] ?? '');
    check('with rows: map buttons (pin search / owner link) + one labelled Google search last', $s2 !== null
        && ($s2['actions'][0]['href'] ?? '') === 'https://www.google.com/maps/search/?api=1&query=27.123457%2C81.765432'
        && ($s2['actions'][1]['href'] ?? '') === 'https://www.google.com/maps?q=27.5,81.5'
        && str_contains((string) (end($s2['actions'])['href'] ?? ''), 'query=tourist%20attractions%20in%20ZZTestpur') && str_contains((string) (end($s2['actions'])['label'] ?? ''), 'Google'));
    $s3 = TravelHelp::answerWeb($guest, 'ZZTestpur ma mandir', '');
    check('temple question puts the temple row first', $s3 !== null && strpos($s3['text'], 'ZZTEST Temple Two') < strpos($s3['text'], 'ZZTEST Sight One'));
    $s4 = TravelHelp::answerWeb($guest, 'ghumna kaha jane', 'ne');
    check('no town named, no trip: asks which town (no guess)', $s4 !== null && str_contains($s4['text'], 'कुन सहर') && $s4['actions'] === []);

    section('5. directions');
    $d = TravelHelp::answerWeb($guest, 'office ko location', 'ne');
    $dirRe = '#^https://www\.google\.com/maps/dir/\?api=1&destination=-?\d{1,2}\.\d{6},-?\d{1,3}\.\d{6}&travelmode=driving$#';
    $dirs = $d !== null ? array_values(array_filter(array_column($d['actions'], 'href'), static fn(string $h): bool => str_contains($h, '/maps/dir/'))) : [];
    check('office directions: local answer with Google directions buttons', $d !== null && $d['intent'] === 'travel_directions' && $dirs !== []);
    check('directions URL format', $dirs !== [] && array_reduce($dirs, static fn(bool $c, string $h): bool => $c && preg_match($dirRe, $h) === 1, true), implode(' ', $dirs));
    check('SiteFacts::directionsUrl is the builder', SiteFacts::directionsUrl(28.071306, 81.632472) === 'https://www.google.com/maps/dir/?api=1&destination=28.071306,81.632472&travelmode=driving');
    check('every button is https (the widget shows it)', $d !== null && array_reduce($d['actions'], static fn(bool $c, array $a): bool => $c && str_starts_with($a['href'], 'https://'), true));
    check('a town we do not serve falls through (AI answers)', TravelHelp::answerWeb($guest, 'Janakpur kasari pugne', 'ne') === null);

    section('6. bus phone / install / roles');
    $lines = SiteFacts::busLines();
    $bp = TravelHelp::answerWeb($guest, 'bus ko number', 'ne');
    if ($lines === []) {
        check('bus phone with no public bus line: null (walocal crew answer runs as before)', $bp === null);
    } else {
        check('bus phone: the public bus lines with tel: buttons', $bp !== null && str_starts_with($bp['actions'][0]['href'] ?? '', 'tel:+'));
    }
    $in = TravelHelp::answerWeb($guest, 'app download', '');
    check('install: iPhone Share -> Add to Home Screen + Android line', $in !== null && $in['intent'] === 'travel_install' && str_contains($in['text'], 'Add to Home Screen') && str_contains($in['text'], 'Android'));
    if (is_file($W . '/downloads/S-Hari-Travel.apk')) {
        check('install: APK button', str_ends_with($in['actions'][0]['href'] ?? '', '/downloads/S-Hari-Travel.apk'));
    } else {
        check('install: no APK file here -> no dead APK button', $in !== null && $in['actions'] === []);
    }
    $staff = ['role' => 'staff', 'name' => 'x', 'phone' => '9800000000', 'adminId' => 1, 'channel' => 'web'];
    check('staff / office: never answered here (their own brain)', TravelHelp::answerWeb($staff, 'खाना कहाँ खाने?', 'ne') === null
        && TravelHelp::answerWeb(['role' => 'admin'] + $staff, 'office ko location', 'ne') === null);
    check('a PNR question is left to the ticket brain', TravelHelp::answerWeb($guest, 'SHG-2026-12345 khana kaha', 'ne') === null);
    $brief = TravelHelp::aiBrief($guest);
    check('aiBrief (ON, web customer): halts + Google-search rule, short', str_contains($brief, 'ZZTEST Dhaba Halt lunch') && str_contains($brief, 'not our recommendation') && mb_strlen($brief) < 1400, (string) mb_strlen($brief));
    check('aiBrief: empty for WhatsApp and for staff', TravelHelp::aiBrief(['channel' => 'whatsapp'] + $guest) === '' && TravelHelp::aiBrief($staff) === '');

    // a verified customer with a real upcoming trip (when the local data has one)
    $bk = Database::fetch("SELECT b.contact_phone FROM bookings b JOIN booking_legs bl ON bl.booking_id = b.id
        WHERE b.status IN ('confirmed','completed') AND bl.travel_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 60 DAY
          AND b.contact_phone REGEXP '^[6-9][0-9]{9}$' ORDER BY bl.travel_date LIMIT 1");
    if ($bk !== null && !isPlaceholderPhone((string) $bk['contact_phone'])) {
        $cust = ['role' => 'customer', 'name' => '', 'phone' => (string) $bk['contact_phone'], 'userId' => 0, 'verified' => true, 'channel' => 'web'];
        $trip = TravelHelp::ownTrip($cust);
        check('ownTrip: the verified customer\'s trip (route + date)', $trip !== null && $trip['routeId'] > 0 && $trip['date'] >= date('Y-m-d', strtotime('-1 day')));
        $tf = TravelHelp::answerWeb($cust, 'khana kaha khane', 'ne');
        check('food for a ticket holder: their route and travel date', $tf !== null && $trip !== null && str_contains($tf['text'], $trip['from'] . ' → ' . $trip['to'] . ' · ' . formatDate($trip['date'], 'j M')), $tf['text'] ?? '');
        check('an unverified session reads no trip', TravelHelp::ownTrip(['phone' => '', 'userId' => 5, 'verified' => false]) === null);
    } else {
        check('ticket-holder case skipped (no upcoming local booking)', true);
    }

    section('7. api/ai-chat.php over HTTP (local dev server)');
    $base = 'http://localhost:8991';
    $jar  = tempnam(sys_get_temp_dir(), 'tgjar');
    $call = static function (string $method, string $path, ?array $body = null, string $csrf = '') use ($base, $jar): ?array {
        $ch = curl_init($base . $path);
        $h  = ['Accept: application/json'];
        if ($body !== null) {
            $h[] = 'Content-Type: application/json';
            $h[] = 'X-CSRF-Token: ' . $csrf;
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
            CURLOPT_HTTPHEADER => $h, CURLOPT_CUSTOMREQUEST => $method]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        $raw  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $code === 0) {
            return null;
        }
        return ['code' => $code, 'json' => json_decode((string) $raw, true)];
    };
    $tok = $call('GET', '/api/csrf.php');
    $csrf = (string) ($tok['json']['data']['csrf'] ?? ($tok['json']['csrf'] ?? ''));
    if ($tok === null || $csrf === '') {
        check('HTTP checks skipped (dev server not reachable)', true);
    } else {
        Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'ai_chat_web%'");
        $aiKeys = Settings::getString('anthropic_api_key', '') !== '' || Settings::getString('gemini_api_key', '') !== '' || Settings::getString('openai_api_key', '') !== '';
        setS('ai_travel_guide_on', false);
        $off = $call('POST', '/api/ai-chat.php', ['message' => 'खाना कहाँ खाने?', 'lang' => 'ne'], $csrf);
        $loc = (string) ($off['json']['data']['local'] ?? '');
        check('switch OFF: no travel answer from the endpoint', $off !== null && !str_starts_with($loc, 'travel_'), 'HTTP ' . ($off['code'] ?? 0) . ' local=' . $loc);
        if (!$aiKeys) {
            check('switch OFF, no AI key here: the same 503 as before (widget keeps its rule engine)', ($off['code'] ?? 0) === 503);
        }
        $offMap = $call('POST', '/api/ai-chat.php', ['message' => 'office ko location', 'lang' => 'ne'], $csrf);
        check('switch OFF: walocal still answers its own question (office_map)', ($offMap['json']['data']['local'] ?? '') === 'office_map');
        setS('ai_travel_guide_on', true);
        $on = $call('POST', '/api/ai-chat.php', ['message' => 'खाना कहाँ खाने?', 'lang' => 'ne'], $csrf);
        check('switch ON: 200, local travel_food, text + Google buttons', ($on['code'] ?? 0) === 200 && ($on['json']['data']['local'] ?? '') === 'travel_food'
            && str_contains((string) ($on['json']['data']['text'] ?? ''), 'ZZTEST Dhaba Halt') && count((array) ($on['json']['data']['actions'] ?? [])) >= 1);
        $on2 = $call('POST', '/api/ai-chat.php', ['message' => 'Nepalgunj ma ghumna kaha jane', 'lang' => 'ne'], $csrf);
        check('switch ON: sightseeing answered locally', ($on2['json']['data']['local'] ?? '') === 'travel_sight');
        $on3 = $call('POST', '/api/ai-chat.php', ['message' => 'what time does the bus leave', 'lang' => 'en'], $csrf);
        check('switch ON: a non-travel question is not a travel answer (falls through)', !str_starts_with((string) ($on3['json']['data']['local'] ?? ''), 'travel_'));
        $nav = $call('POST', '/api/ai-chat.php', ['message' => 'temple near me', 'lang' => 'en', 'src' => 'nav'], $csrf);
        check('switch ON: src=nav (SHARI NAV guide) is never answered here', !str_starts_with((string) ($nav['json']['data']['local'] ?? ''), 'travel_'));
        Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'ai_chat_web%'");
    }
    @unlink($jar);

    section('8. admin page renders (CLI include, read-only)');
    $src = (string) file_get_contents($W . '/admin/travel-places.php');
    check('admin page: dashboard.view to look, settings to save, CSRF on every form', str_contains($src, "admin_boot('dashboard.view')") && str_contains($src, 'Auth::canManageSettings()')
        && substr_count($src, 'Security::csrfField()') >= 3 && str_contains($src, 'Security::verifyCsrf()'));
    check('admin page: map link must be https, kinds limited', str_contains($src, "#^https://[^\\s<>\"\\']+\$#i") && str_contains($src, 'TravelHelp::KINDS'));
} finally {
    foreach ($haltIds as $id) {
        if ($id > 0) {
            Database::run('DELETE FROM route_halts WHERE id = :i', ['i' => $id]);
        }
    }
    foreach ($placeIds as $id) {
        if ($id > 0) {
            Database::run('DELETE FROM travel_guide_places WHERE id = :i', ['i' => $id]);
        }
    }
    foreach ($saved as $k => $row) {
        if ($row === null) {
            Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        } else {
            Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]);
        }
    }
    Settings::flush();
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
