<?php
/**
 * admin/promo-strip.php — 📣 the app's home-screen offers / festival strip
 * (wc1 MK2, 2 Dec 2026).
 *
 * The office writes short lines (Nepali first, <= 90 characters each) with
 * start / end dates: a festival greeting, a notice, or a real offer that
 * points at a RUNNING auto-apply coupon (Admin → Offers). The amount line
 * is written by the server from that coupon, so a typed line may not hold
 * %, छुट, free, an amount, seat counts, countdowns or rush words
 * (PromoStrip::validate). push_ok lets the opt-in offer push (B7,
 * cron/promo-push.php) use the row; nothing sends while promo_push_on is off.
 *
 * Editing: coupons.edit (the manager's permission, as admin/offers.php).
 * The app switches (promo_strip_on, promo_prefs_on): super-admin only.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/promostrip.php';

$admin = admin_boot('payments.view');
if (Auth::isCounterAgent()) {
    admin_header('Offers strip', 'promo-strip');
    echo '<div class="flash bad">This is an office page.</div>';
    admin_footer();
    exit;
}
$canManage = Auth::isSuperadmin() || Auth::can('coupons.edit');
$isOwner   = Auth::isSuperadmin();
$e         = static fn ($v): string => Security::e((string) $v);
$flash     = null;
$errors    = [];
$form      = null;
const PS_SWITCHES = [
    'promo_strip_on' => ['📣 Strip on the app home', 'घरको पेजमा अफर / चाडपर्व पट्टी देखाउने'],
    'promo_prefs_on' => ['🔔 Offer-message choices card', 'ग्राहकले "अफर सूचना" आफैं छान्ने कार्ड (यात्रा सूचनाभन्दा अलग)'],
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $do = (string) ($_POST['do'] ?? '');
    if (!Security::verifyCsrf()) {
        $flash = ['bad', 'Session expired — please try again.'];
    } elseif ($do === 'switches') {
        if (!$isOwner) {
            $flash = ['bad', 'Only the owner (super-admin) can change these switches.'];
        } else {
            $changed = [];
            foreach (PS_SWITCHES as $k => $_) {
                $v = isset($_POST['sw'][$k]);
                if (Settings::getBool($k, false) !== $v) {
                    Settings::set($k, $v, 'bool', 'marketing', true);
                    $changed[$k] = $v ? 1 : 0;
                }
            }
            Settings::flush();
            if ($changed !== []) {
                Logger::audit('promo_strip.switches', 'settings', 'wc1', null, $changed, 'by admin #' . (int) $admin['id']);
            }
            $flash = ['ok', $changed === [] ? 'Nothing changed.' : 'Saved.'];
        }
    } elseif (!$canManage) {
        $flash = ['bad', 'Only a manager (coupons.edit) can change the strip.'];
    } elseif ($do === 'save') {
        $id = (int) ($_POST['id'] ?? 0);
        $row = PromoStrip::validate($_POST, $errors);
        if ($row === null) {
            $form = $_POST;
            $flash = ['bad', 'सेभ भएन — रातो लेखिएको ठाउँ हेर्नुहोस् · Not saved, see the red notes.'];
        } else {
            $old = $id > 0 ? Database::fetch('SELECT * FROM promo_items WHERE id = :i', ['i' => $id]) : null;
            $newId = PromoStrip::save($row, $old !== null ? $id : 0, (int) $admin['id']);
            Logger::audit($old !== null ? 'promo_strip.update' : 'promo_strip.create', 'promo_item', (string) $newId,
                $old !== null ? array_intersect_key($old, $row) : null, $row, 'admin/promo-strip.php');
            $flash = ['ok', 'सेभ भयो · Saved (#' . $newId . ').'];
        }
    } elseif ($do === 'toggle') {
        $id = (int) ($_POST['id'] ?? 0);
        $old = Database::fetch('SELECT id, is_active FROM promo_items WHERE id = :i', ['i' => $id]);
        if ($old !== null) {
            $on = (int) $old['is_active'] !== 1;
            PromoStrip::setActive($id, $on);
            Logger::audit('promo_strip.toggle', 'promo_item', (string) $id, ['is_active' => (int) $old['is_active']], ['is_active' => $on ? 1 : 0], 'admin/promo-strip.php');
            $flash = ['ok', $on ? 'फेरि खुला · Shown again.' : 'बन्द गरियो · Hidden.'];
        }
    }
}

$editId = (int) ($_GET['edit'] ?? ($form['id'] ?? 0));
if ($form === null && $editId > 0) {
    $form = Database::fetch('SELECT * FROM promo_items WHERE id = :i', ['i' => $editId]) ?? null;
}
$form = $form ?? ['kind' => 'festival', 'start_date' => todayISO(), 'end_date' => addDaysISO(todayISO(), 7), 'cta' => 'book', 'country' => 'all'];
$f = static fn (string $k): string => is_scalar($form[$k] ?? null) ? (string) $form[$k] : '';

$coupons = Database::fetchAll(
    "SELECT c.*, r.from_city AS r_from, r.to_city AS r_to FROM coupons c LEFT JOIN routes r ON r.id = c.route_id
      WHERE c.is_active = 1 AND c.auto_apply = 1 AND (c.valid_until IS NULL OR c.valid_until >= :d) ORDER BY c.id DESC LIMIT 50",
    ['d' => todayISO()]
);
/* The coupon's limits beside its name: the strip prints them too, so the
   office sees what customers will read (route / first booking / per person). */
