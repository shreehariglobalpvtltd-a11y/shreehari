<?php
/**
 * crew1-contacts-test.php — bus staff phones at the top + a picture for every office (30 Nov 2026).
 *
 *  1. Migration upgrade-2026-11-30-crew1-bus-phones.sql runs twice; columns + settings rows.
 *  2. SiteFacts::realBusNumber(): only a real-looking registration.
 *  3. SiteFacts::busLines(): show_public + a phone, public_sort order, wa falls back to the phone,
 *     a typo is dropped, switch home_bus_lines_on = 0 -> []. facts.buses in all() and boot().
 *  4. PublicLayout::buses(), the /offices bus section, the WhatsApp bot directory (bus rows before office).
 *  5. Office picture chain: uploaded -> town place photo -> place satellite -> desk satellite,
 *     officePhotoKind, switch home_office_photo_fallback_on, a missing file never shows, coming soon never.
 *     An office with show_public = 1 and NO address still renders (map link, no crash).
 *  6. Pickup rows: photo + photoKind (place photo, stop satellite).
 *  7. LocationMaps desk / stop targets + "already made" skip (no tile download in tests).
 *  8. dropOldOfficePhoto() and ContentPages::upright().
 *  9. The pages: home #cpBuses (first block, cp1 only, 2 x 2, 44 px), labels, my-desk camera upload, counters, buses form.
 *
 *   php -c .claude/php-dev.ini tests/crew1-contacts-test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/counterdesk.php';
require_once INCLUDE_PATH . '/sitefacts.php';
require_once INCLUDE_PATH . '/companylocations.php';
require_once INCLUDE_PATH . '/publiclayout.php';
require_once INCLUDE_PATH . '/contentpages.php';
require_once INCLUDE_PATH . '/wadirectory.php';
require_once INCLUDE_PATH . '/locationmaps.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
echo "\n=== crew1 bus phones + office pictures ===\n\n";

$ROOT = dirname(__DIR__);
$keepKeys = ['home_bus_lines_on', 'home_office_photo_fallback_on', 'home_office_photo_on', 'home_pickup_maps_on'];
$keep = [];
foreach ($keepKeys as $k) {
    $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]);
}
$madeFiles = [];
$madeDirs  = [];
$madeKeys  = [];
$busIds    = [];
$placeIds  = [];
$deskCodes = ['CRT', 'CRN'];
$setKey = static function (string $k, string $v) use (&$madeKeys): void {
    Settings::set($k, $v, 'string', 'locations');
    $madeKeys[$k] = true;
    Settings::flush();
};
$touch = static function (string $rel) use ($ROOT, &$madeFiles, &$madeDirs): string {
    $dir = dirname($ROOT . '/' . $rel);
    if (!is_dir($dir)) {
        $parts = [];
        for ($d = $dir; !is_dir($d); $d = dirname($d)) { $parts[] = $d; }
        mkdir($dir, 0755, true);
        foreach ($parts as $p) { $madeDirs[] = $p; }
    }
    file_put_contents($ROOT . '/' . $rel, 'x');
    $madeFiles[] = $ROOT . '/' . $rel;
    return $rel;
};
$flushAll = static function (): void {
    Settings::flush(); CounterDesk::flush(); SiteFacts::flush();
};
$cleaned = false;
$cleanup = static function () use (&$cleaned, &$keep, &$madeFiles, &$madeDirs, &$madeKeys, &$busIds, &$placeIds, $deskCodes, $flushAll): void {
    if ($cleaned) { return; }
    $cleaned = true;
    foreach ($busIds as $id) { Database::run('DELETE FROM buses WHERE id = :i', ['i' => $id]); }
    foreach ($placeIds as $id) { Database::run('DELETE FROM company_locations WHERE id = :i', ['i' => $id]); }
    foreach ($deskCodes as $c) { Database::run('DELETE FROM counter_locations WHERE code = :c', ['c' => $c]); }
    foreach (array_keys($madeKeys) as $k) { Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]); }
    foreach ($keep as $k => $row) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        if ($row !== null) { Database::insert('settings', $row); }
    }
    foreach ($madeFiles as $f) { if (is_file($f)) { @unlink($f); } }
    foreach (array_unique($madeDirs) as $d) { if (is_dir($d) && count((array) scandir($d)) <= 2) { @rmdir($d); } }
    CounterDesk::syncSettingsMirror();
    $flushAll();
};
register_shutdown_function($cleanup);

/* ---------- 1. migration ---------- */
$sql = (string) file_get_contents($ROOT . '/database/upgrade-2026-11-30-crew1-bus-phones.sql');
$stmts = array_filter(array_map('trim', explode(';', (string) preg_replace('/^--.*$/m', '', $sql))), 'strlen');
$okMig = true;
try {
    foreach ([1, 2] as $_) { foreach ($stmts as $s) { Database::query($s); } }
} catch (Throwable $e) {
    $okMig = false;
    echo '    ' . $e->getMessage() . "\n";
}
check('migration runs twice', $okMig && count($stmts) === 2);
check('buses columns there', CounterDesk::hasColumn('buses', 'public_phone') && CounterDesk::hasColumn('buses', 'public_wa')
    && CounterDesk::hasColumn('buses', 'show_public') && CounterDesk::hasColumn('buses', 'public_sort'));
