<?php
/**
 * =====================================================================
 *  includes/navlive.php - SHARI NAV live (Phase 2, 22 Oct 2026).
 *
 *  Owner: "share trip progress like Google, live S Hari buses on the map,
 *  road reports like Waze - free, on our own VPS, no Firebase".
 *
 *    nav_shares   a rider's live trip (follow link = token)
 *    nav_reports  road reports (accident, landslide, border queue ...)
 *    nav_sync     a signed-in customer's saved places (later)
 *
 *  Push: the endpoints write the table, then publish() drops one UDP
 *  datagram on 127.0.0.1:8091. The hub (live/shg-live.php, systemd
 *  shg-live) fans it out to the phones listening on wss://…/live/.
 *  The datagram is signed with the key in /var/lib/shg-live/key, so only
 *  this box can publish. No hub, no key, no WebSocket - the pages fall
 *  back to /api/nav-live.php (long-poll), which reads the same tables.
 *
 *  Channels:  share:<token>   bus   rep
 *             trk:<hash>   map2 (1 Dec 2026): ONE departure's coach, for the
 *                          passengers' road map on track.php (trackChannel)
 * ===================================================================== */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/etaalerts.php';

final class NavLive
{
    public const HUB_UDP   = 'udp://127.0.0.1:8091';
    public const KEY_FILE  = '/var/lib/shg-live/key';
    public const SHARE_H   = 4;          /* a share stops by itself after 4 h */
    public const NEAR_KM   = 30.0;       /* reports shown around the rider */
    public const BUS_CACHE = 1;         /* seconds one bus snapshot is reused */

    /** kind => [minutes it lives, emoji] (owner's list, 21 Oct 2026) */
    public const KINDS = [
        'accident'  => [60, '💥'],
        'police'    => [45, '👮'],
        'jam'       => [30, '🚗'],
        'roadwork'  => [7 * 1440, '🚧'],
        'closed'    => [12 * 60, '⛔'],
        'flood'     => [6 * 60, '🌊'],
        'landslide' => [24 * 60, '⛰️'],
        'pothole'   => [30 * 1440, '🕳️'],
        'animal'    => [20, '🐄'],
        'fog'       => [3 * 60, '🌫️'],
        'border'    => [2 * 60, '🛂'],
    ];

    /* ---------------------------------------------------------------
     *  Push
     * ------------------------------------------------------------- */

    private static ?string $key = null;

    public static function key(): string
    {
        if (self::$key === null) {
            $k = @file_get_contents(self::KEY_FILE);
            self::$key = is_string($k) ? trim($k) : '';
        }
        return self::$key;
    }

    /** Fire and forget: a hub that is down never slows or breaks the caller. */
    public static function publish(string $channel, array $data): void
    {
        $key = self::key();
        if ($key === '') {
            return;
        }
        $json = json_encode(['ch' => $channel, 'd' => $data, 't' => (int) round(microtime(true) * 1000)],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || strlen($json) > 60000) {
            return;
        }
        $s = @stream_socket_client(self::HUB_UDP, $errno, $errstr, 0.2);
        if ($s === false) {
            return;
        }
        @fwrite($s, hash_hmac('sha256', $json, $key) . "\n" . $json);
        @fclose($s);
    }

    /* ---------------------------------------------------------------
     *  Map Wave 0 switches (30 Nov 2026, MAP-100 #98 / #99)
     * ------------------------------------------------------------- */

    /** KILL SWITCH: 0 = every public bus answer (nav-buses, long-poll, WebSocket) is empty. Default on. */
    public static function publicFeedOn(): bool
    {
        return Settings::getBool('map_public_feed_on', true);
    }

    /** #98: a placeholder plate (XXXX-02, no number entered yet) never reaches the public map. 0 = rollback. */
    public static function hidePlaceholders(): bool
    {
        return Settings::getBool('map_hide_placeholder_buses_on', true);
    }

