<?php
/**
 * =====================================================================
 *  av1-send-kill-test.php — the staging / test send kill switch
 *  (SHG_SEND_DISABLED, 3 Dec 2026).
 *
 *  Two processes:
 *    parent  the constant is ABSENT (live): every guard says "no", and the
 *            HTTP layer of each sender is still reached exactly as before -
 *            proved through the senders' own test hooks (AiSensyAPI::$httpHook,
 *            WaSend::$http, WaAuthOtp::$graphHook) and, for Notify (no hook),
 *            by checking the guard is the first statement of every HTTP sender.
 *    child   the same file with --child: define('SHG_SEND_DISABLED', true)
 *            BEFORE bootstrap. Every sender returns without any HTTP call (the
 *            hooks count 0) and a 'skipped' row / SKIP log line says why.
 *
 *  Nothing leaves this machine: the hooks catch any call that would. Local
 *  shari_test only; every row made here (number 919812300099) is deleted.
 *
 *     php -c .claude/php-dev.ini -d extension=php_sodium.dll tests/av1-send-kill-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$IS_CHILD = in_array('--child', $argv ?? [], true);
if ($IS_CHILD) {
    define('SHG_SEND_DISABLED', true);     // before bootstrap, as config.php would on staging
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/notify.php';
require_once INCLUDE_PATH . '/wasend.php';
require_once INCLUDE_PATH . '/waauthotp.php';
require_once ROOT_PATH . '/whatsapp/aisensy.php';
if (stripos((string) DB_NAME, 'test') === false || APP_ENV === 'production') {   // it flips sms_enabled for a moment: never on a real database
    echo "  refusing to run: DB_NAME must contain 'test' and APP_ENV must not be production
";
    exit(1);
}

set_exception_handler(static function (Throwable $e): void {
    echo "\n  UNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n\nFAILED: 1 (uncaught)\n";
    exit(1);
});
ob_start();
register_shutdown_function(static function (): void { while (ob_get_level() > 0) { ob_end_flush(); } });

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 160) : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 400) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }
/** Call a private static method. */
function priv(string $class, string $method, array $args = []): mixed {
    return (new ReflectionMethod($class, $method))->invokeArgs(null, $args);
}
/** The first body lines of a method (signature line .. +3), for "the guard is the first statement". */
function headOf(string $class, string $method): string {
    $m = new ReflectionMethod($class, $method);
    $lines = file((string) $m->getFileName());
    return implode('', array_slice($lines ?: [], $m->getStartLine() - 1, 4));
}

const NUM_LOCAL = '9812300099';
const NUM = '919812300099';
const WHY = 'SHG_SEND_DISABLED';

$cleanup = static function (): void {
    foreach (['message_logs', 'msg_ledger', 'wa_outbox'] as $t) {
        try {
            Database::run("DELETE FROM `$t` WHERE to_number IN (:a, :b)", ['a' => NUM, 'b' => NUM_LOCAL]);
        } catch (Throwable $e) {
            // table not on this database - nothing to clean
        }
    }
};

/* Every hook counts: a hit while the switch is ON is a call that would have left the machine. */
$HITS = ['aisensy' => 0, 'wasend' => 0, 'authotp' => 0];
AiSensyAPI::$httpHook = static function (string $method, string $url, string $key, ?array $body) use (&$HITS): array {
    $HITS['aisensy']++;
    return ['http' => 200, 'raw' => '{"id":"ais-hook"}', 'json' => ['id' => 'ais-hook'], 'curl' => ''];
};
WaSend::$creds = ['token' => 'FAKE-TOKEN-NEVER-PRINTED', 'phone_id' => '100000000000001', 'base' => 'https://graph.example.test/v25.0'];
WaSend::$http = static function (string $url, array $body) use (&$HITS): array {
    $HITS['wasend']++;
    return ['http' => 200, 'body' => (string) json_encode(['messages' => [['id' => 'wamid.AV1HOOK']]])];
};
WaAuthOtp::$graphHook = static function (string $method, string $path, ?array $body) use (&$HITS): array {
    $HITS['authotp']++;
    return ['http' => 200, 'json' => ['messages' => [['id' => 'wamid.AUTHHOOK']]]];
};

$CLASSES = ['Notify', 'WaSend', 'WaAuthOtp', 'AiSensyAPI'];

