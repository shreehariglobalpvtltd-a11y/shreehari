<?php
/**
 * tests/icl1-paylab-live-test.php - the Pay Lab with PRODUCTION keys, against a pretend bank (icl1, 24 Dec 2026).
 * A real ₹1 starts only after a yes, and a paid answer shaped like the real bank's (unsigned oth_charge) is accepted.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
$ROOT = dirname(__DIR__);

if (($argv[1] ?? '') === '--page') {
    $cfg = json_decode((string) base64_decode((string) $argv[2]), true) ?: [];
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = '203.0.113.' . random_int(10, 250);
    $_SERVER['REQUEST_METHOD'] = $cfg['post'] ? 'POST' : 'GET';
    $_SERVER['SCRIPT_NAME'] = $_SERVER['REQUEST_URI'] = '/admin/pay-lab.php';
    define('SHG_APP', true);
    require_once $ROOT . '/includes/bootstrap.php';
    $a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => (int) $cfg['admin']]);
    if ($a === null) { exit(2); }
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) ($a['full_name'] ?? ''),
        'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time()];
    $_POST = $cfg['post'] ? $cfg['post'] + [CSRF_TOKEN_NAME => Security::csrfToken()] : [];
    require $ROOT . '/admin/pay-lab.php';
    exit(0);
}

define('SHG_APP', true);
require_once $ROOT . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/payintents.php';
require_once __DIR__ . '/pg-fakebank-lib.php';

$pass = 0; $fail = 0;
$check = static function (string $n, bool $ok, string $d = '') use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    echo '  ' . ($ok ? 'PASS' : 'FAIL') . '  ' . $n . ($ok || $d === '' ? '' : '  -> ' . mb_substr($d, 0, 300)) . "\n";
};
$why = FakeBank::install($ROOT);
if ($why !== '') { echo '  SKIP  ' . $why . "\n"; exit(0); }
$admin = (int) Database::scalar("SELECT id FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1", [], 0);
if ($admin === 0) { echo "  SKIP  no super admin in shari_test\n"; exit(0); }
Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'paylab%'");
$page = static function (array $post) use ($admin): string {
    $cmd = [PHP_BINARY];
    if (php_ini_loaded_file()) { array_push($cmd, '-c', php_ini_loaded_file()); }
    foreach (['sodium', 'intl'] as $x) {
        if (DIRECTORY_SEPARATOR === '\\' && extension_loaded($x)) { array_push($cmd, '-d', 'extension=php_' . $x . '.dll'); }
    }
    array_push($cmd, __FILE__, '--page', base64_encode((string) json_encode(['admin' => $admin, 'post' => $post])));
    $p = proc_open($cmd, [1 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
    $o = (string) stream_get_contents($pipes[1]); fclose($pipes[1]); proc_close($p);
    return $o;
};
$json = static function (array $post) use ($page): array {
    $o = $page($post);
    return json_decode(substr($o, (int) strpos($o, '{"ok"')), true) ?: ['raw' => $o];
};

FakeBank::env('production');
$html = $page([]);
$check('production page: both ₹1 keys, marked real money', str_contains($html, 'id="plUpi"') && str_contains($html, 'id="plSale"') && str_contains($html, 'REAL MONEY') && str_contains($html, 'var UAT = false'), $html);
foreach (['sale', 'upi'] as $k) {
    $n = (int) Database::scalar('SELECT COUNT(*) FROM pay_intents', [], 0);
    $r = $json(['ajax' => $k]);
    $check("production $k without a yes: refused, nothing written", ($r['ok'] ?? null) === false && str_contains((string) ($r['error'] ?? ''), 'confirm first')
        && $n === (int) Database::scalar('SELECT COUNT(*) FROM pay_intents', [], 0), (string) json_encode($r));
}
$r = $json(['ajax' => 'sale', 'real' => '1']);
$ref = (string) ($r['ref'] ?? '');
$check('production sale after a yes: the bank page opens', ($r['ok'] ?? null) === true && str_starts_with((string) ($r['url'] ?? ''), 'https://pgpay.icicibank.com/'), (string) json_encode($r));
$check('who started it is on record', $ref !== '' && (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'paylab.real_test' AND entity_id = :r", ['r' => $ref], 0) === 1);
FakeBank::answer($ref, 'SUC', '1.00');
$r = $json(['ajax' => 'status', 'ref' => $ref]);
$check('paid answer with the unsigned service charge: success', ($r['state'] ?? '') === 'success' && ($r['signed'] ?? null) === true, (string) json_encode($r));
$check('the page then shows a confirmed real payment', str_contains($page([]), 'last real payment confirmed'));
$src = (string) file_get_contents($ROOT . '/payment/icici_booking.php');
$check('every bank request names our website (live QR domain check)', str_contains($src, 'CURLOPT_HTTPHEADER     => icici_http_headers($contentType)')
    && str_contains($src, "'Origin: ' . $" . 'site') && str_contains($src, "'Referer: ' . $" . 'site'));
FakeBank::env('uat');
$check('UAT: no yes needed', ($json(['ajax' => 'sale'])['ok'] ?? null) === true);
$was = [Settings::getString('icici_prod_mid', ''), Settings::getString('icici_prod_agg', '')];
$row = static fn(string $k): string => (string) Database::scalar('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k], '');
Settings::set('icici_prod_agg', '100000000000001', 'string', 'payments');
$html = $page(['act' => 'prod_keys', 'icici_prod_agg' => 'someone.long@example.com']);
$check('an autofilled e-mail never replaces the Aggregator ID', $row('icici_prod_agg') === '100000000000001' && str_contains($html, 'nothing saved'));
$page(['act' => 'prod_keys', 'icici_prod_mid' => '100000000000003', 'icici_prod_agg' => '100000000000002']);
$check("the bank's numbers are saved", $row('icici_prod_agg') === '100000000000002' && $row('icici_prod_mid') === '100000000000003');
$check('Chrome is told not to fill the key box', str_contains($html, 'name="icici_prod_key" autocomplete="new-password"'));
Settings::set('icici_prod_mid', $was[0], 'string', 'payments');
Settings::set('icici_prod_agg', $was[1], 'string', 'payments');
Database::query("DELETE FROM pay_intents WHERE ref LIKE 'SHL%'");
echo "\n  $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
