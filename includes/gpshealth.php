<?php
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__ . '/gpstrackers.php';

/**
 * includes/gpshealth.php — map1 #49 (1 Dec 2026): tracker health, one line per bus.
 *
 * A bus can send its place along several paths; the office sees each one with a
 * red / amber / green light, Nepali first, on admin/gps-center.php (and every 30 s
 * from admin/api/gps-fleet.php?health=1 - the same buses.view / schedules.view door):
 *
 *   driver_app   the driver app on a running trip      live_trips.last_ping_at
 *   crew_parked  the crew phone while the bus is parked bus_crew_fix (crew1)
 *   phone        an OwnTracks phone kept on the bus     gps_trackers kind 'phone'
 *   hardware     a hardware GPS (IMEI, Traccar forward) gps_trackers kind 'hardware'
 *
 * Light of one path, from the age of its newest position:
 *   green  <= LIVE_SEC (2 min)            amber  <= GpsFleet::SILENT_SEC (10 min)
 *   red    older / never - only while the bus is on duty (a running trip, or inside
 *          the crew duty window, CrewDuty::window - ops4 #36); off duty it is grey:
 *          a parked bus that sends nothing is not a fault.
 * The bus takes its best path's light (any green = the office can see it).
 *
 * Read-only. Shows bus numbers, path kinds, tracker labels, ages and battery only:
 * no device id / IMEI / key, no driver name or phone. Every reader degrades to
 * "nothing" when a table is missing.
 */
final class GpsHealth
{
    public const LIVE_SEC   = 120;
    public const SILENT_SEC = 600;     // = GpsFleet::SILENT_SEC
    public const LOW_BATT   = 20;      // battery % shown as a warning

    private const ORDER = ['red' => 0, 'amber' => 1, 'green' => 2, 'grey' => 3];

    /** Light of one path. Pure. */
    public static function rag(?int $fixAt, int $now, bool $onDuty): string
    {
        if ($fixAt !== null && $fixAt > 0) {
            $age = $now - $fixAt;
            if ($age <= self::LIVE_SEC) {
                return 'green';
            }
            if ($age <= self::SILENT_SEC) {
                return 'amber';
            }
        }
        return $onDuty ? 'red' : 'grey';
    }

    /**
     * Light of the bus: its best path. No path at all = grey (not set up) - red only
     * when it is on duty, so a bus on the road with nothing that could report is seen.
     * Pure.
     *
     * @param list<array{state: string}> $paths
     */
    public static function busState(array $paths, bool $onDuty): string
    {
        if ($paths === []) {
            return $onDuty ? 'red' : 'grey';
        }
        $states = array_map(static fn(array $p): string => (string) ($p['state'] ?? 'grey'), $paths);
        if (in_array('green', $states, true)) {
            return 'green';
        }
        if (in_array('amber', $states, true)) {
            return 'amber';
        }
        /* a grey path (not expected to speak now, e.g. the parked share during a trip) never hides a red one */
        if (in_array('red', $states, true)) {
            return $onDuty ? 'red' : 'grey';
        }
        return 'grey';
    }

    /** "now" / "4 min" / "3 h" / "2 d" - with the Nepali first. Pure. */
    public static function ago(?int $at, int $now): string
    {
        if ($at === null || $at <= 0) {
            return 'कहिल्यै होइन · never';
        }
        $s = max(0, $now - $at);
        if ($s < 60) {
            return 'अहिले · now';
        }
        if ($s < 3600) {
            $m = intdiv($s, 60);
            return $m . ' मिनेट अघि · ' . $m . ' min ago';
        }
        if ($s < 172800) {
            $h = intdiv($s, 3600);
            return $h . ' घण्टा अघि · ' . $h . ' h ago';
        }
        $d = intdiv($s, 86400);
        return $d . ' दिन अघि · ' . $d . ' d ago';
    }

