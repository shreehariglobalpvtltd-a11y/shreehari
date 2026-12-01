<?php
/**
 * admin/day-close.php — "आजको हिसाब · Today's account" (ops2, owner 30 Nov 2026; includes/branchcash.php).
 *
 * ops2 (owner 30 Nov): the counter's evening page, for people who do not read much. The numbers the
 * system knows are big read-only tiles (tickets, passengers, cash, online, discount, COD collected,
 * COD still to collect, cash that should be in the drawer). The person only:
 *   1. taps an icon for each expense (diesel, toll, tea ...) and types the amount (+ the bus, for a bus cost),
 *   2. taps how money went to the office (cash in hand / bank / UPI / Fonepay) and to whom,
 *   3. types the cash in the drawer now (or counts it on the note pad) - SHORT / MORE shows at once,
 *   4. types their name and taps Submit. Print (A4 "Daily Counter Account" with signature boxes) and
 *      WhatsApp (to the office number) are one tap each.
 *
 * Own line only (CounterDesk::forAdmin via CounterShift::dayKeyFor) whatever counter_desk_isolation
 * says; today or yesterday. The office (BranchCash::mayCheck) may open ?desk=CODE&day=YYYY-MM-DD.
 * OFFLINE: the draft lives in this phone (localStorage, with the phone's client_uuid); lines and the
 * submit wait in an outbox and go when the signal comes back - the server takes each uuid once.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('bookings.view');
require_once INCLUDE_PATH . '/branchcash.php';

$e      = static fn($v): string => Security::e((string) $v);
$state  = null;
$err    = '';
$isChk  = BranchCash::mayCheck($admin);
if (!BranchCash::ready()) {
    $err = 'यो सुविधा अझै तयार छैन · Not set up yet (database/upgrade-2026-11-30-ops2-branch-cash.sql).';
} else {
    try {
        $state = BranchCash::state($admin, (string) ($_GET['day'] ?? ''), $isChk && isset($_GET['desk']) ? (string) $_GET['desk'] : null);
    } catch (BranchCashError $ex) {
        $err = $ex->getMessage();
    }
}
$on = BranchCash::on();

/* the office WhatsApp the share button opens (wa.me needs the country code) */
$wa = preg_replace('/\D+/', '', Settings::getString('admin_whatsapp', '')) ?? '';
if (strlen($wa) === 10) {
    $wa = '91' . $wa;
}
$company = Settings::getString('company_name', defined('APP_NAME') ? APP_NAME : 'S Hari Global');
$today   = todayISO();
$jsonFl  = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

