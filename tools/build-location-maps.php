<?php
/**
 * tools/build-location-maps.php - check our places' pins and make the
 * Nepali road guide (LocationMaps::buildAll), same as "Make all road guides"
 * on admin/locations.php. Safe to run again. No picture is made since
 * 30 Nov 2026; `--list-old-pictures` prints the old picture files still on
 * this server, for the deployer to remove by hand.
 *
 *   php tools/build-location-maps.php [place-id]
 *   php tools/build-location-maps.php --list-old-pictures
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/locationmaps.php';
if (($argv[1] ?? '') === '--list-old-pictures') {
    foreach (LocationMaps::storedPictures() as $f) {
        echo $f, "
";
    }
    exit(0);
}
$only = isset($argv[1]) ? (int) $argv[1] : 0;
foreach (LocationMaps::buildAll($only > 0 ? $only : null) as $line) {
    echo $line, "\n";
}
