<?php
/**
 * admin/maintenance.php — बस मर्मत लग · Bus maintenance log (3 Dec 2026, op1, Part 4).
 *
 * Per bus: date, odometer km, kind of work, cost (₹ or रू), note and an optional bill /
 * repair photo. The photo is re-encoded into uploads/expenses/ (ContentPages::saveUpload)
 * and only ever streamed behind the login (?photo=<id>). A mistyped entry is taken back
 * (soft delete), never erased; every add / remove is in audit_logs. Same rows as
 * GET /api/v2/ops/maintenance (VehicleMaint, includes/opsops.php).
 *
 * Who: buses.view reads (manager, operations, superadmin), buses.edit writes. Never an
 * agent or a counter. Switch ops_maintenance_on (default OFF): off = the page says so.
 *
 *   ?bus=<id>  ?from=YYYY-MM-DD  ?to=YYYY-MM-DD  ?photo=<id>  ?export=csv
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/opsops.php';

$admin   = admin_boot('buses.view');
$e       = static fn($v): string => Security::e((string) $v);
$canEdit = Auth::can('buses.edit');
$on      = VehicleMaint::on();
$ready   = VehicleMaint::ready();

if (!$on || !$ready) {
    admin_header('बस मर्मत · Maintenance', 'maintenance');
    echo '<div class="panel" style="padding:16px" id="vm-off">'
        . ($on ? 'मर्मत लग अझै सेटअप भएको छैन · Not set up yet (database/upgrade-2026-12-03-op1-ops.sql).'
               : '🔧 मर्मत लग बन्द छ · The maintenance log is switched off (ops_maintenance_on). Easy Settings → 🧩 API v2 / Sajilo मा खोल्नुहोस्।')
        . '</div>';
    admin_footer();
    exit;
}

/* ---- photo, streamed behind the login (never a public link) ---- */
if (isset($_GET['photo'])) {
    $f = VehicleMaint::photoFile((int) $_GET['photo']);
    if ($f === null) {
        http_response_code(404);
        exit('Photo not found.');
    }
    try {
        OpsPhoto::send($f, 'maintenance-' . (int) $_GET['photo']);
    } catch (OpsError $e) {
        http_response_code(404);   // a stored file that is not a picture of ours: never an uncaught error
        exit('Photo not found.');
    }
}

$buses = VehicleMaint::buses();
$bus   = (int) ($_GET['bus'] ?? 0);
$bus   = isset($buses[$bus]) ? $bus : 0;
$to    = Security::isValidDate((string) ($_GET['to'] ?? '')) ? (string) $_GET['to'] : todayISO();
$from  = Security::isValidDate((string) ($_GET['from'] ?? '')) ? (string) $_GET['from'] : addDaysISO($to, -90);
if ($from > $to) { [$from, $to] = [$to, $from]; }
$self  = static fn(array $x = []): string => 'maintenance.php?' . http_build_query(array_merge(['bus' => $bus ?: null, 'from' => $from, 'to' => $to], $x));

/* ---- POST: add / remove ---- */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (!Security::verifyCsrf()) {
            throw new OpsError('Session expired — फेरि खोल्नुहोस् · please try again.');
        }
        if (!$canEdit) {
            throw new OpsError('मर्मत लेख्ने अनुमति छैन · You may not write maintenance entries.', 403);
        }
        $act = (string) ($_POST['act'] ?? '');
        if ($act === 'add') {
            $file = isset($_FILES['photo']) && is_array($_FILES['photo']) ? $_FILES['photo'] : null;
            $row = VehicleMaint::add($admin, $_POST, $file);
            $_SESSION['vm_flash'] = ['ok', '✔ ' . $row['type_ne'] . ' · ' . $row['type_en'] . ' — ' . $row['currency'] . ' ' . number_format((float) $row['cost'], 2) . ' सेभ भयो · saved (#' . $row['id'] . ')'];
        } elseif ($act === 'remove') {
            VehicleMaint::remove($admin, (int) ($_POST['id'] ?? 0));
            $_SESSION['vm_flash'] = ['ok', '🗑 हटाइयो · Entry taken back.'];
        } else {
            throw new OpsError('Unknown action.');
        }
    } catch (OpsError $ex) {
        $_SESSION['vm_flash'] = ['bad', $ex->getMessage()];
    } catch (Throwable $ex) {
        Logger::warning('maintenance: ' . $ex->getMessage());
        $_SESSION['vm_flash'] = ['bad', 'Could not save — फेरि प्रयास गर्नुहोस्।'];
    }
    header('Location: ' . $self(), true, 303);
    exit;
}

