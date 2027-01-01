<?php
/**
 * /api/pos-pins.php - the map link of every pickup and every counter, filled in, changed or taken away from the ticket app
 * (ec1, 2 Jan 2027, owner: "link khali xardinu, m varxu, paxi edit delete add ni garna milos").
 *   GET                          { stops: [{name, mark, map}], desks: [{code, name, map}] }   map '' = none: the ticket prints no place QR
 *   POST {stop|desk, map}        map = a Google Maps link (the short one from the phone too) or "lat,lng"; '' = take it away
 * The office only. A place standing on several runs has one link. Audited old -> new.
 */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/counterdesk.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/locationmaps.php';
try {
    header('Cache-Control: no-store');
    $staff = Auth::staffActive();
    if ($staff === null || !in_array((string) $staff['role'], ['superadmin', 'manager'], true)) {
        Response::error('लोकेसन अफिसले मात्र राख्न सक्छ · Only the office sets places', 403);
    }
    $me = (int) $staff['id'];
    Security::requireRateLimit('pos_pins', 'admin:' . $me, 120, 300);
    $live = ' FROM route_stops s JOIN routes r ON r.id = s.route_id WHERE r.is_active = 1 AND s.is_active = 1';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        Security::requireCsrf();
        $in   = Response::input();
        $str  = static fn(string $k, int $n): string => trim(is_string($in[$k] ?? null) ? mb_substr((string) $in[$k], 0, $n) : '');
        $stop = $str('stop', 191);
        $code = $str('desk', 20);
        $map  = $str('map', 2000);
        $pin  = null;
        if ($map !== '') {
            /* only Google's own addresses are followed: a pasted link must not make the server visit anything else */
            $host = strtolower((string) parse_url($map, PHP_URL_HOST));
            $pin  = $host === '' || preg_match('/(^|\.)(google\.(?:com|co\.in|com\.np)|goo\.gl)$/', $host) === 1 ? LocationMaps::coords(LocationMaps::expand($map)) : null;
            if ($pin === null) {
                Response::error('यो लिंकमा ठाउँ भेटिएन — Google Maps मा ठाउँ थिचेर Share → Copy link गर्नुहोस् · No place found in that link', 422);
            }
            if ($pin['lat'] < 6 || $pin['lat'] > 36 || $pin['lng'] < 68 || $pin['lng'] > 98) {
                Response::error('यो ठाउँ भारत वा नेपालमा छैन — लिंक हेर्नुहोस् · Not in India or Nepal', 422);
            }
        }
        if ($code !== '') {
            $d = CounterDesk::get($code);
            if ($d === null) {
                Response::error('काउन्टर भेटिएन · Unknown counter', 404);
            }
            $was = ['map_url' => $d['map_url'] ?? null, 'lat' => $d['lat'] ?? null, 'lng' => $d['lng'] ?? null];
            $new = ['map_url' => $pin !== null ? Ticket::mapLink($pin) : null, 'lat' => $pin['lat'] ?? null, 'lng' => $pin['lng'] ?? null];
            Database::run('UPDATE counter_locations SET map_url = :m, lat = :a, lng = :g WHERE code = :c', ['m' => $new['map_url'], 'a' => $new['lat'], 'g' => $new['lng'], 'c' => (string) $d['code']]);
            Logger::audit('counter.pin', 'counter_location', (string) $d['code'], $was, $new, 'map place set in the ticket app by admin #' . $me);
        } else {
            $rows = $stop === '' ? [] : Database::fetchAll('SELECT s.id, s.latitude, s.longitude' . $live . ' AND s.stop_name = :n', ['n' => $stop]);
            if ($rows === []) {
                Response::error('ठाउँ भेटिएन · Unknown place', 404);
            }
            foreach ($rows as $r) {
                Database::run('UPDATE route_stops SET latitude = :a, longitude = :g WHERE id = :i', ['a' => $pin['lat'] ?? null, 'g' => $pin['lng'] ?? null, 'i' => (int) $r['id']]);
            }
            Logger::audit('stop.pin', 'route_stop', (string) $rows[0]['id'], ['rows' => $rows], ['stop' => $stop, 'pin' => $pin], 'map place set in the ticket app by admin #' . $me);
        }
    }
    $stops = [];
    foreach (Database::fetchAll('SELECT s.stop_name, s.landmark, s.latitude, s.longitude' . $live . " ORDER BY s.stop_type, s.route_id, s.sort_order, s.id") as $r) {
        $n   = (string) $r['stop_name'];
        $map = $r['latitude'] !== null && $r['longitude'] !== null ? Ticket::mapLink(['lat' => (float) $r['latitude'], 'lng' => (float) $r['longitude']]) : '';
        if (!isset($stops[$n])) {
            $stops[$n] = ['name' => $n, 'mark' => (string) ($r['landmark'] ?? ''), 'map' => $map];
        } elseif ($stops[$n]['map'] === '') {
            $stops[$n]['map'] = $map;
        }
    }
    $desks = array_map(static fn(array $d): array => ['code' => (string) $d['code'], 'name' => (string) $d['name'],
        'map' => Ticket::mapLink((string) ($d['map_url'] ?? '')) ?: ((float) ($d['lat'] ?? 0) !== 0.0 ? Ticket::mapLink(['lat' => (float) $d['lat'], 'lng' => (float) ($d['lng'] ?? 0)]) : '')],
        Database::fetchAll('SELECT code, name, map_url, lat, lng FROM counter_locations WHERE is_active = 1 ORDER BY sort_order, id'));
    Response::success(['stops' => array_values($stops), 'desks' => $desks]);
} catch (PDOException $e) {
    Response::serverError($e);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 422);
} catch (Throwable $e) {
    Response::serverError($e);
}
