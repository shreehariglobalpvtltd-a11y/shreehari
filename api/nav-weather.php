<?php
/**
 * GET /api/nav-weather.php?lat=..&lng=.. — weather at a SHARI NAV
 * destination for the next 12 hours (21 Oct 2026, nv4).
 * GET /api/nav-weather.php?lat=..&lng=..&day=YYYY-MM-DD — that day's low,
 * high and sky at a ticket's destination (30 Nov 2026, Map Wave 0 #93: the
 * ticket's weather box no longer asks a third-party service from the
 * passenger's browser - it asks this endpoint).
 *
 * Source: MET Norway Locationforecast 2.0 (free incl. commercial use,
 * CC BY 4.0 — credited on the page: "Weather: MET Norway"). Server side
 * only. Their terms want an identifying User-Agent, at most 4 decimals and
 * cached answers: the point is rounded to 2 decimals (~1 km, which also
 * keeps the rider's exact destination private), the hourly answer is
 * cached for 30 minutes and the daily one for 3 hours per point.
 *
 * Answers:
 *   hourly: {ok, now: {t, sym, wind}, hours: [{at, t, sym, mm}, …], rain: bool}
 *   daily:  {ok, day: {date, min, max, sym, label}, credit}
 *     sym   = MET symbol code (clearsky_day, rain, heavyrainandthunder, …)
 *     label = the same as a short English word with an emoji
 *     mm    = rain in that hour, rain = wet weather expected in the next 6 h
 *   A day MET does not forecast (more than ~9 days ahead, or past) = 404.
 */
declare(strict_types=1);
define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/navengine.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$fail = static function (int $code, string $msg): never {
    http_response_code($code);
    header('Cache-Control: no-store');
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_SLASHES);
    exit;
};

$lat = filter_var($_GET['lat'] ?? null, FILTER_VALIDATE_FLOAT);
$lng = filter_var($_GET['lng'] ?? null, FILTER_VALIDATE_FLOAT);
if ($lat === false || $lng === false || $lat < 5 || $lat > 40 || $lng < 60 || $lng > 100) {
    $fail(400, 'Outside the service area.');
}
$lat = round((float) $lat, 2);
$lng = round((float) $lng, 2);

$day = null;
if (isset($_GET['day'])) {
    $day = (string) $_GET['day'];
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1 || strtotime($day) === false) {
        $fail(400, 'Bad date.');
    }
}

/* MET symbol code -> a short label (the ticket box; the navigator has its own words). */
$label = static function (string $sym): string {
    $base = preg_replace('/_(day|night|polartwilight)$/', '', $sym) ?? $sym;
    return match (true) {
        $base === 'clearsky'                   => '☀️ Clear',
        $base === 'fair'                       => '🌤 Mostly clear',
        $base === 'partlycloudy'               => '⛅ Partly cloudy',
        $base === 'cloudy'                     => '☁️ Cloudy',
        $base === 'fog'                        => '🌫 Fog',
        str_contains($base, 'thunder')         => '⛈ Thunderstorm',
        str_contains($base, 'snow')            => '🌨 Snow',
        str_contains($base, 'sleet')           => '🌨 Sleet',
        str_starts_with($base, 'heavyrain')    => '🌧 Heavy rain',
        str_contains($base, 'rainshowers')     => '🌦 Showers',
        str_starts_with($base, 'lightrain')    => '🌦 Light rain',
        str_contains($base, 'rain')            => '🌧 Rain',
        default                                => '🌡',
    };
};

$dir  = sys_get_temp_dir() . '/shg-navwx';
$file = $dir . '/' . sprintf('%.2f_%.2f', $lat, $lng) . ($day !== null ? '_d' : '') . '.json';
$ttl  = $day !== null ? 3 * 3600 : 1800;
$cached = is_file($file) && time() - (int) filemtime($file) < $ttl ? @file_get_contents($file) : false;

$save = static function (string $json) use ($dir, $file): void {
    if (is_dir($dir) || @mkdir($dir, 0775, true)) {
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $json) !== false) {
            @rename($tmp, $file);
        }
    }
};

