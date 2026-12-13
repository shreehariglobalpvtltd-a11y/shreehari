<?php
/**
 * =====================================================================
 *  tests/wa-cheapest-test.php - 29 Nov 2026 (owner: "2 tai use garne, jun
 *  sasto hunchha tei decide garera use garne")
 *
 *  WaRoute::cheaper() picks Meta or AiSensy for one paid ticket; Notify
 *  sends the ticket on AiSensy when that is the pick and falls back to the
 *  Meta route when AiSensy fails.
 *
 *  No network: whatsapp/api.php's $GLOBALS['WA_GRAPH_HOOK'], WaRoute::$transport
 *  and Notify::$aisCheaperHook see every send; settings are overridden
 *  in-process only; rows written for the test number are removed.
 *    php -c .claude/php-dev.ini tests/wa-cheapest-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

define('META_ACCESS_TOKEN', 'CHEAP_TEST_TOKEN');
define('META_PHONE_NUMBER_ID', '555000111000778');
define('META_WABA_ID', '555000111000667');
define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/notify.php';
require_once INCLUDE_PATH . '/waroute.php';
require_once ROOT_PATH . '/whatsapp/aisensy.php';

$PASS = 0; $FAIL = 0;
function check(string $label, bool $ok, string $why = ''): void
{
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $label\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $label" . ($why !== '' ? ' — ' . $why : '') . "\n"; }
}
function tset(string $k, mixed $v): void
{
    Settings::get('__load__');
    $r = new ReflectionProperty(Settings::class, 'cache');
    $c = (array) $r->getValue();
    $c[$k] = ['value' => is_bool($v) ? ($v ? '1' : '0') : (string) $v, 'type' => is_bool($v) ? 'bool' : (is_float($v) ? 'float' : 'string'), 'public' => false];
    $r->setValue(null, $c);
}

$graph = [];
$GLOBALS['WA_GRAPH_HOOK'] = static function (string $to, array $body, string $type) use (&$graph): array {
    $graph[] = ['to' => $to, 'type' => (string) ($body['type'] ?? $type)];
    return ['success' => false, 'message_id' => '', 'error' => '(#131047) closed window in test', 'http' => 400, 'code' => 131047];
};
$route = [];
WaRoute::$transport = static function (string $to, string $text, ?string $image = null) use (&$route): array {
    $route[] = ['to' => $to, 'text' => $text];
    return ['success' => false, 'message_id' => '', 'error' => 'refused in test', 'http' => 400];
};

$IN = '919800011122';           // no inbound record = window closed
$NP = '9779800011122';
$startLog = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM message_logs', [], 0);
/* Isolation (CI, 13 Dec 2026): WaRoute::aisensyUsable() reads the last 6 h of
   AiSensy rows in message_logs. Every earlier suite that sells a ticket on a
   database whose whatsapp_driver is 'aisensy' but which holds no AiSensy key
   (a repository-built test database) logs a failed 'aisensy' row, so this
   suite found "AiSensy not usable" for a reason that is not its own. Those
   rows are moved 7 h back for the length of the suite and put back after;
   nothing is deleted. */
$agedAis = array_map('intval', array_column(Database::fetchAll(
    "SELECT id FROM message_logs WHERE provider = 'aisensy' AND id <= :s AND created_at >= NOW() - INTERVAL 6 HOUR",
    ['s' => $startLog]
), 'id'));
if ($agedAis !== []) {
    Database::run('UPDATE message_logs SET created_at = created_at - INTERVAL 7 HOUR WHERE id IN (' . implode(',', $agedAis) . ')');
}

tset('whatsapp_driver', 'click_to_chat');
tset('wa_policy', 'meta_first');
tset('wa_meta_templates_on', true);
tset('wa_paid_daily_limit', '');
tset('wa_global_daily_cap', '0');
foreach (['in', 'np', 'ot'] as $cc) { tset('wam_rate_' . $cc . '_utility', 0.13); tset('wam_rate_ais_' . $cc . '_utility', 0.13); }