$r1 = Database::fetch("SELECT * FROM settings WHERE skey = 'home_bus_lines_on'");
$r2 = Database::fetch("SELECT * FROM settings WHERE skey = 'home_office_photo_fallback_on'");
check('setting home_bus_lines_on = 1, public', $r1 !== null && (string) $r1['svalue'] === '1' && (int) $r1['is_public'] === 1 && $r1['stype'] === 'bool');
check('setting home_office_photo_fallback_on = 1', $r2 !== null && (string) $r2['svalue'] === '1' && $r2['stype'] === 'bool');
check('migration: INSERT IGNORE + ADD COLUMN IF NOT EXISTS only (never overwrites)', !preg_match('/\b(UPDATE|DELETE|DROP|REPLACE)\b/i', (string) preg_replace('/^--.*$/m', '', $sql))
    && substr_count($sql, 'ADD COLUMN IF NOT EXISTS') === 5 && str_contains($sql, 'INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public)'));
foreach ($keepKeys as $k) { Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]); }   // defaults (ON)
$flushAll();

/* ---------- 2. bus number ---------- */
check('real registration kept: GJ-02-T-4127', SiteFacts::realBusNumber('GJ-02-T-4127') === 'GJ-02-T-4127');
check('real registration kept: Lu 1 Kha 1234 / लु १ ख १२३४', SiteFacts::realBusNumber('Lu 1 Kha 1234') === 'Lu 1 Kha 1234' && SiteFacts::realBusNumber('लु १ ख १२३४') === 'लु १ ख १२३४');
check('placeholders hidden: XXXX-02, BUS-04, TEST-1, XXXX-127A, 1234, empty',
    SiteFacts::realBusNumber('XXXX-02') === '' && SiteFacts::realBusNumber('BUS-04') === '' && SiteFacts::realBusNumber('TEST-1') === ''
    && SiteFacts::realBusNumber('XXXX-127A') === '' && SiteFacts::realBusNumber('1234') === '' && SiteFacts::realBusNumber('  ') === ''
    && SiteFacts::realBusNumber('Bus 03') === '');