admin_header('🧾 आजको हिसाब · Today\'s account', 'day-close');
?>
<style>
.dc{max-width:680px;margin:0 auto;padding:0 0 64px;font-size:16px;color:var(--ink,#1b2433)}
.dc *{box-sizing:border-box}
.dc-hero{position:relative;border-radius:20px;padding:16px;color:#fff;margin:4px 0 14px;overflow:hidden;
  background:linear-gradient(160deg,#0f3d2e 0%,#17694a 60%,#1f8a5f 100%);box-shadow:0 10px 24px rgba(10,40,30,.25)}
.dc-hero h1{margin:0;font-size:24px;line-height:1.2;font-weight:900;overflow-wrap:anywhere}
.dc-hero .sub{margin-top:4px;font-size:15px;opacity:.95;overflow-wrap:anywhere}
.dc-days{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px}
.dc-days a,.dc-days button{display:inline-flex;align-items:center;justify-content:center;min-height:48px;padding:0 16px;border-radius:14px;
  background:rgba(255,255,255,.16);color:#fff;font-weight:800;text-decoration:none;border:2px solid transparent;font-size:15px}
.dc-days a[aria-current="true"]{background:#fff;color:#0f3d2e}
.dc-office{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}
.dc-office select,.dc-office input{min-height:48px;border-radius:12px;border:0;padding:0 10px;font-size:16px;max-width:100%}
.dc-office button{min-height:48px;border-radius:12px;border:0;padding:0 16px;font-weight:800;background:#fff;color:#0f3d2e;font-size:15px}
.dc-banner{border-radius:16px;padding:14px;margin:0 0 14px;font-weight:800;font-size:16px;line-height:1.4;border:2px solid transparent}
.dc-banner small{display:block;font-weight:600;font-size:14px;margin-top:4px}
.dc-banner.none,.dc-banner.draft{background:#eef4ff;color:#163d7a;border-color:#c9d9f5}
.dc-banner.submitted{background:#e8f6ee;color:#0d5a33;border-color:#a9dcbf}
.dc-banner.verified{background:#e7f1ff;color:#13407e;border-color:#b5cff2}
.dc-banner.approved{background:#f1ecff;color:#3e2a85;border-color:#cfc2f3}
.dc-banner.returned{background:#fff3df;color:#7a4300;border-color:#f1c886}
.dc-banner.bad{background:#ffe8e5;color:#9b1c10;border-color:#f3b5ad}
.dc-chip{display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border-radius:999px;font-size:14px;font-weight:800;margin:0 0 12px;background:#e8f6ee;color:#0d5a33}
.dc-chip.off{background:#ffe8e5;color:#9b1c10}.dc-chip.send{background:#fff3df;color:#7a4300}
.dc-tiles{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin:0 0 16px}
.dc-tile{background:var(--card,#fff);border:1px solid var(--line,#dfe5ee);border-radius:16px;padding:12px;min-height:88px}
.dc-tile .ic{font-size:24px;line-height:1}
.dc-tile small{display:block;font-size:13px;font-weight:700;color:var(--mut,#5f6b7c);margin-top:4px;line-height:1.25}
.dc-tile b{display:block;font-size:22px;font-weight:900;font-variant-numeric:tabular-nums;margin-top:2px;overflow-wrap:anywhere}
.dc-tile.big{grid-column:1/-1;background:#0f3d2e;color:#fff;border-color:#0f3d2e}
.dc-tile.big small{color:#cfe9dc}.dc-tile.big b{font-size:30px}
.dc-sec{background:var(--card,#fff);border:1px solid var(--line,#dfe5ee);border-radius:18px;padding:14px;margin:0 0 16px}
.dc-sec h2{margin:0 0 4px;font-size:20px;font-weight:900;line-height:1.25}
.dc-sec h2 .n{display:inline-flex;width:34px;height:34px;border-radius:50%;background:#0f3d2e;color:#fff;align-items:center;justify-content:center;margin-right:6px;font-size:17px}
.dc-sec .hint{font-size:14px;color:var(--mut,#5f6b7c);margin:0 0 10px;line-height:1.4}
.dc-grp{font-size:14px;font-weight:800;margin:10px 0 6px;color:var(--mut,#5f6b7c)}
.dc-cats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px}
.dc-cat{min-height:78px;border-radius:14px;border:2px solid var(--line,#dfe5ee);background:var(--head,#f4f6fa);color:var(--ink,#1b2433);
  display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;padding:6px 4px;cursor:pointer;font:inherit;text-align:center;
  box-shadow:0 3px 0 var(--line,#dfe5ee)}
.dc-cat:active{transform:translateY(2px);box-shadow:0 1px 0 var(--line,#dfe5ee)}
.dc-cat .ic{font-size:28px;line-height:1}
.dc-cat b{font-size:14px;font-weight:800;line-height:1.15}
.dc-cat small{font-size:11px;color:var(--mut,#5f6b7c);line-height:1.1}
.dc-cat:disabled{opacity:.45}
.dc-list{list-style:none;margin:12px 0 0;padding:0}
.dc-list li{display:flex;gap:10px;align-items:center;padding:10px;border:1px solid var(--line,#dfe5ee);border-radius:14px;margin-top:8px}
.dc-list li .ic{font-size:26px;flex:0 0 auto}
.dc-list li .tx{flex:1 1 auto;min-width:0;line-height:1.3}
.dc-list li .tx b{font-size:16px}
.dc-list li .tx small{display:block;font-size:13px;color:var(--mut,#5f6b7c);overflow-wrap:anywhere}
.dc-list li .am{font-weight:900;font-size:18px;font-variant-numeric:tabular-nums;white-space:nowrap}
.dc-list li.wait{border-style:dashed;opacity:.85}
.dc-x{min-width:48px;min-height:48px;border-radius:12px;border:2px solid #f3b5ad;background:#fff5f4;color:#9b1c10;font-size:20px;font-weight:900;cursor:pointer}
.dc-empty{font-size:14px;color:var(--mut,#5f6b7c);margin:10px 0 0}
.dc-in{display:block;margin:10px 0 0;font-size:15px;font-weight:800}
.dc-in input,.dc-in textarea{display:block;width:100%;margin-top:6px;min-height:56px;border:2px solid var(--line,#dfe5ee);border-radius:14px;padding:10px 14px;
  font-size:22px;font-weight:800;background:var(--card,#fff);color:var(--ink,#1b2433);font-variant-numeric:tabular-nums}
.dc-in.small input,.dc-in textarea{font-size:17px;font-weight:600}
.dc-in input:focus{border-color:#1f8a5f;outline:none}
.dc-in input[readonly]{background:var(--head,#f4f6fa)}
.dc-hintbtn{margin-top:8px;min-height:48px;border-radius:12px;border:2px dashed #1f8a5f;background:#eef9f3;color:#0d5a33;font-weight:800;padding:0 14px;cursor:pointer;font-size:15px}
.dc-pad{display:grid;grid-template-columns:repeat(auto-fill,minmax(140px,1fr));gap:8px;margin:10px 0 0}
.dc-pad label{display:flex;align-items:center;gap:8px;border:1px solid var(--line,#dfe5ee);border-radius:12px;padding:6px 8px 6px 12px;font-weight:800}
.dc-pad label span{flex:0 0 58px;font-variant-numeric:tabular-nums}
.dc-pad input{width:100%;min-height:48px;border:0;background:var(--head,#f4f6fa);border-radius:10px;text-align:center;font-size:20px;font-weight:800;color:var(--ink,#1b2433)}
details.dc-more{margin-top:12px}
details.dc-more summary{cursor:pointer;min-height:48px;display:flex;align-items:center;font-weight:800;color:#17694a;font-size:15px}
.dc-led{width:100%;border-collapse:collapse;font-size:16px;margin-top:6px}
.dc-led td{padding:9px 4px;border-bottom:1px solid var(--line,#dfe5ee);line-height:1.3}
.dc-led td:last-child{text-align:right;font-weight:900;font-variant-numeric:tabular-nums;white-space:nowrap}
.dc-led tr.tot td{font-size:18px;border-bottom:2px solid var(--ink,#1b2433)}
.dc-verdict{margin-top:12px;border-radius:16px;padding:16px;font-size:22px;font-weight:900;text-align:center;background:var(--head,#f4f6fa)}
.dc-verdict.ok{background:#e1f6ea;color:#0d5a33}.dc-verdict.short{background:#ffe3df;color:#9b1c10}.dc-verdict.over{background:#fff0d6;color:#7a4300}
.dc-acts{display:grid;grid-template-columns:1fr;gap:10px;margin:4px 0 16px}
.dc-btn{display:flex;align-items:center;justify-content:center;gap:8px;min-height:60px;border-radius:16px;border:0;font:900 19px/1.1 system-ui,sans-serif;
  cursor:pointer;color:#fff;text-decoration:none;text-align:center;padding:8px 12px}
.dc-btn small{display:block;font-size:12px;font-weight:700;opacity:.9}
.dc-go{background:#0a8b4b;box-shadow:0 5px 0 #06642f}.dc-go:active{transform:translateY(3px);box-shadow:0 2px 0 #06642f}
.dc-go:disabled{opacity:.5}
.dc-two{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.dc-pr{background:#14315c;box-shadow:0 5px 0 #0a1b33}.dc-wa{background:#1f9d55;box-shadow:0 5px 0 #15703c}
.dc-msg{font-size:15px;font-weight:800;min-height:1.2em;margin:0 0 10px}
.dc-msg.err{color:#b3261e}.dc-msg.ok{color:#0d5a33}
.dc-sheet{position:fixed;inset:0;background:rgba(10,20,30,.55);display:flex;align-items:flex-end;justify-content:center;z-index:9999}
.dc-sheet[hidden]{display:none}
.dc-card{background:var(--card,#fff);color:var(--ink,#1b2433);width:100%;max-width:560px;max-height:92vh;overflow:auto;border-radius:22px 22px 0 0;padding:16px 16px 22px}
.dc-card h3{margin:0 0 6px;font-size:22px;font-weight:900}
.dc-trips{display:grid;gap:8px;margin-top:8px}
.dc-trip{min-height:52px;border-radius:12px;border:2px solid var(--line,#dfe5ee);background:var(--head,#f4f6fa);text-align:left;padding:8px 12px;font:700 15px/1.25 system-ui,sans-serif;color:var(--ink,#1b2433);cursor:pointer}
.dc-trip[aria-pressed="true"]{border-color:#0a8b4b;background:#e1f6ea;color:#0d5a33}
.dc-cancel{background:var(--head,#eceff4);color:var(--ink,#1b2433);box-shadow:0 5px 0 var(--line,#cfd6e1)}
.dc-note{font-size:13px;color:var(--mut,#5f6b7c);line-height:1.45;margin:8px 0 0}
#dcPrint{display:none}
@media(min-width:600px){.dc-tiles{grid-template-columns:repeat(4,minmax(0,1fr))}.dc-cats{grid-template-columns:repeat(4,minmax(0,1fr))}.dc-acts{grid-template-columns:2fr 1fr 1fr}.dc-two{display:contents}}
@media(max-width:360px){.dc-hero h1{font-size:21px}.dc-tile b{font-size:19px}.dc-cat .ic{font-size:25px}.dc-btn{font-size:17px}}
@media print{
  body *{visibility:hidden!important}
  #dcPrint,#dcPrint *{visibility:visible!important}
  #dcPrint{display:block!important;position:absolute;left:0;top:0;width:100%;color:#000;background:#fff;font:12px/1.4 system-ui,sans-serif}
  @page{size:A4 portrait;margin:12mm}
}
#dcPrint h1{font-size:20px;margin:0}#dcPrint h2{font-size:14px;margin:12px 0 4px}
#dcPrint table{width:100%;border-collapse:collapse}#dcPrint td,#dcPrint th{border:1px solid #444;padding:4px 6px;text-align:left}
#dcPrint .r{text-align:right}#dcPrint .sig{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin-top:22px}
#dcPrint .sig div{border-top:1px solid #000;padding-top:4px;min-height:64px;font-size:11px}
</style>

<div class="dc" id="dc">
<?php if ($state === null): ?>
  <div class="dc-hero"><h1>🧾 आजको हिसाब</h1><div class="sub">Today's account</div></div>
  <div class="dc-banner bad"><?= $e($err !== '' ? $err : 'Could not open the day account.') ?></div>
<?php else:
    $S   = $state;
    $f   = $S['figures'];
    $cur = (string) $S['currency'];
    $m   = static fn(float $v, string $c = ''): string => BranchCash::fmt($v, $c !== '' ? $c : $cur);
    $yday = addDaysISO($today, -1); ?>
  <div class="dc-hero">
    <h1>🧾 आजको हिसाब · Today's account</h1>
    <div class="sub">📍 <?= $e($S['label']) ?></div>
    <div class="sub">📅 <?= $e(date('D, j M Y', (int) strtotime($S['day']))) ?><?= $S['bs'] !== '' ? ' · ' . $e($S['bs']) : '' ?></div>
    <div class="dc-days">
      <a href="/admin/day-close.php?day=<?= $e($today) ?><?= $isChk && isset($_GET['desk']) ? '&amp;desk=' . $e($S['desk']) : '' ?>" aria-current="<?= $S['day'] === $today ? 'true' : 'false' ?>">आज · Today</a>
      <a href="/admin/day-close.php?day=<?= $e($yday) ?><?= $isChk && isset($_GET['desk']) ? '&amp;desk=' . $e($S['desk']) : '' ?>" aria-current="<?= $S['day'] === $yday ? 'true' : 'false' ?>">हिजो · Yesterday</a>
      <?php if ($isChk): ?><a href="/admin/branch-cash.php?day=<?= $e($S['day']) ?>">🏦 सबै शाखा · All branches</a><?php endif; ?>
    </div>
    <?php if ($isChk): ?>
      <form class="dc-office" method="get" action="/admin/day-close.php">
        <select name="desk" aria-label="Desk · काउन्टर">
          <?php foreach (CounterDesk::all() as $code => $d): ?>
            <option value="<?= $e($code) ?>" <?= (string) $code === $S['desk'] ? 'selected' : '' ?>><?= $e(CounterDesk::label((string) $code)) ?></option>
          <?php endforeach; ?>
        </select>
        <input type="date" name="day" max="<?= $e($today) ?>" value="<?= $e($S['day']) ?>" aria-label="Date · मिति">
        <button type="submit">खोल्नुहोस् · Open</button>
      </form>
    <?php endif; ?>
  </div>

  <?php if (!$on): ?><div class="dc-banner bad">यो सुविधा बन्द छ · The day account is switched off (branch_cash_on).</div><?php endif; ?>
  <div id="dcBanner" class="dc-banner <?= $e($S['status']) ?>" aria-live="polite"></div>
  <div id="dcChip" class="dc-chip" aria-live="polite">📶 जडान छ · Online</div>

  <div class="dc-tiles" id="dcTiles">
    <div class="dc-tile"><div class="ic">🎫</div><small>टिकट · Tickets</small><b><?= (int) $f['tickets'] ?></b></div>
    <div class="dc-tile"><div class="ic">🧍</div><small>यात्रु · Passengers</small><b><?= (int) $f['pax'] ?></b></div>
    <div class="dc-tile"><div class="ic">💵</div><small>नगद · Cash</small><b><?= $e($m((float) $f['cash'], 'INR')) ?></b><?php if ($cur !== 'INR'): ?><small>दराजमा · in drawer <?= $e($m((float) $f['drawer'])) ?></small><?php endif; ?></div>
    <div class="dc-tile"><div class="ic">📲</div><small>अनलाइन · Online</small><b><?= $e($m((float) $f['online'], 'INR')) ?></b></div>
    <div class="dc-tile"><div class="ic">🏷️</div><small>छुट · Discount</small><b><?= $e($m((float) $f['discount'], 'INR')) ?></b></div>
    <div class="dc-tile"><div class="ic">💰</div><small>COD उठेको · COD collected (नगदभित्रै · in cash)</small><b><?= $e($m((float) $f['cod'], 'INR')) ?></b></div>
    <div class="dc-tile"><div class="ic">⏳</div><small>COD बाँकी · COD to collect<?= $f['pendingN'] !== null ? ' (' . (int) $f['pendingN'] . ')' : '' ?></small><b><?= $e($m((float) $f['pending'], 'INR')) ?></b></div>
    <div class="dc-tile big"><small>🧮 दराजमा हुनुपर्ने · Should be in the drawer</small><b id="dcLeftTile"><?= $e($m((float) $f['left'])) ?></b><small id="dcLeftHow"></small></div>
  </div>
  <?php if ($S['registerMoved']): ?>
    <div class="dc-banner returned">📈 बुझाएपछि रजिस्टर बदलियो · The register changed after this was submitted: now <?= $e($m((float) $S['drawerNow'])) ?> in the drawer.
      <small><?= $S['editable'] ? 'फेरि बुझाउँदा नयाँ अंक राखिन्छ · Submitting again freezes the new figures.' : 'अफिसलाई जानकारी छ · The office sees this on its board.' ?></small></div>
  <?php endif; ?>

  <section class="dc-sec" id="dcExpSec">
    <h2><span class="n">१</span>खर्च · Expenses</h2>
    <p class="hint">दराजबाट तिरेको हरेक खर्चको चित्र थिच्नुहोस्, रकम लेख्नुहोस्। · Tap the picture for each cost paid from the drawer and type the amount.</p>
    <div id="dcCatsWrap">
      <div class="dc-grp">🚌 बसको खर्च · Bus costs</div>
      <div class="dc-cats">
        <?php foreach (BranchCash::CATEGORIES as $k => $c): if (!$c[4]) { continue; } ?>
          <button type="button" class="dc-cat" data-kind="expense" data-cat="<?= $e($k) ?>"><span class="ic"><?= $c[0] ?></span><b><?= $e($c[1]) ?></b><small><?= $e($c[2]) ?></small></button>
        <?php endforeach; ?>
      </div>
      <div class="dc-grp">🏢 काउन्टरको खर्च · Desk costs</div>
      <div class="dc-cats">
        <?php foreach (BranchCash::CATEGORIES as $k => $c): if ($c[4]) { continue; } ?>
          <button type="button" class="dc-cat" data-kind="expense" data-cat="<?= $e($k) ?>"><span class="ic"><?= $c[0] ?></span><b><?= $e($c[1]) ?></b><small><?= $e($c[2]) ?></small></button>
        <?php endforeach; ?>
      </div>
    </div>
    <ul class="dc-list" id="dcExpList"></ul>
  </section>

  <section class="dc-sec" id="dcHandSec">
    <h2><span class="n">२</span>अफिसलाई बुझाएको · Handed to office</h2>
    <p class="hint">अफिसलाई दिएको वा बैंकमा जम्मा गरेको पैसा। · Money given to the office or put in the bank.</p>
    <div class="dc-cats" id="dcHandWrap">
      <?php foreach (BranchCash::HANDOVER as $k => $h): ?>
        <button type="button" class="dc-cat" data-kind="handover" data-method="<?= $e($k) ?>"><span class="ic"><?= $h[0] ?></span><b><?= $e($h[1]) ?></b><small><?= $e($h[2]) ?></small></button>
      <?php endforeach; ?>
    </div>
    <ul class="dc-list" id="dcHandList"></ul>
  </section>

  <section class="dc-sec" id="dcCountSec">
    <h2><span class="n">३</span>गन्ती · Count the drawer</h2>
    <label class="dc-in">🖐️ अहिले दराजमा कति नगद छ? · Cash in the drawer now (<?= $e($S['symbol']) ?>)
      <input type="text" id="dcCounted" inputmode="decimal" autocomplete="off" placeholder="0"></label>
    <details class="dc-more" id="dcPadBox">
      <summary>🧮 नोट गनेर भर्ने · Count by notes</summary>
      <div class="dc-pad" id="dcPad">
        <?php foreach ($S['notes'] as $d): ?>
          <label><span><?= $e($S['symbol']) ?><?= (int) $d ?> ×</span><input type="text" inputmode="numeric" data-d="<?= (int) $d ?>" placeholder="0" aria-label="<?= (int) $d ?> notes"></label>
        <?php endforeach; ?>
      </div>
    </details>
    <details class="dc-more" id="dcOpenBox">
      <summary>💰 बिहान दराजमा खुद्रा थियो? · Change float at the start?</summary>
      <label class="dc-in small">सुरुको खुद्रा · Opening float (<?= $e($S['symbol']) ?>)
        <input type="text" id="dcOpening" inputmode="decimal" autocomplete="off" placeholder="0"></label>
      <?php if ($S['lastCount'] !== null): ?>
        <button type="button" class="dc-hintbtn" id="dcLastBtn">↩️ <?= $e(date('j M', (int) strtotime($S['lastCount']['day']))) ?> मा गनेको <?= $e($m((float) $S['lastCount']['counted'])) ?> राख्ने · Use the last count</button>
      <?php endif; ?>
    </details>
    <?php if ($cur === 'INR'): ?>
      <details class="dc-more">
        <summary>🇳🇵 नेपाली रुपैयाँ पनि छ? · Also holding NPR?</summary>
        <label class="dc-in small">गनेको NPR · NPR counted (optional)
          <input type="text" id="dcNpr" inputmode="decimal" autocomplete="off" placeholder="0"></label>
      </details>
    <?php endif; ?>
    <table class="dc-led" id="dcLedger" aria-label="हिसाब · The sum"></table>
    <div class="dc-verdict" id="dcVerdict" aria-live="polite">—</div>
  </section>

  <section class="dc-sec" id="dcSignSec">
    <h2><span class="n">४</span>सही · Sign</h2>
    <label class="dc-in small">✍️ आफ्नो पूरा नाम · Your full name
      <input type="text" id="dcSign" maxlength="120" autocomplete="name" placeholder="<?= $e((string) ($admin['full_name'] ?? '')) ?>"></label>
    <label class="dc-in small">📝 टिप्पणी (चाहे) · Note (optional)
      <input type="text" id="dcNote" maxlength="255" autocomplete="off"></label>
  </section>

  <div class="dc-msg" id="dcMsg" aria-live="assertive"></div>
  <div class="dc-acts">
    <button type="button" class="dc-btn dc-go" id="dcSubmit">✔ हिसाब बुझाउने<small>Submit to the office</small></button>
    <div class="dc-two">
      <button type="button" class="dc-btn dc-pr" id="dcPrintBtn">🖨 प्रिन्ट<small>Print A4</small></button>
      <a class="dc-btn dc-wa" id="dcWa" href="#" target="_blank" rel="noopener">💬 WhatsApp<small>अफिसलाई · to office</small></a>
    </div>
    <?php /* acct1 (owner 1 Dec 2026): the same day on the owner's paper form, filled by the system */ ?>
    <a class="dc-btn dc-pr" href="/admin/counter-form.php?day=<?= $e($state !== null ? (string) $state['day'] : $today) ?><?= $state !== null && $isChk ? '&amp;desk=' . $e((string) $state['desk']) : '' ?>" style="text-decoration:none;text-align:center">📄 दैनिक काउन्टर हिसाब फारम<small>Counter form · print / WhatsApp</small></a>
  </div>
  <p class="dc-note">💡 अंक रजिस्टरबाट आउँछन्; टिकट, नगद, अनलाइन यहाँ बदलिँदैन। तपाईंले खर्च, बुझाएको र गनेको नगद मात्र लेख्ने। इन्टरनेट गए पनि यहीँ सेभ हुन्छ, आएपछि आफैं पठाउँछ।
    · The figures come from the register; you type only the expenses, the handover and the cash you counted. Without signal it is kept on this phone and sent when the signal is back.</p>

  <div class="dc-sheet" id="dcSheet" hidden role="dialog" aria-modal="true" aria-labelledby="dcSheetT">
    <div class="dc-card">
      <h3 id="dcSheetT">—</h3>
      <label class="dc-in">रकम · Amount (<?= $e($S['symbol']) ?>)
        <input type="text" id="dcAmt" inputmode="decimal" autocomplete="off" placeholder="0"></label>
      <div id="dcTripBox">
        <div class="dc-in">🚌 कुन बसको? · Which bus?</div>
        <div class="dc-trips" id="dcTrips"></div>
      </div>
      <label class="dc-in small" id="dcToBox">👤 कसलाई दिनुभयो? · Given to whom?
        <input type="text" id="dcTo" maxlength="120" autocomplete="off"></label>
      <label class="dc-in small">📝 टिप्पणी (चाहे) · Note (optional)
        <input type="text" id="dcLineNote" maxlength="200" autocomplete="off"></label>
      <div class="dc-msg" id="dcSheetMsg"></div>
      <div class="dc-two" style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
        <button type="button" class="dc-btn dc-cancel" id="dcSheetNo">✕ रद्द<small>Cancel</small></button>
        <button type="button" class="dc-btn dc-go" id="dcSheetYes">✔ राख्ने<small>Save</small></button>
      </div>
    </div>
  </div>

  <div id="dcPrint" aria-hidden="true"></div>

  <script>
  (function () {
    'use strict';
    var C = <?= json_encode(['api' => '/api/day-close.php', 'csrf' => Security::csrfToken(), 'desk' => $isChk && isset($_GET['desk']) ? $S['desk'] : '',
        'key' => 'shg_dayclose_' . $S['desk'] . '_' . $S['day'], 'wa' => $wa, 'company' => $company, 'me' => (string) ($admin['full_name'] ?? ''),
        'cats' => BranchCash::CATEGORIES, 'methods' => BranchCash::HANDOVER, 'status' => BranchCash::STATUS, 'on' => $on], $jsonFl) ?>;
    var S = <?= json_encode($S, $jsonFl) ?>;
    var el = function (id) { return document.getElementById(id); };
    var store = {
      get: function () { try { return JSON.parse(window.localStorage.getItem(C.key) || 'null'); } catch (x) { return null; } },
      set: function (v) { try { window.localStorage.setItem(C.key, JSON.stringify(v)); } catch (x) {} }
    };
    function uuid() {
      if (window.crypto && typeof window.crypto.randomUUID === 'function') { return window.crypto.randomUUID(); }
      var b = new Uint8Array(16), i, h = [];
      if (window.crypto && window.crypto.getRandomValues) { window.crypto.getRandomValues(b); } else { for (i = 0; i < 16; i++) { b[i] = Math.floor(Math.random() * 256); } }
      b[6] = (b[6] & 15) | 64; b[8] = (b[8] & 63) | 128;
      for (i = 0; i < 16; i++) { h.push((b[i] + 256).toString(16).slice(1)); }
      return h.slice(0, 4).join('') + '-' + h.slice(4, 6).join('') + '-' + h.slice(6, 8).join('') + '-' + h.slice(8, 10).join('') + '-' + h.slice(10).join('');
    }
    function fresh(keepSign) {
      return { day: S.day, desk: S.desk, uuid: uuid(), counted: '', npr: '', opening: '', note: '', sign: keepSign || '', denoms: {}, adds: [], removes: [], submit: null };
    }
    var D = store.get();
    if (!D || D.day !== S.day || D.desk !== S.desk) { D = fresh(''); }
    D.adds = D.adds || []; D.removes = D.removes || []; D.denoms = D.denoms || {};
    if (S.row && D.counted === '' && !D.submit) {   // a saved day: show what was saved
      D.counted = String(S.row.counted); D.note = S.row.note || ''; D.opening = S.row.opening ? String(S.row.opening) : '';
      if (S.row.countedNpr !== null) { D.npr = String(S.row.countedNpr); }
    }
    function save() { store.set(D); }
    function num(v) { var s = String(v === null || v === undefined ? '' : v).replace(/[^0-9.]/g, ''); var n = parseFloat(s); return isFinite(n) ? n : 0; }
    function r2(n) { return Math.round(n * 100) / 100; }
    function money(n, cur) {
      cur = cur || S.currency;
      var t = Math.abs(n).toLocaleString('en-IN', { maximumFractionDigits: 2 });
      return (n < 0 ? '−' : '') + (cur === 'NPR' ? 'रू ' : '₹') + t;
    }
    function esc(s) { return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function msg(t, ok) { var m = el('dcMsg'); m.textContent = t || ''; m.className = 'dc-msg' + (t ? (ok ? ' ok' : ' err') : ''); }

    /* ---------- the sums (the server lines + what still waits on this phone) ---------- */
    function totals() {
      var f = S.figures;
      if (!S.editable && S.row) {
        return { exp: f.expenses, hand: f.handed, opening: f.opening, drawer: f.drawer, left: f.left, counted: f.counted, variance: f.variance };
      }
      var exp = 0, hand = 0;
      S.lines.forEach(function (l) { if (D.removes.indexOf(l.id) >= 0) { return; } if (l.kind === 'handover') { hand += l.amountDesk; } else { exp += l.amountDesk; } });
      S.tripCosts.forEach(function (t) { exp += t.amountDesk; });
      D.adds.forEach(function (a) { if (a.kind === 'handover') { hand += num(a.amount); } else { exp += num(a.amount); } });
      var opening = num(D.opening), left = r2(opening + f.drawer - exp - hand);
      var counted = D.counted === '' ? null : num(D.counted);
      return { exp: r2(exp), hand: r2(hand), opening: opening, drawer: f.drawer, left: left, counted: counted, variance: counted === null ? null : r2(counted - left) };
    }
    function verdict(v) {
      if (v === null || v === undefined) { return ''; }
      if (Math.abs(v) <= (S.tolerance || 0) + 0.004) { return 'ok'; }
      return v < 0 ? 'short' : 'over';
    }
    function verdictText(v) {
      var k = verdict(v);
      if (k === 'ok') { return '✅ मिल्यो · Matches'; }
      if (k === 'short') { return '🔴 कम ' + money(Math.abs(v)) + ' · SHORT'; }
      if (k === 'over') { return '🟠 बढी ' + money(v) + ' · MORE'; }
      return 'गनेको नगद लेख्नुहोस् · Type the cash you counted';
    }

    /* ---------- drawing ---------- */
    function lineLi(l, waiting) {
      var by = l.trip ? '🚌 ' + l.trip : (l.to ? '👤 ' + l.to : '');
      return '<li' + (waiting ? ' class="wait"' : '') + '><span class="ic">' + esc(l.icon) + '</span><span class="tx"><b>' + esc(l.ne) + '</b> · ' + esc(l.en)
        + (by ? '<small>' + esc(by) + '</small>' : '') + (l.note ? '<small>📝 ' + esc(l.note) + '</small>' : '')
        + '<small>' + (waiting ? '⏳ पठाउन बाँकी · waiting to send' : esc((l.at || '') + (l.by ? ' · ' + l.by : ''))) + '</small></span>'
        + '<span class="am">' + money(waiting ? num(l.amount) : l.amountDesk) + '</span>'
        + (S.editable ? '<button type="button" class="dc-x" data-rm="' + esc(waiting ? 'u:' + l.client_uuid : 'i:' + l.id) + '" aria-label="हटाउने · Remove">✕</button>' : '')
        + '</li>';
    }
    function pendView(a) {
      var c = a.kind === 'handover' ? C.methods[a.method] : C.cats[a.category];
      c = c || ['➕', 'अन्य', 'Other'];
      var trip = '';
      if (a.schedule_id) { S.trips.forEach(function (t) { if (t.id === a.schedule_id) { trip = t.label; } }); }
      return { client_uuid: a.client_uuid, kind: a.kind, icon: c[0], ne: c[1], en: c[2], amount: a.amount, to: a.to || '', trip: trip, note: a.note || '' };
    }
    function drawLists() {
      var ex = [], ho = [];
      S.lines.forEach(function (l) { if (D.removes.indexOf(l.id) >= 0) { return; } (l.kind === 'handover' ? ho : ex).push(lineLi(l, false)); });
      S.tripCosts.forEach(function (t) {
        ex.push('<li><span class="ic">' + esc(t.icon) + '</span><span class="tx"><b>' + esc(t.ne) + '</b> · ' + esc(t.en)
          + '<small>🚌 ' + esc(t.trip || '') + '</small><small>ट्रिप खर्चबाट · from Trip expenses</small></span><span class="am">' + money(t.amountDesk) + '</span></li>');
      });
      D.adds.forEach(function (a) { (a.kind === 'handover' ? ho : ex).push(lineLi(pendView(a), true)); });
      el('dcExpList').innerHTML = ex.length ? ex.join('') : '<li class="dc-empty" style="border:0">खर्च छैन · No expenses yet</li>';
      el('dcHandList').innerHTML = ho.length ? ho.join('') : '<li class="dc-empty" style="border:0">केही बुझाएको छैन · Nothing handed over yet</li>';
    }
    function draw() {
      var t = totals(), st = S.status, row = S.row, b = el('dcBanner');
      var head = { none: '✍️ आजको हिसाब भर्नुहोस् · Fill in today\'s account', draft: '✍️ हिसाब भर्दैछ · Being filled - submit when done',
        submitted: '📨 बुझायो · Submitted - अफिसले जाँच्न बाकी · waiting for the office', verified: '🔍 अफिसले जाँच्यो · Verified by the office',
        approved: '🔒 स्वीकृत · Approved - बदल्न मिल्दैन · read-only', returned: '↩️ अफिसले फर्कायो · Returned by the office - सच्याएर फेरि बुझाउनुहोस् · fix and submit again' }[st] || st;
      var small = '';
      if (row) {
        small = (row.makerName ? '👤 ' + row.makerName + ' · ' : '') + (row.submittedAt ? row.submittedAt.slice(0, 16) : '');
        if (st === 'verified' && row.verifiedBy) { small += ' · 🔍 ' + row.verifiedBy + ' ' + row.verifiedAt.slice(0, 16); }
        if (st === 'approved' && row.approvedBy) { small += ' · 🔒 ' + row.approvedBy + ' ' + row.approvedAt.slice(0, 16); }
        if (st === 'returned') { small = '💬 ' + (row.returnReason || '') + (row.returnedBy ? ' — ' + row.returnedBy : ''); }
      }
      if (S.linesChanged && S.editable) { small += (small ? ' · ' : '') + '⚠️ बुझाएपछि खर्च बदलियो - फेरि बुझाउनुहोस् · lines changed - submit again'; }
      b.className = 'dc-banner ' + st;
      b.innerHTML = esc(head) + (small ? '<small>' + esc(small) + '</small>' : '');
      el('dcLeftTile').textContent = money(t.left);
      el('dcLeftHow').textContent = 'नगद ' + money(t.drawer) + (t.opening ? ' + खुद्रा ' + money(t.opening) : '') + ' − खर्च ' + money(t.exp) + ' − बुझाएको ' + money(t.hand);
      drawLists();
      var L = [['💵 आजको नगद (दराज) · Cash taken today', money(t.drawer)]];
      if (t.opening) { L.push(['➕ सुरुको खुद्रा · Opening float', money(t.opening)]); }
      L.push(['➖ खर्च · Expenses', money(t.exp)], ['➖ अफिसलाई बुझाएको · Handed to office', money(t.hand)]);
      var html = L.map(function (r) { return '<tr><td>' + esc(r[0]) + '</td><td>' + esc(r[1]) + '</td></tr>'; }).join('')
        + '<tr class="tot"><td>🧮 दराजमा हुनुपर्ने · Should be in drawer</td><td>' + esc(money(t.left)) + '</td></tr>'
        + '<tr><td>🖐️ गनेको · Counted</td><td>' + (t.counted === null ? '—' : esc(money(t.counted))) + '</td></tr>';
      el('dcLedger').innerHTML = html;
      var v = el('dcVerdict');
      v.className = 'dc-verdict ' + (verdict(t.variance) === 'over' ? 'over' : verdict(t.variance));
      v.textContent = verdictText(t.variance);
      var can = S.editable && C.on;
      ['dcCatsWrap', 'dcHandWrap'].forEach(function (id) { el(id).style.display = can ? '' : 'none'; });
      ['dcCounted', 'dcOpening', 'dcNpr', 'dcSign', 'dcNote'].forEach(function (id) { var i = el(id); if (i) { i.disabled = !can; } });
      el('dcPad').querySelectorAll('input').forEach(function (i) { i.disabled = !can; });
      el('dcSubmit').style.display = can ? '' : 'none';
      el('dcSubmit').disabled = !!D.submit;
      el('dcWa').href = 'https://wa.me/' + (C.wa || '') + '?text=' + encodeURIComponent(shareText(t));
      chip();
    }
    function chip() {
      var c = el('dcChip'), n = D.adds.length + D.removes.length + (D.submit ? 1 : 0);
      if (navigator.onLine === false) { c.className = 'dc-chip off'; c.textContent = '📴 इन्टरनेट छैन · Offline' + (n ? ' — ' + n + ' पठाउन बाँकी · waiting' : ''); return; }
      if (busy || n) { c.className = 'dc-chip send'; c.textContent = '⏳ पठाउँदै · Sending' + (n ? ' (' + n + ')' : ''); return; }
      c.className = 'dc-chip'; c.textContent = '📶 जडान छ · Online — सबै सेभ · all saved';
    }
    function shareText(t) {
      var f = S.figures, ex = {}, ho = [];
      S.lines.forEach(function (l) { if (D.removes.indexOf(l.id) >= 0) { return; } if (l.kind === 'handover') { ho.push(l.ne + ' ' + money(l.amountDesk) + (l.to ? ' → ' + l.to : '')); } else { ex[l.ne] = (ex[l.ne] || 0) + l.amountDesk; } });
      S.tripCosts.forEach(function (x) { ex[x.ne] = (ex[x.ne] || 0) + x.amountDesk; });
      D.adds.forEach(function (a) { var p = pendView(a); if (a.kind === 'handover') { ho.push(p.ne + ' ' + money(num(a.amount)) + (a.to ? ' → ' + a.to : '')); } else { ex[p.ne] = (ex[p.ne] || 0) + num(a.amount); } });
      var exT = Object.keys(ex).map(function (k) { return k + ' ' + money(ex[k]); }).join(', ');
      var s = '🧾 दैनिक काउन्टर हिसाब · Daily counter account\n' + S.label + ' · ' + S.day + (S.bs ? ' (' + S.bs + ')' : '') + '\n'
        + 'टिकट ' + f.tickets + ' · यात्रु ' + f.pax + '\n'
        + 'नगद ' + money(f.cash, 'INR') + ' · अनलाइन ' + money(f.online, 'INR') + (f.discount > 0 ? ' · छुट ' + money(f.discount, 'INR') : '') + '\n'
        + (f.cod > 0 || f.pending > 0 ? 'COD उठेको ' + money(f.cod, 'INR') + ' · COD बाँकी ' + money(f.pending, 'INR') + '\n' : '')
        + (t.exp > 0 ? 'खर्च ' + money(t.exp) + (exT ? ' (' + exT + ')' : '') + '\n' : '')
        + (t.hand > 0 ? 'अफिसलाई बुझाएको ' + money(t.hand) + (ho.length ? ' (' + ho.join(', ') + ')' : '') + '\n' : '')
        + (t.opening > 0 ? 'सुरुको खुद्रा ' + money(t.opening) + '\n' : '')
        + 'दराजमा हुनुपर्ने ' + money(t.left) + (t.counted !== null ? ' · गनेको ' + money(t.counted) + '\n' + verdictText(t.variance) : '')
        + ((D.sign || (S.row && S.row.signed)) ? '\nसही: ' + (D.sign || S.row.signed) : '')
        + '\nस्थिति · Status: ' + (C.status[S.status] ? C.status[S.status][1] + ' · ' + C.status[S.status][2] : S.status);
      return s;
    }
    function printSheet() {
      var t = totals(), f = S.figures, rows = [], ho = [];
      S.lines.forEach(function (l) { if (D.removes.indexOf(l.id) >= 0) { return; } (l.kind === 'handover' ? ho : rows).push(l); });
      S.tripCosts.forEach(function (x) { rows.push({ icon: x.icon, ne: x.ne, en: x.en, trip: x.trip, note: 'Trip expenses', amountDesk: x.amountDesk }); });
      D.adds.forEach(function (a) { var p = pendView(a); p.amountDesk = num(a.amount); (a.kind === 'handover' ? ho : rows).push(p); });
      var tr = function (cells) { return '<tr>' + cells.join('') + '</tr>'; };
      var td = function (v, r) { return '<td' + (r ? ' class="r"' : '') + '>' + esc(v) + '</td>'; };
      var h = '<h1>' + esc(C.company) + '</h1><div><b>दैनिक काउन्टर हिसाब · DAILY COUNTER ACCOUNT</b></div>'
        + '<div>' + esc(S.label) + ' · ' + esc(S.day) + (S.bs ? ' (' + esc(S.bs) + ')' : '') + ' · ' + esc((C.status[S.status] || ['', S.status, S.status])[2]) + '</div>'
        + '<h2>रजिस्टर (सिस्टमको अंक) · Register (system figures)</h2><table>'
        + tr([td('टिकट · Tickets'), td(f.tickets, 1), td('यात्रु · Passengers'), td(f.pax, 1)])
        + tr([td('नगद · Cash'), td(money(f.cash, 'INR'), 1), td('अनलाइन · Online'), td(money(f.online, 'INR'), 1)])
        + tr([td('छुट · Discount'), td(money(f.discount, 'INR'), 1), td('COD उठेको · COD collected'), td(money(f.cod, 'INR'), 1)])
        + tr([td('COD बाँकी · COD to collect'), td(money(f.pending, 'INR'), 1), td('दराजको नगद · Drawer cash'), td(money(t.drawer), 1)]) + '</table>'
        + '<h2>खर्च · Expenses</h2><table><tr><th>#</th><th>किसिम · Kind</th><th>बस / टिप्पणी · Bus / note</th><th class="r">रकम · Amount</th></tr>'
        + (rows.length ? rows.map(function (l, i) { return tr([td(i + 1), td(l.ne + ' · ' + l.en), td((l.trip ? l.trip + ' ' : '') + (l.note || '')), td(money(l.amountDesk), 1)]); }).join('') : tr([td('—'), td(''), td(''), td('')]))
        + tr([td(''), td('जम्मा · Total'), td(''), td(money(t.exp), 1)]) + '</table>'
        + '<h2>अफिसलाई बुझाएको · Handed to office</h2><table><tr><th>#</th><th>कसरी · How</th><th>कसलाई / टिप्पणी · To / note</th><th class="r">रकम · Amount</th></tr>'
        + (ho.length ? ho.map(function (l, i) { return tr([td(i + 1), td(l.ne + ' · ' + l.en), td((l.to || '') + ' ' + (l.note || '')), td(money(l.amountDesk), 1)]); }).join('') : tr([td('—'), td(''), td(''), td('')]))
        + tr([td(''), td('जम्मा · Total'), td(''), td(money(t.hand), 1)]) + '</table>'
        + '<h2>दराज · Drawer</h2><table>'
        + tr([td('आजको नगद · Cash taken'), td(money(t.drawer), 1)]) + (t.opening ? tr([td('+ सुरुको खुद्रा · Opening float'), td(money(t.opening), 1)]) : '')
        + tr([td('− खर्च · Expenses'), td(money(t.exp), 1)]) + tr([td('− बुझाएको · Handed over'), td(money(t.hand), 1)])
        + tr([td('= दराजमा हुनुपर्ने · Should be in drawer'), td(money(t.left), 1)])
        + tr([td('गनेको · Counted'), td(t.counted === null ? '' : money(t.counted), 1)])
        + tr([td('फरक · SHORT / MORE'), td(verdictText(t.variance), 1)]) + '</table>'
        + ((D.note || (S.row && S.row.note)) ? '<p>📝 ' + esc(D.note || S.row.note) + '</p>' : '')
        + '<div class="sig"><div>काउन्टर कर्मचारी · Counter staff<br><b>' + esc(D.sign || (S.row ? S.row.signed : '') || '') + '</b></div>'
        + '<div>बुझ्ने · Received by</div><div>जाँच्ने · Checked by (HO)' + (S.row && S.row.verifiedBy ? '<br><b>' + esc(S.row.verifiedBy) + '</b>' : '') + '</div>'
        + '<div>स्वीकृत · Approved by' + (S.row && S.row.approvedBy ? '<br><b>' + esc(S.row.approvedBy) + '</b>' : '') + '</div></div>'
        + '<p style="font-size:10px;margin-top:14px">सिस्टमका अंक S Hari Global दैनिक रजिस्टरबाट · System figures from the day book. Printed ' + esc(new Date().toLocaleString('en-IN')) + '</p>';
      el('dcPrint').innerHTML = h;
    }

    /* ---------- the outbox: lines and the submit wait here until the server has them ---------- */
    var busy = false;
    function post(body) {
      return fetch(C.api, { method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': C.csrf, 'Accept': 'application/json' }, body: JSON.stringify(body) })
        .then(function (r) {
          return r.json().catch(function () { return { ok: false, error: 'HTTP ' + r.status }; }).then(function (j) {
            if (!j || !j.ok) { var e = new Error((j && j.error) || ('HTTP ' + r.status)); e.code = r.status; e.why = j && j.why; throw e; }
            return j;
          });
        }, function () { var e = new Error('offline'); e.offline = true; throw e; });
    }
    function keepForLater(err) { return err.offline || err.code === 429 || err.code >= 500 || !err.code; }
    function refresh() {
      return fetch(C.api + '?day=' + encodeURIComponent(S.day) + (C.desk ? '&desk=' + encodeURIComponent(C.desk) : ''), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json(); }).then(function (j) { if (j && j.ok) { S = j.data.state; draw(); } }).catch(function () {});
    }
    function flush() {
      if (busy) { return; }
      if (!D.adds.length && !D.removes.length && !D.submit) { chip(); return; }
      if (navigator.onLine === false) { chip(); return; }
      busy = true; chip();
      var step = (D.adds.length || D.removes.length)
        ? post({ action: 'save', day: S.day, desk: C.desk, lines: D.adds.slice(0, 40), removed: D.removes.slice(0, 40) }).then(function (j) {
            var res = j.data.result, bad = [];
            (res.added || []).forEach(function (a) {
              D.adds = D.adds.filter(function (x) { return x.client_uuid !== a.uuid; });
              if (!a.ok) { bad.push(a.error); }
            });
            (res.removed || []).forEach(function (a) {
              D.removes = D.removes.filter(function (x) { return x !== a.id; });
              if (!a.ok) { bad.push(a.error); }
            });
            S = j.data.state; save();
            if (bad.length) { msg('⚠️ ' + bad.join(' / '), false); }
          })
        : Promise.resolve();
      step.then(function () {
        if (!D.submit || D.adds.length || D.removes.length) { return; }
        return post(D.submit).then(function (j) {
          D = fresh(D.sign); S = j.data.state; save();
          if (S.row) { D.counted = String(S.row.counted); D.note = S.row.note || ''; D.opening = S.row.opening ? String(S.row.opening) : ''; save(); }
          fill();
          msg('✅ हिसाब बुझाइयो · Submitted to the office' + (j.data.duplicate ? ' (पहिल्यै पुगेको · it had already arrived)' : ''), true);
          if (navigator.vibrate) { try { navigator.vibrate(60); } catch (x) {} }
        }, function (err) {
          if (keepForLater(err)) { throw err; }
          D.submit = null; save();
          msg('⚠️ ' + err.message, false);
          if (err.why === 'stale' || err.why === 'readonly' || err.code === 409) { return refresh(); }
        });
      }).catch(function (err) {
        if (!keepForLater(err)) { msg('⚠️ ' + err.message, false); }
        else if (err.code === 419) { msg('⚠️ ' + err.message, false); }
      }).then(function () { busy = false; draw(); });
    }

    /* ---------- the add sheet ---------- */
    var cur = null, pick = 0;
    function openSheet(kind, key) {
      var c = kind === 'handover' ? C.methods[key] : C.cats[key];
      cur = { kind: kind, key: key }; pick = 0;
      el('dcSheetT').textContent = c[0] + ' ' + c[1] + ' · ' + c[2];
      el('dcAmt').value = ''; el('dcTo').value = ''; el('dcLineNote').value = ''; el('dcSheetMsg').textContent = '';
      var bus = kind === 'expense' && c[4] && S.trips.length > 0;
      el('dcTripBox').style.display = bus ? '' : 'none';
      if (bus) {
        var h = '<button type="button" class="dc-trip" data-trip="0" aria-pressed="true">🏢 बस थाहा छैन / बसको होइन · No bus / not sure</button>';
        S.trips.forEach(function (t) { h += '<button type="button" class="dc-trip" data-trip="' + t.id + '" aria-pressed="false">🚌 ' + esc(t.label) + (t.cancelled ? ' (रद्द · cancelled)' : '') + '</button>'; });
        el('dcTrips').innerHTML = h;
      }
      el('dcToBox').style.display = kind === 'handover' ? '' : 'none';
      el('dcSheet').hidden = false;
      setTimeout(function () { el('dcAmt').focus(); }, 30);
    }
    function closeSheet() { el('dcSheet').hidden = true; cur = null; }
    el('dcTrips').addEventListener('click', function (ev) {
      var b = ev.target.closest('[data-trip]'); if (!b) { return; }
      pick = parseInt(b.getAttribute('data-trip'), 10) || 0;
      el('dcTrips').querySelectorAll('[data-trip]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
    });
    el('dcSheetNo').addEventListener('click', closeSheet);
    el('dcSheet').addEventListener('click', function (ev) { if (ev.target === el('dcSheet')) { closeSheet(); } });
    el('dcSheetYes').addEventListener('click', function () {
      if (!cur) { return; }
      var a = num(el('dcAmt').value), sm = el('dcSheetMsg');
      if (!(a > 0)) { sm.className = 'dc-msg err'; sm.textContent = 'रकम लेख्नुहोस् · Type the amount'; return; }
      var to = el('dcTo').value.trim();
      if (cur.kind === 'handover' && cur.key === 'cash' && to.length < 2) { sm.className = 'dc-msg err'; sm.textContent = 'कसलाई दिनुभयो लेख्नुहोस् · Write who took the cash'; return; }
      var line = { client_uuid: uuid(), kind: cur.kind, amount: String(a), note: el('dcLineNote').value.trim() };
      if (cur.kind === 'handover') { line.method = cur.key; line.to = to; } else { line.category = cur.key; if (pick > 0) { line.schedule_id = pick; } }
      D.adds.push(line); save(); closeSheet(); draw(); flush();
    });
    document.querySelectorAll('.dc-cat[data-kind]').forEach(function (b) {
      b.addEventListener('click', function () { openSheet(b.getAttribute('data-kind'), b.getAttribute('data-cat') || b.getAttribute('data-method')); });
    });
    el('dc').addEventListener('click', function (ev) {
      var b = ev.target.closest('[data-rm]'); if (!b) { return; }
      if (!window.confirm('यो हटाउने? · Remove this?')) { return; }
      var v = b.getAttribute('data-rm');
      if (v.indexOf('u:') === 0) { D.adds = D.adds.filter(function (x) { return x.client_uuid !== v.slice(2); }); }
      else { var id = parseInt(v.slice(2), 10); if (D.removes.indexOf(id) < 0) { D.removes.push(id); } }
      save(); draw(); flush();
    });

    /* ---------- the count, the name, submit ---------- */
    function fill() {
      el('dcCounted').value = D.counted; el('dcSign').value = D.sign; el('dcNote').value = D.note;
      if (el('dcOpening')) { el('dcOpening').value = D.opening; }
      if (el('dcNpr')) { el('dcNpr').value = D.npr; }
      var any = false;
      el('dcPad').querySelectorAll('[data-d]').forEach(function (i) { var n = D.denoms[i.getAttribute('data-d')]; i.value = n ? String(n) : ''; if (n) { any = true; } });
      el('dcCounted').readOnly = any;
    }
    function fromPad() {
      var sum = 0, any = false; D.denoms = {};
      el('dcPad').querySelectorAll('[data-d]').forEach(function (i) {
        var n = parseInt(i.value, 10) || 0;
        if (n > 0) { any = true; D.denoms[i.getAttribute('data-d')] = n; sum += n * parseInt(i.getAttribute('data-d'), 10); }
      });
      if (any) { D.counted = String(sum); el('dcCounted').value = D.counted; }
      el('dcCounted').readOnly = any;
      save(); draw();
    }
    el('dcPad').querySelectorAll('[data-d]').forEach(function (i) { i.addEventListener('input', fromPad); });
    [['dcCounted', 'counted'], ['dcSign', 'sign'], ['dcNote', 'note'], ['dcOpening', 'opening'], ['dcNpr', 'npr']].forEach(function (p) {
      var i = el(p[0]); if (!i) { return; }
      i.addEventListener('input', function () { D[p[1]] = i.value; save(); draw(); });
    });
    if (el('dcLastBtn') && S.lastCount) {
      el('dcLastBtn').addEventListener('click', function () { D.opening = String(S.lastCount.counted); fill(); save(); draw(); });
    }
    el('dcSubmit').addEventListener('click', function () {
      msg('');
      if (D.counted === '') { msg('⚠️ अहिले दराजमा कति नगद छ, लेख्नुहोस् · Type the cash in the drawer now.', false); el('dcCounted').focus(); return; }
      if (D.sign.trim().length < 3) { msg('⚠️ सही गर्न आफ्नो पूरा नाम लेख्नुहोस् · Type your full name to sign.', false); el('dcSign').focus(); return; }
      var t = totals(), k = verdict(t.variance);
      if (k !== 'ok' && !window.confirm('नगद मिलेन (' + verdictText(t.variance) + ')। तैपनि बुझाउने? · The cash does not match. Submit anyway?')) { return; }
      var denoms = {}; Object.keys(D.denoms).forEach(function (d) { if (D.denoms[d] > 0) { denoms[d] = D.denoms[d]; } });
      D.submit = { action: 'submit', day: S.day, desk: C.desk, client_uuid: D.uuid, base_version: S.version, counted: D.counted,
        counted_npr: D.npr, opening: D.opening, denoms: denoms, note: D.note, signed: D.sign.trim() };
      save(); draw();
      if (navigator.onLine === false) { msg('📴 इन्टरनेट आएपछि आफैं पठाउँछ · Saved on this phone - it goes when the signal is back.', true); }
      flush();
    });
    el('dcPrintBtn').addEventListener('click', function () { printSheet(); window.print(); });
    window.addEventListener('beforeprint', printSheet);
    window.addEventListener('online', function () { chip(); flush(); });
    window.addEventListener('offline', chip);
    setInterval(function () { if (!document.hidden) { flush(); } }, 30000);
    fill(); draw(); flush();
  })();
  </script>
<?php endif; ?>
</div>
<?php admin_footer();