if (!$IS_CHILD) {
    /* ================================================================
     *  PARENT - constant absent: today's behaviour
     * ================================================================ */
    $cleanup();
    section('switch absent (live)');
    check('SHG_SEND_DISABLED is not defined in this process', !defined('SHG_SEND_DISABLED'));
    foreach ($CLASSES as $c) {
        check("$c::sendKilled() is false", priv($c, 'sendKilled') === false);
    }

    section('the HTTP layer is still reached (test hooks, no network)');
    $r = priv('AiSensyAPI', 'request', ['POST', 'https://apis.aisensy.com/x', 'k', ['a' => 1]]);
    check('AiSensyAPI::request() reaches its HTTP hook', $HITS['aisensy'] === 1 && ($r['json']['id'] ?? '') === 'ais-hook');
    $r = priv('WaSend', 'graph', [NUM, ['type' => 'text', 'text' => ['body' => 'x']]]);
    check('WaSend::graph() reaches its HTTP hook', $HITS['wasend'] === 1 && $r['success'] === true && $r['message_id'] === 'wamid.AV1HOOK');
    check('WaSend::typing() reaches its HTTP hook', WaSend::typing('wamid.AV1') === true && $HITS['wasend'] === 2);
    $r = priv('WaAuthOtp', 'graph', ['POST', '/1/messages', ['x' => 1]]);
    check('WaAuthOtp::graph() reaches its HTTP hook', $HITS['authotp'] === 1 && $r['http'] === 200);

    section('the guard is the first statement of every HTTP sender');
    $guarded = [
        ['Notify', 'whatsappTwilio'], ['Notify', 'whatsappCloudApi'], ['Notify', 'whatsappGupshup'],
        ['Notify', 'smsSend'], ['Notify', 'brevoSms'],
        ['WaSend', 'graph'], ['WaAuthOtp', 'graph'], ['AiSensyAPI', 'request'], ['AiSensyAPI', 'postNow'],
        ['Notify', 'payCtaSend'],
    ];
    foreach ($guarded as [$c, $m]) {
        $head = headOf($c, $m);
        check("$c::$m() starts with the sendKilled() guard", str_contains($head, 'self::sendKilled()'));
    }
    // the guard sits before any curl_init in each sender's body
    foreach ([['Notify', 'whatsappTwilio'], ['Notify', 'smsSend'], ['Notify', 'brevoSms'], ['WaSend', 'graph'], ['WaAuthOtp', 'graph'], ['AiSensyAPI', 'request']] as [$c, $m]) {
        $rm = new ReflectionMethod($c, $m);
        $src = implode('', array_slice(file((string) $rm->getFileName()) ?: [], $rm->getStartLine() - 1, $rm->getEndLine() - $rm->getStartLine() + 1));
        $g = strpos($src, 'sendKilled()');
        $h = strpos($src, 'curl_init(');
        check("$c::$m(): guard before curl_init", $g !== false && $h !== false && $g < $h);
    }

    section('child process with SHG_SEND_DISABLED = true');
    if ($FAIL > 0) {   // a missing guard would let the child reach a provider: run it only when every static check passed
        echo "  child skipped: a static guard check failed above
";
        throw new RuntimeException('static guard check failed - child not run');
    }
    $cmd = [PHP_BINARY];
    $ini = php_ini_loaded_file();
    if (is_string($ini) && $ini !== '') {
        $cmd[] = '-c';
        $cmd[] = $ini;
        if (extension_loaded('sodium') && stripos((string) @file_get_contents($ini), 'sodium') === false) {
            $cmd[] = '-d';
            $cmd[] = 'extension=php_sodium.dll';
        }
    }
    $cmd[] = __FILE__;
    $cmd[] = '--child';
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ROOT_PATH);
    $out = ''; $err = ''; $code = -1;
    if (is_resource($proc)) {
        $out  = (string) stream_get_contents($pipes[1]);
        $err  = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $code = proc_close($proc);
    }
    echo preg_replace('/^/m', '   ', rtrim($out)) . "\n";
    if (trim($err) !== '') {
        echo "   (child stderr) " . mb_substr(trim($err), 0, 600) . "\n";
    }
    $cp = 0; $cf = 0;
    if (preg_match('/CHILD-RESULT pass=(\d+) fail=(\d+)/', $out, $mm) === 1) {
        $cp = (int) $mm[1]; $cf = (int) $mm[2];
    }
    check('child ran and exited 0', $code === 0, 'exit ' . $code);
    check('child checks all passed', $cp > 0 && $cf === 0, "child pass=$cp fail=$cf");
    $PASS += $cp; $FAIL += $cf;

    $cleanup();
    echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed, $FAIL failed)\n";
    exit($FAIL === 0 ? 0 : 1);
}

