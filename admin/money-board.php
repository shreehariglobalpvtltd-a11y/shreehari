<?php
/**
 * admin/money-board.php - एक पानामा सबै हिसाब · all the money on one page (bk1, 1 Jan 2027). Reads only; the figures come
 * from MoneyBook::profit() (CounterBook for tickets, the pages that own each cost for the rest).
 *   ?p=today|yesterday|week|month|last|year or ?from&to   ?by=day|week|month   ?export=xlsx|pdf|csv
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('reports.view');
require_once INCLUDE_PATH . '/booksui.php';
BooksUi::gate('💰 सबै हिसाब · Money board', 'money-board');

$e = BooksUi::e(...);
[$from, $to, $p] = BooksUi::period();
$by  = (string) ($_GET['by'] ?? '');
$sum = MoneyBook::profit($from, $to);
$acc = MoneyBook::accountLines($from, $to);
$due = MoneyBook::dues();
$drw = MoneyBook::drawers($from, $to);
$pcs = [];
foreach ($from === $to ? [] : MoneyBook::pieces($from, $to, $by) as [$a, $b]) { $pcs[] = MoneyBook::profit($a, $b); }
$m   = MoneyBook::fmt(...);
$inL = ['cash' => ['टिकट, नगद', 'Tickets, cash'], 'online' => ['टिकट, UPI / बैंक', 'Tickets, UPI and bank'], 'paper' => ['कागज टिकट', 'Paper tickets'], 'refund' => ['फिर्ता दिएको', 'Refunds paid'],
        'parcel' => ['पार्सल', 'Parcels'], 'orders' => ['टुर / ट्रक अर्डर', 'Tour and truck orders'], 'other' => ['अन्य आम्दानी', 'Other income']];
$cash = array_values(array_filter($acc, static fn(array $a): bool => $a['kind'] === 'cash'));
$bank = array_values(array_filter($acc, static fn(array $a): bool => $a['kind'] === 'bank'));
$inr  = static fn(array $rows, string $k): float => array_sum(array_map(static fn(array $a): float => MoneyBook::inrOf((float) ($a[$k] ?? 0), $a['currency']), $rows));
$diff = $inr(array_filter($acc, static fn(array $a): bool => $a['diff'] !== null), 'diff');
$cnt  = count(array_filter($acc, static fn(array $a): bool => $a['diff'] !== null));
$openL = $bank !== [] ? count(MoneyBook::openLines($from, $to)) : 0;

/* ---- downloads ---- */
if (in_array($x = (string) ($_GET['export'] ?? ''), ['xlsx', 'pdf', 'csv'], true)) {
    if (!Auth::can('reports.export') && !Auth::isSuperadmin()) { http_response_code(403); exit('Not for your role.'); }
    $rows = [];
    foreach ($inL as $k => $l) { $rows[] = ['Income', $l[1], round($k === 'refund' ? -$sum['in'][$k] : $sum['in'][$k], 2)]; }
    $rows[] = ['Income', 'TOTAL INCOME', $sum['income']];
    foreach (MoneyBook::GROUPS as $k => $l) { $rows[] = ['Expense', $l[1], $sum['out'][$k]]; }
    $rows[] = ['Expense', 'TOTAL EXPENSE', $sum['expense']];
    $rows[] = ['Result', 'NET PROFIT / LOSS', $sum['net']];
    foreach ($acc as $a) {
        $nm = trim((string) preg_replace('/[^\x20-\x7E]+/', ' ', (string) $a['name']), ' -.') ?: 'Account ' . $a['id'];
        foreach (['open' => 'opening', 'in' => 'in', 'out' => 'out', 'close' => 'closing', 'diff' => 'counted minus system'] as $k => $t) { if ($a[$k] !== null) { $rows[] = [$a['kind'] === 'cash' ? 'Cash' : 'Bank', $nm . ' (' . $a['currency'] . ') ' . $t, round((float) $a[$k], 2)]; } }
    }
    foreach (['cod' => 'Tickets still to collect', 'held' => 'Cash with counters and agents', 'verify' => 'Payments waiting for a check', 'refund' => 'Refunds to pay', 'payout' => 'Agent payouts asked', 'supplier' => 'Supplier bills to pay'] as $k => $t) { $rows[] = ['Due today', $t, round((float) $due[$k], 2)]; }
    foreach ($pcs as $q) { $rows[] = ['By date', $q['from'] . ($q['to'] !== $q['from'] ? ' to ' . $q['to'] : '') . ' net (in ' . $q['income'] . ', out ' . $q['expense'] . ')', $q['net']]; }
    $stem = 'money-' . $from . '-' . $to;
    if ($x === 'xlsx') { require_once __DIR__ . '/_export.php'; shg_export_xlsx($stem . '.xlsx', 'Money', ['Section', 'Item', 'Amount'], $rows, [2]); }
    require_once INCLUDE_PATH . '/opsexport.php';
    if ($x === 'csv') { OpsExport::csv($stem, ['Section', 'Item', 'Amount'], $rows); }
    OpsExport::pdf($stem, 'Money report', $from . ' to ' . $to . ' (INR; accounts in their own currency)', [['Section', 100], ['Item', 330], ['Amount', 100, 'R']], array_map(static fn(array $r): array => [$r[0], $r[1], number_format((float) $r[2], 2)], $rows));
}

