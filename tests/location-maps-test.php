<?php
/**
 * location-maps-test.php - satellite / road pictures of our places and the
 * Nepali road guide (21-22 Nov 2026).
 *
 * 30 Nov 2026 (Map Wave 0 + crew1 merge): owner decision pending on the
 * satellite imagery, so BOTH states of map_satellite_on are tested:
 *   1 (no row, the default) = the pictures as before (close / area / road /
 *     approach, desks and stops), the road from OUR engine (stub here);
 *   0 = no tile is asked for, no picture made or linked - the pin and the
 *     Nepali guide (km, minutes) only; old picture names kept for 1 again.
 * No network: tiles and the road come from stubs. Rows and settings are put
 * back (shari_test is shared).
 *
 *   php -c .claude/php-dev.ini tests/location-maps-test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/locationmaps.php';
require_once INCLUDE_PATH . '/counterdesk.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
echo "\n=== Location maps ===\n\n";

/* the switch row is put back exactly as it was */
$keepSatSetting = Database::fetch("SELECT skey, svalue, stype, sgroup, is_public FROM settings WHERE skey = 'map_satellite_on'");
$satSwitch = static function (?bool $on): void {
    Database::run("DELETE FROM settings WHERE skey = 'map_satellite_on'");
    if ($on !== null) {
        Settings::set('map_satellite_on', $on, 'bool', 'test');
    }
    Settings::flush();
};
$satSwitch(null);
$madeFiles = [];
$t0 = time();

$chiloda = 'https://www.google.com/maps/place/4M5G%2BMX7,+GIDC+Naroda,+Ahmedabad,+Gujarat+382330,+India/@23.1091625,72.6774219,17z/data=!3m1!4b1!4m5!3m4!1s0x395e80dc1e44a2f1:0x8d59275391abf8cc!8m2!3d23.1091625!4d72.6774219?entry=ttu';
$c = LocationMaps::coords($chiloda);
check("owner's Chiloda link gives the pin", $c !== null && abs($c['lat'] - 23.1091625) < 1e-6 && abs($c['lng'] - 72.6774219) < 1e-6, (string) json_encode($c));
check('?q=lat,lng link', LocationMaps::coords('https://www.google.com/maps?q=28.071306,81.632472') === ['lat' => 28.071306, 'lng' => 81.632472]);
check('!3d!4d wins over the @ camera', LocationMaps::coords('https://www.google.com/maps/place/x/@1.5,2.5,17z/data=!3d10.25!4d20.75') === ['lat' => 10.25, 'lng' => 20.75]);
check('a link with no pin = null (never invented)', LocationMaps::coords('https://maps.app.goo.gl/abcdEF') === null);
check('latin() keeps ASCII only', LocationMaps::latin('S Hari Parking — नाना चिलोडा') === 'S Hari Parking -');
check('nd(): Nepali digits', LocationMaps::nd('9.9') === '९.९');
check('no switch row = satellite ON (today\'s behaviour, owner decision pending)', LocationMaps::satelliteOn());

// a noisy tile (a flat one compresses below Esri's "no data" size and would count as missing)
$tile = (static function (): string { $t = imagecreatetruecolor(256, 256); mt_srand(7); for ($i = 0; $i < 4000; $i++) { imagesetpixel($t, mt_rand(0, 255), mt_rand(0, 255), imagecolorallocate($t, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255))); } ob_start(); imagepng($t); return (string) ob_get_clean(); })();
$blank = (static function (): string { $t = imagecreatetruecolor(256, 256); imagefill($t, 0, 0, imagecolorallocate($t, 200, 200, 200)); ob_start(); imagejpeg($t); return (string) ob_get_clean(); })();
check('stub tile is bigger than a "no data" tile', strlen($tile) > 3000 && strlen($blank) < 3000, strlen($tile) . ' / ' . strlen($blank));
$urls = [];
LocationMaps::$fetch = static function (string $u) use ($tile, &$urls): ?string { $urls[] = $u; return $tile; };
LocationMaps::$router = static fn(array $s): array => ['ok' => true, 'routerKm' => 7.5, 'seconds' => 1080,
    'pts' => [[$s[0]['lat'], $s[0]['lng']], [($s[0]['lat'] + $s[1]['lat']) / 2, $s[0]['lng']], [$s[1]['lat'], $s[1]['lng']]],
    'maneuvers' => [
        ['type' => 2, 'length' => 0.08, 'street_names' => ['Bus Park Road'], 'begin_shape_index' => 0],
        ['type' => 15, 'length' => 5.2, 'street_names' => ['NH58', 'Ratna Rajmarg'], 'begin_shape_index' => 1],
        ['type' => 10, 'length' => 0.07, 'begin_shape_index' => 2],
        ['type' => 5, 'length' => 0, 'begin_shape_index' => 2]]];

