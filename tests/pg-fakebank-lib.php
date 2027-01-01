<?php
/**
 * tests/pg-fakebank-lib.php - a pretend ICICI bank for tests that drive the REAL payment pages over HTTP
 * (p1, 14 Dec 2026, P3-1). Not a suite of its own.
 *
 *  - FakeBank::install() writes a THROW-AWAY payment/icici_config.php (test merchant, test key, *.invalid
 *    URLs) and removes it again when the test ends. It REFUSES when a real config is there: nothing here
 *    ever signs with a real key or reaches a real bank.
 *  - what the bank answers is read from a state file on every question, so the php -S children follow the
 *    test: FakeBank::answer($ref, 'SUC'|'REJ'|'PENDING'|'NOTFOUND'|'NONE', $amount) / FakeBank::env('uat').
 *  - FakeBank::serve($n) starts $n independent php -S processes. PHP_CLI_SERVER_WORKERS does nothing on
 *    Windows; two processes make "the return and the advice at the same moment" real everywhere.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

final class FakeBank
{
    public const MERCHANT = 'TESTMERCHANT1';
    private const KEY     = 'local-test-key-not-a-secret';
    private const MARK    = 'LOCAL TEST CONFIG';

    private static string $cfg = '';
    private static string $dir = '';
    private static array $procs = [];
    private static array $state = ['env' => 'production', 'refs' => []];

    /** '' = installed, else why not (a real config is here). */
    public static function install(string $root): string
    {
        $cfg = $root . '/payment/icici_config.php';
        if (is_file($cfg) && !str_contains((string) file_get_contents($cfg), self::MARK)) {
            return 'a real payment/icici_config.php is here - this test never touches it';
        }
        self::$cfg = $cfg;
        self::$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shg-fakebank-' . getmypid();
        @mkdir(self::$dir, 0700, true);
        self::save();
        register_shutdown_function([self::class, 'remove']);
        $code = strtr(<<<'TPL'
<?php
/* LOCAL TEST CONFIG written by tests/pg-fakebank-lib.php - deleted again by the test. Never deployed. */
define('SHG_FAKEBANK_DIR', %DIR%);
function shg_fakebank(): array {
    for ($i = 0; $i < 20; $i++) {                                    /* Windows: the file is away for a moment while it is replaced */
        $j = json_decode((string) @file_get_contents(SHG_FAKEBANK_DIR . '/state.json'), true);
        if (is_array($j)) { return $j; }
        usleep(5000);
    }
    return [];
}
define('ICICI_ENVIRONMENT', (shg_fakebank()['env'] ?? '') === 'production' ? 'production' : 'uat');
define('ICICI_MERCHANT_ID', '%MID%');
define('ICICI_AGGREGATOR_ID', 'TESTAGG1');
define('ICICI_SECRET_KEY', '%KEY%');
define('ICICI_APP_ID', 'test');
define('ICICI_URL_INITIATE_SALE', 'https://pg.test.invalid/initiateSale');
define('ICICI_URL_COMMAND', 'https://pg.test.invalid/command');
define('ICICI_URL_GENERATE_QR', 'https://pg.test.invalid/generateQR');
define('SITE_BASE_URL', 'http://localhost');
define('PAYMENT_RETURN_URL', SITE_BASE_URL . '/payment/payment_return.php');
define('PAYMENT_WEBHOOK_URL', SITE_BASE_URL . '/payment/payment_webhook.php');
function icici_generate_secure_hash(array $d): string {
    unset($d['secureHash']); $k = array_keys($d); sort($k, SORT_STRING); $t = '';
    foreach ($k as $x) { $t .= (string) $d[$x]; }
    return hash_hmac('sha256', $t, ICICI_SECRET_KEY);
}
function icici_log(string $c, array $d): void { }
/* the Status Check */
function icici_test_transport(string $url, string $body, string $type): ?string {
    @file_put_contents(SHG_FAKEBANK_DIR . '/asked.txt', "x\n", FILE_APPEND | LOCK_EX);
    /* icl1: the Pay Lab's own ₹1 Initiate Sale goes through here */
    if (str_contains($url, 'initiateSale')) {
        return (string) json_encode(['responseCode' => 'R1000', 'redirectURI' => 'https://pgpay.icicibank.com/pg/showPayPage', 'tranCtx' => 'ctx']);
    }
    if (str_contains($url, 'generateQR')) {
        parse_str($body, $q);
        return (string) json_encode(['respHeader' => ['returnCode' => '200'], 'respBody' => ['merchantRefNo' => (string) ($q['merchantRefNo'] ?? ''), 'upiQR' => 'upi://pay?pa=test@icici&pn=SHG&mc=4131&tr=' . ($q['merchantRefNo'] ?? '') . '&am=' . ($q['amount'] ?? '') . '&cu=INR', 'expiry' => '1440']]);
    }
    $ref = (string) ((json_decode($body, true) ?: [])['originalTxnNo'] ?? '');
    $a   = shg_fakebank()['refs'][$ref] ?? ['mode' => 'NOTFOUND'];
    if ($a['mode'] === 'NONE') { return null; }
    $r = ['merchantId' => ICICI_MERCHANT_ID, 'merchantTxnNo' => $ref] + match ($a['mode']) {
        'SUC'     => ['responseCode' => '000', 'txnResponseCode' => '0000', 'txnStatus' => 'SUC', 'txnID' => 'T' . substr(md5($ref), 0, 10), 'paymentMode' => 'CARD']
                     + ((string) $a['amount'] !== '' ? ['amount' => (string) $a['amount']] : []),
        'REJ'     => ['responseCode' => '000', 'txnStatus' => 'REJ', 'txnResponseCode' => '039', 'txnRespDescription' => 'Rejected'],
        'PENDING' => ['responseCode' => '000', 'txnStatus' => 'RE', 'txnResponseCode' => 'P0030', 'txnRespDescription' => 'in process'],
        default   => ['responseCode' => 'P0039', 'respDescription' => 'REQUEST_NOT_FOUND'],
    };
    $r['secureHash'] = icici_generate_secure_hash($r);
    /* icl1: the real bank adds its service charge to a PAID reply but leaves it out of the signature (UAT, 24 Dec 2026) */
    if ($a['mode'] === 'SUC') { $r['oth_charge'] = '0.03'; }
    return (string) json_encode($r);
}
/* Initiate Sale: keeps what WE asked the bank to charge */
function icici_api_post(string $url, array $data): ?array {
    @file_put_contents(SHG_FAKEBANK_DIR . '/sales.txt', json_encode($data) . "\n", FILE_APPEND | LOCK_EX);
    return ['responseCode' => 'R1000', 'redirectURI' => 'https://pgpayuat.icici.bank.in/pg/showPayPage', 'tranCtx' => 'ctx'];
}
TPL, ['%DIR%' => var_export(self::$dir, true), '%MID%' => self::MERCHANT, '%KEY%' => self::KEY]);
        file_put_contents(self::$cfg, $code);
        return '';
    }

    public static function answer(string $ref, string $mode, string $amount = ''): void
    {
        self::$state['refs'][$ref] = ['mode' => $mode, 'amount' => $amount];
        self::save();
    }

    public static function env(string $env): void
    {
        self::$state['env'] = $env;
        self::save();
    }

    private static function save(): void
    {
        $f = self::$dir . '/state.json';
        file_put_contents($f . '.tmp', (string) json_encode(self::$state));
        rename($f . '.tmp', $f);
    }

    /** How many times the bank was asked so far (Status Check). */
    public static function asked(): int
    {
        clearstatcache();
        return is_file(self::$dir . '/asked.txt') ? count(file(self::$dir . '/asked.txt') ?: []) : 0;
    }

    /** @return list<array<string,mixed>> every Initiate Sale the bank received */
    public static function sales(): array
    {
        $out = [];
        foreach (is_file(self::$dir . '/sales.txt') ? (file(self::$dir . '/sales.txt') ?: []) : [] as $l) { $out[] = json_decode($l, true) ?: []; }
        return $out;
    }

    /** A message signed the way the bank signs (the return POST / the Payment Advice). */
    public static function sign(array $d): array
    {
        unset($d['secureHash']);
        $k = array_keys($d); sort($k, SORT_STRING); $t = '';
        foreach ($k as $x) { $t .= (string) $d[$x]; }
        return $d + ['secureHash' => hash_hmac('sha256', $t, self::KEY)];
    }

    /** @return list<string> base URLs of $n separate servers; [] when one did not start */
    public static function serve(string $root, int $n = 2): array
    {
        $bases = [];
        $ini = php_ini_loaded_file();
        for ($i = 0; $i < $n; $i++) {
            $s = stream_socket_server('tcp://127.0.0.1:0');
            $port = (int) substr((string) strrchr((string) stream_socket_get_name($s, false), ':'), 1);
            fclose($s);
            $cmd = array_merge([PHP_BINARY], $ini ? ['-c', $ini] : []);
            foreach (['sodium', 'intl'] as $x) {
                if (DIRECTORY_SEPARATOR === '\\' && extension_loaded($x)) { array_push($cmd, '-d', 'extension=php_' . $x . '.dll'); }
            }
            array_push($cmd, '-d', 'display_errors=0', '-d', 'display_startup_errors=0', '-S', '127.0.0.1:' . $port, '-t', $root);
            $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
            $log  = self::$dir . '/server-' . $i . '.log';
            $p = proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $root, null, ['bypass_shell' => true]);
            if (is_resource($p)) { self::$procs[] = $p; }
            for ($t = 0; $t < 60; $t++) {
                $c = @fsockopen('127.0.0.1', $port, $e, $m, 0.5);
                if ($c) { fclose($c); $bases[] = 'http://127.0.0.1:' . $port; break; }
                usleep(250000);
            }
        }
        return count($bases) === $n ? $bases : [];
    }

    /** The servers' logs (a fatal on a payment page shows here). */
    public static function serverLog(): string
    {
        $o = '';
        foreach (glob(self::$dir . '/server-*.log') ?: [] as $f) { $o .= (string) file_get_contents($f); }
        return $o;
    }

    public static function remove(): void
    {
        foreach (self::$procs as $p) { if (is_resource($p)) { proc_terminate($p); proc_close($p); } }
        self::$procs = [];
        if (self::$cfg !== '' && is_file(self::$cfg) && str_contains((string) file_get_contents(self::$cfg), self::MARK)) { @unlink(self::$cfg); }
        self::$cfg = '';
        if (self::$dir !== '') { foreach (glob(self::$dir . '/*') ?: [] as $f) { @unlink($f); } @rmdir(self::$dir); }
        @unlink(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shg-icici-rest');
    }
}