admin_header('💰 सबै हिसाब · Money board', 'money-board');
echo BooksUi::css();
$q = $p !== '' ? ['p' => $p] : ['from' => $from, 'to' => $to];
?>
<style>
.mb-net{display:flex;flex-wrap:wrap;align-items:baseline;gap:6px 34px;padding:20px 22px;border-radius:18px;background:#0b1f4d;color:#fff;margin:0 0 14px}
.mb-net div{min-width:0}.mb-net span{display:block;font-size:14px;color:#cfdbf3}.mb-net b{font-size:27px;line-height:1.25;overflow-wrap:anywhere}.mb-net .big b{font-size:42px}.mb-net .neg b{color:#ffb4ab}
.mb-2{display:grid;grid-template-columns:1fr 1fr;gap:14px;align-items:start}@media(max-width:820px){.mb-2{grid-template-columns:1fr}.mb-net .big{flex-basis:100%}.mb-net .big b{font-size:36px}}
</style>
<div class="bk">
<?= BooksUi::periodBar('money-board.php', $from, $to, $p) ?>
<div class="mb-net">
  <div class="big<?= $sum['net'] < 0 ? ' neg' : '' ?>"><span><?= $e(BooksUi::label($from, $to)) ?> को <?= $sum['net'] < 0 ? 'नोक्सान · Loss' : 'नाफा · Profit' ?></span><b><?= $e($m($sum['net'])) ?></b></div>
  <div><span>आम्दानी · Income</span><b><?= $e($m($sum['income'])) ?></b></div>
  <div><span>खर्च · Expense</span><b><?= $e($m($sum['expense'])) ?></b></div>
</div>
<?php if ($sum['expense'] == 0.0 && $sum['income'] > 0): ?><p class="mut">यो अवधिको खर्च लेखिएको छैन, त्यसैले नाफा पूरा सही होइन · No cost is written for this period, so the profit is not complete.</p><?php endif; ?>

<div class="mb-2">
  <section><h2>आम्दानी · Income</h2><div class="bk-t"><table><tbody>
    <?php foreach ($inL as $k => $l): $v = $k === 'refund' ? -$sum['in'][$k] : $sum['in'][$k]; if ($v == 0.0 && !in_array($k, ['cash', 'online'], true)) { continue; } ?>
    <tr><td><?= $e($l[0]) ?><small><?= $e($l[1]) ?></small></td><td class="n<?= $v < 0 ? ' dn' : '' ?>"><?= $e($m((float) $v)) ?></td></tr><?php endforeach; ?>
  </tbody><tfoot><tr><th>जम्मा · Total</th><td class="n"><?= $e($m($sum['income'])) ?></td></tr></tfoot></table></div></section>
  <section><h2>खर्च · Expense</h2><div class="bk-t"><table><tbody>
    <?php foreach (MoneyBook::GROUPS as $k => $l): ?><tr><td><?= $e($l[0]) ?><small><?= $e($l[1]) ?></small></td><td class="n"><?= $e($m($sum['out'][$k])) ?></td></tr><?php endforeach; ?>
  </tbody><tfoot><tr><th>जम्मा · Total</th><td class="n"><?= $e($m($sum['expense'])) ?></td></tr></tfoot></table></div></section>
</div>

<h2>नगद र बैंक · Cash and bank</h2>
<div class="bk-t"><table><thead><tr><th>खाता · Account</th><th class="n">सुरु · Opening</th><th class="n">आएको · In</th><th class="n">गएको · Out</th><th class="n">हुनुपर्ने · System</th><th class="n">गनेको · Actual</th><th class="n">फरक · Difference</th></tr></thead><tbody>
<?php foreach ($acc as $a): $c = $a['currency']; ?><tr><td><?= $e($a['name']) ?><?= $a['charges'] > 0 ? '<small>बैंक शुल्क ' . $e($m($a['charges'], $c)) . '</small>' : '' ?></td>
  <td class="n"><?= $e($m($a['open'], $c)) ?></td><td class="n"><?= $e($m($a['in'], $c)) ?></td><td class="n"><?= $e($m($a['out'], $c)) ?></td><td class="n"><b><?= $e($m($a['close'], $c)) ?></b></td>
  <td class="n"><?= $a['count'] !== null ? $e($m((float) $a['count']['counted'], $c)) . '<small>' . $e(formatDate((string) $a['count']['on_date'])) . '</small>' : '<span class="mut">गनेको छैन</span>' ?></td>
  <td class="n <?= $a['diff'] === null || $a['diff'] == 0.0 ? '' : ($a['diff'] < 0 ? 'dn' : 'up') ?>"><?= $a['diff'] === null ? '–' : ($a['diff'] == 0.0 ? 'मिल्यो ✓' : $e($m($a['diff'], $c))) ?></td></tr><?php endforeach; ?>
</tbody><tfoot><tr><th>जम्मा रुपैयाँ (₹)</th><td class="n"><?= $e($m($inr($acc, 'open'))) ?></td><td class="n"><?= $e($m($inr($acc, 'in'))) ?></td><td class="n"><?= $e($m($inr($acc, 'out'))) ?></td><td class="n"><?= $e($m($inr($acc, 'close'))) ?></td><td></td><td class="n <?= $diff < 0 ? 'dn' : '' ?>"><?= $cnt > 0 ? $e($m($diff)) : '–' ?></td></tr></tfoot></table></div>
<p class="mut">काउन्टरको दराज: <?= (int) $drw['days'] ?> दिनको हिसाब बन्द, घटी <?= $e($m($drw['short'])) ?>, बढी <?= $e($m($drw['over'])) ?>, दराजबाट खर्च <?= $e($m($drw['spent'])) ?>।
<?php if ($openL > 0): ?> <a href="money-book.php?<?= $e(http_build_query($q)) ?>#match"><?= $openL ?> बैंक लाइन POS सँग मिलाउन बाँकी</a>।<?php endif; ?></p>
<p class="no-print"><a class="b go" href="money-book.php">बैंक र नगद लेख्ने</a> <a class="b" href="store.php">स्टोर</a> <a class="b" href="attendance.php">हाजिरी</a></p>

<h2>लिनु र दिनु बाँकी · Still to receive and pay (आज)</h2>
<div class="mb-2"><div class="bk-t"><table><tbody>
  <tr><td><a href="cash-book.php">टिकटको बाँकी पैसा</a><small>Tickets still to collect</small></td><td class="n"><?= $e($m($due['cod'])) ?></td></tr>
  <tr><td><a href="reconcile.php">काउन्टर र एजेन्टको हातमा</a><small>Cash with counters and agents</small></td><td class="n"><?= $e($m($due['held'])) ?></td></tr>
  <tr><td><a href="payments.php">जाँच्न बाँकी भुक्तानी</a><small>Payments waiting for a check</small></td><td class="n"><?= $e($m($due['verify'])) ?></td></tr></tbody></table></div>
<div class="bk-t"><table><tbody>
  <tr><td><a href="store.php#suppliers">सप्लायरलाई दिनु</a><small>Supplier bills</small></td><td class="n"><?= $e($m($due['supplier'])) ?></td></tr>
  <tr><td><a href="refunds.php">यात्रुलाई फिर्ता दिनु</a><small>Refunds to pay</small></td><td class="n"><?= $e($m($due['refund'])) ?></td></tr>
  <tr><td><a href="settlements.php">एजेन्टले मागेको कमिसन</a><small>Agent payouts asked</small></td><td class="n"><?= $e($m($due['payout'])) ?></td></tr></tbody></table></div></div>

<?php if ($pcs !== []): ?>
<h2>मितिअनुसार · By date</h2>
<div class="bk-tools no-print"><?php foreach (['day' => 'दिन', 'week' => 'हप्ता', 'month' => 'महिना'] as $k => $l): ?><a href="?<?= $e(http_build_query($q + ['by' => $k])) ?>"<?= $by === $k ? ' aria-current="page"' : '' ?>><?= $l ?></a><?php endforeach; ?></div>
<div class="bk-t"><table><thead><tr><th>मिति</th><th class="n">टिकट</th><th class="n">अन्य</th><th class="n">खर्च</th><th class="n">नाफा / नोक्सान</th></tr></thead><tbody>
<?php foreach (array_reverse($pcs) as $r): ?><tr><td><?= $e(BooksUi::label($r['from'], $r['to'])) ?></td><td class="n"><?= $e($m($r['ticket'])) ?></td><td class="n"><?= $e($m($r['other'])) ?></td><td class="n"><?= $e($m($r['expense'])) ?></td><td class="n <?= $r['net'] < 0 ? 'dn' : 'up' ?>"><b><?= $e($m($r['net'])) ?></b></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
<div class="bk-tools no-print"><a href="?<?= $e(http_build_query($q + ['by' => $by, 'export' => 'xlsx'])) ?>">Excel</a><a href="?<?= $e(http_build_query($q + ['by' => $by, 'export' => 'pdf'])) ?>">PDF</a><button type="button" onclick="print()">A4 प्रिन्ट</button></div>
<p class="mut">टिकटको पैसा जुन दिन आयो त्यही दिन गनिन्छ। आफ्नै खातामा सारेको पैसा, काउन्टरले बुझाएको नगद, पेस्की र एजेन्टलाई तिरेको कमिसन आम्दानी वा खर्चमा दोहोरिँदैन। नेपाली रुपैयाँ १:<?= $e(rtrim(rtrim(number_format(MoneyBook::peg(), 4, '.', ''), '0'), '.')) ?> मा बदलिएको छ।</p>
</div>
<?php admin_footer();