$g = LocationMaps::guide([
        ['type' => 2, 'length' => 0.08, 'street_names' => ['Bus Park Road'], 'begin_shape_index' => 0],
        ['type' => 15, 'length' => 0.74, 'street_names' => ['NH58', 'Ratna Rajmarg'], 'begin_shape_index' => 1],
        ['type' => 26, 'length' => 0.01, 'roundabout_exit_count' => 2, 'begin_shape_index' => 2],
        ['type' => 27, 'length' => 0.97, 'street_names' => ['NH58'], 'begin_shape_index' => 3],
        ['type' => 15, 'length' => 2.54, 'street_names' => ['NH927'], 'begin_shape_index' => 5],
        ['type' => 5, 'length' => 0, 'begin_shape_index' => 6]],
    [[28.07, 81.63], [28.06, 81.62], [28.05, 81.61], [28.04, 81.60], [LocationMaps::BORDER['lat'], LocationMaps::BORDER['lng']], [28.01, 81.59], [27.9997, 81.5867]],
    'रुपैडिहा पार्किङ', 'Rupaidiha parking');
$gt = implode("\n", array_column($g, 'ne'));
check('guide: Nepali turn words + road names', str_contains($gt, 'बायाँ मोडिनुहोस्') && str_contains($gt, 'रत्न राजमार्ग'), $gt);
check('guide: roundabout exit in Nepali digits', str_contains($gt, '२ औं निकास'), $gt);
check('guide: border crossing step added', str_contains($gt, 'बोर्डर') && str_contains(implode(' ', array_column($g, 'en')), 'border'));
$last = $g[count($g) - 1]['ne'];
check('guide: arrives on the right', str_contains($last, 'आइपुग्यो') && str_contains($last, 'दायाँ'), $last);
check('guide: km in Nepali digits', str_contains($gt, '२.५ कि.मि.'));

/* =====================================================================
 *  map_satellite_on = 1 (the default): the pictures, exactly as before
 * ===================================================================== */
echo "\n-- map_satellite_on = 1 (default): satellite pictures --\n";
$sat = LocationMaps::satellite($c, 'S Hari Parking - Nana Chiloda');
$madeFiles[] = $sat;
check('close picture saved as a hashed jpg', (bool) preg_match('#^uploads/locations/sat-[0-9a-f]{16}\.jpg$#', $sat) && is_file(ROOT_PATH . '/' . $sat), $sat);
check('close view asks Esri for zoom 19 first', $urls !== [] && str_contains($urls[0], 'World_Imagery/MapServer/tile/19/'), (string) ($urls[0] ?? ''));
$sz = getimagesize(ROOT_PATH . '/' . $sat);
check('close picture is 1200x900', $sz !== false && $sz[0] === 1200 && $sz[1] === 900);
check('same picture = same file (no duplicates)', LocationMaps::satellite($c, 'S Hari Parking - Nana Chiloda') === $sat);

// where Esri has no zoom-19 imagery, the close view falls back to zoom 18 drawn larger
$urls = [];
LocationMaps::$fetch = static function (string $u) use ($tile, $blank, &$urls): ?string { $urls[] = $u; return str_contains($u, '/tile/19/') ? $blank : $tile; };
$sat18 = LocationMaps::closeView($c, ['ne' => '', 'en' => 'Fallback test']);
$madeFiles[] = $sat18;
check('no zoom-19 imagery -> zoom 18 used', (bool) array_filter($urls, static fn($u) => str_contains($u, '/tile/18/')) && is_file(ROOT_PATH . '/' . $sat18));
$s18 = getimagesize(ROOT_PATH . '/' . $sat18);
check('fallback picture still 1200x900', $s18 !== false && $s18[0] === 1200 && $s18[1] === 900);
LocationMaps::$fetch = static function (string $u) use ($tile, &$urls): ?string { $urls[] = $u; return $tile; };

$area = LocationMaps::areaView($c, ['ne' => 'चिलोडा', 'en' => 'Chiloda']);
$madeFiles[] = $area;
check('area view saved', str_starts_with($area, 'uploads/locations/area-') && is_file(ROOT_PATH . '/' . $area), $area);

