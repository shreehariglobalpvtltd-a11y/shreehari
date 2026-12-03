<?php
/**
 * deploy/navdata/import-info.php - load info.tsv (navinfo.py) into nav_place_info (g4c, 3 Dec 2026).
 *
 *   sudo -u www-data php deploy/navdata/import-info.php /srv/shg-nav/work/info.tsv
 *
 * Loads into nav_place_info_new, then swaps the tables in one RENAME, so the
 * place card never sees a half-filled table. CLI only.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('SHG_APP', true);
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

$file = $argv[1] ?? '';
$fh = $file !== '' ? fopen($file, 'rb') : false;
if ($fh === false) {
    fwrite(STDERR, "usage: php import-info.php info.tsv\n");
    exit(2);
}
Database::run('CREATE TABLE IF NOT EXISTS nav_place_info (
  osm_ref VARCHAR(24) NOT NULL, name VARCHAR(150) NOT NULL DEFAULT \'\', lat DECIMAL(9,6) NOT NULL, lng DECIMAL(9,6) NOT NULL,
  phone VARCHAR(20) NOT NULL DEFAULT \'\', website VARCHAR(200) NOT NULL DEFAULT \'\', hours VARCHAR(160) NOT NULL DEFAULT \'\',
  PRIMARY KEY (osm_ref), KEY ix_npi_ll (lat, lng)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
Database::run('DROP TABLE IF EXISTS nav_place_info_new');
Database::run('CREATE TABLE nav_place_info_new LIKE nav_place_info');
$batch = [];
$n = 0;
$flush = static function () use (&$batch, &$n): void {
    if ($batch === []) {
        return;
    }
    $vals = [];
    $p = [];
    foreach ($batch as $i => $r) {
        $vals[] = "(:o$i, :n$i, :a$i, :b$i, :p$i, :w$i, :h$i)";
        [$p["o$i"], $p["n$i"], $p["a$i"], $p["b$i"], $p["p$i"], $p["w$i"], $p["h$i"]] = $r;
    }
    Database::run('INSERT IGNORE INTO nav_place_info_new (osm_ref, name, lat, lng, phone, website, hours) VALUES ' . implode(',', $vals), $p);
    $n += count($batch);
    $batch = [];
};
while (($line = fgets($fh)) !== false) {
    $c = explode("\t", rtrim($line, "\r\n"));
    if (count($c) < 7 || $c[0] === '' || !is_numeric($c[2]) || !is_numeric($c[3])) {
        continue;
    }
    $phone = preg_match('/^\+?\d{7,15}$/', $c[4]) ? $c[4] : '';
    $web   = preg_match('#^https?://[^\s"<>]+$#i', $c[5]) ? mb_substr($c[5], 0, 200) : '';
    $hours = mb_substr($c[6], 0, 160);
    if ($phone === '' && $web === '' && $hours === '') {
        continue;
    }
    $batch[] = [mb_substr($c[0], 0, 24), mb_substr($c[1], 0, 150), (float) $c[2], (float) $c[3], $phone, $web, $hours];
    if (count($batch) >= 400) {
        $flush();
    }
}
$flush();
fclose($fh);
Database::run('DROP TABLE IF EXISTS nav_place_info_old');
Database::run('RENAME TABLE nav_place_info TO nav_place_info_old, nav_place_info_new TO nav_place_info');
Database::run('DROP TABLE nav_place_info_old');
echo "imported $n place details\n";
