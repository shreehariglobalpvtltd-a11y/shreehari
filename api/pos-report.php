<?php
/**
 * GET /api/pos-report.php - the money and the tickets of every counter, for the ticket POS (mp27, 27 Dec 2026).
 * Owner: "har counter ko kati paisa, kati discount, kati ticket - transaction report".
 *
 *   ?from=Y-m-d&to=Y-m-d   { scope, rows: [per counter], list: [tickets, newest first] }
 *   ?wa=PNR                { wa } the WhatsApp message with the ticket link, for the passenger's number
 *
 * Read-only; adds no money rule: the counters' figures are CounterBook::range(). WHO SEES WHAT:
 *   office (superadmin / reports.view)            every counter
 *   a clerk on a desk, bookings + payments view   that counter
 *   anyone else who sells (an agent)              only what they sold
 */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
foreach (['counterdesk', 'counterbook', 'advancepay', 'boarding', 'seats', 'quickticket', 'ticket', 'ticketactions', 'soldvia'] as $f) {
    require_once INCLUDE_PATH . '/' . $f . '.php';
}

try {
    header('Cache-Control: no-store');
    $staff = Auth::staffActive();
    if ($staff === null || !Auth::isSellingStaff()) {
        Response::error('लगइन गर्नुहोस् · Sign in', 401);
    }
    $me = (int) $staff['id'];
    isset($_GET['wa']) ? Security::requireRateLimit('pos_wa', 'admin:' . $me, 300, 300) : Security::requireRateLimit('pos_report', 'admin:' . $me, 60, 300);

    $seller = Auth::bookingScopeAdminId();
    $office = $seller === null && (Auth::isSuperadmin() || Auth::can('reports.view'));
    $desk   = '';
    if (!$office && $seller === null) {
        $desk = Auth::can('bookings.view') && Auth::can('payments.view') ? (string) CounterDesk::forAdmin($me)['code'] : '';
        if ($desk === '') {
            $seller = $me;
        }
    }
    $where = "b.status IN ('confirmed','completed')";
    $par   = [];
    if ($seller !== null) {
        $where .= ' AND b.sold_by_admin_id = :me';
        $par['me'] = $seller;
    } elseif ($desk !== '') {
        $where .= ' AND ' . CounterDesk::scopeClause('b');
        $par['deskScope'] = $desk;
    }

    if (isset($_GET['wa'])) {
        $pnr = strtoupper(trim((string) $_GET['wa']));
        $b   = Security::isValidPnr($pnr) ? BookingService::findByPnr($pnr) : null;
        if ($b === null || !Database::exists("SELECT 1 FROM bookings b WHERE b.id = :id AND $where", ['id' => (int) $b['id']] + $par)) {
            Response::error('टिकट भेटिएन · Ticket not found', 404);
        }
        $l = TicketActions::links($b);
        Response::success(['wa' => $l['wa'] ?? '', 'text' => $l['text'] ?? '', 'url' => $l['share'] ?? '']);
    }

    $from = (string) ($_GET['from'] ?? '');
    $to   = (string) ($_GET['to'] ?? '');
    $from = Security::isValidDate($from) ? $from : todayISO();
    $to   = Security::isValidDate($to) ? $to : $from;
    if ($from > $to) {
        [$from, $to] = [$to, $from];
    }
    if (strtotime($to) - strtotime($from) > 93 * 86400) {
        Response::error('एक पटकमा ३ महिनासम्म मात्र · Three months at a time', 422);
    }

    $cash = 'NOT ' . AdvancePay::onlineSql('p');
    $list = [];
    foreach (Database::fetchAll(
        "SELECT b.id, b.pnr, b.total_amount, b.confirmed_at, b.contact_phone, " . (CounterDesk::stampColumn() ? "NULLIF(b.counter_code,'')" : 'NULL') . " AS code, b.sold_by_admin_id,
                " . SoldVia::sql('b', 's.role') . " AS via,
                COALESCE(NULLIF(s.full_name,''), s.username, '') AS seller,
                (SELECT bp.full_name FROM booking_passengers bp WHERE bp.booking_id = b.id ORDER BY bp.is_primary DESC, bp.id LIMIT 1) AS pax,
                (SELECT l.travel_date FROM booking_legs l WHERE l.booking_id = b.id ORDER BY l.id LIMIT 1) AS trip,
                (SELECT COUNT(*) FROM booking_seats bs WHERE bs.booking_id = b.id) AS seats,
                (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.booking_id = b.id AND p.status = 'verified' AND $cash) AS cash,
                (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.booking_id = b.id AND p.status = 'verified' AND NOT ($cash)) AS online,
                COALESCE(b.coupon_discount, 0) AS disc,
                (SELECT MAX(al.created_at) FROM audit_logs al WHERE al.entity_type = 'booking' AND al.entity_id = b.pnr AND al.action = 'ticket.print' AND al.detail LIKE 'Ticket 80mm%') AS printed
           FROM bookings b LEFT JOIN admins s ON s.id = b.sold_by_admin_id
          WHERE $where AND b.confirmed_at >= :f AND b.confirmed_at < :t1
          ORDER BY b.confirmed_at DESC, b.id DESC LIMIT 1001",
        ['f' => $from, 't1' => addDaysISO($to, 1)] + $par
    ) as $r) {
        $code = (string) ($r['code'] ?? '');
        if ($code === '' && (int) $r['sold_by_admin_id'] > 0) {
            $code = (string) CounterDesk::forAdmin((int) $r['sold_by_admin_id'])['code'];
        }
        $total = (float) $r['total_amount'];
        $list[] = [
            'pnr' => (string) $r['pnr'], 'name' => (string) $r['pax'], 'phone' => isPlaceholderPhone((string) $r['contact_phone']) ? '' : (string) $r['contact_phone'],
            'at' => date('c', (int) strtotime((string) $r['confirmed_at'])), 'trip' => (string) $r['trip'], 'seats' => (int) $r['seats'],
            'total' => $total, 'cash' => (float) $r['cash'], 'online' => (float) $r['online'], 'disc' => (float) $r['disc'],
            'due' => max(0.0, round($total - (float) $r['cash'] - (float) $r['online'], 2)),
            'printed' => $r['printed'] !== null ? date('c', (int) strtotime((string) $r['printed'])) : '',   // cs1: the counter's paper came out
            'dc' => (string) $code, 'desk' => $code !== '' ? (string) (CounterDesk::get($code)['name'] ?? $code) : ((int) $r['sold_by_admin_id'] > 0 ? '' : 'अनलाइन · Online'), 'by' => (string) $r['seller'], 'via' => (string) $r['via'],
        ];
    }
    $more = count($list) > 1000;
    $list = array_slice($list, 0, 1000);

    $rows = [];
    if ($seller === null) {
        foreach (CounterBook::range($from, $to)['rows'] as $k => $r) {
            if ($desk !== '' && (string) $k !== $desk) {
                continue;
            }
            $rows[] = ['key' => (string) $k, 'label' => (string) $r['label'], 'kind' => (string) $r['kind'], 'tickets' => (int) $r['tickets'], 'seats' => (int) $r['seats'],
                'total' => (float) $r['inr'], 'cash' => (float) $r['cash'], 'online' => (float) $r['online'], 'disc' => (float) $r['discount'],
                'due' => (float) $r['pending'], 'refund' => (float) $r['refund'], 'cur' => (string) $r['currency'], 'cashLocal' => (float) $r['cashLocal']];
        }
    } else {
        $sum = static fn(string $f): float => round(array_sum(array_column($list, $f)), 2);
        $rows[] = ['key' => 'me', 'label' => (string) ($staff['full_name'] ?: $staff['username']), 'kind' => 'seller', 'tickets' => count($list), 'seats' => (int) $sum('seats'),
            'total' => $sum('total'), 'cash' => $sum('cash'), 'online' => $sum('online'), 'disc' => $sum('disc'), 'due' => $sum('due'), 'refund' => 0.0, 'cur' => 'INR', 'cashLocal' => $sum('cash')];
    }
    /* dt1: tickets cancelled in these days (whoever sold them, inside the same scope), and the money to give back */
    $cx = Database::fetch("SELECT COUNT(*) AS n, COALESCE(SUM(b.refund_amount), 0) AS back FROM bookings b WHERE " . str_replace("b.status IN ('confirmed','completed')", "b.status = 'cancelled' AND b.confirmed_at IS NOT NULL", $where)
        . ' AND b.cancelled_at >= :f AND b.cancelled_at < :t1', ['f' => $from, 't1' => addDaysISO($to, 1)] + $par) ?? [];
    Response::success(['cancelled' => ['n' => (int) ($cx['n'] ?? 0), 'back' => (float) ($cx['back'] ?? 0)], 'scope' => $seller !== null ? 'own' : ($desk !== '' ? 'desk' : 'all'), 'from' => $from, 'to' => $to, 'rows' => $rows, 'list' => $list, 'more' => $more]);
} catch (Throwable $e) {
    Response::serverError($e);
}
