<?php
/**
 * =====================================================================
 *  admin/pos-vendor-control.php — Vendor Control · R87 (1 Dec 2026)
 *
 *  The nerve centre for every POS terminal in the fleet. Shows:
 *    • live online/offline status (heartbeat-driven)
 *    • licence state per terminal (active / expired / none)
 *    • packaging check results
 *    • register new terminals, issue + install + revoke licences
 *
 *  Behind Settings → pos_enabled. The page itself is viewable when the
 *  feature is OFF (so the owner can see what to switch on) but write
 *  actions require it ON.
 * =====================================================================
 */

declare(strict_types=1);

require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/pos.php';

$admin = admin_boot('dashboard.view');

/* ---- sweep stale heartbeats ---------------------------------------- */
Pos::sweepOffline();
Pos::expireLicences();

/* ---- actions (POST) ------------------------------------------------ */
$flash = '';
$flashType = 'ok';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && Security::verifyCsrf()) {
    if (!Pos::enabled()) {
        $flash = 'Global POS छैन — Settings → pos_enabled = 1 गर्नुहोस्।';
        $flashType = 'bad';
    } else {
        $action = $_POST['action'] ?? '';

        // Register terminal
        if ($action === 'register') {
            try {
                $id = Pos::register($_POST, $admin['id']);
                $flash = 'Terminal #' . $id . ' registered (' . Security::e($_POST['terminal_code'] ?? '') . ').';
            } catch (Throwable $e) {
                $flash = 'Register failed: ' . Security::e($e->getMessage());
                $flashType = 'bad';
            }
        }

        // Update terminal
        if ($action === 'update' && !empty($_POST['terminal_id'])) {
            Pos::update((int) $_POST['terminal_id'], $_POST);
            $flash = 'Terminal updated.';
        }

        // Issue licence
        if ($action === 'issue_licence') {
            $lic = Pos::createLicence($admin['id'], Security::clean($_POST['note'] ?? '', 255) ?: null);
            $flash = 'Licence issued: <code>' . Security::e($lic['licence_key']) . '</code> (valid ' . $lic['days'] . ' days).';
        }

        // Install licence on terminal
        if ($action === 'install_licence' && !empty($_POST['terminal_code']) && !empty($_POST['licence_key'])) {
            $r = Pos::installLicence($_POST['terminal_code'], $_POST['licence_key']);
            $flash = Security::e($r['message']);
            $flashType = $r['ok'] ? 'ok' : 'bad';
        }

        // Revoke licence
        if ($action === 'revoke_licence' && !empty($_POST['licence_id'])) {
            $r = Pos::revokeLicence((int) $_POST['licence_id'], $admin['id']);
            $flash = Security::e($r['message']);
            $flashType = $r['ok'] ? 'ok' : 'bad';
        }

        // Packaging check
        if ($action === 'packaging_check' && !empty($_POST['terminal_code'])) {
            $r = Pos::packagingCheck($_POST['terminal_code']);
            $flash = $r['ok']
                ? 'Packaging OK — ' . Security::e($_POST['terminal_code'])
                : 'Packaging FAILED: ' . Security::e(implode('; ', $r['errors']));
            $flashType = $r['ok'] ? 'ok' : 'bad';
        }

        // Toggle active
        if ($action === 'toggle_active' && !empty($_POST['terminal_id'])) {
            $t = Pos::find((int) $_POST['terminal_id']);
            if ($t) {
                Pos::update((int) $_POST['terminal_id'], ['is_active' => !$t['is_active']]);
                $flash = $t['is_active'] ? 'Terminal deactivated.' : 'Terminal activated.';
            }
        }
    }
}

/* ---- read data ----------------------------------------------------- */
$search  = Security::clean($_GET['q'] ?? '', 100);
$page    = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$filters = ['is_active' => 1];
if ($search !== '') $filters['search'] = $search;
if (isset($_GET['show']) && $_GET['show'] === 'all') unset($filters['is_active']);
if (isset($_GET['online'])) $filters['is_online'] = $_GET['online'] === '1' ? 1 : 0;

$data  = Pos::list($filters, $perPage, ($page - 1) * $perPage);
$stats = Pos::stats();
$lics  = Pos::licenceList();

/* ---- render -------------------------------------------------------- */
admin_header('Vendor Control · R87', 'pos-vendor-control.php');

