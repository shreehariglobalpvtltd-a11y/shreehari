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
 * only. Their terms: an identifying User-Agent, at most 4 decimals, do not
 * ask again before the answer's Expires, then ask with If-Modified-Since,
 * and back off when throttled. So (review fix, 30 Nov 2026):
 *   - the point is rounded to 2 decimals (~1 km, which also keeps the
 *     rider's exact destination private);
 *   - ONE cache per point holds MET's raw timeseries with its Expires and
 *     Last-Modified; the hourly and the daily answers are both built from
 *     it (no second download of the same forecast);
 *   - it is fresh until max(Expires, fetched + 30 min); after that the
 *     request carries If-Modified-Since and a 304 keeps the body; the daily
 *     answer is happy with a copy up to 3 h old;
 *   - a 429 / 403 / 5xx / no answer from MET stops every caller asking for
 *     10 min (or MET's Retry-After, up to 1 h); meanwhile an older copy (up
 *     to 12 h) is served, else 503 with Retry-After;
 *   - a lock per point: a burst of cold requests makes one MET call.
 * Setting nav_weather_url (default MET's compact URL) exists only for a
 * test or a MET mirror with the same answer format.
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

$fail = static function (int $code, string $msg, int $retryAfter = 0): never {
    http_response_code($code);
    header('Cache-Control: no-store');
    if ($retryAfter > 0) {
        header('Retry-After: ' . $retryAfter);
    }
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

const WX_FLOOR     = 1800;        // never more often than every 30 min per point, even when MET's Expires is sooner
const WX_DAY_OK    = 3 * 3600;    // the daily low / high is happy with a copy this old
const WX_STALE_MAX = 12 * 3600;   // an older copy is served while MET is not answering, up to this age
const WX_BACKOFF   = 600;         // MET said 429 / 403 / 5xx: nobody asks again for this long (or Retry-After, <= 1 h)

$dir    = sys_get_temp_dir() . '/shg-navwx';
$file   = $dir . '/' . sprintf('%.2f_%.2f', $lat, $lng) . '.met.json';
$boFile = $dir . '/_backoff.json';

/** @return array{at:int,exp:int,lm:string,ts:list<array<string,mixed>>}|null */
$read = static function () use ($file): ?array {
    $e = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    return is_array($e) && is_array($e['ts'] ?? null) && $e['ts'] !== [] ? [
        'at' => (int) ($e['at'] ?? 0), 'exp' => (int) ($e['exp'] ?? 0), 'lm' => (string) ($e['lm'] ?? ''), 'ts' => $e['ts'],
    ] : null;
};
$save = static function (array $entry) use ($dir, $file): void {
    if (is_dir($dir) || @mkdir($dir, 0775, true)) {
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, (string) json_encode($entry, JSON_UNESCAPED_SLASHES)) !== false) {
            @rename($tmp, $file);
        }
    }
};
$fresh = static fn (?array $e): bool => $e !== null && time() < max($e['exp'], $e['at'] + WX_FLOOR);
$backoffLeft = static function () use ($boFile): int {
    $b = is_file($boFile) ? json_decode((string) @file_get_contents($boFile), true) : null;
    return is_array($b) ? max(0, (int) ($b['until'] ?? 0) - time()) : 0;
};
/** HTTP-date or seconds -> a unix time, 0 when absent / unreadable */
$httpTime = static function (string $v, bool $secondsOk = false): int {
    $v = trim($v);
    if ($v === '') {
        return 0;
    }
    if ($secondsOk && ctype_digit($v)) {
        return time() + (int) $v;
    }
    $t = strtotime($v);
    return $t === false ? 0 : $t;
};

/**
 * MET's timeseries for this point: the cache when fresh, else one (conditional) request.
 * @return array{0: ?array, 1: string} [entry or null, how: cache | met | 304 | stale | backoff]
 */
$forecast = static function (bool $dayMode) use ($read, $save, $fresh, $backoffLeft, $httpTime, $file, $dir, $boFile, $lat, $lng, $fail): array {
    $e = $read();
    if ($fresh($e) || ($dayMode && $e !== null && time() - $e['at'] < WX_DAY_OK)) {
        return [$e, 'cache'];
    }
    $stale = static fn (?array $x, string $how): array => [$x !== null && time() - $x['at'] < WX_STALE_MAX ? $x : null, $how];
    if ($backoffLeft() > 0) {
        return $stale($e, 'backoff');
    }
    if (!Security::rateLimit('nav_wx', Security::clientIp(), 20, 60)) {
        if ($e !== null && time() - $e['at'] < WX_STALE_MAX) {
            return [$e, 'stale'];
        }
        $fail(429, 'Too many requests — wait a minute.');
    }
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $lk = @fopen($file . '.lock', 'c');
    if ($lk !== false) {
        flock($lk, LOCK_EX);          // a burst of cold requests: one asks MET, the rest read its answer
    }
    try {
        $e = $read();                 // filled while we waited?
        if ($fresh($e)) {
            return [$e, 'cache'];
        }
        if ($backoffLeft() > 0) {
            return $stale($e, 'backoff');
        }
        $url = Settings::getString('nav_weather_url', '');
        if (preg_match('#^https?://#i', $url) !== 1) {
            $url = 'https://api.met.no/weatherapi/locationforecast/2.0/compact';
        }
        $hdr = ['Accept: application/json'];
        if ($e !== null && $e['lm'] !== '') {
            $hdr[] = 'If-Modified-Since: ' . $e['lm'];
        }
        $resH = [];
        $ch = curl_init($url . '?lat=' . $lat . '&lon=' . $lng);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_ENCODING => '', CURLOPT_HTTPHEADER => $hdr, CURLOPT_USERAGENT => NavEngine::USER_AGENT,
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$resH): int {
                $p = strpos($line, ':');
                if ($p !== false) {
                    $resH[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                }
                return strlen($line);
            }]);
        $res  = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $exp = $httpTime((string) ($resH['expires'] ?? ''));
        $exp = $exp > 0 ? min($exp, time() + 6 * 3600) : 0;

        if ($http === 304 && $e !== null) {
            $e['at'] = time();
            $e['exp'] = $exp;
            $save($e);
            return [$e, '304'];
        }
        $j = $http === 200 && is_string($res) ? json_decode($res, true) : null;
        $ts = is_array($j) ? ($j['properties']['timeseries'] ?? null) : null;
        if (is_array($ts) && $ts !== []) {
            $e = ['at' => time(), 'exp' => $exp, 'lm' => (string) ($resH['last-modified'] ?? ''), 'ts' => array_values($ts)];
            $save($e);
            @unlink($boFile);
            return [$e, 'met'];
        }
        /* throttled, blocked, MET down or not reachable: everybody waits (one shared back-off) */
        if ($http === 0 || $http === 403 || $http === 429 || $http >= 500) {
            $ra = $httpTime((string) ($resH['retry-after'] ?? ''), true) - time();
            $wait = $http === 0 ? 120 : max(WX_BACKOFF, min(3600, $ra));
            $tmp = $boFile . '.' . getmypid() . '.tmp';
            if (@file_put_contents($tmp, (string) json_encode(['until' => time() + $wait, 'http' => $http])) !== false) {
                @rename($tmp, $boFile);
            }
        }
        return $stale($e, 'stale');
    } finally {
        if ($lk !== false) {
            flock($lk, LOCK_UN);
            fclose($lk);
        }
    }
};

