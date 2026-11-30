<?php
/**
 * admin/my-desk.php — a counter keeps its own desk's contact details (4 Oct 2026).
 *
 * Owner: "jati bela ni update garna milos admin ra user counter wala le".
 * The clerk at a desk may change what the PASSENGER reads about that desk -
 * phone, opening hours, address, map link - and nothing else: the desk's
 * money, company, payment methods and the run it sells stay with the office
 * (Admin -> Counters & collection). Every change is an audit row (old -> new).
 *
 * Who: anyone signed in with bookings.view who has been put on a desk (Staff
 * & Approvals). The office (reports.view) may also pick any desk here.
 *
 * crew1 (owner 30 Nov 2026: "har office ko photo Ahmedabad jasto"): the clerk
 * can also take the desk's OFFICE PHOTO straight from the phone camera (or
 * pick one from the gallery). The phone shrinks it to <= 1600 px JPEG before
 * upload; the server re-encodes it (ContentPages::saveUpload, EXIF turned
 * upright) and deletes the photo it replaced. Audited like the other fields.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('bookings.view');
$me    = (int) ($admin['id'] ?? 0);
$e     = static fn($v): string => Security::e((string) $v);
$flash = null;

$isOffice = Auth::isSuperadmin() || Auth::can('reports.view');
$myCode   = CounterDesk::forAdmin($me)['code'];
$code     = $myCode;
if ($isOffice && isset($_REQUEST['desk'])) {
    $pick = mb_strtoupper(Security::clean((string) $_REQUEST['desk'], 16));
    if (CounterDesk::get($pick) !== null) {
        $code = $pick;
    }
}
$desk  = $code !== '' ? CounterDesk::get($code) : null;
$ready = CounterDesk::hasTable() && CounterDesk::hasColumn('counter_locations', 'hours');
// crew1 (30 Nov): the office photo box, once the column is there (database/upgrade-2026-11-25-wx5-office-photo.sql)
$photoReady = $ready && CounterDesk::hasColumn('counter_locations', 'office_photo');

if ($desk !== null && $ready && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Security::verifyCsrf()) {
        $flash = ['bad', 'Session expired — please try again. / फेरि प्रयास गर्नुहोस्।'];
    } else {
        $newOff = '';
        try {
            $before = $desk;
            /* crew1 (30 Nov): the office photo - the camera box or the gallery box, whichever
               carries a file. A bad photo never drops the contact save; the flash says why. */
            $photoWarn = '';
            $photoKey  = [];
            if ($photoReady) {
                foreach (['office_photo_cam', 'office_photo'] as $fk) {
                    $up  = $_FILES[$fk] ?? null;
                    $err = is_array($up) ? (int) ($up['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
                    if ($err === UPLOAD_ERR_NO_FILE) {
                        continue;
                    }
                    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                        $photoWarn = 'फोटो धेरै ठूलो भयो · Photo too big - try again (the phone shrinks it when the page is fully loaded).';
                        break;
                    }
                    try {
                        require_once INCLUDE_PATH . '/contentpages.php';
                        $newOff   = ContentPages::saveUpload($up, 'locations', 'office-' . strtolower($code));
                        $photoKey = ['office_photo' => $newOff];
                    } catch (Throwable $photoErr) {
                        $photoWarn = 'फोटो राख्न सकिएन · Photo not saved: ' . $photoErr->getMessage();
                    }
                    break;
                }
            }
            /* Only the four contact fields (+ the office photo); every other column is passed
               back exactly as it is, so a clerk cannot move money or company. */
            CounterDesk::save(array_merge($desk, [
                'phone'   => $_POST['phone'] ?? '',
                'hours'   => $_POST['hours'] ?? '',
                'address' => $_POST['address'] ?? '',
                'map_url' => $_POST['map_url'] ?? '',
                'is_active' => (int) $desk['is_active'],
            ], $photoKey));
            $after = CounterDesk::get($code) ?? [];
            $pick  = static fn(array $d): array => array_intersect_key($d, array_flip(['phone', 'hours', 'address', 'map_url', 'office_photo']));
            Logger::audit('counter.contact', 'counter_location', $code, $pick($before), $pick($after),
                'desk contact edited by admin #' . $me . ($code === $myCode ? ' (own desk)' : '') . ($newOff !== '' ? ' + office photo' : ''));
            if ($newOff !== '') {
                // the photo it replaced is not needed any more (only an uploads/locations/office-* file)
                CounterDesk::dropOldOfficePhoto((string) ($before['office_photo'] ?? ''), $newOff);
            }
            $desk  = $after;
            $flash = $photoWarn !== ''
                ? ['bad', 'Saved, but: ' . $photoWarn]
                : ['ok', 'Saved. Tickets cut at ' . $code . ' print the new details. / सेभ भयो।' . ($newOff !== '' ? ' 📷 फोटो राखियो · Office photo saved.' : '')];
        } catch (Throwable $ex) {
            if ($newOff !== '' && str_starts_with($newOff, 'uploads/locations/')) {
                @unlink(rtrim(defined('UPLOAD_PATH') ? UPLOAD_PATH : ROOT_PATH . '/uploads', '/\\') . '/locations/' . basename($newOff));
            }
            $flash = ['bad', $ex->getMessage()];
        }
    }
}

