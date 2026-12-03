<?php
/**
 * =====================================================================
 *  ag1-scan-page-test.php - admin/scan.php (the conductor's live gate page)
 *  and ScanGate (includes/scangate.php) give the SAME verdict.
 *  3 Dec 2026, Session A Part 3 (review fix): the page's rules moved into
 *  ScanGate for the staff app; this locks them together, so a later edit
 *  to ScanGate cannot silently change the gate page (or the other way).
 *
 *  The page runs for real in its own PHP process (this file re-invokes itself
 *  with --run) with a hand-built staff session and a valid CSRF token:
 *
 *    GET  ?pnr=<PNR>                 tone + headline = ScanGate::check(.., null)
 *    POST qr=<PNR>   (unsigned QR)   = ScanGate::check(.., 'unsigned')
 *    POST qr=<signed barcode text>   = ScanGate::check(.., 'signed')
 *    POST qr=<forged / foreign>      = WORDS['forged'] / WORDS['foreign'], red
 *    the overlay's codes block only on a non-red verdict
 *    an AGENT typing another seller's PNR -> no verdict (flash only)
 *
 *  Read-only for bookings (it never presses "board"). It writes what a gate
 *  check writes: 'ticket.scan' audit rows (kept: an audit trail is never
 *  deleted) and bell rows in notifications (removed at the end). Test DB only.
 *
 *     php -c .claude/php-dev.ini -d extension=php_sodium.dll tests/ag1-scan-page-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---------------------------------------------------------------- runner */
if (($argv[1] ?? '') === '--run') {
    // php this.php --run <post> <get> <adminJson>  (each JSON, base64: Windows escapeshellarg drops ")
    $arg  = static fn(int $i): array => json_decode((string) base64_decode((string) ($argv[$i] ?? ''), true), true) ?: [];
    $post = $arg(2);
    $get  = $arg(3);
    $who  = $arg(4);
    $root = dirname(__DIR__);
    require_once $root . '/includes/bootstrap.php';
    if (!str_contains((string) DB_NAME, 'test') || (defined('APP_ENV') && APP_ENV === 'production')) { fwrite(STDERR, "refusing: not a test database\n"); exit(2); }
    $_SESSION = [];
    $_SESSION[ADMIN_SESSION_KEY] = $who + ['permissions' => [], 'last_seen' => time(), 'qk_ok' => true];
    $tok = Security::csrfToken();
    $_SERVER['REQUEST_METHOD'] = $post !== [] ? 'POST' : 'GET';
    $_SERVER['SCRIPT_NAME']    = '/admin/scan.php';
    $_SERVER['REQUEST_URI']    = '/admin/scan.php' . ($get !== [] ? '?' . http_build_query($get) : '');
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_GET  = $get;
    $_POST = $post !== [] ? $post + [CSRF_TOKEN_NAME => $tok] : [];
    register_shutdown_function(static function (): void {
        $err = error_get_last();
        echo "\n@@META@@" . json_encode(['http' => http_response_code() ?: 200,
            'err' => $err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true) ? $err['message'] : null]);
    });
    try {
        require $root . '/admin/scan.php';
    } catch (Throwable $e) {
        http_response_code(500);
        echo "\nUNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
    }
    exit(0);
}

/* ----------------------------------------------------------------- suite */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!defined('DB_NAME') || !str_contains((string) DB_NAME, 'test') || (defined('APP_ENV') && APP_ENV === 'production')) {
    echo "  SKIP  not a test database\n0 passed, 0 failed\n";
    exit(0);
}
require_once INCLUDE_PATH . '/scangate.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/booking.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 400) : '') . "\n"; }
}

