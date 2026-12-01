<?php
/**
 * admin/branch-cash.php — "शाखाको दैनिक हिसाब · Branch daily cash" for the head office (ops2, owner 30 Nov 2026;
 * includes/branchcash.php).
 *
 * ops2 (owner 30 Nov): the Drive app's dashboard + Head Office Report, on the real books. One row per desk:
 * status chip, register cash / online / discount (frozen at submit), expenses, handed over, should be left,
 * counted, variance, and "हिसाब छैन · No entry" for a desk that sold but filed nothing. Expenses by kind with
 * a % bar and where. Verify / Approve / Return (with a reason) for the office checkers (BranchCash::mayCheck,
 * never the person who submitted); CSV (spreadsheet formula guard) and an A4 "HO Daily Collection Report".
 *
 *   ?day=YYYY-MM-DD (default today)   ?export=csv
 *
 * Read: a checker, or an office role with reports.view (never a counter / agent). Writes go through
 * api/day-close.php (CSRF, rate limit, audited).
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot();
require_once INCLUDE_PATH . '/branchcash.php';
if (!BranchCash::mayViewBoard($admin)) {
    admin_boot('reports.view');   // the panel's own "not for your role" page (a counter / agent never passes mayViewBoard)
    http_response_code(403);
    exit('Not for your role.');
}

$e     = static fn($v): string => Security::e((string) $v);
$today = todayISO();
$day   = Security::isValidDate((string) ($_GET['day'] ?? '')) ? (string) $_GET['day'] : $today;
if ($day > $today) {
    $day = $today;
}
$ready = BranchCash::ready();
$isChk = BranchCash::mayCheck($admin);
$me    = (int) ($admin['id'] ?? 0);
$board = $ready ? BranchCash::board($day) : null;

if ($board !== null && ($_GET['export'] ?? '') === 'csv') {
    Logger::audit('dayclose.export', 'counter_day_close', $day, null, ['rows' => count($board['rows'])], 'Branch cash CSV by admin #' . $me);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="branch-cash-' . $day . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    foreach (BranchCash::csvRows($board) as $r) {
        fputcsv($out, $r);
    }
    fclose($out);
    exit;
}

/* every live line of the day, per desk, for the row details */
$byDesk = [];
if ($board !== null) {
    $raw = Database::fetchAll('SELECT l.*, a.full_name AS by_name FROM counter_day_lines l LEFT JOIN admins a ON a.id = l.created_by
                                WHERE l.business_date = :d AND l.deleted_at IS NULL ORDER BY l.desk_key, l.id', ['d' => $day]);
    foreach ($raw as $l) {
        $byDesk[(string) $l['desk_key']][] = BranchCash::lineView($l);
    }
}
$company = Settings::getString('company_name', defined('APP_NAME') ? APP_NAME : 'S Hari Global');
$m = static fn(?float $v, string $c = 'INR'): string => $v === null ? '—' : BranchCash::fmt($v, $c);
$jsonFl = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

admin_header('🏦 शाखाको दैनिक हिसाब · Branch daily cash', 'branch-cash');
?>
<style>
.bc{max-width:1180px;margin:0 auto;padding:0 0 60px;font-size:15px;color:var(--ink,#1b2433)}
.bc *{box-sizing:border-box}
.bc-hero{border-radius:20px;padding:16px;color:#fff;margin:4px 0 14px;background:linear-gradient(160deg,#14315c 0%,#1d4f91 60%,#2a6fc9 100%)}
.bc-hero h1{margin:0;font-size:23px;font-weight:900;line-height:1.2}
.bc-hero .sub{font-size:14px;opacity:.95;margin-top:4px}
.bc-pick{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px;align-items:center}
.bc-pick a,.bc-pick button{display:inline-flex;align-items:center;justify-content:center;min-height:48px;padding:0 14px;border-radius:12px;background:rgba(255,255,255,.16);
  color:#fff;font-weight:800;text-decoration:none;border:0;cursor:pointer;font-size:15px}
.bc-pick input{min-height:48px;border-radius:12px;border:0;padding:0 10px;font-size:16px}
.bc-tiles{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin:0 0 14px}
.bc-tile{background:var(--card,#fff);border:1px solid var(--line,#dfe5ee);border-radius:14px;padding:12px}
.bc-tile small{display:block;font-size:12.5px;font-weight:700;color:var(--mut,#5f6b7c)}
.bc-tile b{display:block;font-size:21px;font-weight:900;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
.bc-tile.bad{border-color:#f3b5ad;background:#fff5f4}.bc-tile.bad b{color:#9b1c10}
.bc-panel{background:var(--card,#fff);border:1px solid var(--line,#dfe5ee);border-radius:16px;padding:14px;margin:0 0 14px}
.bc-panel h2{margin:0 0 10px;font-size:18px;font-weight:900}
.bc-row{border:1px solid var(--line,#dfe5ee);border-radius:14px;margin:0 0 10px;overflow:hidden}
.bc-row.noentry{border-color:#f3b5ad}
.bc-row summary{list-style:none;cursor:pointer;padding:12px;display:grid;grid-template-columns:1fr;gap:6px}
.bc-row summary::-webkit-details-marker{display:none}
.bc-name{font-weight:900;font-size:16px;overflow-wrap:anywhere}
.bc-chip{display:inline-block;padding:4px 10px;border-radius:999px;font-size:13px;font-weight:800;margin:2px 4px 2px 0;white-space:nowrap}
.bc-chip.none{background:#eceff4;color:#3b4658}.bc-chip.draft{background:#eef4ff;color:#163d7a}.bc-chip.submitted{background:#e8f6ee;color:#0d5a33}
.bc-chip.verified{background:#e7f1ff;color:#13407e}.bc-chip.approved{background:#f1ecff;color:#3e2a85}.bc-chip.returned{background:#fff3df;color:#7a4300}
.bc-chip.flag{background:#9b1c10;color:#fff}.bc-chip.warn{background:#fff0d6;color:#7a4300}
.bc-nums{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:4px 12px;font-size:14px}
.bc-nums span{display:flex;justify-content:space-between;gap:8px;border-bottom:1px dashed var(--line,#dfe5ee);padding:3px 0}
.bc-nums b{font-variant-numeric:tabular-nums;white-space:nowrap}
.bc-v.short{color:#b3261e}.bc-v.over{color:#9a5b00}.bc-v.ok{color:#0d7a43}
.bc-body{padding:0 12px 12px}
.bc-lines{list-style:none;margin:6px 0 0;padding:0;font-size:14px}
.bc-lines li{display:flex;gap:8px;justify-content:space-between;border-bottom:1px solid var(--line,#eef1f5);padding:6px 0}
.bc-lines li small{display:block;color:var(--mut,#5f6b7c)}
.bc-meta{font-size:13px;color:var(--mut,#5f6b7c);line-height:1.5;margin:8px 0}
.bc-acts{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px}
.bc-btn{min-height:48px;padding:0 16px;border-radius:12px;border:0;font-weight:900;font-size:15px;cursor:pointer;color:#fff}
.bc-btn.v{background:#1d4f91}.bc-btn.a{background:#0a8b4b}.bc-btn.r{background:#b45309}.bc-btn:disabled{opacity:.5}
.bc-cat{display:grid;grid-template-columns:minmax(0,1.3fr) minmax(0,2fr) auto;gap:8px;align-items:center;padding:6px 0;border-bottom:1px solid var(--line,#eef1f5)}
.bc-bar{height:14px;border-radius:7px;background:var(--head,#eef1f5);overflow:hidden}.bc-bar i{display:block;height:100%;background:#1f8a5f}
.bc-cat small{display:block;color:var(--mut,#5f6b7c);font-size:12px}
.bc-tools{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 14px}
.bc-tools a,.bc-tools button{display:inline-flex;align-items:center;min-height:48px;padding:0 16px;border-radius:12px;font-weight:800;text-decoration:none;border:2px solid var(--line,#dfe5ee);
  background:var(--card,#fff);color:var(--ink,#1b2433);cursor:pointer;font-size:15px}
.bc-msg{font-weight:800;min-height:1.2em;margin:0 0 10px}.bc-msg.err{color:#b3261e}.bc-msg.ok{color:#0d5a33}
#bcPrint{display:none}
@media(min-width:760px){.bc-tiles{grid-template-columns:repeat(4,minmax(0,1fr))}.bc-row summary{grid-template-columns:minmax(0,1.1fr) minmax(0,2.4fr)}.bc-nums{grid-template-columns:repeat(4,minmax(0,1fr))}}
@media print{
  body *{visibility:hidden!important}
  #bcPrint,#bcPrint *{visibility:visible!important}
  #bcPrint{display:block!important;position:absolute;left:0;top:0;width:100%;background:#fff;color:#000;font:10.5px/1.35 system-ui,sans-serif}
  @page{size:A4 landscape;margin:10mm}
}
#bcPrint h1{font-size:18px;margin:0}#bcPrint h2{font-size:13px;margin:10px 0 4px}
#bcPrint table{width:100%;border-collapse:collapse}#bcPrint th,#bcPrint td{border:1px solid #444;padding:3px 5px;text-align:left}
#bcPrint .r{text-align:right}#bcPrint .sig{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin-top:22px}
#bcPrint .sig div{border-top:1px solid #000;padding-top:4px;min-height:56px}
</style>

<div class="bc">
  <div class="bc-hero">
    <h1>🏦 शाखाको दैनिक हिसाब · Branch daily cash</h1>
    <div class="sub">📅 <?= $e(date('D, j M Y', (int) strtotime($day))) ?><?= $board !== null && $board['bs'] !== '' ? ' · ' . $e($board['bs']) : '' ?></div>
    <form class="bc-pick" method="get" action="/admin/branch-cash.php">
      <a href="/admin/branch-cash.php?day=<?= $e(addDaysISO($day, -1)) ?>" aria-label="Previous day">◀ अघिल्लो · Prev</a>
      <input type="date" name="day" value="<?= $e($day) ?>" max="<?= $e($today) ?>" aria-label="मिति · Date">
      <button type="submit">हेर्ने · Show</button>
      <?php if ($day < $today): ?><a href="/admin/branch-cash.php?day=<?= $e(addDaysISO($day, 1)) ?>">अर्को · Next ▶</a><?php endif; ?>
      <?php if ($day !== $today): ?><a href="/admin/branch-cash.php">आज · Today</a><?php endif; ?>
    </form>
  </div>

<?php if ($board === null): ?>
  <div class="bc-panel">यो सुविधा अझै तयार छैन · Not set up yet (database/upgrade-2026-11-30-ops2-branch-cash.sql).</div>
<?php else:
    $rows = $board['rows'];
    $tin  = $board['totals']['INR'] ?? null;
    $desksN = count(array_filter($rows, static fn(array $r): bool => $r['isDesk']));
    $doneN  = count(array_filter($rows, static fn(array $r): bool => $r['isDesk'] && in_array($r['status'], ['submitted', 'verified', 'approved'], true)));
    $noEnt  = count(array_filter($rows, static fn(array $r): bool => $r['noEntry']));
    $catAll = array_sum(array_map(static fn(array $c): float => (float) $c['inr'], $board['categories'])); ?>
  <?php if (!BranchCash::on()): ?><div class="bc-panel" style="border-color:#f3b5ad">यो सुविधा बन्द छ · The day account is switched off (branch_cash_on).</div><?php endif; ?>

  <div class="bc-tiles">
    <div class="bc-tile"><small>📨 बुझाएका काउन्टर · Desks submitted</small><b><?= (int) $doneN ?> / <?= (int) $desksN ?></b></div>
    <div class="bc-tile <?= $noEnt > 0 ? 'bad' : '' ?>"><small>⚠️ हिसाब छैन · No entry (sold, nothing filed)</small><b><?= (int) $noEnt ?></b></div>
    <div class="bc-tile"><small>💵 नगद · Cash (INR)</small><b><?= $e($m((float) array_sum(array_column($rows, 'cash')))) ?></b></div>
    <div class="bc-tile"><small>📲 अनलाइन · Online (INR)</small><b><?= $e($m((float) array_sum(array_column($rows, 'online')))) ?></b></div>
    <div class="bc-tile"><small>🏷️ छुट · Discount (INR)</small><b><?= $e($m((float) array_sum(array_column($rows, 'discount')))) ?></b></div>
    <div class="bc-tile"><small>🧾 खर्च · Expenses (INR, all desks)</small><b><?= $e($m($catAll)) ?></b></div>
    <div class="bc-tile"><small>🏦 बुझाएको · Handed over (INR)</small><b><?= $e($m((float) array_sum($board['handover']))) ?></b></div>
    <div class="bc-tile"><small>🧮 फरक · Variance (INR desks)</small><b class="bc-v <?= $tin !== null && abs((float) $tin['variance']) > 0.004 ? ((float) $tin['variance'] < 0 ? 'short' : 'over') : 'ok' ?>"><?= $e($m($tin !== null ? (float) $tin['variance'] : 0.0)) ?></b></div>
  </div>

  <div class="bc-tools">
    <a href="/admin/branch-cash.php?day=<?= $e($day) ?>&amp;export=csv">⬇ CSV</a>
    <button type="button" id="bcPrintBtn">🖨 HO रिपोर्ट प्रिन्ट · Print HO report (A4)</button>
    <a href="/admin/collection-report.php?day=<?= $e($day) ?>">🏢 HO दैनिक संकलन फारम · Collection report</a>
    <a href="/admin/counter-form.php?day=<?= $e($day) ?>">📄 काउन्टर फारम · Counter forms</a>
    <a href="/admin/day-memo.php?day=<?= $e($day) ?>">🧾 दैनिक मेमो · Day memo</a>
  </div>
  <div class="bc-msg" id="bcMsg" aria-live="assertive"></div>

  <div class="bc-panel">
    <h2>काउन्टर अनुसार · Desk by desk</h2>
    <?php foreach ($rows as $r):
        $cur = (string) $r['currency'];
        $mine = $r['maker'] === $me;
        $lines = $byDesk[$r['key']] ?? []; ?>
      <details class="bc-row <?= $r['noEntry'] ? 'noentry' : '' ?>" data-key="<?= $e($r['dayKey']) ?>">
        <summary>
          <div>
            <div class="bc-name"><?= $e($r['label']) ?></div>
            <span class="bc-chip <?= $e($r['status']) ?>"><?= $e($r['statusIcon'] . ' ' . $r['statusNe'] . ' · ' . $r['statusEn']) ?></span>
            <?php if ($r['noEntry']): ?><span class="bc-chip flag">⚠️ हिसाब छैन · No entry</span><?php endif; ?>
            <?php if ($r['linesChanged']): ?><span class="bc-chip warn">✏️ बुझाएपछि बदलियो · Changed after submit</span><?php endif; ?>
            <?php if ($r['registerMoved']): ?><span class="bc-chip warn">📈 रजिस्टर बदलियो · Register moved</span><?php endif; ?>
            <?php if ($cur !== 'INR'): ?><span class="bc-chip none"><?= $e($cur) ?></span><?php endif; ?>
          </div>
          <div class="bc-nums">
            <span>नगद · Cash <b><?= $e($m((float) $r['cash'])) ?></b></span>
            <span>अनलाइन · Online <b><?= $e($m((float) $r['online'])) ?></b></span>
            <span>छुट · Disc. <b><?= $e($m((float) $r['discount'])) ?></b></span>
            <span>खर्च · Exp. <b><?= $e($m((float) $r['expenses'], $cur)) ?></b></span>
            <span>बुझाएको · Handed <b><?= $e($m((float) $r['handed'], $cur)) ?></b></span>
            <span>हुनुपर्ने · Should be <b><?= $e($m($r['left'], $cur)) ?></b></span>
            <span>गनेको · Counted <b><?= $e($m($r['counted'], $cur)) ?></b></span>
            <span>फरक · Var. <b class="bc-v <?= $e($r['verdict']) ?>"><?= $r['variance'] === null ? '—' : $e(($r['variance'] > 0 ? '+' : '') . $m((float) $r['variance'], $cur)) ?></b></span>
          </div>
        </summary>
        <div class="bc-body">
          <div class="bc-meta">
            🎫 <?= (int) $r['tickets'] ?> टिकट · 🧍 <?= (int) $r['pax'] ?> यात्रु · 💰 COD <?= $e($m((float) $r['cod'])) ?> · ⏳ COD बाँकी <?= $e($m((float) $r['pending'])) ?>
            · 💵 दराज · drawer <?= $e($m((float) $r['drawer'], $cur)) ?><?= (float) $r['opening'] > 0 ? ' · खुद्रा · float ' . $e($m((float) $r['opening'], $cur)) : '' ?>
            <?php if ($r['makerName'] !== '' || $r['signed'] !== ''): ?><br>👤 <?= $e($r['makerName']) ?><?= $r['signed'] !== '' ? ' · ✍️ ' . $e($r['signed']) : '' ?> · <?= $e(substr($r['submittedAt'], 0, 16)) ?><?php endif; ?>
            <?php if ($r['verifiedBy'] !== ''): ?><br>🔍 <?= $e($r['verifiedBy']) ?> · <?= $e(substr($r['verifiedAt'], 0, 16)) ?><?php endif; ?>
            <?php if ($r['approvedBy'] !== ''): ?><br>🔒 <?= $e($r['approvedBy']) ?> · <?= $e(substr($r['approvedAt'], 0, 16)) ?><?php endif; ?>
            <?php if ($r['status'] === 'returned'): ?><br>↩️ <?= $e($r['returnedBy']) ?>: <?= $e($r['returnReason']) ?><?php endif; ?>
            <?php if ($r['note'] !== ''): ?><br>📝 <?= $e($r['note']) ?><?php endif; ?>
          </div>
          <?php if ($lines !== []): ?>
            <ul class="bc-lines">
              <?php foreach ($lines as $l): ?>
                <li><span><?= $e($l['icon'] . ' ' . $l['ne'] . ' · ' . $l['en']) ?>
                  <small><?= $e(trim(($l['trip'] !== '' ? '🚌 ' . $l['trip'] . ' ' : '') . ($l['to'] !== '' ? '👤 ' . $l['to'] . ' ' : '') . ($l['note'] !== '' ? '📝 ' . $l['note'] : ''))) ?> · <?= $e($l['at'] . ($l['by'] !== '' ? ' ' . $l['by'] : '')) ?></small></span>
                  <b><?= $e($m((float) $l['amountDesk'], $l['currency'])) ?></b></li>
              <?php endforeach; ?>
            </ul>
          <?php elseif ($r['status'] === 'none'): ?>
            <div class="bc-meta"><?= $r['noEntry'] ? '⚠️ बिक्री भयो, हिसाब आएन · Sold today, nothing filed.' : 'आज बिक्री छैन · No sales today.' ?></div>
          <?php endif; ?>
          <?php if ($r['isDesk']): ?><div class="bc-meta"><a href="/admin/day-close.php?desk=<?= $e($r['key']) ?>&amp;day=<?= $e($day) ?>">🧾 यो काउन्टरको हिसाब खोल्ने · Open this desk's account</a></div><?php endif; ?>
          <?php if ($isChk && in_array($r['status'], ['submitted', 'verified'], true)): ?>
            <div class="bc-acts">
              <?php if ($mine): ?>
                <span class="bc-meta">आफूले बुझाएको - अरूले जाँच्नुपर्छ · You submitted this - someone else must check it.</span>
              <?php else: ?>
                <?php if ($r['status'] === 'submitted'): ?><button type="button" class="bc-btn v" data-act="verify" data-ver="<?= (int) $r['version'] ?>">🔍 जाँचियो · Verify</button><?php endif; ?>
                <button type="button" class="bc-btn a" data-act="approve" data-ver="<?= (int) $r['version'] ?>">🔒 स्वीकृत · Approve</button>
                <button type="button" class="bc-btn r" data-act="return" data-ver="<?= (int) $r['version'] ?>">↩️ फर्काउने · Return</button>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </div>
      </details>
    <?php endforeach; ?>
    <?php if ($rows === []): ?><p>काउन्टर छैन · No desks.</p><?php endif; ?>
  </div>

  <div class="bc-panel">
    <h2>खर्च किसिम अनुसार · Expenses by kind (INR)</h2>
    <?php if ($board['categories'] === []): ?>
      <p style="margin:0">आज खर्च लेखिएको छैन · No expenses recorded.</p>
    <?php else: foreach ($board['categories'] as $c): ?>
      <div class="bc-cat">
        <div><b><?= $e($c['icon'] . ' ' . $c['ne']) ?></b><small><?= $e($c['en']) ?> · <?= (int) $c['n'] ?></small></div>
        <div><div class="bc-bar" role="img" aria-label="<?= $e($c['pct']) ?>%"><i style="width:<?= $e(min(100.0, (float) $c['pct'])) ?>%"></i></div><small><?= $e(implode(', ', $c['where'])) ?></small></div>
        <div style="text-align:right"><b><?= $e($m((float) $c['inr'])) ?></b><small><?= $e($c['pct']) ?>%</small></div>
      </div>
    <?php endforeach; endif; ?>
    <?php if ($board['handover'] !== []): ?>
      <h2 style="margin-top:14px">बुझाएको तरिका · Handed over by way (INR)</h2>
      <?php foreach ($board['handover'] as $k => $v): $h = BranchCash::HANDOVER[$k] ?? BranchCash::HANDOVER['cash']; ?>
        <div class="bc-cat"><div><b><?= $e($h[0] . ' ' . $h[1]) ?></b><small><?= $e($h[2]) ?></small></div><div></div><div style="text-align:right"><b><?= $e($m((float) $v)) ?></b></div></div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <div id="bcPrint" aria-hidden="true">
    <h1><?= $e($company) ?></h1>
    <div><b>मुख्य कार्यालय दैनिक सङ्कलन प्रतिवेदन · HO DAILY COLLECTION REPORT</b> — <?= $e(date('D, j M Y', (int) strtotime($day))) ?><?= $board['bs'] !== '' ? ' (' . $e($board['bs']) . ')' : '' ?></div>
    <h2>काउन्टर अनुसार · Counter-wise</h2>
    <table>
      <tr><th>काउन्टर · Desk</th><th>स्थिति · Status</th><th class="r">टिकट</th><th class="r">नगद · Cash</th><th class="r">अनलाइन · Online</th><th class="r">छुट · Disc.</th>
        <th class="r">खर्च · Exp.</th><th class="r">बुझाएको · Handed</th><th class="r">हुनुपर्ने · Should be</th><th class="r">गनेको · Counted</th><th class="r">फरक · Var.</th><th>सही · Signed</th></tr>
      <?php foreach ($rows as $r): $cur = (string) $r['currency']; ?>
        <tr><td><?= $e($r['label']) ?></td><td><?= $e($r['statusEn']) ?><?= $r['noEntry'] ? ' — NO ENTRY' : '' ?></td><td class="r"><?= (int) $r['tickets'] ?></td>
          <td class="r"><?= $e($m((float) $r['cash'])) ?></td><td class="r"><?= $e($m((float) $r['online'])) ?></td><td class="r"><?= $e($m((float) $r['discount'])) ?></td>
          <td class="r"><?= $e($m((float) $r['expenses'], $cur)) ?></td><td class="r"><?= $e($m((float) $r['handed'], $cur)) ?></td><td class="r"><?= $e($m($r['left'], $cur)) ?></td>
          <td class="r"><?= $e($m($r['counted'], $cur)) ?></td><td class="r"><?= $r['variance'] === null ? '—' : $e($m((float) $r['variance'], $cur)) ?></td><td><?= $e($r['signed']) ?></td></tr>
      <?php endforeach; ?>
    </table>
    <h2>खर्च · Expenses by kind (INR)</h2>
    <table><tr><th>किसिम · Kind</th><th class="r">रकम · Amount</th><th class="r">%</th><th>कहाँ · Where</th></tr>
      <?php foreach ($board['categories'] as $c): ?>
        <tr><td><?= $e($c['ne'] . ' · ' . $c['en']) ?></td><td class="r"><?= $e($m((float) $c['inr'])) ?></td><td class="r"><?= $e($c['pct']) ?></td><td><?= $e(implode(', ', $c['where'])) ?></td></tr>
      <?php endforeach; ?>
      <tr><td><b>जम्मा · Total</b></td><td class="r"><b><?= $e($m($catAll)) ?></b></td><td></td><td></td></tr>
    </table>
    <div class="sig"><div>तयार गर्ने · Prepared by</div><div>जाँच्ने · Checked by</div><div>स्वीकृत गर्ने · Approved by</div></div>
    <p style="font-size:9px;margin-top:10px">सिस्टमका अंक दैनिक रजिस्टरबाट, बुझाउँदा स्थिर · Register figures from the day book, frozen at submit. Printed <?= $e(date('Y-m-d H:i')) ?>.</p>
  </div>

  <script>
  (function () {
    'use strict';
    var C = <?= json_encode(['api' => '/api/day-close.php', 'csrf' => Security::csrfToken()], $jsonFl) ?>;
    var msg = function (t, ok) { var m = document.getElementById('bcMsg'); m.textContent = t || ''; m.className = 'bc-msg' + (t ? (ok ? ' ok' : ' err') : ''); };
    document.getElementById('bcPrintBtn').addEventListener('click', function () { window.print(); });
    document.querySelectorAll('.bc-row [data-act]').forEach(function (b) {
      b.addEventListener('click', function () {
        var row = b.closest('.bc-row'), act = b.getAttribute('data-act'), body = { action: act, day_key: row.getAttribute('data-key'), version: parseInt(b.getAttribute('data-ver'), 10) };
        if (act === 'return') {
          var why = window.prompt('किन फर्काउने? कारण लेख्नुहोस् · Why does it go back? Write the reason:', '');
          if (why === null) { return; }
          if (why.trim().length < 3) { msg('⚠️ कारण लेख्नुहोस् (३+ अक्षर) · Write the reason (3+ letters).', false); return; }
          body.reason = why.trim();
        } else if (!window.confirm(act === 'approve' ? 'स्वीकृत गरेपछि बदल्न मिल्दैन। स्वीकृत गर्ने? · Approved days are read-only. Approve?' : 'जाँचियो भनेर राख्ने? · Mark as verified?')) {
          return;
        }
        row.querySelectorAll('[data-act]').forEach(function (x) { x.disabled = true; });
        fetch(C.api, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': C.csrf, 'Accept': 'application/json' },
          body: JSON.stringify(body) }).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'HTTP ' + r.status }; }); })
          .then(function (j) {
            if (!j || !j.ok) { throw new Error((j && j.error) || 'Not saved'); }
            msg('✅ ' + (act === 'verify' ? 'जाँचियो · Verified' : act === 'approve' ? 'स्वीकृत · Approved' : 'फर्काइयो · Returned'), true);
            setTimeout(function () { window.location.reload(); }, 500);
          }).catch(function (err) {
            msg('⚠️ ' + (err && err.message ? err.message : 'Not saved'), false);
            row.querySelectorAll('[data-act]').forEach(function (x) { x.disabled = false; });
          });
      });
    });
  })();
  </script>
<?php endif; ?>
</div>
<?php admin_footer();
