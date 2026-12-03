<?php
/**
 * =====================================================================
 *  admin/modules.php — सेवा मोड्युल · Service modules (3 Dec 2026, mod1).
 *
 *  Super-admin / manager: open or close a module (parcel / tour / truck;
 *  bus is shown for information only - the bus engine never reads it).
 *  Super-admin only: the parcel rates and the customs / permit /
 *  prohibited-items text (parcel_terms_ne / parcel_terms_en) - the owner's
 *  own words; nothing is pre-written here. Empty = the parcel order flow
 *  refuses and the app shows "coming soon".
 *
 *  Whole page read-only while modules_on is OFF (Easy settings). Every
 *  change is audited (module.toggle, settings.parcel).
 * =====================================================================
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/servicemodules.php';

$admin = admin_boot('settings.manage');
$role  = (string) ($admin['role'] ?? '');
if (!in_array($role, ['superadmin', 'manager'], true)) {
    http_response_code(403);
    exit('यो पृष्ठ सुपर-एडमिन / म्यानेजरको मात्र हो · Super-admin or manager only.');
}
$isSuper = $role === 'superadmin';
$e       = static fn($v): string => Security::e((string) $v);
$ready   = ServiceModules::ready();
$on      = ServiceModules::engineOn();
$flash   = [];

$rateKeys = [
    'parcel_rate_base_inr'    => ['प्रति पार्सल शुल्क (₹) · Fixed charge per parcel (INR)', false],
    'parcel_rate_per_kg_inr'  => ['प्रति kg (₹) · Per chargeable kg (INR)', true],
    'parcel_rate_vol_divisor' => ['नाप भाग (cm³ प्रति kg) · Size divisor (cm³ per kg, 5000 usual)', false],
    'parcel_rate_max_kg'      => ['बढीमा kg · Heaviest parcel (kg, empty = no limit)', false],
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $act = (string) ($_POST['act'] ?? '');
    if (!Security::verifyCsrf()) {
        $flash[] = ['bad', 'Session expired — फेरि खोल्नुहोस् · please reload.'];
    } elseif (!$ready || !$on) {
        $flash[] = ['bad', 'मोड्युल बन्द छ (modules_on = 0) · The module engine is switched off.'];
    } else {
        try {
            if ($act === 'toggle') {
                $code = (string) ($_POST['code'] ?? '');
                $want = (string) ($_POST['to'] ?? '') === '1';
                if ($code === 'bus') {
                    throw new ModuleError('FORBIDDEN', 'बस यहाँबाट बदलिँदैन (जानकारी मात्र) · Bus is not changed here (information only).');
                }
                if ($code === 'parcel' && $want && (ServiceModules::parcelRates() === null || ServiceModules::parcelTerms() === null)) {
                    $flash[] = ['warn', 'पार्सल खुल्यो तर दर / नियम नभएसम्म ग्राहकले "छिट्टै आउँदैछ" देख्छन् · Parcel is open, but customers see "coming soon" until the rates and terms are filled.'];
                }
                $r = ServiceModules::setEnabled($code, $want);
                $flash[] = ['ok', $r['changed'] ? ($code . ($want ? ' खुल्यो · opened' : ' बन्द भयो · closed')) : 'केही बदलिएन · Nothing changed.'];
            } elseif ($act === 'parcel_settings') {
                if (!$isSuper) {
                    throw new ModuleError('FORBIDDEN', 'दर र नियम सुपर-एडमिन (मालिक) ले मात्र राख्ने · Only the super-admin (owner) sets rates and terms.');
                }
                $new = [];
                foreach ($rateKeys as $k => [$label, $positive]) {
                    $v = trim((string) ($_POST[$k] ?? ''));
                    if ($v !== '' && (!is_numeric($v) || (float) $v < 0 || ($positive && (float) $v <= 0) || (float) $v > 1000000)) {
                        throw new ModuleError('VALIDATION', $label . ': अङ्क मिलेन · not a valid number.');
                    }
                    $new[$k] = $v;
                }
                $new['parcel_terms_ne'] = Security::clean((string) ($_POST['parcel_terms_ne'] ?? ''), 8000);
                $new['parcel_terms_en'] = Security::clean((string) ($_POST['parcel_terms_en'] ?? ''), 8000);
                $old = [];
                $changed = 0;
                foreach ($new as $k => $v) {
                    $old[$k] = Settings::getString($k, '');
                    if ($old[$k] !== $v) {
                        Settings::set($k, $v, 'string', 'modules', false);
                        $changed++;
                    }
                }
                if ($changed > 0) {
                    Settings::flush();
                    Logger::audit('settings.parcel', 'settings', 'parcel', $old, $new, 'Parcel rates / terms saved (' . $changed . ' changed)');
                }
                $flash[] = ['ok', $changed > 0 ? 'सुरक्षित भयो · Saved.' : 'केही बदलिएन · Nothing changed.'];
            }
        } catch (ModuleError $ex) {
            $flash[] = ['bad', $ex->getMessage()];
        } catch (Throwable $ex) {
            Logger::exception($ex, 'admin');
            $flash[] = ['bad', 'त्रुटि · Error: ' . $ex->getMessage()];
        }
    }
}

$mods  = ServiceModules::all();
$rates = ServiceModules::parcelRates();
$terms = ServiceModules::parcelTerms();
$state = $ready ? ServiceModules::parcelState() : 'closed';

admin_header('सेवा मोड्युल · Service modules', 'modules');
?>
<style>
.md-grid{display:grid;gap:14px;max-width:900px}
.md-card{background:var(--surface,#fff);border:1px solid var(--line);border-radius:14px;padding:14px 16px}
.md-card h2{margin:0 0 6px;font-size:16px}.md-card p.hint{margin:0 0 10px;color:var(--muted);font-size:12.5px}
.md-flash{padding:9px 12px;border-radius:10px}.md-flash.ok{background:#e9f8ee;color:#0a7c2f}.md-flash.bad{background:#fdecec;color:#b3261e}.md-flash.warn{background:#fff4e5;color:#9a5b00}
.md-row{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;border-bottom:1px solid var(--line);padding:10px 0}
.md-row:last-child{border-bottom:0}.md-row form{margin:0}.md-row .btn{min-height:44px}
.md-pill{display:inline-block;border-radius:999px;padding:2px 10px;font-size:12px;font-weight:700;background:#eef2ff;color:#3730a3}
.md-pill.on{background:#e9f8ee;color:#0a7c2f}.md-pill.off{background:#f3f4f6;color:#4b5563}.md-pill.soon{background:#fff4e5;color:#9a5b00}
.md-f{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px}
.md-f label{font-size:12px;color:var(--muted)}.md-f input,.md-card textarea{display:block;width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid var(--line);border-radius:9px;min-height:44px;font:inherit}
.md-card textarea{min-height:140px}
</style>
<div class="md-grid">
  <?php foreach ($flash as [$t, $m]): ?><div class="md-flash <?= $e($t) ?>"><?= $e($m) ?></div><?php endforeach; ?>
  <?php if (!$ready): ?>
    <div class="md-flash bad">तालिका अझै बनेको छैन · Run database/upgrade-2026-12-03-mod1-modules-orders.sql first.</div>
  <?php elseif (!$on): ?>
    <div class="md-flash bad">मोड्युल बन्द छ (modules_on = 0) · The module engine is off — turn it on in <a href="easy-settings.php">Easy settings</a> first. This page is read-only until then.</div>
  <?php endif; ?>

  <div class="md-card">
    <h2>🧩 सेवा मोड्युल · Service modules</h2>
    <p class="hint">खोल्दा ग्राहकले एपमा देख्छन्। बस यहाँबाट कहिल्यै बन्द हुँदैन (जानकारी मात्र) · Opening a module shows it in the apps. Bus is shown for information only — bus booking never reads this.</p>
    <?php foreach ($mods as $m): $code = (string) $m['code']; $en = (int) $m['enabled'] === 1; ?>
      <div class="md-row">
        <div><b><?= $e($m['name_ne'] . ' · ' . $m['name']) ?></b>
          <?php if ($code === 'parcel' && $en && $state === 'coming_soon'): ?><span class="md-pill soon">छिट्टै आउँदैछ · coming soon</span>
          <?php else: ?><span class="md-pill <?= $en ? 'on' : 'off' ?>"><?= $en ? 'खुला · open' : 'बन्द · closed' ?></span><?php endif; ?>
        </div>
        <?php if ($code !== 'bus' && $ready && $on): ?>
          <form method="post"><?= Security::csrfField() ?><input type="hidden" name="act" value="toggle"><input type="hidden" name="code" value="<?= $e($code) ?>"><input type="hidden" name="to" value="<?= $en ? '0' : '1' ?>">
            <button class="btn <?= $en ? 'ghost' : 'btn-orange' ?>" type="submit"><?= $en ? 'बन्द गर्नुहोस् · Close' : 'खोल्नुहोस् · Open' ?></button></form>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>

  <form method="post" class="md-card">
    <?= Security::csrfField() ?><input type="hidden" name="act" value="parcel_settings">
    <h2>📦 पार्सल (पसलदेखि नेपाल) · Parcel shop-to-Nepal</h2>
    <p class="hint">मूल्य = प्रति पार्सल शुल्क + प्रति kg × kg (तौल वा नाप/भाग मध्ये ठूलो, ०.५ kg मा माथि)। रू = ₹ × npr_per_inr।
      Price = fixed + per kg × chargeable kg (the larger of weight and size ÷ divisor, rounded up to 0.5 kg). NPR = INR × npr_per_inr.
      <?= $rates === null ? '<b>दर राखिएको छैन · Rates not set.</b>' : '' ?></p>
    <div class="md-f">
      <?php foreach ($rateKeys as $k => [$label]): ?>
        <label><?= $e($label) ?><input name="<?= $e($k) ?>" inputmode="decimal" value="<?= $e(Settings::getString($k, '')) ?>" <?= $isSuper && $on ? '' : 'readonly' ?>></label>
      <?php endforeach; ?>
    </div>
    <p class="hint" style="margin-top:12px">भन्सार / अनुमति / नपठाइने सामानका नियम — मालिकले आफैं लेख्ने। खाली = पार्सल अर्डर बन्द र "छिट्टै आउँदैछ"। <?= $terms === null ? '<b>नियम राखिएको छैन · Terms not set.</b>' : '' ?><br>
      Customs / permit / prohibited-items text — the owner's own words, both languages. Empty = parcel orders refused, "coming soon".</p>
    <label class="hint">नेपाली · Nepali<textarea name="parcel_terms_ne" <?= $isSuper && $on ? '' : 'readonly' ?>><?= $e(Settings::getString('parcel_terms_ne', '')) ?></textarea></label>
    <label class="hint">English<textarea name="parcel_terms_en" <?= $isSuper && $on ? '' : 'readonly' ?>><?= $e(Settings::getString('parcel_terms_en', '')) ?></textarea></label>
    <?php if ($isSuper && $on && $ready): ?>
      <p style="margin:10px 0 0"><button class="btn btn-orange" type="submit" style="min-height:44px">💾 सुरक्षित गर्नुहोस् · Save</button></p>
    <?php else: ?>
      <p class="hint">दर र नियम सुपर-एडमिन (मालिक) ले मात्र बदल्ने · Only the super-admin (owner) changes rates and terms.</p>
    <?php endif; ?>
  </form>

  <p class="hint"><a href="orders.php">📋 अर्डरहरू · Orders →</a></p>
</div>
<?php admin_footer(); ?>