/* ====================================================================
 *  CHILD - constant defined true: nothing is called, a 'skipped' row says why
 * ==================================================================== */
$cleanup();
$logRow = static function (string $channel): ?array {
    return Database::fetch(
        "SELECT status, provider, error FROM message_logs WHERE channel = :c AND to_number = :n ORDER BY id DESC LIMIT 1",
        ['c' => $channel, 'n' => NUM]
    );
};
try {
    section('switch on');
    check('SHG_SEND_DISABLED is defined true', defined('SHG_SEND_DISABLED') && SHG_SEND_DISABLED === true);
    foreach ($CLASSES as $c) {
        check("$c::sendKilled() is true", priv($c, 'sendKilled') === true);
    }

    section('AiSensy');
    $r = priv('AiSensyAPI', 'request', ['POST', 'https://apis.aisensy.com/x', 'k', ['a' => 1]]);
    check('request(): no HTTP, says why', $r['http'] === 0 && str_contains((string) $r['curl'], WHY));
    $out = ['success' => false, 'message_id' => '', 'http' => 0, 'error' => '', 'response' => null];
    $r = priv('AiSensyAPI', 'postNow', [NUM, 'text', 'test-key', ['to' => NUM, 'type' => 'text', 'text' => ['body' => 'av1 kill test']], $out]);
    check('postNow(): the usual result shape, not sent, says why',
        array_keys($r) === array_keys($out) && $r['success'] === false && str_contains((string) $r['error'], WHY));
    $logFile = (defined('LOG_PATH') ? LOG_PATH : ROOT_PATH . '/logs') . '/aisensy.log';
    $tail = is_file($logFile) ? (string) @file_get_contents($logFile, false, null, max(0, (int) filesize($logFile) - 4000)) : '';
    check('logs/aisensy.log has a SKIP line for it', preg_match('/SKIP \| ' . NUM . ' \| text \|[^\n]*' . WHY . '/', $tail) === 1);
    require_once INCLUDE_PATH . '/msgledger.php';
    if (class_exists('MsgLedger') && MsgLedger::ready()) {
        $led = Database::fetch("SELECT status, error FROM msg_ledger WHERE to_number = :n AND provider = 'aisensy' ORDER BY id DESC LIMIT 1", ['n' => NUM]);
        check("msg_ledger row is 'skipped'", $led !== null && $led['status'] === 'skipped' && str_contains((string) $led['error'], WHY), json_encode($led) ?: '');
    } else {
        check('msg_ledger not installed here - SKIP line is the record', true);
    }

    section('WaSend (Meta Cloud API outbox)');
    $r = priv('WaSend', 'graph', [NUM, ['type' => 'text', 'text' => ['body' => 'x']]]);
    check('graph(): the usual result shape, not sent, says why',
        array_keys($r) === ['success', 'message_id', 'error', 'http', 'code'] && $r['success'] === false && str_contains($r['error'], WHY));
    check('typing(): false', WaSend::typing('wamid.AV1') === false);
    $q = WaSend::queue(['to' => NUM, 'body' => 'av1 kill test outbox', 'purpose' => 'av1_test', 'source' => 'test', 'dedupe' => '']);
    check('a message is queued in the outbox', $q['id'] > 0 && $q['state'] === 'queued', json_encode($q) ?: '');
    if ($q['id'] > 0) {
        $p = WaSend::process($q['id']);
        check('process(): cancelled, says why', $p['state'] === 'cancelled' && str_contains($p['error'], WHY) && array_keys($p) === ['state', 'wamid', 'error', 'how']);
        $st = (string) Database::scalar('SELECT state FROM wa_outbox WHERE id = :i', ['i' => $q['id']], '');
        check('the outbox row is closed (cancelled)', $st === 'cancelled', $st);
        $lr = $logRow('whatsapp');
        check("message_logs row 'skipped' (cloud_api) with the reason", $lr !== null && $lr['status'] === 'skipped' && $lr['provider'] === 'cloud_api' && str_contains((string) $lr['error'], WHY), json_encode($lr) ?: '');
    }

    section('WaAuthOtp (login code template)');
    $r = WaAuthOtp::send(NUM, '123456');
    check('send(): not sent, says why', $r['success'] === false && str_contains($r['error'], WHY) && array_keys($r) === ['success', 'message_id', 'error']);
    $r = priv('WaAuthOtp', 'graph', ['GET', '/1/message_templates']);
    check('graph(): http 0, says why', $r['http'] === 0 && str_contains((string) ($r['json']['error']['message'] ?? ''), WHY));

    section('Notify (WhatsApp + SMS)');
    /* click_to_chat sends nothing by design (it only builds a wa.me link) and is exempt from the kill
       switch, so on a copy whose whatsapp_driver is click_to_chat this section would test nothing.
       Pretend a sending driver IN MEMORY only (no settings row is written): the switch must hold it. */
    if (Settings::getString('whatsapp_driver', 'click_to_chat') === 'click_to_chat') {
        $sc = new ReflectionProperty('Settings', 'cache');
        $all = (array) $sc->getValue();
        $all['whatsapp_driver'] = ['value' => 'cloud_api', 'type' => 'string', 'public' => false];
        $sc->setValue(null, $all);
        check('whatsapp_driver seen as cloud_api in this process only', Settings::getString('whatsapp_driver', '') === 'cloud_api');
    }
    Database::run('DELETE FROM message_logs WHERE to_number = :n', ['n' => NUM]);
    $r = Notify::whatsapp(NUM_LOCAL, 'av1 kill test', null, 'IN', [], null, ['purpose' => 'av1_test']);
    $j = Notify::whatsappJournal();
    $last = $j !== [] ? $j[count($j) - 1] : [];
    check('whatsapp(): false (held), journal says send_disabled', $r === false && ($last['reason'] ?? '') === 'send_disabled');
    $lr = $logRow('whatsapp');
    check("whatsapp(): one 'skipped' message_logs row with the reason", $lr !== null && $lr['status'] === 'skipped' && str_contains((string) $lr['error'], WHY), json_encode($lr) ?: '');
    $t = Notify::whatsappTest(NUM_LOCAL, 'IN');
    check('whatsappTest(): not ok, says why', $t['ok'] === false && str_contains($t['detail'], WHY) && array_keys($t) === ['ok', 'stage', 'detail']);
    check('whatsappTwilio(): false', priv('Notify', 'whatsappTwilio', [NUM, 'x', null, 'ACxx', 'tok', '+10000000000']) === false);
    check('whatsappCloudApi(): false', priv('Notify', 'whatsappCloudApi', [NUM, 'x', 'tok', '1']) === false);
    check('whatsappGupshup(): false', priv('Notify', 'whatsappGupshup', [NUM, 'x']) === false);
    $lpe = (new ReflectionProperty('Notify', 'lastProviderError'))->getValue();
    check('the provider error names the switch', str_contains((string) $lpe, WHY));
    $s = priv('Notify', 'smsSend', [NUM, 'x']);
    check('smsSend(): not ok, says why', $s['ok'] === false && str_contains($s['error'], WHY));
    $s = priv('Notify', 'brevoSms', ['k', NUM, 'x']);
    check('brevoSms(): not ok, says why', $s['ok'] === false && str_contains($s['error'], WHY));

    // sms() / smsTest() only act while sms_enabled is on - switched on for these two checks, then put back.
    $was = Database::fetch("SELECT svalue, stype, sgroup FROM settings WHERE skey = 'sms_enabled'");
    try {
        Settings::set('sms_enabled', true, 'bool', 'sms', false);
        Settings::flush();
        check('sms(): false (held)', Notify::sms(NUM_LOCAL, 'av1 kill test sms', 'IN') === false);
        $lr = $logRow('sms');
        check("sms(): one 'skipped' message_logs row with the reason", $lr !== null && $lr['status'] === 'skipped' && str_contains((string) $lr['error'], WHY), json_encode($lr) ?: '');
        $t = Notify::smsTest(NUM_LOCAL, 'IN');
        check('smsTest(): not ok, says why', $t['ok'] === false && str_contains($t['detail'], WHY));
    } finally {
        if ($was === null) {
            Database::run("DELETE FROM settings WHERE skey = 'sms_enabled'");
        } else {
            Database::run("UPDATE settings SET svalue = :v WHERE skey = 'sms_enabled'", ['v' => $was['svalue']]);
        }
        Settings::flush();
    }

    section('nothing left the machine');
    check('no sender reached its HTTP hook', array_sum($HITS) === 0, json_encode($HITS) ?: '');
} finally {
    $cleanup();
}
echo "CHILD-RESULT pass=$PASS fail=$FAIL\n";
exit($FAIL === 0 ? 0 : 1);
