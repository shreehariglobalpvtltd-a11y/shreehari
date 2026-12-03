<?php
/**
 * admin/card-print.php — कार्ड प्रिन्ट · Card print (3 Dec 2026, mc1).
 *
 * Owner: print many people's cards together, in the order the office wants.
 * One page: pick people from the team list, set the priority (up / down, or
 * "selected to top"), choose visiting / ID / both, and open the A4 sheets.
 *
 *   - the list is AgentPro::roster() (read-only): active people, not
 *     suspended, not archived (Team -> Delete / archive);
 *   - filters: all · agents · office staff · crew · admin (super-admin /
 *     manager) · Nepal (+977 number or a Nepal profile), and a search box
 *     (name, code, phone);
 *   - "Print in this order" opens admin/team-print.php?what=..&ids[]=..
 *     with the selected people in their list order: that page draws the
 *     sheets (ID 3 x 3 = 9 per A4, visiting 2 x 5 = 10 per A4, each front
 *     sheet followed by its mirrored back sheet for two-sided printing) and
 *     takes at most 90 people, so this page lets no more than 90 be picked;
 *   - the order and the picks stay in this browser (localStorage
 *     shg:cardprint:v1), so a refresh keeps them.
 *
 * GET only, nothing is written. Access as team-print.php: staff.manage or
 * commissions.view (team-print.php checks again).
 *
 * tests/mc1-card-print-test.php
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/agentwallet.php';
require_once INCLUDE_PATH . '/agentpro.php';
require_once INCLUDE_PATH . '/agentpro-card.php';
require_once INCLUDE_PATH . '/teampurge.php';
admin_boot();
if (!(Auth::can('staff.manage') || Auth::can('commissions.view'))) {
    http_response_code(403);
    exit('कार्ड प्रिन्ट गर्ने अनुमति छैन · You do not have permission to print cards.');
}
$title = 'कार्ड प्रिन्ट · Card print';
if (!AgentPro::available()) {
    admin_header($title, 'card-print.php');
    echo admin_empty('Agent Pro अझै छैन · Agent Pro is not installed yet', 'Run the installer: /admin/agentpro-install.php',
        '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M7 10h6"/><path d="M7 14h4"/></svg>');
    admin_footer();
    exit;
}
$e = static fn($v): string => Security::e((string) ($v ?? ''));

/* ---- the people: roster (read-only) + photo file / country from admin_profiles ---- */
$people = [];
$loadError = '';
try {
    $archived = TeamPurge::archivedIds();
    $prof = [];
    try {
        $cols = 'admin_id, photo_path' . (AgentWallet::profileHasColumn('country_code') ? ', country_code' : '');
        foreach (Database::fetchAll('SELECT ' . $cols . ' FROM admin_profiles') as $pr) {
            $prof[(int) $pr['admin_id']] = $pr;
        }
    } catch (Throwable $px) {
        $prof = [];
    }
    foreach (AgentPro::roster() as $r) {
        $id = (int) $r['id'];
        if (empty($r['active']) || !empty($r['suspended']) || isset($archived[$id])) {
            continue;
        }
        $p = $prof[$id] ?? null;
        // a real photo file (ApCard::photoAbs), else the roster's own photo link check
        $hasPhoto = $p !== null ? ApCard::photoAbs(['photo' => (string) ($p['photo_path'] ?? '')]) !== '' : (string) ($r['photoUrl'] ?? '') !== '';
        $digits = (string) preg_replace('/\D/', '', (string) ($r['phone'] ?? ''));
        $nepal = (string) ($p['country_code'] ?? '') === '977' || (str_starts_with($digits, '977') && strlen($digits) >= 12);
        $role = (string) ($r['role'] ?? '');
        $group = ($r['crew'] ?? '') !== '' ? 'crew'
            : (!empty($r['isAgent']) ? 'agent' : (in_array($role, ['superadmin', 'manager'], true) ? 'admin' : 'staff'));
        $people[] = [
            'id'    => $id,
            'name'  => (string) ($r['name'] ?? ''),
            'role'  => (string) ($r['roleLabel'] ?? ''),
            'code'  => (string) ($r['idNo'] ?? ''),
            'phone' => $digits,
            'group' => $group,
            'np'    => $nepal,
            'photo' => $hasPhoto,
        ];
    }
} catch (Throwable $ex) {
    error_log('card-print: ' . $ex->getMessage());
    $loadError = 'सूची अहिले खुलेन — केही बेरमा फेरि खोल्नुहोस् · The list could not load, try again shortly.';
    $people = [];
}
$count = ['all' => count($people), 'agent' => 0, 'staff' => 0, 'crew' => 0, 'admin' => 0, 'np' => 0];
foreach ($people as $p) {
    $count[$p['group']]++;
    if ($p['np']) {
        $count['np']++;
    }
}
$filters = [
    'all'   => 'सबै · All',
    'agent' => 'एजेन्ट · Agents',
    'staff' => 'स्टाफ · Staff',
    'crew'  => 'चालक · Crew',
    'admin' => 'एडमिन · Admin',
    'np'    => 'नेपाल · Nepal',
];
$whats = ['vc' => 'भिजिटिङ · Visiting', 'id' => 'ID', 'all' => 'दुबै · Both'];
$canStudio = Auth::can('staff.manage') && is_file(__DIR__ . '/agent-cards.php');