    /**
     * Every active bus with its paths.
     *
     * @return array{at: int, counts: array<string, int>, buses: list<array<string, mixed>>}
     */
    public static function read(?int $now = null): array
    {
        $now ??= time();
        $ts  = static fn($v): ?int => $v === null || $v === '' ? null : ((int) strtotime((string) $v) ?: null);
        $out = ['at' => $now, 'counts' => ['red' => 0, 'amber' => 0, 'green' => 0, 'grey' => 0], 'buses' => []];
        try {
            $buses = Database::fetchAll('SELECT id, bus_number, bus_name FROM buses WHERE is_active = 1 ORDER BY bus_number, id LIMIT 200');
        } catch (Throwable $e) {
            return $out;
        }
        if ($buses === []) {
            return $out;
        }

        /* the driver app on a running trip (the newest running trip of each bus) */
        $trips = [];
        try {
            if (!class_exists('LiveTrips')) {
                require_once __DIR__ . '/livetrips.php';
            }
            if (LiveTrips::available()) {
                foreach (Database::fetchAll(
                    "SELECT lt.id, COALESCE(lt.bus_id, s.bus_id) AS bus_ref, lt.last_ping_at, lt.started_at
                       FROM live_trips lt LEFT JOIN schedules s ON s.id = lt.schedule_id
                      WHERE lt.status = 'running' AND (s.id IS NULL OR s.status NOT IN ('arrived','cancelled'))
                        AND COALESCE(lt.last_ping_at, lt.started_at, lt.departure_at) >= :since
                      ORDER BY lt.id",
                    ['since' => date('Y-m-d H:i:s', $now - LiveTrips::STALE_TRIP_H * 3600)]
                ) as $r) {
                    $trips[(int) $r['bus_ref']] = $r;   // newest id wins
                }
            }
        } catch (Throwable $e) {
        }

        /* the crew phone while parked (crew1) */
        $crew = [];
        try {
            if (class_exists('LiveTrips') && LiveTrips::crewFixAvailable()) {
                foreach (Database::fetchAll('SELECT bus_id, fix_at, updated_at, batt FROM bus_crew_fix') as $r) {
                    $crew[(int) $r['bus_id']] = $r;
                }
            }
        } catch (Throwable $e) {
        }

        /* OwnTracks phones and hardware GPS */
        $trackers = [];
        $enabled  = true;
        try {
            if (GpsTrackers::tableReady()) {
                $enabled = GpsTrackers::enabled();
                foreach (Database::fetchAll('SELECT id, bus_id, label, kind, is_active, last_seen, last_fix_at, last_batt FROM gps_trackers ORDER BY id') as $r) {
                    $trackers[(int) $r['bus_id']][] = $r;
                }
            }
        } catch (Throwable $e) {
        }

        $dutyOk = false;
        try {
            if (!class_exists('CrewDuty') && is_file(__DIR__ . '/crewduty.php')) {
                require_once __DIR__ . '/crewduty.php';
            }
            $dutyOk = class_exists('CrewDuty');
        } catch (Throwable $e) {
        }

        foreach ($buses as $b) {
            $id   = (int) $b['id'];
            $trip = $trips[$id] ?? null;
            $duty = $dutyOk ? CrewDuty::window($id, 0, $now) : ['state' => 'none', 'from' => null, 'to' => null, 'scheduleId' => null];
            $onDuty = $trip !== null || (string) $duty['state'] === 'on';
            $paths  = [];

            if ($trip !== null) {
                $at = $ts($trip['last_ping_at']);
                $paths[] = ['kind' => 'driver_app', 'label' => '', 'at' => $at, 'state' => self::rag($at, $now, true), 'batt' => null,
                            'note' => $at === null ? 'यात्रा सुरु भयो, स्थान आएन · trip started, no position yet' : ''];
            }
            if (isset($crew[$id])) {
                $c  = $crew[$id];
                $at = $ts($c['fix_at']);
                /* the parked share only runs while no trip runs: with a trip it is the driver app's job, so grey */
                $paths[] = ['kind' => 'crew_parked', 'label' => '', 'at' => $at,
                            'state' => $trip !== null ? ($at !== null && $now - $at <= self::LIVE_SEC ? 'green' : 'grey') : self::rag($at, $now, $onDuty),
                            'batt' => $c['batt'] !== null ? (int) $c['batt'] : null, 'note' => ''];
            }
            foreach ($trackers[$id] ?? [] as $t) {
                $kind = (string) $t['kind'] === 'hardware' ? 'hardware' : 'phone';
                $at   = $ts($t['last_fix_at']);
                $off  = !$enabled || !(int) $t['is_active'];
                $paths[] = ['kind' => $kind, 'label' => Security::clean((string) $t['label'], 60), 'at' => $at,
                            'state' => $off ? 'grey' : self::rag($at, $now, $onDuty),
                            'batt' => $t['last_batt'] !== null ? (int) $t['last_batt'] : null,
                            'note' => $off ? 'बन्द गरिएको · switched off'
                                : ($t['last_seen'] === null ? 'पहिलो report पर्खिँदै · waiting for the first report'
                                : ($at === null ? 'जोडियो, GPS fix छैन · connected, no GPS fix' : ''))];
            }

            /* only paths that could speak count for the bus's light: a switched-off tracker never makes it red */
            $live  = array_values(array_filter($paths, static fn(array $p): bool => $p['note'] !== 'बन्द गरिएको · switched off'));
            $state = self::busState($live, $onDuty);
            $newest = null;
            foreach ($paths as $p) {
                if ($p['at'] !== null && ($newest === null || $p['at'] > $newest)) {
                    $newest = $p['at'];
                }
            }
            $out['counts'][$state]++;
            $out['buses'][] = [
                'busId' => $id, 'bus' => (string) $b['bus_number'], 'name' => (string) ($b['bus_name'] ?? ''),
                'state' => $state, 'onTrip' => $trip !== null, 'onDuty' => $onDuty,
                'duty' => (string) $duty['state'], 'dutyFrom' => $duty['from'], 'dutyTo' => $duty['to'],
                'newest' => $newest, 'paths' => $paths, 'canSpeak' => count($live),
            ];
        }
        usort($out['buses'], static fn(array $x, array $y): int
            => [self::ORDER[$x['state']], $x['bus']] <=> [self::ORDER[$y['state']], $y['bus']]);
        return $out;
    }

