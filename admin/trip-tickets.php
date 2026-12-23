<?php
/**
 * admin/trip-tickets.php - print every ticket of one bus in one go (tkt, 22 Dec 2026).
 *
 *   ?date=&sid=            pick the bus, tick the passengers, choose the paper
 *   &print=1&layout=&b[]=  the sheet itself (opens the print dialog, one audit row)
 *   &img=<booking id>      the ticket picture of one booking on this bus
 *
 * The pictures are the normal ticket PNGs (Ticket::pngPath), the list and its order
 * are the chalani's own (ChalaniPng::departureMoney), so ticket and chalani agree.
 * They come through this page, not download-ticket.php, whose public limit of 30 a
 * minute is smaller than a full bus. Agent: own sales only. Isolated desk: own desk.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('bookings.view');
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/chalanipng.php';
require_once INCLUDE_PATH . '/ticketactions.php';

$date = Security::clean($_GET['date'] ?? '', 10);
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
    $date = todayISO();
}
$sid = max(0, (int) ($_GET['sid'] ?? 0));
$LAYOUTS = ['a4-1' => 'A4 — १ टिकट · 1 per page', 'a4-3' => 'A4 — ३ टिकट · 3 per page', '80mm' => '80 mm रोल · roll'];
$layout  = isset($LAYOUTS[(string) ($_GET['layout'] ?? '')]) ? (string) $_GET['layout'] : 'a4-3';

$buses = Database::fetchAll(
    "SELECT s.id, s.slot, r.from_city, r.to_city, COALESCE(s.dep_time_override, r.dep_time) AS dep, bu.bus_number
       FROM schedules s JOIN routes r ON r.id = s.route_id
       LEFT JOIN buses bu ON bu.id = COALESCE(s.bus_id, r.bus_id)
      WHERE s.travel_date = :d AND s.status <> 'cancelled' ORDER BY dep, s.slot, s.id",
    ['d' => $date]
);
$bus = null;
foreach ($buses as $x) {
    if ($sid > 0 ? (int) $x['id'] === $sid : $bus === null) { $bus = $x; }
}
$sid = (int) ($bus['id'] ?? 0);

/* one entry per booking (a family is one ticket), in pickup order */
$list = [];
if ($sid > 0) {
    foreach (ChalaniPng::departureMoney($sid, Auth::bookingScopeAdminId(), 'group', (string) (Auth::deskScopeCode() ?? ''))['rows'] as $r) {
        if ((string) $r['booking_status'] !== 'confirmed' || (int) ($r['is_void'] ?? 0) === 1) {
            continue;   // unpaid, or a voided ticket: nothing valid to print
        }
        $id = (int) $r['booking_id'];
        $list[$id] ??= ['pnr' => (string) $r['pnr'], 'name' => (string) $r['full_name'], 'phone' => (string) $r['contact_phone'],
            'stop' => Boarding::stopDisplay((string) $r['boarding_stop'])['name'], 'seats' => []];
        $list[$id]['seats'][] = Seats::displayLabel((string) $r['seat_no'], 'sleeper', (string) (($r['booking_mode'] ?? '') ?: 'sharing'));
    }
}

if (isset($_GET['img'])) {
    $id = (int) $_GET['img'];
    if (!isset($list[$id])) {
        http_response_code(404);
        exit('Ticket not found on this bus.');
    }
    session_write_close();   // the pictures load side by side
    try {
        Response::inline(Ticket::pngPath($id), 'image/png');
    } catch (Throwable $ex) {
        Logger::exception($ex);
        http_response_code(500);
        exit('Ticket picture failed.');
    }
}

$title = $bus !== null ? $bus['from_city'] . ' → ' . $bus['to_city'] . ' · ' . formatDate($date, 'D j M Y') . ' · ' . substr((string) $bus['dep'], 0, 5) : '';
$here  = ['date' => $date, 'sid' => $sid];

