<?php
/** admin/offline-seats.php - काउन्टरको आफ्नै सिट · berths a counter may sell with no internet (os1, 30 Dec 2026). Rules: includes/offlineseats.php. Superadmin only. */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/quickticket.php';
require_once INCLUDE_PATH . '/offlineseats.php';
$admin = admin_boot('bookings.view');
if (!Auth::isSuperadmin()) { http_response_code(403); exit('यो पाना सुपर एडमिनको हो · Superadmin only.'); }
$e    = static fn($v): string => Security::e((string) $v);
$desk = (string) (CounterDesk::get(is_string($_REQUEST['desk'] ?? null) ? $_REQUEST['desk'] : '')['code'] ?? '');
$dir  = ($_REQUEST['dir'] ?? '') === 'toIndia' ? 'toIndia' : 'toNepal';
$msg  = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    Security::requireCsrf();
    try {
        $do = (string) ($_POST['do'] ?? '');
        if ($do === 'plan') {
            $r = OfflineSeats::savePlan($desk, $dir, is_array($_POST['s'] ?? null) ? array_filter($_POST['s'], 'is_string') : [], (int) $admin['id']);
            $msg = ['ok', '✅ सेभ भयो। आउने बसहरूमा जम्मा ' . $r['put'] . ' सिट राखियो।' . ($r['full'] !== [] ? ' यी मितिमा पहिल्यै बिकेकाले मिलेन: ' . implode(' · ', $r['full']) : '')];
        } elseif ($do === 'free' || $do === 'device') {
            OfflineSeats::free((int) ($_POST['sid'] ?? 0), $desk, $do === 'device', (int) $admin['id']);
            $msg = ['ok', $do === 'device' ? '✅ अब अर्को device ले यो बसको सिट लिन सक्छ।' : '✅ सिट सबैका लागि खुला भयो।'];
        }
    } catch (Throwable $x) {
        $plain = $x instanceof RuntimeException && !($x instanceof PDOException);
        if (!$plain) { Logger::error('offline seats failed', ['e' => $x->getMessage()]); }
        $msg = ['bad', $plain ? $x->getMessage() : 'सेभ भएन, फेरि थिच्नुहोस् · Not saved, try again.'];
    }
}
$coach = OfflineSeats::coachOf($dir);
$mode  = $coach === 'sleeper' ? 'sharing' : 'seater';
$plan  = $desk !== '' ? array_flip(OfflineSeats::plan($desk, $dir)) : [];
$other = [];
if (OfflineSeats::ready()) {
    foreach (Database::fetchAll('SELECT desk_code, seats FROM offline_seat_plan WHERE direction = :r AND desk_code <> :d', ['r' => $dir, 'd' => $desk]) as $o) {
        foreach (array_filter(explode(',', (string) $o['seats'])) as $s) { $other[$s] = (string) $o['desk_code']; }
    }
}
$staff = array_flip(Seats::staffSeatsAll());
$failed = (int) Database::scalar("SELECT COUNT(*) FROM offline_requests WHERE status = 'failed' AND resolved_at IS NULL", [], 0);
admin_header('अफलाइन सिट · Offline seats', 'offline-seats');
?>
<style>.os{max-width:860px;margin:0 auto}.os .c{background:var(--card,#fff);border:1px solid var(--line,#dfe5ef);border-radius:16px;padding:14px 16px;margin:0 0 14px}.os h3{margin:0 0 8px;font-size:17px}.os .ok{background:#DDF3E4;color:#0B6B34}.os .bad{background:#FBE3E1;color:#9E1C14}.os select,.os button{font:inherit;font-weight:700;min-height:46px;border-radius:11px;border:1.5px solid var(--line,#ccd5e3);background:var(--card,#fff);color:inherit;padding:0 12px;max-width:100%}.os .p{background:#C24A00;border-color:#C24A00;color:#fff;width:100%;min-height:54px}
.os .f{display:flex;gap:10px;flex-wrap:wrap}.os .dk{display:grid;grid-template-columns:1fr 1fr;gap:14px}.os .rw{display:flex;gap:6px;justify-content:center;margin:0 0 6px}.os .rw u{width:14px}.os .rw label{position:relative;flex:0 1 54px}.os .rw input{position:absolute;opacity:0;inset:0;width:100%;height:100%;margin:0;cursor:pointer}.os .rw span{display:grid;place-items:center;min-height:46px;border:2px solid var(--line,#ccd5e3);border-radius:10px;font-weight:800;line-height:1.1;text-align:center}.os .rw small{font-size:10.5px;font-weight:700}.os input:checked+span{background:#0F7A3D;border-color:#0F7A3D;color:#fff}.os input:focus-visible+span{outline:3px solid #0a5fb4}.os input:disabled+span{opacity:.45;background:#8882}.os .r{display:flex;gap:10px;justify-content:space-between;align-items:center;flex-wrap:wrap;padding:9px 0;border-bottom:1px solid var(--line,#e6ebf3)}@media(max-width:560px){.os .dk{grid-template-columns:1fr}}</style>
<div class="os">
<?php if ($msg !== null): ?><div class="c <?= $e($msg[0]) ?>" role="status"><b><?= $e($msg[1]) ?></b></div><?php endif; ?>
<?php if (!OfflineSeats::ready()): ?><div class="c bad"><b>पहिले database upgrade चाहिन्छ (upgrade-2026-12-30-os1-offline-seats.sql)।</b></div><?php admin_footer(); exit; endif; ?>
<?php if ($failed > 0): ?><div class="c bad"><b>⚠️ <?= $failed ?> वटा अफलाइन टिकट मिलाउन बाँकी छ।</b> <a href="/admin/offline-requests.php" style="color:inherit"><b>हेर्ने</b></a></div><?php endif; ?>
<p>यहाँ तोकेको सिट अरू कसैले काट्न सक्दैन, त्यसैले त्यो काउन्टरले नेट नहुँदा पनि सिट पक्का दिन सक्छ। काउन्टरको app मा <b>सेटिङ → "नेट नहुँदा पनि सिट पक्का दिने"</b> खोल्नुपर्छ।</p>
<form class="c f" method="get"><select name="desk" onchange="this.form.submit()" aria-label="काउन्टर"><option value="">काउन्टर छान्नुहोस्</option><?php foreach (CounterDesk::all(true) as $d): ?><option value="<?= $e($d['code']) ?>"<?= $d['code'] === $desk ? ' selected' : '' ?>><?= $e($d['name']) ?></option><?php endforeach; ?></select>
<select name="dir" onchange="this.form.submit()" aria-label="दिशा"><option value="toNepal">भारत → नेपाल</option><option value="toIndia"<?= $dir === 'toIndia' ? ' selected' : '' ?>>नेपाल → भारत</option></select></form>
<?php if ($desk !== ''): ?>
<form method="post" class="c" id="pl"><?= Security::csrfField() ?><input type="hidden" name="do" value="plan"><input type="hidden" name="desk" value="<?= $e($desk) ?>"><input type="hidden" name="dir" value="<?= $dir ?>">
<h3>हरेक बसका यी सिट · <span id="n"></span></h3><p><small>थिच्दा पूरा क्याबिन छानिन्छ। बढीमा <?= OfflineSeats::MAX ?> सिट। थोरैबाट सुरु गर्नुहोस्: यी सिट अनलाइन बिक्दैनन्।</small></p><div class="dk">
<?php foreach (Seats::layoutFor($coach, $mode)['decks'] as $k): ?><div><b><?= $e($k['label']) ?></b><?php foreach ($k['rows'] as $r): ?><div class="rw"><?php foreach (['right', 'left'] as $i => $side): if ($i) { echo '<u></u>'; } foreach ($r[$side] as $s): $s = (string) $s; $no = isset($staff[$s]) ? 'स्टाफ' : ($other[$s] ?? ''); ?><label><input type="checkbox" name="s[]" value="<?= $e($s) ?>" data-u="<?= $e(Seats::unitKey($s)) ?>"<?= isset($plan[$s]) ? ' checked' : '' ?><?= $no !== '' ? ' disabled' : '' ?>><span><?= $e(Seats::displayLabel($s, $coach, $mode)) ?><small><?= $e($no) ?></small></span></label><?php endforeach; endforeach; ?></div><?php endforeach; ?></div><?php endforeach; ?></div>
<button class="p">सेभ गर्ने</button></form>
<div class="c"><h3>आउने बसहरू</h3><?php $any = false; foreach (OfflineSeats::buses($dir) as $b): $h = OfflineSeats::held((int) $b['id'], $desk); $o = Database::fetch('SELECT * FROM offline_seat_bus WHERE schedule_id = :s AND desk_code = :d', ['s' => (int) $b['id'], 'd' => $desk]); if ($h === [] && ($o === null || $o['freed_at'] === null)) { continue; } $any = true; $on = $o !== null && (string) $o['station'] !== ''; $late = $on && (int) strtotime((string) $o['seen_at']) < time() - 1200; ?>
<div class="r"><span><b><?= $e(formatDate((string) $b['travel_date'])) ?></b> · <?= $h !== [] ? $e(Seats::displayLabels($h, $coach, $mode)) : 'सबैका लागि खुला' ?><br><small><?= $h === [] ? '' : ($on ? ($late ? '🔴 device नेटमा छैन, अन्तिम पटक ' : '🟢 device ले राखेको, ') . $e(substr((string) $o['seen_at'], 5, 11)) : '⚪ कुनै device ले लिएको छैन') ?></small></span>
<form method="post" class="f"><?= Security::csrfField() ?><input type="hidden" name="desk" value="<?= $e($desk) ?>"><input type="hidden" name="dir" value="<?= $dir ?>"><input type="hidden" name="sid" value="<?= (int) $b['id'] ?>"><?php $ask = $late ? 'यो device नेटमा छैन। उसले यी सिट बेचिसकेको हुन सक्छ! पहिले काउन्टरमा फोन गरेर सोध्नुभयो?' : ($on ? 'काउन्टरको device लाई थाहा हुन १० मिनेटसम्म लाग्छ। काउन्टरलाई फोन गरेर भन्नुभयो?' : 'पक्का हो?'); if ($h !== []): ?><button name="do" value="free" onclick="return confirm('<?= $ask ?>')">सबैलाई खोल्ने</button><?php endif; if ($on || $h === []): ?><button name="do" value="device" onclick="return confirm('<?= $ask ?>')"><?= $h === [] ? 'फेरि काउन्टरलाई दिने' : 'अर्को device लाई' ?></button><?php endif; ?></form></div><?php endforeach; if (!$any): ?><p>अहिले कुनै बसमा सिट राखिएको छैन।</p><?php endif; ?></div>
<script<?= function_exists('csp_nonce_attr') ? csp_nonce_attr() : '' ?>>(function(){var f=document.getElementById('pl'),b=[].slice.call(f.querySelectorAll('input[data-u]'));function n(){document.getElementById('n').textContent=b.filter(function(x){return x.checked;}).length+' सिट';}b.forEach(function(x){x.onchange=function(){b.forEach(function(y){if(y.dataset.u===x.dataset.u&&!y.disabled)y.checked=x.checked;});n();};});n();})();</script>
<?php endif; ?></div>
<?php admin_footer();
