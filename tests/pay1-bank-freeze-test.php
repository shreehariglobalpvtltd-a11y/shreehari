<?php
/**
 * =====================================================================
 *  pay1-bank-freeze-test.php — the bank freeze of the one payment page
 *  (pay1, 30 Nov 2026). Owner: "bank payment ma asar na paros".
 *
 *   A  every bank file is byte for byte the base of pay1 (c3a3977c = pg2 +
 *      live bank2): its git blob id is pinned here, so ANY edit to one of
 *      them fails this suite loudly (payment/*, bankapi, paycredits,
 *      bankmail*, agentdeposits, payqr, payadapter, api/payment.php,
 *      api/paylive.php, admin/agent-deposits.php); no new file in payment/
 *      (icici_config.php is live-only and ignored)
 *   B  includes/paysheet.php differs from the base ONLY by the optional
 *      appLink fallback argument: undoing that one change gives the base
 *      blob back
 *   C  ManualQrAdapter::start (the QR / upi link every page shows) gives
 *      exactly upiLink(upi_id, upi_name, due, PNR) - BankApi::upiUri while
 *      the bank API is live - and the Nepal box of the sale, as before
 *   D  (git on PATH) `git diff --quiet c3a3977c -- <bank files>`
 *
 *    php -c .claude/php-dev.ini tests/pay1-bank-freeze-test.php
 *  A later, deliberate bank change (with the owner's OK) updates the pins
 *  here in the same commit.
 *  fp1 (1 Dec 2026) is one: includes/paycredits.php, bankmail.php and
 *  bankmailaccounts.php carry their fp1 blob ids (PAY1_REPINNED) - the
 *  Fonepay Gmail alerts; payment/* (ICICI) and the rest stay the base's.
 *  dup1 (2 Dec 2026) is another: api/payment.php refuses a UTR already on
 *  another booking (as pay.php does) - also in PAY1_REPINNED.
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/payadapter.php';
require_once INCLUDE_PATH . '/payqr.php';
if (is_file(INCLUDE_PATH . '/bankapi.php')) { require_once INCLUDE_PATH . '/bankapi.php'; }

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 500) : '') . "\n"; }
}
$ROOT = dirname(__DIR__);
$blob = static fn(string $bytes): string => sha1('blob ' . strlen($bytes) . "\0" . $bytes);

const PAY1_BASE = 'c3a3977c';
/** git blob ids at the base (git rev-parse c3a3977c:<path>) */
const PAY1_FROZEN = [
    'payment/bank-webhook.php'          => '6ea5d036ee4039718dca6aa49b2cff0b7d3dd96b',
    'payment/check_payment_status.php'  => '495866a1aac451699345185629dfbcaf93092b30',
    'payment/icici_booking.php'         => '48d4e8689f4df774986a6b0b5b832b534b739706',   // icl1 + icl3 (24 Dec), adv2 (25 Dec), ic1 (31 Dec 2026) - see PAY1_REPINNED
    'payment/initiate_payment.php'      => '5ef83d824f7b230d9f9cbba486e912be6092a1fa',   // ic1 (31 Dec 2026)
    'payment/bank_go.php'               => '3f125a08d5fd1c75848d391d3d44aa1671272d97',   // ic1: new
    'payment/payment_return.php'        => '2d2eac85bf29f547adcedc301e7111b0335c8b61',
    'payment/payment_webhook.php'       => '719fb13d99bf7caf1ac8017ca81d7614f302b840',
    'payment/test_sandbox.php'          => 'd5d63509c8827935b8be7fddeb2d95ce91accac4',
    'includes/bankapi.php'              => '858d11a38da4ba0a7af81738025f96146e22840c',
    'includes/paycredits.php'           => '65903fabce42f68d327c6b2eaa2da008dd393e65',
    'includes/bankmail.php'             => '7f4e6d6fc70a193d1e42294ec81cade0d688bf75',
    'includes/bankmailaccounts.php'     => '8214f7aa73d780b69c8518b350f2bf44763a9a8f',
    'includes/agentdeposits.php'        => '099cb029d60ed5549ecf784c0a4adba92bac1a2b',
    'includes/payqr.php'                => '62bc872d6ac22fb9d5180c9272cb6350cd9fb8ce',
    'includes/payadapter.php'           => 'e49acd1d25518a9a042db758dfc76ef05d8b6d69',   // adv1 (20 Dec), ic1 (31 Dec 2026) - see PAY1_REPINNED
    'api/payment.php'                   => '388d1f515dab8cd873a0199b921b854e2105912d',
    'api/paylive.php'                   => '9c3012d25d939c2c01bac41fd5029f49049e44b3',
    'admin/agent-deposits.php'          => 'f01883bfec13354578a7681cea8fe802f6ca4f9f',
];
const PAY1_PAYSHEET_BASE = '1f7a633e92d2b4ff57bf4bf5b888144d2b3bfa0e';
/**
 * fp1 (1 Dec 2026) - a DELIBERATE bank change, asked for and confirmed by the owner ("yei gmail ma aunx payment
 * notification ... tyo watcher auto accept system chalos", then "हो, live गर"): Fonepay Gmail alerts (To: this Gmail
 * inside a DKIM signature covering To:), the customer's own RRN claim naming the booking, the 10-minute settle wait
 * and the counter-sale / other-spelling / agent-deposit guards. These three files are pinned to their fp1 bytes
 * (above); every OTHER bank file is still the base's, byte for byte (section D diffs only those).
 */