/* ---------- 3. busLines ---------- */
Database::run("DELETE FROM buses WHERE bus_number LIKE 'CRW1-%'");
$mk = static function (string $num, string $name, array $extra) use (&$busIds): int {
    $id = Database::insert('buses', $extra + ['bus_number' => $num, 'bus_name' => $name, 'coach_type' => 'sleeper', 'total_seats' => 72,
        'seat_model' => '72-sleeper', 'floors' => 2, 'is_active' => 1]);
    $busIds[] = $id;
    return $id;
};
$mk('CRW1-A', 'Crew Test Karnali', ['public_phone' => '98765 43210', 'public_wa' => '', 'show_public' => 1, 'public_sort' => 2]);
$mk('CRW1-B', 'Crew Test Express', ['public_phone' => '+977 9812345678', 'public_wa' => '9822222222', 'show_public' => 1, 'public_sort' => 1]);
$mk('CRW1-C', 'Crew Test Hidden',  ['public_phone' => '9800000001', 'show_public' => 0, 'public_sort' => 0]);
$mk('CRW1-D', 'Crew Test Typo',    ['public_phone' => 'call office', 'show_public' => 1, 'public_sort' => 0]);
$mk('CRW1-E', 'Crew Test Off',     ['public_phone' => '9800000002', 'show_public' => 1, 'public_sort' => 0, 'is_active' => 0]);
$flushAll();
$lines = array_values(array_filter(SiteFacts::busLines(), static fn(array $b): bool => str_starts_with($b['name'], 'Crew Test')));
check('busLines: only shown + active + real phone (2 of 5)', count($lines) === 2, json_encode(array_column($lines, 'name')));
check('busLines: public_sort order (Express 1 before Karnali 2)', ($lines[0]['name'] ?? '') === 'Crew Test Express' && ($lines[1]['name'] ?? '') === 'Crew Test Karnali');
check('busLines: +977 typed -> tel 977…, own WhatsApp -> 91…', ($lines[0]['tel'] ?? '') === '9779812345678' && ($lines[0]['wa'] ?? '') === '919822222222');
check('busLines: no WhatsApp -> the phone itself', ($lines[1]['tel'] ?? '') === '919876543210' && ($lines[1]['wa'] ?? '') === '919876543210' && ($lines[1]['phone'] ?? '') === '98765 43210');
check('busLines: placeholder number hidden', ($lines[0]['number'] ?? 'x') === '' && array_keys($lines[0] ?? []) === ['code', 'name', 'number', 'phone', 'tel', 'wa']);
$all = SiteFacts::all();
check('facts: buses right after head, also in boot()', array_slice(array_keys($all), 0, 6) === ['v', 'brand', 'ceo', 'head', 'buses', 'offices']
    && isset(SiteFacts::boot()['buses']));

/* ---------- 4. public pages + bot ---------- */
$pb = array_values(array_filter(PublicLayout::buses(), static fn(array $b): bool => str_starts_with($b['name'], 'Crew Test')));
check('PublicLayout::buses(): tel: href + wa digits', count($pb) === 2 && $pb[0]['tel'] === 'tel:+9779812345678' && $pb[1]['wa'] === '919876543210');
$rm = new ReflectionMethod(ContentPages::class, 'busPhonesHtml');
$rm->setAccessible(true);
$html = (string) $rm->invoke(null, 'ne');
check('/offices: bus section with Call + WhatsApp + Nepali greeting', str_contains($html, 'id="bus-phones"') && str_contains($html, 'हाम्रा बसहरू')
    && str_contains($html, 'href="tel:+9779812345678"') && str_contains($html, 'https://wa.me/919822222222?text=') && str_contains($html, rawurlencode('नमस्ते')));
$cpSrc = (string) file_get_contents($ROOT . '/includes/contentpages.php');
check('/offices: bus section ABOVE the office grid', strpos($cpSrc, "self::busPhonesHtml(\$lang)\n            . '<section class=\"sec\"><div class=\"grid offices\">'") !== false);
$people = WaDirectory::people();
$keys = array_column($people, 'key');
$iBus = array_search('bus1', $keys, true);
$iOff = array_search('office', $keys, true);   // the first office row (the Nepal office of the team, else the company office)
check('WhatsApp bot: bus rows before the office row', $iBus !== false && $iOff !== false && $iBus < $iOff && in_array('bus2', $keys, true)
    && $people[$iBus]['roleNe'] === 'बस स्टाफ' && $people[$iBus]['name'] === 'Crew Test Express');
