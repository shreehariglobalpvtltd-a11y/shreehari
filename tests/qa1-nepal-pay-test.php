<?php
/**
 * =====================================================================
 *  qa1-nepal-pay-test.php — the Nepal pay path after the owner's real
 *  Fonepay merchant QR became the NP default (qa1, 30 Nov 2026), and the
 *  AiSensy ticket bookkeeping fixes.
 *
 *   A  PayQr::isNepalSale (sale decides, not the phone) / nprDue / remarksNote /
 *      nepalPayFor (Fonepay row -> kind, payee, file, रू) / payeeTypeable
 *   B  pay-image.php for a Nepal sale = PayImageNp (the Nepal QR, रू, PNR remarks)
 *   C  Notify::bookingPlaced: a Nepal NPR sale gets NO "UPI: …" / India QR words,
 *      "Fonepay QR: रू 3,520", "Remarks मा <PNR>", the button "Pay रू 3,520";
 *      an India sale keeps UPI; a +977 number on an India sale gets the India
 *      eSewa id, never the Nepal terminal
 *   D  ManualQrAdapter (SmartPay / SmartBook): an India sale never gets the Nepal
 *      QR / terminal; a Nepal sale gets the Fonepay row with its own kind
 *   E  pay.php (child process): a Nepal sale prints the Fonepay box BEFORE the
 *      ₹ amount + UPI apps, "Paid by" starts on Fonepay; an India COD sale shows
 *      no Nepal terminal
 *   F  WaQueue::recordSent with the AiSensy via ('ais image template') marks the
 *      row sent (VARCHAR(20), strict mode); WaHealth::markReleased moves the
 *      parking cut-off; the source carries the remaining fixes (SmartBook /
 *      counter wallet word, ticket remarks lines, AiSensy queue log row,
 *      wa-pending / wa-fail-alert ticket rules, smartpay Nepal-first)
 *
 *    php -c .claude/php-dev.ini tests/qa1-nepal-pay-test.php
 *  Rows: PNR SHG-2099-778xx, phones 90000778xx / 98000778xx, QR label "QA1TEST …";
 *  every row, file, setting and kv it touched is restored at the end.
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);

/* ---------- child: pay.php for one PNR ---------- */
if (($argv[1] ?? '') === '--pay') {
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = '203.0.113.' . random_int(10, 250);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = '/pay.php';
    $_SERVER['REQUEST_URI'] = '/pay.php?pnr=' . (string) ($argv[2] ?? '');
    $_GET = ['pnr' => (string) ($argv[2] ?? '')];
    require $ROOT . '/pay.php';   // pay.php defines SHG_APP itself
    exit(0);
}

define('META_ACCESS_TOKEN', 'QA1_TEST_TOKEN');
define('META_PHONE_NUMBER_ID', '555000111000777');
define('META_WABA_ID', '555000111000666');
define('SHG_APP', true);
require_once $ROOT . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/notify.php';
require_once INCLUDE_PATH . '/counterdesk.php';
require_once INCLUDE_PATH . '/payqr.php';
require_once INCLUDE_PATH . '/payadapter.php';
require_once INCLUDE_PATH . '/payimagenp.php';
require_once INCLUDE_PATH . '/waroute.php';
require_once INCLUDE_PATH . '/waqueue.php';
require_once INCLUDE_PATH . '/wahealth.php';
require_once ROOT_PATH . '/whatsapp/api.php';

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 600) : '') . "\n"; }
}

const QA1_PNR_NP = 'SHG-2099-77881';
const QA1_PNR_IN = 'SHG-2099-77882';
const QA1_PNR_X  = 'SHG-2099-77883';
const QA1_PNR_C  = 'SHG-2099-77884';
const QA1_PH_IN  = '9000077811';
const QA1_PH_NP  = '9800077812';
const QA1_TERM   = 'Terminal 2222030022204841';

/* ---------- settings: stored rows restored at the end ---------- */
$keep = [];
function setKeep(string $k, string $v, string $t = 'string'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
    Settings::set($k, $v, $t, 'payments', false);
    Settings::flush();
}
foreach (['nepal_esewa_qr', PayQr::LEGACY_FLAG] as $k) {
    $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]);
}
$kvKeep    = Database::fetchAll("SELECT * FROM kv_store WHERE kscope IN ('wa_health', 'wa_tpl_meta')");
$hadTable  = Database::fetch("SHOW TABLES LIKE 'pay_qr_codes'") !== null;
$tableKeep = $hadTable ? Database::fetchAll('SELECT * FROM pay_qr_codes') : [];
$files = [];
$bookingIds = [];

