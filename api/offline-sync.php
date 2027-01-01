<?php
/**
 * POST /api/offline-sync.php — a desk's offline requests arrive (19 Sep 2026).
 *
 * Body: { items: [ {uuid, name, phone, country, gender, seats, direction,
 *                   date, boarding, pay, cash, note, takenAt}, ... ] }   max 20
 * →     { results: [ {uuid, status: ticketed|failed|received|rejected,
 *                     pnr, seats, total, reason, repeat} ] }
 *
 * Also { action: "ping" } → { on, staff } so the offline page can tell "not
 * signed in" from "switched off" from "ready" without sending a request.
 *
 * Selling staff only. Each item is seated ONCE by its uuid (see
 * includes/offlinequeue.php); sending the same batch again is harmless and is
 * exactly what the phone does after a dropped connection.
 */

declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/offlinequeue.php';

try {
    Security::requirePost();
    Security::requireCsrf();

    $in    = Response::input();
    $staff = Auth::admin();

    if ((string) ($in['action'] ?? '') === 'ping') {
        Response::success([
            'on'    => OfflineQueue::enabled(),
            'staff' => $staff !== null && Auth::isSellingStaff() ? (string) ($staff['full_name'] ?? $staff['username'] ?? 'staff') : null,
        ]);
    }

    if ($staff === null || !Auth::isSellingStaff()) {
        Response::forbidden('Sign in as counter staff to send offline requests.');
    }
    if (!OfflineQueue::enabled()) {
        Response::error('The offline desk is switched off. Ask the office.', 409);
    }
    Security::requireRateLimit('offline_sync', 'admin:' . (int) $staff['id'], 30, 60);

    $items = is_array($in['items'] ?? null) ? array_slice(array_values($in['items']), 0, OfflineQueue::MAX_BATCH) : [];
    if ($items === []) {
        Response::invalid(['items' => 'Nothing to send.']);
    }

    /* sf1: the paper first. With `slip` the answer carries the ticket itself; messages and the picture follow after it. */
    require_once INCLUDE_PATH . '/ticketactions.php';
    EventBus::hold();
    $sold = [];
    $results = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $bk = null;
        try {
            $one = OfflineQueue::sync($item, $staff);
            if ($one['status'] === 'ticketed' && (string) $one['pnr'] !== '') {
                $bk = BookingService::findByPnr((string) $one['pnr']);
                if ($bk !== null && !$one['repeat']) {
                    $sold[] = (int) $bk['id'];
                }
                if ($bk !== null && !empty($item['slip']) && (string) $bk['status'] === 'confirmed') {
                    try {
                        require_once INCLUDE_PATH . '/slip80.php';
                        TicketActions::auditPrint((string) $one['pnr'], '80mm');          // first: the paper counts its own copies
                        $one['slip'] = Slip80::html($bk, $staff);
                    } catch (Throwable $e) {
                        unset($one['slip']);          // the POS then asks for the slip page itself
                        Logger::error('POS slip not drawn', ['pnr' => $one['pnr'], 'e' => $e->getMessage()]);
                    }
                }
            }
            /* qr1: the words and links of the ticket in the same answer, so WhatsApp opens in the same press */
            if ($one['status'] === 'ticketed' && !empty($item['share']) && ($bk ?? null) !== null) {
                try {
                    $l = TicketActions::links($bk);
                    if ($l !== null) { $one['share'] = ['url' => $l['share'], 'text' => $l['text'], 'wa' => $l['wa'], 'png' => $l['png'], 'pdf' => $l['pdf']]; }
                } catch (Throwable $e) {
                    Logger::warning('POS share words not made', ['pnr' => $one['pnr'], 'e' => $e->getMessage()]);      // the POS asks for them itself
                }
            }
            $results[] = $one;
        } catch (PDOException $e) {
            Logger::error('offline-sync database error', ['e' => $e->getMessage()]);
            $results[] = ['uuid' => (string) ($item['uuid'] ?? ''), 'status' => 'received', 'pnr' => null, 'seats' => [], 'labels' => [], 'total' => null, 'reason' => 'Server busy - it is tried again.', 'repeat' => false];
        } catch (RuntimeException $e) {
            $results[] = ['uuid' => (string) ($item['uuid'] ?? ''), 'status' => 'rejected', 'pnr' => null, 'seats' => [],
                          'total' => null, 'reason' => $e->getMessage(), 'repeat' => false];
        }
    }
    OfflineQueue::afterReply($sold);
    Response::success(['results' => $results]);
} catch (Throwable $e) {
    EventBus::release();
    Logger::error('offline-sync failed', ['e' => $e->getMessage()]);
    Response::error('Could not send the requests - they are still on this phone. Try again.', 500);
}
