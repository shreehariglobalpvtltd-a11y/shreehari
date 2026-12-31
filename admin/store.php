<?php
/** admin/store.php - स्टोर · store stock, purchase bills, suppliers (bk1, 1 Jan 2027). Rules: includes/storebook.php. Read: reports.view; write: payments.verify too. */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('reports.view');
require_once INCLUDE_PATH . '/booksui.php';
require_once INCLUDE_PATH . '/storebook.php';
BooksUi::gate('📦 स्टोर · Store', 'store');

$e  = BooksUi::e(...);
$me = (int) $admin['id'];
$w  = MoneyBook::mayWrite();
[$from, $to, $p] = BooksUi::period('month');
$q  = $p !== '' ? ['p' => $p] : ['from' => $from, 'to' => $to];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $act = (string) ($_POST['act'] ?? '');
    BooksUi::post('store', 'admin/store.php?' . http_build_query($q) . (str_starts_with($act, 'supplier') ? '#suppliers' : ''), static function () use ($act, $me): string {
        switch ($act) {
            case 'item':     StoreBook::saveItem($_POST, $me, (int) ($_POST['id'] ?? 0)); return '✔ सामान राखियो · Item saved.';
            case 'move':     return '✔ लेखियो। बाँकी · Left: ' . StoreBook::qtyText(StoreBook::move($_POST, $me));
            case 'purchase': return '✔ बिल राखियो · Bill saved (#' . StoreBook::purchase($_POST, $me) . ')';
            case 'supplier': StoreBook::addSupplier($_POST, $me); return '✔ सप्लायर थपियो · Supplier added.';
            case 'voidmove': StoreBook::voidMove((int) ($_POST['id'] ?? 0), (string) ($_POST['reason'] ?? ''), $me); return '✔ फिर्ता लिइयो · Taken back.';
            case 'voidbill': StoreBook::voidPurchase((int) ($_POST['id'] ?? 0), (string) ($_POST['reason'] ?? ''), $me); return '✔ बिल फिर्ता लिइयो · Bill taken back.';
        }
        throw new RuntimeException('Unknown action.');
    });
}
$items = StoreBook::items();
$sups  = StoreBook::suppliers();
$bills = StoreBook::purchases($from, $to);
$moves = StoreBook::moves($from, $to, 0, 1000);
if (($_GET['export'] ?? '') === 'xlsx') {
    if (!Auth::can('reports.export') && !Auth::isSuperadmin()) { http_response_code(403); exit('Not for your role.'); }
    require_once __DIR__ . '/_export.php';
    $d = array_map(static fn(array $i): array => ['Stock now', '', $i['name'], $i['unit'], $i['left'], $i['last_rate'] ?? '', $i['low'] ? 'LOW' : '', ''], array_values($items));
    foreach ($moves as $m) { $d[] = [$m['voided_at'] !== null ? 'Taken back' : ucfirst((string) $m['kind']), $m['move_date'], $m['name'], $m['unit'], (float) $m['qty'], $m['rate_inr'] ?? '', trim($m['bus'] . ' ' . $m['given_to'] . ' ' . $m['supplier'] . ' ' . $m['bill_no'] . ' ' . $m['note']), $m['by_name']]; }
    foreach ($sups as $s) { $d[] = ['Supplier', '', $s['name'], 'INR', $s['due'], '', 'bought ' . $s['bought'] . ', paid ' . $s['paid'], '']; }
    shg_export_xlsx('store-' . $from . '-' . $to . '.xlsx', 'Store', ['Type', 'Date', 'Item', 'Unit', 'Quantity or due', 'Rate', 'Details', 'By'], $d, [4, 5]);
}
$buses = Database::fetchAll("SELECT id, COALESCE(NULLIF(bus_name, ''), bus_number) AS n FROM buses WHERE is_active = 1 ORDER BY id");
$accs  = MoneyBook::accounts();
$iopt  = '<option value="">छान्नुहोस्</option>';
foreach ($items as $id => $i) { $iopt .= '<option value="' . $id . '">' . $e($i['name'] . ' (' . StoreBook::qtyText($i['left']) . ' ' . $i['unit'] . ')') . '</option>'; }
$today = todayISO();

admin_header('📦 स्टोर · Store', 'store');
echo BooksUi::css();
?>
<style>.st-l{display:grid;grid-template-columns:2fr 1fr 1fr;gap:10px;margin:0 0 8px}</style>
<div class="bk">
<?= BooksUi::flash(BooksUi::takeFlash('store')) ?>
<h2 style="margin-top:0">अहिले स्टोरमा · In the store now</h2>
<?php if ($items === []): ?><p class="mut">सामान थपिएको छैन। तल "नयाँ सामान" बाट सुरु गर्नुहोस्।</p><?php else: ?>
<div class="bk-t"><table><thead><tr><th>सामान</th><th class="n">बाँकी</th><th class="n">यति भए सूचना</th><th class="n">पछिल्लो दर</th></tr></thead><tbody>
<?php foreach ($items as $i): ?><tr><td><?= $e($i['name']) ?></td><td class="n <?= $i['low'] ? 'dn' : '' ?>"><b><?= $e(StoreBook::qtyText($i['left']) . ' ' . $i['unit']) ?></b><?= $i['low'] ? '<small class="dn">सकिन लाग्यो · Low</small>' : '' ?></td><td class="n"><?= (float) $i['min_qty'] > 0 ? $e(StoreBook::qtyText((float) $i['min_qty'])) : '–' ?></td><td class="n"><?= $i['last_rate'] !== null ? $e(MoneyBook::fmt((float) $i['last_rate'])) : '–' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>