$r = LocationMaps::route(['lat' => 28.071306, 'lng' => 81.632472], LocationMaps::BORDER, 'Nepalgunj office', 'Rupaidiha border');
$madeFiles[] = $r['file'];
check('road picture saved with km', str_starts_with($r['file'], 'uploads/locations/route-') && $r['km'] === 7.5, (string) json_encode($r));
$rd = LocationMaps::road(['lat' => 28.071306, 'lng' => 81.632472], ['lat' => 27.9996732, 'lng' => 81.5867382], ['ne' => 'नेपालगञ्ज कार्यालय', 'en' => 'Nepalgunj office'], ['ne' => 'रुपैडिहा पार्किङ', 'en' => 'Rupaidiha parking']);
$madeFiles[] = $rd['route'];
$madeFiles[] = $rd['approach'];
check('road: overview + approach + guide + minutes', is_file(ROOT_PATH . '/' . $rd['route']) && str_starts_with($rd['approach'], 'uploads/locations/approach-') && count($rd['guide']) >= 3 && $rd['min'] === 18, (string) json_encode(['min' => $rd['min'], 'n' => count($rd['guide'])]));
$rs = getimagesize(ROOT_PATH . '/' . $rd['route']);
check('road picture is 1600x1150 (map + guide panel)', $rs !== false && $rs[0] === 1600 && $rs[1] === 1150);
$lmOn = ['sat' => $sat, 'route' => $rd['route'], 'km' => 7.5, 'min' => 18, 'guide' => $rd['guide']];
$h = LocationMaps::html($lmOn, 'ne');
check('switch 1: the page shows the pictures with Save links + the guide', str_contains($h, '<img src="/' . $sat . '"') && str_contains($h, '/' . $rd['route'])
    && str_contains($h, 'lm-guide') && str_contains($h, ' download>'), substr($h, 0, 200));
check('switch 1: km / minutes on the road picture caption (the guide heading stays as before)', str_contains($h, '७.५ कि.मि.')
    && str_contains($h, 'बाटो — चरण चरण (नेपालगञ्ज कार्यालयबाट)</summary>'));
check('switch 1: pic() shows a picture on disk; a bad name never', LocationMaps::pic($lmOn, 'sat') === $sat && LocationMaps::pic(['sat' => '../config/x.jpg'], 'sat') === '');

/* =====================================================================
 *  map_satellite_on = 0: Map Wave 0's no-imagery mode
 * ===================================================================== */
echo "\n-- map_satellite_on = 0: no imagery, the guide only --\n";
$satSwitch(false);
$urls = [];
check('switch 0 is read', !LocationMaps::satelliteOn());
$picsBefore = LocationMaps::storedPictures();
$rd0 = LocationMaps::road(['lat' => 28.071306, 'lng' => 81.632472], ['lat' => 27.9996732, 'lng' => 81.5867382], ['ne' => 'नेपालगञ्ज कार्यालय', 'en' => 'Nepalgunj office'], ['ne' => 'रुपैडिहा पार्किङ', 'en' => 'Rupaidiha parking']);
check('switch 0: road = km + minutes + Nepali guide, no picture', $rd0['km'] === 7.5 && $rd0['min'] === 18 && count($rd0['guide']) >= 3
    && !isset($rd0['route']) && !isset($rd0['approach']) && !isset($rd0['file']), (string) json_encode(array_keys($rd0)));
$thrown = '';
try { LocationMaps::closeView($c, ['ne' => '', 'en' => 'x']); } catch (RuntimeException $e) { $thrown = $e->getMessage(); }
check('switch 0: a direct picture call refuses before any download', str_contains($thrown, 'map_satellite_on = 0') && $urls === [], $thrown);
check('switch 0: route() (old callers) answers no file', LocationMaps::route(['lat' => 28.07, 'lng' => 81.63], LocationMaps::BORDER, 'A', 'B')['file'] === '');
$h0 = LocationMaps::html($lmOn, 'ne');
check('switch 0: the page shows the guide with km and minutes, and no picture link', str_contains($h0, 'lm-guide') && str_contains($h0, '७.५ कि.मि.') && str_contains($h0, '१८ मिनेट')
    && !str_contains($h0, '<img') && !str_contains($h0, '/uploads/locations/'), $h0);
