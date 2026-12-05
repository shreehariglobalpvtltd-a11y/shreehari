<?php
/**
 * admin/card-print.php — कार्ड प्रिन्ट · Card print (3 Dec 2026, mc1; canvas pass mc2).
 *
 * Owner: print many people's cards together, in the order the office wants.
 * One page: pick people from the team list, set the priority (up / down, or
 * "selected to top"), choose visiting / ID / both, and open the A4 sheets.
 *
 *   - the list is AgentPro::roster() (read-only): active people, not
 *     suspended, not archived (Team -> Delete / archive);
 *   - mc2 (owner's PrintQueue canvas): the role chips ARE the five card
 *     designs (ApTpl::ROLE_DESIGNS, in their own order, #1 … #5) and every
 *     person sits in the group ApTpl::roleGroup() gives, so a chip shows
 *     exactly the people who print that design; the "design" column says
 *     which design will really print (ApTpl::pick: a saved Card Studio
 *     design first, else the role design, else the office default when role
 *     designs are off). Template keys are never named here: numbers and
 *     names come from ApTpl;
 *   - a search box (name, code, phone, role, design);
 *   - people WITHOUT a photo are held back: they stay ticked and listed with
 *     a warning, the rest print now (team-print.php also drops them when
 *     asked with ready=1). The old Team -> Cards form still prints initials;
 *   - "Print in this order" opens admin/team-print.php?what=..&ids[]=..&ready=1
 *     with the selected people in their list order: that page draws the
 *     sheets (ID 3 x 3 = 9 per A4, visiting 2 x 5 = 10 per A4, each front
 *     sheet followed by its mirrored back sheet for two-sided printing) and
 *     takes at most 90 people, so this page lets no more than 90 (with a
 *     photo) be picked. "PDF डाउनलोड" opens the same sheets with pdf=1:
 *     the print window opens by itself and says to choose "Save as PDF";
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

/* ---- the five card designs, #1 … #5 in ApTpl's own order (ROLE_DESIGNS keys = ApTpl::roleGroup() answers) ---- */
$designKeys = array_keys(ApTpl::ROLE_DESIGNS);
$designPos  = array_flip($designKeys);                    // group key => 0-based position
// short chip words; a group ApTpl adds later falls back to its own ne · en name
$short = [
    'lead'   => 'निर्देशक / प्रबन्धक · Admin',
    'office' => 'कार्यालय · Office',
    'agent'  => 'एजेन्ट · Agent',
    'crew'   => 'चालक · Crew',
    'nepal'  => 'नेपाल डेस्क · Nepal desk',
];
// the row's role cell is narrower than a chip: one short word pair (the full chip name sits in its title)
$rowShort = [
    'lead'   => 'एडमिन · Admin',
    'office' => 'कार्यालय · Office',
    'agent'  => 'एजेन्ट · Agent',
    'crew'   => 'चालक · Crew',
    'nepal'  => 'नेपाल · Nepal',
];
$groupLabel = static function (string $g) use ($short): string {
    if (isset($short[$g])) {
        return $short[$g];
    }
    $r = ApTpl::ROLE_DESIGNS[$g] ?? null;
    return is_array($r) ? trim((string) ($r['ne'] ?? '') . ' · ' . (string) ($r['en'] ?? ''), ' ·') : $g;
};
$roleAuto = ApTpl::roleAuto();
$ofcStyle = ApCard::idStyle('');
$ofcName  = (string) (ApCard::ID_STYLES[$ofcStyle] ?? $ofcStyle);   // what prints when role designs are off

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
        $role = (string) ($r['role'] ?? '');
        $cc   = (string) ($p['country_code'] ?? '');
        // the same keys AgentPro::member() hands the card code, so the group and the design are what prints
        $mLike = ['id' => $id, 'crewRole' => (string) ($r['crew'] ?? ''), 'isAgent' => !empty($r['isAgent']), 'role' => $role,
                  'countryCode' => $cc, 'country' => $cc === '977' ? 'NP' : 'IN'];
        $group = ApTpl::roleGroup($mLike);
        $dNo = 0;
        $dName = $ofcName;
        $saved = false;
        try {
            $d = ApTpl::pick($mLike, '');
            $saved = ApTpl::designFor($id) !== null;          // read once by pick(), cached
            if ($d !== null) {
                $tpl = (string) ($d['tpl'] ?? '');
                $k   = ApTpl::roleKeyOf($tpl);
                $dNo = ($k !== '' && isset($designPos[$k])) ? $designPos[$k] + 1 : 0;
                $dName = ApTpl::label($tpl);
            }
        } catch (Throwable $dx) {
            error_log('card-print design #' . $id . ': ' . $dx->getMessage());
        }
        $people[] = [
            'id'     => $id,
            'name'   => (string) ($r['name'] ?? ''),
            'role'   => (string) ($r['roleLabel'] ?? ''),
            'code'   => (string) ($r['idNo'] ?? ''),
            'phone'  => $digits,
            'group'  => $group,
            'gNo'    => isset($designPos[$group]) ? $designPos[$group] + 1 : 0,
            'dNo'    => $dNo,
            'dName'  => $dName,
            'studio' => $saved,
            'photo'  => $hasPhoto,
        ];
    }
} catch (Throwable $ex) {
    error_log('card-print: ' . $ex->getMessage());
    $loadError = 'सूची अहिले खुलेन — केही बेरमा फेरि खोल्नुहोस् · The list could not load, try again shortly.';
    $people = [];
}
$count = ['all' => count($people)] + array_fill_keys($designKeys, 0);
foreach ($people as $p) {
    if (isset($count[$p['group']]) && $p['group'] !== 'all') {
        $count[$p['group']]++;
    }
}
$filters = ['all' => 'सबै · All'];
foreach ($designKeys as $k) {
    $filters[$k] = $groupLabel((string) $k);
}
$whats = ['vc' => 'भिजिटिङ · Visiting', 'id' => 'ID', 'all' => 'दुबै · Both'];
$canStudio = Auth::can('staff.manage') && is_file(__DIR__ . '/agent-cards.php');
$canSet    = Auth::canManageSettings() && is_file(__DIR__ . '/easy-settings.php');

