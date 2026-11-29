<?php
/**
 * =====================================================================
 *  tests/wa-two-ways-test.php - 29 Nov 2026 (owner: "2 tai option ma rakhdine")
 *
 *  admin/wa-manager.php keeps BOTH senders: the Meta number (wa_policy) and
 *  the AiSensy ticket backup (aisensy_mode off | fallback | always) on the
 *  same Switches form. Checks: the select shows the stored mode, a save
 *  writes + audits it, a bad value is refused, an old form without the
 *  field keeps the stored mode.
 *
 *    php -c .claude/php-dev.ini tests/wa-two-ways-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- child mode: admin/wa-manager.php in its own PHP process ---------- */
if (($argv[1] ?? '') === '--child') {
    $cfg = json_decode((string) base64_decode((string) ($argv[2] ?? '')), true) ?: [];
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_SERVER['REMOTE_ADDR']    = '203.0.113.71';
    $_SERVER['SCRIPT_NAME']    = '/admin/wa-manager.php';
    $_SERVER['REQUEST_URI']    = '/admin/wa-manager.php';
    $post = (array) ($cfg['post'] ?? []);
    $_SERVER['REQUEST_METHOD'] = $post === [] ? 'GET' : 'POST';
    $_GET = [];
    define('SHG_APP', true);
    require_once dirname(__DIR__) . '/includes/bootstrap.php';
    $a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => (int) ($cfg['admin'] ?? 0)]);
    if ($a === null) { fwrite(STDERR, "no admin\n"); exit(2); }
    $_SESSION[ADMIN_SESSION_KEY] = [
        'id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) ($a['full_name'] ?? ''),
        'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time(),
    ];
    if ($post !== []) {
        $_POST = $post;
        $_POST[CSRF_TOKEN_NAME]  = ($cfg['csrf'] ?? 'valid') === 'valid' ? Security::csrfToken() : 'not-the-token';
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
    }
    require dirname(__DIR__) . '/admin/wa-manager.php';
    exit(0);
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/notify.php';
require_once INCLUDE_PATH . '/waroute.php';

$PASS = 0; $FAIL = 0;
function check(string $label, bool $ok, string $why = ''): void
{
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $label\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $label" . ($why !== '' ? ' — ' . $why : '') . "\n"; }
}
function child(array $cfg): string
{
    $ini = php_ini_loaded_file();
    $cmd = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__)
         . ' --child ' . escapeshellarg(base64_encode((string) json_encode($cfg)));
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) { return ''; }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    return $out . $err;
}

echo "\n=== WhatsApp two ways: Meta + AiSensy backup ===\n\n";
require_once ROOT_PATH . '/whatsapp/aisensy.php';
$origMode = Database::fetch("SELECT * FROM settings WHERE skey = 'aisensy_mode'");
$startAud = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM audit_logs', [], 0);
try {
    $super = (int) Database::scalar("SELECT id FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1", [], 0);
    if ($super <= 0) { throw new RuntimeException('no superadmin to open the page'); }
    Settings::set('aisensy_mode', 'off', 'string', 'whatsapp');
    Settings::flush();
    $page = child(['admin' => $super]);
    check('page has the AiSensy backup select', str_contains($page, 'name="aisensy_mode"'));
    check('  "off" is selected', (bool) preg_match('~<option value="off" selected~', $page));
    check('  the two-ways note is shown', str_contains($page, 'दुई बाटो'));
    check('  no PHP warning on the page', !preg_match('/(Warning|Fatal error|Notice):/', $page));

    $current = [];
    foreach (['wa_booking_on' => true, 'wa_book_combo_on' => true, 'wa_agent_on' => false, 'wa_route_on' => true, 'wa_inbound_replay_on' => true] as $k => $d) {
        if (Settings::getBool($k, $d)) { $current[$k] = '1'; }
    }
    $form = $current + ['action' => 'switches', 'wa_policy' => WaRoute::policy(), 'wa_paid_daily_limit' => Settings::getString('wa_paid_daily_limit', ''),
                        'wa_meta_free_allowance' => (string) Settings::getInt('wa_meta_free_allowance', 0), 'wa_global_daily_cap' => (string) WaRoute::globalCap()];
    child(['admin' => $super, 'post' => $form + ['aisensy_mode' => 'fallback'], 'csrf' => 'bad']);
    Settings::flush();
    check('bad CSRF: mode unchanged', AiSensyAPI::mode() === 'off');
    $o = child(['admin' => $super, 'post' => $form + ['aisensy_mode' => 'sometimes']]);
    Settings::flush();
    check('unknown value refused, mode unchanged', AiSensyAPI::mode() === 'off' && str_contains($o, 'AiSensy backup'));
    child(['admin' => $super, 'post' => $form + ['aisensy_mode' => 'fallback']]);
    Settings::flush();
    check('save "fallback" writes it', AiSensyAPI::mode() === 'fallback');
    $aud = Database::fetch("SELECT old_value, new_value FROM audit_logs WHERE id > :s AND action = 'wam.switches' ORDER BY id DESC LIMIT 1", ['s' => $startAud]);
    $old = json_decode((string) ($aud['old_value'] ?? ''), true) ?: [];
    $new = json_decode((string) ($aud['new_value'] ?? ''), true) ?: [];
    check('  audited off -> fallback', ($old['aisensy_mode'] ?? '') === 'off' && ($new['aisensy_mode'] ?? '') === 'fallback', json_encode($aud));
    check('  Meta policy kept', ($new['wa_policy'] ?? '') === $form['wa_policy']);
    child(['admin' => $super, 'post' => $form]);   // a form from before the field
    Settings::flush();
    check('old form without the field keeps "fallback"', AiSensyAPI::mode() === 'fallback');
    $page = child(['admin' => $super]);
    check('page now shows "fallback" selected', (bool) preg_match('~<option value="fallback" selected~', $page));
} catch (Throwable $e) {
    check('test ran without an exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($origMode === null) {
        Database::run("DELETE FROM settings WHERE skey = 'aisensy_mode'");
    } else {
        Settings::set('aisensy_mode', (string) $origMode['svalue'], 'string', 'whatsapp');
    }
    Settings::flush();
    Database::run("DELETE FROM audit_logs WHERE id > :s AND action = 'wam.switches'", ['s' => $startAud]);
}
echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
