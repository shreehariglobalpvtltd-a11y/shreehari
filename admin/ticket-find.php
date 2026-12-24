<?php
/**
 * admin/ticket-find.php - find a ticket, then print / download / share / resend it (tkt, 22 Dec 2026).
 *
 *   ?q=<PNR, ticket no., mobile or name>   the list
 *   ?pnr=<PNR>                             one "Ticket ready" screen
 *
 * Read-only: it links to the existing generators (includes/ticketactions.php) and
 * posts "Resend" to Booking view, which owns that action, its audit and its limits.
 * An agent sees only the tickets they sold, an isolated counter only its desk.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('bookings.view');
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/ticketactions.php';
require_once INCLUDE_PATH . '/advancepay.php';

$q   = mb_substr(trim(Security::clean($_GET['q'] ?? '', 80)), 0, 80);
$pnr = strtoupper(trim(Security::clean($_GET['pnr'] ?? '', 40)));

$scope  = Auth::bookingScopeAdminId();
$desk   = Auth::deskScopeCode();
$where  = '';
$params = [];
if ($scope !== null) { $where .= ' AND b.sold_by_admin_id = :agentId'; $params['agentId'] = $scope; }
if ($desk !== null && CounterDesk::stampColumn()) { $where .= ' AND ' . CounterDesk::scopeClause('b', 'desk'); $params['desk'] = $desk; }   // the register's own rule

$cols = "SELECT b.*, bl.travel_date, bl.boarding_stop, r.from_city, r.to_city, t.ticket_number,
                (SELECT bp.full_name FROM booking_passengers bp WHERE bp.booking_id = b.id ORDER BY bp.is_primary DESC, bp.id LIMIT 1) AS pax_name,
                (SELECT GROUP_CONCAT(DISTINCT bs.seat_no ORDER BY bs.seat_no SEPARATOR ', ') FROM booking_seats bs
                  WHERE bs.booking_id = b.id AND bs.released_at IS NULL) AS seat_list,
                " . AdvancePay::dueSql('b') . " AS due_left,
                (SELECT CONCAT(p.status, '|', COALESCE(p.utr_number, ''), '|', p.amount) FROM payments p WHERE p.booking_id = b.id ORDER BY p.id DESC LIMIT 1) AS pay_last
           FROM bookings b
           LEFT JOIN booking_legs bl ON bl.id = (SELECT MIN(l2.id) FROM booking_legs l2 WHERE l2.booking_id = b.id)
           LEFT JOIN schedules s ON s.id = bl.schedule_id
           LEFT JOIN routes r    ON r.id = s.route_id
           LEFT JOIN tickets t   ON t.id = (SELECT MAX(t2.id) FROM tickets t2 WHERE t2.booking_id = b.id)";

$one  = null;
$rows = [];
if ($pnr !== '' && Security::isValidPnr($pnr)) {
    $one = Database::fetch($cols . ' WHERE b.pnr = :pnr' . $where . ' LIMIT 1', ['pnr' => $pnr] + $params);
} elseif (mb_strlen($q) >= 2) {
    $like   = '%' . addcslashes($q, '%_\\') . '%';
    $digits = preg_replace('/\D/', '', $q) ?? '';
    /* the digits decide a phone search only when the box holds a phone number, not "SHG-2026-01489" */
    $isPhone = strlen($digits) >= 4 && preg_match('/^[\d\s+()-]+$/', $q) === 1;
    $rows = Database::fetchAll(
        $cols . ' WHERE (b.pnr LIKE :q1 OR b.contact_phone LIKE :q2
                     OR EXISTS (SELECT 1 FROM tickets tq WHERE tq.booking_id = b.id AND tq.ticket_number LIKE :q3)
                     OR EXISTS (SELECT 1 FROM booking_passengers bq WHERE bq.booking_id = b.id AND bq.full_name LIKE :q4))'
              . $where . ' ORDER BY b.id DESC LIMIT 25',
        ['q1' => $like, 'q2' => $isPhone ? '%' . $digits . '%' : $like, 'q3' => $like, 'q4' => $like] + $params
    );
} elseif ($pnr === '' && $q === '') {
    $rows = Database::fetchAll($cols . " WHERE b.status = 'confirmed'" . $where . ' ORDER BY b.id DESC LIMIT 10', $params);
}

