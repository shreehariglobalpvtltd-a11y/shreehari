<?php
/**
 * /api/pos-ask.php - PUBLIC: a passenger at a counter scans its code and writes their own name (sf1, 27 Dec 2026; pos/kiosk.html).
 *   GET  ?c=AMD&k=KEY                 is the counter taking requests, its days, pickups and fares
 *   GET  ?c=AMD&date=Y-m-d&dir=...    the free berths of that day (numbers only, never a name)
 *   GET  ?c=AMD&id=UUID               my own request: waiting, or the ticket number
 *   POST {c, id, name, phone, country, gender, dir, date, stop, seats, sid, seatNos}   no login; JSON only
 * Makes no booking and holds no seat (includes/posjobs.php). Open only while that counter's POS says so, and only with the key in the code it shows.
 */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/posjobs.php';
require_once INCLUDE_PATH . '/quickticket.php';

try {
    header('Cache-Control: no-store');
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $in   = $post ? Response::input() : $_GET;
    $desk = strtoupper(trim(is_scalar($in['c'] ?? null) ? (string) $in['c'] : ''));
    $d    = PosJobs::ready() ? CounterDesk::get($desk) : null;
    if ($d === null || (int) $d['is_active'] !== 1) {
        Response::error('काउन्टर भेटिएन · Counter not found', 404);
    }
    /* a whole counter's WiFi is one address: roomy per address, tight per counter */
    Security::requireRateLimit($post ? 'pos_ask_w' : 'pos_ask', Security::clientIp() . '|' . $desk, $post ? 20 : 240, 300);
    if (!$post && isset($in['id'])) {
        $r = Database::fetch("SELECT state, pnr FROM pos_jobs WHERE uuid = :u AND kind = 'ask' AND desk = :d", ['u' => PosJobs::uuid($in['id']), 'd' => $desk]);
        if ($r === null) {
            Response::error('?', 404);
        }
        $pnr = $r['state'] === 'done' ? (string) ($r['pnr'] ?? '') : '';
        $url = '';
        if ($pnr !== '') {      // st1: paid at the counter - the ticket on the same phone (the request's id is known to that phone only)
            require_once INCLUDE_PATH . '/ticketlink.php';
            $bid = (int) Database::scalar("SELECT id FROM bookings WHERE pnr = :p AND status IN ('confirmed', 'completed') LIMIT 1", ['p' => $pnr], 0);
            $url = $bid > 0 ? TicketLink::forBooking($bid) : '';
        }
        Response::success(['state' => $r['state'] === 'taken' ? 'new' : (string) $r['state'], 'pnr' => $pnr, 'url' => $url]);
    }
    if (!PosJobs::kioskOpen($desk, is_string($in['k'] ?? null) ? $in['k'] : '')) {
        Response::error('अहिले बन्द छ, काउन्टरमा सोध्नुहोस् · Closed now, please ask at the counter', 503);
    }
    if ($post) {
        if (!str_starts_with(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json')) {
            Response::error('?', 415);
        }
        $uid = PosJobs::uuid($in['id'] ?? '');
        if ($uid === '') {
            Response::error('?', 422);
        }
        try {
            Response::success(PosJobs::ask($uid, $desk, PosJobs::wish($in), Security::clientIp()));
        } catch (PDOException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            Response::error($e->getMessage(), 422);
        }
    }
    if (isset($in['date'])) {
        Response::success(QuickTicket::freeBerths((string) $in['date'], ($in['dir'] ?? '') === 'toIndia' ? 'toIndia' : 'toNepal'));
    }
    $wifi = CounterDesk::wifi($desk);
    Response::success(['wifi' => $wifi['s'] !== '' ? ['s' => $wifi['s'], 'p' => $wifi['p']] : null, 'name' => (string) (CounterDesk::slipFacts($desk)['town'] ?? $d['name']), 'side' => CounterDesk::side($desk) === 'nepal' ? 'NP' : 'IN', 'today' => todayISO(), 'cur' => CounterDesk::currency($desk), 'rate' => CounterDesk::rate($desk)]);
} catch (Throwable $e) {
    Response::serverError($e);
}
