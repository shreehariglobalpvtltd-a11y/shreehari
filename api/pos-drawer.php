<?php
/**
 * /api/pos-drawer.php - the cash drawer's record (dr1, 31 Dec 2026). The ticket POS opens the drawer itself (pos/pos.js kick());
 * this only writes down that it did, once per event, however often it is sent. Counters and the office; never an agent.
 *   POST {events: [{id, at, why: sale|manual, reason, no, pnr, amt, cur, cc, op, res: open|already|fail|unknown}]} -> {kept: [id]}
 * Read in admin/activity-log.php?q=drawer. The counter is the clerk's own; only the office may name another.
 */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/counterdesk.php';
try {
    header('Cache-Control: no-store');
    Security::requirePost();
    $staff = Auth::staffActive();
    if ($staff === null || !Auth::isSellingStaff() || (string) $staff['role'] === 'agent') {
        Response::error('लगइन गर्नुहोस् · Sign in', 403);
    }
    Security::requireCsrf();
    Security::requireRateLimit('pos_drawer', 'admin:' . (int) $staff['id'], 120, 300);
    $office = in_array((string) $staff['role'], ['superadmin', 'manager'], true);
    $own    = (string) CounterDesk::forAdmin((int) $staff['id'])['code'];
    $in     = Response::input();
    $s      = static fn(array $e, string $k, int $n): string => is_scalar($e[$k] ?? null) ? mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $e[$k])), 0, $n) : '';
    $kept   = [];
    foreach (array_slice(is_array($in['events'] ?? null) ? $in['events'] : [], 0, 25) as $e) {
        if (!is_array($e)) { continue; }
        $id  = $s($e, 'id', 60);
        $why = $s($e, 'why', 10);
        $res = $s($e, 'res', 10);
        if (preg_match('/^dr:[0-9a-f\-]{36}$/', $id) !== 1 || !in_array($why, ['sale', 'manual'], true) || !in_array($res, ['open', 'already', 'fail', 'unknown'], true)) {
            continue;
        }
        $have = static fn(): bool => Database::exists("SELECT 1 FROM audit_logs WHERE entity_type = 'cash_drawer' AND entity_id = :i", ['i' => $id]);
        if (!$have()) {
            $cc   = $office && CounterDesk::get($s($e, 'cc', 10)) !== null ? $s($e, 'cc', 10) : $own;
            $amt  = max(0.0, min(9999999.0, (float) ($s($e, 'amt', 12) ?: 0)));
            $cur  = $s($e, 'cur', 3) === 'NPR' ? 'NPR' : 'INR';
            $t    = strtotime($s($e, 'at', 40));
            $at   = date('Y-m-d H:i:s', $t !== false && $t <= time() + 300 && $t > time() - 60 * 86400 ? $t : time());
            $why2 = $why === 'sale' ? 'नगद टिकट ' . ($s($e, 'pnr', 32) ?: $s($e, 'no', 32)) . ' · ' . $cur . ' ' . number_format($amt, 2) : 'हातले खोलेको · ' . $s($e, 'reason', 40);
            Logger::audit('drawer.' . ($why === 'sale' ? 'sale' : 'manual'), 'cash_drawer', $id, null,
                ['at' => $at, 'counter' => $cc, 'operator' => $s($e, 'op', 40), 'bill' => $s($e, 'no', 32), 'pnr' => $s($e, 'pnr', 32), 'amount' => $amt, 'currency' => $cur, 'result' => $res],
                'Cash drawer · ' . $cc . ' · ' . $at . ' · ' . $why2 . ' · ' . $res, $why === 'manual' ? $s($e, 'reason', 40) : '');
        }
        if ($have()) { $kept[] = $id; }      // only what is really written leaves the device's list
    }
    Response::success(['kept' => $kept]);
} catch (PDOException $e) {
    Response::serverError($e);
} catch (Throwable $e) {
    Response::serverError($e);
}