$plSrc = (string) file_get_contents($ROOT . '/includes/publiclayout.php');
check('footer: bus rows before office rows', ($a = strpos($plSrc, 'foreach (self::buses() as $b)')) !== false && ($b = strpos($plSrc, 'foreach (self::offices() as $o) {', (int) $a)) !== false && $b > $a);
Settings::set('home_bus_lines_on', '0', 'bool', 'general', true);
$flushAll();
check('switch home_bus_lines_on = 0 -> no bus lines', SiteFacts::busLines() === []);
Database::run("DELETE FROM settings WHERE skey = 'home_bus_lines_on'");
$flushAll();

/* ---------- 5. office pictures ---------- */
$h = static fn(): string => bin2hex(random_bytes(8));
$placeSat  = $touch('uploads/locations/sat-' . $h() . '.jpg');
$placeArea = $touch('uploads/locations/area-' . $h() . '.jpg');
$deskSat   = $touch('uploads/locations/sat-' . $h() . '.jpg');
$placePh   = $touch('uploads/locations/place-crw-' . substr($h(), 0, 8) . '.webp');
$ghostSat  = 'uploads/locations/sat-' . $h() . '.jpg';   // never written to disk

foreach ($deskCodes as $c) { Database::run('DELETE FROM counter_locations WHERE code = :c', ['c' => $c]); }
CounterDesk::save(['code' => 'CRT', 'name' => 'Crewtown — Test Desk', 'country' => 'IN', 'is_active' => 1, 'sort_order' => 990,
    'phone' => '+91 90000 00011', 'show_public' => 1, 'office_kind' => 'branch', 'public_status' => 'open', 'lat' => '22.300000', 'lng' => '73.180000']);
// a Baroda-like office: listed, NO address, no phone, no pin
CounterDesk::save(['code' => 'CRN', 'name' => 'Crewnagar', 'country' => 'IN', 'is_active' => 1, 'sort_order' => 991,
    'phone' => '', 'address' => '', 'show_public' => 1, 'office_kind' => 'branch', 'public_status' => 'open', 'map_url' => '']);
$flushAll();
$find = static function (string $code): ?array {
    foreach (CounterDesk::publicOffices() as $o) { if ($o['code'] === $code) { return $o; } }
    return null;
};
$o = $find('CRT');
check('no photo anywhere -> no picture', $o !== null && $o['officePhoto'] === '' && $o['officePhotoKind'] === '');

$setKey('locmap_desk_CRT', json_encode(['sat' => $deskSat, 'area' => $placeArea, 'at' => 'x']));
$flushAll();
$o = $find('CRT');
check('desk satellite (locmap_desk_CRT) -> satellite', $o !== null && $o['officePhoto'] === '/' . $deskSat && $o['officePhotoKind'] === 'satellite');

$placeIds[] = $pid = Database::insert('company_locations', ['name' => 'Crewtown Office — Test', 'kind' => 'office', 'town' => 'Crewtown',
    'map_url' => 'https://www.google.com/maps?q=22.3,73.18', 'show_public' => 1, 'sort_order' => 990, 'photos' => '[]', 'created_at' => date('Y-m-d H:i:s')]);
$setKey('locmap_' . $pid, json_encode(['sat' => $ghostSat, 'area' => $placeSat]));
$flushAll();
$o = $find('CRT');
check('place satellite beats desk satellite; a missing sat file falls to its area', $o !== null && $o['officePhoto'] === '/' . $placeSat && $o['officePhotoKind'] === 'satellite');

Database::update('company_locations', ['photos' => json_encode([$placePh])], 'id = :i', ['i' => $pid]);
$flushAll();
$o = $find('CRT');
check('town place photo -> photo', $o !== null && $o['officePhoto'] === '/' . $placePh && $o['officePhotoKind'] === 'photo');

Database::update('company_locations', ['show_public' => 0], 'id = :i', ['i' => $pid]);
$flushAll();
$o = $find('CRT');
check('a hidden place is never used (desk satellite again)', $o !== null && $o['officePhoto'] === '/' . $deskSat);
Database::update('company_locations', ['show_public' => 1], 'id = :i', ['i' => $pid]);