    /** The words for a bus light. */
    private static function busWords(array $b): string
    {
        return match ($b['state']) {
            'green' => 'GPS ठीक छ · GPS OK',
            'amber' => 'GPS ढिलो · GPS late',
            'red'   => (int) ($b['canSpeak'] ?? 0) === 0
                ? 'ड्युटीमा छ तर GPS जडान छैन · on duty, no GPS set up'
                : 'GPS बन्द — चालकलाई फोन गर्नुहोस् · GPS silent — call the driver',
            default => (int) ($b['canSpeak'] ?? 0) === 0 ? 'GPS जडान छैन · no GPS set up' : 'ड्युटीमा छैन · off duty',
        };
    }

    private static function dutyWords(array $b, int $now): string
    {
        if (!empty($b['onTrip'])) {
            return '🚌 यात्रामा · on a trip';
        }
        $from = is_int($b['dutyFrom'] ?? null) ? $b['dutyFrom'] : null;
        $to   = is_int($b['dutyTo'] ?? null) ? $b['dutyTo'] : null;
        return match ((string) $b['duty']) {
            'on'     => '🕑 ड्युटीमा' . ($to !== null ? ' ' . date('H:i', $to) . ' सम्म · on duty until ' . date('j M H:i', $to) : ' · on duty'),
            'before' => '⏳ ड्युटी' . ($from !== null ? ' ' . date('j M H:i', $from) . ' देखि · duty from ' . date('j M H:i', $from) : ' आउँदैछ · duty soon'),
            default  => '— २ दिनभित्र यात्रा छैन · no trip in 2 days',
        };
    }

