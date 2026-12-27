<?php
/**
 * includes/slip80.php - the 80 mm ticket as one HTML page (sf1, 27 Dec 2026: moved out of admin/ticket-80mm.php unchanged,
 * so the POS sale can answer with the ticket itself and the paper starts one round trip earlier).
 * The caller has already checked who may see this booking and writes the print audit (TicketActions::auditPrint).
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

foreach (['qr', 'ticket', 'boarding', 'sitefacts', 'seats', 'counterdesk', 'cosign', 'ticketlink'] as $f80) {
    require_once INCLUDE_PATH . '/' . $f80 . '.php';
}

final class Slip80
{
    /** @param array<string,mixed> $b bookings row, confirmed @param array<string,mixed> $admin the signed-in person */
    public static function html(array $b, array $admin): string
    {
        $e   = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $pnr = (string) $b['pnr'];
        ob_start();
        try {
            self::page($b, $admin, $e, $pnr);
            return (string) ob_get_clean();
        } catch (Throwable $x) {
            ob_end_clean();
            throw $x;
        }
    }

    private static function page(array $b, array $admin, callable $e, string $pnr): void
    {
$leg = Database::fetch(
    "SELECT l.*, r.from_city, r.to_city, COALESCE(s.dep_time_override, r.dep_time) AS dep, s.id AS sid, s.slot, s.dep_time_override, r.dep_time AS route_dep, s.route_id AS rid, bus.bus_number
       FROM booking_legs l JOIN schedules s ON s.id = l.schedule_id JOIN routes r ON r.id = s.route_id LEFT JOIN buses bus ON bus.id = s.bus_id
      WHERE l.booking_id = :b ORDER BY l.id LIMIT 1",
    ['b' => (int) $b['id']]
);
if ($leg !== null) {
    $leg['boarding_stop'] = Boarding::labelOnDay((string) $leg['boarding_stop'], $leg['boarding_time'], (string) $leg['travel_date'], $leg['dep_time_override'], (string) $leg['route_dep'], (int) $leg['slot']);
}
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
/* short1: the money as it came in - नगद / UPI / eSewa / bank - one line each */
require_once INCLUDE_PATH . '/advancepay.php';
$way80    = ['cash' => 'नगद · Cash', 'cod' => 'नगद · Cash', 'upi' => 'अनलाइन · UPI', 'esewa' => 'अनलाइन · eSewa', 'bank' => 'अनलाइन · Bank'];
$wayS80   = ['cash' => 'नगद', 'upi' => 'UPI', 'esewa' => 'eSewa', 'bank' => 'Bank'];
$in80rows = [];
foreach (Database::fetchAll('SELECT ' . AdvancePay::methodSql('p') . " AS way, SUM(p.amount) AS amt FROM payments p WHERE p.booking_id = :b AND p.status = 'verified' GROUP BY 1", ['b' => (int) $b['id']]) as $r80) {
    $w80 = (string) $r80['way'] === 'cod' ? 'cash' : (string) $r80['way'];
    $in80rows[$w80] = ($in80rows[$w80] ?? 0.0) + (float) $r80['amt'];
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
} catch (Throwable $eS) {
    $st80 = null;
}
/* 25 Nov 2026 (wx1): the pickup map QR - the SAME link the printed ticket carries
   (Ticket::mapQrs 'board' row), under the verify QR; none when the stop has no pin. */
$map80 = ''; $mapAt80 = ''; $link80 = '';
if ($leg !== null) {
    try {
        foreach (Ticket::mapQrs(['boarding_stop' => (string) $leg['boarding_stop'], 'route_id_for_stop' => (int) ($leg['rid'] ?? 0),
            'from_city' => (string) $leg['from_city'], 'to_city' => (string) $leg['to_city']] + $b) as $mq80) {
            if (($mq80['kind'] ?? '') === 'board' && (string) $mq80['payload'] !== '') {
                $link80 = (string) $mq80['payload'];
                $map80 = QrCode::dataUri($link80, 4, 2);
                $mapAt80 = (string) ($mq80['place'] ?? '');
                break;
            }
        }
    } catch (Throwable $e80) {
        $map80 = '';
    }
}
/* mp27 (27 Dec 2026, owner: "Nepalgunj ko ticket ma admin le rakheko tyahi ko location QR"): a ticket of the Nepal company
   carries the Nepal office's own map (setting nepal_office_map) beside the pickup's, unless they are the same place. */
/* cs1 (27 Dec 2026, owner: "har counter ko aafnai naam, address, location QR"): the counter that sold it. Its own map QR
   comes first; the pickup's QR stays beside it only when the passenger boards somewhere else. */
$desk80 = null; $cnt80 = ''; $cntAt80 = 'Nepalgunj';
try {
    $desk80 = CounterDesk::slipFacts((string) ($b['counter_code'] ?? ''));
    if ($desk80 !== null && $desk80['map'] !== '') {
        $cnt80   = QrCode::dataUri($desk80['map'], 4, 2);
        $cntAt80 = $desk80['town'];
        if ($link80 !== '' && CounterDesk::samePlace($link80, $desk80['map'])) {
            $map80 = '';
        }
    }
} catch (Throwable $e80) {
    $cnt80 = '';
}
/* sf1 (27 Dec 2026, owner: "sano QR scan garda online ma live dekhiyos"): the passenger's own ticket page - picture, pickup
   map and where the bus is now. The pickup's map is on it, so beside a counter's own QR the paper does not repeat it. */
$web80 = '';
try {
    $l80 = TicketLink::forBooking((int) $b['id']);
    $web80 = $l80 !== '' ? QrCode::dataUri($l80, 4, 2) : '';
} catch (Throwable $e80) {
    $web80 = '';
}
if ($web80 !== '' && $cnt80 !== '') {
    $map80 = '';
}
/* the seal of a fully paid ticket: the company signatory's own signature (includes/cosign.php) and this ticket's keyed
   code (Ticket::scanCode, checked by the scanner) - a typed copy cannot make one. A second paper says it is one. */
$sign80 = $code80 = '';
if ($paid) {
    try {
        $sign80 = ($co80['entity'] ?? 'IN') === 'NP' ? '' : CoSign::dataUri();      // the India company's signatory signs its own tickets only
        $sc80   = Ticket::securityCodeFor((int) $b['id']);
        $code80 = $sc80 !== '' ? Ticket::scanCode((int) $b['id'], $sc80) : '';
    } catch (Throwable $e80) {
        $code80 = '';
    }
}
$copy80 = 1;
try {
    $copy80 = max(1, (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE entity_type = 'booking' AND action = 'ticket.print' AND entity_id = :p AND detail LIKE 'Ticket 80mm%'", ['p' => $pnr], 1));
} catch (Throwable $e80) {
    $copy80 = 1;
}
if ($cnt80 === '' && ($co80['entity'] ?? 'IN') === 'NP' && stripos($mapAt80, 'nepalgunj') === false) {
    try {
        $cm80  = Ticket::mapLink(Settings::getString('nepal_office_map', ''));
        $cnt80 = $cm80 !== '' ? QrCode::dataUri($cm80, 4, 2) : '';
    } catch (Throwable $e80) {
        $cnt80 = '';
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
@page{margin:0}
<?= PosPrinter::SLIP_CSS ?>

@media screen{body{margin:10px auto;box-shadow:0 0 0 1px #ccc;padding:6px}}
.np{display:block;text-align:center;font-size:12px;margin:0 0 6px}@media print{.np{display:none}}
</style></head>
<body data-prn="<?= $e($prn80) ?>">
<script src="/assets/js/pos-printer.js?v=20261227d"></script>
<script>
/* no saved printer (or the script did not load) = exactly as before: 80 mm, print at once */
window.addEventListener('load', function () {
  if (window.ShgPrinter) { ShgPrinter.apply(document, document.body.getAttribute('data-prn')); }
  else { setTimeout(function () { window.print(); }, 250); }
});
</script>
<a class="np" href="/admin/printer-setup.php" target="_blank" rel="noopener">🖨️ प्रिन्टर सेटिङ · Printer setup</a>
<?php /* short1 (27 Dec 2026, owner: "ticket lamo bhayo, 60% chhoto, akshar thulo"): one block, nothing said twice.
   The full rules and the big QR stay on the PDF / WhatsApp ticket; setting slip_rules_on = 1 prints the first four here too. */ ?>
<div class="hd"><?php if ($logo80 !== ''): ?><img class="logo" src="<?= $e($logo80) ?>" alt=""><?php endif; ?><div>
<?php if (($co80['entity'] ?? 'IN') === 'NP'): ?>
<h1><?= $e(strtoupper((string) $co80['name'])) ?></h1><div class="sm b"><?= $e($desk80 !== null ? $desk80['town'] . ' · ' . ($desk80['phone'] !== '' ? $desk80['phone'] : (string) $co80['phone']) : implode(' · ', array_filter([(string) ($co80['regLine'] ?? ''), (string) $co80['phone']], 'strlen'))) ?></div>
<?php else: ?>
<h1><?= $e(strtoupper((string) $F['brand']['name'])) ?></h1><div class="sm b"><?= $e($desk80 !== null ? $desk80['town'] . ' · ' . ($desk80['phone'] !== '' ? $desk80['phone'] : (string) $F['support']['phone']) : $F['support']['phone']) ?></div>
<?php endif; ?></div></div>
<?php if ($desk80 !== null && $desk80['address'] !== ''): ?><div class="c sm b"><?= $e($desk80['address']) ?></div><?php endif; ?>
<?php if ($desk80 !== null && ($co80['entity'] ?? 'IN') === 'NP' && (string) ($co80['regLine'] ?? '') !== ''): ?><div class="c sm"><?= $e((string) $co80['regLine']) ?></div><?php endif; ?>
<?php if (($co80['entity'] ?? 'IN') !== 'NP'): ?><div class="c sm">CIN <?= $e($F['brand']['cin']) ?><?php if ((string) ($F['brand']['gstin'] ?? '') !== ''): ?> · GSTIN <?= $e($F['brand']['gstin']) ?><?php endif; ?></div><?php endif; ?>
<div class="inv"><div class="pnr"><?= $e($pnr) ?></div></div><?php /* class="pnr" exactly: installed POS apps know a ticket by it */ ?>
<?php if ($pax !== []): ?><div class="nm c"><?= $e((string) $pax[0]['full_name']) ?><?= count($pax) > 1 ? ' +' . (count($pax) - 1) : '' ?></div><?php endif; ?>
<div class="top">
<?php if ($seat80 !== ''): ?><div class="seat<?= count($seats) > 1 ? ' many' : '' ?>"><small>सिट · SEAT<?= count($seats) > 1 ? 'S' : '' ?></small><b><?= $e($seat80) ?></b><?php if ($floor80 !== ''): ?><small><?= $e($floor80) ?></small><?php endif; ?></div><?php endif; ?>
<?php if ($leg !== null): ?><div class="when"><small>मिति · DATE <?= $e(formatDate((string) $leg['travel_date'], 'Y')) ?></small><b><?= $e(formatDate((string) $leg['travel_date'], 'j M D')) ?></b><?php if ($time !== ''): ?><small>समय · TIME</small><b><?= $e($time) ?></b><?php endif; ?></div><?php endif; ?>
</div>
<?php if ($leg !== null): ?>
<?php if ($bus80 !== ''): ?><div class="bus c"><?= $e($bus80) ?></div><?php endif; ?>
<div class="rt c"><?= $e($leg['from_city'] . ' → ' . $leg['to_city']) ?></div>
<table>
  <tr><td>चढ्ने · Pickup</td><td><?= $e((string) $disp['name']) ?> <?= $e($time) ?></td></tr>
  <?php if (trim((string) ($leg['drop_stop'] ?? '')) !== ''): ?><tr><td>ओर्लने · Drop</td><td><?= $e(explode(' @ ', (string) $leg['drop_stop'])[0]) ?></td></tr><?php endif; ?>
  <tr class="two"><td><?= $report !== '' ? 'आइपुग्ने · Report <b>' . $e($report) . '</b>' : '' ?></td><td><?= !isPlaceholderPhone((string) $b['contact_phone']) ? '☎ ' . $e((string) $b['contact_phone']) : '' ?></td></tr>
</table>
<?php endif; ?>
<?php if (count($pax) > 1): ?><div class="sm b"><?= $e(implode(' · ', array_map(static fn(array $p): string => $p['full_name'] . (!empty($p['gender']) ? ' (' . substr((string) $p['gender'], 0, 1) . ')' : '') . ' ' . Seats::displayLabel((string) $p['seat_no'], $coach, $mode), $pax))) ?></div><?php endif; ?>
<div class="qrs"><?php if ($map80 !== ''): ?><div><img class="qr" src="<?= $e($map80) ?>" alt="Pickup map QR">चढ्ने ठाउँ<br><?= $e($mapAt80 !== '' ? $mapAt80 : 'PICKUP') ?></div><?php endif; ?><?php if ($cnt80 !== ''): ?><div><img class="qr" src="<?= $e($cnt80) ?>" alt="Counter map QR">काउन्टर<br><?= $e($cntAt80) ?></div><?php endif; ?><?php if ($web80 !== ''): ?><div><img class="qr" src="<?= $e($web80) ?>" alt="Online ticket QR">बस कहाँ छ<br>LIVE · Online</div><?php endif; ?><div><img class="qr" src="<?= $e($qr) ?>" alt="Verify QR">जाँच<br>VERIFY</div></div>
<table>
<?php if ((float) ($b['coupon_discount'] ?? 0) > 0): /* 15 Nov 2026: the discount and its share of the fare */ ?>
<tr><td>भाडा · Fare</td><td><?= $e($amt80((float) $b['base_total'])) ?></td></tr>
<tr><td>छुट · Discount</td><td class="n">− <?= $e($amt80((float) $b['coupon_discount']) . Ticket::discountPctTxt($b)) ?></td></tr>
<?php endif; ?>
<tr class="tot"><td>जम्मा · Total</td><td class="n"><?= $e($amt80((float) $b['total_amount'])) ?></td></tr>
<?php if (Ticket::isNprSale($b)): ?><tr><td class="sm">भारु · INR</td><td class="sm"><?= $e(inr((float) $b['total_amount'])) ?></td></tr><?php endif; ?>
<?php foreach ($in80rows as $w80 => $a80): ?><tr><td><?= $adv80 !== null && !$paid ? 'अग्रिम Advance paid · ' . $e($wayS80[$w80] ?? strtoupper((string) $w80)) : $e($way80[$w80] ?? strtoupper((string) $w80)) ?></td><td class="n"><?= $e($amt80((float) $a80)) ?></td></tr><?php endforeach; ?>
<?php if ($adv80 !== null && !$paid): ?><tr class="tot"><td>बाँकी · Balance</td><td class="n"><?= $e($amt80($adv80['due'])) ?></td></tr><?php endif; ?>
</table>
<?php if ($st80 !== null && Ticket::cashNoPayQrOn()): ?>
<div class="box"><?= $paid ? '✔ VERIFIED TICKET<br>' : '' ?><?= $e($st80['stamp']['text']) ?></div>
<?php else: ?>
<div class="box"><?= $paid ? '✔ VERIFIED TICKET · PAID' : ((int) $b['is_cod'] === 1 ? 'CASH — PAY AT BOARDING' : 'PAYMENT PENDING') ?></div>
<?php endif; ?>
<?php if ($code80 !== ''): ?><div class="seal"><?php if ($sign80 !== ''): ?><img src="<?= $e($sign80) ?>" alt=""><?php endif; ?><div><b><?= $e($code80) ?></b><br>Digitally verified<?= $sign80 !== '' ? ' · ' . $e(CoSign::title()) : '' ?></div></div><?php endif; ?>
<?php if ($copy80 > 1): ?><div class="box">दोस्रो प्रति · COPY <?= $copy80 ?> — एउटै टिकट, एक पटक मात्र चल्छ</div><?php endif; ?>
<?php /* the small print runs on as one paragraph: every line saved is 4 mm of paper */
$sp80 = []; $tn80 = Ticket::ticketNote($b);
if ($adv80 !== null && !$paid) { $sp80[] = '<b>' . $e(AdvancePay::NO_REFUND) . '</b>'; $tn80 = str_contains($tn80, 'Non-refundable') ? '' : $tn80; }
if ($tn80 !== '') { $sp80[] = 'टिप्पणी Note: <b>' . $e($tn80) . '</b>'; }
if ($st80 !== null && Ticket::cleanV2On() && $st80['bookedBy'] !== '') { $sp80[] = 'काट्ने · Booked by: <b>' . $e($st80['bookedBy']) . '</b>'; }
/* acct1 (owner 1 Dec 2026): who took the money / whom alone to pay */
if ($st80 !== null && is_array($st80['payTo'] ?? null)) { $sp80[] = $e($st80['payTo']['label']) . ' <b>' . $e($st80['payTo']['value']) . '</b>'; }
$sp80[] = $e(rtrim(explode('. Refunds', Fare::refundPolicyLine('en'))[0], '.'));
$sp80[] = 'Photo ID साथमा';
$sp80[] = ($iss80 !== '' ? 'Issued ' . $e($iss80) . ' · ' : '') . ($iss80 === date('j M Y H:i') ? '' : 'Printed ' . $e(date('j M H:i')) . ' · ') . $e((string) ($admin['username'] ?? '')); ?>
<div class="sm"><?= implode(' · ', $sp80) ?>
<?php
/* acct1 (owner 1 Dec 2026: "passenger lai ticket ma niyam"): the first 4 passenger rules (admin/company-rules.php) */
$rules80 = [];
try {
    if (Settings::getBool('ticket_rules_on', true) && Settings::getBool('slip_rules_on', false)) {
        require_once INCLUDE_PATH . '/companyrules.php';
        $rules80 = array_slice(CompanyRules::get('passenger'), 0, 4);
    }
} catch (Throwable $e80) {
    $rules80 = [];
}
if ($rules80 !== []): ?><br><b>नियम · Rules</b><?php foreach ($rules80 as $ri => $r80): ?><br><?= $e(CompanyRules::digits((string) ($ri + 1)) . '. ' . $r80) ?><?php endforeach; ?><?php endif; ?></div>
</body></html>
<?php
    }
}
