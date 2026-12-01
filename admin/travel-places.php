<?php
/**
 * admin/travel-places.php — AI travel help: the owner's own list of places
 * per town (app1 B1 / W2, 1 Dec 2026).
 *
 * What the chat (includes/travelhelp.php, switch ai_travel_guide_on) may
 * name when a customer asks "Nepalgunj ma ghumna kaha jane" or "खाना कहाँ":
 * temples, sights, food and stays the OWNER typed here - nothing else (owner
 * rule "realistic only"). A town with no rows gets a clearly labelled Google
 * Maps search link instead. The meal halts come from Admin -> Routes.
 *
 * Same pattern as admin/places.php: dashboard.view to look, settings.manage
 * to save, one audit row per change. A row is hidden (is_active = 0), never
 * deleted.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/contentpages.php';
require_once INCLUDE_PATH . '/travelhelp.php';
require_once INCLUDE_PATH . '/sitefacts.php';
$admin   = admin_boot('dashboard.view');
$canEdit = Auth::canManageSettings();
$flash   = null;
$e       = static fn($v): string => Security::e((string) $v);

$tableOk = true;
try {
    Database::scalar('SELECT COUNT(*) FROM travel_guide_places');
} catch (Throwable $ex) {
    $tableOk = false;
}
$KINDS = ['temple' => '🛕 मन्दिर · Temple', 'sight' => '📍 घुम्ने ठाउँ · Sight', 'food' => '🍛 खाना · Food', 'stay' => '🛏 बस्ने · Stay'];

if ($tableOk && $canEdit && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Security::verifyCsrf()) {
        $flash = ['bad', 'Session expired — please try again. / फेरि प्रयास गर्नुहोस्।'];
    } else {
        $action = (string) ($_POST['action'] ?? 'save');
        $id     = (int) ($_POST['id'] ?? 0);
        try {
            if ($action === 'switch') {
                $was = Settings::getBool('ai_travel_guide_on', false);
                Settings::set('ai_travel_guide_on', !$was, 'bool', 'general', false);
                Settings::flush();
                Logger::audit('settings.ai_travel_guide_on', 'setting', 'ai_travel_guide_on', ['on' => $was ? 1 : 0], ['on' => $was ? 0 : 1], 'AI travel help switch');
                $flash = ['ok', !$was ? 'AI travel help is ON in the chat. / च्याटमा यात्रा सहायता खुल्यो।' : 'AI travel help is OFF. / बन्द भयो।'];
            } else {
                $old = $id > 0 ? Database::fetch('SELECT * FROM travel_guide_places WHERE id = :id', ['id' => $id]) : null;
                if ($id > 0 && $old === null) {
                    throw new RuntimeException('That place no longer exists.');
                }
                if ($action === 'toggle' && $old !== null) {
                    $on = (int) $old['is_active'] === 1 ? 0 : 1;
                    Database::update('travel_guide_places', ['is_active' => $on], 'id = :id', ['id' => $id]);
                    Logger::audit('content.guide_place.active', 'travel_guide_place', (string) $id, ['is_active' => (int) $old['is_active']], ['is_active' => $on], 'guide place ' . $old['name']);
                    $flash = ['ok', '“' . $old['name'] . '” ' . ($on ? 'is shown in the chat. / च्याटमा देखिन्छ।' : 'is hidden. / लुकाइयो।')];
                } else {
                    $s    = static fn(string $k, int $max): string => trim(Security::clean((string) ($_POST[$k] ?? ''), $max));
                    $city = $s('city', 80);
                    $name = $s('name', 160);
                    if ($city === '' || $name === '') {
                        throw new RuntimeException('Town and name are needed. / सहर र नाम चाहिन्छ।');
                    }
                    $kind = (string) ($_POST['kind'] ?? 'sight');
                    if (!in_array($kind, TravelHelp::KINDS, true)) {
                        $kind = 'sight';
                    }
                    $num = static function (string $k, float $min, float $max): ?float {
                        $v = trim((string) ($_POST[$k] ?? ''));
                        if ($v === '') {
                            return null;
                        }
                        if (!is_numeric($v) || (float) $v < $min || (float) $v > $max || (float) $v === 0.0) {
                            throw new RuntimeException('Check ' . $k . ' — a number between ' . $min . ' and ' . $max . '.');
                        }
                        return round((float) $v, 7);
                    };
                    $lat = $num('lat', -90, 90);
                    $lng = $num('lng', -180, 180);
                    if (($lat === null) !== ($lng === null)) {
                        throw new RuntimeException('Give both latitude and longitude, or neither. / दुवै वा कुनै पनि होइन।');
                    }
                    $url = $s('maps_url', 500);
                    if ($url !== '' && preg_match('#^https://[^\s<>"\']+$#i', $url) !== 1) {
                        throw new RuntimeException('Map link must start with https:// / म्याप लिंक https:// बाट सुरु हुनुपर्छ।');
                    }
                    if ($url !== '' && $lat === null && ($pin = SiteFacts::pinFromUrl($url)) !== null) {
                        [$lat, $lng] = [$pin['lat'], $pin['lng']];   // the pin inside a pasted Google link
                    }
                    $row = [
                        'city' => $city, 'name' => $name, 'kind' => $kind,
                        'note_ne' => $s('note_ne', 400) ?: null, 'note_en' => $s('note_en', 400) ?: null,
                        'lat' => $lat, 'lng' => $lng, 'maps_url' => $url !== '' ? $url : null,
                        'is_active' => !empty($_POST['is_active']) ? 1 : 0,
                        'sort' => max(-9999, min(9999, (int) ($_POST['sort'] ?? 0))),
                    ];
                    if ($old === null) {
                        $id = Database::insert('travel_guide_places', $row);
                        Logger::audit('content.guide_place.create', 'travel_guide_place', (string) $id, null, $row, 'guide place created');
                        $flash = ['ok', 'Place added. / ठाउँ थपियो।'];
                    } else {
                        $dOld = [];
                        $dNew = [];
                        foreach ($row as $k => $v) {
                            $c    = $old[$k] ?? null;
                            $same = ($v === null && $c === null) || ($v !== null && $c !== null && (is_float($v) ? abs((float) $c - $v) < 1e-7 : (string) $c === (string) $v));
                            if (!$same) {
                                $dOld[$k] = $c;
                                $dNew[$k] = $v;
                            }
                        }
                        if ($dNew !== []) {
                            Database::update('travel_guide_places', $row, 'id = :id', ['id' => $id]);
                            Logger::audit('content.guide_place.save', 'travel_guide_place', (string) $id, $dOld, $dNew, 'guide place edited by admin #' . (int) $admin['id']);
                            $flash = ['ok', count($dNew) . ' field(s) saved. / सेभ भयो।'];
                        } else {
                            $flash = ['ok', 'Nothing changed. / केही फेरिएन।'];
                        }
                    }
                    $_GET['edit'] = (string) $id;
                }
            }
        } catch (Throwable $ex) {
            $flash = ['bad', $ex->getMessage()];
            if ($id > 0) {
                $_GET['edit'] = (string) $id;
            } elseif ($action === 'save') {
                $_GET['new'] = '1';
            }
        }
    }
}

$switchOn = Settings::getBool('ai_travel_guide_on', false);
$editId   = (int) ($_GET['edit'] ?? 0);
$isNew    = ($_GET['new'] ?? '') === '1';
$cur      = $tableOk && $editId > 0 ? Database::fetch('SELECT * FROM travel_guide_places WHERE id = :id', ['id' => $editId]) : null;
$fCity    = trim((string) ($_GET['city'] ?? ''));
$list     = $tableOk ? Database::fetchAll(
    'SELECT * FROM travel_guide_places' . ($fCity !== '' ? ' WHERE city = :c' : '') . ' ORDER BY is_active DESC, city, sort, id',
    $fCity !== '' ? ['c' => $fCity] : []) : [];
$cities   = $tableOk ? array_column(Database::fetchAll('SELECT city, COUNT(*) AS n FROM travel_guide_places GROUP BY city ORDER BY city'), 'n', 'city') : [];

admin_header('AI travel help', 'travel-places');
echo ContentPages::adminCss();
?>
<style>
.tg-switch{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:0 0 14px}
.tg-switch form{margin:0}
.tg-note{font-size:13.5px;margin:0 0 14px;line-height:1.5}
</style>
<?php if ($flash !== null): ?><div class="flash <?= $e($flash[0]) ?>"><?= $e($flash[1]) ?></div><?php endif; ?>
<?php if (!$tableOk): ?>
  <div class="flash bad">The travel_guide_places table is missing — run <code>database/upgrade-2026-12-01-app1-travelguide.sql</code>.</div>
<?php else: ?>

<div class="tg-switch">
  <span class="pill st-<?= $switchOn ? 'on' : 'off' ?>"><?= $switchOn ? 'च्याटमा खुला · ON in chat' : 'बन्द · OFF' ?></span>
  <?php if ($canEdit): ?>
  <form method="post" data-no-guard><?= Security::csrfField() ?><input type="hidden" name="action" value="switch">
    <button class="btn ghost sm" type="submit"><?= $switchOn ? 'बन्द गर्ने · Turn OFF' : 'खोल्ने · Turn ON' ?></button></form>
  <?php endif; ?>
</div>
<p class="muted tg-note">
  ग्राहकले च्याटमा “घुम्ने ठाउँ”, “मन्दिर”, “खाना” सोध्दा AI ले <b>यहाँ लेखेका ठाउँ मात्र</b> भन्छ। नभएको सहरमा Google Maps खोज लिंक दिन्छ (“हाम्रो सिफारिस होइन” भनेर)।
  खाना रोकिने ठाउँ र समय <a href="/admin/routes.php">Admin → Routes</a> को halt बाट आउँछ।<br>
  When a customer asks for places to visit, temples or food, the chat names <b>only the places listed here</b>; a town with none gets a labelled Google Maps search.
  Meal stops and their times come from the route halts.
  <?php if (!$canEdit): ?><br><b>View only</b> — saving needs the Settings permission.<?php endif; ?>
</p>

<?php if ($cur !== null || $isNew):
    $v   = static fn(string $k): string => (string) ($cur[$k] ?? ($cur === null && is_scalar($_POST[$k] ?? null) ? $_POST[$k] : ''));
    $ro  = $canEdit ? '' : ' readonly';
    $dis = $canEdit ? '' : ' disabled';
?>
<form method="post" data-no-guard class="ct-form">
  <?= Security::csrfField() ?>
  <input type="hidden" name="action" value="save">
  <input type="hidden" name="id" value="<?= (int) ($cur['id'] ?? 0) ?>">
  <div class="ct-head">
    <h2 style="margin:0"><?= $cur !== null ? '✏️ ' . $e($cur['name']) : '➕ नयाँ ठाउँ · New place' ?></h2>
    <a class="btn ghost sm" href="/admin/travel-places.php">← सबै · All</a>
  </div>
  <div class="ct-grid">
    <section class="ct-card">
      <h3>ठाउँ · Place</h3>
      <div class="ct-row">
        <label class="ct-f">सहर · Town * <small>Nepalgunj, Rupaidiha, Lucknow…</small><input name="city" required maxlength="80" list="tgCities" value="<?= $e($v('city')) ?>"<?= $ro ?>></label>
        <label class="ct-f">किसिम · Kind<select name="kind"<?= $dis ?>>
          <?php foreach ($KINDS as $kv => $kl): ?><option value="<?= $kv ?>"<?= ($cur['kind'] ?? 'sight') === $kv ? ' selected' : '' ?>><?= $e($kl) ?></option><?php endforeach; ?>
        </select></label>
      </div>
      <datalist id="tgCities"><?php foreach (array_keys($cities) as $c): ?><option value="<?= $e($c) ?>"><?php endforeach; ?></datalist>
      <label class="ct-f">नाम · Name *<input name="name" required maxlength="160" value="<?= $e($v('name')) ?>"<?= $ro ?>></label>
      <label class="ct-f">छोटो जानकारी (नेपाली)<textarea name="note_ne" maxlength="400" rows="2"<?= $ro ?>><?= $e($v('note_ne')) ?></textarea></label>
      <label class="ct-f">Short note (English)<textarea name="note_en" maxlength="400" rows="2"<?= $ro ?>><?= $e($v('note_en')) ?></textarea></label>
    </section>
    <section class="ct-card">
      <h3>नक्सा · Map</h3>
      <label class="ct-f">Google Maps लिंक · link <small>https://… (pin inside the link is read)</small><input name="maps_url" type="url" maxlength="500" inputmode="url" value="<?= $e($v('maps_url')) ?>"<?= $ro ?>></label>
      <div class="ct-row">
        <label class="ct-f">Latitude<input name="lat" inputmode="decimal" value="<?= $e($v('lat')) ?>"<?= $ro ?>></label>
        <label class="ct-f">Longitude<input name="lng" inputmode="decimal" value="<?= $e($v('lng')) ?>"<?= $ro ?>></label>
      </div>
      <div class="ct-row">
        <label class="ct-f">क्रम · Order<input type="number" name="sort" value="<?= (int) ($cur['sort'] ?? 0) ?>"<?= $ro ?>></label>
        <label class="ct-f ct-check"><input type="checkbox" name="is_active" value="1"<?= ($cur === null || (int) $cur['is_active'] === 1) ? ' checked' : '' ?><?= $dis ?>> 👁️ च्याटमा देखाउने · Show in chat</label>
      </div>
    </section>
  </div>
  <?php if ($canEdit): ?>
  <div class="ct-save"><button class="btn ok" type="submit">💾 सेभ · Save</button><span class="muted" style="font-size:12.5px">Every change is kept in the audit log.</span></div>
  <?php endif; ?>
</form>

<?php else: ?>
  <div class="ct-head">
    <h2 style="margin:0"><?= count($list) ?> ठाउँ · place<?= count($list) === 1 ? '' : 's' ?></h2>
    <a class="btn ghost sm" href="/admin/travel-places.php">सबै · All</a>
    <?php foreach ($cities as $c => $n): ?><a class="btn ghost sm" href="/admin/travel-places.php?city=<?= rawurlencode((string) $c) ?>"><?= $e($c) ?> (<?= (int) $n ?>)</a><?php endforeach; ?>
    <?php if ($canEdit): ?><a class="btn ok" href="/admin/travel-places.php?new=1">➕ नयाँ · New</a><?php endif; ?>
  </div>
  <?php if ($list === []): ?>
    <div class="ct-card" style="text-align:center;padding:26px">अहिले कुनै ठाउँ छैन · No places yet.<?= $canEdit ? ' “➕ नयाँ” थिच्नुहोस् · Press “New”.' : '' ?></div>
  <?php endif; ?>
  <div class="ct-list">
  <?php foreach ($list as $p): ?>
    <article class="ct-item">
      <div class="ct-thumb"><?= ['temple' => '🛕', 'sight' => '📍', 'food' => '🍛', 'stay' => '🛏'][$p['kind']] ?? '📍' ?></div>
      <div class="ct-body">
        <b><?= $e($p['name']) ?></b>
        <div class="muted" style="font-size:12.5px"><?= $e($p['note_ne'] ?: ($p['note_en'] ?? '')) ?></div>
        <div class="ct-meta">
          <span class="pill st-<?= (int) $p['is_active'] === 1 ? 'on' : 'off' ?>"><?= (int) $p['is_active'] === 1 ? 'देखिन्छ · Shown' : 'लुकेको · Hidden' ?></span>
          <span>🏙 <?= $e($p['city']) ?> · <?= $e($KINDS[$p['kind']] ?? $p['kind']) ?></span>
          <?php if ($p['lat'] !== null || !empty($p['maps_url'])): ?><span>🗺 pin</span><?php endif; ?>
        </div>
      </div>
      <div class="ct-actions">
        <a class="btn sm" href="/admin/travel-places.php?edit=<?= (int) $p['id'] ?>"><?= $canEdit ? 'सम्पादन · Edit' : 'खोल्ने · Open' ?></a>
        <?php if ($canEdit): ?>
          <form method="post" data-no-guard><?= Security::csrfField() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><button class="btn ghost sm" type="submit"><?= (int) $p['is_active'] === 1 ? 'लुकाउने · Hide' : 'देखाउने · Show' ?></button></form>
        <?php endif; ?>
      </div>
    </article>
  <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php endif; ?>
<?php admin_footer();
