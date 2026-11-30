<?php
/**
 * location-maps-test.php - the Nepali road guide of our places (21-22 Nov 2026;
 * 30 Nov 2026, Map Wave 0: the satellite pictures are gone - text only, from
 * our own engine). No network: the road comes from a stub. Rows and settings
 * are put back.
 *
 *   php -c .claude/php-dev.ini tests/location-maps-test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/locationmaps.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
echo "\n=== Location maps ===\n\n";

$chiloda = 'https://www.google.com/maps/place/4M5G%2BMX7,+GIDC+Naroda,+Ahmedabad,+Gujarat+382330,+India/@23.1091625,72.6774219,17z/data=!3m1!4b1!4m5!3m4!1s0x395e80dc1e44a2f1:0x8d59275391abf8cc!8m2!3d23.1091625!4d72.6774219?entry=ttu';
$c = LocationMaps::coords($chiloda);
check("owner's Chiloda link gives the pin", $c !== null && abs($c['lat'] - 23.1091625) < 1e-6 && abs($c['lng'] - 72.6774219) < 1e-6, (string) json_encode($c));
check('?q=lat,lng link', LocationMaps::coords('https://www.google.com/maps?q=28.071306,81.632472') === ['lat' => 28.071306, 'lng' => 81.632472]);
check('!3d!4d wins over the @ camera', LocationMaps::coords('https://www.google.com/maps/place/x/@1.5,2.5,17z/data=!3d10.25!4d20.75') === ['lat' => 10.25, 'lng' => 20.75]);
check('a link with no pin = null (never invented)', LocationMaps::coords('https://maps.app.goo.gl/abcdEF') === null);
check('latin() keeps ASCII only', LocationMaps::latin('S Hari Parking — नाना चिलोडा') === 'S Hari Parking -');
check('nd(): Nepali digits', LocationMaps::nd('9.9') === '९.९');

// no network in this test: expand() never follows a short link, the road comes from a stub
LocationMaps::$fetch = static fn (string $u): ?string => null;
LocationMaps::$router = static fn(array $s): array => ['ok' => true, 'routerKm' => 7.5, 'seconds' => 1080,
    'pts' => [[$s[0]['lat'], $s[0]['lng']], [($s[0]['lat'] + $s[1]['lat']) / 2, $s[0]['lng']], [$s[1]['lat'], $s[1]['lng']]],
    'maneuvers' => [
        ['type' => 2, 'length' => 0.08, 'street_names' => ['Bus Park Road'], 'begin_shape_index' => 0],
        ['type' => 15, 'length' => 5.2, 'street_names' => ['NH58', 'Ratna Rajmarg'], 'begin_shape_index' => 1],
        ['type' => 10, 'length' => 0.07, 'begin_shape_index' => 2],
        ['type' => 5, 'length' => 0, 'begin_shape_index' => 2]]];
$keepPicSetting = Database::fetch("SELECT skey, svalue, stype, sgroup, is_public FROM settings WHERE skey = 'locmap_pictures_on'");
Database::run("DELETE FROM settings WHERE skey = 'locmap_pictures_on'");
Settings::flush();
$picsBefore = LocationMaps::storedPictures();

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

$rd = LocationMaps::road(['lat' => 28.071306, 'lng' => 81.632472], ['lat' => 27.9996732, 'lng' => 81.5867382], ['ne' => 'नेपालगञ्ज कार्यालय', 'en' => 'Nepalgunj office'], ['ne' => 'रुपैडिहा पार्किङ', 'en' => 'Rupaidiha parking']);
check('road: km + minutes + Nepali guide, no picture (30 Nov 2026)', $rd['km'] === 7.5 && $rd['min'] === 18 && count($rd['guide']) >= 3
    && !isset($rd['route']) && !isset($rd['approach']) && !isset($rd['file']), (string) json_encode(array_keys($rd)));
check('no satellite / picture method is left', !method_exists(LocationMaps::class, 'satellite') && !method_exists(LocationMaps::class, 'closeView')
    && !method_exists(LocationMaps::class, 'areaView') && !method_exists(LocationMaps::class, 'route'));
$h = LocationMaps::html(['sat' => 'uploads/locations/sat-0123456789abcdef.jpg', 'route' => 'uploads/locations/route-0123456789abcdef.jpg', 'km' => 7.5, 'min' => 18, 'guide' => $rd['guide']], 'ne');
check('the page shows the guide with km and minutes, and no picture link', str_contains($h, 'lm-guide') && str_contains($h, '७.५ कि.मि.') && str_contains($h, '१८ मिनेट')
    && !str_contains($h, '<img') && !str_contains($h, '/uploads/locations/'), $h);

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
    // a row made before 30 Nov may name old pictures: only those names may survive a rebuild, never a new one
    $oldPics = static function (array $row): array {
        return array_filter(array_intersect_key($row, array_flip(['sat', 'area', 'route', 'approach'])),
            static fn ($f): bool => is_string($f) && preg_match(LocationMaps::PICTURE_RE, $f) === 1);
    };
    $before = [];
    foreach (CompanyLocations::all() as $pl) {
        $before[(int) $pl['id']] = $oldPics(LocationMaps::saved((int) $pl['id']));
    }
    $lines = LocationMaps::buildAll();
    $all = implode("\n", $lines);
    check('buildAll reports each place', count($lines) >= 3, $all);
    check('buildAll made no picture file', LocationMaps::storedPictures() === $picsBefore);
    if ($park !== null) {
        $s = LocationMaps::saved((int) $park['id']);
        check('Chiloda: pin checked and saved, no new picture name', ($s['pin'] ?? null) === [23.109163, 72.677422] && $oldPics($s) === ($before[(int) $park['id']] ?? []), (string) json_encode($s));
        check('Chiloda gets no NPJ road (not in Rupaidiha)', empty($s['guide']));
    }
    check('a place with no pin is named, not guessed', str_contains($all, 'no pin'), $all);
    if ($office !== null) {
        $s = LocationMaps::saved((int) $office['id']);
        check('Nepalgunj office -> Rupaidiha border guide while no Rupaidiha pin', !empty($s['guide']) && str_contains((string) ($s['to'] ?? ''), 'border')
            && $oldPics($s) === ($before[(int) $office['id']] ?? []), (string) json_encode($s, JSON_UNESCAPED_UNICODE));
        if ($rp !== null) {
            // a Rupaidiha pickup (not only "parking") is the target too
            Database::run("UPDATE company_locations SET map_url = :m, kind = 'pickup' WHERE id = :i", ['m' => 'https://www.google.com/maps?q=27.9996732,81.5867382', 'i' => $rp['id']]);
            LocationMaps::buildAll();
            $s = LocationMaps::saved((int) $office['id']);
            check('with our Rupaidiha place pinned, the road goes there', !str_contains((string) ($s['to'] ?? ''), 'checkpost') && !empty($s['guide']), (string) ($s['to'] ?? ''));
            $rs2 = LocationMaps::saved((int) $rp['id']);
            check('the Rupaidiha place carries the km and the Nepali guide too', !empty($rs2['guide']) && isset($rs2['km']), (string) json_encode(array_keys($rs2)));
        }
        // a row made before 30 Nov keeps naming its old picture only while the pin is the same
        $oid = (int) $office['id'];
        Settings::set('locmap_' . $oid, (string) json_encode(['sat' => 'uploads/locations/sat-0123456789abcdef.jpg', 'route' => 'not-a-picture.png']), 'string', 'locations');
        Settings::flush();
        LocationMaps::buildAll($oid);
        $s = LocationMaps::saved($oid);
        check('an old row: its picture name is kept for the rollback switch, a bad name is dropped', ($s['sat'] ?? '') === 'uploads/locations/sat-0123456789abcdef.jpg' && !isset($s['route']), (string) json_encode(array_keys($s)));
        check('...and still not shown (locmap_pictures_on is off)', LocationMaps::pic($s, 'sat') === '');
        $s['pin'] = [1.0, 2.0];
        Settings::set('locmap_' . $oid, (string) json_encode($s), 'string', 'locations');
        Settings::flush();
        LocationMaps::buildAll($oid);
        check('a moved pin drops the old picture name', !isset(LocationMaps::saved($oid)['sat']));
    }
} finally {
    foreach ($rows as $row) {
        Database::run('UPDATE company_locations SET map_url = :m, kind = :k WHERE id = :i', ['m' => $row['map_url'], 'k' => $row['kind'], 'i' => $row['id']]);
    }
    Database::run("DELETE FROM settings WHERE skey LIKE 'locmap\\_%'");
    foreach ($keep as $k) {
        Database::run('INSERT INTO settings (skey, svalue) VALUES (:k, :v)', ['k' => $k['skey'], 'v' => $k['svalue']]);
    }
    Database::run("DELETE FROM settings WHERE skey = 'locmap_pictures_on'");
    if (is_array($keepPicSetting)) {
        Database::insert('settings', $keepPicSetting);
    }
    Settings::flush();
}

echo "\n  $PASS passed, $FAIL failed\n\n";
exit($FAIL === 0 ? 0 : 1);