function qa1_cleanup(): void {
    global $keep, $kvKeep, $hadTable, $tableKeep, $files, $bookingIds;
    unset($GLOBALS['WA_GRAPH_HOOK']);
    WaRoute::$transport = null;
    foreach (Database::fetchAll("SELECT file FROM pay_qr_codes WHERE label LIKE 'QA1TEST%'") as $r) { $files[] = ROOT_PATH . '/' . $r['file']; }
    try { Database::run("DELETE FROM pay_qr_codes WHERE label LIKE 'QA1TEST%'"); } catch (Throwable $e) {}
    if ($hadTable) {
        Database::run('DELETE FROM pay_qr_codes');
        foreach ($tableKeep as $r) { Database::insert('pay_qr_codes', $r); }
    }
    foreach (array_unique($files) as $f) { if (is_file($f)) { @unlink($f); } }
    foreach ($bookingIds as $b) {
        foreach (['message_logs', 'wa_ticket_queue', 'payments', 'pay_events', 'notifications'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => $b]); } catch (Throwable $e) {}
        }
        Database::delete('bookings', 'id = :i', ['i' => $b]);
    }
    foreach ([QA1_PH_IN, QA1_PH_NP] as $ph) {
        Database::run('DELETE FROM message_logs WHERE to_number LIKE :l', ['l' => '%' . $ph . '%']);
        Database::run("DELETE FROM kv_store WHERE kscope = 'wa_inbound' AND kkey LIKE :l", ['l' => '%' . $ph . '%']);
    }
    Database::run("DELETE FROM kv_store WHERE kscope IN ('wa_health', 'wa_tpl_meta')");
    foreach ($kvKeep as $r) { Database::insert('kv_store', $r); }
    foreach ($keep as $k => $row) {
        Database::delete('settings', 'skey = :k', ['k' => $k]);
        if (is_array($row)) { Database::insert('settings', $row); }
    }
    Settings::flush();
    CounterDesk::flush();
    PayQr::reset();
}
set_exception_handler(static function (Throwable $e): void {
    echo "\n  FAIL  UNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
    try { qa1_cleanup(); } catch (Throwable $x) {}
    echo "\n  0 passed, 1 failed\n";
    exit(1);
});