if (!empty($_GET['print'])) {
    $want = array_map('intval', array_filter((array) ($_GET['b'] ?? []), 'is_scalar'));
    $pick = array_intersect_key($list, array_flip($want));
    if ($pick === []) {
        header('Location: /admin/trip-tickets.php?' . http_build_query($here));
        exit;
    }
    Logger::audit('ticket.print_bulk', 'schedule', (string) $sid, null,
        ['layout' => $layout, 'count' => count($pick), 'pnrs' => array_values(array_column($pick, 'pnr'))], 'Bulk ticket print ' . $title);
    foreach ($pick as $t) { TicketActions::auditPrint((string) $t['pnr'], 'bulk-' . $layout); }   // so each ticket's copy count stays right
    $per   = ['a4-1' => 1, 'a4-3' => 3, '80mm' => 1][$layout];
    $sheet = ['a4-1' => ['A4 portrait', '1fr', '281mm'], 'a4-3' => ['A4 landscape', '1fr 1fr 1fr', '192mm'], '80mm' => ['80mm auto', '1fr', '']][$layout];
    ?><!doctype html>
<html lang="ne"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= Security::e('Tickets · ' . $title) ?></title>
<style>
@page{size:<?= $sheet[0] ?>;margin:<?= $layout === '80mm' ? '3mm' : '8mm' ?>}
body{margin:0;background:#fff;color:#000;font:14px/1.4 "Noto Sans Devanagari","Segoe UI",Arial,sans-serif}
.pg{display:grid;grid-template-columns:<?= $sheet[1] ?>;gap:4mm;justify-items:center;align-items:start;break-after:page}
.pg:last-of-type{break-after:auto}
.pg img{display:block;<?= $layout === '80mm' ? 'width:74mm;height:auto' : 'max-width:100%;max-height:' . $sheet[2] . ';width:auto;height:auto' ?>}
.top{padding:12px 16px;background:#0f2a5c;color:#fff;display:flex;gap:12px;align-items:center;flex-wrap:wrap}
.top button{min-height:44px;padding:0 18px;border:0;border-radius:10px;background:#f7931e;color:#1b1204;font:inherit;font-weight:800;cursor:pointer}
@media screen{.pg{max-width:<?= $layout === '80mm' ? '80mm' : '900px' ?>;margin:16px auto;padding-bottom:16px;border-bottom:2px dashed #999}}
@media print{.top{display:none}}
</style></head><body>
<div class="top"><b><?= Security::e($title) ?></b><span id="st" role="status">⏳ <?= count($pick) ?> टिकट तयार हुँदैछ · preparing</span><button type="button" onclick="window.print()">🖨️ प्रिन्ट · Print</button></div>
<?php foreach (array_chunk($pick, $per, true) as $page): ?>
<div class="pg"><?php foreach ($page as $id => $t): ?><img src="/admin/trip-tickets.php?<?= Security::e(http_build_query($here + ['img' => $id])) ?>" alt="<?= Security::e('Ticket ' . $t['pnr']) ?>"><?php endforeach; ?></div>
<?php endforeach; ?>
<script>
window.addEventListener('load', function () {
  var im = [].slice.call(document.images), bad = im.filter(function (i) { return !i.naturalWidth; });
  document.getElementById('st').textContent = bad.length
    ? '⚠️ ' + bad.map(function (i) { return i.alt; }).join(', ') + ' — बनेन, पेज फेरि खोल्नुहोस् · failed, reload this page'
    : '✓ ' + im.length + ' टिकट तयार · ready';
  if (!bad.length) window.print();
});
</script></body></html><?php
    exit;
}

admin_header('बसका सबै टिकट प्रिन्ट · Print trip tickets', 'trip-tickets.php');
$mf = '/admin/manifest.php?' . http_build_query($here);
?>
<style>
.wrap .panel{padding:14px 16px}
.tt-f{display:flex;gap:10px;flex-wrap:wrap;align-items:end;margin:0 0 14px}
.tt-f label{display:flex;flex-direction:column;gap:4px;font-weight:700;min-width:0;flex:1 1 200px}
.tt-f input,.tt-f select{min-height:46px;max-width:100%;font-size:16px}
.tt-l{list-style:none;margin:0;padding:0}
.tt-l label{display:flex;gap:12px;align-items:center;min-height:48px;padding:6px 4px;border-bottom:1px solid var(--line);cursor:pointer}
.tt-l input{width:22px;height:22px;flex:none}
.tt-l span{min-width:0;overflow-wrap:anywhere}
</style>
<form class="tt-f panel" method="get">
  <label>मिति · Date<input type="date" name="date" value="<?= Security::e($date) ?>" onchange="this.form.sid.value='';this.form.submit()"></label>
  <label>बस · Bus<select name="sid" onchange="this.form.submit()"><?php if ($buses === []): ?><option value="">— यो दिन बस छैन · No bus —</option><?php endif; ?>
    <?php foreach ($buses as $x): ?><option value="<?= (int) $x['id'] ?>"<?= (int) $x['id'] === $sid ? ' selected' : '' ?>><?= Security::e(substr((string) $x['dep'], 0, 5) . ' · ' . $x['from_city'] . ' → ' . $x['to_city'] . ($x['bus_number'] ? ' · ' . $x['bus_number'] : '')) ?></option><?php endforeach; ?>
  </select></label>
  <button class="btn" type="submit">हेर्नुहोस् · Show</button>
</form>
<?php if ($bus !== null): ?>
<div class="tka-row">
  <a class="tka" target="_blank" rel="noopener" href="<?= Security::e($mf . '&format=chalani') ?>">🖨️ चलानी प्रिन्ट · Print chalani</a>
  <a class="tka" target="_blank" rel="noopener" href="<?= Security::e($mf . '&format=chalanipdf') ?>">📄 चलानी PDF</a>
  <a class="tka" href="<?= Security::e($mf) ?>">📋 चलानी खोल्नुहोस् · Open chalani</a>
</div>
<?php if ($list === []): ?>
<div class="panel">यो बसमा प्रिन्ट गर्ने पक्का टिकट छैन · No confirmed ticket to print on this bus.</div>
<?php else: ?>
<form class="panel" method="get" target="_blank" id="ttForm">
  <input type="hidden" name="date" value="<?= Security::e($date) ?>"><input type="hidden" name="sid" value="<?= $sid ?>"><input type="hidden" name="print" value="1">
  <div class="tt-f" style="margin:0">
    <label>कागज · Paper<select name="layout"><?php foreach ($LAYOUTS as $lk => $lv): ?><option value="<?= $lk ?>"<?= $lk === $layout ? ' selected' : '' ?>><?= Security::e($lv) ?></option><?php endforeach; ?></select></label>
    <button class="btn" type="submit">🖨️ छानिएका प्रिन्ट · Print selected</button>
  </div>
  <ul class="tt-l">
    <li><label><input type="checkbox" checked onchange="var c=this.checked;[].forEach.call(document.querySelectorAll('#ttForm input[name=&quot;b[]&quot;]'),function(i){i.checked=c})"><b>सबै · All (<?= count($list) ?>)</b></label></li>
    <?php foreach ($list as $id => $t): ?>
    <li><label><input type="checkbox" name="b[]" value="<?= $id ?>" checked><span><b><?= Security::e($t['name']) ?></b> · 💺 <?= Security::e(implode(', ', $t['seats'])) ?> · <?= Security::e((string) $t['stop']) ?><br><small class="muted mono"><?= Security::e($t['pnr'] . ' · ' . $t['phone']) ?></small></span></label></li>
    <?php endforeach; ?>
  </ul>
</form>
<?php endif; endif; ?>
<?php admin_footer();
