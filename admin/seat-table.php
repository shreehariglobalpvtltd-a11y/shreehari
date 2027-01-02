<?php
/**
 * admin/seat-table.php - one bus, one row per seat; the chalani is the same table in route order (sw1, 2 Jan 2027).
 *   ?date=&sid=            the table        &format=xlsx   Excel
 *   &print=a4 | 80         the chalani on paper: pickup by pickup, then counter by counter, with each counter's own place QR
 * Figures: includes/seattable.php (the chalani's own). A counter or an agent reads its own sales only.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('bookings.view');
require_once INCLUDE_PATH . '/seattable.php';
require_once INCLUDE_PATH . '/seatversion.php';
$e    = static fn($v): string => Security::e((string) $v);
$date = Security::clean($_GET['date'] ?? '', 10);
$asked = Security::isValidDate($date);
$date = $asked ? $date : todayISO();
if (!$asked && SeatTable::buses($date) === []) {      // no bus today: the next one
    $date = (string) (Database::scalar("SELECT MIN(travel_date) FROM schedules WHERE travel_date > :d AND status <> 'cancelled'", ['d' => $date]) ?: $date);
}
$sid  = (int) (is_scalar($_GET['sid'] ?? 0) ? ($_GET['sid'] ?? 0) : 0);
$buses = SeatTable::buses($date);
$bus  = null;
foreach ($buses as $x) { if ($sid > 0 ? (int) $x['id'] === $sid : $bus === null) { $bus = $x; } }
$sid  = (int) ($bus['id'] ?? 0);
$print = in_array($_GET['print'] ?? '', ['a4', '80'], true) ? (string) $_GET['print'] : '';
$T    = $bus !== null ? SeatTable::of($sid, $print !== '' ? 'stop' : 'seat') : null;
$line = $bus !== null ? $bus['from_city'] . ' → ' . $bus['to_city'] : '';
$rs   = static fn(float $v): string => $v == 0.0 ? '–' : inr($v);

if ($T !== null && ($_GET['format'] ?? '') === 'xlsx') {
    require_once __DIR__ . '/_export.php';
    Logger::audit('seat_table.export', 'schedule', (string) $sid, null, ['seats' => count($T['rows'])]);
    $data = [];
    foreach ($T['rows'] as $r) {
        $data[] = [$r['seat'], !empty($r['boarded']) ? 'चढ्यो' : SeatTable::STATE[$r['state']], $r['pnr'] ?? '', $r['name'] ?? '', $r['phone'] ?? '', $r['from'] ?? '', $r['to'] ?? '', $r['fare'] ?? '', $r['cash'] ?? '', $r['online'] ?? '', $r['agent'] ?? '', $r['balance'] ?? '', $r['npr']['fare'] ?? '', $r['pay'] ?? '', $r['who'] ?? '', $r['account'] ?? '', $r['desk'] ?? '', $T['tries'][$r['seat']] ?? ''];
    }
    $s = $T['sum'];
    $data[] = ['जम्मा', $s['sold'] . ' / ' . $s['seats'], '', '', '', '', '', $s['fare'], $s['cash'], $s['online'], $s['agent'], $s['balance'], $T['npr']['fare'] ?: '', '', '', '', '', ''];
    shg_export_xlsx('SHG-seats-' . $date . '-' . $sid . '.xlsx', 'Seats', ['सिट', 'अवस्था', 'PNR', 'यात्रु', 'मोबाइल', 'चढ्ने', 'ओर्लने', 'भाडा INR', 'नगद', 'अनलाइन', 'त्यसमध्ये एजेन्टसँग', 'बाँकी', 'NPR मा लिएको', 'भुक्तानी', 'कसले काट्यो', 'कसको खाता', 'काउन्टर', 'कति पटक समाते'], $data, [7, 8, 9, 10, 11, 12, 17]);
}

if ($T !== null && $print !== '') {
    Logger::audit('seat_table.print', 'schedule', (string) $sid, null, ['paper' => $print]);
    $w80 = $print === '80';
    header('Cache-Control: no-store');
    ?><!doctype html><html lang="ne"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>चलानी <?= $e($date . ' ' . $line) ?></title>
<style>@page{size:<?= $w80 ? '80mm auto' : 'A4' ?>;margin:<?= $w80 ? '0' : '10mm' ?>}*{box-sizing:border-box}body{margin:0 auto;font:<?= $w80 ? '600 13px' : '12px' ?>/1.3 Poppins,"Noto Sans Devanagari","Nirmala UI",system-ui,sans-serif;color:#000;background:#fff;<?= $w80 ? 'width:72mm' : 'max-width:190mm;padding:12px 0' ?>}h1{font-size:<?= $w80 ? 16 : 19 ?>px;margin:0}header{border-bottom:2px solid #000;padding:0 0 6px;margin:0 0 6px}table{width:100%;border-collapse:collapse}th,td{border:1px solid #777;padding:4px 5px;text-align:left;vertical-align:top;overflow-wrap:anywhere}th{background:#eee;print-color-adjust:exact}.n{text-align:right;white-space:nowrap}.w{white-space:nowrap}tr{break-inside:avoid}.g td{background:#e4e9f2;font-weight:800;print-color-adjust:exact}.p{border-bottom:1px dashed #000;padding:5px 0;break-inside:avoid}.p b{font-size:15px}.p span{float:right}.k{display:<?= $w80 ? 'block' : 'grid' ?>;grid-template-columns:repeat(3,1fr);gap:8px;margin-top:10px}.c{border:1px solid #000;padding:7px;break-inside:avoid;<?= $w80 ? 'margin:0 0 6px' : '' ?>}.c img{width:24mm;height:24mm;float:right;image-rendering:pixelated}.c::after{content:"";display:block;clear:both}.no{font-weight:800}button{position:fixed;right:12px;bottom:12px;min-height:48px;padding:0 20px;font:700 16px system-ui}<?= $w80 ? '' : '@media screen{body{overflow-x:auto}table{min-width:700px}}' ?>@media print{button{display:none}}</style></head><body>
<header><h1>चलानी · <?= $e($line) ?></h1><?= $e(date('d M Y, D', strtotime($date))) ?> · <?= $e(date('h:i A', strtotime((string) $bus['dep']))) ?> · <?= $e(trim($bus['bus_name'] . ' ' . $bus['bus_number'])) ?><br>छापेको <?= $e(date('d M, h:i:s A')) ?> · संस्करण <?= $e(strtoupper(substr(SeatVersion::of($sid), 0, 6))) ?></header>
<?php
    /* pickup in route order, inside it counter by counter */
    $groups = [];
    foreach ($T['rows'] as $r) { $groups[$r['from']][$r['desk'] !== '' ? $r['desk'] : $r['account']][] = $r; }
    $i = 0;
    if (!$w80) { echo '<table><thead><tr><th>#</th><th>सिट</th><th>यात्रु</th><th>मोबाइल</th><th>ओर्लने</th><th class="n">तिरेको</th><th class="n">बाँकी</th><th>कसले काट्यो / खाता</th></tr></thead><tbody>'; }
    foreach ($groups as $stop => $by) { foreach ($by as $desk => $list) {
        $head = '📍 ' . $stop . ' · ' . $desk . ' · ' . count($list) . ' जना';
        echo $w80 ? '<div class="p no">' . $e($head) . '</div>' : '<tr class="g"><td colspan="8">' . $e($head) . '</td></tr>';
        foreach ($list as $r) {
            $paid = $r['fare'] - $r['balance']; $i++;
            $bal  = ($r['balance'] > 0 ? inr($r['balance']) . (isset($r['npr']['balance']) ? ' (NPR ' . number_format($r['npr']['balance']) . ')' : '') : '✓') . ($r['state'] === 'wait' ? ' पर्खँदै' : '');
            echo $w80 ? '<div class="p"><b>' . $i . '. ' . $e($r['seat']) . '</b> ' . $e($r['name']) . '<span>' . $e($bal) . '</span><br>' . $e($r['phone']) . ($r['to'] !== '' ? ' → ' . $e($r['to']) : '') . '<br>काट्ने: ' . $e($r['who']) . ' · खाता: ' . $e($r['account']) . '</div>'
                : '<tr><td class="w">' . $i . '</td><td class="w"><b>' . $e($r['seat']) . '</b></td><td>' . $e($r['name']) . '<br><small>' . $e($r['pnr']) . '</small></td><td class="w">' . $e($r['phone']) . '</td><td>' . $e($r['to']) . '</td><td class="n">' . $e($rs($paid)) . '</td><td class="n"><b>' . $e($bal) . '</b></td><td>' . $e($r['who']) . '<br><small>' . $e($r['account']) . '</small></td></tr>';
        }
    } }
    $s = $T['sum'];
    $tot = 'जम्मा ' . $i . ' जना · भाडा ' . inr($s['fare']) . ' · तिरेको ' . inr($s['fare'] - $s['balance']) . ' · बाँकी ' . inr($s['balance']);
    echo $w80 ? '<div class="p no">' . $e($tot) . '</div>' : '<tr class="g"><td colspan="8">' . $e($tot) . '</td></tr></tbody></table>'; ?>