Database::update('counter_locations', ['office_photo' => 'uploads/locations/office-crt-1a2b3c4d.webp'], 'code = :c', ['c' => 'CRT']);
$flushAll();
$o = $find('CRT');
check('uploaded office photo wins -> photo', $o !== null && $o['officePhoto'] === '/uploads/locations/office-crt-1a2b3c4d.webp' && $o['officePhotoKind'] === 'photo');
Database::update('counter_locations', ['office_photo' => null], 'code = :c', ['c' => 'CRT']);

Settings::set('home_office_photo_fallback_on', '0', 'bool', 'general');
$flushAll();
$o = $find('CRT');
check('switch home_office_photo_fallback_on = 0 -> uploaded only (none)', $o !== null && $o['officePhoto'] === '' && $o['officePhotoKind'] === '');
Database::run("DELETE FROM settings WHERE skey = 'home_office_photo_fallback_on'");

Database::update('counter_locations', ['public_status' => 'coming_soon'], 'code = :c', ['c' => 'CRT']);
$flushAll();
$o = $find('CRT');
check('a coming-soon office never shows a picture', $o !== null && $o['officePhoto'] === '');
Database::update('counter_locations', ['public_status' => 'open'], 'code = :c', ['c' => 'CRT']);
$flushAll();

check('officePictureForTown(Crewtown) = the office card picture', CounterDesk::officePictureForTown('Crewtown') === ['/' . $placePh, 'photo']
    && CounterDesk::officePictureForTown('Nowhere') === ['', '']);
check('savedSatellite(): bad key / outside file name refused', CounterDesk::savedSatellite('settings_x') === '' && CounterDesk::savedSatellite('locmap_../x') === '');
$setKey('locmap_stop_999999', json_encode(['sat' => 'uploads/locations/../../config/config.local.php']));
check('savedSatellite(): a path outside sat-/area-<hex>.jpg is refused', CounterDesk::savedSatellite('locmap_stop_999999') === '');

$n = $find('CRN');
check('office with show_public = 1 and no address still listed', $n !== null && $n['address'] === '' && $n['status'] === 'open');
check('… with a map search link and no picture', $n !== null && str_starts_with($n['mapUrl'], 'https://www.google.com/maps/search/?api=1&query=') && $n['officePhoto'] === '');
check('PublicLayout passes officePhotoKind (satellite | photo only)', str_contains($plSrc, "'officePhotoKind' => (\$o['officePhotoKind'] ?? '') === 'satellite' ? 'satellite' : 'photo'"));
check('/offices card: satellite label on the picture', str_contains($cpSrc, "स्याटेलाइट तस्बिर · Satellite view") && str_contains($cpSrc, '.off-sat{'));

/* ---------- 6. pickup rows ---------- */
$flushAll();
$rows = SiteFacts::pickupPlaces();
$mine = array_values(array_filter($rows, static fn(array $r): bool => $r['name'] === 'Crewtown Office — Test'));
check('pickup: company place photo + photoKind', count($mine) === 1 && $mine[0]['photo'] === '/' . $placePh && $mine[0]['photoKind'] === 'photo');
check('pickup: every row has photo + photoKind keys', $rows !== [] && array_filter($rows, static fn(array $r): bool => !array_key_exists('photo', $r) || !array_key_exists('photoKind', $r)) === []);
$stops = LocationMaps::stopTargets();
$stopSat = $touch('uploads/locations/sat-' . $h() . '.jpg');
$preStop = [];
foreach ($stops as $t) {
    $preStop[$t['key']] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $t['key']]);
    $setKey($t['key'], json_encode(['sat' => $stopSat, 'll' => '0,0']));
}
$flushAll();
$stopRows = array_values(array_filter(SiteFacts::pickupPlaces(), static fn(array $r): bool => str_starts_with($r['map'], 'https://www.google.com/maps/search/')));
check('pickup: route stops carry their own satellite view', $stopRows !== [] && array_filter($stopRows, static fn(array $r): bool => $r['photo'] !== '/' . $stopSat || $r['photoKind'] !== 'satellite') === [],
    count($stopRows) . ' stop rows');
