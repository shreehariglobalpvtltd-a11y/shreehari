<?php
/**
 * FeederMap - how the towns of Gujarat reach the bus (cs2, 28 Dec 2026, owner: "Mehsana, Rajkot, Surat bata Ahmedabad aune,
 * tyahabata gadi jane"). The main bus road is the route's own stored road (RouteGeo); a town that the bus does not call at has a
 * branch to the yard at Ahmedabad. A picture and head counts only: no booking, pickup or time is changed by it.
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Forbidden'); }

final class FeederMap
{
    public const YARD  = ['name' => 'Ahmedabad (Nana Chiloda)', 'lat' => 23.1710, 'lng' => 72.6230];
    /* database/upgrade-2026-10-31-routine-live.php, the town centres the office already uses */
    public const TOWNS = ['Mehsana' => [23.5880, 72.3693], 'Palanpur' => [24.1725, 72.4381], 'Himatnagar' => [23.5980, 72.9630], 'Rajkot' => [22.3039, 70.8022], 'Godhra' => [22.7788, 73.6143]];
    private const MAIN = ['Surat' => [21.1702, 72.8311], 'Vadodara' => [22.3072, 73.1812], 'Rupaidiha' => [28.0290, 81.6160], 'Nepalgunj' => [28.0500, 81.6167]];
    private const KV   = 'feeder_road';

    /** @return array{yard:array,main:list<array{0:float,1:float}>,mainReal:bool,points:list<array>,branches:list<array>} */
    public static function data(): array
    {
        require_once __DIR__ . '/quickticket.php';
        require_once __DIR__ . '/routegeo.php';
        $main = [];
        foreach (QuickTicket::routes() as $r) {
            if ((string) $r['direction'] !== 'toNepal') { continue; }
            try {
                $g = RouteGeo::load((int) $r['id']);
                if ($g !== null) {
                    $step = max(1, intdiv(count($g['lat']), 1500));
                    foreach ($g['lat'] as $i => $la) {
                        if ($i % $step === 0 || $i === count($g['lat']) - 1) { $main[] = [round($g['lng'][$i], 5), round($la, 5)]; }
                    }
                }
            } catch (Throwable $e) {
                Logger::warning('feeder map: main road not read', ['e' => $e->getMessage()]);
            }
            break;
        }
        $real = $main !== [];
        if (!$real) {
            foreach ([self::MAIN['Surat'], self::MAIN['Vadodara'], [self::YARD['lat'], self::YARD['lng']], self::MAIN['Rupaidiha']] as $p) { $main[] = [$p[1], $p[0]]; }
        }
        $kept = [];
        try {
            foreach (Database::fetchAll('SELECT kkey, kvalue FROM kv_store WHERE kscope = :s', ['s' => self::KV]) as $k) { $kept[(string) $k['kkey']] = json_decode((string) $k['kvalue'], true); }
        } catch (Throwable $e) { /* straight lines */ }
        $br = [];
        foreach (self::TOWNS as $n => [$la, $ln]) {
            $k    = $kept[$n] ?? null;
            $br[] = ['name' => $n, 'lat' => $la, 'lng' => $ln, 'km' => (float) ($k['km'] ?? 0), 'real' => !empty($k['line']), 'line' => !empty($k['line']) ? $k['line'] : [[$ln, $la], [self::YARD['lng'], self::YARD['lat']]]];
        }
        $pts = [];
        foreach (self::MAIN as $n => [$la, $ln]) { $pts[] = ['name' => $n, 'lat' => $la, 'lng' => $ln]; }
        return ['yard' => self::YARD, 'main' => $main, 'mainReal' => $real, 'points' => $pts, 'branches' => $br];
    }

    /** Passengers by pickup town on one day's bus to Nepal. Numbers only. @return array<string,int> */
    public static function heads(string $date): array
    {
        require_once __DIR__ . '/boarding.php';
        $out = [];
        foreach (Database::fetchAll("SELECT l.boarding_stop AS s, COUNT(p.id) AS n FROM booking_legs l JOIN bookings b ON b.id = l.booking_id JOIN booking_passengers p ON p.leg_id = l.id JOIN schedules sc ON sc.id = l.schedule_id JOIN routes r ON r.id = sc.route_id
             WHERE sc.travel_date = :d AND b.status IN ('confirmed', 'completed') AND r.to_city IN ('Rupaidiha', 'Nepalgunj') GROUP BY l.boarding_stop", ['d' => $date]) as $r) {
            $n = (string) Boarding::stopDisplay((string) $r['s'])['name'];
            $out[$n] = ($out[$n] ?? 0) + (int) $r['n'];
        }
        arsort($out);
        return $out;
    }

    /** CLI, once: the branch roads from our own route engine. @return array<string,string> town => what happened */
    public static function build(): array
    {
        require_once __DIR__ . '/routegeo.php';
        $say = [];
        foreach (self::TOWNS as $n => [$la, $ln]) {
            $r = RouteGeo::valhalla([['lat' => $la, 'lng' => $ln], ['lat' => self::YARD['lat'], 'lng' => self::YARD['lng']]], 25);
            if (empty($r['ok'])) { $say[$n] = 'no: ' . $r['error']; continue; }
            $step = max(1, intdiv(count($r['pts']), 300));
            $line = [];
            foreach ($r['pts'] as $i => $p) { if ($i % $step === 0 || $i === count($r['pts']) - 1) { $line[] = [round($p[1], 5), round($p[0], 5)]; } }
            Database::run("INSERT INTO kv_store (kscope, kkey, kvalue) VALUES (:s, :k, :v) ON DUPLICATE KEY UPDATE kvalue = VALUES(kvalue)", ['s' => self::KV, 'k' => $n, 'v' => json_encode(['km' => round((float) $r['routerKm'], 1), 'line' => $line])]);
            $say[$n] = round((float) $r['routerKm']) . ' km';
        }
        return $say;
    }
}
