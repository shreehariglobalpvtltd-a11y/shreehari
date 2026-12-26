<?php
/**
 * admin/ticket-80mm.php?pnr=… — the counter's 80 mm thermal receipt
 * (15 Oct 2026, SmartBook v5 §11). Opens the print dialog by itself; the
 * A4 ticket stays the PDF (download-ticket.php). Same facts as the ticket:
 * PNR + verify QR (the scanner reads it), route, date, pickup + reporting
 * time, berths, total, payment state, the one cancellation policy and the
 * helpline. Staff only; an agent prints only what they sold.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('bookings.view');
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/boarding.php';
require_once INCLUDE_PATH . '/sitefacts.php';
require_once INCLUDE_PATH . '/seats.php';

$e   = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$pnr = strtoupper(trim((string) ($_GET['pnr'] ?? '')));
$b   = Security::isValidPnr($pnr) ? BookingService::findByPnr($pnr) : null;
$scope = Auth::bookingScopeAdminId();
if ($b === null || ($scope !== null && (int) $b['sold_by_admin_id'] !== $scope)
    || !CounterDesk::bookingVisible((int) $b['id'])) {
    http_response_code(404);
    exit('Ticket not found.');
}
if ((string) $b['status'] !== 'confirmed') {
    exit('This booking is not confirmed yet — no ticket to print.');
}
require_once INCLUDE_PATH . '/ticketactions.php';
TicketActions::auditPrint($pnr, '80mm');
$leg = Database::fetch(
    "SELECT l.*, r.from_city, r.to_city, COALESCE(s.dep_time_override, r.dep_time) AS dep, s.id AS sid, s.route_id AS rid, bus.bus_number
       FROM booking_legs l JOIN schedules s ON s.id = l.schedule_id JOIN routes r ON r.id = s.route_id LEFT JOIN buses bus ON bus.id = s.bus_id
      WHERE l.booking_id = :b ORDER BY l.id LIMIT 1",
    ['b' => (int) $b['id']]
);
$pax   = Database::fetchAll('SELECT full_name, seat_no, gender FROM booking_passengers WHERE booking_id = :b ORDER BY is_primary DESC, id', ['b' => (int) $b['id']]);
$seats = array_values(array_filter(array_map(static fn(array $p): string => (string) $p['seat_no'], $pax)));
$coach = $leg !== null ? Seats::coachForSchedule((int) $leg['sid']) : 'sleeper';
$mode  = (string) ($b['booking_mode'] ?? 'sharing') === 'private' ? 'private' : 'sharing';
$paid  = (bool) Database::exists("SELECT 1 FROM payments WHERE booking_id = :b AND status = 'verified'", ['b' => (int) $b['id']]);
/* adv1 (20 Dec 2026): an advance alone is not PAID - the rest is still due at boarding */
$adv80 = null;
if ((float) ($b['advance_amount'] ?? 0) > 0) {
    require_once INCLUDE_PATH . '/advancepay.php';
    $in80  = AdvancePay::verified((int) $b['id']);
    $adv80 = ['in' => $in80, 'due' => max(0.0, round((float) $b['total_amount'] - $in80, 2))];
    $paid  = $adv80['due'] <= 0.009;
}
$disp  = $leg !== null ? Boarding::stopDisplay((string) $leg['boarding_stop']) : ['name' => '', 'time' => null];
$time  = $leg !== null && $leg['boarding_time'] ? substr((string) $leg['boarding_time'], 0, 5) : (string) ($disp['time'] ?? '');
$report = '';
if (preg_match('/^(\d{2}):(\d{2})$/', $time, $m) === 1) {
    $mins   = ((int) $m[1] * 60 + (int) $m[2] - Settings::getInt('report_before_min', 60) + 1440) % 1440;
    $report = sprintf('%02d:%02d', intdiv($mins, 60), $mins % 60);
}
$F  = SiteFacts::all();
/* tkt (22 Dec 2026): the slip carries what the A4 ticket does - bus, floor, issue time */
$bus80   = $leg !== null ? trim(Fleet::publicNumber((string) ($leg['bus_number'] ?? ''))) : '';
$floor80 = (string) Ticket::seatHero($b, $seats)['floor'];
$iss80   = (string) Database::scalar('SELECT issued_at FROM tickets WHERE booking_id = :b', ['b' => (int) $b['id']], '');
$iss80   = $iss80 !== '' ? date('j M Y H:i', (int) strtotime($iss80)) : '';
$qr = QrCode::dataUri(Ticket::qrPayload($b, $seats), 4, 2);
/* 19 Nov 2026 (TK-3 / TK-5): the issuing company (Nepal letterhead on a Nepal sale),
   the berths big, and an NPR sale's amounts in NPR (Ticket::money, the frozen rate). */