foreach ($preStop as $k => $row) {
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
    unset($madeKeys[$k]);
    if ($row !== null) { Database::insert('settings', $row); }
}
Settings::set('home_office_photo_fallback_on', '0', 'bool', 'general');
$flushAll();
$off = array_filter(SiteFacts::pickupPlaces(), static fn(array $r): bool => $r['photo'] !== '');
check('pickup: switch home_office_photo_fallback_on = 0 -> no pictures', $off === []);
Database::run("DELETE FROM settings WHERE skey = 'home_office_photo_fallback_on'");
$flushAll();

/* ---------- 7. LocationMaps desk / stop targets (no download) ---------- */
$calls = 0;
LocationMaps::$fetch = static function (string $url) use (&$calls): ?string { $calls++; throw new RuntimeException('no network in tests'); };
$dt = LocationMaps::deskTargets('CRT');
check('deskTargets: own lat/lng, key locmap_desk_CRT', count($dt) === 1 && $dt[0]['key'] === 'locmap_desk_CRT' && $dt[0]['at'] === ['lat' => 22.3, 'lng' => 73.18]
    && $dt[0]['names']['en'] === 'Crewtown');
Database::update('counter_locations', ['lat' => null, 'lng' => null, 'map_url' => 'https://www.google.com/maps/place/x/@21.1,72.8,17z/data=!3d21.170001!4d72.831002'], 'code = :c', ['c' => 'CRT']);
$flushAll();
$dt = LocationMaps::deskTargets('CRT');
check('deskTargets: no lat/lng -> the pin in the map link', count($dt) === 1 && $dt[0]['at'] === ['lat' => 21.170001, 'lng' => 72.831002]);
$cn = LocationMaps::deskTargets('CRN');
check('deskTargets: no pin -> at null (never invented)', count($cn) === 1 && $cn[0]['at'] === null);
$lines = LocationMaps::buildDesks('CRN');
check('buildDesks: no pin -> asks for a map link, no download', count($lines) === 1 && str_starts_with($lines[0], '✍️') && $calls === 0);
$setKey('locmap_desk_CRT', json_encode(['sat' => $deskSat, 'area' => $placeArea, 'll' => '21.170001,72.831002']));
check('freshFor: same pin + files on disk', LocationMaps::freshFor('locmap_desk_CRT', ['lat' => 21.170001, 'lng' => 72.831002], ['sat', 'area']));
check('freshFor: moved pin -> rebuild', !LocationMaps::freshFor('locmap_desk_CRT', ['lat' => 21.2, 'lng' => 72.831002], ['sat', 'area']));
$lines = LocationMaps::buildDesks('CRT');
check('buildDesks: an unchanged pin is skipped (no tile download)', count($lines) === 1 && str_starts_with($lines[0], '✔️') && $calls === 0, $lines[0] ?? '');
$lines = LocationMaps::buildDesks('CRT', true);
check('buildDesks --force: tries to build (fetch hook hit), error reported, never thrown', count($lines) === 1 && (str_starts_with($lines[0], '⚠️') || str_starts_with($lines[0], '✅')), $lines[0] ?? '');
check('stopTargets: active boarding stops of active routes, key locmap_stop_<id>', $stops !== [] && array_filter($stops, static fn(array $t): bool => $t['key'] !== 'locmap_stop_' . $t['id']) === []
    && count(array_unique(array_column($stops, 'id'))) === count($stops));
LocationMaps::$fetch = null;
$tool = (string) file_get_contents($ROOT . '/tools/build-location-maps.php');
$adm  = (string) file_get_contents($ROOT . '/admin/locations.php');
check('CLI + admin "maps" action run desks + stops', str_contains($tool, '--desks') && str_contains($tool, '--stops') && str_contains($tool, 'LocationMaps::buildDesks(')
    && str_contains($adm, 'LocationMaps::buildDesks(), LocationMaps::buildStops()'));

