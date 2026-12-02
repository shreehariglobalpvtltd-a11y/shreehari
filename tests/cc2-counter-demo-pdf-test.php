<?php
/**
 * =====================================================================
 *  cc2-counter-demo-pdf-test.php — the owner's new sheets (2 Dec 2026,
 *  SHariGlobal_Daily_Counter_Account_with_Demo.pdf + SHariGlobal_Daily_Collection_Report_with_Demo.pdf):
 *  the demo figures, the one-column expenses, the HO location boxes + cash handover, and the
 *  downloadable PDF (includes/counterformpdf.php, api/counter-form.php?action=pdf).
 *  Reads only (local shari_test); writes nothing.
 *
 *     php -c .claude/php-dev.ini tests/cc2-counter-demo-pdf-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (DB_NAME !== 'shari_test') { fwrite(STDERR, "refusing: not shari_test\n"); exit(2); }
require_once INCLUDE_PATH . '/counterformview.php';
require_once INCLUDE_PATH . '/counterformpdf.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $info = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? "  \033[32mPASS\033[0m  " : "  \033[31mFAIL\033[0m  ") . $name . ($ok || $info === '' ? '' : ' — ' . $info) . "\n";
}
$near = static fn($a, $b): bool => $a !== null && abs((float) $a - (float) $b) < 0.001;
$pages = static fn(string $pdf): int => preg_match_all('#/Type\s*/Page(?!s)#', $pdf);

echo "-- 1. the counter demo = the owner's figures --\n";
$c = CounterForm::demoCounter();
check('pax 4 / 10 / 18, TOTAL PAX = reserved + online + offline = 32', $near($c['seats']['total'], 32) && $near($c['fare']['pax'], 32), json_encode($c['seats']));
check('32 × 3,500 = 1,12,000 − 2,000 = NET 1,10,000', $near($c['fare']['gross'], 112000) && $near($c['fare']['net'], 110000), json_encode($c['fare']));
check('expenses 300 + 200 + 150 + 250 = 900', $near($c['exp_total'], 900) && $near($c['pay']['expenses'], 900));
check('cash 70,000 + online 40,000 = 1,10,000 (= net fare)', $near($c['pay']['total'], 110000));
check('CASH LEFT = 70,000 − 900 − 65,000 = 4,100', $near($c['pay']['left'], 4100), json_encode($c['pay']));
check('given / received follow the handover 65,000', $near($c['given']['amount'], 65000) && $near($c['received']['amount'], 65000));
check('incharge + checked-by names kept', $c['filled_by'] === 'S.Thapa' && $c['checked_by'] === 'Dileep');

echo "-- 2. one expense column --\n";
$d = CounterForm::normalize(['exp' => [['type' => 'Diesel', 'detail' => 'Pump 7', 'amount' => 1000], [], ['detail' => 'चिया', 'amount' => '५०']]]);
check('type + detail read as "Diesel – Pump 7"; an empty line closes up', $d['exp'][0]['detail'] === 'Diesel – Pump 7' && $d['exp'][1]['detail'] === 'चिया'
    && $near($d['exp'][1]['amount'], 50) && $d['exp'][2]['amount'] === null && count($d['exp']) === CounterForm::EXP_ROWS, json_encode($d['exp'], JSON_UNESCAPED_UNICODE));
$many = [];
for ($i = 1; $i <= 9; $i++) { $many[] = ['detail' => 'x' . $i, 'amount' => 10 * $i]; }
$d = CounterForm::normalize(['exp' => $many]);
check('9 lines: 5 kept, the rest fold into "अन्य · Others (4)" = 60+70+80+90', count($d['exp']) === 6 && str_contains($d['exp'][5]['detail'], 'Others (4)')
    && $near($d['exp'][5]['amount'], 300) && $near($d['exp_total'], 450), json_encode($d['exp'], JSON_UNESCAPED_UNICODE));

echo "-- 3. the HO demo = the owner's figures --\n";
$h = CounterForm::demoHo();
check('6 rows AMD, Mehsana HO, Surat, Rajkot, Baroda, Ambli Bhupal', implode('|', array_column($h['rows'], 'name')) === 'AMD|Mehsana HO|Surat|Rajkot|Baroda|Ambli Bhupal',
    implode('|', array_column($h['rows'], 'name')));
check('row total = cash + online (AMD 1,10,000)', $near($h['rows'][0]['total'], 110000));
check('TOTAL 58 / 1,26,500 / 74,500 / 1,650 / 98,000 / 2,01,000', $near($h['tot']['pax'], 58) && $near($h['tot']['cash'], 126500) && $near($h['tot']['online'], 74500)
    && $near($h['tot']['expenses'], 1650) && $near($h['tot']['handover'], 98000) && $near($h['tot']['total'], 201000), json_encode($h['tot']));
check('location boxes mirror the rows: AMD 32 … Ambli Bhupal 3, "Mehsana" (no HO), TOTAL PAX 58',
    $h['locs'][0]['name'] === 'AMD' && $near($h['locs'][0]['pax'], 32) && $h['locs'][1]['name'] === 'Mehsana' && $near($h['locs'][5]['pax'], 3) && $near($h['loc_total'], 58),
    json_encode($h['locs']));