<?php if ($w): ?>
<?php if ($items !== []): ?>
<details open><summary>सामान दिने (बस, स्टाफ, अफिस) वा गनेर मिलाउने</summary>
<form method="post" class="bk-form"><?= BooksUi::head('move') ?>
  <label class="f">सामान · Item<select name="item_id" required><?= $iopt ?></select></label>
  <label>के गर्ने · What<select name="kind"><option value="out">दिएको · Given out</option><option value="count">गनेर मिलाउने · Counted</option></select></label>
  <label>परिमाण · Quantity<input name="qty" inputmode="decimal" required></label><label>मिति · Date<input type="date" name="move_date" value="<?= $today ?>" max="<?= $today ?>" required></label>
  <label>कुन बस · Bus<select name="bus_id"><option value="">होइन</option><?php foreach ($buses as $b): ?><option value="<?= (int) $b['id'] ?>"><?= $e($b['n']) ?></option><?php endforeach; ?></select></label>
  <label>कसलाई · Given to<input name="given_to" maxlength="120"></label><label class="f">टिप्पणी · Note<input name="note" maxlength="190"></label><button class="b go">लेख्ने · Save</button></form></details>
<?php endif; ?>
<?php if ($items !== [] && $sups !== []): ?>
<details><summary>किनेको बिल लेख्ने · Purchase bill</summary>
<form method="post" class="bk-form"><?= BooksUi::head('purchase') ?>
  <label class="f">सप्लायर · Supplier<select name="supplier_id" required><option value="">छान्नुहोस्</option><?php foreach ($sups as $s): ?><option value="<?= (int) $s['id'] ?>"><?= $e($s['name']) ?></option><?php endforeach; ?></select></label>
  <label>बिल नं. · Bill no.<input name="bill_no" maxlength="60"></label><label>मिति · Date<input type="date" name="bill_date" value="<?= $today ?>" max="<?= $today ?>" required></label>
  <div class="w" id="lines"><?php for ($n = 0; $n < 3; $n++): ?><div class="st-l"><label>सामान<select name="item[]"<?= $n === 0 ? ' required' : '' ?>><?= $iopt ?></select></label><label>परिमाण<input name="qty[]" inputmode="decimal"></label><label>दर ₹<input name="rate[]" inputmode="decimal"></label></div><?php endfor; ?></div>
  <div class="w bk-row"><button type="button" class="b s" id="more">+ अर्को सामान</button><b id="tot"></b></div>
  <label>अहिले तिर्ने · Pay now<select name="pay_account"><option value="">पछि तिर्ने (बाँकी)</option><?php foreach ($accs as $id => $a): ?><option value="<?= $id ?>"><?= $e($a['name']) ?></option><?php endforeach; ?></select></label>
  <label>UTR / चेक नं.<input name="reference" maxlength="80"></label><label class="f">टिप्पणी · Note<input name="note" maxlength="190"></label><button class="b go">बिल राख्ने · Save bill</button></form></details>
<?php endif; ?>
<details<?= $items === [] ? ' open' : '' ?>><summary>नयाँ सामान · New item</summary>
<form method="post" class="bk-form"><?= BooksUi::head('item', false) ?><label class="f">बदल्ने हो भने छान्नुहोस् · Change<select name="id" id="chg"><option value="">नयाँ · New</option><?php foreach ($items as $id => $i): ?><option value="<?= $id ?>" data-n="<?= $e($i['name']) ?>" data-u="<?= $e($i['unit']) ?>" data-m="<?= $e(StoreBook::qtyText((float) $i['min_qty'])) ?>"><?= $e($i['name']) ?></option><?php endforeach; ?></select></label>
  <label class="f">नाम · Name<input name="name" maxlength="120" required></label><label>एकाइ · Unit<select name="unit"><?php foreach (StoreBook::UNITS as $k => $l): ?><option value="<?= $k ?>"><?= $e($l) ?></option><?php endforeach; ?></select></label>
  <label>यति बाँकी भए सूचना · Alert at<input name="min_qty" inputmode="decimal" placeholder="0"></label><button class="b go">राख्ने · Save</button></form></details>
<?php endif; ?>

