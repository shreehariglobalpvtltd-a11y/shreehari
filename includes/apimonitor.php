<?php
/**
 * =====================================================================
 *  ApiMonitor — /api/v2 error rate + slow answers -> health incidents
 *  (sec1, 3 Dec 2026; switch api_v2_monitor_on, default OFF).
 *
 *  Every v2 answer already writes one log line (ApiV2::logLine):
 *    [2026-12-03 10:00:00] api.INFO: api.v2 {"req_id":..,"method":"GET","path":"/health",
 *                                            "status":200,"ms":12,"who":"-","carrier":"none"}
 *  into LOG_PATH/<today>.log. This class reads the tail of that file (no
 *  database load), counts the last window and turns two faults into ONE
 *  incident each through the existing Health::open / Health::resolve:
 *
 *    api_v2.errors  5xx answers >= api_v2_monitor_error_pct % of the window
 *                   (critical from 25 %)
 *    api_v2.slow    answers slower than api_v2_monitor_slow_ms >= api_v2_monitor_slow_pct %
 *
 *  Only when the window has at least api_v2_monitor_min_requests answers
 *  (a quiet night with 2 calls, one of them a 500, is not an outage). A
 *  fault that is gone resolves its incident. OBSERVE ONLY: it never sends,
 *  never repairs, never writes anything but health_incidents. No PII: the
 *  incident names paths and counts, never a caller.
 *
 *  Tunables (code defaults, no settings rows needed):
 *    api_v2_monitor_window_min 15 · api_v2_monitor_min_requests 20 ·
 *    api_v2_monitor_error_pct 5 · api_v2_monitor_slow_ms 2000 · api_v2_monitor_slow_pct 10
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class ApiMonitor
{
    /** Bytes read from the end of a log file at most (a busy day stays cheap). */
    public const TAIL_BYTES = 4194304;

    public const KEY_ERRORS = 'api_v2.errors';
    public const KEY_SLOW   = 'api_v2.slow';

    /** Tests point this at a fixture file (or a list of files). */
    public static ?array $files = null;

    public static function on(): bool
    {
        return Settings::getBool('api_v2_monitor_on', false);
    }

    /** @return array{window_min:int, min_requests:int, error_pct:float, slow_ms:int, slow_pct:float} */
    public static function limits(): array
    {
        return [
            'window_min'   => max(1, min(1440, Settings::getInt('api_v2_monitor_window_min', 15))),
            'min_requests' => max(1, Settings::getInt('api_v2_monitor_min_requests', 20)),
            'error_pct'    => max(0.1, (float) Settings::getInt('api_v2_monitor_error_pct', 5)),
            'slow_ms'      => max(100, Settings::getInt('api_v2_monitor_slow_ms', 2000)),
            'slow_pct'     => max(0.1, (float) Settings::getInt('api_v2_monitor_slow_pct', 10)),
        ];
    }

    /** @return list<string> today's log (and yesterday's when the window starts before midnight) */
    private static function logFiles(int $from): array
    {
        if (self::$files !== null) {
            return self::$files;
        }
        $dir = defined('LOG_PATH') ? (string) LOG_PATH : '';
        if ($dir === '') {
            return [];
        }
        $out = [];
        if (date('Y-m-d', $from) !== date('Y-m-d')) {
            $out[] = $dir . '/' . date('Y-m-d', $from) . '.log';
        }
        $out[] = $dir . '/' . date('Y-m-d') . '.log';
        return $out;
    }

    /**
     * Count the v2 answers of the last window.
     *
     * @return array{from:string, total:int, errors:int, client:int, rate_limited:int, slow:int, error_pct:float,
     *               slow_pct:float, p95_ms:int, top_errors:array<string,int>, top_slow:array<string,int>}
     */
    public static function scan(?int $now = null): array
    {
        $now ??= time();
        $lim = self::limits();
        $from = $now - $lim['window_min'] * 60;
        $cut = date('Y-m-d H:i:s', $from);
        $end = date('Y-m-d H:i:s', $now);
        $total = $errors = $client = $limited = $slow = 0;
        $ms = [];
        $topErr = [];
        $topSlow = [];
        foreach (self::logFiles($from) as $file) {
            foreach (self::tail($file) as $line) {
                if (!str_contains($line, '] api.INFO: api.v2 {')) {
                    continue;
                }
                $ts = substr($line, 1, 19);
                if ($ts < $cut || $ts > $end) {
                    continue;
                }
                $j = json_decode(substr($line, (int) strpos($line, '{')), true);
                if (!is_array($j) || !isset($j['status'])) {
                    continue;
                }
                $total++;
                $st = (int) $j['status'];
                $t = max(0, (int) ($j['ms'] ?? 0));
                $ms[] = $t;
                $path = self::pathKey((string) ($j['method'] ?? ''), (string) ($j['path'] ?? ''));
                if ($st >= 500) {
                    $errors++;
                    $topErr[$path] = ($topErr[$path] ?? 0) + 1;
                } elseif ($st === 429) {
                    $limited++;
                } elseif ($st >= 400) {
                    $client++;
                }
                if ($t >= $lim['slow_ms']) {
                    $slow++;
                    $topSlow[$path] = ($topSlow[$path] ?? 0) + 1;
                }
            }
        }
        sort($ms);
        arsort($topErr);
        arsort($topSlow);
        return [
            'from' => $cut, 'total' => $total, 'errors' => $errors, 'client' => $client, 'rate_limited' => $limited, 'slow' => $slow,
            'error_pct' => $total > 0 ? round($errors * 100 / $total, 1) : 0.0,
            'slow_pct'  => $total > 0 ? round($slow * 100 / $total, 1) : 0.0,
            'p95_ms'    => $ms === [] ? 0 : (int) $ms[(int) min(count($ms) - 1, (int) ceil(count($ms) * 0.95) - 1)],
            'top_errors' => array_slice($topErr, 0, 5, true),
            'top_slow'   => array_slice($topSlow, 0, 5, true),
        ];
    }

    /** "GET /seats" - ids in a path become {id}, so one route is one line. */
    private static function pathKey(string $method, string $path): string
    {
        // a segment of 3+ characters with a digit in it (an id, a PNR) -> {id}; 'v2' stays
        $p = (string) preg_replace('#/(?=[A-Za-z0-9_-]{3,}(?:/|$))[A-Za-z0-9_-]*\d[A-Za-z0-9_-]*(?=/|$)#', '/{id}', $path);
        return mb_substr(strtoupper($method) . ' ' . $p, 0, 80);
    }

    /** @return list<string> the lines of the last TAIL_BYTES of a file */
    private static function tail(string $file): array
    {
        if (!is_file($file) || !is_readable($file)) {
            return [];
        }
        $size = (int) @filesize($file);
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            return [];
        }
        $start = max(0, $size - self::TAIL_BYTES);
        if ($start > 0) {
            fseek($fh, $start);
        }
        $raw = (string) stream_get_contents($fh);
        fclose($fh);
        $lines = explode("\n", $raw);
        if ($start > 0) {
            array_shift($lines);   // the first line is cut in the middle
        }
        return $lines;
    }

    /**
     * The cron step: open / refresh / resolve the two incidents.
     *
     * @return array<string, mixed>
     */
    public static function check(?int $now = null): array
    {
        if (!self::on()) {
            return ['skipped' => 'api_v2_monitor_on is off'];
        }
        require_once __DIR__ . '/health.php';
        $lim = self::limits();
        $s = self::scan($now);
        $out = ['total' => $s['total'], 'errors' => $s['errors'], 'slow' => $s['slow'], 'error_pct' => $s['error_pct'], 'slow_pct' => $s['slow_pct']];
        if ($s['total'] < $lim['min_requests']) {
            $out['quiet'] = 'fewer than ' . $lim['min_requests'] . ' answers in ' . $lim['window_min'] . ' min';
            $out['resolved'] = (int) Health::resolve(self::KEY_ERRORS) + (int) Health::resolve(self::KEY_SLOW);
            return $out;
        }
        if ($s['errors'] > 0 && $s['error_pct'] >= $lim['error_pct']) {
            $paths = implode(', ', array_map(static fn(string $p, int $n): string => $p . ' x' . $n, array_keys($s['top_errors']), $s['top_errors']));
            Health::open(
                'api_v2_errors', self::KEY_ERRORS, $s['error_pct'] >= 25 ? Health::CRITICAL : Health::WARN,
                'API v2: ' . $s['error_pct'] . '% of answers failed (' . $s['errors'] . ' of ' . $s['total'] . ' in ' . $lim['window_min'] . ' min)',
                'The app / website API answered "something went wrong at our end" (HTTP 5xx) ' . $s['errors'] . ' times in the last '
                    . $lim['window_min'] . ' minutes. Most: ' . $paths . '. Old /api pages are not counted here.',
                'Open logs/' . date('Y-m-d') . '.log and search "api.ERROR" (the req_id in an app error points to the exact line). '
                    . 'If it started after a release, roll that release back (DEPLOY.md). Switch api_v2_on off to stop the API entirely.',
                [], max(1, $s['errors'])
            );
            $out['opened'][] = self::KEY_ERRORS;
        } else {
            $out['resolved_errors'] = Health::resolve(self::KEY_ERRORS);
        }
        if ($s['slow'] > 0 && $s['slow_pct'] >= $lim['slow_pct']) {
            $paths = implode(', ', array_map(static fn(string $p, int $n): string => $p . ' x' . $n, array_keys($s['top_slow']), $s['top_slow']));
            Health::open(
                'api_v2_slow', self::KEY_SLOW, Health::WARN,
                'API v2 slow: ' . $s['slow_pct'] . '% of answers took over ' . $lim['slow_ms'] . ' ms',
                $s['slow'] . ' of ' . $s['total'] . ' answers in the last ' . $lim['window_min'] . ' minutes were slower than '
                    . $lim['slow_ms'] . ' ms (95% were under ' . $s['p95_ms'] . ' ms). Most: ' . $paths . '.',
                'Check the server load (Health page, disk / MySQL). A single slow route usually means a missing index or a slow outside service.',
                [], max(1, $s['slow'])
            );
            $out['opened'][] = self::KEY_SLOW;
        } else {
            $out['resolved_slow'] = Health::resolve(self::KEY_SLOW);
        }
        return $out;
    }
}