/** Run admin/scan.php once. @return array{html:string, http:int, err:?string, tone:?string, head:string} */
function page(array $post, array $get, array $who): array {
    $b64 = static fn(array $a): string => base64_encode((string) json_encode($a));
    $ini = dirname(__DIR__) . '/.claude/php-dev.ini';
    $cmd = escapeshellarg(PHP_BINARY) . (is_file($ini) ? ' -c ' . escapeshellarg($ini) : '') . ' -d extension=php_sodium.dll '
        . escapeshellarg(__FILE__) . ' --run ' . $b64($post) . ' ' . $b64($get) . ' ' . $b64($who);
    $out = (string) shell_exec($cmd . ' 2>&1');
    $meta = ['http' => 0, 'err' => 'no meta'];
    if (($p = strrpos($out, '@@META@@')) !== false) {
        $meta = json_decode(substr($out, $p + 8), true) ?: $meta;
        $out = substr($out, 0, $p);
    }
    $tone = preg_match('/id="scRes"[^>]*data-tone="([a-z]*)"/', $out, $m) === 1 ? $m[1] : null;
    $head = preg_match('~<h2 id="scResH">(.*?)</h2>~s', $out, $h) === 1 ? html_entity_decode($h[1], ENT_QUOTES, 'UTF-8') : '';
    return ['html' => $out, 'http' => (int) $meta['http'], 'err' => $meta['err'], 'tone' => $tone, 'head' => $head];
}

echo "\n=== ag1 admin/scan.php == ScanGate ===\n\n";
$maxNote = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM notifications', [], 0);
register_shutdown_function(static function () use ($maxNote): void {
    try { Database::run("DELETE FROM notifications WHERE id > :m AND audience = 'admin'", ['m' => $maxNote]); } catch (Throwable $e) {}
});