echo "\n=== WhatsApp cheapest sender (Meta vs AiSensy) ===\n\n";
try {
    tset('wa_auto_cheapest_on', false);
    $c = WaRoute::cheaper($IN);
    check('switch off: Meta, as before', $c['pick'] === 'meta' && str_contains($c['why'], 'off'), json_encode($c));

    tset('wa_auto_cheapest_on', true);
    tset('aisensy_api_key', '');
    $c = WaRoute::cheaper($IN);
    check('no AiSensy key: Meta', $c['pick'] === 'meta' && str_contains($c['why'], 'no AiSensy key'), json_encode($c));

    tset('aisensy_api_key', 'test-key-not-real');
    tset('aisensy_mode', 'off');
    $c = WaRoute::cheaper($IN);
    check('AiSensy backup off: Meta', $c['pick'] === 'meta' && str_contains($c['why'], 'aisensy_mode'), json_encode($c));

    tset('aisensy_mode', 'fallback');
    $c = WaRoute::cheaper($IN);
    check('same price: Meta (own number)', $c['pick'] === 'meta' && $c['country'] === 'IN', json_encode($c));

    tset('wam_rate_ais_in_utility', 0.05);
    $c = WaRoute::cheaper($IN);
    check('AiSensy cheaper in India: AiSensy', $c['pick'] === 'aisensy' && abs($c['aisensy'] - 0.05) < 0.0001, json_encode($c));
    $c = WaRoute::cheaper($NP);
    check('  Nepal number uses the Nepal rate (tie): Meta', $c['pick'] === 'meta' && $c['country'] === 'NP', json_encode($c));
    tset('wam_rate_np_utility', 1.00);
    tset('wam_rate_ais_np_utility', 0.90);
    $c = WaRoute::cheaper($NP);
    check('  AiSensy cheaper for Nepal: AiSensy', $c['pick'] === 'aisensy', json_encode($c));

    tset('wam_rate_ais_in_utility', 0.20);
    $c = WaRoute::cheaper($IN);
    check('Meta cheaper: Meta', $c['pick'] === 'meta', json_encode($c));
    tset('wa_meta_templates_on', false);
    $c = WaRoute::cheaper($IN);
    check('Meta templates off: AiSensy even if dearer', $c['pick'] === 'aisensy' && str_contains($c['why'], 'Meta templates are off'), json_encode($c));
    tset('wa_meta_templates_on', true);

    tset('wa_policy', 'meta_only');
    $c = WaRoute::cheaper($IN);
    check('policy meta_only: never AiSensy', $c['pick'] === 'meta', json_encode($c));
    tset('wa_policy', 'meta_first');

    for ($i = 0; $i < 3; $i++) {
        Database::run("INSERT INTO message_logs (channel, provider, to_number, body, status, error, purpose, created_at)
                       VALUES ('whatsapp', 'aisensy', :t, 'cheap test', 'failed', 'plan expired (test)', 'cheap_test', NOW())", ['t' => $IN]);
    }
    tset('wam_rate_ais_in_utility', 0.05);
    $c = WaRoute::cheaper($IN);
    check('AiSensy failing (3 fails in 6 h): Meta', $c['pick'] === 'meta' && str_contains($c['why'], 'all failed'), json_encode($c));
    Database::run("DELETE FROM message_logs WHERE id > :s AND purpose = 'cheap_test'", ['s' => $startLog]);

    /* ---- Notify::whatsapp end to end ---- */
    $bid = (int) Database::scalar('SELECT id FROM bookings ORDER BY id DESC LIMIT 1', [], 0);
    if ($bid <= 0) { throw new RuntimeException('no booking row to test with'); }
    $calls = 0;
    Notify::$aisCheaperHook = static function (string $to, int $b, string $pnr) use (&$calls): array {
        $calls++;
        return ['success' => true, 'message_id' => 'ais-cheap-1', 'error' => '', 'how' => 'image template'];
    };
    $r = Notify::whatsapp($IN, 'cheap test ticket', null, null, ['1' => 'Test'], $bid, ['purpose' => 'ticket_resend']);
    $j = Notify::whatsappJournal();
    $last = end($j) ?: [];
    check('AiSensy cheaper: the ticket goes on AiSensy', $r === true && $calls === 1 && ($last['reason'] ?? '') === 'aisensy_cheaper', json_encode([$r, $calls, $last]));
    check('  no Meta template was tried', !array_filter($route, static fn($x) => str_starts_with((string) $x['text'], 'template:')));
    $row = Database::fetch("SELECT provider, status FROM message_logs WHERE id > :s AND to_number LIKE :t ORDER BY id DESC LIMIT 1", ['s' => $startLog, 't' => '%9800011122']);
    check('  logged as an AiSensy send', ($row['provider'] ?? '') === 'aisensy' && ($row['status'] ?? '') === 'sent', json_encode($row));

    Notify::$aisCheaperHook = static function (string $to, int $b, string $pnr) use (&$calls): array {
        $calls++;
        return ['success' => false, 'message_id' => '', 'error' => 'plan expired', 'how' => ''];
    };
    $calls = 0;
    $before = count(Notify::whatsappJournal());
    $r = Notify::whatsapp($IN, 'cheap test ticket 2', null, null, ['1' => 'Test'], $bid, ['purpose' => 'ticket_resend']);
    $new = array_slice(Notify::whatsappJournal(), $before);
    check('AiSensy fails: it was tried once, then the Meta route carried on', $calls === 1 && !array_filter($new, static fn($x) => ($x['reason'] ?? '') === 'aisensy_cheaper'), json_encode([$calls, $new]));
    $fail = Database::fetch("SELECT error FROM message_logs WHERE id > :s AND provider = 'aisensy' AND status = 'failed' AND to_number LIKE :t ORDER BY id DESC LIMIT 1", ['s' => $startLog, 't' => '%9800011122']);
    check('  the AiSensy failure is logged with the reason', str_contains((string) ($fail['error'] ?? ''), 'cheaper pick'), json_encode($fail));

    tset('wam_rate_ais_in_utility', 0.50);
    $calls = 0;
    Notify::whatsapp($IN, 'cheap test ticket 3', null, null, ['1' => 'Test'], $bid, ['purpose' => 'ticket_resend']);
    check('Meta cheaper: AiSensy is not called', $calls === 0);
} catch (Throwable $e) {
    check('test ran without an exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    Notify::$aisCheaperHook = null;
    WaRoute::$transport = null;
    Database::run("DELETE FROM message_logs WHERE id > :s AND (to_number LIKE :t OR purpose = 'cheap_test')", ['s' => $startLog, 't' => '%9800011122']);
    if ($agedAis !== []) {
        Database::run('UPDATE message_logs SET created_at = created_at + INTERVAL 7 HOUR WHERE id IN (' . implode(',', $agedAis) . ')');
    }
}
echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