<div class="k"><?php foreach ($T['desks'] as $d): ?><div class="c"><?php if ($d['map'] !== ''): ?><img src="<?= $e(QrCode::dataUri($d['map'], 6, 2)) ?>" alt="<?= $e($d['name']) ?> को नक्सा"><?php endif; ?><b><?= $e($d['name']) ?></b><br><?= $e($d['person'] !== '' ? $d['person'] : 'नाम छैन') ?><br><?= $e($d['phone'] !== '' ? $d['phone'] : 'नम्बर छैन') ?><?php if ($d['map'] === ''): ?><br><span class="no">लोकेसन छैन · location missing</span><?php endif; ?></div><?php endforeach; ?></div>
<button type="button" onclick="print()">छाप्ने / PDF</button></body></html><?php
    exit;
}

admin_header('सिट तालिका · Seat table', 'seat-table');
$link = static fn(array $q): string => '/admin/seat-table.php?' . http_build_query($q + ['date' => $date, 'sid' => $sid]);
?>
<style>.st .bar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 12px}.st .bar input,.st .bar select{min-height:44px;font-size:16px;padding:0 10px;border:1.5px solid var(--line,#ccd5e3);border-radius:10px;background:var(--card,#fff);color:inherit;max-width:100%}.st .seatscroll{overflow-x:auto;border:1px solid var(--line,#dfe5ef);border-radius:12px;background:var(--card,#fff)}.st table{width:100%;border-collapse:collapse;min-width:980px}.st th,.st td{padding:8px 10px;text-align:left;border-bottom:1px solid var(--line,#e6ebf3);vertical-align:top;font-size:14px}.st th{position:sticky;top:0;background:var(--card,#fff);font-size:13px}.st th:first-child,.st td:first-child{position:sticky;left:0;background:var(--card,#fff);font-weight:800}.st .n{text-align:right;white-space:nowrap}.st tfoot td{font-weight:800;border-top:2px solid currentColor}.st small{display:block;font-size:12.5px}.st [class^=s-]{font-weight:700;color:#0B7A3B}.st .s-wait,.st .s-hold{color:#8A5300}.st .s-shut{color:#5b6472}.st .s-free{color:#1c3b72}:root[data-theme=dark] .st [class^=s-]{color:#6fdc9c}:root[data-theme=dark] .st .s-wait,:root[data-theme=dark] .st .s-hold{color:#ffc46b}:root[data-theme=dark] .st .s-shut{color:#b4bdcc}:root[data-theme=dark] .st .s-free{color:#a9c4ff}.st .warn{border:1.5px solid #B3261E;border-radius:12px;padding:10px 14px;margin:0 0 12px}</style>
<div class="st">
<form class="bar" method="get"><input type="date" name="date" value="<?= $e($date) ?>" aria-label="मिति" onchange="this.form.sid&&(this.form.sid.value='');this.form.submit()"><select name="sid" aria-label="बस" onchange="this.form.submit()"><?php foreach ($buses as $x): ?><option value="<?= (int) $x['id'] ?>"<?= (int) $x['id'] === $sid ? ' selected' : '' ?>><?= $e($x['from_city'] . ' → ' . $x['to_city'] . ' · ' . date('h:i A', strtotime((string) $x['dep'])) . ' · ' . $x['bus_number']) ?></option><?php endforeach; ?></select><button class="btn">हेर्ने</button>
<?php if ($T !== null): ?><a class="btn ghost" target="_blank" href="<?= $e($link(['print' => 'a4'])) ?>">🖨 चलानी A4 / PDF</a><a class="btn ghost" target="_blank" href="<?= $e($link(['print' => '80'])) ?>">🧾 चलानी 80 mm</a><a class="btn ghost" href="<?= $e($link(['format' => 'xlsx'])) ?>">⬇ Excel</a><?php endif; ?></form>
<?php if ($T === null): ?><p>यो मितिमा बस छैन।</p><?php else: $s = $T['sum']; ?>
<?php if ($T['clash'] !== []): ?><p class="warn" role="alert"><b>एउटै सिटमा दुई टिकट: <?= $e(implode(', ', $T['clash'])) ?></b> — कुनै टिकट आफैँ रद्द हुँदैन। हेरेर एउटाको सिट सार्नुहोस्।</p><?php endif; ?>
<?php if ($T['lack'] !== []): ?><p class="warn">काउन्टरको विवरण बाँकी: <?= $e(implode(' · ', $T['lack'])) ?> — <a href="/admin/counters.php">यहाँ भर्नुहोस्</a></p><?php endif; ?>
<p><b><?= (int) $s['sold'] ?></b> बिक्यो · <b><?= (int) $s['free'] ?></b> खाली · <?= (int) $s['hold'] ?> समातेको · <?= (int) $s['shut'] ?> रोकेको · जम्मा <?= (int) $s['seats'] ?> सिट</p>
<div class="seatscroll"><table><thead><tr><th>सिट</th><th>अवस्था</th><th>यात्रु</th><th>चढ्ने → ओर्लने</th><th class="n">भाडा</th><th class="n">नगद</th><th class="n">अनलाइन</th><th class="n">त्यसमध्ये एजेन्टसँग</th><th class="n">बाँकी</th><th>कसले काट्यो</th><th>कसको खाता</th><th class="n">प्रयास</th></tr></thead><tbody>
<?php foreach ($T['rows'] as $r): $has = isset($r['pnr']); ?><tr><td><?= $e($r['seat']) ?><?= $r['n'] > 1 ? '<small>क्याबिन, ' . (int) $r['n'] . ' सिट</small>' : '' ?></td><td class="s-<?= $r['state'] ?>"><?= !empty($r['boarded']) ? 'चढ्यो' : SeatTable::STATE[$r['state']] ?></td>
<?php if (!$has): ?><td colspan="9"></td><?php else: ?><td><?= $e($r['name']) ?><small><?= $e($r['phone']) ?> · <a href="/admin/booking-view.php?pnr=<?= $e(rawurlencode($r['pnr'])) ?>"><?= $e($r['pnr']) ?></a></small></td><td><?= $e($r['from'] . ($r['to'] !== '' ? ' → ' . $r['to'] : '')) ?></td>
<?php foreach (['fare', 'cash', 'online', 'agent', 'balance'] as $k): ?><td class="n"><?= $e($rs($r[$k])) ?><?= !empty($r['npr'][$k]) ? '<small>NPR ' . number_format($r['npr'][$k]) . '</small>' : '' ?></td><?php endforeach; ?><td><?= $e($r['who']) ?></td><td><?= $e($r['account']) ?><small><?= $e($r['desk']) ?></small></td><?php endif; ?><td class="n"><?= (int) ($T['tries'][$r['seat']] ?? 0) ?: '' ?></td></tr>
<?php endforeach; ?></tbody><tfoot><tr><td>जम्मा</td><td colspan="3">चलानीसँग मिल्ने, INR मा</td><?php foreach (['fare', 'cash', 'online', 'agent', 'balance'] as $k): ?><td class="n"><?= $e(inr($s[$k])) ?></td><?php endforeach; ?><td colspan="3"></td></tr>
<?php if ($T['npr']['fare'] > 0): ?><tr><td></td><td colspan="3">यसमध्ये INR मा लिएको</td><?php foreach ($T['inr'] as $v): ?><td class="n"><?= $e(inr($v)) ?></td><?php endforeach; ?><td colspan="3"></td></tr><tr><td></td><td colspan="3">NPR मा लिएको</td><?php foreach ($T['npr'] as $v): ?><td class="n">NPR <?= number_format($v) ?></td><?php endforeach; ?><td colspan="3"></td></tr><?php endif; ?></tfoot></table></div>
<?php if ($T['gone'] !== []): ?><details style="margin-top:12px"><summary>रद्द भएका: <?= count($T['gone']) ?></summary><ul><?php foreach ($T['gone'] as $g): ?><li><?= $e($g['seat'] . ' · ' . $g['name'] . ' · ' . $g['pnr'] . ' · ' . ($g['at'] !== '' ? date('d M, h:i A', strtotime($g['at'])) : '')) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
<?php endif; ?></div>
<?php admin_footer();
