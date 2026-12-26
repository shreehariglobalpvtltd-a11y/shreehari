<?php
/**
 * admin/office-box.php - "अफिस UPI बक्स · Office money box" (app1226, owner 26 Dec 2026: "5 ota office ko UPI box ma kati
 * collection bhayo, last ma admin le herne").
 *
 * One line per office: UPI (ICICI), card, direct UPI, eSewa, UPI without a reference, cash - and what is still to
 * collect. The numbers are CounterBook::box(), the parts of the same counter book every other report reads.
 * GET only, writes nothing. An office role sees every office; a counter login its own desk; an agent only the
 * tickets the agent cut.
 *
 *   ?from=YYYY-MM-DD&to=YYYY-MM-DD (default today)   ?desk=MSA (the payments behind one line)
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('bookings.view');
require_once INCLUDE_PATH . '/counterbook.php';

$e     = static fn($v): string => Security::e((string) $v);
$today = todayISO();
$from  = Security::isValidDate((string) ($_GET['from'] ?? '')) ? (string) $_GET['from'] : $today;
$to    = Security::isValidDate((string) ($_GET['to'] ?? '')) ? (string) $_GET['to'] : $from;
if ($to > $today) { $to = $today; }
if ($from > $to) { $from = $to; }
if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 366) { $from = addDaysISO($to, -366); }

/* who may see what */
$me    = Auth::bookingScopeAdminId();                                                  // an agent: own sales
$all   = $me === null && Auth::can('reports.view') && (string) ($admin['role'] ?? '') !== 'counter';
$desk0 = $all || $me !== null ? '' : (string) (CounterDesk::forAdmin((int) ($admin['id'] ?? 0))['code'] ?? '');
if (!$all && $me === null && $desk0 === '') { $me = (int) ($admin['id'] ?? 0); }       // a clerk with no desk: own sales
$box  = CounterBook::box($from, $to, $me);
$rows = $box['rows'];
if ($desk0 !== '') { $rows = array_intersect_key($rows, [$desk0 => 1]); }
$sum  = $all || $me !== null ? $box['totals'] : ($rows[$desk0] ?? $box['totals']);
if ($desk0 !== '' && $rows === []) { $sum = array_map(static fn($v) => 0, $box['totals']); }

$open  = isset($_GET['desk']) ? (string) $_GET['desk'] : null;
if ($open !== null && !isset($rows[$open])) { $open = null; }
$lines = $open !== null ? CounterBook::boxLines($from, $to, $open, $me) : [];

$url   = static fn(array $q): string => '/admin/office-box.php?' . http_build_query($q);
$npr   = static fn(array $r): bool => ($r['currency'] ?? 'INR') === 'NPR';
$parts = ['icici' => ['ICICI UPI', 'बैंकले आफैँ पक्का'], 'card' => ['Card', 'ICICI card'], 'direct' => ['UPI · UTR', 'UTR सहित'], 'esewa' => ['eSewa', 'नेपाल'],
          'noref' => ['UPI · UTR छैन', 'जाँच्नुहोस्'], 'cash' => ['नगद · Cash', 'दराजमा']];
$used  = array_filter($parts, static fn(string $k): bool => abs((float) $sum[$k]) > 0.004 || in_array($k, ['icici', 'direct', 'cash'], true), ARRAY_FILTER_USE_KEY);
$month = substr($today, 0, 8) . '01';
$quick = [['आज · Today', $today, $today], ['हिजो · Yesterday', addDaysISO($today, -1), addDaysISO($today, -1)],
          ['७ दिन · 7 days', addDaysISO($today, -6), $today], ['यो महिना · This month', $month, $today]];
$noDesk = array_filter($rows, static fn(array $r): bool => $r['kind'] === 'seller' && $r['total'] > 0);
$pct = static fn(float $v): float => $sum['total'] > 0 ? max(0.0, min(100.0, $v / $sum['total'] * 100)) : 0.0;

