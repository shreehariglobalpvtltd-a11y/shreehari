<?php
/**
 * admin/refunds.php — the refund desk (V6 §"Refund System").
 *
 * A cancelled booking that had money on it lands here automatically:
 * BookingService::cancel() computes the refund from the cancellation
 * policy and parks it as refund_status = 'pending'. This page is where
 * accounts reviews the amount, approves it, records the money going back
 * (method + UTR), or declines it with a reason — and the customer is
 * messaged once either way.
 *
 * Nothing here computes money on its own: the amount shown is the one the
 * policy produced at cancellation time. It stays editable because a real
 * counter sometimes settles differently (goodwill, partial cash already
 * returned), and every change is written to the audit log with who did it.
 *
 * p1 (14 Dec 2026, P4-2 / P4-4): every decision goes through RefundDesk
 * (includes/refunddesk.php) - row lock + conditional update, so a double
 * click / double POST settles once (one audit row, one message). The cap is
 * the money actually received on the booking (verified payments + bank-held
 * ICICI money), not the ticket total. "Approved" and "money sent" are two
 * steps: the money is marked paid with its method and UTR (unique per
 * method). The "Held money" tab only LISTS money the system knows was paid
 * but no ticket keeps; each row is put on the desk by one click. Refunds are
 * settled by the owner by hand: nothing here is automatic, nothing is bulk,
 * and no bank / gateway refund is called.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('refunds.view');
require_once INCLUDE_PATH . '/refunddesk.php';

$base  = '';   // root-relative: the panel must stay on the request host (.in or the .network staff door)
$flash = null;

/* ---- Approve / Paid / Decline / Re-open / Record ------------------- */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Security::verifyCsrf()) {
        $flash = ['bad', 'Session expired — please try again.'];
    } else {
        try {
            Auth::requireAdmin('refunds.process');

            $action    = (string) ($_POST['action'] ?? '');
            $bookingId = (int) ($_POST['booking_id'] ?? 0);
            $note      = Security::clean($_POST['note'] ?? '', 255);
            $method    = Security::clean($_POST['method'] ?? '', 20);
            $utr       = Security::clean($_POST['utr'] ?? ($_POST['ref'] ?? ''), 60);
            $amount    = round(max(0.0, (float) ($_POST['amount'] ?? 0)), 2);
            $adminId   = (int) ($admin['id'] ?? 0);

            $res = match ($action) {
                'approve' => RefundDesk::approve($bookingId, $amount, $note, $adminId, $method, $utr),
                'paid'    => RefundDesk::markPaid($bookingId, $method, $utr, $note, $adminId),
                'deny'    => RefundDesk::deny($bookingId, $note, $adminId),
                'reopen'  => RefundDesk::reopen($bookingId, $note, $adminId),
                'record'  => RefundDesk::record($bookingId, $note, $adminId),
                default   => null,
            };
            $flash = $res === null ? ['bad', 'Unknown action.'] : [$res['done'] ? 'ok' : 'warn', $res['message']];
        } catch (Throwable $e) {
            $flash = ['bad', $e->getMessage()];
        }
    }
}

/* ---- The queue ----------------------------------------------------- */
$tabs   = ['pending' => 'Awaiting decision', 'processed' => 'Approved', 'denied' => 'Declined', 'held' => 'Held money'];
$tab    = (string) ($_GET['tab'] ?? 'pending');
// Deep link from booking-view.php: highlight + scroll to this PNR's row.
$hlPnr  = Security::clean($_GET['pnr'] ?? '', 30);
if (!isset($tabs[$tab])) { $tab = 'pending'; }

$deskP = [];                                     // own1: a counter sees its own desk's refunds
$deskW = CounterDesk::andMine('b', $deskP);
$by1   = Auth::bookingScopeAdminId();
if ($by1 !== null) { $deskW = ' AND b.sold_by_admin_id = ' . $by1; }
if ($deskW !== '') {
    unset($tabs['held']);
    if ($tab === 'held') { $tab = 'pending'; }
}
$rows = $tab === 'held' ? [] : Database::fetchAll(
    "SELECT b.id, b.pnr, b.contact_phone, b.contact_email, b.total_amount, b.refund_amount,
            b.refund_status, b.refund_ref, b.cancel_reason, b.cancelled_at, b.created_at,
            r.from_city, r.to_city, bl.travel_date,
            (SELECT COUNT(*) FROM booking_passengers bp WHERE bp.booking_id = b.id) AS seat_count
       FROM bookings b
       LEFT JOIN booking_legs bl ON bl.booking_id = b.id AND bl.leg_type = 'outbound'
       LEFT JOIN schedules s ON s.id = bl.schedule_id
       LEFT JOIN routes    r ON r.id = s.route_id
      WHERE b.refund_status = :st{$deskW}
      ORDER BY b.cancelled_at DESC, b.id DESC
      LIMIT 300",
    ['st' => $tab] + $deskP
);
$rowIds = array_map(static fn(array $q): int => (int) $q['id'], $rows);
$caps   = RefundDesk::capMany($rowIds);          // money actually received - the approve ceiling
$latest = RefundDesk::latestFor($rowIds);        // the refunds trail row (approved / paid / denied)
$held   = $tab === 'held' ? RefundDesk::heldMoney() : ['intents' => [], 'icici' => [], 'forced' => []];

