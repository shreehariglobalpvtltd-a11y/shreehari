<?php
/**
 * =====================================================================
 *  cs1-counter-simple-test.php — the SIMPLE counter form (owner 3 Dec 2026:
 *  "एक काउन्टरले भरेपछि अटोमेटिक मुख्य हिसाबमा जोडियोस्, २ वटा हिसाब, नेपालको
 *  लागि सिम्पल - मान्छे र पैसा कति भयो").
 *
 *    - counter_simple_on OFF: the morning link shows the A4 sheet, exactly as before
 *    - ON: the link opens the simple form; &full=1 still the A4 sheet
 *    - a simple save = the same counter_forms row (kind simple), so it is in the day's
 *      main account at once; saving again with the edit key corrects it (no 2nd row)
 *    - two accounts: India (₹) and Nepal (रू), never added together; the ₹ HO sheet
 *      leaves the Nepal counter out; WhatsApp texts say रू for a Nepal counter
 *
 *  LOCAL shari_test only, throwaway counters CST1 (India) / CSN1 (Nepal); everything
 *  it writes is deleted, settings put back. Needs the dev server (argv[1] / SHG_TEST_BASE).
 *
 *     php -c .claude/php-dev.ini -d extension=php_sodium.dll tests/cs1-counter-simple-test.php [base-url]
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (DB_NAME !== 'shari_test') { exit("Refusing to run: DB_NAME is not shari_test.\n"); }
require_once INCLUDE_PATH . '/counterformview.php';
require_once INCLUDE_PATH . '/dayaccount.php';
$BASE = rtrim($argv[1] ?? (getenv('SHG_TEST_BASE') ?: APP_URL), '/');
if (preg_match('#shreehariglobal\.#i', $BASE) === 1) { exit("REFUSED: never against the live site.\n"); }

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 400) : '') . "\n"; }
}
function getUrl(string $url): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_NOPROXY => '*']);
    $b = (string) curl_exec($ch); $c = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$c, $b];
}
function postJson(string $url, array $body): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_NOPROXY => '*', CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json']]);
    $b = (string) curl_exec($ch); $c = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$c, json_decode($b, true), $b];
}

const DESKS = ['CST1', 'CSN1'];
$KEYS = ['counter_simple_on', 'counter_form_on', 'counter_form_link_on', 'day_acct_on', 'counter_form_link_ver'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
$day = todayISO();
$clean = static function () use ($day): void {
    $in = "'" . implode("','", DESKS) . "'";
    foreach (Database::fetchAll("SELECT id FROM counter_forms WHERE desk_key IN ($in)") as $r) {
        Database::run('DELETE FROM counter_forms WHERE id = :i', ['i' => (int) $r['id']]);
    }
    try { Database::run("DELETE FROM audit_logs WHERE entity_type = 'counter_forms' AND new_values LIKE '%\"desk\":\"CS%'"); } catch (Throwable $e) {}
    Database::run("DELETE FROM counter_locations WHERE code IN ($in)");
    try { Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'cform%'"); } catch (Throwable $e) {}
    CounterDesk::flush();
};
$restored = false;
$restore = static function () use (&$restored, $KEYS, $saved, $clean): void {
    if ($restored) { return; }
    $restored = true;
    foreach ($KEYS as $k) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        if ($saved[$k] !== null) { Database::insert('settings', $saved[$k]); }
    }
    Settings::flush();
    $clean();
};
register_shutdown_function($restore);
$setS = static function (string $k, string $v): void { Settings::set($k, $v, 'bool', 'counter', false); Settings::flush(); };

echo "\n=== cs1 simple counter form ($BASE) ===\n";
$clean();
Database::insert('counter_locations', ['code' => 'CST1', 'name' => 'Cs1 India Test', 'currency' => 'INR', 'country' => 'IN', 'is_active' => 1, 'sort_order' => 997]);
Database::insert('counter_locations', ['code' => 'CSN1', 'name' => 'Cs1 Nepal Test', 'currency' => 'NPR', 'country' => 'NP', 'is_active' => 1, 'sort_order' => 998]);
CounterDesk::flush();
$setS('counter_form_on', '1');
$setS('counter_form_link_on', '1');
$setS('day_acct_on', '0');   // no WhatsApp from the dev server's saves
DayAccount::$transport = static fn(): bool => true;

echo "-- helpers\n";
check('currencyOf: Nepal counter = NPR, India = INR', CounterForm::currencyOf('CSN1') === 'NPR' && CounterForm::currencyOf('CST1') === 'INR');
check('money(): रू for NPR, ₹ for INR', CounterForm::money(12500, 'NPR') === 'रू 12,500' && CounterForm::money(800, 'INR') === '₹800');
$n = CounterForm::normalize(['kind' => 'simple', 'seats' => ['total' => 12], 'manual' => ['seats.total'], 'pay' => ['cash' => 9000, 'online' => 3000, 'handover' => 5000],
    'exp' => [['detail' => 'चिया', 'amount' => 200]], 'filled_by' => 'Ram']);
check('simple data -> pax 12, cash+QR 12000, expense 200, cash left 3800', (int) $n['fare']['pax'] === 12 && (float) $n['pay']['total'] === 12000.0
    && (float) $n['pay']['expenses'] === 200.0 && (float) $n['pay']['left'] === 3800.0 && ($n['kind'] ?? '') === 'simple', json_encode($n['pay']));
check('a normal (A4) form carries no kind key - old data byte-same', !array_key_exists('kind', CounterForm::normalize(['seats' => ['offline' => 3]])));

echo "-- switch OFF = the A4 sheet as before\n";
$setS('counter_simple_on', '0');
$kN = CounterForm::linkToken('CSN1');
[$c, $b] = getUrl($BASE . '/counter-form.php?k=' . rawurlencode($kN));
check('OFF: morning link 200 with the A4 sheet, no simple form', $c === 200 && str_contains($b, 'class="cf-sheet') && !str_contains($b, 'id="cs-pax"'), "$c " . mb_substr(strip_tags($b), 0, 200));
check('OFF: no "simple form" button on the A4 page', !str_contains($b, 'Simple form'));

echo "-- switch ON = the simple form\n";
$setS('counter_simple_on', '1');
[$c, $b] = getUrl($BASE . '/counter-form.php?k=' . rawurlencode($kN));
check('ON: the link opens the simple form (people, cash, QR, expense, name)', $c === 200 && str_contains($b, 'id="cs-pax"') && str_contains($b, 'id="cs-cash"')
    && str_contains($b, 'id="cs-online"') && str_contains($b, 'id="cs-exp"') && str_contains($b, 'id="cs-name"'), "$c");
check('ON: a Nepal counter shows the Nepal account in रू', str_contains($b, 'नेपाल हिसाब (रू)') && str_contains($b, '"cur":"NPR"'));
check('ON: "Full form" link keeps the A4 sheet one tap away', str_contains($b, '&amp;full=1'));
[$c, $b2] = getUrl($BASE . '/counter-form.php?k=' . rawurlencode($kN) . '&full=1');
check('ON: &full=1 = the A4 sheet, with a way back to the simple form', $c === 200 && str_contains($b2, 'class="cf-sheet') && str_contains($b2, 'Simple form'));
[$c, $b3] = getUrl($BASE . '/counter-form.php?k=' . rawurlencode(CounterForm::linkToken('CST1')));
check('ON: an India counter shows the India account in ₹', $c === 200 && str_contains($b3, 'भारत हिसाब (₹)') && str_contains($b3, '"cur":"INR"'));
[$c] = getUrl($BASE . '/counter-form.php?k=CSN1.1.bad');
check('a bad link is still refused (403)', $c === 403, (string) $c);

echo "-- save from the morning link = main account at once\n";
$body = ['action' => 'save', 'k' => $kN, 'client_uuid' => 'cs1-' . bin2hex(random_bytes(6)), 'source' => 'manual',
    'data' => ['kind' => 'simple', 'date' => $day, 'counter_no' => 'CSN1', 'seats' => ['total' => 12], 'manual' => ['seats.total'],
        'pay' => ['cash' => 9000, 'online' => 3000, 'handover' => 5000], 'exp' => [['detail' => 'चिया', 'amount' => 200]], 'filled_by' => 'Ram Nepal']];
[$c, $j, $raw] = postJson($BASE . '/api/counter-form.php', $body);
check('Nepal simple save: 200, a form id + edit key', $c === 200 && (int) ($j['data']['form']['id'] ?? 0) > 0 && (string) ($j['data']['edit'] ?? '') !== '', "$c $raw");
$fid = (int) ($j['data']['form']['id'] ?? 0); $edit = (string) ($j['data']['edit'] ?? ''); $ver = (int) ($j['data']['form']['version'] ?? 0);
$row = Database::fetch('SELECT * FROM counter_forms WHERE id = :i', ['i' => $fid]) ?? [];
check('the row: desk CSN1, pax 12, cash 9000, QR 3000, expense 200, left 3800, via link', ($row['desk_key'] ?? '') === 'CSN1' && (int) $row['pax'] === 12
    && (float) $row['cash'] === 9000.0 && (float) $row['online'] === 3000.0 && (float) $row['expenses'] === 200.0 && (float) $row['cash_left'] === 3800.0 && $row['via'] === 'link', json_encode($row));
[$c, $j] = postJson($BASE . '/api/counter-form.php', ['action' => 'save', 'k' => CounterForm::linkToken('CST1'), 'client_uuid' => 'cs1-' . bin2hex(random_bytes(6)),
    'data' => ['kind' => 'simple', 'date' => $day, 'seats' => ['total' => 5], 'manual' => ['seats.total'], 'pay' => ['cash' => 4000, 'online' => 1500], 'filled_by' => 'Shyam India']]);
check('India simple save: 200', $c === 200, (string) $c);

$mh = CounterForm::mainHisab($day);
$np = array_values(array_filter($mh['NP']['rows'], static fn($r) => $r['desk'] === 'CSN1'))[0] ?? [];
$inr = array_values(array_filter($mh['IN']['rows'], static fn($r) => $r['desk'] === 'CST1'))[0] ?? [];
check('main account NP: the Nepal counter, pax 12, total रू 12000, left 3800', ($np['pax'] ?? 0) === 12 && (float) ($np['total'] ?? 0) === 12000.0 && (float) ($np['left'] ?? 0) === 3800.0, json_encode($np));
check('main account IN: the India counter, pax 5, total ₹5500', ($inr['pax'] ?? 0) === 5 && (float) ($inr['total'] ?? 0) === 5500.0, json_encode($inr));
check('two accounts never mixed: the Nepal counter is not in IN, the India one not in NP',
    !in_array('CSN1', array_column($mh['IN']['rows'], 'desk'), true) && !in_array('CST1', array_column($mh['NP']['rows'], 'desk'), true));
$ho = CounterForm::hoFromForms($day);
check('the ₹ HO sheet leaves the Nepal counter out (no रू in ₹ totals)', !in_array('CSN1', array_column($ho['rows'], 'desk'), true)
    && in_array('CST1', array_column($ho['rows'], 'desk'), true), json_encode(array_column($ho['rows'], 'desk')));

echo "-- save again = the same form corrected\n";
$body['id'] = $fid; $body['edit'] = $edit; $body['version'] = $ver;
$body['data']['seats']['total'] = 14; $body['data']['pay']['cash'] = 10000;
[$c, $j, $raw] = postJson($BASE . '/api/counter-form.php', $body);
$cnt = (int) Database::scalar("SELECT COUNT(*) FROM counter_forms WHERE desk_key = 'CSN1' AND deleted_at IS NULL");
check('second save with the edit key: same id, still ONE form, pax 14', $c === 200 && (int) ($j['data']['form']['id'] ?? 0) === $fid && $cnt === 1
    && (int) ($j['data']['form']['pax'] ?? 0) === 14, "$c $cnt $raw");
[$c, $b] = getUrl($BASE . '/api/counter-form.php?action=get&id=' . $fid . '&edit=' . rawurlencode($edit) . '&k=' . rawurlencode($kN));
check('the phone re-opens its own form with the edit key', $c === 200 && str_contains($b, '"pax":14'), "$c");
[$c] = getUrl($BASE . '/api/counter-form.php?action=get&id=' . $fid . '&edit=wrong&k=' . rawurlencode($kN));
check('a wrong edit key cannot open it', $c === 404, (string) $c);

echo "-- WhatsApp words\n";
$view = CounterForm::view(CounterForm::get($fid));
$t = DayAccount::formText($view, 'office');
check('office message for a Nepal counter says रू, never ₹', str_contains($t, 'रू 10,000') && !str_contains($t, '₹'), $t);
$tIn = DayAccount::formText(CounterForm::view(CounterForm::get((int) Database::scalar("SELECT id FROM counter_forms WHERE desk_key = 'CST1'"))), 'office');
check('an India counter message keeps ₹ as before', str_contains($tIn, '₹4,000') && !str_contains($tIn, 'रू'), $tIn);
$ht = DayAccount::hoText(CounterForm::hoState($day, ''));
check('evening HO summary: a Nepal (रू) block of its own', str_contains($ht, 'नेपाल हिसाब (रू)') && str_contains($ht, 'रू 13,000'), $ht);

$restore();
echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