admin_header('🏦 अफिस UPI बक्स · Office money', 'office-box');
?>
<style>
.ob{max-width:1240px;margin:0 auto;padding:0 0 56px;color:var(--ink,#16233b);font-variant-numeric:tabular-nums}
.ob *{box-sizing:border-box}
.ob-top{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 14px}
.ob-top a,.ob-top button{display:inline-flex;align-items:center;min-height:44px;padding:0 14px;border-radius:10px;border:1px solid var(--line,#d5deec);background:var(--surface,#fff);color:var(--ink,#16233b);font:inherit;font-size:14px;font-weight:700;text-decoration:none;cursor:pointer}
.ob-top a[aria-current]{background:var(--royal,#1a44c8);border-color:var(--royal,#1a44c8);color:#fff}
.ob-top form{display:flex;flex-wrap:wrap;gap:8px;margin:0}
.ob-top input{min-height:44px;padding:0 10px;border-radius:10px;border:1px solid var(--line,#d5deec);background:var(--surface,#fff);color:inherit;font:inherit;font-size:15px}
.ob-sum{display:grid;grid-template-columns:minmax(0,1.2fr) minmax(0,2fr);gap:18px;align-items:end;padding:18px 20px;border-radius:14px;background:var(--surface,#fff);border:1px solid var(--line,#d5deec);margin:0 0 14px}
.ob-sum h2{margin:0;font-size:14px;font-weight:700;color:var(--muted,#52617a)}
.ob-big{font-size:36px;font-weight:800;line-height:1.15;letter-spacing:-.01em}
.ob-bar{display:flex;height:14px;border-radius:7px;overflow:hidden;background:var(--line,#e3e9f3)}
.ob-bar i{display:block;height:100%}
.ob-bar .u{background:#1a44c8}.ob-bar .c{background:#1c8a4d}
.ob-key{display:flex;flex-wrap:wrap;gap:6px 22px;margin-top:10px;font-size:15px;font-weight:700}
.ob-key span::before{content:"";display:inline-block;width:11px;height:11px;border-radius:3px;margin-right:7px;background:var(--k)}
.ob-tb{width:100%;border-collapse:separate;border-spacing:0;background:var(--surface,#fff);border:1px solid var(--line,#d5deec);border-radius:14px;overflow:hidden}
.ob-tb th{padding:11px 12px;font-size:13px;font-weight:700;text-align:right;color:var(--muted,#52617a);background:var(--surface-2,#f3f6fb);border-bottom:1px solid var(--line,#d5deec);vertical-align:bottom}
.ob-tb th small{display:block;font-weight:600;font-size:11.5px}
.ob-tb td{padding:13px 12px;text-align:right;border-bottom:1px solid var(--line,#e3e9f3);font-size:15px;white-space:nowrap}
.ob-tb th:first-child,.ob-tb td:first-child{text-align:left;white-space:normal}
.ob-tb tbody tr:hover td{background:var(--royal-soft,#eef3ff)}
.ob-tb tr:last-child td{border-bottom:0}
.ob-tb .z{color:var(--muted,#8794aa)}
.ob-tb .t{font-weight:800;font-size:17px}
.ob-tb .due{color:#9a4a00;font-weight:700}
.ob-tb td small{display:block;font-size:12px;font-weight:600;color:var(--muted,#52617a)}
.ob-tb tfoot td{background:var(--surface-2,#f3f6fb);font-weight:800;border-top:2px solid var(--line,#d5deec)}
.ob-of{display:inline-flex;flex-direction:column;justify-content:center;min-height:44px;color:inherit;text-decoration:none;font-weight:800;font-size:16px}
.ob-of:hover{text-decoration:underline}
.ob-of:focus-visible,.ob-top a:focus-visible,.ob-top button:focus-visible{outline:3px solid #f07c1f;outline-offset:2px}
.ob-note{margin:14px 0;padding:12px 14px;border-radius:12px;background:var(--surface-2,#f3f6fb);font-size:14px;line-height:1.55}
.ob-note.warn{background:#fff5e2;color:#5c3a00}
.ob-note a{font-weight:700}
.ob-h3{margin:22px 0 10px;font-size:18px;font-weight:800}
@media (max-width:820px){
  .ob-top{flex-wrap:nowrap;overflow-x:auto;scrollbar-width:none}.ob-top>*,.ob-top form>*{flex:none}.ob-top form{flex-wrap:nowrap}
  .ob-sum{grid-template-columns:1fr;gap:12px;padding:16px}
  .ob-big{font-size:32px}
  .ob-tb,.ob-tb tbody,.ob-tb tfoot,.ob-tb tr,.ob-tb td{display:block;width:100%}
  .ob-tb{background:transparent;border:0;border-radius:0}
  .ob-tb thead{display:none}
  .ob-tb tr{background:var(--surface,#fff);border:1px solid var(--line,#d5deec);border-radius:14px;padding:8px 14px 10px;margin:0 0 12px}
  .ob-tb td,.ob-tb tfoot td{display:flex;justify-content:space-between;align-items:baseline;gap:12px;padding:6px 0;border:0;background:transparent}
  .ob-tb td::before{content:attr(data-l);font-size:14px;font-weight:600;color:var(--muted,#52617a)}
  .ob-tb td:first-child{display:block}.ob-tb td:first-child::before{content:none}
  .ob-tb td.z{display:none}
  .ob-tb td.t{order:-1}
  .ob-tb td small{display:inline;margin-left:6px}
}
</style>
<div class="ob">
  <nav class="ob-top" aria-label="अवधि · Period">
    <?php foreach ($quick as [$lb, $f, $t]): ?>
      <a href="<?= $e($url(['from' => $f, 'to' => $t])) ?>"<?= $f === $from && $t === $to ? ' aria-current="true"' : '' ?>><?= $e($lb) ?></a>
    <?php endforeach; ?>
    <form method="get" action="/admin/office-box.php">
      <input type="date" name="from" value="<?= $e($from) ?>" max="<?= $e($today) ?>" aria-label="देखि · From">
      <input type="date" name="to" value="<?= $e($to) ?>" max="<?= $e($today) ?>" aria-label="सम्म · To">
      <button type="submit">हेर्नुहोस् · Show</button>
    </form>
  </nav>

  <section class="ob-sum">
    <div>
      <h2><?= $all ? 'सबै अफिसमा आएको जम्मा · Received, all offices' : 'मेरो जम्मा · Received' ?></h2>
      <div class="ob-big"><?= $e(inr((float) $sum['total'])) ?></div>
    </div>
    <div>
      <div class="ob-bar" role="img" aria-label="UPI <?= $e(inr((float) $sum['upi'])) ?>, cash <?= $e(inr((float) $sum['cash'])) ?>"><i class="u" style="width:<?= round($pct((float) $sum['upi']), 2) ?>%"></i><i class="c" style="width:<?= round($pct((float) $sum['cash']), 2) ?>%"></i></div>
      <div class="ob-key">
        <span style="--k:#1a44c8">UPI / online <?= $e(inr((float) $sum['upi'])) ?></span>
        <span style="--k:#1c8a4d">नगद · Cash <?= $e(inr((float) $sum['cash'])) ?></span>
        <?php if ($sum['advance'] > 0): ?><span style="--k:#f07c1f">यसमा अग्रिम · of it advance <?= $e(inr((float) $sum['advance'])) ?></span><?php endif; ?>
      </div>
    </div>
  </section>

  <?php if ($all && !$box['ok']): ?>
    <p class="ob-note warn" role="alert">⚠️ यो जम्मा काउन्टर खातासँग मिलेन — कृपया पेज फेरि खोल्नुहोस्; फेरि देखिए प्राविधिकलाई भन्नुहोस्। · These totals differ from the counter book.</p>
  <?php endif; ?>

  <table class="ob-tb">
    <thead><tr>
      <th scope="col">अफिस · Office</th>
      <?php foreach ($used as $k => [$lb, $sub]): ?><th scope="col"><?= $e($lb) ?><small><?= $e($sub) ?></small></th><?php endforeach; ?>
      <th scope="col">जम्मा · Total</th>
      <th scope="col">उठाउन बाँकी<small>To collect</small></th>
      <th scope="col">जाँच्न बाँकी<small>To verify</small></th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $k => $r): $k = (string) $k; ?>
      <tr>
        <td><a class="ob-of" href="<?= $e($url(['from' => $from, 'to' => $to, 'desk' => $k]) . '#ob-lines') ?>"><?= $e($r['label']) ?><small><?= $r['kind'] === 'seller' ? 'डेस्क नतोकिएको · no office set' : (int) $r['tickets'] . ' टिकट · tickets' ?></small></a></td>
        <?php foreach ($used as $p => [$lb, $sub]): ?><td data-l="<?= $e($lb) ?>"<?= $r[$p] == 0 ? ' class="z"' : '' ?>><?= $r[$p] == 0 ? '—' : $e(inr((float) $r[$p])) ?></td><?php endforeach; ?>
        <td class="t" data-l="जम्मा · Total"><span><?= $e(inr((float) $r['total'])) ?><?php if ($npr($r) && $r['local'] > 0): ?><small>रू <?= $e(indianNumber(round((float) $r['local']))) ?></small><?php endif; ?></span></td>
        <td class="<?= $r['pending'] > 0 ? 'due' : 'z' ?>" data-l="उठाउन बाँकी · To collect"><?= $r['pending'] > 0 ? '<span>' . $e(inr((float) $r['pending'])) . '<small>' . (int) $r['pendingN'] . ' टिकट</small></span>' : '—' ?></td>
        <td class="<?= $r['waitN'] > 0 ? 'due' : 'z' ?>" data-l="जाँच्न बाँकी · To verify"><?= $r['waitN'] > 0 ? '<span>' . $e(inr((float) $r['wait'])) . '<small>' . (int) $r['waitN'] . ' टिकट</small></span>' : '—' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <?php if (count($rows) > 1): ?>
    <tfoot><tr>
      <td>सबै · All</td>
      <?php foreach ($used as $p => [$lb, $sub]): ?><td data-l="<?= $e($lb) ?>"><?= $e(inr((float) $sum[$p])) ?></td><?php endforeach; ?>
      <td class="t" data-l="जम्मा · Total"><?= $e(inr((float) $sum['total'])) ?></td>
      <td data-l="उठाउन बाँकी · To collect"><?= $e(inr((float) $sum['pending'])) ?></td>
      <td data-l="जाँच्न बाँकी · To verify"><?= $e(inr((float) $sum['wait'])) ?></td>
    </tr></tfoot>
    <?php endif; ?>
  </table>

  <?php if ($all && $noDesk !== []): ?>
    <p class="ob-note warn">👤 <?= count($noDesk) ?> जनाको अफिस तोकिएको छैन, त्यसैले तिनको पैसा कुनै अफिसमा गनिएको छैन। <a href="/admin/people.php">एजेन्ट र स्टाफमा गएर अफिस छान्नुहोस्</a> · Set their office so new sales count there.</p>
  <?php endif; ?>
  <?php if ($all): ?>
    <p class="ob-note">सबै अफिसको ICICI UPI एउटै कम्पनी खातामा जान्छ। यहाँ <b>कुन अफिसले टिकट काट्यो</b> त्यसअनुसार छुट्याइएको छ। नगद जसले लियो उसकै अफिसमा गनिन्छ। · All UPI goes to the one company account; it is split by the office that cut the ticket.</p>
  <?php endif; ?>

  <?php if ($open !== null): ?>
    <h2 class="ob-h3" id="ob-lines"><?= $e($rows[$open]['label']) ?> — भुक्तानीहरू · Payments</h2>
    <?php if ($lines === []): ?>
      <p class="ob-note">यो अवधिमा पैसा आएको छैन। · No money in this period.</p>
    <?php else: ?>
    <table class="ob-tb">
      <thead><tr><th scope="col">टिकट · Ticket</th><th scope="col">कसरी · How</th><th scope="col">UTR</th><th scope="col">कसले काट्यो · Sold by</th><th scope="col">कहिले · When</th><th scope="col">रकम · Amount</th></tr></thead>
      <tbody>
      <?php foreach ($lines as $l): ?>
        <tr>
          <td><a class="ob-of" href="/admin/booking-view.php?pnr=<?= $e(rawurlencode((string) $l['pnr'])) ?>"><?= $e($l['pnr']) ?><small><?= $e($l['pax'] ?? '') ?></small></a></td>
          <td data-l="कसरी · How"><?= $e($parts[(string) $l['part']][0] ?? $l['part']) ?><?php if ((float) $l['advance_amount'] > 0): ?><small><?= $l['method'] === 'cod' ? 'बाँकी · balance' : 'अग्रिम · advance' ?></small><?php endif; ?></td>
          <td data-l="UTR"<?= (string) $l['utr_number'] === '' ? ' class="z"' : '' ?>><?= $e((string) $l['utr_number'] !== '' ? $l['utr_number'] : '—') ?></td>
          <td data-l="कसले · Sold by"><?= $e((string) $l['seller'] !== '' ? $l['seller'] : 'Online') ?></td>
          <td data-l="कहिले · When"><?= $e(date('d M, H:i', strtotime((string) $l['verified_at']))) ?></td>
          <td class="t" data-l="रकम · Amount"><span><?= $e(inr((float) $l['amount'])) ?><?php if (($l['local_currency'] ?? '') === 'NPR' && (float) $l['local_amount'] > 0): ?><small>रू <?= $e(indianNumber((float) $l['local_amount'])) ?></small><?php endif; ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php if (count($lines) >= 200): ?><p class="ob-note">पछिल्ला २०० मात्र देखाइएको छ। · Latest 200 shown.</p><?php endif; ?>
    <?php endif; ?>
  <?php endif; ?>
</div>
<?php admin_footer();