/* Counts for the tab labels — one grouped query, not three. */
$counts = ['pending' => 0, 'processed' => 0, 'denied' => 0, 'held' => 0];
foreach (Database::fetchAll(
    "SELECT b.refund_status, COUNT(*) AS n FROM bookings b
      WHERE b.refund_status <> 'none'{$deskW} GROUP BY b.refund_status", $deskP
) as $c) {
    $counts[(string) $c['refund_status']] = (int) $c['n'];
}
if ($tab === 'held') {
    $counts['held'] = count($held['intents']) + count($held['icici']) + count($held['forced']);
}

$pendingValue = (float) Database::scalar(
    "SELECT COALESCE(SUM(b.refund_amount), 0) FROM bookings b WHERE b.refund_status = 'pending'{$deskW}", $deskP, 0
);
$paidThisMonth = (float) Database::scalar(
    "SELECT COALESCE(SUM(b.refund_amount), 0) FROM bookings b
      WHERE b.refund_status = 'processed' AND b.cancelled_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01'){$deskW}", $deskP, 0
);
$approvedUnpaid = 0;
if (RefundDesk::ready()) {
    // pro1 (24 Dec 2026): by the day it was approved (the card's own words), not the day the ticket was cancelled
    $paidThisMonth = (float) Database::scalar("SELECT COALESCE(SUM(f.amount), 0) FROM refunds f JOIN bookings b ON b.id = f.booking_id WHERE f.status IN ('approved', 'paid') AND f.approved_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01'){$deskW}", $deskP, 0);
    $approvedUnpaid = (int) Database::scalar("SELECT COUNT(*) FROM refunds f JOIN bookings b ON b.id = f.booking_id WHERE f.status = 'approved'{$deskW}", $deskP, 0);
}

/* Decision trail — who approved, paid, declined or re-opened what, most recent first. */
$trail = $deskW !== '' ? [] : Database::fetchAll(
    "SELECT action, entity_id, actor_name, detail, created_at
       FROM audit_logs
      WHERE action IN ('refund.approve','refund.paid','refund.deny','refund.reopen','refund.record')
      ORDER BY id DESC LIMIT 25"
);

$canProcess = Auth::can('refunds.process');
$csrf       = Security::e(Security::csrfToken());
$k          = CSRF_TOKEN_NAME;
$inSt       = 'padding:7px 9px;border:1px solid var(--line);border-radius:8px;font-size:12px';
$methodOpts = static function (bool $withNone) : string {
    $h = $withNone ? '<option value="">— अझै पठाइएको छैन · not paid yet —</option>' : '<option value="">— कसरी फिर्ता? · how paid back? —</option>';
    foreach (RefundDesk::METHODS as $mk => $ml) {
        $h .= '<option value="' . Security::e($mk) . '">' . Security::e($ml) . '</option>';
    }
    return $h;
};

admin_header('Refunds', 'refunds');

if ($flash !== null) {
    echo '<div class="flash ' . $flash[0] . '">' . Security::e($flash[1]) . '</div>';
}
?>
<div class="cards">
  <div class="card"><div class="k">Awaiting decision</div><div class="v"><?= $counts['pending'] ?></div></div>
  <div class="card"><div class="k">Value pending</div><div class="v"><?= Security::e(inr($pendingValue)) ?></div></div>
  <div class="card"><div class="k">Approved this month</div><div class="v"><?= Security::e(inr($paidThisMonth)) ?></div></div>
  <div class="card"><div class="k">Approved, not paid yet</div><div class="v"><?= $approvedUnpaid ?></div></div>
  <div class="card"><div class="k">Declined (all time)</div><div class="v"><?= $counts['denied'] ?></div></div>
