<?php
/**
 * admin/team-print.php?ids[]=1&ids[]=2&what=all|id|vc — A4 print sheets of
 * ID and/or visiting cards for the chosen members, true size, with cut
 * guides and the backs mirrored for long-edge duplex printing.
 *
 * 3 Dec 2026 (mc2, the owner's print-queue canvas), two optional switches
 * that admin/card-print.php sends:
 *   ready=1  people without a photo file wait: they are left out of the
 *            sheets (the old Team -> Cards form does not send it and still
 *            prints them with initials);
 *   pdf=1    the same sheets, plus a note to choose "Save as PDF" and the
 *            browser's print window opening by itself (the browser makes
 *            the PDF; ApCard::printHtml itself is unchanged).
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/agentpro-card.php';
admin_boot();
if (!(Auth::can('staff.manage') || Auth::can('commissions.view'))) {
    http_response_code(403);
    exit('You do not have permission to print cards.');
}
$ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_GET['ids'] ?? [])))));
$onlyReady = ($_GET['ready'] ?? '') === '1';
$pdf       = ($_GET['pdf'] ?? '') === '1';
$members = [];
$held = 0;
foreach (array_slice($ids, 0, 90) as $id) {
    $m = AgentPro::member($id);
    if ($m === null) {
        continue;
    }
    if ($onlyReady && ApCard::photoAbs($m) === '') {   // no photo yet: their card waits
        $held++;
        continue;
    }
    $members[] = $m;
}
if ($members === []) {
    http_response_code(400);
    exit($onlyReady && $held > 0
        ? 'छानिएका कसैको फोटो छैन — पहिले फोटो थप्नुहोस् · Nobody picked has a photo yet: add photos first.'
        : 'Choose at least one member on Team → Print cards.');
}
$what = in_array($_GET['what'] ?? '', ['id', 'vc'], true) ? (string) $_GET['what'] : 'all';
Logger::audit('agentpro.cards_printed', 'admin', implode(',', $ids), null,
    ['what' => $what, 'count' => count($members)] + ($onlyReady ? ['held' => $held] : []) + ($pdf ? ['pdf' => true] : []), 'Card sheets printed');
header('Content-Type: text/html; charset=utf-8');
$tpl = preg_replace('/[^a-z]/', '', (string) ($_GET['tpl'] ?? '')) ?? '';   // 6 Nov 2026: one design for the whole sheet
$html = ApCard::printHtml($members, $what, Settings::getString('company_name', APP_NAME) . ' cards', $tpl);
if ($pdf) {
    // PDF mode: a note (never printed) + the print window once the card fonts are in
    $add = '<style>.pdf-note{position:fixed;left:50%;bottom:16px;transform:translateX(-50%);z-index:40;margin:0;max-width:calc(100% - 32px);'
         . 'box-sizing:border-box;padding:12px 18px;border-radius:12px;background:#13224F;color:#fff;font:600 16px/1.45 system-ui,sans-serif;'
         . 'text-align:center;box-shadow:0 6px 24px rgba(0,0,0,.3)}@media print{.pdf-note{display:none!important}}</style>'
         . '<p class="pdf-note" role="note">प्रिन्ट झ्यालमा "Save as PDF" छान्नुहोस् · In the print window, choose "Save as PDF"</p>'
         . '<script>/*pdf-autoprint*/(function(){var done=false;function go(){if(done){return;}done=true;setTimeout(function(){window.print();},300);}'
         . 'addEventListener("load",function(){var f=document.fonts&&document.fonts.ready;if(f&&f.then){f.then(go,go);}else{go();}});})();</script>';
    $at = strripos($html, '</body>');
    $html = $at === false ? $html . $add : substr_replace($html, $add, $at, 0);
}
echo $html;