[$entry, $how] = $forecast($day !== null);
if ($entry === null) {
    $left = $backoffLeft();
    $left > 0 ? $fail(503, 'Weather is not available right now.', $left) : $fail(502, 'Weather is not available right now.');
}
header('X-SHG-Wx: ' . $how);

/* ---------------- one day (the ticket's destination box) ---------------- */
if ($day !== null) {
    $days = [];
    foreach ($entry['ts'] as $row) {
        $at = strtotime((string) ($row['time'] ?? ''));
        if (!$at) {
            continue;
        }
        $d = $row['data'] ?? [];
        $date = date('Y-m-d', $at);                       // the server's day (India time)
        if ($date !== $day) {
            continue;
        }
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
            $x['sym'] = (string) preg_replace('/[^a-z_]/', '', $sym);
            $x['symDist'] = $dist;
        }
        $days[$date] = $x;
    }
    $x = $days[$day] ?? null;
    if (!is_array($x)) {
        $fail(404, 'No forecast for that day yet.');
    }
    header('Cache-Control: public, max-age=1800');
    echo json_encode(['ok' => true, 'day' => ['date' => $day, 'min' => (int) round($x['min']), 'max' => (int) round($x['max']),
        'sym' => (string) $x['sym'], 'label' => $label((string) $x['sym'])],
        'credit' => 'Weather: MET Norway'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------------- the next 12 hours (the navigator) ---------------- */
$hours = [];
$rain = false;
$now = time();
foreach ($entry['ts'] as $row) {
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
header('Cache-Control: public, max-age=600');
echo json_encode(['ok' => true, 'now' => ['t' => $first['t'], 'sym' => $first['sym'], 'wind' => $first['wind']],
    'hours' => $hours, 'rain' => $rain], JSON_UNESCAPED_SLASHES);
