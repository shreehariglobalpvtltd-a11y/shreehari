<?php
/**
 * admin/festivals.php — 🪔 चाडपर्व पात्रो · Festival calendar + offer push (wc1 MK1/MK6, 2 Dec 2026).
 *
 * One screen for:
 *   - the festival calendar (festival_days): AD date with the BS date beside it,
 *     names ne/hi/en, the go-home / come-back window, and the VERIFIED tick.
 *     An unticked row is never used by anything that sends;
 *   - the switches festival_cal_on, mk_touch_guard_on, promo_push_on and the
 *     push limits (all default OFF);
 *   - the offer-push dry run: "आज पुग्ने N (WhatsApp पाएका M हटाइयो)".
 *
 * customers.view to look; superadmin / coupons.edit / marketing.send to change.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/festivals.php';
require_once INCLUDE_PATH . '/promopush.php';

$admin = admin_boot('customers.view');
if (Auth::isCounterAgent()) {
    admin_header('Festival calendar', 'festivals');
    echo '<div class="flash bad">Festival calendar is an office page.</div>';
    admin_footer();
    exit;
}
$me     = (int) $admin['id'];
$mayAct = Auth::isSuperadmin() || Auth::can('coupons.edit') || Auth::can('marketing.send');
$e      = static fn ($v): string => Security::e((string) $v);
$flash  = null;
$ready  = Festivals::ready();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $act = is_scalar($_POST['action'] ?? null) ? (string) $_POST['action'] : '';
    $id  = (int) ($_POST['id'] ?? 0);
    if (!Security::verifyCsrf()) {
        $flash = ['bad', 'Session expired — please try again.'];
    } elseif (!$mayAct) {
        $flash = ['bad', 'मालिक वा manager (coupons.edit / marketing.send) ले मात्र बदल्न सक्छ।'];
    } elseif (!$ready) {
        $flash = ['bad', 'festival_days table छैन — database/upgrade-2026-12-02-fest-calendar.sql लगाउनुहोस्।'];
    } else {
        try {
            if ($act === 'save') {
                $id = Festivals::save($id, $_POST, $me);
                $ver = Festivals::isVerified($id);
                $flash = ['ok', 'सेभ भयो · Saved #' . $id . ($ver ? ' ✔' : ' — मिति जाँचेर ✔ पक्का गर्नुहोस्।')];
            } elseif ($act === 'verify' || $act === 'unverify') {
                $ok = Festivals::setVerified($id, $act === 'verify', $me);
                $flash = $ok ? ['ok', $act === 'verify' ? '✔ मिति पक्का गरियो · Verified.' : 'मिति फेरि जाँच्न बाँकी · Unverified.']
                             : ['bad', 'मिति नभएको row पक्का गर्न मिल्दैन · Fill the date first.'];
            } elseif ($act === 'remove') {
                $flash = Festivals::remove($id) ? ['ok', 'हटाइयो · Removed.'] : ['bad', 'Row not found.'];
            } elseif ($act === 'import') {
                $n = Festivals::importLegacy($me);
                $flash = ['ok', 'पुरानो सूचीबाट ' . $n . ' row थपियो (जाँच्न बाँकी) · ' . $n . ' added, unverified.'];
            } elseif ($act === 'switches') {
                $old = ['festival_cal_on' => Festivals::on(), 'mk_touch_guard_on' => MkTouch::on(), 'promo_push_on' => PromoPush::on()];
                Settings::set('festival_cal_on', isset($_POST['festival_cal_on']), 'bool', 'marketing');
                // Saved only once the WhatsApp hooks read it; until then the box is disabled.
                if (MkTouch::WA_HOOKS_WIRED) {
                    Settings::set('mk_touch_guard_on', isset($_POST['mk_touch_guard_on']), 'bool', 'marketing');
                }
                Settings::set('promo_push_on', isset($_POST['promo_push_on']), 'bool', 'marketing');
                Settings::set('promo_push_daily_cap', max(0, min(5000, (int) ($_POST['promo_push_daily_cap'] ?? 200))), 'int', 'marketing');
                Settings::set('promo_push_gap_days', max(1, min(60, (int) ($_POST['promo_push_gap_days'] ?? 3))), 'int', 'marketing');
                $from = max(8, min(20, (int) ($_POST['promo_push_from'] ?? 10)));
                Settings::set('promo_push_from', $from, 'int', 'marketing');
                Settings::set('promo_push_to', max($from + 1, min(21, (int) ($_POST['promo_push_to'] ?? 19))), 'int', 'marketing');
                Settings::flush();
                Logger::audit('marketing.festival_switches', 'settings', 'festival', $old,
                    ['festival_cal_on' => Festivals::on(), 'mk_touch_guard_on' => MkTouch::on(), 'promo_push_on' => PromoPush::on()], 'by admin #' . $me);
                $flash = ['ok', 'Switch सेभ भयो · Saved.'];
            }
        } catch (InvalidArgumentException $ex) {
            $flash = ['bad', $ex->getMessage()];
        } catch (Throwable $ex) {
            Logger::exception($ex, 'marketing');
            $flash = ['bad', 'Could not save — see the log.'];
        }
    }
}

$rows    = $ready ? Festivals::all() : [];
$editId  = (int) ($_GET['edit'] ?? 0);
$editRow = null;
foreach ($rows as $r) {
    if ((int) $r['id'] === $editId) {
        $editRow = $r;
    }
}
$cur     = $ready ? Festivals::current() : ['go' => null, 'back' => null, 'today' => null];
$pv      = PromoPush::preview();
$lim     = PromoPush::limits();
$today   = date('Y-m-d');
$csrf    = Security::csrfField();
$legacyN = count(array_filter(preg_split('/\R/', Settings::getString('mk_auto_festivals', '')) ?: [], static fn ($l) => trim((string) $l) !== ''));

admin_header('Festival calendar', 'festivals');
admin_page_head('चाडपर्वको मिति (AD + BS), जाँचेको ✔ चिनो, र अफर push — push एक जनालाई दिनमा एक पटक मात्र। Festival dates with the BS date beside them; only dates you tick are ever used.');
?>
<style>
.fc-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:12px;margin:0 0 16px}
.fc-card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:12px 14px;border-top:4px solid var(--line);min-width:0}
.fc-card.good{border-top-color:#16a34a}.fc-card.warn{border-top-color:#f59e0b}
.fc-card h4{margin:0 0 6px;font-size:14px}.fc-card .big{font-size:20px;font-weight:800;line-height:1.2}
.fc-card p{margin:6px 0 0;font-size:12.5px;color:var(--mut);line-height:1.45}
.fc-list{display:flex;flex-direction:column;gap:8px}
.fc-row{display:flex;flex-wrap:wrap;gap:6px 14px;align-items:center;background:var(--card);border:1px solid var(--line);border-left:5px solid #16a34a;border-radius:12px;padding:10px 12px}
.fc-row.unv{border-left-color:#f59e0b;opacity:.78}
.fc-row.past{opacity:.5}
.fc-when{min-width:132px}.fc-when b{display:block;font-size:15px}.fc-when small{color:var(--mut)}
.fc-name{flex:1 1 180px;min-width:0}.fc-name b{display:block}.fc-name small{color:var(--mut);overflow-wrap:anywhere}
.fc-tag{font-size:11.5px;font-weight:700;padding:2px 8px;border-radius:999px;background:var(--soft);color:var(--mut);white-space:nowrap}
.fc-tag.ok{background:#dcfce7;color:#14532d}.fc-tag.no{background:#fef3c7;color:#78350f}
.fc-act{display:flex;gap:6px;flex-wrap:wrap}.fc-act form{margin:0}
.fc-act .btn{min-height:40px}
.fc-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,180px),1fr));gap:10px;margin:8px 0}
.fc-form label{display:flex;flex-direction:column;gap:4px;font-size:12.5px;color:var(--mut)}
.fc-form input,.fc-form select{padding:9px 10px;border:1px solid var(--line);border-radius:9px;background:var(--card);color:var(--ink);font:inherit;min-height:44px;min-width:0}
.fc-check{display:flex!important;flex-direction:row!important;align-items:center;gap:8px;color:var(--ink)!important;font-size:13.5px!important}
.fc-check input{min-height:auto!important;width:20px;height:20px}
.fc-honest{border-left:4px solid #f59e0b;background:var(--card);border-radius:10px;padding:10px 14px;font-size:13px;line-height:1.6;margin:0 0 16px}
</style>

<?php if ($flash): ?><div class="flash <?= $flash[0] === 'ok' ? 'ok' : 'bad' ?>"><?= $e($flash[1]) ?></div><?php endif; ?>

<?php if (!$ready): ?>
  <div class="flash bad">festival_days table छैन — database/upgrade-2026-12-02-fest-calendar.sql लगाउनुहोस्।</div>
<?php endif; ?>

<div class="fc-grid">
  <div class="fc-card <?= Festivals::on() ? 'good' : '' ?>">
    <h4>🪔 पात्रो AI marketing मा</h4>
    <div class="big"><?= Festivals::on() ? 'ON' : 'OFF' ?></div>
    <p><?= Festivals::on() ? 'AI ले ✔ गरिएका मिति मात्र पढ्छ (केही ✔ नभए पुरानो सूची)।' : 'AI ले अहिले पुरानो text सूची (AI Marketing पेज) पढ्छ।' ?></p>
  </div>
  <div class="fc-card <?= $cur['go'] || $cur['back'] || $cur['today'] ? 'good' : '' ?>">
    <h4>📅 आज · Today</h4>
    <?php if ($cur['today']): ?><div class="big"><?= $e($cur['today']['name_ne']) ?></div><p>आज चाड — शुभकामना।</p>
    <?php elseif ($cur['go']): ?><div class="big"><?= $e($cur['go']['name_ne']) ?></div><p><?= $e(Festivals::dev((string) $cur['go']['days'])) ?> दिन बाँकी — घर जाने बेला।</p>
    <?php elseif ($cur['back']): ?><div class="big"><?= $e($cur['back']['name_ne']) ?> सकियो</div><p>गुजरात फर्कने बेला।</p>
    <?php else: ?><p>✔ गरिएका मितिमा अहिले कुनै चाडको बेला छैन।</p><?php endif; ?>
    <p><?= $e(Festivals::bsLabel($today)) ?> · <?= $e($today) ?></p>
  </div>
  <div class="fc-card <?= $pv['on'] ? 'good' : 'warn' ?>">
    <h4>🔔 अफर push · Offer push</h4>
    <div class="big">आज पुग्ने: <?= (int) $pv['reach'] ?></div>
    <p>WhatsApp पाएका <?= (int) $pv['removedWa'] ?> हटाइयो · छुट्टी (<?= (int) $lim['gap'] ?> दिन) भित्र <?= (int) $pv['removedGap'] ?> · opt-in <?= (int) $pv['optedIn'] ?> · आज पठाइएको <?= (int) $pv['sentToday'] ?>/<?= (int) $pv['cap'] ?></p>
    <p><?= $pv['on'] ? 'ON' : 'OFF — केही पठाइँदैन (गणना मात्र)' ?><?= $pv['reason'] !== '' ? ' · ' . $e($pv['reason']) : '' ?><?= $pv['window'] !== '' ? ' · अहिले ' . $e($pv['window']) : '' ?></p>
    <?php if ($pv['promoText'] !== ''): ?><p>“<?= $e($pv['promoText']) ?>”</p><?php endif; ?>
  </div>
</div>

<div class="fc-honest">
  <b>नियम:</b> ✔ नगरिएको मिति कहिल्यै प्रयोग हुँदैन — न WhatsApp, न push, न app strip। चन्द्र पात्रोका चाड (दशैं, तिहार, छठ, तीज, इद, ल्होसार) नेपाल र भारतमा एक दिन फरक पर्न सक्छ —
  सरकारी बिदा सूची वा पात्रो हेरेर मात्र ✔ गर्नुहोस्। अफर push: अफर रोजेका (opt-in) फोनमा मात्र, <?= (int) $lim['from'] ?>:00–<?= (int) $lim['to'] ?>:00 बीच, आज WhatsApp promo पाएका वा push पाएका मान्छेलाई छोडेर।
  <?php if (!MkTouch::WA_HOOKS_WIRED): ?>ध्यान: WhatsApp पठाउने (AI autopilot, Meta campaign) ले push book अझै हेर्दैन — push पछि सोही दिन WhatsApp promo जान सक्छ।<?php endif; ?>
</div>

<?php if ($mayAct): ?>
<div class="panel">
  <h2>⚙️ Switch</h2>
  <form method="post"><?= $csrf ?><input type="hidden" name="action" value="switches">
    <div class="fc-form">
      <label class="fc-check"><input type="checkbox" name="festival_cal_on" value="1" <?= Festivals::on() ? 'checked' : '' ?>> AI marketing ले यो पात्रो पढोस्</label>
      <?php if (MkTouch::WA_HOOKS_WIRED): ?>
      <label class="fc-check"><input type="checkbox" name="mk_touch_guard_on" value="1" <?= MkTouch::on() ? 'checked' : '' ?>> WhatsApp मा पनि दिनमा एक promo मात्र</label>
      <?php else: ?>
      <label class="fc-check" style="opacity:.6"><input type="checkbox" disabled> WhatsApp मा पनि दिनमा एक promo मात्र — अझै लागू छैन · not active yet</label>
      <?php endif; ?>
      <label class="fc-check"><input type="checkbox" name="promo_push_on" value="1" <?= PromoPush::on() ? 'checked' : '' ?>> अफर push पठाउने</label>
    </div>
    <div class="fc-form">
      <label>दिनमा बढीमा · Daily cap<input type="number" name="promo_push_daily_cap" min="0" max="5000" value="<?= (int) $lim['cap'] ?>"></label>
      <label>दुई push बीच दिन · Gap days<input type="number" name="promo_push_gap_days" min="1" max="60" value="<?= (int) $lim['gap'] ?>"></label>
      <label>देखि · From (hour)<input type="number" name="promo_push_from" min="8" max="20" value="<?= (int) $lim['from'] ?>"></label>
      <label>सम्म · Until (hour)<input type="number" name="promo_push_to" min="9" max="21" value="<?= (int) $lim['to'] ?>"></label>
    </div>
    <button class="btn" type="submit">सेभ · Save</button>
  </form>
</div>
<?php endif; ?>

<div class="panel">
  <h2>🪔 चाडपर्व पात्रो · Calendar</h2>
  <?php if ($ready && $rows === []): ?><p>कुनै row छैन।</p><?php endif; ?>
  <div class="fc-list">
  <?php foreach ($rows as $r):
      $ad  = (string) ($r['ad_date'] ?? '');
      $ver = (int) $r['verified'] === 1;
      $cls = !$ver ? ' unv' : '';
      $cls .= $ad !== '' && $ad < $today ? ' past' : '';
  ?>
    <div class="fc-row<?= $cls ?>">
      <div class="fc-when">
        <b><?= $ad !== '' ? $e(Festivals::bsLabel($ad)) : 'मिति भर्न बाँकी' ?></b>
        <small><?= $ad !== '' ? $e(date('D, j M Y', (int) strtotime($ad))) : '—' ?></small>
      </div>
      <div class="fc-name">
        <b><?= $e($r['name_ne']) ?></b>
        <small><?= $e(trim($r['name_hi'] . ' · ' . $r['name_en'], ' ·')) ?></small>
        <small><?= (int) $r['go_days_before'] > 0 ? 'घर जाने ' . (int) $r['go_days_before'] . ' दिन अघि' : 'शुभकामना मात्र' ?> · फर्कने <?= (int) $r['back_days_after'] ?> दिन पछि · <?= $e($r['region']) ?><?= (string) $r['note'] !== '' ? ' · ' . $e($r['note']) : '' ?></small>
      </div>
      <span class="fc-tag <?= $ver ? 'ok' : 'no' ?>"><?= $ver ? '✔ पक्का' : 'पात्रो हेरेर पक्का गर्नुहोस्' ?></span>
      <?php if ($mayAct): ?>
      <div class="fc-act">
        <?php if (!$ver && $ad !== ''): ?><form method="post"><?= $csrf ?><input type="hidden" name="action" value="verify"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="btn" type="submit">✔ पक्का</button></form><?php endif; ?>
        <?php if ($ver): ?><form method="post"><?= $csrf ?><input type="hidden" name="action" value="unverify"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="btn ghost" type="submit">✖ फेरि जाँच्ने</button></form><?php endif; ?>
        <a class="btn ghost" href="?edit=<?= (int) $r['id'] ?>#fc-edit">बदल्ने</a>
        <form method="post" onsubmit="return confirm('यो row हटाउने? · Remove this row?')"><?= $csrf ?><input type="hidden" name="action" value="remove"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="btn ghost" type="submit">हटाउने</button></form>
      </div>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
  </div>
  <?php if ($mayAct && $ready && $legacyN > 0): ?>
    <form method="post" style="margin-top:10px"><?= $csrf ?><input type="hidden" name="action" value="import"><button class="btn ghost" type="submit">⬇ पुरानो सूचीका <?= (int) $legacyN ?> मिति ल्याउने (जाँच्न बाँकी)</button></form>
  <?php endif; ?>
</div>

<?php if ($mayAct && $ready):
    $f = $editRow ?? ['id' => 0, 'name_ne' => '', 'name_hi' => '', 'name_en' => '', 'ad_date' => '', 'region' => 'all', 'go_days_before' => 20, 'back_days_after' => 14, 'verified' => 0, 'note' => Festivals::NOTE_CHECK];
?>
<div class="panel" id="fc-edit">
  <h2><?= $editRow ? '✏️ बदल्ने · Edit' : '➕ नयाँ चाड · Add' ?></h2>
  <form method="post"><?= $csrf ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int) $f['id'] ?>">
    <div class="fc-form">
      <label>नेपाली नाम *<input name="name_ne" maxlength="80" required value="<?= $e($f['name_ne']) ?>"></label>
      <label>हिन्दी नाम<input name="name_hi" maxlength="80" value="<?= $e($f['name_hi']) ?>"></label>
      <label>English name<input name="name_en" maxlength="80" value="<?= $e($f['name_en']) ?>"></label>
      <label>AD मिति<input type="date" name="ad_date" value="<?= $e($f['ad_date'] ?? '') ?>"></label>
      <label>वा BS मिति (2084-06-23)<input name="bs_date" maxlength="20" placeholder="२०८४-०६-२३" value=""></label>
      <label>क्षेत्र · Region<select name="region">
        <?php foreach (['all' => 'दुवै · All', 'NP' => 'नेपाल', 'IN' => 'भारत'] as $k => $lab): ?><option value="<?= $k ?>" <?= $f['region'] === $k ? 'selected' : '' ?>><?= $e($lab) ?></option><?php endforeach; ?>
      </select></label>
      <label>घर जाने: कति दिन अघि (0 = शुभकामना मात्र)<input type="number" name="go_days_before" min="0" max="60" value="<?= (int) $f['go_days_before'] ?>"></label>
      <label>फर्कने: कति दिन पछि<input type="number" name="back_days_after" min="0" max="60" value="<?= (int) $f['back_days_after'] ?>"></label>
      <label>नोट<input name="note" maxlength="255" value="<?= $e($f['note']) ?>"></label>
    </div>
    <label class="fc-check" style="margin:6px 0 10px"><input type="checkbox" name="verified" value="1" <?= (int) $f['verified'] === 1 ? 'checked' : '' ?>> ✔ मैले पात्रो हेरेर मिति पक्का गरें</label>
    <button class="btn" type="submit">सेभ · Save</button>
    <?php if ($editRow): ?><a class="btn ghost" href="festivals.php">रद्द · Cancel</a><?php endif; ?>
  </form>
</div>
<?php endif; ?>

<?php admin_footer(); ?>