/* ---------- 8. old photo delete + EXIF ---------- */
$oldPh = $touch('uploads/locations/office-crt-' . substr($h(), 0, 8) . '.webp');
check('dropOldOfficePhoto: refuses a non office-* file', CounterDesk::dropOldOfficePhoto($placePh, '') === false && is_file($ROOT . '/' . $placePh));
Database::update('counter_locations', ['office_photo' => $oldPh], 'code = :c', ['c' => 'CRN']);
check('dropOldOfficePhoto: keeps a file another desk still uses', CounterDesk::dropOldOfficePhoto($oldPh, 'uploads/locations/office-crt-new.webp') === false && is_file($ROOT . '/' . $oldPh));
Database::update('counter_locations', ['office_photo' => null], 'code = :c', ['c' => 'CRN']);
check('dropOldOfficePhoto: same file as the new one is kept', CounterDesk::dropOldOfficePhoto($oldPh, $oldPh) === false && is_file($ROOT . '/' . $oldPh));
check('dropOldOfficePhoto: the replaced file is deleted', CounterDesk::dropOldOfficePhoto($oldPh, 'uploads/locations/office-crt-new.webp') === true && !is_file($ROOT . '/' . $oldPh));
$im = imagecreatetruecolor(40, 20);
$png = $ROOT . '/' . $touch('uploads/locations/exif-test.png');
$r = ContentPages::upright($im, $png, 'image/png');
check('upright(): a PNG is left as it is', imagesx($r) === 40 && imagesy($r) === 20);
if (function_exists('exif_read_data')) {
    // a JPEG with an EXIF Orientation = 6 (turn 90° clockwise) segment
    ob_start(); imagejpeg(imagecreatetruecolor(40, 20)); $jpg = (string) ob_get_clean();
    $tiff = "II*\x00" . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, 6, 0) . pack('V', 0);
    $app1 = "Exif\x00\x00" . $tiff;
    $jpg = substr($jpg, 0, 2) . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpg, 2);
    $jf = $touch('uploads/locations/exif-test.jpg');
    file_put_contents($ROOT . '/' . $jf, $jpg);
    $r = ContentPages::upright(imagecreatefromstring($jpg), $ROOT . '/' . $jf, 'image/jpeg');
    check('upright(): EXIF 6 portrait photo turned upright', imagesx($r) === 20 && imagesy($r) === 40);
} else {
    check('upright(): no exif extension here -> picture unchanged (server has it)', imagesx(ContentPages::upright(imagecreatetruecolor(40, 20), $png, 'image/jpeg')) === 40);
}
check('saveUpload() calls upright() before the resize', ($p1 = strpos($cpSrc, 'self::upright($src, (string) $f[\'tmp_name\'], $mime)')) !== false
    && $p1 < (int) strpos($cpSrc, '$scale = min(1.0, 1400 / max(1, $w));'));

/* ---------- 9. the pages ---------- */
$tpl = (string) file_get_contents($ROOT . '/app.template.html');
/* sp3 (5 Dec 2026): the cp1 customer-home script moved from the template to assets/js/42-cphome.js */
$cph = (string) file_get_contents($ROOT . '/assets/js/42-cphome.js');
$tpl .= "
" . $cph;
check('home: #cpBuses in the cp1 allow-list', str_contains($tpl, ':not(#rtBox):not(#cpBuses):not(#cpOffices)'));
check('home: #cpBuses is the first block (order -3, above hero3d -2 / booking -1)', str_contains($tpl, 'html.cp1 body #view-home > #cpBuses{order:-3 !important}'));
check('home: hidden on the old (non-cp1) home and when [hidden]', str_contains($tpl, 'html:not(.cp1) #cpBuses,#cpBuses[hidden]{display:none !important}'));
check('home: section + title + "office numbers below" link', str_contains($tpl, '<section class="container cp-sec" id="cpBuses" aria-labelledby="cpBusTitle" hidden>')
    && str_contains($tpl, 'हाम्रा बसहरू · Our buses - call the bus staff') && str_contains($tpl, 'कार्यालय नम्बर तल · Office numbers below')
    && str_contains($tpl, "D.getElementById('cpOffices'); if (o && o.scrollIntoView)"));
