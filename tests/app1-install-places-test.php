<?php
/**
 * =====================================================================
 *  app1-install-places-test.php — app1 A4 (1 Dec 2026)
 *
 *   1. install_guide_v2_on  - the iOS guide in every iOS browser + desktop QR (17-pwa.js, source)
 *   2. place_directions_on  - "Directions" URL + pins on the pickup rows (SiteFacts)
 *   3. ticket_bus_line_on   - "Your bus" on the app payload (shg_customer_payload) and on
 *                             ticket/view.php (HTTP on the local dev server, when reachable)
 *
 *  LOCAL shari_test only. A throwaway public bus ("ZZTEST app1 ...") is created, the newest
 *  confirmed booking's schedule is pointed at it for the test, and everything (bus row,
 *  schedule bus_id, settings, any ticket link minted here) is put back at the end.
 *
 *     php -c .claude/php-dev.ini tests/app1-install-places-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/sitefacts.php';
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/ticketlink.php';
require_once INCLUDE_PATH . '/booking.php';

set_exception_handler(static function (Throwable $e): void {
    echo "\n  UNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n\nFAILED: 1 (uncaught)\n";
    exit(1);
});

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

$KEYS  = ['install_guide_v2_on', 'place_directions_on', 'ticket_bus_line_on'];
$saved = [];
foreach ($KEYS as $k) {
    $saved[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]);
}
function setS(string $k, bool $v): void { Settings::set($k, $v, 'bool', 'general', false); Settings::flush(); }
$W = ROOT_PATH;

$busId = 0; $sched = null; $linkBefore = []; $bookingId = 0;
try {
    section('1. switches wired (default OFF)');
    $idx = (string) file_get_contents($W . '/index.php');
    foreach ($KEYS as $k) {
        check("index.php feeds $k to SHG_BOOT with default false", str_contains($idx, "\$boot['settings']['$k']") && str_contains($idx, "Settings::getBool('$k', false)"));
    }
    $mig = (string) file_get_contents($W . '/database/upgrade-2026-12-01-app1-install-places.sql');
    check('migration seeds all three switches OFF', preg_match_all("/\\('(install_guide_v2_on|place_directions_on|ticket_bus_line_on)',\\s*'0'/", $mig) === 3);
    $pwa = (string) file_get_contents($W . '/assets/js/17-pwa.js');
    check('17-pwa.js: v2 gate is a strict ON check', str_contains($pwa, "settings().install_guide_v2_on; return v === true || v === 1 || v === '1'"));
    check('17-pwa.js: switch OFF = Safari only as before (iosCan falls back to isIOSSafari)', str_contains($pwa, 'guideV2() ? (isIOSAny && !isStandalone()) : isIOSSafari'));
    check('17-pwa.js: Chrome iOS 16.4+ gets the guide, Edge / Firefox the Safari copy-link card',
        str_contains($pwa, "iosVer >= 16.04) ? 'chrome' : 'other'") && str_contains($pwa, "/FxiOS|EdgiOS|OPiOS/i.test(ua)) return 'other'") && str_contains($pwa, 'id="pwaCopyLink"'));
    check('17-pwa.js: guide pictures are inline SVG (no image files)', substr_count($pwa, 'function pic') === 3 && str_contains($pwa, '<svg viewBox="0 0 64 100"'));
    check('17-pwa.js: never when standalone', str_contains($pwa, 'isIOSAny && !isStandalone()') && str_contains($pwa, '!isDesktop() || isStandalone()'));
    check('17-pwa.js: desktop QR via the existing makeQR helper, no new CDN', str_contains($pwa, "makeQR(location.origin + '/', 132)") && !preg_match('#https://cdn[^\'"]*qr#i', $pwa));
    check('17-pwa.js: Android beforeinstallprompt path untouched', str_contains($pwa, "window.addEventListener('beforeinstallprompt'") && str_contains($pwa, 'function showAndroid(force)'));
    $tpl = (string) file_get_contents($W . '/app.template.html');
    /* sp3 (5 Dec 2026): the cp1 customer-home script moved from the template to assets/js/42-cphome.js */
    $tpl .= "