$co80   = Ticket::companyOf($b);
$seat80 = implode(' · ', array_map(static fn(string $s): string => Seats::displayLabel($s, $coach, $mode), $seats));
$amt80  = static fn(float $a): string => Ticket::isNprSale($b) ? Ticket::money($b, $a, false) : inr($a);
/* 25 Nov 2026 (mp1 tk): the PAID stamp words of the PNG / PDF ("PAID · नगद प्राप्त भयो / Cash
   received" for cash; never a pay QR here) and "Booked by" on the clean ticket. */
$st80 = null;
try {
    $st80 = Ticket::cashNoPayQrOn() || Ticket::cleanV2On() ? Ticket::stampFor((int) $b['id']) : null;
} catch (Throwable $e) {
    $st80 = null;
}
/* 25 Nov 2026 (wx1): the pickup map QR - the SAME link the printed ticket carries
   (Ticket::mapQrs 'board' row), under the verify QR; none when the stop has no pin. */
$map80 = '';
if ($leg !== null) {
    try {
        foreach (Ticket::mapQrs(['boarding_stop' => (string) $leg['boarding_stop'], 'route_id_for_stop' => (int) ($leg['rid'] ?? 0),
            'from_city' => (string) $leg['from_city'], 'to_city' => (string) $leg['to_city']] + $b) as $mq80) {
            if (($mq80['kind'] ?? '') === 'board' && (string) $mq80['payload'] !== '') {
                $map80 = QrCode::dataUri((string) $mq80['payload'], 4, 2);
                break;
            }
        }
    } catch (Throwable $e80) {
        $map80 = '';
    }
}
/* pos1 (25 Dec 2026): the printer of this device, one profile per side (IN / NP) and portal
   (agent / office) - admin/printer-setup.php. Only paper width, letter size and auto-print. */
