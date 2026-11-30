<?php
/**
 * tools/build-location-maps.php - make the satellite / road pictures of our
 * places (LocationMaps::buildAll), same as "Make all satellite maps" on
 * admin/locations.php. Safe to run again: an unchanged picture keeps its file.
 *
 *   php tools/build-location-maps.php              places + ticket desks + boarding stops
 *   php tools/build-location-maps.php [place-id]   one place only
 *   php tools/build-location-maps.php --places     places only
 *   php tools/build-location-maps.php --desks [CODE]   ticket desks (counter_locations, show_public = 1)
 *   php tools/build-location-maps.php --stops [stop-id] boarding stops with lat / lng
 *   php tools/build-location-maps.php --list-old-pictures   the picture files on this server
 *   add --force to rebuild a desk / stop whose pin has not changed
 *
 * crew1 (owner 30 Nov 2026): desks -> settings locmap_desk_<CODE> {sat, area},
 * stops -> locmap_stop_<id> {sat}; the office cards and the home pickup list
 * use them when no photo is uploaded (labelled "Satellite view").
 *
 * 30 Nov 2026 (Map Wave 0): owner decision pending - map_satellite_on. With
 * the switch 0 no picture is made (places: pin check + Nepali road guide from
 * our own engine; desks / stops: one "switched off" line each), and
 * --list-old-pictures prints the files for the deployer to remove by hand.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/locationmaps.php';

$args  = array_slice($argv, 1);
$force = in_array('--force', $args, true);
$args  = array_values(array_filter($args, static fn(string $a): bool => $a !== '--force'));
$mode  = $args[0] ?? '';
$arg   = $args[1] ?? null;

$lines = match (true) {
    $mode === '--list-old-pictures' => LocationMaps::storedPictures(),
    $mode === '--places' => LocationMaps::buildAll(),
    $mode === '--desks'  => LocationMaps::buildDesks($arg !== null ? (string) $arg : null, $force),
    $mode === '--stops'  => LocationMaps::buildStops($arg !== null && (int) $arg > 0 ? (int) $arg : null, $force),
    $mode !== '' && ctype_digit($mode) && (int) $mode > 0 => LocationMaps::buildAll((int) $mode),
    $mode === '' => array_merge(LocationMaps::buildAll(), LocationMaps::buildDesks(null, $force), LocationMaps::buildStops(null, $force)),
    default => ['usage: php tools/build-location-maps.php [place-id | --places | --desks [CODE] | --stops [id] | --list-old-pictures] [--force]'],
};
foreach ($lines as $line) {
    echo $line, "\n";
}