$h0en = LocationMaps::html($lmOn, 'en');
check('switch 0: the English page adds km / min to the guide heading', str_contains($h0en, 'Directions, step by step (7.5 km, ~18 min)'), $h0en);
check('switch 0: pic() answers nothing, even for a file on disk', LocationMaps::pic($lmOn, 'sat') === '' && LocationMaps::pic($lmOn, 'route') === '');
check('switch 0: desks and stops make nothing (one line each, no download)', LocationMaps::buildDesks() === ['⏸️ Ticket desks: satellite pictures are switched off (map_satellite_on = 0) - nothing made']
    && str_contains(implode('', LocationMaps::buildStops()), 'switched off') && $urls === []);

// crew1's office cards / pickup thumbnails read the same switch
Database::run("DELETE FROM settings WHERE skey = 'locmap_stop_999998'");
Settings::set('locmap_stop_999998', (string) json_encode(['sat' => $sat]), 'string', 'locations');
Settings::flush();
check('switch 0: CounterDesk::savedSatellite (office card / pickup fallback) shows none', CounterDesk::savedSatellite('locmap_stop_999998') === '');
$satSwitch(true);
check('switch 1 again: the same row shows its satellite view', CounterDesk::savedSatellite('locmap_stop_999998') === $sat);
$satSwitch(false);
Database::run("DELETE FROM settings WHERE skey = 'locmap_stop_999998'");
Settings::flush();

