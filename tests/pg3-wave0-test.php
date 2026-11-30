<?php
/**
 * =====================================================================
 *  pg3-wave0-test.php — pg3 Wave 0 (30 Nov 2026): measure first, change
 *  nothing a customer sees.
 *
 *   A  upiLink() with upi_link_bankqr_on OFF (or any template that does not
 *      fit) is byte for byte the link of before (a frozen copy of the old body)
 *   B  the bank-QR branch ON: the eazypay QR's merchant fields copied exactly,
 *      am / cu / tn ours; a signed QR / another VPA / no pa = the ordinary link;
 *      a repeated pa, an encoded (p%61) or upper-case pa name, a padded pa, a
 *      pa= hidden in a value = the ordinary link + a problem shown; ON with a
 *      text that is not the tested one (upi_bankqr_tested_sha) = the ordinary
 *      link; the parameter diff and the signed-QR detection
 *   C  admin/pay-linkcheck.php: renders for a super admin (today's link + QR,
 *      the diff, the signed warning, escaped output, 360 px rules), 403 for a
 *      manager; grid / decision / switch saves need CSRF, are audited, and the
 *      switch refuses ON without a usable QR + "switch" + the tested tick; a new
 *      text pasted while ON turns it OFF + resets "switch" (audit: old + new text)
 *   D  PayEvents + api/paybeacon.php: open / tap / back / close = 4 rows
 *      (is_bot 0, meta, no IP / UA), a wrong k / a server kind / pg2's pl_* /
 *      an unknown kind = nothing, meta keeps known words only (a one-word name or
 *      a split phone number is dropped), every kind pg2 writes is stored by log(),
 *      every PayEvents::log() kind in the code is accepted, the 31st funnel row
 *      of a booking dropped (server rows do not count), no 10-digit number in any
 *      stored row, ticketKey = Ticket::downloadToken, over HTTP (php -S) always 204
 *   E  smartbook_requests.fail_code: a forced validation error (phone_invalid)
 *      vs a forced database error (db / timeout) vs an Error (exception); the
 *      message -> code table; the client cause in 27-smartbook.js + the
 *      book_fail allow-list in api/events.php and 01-boot.js
 *   F  night cover: a proof waiting 9 min = quiet, 10+ min = ONE ring (one push,
 *      never repeated), again after 30 min, at most 3 a night, nothing after an
 *      approve / reject (an open ring is closed), switch off = quiet, quiet hours
 *      use none of the 3 (it rings when they end), the 30-min gap spans the noon
 *      line, and it never changes a booking or a payment
 *   G  payreasons, pay.css tokens (contrast 4.5:1 in light and dark), the
 *      icon sprite, the migration (idempotent, both columns)
 *
 *    php -c .claude/php-dev.ini -d extension=sodium tests/pg3-wave0-test.php
 *  Rows: admins "pg3w0t-*", PNRs SHG-PG3W-*, phones 70000009xx; every row and
 *  setting it touched is removed / restored at the end.
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);

/* ---------- child: ONE admin page request as ONE signed-in admin (bank2-merge-test pattern) ---------- */
if (($argv[1] ?? '') === '--hit') {
    $spec = json_decode((string) base64_decode((string) ($argv[2] ?? ''), true), true);
    if (!is_array($spec)) { fwrite(STDERR, "bad spec\n"); exit(2); }
    ob_start();
    require_once $ROOT . '/includes/bootstrap.php';
    if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { exit(0); }
    $page = (string) $spec['page'];
    if (preg_match('#^admin/[a-z0-9\-]+\.php$#', $page) !== 1 || !is_file($ROOT . '/' . $page)) { fwrite(STDERR, "bad page\n"); exit(2); }
    $a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => (int) $spec['as']]);
    if ($a === null) { fwrite(STDERR, "no such admin\n"); exit(2); }
    $_SESSION[ADMIN_SESSION_KEY] = [
        'id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) $a['full_name'],
        'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time(),
        'must_change_pw' => false, 'via_otp' => false,
    ];
    $_GET  = is_array($spec['get'] ?? null) ? $spec['get'] : [];
    $_POST = is_array($spec['post'] ?? null) ? $spec['post'] : [];
    $isPost = is_array($spec['post'] ?? null);
    if ($isPost && empty($spec['nocsrf'])) { $_POST[CSRF_TOKEN_NAME] = Security::csrfToken(); }
    $_REQUEST = $_GET + $_POST;
    $_SERVER['REQUEST_METHOD'] = $isPost ? 'POST' : 'GET';
    $_SERVER['CONTENT_TYPE']   = $isPost ? 'application/x-www-form-urlencoded' : '';
    $_SERVER['REQUEST_URI']    = '/' . $page . ($_GET !== [] ? '?' . http_build_query($_GET) : '');
    $_SERVER['SCRIPT_NAME']    = '/' . $page;
    $_SERVER['PHP_SELF']       = '/' . $page;
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_SERVER['SERVER_NAME']    = 'localhost';
    $_SERVER['REMOTE_ADDR']    = '127.0.0.1';
    $_SERVER['HTTP_USER_AGENT'] = 'pg3-wave0-test';
    register_shutdown_function(static function (): void {
        $body = '';
        while (ob_get_level() > 0) { $body = (string) ob_get_clean() . $body; }
        $code = http_response_code();
        echo '@@P3@@' . base64_encode((string) json_encode(['code' => $code === false ? 200 : (int) $code, 'body' => base64_encode($body)])) . '@@';
    });
    chdir($ROOT . '/' . dirname($page));
    require $ROOT . '/' . $page;
    exit(0);
}
/** @return array{code:int, body:string} */
function hit(int $asId, string $page, array $get = [], ?array $post = null, bool $noCsrf = false): array {
    global $ROOT;
    $ini  = $ROOT . DIRECTORY_SEPARATOR . '.claude' . DIRECTORY_SEPARATOR . 'php-dev.ini';
    if (!is_file($ini)) { $ini = (string) php_ini_loaded_file(); }
    $spec = base64_encode((string) json_encode(['as' => $asId, 'page' => $page, 'get' => $get, 'post' => $post, 'nocsrf' => $noCsrf]));
    $cmd  = escapeshellarg(PHP_BINARY) . (is_file($ini) ? ' -c ' . escapeshellarg($ini) : '') . ' -d extension=sodium ' . escapeshellarg(__FILE__) . ' --hit ' . $spec;
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ROOT);
    if (!is_resource($proc)) { return ['code' => 0, 'body' => '(no child)']; }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    proc_close($proc);
    if (preg_match('/@@P3@@([A-Za-z0-9+\/=]+)@@/', $out, $m) !== 1) {
        return ['code' => 0, 'body' => '(no result) ' . substr($out . ' ' . $err, 0, 600)];
    }
    $r = json_decode((string) base64_decode($m[1]), true) ?: [];
    return ['code' => (int) ($r['code'] ?? 0), 'body' => (string) base64_decode((string) ($r['body'] ?? ''))];
}
function noWarn(string $body): bool {
    return stripos($body, 'Warning:') === false && stripos($body, 'Fatal error') === false && stripos($body, 'Deprecated:') === false && stripos($body, 'Notice:') === false;
}

define('SHG_APP', true);
require_once $ROOT . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
foreach (['payevents', 'smartbook', 'alertbus', 'adminalerts', 'upilinkcheck', 'payreasons', 'ticket'] as $f) {
    require_once INCLUDE_PATH . '/' . $f . '.php';
}

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 500) : '') . "\n"; }
}

/** The body upiLink() had before pg3 (helpers.php, 30 Nov 2026, release-20261130-bank2) - frozen here. */
function pg3_old_upiLink(string $vpa, string $name, float $amount, string $note = ''): string
{
    $params = [
        'pa' => $vpa,
        'pn' => $name,
        'am' => number_format($amount, 2, '.', ''),
        'cu' => 'INR',
    ];

    if ($note !== '') {
        $params['tn'] = $note;
    }

    return 'upi://pay?' . http_build_query($params);
}

$tag   = strtoupper(bin2hex(random_bytes(3)));
$t0    = time();
$keep  = [];
function setKeep(string $k, mixed $v, string $t = 'string', string $g = 'payments'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
    Settings::set($k, $v, $t, $g, false);
    Settings::flush();
}
function dropSetting(string $k): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
    Database::delete('settings', 'skey = :k', ['k' => $k]);
    Settings::flush();
}
$admins = []; $bookings = []; $pids = []; $idems = []; $pnrs = [];
$mkAdmin = static function (string $role, string $name) use (&$admins, $tag): int {
    $id = (int) Database::insert('admins', ['username' => 'pg3w0t-' . $role . count($admins) . '-' . strtolower($tag),
        'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT), 'full_name' => $name,
        'role' => $role, 'is_active' => 1, 'must_change_pw' => 0]);
    $admins[] = $id;
    return $id;
};
$mkBooking = static function (string $suffix, array $extra = []) use (&$bookings, &$pnrs, $tag): array {
    $pnr = 'SHG-PG3W-' . $tag . '-' . $suffix;
    Database::run('DELETE FROM bookings WHERE pnr = :p', ['p' => $pnr]);
    $id = (int) Database::insert('bookings', $extra + ['pnr' => $pnr, 'contact_phone' => '7000000901', 'contact_country_code' => '91',
        'status' => 'pending', 'total_amount' => 3400, 'source' => 'web', 'expires_at' => null]);
    $bookings[] = $id;
    $pnrs[] = $pnr;
    return Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => $id]) ?? [];
};
$auditStart = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM audit_logs', [], 0);