if (!Pos::enabled()): ?>
  <div class="flash warn" style="margin-bottom:14px">
    <strong>⚠️ Global POS बन्द छ</strong> — यो page हेर्न मिल्छ तर terminal register/licence गर्न Settings → <code>pos_enabled</code> = 1 गर्नुपर्छ।
  </div>
<?php endif; ?>

<?php if ($flash): ?>
  <div class="flash <?= $flashType ?>"><?= $flash ?></div>
<?php endif; ?>

<!-- Stats cards -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;margin:0 0 18px">
  <div class="stat-card">
    <div class="stat-n"><?= (int) $stats['total'] ?></div>
    <div class="stat-l">Total Terminals</div>
  </div>
  <div class="stat-card" style="border-left:4px solid var(--ok)">
    <div class="stat-n"><?= (int) $stats['online'] ?></div>
    <div class="stat-l">Online अहिले</div>
  </div>
  <div class="stat-card" style="border-left:4px solid var(--blue)">
    <div class="stat-n"><?= (int) $stats['licensed'] ?></div>
    <div class="stat-l">Licensed</div>
  </div>
  <div class="stat-card" style="border-left:4px solid <?= (int) $stats['packaging_ok'] === (int) $stats['active'] ? 'var(--ok)' : 'var(--warn)' ?>">
    <div class="stat-n"><?= (int) $stats['packaging_ok'] ?>/<?= (int) $stats['active'] ?></div>
    <div class="stat-l">Packaging OK</div>
  </div>
</div>