" . (string) file_get_contents($W . '/assets/js/42-cphome.js');
    check('template: hidden desktop QR box in the footer', str_contains($tpl, '<div id="pwaPhoneQr" class="pwa-phoneqr" hidden></div>'));
    check('template: 24b-busline.js loads after 24-homeinfo.js', ($hi = strpos($tpl, '<script defer src="/assets/js/24-homeinfo.js?v=')) !== false && ($bp = strpos($tpl, '<script defer src="/assets/js/24b-busline.js?v=')) !== false && $bp > $hi);
    check('template: Directions gate is a strict ON check', str_contains($tpl, '.place_directions_on;') && str_contains($tpl, "if (!(v === true || v === 1 || v === '1')) return '';"));
    $bl = (string) file_get_contents($W . '/assets/js/24b-busline.js');
    check('24b-busline.js: strict ON check + hidden when no bus', str_contains($bl, 'ticket_bus_line_on; return v === true') && str_contains($bl, "if (!on() || !b || !b.busLine) return '';"));
    $co = (string) file_get_contents($W . '/assets/js/07-checkout.js');
    check('07-checkout.js: keeps busLine from the server and draws SHGBusLine.html(b)', str_contains($co, 'busLine: d.busLine === undefined') && str_contains($co, "window.SHGBusLine ? SHGBusLine.html(b) : ''"));

    section('2. directions URL + pins');
    check('directionsUrl format', SiteFacts::directionsUrl(28.071306, 81.632472) === 'https://www.google.com/maps/dir/?api=1&destination=28.071306,81.632472&travelmode=driving');
    $pin = SiteFacts::pinFromUrl('https://www.google.com/maps?q=28.071306,81.632472');
    check('pin from ?q=lat,lng', $pin === ['lat' => 28.071306, 'lng' => 81.632472]);
    $pin = SiteFacts::pinFromUrl('https://www.google.com/maps/search/?api=1&query=' . rawurlencode('23.1234,72.5678'));
    check('pin from ?query=lat%2Clng (route stops)', $pin === ['lat' => 23.1234, 'lng' => 72.5678]);
    $pin = SiteFacts::pinFromUrl('https://www.google.com/maps/place/X/@21.17,72.83,17z');
    check('pin from @lat,lng', $pin === ['lat' => 21.17, 'lng' => 72.83]);
    $pin = SiteFacts::pinFromUrl('https://www.google.com/maps/place/X/data=!3d22.30!4d73.18');
    check('pin from !3d!4d', $pin === ['lat' => 22.3, 'lng' => 73.18]);
    check('a text search is not a pin', SiteFacts::pinFromUrl('https://www.google.com/maps/search/?api=1&query=Mehsana%20Gujarat%20India') === null);
    check('0,0 / out of range / http is not a pin', SiteFacts::pinFromUrl('https://maps.google.com/?q=0,0') === null
        && SiteFacts::pinFromUrl('https://maps.google.com/?q=95.1,10') === null && SiteFacts::pinFromUrl('http://maps.google.com/?q=21.1,72.1') === null);
    setS('place_directions_on', false);
    $rows = SiteFacts::pickupPlaces();
    check('switch OFF: pickup rows carry no lat/lng (boot as before)', array_filter($rows, static fn(array $r): bool => isset($r['lat'])) === []);
    setS('place_directions_on', true);
    $rows = SiteFacts::pickupPlaces();
    $withPin = array_filter($rows, static fn(array $r): bool => isset($r['lat'], $r['lng']));
    $pinOk = true;
    foreach ($withPin as $r) {
        $p = SiteFacts::pinFromUrl((string) $r['map']);
        if ($p === null || abs($p['lat'] - $r['lat']) > 1e-5 || abs($p['lng'] - $r['lng']) > 1e-5) { $pinOk = false; }
    }
    check('switch ON: every pinned pickup row matches the pin of its own map link', $pinOk, count($withPin) . ' of ' . count($rows) . ' rows pinned');
    setS('place_directions_on', false);

    section('3. Your bus on the ticket');
    $bk = Database::fetch(
        "SELECT b.id, b.pnr, l.schedule_id FROM bookings b JOIN booking_legs l ON l.booking_id = b.id
          WHERE b.status = 'confirmed' AND l.leg_type = 'outbound' ORDER BY b.id DESC LIMIT 1"
    );
    if ($bk === null) {
        echo "  SKIP  no confirmed booking in the local DB\n";
    } else {
        $bookingId = (int) $bk['id'];
        $sched = Database::fetch('SELECT id, bus_id FROM schedules WHERE id = :s', ['s' => (int) $bk['schedule_id']]);
        $linkBefore = array_map('intval', array_column(Database::fetchAll('SELECT id FROM ticket_links WHERE booking_id = :b', ['b' => $bookingId]), 'id'));
        $busId = (int) Database::insert('buses', [
            'bus_name' => 'ZZTEST app1 Jayambe Express', 'bus_number' => 'GJ-01-ZZ-0101', 'coach_type' => 'sleeper', 'total_seats' => 36,
            'is_active' => 1, 'show_public' => 1, 'public_phone' => '98250 00101', 'public_wa' => '', 'public_code' => 'jae-01',
        ]);
        check('throwaway public bus created', $busId > 0);
        Database::run('UPDATE schedules SET bus_id = :b WHERE id = :s', ['b' => $busId, 's' => (int) $sched['id']]);

        setS('ticket_bus_line_on', false);
        $pl = shg_customer_payload(BookingService::detail((string) $bk['pnr']));
        check('switch OFF: payload has no busLine key (as before)', !array_key_exists('busLine', $pl));
        check('switch OFF: publicBusForBooking() = null', SiteFacts::publicBusForBooking($bookingId) === null);

        setS('ticket_bus_line_on', true);
        $pl = shg_customer_payload(BookingService::detail((string) $bk['pnr']));
        $line = $pl['busLine'] ?? null;
        check('switch ON: payload busLine names the bus', is_array($line) && $line['label'] === 'JAE-01 ZZTEST app1 Jayambe Express', is_array($line) ? $line['label'] : 'null');
        check('  tel / wa are country code + digits (wa falls back to the bus phone)', is_array($line) && $line['tel'] === '919825000101' && $line['wa'] === '919825000101');
        check('  real registration passed through', is_array($line) && $line['number'] === 'GJ-01-ZZ-0101');

        Database::run('UPDATE buses SET show_public = 0 WHERE id = :b', ['b' => $busId]);
        $pl = shg_customer_payload(BookingService::detail((string) $bk['pnr']));
        check('bus not shown on website: busLine null (nothing drawn)', array_key_exists('busLine', $pl) && $pl['busLine'] === null);
        Database::run('UPDATE buses SET show_public = 1, public_phone = :p WHERE id = :b', ['p' => '12', 'b' => $busId]);
        check('broken bus phone: no line', SiteFacts::publicBusForBooking($bookingId) === null);
        Database::run('UPDATE buses SET public_phone = :p WHERE id = :b', ['p' => '98250 00101', 'b' => $busId]);
        Database::run('UPDATE schedules SET bus_id = NULL WHERE id = :s', ['s' => (int) $sched['id']]);
        $rb = (int) Database::scalar('SELECT r.bus_id FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :s', ['s' => (int) $sched['id']], 0);
        $rbPublic = $rb > 0 && Database::exists('SELECT 1 FROM buses WHERE id = :b AND show_public = 1', ['b' => $rb]);
        check('no bus on the trip (route bus not public): nothing', $rbPublic || SiteFacts::publicBusForBooking($bookingId) === null);
        Database::run('UPDATE schedules SET bus_id = :b WHERE id = :s', ['b' => $busId, 's' => (int) $sched['id']]);

        /* ticket/view.php over HTTP (the local dev server reads the same DB) */
        $code = TicketLink::code($bookingId);
        $get = static function (string $code): ?string {
            $ctx = stream_context_create(['http' => ['timeout' => 15, 'ignore_errors' => true]]);
            $h = @file_get_contents('http://localhost:8991/ticket/view.php?code=' . rawurlencode($code), false, $ctx);
            return $h === false ? null : $h;
        };
        Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'ticket_short%'");
        $html = $code !== '' ? $get($code) : null;
        if ($html === null || !str_contains($html, (string) $bk['pnr'])) {
            echo "  SKIP  ticket/view.php over HTTP (server down or link not live)\n";
        } else {
            check('ticket/view.php ON: "तपाईंको बस · Your bus" row with the bus label', str_contains($html, 'तपाईंको बस · Your bus') && str_contains($html, 'JAE-01 ZZTEST app1 Jayambe Express'));
            check('ticket/view.php ON: WhatsApp wa.me + Call tel: buttons', str_contains($html, 'href="https://wa.me/919825000101?text=') && str_contains($html, 'href="tel:+919825000101"'));
            setS('ticket_bus_line_on', false);
            $html = $get($code) ?? '';
            check('ticket/view.php OFF: no bus line', str_contains($html, (string) $bk['pnr']) && !str_contains($html, 'class="row bus-line"') && !str_contains($html, 'wa.me/919825000101'));
        }
    }
} finally {
    if ($sched !== null) {
        Database::run('UPDATE schedules SET bus_id = :b WHERE id = :s', ['b' => $sched['bus_id'], 's' => (int) $sched['id']]);
    }
    if ($busId > 0) {
        Database::run('DELETE FROM buses WHERE id = :b', ['b' => $busId]);
    }
    if ($bookingId > 0) {
        $now = array_map('intval', array_column(Database::fetchAll('SELECT id FROM ticket_links WHERE booking_id = :b', ['b' => $bookingId]), 'id'));
        foreach (array_diff($now, $linkBefore) as $lid) {
            Database::run('DELETE FROM ticket_links WHERE id = :i', ['i' => $lid]);
        }
    }
    foreach ($saved as $k => $row) {
        if ($row === null) {
            Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        } else {
            Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]);
        }
    }
    Settings::flush();
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