/**
 * dup1 (2 Dec 2026, pay1 item 10, owner "aru kam ni k k xa ... gardai jau"): api/payment.php refuses a UTR already
 * on another booking before anything is stored - the same WaPayProof::utrUsedElsewhere check pay.php runs. Only the
 * customer's typed-proof path changes; no bank / ICICI / credit file is touched.
 */
/**
 * adv1 (20 Dec 2026, owner: "100 + advance payment bala seat reserved hune system", then on the plan that named the
 * three pay files "हो, दुवै गर"): PaymentAdapters::due() asks a PENDING booking that chose an advance for the advance
 * only (AdvancePay::dueNow). Every other booking: total − verified, as before. Base blob e84bb4f8ca7a8c406aa0f23881f854514965ecfd.
 */
/**
 * icl3 (24 Dec 2026, owner: "1 rs upi check garum"): icici_http_headers() names our website on every bank request;
 * without it the live Generate QR answers 101 "Domain validation fail".
 * icl1 (24 Dec 2026, owner: "yo api hamro app ma jordeu ... fix gardeu", live MID released): icici_verify_response_hash()
 * also accepts the bank's paid reply, which carries oth_charge outside its own signature. Without it no real payment
 * could ever be confirmed. Nothing else in the file changed. Base blob e3f1432fd06fd714bff937f58f6cd697d2d87998.
 */
/**
 * adv2 (25 Dec 2026, owner: "advance 500 rupiya rakhera pani ... ICICI", then on the question that named this locked
 * file "Live gara"): icici_amount_for() is the advance when a pending booking chose one (AdvancePay::askNow), and a
 * repeated bank message finds the payment row by its own reference. A booking with no advance is charged its fare as
 * before. Base blob f40af13b38f31c2fbd1eb0fb1bc61de2a930abc1.
 */
/**
 * ic1 (31 Dec 2026, owner: "icic banking le kam gareko xa ki nai ramor sita fix gara"): the bank's page refuses a visit
 * that does not come from www.shreehariglobal.in, so the browser goes to it from a page of ours (icici_bank_hop,
 * payment/bank_go.php) and .network is brought there first; a Pay Lab ₹1 is also recorded on the way back; the button
 * names UPI while Instant UPI is off. What is charged, what counts as paid and who confirms are unchanged. Before:
 * icici_booking 78de73e9ccd4c5ef4463983fc0da39531d5c48cc, initiate_payment 8b156375c36efd9e377204dc3cabbc0268ac200e,
 * payadapter bcd3bc6f84bfced48e3a73d145d1a39a5ac6fe3e.
 */
