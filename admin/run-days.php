<?php
/**
 * admin/run-days.php - बस चल्ने मिति · bus dates (dt1, 27 Dec 2026). Odd / even / every day in one tap, or
 * single dates on the calendar. Nothing changes until "Save". Rules and safety: includes/rundays.php.
 * Permission: schedules.manage (the same as the Bus Calendar).
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/rundays.php';
$admin = admin_boot('schedules.manage');
$e     = static fn($v): string => Security::e((string) $v);
$N     = 62;
$flash = null; $res = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    Security::requireCsrf();
    try {
        $res   = RunDays::save((string) ($_POST['mode'] ?? ''), array_map('strval', is_array($_POST['d'] ?? null) ? $_POST['d'] : []), $N, (int) $admin['id']);
        $flash = ['ok', '✅ मिति सेभ भयो · Saved — ' . $res['closed'] . ' बस बन्द, ' . $res['opened'] . ' बस फेरि खुल्यो।'];
    } catch (Throwable $x) {
        $flash = ['bad', $x instanceof RuntimeException ? $x->getMessage() : 'सेभ भएन, फेरि थिच्नुहोस् · Not saved, try again.'];
        if (!($x instanceof RuntimeException)) { Logger::error('run-days save failed', ['e' => $x->getMessage()]); }
    }
}
$rule   = RunDays::rule();
$today  = todayISO();
$days   = RunDays::days($today, $N, $rule);
$months = [];
foreach ($days as $d => $x) { $months[substr($d, 0, 7)][$d] = $x; }

admin_header('बस चल्ने मिति · Bus dates', 'run-days');
?>
<style>
.rd{max-width:980px;margin:0 auto}.rd .c{background:var(--card,#fff);border:1px solid var(--line,#dfe5ef);border-radius:16px;padding:16px;margin:0 0 14px}
.rd-m{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:8px}.rd-m label,.rd-d label{cursor:pointer}
.rd-m label{display:flex;align-items:center;gap:10px;min-height:54px;padding:0 14px;border:1.5px solid var(--line,#dfe5ef);border-radius:12px;font-weight:700}.rd-m label:has(:checked){border-color:#F47B12;box-shadow:0 0 0 2px #F47B1240}
.rd-c{display:grid;grid-template-columns:repeat(auto-fit,minmax(290px,1fr));gap:18px}.rd h3{margin:0 0 8px;font-size:16px}
.rd-d{display:grid;grid-template-columns:repeat(7,1fr);gap:5px;text-align:center}.rd-d small{font-size:12px;color:var(--mut,#5c6b80);font-weight:700}
.rd-d label{position:relative;display:grid;place-content:center;min-height:52px;border-radius:12px;border:1.5px solid var(--line,#dfe5ef);background:var(--head,#eef1f6);color:var(--mut,#5c6b80);font-weight:800;font-size:17px}
.rd-d input{position:absolute;inset:0;opacity:0;margin:0;cursor:pointer}.rd-d label:has(:checked){background:#0F7A3D;border-color:#0F7A3D;color:#fff}.rd-d label:has(:focus-visible){outline:3px solid #F47B12;outline-offset:2px}
.rd-d em{font-style:normal;font-size:11px;font-weight:700;line-height:1.1}.rd-d label.held::after{content:"";position:absolute;top:5px;right:5px;width:8px;height:8px;border-radius:50%;background:#F59E0B}
.rd-go{position:sticky;bottom:10px;width:100%;min-height:56px;border:0;border-radius:14px;background:#DD5F06;color:#fff;font:800 18px/1 inherit;font-family:inherit;cursor:pointer}
.rd-w{border:1.5px solid #F59E0B;background:#FFF6E0;color:#6b4700;border-radius:12px;padding:12px 14px;margin:0 0 14px;font-weight:600}
</style>
<div class="rd">
<?php if ($flash !== null): ?><div class="flash <?= $flash[0] ?>"><?= $e($flash[1]) ?></div><?php endif; ?>
<?php if ($res !== null && $res['sold'] !== []): ?><div class="rd-w">⚠️ बन्द गरेको मितिमा यात्रु छन्, उनीहरूको टिकट रद्द भएको छैन। फोन गरेर अर्को मितिमा सार्नुहोस्:
  <?php foreach ($res['sold'] as $d => $n): ?><br><a href="/admin/manifest.php?date=<?= $e($d) ?>"><?= $e(formatDate($d, 'D j M Y')) ?></a> — <b><?= (int) $n ?> जना</b><?php endforeach; ?></div><?php endif; ?>
<form method="post" id="rdF"><?= Security::csrfField() ?>
  <div class="c"><h3>१. कसरी चल्छ? · Pattern</h3><div class="rd-m">
    <?php foreach (RunDays::MODES as $k => $l): ?><label><input type="radio" name="mode" value="<?= $k ?>"<?= $rule['mode'] === $k ? ' checked' : '' ?>> <?= $e($l) ?></label><?php endforeach; ?>
  </div></div>
  <div class="c"><h3>२. मिति थिचेर फेर्नुहोस् · Tap a date to change it</h3>
    <p class="muted" style="margin:0 0 12px">हरियो = बस चल्छ, दुवैतर्फ · Green = the bus runs, both ways. "जना" = टिकट काटिसकेका यात्रु। सुन्तला थोप्लो = यो मिति अरू ठाउँबाट बन्द गरिएको छ (Bus Calendar)।</p>
    <div class="rd-c">
    <?php foreach ($months as $m => $ds): $first = (string) array_key_first($ds); ?><div><h3><?= $e(formatDate($first, 'F Y')) ?></h3><div class="rd-d">
      <?php foreach (['आइत', 'सोम', 'मंगल', 'बुध', 'बिही', 'शुक्र', 'शनि'] as $w): ?><small><?= $w ?></small><?php endforeach; ?>
      <?= str_repeat('<span></span>', (int) date('w', (int) strtotime($first))) ?>
      <?php foreach ($ds as $d => $x): ?><label<?= $x['runs'] && !$x['open'] ? ' class="held"' : '' ?>><input type="checkbox" name="d[]" value="<?= $e($d) ?>" data-n="<?= (int) $x['sold'] ?>"<?= $x['runs'] ? ' checked' : '' ?> aria-label="<?= $e(formatDate($d, 'D j M Y')) ?>"><?= (int) substr($d, 8, 2) ?><?php if ($x['sold'] > 0): ?><em><?= (int) $x['sold'] ?> जना</em><?php endif; ?></label><?php endforeach; ?>
    </div></div><?php endforeach; ?></div></div>
  <button class="rd-go" type="submit">सेभ गर्ने · Save</button>
</form></div>
<script>
(function () {
  var f = document.getElementById('rdF'), box = Array.prototype.slice.call(f.querySelectorAll('[name="d[]"]')), was = box.map(function (b) { return b.checked; });
  f.addEventListener('change', function (e) {
    if (e.target.name !== 'mode') return;
    box.forEach(function (b) { var n = +b.value.slice(8), m = e.target.value; b.checked = m === 'all' || m === 'odd' && n % 2 === 1 || m === 'even' && n % 2 === 0; });
  });
  f.addEventListener('submit', function (e) {
    var off = 0, on = 0, pax = 0; box.forEach(function (b, i) { if (was[i] && !b.checked) { off++; pax += +b.dataset.n; } if (!was[i] && b.checked) on++; });
    if (!confirm('बन्द हुने मिति: ' + off + '\nखुल्ने मिति: ' + on + (pax ? '\n\n⚠️ बन्द हुने मितिमा ' + pax + ' यात्रु छन्। टिकट रद्द हुँदैन, तपाईंले सार्नुपर्छ।' : '') + '\n\nसेभ गर्ने?')) e.preventDefault();
  });
})();
</script>
<?php admin_footer();
