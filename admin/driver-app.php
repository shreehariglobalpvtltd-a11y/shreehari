<?php
/**
 * admin/driver-app.php — the S Hari Driver Android app (25 Nov 2026, owner: "admin portal ma
 * rakhdeu"). Download button + a QR the driver scans from his own phone, install steps, how to
 * sign in (mobile or number + FirstName@2026 / PIN). The APK file is hand-placed in /downloads/
 * (not in git, like S-Hari-Manage.apk / S-Hari-Travel.apk).
 *
 * app1 W3 (1 Dec 2026): "App versions" card (Settings permission only) - the version, versionCode,
 * download link, sha256, notes and minimum versionCode of all three apps, read by the apps through
 * the public /api/app-version.php?app=driver|travel|manage.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/qr.php';
if (!defined('SHG_APP_VERSION_LIB')) {
    define('SHG_APP_VERSION_LIB', true);           // app1 W3: the AppVersions class only
}
require_once dirname(__DIR__) . '/api/app-version.php';

$admin = admin_boot('drivers.view');
$canVer = Auth::canManageSettings();
$verMsg = null;
if ($canVer && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string) ($_POST['action'] ?? '') === 'app_versions') {
    if (!Security::verifyCsrf()) {
        $verMsg = ['bad', 'समय सकियो, फेरि प्रयास गर्नुहोस् · Session expired — please try again.'];
    } else {
        $bad = [];
        $clean = [];
        foreach (AppVersions::APPS as $k => $_) {
            [$v, $errs] = AppVersions::clean((array) ($_POST['v'][$k] ?? []));
            foreach ($errs as $x) {
                $bad[] = AppVersions::APPS[$k][0] . ' — ' . $x;
            }
            $clean[$k] = $v;
        }
        if ($bad === []) {
            $n = 0;
            foreach ($clean as $k => $v) {
                $n += AppVersions::save($k, $v) ? 1 : 0;
            }
            Logger::audit('apps.versions', 'settings', 'apps', null, ['changed' => $n], 'app versions saved by admin #' . (int) $admin['id']);
            $verMsg = ['ok', 'सेभ भयो · Saved (' . $n . ').'];
        } else {
            $verMsg = ['bad', implode(' · ', $bad)];
        }
    }
}
$e     = static fn($v): string => Security::e((string) ($v ?? ''));
$file  = 'S-Hari-Driver.apk';
$path  = ROOT_PATH . '/downloads/' . $file;
$have  = is_file($path);
$url   = 'https://www.shreehariglobal.in/downloads/' . $file;
$size  = $have ? round(filesize($path) / 1024) . ' KB' : '';
$when  = $have ? date('d M Y', (int) filemtime($path)) : '';
$qr    = '';
try { $qr = QrCode::dataUri($url, 6, 2); } catch (Throwable) {}

admin_header('Driver app · चालक App', 'driver-app.php');
?>
<div class="wrap" style="max-width:760px">
  <h1 style="margin:0 0 6px">🚌 S Hari Driver — चालक / कन्डक्टर App</h1>
  <p class="muted" style="margin:0 0 14px">बसको लाइभ लोकेसन (GPS), लाइभ नक्सा, अर्को स्टप, यात्रु सूची, SOS, आराम — चालक र कन्डक्टर दुवैका लागि एउटै app।</p>
  <?php if (!$have): ?>
    <p style="padding:10px 12px;border-radius:10px;background:#fdecec;color:#9b1c1c;font-weight:700">APK अहिले server मा छैन · The APK file is not on the server yet.</p>
  <?php else: ?>
  <div style="display:flex;flex-wrap:wrap;gap:18px;align-items:center;background:#fff;border-radius:16px;padding:16px;box-shadow:0 2px 10px rgba(10,30,80,.08)">
    <?php if ($qr !== ''): ?><img src="<?= $e($qr) ?>" alt="Download QR" width="180" height="180" style="border-radius:10px"><?php endif; ?>
    <div style="flex:1;min-width:220px">
      <p style="margin:0 0 6px;font-weight:700">चालकको फोनले यो QR स्क्यान गर्नुहोस्, वा तलको बटन थिच्नुहोस्।</p>
      <a class="btn" href="/downloads/<?= $e($file) ?>" download="<?= $e($file) ?>" type="application/vnd.android.package-archive" style="display:inline-flex;align-items:center;min-height:48px;padding:0 18px;font-size:16px">⬇ S Hari Driver डाउनलोड (<?= $e($size) ?>)</a>
      <p class="muted" style="margin:8px 0 0;font-size:12.5px">अपडेट: <?= $e($when) ?> · Android 7+ · <a href="<?= $e($url) ?>"><?= $e($url) ?></a></p>
    </div>
  </div>
  <?php endif; ?>

  <h2 style="font-size:16px;margin:20px 0 6px">Install र लगइन</h2>
  <ol style="line-height:1.7;margin:0 0 0 18px">
    <li>APK download गरेर खोल्नुहोस् → "Unknown apps / अज्ञात app install" अनुमति दिनुहोस् → Install।</li>
    <li>App खुल्दा लोकेसन र सूचनाको अनुमति माग्छ — दुवै <b>Allow</b>।</li>
    <li>लगइन: <b>मोबाइल नम्बर वा चालक नम्बर</b> + <b>पासवर्ड</b> (सुरुमा आफ्नो पहिलो नाम@2026, जस्तै Ram@2026) वा कार्यालयले दिएको PIN। <a href="login-reset.php">सजिलो लगइन / रिसेट</a></li>
    <li>"▶ यात्रा सुरु" थिच्नुहोस् — त्यसपछि स्क्रिन बन्द गरे पनि लोकेसन जान्छ। 🔋 बटनबाट ब्याट्री सेटिङमा "Don't optimise" राख्नुहोस्।</li>
    <li>नाम वा नम्बर Admin → <a href="drivers.php">Drivers &amp; Bus Crew</a> मा हुनुपर्छ (role: driver / co-driver / conductor)।</li>
  </ol>

  <?php if ($canVer): ?>
  <section id="appVersions" style="margin-top:22px;background:var(--card,#fff);border:1px solid var(--line,#d9e0ee);border-radius:16px;padding:14px">
    <h2 style="font-size:16px;margin:0 0 4px">📦 App संस्करण · App versions</h2>
    <p class="muted" style="margin:0 0 10px;font-size:13px">नयाँ APK राखेपछि यहाँ संस्करण बदल्नुहोस् — app ले <code>/api/app-version.php?app=…</code> बाट हेरेर अपडेट देखाउँछ। Min versionCode भन्दा पुरानो app लाई अपडेट अनिवार्य। · After placing a new APK, update its row; the apps read it from /api/app-version.php.</p>
    <?php if ($verMsg !== null): ?><div class="flash <?= $e($verMsg[0]) ?>" role="status"><?= $e($verMsg[1]) ?></div><?php endif; ?>
    <form method="post" data-no-guard>
      <?= Security::csrfField() ?><input type="hidden" name="action" value="app_versions">
      <?php foreach (AppVersions::APPS as $k => [$en, $ne]): $v = AppVersions::get($k); ?>
      <fieldset style="border:1px solid var(--line,#d9e0ee);border-radius:12px;padding:10px 12px;margin:0 0 10px;min-width:0">
        <legend style="font-weight:800;padding:0 6px"><?= $e($en) ?> <span class="muted" style="font-weight:500">· <?= $e($ne) ?></span></legend>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:8px">
          <label style="font-size:13px;font-weight:700">संस्करण · Version<input name="v[<?= $e($k) ?>][version]" value="<?= $e($v['version']) ?>" placeholder="1.6.0" inputmode="decimal" style="width:100%;min-height:44px"></label>
          <label style="font-size:13px;font-weight:700">versionCode<input name="v[<?= $e($k) ?>][code]" value="<?= (int) $v['versionCode'] ?>" inputmode="numeric" style="width:100%;min-height:44px"></label>
          <label style="font-size:13px;font-weight:700">Min versionCode<input name="v[<?= $e($k) ?>][min_code]" value="<?= (int) $v['minVersionCode'] ?>" inputmode="numeric" style="width:100%;min-height:44px"></label>
        </div>
        <label style="display:block;font-size:13px;font-weight:700;margin-top:8px">डाउनलोड लिङ्क · Download link<input name="v[<?= $e($k) ?>][url]" value="<?= $e(Settings::getString('app_ver_' . $k . '_url', '')) ?>" placeholder="/downloads/….apk" style="width:100%;min-height:44px"></label>
        <label style="display:block;font-size:13px;font-weight:700;margin-top:8px">SHA-256<input name="v[<?= $e($k) ?>][sha256]" value="<?= $e($v['sha256']) ?>" maxlength="64" spellcheck="false" style="width:100%;min-height:44px;font-family:monospace;font-size:12px"></label>
        <label style="display:block;font-size:13px;font-weight:700;margin-top:8px">के नयाँ · Notes<textarea name="v[<?= $e($k) ?>][notes]" rows="2" maxlength="500" style="width:100%"><?= $e($v['notes']) ?></textarea></label>
        <?php if ($v['updatedAt'] !== ''): ?><p class="muted" style="margin:6px 0 0;font-size:12px">अपडेट · Updated <?= $e($v['updatedAt']) ?></p><?php endif; ?>
      </fieldset>
      <?php endforeach; ?>
      <button class="btn ok" type="submit" style="min-height:48px">💾 सेभ · Save</button>
    </form>
  </section>
  <?php endif; ?>
</div>
<?php
admin_footer();