/**
 * qh1 (1 Jan 2027, owner: "qr code ko time extend rakhdeu 1 hour rakhdeu ... live ni gardeu"): a bank QR may be paid for an
 * hour instead of 15 minutes (PayIntents::QR_SECONDS) and the seat is kept as long. What is charged, what counts as paid
 * and who confirms are unchanged. Before: icici_booking 427b7ec1b769983b8e07e240ad2fbb8e36546f26, paylive
 * 1ff1826ad16b6dab72b41a912eb302f3ce55ebcd.
 */
const PAY1_REPINNED = ['api/paylive.php', 'payment/initiate_payment.php', 'payment/bank_go.php', 'payment/icici_booking.php', 'includes/paycredits.php', 'includes/bankmail.php', 'includes/bankmailaccounts.php', 'api/payment.php', 'includes/payadapter.php'];

echo "\n-- A. the bank files are the base's, byte for byte --\n";
$bad = [];
foreach (PAY1_FROZEN as $f => $want) {
    $p = $ROOT . '/' . $f;
    if (!is_file($p)) { $bad[] = "$f missing"; continue; }
    $got = $blob((string) file_get_contents($p));
    if ($got !== $want) { $bad[] = "$f changed ($got)"; }
}
check('A ' . count(PAY1_FROZEN) . ' bank files pinned: ' . (count(PAY1_FROZEN) - count(PAY1_REPINNED)) . ' unchanged since ' . PAY1_BASE . ', ' . count(PAY1_REPINNED) . ' at their fp1 / dup1 bytes (1-2 Dec 2026)', $bad === [], implode(' | ', $bad));
$bm = array_map(static fn($p) => 'includes/' . basename($p), glob($ROOT . '/includes/bankmail*.php') ?: []);
check('A no new includes/bankmail*.php beside the pinned two', array_diff($bm, array_keys(PAY1_FROZEN)) === [], implode(', ', array_diff($bm, array_keys(PAY1_FROZEN))));
$pm = array_map(static fn($p) => 'payment/' . basename($p), glob($ROOT . '/payment/*.php') ?: []);
$extra = array_values(array_diff($pm, array_keys(PAY1_FROZEN), ['payment/icici_config.php']));
check('A no new file in payment/ (icici_config.php is live-only)', $extra === [], implode(', ', $extra));

echo "\n-- B. paysheet.php: only the optional appLink argument --\n";
$ps = (string) file_get_contents($ROOT . '/includes/paysheet.php');
$undo = str_replace([
    "  function appLink(upi, app, fb) {\n    var q = upi.slice(upi.indexOf('?') + 1), a = APPS[app];\n    fb = fb || 'upi';   /* pay1: 'mupi' = a manual app button's way back (never starts Instant UPI) */\n",
    "replace(new RegExp('([?&])' + fb + '=[^&]*(&|$)'), function",
    "(u.indexOf('?') < 0 ? '?' : '&') + fb + '=' + app) + ';end';",
], [
    "  function appLink(upi, app) {\n    var q = upi.slice(upi.indexOf('?') + 1), a = APPS[app];\n",
    "replace(/([?&])upi=[^&]*(&|$)/, function",
    "(u.indexOf('?') < 0 ? '?' : '&') + 'upi=' + app) + ';end';",
], $ps);
check('B undoing the appLink fallback argument gives the base paysheet.php back', $blob($undo) === PAY1_PAYSHEET_BASE, $blob($undo));
check('B appLink(u, app) still builds the old ?upi=<app> way back (the default)', str_contains($ps, "fb = fb || 'upi';"));