/** @return list<array<string,mixed>> MET's timeseries, or fails */
$fetch = static function () use ($lat, $lng, $fail): array {
    if (!Security::rateLimit('nav_wx', Security::clientIp(), 20, 60)) {
        $fail(429, 'Too many requests — wait a minute.');
    }
    $ch = curl_init('https://api.met.no/weatherapi/locationforecast/2.0/compact?lat=' . $lat . '&lon=' . $lng);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_ENCODING => '',
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERAGENT => NavEngine::USER_AGENT]);
    $res  = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $j = $http === 200 && is_string($res) ? json_decode($res, true) : null;
    $ts = is_array($j) ? ($j['properties']['timeseries'] ?? null) : null;
    if (!is_array($ts) || !$ts) {
        $fail(502, 'Weather is not available right now.');
    }
    return $ts;
};

/* ---------------- one day (the ticket's destination box) ---------------- */
if ($day !== null) {
    $days = is_string($cached) ? json_decode($cached, true) : null;
    if (!is_array($days)) {
        $days = [];
        foreach ($fetch() as $row) {
            $at = strtotime((string) ($row['time'] ?? ''));
            if (!$at) {
                continue;
            }
            $d = $row['data'] ?? [];
            $date = date('Y-m-d', $at);                       // the server's day (India time)
            $t = $d['instant']['details']['air_temperature'] ?? null;
            if (!is_numeric($t)) {
                continue;
            }
            $x = $days[$date] ?? ['min' => (float) $t, 'max' => (float) $t, 'sym' => '', 'symDist' => 99];
            $x['min'] = min($x['min'], (float) $t);
            $x['max'] = max($x['max'], (float) $t);
            /* the sky: the forecast nearest midday (6-hour summary, else 1-hour) */
            $sym = (string) ($d['next_6_hours']['summary']['symbol_code'] ?? $d['next_1_hours']['summary']['symbol_code'] ?? '');
            $dist = abs((int) date('G', $at) - 12);
            if ($sym !== '' && $dist < $x['symDist']) {
                $x['sym'] = preg_replace('/[^a-z_]/', '', $sym);
                $x['symDist'] = $dist;
            }
            $days[$date] = $x;
        }
        foreach ($days as $k => $x) {
            $days[$k] = ['min' => (int) round($x['min']), 'max' => (int) round($x['max']), 'sym' => (string) $x['sym']];
        }
        $save((string) json_encode($days, JSON_UNESCAPED_SLASHES));
        header('X-SHG-Wx: met');
    } else {
        header('X-SHG-Wx: cache');
    }
    $x = $days[$day] ?? null;
    if (!is_array($x)) {
        $fail(404, 'No forecast for that day yet.');
    }
    header('Cache-Control: public, max-age=1800');
    echo json_encode(['ok' => true, 'day' => ['date' => $day, 'min' => $x['min'], 'max' => $x['max'], 'sym' => $x['sym'], 'label' => $label($x['sym'])],
        'credit' => 'Weather: MET Norway'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------------- the next 12 hours (the navigator) ---------------- */
if (is_string($cached) && $cached !== '') {
    header('Cache-Control: public, max-age=600');
    header('X-SHG-Wx: cache');
    echo $cached;
    exit;
}

$hours = [];
$rain = false;
$now = time();
foreach ($fetch() as $row) {
    $at = strtotime((string) ($row['time'] ?? ''));
    if (!$at || $at < $now - 3600) {
        continue;
    }
    $d = $row['data'] ?? [];
    $sym = (string) ($d['next_1_hours']['summary']['symbol_code'] ?? $d['next_6_hours']['summary']['symbol_code'] ?? '');
    $mm = (float) ($d['next_1_hours']['details']['precipitation_amount'] ?? 0);
    $hours[] = [
        'at'   => $at,
        't'    => (int) round((float) ($d['instant']['details']['air_temperature'] ?? 0)),
        'wind' => (int) round((float) ($d['instant']['details']['wind_speed'] ?? 0) * 3.6),
        'sym'  => preg_replace('/[^a-z_]/', '', $sym),
        'mm'   => round($mm, 1),
    ];
    if (count($hours) <= 6 && ($mm >= 0.3 || preg_match('/rain|sleet|snow|thunder/', $sym))) {
        $rain = true;
    }
    if (count($hours) >= 12) {
        break;
    }
}
if (!$hours) {
    $fail(502, 'Weather is not available right now.');
}
$first = $hours[0];
$out = (string) json_encode(['ok' => true, 'now' => ['t' => $first['t'], 'sym' => $first['sym'], 'wind' => $first['wind']],
    'hours' => $hours, 'rain' => $rain], JSON_UNESCAPED_SLASHES);
$save($out);
header('Cache-Control: public, max-age=600');
echo $out;