require_once INCLUDE_PATH . '/posprinter.php';
$prn80 = PosPrinter::profileFor($admin);
$logo80 = PosPrinter::logoUri($co80);
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><title><?= $e($pnr) ?> · 80 mm</title>
<style>
@page{size:80mm auto;margin:3mm}
*{box-sizing:border-box}
body{margin:0;width:74mm;font:12px/1.35 "Segoe UI",Arial,"Noto Sans Devanagari",sans-serif;color:#000}
h1{font-size:15px;margin:0;text-align:center;letter-spacing:.04em}
.logo{display:block;margin:0 auto 4px;max-width:36mm;max-height:20mm;filter:grayscale(1) contrast(1.6)}
.c{text-align:center}.sm{font-size:11px;font-weight:500}.b{font-weight:700}
.pnr{font-size:18px;font-weight:800;text-align:center;letter-spacing:.05em;margin:4px 0}
hr{border:0;border-top:1px dashed #000;margin:5px 0}
table{width:100%;border-collapse:collapse}td{padding:1px 0;vertical-align:top}td:last-child{text-align:right}
.qr{display:block;margin:4px auto;width:34mm;height:34mm;image-rendering:pixelated}
.big{font-size:16px;font-weight:800}
.seat{border:2px solid #000;border-radius:4px;padding:2px 4px;margin:4px 0;text-align:center}
.seat small{display:block;font-size:10px;font-weight:700;letter-spacing:.06em}
.seat b{display:block;font-size:26px;line-height:1.1;font-weight:900;letter-spacing:.03em}
.box{border:1px solid #000;padding:3px;text-align:center;font-weight:800;margin:4px 0}
@media screen{body{margin:10px auto;box-shadow:0 0 0 1px #ccc;padding:6px}}
.np{display:block;text-align:center;font-size:12px;margin:0 0 6px}@media print{.np{display:none}}
</style></head>
<body data-prn="<?= $e($prn80) ?>">
<script src="/assets/js/pos-printer.js?v=20261225s"></script>
<script>
/* no saved printer (or the script did not load) = exactly as before: 80 mm, print at once */
window.addEventListener('load', function () {
  if (window.ShgPrinter) { ShgPrinter.apply(document, document.body.getAttribute('data-prn')); }
  else { setTimeout(function () { window.print(); }, 250); }
});
</script>
<a class="np" href="/admin/printer-setup.php" target="_blank" rel="noopener">🖨️ प्रिन्टर सेटिङ · Printer setup</a>
<?php if ($logo80 !== ''): ?><img class="logo" src="<?= $e($logo80) ?>" alt=""><?php endif; ?>
<?php if (($co80['entity'] ?? 'IN') === 'NP'): ?>
<h1><?= $e(strtoupper((string) $co80['name'])) ?></h1>
<div class="c sm"><?= $e(implode(' · ', array_filter([(string) ($co80['regLine'] ?? ''), (string) $co80['phone']], 'strlen'))) ?></div>
<?php else: ?>
<h1><?= $e(strtoupper((string) $F['brand']['name'])) ?></h1>
<div class="c sm">CIN <?= $e($F['brand']['cin']) ?><?php if ((string) ($F['brand']['gstin'] ?? '') !== ''): ?><br>GSTIN <?= $e($F['brand']['gstin']) ?><?php endif; ?><br><?= $e($F['support']['phone']) ?></div>
<?php endif; ?>
<hr>
<div class="pnr"><?= $e($pnr) ?></div>
<img class="qr" src="<?= $e($qr) ?>" alt="Verify QR">
<?php if ($map80 !== ''): ?><img class="qr" src="<?= $e($map80) ?>" alt="Pickup map QR"><div class="c sm b">चढ्ने ठाउँ · PICKUP MAP</div><?php endif; ?>
<?php if ($seat80 !== ''): ?><div class="seat"><small>सिट · SEAT<?= count($seats) > 1 ? 'S' : '' ?></small><b><?= $e($seat80) ?></b><?php if ($floor80 !== ''): ?><small><?= $e($floor80) ?></small><?php endif; ?></div><?php endif; ?>
<?php if ($leg !== null): ?>
<table>
  <tr><td>Route</td><td class="b"><?= $e($leg['from_city'] . ' → ' . $leg['to_city']) ?></td></tr>
  <tr><td>Date</td><td class="b"><?= $e(formatDate((string) $leg['travel_date'], 'D j M Y')) ?></td></tr>
  <tr><td>Boarding</td><td class="b"><?= $e((string) $disp['name']) ?> <?= $e($time) ?></td></tr>
  <?php if ($report !== ''): ?><tr><td>Report by</td><td class="b"><?= $e($report) ?></td></tr><?php endif; ?>
  <?php /* tkt (22 Dec 2026): drop, bus and mobile, as on the A4 ticket */ ?>
  <?php if (trim((string) ($leg['drop_stop'] ?? '')) !== ''): ?><tr><td>Drop</td><td class="b"><?= $e(explode(' @ ', (string) $leg['drop_stop'])[0]) ?></td></tr><?php endif; ?>
  <?php if ($bus80 !== ''): ?><tr><td>Bus</td><td class="b"><?= $e($bus80) ?></td></tr><?php endif; ?>
  <?php if (!isPlaceholderPhone((string) $b['contact_phone'])): ?><tr><td>Mobile</td><td class="b"><?= $e((string) $b['contact_phone']) ?></td></tr><?php endif; ?>
</table>
<?php endif; ?>
<hr>
<table>
<?php foreach ($pax as $p): ?>
  <tr><td><?= $e($p['full_name']) ?><?= !empty($p['gender']) ? ' (' . $e(substr((string) $p['gender'], 0, 1)) . ')' : '' ?></td><td class="b"><?= $e(Seats::displayLabel((string) $p['seat_no'], $coach, $mode)) ?></td></tr>
<?php endforeach; ?>
</table>
<hr>
<?php if ((float) ($b['coupon_discount'] ?? 0) > 0): /* 15 Nov 2026: the discount and its share of the fare */ ?>
<table><tr><td>Fare</td><td class="b"><?= $e($amt80((float) $b['base_total'])) ?></td></tr>
<tr><td>Discount / छुट</td><td class="b">− <?= $e($amt80((float) $b['coupon_discount']) . Ticket::discountPctTxt($b)) ?></td></tr></table>
<?php endif; ?>
<table><tr><td>Total</td><td class="big"><?= $e($amt80((float) $b['total_amount'])) ?></td></tr>
<?php if (Ticket::isNprSale($b)): ?><tr><td class="sm">भारु · INR</td><td class="sm"><?= $e(inr((float) $b['total_amount'])) ?></td></tr><?php endif; ?></table>
<?php if (($tn80 = Ticket::ticketNote($b)) !== ''): ?><div class="box">Note / टिप्पणी: <?= $e($tn80) ?></div><?php endif; ?>
<?php if ($st80 !== null && Ticket::cashNoPayQrOn()): ?>
<div class="box"><?= $e($st80['stamp']['text']) ?></div>
<?php else: ?>
<div class="box"><?= $paid ? 'PAID' : ((int) $b['is_cod'] === 1 ? 'CASH — PAY AT BOARDING' : 'PAYMENT PENDING') ?></div>
<?php endif; ?>
<?php if ($adv80 !== null && !$paid): ?><div class="sm">अग्रिम · Advance paid: <b><?= $e($amt80($adv80['in'])) ?></b> · बाँकी · Balance: <b><?= $e($amt80($adv80['due'])) ?></b><br><?= $e(AdvancePay::NO_REFUND) ?></div><?php endif; ?>
<?php if ($st80 !== null && Ticket::cleanV2On() && $st80['bookedBy'] !== ''): ?><div class="sm">टिकट काट्ने · Booked by: <b><?= $e($st80['bookedBy']) ?></b></div><?php endif; ?>
<?php if ($st80 !== null && is_array($st80['payTo'] ?? null)): /* acct1 (owner 1 Dec 2026): who took the money / whom alone to pay */ ?><div class="sm"><?= $e($st80['payTo']['label']) ?> <b><?= $e($st80['payTo']['value']) ?></b></div><?php endif; ?>
<?php
/* acct1 (owner 1 Dec 2026: "passenger lai ticket ma niyam"): the first 4 passenger rules (admin/company-rules.php) */
$rules80 = [];
try {
    if (Settings::getBool('ticket_rules_on', true)) {
        require_once INCLUDE_PATH . '/companyrules.php';
        $rules80 = array_slice(CompanyRules::get('passenger'), 0, 4);
    }
} catch (Throwable $e80) {
    $rules80 = [];
}
if ($rules80 !== []): ?><div class="sm"><b>नियम · Rules</b><?php foreach ($rules80 as $ri => $r80): ?><br><?= $e(CompanyRules::digits((string) ($ri + 1)) . '. ' . $r80) ?><?php endforeach; ?></div><?php endif; ?>
<div class="sm"><?= $e(Fare::refundPolicyLine('en')) ?></div>
<hr>
<div class="c sm">Carry a photo ID · Rupaidiha ⇄ Jamunaha border<br><?php if ($iss80 !== ''): ?>Issued <?= $e($iss80) ?> · <?php endif; ?>Printed <?= $e(date('j M Y H:i')) ?> · <?= $e((string) ($admin['username'] ?? '')) ?></div>
</body></html>
