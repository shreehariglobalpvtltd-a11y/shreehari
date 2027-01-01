<?php
/** admin/trip-close.php - ट्रिप बन्द · trip close (tc1, 1 Jan 2027). Finished trips with their figures, one press each; below, the closed ones. Read: reports.view; write: payments.verify too. */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('reports.view');
require_once INCLUDE_PATH . '/booksui.php';
require_once INCLUDE_PATH . '/tripclose.php';

$e = BooksUi::e(...);
$T = '🏁 ट्रिप बन्द · Trip close';
if (!TripClose::ready() || !TripCrew::ready()) {
    admin_header($T, 'trip-close');
    echo '<div class="panel" style="padding:18px">यो पेज अझै सेटअप भएको छैन · Not set up yet. Run <code>' . $e(TripClose::MIGRATION) . '</code>.</div>';
    admin_footer();
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    BooksUi::post('tripclose', 'admin/trip-close.php', static function () use ($admin): string {
        $me = (int) $admin['id'];
        if (($_POST['act'] ?? '') === 'reopen') {
            TripClose::reopen((int) ($_POST['id'] ?? 0), (string) ($_POST['reason'] ?? ''), $me);
            return '✔ ट्रिप फेरि खुल्यो · Trip opened again';
        }
        TripClose::close((int) ($_POST['sid'] ?? 0), $_POST['cash'] ?? '', (string) ($_POST['note'] ?? ''), $me);
        return '✔ ट्रिप बन्द भयो · Trip closed';
    });
}
$w    = MoneyBook::mayWrite();
$open = TripClose::open();
$day  = Security::isValidDate((string) ($_GET['d'] ?? '')) ? (string) $_GET['d'] : '';
$done = TripClose::closed(60, $day);
$m    = static fn(mixed $v): string => MoneyBook::fmt((float) $v);
$crew = static function (?string $drv, ?string $con): string {
    $x = array_filter(['ड्राइभर' => trim((string) $drv), 'कन्डक्टर' => trim((string) $con)]);
    return $x === [] ? 'स्टाफ राखिएको छैन' : implode(' · ', array_map(static fn(string $k, string $v): string => $k . ' ' . $v, array_keys($x), $x));
};
admin_header($T, 'trip-close');
echo BooksUi::css();
?>
<style>
.tc{display:grid;gap:12px;margin:0 0 14px;padding:0;list-style:none}.tc>li{border:1px solid var(--line,#d5deec);border-radius:14px;background:var(--card,#fff);padding:15px 16px}
.tc h3{margin:0;font-size:16.5px}.tc p{margin:3px 0 0}.tc dl{display:flex;flex-wrap:wrap;gap:8px 26px;margin:12px 0}.tc dl div{min-width:84px}.tc dt{font-size:12.5px;color:var(--mut,#52627c)}.tc dd{margin:0;font-weight:700;font-size:16px}
.tc .wn{margin:0 0 12px;padding:9px 12px;border-radius:10px;background:#fff3d6;color:#6b4700;font-weight:600;font-size:14px}.tc form{display:flex;flex-wrap:wrap;gap:10px;align-items:end;margin:0}.tc form label{flex:1 1 150px;max-width:260px}
@media(max-width:600px){.tc form label{max-width:none}.tc form .go{flex:1 1 100%}}
</style>
<div class="bk">
<?= BooksUi::flash(BooksUi::takeFlash('tripclose')) ?>
<h2 style="margin-top:0">बन्द गर्न बाँकी (<?= count($open) ?>)</h2>
<?php if ($open === []): ?><p class="mut">सबै पुगेका ट्रिप बन्द छन्।</p><?php else: ?>
<ul class="tc"><?php foreach ($open as $t): $f = $t['f']; $net = $f['income'] - $f['expenses']; ?>
<li>
  <h3><?= $e(formatDate((string) $t['travel_date'], 'j M')) ?> · <?= $e($t['from_city'] . ' → ' . $t['to_city']) ?></h3>
  <p class="mut"><?= $e(trim((string) $t['bus']) !== '' ? 'बस ' . $t['bus'] : 'बस राखिएको छैन') ?> · <?= $e($crew($t['driver_name'], $t['conductor']['name'] ?? '')) ?><?= $t['status'] === 'cancelled' ? ' · <b class="dn">रद्द ट्रिप</b>' : '' ?></p>
  <dl>
    <div><dt>चढे / सिट</dt><dd><?= $f['boarded'] ?> / <?= $f['seats'] ?></dd></div>
    <?php if ($f['no_show'] > 0): ?><div><dt>आएनन्</dt><dd><?= $f['no_show'] ?></dd></div><?php endif; ?>
    <div><dt>टिकट आम्दानी</dt><dd><?= $e($m($f['income'])) ?></dd></div>
    <div><dt>खर्च</dt><dd><?= $e($m($f['expenses'])) ?></dd></div>
    <div><dt>बचत</dt><dd class="<?= $net < 0 ? 'dn' : 'up' ?>"><?= $e($m($net)) ?></dd></div>
  </dl>
  <?php if ($t['warn'] !== []): ?><p class="wn">हेर्नुहोस्: <?= $e(implode(' · ', $t['warn'])) ?></p><?php endif; ?>
  <?php if ($w): ?><form method="post"><?= BooksUi::head('close', false) ?><input type="hidden" name="sid" value="<?= (int) $t['id'] ?>">
    <label>स्टाफले बुझाएको नगद ₹ <input name="cash" inputmode="decimal" autocomplete="off"></label>
    <label>टिपोट <input name="note" maxlength="190"></label>
    <button class="b go">ट्रिप बन्द गर्ने</button>
    <a class="b" href="trip-expenses.php?date=<?= $e($t['travel_date']) ?>&amp;sid=<?= (int) $t['id'] ?>">खर्च लेख्ने</a>
  </form><?php endif; ?>
</li><?php endforeach; ?></ul>
<p class="mut">नगद खाली छोड्न मिल्छ। यहाँ लेखेको नगद टिपोट मात्र हो, हिसाबमा दोहोरो जोडिँदैन।</p><?php endif; ?>

<h2 id="done">बन्द भएका</h2>
<form method="get" action="trip-close.php#done" class="bk-tools no-print"><label>बस चलेको मिति <input type="date" name="d" value="<?= $e($day) ?>" max="<?= todayISO() ?>" style="width:170px"></label><button>हेर्ने</button><?php if ($day !== ''): ?><a href="trip-close.php#done">सबै</a><?php endif; ?></form>
<?php if ($done === []): ?><p class="mut"><?= $day !== '' ? 'यो मितिको कुनै ट्रिप बन्द भएको छैन।' : 'अहिलेसम्म कुनै ट्रिप बन्द भएको छैन।' ?></p><?php else: ?>
<div class="bk-t"><table><thead><tr><th>ट्रिप</th><th class="n">चढे / सिट</th><th class="n">आम्दानी</th><th class="n">खर्च</th><th class="n">बचत</th><th class="n">नगद बुझाएको</th><th>कसले</th><th></th></tr></thead><tbody>
<?php foreach ($done as $c): $live = $c['live_key'] !== null; ?><tr>
  <td class="<?= $live ? '' : 'mut' ?>"><b><?= $e(formatDate((string) $c['travel_date'], 'j M Y')) ?> · <?= $e($c['from_city'] . ' → ' . $c['to_city']) ?></b><small><?= $e(trim($c['bus'] . ' · ' . $crew($c['driver'], $c['conductor']), ' ·')) ?></small><?php if ((string) $c['note'] !== ''): ?><small><?= $e($c['note']) ?></small><?php endif; ?><?php if ($c['moved'] !== []): ?><small class="dn">बन्द भएपछि फेरियो: <?= $e(implode(', ', $c['moved'])) ?></small><?php endif; ?></td>
  <td class="n"><?= (int) $c['boarded'] ?> / <?= (int) $c['seats'] ?></td><td class="n"><?= $e($m($c['income'])) ?></td><td class="n"><?= $e($m($c['expenses'])) ?></td><td class="n"><?= $e($m($c['income'] - $c['expenses'])) ?></td>
  <td class="n"><?= $c['cash_handed'] !== null ? $e($m($c['cash_handed'])) : '<span class="mut">लेखिएको छैन</span>' ?></td>
  <td><?= $e($c['by_name'] ?? '') ?><small><?= $e(date('j M, g:i A', strtotime((string) $c['closed_at']))) ?></small><?php if (!$live): ?><small class="dn">फेरि खोलियो: <?= $e($c['reopen_reason']) ?> (<?= $e($c['open_name'] ?? '') ?>)</small><?php endif; ?></td>
  <td><?php if ($w && $live): ?><form method="post" class="no-print" onsubmit="var r=prompt('किन फेरि खोल्ने? · Why open it again?');if(!r)return false;this.reason.value=r"><?= BooksUi::head('reopen', false) ?><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><input type="hidden" name="reason" value=""><button class="b s">फेरि खोल्ने</button></form><?php endif; ?></td>
</tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>
<?php admin_footer();