    private const KIND_WORDS = [
        'driver_app'  => '📱 चालकको एप (यात्रामा) · Driver app on the trip',
        'crew_parked' => '🅿️ बसको फोन (पार्क) · Crew phone, parked',
        'phone'       => '📲 OwnTracks फोन · OwnTracks phone',
        'hardware'    => '🛰️ GPS यन्त्र · Hardware GPS',
    ];

    private const STATE_WORDS = [
        'green' => 'ठीक · OK', 'amber' => 'ढिलो · late', 'red' => 'बन्द · silent', 'grey' => 'चलेको छैन · idle',
    ];

    /** The list the page shows (also sent to the page's 30 s refresh). Everything escaped here. */
    public static function html(array $h): string
    {
        $now = (int) ($h['at'] ?? time());
        $e   = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if (($h['buses'] ?? []) === []) {
            return '<p class="gc-hint">सक्रिय बस छैन · no active bus.</p>';
        }
        $c   = $h['counts'];
        $out = '<p class="gh-sum" role="status">'
             . '<span class="gh-dot red"></span>' . (int) $c['red'] . ' बन्द · silent '
             . '<span class="gh-dot amber"></span>' . (int) $c['amber'] . ' ढिलो · late '
             . '<span class="gh-dot green"></span>' . (int) $c['green'] . ' ठीक · OK '
             . '<span class="gh-dot grey"></span>' . (int) $c['grey'] . ' चलेको छैन · idle'
             . '<span class="gc-hint"> · ' . $e(date('H:i:s', $now)) . '</span></p><ul class="gh-list">';
        foreach ($h['buses'] as $b) {
            $out .= '<li class="gh-bus ' . $e($b['state']) . '" data-bus="' . (int) $b['busId'] . '"><details'
                  . ($b['state'] === 'red' ? ' open' : '') . '><summary><span class="gh-dot ' . $e($b['state']) . '" aria-hidden="true"></span>'
                  . '<b class="gc-plate">' . $e($b['bus']) . '</b><span class="gh-words">' . $e(self::busWords($b)) . '</span>'
                  . '<span class="gh-when">' . $e($b['newest'] !== null ? self::ago($b['newest'], $now) : '') . '</span></summary>'
                  . '<p class="gh-duty">' . $e(self::dutyWords($b, $now)) . '</p>';
            if ($b['paths'] === []) {
                $out .= '<p class="gc-hint">कुनै GPS बाटो छैन: चालकको एप लगइन वा माथिको फारमबाट फोन / GPS जोड्नुहोस् · no GPS path: log the driver app in, or connect a phone / GPS above.</p>';
            } else {
                $out .= '<ul class="gh-paths">';
                foreach ($b['paths'] as $p) {
                    $batt = $p['batt'] !== null ? ' · 🔋 ' . (int) $p['batt'] . '%' . ((int) $p['batt'] < self::LOW_BATT ? ' ⚠️' : '') : '';
                    $out .= '<li><span class="gh-dot ' . $e($p['state']) . '" aria-hidden="true"></span><span>'
                          . '<b>' . $e(self::KIND_WORDS[$p['kind']] ?? $p['kind']) . '</b>'
                          . ($p['label'] !== '' ? ' <small>' . $e($p['label']) . '</small>' : '')
                          . '<br><small>' . $e(self::STATE_WORDS[$p['state']] ?? $p['state']) . ' · ' . $e(self::ago($p['at'], $now)) . $e($batt)
                          . ($p['note'] !== '' ? ' · ' . $e($p['note']) : '') . '</small></span></li>';
                }
                $out .= '</ul>';
            }
            $out .= '</details></li>';
        }
        return $out . '</ul>';
    }
}