echo "\n-- C. the QR adapter's output --\n";
$saved = [];
$tset = static function (string $k, string $v) use (&$saved): void {
    Settings::get('__load__');
    $r = new ReflectionProperty(Settings::class, 'cache');
    $c = (array) $r->getValue();
    if (!array_key_exists($k, $saved)) { $saved[$k] = $c[$k] ?? null; }
    $c[$k] = ['value' => $v, 'type' => 'string', 'public' => false];
    $r->setValue(null, $c);
};
$tset('upi_id', 'freeze@upi');
$tset('upi_name', 'FREEZE CO');
$tset('esewa_id', 'freeze-esewa');
$tset('bankapi_on', '0');
$b = ['id' => 0, 'pnr' => 'SHG-2099-66199', 'total_amount' => 2200, 'status' => 'pending', 'counter_code' => '', 'entity' => ''];
$out = (new ManualQrAdapter())->start($b, 2200.0);
$wantLink = (class_exists('BankApi') && BankApi::upiOn()) ? BankApi::upiUri('freeze@upi', 'FREEZE CO', 2200.0, 'SHG-2099-66199')
    : 'upi://pay?pa=freeze@upi&pn=FREEZE%20CO&am=2200.00&cu=INR&tn=SHG-2099-66199';
check('C India sale: the link is exactly ' . $wantLink, ($out['upi']['link'] ?? '') === $wantLink, (string) ($out['upi']['link'] ?? ''));
check('C …= upiLink() (the same bytes pay.php and the bank matching use)', ($out['upi']['link'] ?? '') === upiLink('freeze@upi', 'FREEZE CO', 2200.0, 'SHG-2099-66199'));
check('C …the QR picture carries that link (a data: PNG), id and payee as set', str_starts_with((string) ($out['upi']['qr'] ?? ''), 'data:image/png;base64,')
    && ($out['upi']['id'] ?? '') === 'freeze@upi' && ($out['upi']['name'] ?? '') === 'FREEZE CO');
check('C India sale: never the Nepal QR picture (words-only India eSewa)', is_array($out['esewa']) && ($out['esewa']['qr'] ?? 'x') === '' && ($out['esewa']['id'] ?? '') === 'freeze-esewa');
$part = (new ManualQrAdapter())->start($b, 1200.0);
check('C part-paid: am = the due only (1200.00)', str_contains((string) ($part['upi']['link'] ?? ''), 'am=1200.00'));
foreach ($saved as $k => $v) {
    $r = new ReflectionProperty(Settings::class, 'cache');
    $c = (array) $r->getValue();
    if ($v === null) { unset($c[$k]); } else { $c[$k] = $v; }
    $r->setValue(null, $c);
}

echo "\n-- D. git --\n";
$git = @shell_exec('git --version 2>&1');
if (is_string($git) && str_starts_with(trim($git), 'git version') && (is_dir($ROOT . '/.git') || is_file($ROOT . '/.git'))) {
    $files = implode(' ', array_map('escapeshellarg', array_values(array_diff(array_keys(PAY1_FROZEN), PAY1_REPINNED))));   // fp1: the three re-pinned files are held by their blob ids in A
    $known = trim((string) @shell_exec('cd ' . escapeshellarg($ROOT) . ' && git cat-file -t ' . PAY1_BASE . ' 2>&1'));
    if ($known === 'commit') {
        exec('cd ' . escapeshellarg($ROOT) . ' && git diff --quiet ' . PAY1_BASE . ' -- ' . $files . ' 2>&1', $o, $code);
        check('D git diff --quiet ' . PAY1_BASE . ' -- <the ' . (count(PAY1_FROZEN) - count(PAY1_REPINNED)) . ' bank files fp1 / dup1 did not touch>', $code === 0, implode(' ', $o));
    } else {
        echo "  SKIP  D the base commit is not in this clone\n";
    }
} else {
    echo "  SKIP  D no git here\n";
}

echo "\n  $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