// buildAll on the real table; rows and settings put back afterwards
CompanyLocations::ensure();
$rows = Database::fetchAll('SELECT id, map_url, kind FROM company_locations');
$keep = Database::fetchAll("SELECT skey, svalue FROM settings WHERE skey LIKE 'locmap\\_%'");
try {
    $office = LocationMaps::nepalOffice();
    check('the Nepalgunj office row is found', $office !== null);
    $park = Database::fetch("SELECT id FROM company_locations WHERE town = 'Chiloda' LIMIT 1");
    if ($park !== null) {
        Database::run('UPDATE company_locations SET map_url = :m WHERE id = :i', ['m' => $chiloda, 'i' => $park['id']]);
    }
    $rp = Database::fetch("SELECT id FROM company_locations WHERE town = 'Rupaidiha' AND kind IN ('parking', 'pickup') ORDER BY sort_order LIMIT 1");
    if ($rp !== null) {
        Database::run('UPDATE company_locations SET map_url = NULL WHERE town = :t', ['t' => 'Rupaidiha']);
    }

    /* ---- switch 0 ---- */
    $oldPics = static function (array $row): array {
        return array_filter(array_intersect_key($row, array_flip(['sat', 'area', 'route', 'approach'])),
            static fn ($f): bool => is_string($f) && preg_match(LocationMaps::PICTURE_RE, $f) === 1);
    };
    $before = [];
    foreach (CompanyLocations::all() as $pl) {
        $before[(int) $pl['id']] = $oldPics(LocationMaps::saved((int) $pl['id']));
    }
    $urls = [];
    $lines = LocationMaps::buildAll();
    $all = implode("\n", $lines);
    check('switch 0: buildAll reports each place', count($lines) >= 3, $all);
    check('switch 0: buildAll made no picture file and asked for no tile', LocationMaps::storedPictures() === $picsBefore && $urls === []);
    if ($park !== null) {
        $s = LocationMaps::saved((int) $park['id']);
        check('switch 0: Chiloda pin checked and saved, no new picture name', ($s['pin'] ?? null) === [23.109163, 72.677422] && $oldPics($s) === ($before[(int) $park['id']] ?? []), (string) json_encode($s));
        check('switch 0: Chiloda gets no NPJ road (not in Rupaidiha)', empty($s['guide']));
    }
    check('a place with no pin is named, not guessed', str_contains($all, 'no pin'), $all);
    if ($office !== null) {
        $s = LocationMaps::saved((int) $office['id']);
        check('switch 0: Nepalgunj office -> Rupaidiha border guide while no Rupaidiha pin', !empty($s['guide']) && str_contains((string) ($s['to'] ?? ''), 'border')
            && $oldPics($s) === ($before[(int) $office['id']] ?? []), (string) json_encode($s, JSON_UNESCAPED_UNICODE));
        // a row made while the switch was 1 keeps naming its picture only while the pin is the same
        $oid = (int) $office['id'];
        Settings::set('locmap_' . $oid, (string) json_encode(['sat' => $sat, 'route' => 'not-a-picture.png']), 'string', 'locations');
        Settings::flush();
        LocationMaps::buildAll($oid);
        $s = LocationMaps::saved($oid);
        check('switch 0: an older row keeps its picture name for switch 1, a bad name is dropped', ($s['sat'] ?? '') === $sat && !isset($s['route']), (string) json_encode(array_keys($s)));
        check('...and it is not shown while the switch is 0', LocationMaps::pic($s, 'sat') === '');
        $satSwitch(true);
        check('...and shown again at once with switch 1 (no rebuild needed)', LocationMaps::pic($s, 'sat') === $sat);
        $satSwitch(false);
        $s['pin'] = [1.0, 2.0];
        Settings::set('locmap_' . $oid, (string) json_encode($s), 'string', 'locations');
        Settings::flush();
        LocationMaps::buildAll($oid);
        check('switch 0: a moved pin drops the old picture name', !isset(LocationMaps::saved($oid)['sat']));

        /* review (30 Nov): every live row was made by crew1 and has no 'pin'. A changed map link
           (admin save -> buildAll($id, true)) must drop its pictures, else switch 1 shows the OLD spot */
        $putRow = static function (int $id, array $row): void {
            Settings::set('locmap_' . $id, (string) json_encode($row, JSON_UNESCAPED_SLASHES), 'string', 'locations');
            Settings::flush();
        };
        $legacy = ['sat' => $sat, 'area' => $area, 'route' => $rd['route'], 'approach' => $rd['approach'], 'km' => 7.5, 'at' => '2026-11-29 10:00'];
        $putRow($oid, $legacy);
        LocationMaps::buildAll($oid, true);
        $s = LocationMaps::saved($oid);
        $satSwitch(true);
        check('switch 0: a row with no saved pin whose map link changed drops every old picture - switch 1 then shows none',
            self_pics($s) === [] && LocationMaps::pic($s, 'sat') === '' && LocationMaps::pic($s, 'route') === '' && isset($s['pin']), (string) json_encode(array_keys($s)));
        $satSwitch(false);
        $putRow($oid, $legacy);
        LocationMaps::buildAll($oid);
        $s = LocationMaps::saved($oid);
        check('...the same row on "Make all" (no move known) keeps all four for switch 1', count(self_pics($s)) === 4, (string) json_encode(array_keys($s)));

        /* road / approach show the road between TWO pins: kept only while both ends are the same (row key 'road') */
        $ends = [$s['pin'], [round(LocationMaps::BORDER['lat'], 6), round(LocationMaps::BORDER['lng'], 6)]];
        $putRow($oid, ['road' => [[1.0, 2.0], [3.0, 4.0]]] + $s);
        LocationMaps::buildAll($oid);
        $s2 = LocationMaps::saved($oid);
        check('switch 0: a road end moved since the road pictures were drawn - route / approach dropped, close / area kept (own pin same)',
            !isset($s2['route']) && !isset($s2['approach']) && !isset($s2['road']) && ($s2['sat'] ?? '') === $sat && ($s2['area'] ?? '') === $area, (string) json_encode(array_keys($s2)));
        $putRow($oid, ['road' => $ends, 'route' => $rd['route'], 'approach' => $rd['approach']] + $s2);
        LocationMaps::buildAll($oid);
        $s3 = LocationMaps::saved($oid);
        check('...both ends the same: kept, with their ends', ($s3['route'] ?? '') === $rd['route'] && ($s3['approach'] ?? '') === $rd['approach'] && ($s3['road'] ?? null) === $ends,
            (string) json_encode($s3['road'] ?? null));
        if ($rp !== null) {
            // the OTHER end moves (our Rupaidiha place gets a pin on admin save): a row with no 'road' loses its old road pictures
            $putRow($oid, ['pin' => $s3['pin'], 'sat' => $sat, 'route' => $rd['route'], 'approach' => $rd['approach']]);
            Database::run('UPDATE company_locations SET map_url = :m WHERE id = :i', ['m' => 'https://www.google.com/maps?q=27.9996732,81.5867382', 'i' => $rp['id']]);
            LocationMaps::buildAll((int) $rp['id'], true);
            $s4 = LocationMaps::saved($oid);
            check('switch 0: the other road end moved - the office row drops its old road / approach, keeps its close view',
                ($s4['sat'] ?? '') === $sat && !isset($s4['route']) && !isset($s4['approach']) && !empty($s4['guide']), (string) json_encode(array_keys($s4)));
            Database::run('UPDATE company_locations SET map_url = NULL WHERE id = :i', ['i' => $rp['id']]);
        }
    }

    /* ---- switch 1 (the default: no row) ---- */
    $satSwitch(null);
    $urls = [];
    $lines = LocationMaps::buildAll();
    $all = implode("\n", $lines);
    foreach (CompanyLocations::all() as $pl) {
        foreach (self_pics(LocationMaps::saved((int) $pl['id'])) as $f) { $madeFiles[] = $f; }
    }
    check('switch 1: buildAll reports each place', count($lines) >= 3, $all);
    check('switch 1: tiles come from the imagery host (owner decision pending - map_satellite_on)', $urls !== [] && str_contains($urls[0], 'World_Imagery/MapServer/tile/'));
    if ($park !== null) {
        $s = LocationMaps::saved((int) $park['id']);
        check('switch 1: Chiloda now has close + area pictures (and its pin)', !empty($s['sat']) && !empty($s['area']) && ($s['pin'] ?? null) === [23.109163, 72.677422], (string) json_encode($s));
        check('switch 1: Chiloda gets no NPJ road (not in Rupaidiha)', empty($s['route']));
    }
    check('a place with no pin is named, not drawn', str_contains($all, 'no pin'), $all);
    if ($office !== null) {
        $s = LocationMaps::saved((int) $office['id']);
        check('switch 1: Nepalgunj office -> Rupaidiha border road while no Rupaidiha pin', !empty($s['route']) && str_contains((string) ($s['to'] ?? ''), 'border'), (string) json_encode($s, JSON_UNESCAPED_UNICODE));
        check('switch 1: the road pictures name the two pins they were drawn between (row key road)', ($s['road'][0] ?? null) === ($s['pin'] ?? false) && count($s['road'] ?? []) === 2,
            (string) json_encode($s['road'] ?? null));
        if ($rp !== null) {
            // a Rupaidiha pickup (not only "parking") is the target too
            Database::run("UPDATE company_locations SET map_url = :m, kind = 'pickup' WHERE id = :i", ['m' => 'https://www.google.com/maps?q=27.9996732,81.5867382', 'i' => $rp['id']]);
            LocationMaps::buildAll();
            foreach (CompanyLocations::all() as $pl) {
                foreach (self_pics(LocationMaps::saved((int) $pl['id'])) as $f) { $madeFiles[] = $f; }
            }
            $s = LocationMaps::saved((int) $office['id']);
            check('with our Rupaidiha place pinned, the road goes there', !str_contains((string) ($s['to'] ?? ''), 'checkpost') && !empty($s['guide']), (string) ($s['to'] ?? ''));
            $rs2 = LocationMaps::saved((int) $rp['id']);
            check('switch 1: the Rupaidiha place carries the road, approach and Nepali guide too', !empty($rs2['route']) && !empty($rs2['approach']) && !empty($rs2['guide']), (string) json_encode(array_keys($rs2)));
            check('a rebuild replaces old keys (no stale picture)', !isset($s['old']));
        }
    }
} finally {
    foreach ($rows as $row) {
        Database::run('UPDATE company_locations SET map_url = :m, kind = :k WHERE id = :i', ['m' => $row['map_url'], 'k' => $row['kind'], 'i' => $row['id']]);
    }
    Database::run("DELETE FROM settings WHERE skey LIKE 'locmap\\_%'");
    foreach ($keep as $k) {
        Database::run('INSERT INTO settings (skey, svalue) VALUES (:k, :v)', ['k' => $k['skey'], 'v' => $k['svalue']]);
    }
    Database::run("DELETE FROM settings WHERE skey = 'map_satellite_on'");
    if (is_array($keepSatSetting)) {
        Database::insert('settings', $keepSatSetting);
    }
    Settings::flush();
    LocationMaps::$fetch = null;
    LocationMaps::$router = null;
    // only the picture files this run made (named above, or written since it started) - never an older one
    clearstatcache();
    foreach (array_unique(array_merge(array_filter($madeFiles), LocationMaps::storedPictures())) as $f) {
        $abs = ROOT_PATH . '/' . $f;
        if (preg_match(LocationMaps::PICTURE_RE, $f) === 1 && is_file($abs) && filemtime($abs) >= $t0 - 1) { @unlink($abs); }
    }
}

/** The picture names of a saved row. @return list<string> */
function self_pics(array $row): array
{
    return array_values(array_filter(array_intersect_key($row, array_flip(['sat', 'area', 'route', 'approach'])),
        static fn ($f): bool => is_string($f) && preg_match(LocationMaps::PICTURE_RE, $f) === 1));
}

echo "\n  $PASS passed, $FAIL failed\n\n";
exit($FAIL === 0 ? 0 : 1);