$limits = static function (array $c): string {
    $l = [];
    if ($c['route_id'] !== null) {
        $l[] = trim((string) ($c['r_from'] ?? '?')) . '→' . trim((string) ($c['r_to'] ?? '?')) . ' मात्र';
    }
    if (!empty($c['first_booking_only']) || !empty($c['first_time'])) {
        $l[] = 'पहिलो बुकिङ मात्र';
    }
    if ((int) ($c['per_user_limit'] ?? 0) > 0) {
        $l[] = 'एक व्यक्ति ' . (int) $c['per_user_limit'] . ' पटक';
    }
    return $l === [] ? '' : ' · ⚠ ' . implode(', ', $l);
};
$list  = PromoStrip::all();
$today = todayISO();
$live  = PromoStrip::on() ? PromoStrip::active($today) : [];

/* B7's offer push preview, only when that build is deployed. */
$pushLine = null;
if (!class_exists('PromoPush') && is_file(INCLUDE_PATH . '/promopush.php')) {
    try {
        require_once INCLUDE_PATH . '/promopush.php';
    } catch (Throwable $ignored) {
    }
}
if (class_exists('PromoPush') && method_exists('PromoPush', 'preview')) {
    try {
        $p = PromoPush::preview();
        $pushLine = 'आज पुग्ने: ' . (int) ($p['reach'] ?? 0) . ' (WhatsApp पाएका ' . (int) ($p['removedWa'] ?? 0) . ' हटाइयो)';
    } catch (Throwable $ex) {
        $pushLine = 'Push preview: ' . $ex->getMessage();
    }
}

