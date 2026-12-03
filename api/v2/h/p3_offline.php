<?php
/**
 * =====================================================================
 *  Part 3 (ag1, 3 Dec 2026): offline sync v2. Switch api_v2_offline_on,
 *  and the office's own offline_queue_on (FEATURE_OFF while that is off).
 *
 *    POST /offline/sync      {items:[{uuid, name, phone, country, gender, seats, direction,
 *                             date, boarding, pay, cash, note, takenAt}]}  (at most 20)
 *    GET  /offline/requests  my own offline requests, newest first, keyset paged
 *
 *  The existing rule, unchanged (includes/offlinequeue.php): each item is
 *  claimed by its uuid BEFORE the sale, so a replay of the same uuid answers
 *  with the stored outcome - never a second ticket. The uuid IS the item's
 *  idempotency key (no Idempotency-Key header on this route).
 *
 *  NEVER A PAID / ONLINE-PAYMENT BOOKING: an item is taken only as a cash
 *  (or blank = cash) desk request. pay upi / esewa / bank / fonepay / card /
 *  anything else, or any online-payment proof (utr, txn id, payment ref,
 *  gateway, paid_online), is refused per item with OFFLINE_PAID_REFUSED and
 *  NOTHING is stored or sold - such a sale must be made online, where the
 *  money is checked.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/p3_lib.php';
require_once INCLUDE_PATH . '/offlinequeue.php';

/** Why this item is a paid / online-payment booking, or '' when it is a cash desk request. */
function p3_offline_paid_reason(array $item): string
{
    $pay = strtolower(trim((string) (is_scalar($item['pay'] ?? null) ? $item['pay'] : '')));
    if ($pay !== '' && $pay !== 'cash') {
        return 'pay=' . mb_substr($pay, 0, 12);
    }
    /* keys that say "this was paid online": any of them, non-empty, refuses the item */
    foreach (['utr', 'utr_number', 'utrNumber', 'txn_id', 'txnId', 'transaction_id', 'transactionId',
              'payment_ref', 'paymentRef', 'gateway', 'paid_online', 'paidOnline', 'payment_status', 'paymentStatus'] as $k) {
        $v = $item[$k] ?? null;
        if ($v !== null && $v !== '' && $v !== false && $v !== 0 && $v !== '0') {
            return $k;
        }
    }
    return '';
}

function v2_offlineSync(array $ctx): array
{
    p3_selling();
    $staff = p3_staff();
    if (!OfflineQueue::enabled()) {
        ApiV2::fail('FEATURE_OFF', [], 'The offline desk is switched off. Ask the office.', 'अफलाइन डेस्क बन्द छ। अफिसलाई सोध्नुहोस्।');
    }
    $in = ApiV2::body();
    $raw = $in['items'] ?? null;
    if (!is_array($raw) || $raw === []) {
        ApiV2::fail('VALIDATION', ['items' => 'Nothing to send.']);
    }
    if (count($raw) > OfflineQueue::MAX_BATCH) {
        ApiV2::fail('VALIDATION', ['items' => 'At most ' . OfflineQueue::MAX_BATCH . ' items in one batch.']);
    }

    $results = [];
    $counts = ['ticketed' => 0, 'failed' => 0, 'received' => 0, 'rejected' => 0, 'refused' => 0];
    foreach (array_values($raw) as $item) {
        if (!is_array($item)) {
            $results[] = ['uuid' => '', 'status' => 'rejected', 'code' => 'VALIDATION', 'pnr' => null, 'seats' => [], 'total' => null,
                'reason' => 'Not a request.', 'repeat' => false];
            $counts['rejected']++;
            continue;
        }
        $uuid = strtolower(trim((string) (is_scalar($item['uuid'] ?? null) ? $item['uuid'] : '')));
        $why = p3_offline_paid_reason($item);
        if ($why !== '') {
            $results[] = ['uuid' => $uuid, 'status' => 'refused', 'code' => 'OFFLINE_PAID_REFUSED', 'pnr' => null, 'seats' => [], 'total' => null,
                'reason' => 'A paid or online-payment booking is never taken offline (' . $why . '). Sell it online. / भुक्तानी भएको वा अनलाइन तिरेको टिकट अफलाइनबाट लिइँदैन।',
                'repeat' => false];
            $counts['refused']++;
            continue;
        }
        $item['pay'] = 'cash';
        try {
            $r = OfflineQueue::sync($item, $staff);
        } catch (PDOException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            $r = ['uuid' => $uuid, 'status' => 'rejected', 'pnr' => null, 'seats' => [], 'total' => null, 'reason' => $e->getMessage(), 'repeat' => false];
        }
        if ($r['status'] === 'ticketed' && !$r['repeat']) {
            $bid = (int) Database::scalar('SELECT booking_id FROM offline_requests WHERE uuid = :u', ['u' => $r['uuid']], 0);
            p3_audit_sale_ledger($bid, (string) ($r['pnr'] ?? ''), 'api.v2 offline sync');
        }
        $counts[$r['status']] = ($counts[$r['status']] ?? 0) + 1;
        $results[] = ['uuid' => (string) $r['uuid'], 'status' => (string) $r['status'], 'code' => null, 'pnr' => $r['pnr'], 'seats' => $r['seats'],
            'total' => $r['total'], 'reason' => $r['reason'], 'repeat' => (bool) $r['repeat']];
    }
    return ['results' => $results, 'counts' => $counts];
}

function v2_offlineRequests(array $ctx): array
{
    $me = p3_me($ctx);
    $limit = ApiV2::limit(30);
    $after = ApiV2::afterId();
    $status = (string) ($ctx['query']['status'] ?? '');
    $where = 'admin_id = :a';
    $p = ['a' => $me];
    if ($status !== '') {
        if (!in_array($status, ['received', 'ticketed', 'failed', 'void'], true)) {
            ApiV2::fail('VALIDATION', ['status' => 'received, ticketed, failed or void.']);
        }
        $where .= ' AND status = :s';
        $p['s'] = $status;
    }
    if ($after !== null) {
        $where .= ' AND id < :after';
        $p['after'] = $after;
    }
    $rows = Database::fetchAll(
        "SELECT id, uuid, name, phone, seats, direction, travel_date, boarding, pay, cash_taken, taken_at, received_at,
                status, pnr, total_amount, fail_reason, resolved_at, resolve_note
           FROM offline_requests WHERE $where ORDER BY id DESC LIMIT " . ($limit + 1),
        $p
    );
    $out = [];
    foreach (ApiV2::page($rows, $limit) as $r) {
        $out[] = [
            'id' => (int) $r['id'], 'uuid' => (string) $r['uuid'], 'name' => (string) $r['name'], 'phone' => (string) ($r['phone'] ?? ''),
            'seats' => (int) $r['seats'], 'direction' => (string) ($r['direction'] ?? ''), 'date' => $r['travel_date'],
            'boarding' => (string) ($r['boarding'] ?? ''), 'pay' => (string) ($r['pay'] ?? ''), 'cash_taken' => round((float) $r['cash_taken'], 2),
            'taken_at' => $r['taken_at'], 'received_at' => (string) $r['received_at'], 'status' => (string) $r['status'],
            'pnr' => $r['pnr'], 'total' => $r['total_amount'] !== null ? round((float) $r['total_amount'], 2) : null,
            'reason' => $r['fail_reason'], 'resolved_at' => $r['resolved_at'], 'resolve_note' => $r['resolve_note'],
        ];
    }
    return ['requests' => $out, 'offline_queue_on' => OfflineQueue::enabled()];
}