/** Resend: office through Booking view's own action, everyone else through the scoped WhatsApp composer. */
$resend = static function (array $b): string {
    if ((string) $b['status'] !== 'confirmed' || Notify::usablePhone($b['contact_phone'] ?? '') === '') {
        return '';
    }
    $p = (string) $b['pnr'];
    if (Auth::can('payments.verify')) {
        return '<form method="post" action="/admin/booking-view.php?pnr=' . urlencode($p) . '" style="margin:0" onsubmit="return confirm(\'Send this ticket again on WhatsApp?\')">'
            . Security::csrfField() . '<button class="tka" type="submit" name="action" value="resend_wa">📲 फेरि पठाउनुहोस् · Resend</button></form>';
    }
    return admin_wa_button('booking_ticket', ['pnr' => $p], '📲 फेरि पठाउनुहोस् · Resend', ['class' => 'tka']);
};
$seats = static fn(array $b): string => implode(', ', array_map(
    static fn(string $x): string => Seats::displayLabel(trim($x), 'sleeper', (string) (($b['booking_mode'] ?? '') ?: 'sharing')), array_filter(explode(',', (string) $b['seat_list']), 'strlen')
));
$facts = static function (array $b) use ($seats): string {
    $e = [Security::class, 'e'];
    return implode(' · ', array_filter([
        $e((string) $b['pax_name']), $e((string) $b['contact_phone']),
        $e(trim($b['from_city'] . ' → ' . $b['to_city'], ' →')),
        !empty($b['travel_date']) ? $e(formatDate((string) $b['travel_date'], 'D j M Y')) : '',
        ($s = $seats($b)) !== '' ? '💺 ' . $e($s) : '',
        $e(inr((float) $b['total_amount'])),
    ], 'strlen'));
};

/** tix1 (24 Dec 2026): paid or not, at a glance - and the money taken at the window recorded from here (Booking view's own action). */
$money = static function (array $b): string {
    if ((string) $b['status'] !== 'confirmed') {
        return '';
    }
    $due = round((float) $b['due_left'], 2);
    if ($due <= 0) {
        return '<span class="pill ok">✅ तिरेको · Paid</span>';
    }
    [$st, $utr, $amt] = array_pad(explode('|', (string) $b['pay_last'], 3), 3, '');
    $out = '<span class="pill warn">🟠 बाँकी · Due ' . Security::e(inr($due)) . '</span>';
    if ($st !== 'cod_pending') {
        return $out;
    }
    if (trim($utr) !== '') {
        return $out . ' <span class="muted">अनलाइन तिरेको भन्नुभएको छ — अफिसले जाँच्दैछ · online payment being checked</span>';
    }
    if (!Auth::can('payments.verify')) {
        return $out;
    }
    $a = inr((float) $amt);
    return $out . ' <form method="post" action="/admin/booking-view.php?pnr=' . urlencode((string) $b['pnr']) . '" style="display:inline-block;margin:0" onsubmit="return confirm(\'' . Security::e($a) . ' नगद हातमा लिनुभयो? · Cash received?\')">'
        . Security::csrfField() . '<input type="hidden" name="note" value="Find ticket"><button class="tka" type="submit" name="action" value="cod_settle">💵 ' . Security::e($a) . ' नगद लिएँ · Cash taken</button></form>';
};