$rows = VehicleMaint::list($bus > 0 ? $bus : null, $from, $to, null, 500);
$rows = array_slice($rows, 0, 500);
$tot  = VehicleMaint::totals($rows);

if ((string) ($_GET['export'] ?? '') === 'csv') {
    if (!Auth::can('reports.export')) {   // the same rule as the API downloads
        http_response_code(403);
        exit('Not for your role.');
    }
    require_once INCLUDE_PATH . '/opsexport.php';
    OpsExport::csv('maintenance-' . $from . '-' . $to, ['Date', 'Bus', 'Km', 'Kind', 'Cost', 'Currency', 'Note', 'By', 'Photo', 'Id'],
        array_map(static fn(array $r): array => [$r['date'], $r['bus'], $r['km'] ?? '', $r['type_en'], $r['cost'], $r['currency'], $r['note'], $r['by'], $r['has_photo'] ? 'yes' : '', $r['id']], $rows));
}

$flash = $_SESSION['vm_flash'] ?? null;
unset($_SESSION['vm_flash']);
$csrf = Security::csrfToken();

admin_header('बस मर्मत · Maintenance', 'maintenance');
?>
<style>
  .vm-card{background:#fff;border:1px solid #e3e6ef;border-radius:12px;padding:14px;margin:0 0 12px}
  .vm-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px}
  .vm-grid label{display:flex;flex-direction:column;font-size:13px;gap:4px;color:#334}
  .vm-grid input,.vm-grid select,.vm-grid textarea{font-size:15px;padding:8px;border:1px solid #cfd5e3;border-radius:8px;min-height:40px}
  .vm-btn{background:#0a2a8f;color:#fff;border:0;border-radius:10px;padding:10px 16px;font-size:15px;cursor:pointer}
  .vm-btn.ghost{background:#eef1fb;color:#0a2a8f}
  .vm-flash{padding:10px 12px;border-radius:10px;margin:0 0 12px}
  .vm-flash.ok{background:#e8f6ee;color:#10663c}.vm-flash.bad{background:#fdecec;color:#9b1c1c}
  .vm-table{width:100%;border-collapse:collapse;font-size:14px}
  .vm-table th,.vm-table td{border-bottom:1px solid #eef0f5;padding:8px 6px;text-align:left;vertical-align:top}
  .vm-table td.n{text-align:right;white-space:nowrap}
  @media (max-width:640px){.vm-table thead{display:none}.vm-table td{display:block;border:0;padding:2px 0}.vm-table tr{display:block;border-bottom:1px solid #e3e6ef;padding:8px 0}}
</style>
<h1 style="margin:0 0 12px">🔧 बस मर्मत लग · Bus maintenance log</h1>
<?php if ($flash !== null): ?>
  <div class="vm-flash <?= $e($flash[0]) ?>"><?= $e($flash[1]) ?></div>
<?php endif; ?>

<?php if ($canEdit): ?>
<form method="post" enctype="multipart/form-data" class="vm-card" id="vm-add" action="<?= $e($self()) ?>">
  <input type="hidden" name="<?= $e(CSRF_TOKEN_NAME) ?>" value="<?= $e($csrf) ?>">
  <input type="hidden" name="act" value="add">
  <input type="hidden" name="client_uuid" id="vm-uuid" value="">
  <div class="vm-grid">
    <label>बस · Bus
      <select name="bus_id" required>
        <?php foreach ($buses as $id => $lbl): ?><option value="<?= (int) $id ?>"<?= $id === $bus ? ' selected' : '' ?>><?= $e($lbl) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>मिति · Date <input type="date" name="date" value="<?= $e(todayISO()) ?>" max="<?= $e(todayISO()) ?>"></label>
    <label>किलोमिटर · Odometer km <input type="number" name="km" min="0" inputmode="numeric"></label>
    <label>काम · Kind
      <select name="type">
        <?php foreach (VehicleMaint::TYPES as $k => [$ne, $en]): ?><option value="<?= $e($k) ?>"><?= $e($ne . ' · ' . $en) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>खर्च · Cost <input type="number" name="cost" min="0" step="0.01" inputmode="decimal" required></label>
    <label>मुद्रा · Currency
      <select name="currency"><option value="INR">₹ INR</option><option value="NPR">रू NPR</option></select>
    </label>
    <label>बिल फोटो · Bill photo <input type="file" name="photo" accept="image/png,image/jpeg,image/webp" capture="environment"></label>
    <label style="grid-column:1/-1">टिप्पणी · Note <input type="text" name="note" maxlength="255"></label>
  </div>
  <p style="margin:10px 0 0"><button class="vm-btn" type="submit">💾 सेभ · Save</button></p>
</form>
<script>
  (function(){var u=document.getElementById('vm-uuid');if(!u)return;
    var r=(window.crypto&&crypto.randomUUID)?crypto.randomUUID():'xxxxxxxx-xxxx-4xxx-8xxx-xxxxxxxxxxxx'.replace(/x/g,function(){return (Math.random()*16|0).toString(16);});
    u.value=r;})();
</script>
<?php endif; ?>

<form method="get" class="vm-card vm-grid" action="maintenance.php">
  <label>बस · Bus
    <select name="bus"><option value="">सबै बस · All buses</option>
      <?php foreach ($buses as $id => $lbl): ?><option value="<?= (int) $id ?>"<?= $id === $bus ? ' selected' : '' ?>><?= $e($lbl) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>देखि · From <input type="date" name="from" value="<?= $e($from) ?>"></label>
  <label>सम्म · To <input type="date" name="to" value="<?= $e($to) ?>"></label>
  <label>&nbsp;<button class="vm-btn ghost" type="submit">खोल्ने · Show</button></label>
  <?php if (Auth::can('reports.export')): ?>
  <label>&nbsp;<a class="vm-btn ghost" href="<?= $e($self(['export' => 'csv'])) ?>" style="text-align:center;text-decoration:none">⬇ Excel (CSV)</a></label>
  <?php endif; ?>
</form>

<div class="vm-card" id="list">
  <p style="margin:0 0 8px"><b><?= count($rows) ?></b> विवरण · entries
    <?php foreach ($tot['cost'] as $cur => $sum): ?> · <b><?= $e($cur) ?> <?= $e(number_format((float) $sum, 2)) ?></b><?php endforeach; ?>
  </p>
  <?php if ($rows === []): ?>
    <p class="muted">यो अवधिमा केही छैन · Nothing in this period.</p>
  <?php else: ?>
  <table class="vm-table">
    <thead><tr><th>मिति · Date</th><th>बस · Bus</th><th>km</th><th>काम · Kind</th><th>खर्च · Cost</th><th>टिप्पणी · Note</th><th>फोटो</th><th>लेख्ने · By</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><?= $e($r['date']) ?></td>
        <td><?= $e($r['bus']) ?></td>
        <td class="n"><?= $r['km'] === null ? '—' : $e(number_format((int) $r['km'])) ?></td>
        <td><?= $e($r['type_ne'] . ' · ' . $r['type_en']) ?></td>
        <td class="n"><?= $e($r['currency'] . ' ' . number_format((float) $r['cost'], 2)) ?></td>
        <td><?= $e($r['note']) ?></td>
        <td><?= $r['has_photo'] ? '<a href="maintenance.php?photo=' . (int) $r['id'] . '" target="_blank" rel="noopener">📷</a>' : '' ?></td>
        <td><?= $e($r['by']) ?></td>
        <td>
          <?php if ($canEdit): ?>
          <form method="post" action="<?= $e($self()) ?>" onsubmit="return confirm('यो विवरण हटाउने? · Take this entry back?')">
            <input type="hidden" name="<?= $e(CSRF_TOKEN_NAME) ?>" value="<?= $e($csrf) ?>">
            <input type="hidden" name="act" value="remove">
            <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
            <button class="vm-btn ghost" type="submit" style="padding:6px 10px">🗑</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php admin_footer();