</div>

<div class="toolbar">
  <?php foreach ($tabs as $tk => $tlabel): ?>
    <a class="btn <?= $tk === $tab ? '' : 'ghost' ?>" href="?tab=<?= Security::e($tk) ?>">
      <?= Security::e($tlabel) ?><?= $tk === 'held' && $tab !== 'held' ? '' : ' (' . $counts[$tk] . ')' ?>
    </a>
  <?php endforeach; ?>
</div>

<?php if ($tab !== 'held'): ?>
<div class="panel">
  <h2><?= Security::e($tabs[$tab]) ?> · <?= count($rows) ?> booking<?= count($rows) === 1 ? '' : 's' ?></h2>
  <table>
    <thead><tr>
      <th>PNR</th><th>Route / Date</th><th>Received</th><th>Refund due</th>
      <th>Cancelled</th><th style="width:340px"><?= $canProcess ? 'Decision' : 'Status' ?></th>
    </tr></thead>
    <tbody>
    <?php if ($rows === []): ?>
      <tr><td colspan="6" class="muted" style="padding:26px;text-align:center">
        <?= $tab === 'pending' ? '🎉 No refunds waiting. All settled.' : 'Nothing here yet.' ?>
      </td></tr>
    <?php else: foreach ($rows as $q):
        $cap = $caps[(int) $q['id']] ?? ['verified' => 0.0, 'held' => 0.0, 'refunded' => 0.0, 'cap' => 0.0];
        $lr  = $latest[(int) $q['id']] ?? null;
        $lrSt = $lr !== null ? (string) $lr['status'] : '';
    ?>
      <tr data-pnr="<?= Security::e($q['pnr']) ?>">
        <td class="mono">
          <a href="<?= $base ?>/admin/booking-view.php?pnr=<?= urlencode($q['pnr']) ?>"><?= Security::e($q['pnr']) ?></a>
          <div class="muted"><?= Security::e($q['contact_phone']) ?></div>
        </td>
        <td>
          <?= Security::e(($q['from_city'] ?? '—') . ' → ' . ($q['to_city'] ?? '—')) ?>
          <div class="muted"><?= Security::e(formatDate($q['travel_date'] ?? null)) ?> · <?= (int) $q['seat_count'] ?> seat<?= (int) $q['seat_count'] === 1 ? '' : 's' ?></div>
        </td>
        <td><?= Security::e(inr($cap['verified'] + $cap['held'])) ?>
          <div class="muted">fare <?= Security::e(inr((float) $q['total_amount'])) ?></div>
          <?php if ($cap['held'] > 0): ?><div class="muted">incl. <?= Security::e(inr($cap['held'])) ?> held at the bank</div><?php endif; ?>
        </td>
        <td><strong><?= Security::e(inr((float) $q['refund_amount'])) ?></strong>
          <?php if ((float) $q['total_amount'] > 0): ?>
            <div class="muted"><?= (int) round((float) $q['refund_amount'] * 100 / (float) $q['total_amount']) ?>% of fare</div>
          <?php endif; ?>
          <?php if ($tab === 'pending'): ?>
            <div class="muted">max <?= Security::e(inr($cap['cap'])) ?></div>
          <?php endif; ?>
        </td>
        <td>
          <?= Security::e($q['cancelled_at'] ? timeAgo((string) $q['cancelled_at']) : '—') ?>
          <div class="muted"><?= Security::e(truncate((string) ($q['cancel_reason'] ?? ''), 48)) ?></div>
        </td>
        <td>
          <?php if ($tab === 'processed'): ?>
            <?php if ($lrSt === 'approved'): ?>
              <?= admin_pill('pending') ?> <span class="muted">स्वीकृत, पैसा पठाउन बाँकी · approved, money not sent yet</span>
            <?php else: ?>
              <?= admin_pill('confirmed') ?>
              <?php if ($lrSt === 'paid'): ?>
                <div class="muted mono">paid · <?= Security::e(RefundDesk::METHODS[(string) $lr['method']] ?? (string) $lr['method']) ?><?= !empty($lr['utr']) ? ' · ' . Security::e((string) $lr['utr']) : '' ?></div>
              <?php endif; ?>
            <?php endif; ?>
          <?php elseif ($tab === 'denied' || !$canProcess): ?>
            <?= admin_pill($tab === 'denied' ? 'rejected' : 'pending') ?>
          <?php endif; ?>
          <?php if ($lrSt !== 'paid' && !empty($q['refund_ref'])): ?>
            <div class="muted mono">ref <?= Security::e($q['refund_ref']) ?></div>
          <?php endif; ?>

          <?php if (!$canProcess): ?>
            <?php /* read-only staff: status only */ ?>
          <?php elseif ($tab === 'pending'): ?>
            <form method="post" class="row-actions rf-once" style="align-items:center;flex-wrap:wrap">
              <input type="hidden" name="<?= $k ?>" value="<?= $csrf ?>">
              <input type="hidden" name="booking_id" value="<?= (int) $q['id'] ?>">
              <input type="number" name="amount" step="0.01" min="0" max="<?= Security::e(number_format($cap['cap'], 2, '.', '')) ?>"
                     value="<?= Security::e(number_format((float) $q['refund_amount'], 2, '.', '')) ?>"
                     title="Amount to refund (max = money received)" aria-label="Refund amount"
                     style="width:92px;<?= $inSt ?>">
              <select name="method" aria-label="How the money goes back" style="width:150px;<?= $inSt ?>"><?= $methodOpts(true) ?></select>
              <input type="text" name="utr" placeholder="UTR (UPI / bank)" maxlength="40" autocomplete="off"
                     style="width:120px;<?= $inSt ?>">
              <input type="text" name="note" placeholder="Reason (needed to decline)" maxlength="255"
                     style="flex:1;min-width:120px;<?= $inSt ?>">
              <button class="btn ok" type="submit" name="action" value="approve"
                      onclick="return confirm('Approve this refund and message the customer?')">✓ Approve</button>
              <button class="btn bad" type="submit" name="action" value="deny" formnovalidate
                      onclick="return confirm('Decline this refund? The customer is told the reason you typed.')">✕ Decline</button>
            </form>
          <?php elseif ($tab === 'processed' && $lrSt === 'approved'): ?>
            <form method="post" class="row-actions rf-once" style="align-items:center;flex-wrap:wrap;margin-top:6px">
              <input type="hidden" name="<?= $k ?>" value="<?= $csrf ?>">
              <input type="hidden" name="booking_id" value="<?= (int) $q['id'] ?>">
              <select name="method" required aria-label="How the money went back" style="width:150px;<?= $inSt ?>"><?= $methodOpts(false) ?></select>
              <input type="text" name="utr" placeholder="UTR (UPI / bank)" maxlength="40" autocomplete="off"
                     style="width:120px;<?= $inSt ?>">
              <input type="text" name="note" placeholder="Note (optional)" maxlength="255"
                     style="flex:1;min-width:100px;<?= $inSt ?>">
              <button class="btn ok" type="submit" name="action" value="paid"
                      onclick="return confirm('Record <?= Security::e(inr((float) $lr['amount'])) ?> as paid back and message the customer?')">💸 Mark paid</button>
            </form>
          <?php elseif ($tab === 'denied'): ?>
            <form method="post" class="rf-once" style="margin-top:6px">
              <input type="hidden" name="<?= $k ?>" value="<?= $csrf ?>">
              <input type="hidden" name="booking_id" value="<?= (int) $q['id'] ?>">
              <input type="hidden" name="note" value="Re-opened for review">
              <button class="btn ghost" type="submit" name="action" value="reopen" style="padding:5px 9px;font-size:12px">↩ Re-open</button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; endif; ?>
    </tbody>
  </table>
