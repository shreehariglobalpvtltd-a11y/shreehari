<?php
/**
 * admin/money-book.php - बैंक र नगद खाता · bank and cash book (bk1, 1 Jan 2027): write bank statement lines and cash by hand, move money
 * between own accounts, count a balance, match bank lines with the POS. Rules: includes/moneybook.php.
 * Read: reports.view. Write: payments.verify too (the Accounting rule).
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('reports.view');
require_once INCLUDE_PATH . '/booksui.php';
require_once INCLUDE_PATH . '/storebook.php';
BooksUi::gate('🏦 बैंक र नगद · Bank & cash book', 'money-book');

$e  = BooksUi::e(...);
$me = (int) $admin['id'];
$w  = MoneyBook::mayWrite();
[$from, $to, $p] = BooksUi::period('month');
$accs = MoneyBook::accounts();
$acc  = isset($accs[(int) ($_GET['account'] ?? 0)]) ? (int) $_GET['account'] : 0;
$q    = ($p !== '' ? ['p' => $p] : ['from' => $from, 'to' => $to]) + ($acc > 0 ? ['account' => $acc] : []);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $act = (string) ($_POST['act'] ?? '');
    if (in_array($act, ['add', 'move'], true)) { $_SESSION['mbk_last'] = (int) ($_POST['account_id'] ?? 0); }
    BooksUi::post('mbk', 'admin/money-book.php?' . http_build_query($q) . (str_starts_with($act, 'match') || $act === 'unmatch' ? '#match' : ''), static function () use ($act, $me, $from, $to): string {
        switch ($act) {
            case 'add':     return '✔ लेखियो · Saved (#' . MoneyBook::add($_POST, $me) . ')';
            case 'move':    MoneyBook::transfer($_POST, $me); return '✔ सारियो · Moved. यो आम्दानी वा खर्च होइन।';
            case 'count':
                $d = MoneyBook::count((int) ($_POST['account_id'] ?? 0), $_POST['on_date'] ?? '', (string) ($_POST['moment'] ?? ''), $_POST['counted'] ?? '', (string) ($_POST['note'] ?? ''), $me);
                $c = (string) (MoneyBook::account((int) $_POST['account_id'])['currency']);
                return abs($d) < 0.01 ? '✔ मिल्यो · It matches.' : '✔ राखियो। फरक · Difference: ' . MoneyBook::fmt($d, $c) . ($d < 0 ? ' (घटी)' : ' (बढी)');
            case 'account': MoneyBook::addAccount($_POST, $me); return '✔ खाता थपियो · Account added.';
            case 'opening': MoneyBook::setOpening((int) ($_POST['account_id'] ?? 0), $_POST, $me); return '✔ सुरुको रकम राखियो · Opening balance saved.';
            case 'void':    MoneyBook::void((int) ($_POST['id'] ?? 0), (string) ($_POST['reason'] ?? ''), $me); return '✔ फिर्ता लिइयो · Taken back.';
            case 'match':
                [$t, $i] = explode(':', (string) ($_POST['pick'] ?? ''), 2) + ['', ''];
                $ids = [$i];
                foreach (preg_split('/[\s,]+/', strtoupper(trim((string) ($_POST['pnrs'] ?? '')))) ?: [] as $pnr) {   // one deposit for several tickets
                    if ($pnr === '') { continue; }
                    $f = Database::fetchAll("SELECT p.id FROM payments p JOIN bookings b ON b.id = p.booking_id WHERE b.pnr = :p AND p.status = 'verified' AND p.method NOT IN ('cash','cod')", ['p' => $pnr]);
                    if ($f === []) { throw new RuntimeException($pnr . ': online भुक्तानी भेटिएन · No online payment.'); }
                    $t = 'payment';
                    $ids = array_merge($ids, array_column($f, 'id'));
                }
                return '✔ ' . MoneyBook::match((int) ($_POST['id'] ?? 0), $t, $ids, $me) . ' वटा मिलाइयो · Matched.';
            case 'matchall': return '✔ ' . MoneyBook::matchSure($from, $to, $me) . ' वटा आफैँ मिल्यो · Matched by reference and amount.';
            case 'unmatch':  MoneyBook::unmatch((int) ($_POST['id'] ?? 0)); return '✔ छुट्याइयो · Match removed.';
        }
        throw new RuntimeException('Unknown action.');
    });
}

$rows = MoneyBook::entries($from, $to, $acc, 1000);
if (($_GET['export'] ?? '') === 'xlsx') {
    if (!Auth::can('reports.export') && !Auth::isSuperadmin()) { http_response_code(403); exit('Not for your role.'); }
    require_once __DIR__ . '/_export.php';
    shg_export_xlsx('bank-cash-' . $from . '-' . $to . '.xlsx', 'Bank and cash', ['Id', 'Date', 'Account', 'Currency', 'In', 'Out', 'For', 'Reference', 'Party', 'Note', 'By', 'Matched', 'Taken back'],
        array_map(static fn(array $r): array => [$r['id'], $r['entry_date'], $r['account'], $r['currency'], $r['direction'] === 'in' ? $r['amount'] : '', $r['direction'] === 'out' ? $r['amount'] : '', MoneyBook::kindLabel((string) $r['kind'])[1],
            $r['reference'], $r['supplier'] ?: $r['party'], $r['note'], $r['by_name'], (int) $r['matched'], $r['voided_at'] !== null ? $r['void_reason'] : ''], MoneyBook::entries($from, $to, $acc, 5000)), [4, 5]);
}
$openL = MoneyBook::openLines($from, $to);
$openP = array_filter($accs, static fn(array $a): bool => $a['kind'] === 'bank') !== [] ? MoneyBook::openPayments($from, $to) : [];
$last  = (int) ($_SESSION['mbk_last'] ?? 0);
$opt   = static function (int $sel) use ($accs, $e): string { $h = ''; foreach ($accs as $id => $a) { $h .= '<option value="' . $id . '"' . ($id === $sel ? ' selected' : '') . '>' . $e($a['name']) . ($a['currency'] === 'NPR' ? ' (रू)' : '') . '</option>'; } return $h; };
$flash = BooksUi::takeFlash('mbk');
$today = todayISO();

admin_header('🏦 बैंक र नगद · Bank & cash book', 'money-book');
echo BooksUi::css();
?>
<div class="bk">
<?= BooksUi::flash($flash) ?>
<?php if ($w): ?>
<h2 style="margin-top:0">नयाँ कारोबार लेख्ने · Write a line</h2>
<form method="post" class="bk-form" id="add"><?= BooksUi::head('add') ?>
  <label>खाता · Account<select name="account_id"><?= $opt($last) ?></select></label>
  <label>मिति · Date<input type="date" name="entry_date" value="<?= $today ?>" max="<?= $today ?>" required></label>
  <label class="f">के को पैसा · What for<select name="kind" id="kind" required><option value="">छान्नुहोस्</option>
    <?php foreach (['in' => 'पैसा आयो · Money in', 'out' => 'पैसा गयो · Money out'] as $d => $dl): ?><optgroup label="<?= $e($dl) ?>"><?php foreach (MoneyBook::KINDS as $k => $v): if ($v[0] !== $d) { continue; } ?><option value="<?= $e($k) ?>"><?= $e($v[3] . ' · ' . $v[4]) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></label>
  <label id="sup" hidden>सप्लायर · Supplier<select name="supplier_id"><option value="">छान्नुहोस्</option><?php foreach (StoreBook::suppliers() as $s): ?><option value="<?= (int) $s['id'] ?>"><?= $e($s['name'] . ($s['due'] > 0 ? ' (बाँकी ' . MoneyBook::fmt($s['due']) . ')' : '')) ?></option><?php endforeach; ?></select></label>
  <label>रकम · Amount<input name="amount" inputmode="decimal" required autocomplete="off"></label>
  <label>UTR / चेक नं. · Reference<input name="reference" maxlength="80" autocomplete="off"></label>
  <label class="f">टिप्पणी · Note<input name="note" maxlength="255"></label>
  <?php if (($flash[0] ?? '') === 'bad'): ?><label class="ck w"><input type="checkbox" name="same_ok" value="1"> फरक कारोबार हो · It is a different one</label><?php endif; ?>
  <button class="b go">लेख्ने · Save</button>
</form>
<div class="mb2">
<details><summary>आफ्नै खातामा पैसा सार्ने (नगद बैंकमा, बैंकबाट नगद)</summary>
<form method="post" class="bk-form"><?= BooksUi::head('move') ?>
  <label>यहाँबाट · From<select name="account_id"><?= $opt(0) ?></select></label><label>यहाँ · To<select name="to_account_id"><?= $opt((int) (array_keys($accs)[1] ?? 0)) ?></select></label>
  <label>मिति · Date<input type="date" name="entry_date" value="<?= $today ?>" max="<?= $today ?>" required></label><label>रकम · Amount<input name="amount" inputmode="decimal" required></label>
  <label>Reference<input name="reference" maxlength="80"></label><label class="f">टिप्पणी · Note<input name="note" maxlength="255"></label><button class="b go">सार्ने · Move</button></form></details>
<details<?= isset($_GET['count']) ? ' open' : '' ?>><summary>नगद गन्ने / बैंकको बाँकी राख्ने (सुरु र अन्तिम)</summary>
<form method="post" class="bk-form"><?= BooksUi::head('count', false) ?>
  <label>खाता · Account<select name="account_id"><?= $opt($last) ?></select></label><label>मिति · Date<input type="date" name="on_date" value="<?= $today ?>" max="<?= $today ?>" required></label>
  <label>कहिले · When<select name="moment"><option value="closing">दिनको अन्तिम · Closing</option><option value="opening">दिनको सुरु · Opening</option></select></label>
  <label>गनेको रकम · Counted<input name="counted" inputmode="decimal" required></label><label class="f">टिप्पणी · Note<input name="note" maxlength="190"></label><button class="b go">राख्ने · Save</button></form></details>
<details<?= count($accs) < 2 ? ' open' : '' ?>><summary>बैंक खाता थप्ने र सुरुको रकम</summary>
<form method="post" class="bk-form"><?= BooksUi::head('account', false) ?>
  <label class="f">नाम · Name<input name="name" maxlength="80" placeholder="ICICI Mehsana" required></label><label>किसिम · Kind<select name="kind"><option value="bank">बैंक · Bank</option><option value="cash">नगद · Cash</option></select></label>
  <label>मुद्रा · Currency<select name="currency"><option value="INR">₹ भारू</option><option value="NPR">रू नेरू</option></select></label><label>सुरुको रकम · Opening<input name="opening" inputmode="decimal" placeholder="0"></label>
  <label>कहिलेदेखि · From date<input type="date" name="opening_on" value="<?= $today ?>" max="<?= $today ?>" required></label><button class="b go">थप्ने · Add</button></form>
<form method="post" class="bk-form"><?= BooksUi::head('opening', false) ?>
  <label>खाता · Account<select name="account_id"><?= $opt(0) ?></select></label><label>सुरुको रकम · Opening<input name="opening" inputmode="decimal" required></label>
  <label>कहिलेदेखि · From date<input type="date" name="opening_on" value="<?= $today ?>" max="<?= $today ?>" required></label><label class="f">किन फेरेको · Why<input name="reason" maxlength="190" required></label><button class="b">सुरुको रकम मिलाउने</button></form></details>
</div>
<?php endif; ?>

<h2>खाताको बाँकी · Balances</h2>
<?= BooksUi::periodBar('money-book.php', $from, $to, $p, $acc > 0 ? ['account' => $acc] : []) ?>
<div class="bk-t"><table><thead><tr><th>खाता</th><th class="n">सुरु</th><th class="n">आएको</th><th class="n">गएको</th><th class="n">हुनुपर्ने</th><th class="n">गनेको</th><th class="n">फरक</th></tr></thead><tbody>
<?php foreach (MoneyBook::accountLines($from, $to) as $a): $c = $a['currency']; ?><tr><td><a href="?<?= $e(http_build_query(['account' => $a['id']] + $q)) ?>"><?= $e($a['name']) ?></a></td><td class="n"><?= $e(MoneyBook::fmt($a['open'], $c)) ?></td><td class="n"><?= $e(MoneyBook::fmt($a['in'], $c)) ?></td><td class="n"><?= $e(MoneyBook::fmt($a['out'], $c)) ?></td><td class="n"><b><?= $e(MoneyBook::fmt($a['close'], $c)) ?></b></td>
<td class="n"><?= $a['count'] !== null ? $e(MoneyBook::fmt((float) $a['count']['counted'], $c)) . '<small>' . $e(formatDate((string) $a['count']['on_date'])) . '</small>' : '–' ?></td><td class="n <?= (float) $a['diff'] < 0 ? 'dn' : ((float) $a['diff'] > 0 ? 'up' : '') ?>"><?= $a['diff'] === null ? '–' : ($a['diff'] == 0.0 ? 'मिल्यो ✓' : $e(MoneyBook::fmt($a['diff'], $c))) ?></td></tr><?php endforeach; ?></tbody></table></div>

<h2 id="match">POS सँग मिलाउने · Match with the POS</h2>
<?php if ($openL === [] && $openP === []): ?><p class="mut">मिलाउन बाँकी केही छैन। बैंकमा टिकटको पैसा आएको लाइन लेखेपछि यहाँ देखिन्छ।</p><?php endif; ?>
<?php if ($openL !== []): ?>
<?php if ($w): ?><form method="post" class="no-print" style="margin:0 0 10px"><?= BooksUi::head('matchall', false) ?><button class="b go">Reference र रकम मिल्ने सबै आफैँ मिलाउने</button></form><?php endif; ?>
<div class="bk-t"><table><thead><tr><th>बैंक लाइन</th><th class="n">रकम</th><th>यो कसको हो</th></tr></thead><tbody>
<?php foreach (array_slice($openL, 0, 60) as $r): $sg = MoneyBook::suggest($r); ?><tr><td><?= $e(formatDate((string) $r['entry_date']) . ' · ' . $r['account']) ?><small><?= $e(trim($r['reference'] . ' ' . $r['note'])) ?></small></td><td class="n"><?= $e(MoneyBook::fmt((float) $r['amount'], (string) $r['currency'])) ?></td>
<td><?php if ($w): ?><form method="post" class="bk-row"><?= BooksUi::head('match', false) ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
<?php if ($sg !== []): ?><select name="pick" aria-label="मिल्ने कारोबार" style="width:auto;max-width:340px"><?php foreach ($sg as $x): ?><option value="<?= $e($x['target'] . ':' . $x['id']) ?>"><?= $e(($x['sure'] ? '✓ ' : '') . $x['text']) ?></option><?php endforeach; ?></select><?php elseif ($r['kind'] === 'ticket_in'): ?><input name="pnrs" placeholder="PNR (धेरै भए खाली ठाउँ दिएर)" aria-label="PNR" style="width:280px" required><?php else: ?><span class="mut">मिल्ने काउन्टर लाइन छैन</span><?php endif; ?>
<?php if ($sg !== [] || $r['kind'] === 'ticket_in'): ?><button class="b s">मिलाउने</button><?php endif; ?></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
<?php if ($openP !== []): ?><details><summary>POS मा आएको देखिने, बैंकमा नलेखिएको: <?= count($openP) ?> वटा, <?= $e(MoneyBook::fmt(array_sum(array_map(static fn(array $x): float => (float) $x['amount'], $openP)))) ?></summary>
<div class="bk-t"><table><thead><tr><th>मिति</th><th>PNR</th><th>UTR</th><th class="n">रकम</th></tr></thead><tbody><?php foreach ($openP as $x): ?><tr><td><?= $e(formatDate(substr((string) $x['verified_at'], 0, 10))) ?></td><td><a href="booking-view.php?pnr=<?= $e(rawurlencode((string) $x['pnr'])) ?>"><?= $e($x['pnr']) ?></a></td><td><?= $e($x['utr_number'] ?: '–') ?></td><td class="n"><?= $e(MoneyBook::fmt((float) $x['amount'])) ?></td></tr><?php endforeach; ?></tbody></table></div></details><?php endif; ?>

<h2>कारोबार · Entries</h2>
<div class="bk-tools no-print"><a href="?<?= $e(http_build_query(array_diff_key($q, ['account' => 1]))) ?>"<?= $acc === 0 ? ' aria-current="page"' : '' ?>>सबै खाता</a><a href="?<?= $e(http_build_query($q + ['export' => 'xlsx'])) ?>">Excel</a><button type="button" onclick="print()">A4 प्रिन्ट</button></div>
<?php if ($rows === []): ?><p class="mut">यो अवधिमा केही लेखिएको छैन।</p><?php else: ?>
<div class="bk-t"><table><thead><tr><th>मिति</th><th>के को</th><th class="n">आएको</th><th class="n">गएको</th><th>लेख्ने</th><th class="no-print"></th></tr></thead><tbody>
<?php foreach ($rows as $r): $v = $r['voided_at'] !== null; $k = MoneyBook::kindLabel((string) $r['kind']); $f = $e(MoneyBook::fmt((float) $r['amount'], (string) $r['currency'])); ?>
<tr><td><?= $e(formatDate((string) $r['entry_date'])) ?><small><?= $e($r['account']) ?></small></td><td><span class="<?= $v ? 'void' : '' ?>"><?= $e($k[0]) ?></span><small><?= $e(implode(' · ', array_filter([$r['supplier'] ?: $r['party'], $r['reference'], $r['note']]))) ?><?= (int) $r['matched'] > 0 ? ' ✓ POS सँग मिल्यो' : '' ?><?= $v ? ' फिर्ता लिएको: ' . $e($r['void_reason']) : '' ?></small></td>
<td class="n up <?= $v ? 'void' : '' ?>"><?= $r['direction'] === 'in' ? $f : '' ?></td><td class="n dn <?= $v ? 'void' : '' ?>"><?= $r['direction'] === 'out' ? $f : '' ?></td><td><?= $e($r['by_name']) ?></td>
<td class="no-print"><div class="bk-row"><?php if ($w && !$v): ?><?php if ((int) $r['matched'] > 0): ?><form method="post"><?= BooksUi::head('unmatch', false) ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="b s">छुट्याउने</button></form><?php endif; ?><?= BooksUi::backForm('void', (int) $r['id']) ?><?php endif; ?></div></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>
<script>(function(){var k=document.getElementById('kind'),s=document.getElementById('sup');if(!k)return;function f(){s.hidden=k.value!=='supplier';s.querySelector('select').required=!s.hidden}k.addEventListener('change',f);f();
document.querySelectorAll('.bk form[method=post]').forEach(function(x){x.addEventListener('submit',function(ev){if(ev.defaultPrevented)return;var b=x.querySelector('button:not([type=button])');if(b)setTimeout(function(){b.disabled=true},0)})})})();</script>
<?php admin_footer();
