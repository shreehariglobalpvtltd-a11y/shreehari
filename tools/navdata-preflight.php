<?php
/**
 * tools/navdata-preflight.php - Map Wave 0 deploy check (30 Nov 2026, review fix).
 *
 * Every small map (track page, trip companion, admin live map, routes
 * "Pick on map", GPS centre) and the navigator read OUR map files from
 * /navdata on the host the page is on. The staff domain served the app's
 * HTML for /navdata (no nginx block there), so its maps would open blank.
 * Run this BEFORE and AFTER deploying map0 (read-only GETs, nothing else):
 *
 *   php tools/navdata-preflight.php
 *   php tools/navdata-preflight.php https://shreehariglobal.network https://www.shreehariglobal.in
 *
 * For each host: meta.json + style/day.json must be application/json, a
 * tile application/x-protobuf (or octet-stream), a font .pbf the same.
 * A host that fails is still OK when the public host answers with an
 * Access-Control-Allow-Origin header for it (own-style.js / navigate.html
 * then read the public copy). Exit 0 = every host can draw our map.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$PUB = 'https://www.shreehariglobal.in';
$hosts = array_slice($argv, 1) ?: ['https://www.shreehariglobal.in', 'https://shreehariglobal.in', 'https://shreehariglobal.network', 'https://www.shreehariglobal.network'];

$get = static function (string $url, string $origin = ''): array {
    $h = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT => 'SHariGlobal/1.0 https://www.shreehariglobal.in (deploy check)',
        CURLOPT_HTTPHEADER => $origin !== '' ? ['Origin: ' . $origin] : [],
        CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$h): int {
            $p = strpos($line, ':');
            if ($p !== false) { $h[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1)); }
            return strlen($line);
        }]);
    if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
        curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);   // a Windows PHP without a CA file
    }
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return [$code, (string) ($h['content-type'] ?? ($err !== '' ? '(' . $err . ')' : '')), is_string($body) ? $body : '', $h];
};

/* a tile + a font that exist: the first coverage box's middle at z8, the style's first font stack */
[$c, $t, $b] = $get($PUB . '/navdata/meta.json');
$meta = json_decode($b, true);
$tile = '/navdata/tiles/8/180/110.pbf';
if (is_array($meta) && is_array($meta['coverage'][0] ?? null)) {
    [$w, $s, $e, $n] = array_map('floatval', $meta['coverage'][0]);
    $lng = ($w + $e) / 2; $lat = deg2rad(($s + $n) / 2); $z = 8; $k = 2 ** $z;
    $tile = sprintf('/navdata/tiles/%d/%d/%d.pbf', $z, (int) floor(($lng + 180) / 360 * $k), (int) floor((1 - log(tan($lat) + 1 / cos($lat)) / M_PI) / 2 * $k));
}
$font = '/navdata/fonts/Noto%20Sans%20Regular/0-255.pbf';
[, , $sb] = $get($PUB . '/navdata/style/day.json');
$st = json_decode($sb, true);
foreach ((array) ($st['layers'] ?? []) as $l) {
    $f = $l['layout']['text-font'][0] ?? null;
    if (is_string($f) && $f !== '') { $font = '/navdata/fonts/' . rawurlencode($f) . '/0-255.pbf'; break; }
}

$bad = 0;
foreach ($hosts as $host) {
    $host = rtrim($host, '/');
    [$code0, , , $h0] = $get($host . '/navdata/meta.json');
    if ($code0 >= 300 && $code0 < 400) {      // the whole host redirects (apex -> www): no page runs there
        echo 'SKIP ' . $host . ' (redirects to ' . ($h0['location'] ?? '?') . ")
";
        continue;
    }
    $ok = true;
    $lines = [];
    foreach (['/navdata/meta.json' => 'json', '/navdata/style/day.json' => 'json', $tile => 'pbf', $font => 'pbf'] as $p => $want) {
        [$code, $type] = $get($host . $p);
        $good = $code === 200 && ($want === 'json' ? str_contains($type, 'json') : preg_match('#protobuf|octet-stream#', $type) === 1);
        $ok = $ok && $good;
        $lines[] = sprintf('    %s %-48s %d %s', $good ? 'ok  ' : 'FAIL', $p, $code, $type);
    }
    $via = '';
    if (!$ok && $host !== $PUB) {
        [$code, $type, , $h] = $get($PUB . '/navdata/meta.json', $host);
        $acao = (string) ($h['access-control-allow-origin'] ?? '');
        if ($code === 200 && str_contains($type, 'json') && ($acao === '*' || $acao === $host)) {
            $via = ' - reads the public copy (CORS ' . $acao . ')';
        }
    }
    echo ($ok ? 'OK   ' : ($via !== '' ? 'OK*  ' : 'FAIL ')) . $host . ($ok ? '' : $via), "\n", implode("\n", $lines), "\n";
    if (!$ok && $via === '') {
        $bad++;
        echo "    -> add the /navdata nginx block of www.shreehariglobal.in to this host's server block\n"
           . "       (or an Access-Control-Allow-Origin header for it on the public /navdata), nginx -t, reload\n";
    }
}
exit($bad === 0 ? 0 : 1);