</div>
<?php else:
    /* ---- Held money (P4-4): a LIST only. Each row goes on the desk by one click; nothing is automatic. ---- */
    $recordCell = static function (?int $bookingId, string $pnr, string $refundStatus) use ($canProcess, $k, $csrf, $inSt, $base): string {
        if ($bookingId === null || $bookingId <= 0 || $pnr === '') {
            return '<span class="muted">No booking - settle it in the ICICI dashboard by hand.</span>';
        }
        if ($refundStatus !== 'none') {
            $t = $refundStatus === 'pending' ? 'pending' : ($refundStatus === 'processed' ? 'processed' : 'denied');
            return '<a class="btn ghost" style="padding:5px 9px;font-size:12px" href="' . $base . '/admin/refunds.php?tab=' . $t . '&amp;pnr=' . urlencode($pnr) . '">'
                 . 'On the desk (' . Security::e($refundStatus) . ') →</a>';
        }
        if (!$canProcess) {
            return '<span class="muted">Not on the refund desk yet.</span>';
        }
        return '<form method="post" class="row-actions rf-once" style="align-items:center">'
             . '<input type="hidden" name="' . $k . '" value="' . $csrf . '">'
             . '<input type="hidden" name="booking_id" value="' . (int) $bookingId . '">'
             . '<input type="text" name="note" required minlength="3" maxlength="255" placeholder="किन? · Why (e.g. paid twice)" style="flex:1;min-width:120px;' . $inSt . '">'
             . '<button class="btn" type="submit" name="action" value="record" style="padding:5px 9px;font-size:12px"'
             . ' onclick="return confirm(\'Put ' . Security::e($pnr) . ' on the refund desk? Nothing is paid until you approve it there.\')">📝 Record refund</button>'
             . '</form>';
    };