/* inline stroke icons (no emoji as icons) */
$svg = static fn(string $d, int $s = 18): string => '<svg class="cp-ic" width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $d . '</svg>';
$icUp    = $svg('<path d="M12 19V5"/><path d="M5 12l7-7 7 7"/>');
$icDown  = $svg('<path d="M12 5v14"/><path d="M19 12l-7 7-7-7"/>');
$icPrint = $svg('<path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/>', 20);
$icTop   = $svg('<path d="M5 4h14"/><path d="M12 20V9"/><path d="M7 14l5-5 5 5"/>');
$icWarn  = $svg('<path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4"/><path d="M12 17h.01"/>');

admin_header($title, 'card-print.php');
?>
<style>
.cp-wrap{max-width:1180px}
.cp-lead{color:var(--mut);margin:-4px 0 14px;font-size:14px;line-height:1.5}
.cp-grid{display:grid;grid-template-columns:minmax(0,1fr) 340px;gap:18px;align-items:start}
.cp-box{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:14px 16px;margin-bottom:14px}
.cp-box h2{margin:0 0 10px;font-size:15px;display:flex;gap:8px;align-items:center}
.cp-step{display:inline-grid;place-items:center;width:24px;height:24px;border-radius:50%;background:var(--blue);color:#fff;font-size:12px;font-weight:800;flex:none}
.cp-ic{display:inline-block;vertical-align:middle;flex:none}
.cp-side{position:sticky;top:calc(var(--tb-h,56px) + 12px);max-height:calc(100vh - var(--tb-h,56px) - 24px);overflow:auto}
.cp-vh{position:absolute!important;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0}
.cp-seg{display:grid;grid-template-columns:repeat(3,1fr);border:1.5px solid var(--line);border-radius:12px;overflow:hidden;margin:0 0 12px}
.cp-seg label{position:relative;display:block;margin:0}
.cp-seg input{position:absolute;opacity:0;inset:0;margin:0;cursor:pointer;width:100%;height:100%}
.cp-seg span{display:flex;align-items:center;justify-content:center;min-height:44px;padding:6px 8px;font-size:13.5px;font-weight:700;text-align:center;line-height:1.25;color:var(--ink);background:var(--card);border-left:1px solid var(--line)}
.cp-seg label:first-child span{border-left:0}
.cp-seg input:checked+span{background:var(--blue);color:#fff}
.cp-seg input:focus-visible+span{outline:3px solid var(--orange);outline-offset:-3px}
.cp-chips{display:flex;gap:6px;flex-wrap:wrap;margin:0 0 10px}
.cp-fc{position:relative;display:inline-flex;margin:0}
.cp-fc input{position:absolute;opacity:0;inset:0;margin:0;cursor:pointer;width:100%;height:100%}
.cp-fc span{display:inline-flex;align-items:center;gap:6px;min-height:44px;padding:6px 12px;border:1.5px solid var(--line);border-radius:999px;font-size:13px;font-weight:700;background:var(--card);color:var(--ink)}
.cp-fc small{font-weight:600;color:var(--mut);font-variant-numeric:tabular-nums}
.cp-fc input:checked+span{border-color:var(--blue);background:rgba(46,95,168,.12)}
.cp-fc input:focus-visible+span{outline:2px solid var(--orange);outline-offset:2px}
.cp-find{display:block;margin:0 0 10px}
.cp-find>span{display:block;font-size:12px;font-weight:700;color:var(--mut);margin-bottom:5px}
.cp-find input{width:100%;min-height:44px;padding:9px 12px;border:1px solid var(--line);border-radius:10px;font:inherit;background:var(--card);color:var(--ink);box-sizing:border-box}
.cp-tools{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 8px}
.cp-all{display:inline-flex;align-items:center;gap:8px;min-height:44px;padding:0 12px;border:1px solid var(--line);border-radius:10px;font-size:13px;font-weight:700;cursor:pointer;margin:0;background:var(--card)}
.cp-all input{width:20px;height:20px;margin:0}
.cp-tools .btn{min-height:44px;display:inline-flex;align-items:center;gap:6px}
.cp-list{list-style:none;margin:0;padding:0;border:1px solid var(--line);border-radius:12px;overflow:hidden}
.cp-row{display:grid;grid-template-columns:minmax(0,1fr) 44px 44px;gap:4px;align-items:center;padding:4px 6px 4px 0;border-top:1px solid var(--line);background:var(--card)}
.cp-row:first-child{border-top:0}
.cp-row[hidden]{display:none}
.cp-row.on{background:rgba(46,95,168,.08)}
.cp-main{display:flex;align-items:center;gap:10px;min-height:52px;padding:4px 0 4px 10px;cursor:pointer;min-width:0;margin:0}
.cp-main input{width:22px;height:22px;margin:0;flex:none}
.cp-no{flex:none;display:inline-grid;place-items:center;min-width:30px;height:30px;padding:0 4px;border-radius:8px;border:1.5px dashed var(--line);font-weight:800;font-size:13px;color:var(--mut);font-variant-numeric:tabular-nums;box-sizing:border-box}
.cp-row.on .cp-no{border:0;background:var(--blue);color:#fff}
.cp-who{min-width:0;display:flex;flex-direction:column;gap:3px}
.cp-who b{font-size:14.5px;overflow-wrap:anywhere;line-height:1.25}
.cp-meta{display:flex;flex-wrap:wrap;gap:4px 8px;align-items:center;font-size:12px;color:var(--mut)}
.cp-meta code{font-family:var(--fx-font-mono,ui-monospace,SFMono-Regular,Consolas,monospace);font-size:12px;color:var(--ink);background:none;padding:0}
.cp-tag{display:inline-flex;align-items:center;padding:1px 8px;border-radius:999px;font-size:11.5px;font-weight:700;white-space:nowrap}
.cp-tag.ok{background:#e3f5e9;color:#166534}
.cp-tag.warn{background:#fff1db;color:#92400e}
:root[data-theme="dark"] .cp-tag.ok{background:rgba(34,197,94,.16);color:#86efac}
:root[data-theme="dark"] .cp-tag.warn{background:rgba(245,158,11,.16);color:#fcd34d}
.cp-mv{display:grid;place-items:center;width:44px;height:44px;border:1px solid var(--line);border-radius:10px;background:var(--card);color:var(--ink);cursor:pointer;padding:0}
.cp-mv:disabled{opacity:.3;cursor:default}
.cp-mv:focus-visible{outline:2px solid var(--orange);outline-offset:1px}
.cp-empty{padding:18px 12px;text-align:center;color:var(--mut);margin:0}
.cp-empty[hidden]{display:none}
.cp-sum dl{display:grid;grid-template-columns:1fr auto;gap:6px 12px;margin:0 0 8px;font-size:13.5px;align-items:baseline}
.cp-sum dt{color:var(--mut);font-weight:600}
.cp-sum dd{margin:0;font-weight:800;text-align:right;font-variant-numeric:tabular-nums;font-size:22px}
.cp-split{list-style:none;margin:0 0 8px;padding:0;font-size:13px;line-height:1.45}
.cp-split li{padding:6px 0;border-top:1px dashed var(--line)}
.cp-split li[hidden]{display:none}
.cp-note{font-size:12.5px;color:var(--mut);margin:6px 0 0;line-height:1.45}
.cp-warn{display:flex;gap:8px;align-items:flex-start;padding:8px 10px;border-radius:10px;background:#fff6e5;color:#7a4a00;font-size:13px;line-height:1.4;margin:8px 0 0}
.cp-warn[hidden]{display:none}
.cp-warn a{color:inherit;font-weight:700}
:root[data-theme="dark"] .cp-warn{background:rgba(245,158,11,.14);color:#fcd34d}
.cp-cap{font-size:12.5px;color:var(--mut);margin:8px 0 0}
.cp-cap.full{color:#92400e;font-weight:700}
:root[data-theme="dark"] .cp-cap.full{color:#fcd34d}
.cp-go{width:100%;min-height:48px;display:flex;align-items:center;justify-content:center;gap:8px;font-size:15px;font-weight:800;margin-top:12px}
.cp-go:disabled,.cp-bar .btn:disabled{opacity:.5;cursor:not-allowed;filter:none}
.cp-why{font-size:12.5px;color:var(--mut);margin:6px 0 0;text-align:center}
.cp-bar{position:sticky;bottom:0;z-index:36;display:flex;align-items:center;gap:10px;margin:12px 0 0;padding:8px 10px;background:var(--card);border:1px solid var(--line);border-radius:14px;box-shadow:0 -8px 22px -14px rgba(0,0,0,.35)}
.cp-bar[hidden],body.nav-open .cp-bar{display:none}
.cp-bar-t{flex:1;min-width:0;font-size:13px;line-height:1.35}
.cp-bar .btn{min-height:48px;white-space:nowrap;display:inline-flex;align-items:center;gap:6px;font-size:14px}
.cp-what .cp-seg{margin:0}
@media (max-width:900px){
  /* phone: 1 what -> 2 the list -> 3 print (the bottom bar prints from anywhere in the list) */
  .cp-grid{display:flex;flex-direction:column;gap:0}
  .cp-side{display:contents}
  .cp-what{order:-1}
  .cp-sum{order:1}
}
@media (max-width:420px){
  .cp-box{padding:12px}
  .cp-row{padding-right:4px}
  .cp-main{gap:8px;padding-left:8px}
  .cp-no{min-width:26px;height:26px}
  .cp-tag{white-space:normal;border-radius:8px;max-width:100%}
}
@media print{.cp-bar{display:none!important}}
</style>
<div class="cp-wrap">
<p class="cp-lead">धेरै जनाको कार्ड एकैचोटि: मान्छे छान्नुहोस्, क्रम मिलाउनुहोस्, अनि A4 मा त्यही क्रममा छाप्नुहोस्। · Print many people's cards at once: pick people, set the order, print on A4 in that order.</p>
<noscript><div class="flash bad">यो पेजलाई JavaScript चाहिन्छ · This page needs JavaScript. Or use <a href="/admin/team.php?tab=cards">Team → Print cards</a>.</div></noscript>
<?php if ($loadError !== ''): ?>
  <div class="flash bad">टिमको सूची खुलेन · The team list could not be read: <?= $e($loadError) ?></div>
<?php endif; ?>
<div class="cp-grid">
  <section class="cp-box cp-pick" aria-labelledby="cpListH">
    <h2 id="cpListH"><span class="cp-step">2</span> मान्छे छान्नुहोस् र क्रम मिलाउनुहोस् · Pick people, set the order</h2>
    <div class="cp-chips" role="radiogroup" aria-label="कसको कार्ड · Whose cards">
      <?php foreach ($filters as $fk => $fl): ?>
        <label class="cp-fc"><input type="radio" name="cpf" value="<?= $e($fk) ?>"<?= $fk === 'all' ? ' checked' : '' ?>><span><?= $e($fl) ?> <small><?= (int) $count[$fk] ?></small></span></label>
      <?php endforeach; ?>
    </div>
    <label class="cp-find"><span>खोज्नुहोस् · Search</span>
      <input type="search" id="cpQ" placeholder="नाम, कोड वा फोन · Name, code or phone" autocomplete="off" inputmode="search"></label>
    <div class="cp-tools">
      <label class="cp-all"><input type="checkbox" id="cpAll"> देखिएका सबै · Select all shown</label>
      <button type="button" class="btn ghost sm" id="cpTop"><?= $icTop ?> छानिएका माथि · Selected to top</button>
      <button type="button" class="btn ghost sm" id="cpClear">छनोट हटाउनुहोस् · Clear</button>
      <button type="button" class="btn ghost sm" id="cpReset">क्रम सुरुकै · Reset order</button>
    </div>
    <ol class="cp-list" id="cpList" aria-label="प्रिन्ट क्रम · Print order">
      <?php foreach ($people as $p):
          $hay = mb_strtolower($p['name'] . ' ' . $p['code'] . ' ' . $p['role']);
          ?>
        <li class="cp-row" data-id="<?= (int) $p['id'] ?>" data-g="<?= $e($p['group']) ?>" data-np="<?= $p['np'] ? '1' : '0' ?>" data-ph="<?= $p['photo'] ? '1' : '0' ?>" data-s="<?= $e($hay) ?>" data-d="<?= $e($p['phone']) ?>" data-n="<?= $e($p['name']) ?>">
          <label class="cp-main"><input type="checkbox" class="cp-cb" value="<?= (int) $p['id'] ?>">
            <span class="cp-no" title="प्रिन्ट क्रम · Print order">–</span>
            <span class="cp-who"><b><?= $e($p['name'] !== '' ? $p['name'] : ('#' . $p['id'])) ?></b>
              <span class="cp-meta"><span><?= $e($p['role']) ?></span><code><?= $e($p['code'] !== '' ? $p['code'] : '—') ?></code>
                <?= $p['photo'] ? '<span class="cp-tag ok">तयार · Ready</span>' : '<span class="cp-tag warn">फोटो छैन · No photo</span>' ?></span></span>
          </label>
          <button type="button" class="cp-mv" data-dir="-1" aria-label="माथि सार्नुहोस् · Move up: <?= $e($p['name']) ?>"><?= $icUp ?></button>
          <button type="button" class="cp-mv" data-dir="1" aria-label="तल सार्नुहोस् · Move down: <?= $e($p['name']) ?>"><?= $icDown ?></button>
        </li>
      <?php endforeach; ?>
    </ol>
    <p class="cp-empty" id="cpEmpty"<?= $people === [] ? '' : ' hidden' ?>><?= $people === [] ? 'टिममा अहिले कोही सक्रिय छैन · Nobody active in the team yet.' : 'कोही भेटिएन · Nobody matches.' ?></p>
  </section>

  <div class="cp-side">
  <section class="cp-box cp-what" aria-labelledby="cpWhatH">
    <h2 id="cpWhatH"><span class="cp-step">1</span> के छाप्ने · What to print</h2>
    <div class="cp-seg" role="radiogroup" aria-label="के छाप्ने · What to print">
      <?php foreach ($whats as $wk => $wl): ?>
        <label><input type="radio" name="cpw" value="<?= $e($wk) ?>"<?= $wk === 'all' ? ' checked' : '' ?>><span><?= $e($wl) ?></span></label>
      <?php endforeach; ?>
    </div>
  </section>
  <section class="cp-box cp-sum" aria-labelledby="cpSumH">
    <h2 id="cpSumH"><span class="cp-step">3</span> प्रिन्ट · Print</h2>
    <dl>
      <dt>छानिएको · Selected</dt><dd id="cpN">0</dd>
      <dt>A4 पाना जम्मा · A4 sheets</dt><dd id="cpS">0</dd>
    </dl>
    <ul class="cp-split">
      <li id="cpSid">ID कार्ड · ID cards (9 एक पानामा · 9 per sheet): <b>0</b> अगाडि + <b>0</b> पछाडि · front + back</li>
      <li id="cpSvc">भिजिटिङ कार्ड · Visiting cards (10 एक पानामा · 10 per sheet): <b>0</b> अगाडि + <b>0</b> पछाडि · front + back</li>
    </ul>
    <p class="cp-note">हरेक अगाडि पानाको एउटा पछाडि पाना हुन्छ (अगाडि + पछाडि)। दुबैतर्फ (duplex) र 100% साइजमा छाप्नुहोस्। · Every front sheet has its back sheet (front + back): print two-sided, at 100%.</p>
    <p class="cp-warn" id="cpNoPh" hidden><?= $icWarn ?><span><b id="cpNoPhN">0</b> जनाको फोटो छैन: उनीहरूको कार्डमा नामका अक्षर (initials) छापिन्छ। · <span id="cpNoPhN2">0</span> without a photo: their cards print with initials.<?= $canStudio ? ' <a href="/admin/agent-cards.php">फोटो थप्नुहोस् · Add photos →</a>' : '' ?></span></p>
    <p class="cp-warn" id="cpHid" hidden><?= $icWarn ?><span><b id="cpHidN">0</b> छानिएका मान्छे अहिलेको फिल्टरमा देखिँदैनन् (तर छापिन्छन्)। · selected people are hidden by the filter (they still print).</span></p>
    <p class="cp-cap" id="cpCap">एकपटकमा बढीमा 90 जना · At most 90 people per print.</p>
    <button type="button" class="btn cp-go" id="cpGo" disabled aria-describedby="cpWhy"><?= $icPrint ?> क्रमअनुसार प्रिन्ट · Print in this order</button>
    <p class="cp-why" id="cpWhy">पहिले कम्तीमा एक जना छान्नुहोस् · Pick at least one person first.</p>
  </section>
  </div>
</div>
<div class="cp-bar" id="cpBar" data-adm-bottom-bar hidden>
  <span class="cp-bar-t"><b id="cpBarN">0</b> छानिएको · selected<br><b id="cpBarS">0</b> A4 पाना · sheets</span>
  <button type="button" class="btn" id="cpGo2" disabled aria-describedby="cpWhy"><?= $icPrint ?> प्रिन्ट · Print</button>
</div>
<p class="cp-vh" id="cpLive" role="status" aria-live="polite"></p>
</div>
<script>
/*cp-core*/
var CP = (function () {
  'use strict';
  /* No DOM in here: tests/mc1-card-print-test.php runs this block in node. */
  var PER = { id: 9, vc: 10 };   // ApCard::printHtml: ID 3 x 3, visiting 2 x 5 on one A4
  var CAP = 90;                  // team-print.php prints the first 90 ids
  function sheets(n, what) {
    var o = { id: 0, vc: 0, total: 0 };
    n = Math.max(0, n | 0);
    if (n === 0) { return o; }
    if (what !== 'vc') { o.id = Math.ceil(n / PER.id); }
    if (what !== 'id') { o.vc = Math.ceil(n / PER.vc); }
    o.total = 2 * (o.id + o.vc);  // every front sheet has its back sheet
    return o;
  }
  /* the saved order for people still listed, then newcomers in the server's order */
  function merge(saved, server) {
    var have = {}, seen = {}, out = [];
    server.forEach(function (id) { have[id] = 1; });
    (Array.isArray(saved) ? saved : []).forEach(function (id) {
      id = parseInt(id, 10);
      if (have[id] && !seen[id]) { seen[id] = 1; out.push(id); }
    });
    server.forEach(function (id) { if (!seen[id]) { seen[id] = 1; out.push(id); } });
    return out;
  }
  /* one row up (dir -1) or down (+1), past the next row that is shown */
  function move(order, id, dir, shown) {
    var i = order.indexOf(id), j = i + dir;
    if (i < 0) { return order.slice(); }
    while (j >= 0 && j < order.length && shown && !shown[order[j]]) { j += dir; }
    if (j < 0 || j >= order.length) { return order.slice(); }
    var other = order[j], out = order.slice();
    out.splice(i, 1);
    var k = out.indexOf(other);
    out.splice(dir < 0 ? k : k + 1, 0, id);
    return out;
  }
  function selectedFirst(order, sel) {
    return order.filter(function (id) { return !!sel[id]; }).concat(order.filter(function (id) { return !sel[id]; }));
  }
  function printIds(order, sel) {
    return order.filter(function (id) { return !!sel[id]; }).slice(0, CAP);
  }
  function url(what, ids) {
    var w = what === 'id' || what === 'vc' ? what : 'all';
    return '/admin/team-print.php?what=' + w + ids.map(function (id) { return '&ids%5B%5D=' + (id | 0); }).join('');
  }
  return { PER: PER, CAP: CAP, sheets: sheets, merge: merge, move: move, selectedFirst: selectedFirst, printIds: printIds, url: url };
})();
/*cp-core-end*/
(function () {
  'use strict';
  var KEY = 'shg:cardprint:v1';
  var list = document.getElementById('cpList');
  if (!list) { return; }
  var $ = function (id) { return document.getElementById(id); };
  var rows = {}, serverIds = [];
  Array.prototype.forEach.call(list.querySelectorAll('.cp-row'), function (li) {
    var id = parseInt(li.getAttribute('data-id'), 10);
    rows[id] = li;
    serverIds.push(id);
  });
  var saved = {};
  try { saved = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) { saved = {}; }
  var st = {
    order: CP.merge(saved.order, serverIds),
    sel: {},
    what: ['all', 'id', 'vc'].indexOf(saved.what) >= 0 ? saved.what : 'all',
    f: 'all',
    q: ''
  };
  var nSel = function () { return Object.keys(st.sel).length; };
  (Array.isArray(saved.sel) ? saved.sel : []).forEach(function (id) {
    id = parseInt(id, 10);
    if (rows[id] && nSel() < CP.CAP) { st.sel[id] = 1; }
  });
  Array.prototype.forEach.call(document.querySelectorAll('input[name="cpw"]'), function (r) { r.checked = r.value === st.what; });
  // A restored form (reload / Back) may keep an old filter chip or search ticked: start clean.
  Array.prototype.forEach.call(document.querySelectorAll('input[name="cpf"]'), function (r) { r.checked = r.value === 'all'; });
  if ($('cpQ')) { $('cpQ').value = ''; }

  function save() {
    try { localStorage.setItem(KEY, JSON.stringify({ v: 1, order: st.order, sel: Object.keys(st.sel).map(Number), what: st.what })); } catch (e) { /* private mode: the page still works */ }
  }
  function shownMap() {
    var q = st.q.trim().toLowerCase(), qd = q.replace(/\D/g, ''), m = {};
    st.order.forEach(function (id) {
      var li = rows[id], ok = st.f === 'all' || (st.f === 'np' ? li.getAttribute('data-np') === '1' : li.getAttribute('data-g') === st.f);
      if (ok && q !== '') {
        ok = (li.getAttribute('data-s') || '').indexOf(q) >= 0 || (qd.length >= 3 && (li.getAttribute('data-d') || '').indexOf(qd) >= 0);
      }
      if (ok) { m[id] = 1; }
    });
    return m;
  }
  var live = $('cpLive');
  function say(t) { live.textContent = ''; setTimeout(function () { live.textContent = t; }, 30); }
  function capText(full) {
    var c = $('cpCap');
    if (c.getAttribute('data-full') === String(full)) { return; }
    c.setAttribute('data-full', String(full));
    c.className = 'cp-cap' + (full ? ' full' : '');
    c.textContent = full ? '90 जना पुग्यो: बाँकी अर्को पटक छाप्नुहोस् · 90 reached: print the rest next time.'
                         : 'एकपटकमा बढीमा 90 जना · At most 90 people per print.';
  }
  function setSplit(li, n, on) {
    li.hidden = !on;
    var b = li.getElementsByTagName('b');
    b[0].textContent = n; b[1].textContent = n;
  }

  function render() {
    /* put the rows in st.order, moving only the ones out of place (a moved node loses focus) */
    var cur = list.firstElementChild;
    st.order.forEach(function (id) {
      var li = rows[id];
      if (li === cur) { cur = cur.nextElementSibling; } else { list.insertBefore(li, cur); }
    });
    var shown = shownMap(), ids = CP.printIds(st.order, st.sel), pos = {};
    ids.forEach(function (id, i) { pos[id] = i + 1; });
    var vis = st.order.filter(function (id) { return shown[id]; });
    st.order.forEach(function (id) {
      var li = rows[id], on = !!st.sel[id];
      li.hidden = !shown[id];
      li.classList.toggle('on', on);
      li.querySelector('.cp-cb').checked = on;
      li.querySelector('.cp-no').textContent = on ? String(pos[id] || '') : '–';
      var mv = li.querySelectorAll('.cp-mv');
      mv[0].disabled = vis[0] === id;
      mv[1].disabled = vis[vis.length - 1] === id;
    });
    $('cpEmpty').hidden = vis.length > 0;
    var visSel = vis.filter(function (id) { return st.sel[id]; }).length, all = $('cpAll');
    all.checked = vis.length > 0 && visSel === vis.length;
    all.indeterminate = visSel > 0 && visSel < vis.length;
    all.disabled = vis.length === 0;

    var n = ids.length, s = CP.sheets(n, st.what);
    $('cpN').textContent = n;
    $('cpS').textContent = s.total;
    setSplit($('cpSid'), s.id, st.what !== 'vc');
    setSplit($('cpSvc'), s.vc, st.what !== 'id');
    var noPh = ids.filter(function (id) { return rows[id].getAttribute('data-ph') !== '1'; }).length;
    $('cpNoPh').hidden = noPh === 0;
    $('cpNoPhN').textContent = noPh; $('cpNoPhN2').textContent = noPh;
    var hid = ids.filter(function (id) { return !shown[id]; }).length;
    $('cpHid').hidden = hid === 0;
    $('cpHidN').textContent = hid;
    capText(n >= CP.CAP);
    $('cpGo').disabled = n === 0;
    $('cpGo2').disabled = n === 0;
    $('cpWhy').textContent = n === 0 ? 'पहिले कम्तीमा एक जना छान्नुहोस् · Pick at least one person first.'
                                     : 'A4 पाना नयाँ ट्याबमा खुल्छ · The A4 sheets open in a new tab.';
    $('cpBarN').textContent = n;
    $('cpBarS').textContent = s.total;
    save();
  }

  list.addEventListener('change', function (ev) {
    var cb = ev.target;
    if (!cb.classList || !cb.classList.contains('cp-cb')) { return; }
    var id = parseInt(cb.value, 10);
    if (cb.checked) {
      if (nSel() >= CP.CAP) { cb.checked = false; capText(true); say('90 जना पुग्यो · 90 is the most per print.'); return; }
      st.sel[id] = 1;
    } else {
      delete st.sel[id];
    }
    render();
  });
  list.addEventListener('click', function (ev) {
    var b = ev.target.closest ? ev.target.closest('.cp-mv') : null;
    if (!b || b.disabled) { return; }
    var li = b.closest('.cp-row'), id = parseInt(li.getAttribute('data-id'), 10), dir = parseInt(b.getAttribute('data-dir'), 10);
    st.order = CP.move(st.order, id, dir, shownMap());
    render();
    var again = li.querySelectorAll('.cp-mv')[dir < 0 ? 0 : 1];
    (again.disabled ? li.querySelectorAll('.cp-mv')[dir < 0 ? 1 : 0] : again).focus();
    var at = st.sel[id] ? CP.printIds(st.order, st.sel).indexOf(id) + 1 : st.order.indexOf(id) + 1;
    say(li.getAttribute('data-n') + ': ' + at + (st.sel[id] ? ' नम्बरमा छापिन्छ · prints at ' : ' नम्बरमा · now at ') + at);
  });
  $('cpAll').addEventListener('change', function () {
    var shown = shownMap(), full = false;
    st.order.forEach(function (id) {
      if (!shown[id]) { return; }
      if (this.checked) {
        if (!st.sel[id]) { if (nSel() < CP.CAP) { st.sel[id] = 1; } else { full = true; } }
      } else {
        delete st.sel[id];
      }
    }, this);
    render();
    if (full) { say('90 जना पुग्यो · 90 is the most per print.'); }
  });
  $('cpTop').addEventListener('click', function () {
    st.order = CP.selectedFirst(st.order, st.sel);
    render();
    say('छानिएका माथि सारियो · Selected people moved to the top.');
  });
  $('cpClear').addEventListener('click', function () { st.sel = {}; render(); say('छनोट हटाइयो · Selection cleared.'); });
  $('cpReset').addEventListener('click', function () { st.order = serverIds.slice(); render(); say('क्रम सुरुकै बनाइयो · Order reset.'); });
  Array.prototype.forEach.call(document.querySelectorAll('input[name="cpw"]'), function (r) {
    r.addEventListener('change', function () { if (r.checked) { st.what = r.value; render(); } });
  });
  Array.prototype.forEach.call(document.querySelectorAll('input[name="cpf"]'), function (r) {
    r.addEventListener('change', function () { if (r.checked) { st.f = r.value; render(); } });
  });
  var qTimer = 0;
  $('cpQ').addEventListener('input', function () {
    var v = this.value;
    clearTimeout(qTimer);
    qTimer = setTimeout(function () { st.q = v; render(); }, 120);
  });
  function go() {
    var ids = CP.printIds(st.order, st.sel);
    if (ids.length === 0) { return; }
    var u = CP.url(st.what, ids), w = window.open(u, '_blank');
    if (w) { try { w.opener = null; } catch (e) { /* cross-window */ } } else { location.href = u; }
  }
  $('cpGo').addEventListener('click', go);
  $('cpGo2').addEventListener('click', go);
  /* the phone's bottom bar: narrow screens only, and not while the main print button is on screen
     (data-adm-bottom-bar: the AI link steps aside while it is up) */
  var bar = $('cpBar'), narrow = false, goSeen = false;
  var syncBar = function () { bar.hidden = !narrow || goSeen; };
  if (window.matchMedia) {
    var mq = window.matchMedia('(max-width: 900px)');
    var onMq = function () { narrow = mq.matches; syncBar(); };
    onMq();
    if (mq.addEventListener) { mq.addEventListener('change', onMq); } else if (mq.addListener) { mq.addListener(onMq); }
  }
  if ('IntersectionObserver' in window) {
    new IntersectionObserver(function (es) {
      var r = es[es.length - 1].intersectionRatio;
      if (r >= 0.99) { goSeen = true; } else if (r === 0) { goSeen = false; }   // a gap between the two: no flicker at the page end
      syncBar();
    }, { threshold: [0, 1], rootMargin: '0px 0px -' + (document.querySelector('.hm-bar') ? 84 : 0) + 'px 0px' }).observe($('cpGo'));   // the phone dock covers the bottom of the screen
  }
  render();
})();
</script>
<?php
admin_footer();