/* inline stroke icons (no emoji as icons) */
$svg = static fn(string $d, int $s = 18): string => '<svg class="cp-ic" width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $d . '</svg>';
$icUp    = $svg('<path d="M6 15l6-6 6 6"/>');
$icDown  = $svg('<path d="M6 9l6 6 6-6"/>');
$icPrint = $svg('<path d="M6 9V3h12v6"/><path d="M6 18H4v-7h16v7h-2"/><path d="M6 14h12v7H6z"/>', 20);
$icPdf   = $svg('<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M12 11v6"/><path d="M9 14l3 3 3-3"/>', 20);
$icTop   = $svg('<path d="M5 4h14"/><path d="M12 20V9"/><path d="M7 14l5-5 5 5"/>');
$icWarn  = $svg('<path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4"/><path d="M12 17h.01"/>', 20);
$icClock = $svg('<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>', 20);
$icOk    = $svg('<path d="M5 12l5 5 9-10"/>', 14);

admin_header($title, 'card-print.php');
?>
<style>
.cp-wrap{max-width:1180px;--cp-acc:#1A44C8;--cp-acc-ink:#12339E;--cp-acc-soft:#DDE5FF;--cp-acc-tint:#EEF2FF;--cp-ctl:#7D8AA0;--cp-on-acc:#fff}
/* the shell's royal tokens are light-only on some screens: the page carries its own dark values */
:root[data-theme="dark"] .cp-wrap{--cp-acc:#5B9BE8;--cp-acc-ink:#C2D8FF;--cp-acc-soft:#1B2F55;--cp-acc-tint:#152645;--cp-ctl:#6B7D9B;--cp-on-acc:#0B1220}
.cp-lead{color:var(--mut);margin:-4px 0 14px;font-size:15px;line-height:1.5}
/* the summary column is 340 px: inside the shell (.wrap max 1150 px) that leaves the list up to ~738 px */
.cp-grid{display:grid;grid-template-columns:minmax(0,1fr) 340px;gap:20px;align-items:start}
.cp-box{background:var(--card);border:1px solid var(--line);border-radius:18px;padding:16px 18px;margin-bottom:14px;box-shadow:var(--shadow-1,0 1px 2px rgba(18,38,78,.06),0 1px 6px rgba(18,38,78,.05))}
.cp-box h2{margin:0;font-size:18px;line-height:1.35;font-weight:700}
.cp-ic{display:inline-block;vertical-align:middle;flex:none}
.cp-side{position:sticky;top:calc(var(--tb-h,56px) + 12px);max-height:calc(100vh - var(--tb-h,56px) - 24px);overflow:auto}
.cp-vh{position:absolute!important;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0}
/* the list card: header (title + what to print), chips, search, tools; the list runs edge to edge */
.cp-pick{padding:0;overflow:hidden;container-type:inline-size;container-name:cplist;width:100%;box-sizing:border-box}
.cp-top{padding:18px 18px 12px;display:flex;flex-direction:column;gap:12px}
.cp-hd{display:flex;flex-wrap:wrap;align-items:center;gap:12px}
.cp-hd h2{flex:1 1 200px}
.cp-seg{display:flex;gap:4px;padding:4px;margin:0;background:var(--bg);border:1px solid var(--line);border-radius:14px}
.cp-seg label{position:relative;display:block;margin:0}
.cp-seg input{position:absolute;opacity:0;inset:0;margin:0;cursor:pointer;width:100%;height:100%}
.cp-seg span{display:flex;align-items:center;justify-content:center;min-height:44px;padding:0 14px;border-radius:10px;font-size:15px;font-weight:700;text-align:center;line-height:1.3;color:var(--ink);background:transparent}
.cp-seg input:checked+span{background:var(--card);color:var(--royal-strong,var(--cp-acc-ink));box-shadow:0 1px 2px rgba(18,38,78,.08),0 1px 6px rgba(18,38,78,.07)}
.cp-seg input:focus-visible+span{outline:3px solid var(--royal,var(--cp-acc));outline-offset:1px}
.cp-chips{display:flex;gap:8px;flex-wrap:wrap;margin:0}
.cp-fc{position:relative;display:inline-flex;margin:0}
.cp-fc input{position:absolute;opacity:0;inset:0;margin:0;cursor:pointer;width:100%;height:100%}
.cp-fc span{display:inline-flex;align-items:center;gap:8px;min-height:44px;padding:4px 16px;border:1px solid var(--line-control,var(--cp-ctl));border-radius:999px;font-size:15px;font-weight:700;line-height:1.3;background:var(--card);color:var(--ink)}
.cp-fc small{font-size:14px;font-weight:600;color:var(--mut);font-variant-numeric:tabular-nums}
.cp-fc input:checked+span{background:var(--royal-soft,var(--cp-acc-soft));color:var(--royal-strong,var(--cp-acc-ink));border-color:var(--royal,var(--cp-acc))}
.cp-fc input:checked+span small{color:inherit}
.cp-fc input:focus-visible+span{outline:3px solid var(--royal,var(--cp-acc));outline-offset:2px}
.cp-find{display:block;margin:0}
.cp-find>span{display:block;font-size:14px;font-weight:700;color:var(--mut);margin-bottom:5px}
.cp-find input{width:100%;min-height:44px;padding:9px 12px;border:1px solid var(--line-control,var(--cp-ctl));border-radius:10px;font:inherit;font-size:15px;background:var(--card);color:var(--ink);box-sizing:border-box}
.cp-tools{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0}
.cp-tools .btn{min-height:44px;display:inline-flex;align-items:center;gap:6px;font-size:14px}
/* the "table": a header row + an <ol> of grid rows (no <table>: the phone card view would fight the reordering).
   The canvas's six columns (with कोड · Code) show when the list is 700 px or wider: a window about 1340 px and up
   with the menu open (the shell caps the page at ~1098 px, so the list is never wider than ~738 px). */
.cp-head,.cp-row{display:grid;grid-template-columns:44px 124px minmax(0,1fr) minmax(0,1.2fr) 96px 156px;align-items:center;column-gap:8px;padding:0 16px 0 10px}
.cp-head{background:var(--bg);border-top:1px solid var(--line);font-size:14px;font-weight:700;color:var(--mut);line-height:1.3;min-height:44px}
.cp-c{min-width:0}
.cp-hall{display:flex;align-items:center;justify-content:center;gap:8px;min-height:44px;margin:0;cursor:pointer}
.cp-hall input,.cp-ck input{width:22px;height:22px;margin:0;flex:none;accent-color:var(--royal,var(--cp-acc))}
.cp-hall-t{position:absolute!important;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.cp-list{list-style:none;margin:0;padding:0}
.cp-row{min-height:56px;border-top:1px solid var(--line);background:var(--card)}
.cp-row[hidden]{display:none}
.cp-row:hover{background:var(--hover,#eef2fa)}
.cp-row.on{background:var(--royal-tint,var(--cp-acc-tint))}
.cp-ck{display:grid;place-items:center;min-height:44px;min-width:44px;margin:0;cursor:pointer}
.cp-ord{display:flex;align-items:center;gap:4px}
.cp-no{flex:none;display:inline-grid;place-items:center;min-width:28px;height:28px;padding:0 3px;border-radius:8px;border:1.5px dashed var(--line);font:700 14px/1 var(--fx-font-mono,ui-monospace,SFMono-Regular,Consolas,monospace);color:var(--mut);font-variant-numeric:tabular-nums;box-sizing:border-box}
.cp-row.on .cp-no{border:0;background:var(--royal,var(--cp-acc));color:var(--on-royal,var(--cp-on-acc))}
.cp-row.on.held .cp-no{border:1.5px dashed #b45309;background:transparent;color:#92400e}
:root[data-theme="dark"] .cp-row.on.held .cp-no{border-color:#fcd34d;color:#fcd34d}
.cp-nm{margin:0;cursor:pointer;padding:6px 0}
.cp-nm b{display:block;font-size:15px;font-weight:600;line-height:1.35;overflow-wrap:anywhere}
.cp-info{display:contents}
.cp-rl{display:flex;align-items:center;flex-wrap:wrap;gap:2px 8px;font-size:14px;line-height:1.35}
.cp-g{display:inline-flex;align-items:baseline;gap:6px;min-width:0}
.cp-dot{display:inline-block;width:10px;height:10px;border-radius:50%;flex:none;background:var(--mut);align-self:center}
.cp-dot.d1{background:#0c306c}.cp-dot.d2{background:#0054a8}.cp-dot.d3{background:#f07800}.cp-dot.d4{background:#2b3a55}.cp-dot.d5{background:#dc143c}
:root[data-theme="dark"] .cp-dot.d1{background:#7f9fe0}:root[data-theme="dark"] .cp-dot.d4{background:#9fb0cf}
.cp-des{color:var(--mut);font-weight:700;font-variant-numeric:tabular-nums}
.cp-std{display:inline-flex;align-items:center;padding:1px 8px;border-radius:999px;border:1px solid var(--line-control,var(--cp-ctl));font-size:14px;font-weight:700;color:var(--ink)}
.cp-cd{font:600 14px var(--fx-font-mono,ui-monospace,SFMono-Regular,Consolas,monospace);color:var(--ink);background:none;padding:0;overflow-wrap:anywhere}
.cp-tag{display:inline-flex;align-items:center;gap:4px;padding:3px 10px;border-radius:999px;font-size:14px;font-weight:700;line-height:1.3;white-space:nowrap}
.cp-tag.ok{background:var(--success-soft,#e3f5e9);color:var(--success,#166534)}
.cp-tag.warn{background:var(--warning-soft,#fff1db);color:var(--warning,#92400e)}
:root[data-theme="dark"] .cp-tag.ok{background:rgba(34,197,94,.16);color:#86efac}
:root[data-theme="dark"] .cp-tag.warn{background:rgba(245,158,11,.16);color:#fcd34d}
.cp-mv{display:grid;place-items:center;width:44px;height:44px;border:1px solid var(--line);border-radius:10px;background:var(--card);color:var(--ink);cursor:pointer;padding:0;flex:none}
.cp-mv:disabled{opacity:.3;cursor:default}
.cp-mv:focus-visible{outline:3px solid var(--royal,var(--cp-acc));outline-offset:1px}
.cp-empty{padding:18px 12px;text-align:center;color:var(--mut);margin:0;font-size:15px;border-top:1px solid var(--line)}
.cp-empty[hidden]{display:none}
.cp-foot{margin:0;padding:12px 18px;border-top:1px solid var(--line);font-size:14px;color:var(--mut);line-height:1.45}
/* the summary card */
.cp-sum{display:flex;flex-direction:column;gap:12px;padding:18px}
.cp-kpi{display:flex;flex-direction:column;gap:2px}
.cp-kpi>span{font-size:14px;font-weight:700;color:var(--mut)}
.cp-kpi b{font-size:26px;font-weight:800;line-height:1.25;font-variant-numeric:tabular-nums}
.cp-tiles{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
.cp-tile{display:flex;flex-direction:column;gap:2px;background:var(--bg);border-radius:14px;padding:12px;min-width:0;transition:opacity .15s}
.cp-tile.off{opacity:.55}
.cp-tl{font-size:14px;font-weight:700;color:var(--mut)}
.cp-tile b{font-size:20px;font-weight:800;line-height:1.3;font-variant-numeric:tabular-nums}
.cp-tc{font-size:14px;color:var(--mut);line-height:1.4}
.cp-note{font-size:14px;color:var(--mut);margin:0;line-height:1.45}
.cp-warn{display:flex;gap:10px;align-items:flex-start;padding:12px;border-radius:14px;background:var(--warning-soft,#fff6e5);color:var(--warning,#7a4a00);font-size:14px;line-height:1.45;margin:0}
.cp-warn[hidden]{display:none}
.cp-warn a{color:inherit;font-weight:700}
:root[data-theme="dark"] .cp-warn{background:rgba(245,158,11,.14);color:#fcd34d}
.cp-cap{font-size:14px;color:var(--mut);margin:0;text-align:center;line-height:1.45}
.cp-cap.full{color:#92400e;font-weight:700}
:root[data-theme="dark"] .cp-cap.full{color:#fcd34d}
.cp-go,.cp-pdf{width:100%;min-height:48px;display:flex;align-items:center;justify-content:center;gap:8px;padding:0 10px;font-size:15px;font-weight:800;border-radius:14px;margin:0}
.cp-pdf{font-weight:700}
.cp-go:disabled,.cp-pdf:disabled,.cp-bar .btn:disabled{opacity:.5;cursor:not-allowed;filter:none}
.cp-why{font-size:14px;color:var(--mut);margin:0;text-align:center;line-height:1.45}
/* Print + PDF stay in view at the foot of the side box even when warnings make it scroll (a 1366 x 768 laptop) */
.cp-act{position:sticky;bottom:0;z-index:2;display:flex;flex-direction:column;gap:10px;margin:0 -18px;padding:10px 18px 12px;background:var(--card);box-shadow:0 -12px 14px -12px rgba(18,38,78,.22)}
.cp-bar{position:sticky;bottom:0;z-index:36;display:flex;align-items:center;gap:10px;margin:12px 0 0;padding:8px 10px;background:var(--card);border:1px solid var(--line);border-radius:14px;box-shadow:0 -8px 22px -14px rgba(0,0,0,.35)}
.cp-bar[hidden],body.nav-open .cp-bar{display:none}
.cp-bar-t{flex:1;min-width:0;font-size:14px;line-height:1.35}
.cp-bar .btn{min-height:48px;white-space:nowrap;display:inline-flex;align-items:center;gap:6px;font-size:15px}
/* a medium list (a 1280 px desktop with the menu open, a tablet): the code moves under the name */
@container cplist (max-width:699px){
  .cp-head,.cp-row{grid-template-columns:44px 124px minmax(0,1fr) minmax(0,1.3fr) 156px;grid-template-areas:"ck ord nm rl ph" "ck ord cd rl ph"}
  .cp-head{grid-template-areas:"ck ord nm rl ph"}
  .cp-hall{grid-area:ck}.cp-h-ord,.cp-ord{grid-area:ord}.cp-h-nm,.cp-nm{grid-area:nm}.cp-h-rl,.cp-rl{grid-area:rl}.cp-h-ph,.cp-pht{grid-area:ph}.cp-ck{grid-area:ck}
  .cp-h-cd{display:none}
  .cp-nm{align-self:end;padding:8px 0 0}
  .cp-cd{grid-area:cd;align-self:start;padding:0 0 8px;color:var(--mut)}
}
/* a narrow list (phone, or a very narrow column): checkbox | rank | name | up | down, then role · code · photo under the name */
@container cplist (max-width:560px){
  .cp-head{display:flex;padding:0 12px 0 0}
  .cp-head>span{display:none}
  .cp-hall{justify-content:flex-start;padding-left:10px}
  .cp-hall-t{position:static!important;width:auto;height:auto;overflow:visible;clip:auto;white-space:normal}
  .cp-row{grid-template-columns:44px 30px minmax(0,1fr) 44px 44px;grid-template-areas:"ck no nm up dn" "ck no info info info";column-gap:6px;row-gap:2px;padding:6px 8px 6px 2px}
  .cp-ck{grid-area:ck}.cp-ord{display:contents}.cp-no{grid-area:no}
  .cp-mv[data-dir="-1"]{grid-area:up}.cp-mv[data-dir="1"]{grid-area:dn}
  .cp-nm{grid-area:nm;align-self:auto;padding:2px 0 0}
  .cp-cd{padding:0;color:var(--ink)}
  .cp-info{grid-area:info;display:flex;flex-wrap:wrap;align-items:center;gap:4px 10px;padding-bottom:4px}
}
/* a desktop: one-line buttons in the 340 px side box; a tablet keeps a 300 px side box so the list stays usable */
@media (min-width:1181px){.cp-go,.cp-pdf{white-space:nowrap}}
@media (min-width:901px) and (max-width:1180px){.cp-grid{grid-template-columns:minmax(0,1fr) 300px}}
@media (max-width:900px){
  /* phone: the list card (what to print at its top) -> the summary (the bottom bar prints from anywhere in the list) */
  .cp-grid{display:flex;flex-direction:column;align-items:stretch;gap:0}
  .cp-side{position:static;max-height:none;overflow:visible}
  .cp-act{position:static;margin:0;padding:0;box-shadow:none;background:none}
}
@media (max-width:600px){
  /* the same narrow rows for a phone browser without container queries */
  .cp-head{display:flex;padding:0 12px 0 0}
  .cp-head>span{display:none}
  .cp-hall{justify-content:flex-start;padding-left:10px}
  .cp-hall-t{position:static!important;width:auto;height:auto;overflow:visible;clip:auto;white-space:normal}
  .cp-row{grid-template-columns:44px 30px minmax(0,1fr) 44px 44px;grid-template-areas:"ck no nm up dn" "ck no info info info";column-gap:6px;row-gap:2px;padding:6px 8px 6px 2px}
  .cp-ck{grid-area:ck}.cp-ord{display:contents}.cp-no{grid-area:no}
  .cp-mv[data-dir="-1"]{grid-area:up}.cp-mv[data-dir="1"]{grid-area:dn}
  .cp-nm{grid-area:nm;align-self:auto;padding:2px 0 0}
  .cp-cd{padding:0;color:var(--ink)}
  .cp-info{grid-area:info;display:flex;flex-wrap:wrap;align-items:center;gap:4px 10px;padding-bottom:4px}
}
@media (max-width:420px){
  .cp-top{padding:14px 12px 10px}
  .cp-seg{width:100%}
  .cp-seg label{flex:1}
  .cp-seg span{padding:0 8px}
  .cp-tag{border-radius:8px;max-width:100%}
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
    <div class="cp-top">
      <div class="cp-hd">
        <h2 id="cpListH">को को को कार्ड? · Whose cards?</h2>
        <div class="cp-seg" role="radiogroup" aria-label="के छाप्ने · What to print">
          <?php foreach ($whats as $wk => $wl): ?>
            <label><input type="radio" name="cpw" value="<?= $e($wk) ?>"<?= $wk === 'all' ? ' checked' : '' ?>><span><?= $e($wl) ?></span></label>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="cp-chips" role="radiogroup" aria-label="भूमिका र डिजाइन · Role and design">
        <?php foreach ($filters as $fk => $fl): ?>
          <label class="cp-fc"><input type="radio" name="cpf" value="<?= $e($fk) ?>"<?= $fk === 'all' ? ' checked' : '' ?>><span><?= $e($fl) ?> <small><?= (int) ($count[$fk] ?? 0) ?></small></span></label>
        <?php endforeach; ?>
      </div>
      <label class="cp-find"><span>खोज्नुहोस् · Search</span>
        <input type="search" id="cpQ" placeholder="नाम, कोड वा फोन · Name, code or phone" autocomplete="off" inputmode="search"></label>
      <div class="cp-tools">
        <button type="button" class="btn ghost sm" id="cpTop"><?= $icTop ?> छानिएका माथि · Selected to top</button>
        <button type="button" class="btn ghost sm" id="cpClear">छनोट हटाउनुहोस् · Clear</button>
        <button type="button" class="btn ghost sm" id="cpReset">क्रम सुरुकै · Reset order</button>
      </div>
    </div>
    <div class="cp-head">
      <label class="cp-c cp-hall"><input type="checkbox" id="cpAll" aria-label="देखिएका सबै छान्नुहोस् · Select all shown"><span class="cp-hall-t">देखिएका सबै · Select all shown</span></label>
      <span class="cp-c cp-h-ord">क्रम · Order</span>
      <span class="cp-c cp-h-nm">नाम · Name</span>
      <span class="cp-c cp-h-rl">भूमिका · डिजाइन · Role · design</span>
      <span class="cp-c cp-h-cd">कोड · Code</span>
      <span class="cp-c cp-h-ph">फोटो · Photo</span>
    </div>
    <ol class="cp-list" id="cpList" aria-label="प्रिन्ट क्रम · Print order">
      <?php foreach ($people as $p):
          $gl  = $groupLabel($p['group']);
          $gs  = $rowShort[$p['group']] ?? $gl;
          $des = $p['dNo'] > 0 ? '#' . $p['dNo'] : ($p['studio'] ? 'Studio · ' . $p['dName'] : $p['dName']);
          $hay = mb_strtolower($p['name'] . ' ' . $p['code'] . ' ' . $p['role'] . ' ' . $gl . ' ' . $p['dName'] . ($p['studio'] ? ' studio' : ''));
          $nm  = $p['name'] !== '' ? $p['name'] : ('#' . $p['id']);
          ?>
        <li class="cp-row" data-id="<?= (int) $p['id'] ?>" data-g="<?= $e($p['group']) ?>" data-ph="<?= $p['photo'] ? '1' : '0' ?>" data-s="<?= $e($hay) ?>" data-d="<?= $e($p['phone']) ?>" data-n="<?= $e($nm) ?>">
          <label class="cp-c cp-ck"><input type="checkbox" class="cp-cb" id="cpcb<?= (int) $p['id'] ?>" value="<?= (int) $p['id'] ?>" aria-label="<?= $e($nm) ?> छान्नुहोस् · Select <?= $e($nm) ?>"></label>
          <span class="cp-c cp-ord"><span class="cp-no" title="प्रिन्ट क्रम · Print order">–</span><button type="button" class="cp-mv" data-dir="-1" aria-label="माथि सार्नुहोस् · Move up: <?= $e($nm) ?>"><?= $icUp ?></button><button type="button" class="cp-mv" data-dir="1" aria-label="तल सार्नुहोस् · Move down: <?= $e($nm) ?>"><?= $icDown ?></button></span>
          <label class="cp-c cp-nm" for="cpcb<?= (int) $p['id'] ?>"><b><?= $e($nm) ?></b></label>
          <span class="cp-info">
            <span class="cp-c cp-rl"><span class="cp-g" title="<?= $e(trim($gl . ' — ' . $p['role'], ' —')) ?>"><i class="cp-dot d<?= (int) $p['gNo'] ?>" aria-hidden="true"></i><span><?= $e($gs) ?></span></span> <span class="cp-des" title="<?= $e($p['dName']) ?>"><?= $e($des) ?></span><?= $p['studio'] && $p['dNo'] > 0 ? ' <span class="cp-std" title="Card Studio मा राखेको डिजाइन · Saved in Card Studio">Studio</span>' : '' ?></span>
            <code class="cp-c cp-cd"><?= $e($p['code'] !== '' ? $p['code'] : '—') ?></code>
            <span class="cp-c cp-pht"><?= $p['photo'] ? '<span class="cp-tag ok">' . $icOk . 'तयार · Ready</span>' : '<span class="cp-tag warn">फोटो छैन · No photo</span>' ?></span>
          </span>
        </li>
      <?php endforeach; ?>
    </ol>
    <p class="cp-empty" id="cpEmpty"<?= $people === [] ? '' : ' hidden' ?>><?= $people === [] ? 'टिममा अहिले कोही सक्रिय छैन · Nobody active in the team yet.' : 'कोही भेटिएन · Nobody matches.' ?></p>
    <p class="cp-foot"><?= $roleAuto
        ? 'डिजाइन # भूमिकाअनुसार आफैं छानिन्छ; Card Studio मा राखेको डिजाइन पहिले। · Design # is picked by role; a design saved in Card Studio comes first.'
        : 'भूमिकाअनुसार डिजाइन बन्द छ: Card Studio मा डिजाइन नराखेकाको कार्ड अफिसको डिजाइनमा छापिन्छ। · Role designs are off: people without a Card Studio design print in the office default.' ?></p>
  </section>

  <aside class="cp-side">
  <section class="cp-box cp-sum" aria-labelledby="cpSumH">
    <h2 id="cpSumH">प्रिन्ट सारांश · Print summary</h2>
    <div class="cp-kpi"><span>छानिएको · Selected</span><b><span id="cpN">0</span> जना · people</b></div>
    <div class="cp-tiles">
      <div class="cp-tile" id="cpTvc"><span class="cp-tl">भिजिटिङ · Visiting</span><b><span id="cpSvc">0</span> A4</b><span class="cp-tc">10 / पाना · 10 per sheet</span></div>
      <div class="cp-tile" id="cpTid"><span class="cp-tl">ID</span><b><span id="cpSid">0</span> A4</b><span class="cp-tc">9 / पाना · 9 per sheet</span></div>
    </div>
<?php if (!$roleAuto): ?>
    <p class="cp-warn" id="cpRoleOff"><?= $icWarn ?><span>भूमिकाअनुसार डिजाइन बन्द छ — Card Studio मा डिजाइन नराखेकाको कार्ड "<?= $e($ofcName) ?>" मा छापिन्छ। · Role designs are off: people without a Card Studio design print in the office default.<?= $canSet ? ' <a href="/admin/easy-settings.php">खोल्नुहोस् · Turn on →</a>' : '' ?></span></p>
<?php endif; ?>
    <p class="cp-warn" id="cpNoPh" hidden><?= $icClock ?><span><b id="cpNoPhN">0</b> जनाको फोटो छैन — उनीहरूको कार्ड पछि बन्छ, बाँकी अहिले प्रिन्ट हुन्छ। · <span id="cpNoPhN2">0</span> without a photo wait; the rest print now.<?= $canStudio ? ' <a href="/admin/agent-cards.php">फोटो थप्नुहोस् · Add photos →</a>' : '' ?></span></p>
    <p class="cp-warn" id="cpHid" hidden><?= $icWarn ?><span><b id="cpHidN">0</b> छानिएका मान्छे अहिलेको फिल्टरमा देखिँदैनन् (तर छापिन्छन्)। · selected people are hidden by the filter (they still print).</span></p>
    <p class="cp-note">प्रिन्ट क्रम: सूचीको क्रम (१ पहिले) · Print order: the list order (1 first).</p>
    <div class="cp-act">
      <button type="button" class="btn cp-go" id="cpGo" disabled aria-describedby="cpWhy"><?= $icPrint ?> क्रमअनुसार प्रिन्ट · Print in this order</button>
      <button type="button" class="btn ghost cp-pdf" id="cpPdf" disabled aria-describedby="cpWhy cpPdfT"><?= $icPdf ?> PDF डाउनलोड · Download PDF</button>
      <p class="cp-why" id="cpWhy">पहिले कम्तीमा एक जना छान्नुहोस् · Pick at least one person first.</p>
      <p class="cp-cap" id="cpCap">एकपटकमा बढीमा 90 जना · At most 90 people per print.</p>
    </div>
    <p class="cp-note">हरेक पाना दुबैतर्फ छापिन्छ (अगाडि + पछाडि): दुबैतर्फ (duplex) र 100% साइजमा छाप्नुहोस्। · Every sheet prints on both sides (front + back): print two-sided, at 100%.</p>
    <p class="cp-note" id="cpPdfT">PDF: प्रिन्ट झ्याल आफैं खुल्छ, त्यहाँ "Save as PDF" छान्नुहोस्। · PDF: the print window opens by itself, choose "Save as PDF" there.</p>
  </section>
  </aside>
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
  /* sheets of A4 paper, each printed on both sides (total = id + vc; pages = the printed sides) */
  function sheets(n, what) {
    var o = { id: 0, vc: 0, total: 0, pages: 0 };
    n = Math.max(0, n | 0);
    if (n === 0) { return o; }
    if (what !== 'vc') { o.id = Math.ceil(n / PER.id); }
    if (what !== 'id') { o.vc = Math.ceil(n / PER.vc); }
    o.total = o.id + o.vc;
    o.pages = 2 * o.total;        // every front sheet has its back sheet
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
  /* the selected, in list order; with ready given, only people with a photo (the rest wait) */
  function printIds(order, sel, ready) {
    return order.filter(function (id) { return !!sel[id] && (!ready || !!ready[id]); }).slice(0, CAP);
  }
  /* ready=1: team-print.php drops anyone whose photo is gone; pdf=1: the print dialog opens by itself */
  function url(what, ids, pdf) {
    var w = what === 'id' || what === 'vc' ? what : 'all';
    return '/admin/team-print.php?what=' + w + ids.map(function (id) { return '&ids%5B%5D=' + (id | 0); }).join('') + '&ready=1' + (pdf ? '&pdf=1' : '');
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
  var rows = {}, serverIds = [], ready = {};
  Array.prototype.forEach.call(list.querySelectorAll('.cp-row'), function (li) {
    var id = parseInt(li.getAttribute('data-id'), 10);
    rows[id] = li;
    serverIds.push(id);
    if (li.getAttribute('data-ph') === '1') { ready[id] = 1; }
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
  /* the 90 cap counts the people who print now (with a photo); people still waiting for a photo do not use it up */
  var nReady = function () { return Object.keys(st.sel).filter(function (id) { return !!ready[id]; }).length; };
  var canAdd = function (id) { return !ready[id] || nReady() < CP.CAP; };
  (Array.isArray(saved.sel) ? saved.sel : []).forEach(function (id) {
    id = parseInt(id, 10);
    if (rows[id] && canAdd(id)) { st.sel[id] = 1; }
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
      var li = rows[id], ok = st.f === 'all' || li.getAttribute('data-g') === st.f;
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

  function render() {
    /* put the rows in st.order, moving only the ones out of place (a moved node loses focus) */
    var cur = list.firstElementChild;
    st.order.forEach(function (id) {
      var li = rows[id];
      if (li === cur) { cur = cur.nextElementSibling; } else { list.insertBefore(li, cur); }
    });
    var shown = shownMap(), ids = CP.printIds(st.order, st.sel, ready), pos = {};
    ids.forEach(function (id, i) { pos[id] = i + 1; });
    var vis = st.order.filter(function (id) { return shown[id]; });
    st.order.forEach(function (id) {
      var li = rows[id], on = !!st.sel[id], held = on && !ready[id], no = li.querySelector('.cp-no');
      li.hidden = !shown[id];
      li.classList.toggle('on', on);
      li.classList.toggle('held', held);
      li.querySelector('.cp-cb').checked = on;
      no.textContent = on && pos[id] ? String(pos[id]) : '–';
      no.title = held ? 'फोटो छैन — पछि छापिन्छ · No photo: prints later' : 'प्रिन्ट क्रम · Print order';
      var mv = li.querySelectorAll('.cp-mv');
      mv[0].disabled = vis[0] === id;
      mv[1].disabled = vis[vis.length - 1] === id;
    });
    $('cpEmpty').hidden = vis.length > 0;
    var visSel = vis.filter(function (id) { return st.sel[id]; }).length, all = $('cpAll');
    all.checked = vis.length > 0 && visSel === vis.length;
    all.indeterminate = visSel > 0 && visSel < vis.length;
    all.disabled = vis.length === 0;

    var picked = Object.keys(st.sel), n = ids.length, s = CP.sheets(n, st.what);
    $('cpN').textContent = picked.length;
    $('cpSvc').textContent = s.vc;
    $('cpSid').textContent = s.id;
    $('cpTvc').classList.toggle('off', st.what === 'id');
    $('cpTid').classList.toggle('off', st.what === 'vc');
    var noPh = picked.filter(function (id) { return !ready[id]; }).length;
    $('cpNoPh').hidden = noPh === 0;
    $('cpNoPhN').textContent = noPh; $('cpNoPhN2').textContent = noPh;
    var hid = ids.filter(function (id) { return !shown[id]; }).length;
    $('cpHid').hidden = hid === 0;
    $('cpHidN').textContent = hid;
    capText(n >= CP.CAP);
    $('cpGo').disabled = n === 0;
    $('cpGo2').disabled = n === 0;
    $('cpPdf').disabled = n === 0;
    $('cpWhy').textContent = picked.length === 0 ? 'पहिले कम्तीमा एक जना छान्नुहोस् · Pick at least one person first.'
      : (n === 0 ? 'छानिएका कसैको फोटो छैन — पहिले फोटो थप्नुहोस् · Nobody picked has a photo yet: add photos first.'
                 : 'A4 पाना नयाँ ट्याबमा खुल्छ · The A4 sheets open in a new tab.');
    $('cpBarN').textContent = picked.length;
    $('cpBarS').textContent = s.total;
    save();
  }

  list.addEventListener('change', function (ev) {
    var cb = ev.target;
    if (!cb.classList || !cb.classList.contains('cp-cb')) { return; }
    var id = parseInt(cb.value, 10);
    if (cb.checked) {
      if (!canAdd(id)) { cb.checked = false; capText(true); say('90 जना पुग्यो · 90 is the most per print.'); return; }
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
    var at = CP.printIds(st.order, st.sel, ready).indexOf(id) + 1;
    say(li.getAttribute('data-n') + ': ' + (at > 0 ? at + ' नम्बरमा छापिन्छ · prints at ' + at
                                                   : (st.order.indexOf(id) + 1) + ' नम्बरमा · now at ' + (st.order.indexOf(id) + 1)));
  });
  $('cpAll').addEventListener('change', function () {
    var shown = shownMap(), full = false;
    st.order.forEach(function (id) {
      if (!shown[id]) { return; }
      if (this.checked) {
        if (!st.sel[id]) { if (canAdd(id)) { st.sel[id] = 1; } else { full = true; } }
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
  function go(pdf) {
    var ids = CP.printIds(st.order, st.sel, ready);
    if (ids.length === 0) { return; }
    var u = CP.url(st.what, ids, pdf), w = window.open(u, '_blank');
    if (w) { try { w.opener = null; } catch (e) { /* cross-window */ } } else { location.href = u; }
  }
  $('cpGo').addEventListener('click', function () { go(false); });
  $('cpGo2').addEventListener('click', function () { go(false); });
  $('cpPdf').addEventListener('click', function () { go(true); });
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