function pg3_cleanup(): void {
    global $keep, $admins, $bookings, $pids, $idems, $pnrs, $auditStart;
    foreach ($pids as $pid) {
        try {
            $ids = array_map('intval', array_column(Database::fetchAll('SELECT id FROM alert_events WHERE src_key LIKE :k', ['k' => 'proofwait:' . $pid . ':%']), 'id'));
            if ($ids !== []) {
                Database::run('DELETE FROM alert_deliveries WHERE alert_id IN (' . implode(',', $ids) . ')');
                Database::run('DELETE FROM alert_events WHERE id IN (' . implode(',', $ids) . ')');
            }
        } catch (Throwable $e) {}
    }
    foreach ($bookings as $b) {
        foreach (['payment_events' => 'booking_id', 'payments' => 'booking_id'] as $t => $c) {
            try { Database::run("DELETE FROM $t WHERE $c = :b", ['b' => $b]); } catch (Throwable $e) {}
        }
        try { Database::delete('bookings', 'id = :i', ['i' => $b]); } catch (Throwable $e) {}
    }
    foreach ($pnrs as $p) {
        try { Database::run("DELETE FROM audit_logs WHERE entity_id = :p AND id > :m", ['p' => $p, 'm' => $auditStart]); } catch (Throwable $e) {}
        try { Database::run("DELETE FROM payment_events WHERE pnr = :p", ['p' => $p]); } catch (Throwable $e) {}
    }
    try { Database::run("DELETE FROM audit_logs WHERE id > :m AND action LIKE 'paylinkcheck.%'", ['m' => $auditStart]); } catch (Throwable $e) {}
    foreach ($idems as $k) { try { Database::delete('smartbook_requests', 'idem_key = :k', ['k' => $k]); } catch (Throwable $e) {} }
    foreach ($admins as $a) { try { Database::delete('admins', 'id = :i', ['i' => $a]); } catch (Throwable $e) {} }
    try { Database::run("DELETE FROM rate_limits WHERE bucket IN ('paybeacon', 'paylinkcheck', 'smartbook_book')"); } catch (Throwable $e) {}
    foreach ($keep as $k => $row) {
        try {
            Database::delete('settings', 'skey = :k', ['k' => $k]);
            if (is_array($row)) { Database::insert('settings', $row); }
        } catch (Throwable $e) {}
    }
    Settings::flush();
    SmartBook::$testFault = null;
    AlertBus::$pusher = null;
    AlertBus::$recipients = null;
}