try {
    if (!PayQr::ready()) {
        $sql = (string) file_get_contents($ROOT . '/database/upgrade-2026-11-25-mp4-qr-library.sql');
        $sql = (string) preg_replace('/^--.*$/m', '', $sql);
        foreach (array_filter(array_map('trim', explode(";\n", str_replace("\r\n", "\n", $sql)))) as $stmt) {
            Database::pdo()->exec(rtrim($stmt, ';'));
        }
        PayQr::reset();
    }
    /* the live shape: settings as on live (nepal_esewa_id empty, esewa_id = an India personal id) */
    setKeep('upi_id', 'qa1test.eazypay@icici');
    setKeep('upi_name', 'QA1 Test');
    setKeep('esewa_id', 'qa1india@example.com');
    setKeep('esewa_name', 'QA1 India Person');
    setKeep('nepal_esewa_id', '');
    setKeep('npr_per_inr', '1.6', 'float');
    setKeep('wa_nepal_no_upi_qr_on', '1', 'bool');
    setKeep('whatsapp_driver', 'cloud_api');
    setKeep('wa_policy', 'meta_only');
    setKeep('aisensy_mode', 'off');
    setKeep('wa_meta_templates_on', '1', 'bool');
    setKeep('whatsapp_notify_customer', '1', 'bool');
    setKeep('notify_customer_on_create', '1', 'bool');
    setKeep('sms_notify_customer', '0', 'bool');
    setKeep('wa_pay_cta_on', '1', 'bool');
    setKeep('payment_gateway', '');
    setKeep('wa_global_daily_cap', '0');
    setKeep('pay_nepal_chooser_on', '1', 'bool');
    setKeep('pay_app_chooser_on', '0', 'bool');

    /* the owner's Fonepay merchant QR as the ONLY NP row, the default (a real QR picture) */
    Database::run('DELETE FROM pay_qr_codes');
    PayQr::reset();
    $tmp = sys_get_temp_dir() . '/qa1qr-' . bin2hex(random_bytes(4)) . '.png';
    $payload = '00020101021226350011np.fonepay012122220300222048415204411153035245802NP5925SHREE HARI GLOBAL QA1TEST6009Nepalgunj63041234';
    QrCode::png($payload, $tmp, 6, 4, QrCode::ECC_M);
    $files[] = $tmp;
    $rel = PayQr::storeImageFile($tmp);
    $files[] = ROOT_PATH . '/' . $rel;
    [$fld, $errs] = PayQr::clean(['country' => 'NP', 'kind' => 'fonepay', 'label' => 'QA1TEST Fonepay', 'payee' => QA1_TERM, 'is_active' => '1']);
    $rowId = PayQr::create($fld, $rel, 0, true);
    PayQr::setDefault($rowId);
    check('setup: the Fonepay row is the NP default with its picture', $errs === [] && (int) (PayQr::defaultFor('NP')['id'] ?? 0) === $rowId && PayQr::absPath(PayQr::get($rowId)) !== '');

    $mk = static function (string $pnr, string $phone, string $cc, array $extra = []) use (&$bookingIds): array {
        Database::run('DELETE FROM bookings WHERE pnr = :p', ['p' => $pnr]);
        $id = Database::insert('bookings', $extra + ['pnr' => $pnr, 'contact_phone' => $phone, 'contact_country_code' => $cc,
            'status' => 'pending', 'total_amount' => 2200, 'source' => 'web']);
        $bookingIds[] = (int) $id;
        return Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => (int) $id]) ?? [];
    };
    $np = $mk(QA1_PNR_NP, QA1_PH_NP, '977', ['fx_currency' => 'NPR', 'fx_total' => 3520]);
    $in = $mk(QA1_PNR_IN, QA1_PH_IN, '91');
    $x  = $mk(QA1_PNR_X, QA1_PH_NP, '977');   // a Nepal NUMBER on an India sale

    /* ================= A ================= */
    echo "\n-- A PayQr helpers\n";
    check('A an NPR-frozen sale is a Nepal sale; an India INR sale is not; a +977 number alone is not',
        PayQr::isNepalSale($np) && !PayQr::isNepalSale($in) && !PayQr::isNepalSale($x) && PayQr::isNepalSale(['entity' => 'NP']));
    check('A nprDue: the frozen रू 3,520, scaled when half is still due (1,760); an INR sale x 1.6',
        PayQr::nprDue($np, 2200) === 3520.0 && PayQr::nprDue($np, 1100) === 1760.0 && PayQr::nprDue($in, 2200) === 3520.0);
    $nf = PayQr::nepalPayFor($np, 2200);
    check('A nepalPayFor (Nepal sale): Fonepay, the terminal, the row\'s picture, रू 3,520',
        $nf !== null && $nf['kind'] === 'Fonepay' && $nf['payee'] === QA1_TERM && $nf['file'] !== '' && $nf['npr'] === 3520.0, json_encode($nf));
    check('A nepalPayFor: null for an India sale and for a +977 number on an India sale', PayQr::nepalPayFor($in, 2200) === null && PayQr::nepalPayFor($x, 2200) === null);
    setKeep('wa_nepal_no_upi_qr_on', '0', 'bool');
    check('A wa_nepal_no_upi_qr_on = 0: nepalPayFor is null (the old path)', PayQr::nepalPayFor($np, 2200) === null);
    setKeep('wa_nepal_no_upi_qr_on', '1', 'bool');
    check('A remarksNote names the PNR; a Fonepay terminal is not "typeable", an eSewa id is',
        str_contains(PayQr::remarksNote(QA1_PNR_NP), 'Remarks मा ' . QA1_PNR_NP) && !PayQr::payeeTypeable('Fonepay', QA1_TERM)
        && PayQr::payeeTypeable('eSewa', '9800000001') && !PayQr::payeeTypeable('QR', QA1_TERM));

    /* ================= B ================= */
    echo "\n-- B the Nepal pay picture\n";
    $pngBytes = PayImageNp::render($np, $nf ?? [], 2200, 'S Hari Global QA1');
    $info = @getimagesizefromstring($pngBytes);
    check('B PayImageNp::render: a 900 x 1400 PNG', is_array($info) && $info[0] === 900 && $info[1] === 1400 && ($info['mime'] ?? '') === 'image/png', json_encode($info));
    $psrc = (string) file_get_contents($ROOT . '/pay-image.php');
    check('B pay-image.php sends a Nepal sale to PayImageNp before the UPI QR (and before "UPI not configured")',
        strpos($psrc, 'PayQr::nepalPayFor($booking, $due)') !== false && strpos($psrc, 'PayQr::nepalPayFor($booking, $due)') < strpos($psrc, "exit('UPI not configured')")
        && str_contains($psrc, "SELECT * FROM bookings WHERE pnr = :p"));

    /* ================= C ================= */
    echo "\n-- C Notify::bookingPlaced\n";
    $graph = [];
    $GLOBALS['WA_GRAPH_HOOK'] = static function (string $to, array $body, string $type) use (&$graph): array {
        $graph[] = ['to' => $to, 'type' => $type, 'body' => $body];
        return ['success' => true, 'message_id' => 'wamid.QA1' . count($graph), 'error' => '', 'http' => 200, 'code' => 0];
    };
    $route = [];
    WaRoute::$transport = static function (string $to, string $text, ?string $image) use (&$route): array {
        $route[] = ['to' => $to, 'what' => $text, 'image' => $image];
        return ['success' => true, 'message_id' => 'wamid.QA1R' . count($route), 'error' => ''];
    };
    $openWindow = static fn(string $intl) => Database::run(
        "INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('wa_inbound', :k, :v, 'qa1test') ON DUPLICATE KEY UPDATE kvalue = VALUES(kvalue)",
        ['k' => $intl, 'v' => (string) time()]);
    $cta = static fn(array $g): array => array_values(array_filter($g, static fn($y) => $y['type'] === 'interactive' && (($y['body']['interactive']['type'] ?? '') === 'cta_url')));
    $openWindow('977' . QA1_PH_NP);
    $openWindow('91' . QA1_PH_IN);

    $graph = [];
    Notify::bookingPlaced($np);
    $c = $cta($graph);
    $txt = (string) ($c[0]['body']['interactive']['body']['text'] ?? '');
    $btn = (string) ($c[0]['body']['interactive']['action']['parameters']['display_text'] ?? '');
    check('C Nepal NPR sale: no India UPI words ("UPI: …", "Or scan the QR above")', $txt !== '' && !str_contains($txt, 'UPI:') && !str_contains($txt, 'Or scan the QR above') && !str_contains($txt, 'eazypay'), $txt);
    check('C Nepal NPR sale: "Fonepay QR: रू 3,520" and "Remarks मा <PNR>", the terminal not offered as a wallet id',
        str_contains($txt, 'Fonepay QR: रू 3,520') && str_contains($txt, 'Remarks मा ' . QA1_PNR_NP) && !str_contains($txt, 'Fonepay: ' . QA1_TERM), $txt);
    check('C Nepal NPR sale: the total in रू first, the button "Pay रू 3,520", the pay page link', str_contains($txt, 'जम्मा: रू 3,520') && $btn === 'Pay रू 3,520'
        && str_ends_with((string) ($c[0]['body']['interactive']['action']['parameters']['url'] ?? ''), 'pay.php?pnr=' . QA1_PNR_NP), $btn);

    $graph = [];
    Notify::bookingPlaced($in);
    $txt = (string) ($cta($graph)[0]['body']['interactive']['body']['text'] ?? '');
    check('C India sale: UPI as before, no Nepal terminal', str_contains($txt, 'UPI: qa1test.eazypay@icici') && !str_contains($txt, 'Fonepay') && !str_contains($txt, 'Terminal'), $txt);

    $graph = [];
    Notify::bookingPlaced($x);
    $txt = (string) ($cta($graph)[0]['body']['interactive']['body']['text'] ?? '');
    check('C a +977 number on an India sale: UPI + the India company\'s own eSewa id in रू, never the Nepal company\'s terminal',
        str_contains($txt, 'UPI:') && str_contains($txt, 'eSewa: qa1india@example.com · रू 3,520') && !str_contains($txt, 'Terminal'), $txt);

    /* ================= D ================= */
    echo "\n-- D ManualQrAdapter (SmartPay / SmartBook)\n";
    $sIn = (new ManualQrAdapter())->start($in, 2200);
    check('D India sale: the India eSewa id, words only - no Nepal QR picture, no terminal',
        ($sIn['esewa']['id'] ?? '') === 'qa1india@example.com' && ($sIn['esewa']['qr'] ?? 'x') === '' && ($sIn['esewa']['kind'] ?? '') === 'eSewa', json_encode($sIn['esewa'] ?? null));
    $sNp = (new ManualQrAdapter())->start($np, 2200);
    check('D Nepal sale: the Fonepay row (kind Fonepay, the terminal, its picture inline, रू 3,520)',
        ($sNp['esewa']['kind'] ?? '') === 'Fonepay' && ($sNp['esewa']['id'] ?? '') === QA1_TERM && str_starts_with((string) ($sNp['esewa']['qr'] ?? ''), 'data:image/png;base64,')
        && (float) ($sNp['esewa']['npr'] ?? 0) === 3520.0, json_encode(['k' => $sNp['esewa']['kind'] ?? null, 'id' => $sNp['esewa']['id'] ?? null]));

    /* ================= E ================= */
    echo "\n-- E pay.php\n";
    $php = PHP_BINARY;
    $ini = $ROOT . '/.claude/php-dev.ini';
    $runPay = static function (string $pnr) use ($php, $ini): string {
        $cmd = escapeshellarg($php) . (is_file($ini) ? ' -c ' . escapeshellarg($ini) : '') . ' -d extension=sodium ' . escapeshellarg(__FILE__) . ' --pay ' . escapeshellarg($pnr) . ' 2>&1';
        return (string) shell_exec($cmd);
    };
    Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'pay_%'");
    $h = $runPay(QA1_PNR_NP);
    $iBox = strpos($h, '<h2>🇳🇵 Fonepay</h2>');
    $iAmt = strpos($h, '<div class="amt">');
    $iApp = strpos($h, 'class="apps"');
    check('E Nepal sale: the Fonepay box (picture, रू 3,520, PNR in the remarks) comes BEFORE the ₹ amount and the UPI app buttons',
        $iBox !== false && $iAmt !== false && $iBox < $iAmt && ($iApp === false || $iBox < $iApp) && str_contains($h, 'रू 3,520') && str_contains($h, 'remarks मा ' . QA1_PNR_NP), substr(strip_tags($h), 0, 400));
    check('E Nepal sale: "Paid by" starts on Fonepay', preg_match('~value="esewa" checked> Fonepay~', $h) === 1 && preg_match('~value="upi" checked~', $h) !== 1);
    $cod = $mk(QA1_PNR_C, QA1_PH_IN, '91', ['status' => 'confirmed', 'is_cod' => 1]);
    Database::insert('payments', ['booking_id' => (int) $cod['id'], 'payment_ref' => 'QA1TEST-COD', 'method' => 'cod', 'mode' => 'offline',
        'amount' => 2200.00, 'status' => 'cod_pending']);   // the unsettled money row that opens the pay-at-boarding page
    Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'pay_%'");
    $hc = $runPay(QA1_PNR_C);
    check('E India pay-at-boarding sale: the India eSewa id may show, never the Nepal company\'s Fonepay terminal / QR',
        str_contains($hc, 'qa1india@example.com') && !str_contains($hc, QA1_TERM) && !str_contains($hc, '🇳🇵 Fonepay'), substr(strip_tags($hc), 0, 400));

    /* ================= F ================= */
    echo "\n-- F AiSensy ticket bookkeeping + the rest\n";
    if (WaQueue::ready()) {
        Database::run('DELETE FROM wa_ticket_queue WHERE booking_id = :b', ['b' => (int) $in['id']]);
        $err = '';
        try {
            WaQueue::recordSent((int) $in['id'], QA1_PNR_IN, '91' . QA1_PH_IN, 'customer', 'aisensy image template', 'wamid.QA1AIS');
        } catch (Throwable $e) {
            $err = $e->getMessage();
        }
        $q = Database::fetch('SELECT status, via, wamid FROM wa_ticket_queue WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => (int) $in['id']]) ?? [];
        check('F recordSent with a 22-character via: no error, the row is SENT with its wamid (via cut to 20)',
            $err === '' && ($q['status'] ?? '') === 'sent' && ($q['wamid'] ?? '') === 'wamid.QA1AIS' && mb_strlen((string) ($q['via'] ?? '')) <= 20, $err . ' ' . json_encode($q));
    } else {
        check('F (no wa_ticket_queue table here - skipped)', true);
    }
    $nsrc = (string) file_get_contents($ROOT . '/includes/notify.php');
    check('F the cheaper-AiSensy ticket writes via "ais …" (fits) and logs a failed queue write', str_contains($nsrc, "'customer', 'ais ' . (string) (\$r['how'] ?? '')")
        && str_contains($nsrc, "Logger::warning('ticket queue row not marked sent: '"));
    Database::run("DELETE FROM kv_store WHERE kscope = 'wa_health' AND kkey IN ('fixed_at', 'released_at')");
    $before = WaHealth::parkedAfter();
    WaHealth::markReleased();
    check('F WaHealth::markReleased moves the parking cut-off (parked tickets get one more try) and keeps Meta\'s holds',
        $before === date('Y-m-d H:i:s', 0) && strtotime(WaHealth::parkedAfter()) >= time() - 5 && WaHealth::fixedAt() === 0, $before . ' -> ' . WaHealth::parkedAfter());
    $asrc = (string) file_get_contents($ROOT . '/includes/aisensyauto.php');
    check('F AiSensyAuto: when the plan turns ON it releases the parked tickets and says so in the bell',
        str_contains($asrc, 'WaHealth::markReleased();') && str_contains($asrc, 'रोकिएका (parked) टिकट'));
    $aisrc = (string) file_get_contents($ROOT . '/whatsapp/aisensy.php');
    check('F onBookingConfirmed (queue path) logs the AiSensy ticket in message_logs (purpose aisensy_ticket)',
        preg_match("~WaQueue::onConfirmed\(.*?in_array\(\\\$how, \['image template', 'template'\], true\).*?'purpose'   => 'aisensy_ticket'.*?return;~s", $aisrc) === 1);
    $wp = (string) file_get_contents($ROOT . '/admin/wa-pending.php');
    $fa = (string) file_get_contents($ROOT . '/cron/wa-fail-alert.php');
    check('F wa-pending: the newest TICKET row decides, an AiSensy / hi-queue delivered ticket is not pending',
        str_contains($wp, "m2.purpose IN ('ticket','ticket_update','ticket_resend','ticket_rescue','aisensy_ticket')") && str_contains($wp, "q.status IN ('sent','delivered','read')"));
    check('F wa-fail-alert: a delivered AiSensy / queue ticket and office / agent copies raise no alert',
        str_contains($fa, '$purposeSql . $hasTicketSql') && str_contains($fa, "q.role IN ('customer','alt')") && str_contains($fa, "NOT LIKE 'booking\\_office%'"));
    $sb = (string) file_get_contents($ROOT . '/assets/js/27-smartbook.js');
    $ct = (string) file_get_contents($ROOT . '/assets/js/14-counter.js');
    $ix = (string) file_get_contents($ROOT . '/index.php');
    check('F SmartBook pay sheet + Nepal counter name the QR row\'s wallet (d.esewa.kind / pay.esewaKind), never a fixed "eSewa"',
        str_contains($sb, "var wk = (d.esewa && d.esewa.kind) ? String(d.esewa.kind) : 'eSewa';") && !str_contains($sb, "tabs.push(['esewa', '🇳🇵 eSewa'])")
        && !str_contains($sb, 'alt="eSewa QR"') && str_contains($ct, "esc(pay.esewaKind || 'eSewa')") && str_contains($ix, "PayQr::resolve(['counter_code' => \$deskCode], 'NP',"));
    $tc = (string) file_get_contents($ROOT . '/includes/ticketclean.php');
    $tk = (string) file_get_contents($ROOT . '/includes/ticket.php');
    $co = (string) file_get_contents($ROOT . '/assets/js/07-checkout.js');
    $pj = (string) file_get_contents($ROOT . '/assets/js/11-pdf-ticket.js');
    check('F the ticket PNG card, PDF, web ticket and the app PDF ask for the PNR in the remarks on the Nepal QR',
        str_contains($tc, "\$rmT = 'Remarks मा ' . self::latin(\$pnr)") && str_contains($tk, "'ne' => 'Remarks मा PNR'") && str_contains($tk, "['Remarks: ' . self::latin(")
        && str_contains($co, "Remarks मा ' + esc(b.id)") && str_contains($pj, "'Remarks: ' + b.id"));
    $sp = (string) file_get_contents($ROOT . '/smartpay.php');
    check('F smartpay: a Nepal sale opens on the Fonepay tab with NPR big and method esewa',
        str_contains($sp, '$npFirst = PayQr::isNepalSale($booking);') && str_contains($sp, '<?php if ($hasEsewa && $npFirst): ?><button type="button" class="on" data-pane="esewa"')
        && str_contains($sp, "!\$upiOn && \$hasEsewa ? 'esewa' : 'upi'"));
} finally {
    qa1_cleanup();
}

echo "\n  $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
