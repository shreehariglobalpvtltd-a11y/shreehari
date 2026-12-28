<?php
/**
 * POST /api/pos-desk.php {code, name, address, phone, map} - a counter fills in its own name, address, phone and map from
 * the POS setup page, and every ticket of that counter prints it (sf2, 27 Dec 2026, owner: "counter wise aafnai naam
 * setting bata bharna milos").
 *
 * Who: the counter's own clerk (its own counter only) and the office (any). Never an agent. The clerk keeps the town at the
 * front of the name - "Ahmedabad — ..." - because pickups, the chalani and the reports find the counter by it; only the
 * office may change the town. Money, company and payment methods are not here (Admin -> Counters). Audited old -> new.
 */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/counterdesk.php';

try {
    Security::requirePost();
    Security::requireCsrf();
    $staff = Auth::staffActive();
    if ($staff === null || !Auth::isSellingStaff()) {
        Response::error('लगइन गर्नुहोस् · Sign in', 401);
    }
    $me = (int) $staff['id'];
    Security::requireRateLimit('pos_desk', 'admin:' . $me, 20, 600);
    $in     = Response::input();
    $t      = static fn(string $k, int $n): string => trim((string) preg_replace('/\s+/u', ' ', Security::clean(is_scalar($in[$k] ?? null) ? (string) $in[$k] : '', $n)));
    $desk   = CounterDesk::get($t('code', 20));
    $office = in_array((string) $staff['role'], ['superadmin', 'manager'], true);
    if ($desk === null) {
        Response::error('काउन्टर भेटिएन · Unknown counter', 404);
    }
    if ((string) $staff['role'] === 'agent' || (!$office && CounterDesk::forAdmin($me)['code'] !== (string) $desk['code'])) {
        Response::error('यो काउन्टर फेर्न अफिसलाई भन्नुहोस् · Ask the office to change this counter', 403);
    }
    /* st1: the passengers' WiFi and QR key of this counter {code, wifi: {do: first|edit|new, s, p, k}}: nothing else of the counter changes */
    if (is_array($in['wifi'] ?? null)) {
        $w = static fn(string $k): string => is_string($in['wifi'][$k] ?? null) ? (string) $in['wifi'][$k] : '';
        Response::success(['wifi' => CounterDesk::saveWifi((string) $desk['code'], $w('do'), $w('s'), $w('p'), $w('k'), $me)]);
    }
    $name = $t('name', 80);
    $town = static fn(string $n): string => trim((string) (preg_split('/\s+[\x{2014}\x{2013}-]\s+/u', $n)[0] ?? ''));
    if (mb_strlen($name) < 3) {
        Response::error('काउन्टरको नाम लेख्नुहोस् · Enter the counter name', 422);
    }
    if (!$office && $town($name) !== $town((string) $desk['name'])) {
        $name = $town((string) $desk['name']) . ' — ' . $name;
    }
    $phone = $t('phone', 40);
    if ($phone !== '' && !preg_match('/^[+\d][\d\s\/,+()-]{6,}$/', $phone)) {
        Response::error('फोन नम्बर मिलाउनुहोस् · Check the phone number', 422);
    }
    $map = $t('map', 255);
    if ($map !== '' && $map !== (string) $desk['map_url']) {
        require_once INCLUDE_PATH . '/ticket.php';
        if (Ticket::mapLink($map) === '') {
            Response::error('नक्साको लिंक मिलेन — Google Maps को लिंक राख्नुहोस् · That map link does not work', 422);
        }
        $map = preg_match('#^https?://#i', $map) === 1 ? $map : Ticket::mapLink($map);
    }
    $new  = ['name' => $name, 'address' => $t('address', 190), 'phone' => $phone, 'map_url' => $map];
    $old  = array_intersect_key($desk, $new);
    $diff = array_filter($new, static fn(string $v, string $k): bool => $v !== trim((string) $old[$k]), ARRAY_FILTER_USE_BOTH);
    if ($diff !== []) {
        CounterDesk::save(array_merge($desk, $new, ['is_active' => (int) $desk['is_active']]));
        Logger::audit('counter.contact', 'counter_location', (string) $desk['code'], $old, $new, 'counter details edited on the POS by admin #' . $me);
    }
    $slip = CounterDesk::slipFacts((string) $desk['code']) ?? ['map' => ''];
    Response::success(['changed' => array_keys($diff), 'name' => $name, 'map' => $slip['map'] !== '']);
} catch (PDOException $e) {
    Response::serverError($e);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 422);
} catch (Throwable $e) {
    Response::serverError($e);
}