<style>
.stat-card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:14px;text-align:center}
.stat-n{font-size:28px;font-weight:800;color:var(--ink)}
.stat-l{font-size:12px;color:var(--mut);text-transform:uppercase;letter-spacing:.04em;margin-top:4px}
.pos-badge{display:inline-block;padding:3px 10px;border-radius:999px;font-size:11px;font-weight:800;text-transform:uppercase}
.pos-badge.on{background:#DDF5E6;color:#0B7A3B} .pos-badge.off{background:#FDE3E1;color:#B3261E}
.pos-badge.lic{background:#DBE9FF;color:#1A3A6A} .pos-badge.nolic{background:#FFF0D1;color:#9A5B00}
.pos-badge.pkg-ok{background:#DDF5E6;color:#0B7A3B} .pos-badge.pkg-fail{background:#FDE3E1;color:#B3261E}
[data-theme=dark] .pos-badge.on{background:#0E3320;color:#5CDB95}
[data-theme=dark] .pos-badge.off{background:#3A1512;color:#FF7B72}
[data-theme=dark] .pos-badge.lic{background:#1A2740;color:#79B8FF}
[data-theme=dark] .pos-badge.nolic{background:#3A2A08;color:#FFCB6B}
[data-theme=dark] .pos-badge.pkg-ok{background:#0E3320;color:#5CDB95}
[data-theme=dark] .pos-badge.pkg-fail{background:#3A1512;color:#FF7B72}
details.pos-panel{margin:0 0 14px}
details.pos-panel summary{cursor:pointer;font-weight:700;padding:10px 14px;background:var(--card);border:1px solid var(--line);border-radius:12px}
details.pos-panel[open] summary{border-radius:12px 12px 0 0}
details.pos-panel .inner{background:var(--card);border:1px solid var(--line);border-top:0;border-radius:0 0 12px 12px;padding:14px}
.pos-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;align-items:end}
.pos-form label{font-size:12px;font-weight:700;text-transform:uppercase;color:var(--mut);display:flex;flex-direction:column;gap:4px}
.pos-form input,.pos-form select{padding:9px 11px;border:1px solid var(--line);border-radius:9px;background:var(--card);color:var(--ink);font-size:14px;min-height:42px}
</style>

<!-- Register terminal -->
<details class="pos-panel">
  <summary>➕ Register New Terminal</summary>
  <div class="inner">
    <form method="post" class="pos-form">
      <?= Security::csrfField() ?>
      <input type="hidden" name="action" value="register">
      <label>Terminal Code <input name="terminal_code" placeholder="POS-KTM-01" maxlength="20" required></label>
      <label>Terminal Name <input name="terminal_name" placeholder="Kalanki Counter" maxlength="100" required></label>
      <label>Location <input name="location" placeholder="Kalanki Bus Park" maxlength="150"></label>
      <label>Agent (optional)
        <select name="agent_id">
          <option value="">— none —</option>
          <?php
          $agents = Database::fetchAll("SELECT id, full_name, username FROM admins WHERE is_active = 1 ORDER BY full_name");
          foreach ($agents as $ag): ?>
            <option value="<?= $ag['id'] ?>"><?= Security::e($ag['full_name'] ?: $ag['username']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>&nbsp;<button type="submit" class="btn ok">Register Terminal</button></label>
    </form>
  </div>
</details>

<!-- Issue licence -->
<details class="pos-panel">
  <summary>🔑 Issue New Licence</summary>
  <div class="inner">
    <form method="post" class="pos-form">
      <?= Security::csrfField() ?>
      <input type="hidden" name="action" value="issue_licence">
      <label>Note (optional) <input name="note" placeholder="For Kalanki terminal" maxlength="255"></label>
      <label>&nbsp;<button type="submit" class="btn ok">Generate Licence Key</button></label>
    </form>
  </div>
</details>

<!-- Install licence on terminal -->
<details class="pos-panel">
  <summary>📥 Install Licence on Terminal</summary>
  <div class="inner">
    <form method="post" class="pos-form">
      <?= Security::csrfField() ?>
      <input type="hidden" name="action" value="install_licence">
      <label>Terminal Code <input name="terminal_code" placeholder="POS-KTM-01" maxlength="20" required></label>
      <label>Licence Key <input name="licence_key" placeholder="SHG-POS-..." maxlength="64" required></label>
      <label>&nbsp;<button type="submit" class="btn ok">Install</button></label>
    </form>
  </div>
</details>

<!-- Search + filter -->
<div id="posCtrl" class="dt-bar">
  <form method="get" style="display:contents">
    <input class="dt-q" type="search" name="q" value="<?= Security::e($search) ?>" placeholder="Search terminal code, name, location…">
    <select name="online" onchange="this.form.submit()">
      <option value="">All status</option>
      <option value="1" <?= ($_GET['online'] ?? '') === '1' ? 'selected' : '' ?>>Online only</option>
      <option value="0" <?= ($_GET['online'] ?? '') === '0' ? 'selected' : '' ?>>Offline only</option>
    </select>
    <button type="submit" class="btn">Search</button>
  </form>
  <span class="dt-count"><?= $data['total'] ?> terminals</span>
</div>

<!-- Terminals table -->
<div class="dt-wrap">
<table class="dt no-card" data-controls="posCtrl">
<thead>
<tr>
  <th>Code</th>
  <th>Name / Location</th>
  <th>Status</th>
  <th>Licence</th>
  <th>Packaging</th>
  <th>Last Heartbeat</th>
  <th>Agent</th>
  <th data-nosort>Actions</th>
</tr>
</thead>
<tbody>
<?php if (empty($data['terminals'])): ?>
  <tr><td colspan="8" style="text-align:center;color:var(--mut);padding:30px">No terminals registered yet.</td></tr>
<?php endif; ?>
<?php foreach ($data['terminals'] as $t): ?>
  <tr data-search="<?= Security::e($t['terminal_code'] . ' ' . $t['terminal_name'] . ' ' . ($t['location'] ?? '')) ?>">
    <td><b><?= Security::e($t['terminal_code']) ?></b></td>
    <td>
      <?= Security::e($t['terminal_name']) ?>
      <?php if ($t['location']): ?><br><small style="color:var(--mut)"><?= Security::e($t['location']) ?></small><?php endif; ?>
    </td>
    <td>
      <?php if ($t['is_online']): ?>
        <span class="pos-badge on">● Online</span>
      <?php else: ?>
        <span class="pos-badge off">○ Offline</span>
      <?php endif; ?>
      <?php if (!$t['is_active']): ?><br><span class="pos-badge off">Deactivated</span><?php endif; ?>
    </td>
    <td>
      <?php if ($t['licence_status'] === 'active'): ?>
        <span class="pos-badge lic">Licensed</span>
        <?php if ($t['licence_expires']): ?>
          <br><small style="color:var(--mut)">exp <?= Security::e(formatDate($t['licence_expires'])) ?></small>
        <?php endif; ?>
      <?php else: ?>
        <span class="pos-badge nolic">No Licence</span>
      <?php endif; ?>
    </td>
    <td>
      <?php if ($t['packaging_ok']): ?>
        <span class="pos-badge pkg-ok">✓ OK</span>
      <?php elseif ($t['packaging_checked_at']): ?>
        <span class="pos-badge pkg-fail">✗ Fail</span>
      <?php else: ?>
        <span style="color:var(--mut)">—</span>
      <?php endif; ?>
    </td>
    <td>
      <?php if ($t['last_heartbeat']): ?>
        <?= Security::e(formatDate($t['last_heartbeat'], true)) ?>
        <br><small style="color:var(--mut)"><?= Security::e($t['heartbeat_ip'] ?? '') ?></small>
      <?php else: ?>
        <span style="color:var(--mut)">Never</span>
      <?php endif; ?>
    </td>
    <td><?= Security::e($t['agent_name'] ?? '—') ?></td>
    <td>
      <div class="dt-acts">
        <form method="post" style="display:inline">
          <?= Security::csrfField() ?>
          <input type="hidden" name="action" value="packaging_check">
          <input type="hidden" name="terminal_code" value="<?= Security::e($t['terminal_code']) ?>">
          <button class="btn" title="Run packaging check">🔍 Check</button>
        </form>
        <form method="post" style="display:inline">
          <?= Security::csrfField() ?>
          <input type="hidden" name="action" value="toggle_active">
          <input type="hidden" name="terminal_id" value="<?= $t['id'] ?>">
          <button class="btn <?= $t['is_active'] ? 'warn' : 'ok' ?>"><?= $t['is_active'] ? 'Deactivate' : 'Activate' ?></button>
        </form>
        <?php if ($t['licence_id']): ?>
          <form method="post" style="display:inline" onsubmit="return confirm('Revoke licence?')">
            <?= Security::csrfField() ?>
            <input type="hidden" name="action" value="revoke_licence">
            <input type="hidden" name="licence_id" value="<?= $t['licence_id'] ?>">
            <button class="btn bad">Revoke Licence</button>
          </form>
        <?php endif; ?>
      </div>
    </td>
  </tr>
<?php endforeach; ?>
</tbody>
</table>
</div>

<?php if ($data['total'] > $perPage): ?>
  <div style="margin-top:12px;text-align:center">
    <?php for ($p = 1; $p <= ceil($data['total'] / $perPage); $p++): ?>
      <?php if ($p === $page): ?>
        <strong style="padding:6px 10px"><?= $p ?></strong>
      <?php else: ?>
        <a href="?page=<?= $p ?>&q=<?= urlencode($search) ?>" style="padding:6px 10px"><?= $p ?></a>
      <?php endif; ?>
    <?php endfor; ?>
  </div>
<?php endif; ?>

<!-- Licences panel -->
<details class="pos-panel" style="margin-top:18px">
  <summary>🔑 All Licences (<?= count($lics) ?>)</summary>
  <div class="inner" style="overflow-x:auto">
    <table class="dt no-card" style="font-size:13px">
    <thead><tr><th>Key</th><th>Status</th><th>Terminal</th><th>Issued</th><th>Expires</th><th>Issued By</th><th>Note</th></tr></thead>
    <tbody>
    <?php foreach ($lics as $l): ?>
      <tr>
        <td><code style="font-size:12px"><?= Security::e($l['licence_key']) ?></code></td>
        <td>
          <span class="pos-badge <?= $l['status'] === 'active' ? 'on' : ($l['status'] === 'available' ? 'lic' : 'off') ?>">
            <?= Security::e(ucfirst($l['status'])) ?>
          </span>
        </td>
        <td><?= Security::e($l['terminal_code'] ?? '—') ?></td>
        <td><?= $l['installed_at'] ? Security::e(formatDate($l['installed_at'])) : '—' ?></td>
        <td><?= $l['expires_at'] ? Security::e(formatDate($l['expires_at'])) : '—' ?></td>
        <td><?= Security::e($l['issued_by_name'] ?? '—') ?></td>
        <td><?= Security::e($l['note'] ?? '') ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (empty($lics)): ?>
      <tr><td colspan="7" style="text-align:center;color:var(--mut);padding:20px">No licences issued yet.</td></tr>
    <?php endif; ?>
    </tbody>
    </table>
  </div>
</details>

<?php
admin_footer();