admin_header('📣 Offers strip', 'promo-strip');
?>
<style>
.ps-sec{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:14px 16px;margin:0 0 16px;min-width:0}
.ps-sec h3{margin:0 0 8px;font-size:15px}
.ps-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,240px),1fr));gap:10px}
.ps-form label{display:flex;flex-direction:column;gap:4px;font-size:13px;font-weight:600}
.ps-form input,.ps-form select{min-height:44px;width:100%}
.ps-form .wide{grid-column:1/-1}
.ps-err{color:#b91c1c;font-size:12px;font-weight:600}
.ps-rule{font-size:12.5px;padding:8px 10px;border-radius:10px;background:var(--ok-bg,#ecfdf5);margin:6px 0}
.ps-prev{max-width:360px;border-radius:14px;padding:10px 12px;background:linear-gradient(92deg,#FFF7E8,#FDEBD0);border:1px solid #F3D9B0;color:#6b3d05;font-size:13.5px;font-weight:700;line-height:1.4}
.ps-prev small{display:block;font-weight:600;opacity:.8;margin-top:3px}
.ps-tbl{width:100%;border-collapse:collapse;font-size:13px}
.ps-tbl td,.ps-tbl th{border-top:1px solid var(--line);padding:7px 4px;text-align:left;vertical-align:top;overflow-wrap:anywhere}
.ps-tbl tr.off td{opacity:.55}
.ps-sw label{display:flex;gap:10px;align-items:flex-start;border:1.5px solid var(--line);border-radius:12px;padding:10px 12px;font-size:13px;min-height:44px;margin:0 0 8px}
.ps-sw small{display:block;color:var(--mut);font-size:12px}
@media (max-width:640px){.ps-tbl .hide-sm{display:none}}
</style>

<?php if ($flash !== null): ?><div class="flash <?= $e($flash[0]) ?>"><?= $e($flash[1]) ?></div><?php endif; ?>

<p style="margin:0 0 12px;color:var(--mut);font-size:13px">
एपको घर पेजमा चाडपर्वको शुभकामना, सूचना र साँचो अफर — मिति अनुसार आफैं देखिन्छ र हराउँछ।
Greetings, notices and real offers on the app home, shown only between their dates.
</p>

<div class="ps-sec">
  <h3>🛡 नियम · Rules</h3>
  <div class="ps-rule">💸 छुट, %, free, रकम आफैं नलेख्नुहोस् — "अफर" मा चलिरहेको कुपन छान्नुहोस्, रकम सर्भरले कुपनबाटै लेख्छ। कुपन बन्द भए पट्टी पनि हराउँछ।</div>
  <div class="ps-rule">⏳ सिट संख्या, "आज मात्र", countdown वा हतार गराउने शब्द मिल्दैन। अन्तिम मिति BS मा "माघ ५ सम्म" जस्तो मात्र देखिन्छ।</div>
  <div class="ps-rule">🔢 अंक राख्दा साँचो भाडा, छुट्ने समय वा अफिस फोन मात्र। लिङ्क मिल्दैन। भुक्तानी पेजमा पट्टी कहिल्यै देखिँदैन।</div>
</div>

<form method="post" class="ps-sec ps-sw">
  <?= Security::csrfField() ?><input type="hidden" name="do" value="switches">
  <h3>🎛 Switches <?= $isOwner ? '' : '<small style="font-weight:400;color:var(--mut)">(view only — the owner changes these)</small>' ?></h3>
  <?php foreach (PS_SWITCHES as $k => $d): ?>
    <label><input type="checkbox" name="sw[<?= $e($k) ?>]" value="1" <?= Settings::getBool($k, false) ? 'checked' : '' ?> <?= $isOwner ? '' : 'disabled' ?>>
      <span><b><?= $e($d[0]) ?></b> <code><?= $e($k) ?></code><small><?= $e($d[1]) ?></small></span></label>
  <?php endforeach; ?>
  <?php if ($isOwner): ?><button class="btn" type="submit">💾 Save switches</button><?php endif; ?>
  <?php if ($pushLine !== null): ?><p style="margin:10px 0 0;font-size:13.5px"><b>📲 <?= $e($pushLine) ?></b></p><?php endif; ?>
  <?php if (is_file(__DIR__ . '/festivals.php')): ?><p style="margin:8px 0 0;font-size:13px"><a href="/admin/festivals.php">🪔 चाडपर्व पात्रो · Festival calendar</a></p><?php endif; ?>
</form>

<div class="ps-sec">
  <h3>📱 आज एपमा · Showing today <?= PromoStrip::on() ? '' : '<small style="font-weight:400;color:var(--mut)">(promo_strip_on is OFF — nothing shows)</small>' ?></h3>
  <?php if ($live === []): ?><p style="margin:0;color:var(--mut);font-size:13px">— केही छैन · nothing</p><?php endif; ?>
  <?php foreach ($live as $it): ?>
    <div class="ps-prev" style="margin:0 0 8px"><?= $e($it['text']['ne']) ?>
      <small><?= $e($it['sub']['ne'] ?? '') ?></small></div>
  <?php endforeach; ?>
</div>

<form method="post" class="ps-sec">
  <?= Security::csrfField() ?><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?= (int) ($form['id'] ?? 0) ?>">
  <h3><?= (int) ($form['id'] ?? 0) > 0 ? '✏️ Edit #' . (int) $form['id'] : '➕ नयाँ पट्टी · New line' ?></h3>
  <div class="ps-form">
    <label>प्रकार · Kind
      <select name="kind" <?= $canManage ? '' : 'disabled' ?>>
        <?php foreach (['festival' => '🪔 चाडपर्व · festival', 'notice' => '📢 सूचना · notice', 'offer' => '🏷 अफर · offer (needs a coupon)'] as $k => $l): ?>
          <option value="<?= $e($k) ?>" <?= $f('kind') === $k ? 'selected' : '' ?>><?= $e($l) ?></option>
        <?php endforeach; ?>
      </select></label>
    <label>चलिरहेको अफर · Running offer
      <select name="coupon_id">
        <option value="0">— छुट छैन · no discount —</option>
        <?php foreach ($coupons as $c): ?>
          <option value="<?= (int) $c['id'] ?>" <?= (int) $f('coupon_id') === (int) $c['id'] ? 'selected' : '' ?>><?= $e($c['code'] . ' · ' . ($c['title'] ?? '') . ' · ' . ($c['discount_type'] === 'percent' ? (float) $c['discount_value'] . '%' : '₹' . (float) $c['discount_value']) . ($c['valid_until'] ? ' · till ' . $c['valid_until'] : '') . $limits($c)) ?></option>
        <?php endforeach; ?>
      </select>
      <?php if (isset($errors['coupon_id'])): ?><span class="ps-err"><?= $e($errors['coupon_id']) ?></span><?php endif; ?></label>
    <?php foreach (['text_ne' => 'नेपाली पाठ (चाहिन्छ)', 'text_hi' => 'हिन्दी पाठ', 'text_en' => 'English text'] as $k => $l): ?>
      <label class="wide"><?= $e($l) ?> <small style="font-weight:400;color:var(--mut)">≤ <?= PromoStrip::TEXT_MAX ?></small>
        <input type="text" name="<?= $e($k) ?>" maxlength="<?= PromoStrip::TEXT_MAX ?>" value="<?= $e($f($k)) ?>" data-ps="<?= $e($k) ?>" <?= $k === 'text_ne' ? 'required' : '' ?>>
        <?php if (isset($errors[$k])): ?><span class="ps-err"><?= $e($errors[$k]) ?></span><?php endif; ?></label>
    <?php endforeach; ?>
    <label>सुरु · Start (AD)<input type="date" name="start_date" value="<?= $e($f('start_date')) ?>" required>
      <?php if (isset($errors['start_date'])): ?><span class="ps-err"><?= $e($errors['start_date']) ?></span><?php endif; ?></label>
    <label>अन्तिम · End (AD)<input type="date" name="end_date" value="<?= $e($f('end_date')) ?>" required>
      <small style="font-weight:400;color:var(--mut)"><?= $e(PromoStrip::bsLabel($f('end_date'))) ?></small>
      <?php if (isset($errors['end_date'])): ?><span class="ps-err"><?= $e($errors['end_date']) ?></span><?php endif; ?></label>
    <label>बटन · Button
      <select name="cta"><option value="book" <?= $f('cta') !== 'none' ? 'selected' : '' ?>>बुक गर्नुहोस् · Book</option><option value="none" <?= $f('cta') === 'none' ? 'selected' : '' ?>>कुनै छैन · none</option></select></label>
    <label>दिशा · Direction
      <select name="dir"><option value="">—</option><option value="go" <?= $f('dir') === 'go' ? 'selected' : '' ?>>गुजरात → नेपाल</option><option value="back" <?= $f('dir') === 'back' ? 'selected' : '' ?>>नेपाल → गुजरात</option></select></label>
    <label>सहर · Town (optional)<input type="text" name="town" maxlength="60" value="<?= $e($f('town')) ?>"></label>
    <label>देश · Who sees it
      <select name="country"><option value="all">सबै · all</option><option value="IN" <?= $f('country') === 'IN' ? 'selected' : '' ?>>India numbers</option><option value="NP" <?= $f('country') === 'NP' ? 'selected' : '' ?>>Nepal numbers</option></select></label>
    <label>क्रम · Sort<input type="number" name="sort" min="-999" max="999" value="<?= (int) $f('sort') ?>"></label>
    <label style="flex-direction:row;align-items:center;gap:8px"><input type="checkbox" name="push_ok" value="1" style="width:auto;min-height:0" <?= !empty($form['push_ok']) ? 'checked' : '' ?>>
      <span>📲 अफर सूचना (push) मा पनि पठाउन मिल्छ · allow in the opt-in offer push</span></label>
    <div class="wide"><small style="color:var(--mut)">३६० px पूर्वावलोकन · preview</small>
      <div class="ps-prev" id="psPrev"><?= $e($f('text_ne') !== '' ? $f('text_ne') : '…') ?></div></div>
  </div>
  <?php if ($canManage): ?><p style="margin:12px 0 0"><button class="btn" type="submit">💾 Save</button> <a class="btn ghost" href="/admin/promo-strip.php">✖ New / clear</a></p><?php endif; ?>
</form>

<div class="ps-sec">
  <h3>📋 सबै पट्टी · All lines</h3>
  <table class="ps-tbl">
    <tr><th>#</th><th>पाठ · Text</th><th class="hide-sm">मिति · Dates</th><th class="hide-sm">अफर</th><th></th></tr>
    <?php foreach ($list as $r): ?>
      <tr class="<?= (int) $r['is_active'] === 1 ? '' : 'off' ?>">
        <td><?= (int) $r['id'] ?><br><small><?= $e($r['kind']) ?></small></td>
        <td><?= $e($r['text_ne']) ?><?= (int) $r['push_ok'] === 1 ? ' <small>📲</small>' : '' ?><?= $r['text_hi'] !== '' ? '<br><small>' . $e($r['text_hi']) . '</small>' : '' ?></td>
        <td class="hide-sm"><?= $e($r['start_date']) ?> → <?= $e($r['end_date']) ?><br><small><?= $e(PromoStrip::bsLabel((string) $r['end_date'])) ?> सम्म</small></td>
        <td class="hide-sm"><?= $r['coupon_code'] !== null ? $e($r['coupon_code']) : '—' ?></td>
        <td style="white-space:nowrap">
          <?php if ($canManage): ?>
            <a class="btn ghost" href="?edit=<?= (int) $r['id'] ?>">✏️</a>
            <form method="post" style="display:inline"><?= Security::csrfField() ?><input type="hidden" name="do" value="toggle"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
              <button class="btn ghost" type="submit"><?= (int) $r['is_active'] === 1 ? '⏸ Hide' : '▶ Show' ?></button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if ($list === []): ?><tr><td colspan="5" style="color:var(--mut)">— अहिलेसम्म कुनै छैन · none yet</td></tr><?php endif; ?>
  </table>
</div>
<script>
(function () {
  var prev = document.getElementById('psPrev'), box = document.querySelector('[data-ps="text_ne"]');
  if (!prev || !box) return;
  box.addEventListener('input', function () { prev.textContent = box.value || '…'; });
})();
</script>
<?php admin_footer(); ?>