check('extra 1,200 + 800 = 2,000; total expenses 1,650 + 2,000 = 3,650', $near($h['extra_total'], 2000) && $near($h['sum']['expenses'], 3650));
check('BALANCE = 2,01,000 − 3,650 − 98,000 = 99,350', $near($h['sum']['remaining'], 99350), json_encode($h['sum']));
check('HO cash handover given / received kept', $h['given']['name'] === 'सुरेश थापा (AMD)' && $near($h['received']['amount'], 65000));
$old = CounterForm::hoNormalize(['extra' => [['type' => 'Toll', 'where' => 'Agra', 'by' => 'Driver', 'amount' => 100]], 'locs' => [['name' => 'X', 'pax' => 99]]]);
check('old report: "Where" folds into the label; typed location boxes give way to the rows', $old['extra'][0]['type'] === 'Toll (Agra)' && $old['loc_total'] === null
    && $old['locs'][0]['pax'] === null, json_encode([$old['extra'][0], $old['locs'][0]]));

echo "-- 4. the sheets --\n";
$cs = CounterFormView::counterSheet($c, ['demo' => true]);
check('demo counter sheet: stamp + watermark + the how-to note', str_contains($cs, 'DEMO / नमूना') && str_contains($cs, 'cf-wm') && str_contains($cs, 'भर्ने तरिका'));
check('demo counter sheet shows 4,100 and 1,10,000', str_contains($cs, 'value="4,100"') && str_contains($cs, 'value="1,10,000"'));
$hs = CounterFormView::hoSheet($h, ['demo' => true]);
check('demo HO sheet shows 99,350, 3,650 and the handover names', str_contains($hs, 'value="99,350"') && str_contains($hs, 'value="3,650"') && str_contains($hs, 'दिलिप सुनार (HO)'));
check('HO extra lines: 2 printed, 2 more behind "+ अर्को खर्च"', substr_count($hs, 'class="cf-more" hidden') === 2 && str_contains($hs, 'data-addrow'));
$blank = CounterFormView::counterSheet(CounterForm::emptyData(''), ['blank' => true]);
check('blank sheet: rules box (office rules or the four short ones), no demo stamp', str_contains($blank, 'class="cf-rules"') && !str_contains($blank, 'DEMO / नमूना'));

echo "-- 5. the PDF --\n";
$p1 = CounterFormPdf::counter($c, ['demo' => true]);
check('counter demo PDF: a PDF, one A4 page', str_starts_with($p1, '%PDF-') && $pages($p1) === 1 && str_contains($p1, '/MediaBox [0 0 595.28 841.89]'), (string) $pages($p1));
$p2 = CounterFormPdf::ho($h, ['demo' => true]);
check('HO demo PDF: one page', str_starts_with($p2, '%PDF-') && $pages($p2) === 1);
$p3 = CounterFormPdf::counter(CounterForm::emptyData(''), ['blank' => true]);
$p4 = CounterFormPdf::ho(CounterForm::hoBlank(), ['blank' => true]);
check('blank PDFs: one page each', $pages($p3) === 1 && $pages($p4) === 1);
$big = CounterForm::hoNormalize(['rows' => array_merge($h['rows'], [['name' => 'Extra 1', 'cash' => 1], ['name' => 'Extra 2', 'cash' => 2]]),
    'extra' => array_fill(0, 4, ['type' => 'Toll', 'by' => 'Driver', 'amount' => 10])]);
$p5 = CounterFormPdf::ho($big);
check('HO with 8 counters + 4 extra lines still fits one page', $pages($p5) === 1);

echo "-- 6. the API (through the local server at APP_URL, when it is up) --\n";
$base = rtrim((string) APP_URL, '/');
$http = static function (string $url, ?array $post = null): string {
    $ctx = stream_context_create(['http' => ['method' => $post === null ? 'GET' : 'POST', 'ignore_errors' => true, 'timeout' => 30,
        'header' => "Content-Type: application/json\r\n", 'content' => $post === null ? '' : (string) json_encode($post)]]);
    return (string) @file_get_contents($url, false, $ctx);
};
if (@fsockopen((string) parse_url($base, PHP_URL_HOST), (int) (parse_url($base, PHP_URL_PORT) ?: 80), $en, $es, 2) === false) {
    echo "  (skipped: no local server at $base)\n";
} else {
    $o = $http($base . '/api/counter-form.php?action=pdf&form=ho&demo=1');
    check('GET ?action=pdf&form=ho&demo=1 → a one-page PDF', str_starts_with($o, '%PDF-') && $pages($o) === 1, mb_substr($o, 0, 200));
    $o = $http($base . '/api/counter-form.php?action=pdf&form=counter&blank=1');
    check('GET blank counter → a one-page PDF', str_starts_with($o, '%PDF-') && $pages($o) === 1, mb_substr($o, 0, 200));
    $o = $http($base . '/api/counter-form.php', ['action' => 'pdf', 'form' => 'counter', 'data' => ['fare' => ['rate' => 100], 'seats' => ['offline' => 3], 'pay' => ['cash' => 999, 'left' => 1]]]);
    check('POST typed figures → a PDF (totals made again on the server)', str_starts_with($o, '%PDF-') && $pages($o) === 1, mb_substr($o, 0, 200));
}

echo "\n  $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
