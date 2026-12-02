<?php
/**
 * aiscamp1 (2 Dec 2026): AiSensy BASIC-plan campaign key -> tickets through the Campaign API.
 * Every HTTP call is a stub (AiSensyAPI::$httpHook) - nothing leaves this machine.
 *
 *    php -c .claude/php-dev.ini tests/aiscamp1-campaign-test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);
require_once $ROOT . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once ROOT_PATH . '/whatsapp/aisensy.php';
require_once INCLUDE_PATH . '/aisensyauto.php';

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
$keep = [];
function setKeep(string $k, ?string $v, string $t = 'string'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT svalue, stype FROM settings WHERE skey = :k', ['k' => $k]); }
    if ($v === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); } else { Settings::set($k, $v, $t, 'whatsapp', false); }
    Settings::flush();
}

const JWT = 'eyJhbGciOiJIUzI1NiJ9.eyJpZCI6InRlc3QifQ.sig';
const TO  = '919000017899';
$envBefore = getenv('AISENSY_API_KEY');
putenv('AISENSY_API_KEY=' . JWT);
setKeep('aisensy_key_from_admin', null);
setKeep('aisensy_campaigns', null);
setKeep('aisensy_mode', 'fallback');
setKeep('wa_policy', 'meta_first');
setKeep('aisensy_scope', 'all');
setKeep('wa_saver_all_on', '0', 'bool');

$calls = [];
$reply = ['http' => 200, 'raw' => '', 'json' => ['success' => 'true', 'submitted_message_id' => 'ais-123'], 'curl' => ''];
AiSensyAPI::$httpHook = static function (string $m, string $u, string $k, ?array $b) use (&$calls, &$reply): array {
    $calls[] = ['m' => $m, 'u' => $u, 'k' => $k, 'b' => $b];
    return $reply;
};

check('C1 a JWT key is a campaign key; default map shg_ticket_image -> shg_ticket',
    AiSensyAPI::campaignKey() && AiSensyAPI::campaignFor('shg_ticket_image') === 'shg_ticket' && AiSensyAPI::campaignFor('shg_departure_reminder') === '');

$r = AiSensyAPI::sendMessage(TO, 'shg_ticket_image', ['Ram', 'Surat', 'Nepalgunj', '03 Dec 2026', 'A3', 'SHG-1'], 'https://www.shreehariglobal.in/t/x.png', false, 'ticket');
$c = $calls[0] ?? null;
check('C2 ticket goes to the Campaign API, no API-password header, campaign name + 6 params + image',
    $r['success'] === true && $r['message_id'] === 'ais-123' && $c !== null && $c['u'] === AiSensyAPI::CAMPAIGN_URL && $c['k'] === ''
    && ($c['b']['apiKey'] ?? '') === JWT && ($c['b']['campaignName'] ?? '') === 'shg_ticket' && ($c['b']['destination'] ?? '') === TO
    && count($c['b']['templateParams'] ?? []) === 6 && ($c['b']['userName'] ?? '') === 'Ram'
    && ($c['b']['media']['url'] ?? '') === 'https://www.shreehariglobal.in/t/x.png', json_encode([$r, $c]));

$calls = [];
$r = AiSensyAPI::sendMessage(TO, 'shg_departure_reminder', ['Ram', 'x'], null, false, 'ticket_note');
check('C3 a template with no API campaign is not sent (no HTTP) and says why',
    $r['success'] === false && $calls === [] && str_contains($r['error'], 'no AiSensy API campaign'), json_encode($r));

setKeep('aisensy_campaigns', '{"shg_departure_reminder":"shg_reminder"}');
check('C4 setting aisensy_campaigns adds a campaign, the default stays',
    AiSensyAPI::campaignFor('shg_departure_reminder') === 'shg_reminder' && AiSensyAPI::campaignFor('shg_ticket_image') === 'shg_ticket');
setKeep('aisensy_campaigns', null);

$calls = [];
$reply = ['http' => 400, 'raw' => '', 'json' => ['name' => 'ERR400', 'errorMessage' => 'Campaign not live'], 'curl' => ''];
$r = AiSensyAPI::sendMessage(TO, 'shg_ticket_image', ['Ram', 'a', 'b', 'c', 'd', 'e'], null, false, 'ticket');
check('C5 a 4xx is final (one try) and AiSensy\'s message is kept', $r['success'] === false && count($calls) === 1 && $r['error'] === 'Campaign not live', json_encode($r));

$reply = ['http' => 400, 'raw' => '', 'json' => ['name' => 'ERR400', 'errorMessage' => 'Invalid Number'], 'curl' => ''];
$calls = [];
$pi = AiSensyAPI::projectInfo();
check('C6 probe: "Invalid Number" for 000 = key accepted (200), and it only ever asks for number 000',
    $pi['http'] === 200 && ($calls[0]['b']['destination'] ?? '') === '000', json_encode([$pi, $calls]));
$reply = ['http' => 401, 'raw' => '', 'json' => ['name' => '_PlatformError', 'message' => 'Unauthorized'], 'curl' => ''];
check('C7 probe: a bad campaign key stays 401', AiSensyAPI::projectInfo()['http'] === 401);
$reply = ['http' => 400, 'raw' => '', 'json' => ['name' => 'ERR400', 'errorMessage' => 'Invalid Number'], 'curl' => ''];
check('C8 AiSensyAuto::probe sees the campaign key as active', AiSensyAuto::probe()['active'] === true);
check('C9 AiSensyAuto ticket templates = the ones with an API campaign', AiSensyAuto::ticketTemplates() === ['shg_ticket_image'], json_encode(AiSensyAuto::ticketTemplates()));

putenv('AISENSY_API_KEY=abc123projectpassword');
$calls = [];
$reply = ['http' => 200, 'raw' => '', 'json' => ['messages' => [['id' => 'wamid.X']]], 'curl' => ''];
$r = AiSensyAPI::sendMessage(TO, 'shg_ticket_image', ['Ram', 'a', 'b', 'c', 'd', 'e'], null, false, 'ticket');
check('C10 a Project API password still uses the project endpoint with its header',
    $r['success'] === true && str_starts_with($calls[0]['u'] ?? '', AiSensyAPI::API_BASE) && ($calls[0]['k'] ?? '') === 'abc123projectpassword', json_encode($calls));

// put everything back
AiSensyAPI::$httpHook = null;
$envBefore === false ? putenv('AISENSY_API_KEY') : putenv('AISENSY_API_KEY=' . $envBefore);
foreach ($keep as $k => $row) {
    if ($row === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
    else { Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]); }
}
Settings::flush();
try { Database::run('DELETE FROM msg_ledger WHERE to_number IN (:a, :b)', ['a' => TO, 'b' => '+' . TO]); } catch (Throwable $e) {}
try { Database::run('DELETE FROM message_logs WHERE to_number IN (:a, :b)', ['a' => TO, 'b' => '+' . TO]); } catch (Throwable $e) {}

echo "\n  $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
