<?php
/**
 * =====================================================================
 *  tests/aisensy-auto-test.php - 29 Nov 2026 (owner: "sab automatic")
 *
 *  AiSensyAuto::tick(): the AiSensy plan switches both ways on by itself
 *  and back off when it stops; a hand-made choice is never touched.
 *  No network: AiSensyAuto::$probeHook answers for AiSensy. Every setting
 *  row it touches is put back; its audit / bell rows are removed.
 *    php -c .claude/php-dev.ini tests/aisensy-auto-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/waroute.php';
require_once INCLUDE_PATH . '/aisensyauto.php';
require_once ROOT_PATH . '/whatsapp/aisensy.php';

$PASS = 0; $FAIL = 0;
function check(string $label, bool $ok, string $why = ''): void
{
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $label\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $label" . ($why !== '' ? ' — ' . $why : '') . "\n"; }
}

$keys = ['wa_policy', 'aisensy_mode', 'wa_auto_cheapest_on', 'aisensy_auto_on', AiSensyAuto::STATE_KEY];
$orig = [];
foreach ($keys as $k) { $orig[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
$startAud  = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM audit_logs', [], 0);
$startNote = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM notifications', [], 0);
$active = false;
AiSensyAuto::$probeHook = static function () use (&$active): array {
    return $active ? ['http' => 200, 'response' => ['name' => 'S Hari', 'status' => 'ACTIVE']]
                   : ['http' => 400, 'response' => ['name' => 'ERR400', 'message' => 'No active plan on the assistant!']];
};
$reset = static function (string $policy, string $mode): void {
    Settings::set('wa_policy', $policy, 'string', 'whatsapp');
    Settings::set('aisensy_mode', $mode, 'string', 'whatsapp');
    Settings::set('wa_auto_cheapest_on', '0', 'bool', 'whatsapp');
    Settings::set('aisensy_auto_on', '1', 'bool', 'whatsapp');
    Settings::set(AiSensyAuto::STATE_KEY, '', 'string', 'whatsapp');
    Settings::flush();
};

echo "\n=== AiSensy switches itself on / off ===\n\n";
try {
    $reset('meta_only', 'off');
    $r = AiSensyAuto::tick(true);
    check('plan not active: nothing changes', $r['changed'] === '' && !$r['active'] && WaRoute::policy() === 'meta_only', json_encode($r));
    check('  the reason is kept', str_contains(AiSensyAuto::state()['why'], 'No active plan'));

    $active = true;
    AiSensyAuto::$templatesHook = static fn(): array => [['name' => 'shg_ticket_image', 'status' => 'APPROVED'], ['name' => 'shg_ticket_confirmed', 'status' => 'PENDING']];
    $r = AiSensyAuto::tick(true);
    Settings::flush();
    check('  approved ticket templates noted (only the APPROVED one)', AiSensyAuto::state()['tpl'] === ['shg_ticket_image'], json_encode(AiSensyAuto::state()['tpl']));
    check('  the bell names the ready template', Database::exists("SELECT 1 FROM notifications WHERE id > :s AND body LIKE '%shg_ticket_image%'", ['s' => $startNote]));
    check('plan becomes active: both ways open', $r['changed'] === 'on' && WaRoute::policy() === 'meta_first'
        && AiSensyAPI::mode() === 'fallback' && Settings::getBool('wa_auto_cheapest_on', false), json_encode($r));
    check('  audited', Database::exists("SELECT 1 FROM audit_logs WHERE id > :s AND action = 'aisensy.auto_on'", ['s' => $startAud]));
    check('  one office bell', Database::exists("SELECT 1 FROM notifications WHERE id > :s AND link = '/admin/wa-manager.php'", ['s' => $startNote]));
    check('  state says the system opened it', AiSensyAuto::state()['by_auto'] && AiSensyAuto::state()['active']);

    $r = AiSensyAuto::tick();
    check('a second run within 30 min does not ask AiSensy again', $r['why'] === 'checked recently');

    $active = false;
    $r = AiSensyAuto::tick(true);
    Settings::flush();
    check('plan stops: back to Meta only', $r['changed'] === 'off' && WaRoute::policy() === 'meta_only' && AiSensyAPI::mode() === 'off', json_encode($r));
    check('  audited', Database::exists("SELECT 1 FROM audit_logs WHERE id > :s AND action = 'aisensy.auto_off'", ['s' => $startAud]));

    /* opened by the system, then changed by hand: the hand change wins */
    $active = true;
    AiSensyAuto::tick(true);
    Settings::set('aisensy_mode', 'always', 'string', 'whatsapp');
    Settings::flush();
    $active = false;
    $r = AiSensyAuto::tick(true);
    Settings::flush();
    check('opened by the system, then changed by hand: left alone when it stops', $r['changed'] === '' && AiSensyAPI::mode() === 'always', json_encode($r));

    /* the office chose by hand */
    $reset('meta_first', 'always');
    $active = true;
    $r = AiSensyAuto::tick(true);
    Settings::flush();
    check('hand-set switches: active is noted, nothing changed', $r['changed'] === 'manual' && AiSensyAPI::mode() === 'always', json_encode($r));
    $active = false;
    $r = AiSensyAuto::tick(true);
    Settings::flush();
    check('  and when it stops, the hand choice stays', $r['changed'] === '' && WaRoute::policy() === 'meta_first' && AiSensyAPI::mode() === 'always', json_encode($r));

    $reset('meta_only', 'off');
    Settings::set('aisensy_auto_on', '0', 'bool', 'whatsapp');
    Settings::flush();
    $active = true;
    $r = AiSensyAuto::tick(true);
    Settings::flush();
    check('aisensy_auto_on = 0: never touches anything', $r['changed'] === '' && WaRoute::policy() === 'meta_only', json_encode($r));
} catch (Throwable $e) {
    check('test ran without an exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    AiSensyAuto::$probeHook = null;
    AiSensyAuto::$templatesHook = null;
    foreach ($orig as $k => $row) {
        if ($row === null) {
            Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        } else {
            Database::run('UPDATE settings SET svalue = :v, stype = :t WHERE skey = :k', ['v' => $row['svalue'], 't' => $row['stype'], 'k' => $k]);
        }
    }
    Settings::flush();
    Database::run("DELETE FROM audit_logs WHERE id > :s AND action IN ('aisensy.auto_on', 'aisensy.auto_off')", ['s' => $startAud]);
    Database::run("DELETE FROM notifications WHERE id > :s AND link = '/admin/wa-manager.php'", ['s' => $startNote]);
}
echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