check('home: 2 x 2 on phones, 44 px taps', str_contains($tpl, '.cp-bus{display:grid;grid-template-columns:repeat(2,minmax(0,1fr))') && str_contains($tpl, '.cp-btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:44px')
    && str_contains($tpl, '.cp-bus .acts .cp-btn{flex:1 1 auto;min-width:44px'));
check('home: buses() drawn on boot and on a language switch', str_contains($tpl, 'buses(F); fares(F); offices(F); loadAgents();') && str_contains($tpl, 'buses(F); fares(F); offices(F); drawAgents();'));
check('home: Call + WhatsApp with a Nepali greeting, switch home_bus_lines_on', str_contains($tpl, "href=\"tel:+' + esc(tel)") && str_contains($tpl, 'नमस्ते {B} बस स्टाफ')
    && str_contains($tpl, "sOn('home_bus_lines_on')"));
check('home: satellite label on office card + pickup thumb 56x42', str_contains($tpl, "o.officePhotoKind === 'satellite'") && str_contains($tpl, '🛰️ स्याटेलाइट तस्बिर · Satellite view')
    && str_contains($tpl, 'class="cp-pkph"') && str_contains($tpl, 'width="56" height="42"') && str_contains($tpl, '.cp-picks .cp-pkph{display:block;width:56px;height:42px'));
// the cp1 script still parses (node, when available)
if (true) {
    $js = str_contains($cph, 'function buses(F)') ? $cph : '';
    $node = trim((string) @shell_exec(stripos(PHP_OS, 'WIN') === 0 ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));
    if ($js !== '' && $node !== '') {
        $tmp = tempnam(sys_get_temp_dir(), 'crew1') . '.js';
        file_put_contents($tmp, $js);
        exec('node --check ' . escapeshellarg($tmp) . ' 2>&1', $outN, $rc);
        @unlink($tmp);
        check('home: the cp1 script parses (node --check)', $rc === 0, implode(' ', array_slice($outN, 0, 3)));
    } else {
        check('home: cp1 script found', $js !== '');
    }
}
$md = (string) file_get_contents($ROOT . '/admin/my-desk.php');
check('my-desk: camera + gallery, multipart, client shrink to 1600 px JPEG', str_contains($md, 'capture="environment"') && str_contains($md, 'फोटो खिच्नुहोस् · Take photo')
    && str_contains($md, '🖼️ Gallery') && str_contains($md, 'enctype="multipart/form-data"') && str_contains($md, '1600 / Math.max(w, h, 1)') && str_contains($md, "'image/jpeg', 0.85"));
check('my-desk: saveUpload office-<code>, old file deleted, audited', str_contains($md, "ContentPages::saveUpload(\$up, 'locations', 'office-' . strtolower(\$code))")
    && str_contains($md, 'CounterDesk::dropOldOfficePhoto(') && str_contains($md, "'map_url', 'office_photo']"));
$ct = (string) file_get_contents($ROOT . '/admin/counters.php');
check('counters: camera box + old file deleted', str_contains($ct, 'name="office_photo_cam"') && str_contains($ct, 'capture="environment"') && str_contains($ct, 'CounterDesk::dropOldOfficePhoto('));
$bs = (string) file_get_contents($ROOT . '/admin/buses.php');
check('buses form: phone / WhatsApp / show / sort, guarded by hasColumn', str_contains($bs, 'बस फोन · Bus phone (customers see it)') && str_contains($bs, 'वेबसाइटमा देखाउने · Show on website')
    && str_contains($bs, 'name="public_wa"') && str_contains($bs, 'name="public_sort"') && str_contains($bs, "CounterDesk::hasColumn('buses', 'public_phone')")
    && str_contains($bs, "\$upd['show_public']"));

$cleanup();
echo "\n  $PASS passed, $FAIL failed\n\n";
exit($FAIL === 0 ? 0 : 1);