    /** KILL SWITCH (shared with WhereIs::linksOn): 0 = no follow link of a shared trip opens. Default on. */
    public static function followLinksOn(): bool
    {
        return Settings::getBool('map_track_links_on', true);
    }

    /** Fresh accepted fixes fan out once for all map viewers; no per-viewer polling load. */
    public static function gpsChanged(): void
    {
        @unlink(sys_get_temp_dir() . '/shg-navlive-bus-v3.json');
        if (self::key() === '') { return; }
        $lockFile = sys_get_temp_dir() . '/shg-gps-push.lock';
        $lock = @fopen($lockFile, 'c+');
        if (is_resource($lock)) { @chown($lockFile, 'www-data'); @chgrp($lockFile, 'www-data'); @chmod($lockFile, 0660); }
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) { if (is_resource($lock)) fclose($lock); return; }
        try {
            $now = microtime(true); rewind($lock); $previous = (float) stream_get_contents($lock);
            if ($now - $previous < 0.2) { return; }
            rewind($lock); ftruncate($lock, 0); fwrite($lock, (string) $now); fflush($lock);
            self::publish('bus', self::buses());
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /* ---------------------------------------------------------------
     *  map2 (1 Dec 2026, MAP-100 Wave 2): the track map's own push
     *
     *  track.php hands its road map the name of ONE channel - a keyed hash
     *  of the departure, given out only after WhereIs::authorised - and the
     *  coach's position is pushed there the moment a fix arrives (driver
     *  app ping, GPS tracker) plus a 5 s sweep in cron/nav-live.php (the
     *  older shared livebus key, and "not live any more"). The frame holds
     *  ONLY what the public bus feed already shows of a coach: position,
     *  speed, heading, accuracy, fix time and its place on the road line.
     *  No PNR, no stop, no crew, no passenger. Nothing is computed for a
     *  departure nobody is watching (the hub's stats list the channels).
     *  The page keeps its 15 s poll as the authority (ETA, state, stops).
     *  Switch track_push_on (default on; 0 = the page polls as before).
     * ------------------------------------------------------------- */

    public const TRACK_MIN_GAP = 2.0;   /* seconds between two frames of one departure */

    public static function trackPushOn(): bool
    {
        return Settings::getBool('track_push_on', true);
    }

    /** trk:<32 hex> for one departure; '' without the hub key (then the page never opens a socket). */
    public static function trackChannel(int $scheduleId): string
    {
        $key = self::key();
        return $key === '' || $scheduleId <= 0 ? '' : 'trk:' . substr(hash_hmac('sha256', 'trk|' . $scheduleId, $key), 0, 32);
    }

    /**
     * The trk channels someone is subscribed to right now (hub stats, at
     * most 30 s old), as their 32 hex names; null = no fresh stats.
     *
     * @return list<string>|null
     */
    public static function trackWatched(): ?array
    {
        $st = json_decode((string) @file_get_contents('/run/shg-live/stats.json'), true);
        if (!is_array($st) || time() - (int) ($st['t'] ?? 0) >= 30) {
            return null;
        }
        return array_values(array_filter((array) ($st['trk'] ?? []), 'is_string'));
    }

    /**
     * What a departure's track map may be pushed: the coach-level part of
     * WhereIs::core() - the same fix (EtaAlerts::fixForTrip), the same 25 km
     * route band, the same road km. Not live = {live:false} only.
     *
     * @return array<string,mixed>
     */
    public static function trackFrame(int $scheduleId, int $routeId, ?int $now = null): array
    {
        $now = $now ?? time();
        require_once __DIR__ . '/whereis.php';
        [$fix, , $age] = EtaAlerts::fixForTrip($scheduleId, $routeId, $now);
        if ($fix === null) {
            return ['live' => false];
        }
        $geo = EtaAlerts::routeLine($routeId);
        $pos = EtaAlerts::locate($geo, (float) $fix['lat'], (float) $fix['lng']);
        if ($pos === null || $pos['off'] > EtaAlerts::OFF_ROUTE_KM) {
            return ['live' => false];
        }
        $brg = $fix['bearing'] ?? ($fix['brg'] ?? null);
        return [
            'live'  => true,
            'lat'   => round((float) $fix['lat'], 6),
            'lng'   => round((float) $fix['lng'], 6),
            'kmh'   => isset($fix['kmh']) && $fix['kmh'] !== null ? (int) round((float) $fix['kmh']) : null,
            'brg'   => $brg !== null && is_numeric($brg) ? (int) round((float) $brg) : null,
            'acc'   => isset($fix['acc']) && is_numeric($fix['acc']) ? (int) round((float) $fix['acc']) : null,
            'fixAt' => ($now - max(0, (int) ($age ?? 0))) * 1000,
            'road'  => WhereIs::roadAt($routeId, (float) $fix['lat'], (float) $fix['lng']),
        ];
    }

    /**
     * Push one departure's frame - only when its channel is watched, the
     * switches are on, and not more often than TRACK_MIN_GAP. Never throws,
     * never costs the caller more than a few small queries + one UDP datagram.
     *
     * @param list<string>|null $watched trackWatched(), when the caller already has it
     */
    public static function publishTrip(int $scheduleId, ?array $watched = null): bool
    {
        try {
            $ch = self::trackChannel($scheduleId);
            if ($ch === '' || !self::trackPushOn() || !self::followLinksOn()) {
                return false;
            }
            $watched ??= self::trackWatched();
            if ($watched === null || !in_array(substr($ch, 4), $watched, true)) {
                return false;
            }
            $gapFile = sys_get_temp_dir() . '/shg-trk-' . substr($ch, 4, 12) . '.t';
            $prev = (float) @file_get_contents($gapFile);
            $t = microtime(true);
            if ($t - $prev < self::TRACK_MIN_GAP) {
                return false;
            }
            @file_put_contents($gapFile, (string) $t);
            $routeId = (int) Database::scalar('SELECT route_id FROM schedules WHERE id = :s', ['s' => $scheduleId], 0);
            if ($routeId <= 0) {
                return false;
            }
            self::publish($ch, self::trackFrame($scheduleId, $routeId));
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * cron/nav-live.php, every 5 s: the departures around now whose channel
     * someone watches get a fresh frame (the shared livebus key has no ping
     * of its own, and a coach that went silent must turn "not live").
     *
     * @return int frames pushed
     */
    public static function trackSweep(?int $now = null): int
    {
        if (self::key() === '' || !self::trackPushOn()) {
            return 0;
        }
        $watched = self::trackWatched();
        if ($watched === null || $watched === []) {
            return 0;
        }
        $now = $now ?? time();
        $n = 0;
        $ids = Database::fetchAll(
            "SELECT id FROM schedules WHERE status IN ('scheduled','departed') AND travel_date BETWEEN :a AND :b",
            ['a' => date('Y-m-d', $now - 2 * 86400), 'b' => date('Y-m-d', $now)]
        );
        foreach ($ids as $r) {
            if (self::publishTrip((int) $r['id'], $watched)) {
                $n++;
            }
        }
        return $n;
    }

    /* ---------------------------------------------------------------
     *  Small helpers
     * ------------------------------------------------------------- */

    public static function ms(?string $sqlTime): ?int
    {
        return $sqlTime === null || $sqlTime === '' ? null : (int) strtotime($sqlTime) * 1000;
    }

    public static function geohash(float $lat, float $lng, int $len = 6): string
    {
        $b32 = '0123456789bcdefghjkmnpqrstuvwxyz';
        $la = [-90.0, 90.0]; $lo = [-180.0, 180.0];
        $out = ''; $bit = 0; $ch = 0; $even = true;
        while (strlen($out) < $len) {
            if ($even) { $mid = ($lo[0] + $lo[1]) / 2; if ($lng >= $mid) { $ch = ($ch << 1) | 1; $lo[0] = $mid; } else { $ch <<= 1; $lo[1] = $mid; } }
            else       { $mid = ($la[0] + $la[1]) / 2; if ($lat >= $mid) { $ch = ($ch << 1) | 1; $la[0] = $mid; } else { $ch <<= 1; $la[1] = $mid; } }
            $even = !$even;
            if (++$bit === 5) { $out .= $b32[$ch]; $bit = 0; $ch = 0; }
        }
        return $out;
    }

    /**
     * Who is reporting / voting, without knowing who it is: the phone sends a
     * random id it made (X-SHG-Dev, 32 hex), we keep only a keyed hash.
     */
    public static function device(): string
    {
        $dev = strtolower((string) ($_SERVER['HTTP_X_SHG_DEV'] ?? ''));
        if (preg_match('/^[a-f0-9]{32}$/', $dev) !== 1) {
            $dev = 'ip:' . Security::clientIp();
        }
        return hash_hmac('sha256', $dev, defined('APP_KEY') ? (string) APP_KEY : 'shg-nav');
    }

    public static function inArea(float $lat, float $lng): bool
    {
        return $lat > 5 && $lat < 40 && $lng > 60 && $lng < 100;
    }

    /* ---------------------------------------------------------------
     *  Shares
     * ------------------------------------------------------------- */

    public static function share(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            return null;
        }
        return Database::fetch('SELECT * FROM nav_shares WHERE token = :t LIMIT 1', ['t' => $token]);
    }

    /** What a follower may see. Never the secret. */
    public static function shareOut(array $r, bool $withRoute = false): array
    {
        $status = (string) $r['status'];
        if ($status === 'live' && strtotime((string) $r['expires_at']) < time()) {
            $status = 'ended';
        }
        $out = [
            'dest'    => ['name' => (string) $r['dest_name'], 'lat' => (float) $r['dest_lat'], 'lng' => (float) $r['dest_lng']],
            'mode'    => (string) $r['mode'],
            'pos'     => $r['last_lat'] === null ? null : [
                'lat' => (float) $r['last_lat'], 'lng' => (float) $r['last_lng'],
                'kmh' => $r['last_speed'] === null ? null : (float) $r['last_speed'],
                'hd'  => $r['last_heading'] === null ? null : (int) $r['last_heading'],
            ],
            'left'    => $r['left_m'] === null ? null : (int) $r['left_m'],
            'eta'     => self::ms($r['eta_at']),
            'status'  => $status,
            'updated' => self::ms($r['updated_at']),
            'expires' => self::ms($r['expires_at']),
        ];
        if ($withRoute) {
            $out['route'] = (string) ($r['route'] ?? '');
        }
        return $out;
    }

    /* ---------------------------------------------------------------
     *  Reports
     * ------------------------------------------------------------- */

    public static function reportOut(array $r): array
    {
        return [
            'id' => (int) $r['id'], 'kind' => (string) $r['kind'],
            'lat' => (float) $r['lat'], 'lng' => (float) $r['lng'],
            'hd' => $r['heading'] === null ? null : (int) $r['heading'],
            'note' => (string) $r['note'], 'at' => self::ms($r['created_at']), 'exp' => self::ms($r['expires_at']),
            'up' => (int) $r['up'], 'down' => (int) $r['down'],
            'status' => strtotime((string) $r['expires_at']) < time() ? 'expired' : (string) $r['status'],
        ];
    }

    /** Active reports within NEAR_KM of a point (bounding box, then exact). */
    public static function reportsNear(float $lat, float $lng, float $km = self::NEAR_KM): array
    {
        $dLat = $km / 111.0;
        $dLng = $km / max(1.0, 111.0 * cos(deg2rad($lat)));
        $rows = Database::fetchAll(
            "SELECT * FROM nav_reports
              WHERE status = 'active' AND expires_at > :now
                AND lat BETWEEN :la1 AND :la2 AND lng BETWEEN :lo1 AND :lo2
              ORDER BY created_at DESC LIMIT 200",
            ['now' => date('Y-m-d H:i:s'), 'la1' => $lat - $dLat, 'la2' => $lat + $dLat, 'lo1' => $lng - $dLng, 'lo2' => $lng + $dLng]
        );
        $out = [];
        foreach ($rows as $r) {
            if (EtaAlerts::haversineKm($lat, $lng, (float) $r['lat'], (float) $r['lng']) <= $km) {
                $out[] = self::reportOut($r);
            }
        }
        return $out;
    }

    /* ---------------------------------------------------------------
     *  S Hari coaches on the road now
     * ------------------------------------------------------------- */

    /**
     * Every coach with a usable position: where it is, where it is going,
     * its next boarding stop and minutes to it. The same honesty rules as the
     * track page (EtaAlerts::fixForTrip): no fresh, accurate fix = not shown.
     */
    public static function buses(?int $now = null): array
    {
        $snapshotMs = $now === null ? (int) round(microtime(true) * 1000) : $now * 1000;
        $now = $now ?? time();
        $offFile = sys_get_temp_dir() . '/shg-navlive-off.stamp';
        if (!self::publicFeedOn()) {
            /* kill switch: the same shape every page already handles for "no coach on the road".
               Review fix: 't' is the moment the switch was first seen off (a stamp file), not
               "now" - so the long-poll delivers the empty state once and then waits as usual
               (a fresh t on every call answered each poll at once, ~5x the requests). */
            if (!is_file($offFile)) {
                @touch($offFile, intdiv($snapshotMs, 1000));
            }
            clearstatcache(true, $offFile);
            $offMs = is_file($offFile) ? (int) filemtime($offFile) * 1000 : 0;
            return ['t' => $offMs > 0 ? $offMs : $snapshotMs, 'buses' => [], 'gps' => [], 'fleet' => [], 'off' => true];
        }
        if (is_file($offFile)) {
            @unlink($offFile);                          // back on: the next off period gets its own moment
        }
        $hide = self::hidePlaceholders();
        require_once __DIR__ . '/fleet.php';
        $file = sys_get_temp_dir() . '/shg-navlive-bus-v3.json';
        if (is_file($file) && $now - (int) filemtime($file) < self::BUS_CACHE) {
            $c = json_decode((string) @file_get_contents($file), true);
            if (is_array($c)) {
                return $c;
            }
        }
        $out = [];
        $routeEnds = [];
        $cands = EtaAlerts::candidates($now);
        /* 23 Oct 2026: a coach the driver app is running with a fresh fix stays on the public map for its whole
           30-36 h run - candidates() alone stops at departure + 16 h, so long-haul coaches vanished mid-trip. */
        try {
            require_once __DIR__ . '/livetrips.php';
            $have = array_fill_keys(array_map(static fn (array $c): int => (int) $c['id'], $cands), true);
            foreach (LiveTrips::runningWithFix($now) as $lt) {
                if (!isset($have[(int) $lt['id']])) {
                    unset($lt['fix']);
                    $cands[] = $lt;
                    $have[(int) $lt['id']] = true;
                }
            }
        } catch (Throwable $e) {
            Logger::warning('NavLive: running trips not merged: ' . $e->getMessage(), [], 'nav');
        }
        /* the coach's number plate (22 Oct 2026, owner: "gaadi number wise") */
        $plates = [];
        if ($cands !== []) {
            try {
                $ids = array_map(static fn (array $c): int => (int) $c['id'], $cands);
                foreach (Database::fetchAll(
                    'SELECT s.id, b.bus_number, b.bus_name FROM schedules s JOIN buses b ON b.id = s.bus_id WHERE s.id IN (' . implode(',', $ids) . ')'
                ) as $r) {
                    // a placeholder plate is never shown: the real trip still is, without a number
                    $plates[(int) $r['id']] = [$hide ? Fleet::publicNumber((string) $r['bus_number']) : (string) $r['bus_number'], (string) $r['bus_name']];
                }
            } catch (Throwable $e) {
                $plates = [];
            }
        }
        foreach ($cands as $c) {
            [$fix, , $age] = EtaAlerts::fixForTrip((int) $c['id'], (int) $c['route_id'], $now);
            if ($fix === null) {
                continue;
            }
            $etas = EtaAlerts::stopEtas((int) $c['route_id'], $fix, $now);
            $next = $etas !== [] ? reset($etas) : null;
            /* how far along from -> to (0-100), from the route's own first and
               last surveyed stop: the home card's moving coach. Null = unknown. */
            $pct = null;
            $ends = $routeEnds[(int) $c['route_id']] ??= self::routeEnds((int) $c['route_id']);
            if ($ends !== null) {
                $a = EtaAlerts::haversineKm($ends[0], $ends[1], (float) $fix['lat'], (float) $fix['lng']);
                $b = EtaAlerts::haversineKm((float) $fix['lat'], (float) $fix['lng'], $ends[2], $ends[3]);
                $pct = $a + $b > 1 ? (int) round($a / ($a + $b) * 100) : null;
            }
            $out[] = [
                'id'    => (int) $c['id'],
                'from'  => (string) $c['from_city'],
                'to'    => (string) $c['to_city'],
                'dep'   => substr((string) $c['dep_time'], 0, 5),
                'bus'   => $plates[(int) $c['id']][0] ?? '',
                'busName' => $plates[(int) $c['id']][1] ?? '',
                'lat'   => round((float) $fix['lat'], 7),
                'lng'   => round((float) $fix['lng'], 7),
                'kmh'   => $fix['kmh'] === null ? null : (int) round((float) $fix['kmh']),
                'brg'   => isset($fix['brg']) && $fix['brg'] !== null ? (int) $fix['brg'] : null,
                'pct'   => $pct,
                'age'   => $age === null ? null : (int) $age,
                'fixAt' => $age === null ? null : ($now - (int) $age) * 1000,
                'acc' => isset($fix['acc']) ? (float) $fix['acc'] : null,
                'next'  => $next,
            ];
        }
        // Public status is separate from scheduled trips; explicit per-bus sharing may publish fresh GPS without a trip.
        $fleet = [];
        $gps = [];
        try {
            require_once __DIR__ . '/gpsfleet.php';
            $live = array_fill_keys(array_column($out, 'bus'), true);
            $devices = GpsFleet::snapshot($now)['devices'];
            foreach (GpsFleet::publicPoints($devices, $now) as $point) {
                if ($hide && Fleet::isPlaceholder((string) $point['bus'])) { continue; }   // #98: no bus without a real number on the public map
                if (!isset($live[$point['bus']])) { $gps[] = $point; $live[$point['bus']] = true; }
            }
            foreach ($devices as $device) {
                $plate = $device['bus'];
                if ($hide && Fleet::isPlaceholder((string) $plate)) { continue; }
                $status = isset($live[$plate]) ? 'live' : ($device['state'] === 'live' ? 'ready' : $device['state']);
                $fleet[$plate] = ['bus' => $plate, 'state' => $status];
            }
        } catch (Throwable $e) {
            Logger::warning('NavLive: GPS health unavailable', [], 'nav');
        }
        $snap = ['t' => $snapshotMs, 'buses' => $out, 'gps' => $gps, 'fleet' => array_values($fleet)];
        @file_put_contents($file . '.tmp', json_encode($snap, JSON_UNESCAPED_UNICODE));
        @chown($file . '.tmp', 'www-data'); @chgrp($file . '.tmp', 'www-data'); @chmod($file . '.tmp', 0660);
        @rename($file . '.tmp', $file);
        return $snap;
    }

    /**
     * [lat, lng] of a route's first and last surveyed boarding stop, or null.
     *
     * @return array{0:float,1:float,2:float,3:float}|null
     */
    private static function routeEnds(int $routeId): ?array
    {
        try {
            $rows = Database::fetchAll(
                'SELECT latitude, longitude FROM route_stops
                  WHERE route_id = :r AND is_active = 1 AND latitude IS NOT NULL AND longitude IS NOT NULL
                  ORDER BY sort_order, id',
                ['r' => $routeId]
            );
        } catch (Throwable $e) {
            return null;
        }
        if (count($rows) < 2) {
            return null;
        }
        $f = $rows[0];
        $l = $rows[count($rows) - 1];
        return [(float) $f['latitude'], (float) $f['longitude'], (float) $l['latitude'], (float) $l['longitude']];
    }

    /* ---------------------------------------------------------------
     *  Device sync (api/nav-sync.php)
     * ------------------------------------------------------------- */

    public const SYNC_MAX_ITEMS = 400;
    public const SYNC_LIST_KEEP = 100;      /* trip:* and visit:* are append-only lists */
    public const SYNC_TOMB_DAYS = 30;

    /**
     * Merge what a device sent into the stored items: per key the newer t
     * wins; tombstones go after 30 days; a clear:<list> drops that list's
     * older entries; each list keeps its newest 100. Pure, so it is tested.
     *
     * @param array<string, array<string,mixed>> $items stored
     * @param array<string, mixed>               $in    sent by the device
     * @return array<string, array<string,mixed>>
     */
    public static function syncMerge(array $items, array $in, int $nowMs): array
    {
        foreach ($in as $k => $it) {
            $k = (string) $k;
            if (preg_match('/^[a-z]{2,8}(:[A-Za-z0-9.,:_-]{1,80})?$/', $k) !== 1 || !is_array($it) || !is_numeric($it['t'] ?? null)) {
                continue;
            }
            $t = (float) $it['t'];
            if ($t < $nowMs - 5 * 365 * 86400000.0 || $t > $nowMs + 86400000.0) {
                continue;                                    /* a phone with a wild clock */
            }
            if (!isset($items[$k]) || $t > (float) ($items[$k]['t'] ?? 0)) {
                $items[$k] = !empty($it['del']) ? ['t' => $t, 'del' => true] : ['t' => $t, 'v' => $it['v'] ?? null];
            }
        }
        $old = $nowMs - self::SYNC_TOMB_DAYS * 86400000.0;
        $lists = [];
        foreach ($items as $k => $it) {
            $pre = strstr($k, ':', true);
            if (!empty($it['del']) && (float) $it['t'] < $old) {
                unset($items[$k]);
            } elseif ($pre === 'trip' || $pre === 'visit') {
                $clear = $items['clear:' . $pre]['t'] ?? null;
                if ($clear !== null && (float) $it['t'] <= (float) $clear) {
                    unset($items[$k]);
                } else {
                    $lists[$pre][$k] = (float) $it['t'];
                }
            }
        }
        foreach ($lists as $keys) {
            arsort($keys);
            foreach (array_slice(array_keys($keys), self::SYNC_LIST_KEEP) as $k) {
                unset($items[$k]);
            }
        }
        return $items;
    }

    /* ---------------------------------------------------------------
     *  Housekeeping (cron/nav-live.php, hourly)
     * ------------------------------------------------------------- */

    public static function purge(): array
    {
        $cut = date('Y-m-d H:i:s', time() - 86400);
        return [
            'shares'  => Database::run('DELETE FROM nav_shares WHERE updated_at < :c OR expires_at < :c2', ['c' => $cut, 'c2' => $cut]),
            'reports' => Database::run('DELETE FROM nav_reports WHERE expires_at < :c', ['c' => $cut]),
        ];
    }
}
