<?php
/** admin/attendance.php - हाजिरी · attendance (bk1, 1 Jan 2027). ?d=YYYY-MM-DD the day, ?m=YYYY-MM the month, ?export=xlsx. Read: reports.view; write: payments.verify too (the Payroll rule). */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('reports.view');
require_once INCLUDE_PATH . '/booksui.php';
require_once INCLUDE_PATH . '/attendance.php';
BooksUi::gate('🗓️ हाजिरी · Attendance', 'attendance');

$e = BooksUi::e(...);
$w = MoneyBook::mayWrite();
$d = Security::isValidDate((string) ($_GET['d'] ?? '')) ? min((string) $_GET['d'], todayISO()) : todayISO();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $d = (string) ($_POST['d'] ?? '');
    BooksUi::post('att', 'admin/attendance.php?d=' . rawurlencode($d), static fn(): string => '✔ हाजिरी राखियो · Saved (' . Attendance::save($d, (array) ($_POST['s'] ?? []), (int) $admin['id']) . ' फेरियो)');
}
$m  = preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', (string) ($_GET['m'] ?? '')) === 1 ? (string) $_GET['m'] : substr($d, 0, 7);
$ppl = Attendance::people();
$day = Attendance::marks($d, $d);
$f   = $m . '-01';
$t   = date('Y-m-t', strtotime($f));
$mon = Attendance::marks($f, $t);
$cnt = static function (string $k) use ($mon): array { $c = array_count_values($mon[$k] ?? []); return [($c['present'] ?? 0) + ($c['half'] ?? 0) / 2, $c['leave'] ?? 0, $c['absent'] ?? 0]; };
if (($_GET['export'] ?? '') === 'xlsx') {
    if (!Auth::can('reports.export') && !Auth::isSuperadmin()) { http_response_code(403); exit('Not for your role.'); }
    require_once __DIR__ . '/_export.php';
    $dn = (int) date('t', strtotime($f));
    $r  = [];
    foreach ($ppl as $k => $x) { $c = $cnt($k); $l = [$x['name'], $x['role']]; for ($i = 1; $i <= $dn; $i++) { $l[] = ['present' => 'P', 'half' => 'H', 'leave' => 'L', 'absent' => 'A'][$mon[$k][$m . '-' . str_pad((string) $i, 2, '0', STR_PAD_LEFT)] ?? ''] ?? ''; } $r[] = array_merge($l, $c); }
    shg_export_xlsx('attendance-' . $m . '.xlsx', $m, array_merge(['Name', 'Role'], range(1, $dn), ['Days', 'Leave', 'Absent']), $r, [$dn + 2, $dn + 3, $dn + 4]);
}
admin_header('🗓️ हाजिरी · Attendance', 'attendance');
echo BooksUi::css();
?>
<style>.at{display:flex;flex-wrap:wrap;gap:6px;border:0;padding:0;margin:0}.bk .at label{display:block;position:relative;cursor:pointer}.at input{position:absolute;opacity:0;width:100%;height:100%;margin:0;cursor:pointer}.at span{display:flex;align-items:center;min-height:44px;padding:0 13px;border:1px solid #8293ad;border-radius:10px;font-size:14px}
.at input:checked+span{background:#0A2A5E;border-color:#0A2A5E;color:#fff}.at input[value=absent]:checked+span{background:#b3261e;border-color:#b3261e}.at input[value=leave]:checked+span{background:#7a5200;border-color:#7a5200}.at input:focus-visible+span{outline:3px solid #6d9bff;outline-offset:1px}</style>
<div class="bk">
<?= BooksUi::flash(BooksUi::takeFlash('att')) ?>
<div class="bk-tools no-print"><a href="?d=<?= addDaysISO($d, -1) ?>">← अघिल्लो दिन</a><form method="get" class="bk-row"><input type="date" name="d" value="<?= $e($d) ?>" max="<?= todayISO() ?>" aria-label="मिति · Date" style="width:170px" onchange="this.form.submit()"></form><?php if ($d < todayISO()): ?><a href="attendance.php">आज</a><?php endif; ?></div>
<h2 style="margin-top:0"><?= $e(formatDate($d)) ?> को हाजिरी</h2>
<?php if ($ppl === []): ?><p class="mut">कोही छैन। <a href="payroll.php">तलब</a> पेजमा कर्मचारी थप्नुहोस्।</p><?php else: ?>
<form method="post"><?= BooksUi::head('save', false) ?><input type="hidden" name="d" value="<?= $e($d) ?>">
<?php if ($w): ?><p class="no-print"><button type="button" class="b" id="all">नलेखिएका सबै हाजिर</button></p><?php endif; ?>
<div class="bk-t"><table><tbody><?php foreach ($ppl as $k => $x): $s = $day[$k][$d] ?? ''; ?><tr><td><b><?= $e($x['name']) ?></b><small><?= $e($x['role']) ?></small></td><td><fieldset class="at" aria-label="<?= $e($x['name']) ?>"><?php foreach (Attendance::STATUS as $v => $l): ?><label><input type="radio" name="s[<?= $e($k) ?>]" value="<?= $v ?>"<?= $s === $v ? ' checked' : '' ?><?= $w ? '' : ' disabled' ?>><span><?= $e($l[0]) ?></span></label><?php endforeach; ?></fieldset></td></tr><?php endforeach; ?></tbody></table></div>
<?php if ($w): ?><button class="b go">राख्ने · Save</button><?php endif; ?></form><?php endif; ?>
<h2><?= $e(date('F Y', strtotime($f))) ?> को जम्मा</h2>
<div class="bk-t"><table><thead><tr><th>नाम</th><th class="n">हाजिर दिन</th><th class="n">बिदा</th><th class="n">गयल</th></tr></thead><tbody><?php foreach ($ppl as $k => $x): $c = $cnt($k); ?><tr><td><?= $e($x['name']) ?></td><td class="n"><b><?= $e($c[0]) ?></b></td><td class="n"><?= (int) $c[1] ?></td><td class="n"><?= (int) $c[2] ?></td></tr><?php endforeach; ?></tbody></table></div>
<div class="bk-tools no-print"><a href="?m=<?= date('Y-m', strtotime($f . ' -1 month')) ?>&amp;d=<?= $e($d) ?>">← अघिल्लो महिना</a><a href="?m=<?= $m ?>&amp;export=xlsx">Excel</a><button type="button" onclick="print()">A4 प्रिन्ट</button></div>
<p class="mut">हाजिरीले तलब आफैँ काट्दैन। तलब दिने बेला यो गन्ती देखिन्छ, रकम तपाईंले नै तय गर्नुहुन्छ।</p>
</div>
<script>(function(){var a=document.getElementById('all');if(a)a.addEventListener('click',function(){document.querySelectorAll('.at').forEach(function(f){if(!f.querySelector('input:checked'))f.querySelector('input').checked=true})})})();</script>
<?php admin_footer();