?>
<div class="panel">
  <h2>Held money · पैसा आयो, टिकट छैन</h2>
  <p class="muted">Money the system knows was paid, that no ticket keeps. This list changes nothing by itself:
    "Record refund" puts the booking on the desk (Awaiting decision) where you type the amount and approve it as usual.</p>

  <h3 style="margin-top:14px">ICICI paid at the bank, booking could not take it (HELD) · <?= count($held['intents']) ?></h3>
  <table>
    <thead><tr><th>PNR</th><th>Attempt</th><th>Amount</th><th>When</th><th>Booking</th><th style="width:340px">Refund</th></tr></thead>
    <tbody>
    <?php if ($held['intents'] === []): ?>
      <tr><td colspan="6" class="muted" style="padding:16px;text-align:center">Nothing held.</td></tr>
    <?php else: foreach ($held['intents'] as $h): ?>
      <tr data-pnr="<?= Security::e((string) ($h['pnr'] ?? '')) ?>">
        <td class="mono"><?php if (!empty($h['pnr'])): ?><a href="<?= $base ?>/admin/booking-view.php?pnr=<?= urlencode((string) $h['pnr']) ?>"><?= Security::e((string) $h['pnr']) ?></a><?php else: ?>—<?php endif; ?></td>
        <td class="mono"><?= Security::e((string) $h['ref']) ?><div class="muted"><?= Security::e((string) $h['kind']) ?><?= (string) $h['env'] !== 'production' ? ' · UAT test - not real money' : '' ?></div></td>
        <td><?= Security::e(inr((float) $h['amount'])) ?> <span class="muted"><?= Security::e((string) $h['currency']) ?></span></td>
        <td class="muted"><?= Security::e(timeAgo((string) ($h['updated_at'] ?? $h['created_at']))) ?></td>
        <td><?= !empty($h['booking_status']) ? admin_pill((string) $h['booking_status']) : '—' ?></td>
        <td><?= $recordCell(isset($h['booking_id']) ? (int) $h['booking_id'] : null, (string) ($h['pnr'] ?? ''), (string) ($h['refund_status'] ?? 'none')) ?></td>
      </tr>
    <?php endforeach; endif; ?>
    </tbody>
  </table>

  <h3 style="margin-top:18px">Bank-verified ICICI money on a rejected / cancelled booking · <?= count($held['icici']) ?></h3>
  <table>
    <thead><tr><th>PNR</th><th>Reference</th><th>Amount</th><th>Payment</th><th>Booking</th><th style="width:340px">Refund</th></tr></thead>
    <tbody>
    <?php if ($held['icici'] === []): ?>
      <tr><td colspan="6" class="muted" style="padding:16px;text-align:center">Nothing here.</td></tr>
    <?php else: foreach ($held['icici'] as $h): ?>
      <tr data-pnr="<?= Security::e((string) $h['pnr']) ?>">
        <td class="mono"><a href="<?= $base ?>/admin/booking-view.php?pnr=<?= urlencode((string) $h['pnr']) ?>"><?= Security::e((string) $h['pnr']) ?></a></td>
        <td class="mono"><?= Security::e((string) $h['utr_number']) ?><div class="muted"><?= Security::e(truncate((string) ($h['match_note'] ?? ''), 60)) ?></div></td>
        <td><?= Security::e(inr((float) $h['amount'])) ?></td>
        <td><?= admin_pill((string) $h['payment_status']) ?></td>
        <td><?= admin_pill((string) $h['booking_status']) ?></td>
        <td><?= $recordCell((int) $h['booking_id'], (string) $h['pnr'], (string) $h['refund_status']) ?></td>
      </tr>
    <?php endforeach; endif; ?>
    </tbody>
  </table>

  <h3 style="margin-top:18px">Force-cancelled with a verified payment · <?= count($held['forced']) ?></h3>
  <table>
    <thead><tr><th>PNR</th><th>Received</th><th>Cancelled</th><th>Reason</th><th style="width:340px">Refund</th></tr></thead>
    <tbody>
    <?php if ($held['forced'] === []): ?>
      <tr><td colspan="5" class="muted" style="padding:16px;text-align:center">Nothing here.</td></tr>
    <?php else: foreach ($held['forced'] as $h): ?>
      <tr data-pnr="<?= Security::e((string) $h['pnr']) ?>">
        <td class="mono"><a href="<?= $base ?>/admin/booking-view.php?pnr=<?= urlencode((string) $h['pnr']) ?>"><?= Security::e((string) $h['pnr']) ?></a></td>
        <td><?= Security::e(inr((float) $h['paid'])) ?><div class="muted"><?= (int) $h['payments'] ?> payment<?= (int) $h['payments'] === 1 ? '' : 's' ?></div></td>
        <td class="muted"><?= Security::e($h['cancelled_at'] ? timeAgo((string) $h['cancelled_at']) : '—') ?></td>
        <td class="muted"><?= Security::e(truncate((string) ($h['cancel_reason'] ?? ''), 60)) ?></td>
        <td><?= $recordCell((int) $h['booking_id'], (string) $h['pnr'], (string) $h['refund_status']) ?></td>
      </tr>
    <?php endforeach; endif; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php if ($trail !== []): ?>