$server = null;
try {
    $VPA  = '9104801507.eazypay@icici';
    $NAME = 'S HARI GLOBAL PRIVATE LIMITED';
    $TPL  = 'upi://pay?pa=9104801507.eazypay@icici&pn=S%20HARI%20GLOBAL%20PRIVATE%20LIMITED&mc=4131&tr=EZV2026TEST01&mode=01&am=1.00&cu=INR&qrMedium=04';
    $SIGNED = $TPL . '&sign=MEUCIQDtestsignatureAbc123';

    /* ================= A  byte-identical while off ================= */
    echo "-- A upiLink off = the old link --\n";
    $cases = [];
    foreach ([$VPA, 'someone.else@okaxis', ''] as $v) {
        foreach ([$NAME, 'S Hari Global', 'नाम & = + ? #', ''] as $n) {
            foreach ([0.0, 1.0, 1800.0, 3400.0, 1234.567, 99999.995] as $amt) {
                foreach (['', 'SHG-2026-00001', 'Bus SHG-X share 2', 'a&b=c d+e/é'] as $note) {
                    $cases[] = [$v, $n, $amt, $note];
                }
            }
        }
    }
    $same = static function () use ($cases): array {
        $bad = [];
        foreach ($cases as [$v, $n, $amt, $note]) {
            if (upiLink($v, $n, $amt, $note) !== pg3_old_upiLink($v, $n, $amt, $note) || upiLinkPlain($v, $n, $amt, $note) !== pg3_old_upiLink($v, $n, $amt, $note)) {
                $bad[] = $v . '|' . $n . '|' . $amt . '|' . $note;
            }
        }
        return $bad;
    };
    dropSetting('upi_link_bankqr_on');
    dropSetting('upi_bankqr_tested_sha');
    setKeep('upi_bankqr_template', $TPL);
    $b1 = $same();
    check('A no switch row (code default OFF): ' . count($cases) . ' links byte-identical to the frozen old body', $b1 === [], implode(' ; ', array_slice($b1, 0, 3)));
    setKeep('upi_link_bankqr_on', '0', 'bool');
    setKeep('upi_bankqr_tested_sha', hash('sha256', $TPL));
    $b2 = $same();
    check('A upi_link_bankqr_on = 0 with a usable, tested template saved: still byte-identical', $b2 === [], implode(' ; ', array_slice($b2, 0, 3)));
    dropSetting('upi_bankqr_tested_sha');
    setKeep('upi_link_bankqr_on', '1', 'bool');
    setKeep('upi_bankqr_template', '');
    $b3 = $same();
    check('A switch ON but no template: byte-identical (falls back)', $b3 === [], implode(' ; ', array_slice($b3, 0, 3)));
    setKeep('upi_bankqr_template', $SIGNED);
    $b4 = $same();
    check('A switch ON with a SIGNED template: byte-identical (a signed QR is never rewritten)', $b4 === [], implode(' ; ', array_slice($b4, 0, 3)));
    setKeep('upi_bankqr_template', 'not a upi link');
    check('A switch ON with garbage: byte-identical', $same() === []);
    setKeep('upi_link_bankqr_on', '0', 'bool');
    setKeep('upi_bankqr_template', '');

    /* ================= B  the bank-QR branch ================= */
    echo "-- B bank-QR branch --\n";
    setKeep('upi_bankqr_template', $TPL);
    setKeep('upi_link_bankqr_on', '1', 'bool');
    check('B ON but the text was never tested (switched on by a plain Settings save, no upi_bankqr_tested_sha): the ordinary link',
        upiLink($VPA, $NAME, 1800, 'SHG-2026-00001') === pg3_old_upiLink($VPA, $NAME, 1800, 'SHG-2026-00001'));
    setKeep('upi_bankqr_tested_sha', hash('sha256', $TPL));
    $want = 'upi://pay?pa=9104801507.eazypay@icici&pn=S%20HARI%20GLOBAL%20PRIVATE%20LIMITED&mc=4131&tr=EZV2026TEST01&mode=01&qrMedium=04&am=1800.00&cu=INR&tn=SHG-2026-00001';
    check('B ON: the bank fields copied exactly, in order; am / cu / tn ours (the template\'s am=1.00 dropped)', upiLink($VPA, 'ignored name', 1800, 'SHG-2026-00001') === $want, upiLink($VPA, 'x', 1800, 'SHG-2026-00001'));
    setKeep('upi_bankqr_template', str_replace('EZV2026TEST01', 'EZV2026TEST99', $TPL));
    check('B ON, then the text changed by a plain Settings save (tr differs, untested): the ordinary link until tested again',
        upiLink($VPA, $NAME, 1800, 'SHG-2026-00001') === pg3_old_upiLink($VPA, $NAME, 1800, 'SHG-2026-00001'));
    setKeep('upi_bankqr_template', $TPL);
    /* the same-VPA guard: exactly ONE plain pa, decoded exactly to our VPA */
    $evil = [
        'two pa, a stranger first'   => 'upi://pay?pa=someone.else@ybl&pn=S%20HARI&mc=4131&tr=EZV123&pa=' . $VPA,
        'two pa, ours first'         => 'upi://pay?pa=' . $VPA . '&pn=S%20HARI&mc=4131&tr=EZV123&pa=someone.else@ybl',
        'encoded key p%61 (stranger)' => 'upi://pay?p%61=someone.else@ybl&pn=S%20HARI&mc=4131&pa=' . $VPA,
        'encoded key p%61 (ours)'    => 'upi://pay?p%61=' . $VPA . '&pn=S%20HARI&mc=4131',
        'PA= and pa='                => 'upi://pay?PA=someone.else@ybl&pa=' . $VPA . '&pn=S%20HARI',
        'pa spelled PA'              => 'upi://pay?PA=' . $VPA . '&pn=S%20HARI&mc=4131',
        'pa with a + (space) after'  => 'upi://pay?pa=' . $VPA . '+&pn=S%20HARI&mc=4131',
        'pa with %20 after'          => 'upi://pay?pa=' . $VPA . '%20&pn=S%20HARI&mc=4131',
        'a pa= hidden in pn'         => 'upi://pay?pa=' . $VPA . '&pn=S%26pa%3Dsomeone.else%40ybl&mc=4131',
        'a control char in a value'  => 'upi://pay?pa=' . $VPA . '&pn=S%0AHARI&mc=4131',
        'tn written twice'           => 'upi://pay?pa=' . $VPA . '&pn=S%20HARI&tn=a&tn=b',
    ];
    $leak = [];
    foreach ($evil as $why => $tplE) {
        $info = UpiLinkCheck::templateInfo($tplE, $VPA);
        if (upiLinkBankQr($tplE, $VPA, 1800, 'SHG-2026-00001') !== null || $info['ok'] || $info['problems'] === []) {
            $leak[] = $why;
        }
        /* even ON with a matching "tested" hash, the customer gets the ordinary link */
        setKeep('upi_bankqr_template', $tplE);
        setKeep('upi_bankqr_tested_sha', hash('sha256', $tplE));
        if (upiLink($VPA, $NAME, 1800, 'SHG-2026-00001') !== pg3_old_upiLink($VPA, $NAME, 1800, 'SHG-2026-00001')) {
            $leak[] = $why . ' (upiLink)';
        }
    }
    setKeep('upi_bankqr_template', $TPL);
    setKeep('upi_bankqr_tested_sha', hash('sha256', $TPL));
    check('B a repeated pa / an encoded or upper-case pa name / a padded pa / a pa= inside a value / any repeated key: refused by upiLinkBankQr AND templateInfo (a problem shown), upiLink stays ordinary',
        $leak === [], implode(', ', $leak));
    $dup = UpiLinkCheck::templateInfo($evil['two pa, a stranger first'], $VPA);
    check('B templateInfo names the duplicate and reads the FIRST pa (the one apps pay)', !$dup['ok'] && $dup['pa'] === 'someone.else@ybl' && !$dup['paMatches']
        && str_contains(implode(' ', $dup['problems']), 'twice'), json_encode($dup));
    check('B ON: the VPA matches case-insensitively', upiLink('9104801507.EAZYPAY@ICICI', 'x', 3400, 'SHG-2026-00002') === str_replace(['1800.00', '00001'], ['3400.00', '00002'], $want));
    check('B ON: another VPA (an agent\'s own) keeps the ordinary link', upiLink('someone.else@okaxis', 'A', 500, 'n') === pg3_old_upiLink('someone.else@okaxis', 'A', 500, 'n'));
    check('B ON: no note = no tn', str_ends_with(upiLink($VPA, 'x', 1800), '&am=1800.00&cu=INR'));
    check('B upiLinkBankQr: signed / no pa / not upi / too long = null',
        upiLinkBankQr($SIGNED, $VPA, 1800) === null && upiLinkBankQr('upi://pay?pn=X&mc=1', $VPA, 1800) === null
        && upiLinkBankQr('https://x.y/?pa=' . $VPA, $VPA, 1800) === null && upiLinkBankQr($TPL . '&x=' . str_repeat('a', 1000), $VPA, 1800) === null);
    setKeep('upi_link_bankqr_on', '0', 'bool');
    $info = UpiLinkCheck::templateInfo($TPL, $VPA);
    $sinf = UpiLinkCheck::templateInfo($SIGNED, $VPA);
    $minf = UpiLinkCheck::templateInfo($TPL, 'other@upi');
    check('B templateInfo: usable / signed / another UPI id', $info['ok'] && !$info['signed'] && $sinf['signed'] && !$sinf['ok'] && !$minf['ok'] && !$minf['paMatches'] && $minf['problems'] !== []);
    $d = [];
    foreach (UpiLinkCheck::diff(pg3_old_upiLink($VPA, $NAME, 1800, 'SHG-2026-00001'), $SIGNED) as $r) { $d[$r['key']] = $r; }
    check('B diff: pa / pn the same value written differently (%40 vs @, S+HARI vs S%20HARI), am differs, tn today only, mc / tr / mode bank only, sign shown, cu same, qrmedium kept as an other',
        ($d['pa']['state'] ?? '') === 'encoding' && ($d['pa']['aRaw'] ?? '') === '9104801507.eazypay%40icici' && ($d['pn']['state'] ?? '') === 'encoding' && ($d['pn']['aRaw'] ?? '') === 'S+HARI+GLOBAL+PRIVATE+LIMITED'
        && ($d['pn']['bRaw'] ?? '') === 'S%20HARI%20GLOBAL%20PRIVATE%20LIMITED' && ($d['pn']['a'] ?? '') === ($d['pn']['b'] ?? '-')
        && ($d['am']['state'] ?? '') === 'differ' && ($d['tn']['state'] ?? '') === 'only_a' && ($d['mc']['state'] ?? '') === 'only_b'
        && ($d['tr']['state'] ?? '') === 'only_b' && ($d['mode']['state'] ?? '') === 'only_b' && ($d['sign']['state'] ?? '') === 'only_b'
        && ($d['cu']['state'] ?? '') === 'same' && isset($d['qrmedium']) && array_slice(array_keys($d), 0, 9) === UpiLinkCheck::PARAMS, json_encode(array_map(static fn($r) => $r['state'], $d)));
    check('B cleanTemplate: one line, upi://pay only, 1000 max, empty = clear',
        UpiLinkCheck::cleanTemplate("  upi://pay?pa=a@b\r\n&pn=X  ") === 'upi://pay?pa=a@b&pn=X' && UpiLinkCheck::cleanTemplate('http://evil') === null
        && UpiLinkCheck::cleanTemplate('upi://pay?' . str_repeat('a', 1000)) === null && UpiLinkCheck::cleanTemplate('   ') === '');

    /* ================= C  the page ================= */
    echo "-- C admin/pay-linkcheck.php --\n";
    $SUP = $mkAdmin('superadmin', 'Pg3 Owner');
    $MGR = $mkAdmin('manager', 'Pg3 Manager');
    setKeep('upi_id', $VPA);
    setKeep('upi_name', $NAME);
    setKeep('upi_bankqr_template', $SIGNED);
    foreach ([UpiLinkCheck::GRID_KEY, UpiLinkCheck::DECISION_KEY] as $k) { dropSetting($k); }
    $p = hit($SUP, 'admin/pay-linkcheck.php', ['amount' => '3400', 'pnr' => 'SHG-PG3W-' . $tag]);
    $plain = pg3_old_upiLink($VPA, $NAME, 3400, 'SHG-PG3W-' . $tag);
    check('C super admin: 200, no PHP warning', $p['code'] === 200 && noWarn($p['body']) && str_contains($p['body'], 'UPI link check'), substr($p['body'], 0, 300));
    check('C today\'s exact link (escaped) + its QR + an Open link', str_contains($p['body'], Security::e($plain)) && str_contains($p['body'], 'data:image/png;base64,')
        && str_contains($p['body'], 'href="' . Security::e($plain) . '"'));
    check('C the diff table (pa, pn, am, cu, tn, mc, tr, mode, sign + others) and the signed warning',
        str_contains($p['body'], 'data-param="mc"') && str_contains($p['body'], 'data-param="sign"') && str_contains($p['body'], 'data-param="qrmedium"')
        && str_contains($p['body'], 'data-signed="1"') && !str_contains($p['body'], 'data-link="bank"'));
    check('C the O0 grid: 4 apps x 2 amounts, outcome / payee / mail', substr_count($p['body'], 'class="lc-cell"') === 8
        && str_contains($p['body'], 'name="o0[gpay][1800][out]"') && str_contains($p['body'], 'name="o0[bhim][3400][payee]"') && str_contains($p['body'], 'name="o0[paytm][3400][mail]"'));
    check('C decision box keep / switch (disabled for a signed QR) / wait; switch button disabled',
        str_contains($p['body'], 'value="keep"') && preg_match('/value="switch"[^>]*disabled/', $p['body']) === 1 && str_contains($p['body'], 'value="wait"')
        && preg_match('/<button type="submit" disabled>/', $p['body']) === 1);
    check('C 360 px: the diff becomes stacked rows, inputs 16 px / 44 px, grid auto-fit', str_contains($p['body'], '@media (max-width:560px)')
        && str_contains($p['body'], 'min-height:44px;font-size:16px') && str_contains($p['body'], 'repeat(auto-fit,minmax(280px,1fr))'));
    $m = hit($MGR, 'admin/pay-linkcheck.php');
    check('C a manager is refused (403, nothing shown)', $m['code'] === 403 && !str_contains($m['body'], 'O0') && !str_contains($m['body'], $VPA), $m['code'] . ' ' . substr($m['body'], 0, 120));
    $xss = 'upi://pay?pa=' . $VPA . '&pn=<script>alert(1)</script>&mc="onmouseover=x';
    setKeep('upi_bankqr_template', $xss);
    $px = hit($SUP, 'admin/pay-linkcheck.php');
    check('C a hostile template is shown escaped', $px['code'] === 200 && !str_contains($px['body'], '<script>alert(1)') && str_contains($px['body'], '&lt;script&gt;alert(1)'));
    setKeep('upi_bankqr_template', $SIGNED);

    $grid = ['act' => 'grid', 'o0' => ['gpay' => ['1800' => ['out' => 'opened', 'payee' => 'S+Hari+Global', 'mail' => 'yes'], '3400' => ['out' => 'limit', 'payee' => ' S HARI GLOBAL ', 'mail' => 'no']],
                                       'phonepe' => ['1800' => ['out' => 'bogus', 'payee' => str_repeat('x', 200), 'mail' => 'maybe']]]];
    $g0 = hit($SUP, 'admin/pay-linkcheck.php', [], $grid, true);
    Settings::flush();
    check('C grid save WITHOUT the CSRF token: refused, nothing stored', str_contains($g0['body'], 'Session expired') && Settings::get(UpiLinkCheck::GRID_KEY, null) === null);
    $g1 = hit($SUP, 'admin/pay-linkcheck.php', [], $grid);
    Settings::flush();
    $gs = UpiLinkCheck::grid();
    check('C grid saved: values kept character for character (trimmed), unknown outcome / mail dropped, payee capped at 80',
        $g1['code'] === 200 && $gs['cells']['gpay'][1800] === ['out' => 'opened', 'payee' => 'S+Hari+Global', 'mail' => 'yes']
        && $gs['cells']['gpay'][3400] === ['out' => 'limit', 'payee' => 'S HARI GLOBAL', 'mail' => 'no']
        && $gs['cells']['phonepe'][1800]['out'] === '' && $gs['cells']['phonepe'][1800]['mail'] === '' && mb_strlen($gs['cells']['phonepe'][1800]['payee']) === 80
        && $gs['by'] === $SUP && UpiLinkCheck::gridProgress($gs) === ['filled' => 2, 'paid' => 1, 'of' => 8], json_encode($gs['cells']['gpay']));
    check('C grid save audited (paylinkcheck.o0)', Database::exists("SELECT 1 FROM audit_logs WHERE id > :m AND action = 'paylinkcheck.o0'", ['m' => $auditStart]));
    $d1 = hit($SUP, 'admin/pay-linkcheck.php', [], ['act' => 'decision', 'choice' => 'switch', 'note' => 'try it']);
    Settings::flush();
    check('C decision "switch" with a SIGNED QR is refused', str_contains($d1['body'], 'signed') && UpiLinkCheck::decision()['choice'] === '');
    $d2 = hit($SUP, 'admin/pay-linkcheck.php', [], ['act' => 'decision', 'choice' => 'wait', 'note' => "O2 first\n<b>"]);
    Settings::flush();
    $dw = UpiLinkCheck::decision();
    check('C decision "wait" written down + audited, note one line', $dw['choice'] === 'wait' && $dw['note'] === 'O2 first <b>' && $dw['by'] === $SUP
        && Database::exists("SELECT 1 FROM audit_logs WHERE id > :m AND action = 'paylinkcheck.decision'", ['m' => $auditStart]) && str_contains($d2['body'], '&lt;b&gt;'));
    $s1 = hit($SUP, 'admin/pay-linkcheck.php', [], ['act' => 'switch', 'on' => '1', 'tested' => '1']);
    Settings::flush();
    check('C switch ON refused while the QR is signed (stays OFF)', !UpiLinkCheck::switchOn() && str_contains($s1['body'], 'lc-flash bad'));
    /* a usable QR: template, then decision switch, then ON needs the tick */
    $t1 = hit($SUP, 'admin/pay-linkcheck.php', [], ['act' => 'template', 'bankqr' => $TPL]);
    Settings::flush();
    check('C template saved through the page + audited', UpiLinkCheck::template() === $TPL && Database::exists("SELECT 1 FROM audit_logs WHERE id > :m AND action = 'paylinkcheck.template'", ['m' => $auditStart]) && str_contains($t1['body'], 'data-link="bank"'));
    hit($SUP, 'admin/pay-linkcheck.php', [], ['act' => 'decision', 'choice' => 'switch', 'note' => '4 apps paid']);
    Settings::flush();
    $s2 = hit($SUP, 'admin/pay-linkcheck.php', [], ['act' => 'switch', 'on' => '1']);
    Settings::flush();
    check('C switch ON without the "tested" tick: refused', UpiLinkCheck::decision()['choice'] === 'switch' && !UpiLinkCheck::switchOn() && str_contains($s2['body'], 'lc-flash bad'));
    $mOn = hit($MGR, 'admin/pay-linkcheck.php', [], ['act' => 'switch', 'on' => '1', 'tested' => '1']);
    Settings::flush();
    check('C a manager cannot switch it (403, still OFF)', $mOn['code'] === 403 && !UpiLinkCheck::switchOn());
    hit($SUP, 'admin/pay-linkcheck.php', [], ['act' => 'switch', 'on' => '1', 'tested' => '1']);
    Settings::flush();
    check('C switch ON with a usable QR + "switch" + the tick: ON, audited, upiLink now gives the bank fields',
        UpiLinkCheck::switchOn() && Database::exists("SELECT 1 FROM audit_logs WHERE id > :m AND action = 'paylinkcheck.switch'", ['m' => $auditStart])
        && upiLink($VPA, 'x', 1800, 'SHG-2026-00001') === $want);
    hit($SUP, 'admin/pay-linkcheck.php', [], ['act' => 'switch', 'on' => '0']);
    Settings::flush();
    check('C switch OFF always works: the old link again', !UpiLinkCheck::switchOn() && upiLink($VPA, $NAME, 1800, 'SHG-2026-00001') === pg3_old_upiLink($VPA, $NAME, 1800, 'SHG-2026-00001'));
    /* ON again, then a NEW text pasted while ON: it must not reach a customer untested */
    hit($SUP, 'admin/pay-linkcheck.php', [], ['act' => 'switch', 'on' => '1', 'tested' => '1']);
    Settings::flush();
    $onAgain = UpiLinkCheck::switchOn() && upiLink($VPA, 'x', 1800, 'SHG-2026-00001') === $want;
    $TPL2 = str_replace(['EZV2026TEST01', 'mc=4131'], ['EZV2026TEST02', 'mc=5999'], $TPL);
    $tc = hit($SUP, 'admin/pay-linkcheck.php', [], ['act' => 'template', 'bankqr' => $TPL2]);
    Settings::flush();
    $aud = Database::fetch("SELECT * FROM audit_logs WHERE id > :m AND action = 'paylinkcheck.template' ORDER BY id DESC LIMIT 1", ['m' => $auditStart]) ?? [];
    $audTxt = json_encode($aud, JSON_UNESCAPED_SLASHES);
    check('C a new bank QR text saved while ON: the switch goes OFF at once, the "switch" decision is reset, the flash says why, customers keep the ordinary link',
        $onAgain && UpiLinkCheck::template() === $TPL2 && !UpiLinkCheck::switchOn() && UpiLinkCheck::decision()['choice'] === ''
        && str_contains($tc['body'], 'turned OFF') && str_contains($tc['body'], 'lc-flash bad')
        && upiLink($VPA, $NAME, 1800, 'SHG-2026-00001') === pg3_old_upiLink($VPA, $NAME, 1800, 'SHG-2026-00001'), json_encode([$onAgain, UpiLinkCheck::decision()]));
    check('C the template audit row keeps the old AND the new text', is_string($audTxt) && str_contains($audTxt, 'EZV2026TEST01') && str_contains($audTxt, 'EZV2026TEST02'), (string) $audTxt);
    setKeep('upi_link_bankqr_on', '1', 'bool');   // the generic Settings page path: ON with an untested text
    $pu = hit($SUP, 'admin/pay-linkcheck.php');
    check('C switched ON outside the page with an untested text: customers get the ordinary link, the page says the text is not the tested one',
        upiLink($VPA, $NAME, 1800, 'SHG-2026-00001') === pg3_old_upiLink($VPA, $NAME, 1800, 'SHG-2026-00001') && str_contains($pu['body'], 'data-untested="1"'));
    setKeep('upi_link_bankqr_on', '0', 'bool');
    $pcs = (string) file_get_contents($ROOT . '/admin/payment-center.php');
    check('C Payment centre links the page (super admin only)', str_contains($pcs, "Auth::isSuperadmin() && is_file(__DIR__ . '/pay-linkcheck.php')"));

    /* ================= D  PayEvents + the beacon ================= */
    echo "-- D pay funnel beacon --\n";
    setKeep('pay3_beacon_on', '1', 'bool');
    PayEvents::flush();
    check('D payment_events.meta exists (migration applied here)', PayEvents::hasMeta());
    $bk = $mkBooking('B1');
    $bid = (int) $bk['id']; $pnr = (string) $bk['pnr'];
    $_SERVER['REMOTE_ADDR'] = '127.0.0.9';
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Mobile Safari/537.36';
    $k = PayEvents::ticketKey($pnr);
    check('D ticketKey = Ticket::downloadToken (the k on every ticket / pay link)', $k === Ticket::downloadToken($pnr) && strlen($k) === 20);
    $send = static fn(array $b): string => PayEvents::beacon((string) json_encode($b));
    $r4 = [];
    foreach (['sheet_open' => ['sf' => 'smartpay', 'pl' => 'android'], 'app_tap' => ['app' => 'gpay', 'ms' => 320], 'app_back' => ['app' => 'gpay', 'ms' => 41000], 'sheet_close' => ['act' => 'close']] as $kind => $meta) {
        $r4[] = $send(['pnr' => $pnr, 'k' => $k, 'kind' => $kind, 'meta' => $meta]);
    }
    $rows = Database::fetchAll('SELECT kind, is_bot, meta FROM payment_events WHERE booking_id = :b ORDER BY id', ['b' => $bid]);
    check('D open / tap / back / close = 4 rows, is_bot 0, the right meta', $r4 === ['ok', 'ok', 'ok', 'ok'] && count($rows) === 4
        && array_column($rows, 'kind') === ['sheet_open', 'app_tap', 'app_back', 'sheet_close'] && array_sum(array_map('intval', array_column($rows, 'is_bot'))) === 0
        && array_column($rows, 'meta') === ['pl=android&sf=smartpay', 'app=gpay&ms=320', 'app=gpay&ms=41000', 'act=close'], json_encode([$r4, $rows]));
    $n0 = count($rows);
    $bad = [
        'wrong k'          => ['pnr' => $pnr, 'k' => strrev($k), 'kind' => 'app_tap'],
        'no k, no session' => ['pnr' => $pnr, 'kind' => 'app_tap'],
        'server kind'      => ['pnr' => $pnr, 'k' => $k, 'kind' => 'icici_paid'],
        'unknown kind'     => ['pnr' => $pnr, 'k' => $k, 'kind' => 'evil'],
        'unknown PNR'      => ['pnr' => 'SHG-PG3W-NOPE-' . $tag, 'k' => PayEvents::ticketKey('SHG-PG3W-NOPE-' . $tag), 'kind' => 'app_tap'],
        'not a PNR'        => ['pnr' => '9876543210', 'k' => $k, 'kind' => 'app_tap'],
    ];
    $got = [];
    foreach ($bad as $why => $b) { $got[$why] = $send($b); }
    $got['not json'] = PayEvents::beacon('{nope');
    $got['too long'] = PayEvents::beacon(str_repeat('x', 2100));
    check('D a wrong k / no key / server kind / unknown kind / unknown PNR / garbage write nothing',
        $got === ['wrong k' => 'key', 'no k, no session' => 'key', 'server kind' => 'kind', 'unknown kind' => 'kind', 'unknown PNR' => 'pnr', 'not a PNR' => 'pnr', 'not json' => 'bad', 'too long' => 'bad']
        && (int) Database::scalar('SELECT COUNT(*) FROM payment_events WHERE booking_id = :b', ['b' => $bid], 0) === $n0, json_encode($got));
    $_SESSION[Auth::OWN_PNRS_KEY] = [$pnr];
    check('D the browser session that made the booking needs no k', $send(['pnr' => $pnr, 'kind' => 'app_noapp', 'meta' => ['app' => 'phonepe']]) === 'ok');
    $_SESSION[Auth::OWN_PNRS_KEY] = [];
    $pii = $send(['pnr' => $pnr, 'k' => $k, 'kind' => 'proof_sent', 'meta' => ['app' => '9876543210', 'pl' => 'Ram Kumar', 'sf' => '432112345678', 'ms' => 98765432101, 'act' => 'utr_4321123456', 'phone' => '9812345678', 'name' => 'Sita']]);
    $last = Database::fetch('SELECT kind, meta FROM payment_events WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => $bid]);
    check('D a phone / name / UTR in meta is dropped (row kept, meta empty)', $pii === 'ok' && ($last['kind'] ?? '') === 'proof_sent' && is_array($last) && array_key_exists('meta', $last) && $last['meta'] === null, json_encode($last));
    $pii2 = $send(['pnr' => $pnr, 'k' => $k, 'kind' => 'proof_sent', 'meta' => ['act' => 'Sita', 'pl' => '98765', 'sf' => '43210', 'app' => 'ramesh', 'ms' => '12345678']]);
    $last2 = Database::fetch('SELECT kind, meta FROM payment_events WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => $bid]);
    check('D a one-word name in any key, a phone number split across keys (98765 + 43210) and an 8-digit ms are all dropped: each key keeps only its own known words',
        $pii2 === 'ok' && is_array($last2) && $last2['meta'] === null
        && PayEvents::meta(['act' => 'Sita']) === '' && PayEvents::meta(['pl' => '98765', 'sf' => '43210']) === '' && PayEvents::meta(['app' => 'ram']) === ''
        && PayEvents::meta(['ms' => '12345678']) === '' && PayEvents::meta(['ms' => -5]) === '' && PayEvents::meta(['ms' => '1234567']) === 'ms=1234567', json_encode($last2));
    $fr = Database::fetchAll('SELECT kind, ip, user_agent FROM payment_events WHERE booking_id = :b', ['b' => $bid]);
    $withIp = array_filter($fr, static fn(array $r): bool => $r['ip'] !== null || $r['user_agent'] !== null);
    check('D funnel rows are counts only: no IP and no browser string stored', $fr !== [] && $withIp === [], json_encode(array_values($withIp)));
    /* pg2's names: server truth, written by pg2's own code - never from a browser */
    $fromBrowser = [];
    foreach (['pl_open', 'pl_app', 'pl_paid', 'pl_held', 'pl_app_gpay', 'pl_sale_paid', 'pl_sale_held'] as $kk) { $fromBrowser[$kk] = $send(['pnr' => $pnr, 'k' => $k, 'kind' => $kk]); }
    check('D the beacon refuses every pg2 pl_* kind (a browser can never claim pl_paid = "the bank said paid")',
        array_unique(array_values($fromBrowser)) === ['kind'] && !Database::exists("SELECT 1 FROM payment_events WHERE booking_id = :b AND kind LIKE 'pl\\_%'", ['b' => $bid]), json_encode($fromBrowser));
    /* exactly what pg2 writes on the server (api/paylive.php: pl_open + 'pl_app_' . paylive_app(); payment/icici_booking.php:
       ($qr ? 'pl_' : 'pl_sale_') . (HELD ? 'held' : 'paid')) - every one is stored, as written, with no IP / browser string */
    $pg2 = ['pl_open', 'pl_app_gpay', 'pl_app_phonepe', 'pl_app_paytm', 'pl_app_bhim', 'pl_app_any', 'pl_app_qr', 'pl_paid', 'pl_held', 'pl_sale_paid', 'pl_sale_held'];
    foreach ($pg2 as $kk) { PayEvents::log($bid, $pnr, $kk); }
    $pgRows = Database::fetchAll("SELECT kind, ip, user_agent, is_bot FROM payment_events WHERE booking_id = :b AND kind LIKE 'pl\\_%' ORDER BY id", ['b' => $bid]);
    check('D log() stores every kind pg2 really writes (pl_open, pl_app_<6 apps>, pl_paid, pl_held, pl_sale_paid, pl_sale_held), no IP / UA, is_bot 0',
        array_column($pgRows, 'kind') === $pg2 && array_filter($pgRows, static fn(array $r): bool => $r['ip'] !== null || $r['user_agent'] !== null || (int) $r['is_bot'] !== 0) === [],
        json_encode(array_column($pgRows, 'kind')));
    $canon = [];
    foreach (['pl_open' => 'sheet_open', 'pl_app' => 'app_tap', 'pl_app_gpay' => 'app_tap', 'pl_app_qr' => 'app_tap', 'pl_paid' => 'pay_ok', 'pl_sale_paid' => 'pay_ok',
              'pl_held' => 'pay_pending', 'pl_sale_held' => 'pay_pending', 'qr_view' => 'qr_view', 'app_back' => 'app_back'] as $kk => $want3) {
        if (PayEvents::canonical($kk) !== $want3) { $canon[] = $kk . '->' . PayEvents::canonical($kk); }
    }
    check('D canonical(): pl_open -> sheet_open, pl_app_* -> app_tap, pl_paid / pl_sale_paid -> pay_ok, pl_held / pl_sale_held -> pay_pending', $canon === [], implode(', ', $canon));
    $loose = [];
    foreach (['pl_', 'pl_app_', 'pl_app_GPAY', 'pl_app_toolongname', 'pl_app_g1', 'pl_evil', 'pl_app_gpay;', 'xpl_open'] as $kk) {
        if (PayEvents::isKind($kk)) { $loose[] = $kk; }
    }
    check('D the pg2 pattern is strict (pl_app_ + 1-8 lower-case letters, not any pl_*)', $loose === [], implode(', ', $loose));
    /* every PayEvents::log(...) kind in the code: a literal, or a concatenation / ternary of literals (a function call stands for a short word) */
    $logFiles = array_filter(explode("\n", trim((string) shell_exec('git -C ' . escapeshellarg($ROOT) . ' grep -lF "PayEvents::log(" -- "*.php" ":(exclude)tests" ":(exclude)_archive" 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null')))));
    $calls = 0; $refused = [];
    foreach ($logFiles as $lf) {
        $toks = token_get_all((string) file_get_contents($ROOT . '/' . trim($lf)));
        $nt = count($toks);
        $next = static function (int $j) use ($toks, $nt): int { while ($j < $nt && is_array($toks[$j]) && in_array($toks[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { $j++; } return $j; };
        for ($i = 0; $i < $nt; $i++) {
            if (!is_array($toks[$i]) || $toks[$i][0] !== T_STRING || $toks[$i][1] !== 'PayEvents') { continue; }
            $j = $next($i + 1);
            if (!isset($toks[$j]) || !is_array($toks[$j]) || $toks[$j][0] !== T_DOUBLE_COLON) { continue; }
            $j = $next($j + 1);
            if (!isset($toks[$j]) || !is_array($toks[$j]) || $toks[$j][1] !== 'log') { continue; }
            $j = $next($j + 1);
            if (($toks[$j] ?? null) !== '(') { continue; }
            $calls++;
            $depth = 0; $argN = 0; $third = [];
            for ($j++; $j < $nt; $j++) {
                $t = $toks[$j]; $s = is_array($t) ? $t[1] : $t;
                if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { continue; }
                if ($s === '(' || $s === '[') { $depth++; } elseif ($s === ')' || $s === ']') { if ($depth === 0) { break; } $depth--; } elseif ($s === ',' && $depth === 0) { $argN++; continue; }
                if ($argN === 2) { $third[] = $t; }
            }
            $segs = [[]]; $d = 0;
            foreach ($third as $t) {
                $s = is_array($t) ? $t[1] : $t;
                if ($s === '(' || $s === '[') { $d++; } elseif ($s === ')' || $s === ']') { $d--; }
                if ($s === '.' && $d === 0) { $segs[] = []; continue; }
                $segs[count($segs) - 1][] = $t;
            }
            $cands = [''];
            foreach ($segs as $seg) {
                $lit = static fn($t): ?string => is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING ? substr($t[1], 1, -1) : null;
                if (count($seg) === 1 && $lit($seg[0]) !== null) {
                    $alts = [$lit($seg[0])];
                } else {
                    $alts = []; $q = false;
                    foreach ($seg as $t) { if ($t === '?') { $q = true; continue; } if ($q && $lit($t) !== null) { $alts[] = $lit($t); } }
                    $alts = $alts !== [] ? $alts : ['x'];
                }
                $grown = [];
                foreach ($cands as $c0) { foreach ($alts as $a0) { $grown[] = $c0 . $a0; } }
                $cands = $grown;
            }
            foreach ($cands as $c0) {
                if ($third === [] || !PayEvents::isKind($c0)) { $refused[] = trim($lf) . ':' . ($toks[$i][2] ?? 0) . ' ' . ($c0 === '' ? '(no kind)' : $c0); }
            }
        }
    }
    check('D every kind any PayEvents::log() call in the code can write is accepted (' . $calls . ' calls in ' . count($logFiles) . ' files)', $calls >= 8 && $refused === [], implode('; ', $refused));
    foreach (['qr_view', 'pay_open', 'pay_claim', 'icici_open', 'icici_qr', 'icici_paid', 'icici_fail'] as $kk) {
        if (!in_array($kk, PayEvents::kinds(), true)) { check('D every kind the code already logs is still allowed: ' . $kk, false); }
    }
    $before = (int) Database::scalar('SELECT COUNT(*) FROM payment_events WHERE booking_id = :b', ['b' => $bid], 0);
    PayEvents::log($bid, $pnr, 'qr_view');
    PayEvents::log($bid, $pnr, 'made_up_kind');
    $qv = Database::fetch("SELECT ip, user_agent FROM payment_events WHERE booking_id = :b AND kind = 'qr_view' ORDER BY id DESC LIMIT 1", ['b' => $bid]) ?? [];
    check('D log(): an existing server kind still writes (with its IP / browser for the desk\'s device line), an unknown kind never does', (int) Database::scalar('SELECT COUNT(*) FROM payment_events WHERE booking_id = :b', ['b' => $bid], 0) === $before + 1
        && !Database::exists("SELECT 1 FROM payment_events WHERE booking_id = :b AND kind = 'made_up_kind'", ['b' => $bid])
        && ($qv['ip'] ?? '') === '127.0.0.9' && str_contains((string) ($qv['user_agent'] ?? ''), 'Android'));
    /* the cap: counts the funnel kinds only (qr_view and pg2's server pl_* rows above do not use the budget) */
    $fk   = "'" . implode("','", PayEvents::FUNNEL_KINDS) . "'";
    $have = (int) Database::scalar("SELECT COUNT(*) FROM payment_events WHERE booking_id = :b AND kind IN ($fk)", ['b' => $bid], 0);
    $res = [];
    for ($i = $have; $i < PayEvents::BEACON_CAP; $i++) { $res[] = $send(['pnr' => $pnr, 'k' => $k, 'kind' => 'pay_pending', 'meta' => ['ms' => $i]]); }
    $r31 = $send(['pnr' => $pnr, 'k' => $k, 'kind' => 'pay_ok']);
    check('D 30 funnel rows per booking: the 31st is dropped; pg2\'s ' . count($pg2) . ' server rows did not use the budget', array_unique($res) === ['ok'] && $r31 === 'cap'
        && (int) Database::scalar("SELECT COUNT(*) FROM payment_events WHERE booking_id = :b AND kind IN ($fk)", ['b' => $bid], 0) === PayEvents::BEACON_CAP
        && (int) Database::scalar("SELECT COUNT(*) FROM payment_events WHERE booking_id = :b AND kind LIKE 'pl\\_%'", ['b' => $bid], 0) === count($pg2), json_encode([$have, $r31]));
    setKeep('pay3_beacon_on', '0', 'bool');
    check('D pay3_beacon_on = 0: every call dropped', $send(['pnr' => $pnr, 'k' => $k, 'kind' => 'hold_end']) === 'off');
    setKeep('pay3_beacon_on', '1', 'bool');
    $dump = Database::fetchAll('SELECT * FROM payment_events WHERE booking_id = :b', ['b' => $bid]);
    $hits = array_filter($dump, static fn(array $r): bool => preg_match('/\d{10}/', implode('|', array_map('strval', array_diff_key($r, ['id' => 1, 'created_at' => 1, 'booking_id' => 1])))) === 1);
    check('D no stored row holds a 10-digit number', $hits === [], json_encode(array_values($hits)));
    $longest = PayEvents::meta(['app' => 'phonepe', 'pl' => 'desktop', 'sf' => 'whatsapp', 'ms' => 1234567, 'act' => 'download']);
    check('D meta(): only app / pl / sf / ms / act, known words only, lower-cased, <= 80 chars',
        PayEvents::meta(['app' => 'GPay', 'x' => 'y', 'ms' => 12.6]) === 'app=gpay&ms=13'
        && $longest === 'app=phonepe&pl=desktop&sf=whatsapp&ms=1234567&act=download' && strlen($longest) <= 80
        && PayEvents::meta(['app' => str_repeat('a', 12), 'pl' => str_repeat('b', 12), 'sf' => str_repeat('c', 12), 'act' => str_repeat('d', 12)]) === ''
        && PayEvents::meta(['app' => 'g-pay', 'pl' => '', 'sf' => ['nested']]) === '', $longest);

    /* over HTTP: php -S on this worktree */
    $port = 0;
    foreach (range(8967, 8979) as $try) {
        $s = @fsockopen('127.0.0.1', $try, $en, $es, 0.2);
        if ($s === false) { $port = $try; break; }
        fclose($s);
    }
    if ($port > 0) {
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $cmd = [PHP_BINARY];
        if (($ini = php_ini_loaded_file()) !== false) { $cmd[] = '-c'; $cmd[] = $ini; }
        array_push($cmd, '-d', 'extension=sodium', '-S', '127.0.0.1:' . $port, '-t', $ROOT);
        $server = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $sp);
    }
    $http = static function (string $method, ?string $body) use (&$port): array {
        $ch = curl_init('http://127.0.0.1:' . $port . '/api/paybeacon.php');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'User-Agent: Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Safari/604.1']]
            + ($body !== null ? [CURLOPT_POSTFIELDS => $body] : []));
        $out = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, is_string($out) ? $out : ''];
    };
    $up = false;
    for ($i = 0; $i < 50 && $port > 0 && !$up; $i++) { usleep(200000); $up = $http('GET', null)[0] > 0; }
    check('D php -S started for the HTTP checks', $up, 'port ' . $port);
    if ($up) {
        $bk2 = $mkBooking('B2');
        $k2  = PayEvents::ticketKey((string) $bk2['pnr']);
        $c   = static fn(): int => (int) Database::scalar('SELECT COUNT(*) FROM payment_events WHERE booking_id = :b', ['b' => (int) $bk2['id']], 0);
        $h1 = $http('POST', (string) json_encode(['pnr' => $bk2['pnr'], 'k' => $k2, 'kind' => 'sheet_open', 'meta' => ['pl' => 'ios']]));
        $n1 = $c();
        $h2 = $http('POST', (string) json_encode(['pnr' => $bk2['pnr'], 'k' => 'wrongwrongwrongwrong', 'kind' => 'app_tap']));
        $h3 = $http('POST', 'garbage');
        $h4 = $http('GET', null);
        $h5 = $http('POST', (string) json_encode(['pnr' => $bk2['pnr'], 'k' => $k2, 'kind' => 'icici_paid']));
        check('D HTTP: a good beacon = 204 + one row (is_bot 0)', $h1[0] === 204 && $h1[1] === '' && $n1 === 1
            && (int) Database::scalar('SELECT is_bot FROM payment_events WHERE booking_id = :b', ['b' => (int) $bk2['id']], 1) === 0, json_encode([$h1, $n1]));
        check('D HTTP: a wrong k / garbage / GET / a server kind = 204, empty body, nothing written',
            [$h2[0], $h3[0], $h4[0], $h5[0]] === [204, 204, 204, 204] && $h2[1] . $h3[1] . $h4[1] . $h5[1] === '' && $c() === 1, json_encode([$h2, $h3, $h4, $h5]));
    }

    /* ================= E  fail_code ================= */
    echo "-- E SmartBook fail_code --\n";
    $fc = static fn(string $key): ?array => Database::fetch('SELECT state, fail_code FROM smartbook_requests WHERE idem_key = :k', ['k' => $key]);
    $newKey = static function () use (&$idems): string { $k = 'pg3w0' . bin2hex(random_bytes(10)); $idems[] = $k; return $k; };
    $in = ['name' => 'Pg Three', 'phone' => '12', 'country' => 'IN', 'direction' => 'toNepal', 'pax' => [['gender' => 'female', 'band' => 'adult']]];
    $kv = $newKey();
    $ev = null;
    try { SmartBook::book($in, 'cash', 'customer', null, $kv); } catch (Throwable $e) { $ev = $e; }
    $rv = $fc($kv);
    check('E a forced validation error (bad mobile): failed + fail_code phone_invalid (validation, not system)',
        $ev instanceof RuntimeException && ($rv['state'] ?? '') === 'failed' && ($rv['fail_code'] ?? '') === 'phone_invalid' && !SmartBook::isSystemFail('phone_invalid'), json_encode($rv));
    SmartBook::$testFault = static function (): void { throw new PDOException('SQLSTATE[HY000]: General error: 2006 test fault 9812345678'); };
    $kd = $newKey();
    $ed = null;
    try { SmartBook::book(['phone' => '9812345678'] + $in, 'cash', 'customer', null, $kd); } catch (Throwable $e) { $ed = $e; }
    $rd = $fc($kd);
    check('E a forced database error: failed + fail_code db (a system failure), the exception still reaches the caller',
        $ed instanceof PDOException && ($rd['state'] ?? '') === 'failed' && ($rd['fail_code'] ?? '') === 'db' && SmartBook::isSystemFail('db'), json_encode($rd));
    check('E validation and system codes differ', ($rv['fail_code'] ?? '') !== ($rd['fail_code'] ?? ''));
    SmartBook::$testFault = static function (): void { throw new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'); };
    $kt = $newKey();
    try { SmartBook::book($in, 'cash', 'customer', null, $kt); } catch (Throwable $e) {}
    SmartBook::$testFault = static function (): void { throw new TypeError('boom'); };
    $kx = $newKey();
    try { SmartBook::book($in, 'cash', 'customer', null, $kx); } catch (Throwable $e) {}
    SmartBook::$testFault = null;
    check('E a lock-wait time-out = timeout, an Error = exception', ($fc($kt)['fail_code'] ?? '') === 'timeout' && ($fc($kx)['fail_code'] ?? '') === 'exception');
    $logDir = LOG_PATH . '/' . date('Y-m-d') . '.log';
    $logTxt = is_file($logDir) ? (string) file_get_contents($logDir) : '';
    check('E a system failure is logged by class + place + SQLSTATE, never its message', str_contains($logTxt, 'smartbook: sale failed') && !str_contains($logTxt, 'test fault 9812345678'));
    $cases = [
        'seat_taken'       => new RuntimeException('These seats have just been taken: L3. Please choose again.'),
        'fare_changed'     => new SmartBookChanged('The price or date changed since you looked — please check and tap again. / भाडा वा मिति बदलियो — फेरि हेरेर ट्याप गर्नुहोस्।', []),
        'trip_closed'      => new RuntimeException('Booking closed — this bus has already departed for the day. / बुकिङ बन्द छ'),
        'in_progress'      => new RuntimeException('Your booking is being made — please wait a moment. / बुकिङ हुँदैछ — एकछिन पर्खनुहोस्।'),
        'validation_other' => new RuntimeException('One mobile can hold 6 pay-at-boarding seats on a bus — tap Online for more. / एउटा मोबाइलमा एउटा बसका 6 Cash सिट मात्र'),
    ];
    $okMap = true; $why = [];
    foreach ($cases as $want2 => $ex) { $got2 = SmartBook::failCode($ex); if ($got2 !== $want2) { $okMap = false; $why[] = $want2 . '->' . $got2; } }
    $okMap = $okMap && SmartBook::failCode(new SmartBookKeyReused('x')) === 'in_progress' && SmartBook::failCode(new RuntimeException("Enter the lead passenger's name.")) === 'validation_other'
        && SmartBook::failCode(new SmartBookChanged('Those berths were just taken — here are the next best.', [])) === 'seat_taken';
    check('E the message -> code table (seat / fare / closed / in progress / cash cap / name)', $okMap, implode(', ', $why));
    check('E every code is in exactly one list', array_intersect(SmartBook::FAIL_VALIDATION, SmartBook::FAIL_SYSTEM) === [] && count(SmartBook::FAIL_VALIDATION) === 6 && count(SmartBook::FAIL_SYSTEM) === 3);
    $sbjs = (string) file_get_contents($ROOT . '/assets/js/27-smartbook.js');
    $boot = (string) file_get_contents($ROOT . '/assets/js/01-boot.js');
    $evp  = (string) file_get_contents($ROOT . '/api/events.php');
    check('E 27-smartbook.js: a failed Book tap sends the cause word (net / timeout / http_5xx / http_4xx / json) and nothing personal',
        str_contains($sbjs, "failBeacon(er, pay);") && str_contains($sbjs, "if (st >= 500) return 'http_5xx';") && str_contains($sbjs, "if (st >= 400) return 'http_4xx';")
        && str_contains($sbjs, "return 'timeout';") && str_contains($sbjs, "return 'net';") && str_contains($sbjs, "'json'")
        && str_contains($sbjs, "shgBeacon('book_fail', props)") && preg_match('/var props = \{ reason: failCause\(er\), source: [^}]*\}/', $sbjs) === 1);
    check('E book_fail is on both allow-lists (api/events.php, 01-boot.js)', str_contains($evp, "'book_fail',") && str_contains($boot, 'book_fail: 1'));

    /* ================= F  night cover ================= */
    echo "-- F night cover --\n";
    setKeep('alert_bus_on', '1', 'bool', 'alerts');
    setKeep('alert_proof_waiting_on', '1', 'bool', 'alerts');
    setKeep('alert_proof_waiting_min', '10', 'int', 'alerts');
    setKeep('alert_role_prefs', '{}', 'json', 'alerts');
    AlertBus::flush();
    $T = strtotime('yesterday 20:00');
    $proof = static function (string $suffix, string $utr) use ($mkBooking, &$pids, $T): array {
        $b = $mkBooking($suffix);
        $pid = (int) Database::insert('payments', ['booking_id' => (int) $b['id'], 'payment_ref' => 'PG3' . strtoupper(bin2hex(random_bytes(5))), 'method' => 'upi',
            'amount' => 3400, 'status' => 'pending', 'utr_number' => $utr]);
        $pids[] = $pid;
        Database::insert('audit_logs', ['actor_type' => 'system', 'action' => 'booking.await_review', 'entity_type' => 'booking', 'entity_id' => (string) $b['pnr'],
            'created_at' => date('Y-m-d H:i:s', $T - 11 * 60)]);
        return ['id' => (int) $b['id'], 'pnr' => (string) $b['pnr'], 'pid' => $pid];
    };
    $UTR = '4123' . random_int(10000000, 99999999);
    $P1 = $proof('N1', $UTR);
    $w  = static fn(int $now, array $p): array => AdminAlerts::proofWatch($now, [$p['id']]);
    $rings = static fn(array $p): array => Database::fetchAll('SELECT * FROM alert_events WHERE src_key LIKE :k ORDER BY id', ['k' => 'proofwait:' . $p['pid'] . ':%']);
    $a9 = $w($T - 2 * 60, $P1);
    check('F waited 9 minutes: nothing rings', $a9['rang'] === 0 && $rings($P1) === [], json_encode($a9));
    $a11 = $w($T, $P1);
    $r1 = $rings($P1);
    $row = $r1[0] ?? [];
    check('F waited 11 minutes: ONE ring (event proof_waiting, ringing, for one repeat slot only)', $a11['rang'] === 1 && count($r1) === 1 && ($row['event'] ?? '') === 'proof_waiting'
        && (int) ($row['ring'] ?? 0) === 1 && strtotime((string) $row['ring_until']) - strtotime((string) $row['created_at']) === AlertBus::cfg()['repeat'], json_encode([$a11, $row]));
    $last4 = substr(str_replace('-', '', $P1['pnr']), -4);
    $txt = (string) ($row['title'] ?? '') . ' ' . (string) ($row['body'] ?? '');
    check('F the ring says the PNR\'s last 4 + the amount, never the UTR / phone / full PNR', str_contains($txt, '…' . $last4) && str_contains($txt, '₹3,400')
        && !str_contains($txt, $UTR) && !str_contains($txt, '7000000901') && !str_contains($txt, $P1['pnr']) && ($row['pnr'] ?? null) === null, $txt);
    $pushes = [];
    AlertBus::$pusher = static function (int $adminId, array $payload, string $event, int $ttl, string $urgency, string $topic) use (&$pushes): array { $pushes[] = [$adminId, $event, $payload['body'] ?? '']; return ['sent' => 1, 'failed' => 0, 'skipped' => 0]; };
    AlertBus::$recipients = [['id' => $SUP, 'role' => 'superadmin', 'full_name' => 'Pg3 Owner'], ['id' => $MGR, 'role' => 'manager', 'full_name' => 'Pg3 Manager']];
    $aid = (int) ($row['id'] ?? 0);
    AlertBus::deliver(5, $T + 5, $aid);
    AlertBus::deliver(5, $T + 60, $aid);
    AlertBus::deliver(5, $T + 200, $aid);
    check('F the phone rings once: one push to the owner (not the manager by default), never repeated', count($pushes) === 1 && $pushes[0][0] === $SUP && $pushes[0][1] === 'alert_proof_waiting', json_encode($pushes));
    $again = [$w($T, $P1)['rang'], $w($T + 10 * 60, $P1)['rang'], $w($T + 29 * 60, $P1)['rang']];
    check('F no second ring before 30 minutes', $again === [0, 0, 0], json_encode($again));
    $more = [$w($T + 30 * 60, $P1)['rang'], $w($T + 60 * 60, $P1)['rang'], $w($T + 90 * 60, $P1)['rang'], $w($T + 120 * 60, $P1)['rang']];
    check('F again every 30 minutes, at most 3 a night', $more === [1, 1, 0, 0] && count($rings($P1)) === 3, json_encode($more));
    $b1 = Database::fetch('SELECT status, expires_at FROM bookings WHERE id = :i', ['i' => $P1['id']]);
    $p1 = Database::fetch('SELECT status FROM payments WHERE id = :i', ['i' => $P1['pid']]);
    check('F never cancels: the booking stays pending with no expiry, the payment pending', ($b1['status'] ?? '') === 'pending' && is_array($b1) && array_key_exists('expires_at', $b1) && $b1['expires_at'] === null && ($p1['status'] ?? '') === 'pending', json_encode([$b1, $p1]));
    /* reject: an open ring is closed, nothing more rings */
    $P2 = $proof('N2', '4124' . random_int(10000000, 99999999));
    check('F a second proof rings on its own', $w($T, $P2)['rang'] === 1);
    Database::update('bookings', ['status' => 'rejected'], 'id = :i', ['i' => $P2['id']]);
    Database::update('payments', ['status' => 'rejected'], 'id = :i', ['i' => $P2['pid']]);
    $c2 = $w($T + 60, $P2);
    $open2 = Database::fetch('SELECT ring_until FROM alert_events WHERE src_key LIKE :k', ['k' => 'proofwait:' . $P2['pid'] . ':%']);
    check('F after a reject: the ring still showing is closed, nothing rings again', $c2['closed'] === 1 && $c2['rang'] === 0 && strtotime((string) $open2['ring_until']) === $T + 60
        && $w($T + 30 * 60, $P2)['rang'] === 0 && $w($T + 60 * 60, $P2)['rang'] === 0, json_encode($c2));
    $P3 = $proof('N3', '4125' . random_int(10000000, 99999999));
    Database::update('bookings', ['status' => 'confirmed'], 'id = :i', ['i' => $P3['id']]);
    Database::update('payments', ['status' => 'verified'], 'id = :i', ['i' => $P3['pid']]);
    check('F after an approve: nothing rings', $w($T, $P3)['rang'] === 0 && $w($T + 30 * 60, $P3)['rang'] === 0 && $rings($P3) === []);
    check('F the watch never changed a decided booking', (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => $P2['id']], '') === 'rejected'
        && (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => $P3['id']], '') === 'confirmed');
    $P4 = $proof('N4', '');
    check('F a booking with no proof (no UTR, no screenshot) never rings', $w($T, $P4)['rang'] === 0);
    $P5 = $proof('N5', '4126' . random_int(10000000, 99999999));
    setKeep('alert_proof_waiting_on', '0', 'bool', 'alerts');
    $off = $w($T, $P5);
    check('F alert_proof_waiting_on = 0: quiet', !empty($off['off']) && $rings($P5) === []);
    setKeep('alert_proof_waiting_on', '1', 'bool', 'alerts');
    $night2 = $w($T + 16 * 3600, $P1);
    check('F the next night may ring again (noon-to-noon count)', $night2['rang'] === 1, json_encode($night2));
    /* quiet hours: every role that hears it is quiet 22:00-07:00 -> nothing raised or counted; it rings when they end */
    $qp = [];
    foreach (AlertBus::ROLES as $role) { $qp[$role] = ['sound' => 1, 'volume' => 80, 'quiet_from' => '22:00', 'quiet_to' => '07:00']; }
    setKeep('alert_role_prefs', (string) json_encode($qp), 'json', 'alerts');
    AlertBus::flush();
    $P6 = $proof('N6', '4127' . random_int(10000000, 99999999));
    $Tq = strtotime('yesterday 23:00');
    $quietRuns = [$w($Tq, $P6), $w($Tq + 30 * 60, $P6), $w($Tq + 60 * 60, $P6), $w($Tq + 90 * 60, $P6)];
    $wake = strtotime('today 07:05');
    $afterQuiet = [$w($wake, $P6)['rang'], $w($wake + 10 * 60, $P6)['rang'], $w($wake + 30 * 60, $P6)['rang']];
    check('F quiet hours for every role: 4 runs in the night raise nothing (none of the 3 used up), then it rings at 07:05 (1/3) and again after 30 min',
        array_sum(array_column($quietRuns, 'rang')) === 0 && !empty($quietRuns[0]['quiet']) && $afterQuiet === [1, 0, 1]
        && str_contains((string) ($rings($P6)[0]['body'] ?? ''), '1/' . AdminAlerts::PROOF_MAX_RINGS), json_encode([$quietRuns, $afterQuiet]));
    setKeep('alert_role_prefs', '{}', 'json', 'alerts');
    AlertBus::flush();
    /* the noon boundary: a ring at 11:59 is not followed by another at 12:00 (the 30-minute gap spans nights) */
    $P7 = $proof('N7', '4128' . random_int(10000000, 99999999));
    $noon = strtotime('today 12:00');
    $atNoon = [$w($noon - 60, $P7)['rang'], $w($noon, $P7)['rang'], $w($noon + 20 * 60, $P7)['rang'], $w($noon + 30 * 60, $P7)['rang']];
    check('F 11:59 rings, 12:00 does not (gap 30 min across the noon line), 12:20 does not, 12:30 rings', $atNoon === [1, 0, 0, 1], json_encode($atNoon));
    $cr = (string) file_get_contents($ROOT . '/cron/alert-ring.php');
    check('F cron/alert-ring.php runs the watch before deliver (the ring leaves in the same run)', strpos($cr, "AdminAlerts::proofWatch()") !== false
        && strpos($cr, "AdminAlerts::proofWatch()") < strpos($cr, 'AlertBus::deliver(40)'));
    check('F the rule is on the notifications page with its switch (alert_proof_waiting_on) and minutes', isset(AdminAlerts::RULES['proof_waiting']) && AdminAlerts::prefs()['proof_waiting']['min'] === 10
        && isset(AlertBus::EVENTS['proof_waiting']) && AlertBus::EVENTS['proof_waiting'][5] === ['superadmin']);
    AlertBus::$pusher = null; AlertBus::$recipients = null;

    /* ================= G  the rest of Wave 0 ================= */
    echo "-- G payreasons, pay.css, icons, migration --\n";
    check('G payreasons: 6 reasons, each with one action; unknown = app_error; success / pending = no reason',
        count(PayReasons::REASONS) === 6 && PayReasons::forCode('ZM') === 'wrong_pin' && PayReasons::forCode('z9') === 'bank_declined' && PayReasons::forCode('Z8') === 'daily_limit'
        && PayReasons::forCode('U69') === 'timed_out' && PayReasons::forCode('ZA') === 'you_cancelled' && PayReasons::forCode('XYZ123') === 'app_error'
        && PayReasons::forCode('0000') === null && PayReasons::forCode('P0030') === null && PayReasons::action('wrong_pin') === 'try_again' && PayReasons::action('daily_limit') === 'another_app');
    $copyOk = true;
    foreach (array_keys(PayReasons::REASONS) as $r) {
        foreach (['en', 'hi', 'ne'] as $l) {
            $c = PayReasons::copy($r, $l);
            if ($c['title'] === '' || $c['line'] === '' || $c['button'] === '' || preg_match('/error|code|\d{3}/i', $c['title'] . $c['line']) === 1) { $copyOk = false; }
        }
    }
    check('G payreasons copy in en / hi / ne, no codes or "error" in what the customer reads; every mapped code names a known reason',
        $copyOk && array_diff(array_values(PayReasons::CODES), array_keys(PayReasons::REASONS)) === []);
    $css = (string) file_get_contents($ROOT . '/assets/css/pay.css');
    $cssNoC = (string) preg_replace('~/\*.*?\*/~s', '', $css);
    $block = static function (string $sel) use ($cssNoC): array {
        $out = [];
        if (preg_match('~' . preg_quote($sel, '~') . '\s*\{([^}]*)\}~', $cssNoC, $m) === 1) {
            preg_match_all('/(--[\w-]+)\s*:\s*([^;]+);/', $m[1], $mm, PREG_SET_ORDER);
            foreach ($mm as $x) { $out[$x[1]] = trim($x[2]); }
        }
        return $out;
    };
    $light = $block(':root');
    $dark  = $block(':root[data-theme="dark"]');
    $auto  = $block(':root[data-fx-theme="auto"]:not([data-theme="light"])');
    $lum = static function (string $hex): float {
        $h = ltrim($hex, '#');
        $c = array_map(static fn(string $x): float => hexdec($x) / 255, str_split($h, 2));
        $c = array_map(static fn(float $v): float => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);
        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    };
    $ratio = static function (string $a, string $b) use ($lum): float { $x = $lum($a); $y = $lum($b); return (max($x, $y) + 0.05) / (min($x, $y) + 0.05); };
    preg_match_all('/pair:\s*(--[\w-]+)\s+on\s+(--[\w-]+)/', $css, $pairs, PREG_SET_ORDER);
    $low = [];
    foreach ([['light', $light], ['dark', array_merge($light, $dark)]] as [$tn, $tb]) {
        foreach ($pairs as $pp) {
            $f = $tb[$pp[1]] ?? ''; $bg = $tb[$pp[2]] ?? '';
            if (preg_match('/^#[0-9A-Fa-f]{6}$/', $f) !== 1 || preg_match('/^#[0-9A-Fa-f]{6}$/', $bg) !== 1 || $ratio($f, $bg) < 4.5) { $low[] = $tn . ' ' . $pp[1] . ' on ' . $pp[2] . ' ' . ($f !== '' && $bg !== '' ? round($ratio($f, $bg), 2) : 'missing'); }
        }
    }
    check('G pay.css: ' . count($pairs) . ' text pairs >= 4.5:1 in light and dark', count($pairs) >= 15 && $low === [], implode('; ', $low));
    check('G pay.css: the two dark doors are identical, the QR stays white, only custom properties, not linked anywhere yet',
        $dark !== [] && $dark === $auto && ($dark['--pay-qr-bg'] ?? '') === '#FFFFFF' && ($light['--pay-qr-bg'] ?? '') === '#FFFFFF'
        && preg_match('/^\s*[a-z-]+\s*:/m', (string) preg_replace('/--[\w-]+\s*:[^;]*;/', '', $cssNoC)) === 0
        && trim((string) shell_exec('git -C ' . escapeshellarg($ROOT) . ' grep -lF "css/pay.css" -- "*.php" "*.html" "*.js" ":(exclude)tests" 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'))) === '');
    $svg = (string) file_get_contents($ROOT . '/assets/img/pay-icons.svg');
    $dom = new DOMDocument();
    $okSvg = @$dom->loadXML($svg) && $dom->getElementsByTagName('symbol')->length >= 15;
    check('G pay-icons.svg: valid XML, >= 15 symbols, no image / script / brand names', $okSvg && stripos($svg, '<image') === false && stripos($svg, '<script') === false
        && preg_match('/google|phonepe|paytm|bhim|gpay/i', (string) preg_replace('~<!--.*?-->~s', '', $svg)) === 0);
    $mig = (string) file_get_contents($ROOT . '/database/upgrade-2026-11-30-pg3-pay-meta.sql');
    check('G migration: both columns, ADD COLUMN IF NOT EXISTS, INSERT IGNORE settings with the switch OFF',
        str_contains($mig, 'ADD COLUMN IF NOT EXISTS meta VARCHAR(80) NULL') && str_contains($mig, 'ADD COLUMN IF NOT EXISTS fail_code VARCHAR(40) NULL')
        && str_contains($mig, 'INSERT IGNORE INTO settings') && str_contains($mig, "('upi_link_bankqr_on',      '0',")
        && preg_match("/'[^']*;[^']*'/", (string) preg_replace('/^\s*--.*$/m', '', $mig)) === 0);
    check('G fail_code column exists here', Database::exists("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'smartbook_requests' AND COLUMN_NAME = 'fail_code'"));
} catch (Throwable $e) {
    check('no uncaught exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if (is_resource($server)) {
        $st = proc_get_status($server);
        if (PHP_OS_FAMILY === 'Windows' && !empty($st['pid'])) { @exec('taskkill /F /T /PID ' . (int) $st['pid'] . ' 2>NUL'); }
        @proc_terminate($server);
    }
    pg3_cleanup();
}

echo "\n  pg3 Wave 0: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