$bk = Database::fetch("SELECT b.id, b.pnr, b.sold_by_admin_id FROM bookings b JOIN tickets t ON t.booking_id = b.id
                        WHERE b.status = 'confirmed' AND t.is_void = 0 AND t.scan_count = 0 AND t.scanned_at IS NULL AND b.pnr LIKE 'SHG-%'
                        ORDER BY b.id DESC LIMIT 1");
$sa = Database::fetch("SELECT id, username, full_name, role FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1");
if ($bk === null || $sa === null) {
    echo "  SKIP  no unscanned confirmed SHG- booking / superadmin in this test database\n0 passed, 0 failed\n";
    exit(0);
}
$pnr = (string) $bk['pnr'];
$bid = (int) $bk['id'];
$super = ['id' => (int) $sa['id'], 'username' => (string) $sa['username'], 'full_name' => 'ag1 scan test', 'role' => 'superadmin'];
$detail = BookingService::detail($pnr);
check("test booking $pnr found by BookingService::detail", $detail !== null);

$expectFor = static function (?string $state) use ($detail): array {
    $c = ScanGate::check((array) $detail, 0, $state);
    $head = ScanGate::WORDS[$c['outcome']][0] ?? '';
    if ($c['outcome'] === 'cod') {
        $head = 'COLLECT ' . inr($c['cash']) . ' CASH · नगद लिनुहोस्';
    }
    return [$c['tone'], $head, $c['outcome']];
};

/* GET ?pnr= (typed) */
[$tone, $head, $oc] = $expectFor(null);
$r = page([], ['pnr' => $pnr], $super);
check("GET ?pnr= renders (200, no fatal)", $r['http'] === 200 && $r['err'] === null, (string) $r['err'] . ' ' . mb_substr($r['html'], -300));
check("GET ?pnr= verdict = ScanGate::check(null): $oc / $tone", $r['tone'] === $tone && $r['head'] === $head, "page: {$r['tone']} / {$r['head']}");
check('… the overlay shows the codes block only when the tone is not red', str_contains($r['html'], '<div class="codes">') === ($tone !== 'red'));

/* POST qr = the bare PNR (the app's unsigned on-screen QR) */
[$tone, $head, $oc] = $expectFor('unsigned');
$r = page(['qr' => $pnr], [], $super);
check("POST qr=<PNR> (unsigned) verdict = ScanGate::check('unsigned'): $oc / $tone", $r['http'] === 200 && $r['tone'] === $tone && $r['head'] === $head, "page: {$r['tone']} / {$r['head']} " . (string) $r['err']);
check('… ScanGate::classify reads it the same way (unsigned)', ScanGate::classify($pnr) === [$pnr, 'unsigned']);

/* POST qr = the signed barcode text */
$code = Ticket::scanCode($bid, Ticket::securityCodeFor($bid));
[$tone, $head, $oc] = $expectFor('signed');
$r = page(['qr' => $code], [], $super);
check("POST qr=<signed barcode> verdict = ScanGate::check('signed'): $oc / $tone", $r['http'] === 200 && $r['tone'] === $tone && $r['head'] === $head, "page: {$r['tone']} / {$r['head']}");
check('… ScanGate::classify reads it as signed', ScanGate::classify($code) === [$pnr, 'signed']);

/* forged / foreign */
$r = page(['qr' => 'SHG' . $bid . '-AAAAAA'], [], $super);
check('POST qr=<forged barcode> -> red, ' . ScanGate::WORDS['forged'][0], $r['tone'] === 'red' && $r['head'] === ScanGate::WORDS['forged'][0], "page: {$r['tone']} / {$r['head']}");
check('… ScanGate::classify says forged', ScanGate::classify('SHG' . $bid . '-AAAAAA')[1] === 'forged');
$r = page(['qr' => 'https://example.com/not-a-ticket'], [], $super);
check('POST qr=<foreign> -> red, ' . ScanGate::WORDS['foreign'][0], $r['tone'] === 'red' && $r['head'] === ScanGate::WORDS['foreign'][0], "page: {$r['tone']} / {$r['head']}");
check('… ScanGate::classify says foreign', ScanGate::classify('https://example.com/not-a-ticket') === ['', 'foreign']);

/* the rules themselves, pinned in plain words (not only "page == ScanGate"): a change to either shows here */
$dates = array_map(static fn($l) => (string) ($l['travel_date'] ?? ''), (array) ($detail['legs'] ?? []));
$onDay = array_intersect($dates, [date('Y-m-d'), date('Y-m-d', strtotime('-1 day'))]) !== [];
if (!$onDay && (string) ($detail['payment']['status'] ?? '') !== 'cod_pending') {
    $r = page([], ['pnr' => $pnr], $super);
    check('pinned: a confirmed ticket for another day -> amber "WRONG DATE · अर्को दिन"', $r['tone'] === 'amber' && $r['head'] === 'WRONG DATE · अर्को दिन', "page: {$r['tone']} / {$r['head']}");
}
$cx = Database::fetch("SELECT pnr FROM bookings WHERE status = 'cancelled' AND pnr LIKE 'SHG-%' ORDER BY id DESC LIMIT 1");
if ($cx !== null) {
    $cd = BookingService::detail((string) $cx['pnr']);
    $r = page([], ['pnr' => (string) $cx['pnr']], $super);
    $c = $cd !== null ? ScanGate::check($cd, 0, null) : ['tone' => '', 'outcome' => ''];
    check('pinned: a cancelled booking -> red "CANCELLED · रद्द" on the page and in ScanGate', $r['tone'] === 'red' && $r['head'] === 'CANCELLED · रद्द'
        && $c['tone'] === 'red' && $c['outcome'] === 'cancelled', "page: {$r['tone']} / {$r['head']}");
    check('… a red verdict: no codes block in the overlay', !str_contains($r['html'], '<div class="codes">'));
}

/* an agent typing someone else's PNR: no verdict */
$ag = Database::fetch("SELECT id, username, full_name, role FROM admins WHERE role = 'agent' AND is_active = 1 AND id <> :s ORDER BY id LIMIT 1",
    ['s' => (int) ($bk['sold_by_admin_id'] ?? 0)]);
if ($ag !== null) {
    $r = page([], ['pnr' => $pnr], ['id' => (int) $ag['id'], 'username' => (string) $ag['username'], 'full_name' => 'ag1 scan agent', 'role' => 'agent']);
    check('agent types another seller\'s PNR -> no verdict, the "own sales only" note', $r['http'] === 200 && $r['tone'] === null
        && str_contains($r['html'], 'Agents check tickets they sold'), "http {$r['http']} tone " . var_export($r['tone'], true) . ' ' . (string) $r['err']);
} else {
    echo "  (no other agent row: agent case skipped)\n";
}

$after = Database::fetch('SELECT scan_count, scanned_at FROM tickets WHERE booking_id = :b', ['b' => $bid]);
check('the booking was only checked, never boarded', $after !== null && (int) $after['scan_count'] === 0 && $after['scanned_at'] === null);

echo "\nPASSED: $PASS  FAILED: $FAIL\n";
exit($FAIL === 0 ? 0 : 1);