admin_header('My desk', 'my-desk');
?>
<style>
.md-card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:16px 18px;max-width:640px}
.md-f{display:flex;flex-direction:column;gap:4px;margin-bottom:12px;font-size:12.5px;font-weight:700;color:var(--mut)}
.md-f input,.md-f textarea{padding:10px 12px;border:1px solid var(--line);border-radius:10px;font-size:15px;font-weight:400;background:var(--card);color:var(--ink);min-height:46px;width:100%;box-sizing:border-box}
.md-facts{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 14px}
.md-facts span{font-size:12.5px;font-weight:700;padding:4px 10px;border-radius:999px;background:var(--bg,#F4F6FB);border:1px solid var(--line)}
/* crew1 (30 Nov): office photo from the phone */
.md-ph{margin:0 0 14px;padding:12px;border:1px dashed var(--line);border-radius:12px}
.md-ph b{display:block;margin:0 0 8px;font-size:13.5px}
.md-ph img{display:block;width:100%;max-width:420px;aspect-ratio:16/9;object-fit:cover;border-radius:10px;margin:0 0 10px;background:var(--bg,#F4F6FB)}
.md-ph-btns{display:flex;flex-wrap:wrap;gap:8px}
.md-ph-btns label{display:inline-flex;align-items:center;gap:6px;min-height:46px;padding:0 16px;border-radius:999px;font-size:14px;font-weight:800;cursor:pointer;border:1.5px solid var(--line);background:var(--card);color:var(--ink)}
.md-ph-btns label.cam{color:#fff;background:#0a2a8f;border-color:#0a2a8f}
.md-ph-btns input{position:absolute;width:1px;height:1px;opacity:0;pointer-events:none}
.md-ph small{display:block;margin-top:6px;color:var(--mut);font-size:12px}
</style>

<?php if ($flash !== null): ?><div class="flash <?= $e($flash[0]) ?>"><?= $e($flash[1]) ?></div><?php endif; ?>

<?php if ($isOffice && CounterDesk::all() !== []): ?>
<form method="get" class="toolbar" style="margin-bottom:12px">
  <label style="font-size:12px;font-weight:700">Desk
    <select name="desk" onchange="this.form.submit()">
      <?php if ($code === ''): ?><option value="">— choose —</option><?php endif; ?>
      <?php foreach (CounterDesk::all() as $c => $d): ?>
        <option value="<?= $e($c) ?>" <?= $c === $code ? 'selected' : '' ?>><?= CounterDesk::flag((string) $d['country']) ?> <?= $e($c . ' · ' . $d['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
</form>
<?php endif; ?>

<?php if (!$ready): ?>
  <div class="flash bad">The desk table is not ready on this database yet.</div>
<?php elseif ($desk === null): ?>
  <div class="md-card">
    <b>You are not on a desk yet.</b>
    <p class="muted" style="margin:6px 0 0">Ask the office to put you on one in Staff &amp; Approvals. · काउन्टर तोकिएको छैन — कार्यालयलाई भन्नुहोस्।</p>
  </div>
<?php else: ?>
  <div class="md-card">
    <h2 style="margin:0 0 6px;font-size:18px"><?= Brand::flagFor((string) $desk['country'], 18, true) ?> <?= $e($desk['name']) ?> <span class="muted" style="font-size:13px">(<?= $e($desk['code']) ?>)</span></h2>
    <div class="md-facts">
      <span><?= $desk['currency'] === 'NPR' ? 'रू NPR' : '₹ INR' ?></span>
      <span><?= $desk['entity'] === 'NP' ? 'Nepal company' : 'India company' ?></span>
      <?php $m = CounterDesk::allowedMethods((string) $desk['code']); ?>
      <span><?= $e($m === null ? 'all payment methods' : strtoupper(implode(' / ', $m)) . ' only') ?></span>
    </div>
    <p class="muted" style="margin:0 0 14px;font-size:13px">These print on tickets cut at this desk and on its page. Leave a box empty and it is simply not printed.
      Money, company and payment methods are set by the office.</p>
    <form method="post" data-no-guard<?= $photoReady ? ' enctype="multipart/form-data"' : '' ?>>
      <?= Security::csrfField() ?>
      <?php if ($code !== $myCode): ?><input type="hidden" name="desk" value="<?= $e($code) ?>"><?php endif; ?>
      <label class="md-f">Desk phone · फोन
        <input type="tel" name="phone" maxlength="40" value="<?= $e($desk['phone'] ?? '') ?>" placeholder="<?= $desk['country'] === 'NP' ? '+977 …' : '+91 …' ?>"></label>
      <label class="md-f">Opening hours · खुल्ने समय <?= $desk['country'] === 'NP' ? '(NPT)' : '(IST)' ?>
        <input type="text" name="hours" maxlength="120" value="<?= $e($desk['hours'] ?? '') ?>" placeholder="e.g. 8:00 AM – 7:00 PM, every day"></label>
      <label class="md-f">Address · ठेगाना
        <input type="text" name="address" maxlength="190" value="<?= $e($desk['address'] ?? '') ?>" placeholder="street, landmark, town"></label>
      <label class="md-f">Map link · नक्सा (Google Maps)
        <input type="url" name="map_url" maxlength="255" value="<?= $e($desk['map_url'] ?? '') ?>" placeholder="https://maps.app.goo.gl/…"></label>
      <?php if ($photoReady):
          $curPh = CounterDesk::cleanPhotoPath((string) ($desk['office_photo'] ?? '')); ?>
      <!-- crew1 (owner 30 Nov 2026): the office photo straight from the phone - shown on top of this office's card -->
      <div class="md-ph">
        <b>📷 कार्यालयको फोटो · Office photo (building / signboard)</b>
        <img id="mdPhPrev" src="<?= $curPh !== '' ? '/' . $e($curPh) : '' ?>" alt="" <?= $curPh === '' ? 'hidden' : '' ?>>
        <div class="md-ph-btns">
          <label class="cam">📷 फोटो खिच्नुहोस् · Take photo
            <input type="file" name="office_photo_cam" accept="image/jpeg,image/png,image/webp" capture="environment" data-shrink></label>
          <label>🖼️ Gallery
            <input type="file" name="office_photo" accept="image/jpeg,image/png,image/webp" data-shrink></label>
        </div>
        <small id="mdPhNote">बाहिरबाट, साइनबोर्ड देखिने गरी खिच्नुहोस्। त्यसपछि Save थिच्नुहोस्। · Take it from outside with the signboard, then press Save.</small>
      </div>
      <?php endif; ?>
      <button class="btn ok" type="submit">💾 Save · सेभ गर्नुहोस्</button>
    </form>
    <?php if ($photoReady): ?>
    <script>
    /* crew1 (30 Nov 2026): shrink the chosen photo on the phone (<= 1600 px JPEG, the browser turns it upright)
       so it uploads fast on mobile data; anything fails = the original file is sent as it is. */
    (function () {
      var prev = document.getElementById('mdPhPrev'), note = document.getElementById('mdPhNote');
      var ins = document.querySelectorAll('input[data-shrink]');
      function shrink(inp) {
        var f = inp.files && inp.files[0]; if (!f || !/^image\//.test(f.type)) return;
        for (var i = 0; i < ins.length; i++) if (ins[i] !== inp) { try { ins[i].value = ''; } catch (e) {} }   // one photo per save
        var url = URL.createObjectURL(f);
        if (prev) { prev.src = url; prev.hidden = false; }
        if (note) note.textContent = '✅ ' + f.name + ' - Save थिच्नुहोस् · press Save';
        var img = new Image();
        img.onload = function () {
          try {
            var w = img.naturalWidth, h = img.naturalHeight, k = Math.min(1, 1600 / Math.max(w, h, 1));
            if (k >= 1 && f.type === 'image/jpeg' && f.size < 1.5 * 1048576) return;   // already small
            var c = document.createElement('canvas'); c.width = Math.round(w * k); c.height = Math.round(h * k);
            c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
            c.toBlob(function (b) {
              if (!b || typeof DataTransfer === 'undefined') return;
              try {
                var dt = new DataTransfer();
                dt.items.add(new File([b], 'office.jpg', { type: 'image/jpeg' }));
                inp.files = dt.files;
              } catch (e) {}
            }, 'image/jpeg', 0.85);
          } catch (e) {}
        };
        img.src = url;
      }
      for (var i = 0; i < ins.length; i++) ins[i].addEventListener('change', function () { shrink(this); });
    })();
    </script>
    <?php endif; ?>
  </div>
<?php endif; ?>
<?php admin_footer();