<div class="panel">
  <h2>Decision trail</h2>
  <table>
    <thead><tr><th>When</th><th>PNR</th><th>Decision</th><th>By</th><th>Note</th></tr></thead>
    <tbody>
    <?php foreach ($trail as $t): ?>
      <tr>
        <td class="muted"><?= Security::e(timeAgo((string) $t['created_at'])) ?></td>
        <td class="mono"><?= Security::e((string) $t['entity_id']) ?></td>
        <td>
          <?php $a = (string) $t['action']; ?>
          <?= in_array($a, ['refund.approve', 'refund.paid'], true) ? admin_pill('confirmed') : ($a === 'refund.deny' ? admin_pill('rejected') : admin_pill('pending')) ?>
          <?php if ($a === 'refund.paid'): ?><span class="muted">paid</span><?php elseif ($a === 'refund.record'): ?><span class="muted">recorded</span><?php endif; ?>
        </td>
        <td><?= Security::e((string) ($t['actor_name'] ?: 'system')) ?></td>
        <td class="muted"><?= Security::e(truncate((string) ($t['detail'] ?? ''), 70)) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<p class="muted">
  A refund appears here the moment a paid booking is cancelled — the amount comes from the
  cancellation policy in <span class="mono">Fare::refundFor()</span>. Approving messages the customer
  on WhatsApp, SMS and email; marking it paid sends the UTR; declining tells them the reason you typed.
  The most you can approve is the money actually received on the booking. Every step is written to the
  audit log, and nothing here refunds by itself — each refund is one click by the owner.
</p>
<script>
/* p1: one click = one decision. The button's value rides along as a hidden field, then every button
   in the form is disabled so a double click / double tap cannot send the same decision twice
   (the server refuses a second one anyway). */
(function(){
  var fs = document.querySelectorAll('form.rf-once');
  for (var i = 0; i < fs.length; i++) {
    fs[i].addEventListener('submit', function(ev){
      var f = ev.currentTarget;
      if (f.getAttribute('data-sent') === '1') { ev.preventDefault(); return; }
      f.setAttribute('data-sent', '1');
      var s = ev.submitter;
      if (s && s.name) { var h = document.createElement('input'); h.type = 'hidden'; h.name = s.name; h.value = s.value; f.appendChild(h); }
      setTimeout(function(){ var bs = f.querySelectorAll('button'); for (var j = 0; j < bs.length; j++) { bs[j].disabled = true; } }, 0);
    });
  }
})();
</script>
<?php
/* Deep link from booking-view.php (?pnr=): highlight + scroll to that row. */
if ($hlPnr !== '') {
    echo '<script>(function(){var p=' . json_encode($hlPnr) . ';var r=document.querySelectorAll("tr[data-pnr]");'
       . 'for(var i=0;i<r.length;i++){if(r[i].getAttribute("data-pnr")===p){'
       . 'r[i].classList.add("row-highlight");r[i].scrollIntoView({block:"center"});break;}}})();</script>';
}
admin_footer();