<h2 id="suppliers">सप्लायर · Suppliers</h2>
<?php if ($sups !== []): ?><div class="bk-t"><table><thead><tr><th>नाम</th><th class="n">किनेको</th><th class="n">तिरेको</th><th class="n">दिनु बाँकी</th></tr></thead><tbody><?php foreach ($sups as $s): ?><tr><td><?= $e($s['name']) ?><small><?= $e($s['phone']) ?></small></td><td class="n"><?= $e(MoneyBook::fmt((float) $s['bought'])) ?></td><td class="n"><?= $e(MoneyBook::fmt((float) $s['paid'])) ?></td><td class="n <?= $s['due'] > 0 ? 'dn' : '' ?>"><b><?= $e(MoneyBook::fmt($s['due'])) ?></b></td></tr><?php endforeach; ?></tbody></table></div>
<p class="mut">सप्लायरलाई पैसा दिएपछि <a href="money-book.php#add">बैंक र नगद</a> मा "सप्लायरलाई तिरेको" छानेर लेख्नुहोस्।</p><?php endif; ?>
<?php if ($w): ?><form method="post" class="bk-form"><?= BooksUi::head('supplier', false) ?><label class="f">नयाँ सप्लायरको नाम · Name<input name="name" maxlength="120" required></label><label>मोबाइल · Phone<input name="phone" maxlength="20" inputmode="tel"></label><button class="b go">थप्ने · Add</button></form><?php endif; ?>

<h2>के आयो, के गयो · Stock moves</h2>
<?= BooksUi::periodBar('store.php', $from, $to, $p) ?>
<?php if ($bills !== []): ?><div class="bk-t"><table><thead><tr><th>बिल</th><th>सप्लायर</th><th class="n">रकम</th><th class="no-print"></th></tr></thead><tbody><?php foreach ($bills as $b): $v = $b['voided_at'] !== null; ?><tr><td><?= $e(formatDate((string) $b['bill_date'], 'j M Y')) ?><small><?= $e($b['bill_no'] ?: '#' . $b['id']) ?></small></td><td class="<?= $v ? 'void' : '' ?>"><?= $e($b['supplier']) ?><?= $v ? '<small>' . $e($b['void_reason']) . '</small>' : '' ?></td><td class="n <?= $v ? 'void' : '' ?>"><?= $e(MoneyBook::fmt((float) $b['total_inr'])) ?></td><td class="no-print"><?= $w && !$v ? BooksUi::backForm('voidbill', (int) $b['id']) : '' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
<?php if ($moves === []): ?><p class="mut">यो अवधिमा केही छैन।</p><?php else: ?><div class="bk-t"><table><thead><tr><th>मिति</th><th>सामान</th><th class="n">परिमाण</th><th>विवरण</th><th class="no-print"></th></tr></thead><tbody>
<?php foreach ($moves as $m): $v = $m['voided_at'] !== null; ?><tr><td><?= $e(formatDate((string) $m['move_date'], 'j M Y')) ?><small><?= $e($m['by_name']) ?></small></td><td class="<?= $v ? 'void' : '' ?>"><?= $e($m['name']) ?></td><td class="n <?= (float) $m['qty'] < 0 ? 'dn' : 'up' ?> <?= $v ? 'void' : '' ?>"><?= (float) $m['qty'] > 0 ? '+' : '' ?><?= $e(StoreBook::qtyText((float) $m['qty']) . ' ' . $m['unit']) ?></td><td><?= $e(implode(' · ', array_filter([$m['kind'] === 'count' ? 'गनेर मिलाएको' : '', $m['bus'], $m['given_to'], $m['supplier'], $m['bill_no'], $m['note'], $v ? 'फिर्ता लिएको: ' . $m['void_reason'] : '']))) ?></td><td class="no-print"><?= $w && !$v && $m['purchase_id'] === null ? BooksUi::backForm('voidmove', (int) $m['id']) : '' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
<div class="bk-tools no-print"><a href="?<?= $e(http_build_query($q + ['export' => 'xlsx'])) ?>">Excel</a><button type="button" onclick="print()">A4 प्रिन्ट</button></div>
</div>
<script>(function(){var L=document.getElementById('lines'),m=document.getElementById('more'),t=document.getElementById('tot');if(L){m.addEventListener('click',function(){var c=L.lastElementChild.cloneNode(true);c.querySelectorAll('input,select').forEach(function(x){x.value=''});L.appendChild(c)});
L.addEventListener('input',function(){var s=0;L.querySelectorAll('.st-l').forEach(function(r){var i=r.querySelectorAll('input');s+=(parseFloat(i[0].value)||0)*(parseFloat(i[1].value)||0)});t.textContent=s?'जम्मा ₹'+s.toFixed(2):''})}
var g=document.getElementById('chg');if(g)g.addEventListener('change',function(){var o=g.selectedOptions[0],f=g.form;f.elements['name'].value=o.dataset.n||'';f.elements['unit'].value=o.dataset.u||'pcs';f.elements['min_qty'].value=o.dataset.m||''});
document.querySelectorAll('.bk form[method=post]').forEach(function(x){x.addEventListener('submit',function(ev){if(ev.defaultPrevented)return;var b=x.querySelector('button:not([type=button])');if(b)setTimeout(function(){b.disabled=true},0)})})})();</script>
<?php admin_footer();