admin_header('टिकट खोज्ने र प्रिन्ट · Find & print ticket', 'ticket-find.php');
?>
<style>
.tf-form{display:flex;gap:8px;flex-wrap:wrap;margin:0 0 16px}
.tf-form input{flex:1 1 220px;min-width:0;min-height:50px;padding:8px 14px;font-size:17px;border:1.5px solid var(--line);border-radius:12px;background:var(--card);color:var(--ink)}
.tf-form button{min-height:50px}
.wrap .panel{padding:14px 16px}
.tf-one{text-align:center}
.tf-one img{display:block;width:min(100%,420px);height:auto;margin:14px auto;border:1px solid var(--line);border-radius:12px;background:#fff}
.tf-row{padding:14px 16px;border:1px solid var(--line);border-radius:14px;background:var(--card);margin:0 0 12px}
.tf-row p{margin:4px 0 0;overflow-wrap:anywhere}
.tf-more{display:flex;gap:8px;flex-wrap:wrap;justify-content:center;align-items:center;margin-top:8px}
.tf-row .tf-more{justify-content:flex-start}
</style>
<form class="tf-form" method="get" role="search">
  <input type="search" name="q" value="<?= Security::e($q !== '' ? $q : $pnr) ?>" placeholder="PNR, मोबाइल वा नाम · PNR, phone or name" aria-label="PNR, phone or name" autocomplete="off"<?= $one === null ? ' autofocus' : '' ?>>
  <button class="btn" type="submit">🔎 खोज्नुहोस् · Find</button>
  <a class="btn ghost" href="/admin/wa-pending.php">📮 टिकट नपुगेका यात्रु · Not delivered</a>
</form>
<?php if ($pnr !== '' && $one === null): ?>
  <div class="flash bad">टिकट भेटिएन · No ticket found<?= $scope !== null ? ' — आफूले काटेको टिकट मात्र देखिन्छ · you see only tickets you sold' : '' ?>.</div>
<?php elseif ($one !== null): $bar = TicketActions::bar($one, true); ?>
  <section class="panel tf-one">
    <h2><?= $bar !== '' ? '✅ टिकट तयार छ · Ticket ready' : 'टिकट · Ticket' ?> · <span class="mono"><?= Security::e((string) $one['pnr']) ?></span> <?= admin_pill((string) $one['status']) ?></h2>
    <p class="muted"><?= $facts($one) ?></p>
    <p><?= $money($one) ?></p>
    <?php if ($bar !== ''): ?>
      <?= $bar ?>
      <img src="<?= Security::e((string) TicketActions::links($one)['view']) ?>" alt="Ticket <?= Security::e((string) $one['pnr']) ?>">
    <?php elseif ((string) $one['status'] === 'pending'): ?>
      <p class="flash warn">भुक्तानी जाँच बाँकी छ — पक्का भएपछि टिकट यहीँ आउँछ · Payment is not verified yet; the ticket appears here once it is.</p>
    <?php else: ?>
      <p class="flash bad">यो बुकिङको टिकट मान्य छैन · This booking has no valid ticket.</p>
    <?php endif; ?>
    <div class="tf-more"><?= $resend($one) ?>
      <a class="tka" href="/admin/booking-view.php?pnr=<?= urlencode((string) $one['pnr']) ?>">✏️ हेर्ने / बदल्ने · Open booking</a>
      <a class="tka" href="/admin/quick-ticket.php">➕ अर्को टिकट · Next ticket</a></div>
  </section>
<?php else: ?>
  <?php if ($q === ''): ?><h2>हालका टिकट · Latest tickets</h2><?php endif; ?>
  <?php if ($rows === []): ?><div class="panel">केही भेटिएन · Nothing found<?= $scope !== null ? ' — आफूले काटेको टिकट मात्र देखिन्छ · you see only tickets you sold' : '' ?>.</div><?php endif; ?>
  <?php foreach ($rows as $b): ?>
  <div class="tf-row">
    <a class="mono" style="font-weight:800" href="?pnr=<?= urlencode((string) $b['pnr']) ?>"><?= Security::e((string) $b['pnr']) ?></a> <?= admin_pill((string) $b['status']) ?>
    <p><?= $facts($b) ?></p>
    <p><?= $money($b) ?></p>
    <?= TicketActions::bar($b) ?>
    <div class="tf-more"><?= $resend($b) ?></div>
  </div>
  <?php endforeach; ?>
<?php endif; ?>
<?php admin_footer();
