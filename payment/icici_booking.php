<?php
/**
 * =====================================================================
 *  ICICI PG <-> booking bridge (6 Oct 2026)
 *
 *  Joins the ICICI files to the real booking system WITHOUT a schema
 *  change and WITHOUT touching includes/booking.php:
 *
 *   - The amount always comes from bookings.total_amount, never from
 *     the request, so nobody can pay Rs 1 for a Rs 2000 seat.
 *   - merchantTxnNo carries the booking id (SHG<id>T<YmdHis><rnd>), so
 *     the bank's return/webhook finds the booking with no session (the
 *     site cookie is SameSite=Lax and is NOT sent on the bank's
 *     cross-site POST back) and no new table.
 *   - A bank-signed success becomes payment proof through the normal
 *     BookingService::submitPaymentProof() path: the booking stops
 *     expiring, lands in the admin verify queue and the admin is
 *     alerted. A person still presses Confirm — nothing is auto-
 *     confirmed (owner settles money by hand), and in UAT the row is
 *     marked TEST so test money is never mistaken for real money.
 *   - Money that arrives for a booking that can no longer take it
 *     (cancelled / expired / amount mismatch) raises an admin alert so
 *     the owner can refund by hand.
 * =====================================================================
 */

declare(strict_types=1);

// Library file — never a page of its own.
if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

if (!defined('SHG_APP')) {
    define('SHG_APP', true);
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/fare.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/notify.php';
require_once INCLUDE_PATH . '/payevents.php';
require_once INCLUDE_PATH . '/payintents.php';
require_once __DIR__ . '/icici_config.php';

/*
 * pg2 (30 Nov 2026) - the one rule for money from ICICI:
 *   a return POST or a Payment Advice is only a HINT. The kit's own signature (sorted values
 *   joined with no separator) can be re-split by whoever holds one signed message, and the
 *   return POST passes through the customer's browser. So a payment is recorded ONLY when the
 *   bank's own Status Check, asked by this server for that exact reference, says SUC
 *   (icici_apply_status) - in UAT too. The hint decides only what the customer sees meanwhile
 *   (wait / fail), and an open pay_intents row keeps being asked (api/paylive.php, cron).
 *   A success the booking cannot take (amount changed, booking closed) is 'held': the money is
 *   at the bank, the office settles it by hand - the customer is told "do not pay again".
 */

/** Bank codes that mean the money was taken. */
const ICICI_SUCCESS_CODES = ['0', '00', '000', '0000', 'P1000'];
/**
 * Bank codes that mean "still in progress" (never shown as a failure - kit FAQ 9). pg2: R1000
 * (REQ_SUCCESS, "UPI initiation where the payment is out of band", spec 7.1) replaces R1001
 * (KEEP_REFUND_TXN_REQ, a refund code - a typo); the timeout codes wait for the Status Check.
 */
const ICICI_PENDING_CODES = ['R1000', 'P0030', 'U1000', '060', 'P0060', 'P9100', 'P9101', 'P9996', 'E1000'];
/** pg2: "no such transaction (yet)" - a QR nobody scanned; pending while the attempt is open. */
const ICICI_NOTFOUND_CODES = ['P0039', 'P1100', '10008'];
/** pg2: an explicit decline by the bank. */
const ICICI_DECLINE_CODES = ['039', '39', 'P0031', 'P9505', 'P1108'];
/**
 * pg2: the field names the kit lists for the return POST (spec 7.1), the Payment Advice (ch. 8 +
 * the kit's real sample) and the Settlement Advice (ch. 9). A payload with any other key is
 * never trusted for anything - only the Status Check of an attempt we started can decide.
 */
const ICICI_PAYLOAD_KEYS = ['responseCode', 'respDescription', 'merchantId', 'aggregatorID', 'merchantTxnNo', 'txnID',
    'paymentDateTime', 'paymentID', 'paymentMode', 'paymentSubInstType', 'amount', 'Amount', 'oth_charge', 'txnChannel',
    'customerMobileNo', 'customerEmailID', 'addlParam1', 'addlParam2', 'convenienceFee', 'serviceTax', 'cardNetwork',
    'nwAuthRefNo', 'panReferenceId', 'maskedCardNo', 'tokenReferenceId', 'tokenReferenceIdHash', 'cardExpiry',
    'secureHash', 'TransmissionDateTime', 'txnType', 'transactionType', 'authCode', 'bankCode', 'currencyCode', 'currency',
    'adviceResponseCode', 'paymentInstId', 'txnAuthID', 'txnStatus', 'txnResponseCode', 'txnRespDescription',
    'invoiceNos', 'settlementID', 'settlementDate', 'settlementAccount', 'settlementAccountIFSC', 'settledAmount',
    'txnAmount', 'txnCharges'];

function icici_is_uat(): bool
{
    return ICICI_ENVIRONMENT !== 'production';
}

/**
 * pg1 (30 Nov 2026, ICICI Orange PG UAT kit): "If you pass Merchant txn no more than 20
 * characters then QR code will not generate." The old SHG<id>T<YmdHis><3 digits> form ran to
 * ~25-33 characters. New form, at most 17 characters, alphanumeric:
 *
 *     SH <booking id, base 36> <kind> <unix time, base 36, 6> <2 random base 36>
 *     e.g. SHTMTTPBC4M37      kind T = the bank's hosted sale page, Q = the in-page UPI QR
 *
 * The tail after the kind letter is always 8 characters, so the id is read back without any
 * guessing. The old form is still read (a payment begun before the deploy can come back).
 * Lab references (SHL…, admin/pay-lab.php, UAT only) belong to no booking.
 */
function icici_txn_for_booking(int $bookingId, string $kind = 'T'): string
{
    $kind = in_array($kind, ['T', 'Q'], true) ? $kind : 'T';
    return 'SH' . strtoupper(base_convert((string) max(1, $bookingId), 10, 36)) . $kind . icici_time_tag();
}

/** 6 base-36 characters of the clock + 2 random ones (pg1). */
function icici_time_tag(): string
{
    return str_pad(strtoupper(base_convert((string) time(), 10, 36)), 6, '0', STR_PAD_LEFT)
        . str_pad(strtoupper(base_convert((string) random_int(0, 1295), 10, 36)), 2, '0', STR_PAD_LEFT);
}

function icici_booking_id_from_txn(string $txn): ?int
{
    if (preg_match('/^SHG(\d{1,12})T\d{17}$/', $txn, $m) === 1) {
        return (int) $m[1];
    }
    if (preg_match('/^SH([0-9A-Z]{1,6})[TQ][0-9A-Z]{8}$/', $txn, $m) === 1) {
        $id = (int) base_convert($m[1], 36, 10);
        return $id > 0 ? $id : null;
    }
    return null;
}

/** pg1: a Pay Lab reference (admin/pay-lab.php, UAT only) - never a booking. */
function icici_is_lab_ref(string $txn): bool
{
    return preg_match('/^SHL[0-9A-Z]{8}$/', $txn) === 1;
}

/**
 * pg1: the bank's JSON with every bare number kept as the exact text it sent ("1.10" stays
 * "1.10"; json_decode alone would make it 1.1 and the secureHash would no longer match).
 * Falls back to a plain decode when quoting would break the text.
 */
function icici_decode_json(string $raw): ?array
{
    $raw = trim($raw);
    if ($raw === '' || ($raw[0] !== '{' && $raw[0] !== '[')) {
        return null;
    }
    /* one pass that knows where strings are: only a number OUTSIDE a string is quoted */
    $q = '';
    $n = strlen($raw);
    $in = false;
    for ($i = 0; $i < $n; $i++) {
        $c = $raw[$i];
        if ($in) {
            $q .= $c;
            if ($c === '\\' && $i + 1 < $n) {
                $q .= $raw[++$i];
            } elseif ($c === '"') {
                $in = false;
            }
            continue;
        }
        if ($c === '"') {
            $in = true;
            $q .= $c;
            continue;
        }
        if ($c === '-' || ctype_digit($c)) {
            $j = $i;
            while ($j < $n && strpbrk($raw[$j], '0123456789+-.eE') !== false) {
                $j++;
            }
            $q .= '"' . substr($raw, $i, $j - $i) . '"';
            $i = $j - 1;
            continue;
        }
        $q .= $c;
    }
    $d = json_decode($q, true);
    if (!is_array($d)) {
        $d = json_decode($raw, true);
    }
    return is_array($d) ? $d : null;
}

/**
 * pg1: check the bank's secureHash on a RESPONSE or an advice. The kit's rule (top-level keys
 * sorted, values joined, nested objects as JSON, HMAC-SHA256 with the merchant key) - but the
 * bank writes a boolean false as '' (UAT 30 Nov 2026: the status reply's "oth_charge": false
 * only matched as ''), so booleans are tried both ways. Strings arrive as sent.
 */
function icici_verify_response_hash(array $d, ?string $raw = null): bool
{
    $recv = strtolower(trim((string) ($d['secureHash'] ?? '')));
    if ($recv === '' || !defined('ICICI_SECRET_KEY')) {
        return false;
    }
    if (function_exists('icici_verify_secure_hash') && icici_verify_secure_hash($d)) {
        return true;
    }
    unset($d['secureHash']);
    $keys = array_keys($d);
    sort($keys, SORT_STRING);
    /* pg2: a nested value is also tried as the kit's JSON.stringify writes it - an empty object
       stays {} and a nested number stays a number - read again from the bank's own text */
    $nested = [];
    if ($raw !== null && $raw !== '') {
        $obj = json_decode($raw);
        if (is_object($obj)) {
            foreach ($keys as $k) {
                if (is_array($d[$k]) && property_exists($obj, (string) $k)) {
                    $nested[$k] = (string) json_encode($obj->{$k}, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
            }
        }
    }
    $modes = [['', 'true', false], ['', '1', false], ['false', 'true', false]];
    if ($nested !== []) {
        $modes[] = ['', 'true', true];
        $modes[] = ['false', 'true', true];
    }
    /* icl1 (24 Dec 2026): on a PAID transaction the bank adds its service charge ("oth_charge":"0.03")
       but signs the reply WITHOUT it (measured on UAT: two paid replies match only so; the kit does not
       say it). Every other field stays signed. oth_charge is therefore never used to decide anything. */
    $sets = [$keys];
    if (array_key_exists('oth_charge', $d)) {
        $sets[] = array_values(array_diff($keys, ['oth_charge']));
    }
    foreach ($sets as $use) {
    foreach ($modes as [$f, $t, $useRaw]) {
        $text = '';
        foreach ($use as $k) {
            $v = $d[$k];
            $text .= is_array($v) ? ($useRaw && isset($nested[$k]) ? $nested[$k] : (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                : (is_bool($v) ? ($v ? $t : $f) : (string) $v);
        }
        if (hash_equals(hash_hmac('sha256', $text, (string) ICICI_SECRET_KEY), $recv)) {
            return true;
        }
    }
    }
    return false;
}

/**
 * pg2: is this signed payload shaped exactly as the kit writes it? Only the kit's field names
 * (plus udfN / addlParamN), a plain response code and reference. Anything else is never
 * trusted - the Status Check of an attempt we started decides alone.
 */
function icici_payload_trusted(array $d): bool
{
    foreach (array_keys($d) as $k) {
        $k = (string) $k;
        if (!in_array($k, ICICI_PAYLOAD_KEYS, true) && preg_match('/^(udf|addlParam)\d{1,2}$/', $k) !== 1) {
            return false;
        }
        if (is_array($d[$k])) {
            return false;
        }
    }
    $code = (string) ($d['responseCode'] ?? $d['adviceResponseCode'] ?? '');
    if ($code !== '' && preg_match('/^[A-Z0-9_]{1,8}$/', $code) !== 1) {
        return false;
    }
    if (preg_match('/^[A-Za-z0-9]{4,40}$/', (string) ($d['merchantTxnNo'] ?? '')) !== 1) {
        return false;
    }
    $txnId = (string) ($d['txnID'] ?? '');
    return $txnId === '' || preg_match('/^[A-Za-z0-9]{1,40}$/', $txnId) === 1;
}

/** pg2: success | pending | failed - what a payload's own code says (a hint, never money). */
function icici_code_hint(string $code): string
{
    if (in_array($code, ICICI_SUCCESS_CODES, true)) {
        return 'success';
    }
    if ($code === '' || in_array($code, ICICI_PENDING_CODES, true) || in_array($code, ICICI_NOTFOUND_CODES, true)) {
        return 'pending';
    }
    return 'failed';
}

/**
 * pg2: one bank outage must not hold every customer's poll for 20 s. After a Status Check got
 * no answer, the fast callers (the pay sheet, the return page) skip the bank for 60 s; the
 * cron sweep and the webhook still ask.
 */
function icici_bank_resting(): bool
{
    $f = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shg-icici-rest';
    return is_file($f) && (int) @filemtime($f) > time() - 60;
}

function icici_bank_rest(bool $on = true): void
{
    $f = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shg-icici-rest';
    if ($on) {
        @touch($f);
    } elseif (is_file($f)) {
        @unlink($f);
    }
}

/**
 * icl3 (24 Dec 2026): the live Generate QR answers 101 "Domain validation fail" unless the request names the
 * merchant's website, so every request to the bank carries it.
 */
function icici_http_headers(string $contentType): array
{
    $h = ['Content-Type: ' . $contentType, 'Accept: application/json'];
    if (defined('SITE_BASE_URL')) {
        $site = rtrim((string) SITE_BASE_URL, '/');
        $h[] = 'Origin: ' . $site;
        $h[] = 'Referer: ' . $site . '/';
    }
    return $h;
}

/**
 * pg1: one HTTPS POST to the bank; the raw answer text, or null. A test config may define
 * icici_test_transport() instead (never present on the server).
 */
function icici_http_post(string $url, string $body, string $contentType, int $timeout = 20): ?string
{
    if (function_exists('icici_test_transport')) {
        $r = icici_test_transport($url, $body, $contentType);
        return is_string($r) ? $r : null;
    }
    if (!function_exists('curl_init') || preg_match('~^https://~i', $url) !== 1) {
        return null;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => icici_http_headers($contentType),
        CURLOPT_CONNECTTIMEOUT => max(2, min(8, intdiv($timeout, 2))),
        CURLOPT_TIMEOUT        => max(3, min(20, $timeout)),
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $raw  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return is_string($raw) && $raw !== '' && $code > 0 && $code < 500 ? $raw : null;
}

/**
 * pg1: ICICI Status Check exactly as the Orange PG kit (section 1.2): a NEW merchantTxnNo for
 * the request, originalTxnNo = the sale / QR reference, transactionType STATUS, no txnDate.
 * (The old form - the same number twice plus txnDate - was refused on UAT 30 Nov 2026 with
 * P1006 "Secure hash does not match".) The kit: "always confirm the final transaction status
 * independently using the Status Check API before treating an order as paid".
 *
 * pg2: $timeout (seconds) - the pay sheet asks with a short one; $fast = skip the bank for 60 s
 * after it did not answer (icici_bank_resting) instead of holding the customer's request.
 *
 * @return array{state: string, verified: bool, code: string, txnCode: string, txnStatus: string,
 *               amount: string, txnID: string, desc: string, notFound: bool, data: array<string, mixed>}
 *   state: success | pending | failed | unknown (no answer, or not signed by the bank)
 *   (pg2: RE = in process and P0030 / U1000 under 000 = pending; "not found" = pending + notFound)
 */
function icici_status_check(string $originalTxnNo, int $timeout = 20, bool $fast = false): array
{
    $out = ['state' => 'unknown', 'verified' => false, 'code' => '', 'txnCode' => '', 'txnStatus' => '',
            'amount' => '', 'txnID' => '', 'desc' => '', 'notFound' => false, 'data' => []];
    if (preg_match('/^[A-Za-z0-9_]{4,40}$/', $originalTxnNo) !== 1 || !defined('ICICI_URL_COMMAND')
        || !function_exists('icici_generate_secure_hash')) {
        return $out;
    }
    if ($fast && icici_bank_resting()) {
        return $out;
    }
    $req = [
        'aggregatorID'    => ICICI_AGGREGATOR_ID,
        'merchantId'      => ICICI_MERCHANT_ID,
        'merchantTxnNo'   => 'SS' . icici_time_tag(),
        'originalTxnNo'   => $originalTxnNo,
        'transactionType' => 'STATUS',
    ];
    $req['secureHash'] = icici_generate_secure_hash($req);
    $raw = icici_http_post(ICICI_URL_COMMAND . '?reqType=JSON', (string) json_encode($req, JSON_UNESCAPED_SLASHES), 'application/json', $timeout);
    $d   = $raw !== null ? icici_decode_json($raw) : null;
    if ($d === null) {
        icici_log('STATUS_NO_ANSWER', ['txn' => $originalTxnNo]);
        icici_bank_rest();
        return $out;
    }
    $mid = (string) ($d['merchantId'] ?? '');
    $out['verified']  = icici_verify_response_hash($d, $raw) && ($mid === '' || $mid === (string) ICICI_MERCHANT_ID);
    $out['code']      = (string) ($d['responseCode'] ?? '');
    $out['txnCode']   = (string) ($d['txnResponseCode'] ?? '');
    $out['txnStatus'] = strtoupper((string) ($d['txnStatus'] ?? ''));
    $out['amount']    = (string) ($d['amount'] ?? '');
    $out['txnID']     = (string) ($d['txnID'] ?? '');
    $out['desc']      = (string) ($d['txnRespDescription'] ?? $d['respDescription'] ?? '');
    $out['data']      = $d;
    $okCodes = ['0', '00', '000', '0000'];
    $codes   = [$out['code'], $out['txnCode']];
    $any     = static fn(array $set): bool => array_intersect($codes, $set) !== [];
    if (!$out['verified']) {
        $out['state'] = 'unknown';
    } elseif ($out['txnStatus'] === 'SUC'
        || ($out['txnStatus'] === '' && in_array($out['txnCode'], $okCodes, true) && in_array($out['code'], $okCodes, true))) {
        $out['state'] = 'success';
    } elseif (in_array($out['txnStatus'], ['REJ', 'FAI', 'FAIL', 'ERR', 'EXP'], true) || $any(ICICI_DECLINE_CODES)) {
        $out['state'] = 'failed';
    } elseif (in_array($out['txnStatus'], ['RE', 'PEN', 'PND', 'INI', 'REQ'], true) || $any(ICICI_PENDING_CODES)) {
        $out['state'] = 'pending';
    } elseif ($any(ICICI_NOTFOUND_CODES)) {
        /* pg2: a QR nobody has scanned yet is "not found" at the bank - not a decline */
        $out['state']    = 'pending';
        $out['notFound'] = true;
    }
    if ($out['verified'] || $out['code'] !== '') {
        icici_bank_rest(false);
    }
    icici_log('STATUS_CHECK', ['txn' => $originalTxnNo, 'state' => $out['state'], 'code' => $out['code'],
        'txnStatus' => $out['txnStatus'], 'verified' => $out['verified']]);
    return $out;
}

/**
 * pg1: ICICI Generate QR (kit 1.5, form-encoded): a dynamic UPI string for exactly this amount;
 * the bank's reference (merchantRefNo) is $ref (<= 20 characters). Any UPI app pays it, and the
 * Status Check / Payment Advice report it like a sale.
 *
 * @return array{upi: string, ref: string, expiresAt: int}|null
 */
function icici_generate_upi_qr(string $ref, string $amount, string $email): ?array
{
    if (strlen($ref) > 20 || preg_match('/^[A-Z0-9]{6,20}$/', $ref) !== 1 || !defined('ICICI_URL_GENERATE_QR')
        || !function_exists('icici_generate_secure_hash') || (float) $amount < 1) {
        return null;
    }
    $req = [
        'merchantId'    => ICICI_MERCHANT_ID,
        'aggregatorID'  => ICICI_AGGREGATOR_ID,
        'amount'        => $amount,
        'currency'      => '356',
        'emailID'       => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : 'customer@shreehariglobal.in',
        'merchantRefNo' => $ref,
        'requestType'   => 'UPIQR',
    ];
    $req['secureHash'] = icici_generate_secure_hash($req);
    $raw = icici_http_post(ICICI_URL_GENERATE_QR, http_build_query($req), 'application/x-www-form-urlencoded');
    $d   = $raw !== null ? icici_decode_json($raw) : null;
    $upi = is_array($d) ? (string) ($d['respBody']['upiQR'] ?? '') : '';
    $ok  = is_array($d) && (string) ($d['respHeader']['returnCode'] ?? '') === '200'
        && str_starts_with($upi, 'upi://pay?') && (string) ($d['respBody']['merchantRefNo'] ?? $ref) === $ref;
    if (!$ok) {
        icici_log('QR_FAILED', ['ref' => $ref, 'head' => is_array($d) ? ($d['respHeader'] ?? null) : 'no answer']);
        return null;
    }
    /* the amount inside the bank's string must be ours - never show a QR for another sum */
    parse_str((string) parse_url($upi, PHP_URL_QUERY), $q);
    if (isset($q['am']) && abs((float) $q['am'] - (float) $amount) > 0.009) {
        icici_log('QR_AMOUNT_MISMATCH', ['ref' => $ref, 'am' => $q['am'], 'want' => $amount]);
        return null;
    }
    /* expiry: minutes ("1440" on UAT and live) or "dd/mm/YYYY HH:ii:ss" (kit) - our own window is at most PayIntents::QR_SECONDS (qh1: 1 hour, was 15 min) */
    $exp = (string) ($d['respBody']['expiry'] ?? '');
    $at  = ctype_digit($exp) ? time() + 60 * (int) $exp : (int) (DateTime::createFromFormat('d/m/Y H:i:s', $exp, new DateTimeZone('Asia/Kolkata')) ?: new DateTime('+15 minutes'))->format('U');
    icici_log('QR_CREATED', ['ref' => $ref, 'amount' => $amount]);
    return ['upi' => $upi, 'ref' => $ref, 'expiresAt' => min($at, time() + PayIntents::QR_SECONDS)];
}

/** Booking + its latest payment row, by PNR or id. */
function icici_load_booking(?string $pnr = null, ?int $id = null): ?array
{
    $b = $pnr !== null
        ? Database::fetch('SELECT * FROM bookings WHERE pnr = :p LIMIT 1', ['p' => $pnr])
        : Database::fetch('SELECT * FROM bookings WHERE id = :i LIMIT 1', ['i' => (int) $id]);
    if ($b === null) {
        return null;
    }
    $b['_payment'] = Database::fetch(
        'SELECT * FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1',
        ['b' => $b['id']]
    );
    return $b;
}

/** Amount the bank must charge, as ICICI's 2-decimal string. */
function icici_amount_for(array $booking): string
{
    require_once INCLUDE_PATH . '/advancepay.php';

    return number_format(AdvancePay::askNow($booking), 2, '.', '');   // the advance, when one was chosen
}

/** Why this booking cannot be paid online right now ('' = it can). */
function icici_cannot_pay_reason(array $booking): string
{
    if ((string) $booking['status'] !== 'pending') {
        return (string) $booking['status'] === 'confirmed'
            ? 'यो टिकटको भुक्तानी पहिले नै पुष्टि भइसक्यो। / This booking is already confirmed.'
            : 'यो बुकिङ अब सक्रिय छैन। / This booking is no longer active.';
    }
    if ((int) ($booking['is_cod'] ?? 0) === 1) {
        return 'यो बुकिङ नगद (COD) हो। / This is a cash-on-delivery booking.';
    }
    $p = $booking['_payment'] ?? null;
    if ($p === null) {
        return 'No payment record for this booking.';
    }
    if (in_array((string) $p['status'], ['verified', 'settled'], true)) {
        return 'यो टिकटको भुक्तानी पहिले नै पुष्टि भइसक्यो। / Already paid.';
    }
    if (str_starts_with((string) ($p['utr_number'] ?? ''), 'ICICI-')) {
        return 'यो बुकिङको अनलाइन भुक्तानी प्राप्त भइसक्यो, जाँच हुँदैछ। / Online payment already received — awaiting verification.';
    }
    if ((float) icici_amount_for($booking) < 1) {
        return 'Amount not set.';
    }
    return '';
}

function icici_admin_alert(?int $bookingId, string $title, string $body, bool $once = false): void
{
    try {
        /* pg2: the same money must not ring the office again and again (return + advice +
           every poll of an open sheet) - one alert per title and booking a day */
        if ($once && Database::exists(
            "SELECT 1 FROM notifications WHERE audience = 'admin' AND title = :t AND created_at > NOW() - INTERVAL 1 DAY"
            . ($bookingId !== null ? ' AND booking_id = :b' : ' AND booking_id IS NULL'),
            $bookingId !== null ? ['t' => mb_substr($title, 0, 191), 'b' => $bookingId] : ['t' => mb_substr($title, 0, 191)]
        )) {
            return;
        }
        Database::insert('notifications', [
            'audience'   => 'admin',
            'booking_id' => $bookingId,
            'icon'       => '🏦',
            'title'      => mb_substr($title, 0, 191),
            'body'       => mb_substr($body, 0, 500),
        ]);
    } catch (Throwable $e) {
        icici_log('ADMIN_ALERT_FAILED', ['title' => $title, 'e' => $e->getMessage()]);
    }
}

/**
 * One bank result from the customer's browser (return POST) or the bank's server (Payment /
 * Settlement Advice). pg2: a HINT only - see the top of this file. Nothing is recorded from it;
 * the bank's own Status Check for that reference decides (icici_apply_status).
 *
 * @return array{state:string, booking:?array, message:string}
 *   state: success | pending | failed | held (paid at the bank, the booking could not take it)
 *        | orphan (signed, not ours to match) | invalid (bad hash / merchant / attempt)
 *        | settlement (a Settlement Advice) | ignored (a refund / void advice)
 */
function icici_apply_result(array $data, string $source, ?string $raw = null): array
{
    /* pg1: the tolerant check (a boolean false is '' in the bank's own hash) */
    if (!icici_verify_response_hash($data, $raw)) {
        icici_log($source . '_HASH_MISMATCH', $data);
        return ['state' => 'invalid', 'booking' => null, 'message' => 'Security check failed.'];
    }
    $txnNo = (string) ($data['merchantTxnNo'] ?? '');
    $mid   = (string) ($data['merchantId'] ?? '');
    if ($mid !== '' && $mid !== ICICI_MERCHANT_ID) {
        icici_log($source . '_WRONG_MERCHANT', $data);
        return ['state' => 'invalid', 'booking' => null, 'message' => 'Wrong merchant.'];
    }
    if (icici_is_lab_ref($txnNo)) {
        /* a Pay Lab test: no booking, no office alert. ic1: its result is asked at the bank and kept here too - the
           owner may come back signed out, and a paid ₹1 must not be lost with the page */
        icici_log($source . '_LAB', ['txn' => $txnNo, 'code' => (string) ($data['responseCode'] ?? '')]);
        $it = PayIntents::byRef($txnNo);
        if ($it !== null && (string) $it['state'] === 'open') {
            $st = icici_status_check($txnNo, 10);
            if (in_array($st['state'], ['success', 'failed'], true)) {
                PayIntents::finish((int) $it['id'], $st['state'] === 'success' ? 'paid' : 'failed', $st['code']);
            }
        }
        return ['state' => 'orphan', 'booking' => null, 'message' => 'lab'];
    }

    /* pg2: a Settlement Advice (kit 3.2 / spec ch. 9: settlementID, settlementDate, no response
       code) is about money ALREADY paid - logged, noted on our ICICI payment row, answered 200.
       Never a payment result. */
    if (!isset($data['responseCode']) && !isset($data['adviceResponseCode']) && (isset($data['settlementID']) || isset($data['settlementDate']))) {
        $sid = mb_substr((string) ($data['settlementID'] ?? ''), 0, 40);
        icici_log($source . '_SETTLEMENT', ['txn' => $txnNo, 'settlementID' => $sid, 'date' => (string) ($data['settlementDate'] ?? ''),
            'amount' => (string) ($data['settledAmount'] ?? '')]);
        $bid = icici_booking_id_from_txn($txnNo);
        if ($bid !== null && $sid !== '') {
            try {
                Database::query(
                    "UPDATE payments SET match_note = LEFT(CONCAT(COALESCE(match_note, ''), ' · settled ', :sid, ' ', :sd), 255)
                      WHERE booking_id = :b AND utr_number LIKE 'ICICI-%' AND (match_note IS NULL OR LOCATE(:sid2, match_note) = 0)",
                    ['sid' => $sid, 'sd' => mb_substr((string) ($data['settlementDate'] ?? ''), 0, 8), 'b' => $bid, 'sid2' => $sid]
                );
            } catch (Throwable $e) {
            }
        }
        return ['state' => 'settlement', 'booking' => null, 'message' => 'settlement'];
    }
    /* pg2: an advice for a refund / void the owner made by hand in the ICICI dashboard is not
       money received (no proof, no "refund by hand" alert) */
    $type = strtoupper((string) ($data['txnType'] ?? $data['transactionType'] ?? ''));
    if ($type !== '' && preg_match('/REFUND|VOID|REVERS|CHARGEBACK|CANCEL/', $type) === 1) {
        icici_log($source . '_NOT_A_SALE', ['txn' => $txnNo, 'type' => $type, 'code' => (string) ($data['responseCode'] ?? '')]);
        return ['state' => 'ignored', 'booking' => null, 'message' => 'not a sale'];
    }

    $trusted   = icici_payload_trusted($data);
    $code      = (string) ($data['responseCode'] ?? $data['adviceResponseCode'] ?? '');
    $hint      = icici_code_hint($code);
    $bookingId = icici_booking_id_from_txn($txnNo);
    $booking   = $bookingId !== null ? icici_load_booking(null, $bookingId) : null;
    $it        = PayIntents::byRef($txnNo);
    if ($it !== null && (int) ($it['booking_id'] ?? 0) !== (int) ($bookingId ?? -1)) {
        icici_log($source . '_NOT_OUR_ATTEMPT', ['txn' => $txnNo]);
        return ['state' => 'invalid', 'booking' => null, 'message' => 'Not our attempt.'];
    }
    if ($booking === null) {
        icici_log($source . '_UNKNOWN_BOOKING', $data);
        if ($trusted && $hint === 'success' && preg_match('/^[A-Za-z0-9_]{4,40}$/', $txnNo) === 1) {
            $st = icici_status_check($txnNo, 15);
            if ($st['state'] === 'success') {
                icici_admin_alert(null, 'ICICI: money for an unknown booking',
                    "txn $txnNo / bank id {$st['txnID']} / Rs {$st['amount']} — check and refund by hand.", true);
            }
        }
        // Signed but not ours to match: 'orphan' so the webhook still answers 200 (no retry storm).
        return ['state' => 'orphan', 'booking' => null, 'message' => 'Booking not found.'];
    }

    /* an attempt we started (a pay_intents row; the old SHG… form predates them) - a new-form
       reference with no attempt behind it is looked at only when the payload itself is clean */
    $bound = $it !== null || !PayIntents::ready() || str_starts_with($txnNo, 'SHG');
    if (!$bound && !($trusted && $hint === 'success')) {
        icici_log($source . '_UNBOUND', ['txn' => $txnNo, 'trusted' => $trusted, 'code' => $code]);
        return ['state' => 'orphan', 'booking' => null, 'message' => 'unbound'];
    }

    /* the bank's own answer for this exact reference - the only thing that records money */
    $st = icici_status_check($txnNo, $source === 'RETURN' ? 10 : 15, $source === 'RETURN');
    if ($st['state'] === 'success') {
        return icici_apply_status($txnNo, $st, $source);
    }
    if ($st['state'] === 'failed') {
        return icici_note_failed($booking, $txnNo, $st['code'] !== '' ? $st['code'] : $st['txnCode'], $source, (string) $st['desc']);
    }
    if (!$bound) {
        icici_log($source . '_UNBOUND', ['txn' => $txnNo, 'status' => $st['state']]);
        return ['state' => 'orphan', 'booking' => null, 'message' => 'unbound'];
    }
    if ($trusted && $hint === 'failed') {
        /* the bank page itself said declined and the Status Check did not say otherwise; the
           attempt stays open, so a late SUC is still found (kit FAQ 9) */
        icici_log($source . '_FAILED', ['pnr' => (string) $booking['pnr'], 'txn' => $txnNo, 'code' => $code, 'desc' => $data['respDescription'] ?? '']);
        PayEvents::log((int) $booking['id'], (string) $booking['pnr'], 'icici_fail');
        return ['state' => 'failed', 'booking' => $booking, 'message' => (string) ($data['respDescription'] ?? '')];
    }
    icici_log($source . '_PENDING', ['pnr' => (string) $booking['pnr'], 'txn' => $txnNo, 'code' => $code, 'status' => $st['state'] . ' ' . $st['code']]);
    return ['state' => 'pending', 'booking' => $booking, 'message' => (string) ($data['respDescription'] ?? '')];
}

/** pg2: the bank said declined - close the attempt once and say so. */
function icici_note_failed(array $booking, string $txnNo, string $code, string $source, string $desc = ''): array
{
    icici_log($source . '_FAILED', ['pnr' => (string) $booking['pnr'], 'txn' => $txnNo, 'code' => $code]);
    $it    = PayIntents::byRef($txnNo);
    $moved = $it !== null && PayIntents::finish((int) $it['id'], 'failed', $code !== '' ? $code : 'REJ');
    if ($moved || $it === null) {
        PayEvents::log((int) $booking['id'], (string) $booking['pnr'], 'icici_fail');
    }
    return ['state' => 'failed', 'booking' => $booking, 'message' => $desc];
}

/**
 * pg2: an attempt turned paid ('HELD' = paid at the bank, the booking could not take it).
 * pg2 review: the Instant UPI funnel (pl_paid / pl_held) counts Instant UPI QRs only; the bank's
 * card / net-banking page has its own pl_sale_paid / pl_sale_held.
 */
function icici_intent_paid(?array $it, array $booking, string $code): void
{
    if ($it !== null && PayIntents::finish((int) $it['id'], 'paid', $code)) {
        $qr = in_array((string) ($it['kind'] ?? ''), ['upi_qr', 'upi_pre'], true);
        PayEvents::log((int) $booking['id'], (string) $booking['pnr'], ($qr ? 'pl_' : 'pl_sale_') . ($code === 'HELD' ? 'held' : 'paid'));
    }
}

/**
 * pg2: record a payment the bank's Status Check confirmed ($statusConfirmed = true, from
 * icici_apply_status). Anything else is first asked at the bank - a payload alone never
 * records money.
 *
 * @return array{state:string, booking:?array, message:string}
 */
function icici_apply_verified(array $data, string $source, bool $statusConfirmed): array
{
    if (!$statusConfirmed) {
        $ref = (string) ($data['merchantTxnNo'] ?? '');
        return icici_apply_status($ref, icici_status_check($ref, 15), $source);
    }
    if (icici_is_lab_ref((string) ($data['merchantTxnNo'] ?? ''))) {
        /* a Pay Lab test (UAT): no booking, no office alert */
        icici_log($source . '_LAB', ['txn' => (string) $data['merchantTxnNo'], 'code' => (string) ($data['responseCode'] ?? '')]);
        return ['state' => 'orphan', 'booking' => null, 'message' => 'lab'];
    }

    $code   = (string) ($data['responseCode'] ?? $data['adviceResponseCode'] ?? '');
    $txnNo  = (string) ($data['merchantTxnNo'] ?? '');
    $txnId  = (string) ($data['txnID'] ?? '');
    $amount = (string) ($data['amount'] ?? '');
    /* pg2 review: what the BANK said it charged - the mp1 strict rule and PayAuto see only this */
    $bankAmt = $amount;
    $mid    = (string) ($data['merchantId'] ?? '');

    if ($mid !== '' && $mid !== ICICI_MERCHANT_ID) {
        icici_log($source . '_WRONG_MERCHANT', $data);
        return ['state' => 'invalid', 'booking' => null, 'message' => 'Wrong merchant.'];
    }

    $bookingId = icici_booking_id_from_txn($txnNo);
    $booking   = $bookingId !== null ? icici_load_booking(null, $bookingId) : null;
    if ($booking === null) {
        icici_log($source . '_UNKNOWN_BOOKING', $data);
        icici_admin_alert(null, 'ICICI: money for an unknown booking',
            "txn $txnNo / bank id $txnId / Rs $amount — check and refund by hand.", true);
        return ['state' => 'orphan', 'booking' => null, 'message' => 'Booking not found.'];
    }
    $it = PayIntents::byRef($txnNo);
    if ($it !== null && (int) ($it['booking_id'] ?? 0) !== (int) $booking['id']) {
        icici_log($source . '_NOT_OUR_ATTEMPT', ['txn' => $txnNo]);
        return ['state' => 'invalid', 'booking' => null, 'message' => 'Not our attempt.'];
    }
    $pnr = (string) $booking['pnr'];
    if (!in_array($code, ICICI_SUCCESS_CODES, true)) {
        return ['state' => 'pending', 'booking' => $booking, 'message' => ''];
    }

    // ---- success from here: the bank's own Status Check says money was taken ----
    $utr      = 'ICICI-' . ($txnId !== '' ? $txnId : $txnNo);
    /* a confirmed advance booking has two rows (advance, balance at boarding): the bank's repeat of
       the same payment must find the advance's row, not the newest one */
    $p        = Database::fetch('SELECT * FROM payments WHERE booking_id = :b AND utr_number IN (:u, :t) ORDER BY id LIMIT 1',
        ['b' => $booking['id'], 'u' => $utr, 't' => 'ICICI-' . $txnNo]) ?? ($booking['_payment'] ?? null);
    $expected = icici_amount_for($booking);
    if ($amount === '' && $it !== null) {
        /* the amount WE sent the bank for this attempt - only to see that the booking still costs
           that (held otherwise); never handed to the strict rule or PayAuto as the bank's word */
        $amount = number_format((float) $it['amount'], 2, '.', '');
    }
    $pUtr    = (string) ($p['utr_number'] ?? '');
    /* the same bank payment, even if an older signal wrote it under the merchant reference */
    $already = $p !== null && ($pUtr === $utr || ($pUtr === 'ICICI-' . $txnNo && $txnNo !== '')
        || (str_starts_with($pUtr, 'ICICI-') && $txnNo !== '' && str_contains((string) ($p['gateway_payload'] ?? ''), '"merchantTxnNo":"' . $txnNo . '"')));

    if ($already) {
        /* return + advice + the sheet's Status Check all land here. pg2: while the booking is still
           pending in production, PayAuto gets its chance now (the first signal may have been left
           for a person because the bank had not said SUC yet). */
        icici_intent_paid($it, $booking, $code);
        if ((string) $booking['status'] !== 'pending' || icici_is_uat()) {
            return ['state' => 'success', 'booking' => $booking, 'message' => 'already recorded'];
        }
    } else {
        /* pg2 review: the booking already holds ANOTHER ICICI payment (two tabs / two phones paid):
           never overwrite it - this one is held, the office refunds one of them by hand */
        if ($p !== null && str_starts_with($pUtr, 'ICICI-') && !in_array((string) ($p['status'] ?? ''), ['rejected', 'refunded'], true)) {
            icici_log($source . '_SECOND_PAYMENT', ['pnr' => $pnr, 'txn' => $txnNo, 'bankTxn' => $txnId, 'first' => $pUtr]);
            icici_admin_alert((int) $booking['id'], 'ICICI second payment · ' . $pnr . ' · ' . ($txnId !== '' ? $txnId : $txnNo),
                "Rs $amount paid again (bank id $txnId) — the booking already has $pUtr. Keep one, refund the other by hand.", true);
            icici_intent_paid($it, $booking, 'HELD');
            return ['state' => 'held', 'booking' => $booking, 'message' => 'Already paid once — our office will contact you.'];
        }
        if ($amount !== '' && abs((float) $amount - (float) $expected) > 0.009) {
            icici_log($source . '_AMOUNT_MISMATCH', ['pnr' => $pnr, 'paid' => $amount, 'expected' => $expected, 'txn' => $txnNo]);
            icici_admin_alert((int) $booking['id'], 'ICICI amount mismatch · ' . $pnr,
                "Paid Rs $amount but booking is Rs $expected (bank id $txnId). Check by hand.", true);
            icici_intent_paid($it, $booking, 'HELD');
            return ['state' => 'held', 'booking' => $booking, 'message' => 'Amount mismatch — our office will contact you.'];
        }

        $tag = icici_is_uat() ? 'ICICI UAT TEST (not real money)' : 'ICICI PG';
        try {
            BookingService::submitPaymentProof($pnr, [
                'utr'       => $utr,
                'payerName' => $tag,
                'method'    => 'bank',
            ]);
        } catch (Throwable $e) {
            // Money taken but the booking cannot hold it (cancelled/expired/...).
            icici_log($source . '_PROOF_REJECTED', ['pnr' => $pnr, 'txn' => $txnNo, 'e' => $e->getMessage()]);
            icici_admin_alert((int) $booking['id'], 'ICICI paid but booking closed · ' . $pnr,
                "Rs $amount paid (bank id $txnId) — " . $e->getMessage() . ' Refund or rebook by hand.', true);
            icici_intent_paid($it, $booking, 'HELD');
            return ['state' => 'held', 'booking' => $booking, 'message' => $e->getMessage()];
        }

        // Mark the row so staff can see it came signed from the bank.
        Database::query(
            'UPDATE payments SET match_hint = :h, match_note = :n, gateway_payload = :g
              WHERE booking_id = :b AND utr_number = :u',
            [
                'h' => icici_is_uat() ? 'icici_uat_test' : 'icici_paid',
                'n' => mb_substr($tag . ' · bank txn ' . $txnId . ' · Rs ' . ($bankAmt !== '' ? $bankAmt : $amount . ' (sent; the bank did not say)') . ' · via ' . strtolower($source), 0, 255),
                'g' => json_encode(['source' => $source, 'env' => ICICI_ENVIRONMENT, 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'b' => $booking['id'],
                'u' => $utr,
            ]
        );
        PayEvents::log((int) $booking['id'], $pnr, 'icici_paid');
        icici_log($source . '_RECORDED', ['pnr' => $pnr, 'txn' => $txnNo, 'bankTxn' => $txnId, 'amount' => $bankAmt, 'env' => ICICI_ENVIRONMENT]);
        icici_intent_paid($it, $booking, $code);
    }

    /* 19 Nov 2026 (owner: auto-confirm only on an authenticated provider success): PRODUCTION
       only, PayAuto confirms the booking (same gate a person uses; one ticket). UAT / any
       mismatch: stays in Verify Payments. pg2: this point is reached only with the bank's own
       Status Check SUC for this reference (kit 2.2 "confirm independently using the STATUS API"). */
    /* 25 Nov 2026 (mp1, icici_strict_fields_on, default on): the amount and the merchant id must
       be present AND equal (ours / the booking's); a currency, when sent, INR (or ISO 356).
       pg2 review: the amount is the BANK's own ($bankAmt) - never the one we sent. */
    $curGiven = strtoupper(trim((string) ($data['currencyCode'] ?? $data['currency'] ?? '')));
    if (Settings::getBool('icici_strict_fields_on', true)
        && ($bankAmt === '' || $mid === '' || $mid !== ICICI_MERCHANT_ID || abs((float) $bankAmt - (float) $expected) > 0.009
            || ($curGiven !== '' && $curGiven !== 'INR' && $curGiven !== '356'))) {
        icici_log($source . '_AUTOCONFIRM', ['pnr' => $pnr, 'ok' => false, 'why' => 'missing amount / merchant id, or a currency other than INR - left for a person']);
        return ['state' => 'success', 'booking' => icici_load_booking(null, (int) $booking['id']), 'message' => $already ? 'already recorded' : ''];
    }
    try {
        require_once INCLUDE_PATH . '/payauto.php';
        $cur = strtoupper((string) ($data['currencyCode'] ?? $data['currency'] ?? 'INR'));
        $cur = $cur === '356' ? 'INR' : $cur;                       // ISO 4217 numeric for INR
        $auto = PayAuto::confirmFromProvider((int) $booking['id'], 'icici', !icici_is_uat(), $txnId !== '' ? $txnId : $txnNo,
            $utr, (float) ($bankAmt !== '' ? $bankAmt : $expected), $cur);
        icici_log($source . '_AUTOCONFIRM', ['pnr' => $pnr, 'ok' => $auto['ok'], 'why' => $auto['why']]);
    } catch (Throwable $e) {
        icici_log($source . '_AUTOCONFIRM_ERROR', ['pnr' => $pnr, 'e' => $e->getMessage()]);
    }

    return ['state' => 'success', 'booking' => icici_load_booking(null, (int) $booking['id']), 'message' => $already ? 'already recorded' : ''];
}

/**
 * pg1: a signed Status Check for $ref, applied. pg2: the ONLY way ICICI money is recorded -
 * SUC goes to icici_apply_verified (idempotent: the same ICICI-<txnID> proof whoever asks),
 * a decline closes the attempt, "not found" after the attempt's window closes it as expired.
 *
 * @param array<string, mixed> $st icici_status_check($ref)
 * @return array{state:string, booking:?array, message:string}
 */
function icici_apply_status(string $ref, array $st, string $source = 'STATUS'): array
{
    if (empty($st['verified'])) {
        return ['state' => 'pending', 'booking' => null, 'message' => ''];
    }
    $state = (string) ($st['state'] ?? '');
    if ($state === 'failed') {
        $bid = icici_booking_id_from_txn($ref);
        $b   = $bid !== null ? icici_load_booking(null, $bid) : null;
        if ($b !== null) {
            return icici_note_failed($b, $ref, (string) ($st['code'] ?? '') !== '' ? (string) $st['code'] : (string) ($st['txnCode'] ?? ''), $source, (string) ($st['desc'] ?? ''));
        }
        return ['state' => 'failed', 'booking' => null, 'message' => (string) ($st['desc'] ?? '')];
    }
    if ($state !== 'success') {
        if (!empty($st['notFound'])) {
            $it = PayIntents::byRef($ref);
            if ($it !== null && strtotime((string) $it['expires_at']) < time()) {
                PayIntents::finish((int) $it['id'], 'expired', (string) ($st['code'] ?? 'NOTFOUND'));
            }
        }
        return ['state' => 'pending', 'booking' => null, 'message' => (string) ($st['desc'] ?? '')];
    }
    $d = (array) ($st['data'] ?? []);
    $data = [
        'responseCode'    => '0000',
        'merchantTxnNo'   => $ref,
        'txnID'           => (string) ($st['txnID'] ?? ''),
        'amount'          => (string) ($st['amount'] ?? ''),
        /* pg2: the bank's own reply must carry our merchant id (mp1 strict rule: a missing one is left for a person) */
        'merchantId'      => (string) ($d['merchantId'] ?? $d['merchantID'] ?? ''),
        'respDescription' => (string) ($st['desc'] ?? ''),
    ];
    if (isset($d['currencyCode'])) {
        $data['currencyCode'] = (string) $d['currencyCode'];
    }
    return icici_apply_verified($data, $source, true);
}

/**
 * pg2 (cron/expire.php, every 5 min): ask the bank about the online attempts nobody is
 * watching - a customer who paid and closed the page, a QR paid at 14:59, a payment that lands
 * after the hold ran out (then the office gets the "paid but booking closed" alert instead of
 * silence). At most $limit bank questions a run, one per attempt a minute; stops at the first
 * silence.
 *
 * pg2 review: every open attempt is asked in turn - the one asked longest ago first, an attempt
 * whose window closed 30 min ago before all others (it needs its last question) - so a busy hour
 * of new QRs never starves an old one. An attempt is closed as expired only after the bank was
 * asked about it AFTER its window (or a day later, whatever happened). An idle-fetched QR nobody
 * tapped ('upi_pre') is asked once, after its window, and closed.
 *
 * @return array{asked:int, paid:int, held:int, failed:int, expired:int}
 */
function icici_sweep_intents(int $limit = 10): array
{
    $out = ['asked' => 0, 'paid' => 0, 'held' => 0, 'failed' => 0, 'expired' => 0];
    if (!PayIntents::ready()) {
        return $out;
    }
    $max = PayIntents::MAX_CHECKS;
    try {
        $out['expired'] = (int) Database::run(
            "UPDATE pay_intents SET state = 'expired'
              WHERE state = 'open' AND provider = 'icici' AND expires_at < NOW() - INTERVAL 30 MINUTE
                AND ((last_check_at IS NOT NULL AND last_check_at > expires_at)
                     OR booking_id IS NULL OR kind NOT IN ('sale', 'upi_qr', 'upi_pre') OR checks >= {$max}
                     OR expires_at < NOW() - INTERVAL 1 DAY)"
        );
        $rows = Database::fetchAll(
            "SELECT id, ref, kind, expires_at FROM pay_intents
              WHERE state = 'open' AND provider = 'icici' AND booking_id IS NOT NULL AND checks < {$max}
                AND (kind IN ('sale', 'upi_qr') OR (kind = 'upi_pre' AND expires_at < NOW()))
                AND created_at < NOW() - INTERVAL 60 SECOND
                AND (last_check_at IS NULL OR last_check_at < NOW() - INTERVAL 60 SECOND)
              ORDER BY (kind = 'upi_pre') ASC, (expires_at < NOW() - INTERVAL 30 MINUTE) DESC,
                       COALESCE(last_check_at, created_at) ASC, id ASC
              LIMIT " . max(1, min(50, $limit))
        );
    } catch (Throwable $e) {
        return $out;
    }
    foreach ($rows as $r) {
        if (!PayIntents::claimCheck((int) $r['id'], 60)) {
            continue;
        }
        $st = icici_status_check((string) $r['ref'], 10);
        $out['asked']++;
        PayIntents::note((int) $r['id'], $st['code'] !== '' ? $st['code'] : $st['state']);
        $res = icici_apply_status((string) $r['ref'], $st, 'SWEEP');
        if (isset($out[$res['state'] === 'success' ? 'paid' : $res['state']])) {
            $out[$res['state'] === 'success' ? 'paid' : $res['state']]++;
        }
        /* the bank answered "not (yet) paid" after the window: that was the last question */
        $exp = strtotime((string) $r['expires_at']);
        if ($res['state'] === 'pending' && $st['verified'] && $exp !== false
            && ($exp < time() - 1800 || ((string) $r['kind'] === 'upi_pre' && $exp < time()))
            && PayIntents::finish((int) $r['id'], 'expired', $st['code'] !== '' ? $st['code'] : 'PENDING')) {
            $out['expired']++;
        }
        if (!$st['verified'] && $st['code'] === '') {
            break;                                        // the bank is not answering - next run
        }
    }
    return $out;
}

/* ---------------------------------------------------------------------
 * ic1 (31 Dec 2026): THE DOOR TO THE BANK.
 *
 * ICICI's payment page opens only for a browser that arrives FROM the web address registered with the
 * bank (https://www.shreehariglobal.in - the Referer of the visit). Measured on the live keys: from
 * .network, from WhatsApp, or with no address at all it answers "DOMAIN VALIDATION FAIL". So nobody is
 * sent to the bank by a bare redirect any more: the last page before the bank is always one of ours, on
 * the registered address (icici_bank_hop), and a visit on another door is brought there first.
 * --------------------------------------------------------------------- */

/** https, and the bank's own host (icicibank.com / icici.bank.in) - the only place the door opens to. */
function icici_is_bank_url(string $url): bool
{
    return str_starts_with(strtolower($url), 'https://')
        && preg_match('/(^|\.)(icicibank\.com|icici\.bank\.in)$/', strtolower((string) parse_url($url, PHP_URL_HOST))) === 1;
}

/** The registered address when THIS request is on another door ('' = already there, or a local test install). */
function icici_other_door(?string $here = null, ?string $app = null): string
{
    $site = defined('SITE_BASE_URL') ? rtrim((string) SITE_BASE_URL, '/') : '';
    if (!str_starts_with($site, 'https://')) {
        return '';
    }
    $want = strtolower((string) parse_url($site, PHP_URL_HOST));
    $here = strtolower((string) preg_replace('/:\d+$/', '', $here ?? (string) ($_SERVER['HTTP_HOST'] ?? '')));
    /* only on the server that really answers for that address - a copy elsewhere stays where it is */
    return $want !== strtolower((string) parse_url($app ?? APP_URL, PHP_URL_HOST)) || $here === $want ? '' : $site;
}

function icici_door_sign(string $bankUrl): string
{
    return hash_hmac('sha256', 'bank_go|' . $bankUrl, (string) APP_KEY);
}

/** A bank page as a link for a page on another door (the Pay Lab lives on .network): bank_go.php on the registered address. */
function icici_door_url(string $bankUrl): string
{
    $site = icici_other_door();
    if ($site === '' || !icici_is_bank_url($bankUrl)) {
        return $bankUrl;
    }
    return $site . '/payment/bank_go.php?u=' . rtrim(strtr(base64_encode($bankUrl), '+/', '-_'), '=') . '&s=' . icici_door_sign($bankUrl);
}

/** The last page before the bank: goes on by itself, with a button when the browser does not. */
function icici_bank_hop(string $bankUrl): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: strict-origin-when-cross-origin');   // the bank sees our address, never the page's query
    $u = icici_h($bankUrl);
    echo '<!doctype html><html lang="ne"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<meta name="robots" content="noindex"><meta name="referrer" content="strict-origin-when-cross-origin"><title>ICICI Bank</title>'
       . '<style>body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f7f8fb;color:#122445;margin:0;padding:16px;text-align:center}'
       . 'h1{font-size:20px;margin:72px 0 8px}p{color:#4c5b75;margin:0 0 22px}'
       . 'a{display:inline-block;background:#0d47c6;color:#fff;padding:15px 24px;border-radius:12px;text-decoration:none;font-weight:700}</style></head><body>'
       . '<h1>🔒 ICICI Bank खुल्दैछ…</h1><p>Opening the bank\'s secure page</p><a id="go" href="' . $u . '">बैंकको पेज खोल्नुहोस् · Open</a>'
       . '<script>location.replace(document.getElementById("go").href);</script></body></html>';
}

/** Small self-contained result page (the old redirect targets never existed). */
function icici_render_page(string $title, string $body, string $tone = 'ok'): void
{
    $color = ['ok' => '#0a7c2f', 'wait' => '#b26a00', 'bad' => '#b3261e'][$tone] ?? '#0a7c2f';
    $home  = 'https://www.shreehariglobal.in/';
    $wa    = '';
    try {
        $bizWa = Settings::officeWhatsApp();
        if ($bizWa !== '') {
            $wa = 'https://wa.me/' . rawurlencode($bizWa);
        }
    } catch (Throwable $e) {
    }
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="ne"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<meta name="robots" content="noindex">'
       . '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>'
       . '<style>body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f7f8fb;color:#111;margin:0;padding:16px}'
       . '.card{max-width:440px;margin:32px auto;background:#fff;border-radius:16px;padding:24px;box-shadow:0 4px 24px rgba(0,0,0,.06)}'
       . 'h1{font-size:21px;margin:0 0 12px;color:' . $color . '}p{line-height:1.55;margin:8px 0}code{background:#eef1f5;padding:2px 6px;border-radius:4px}'
       . '.btn{display:block;text-align:center;background:#0a7c2f;color:#fff;padding:14px;border-radius:12px;text-decoration:none;font-weight:600;margin:14px 0 0}'
       . '.wa{background:#128C7E}.test{background:#fff4e5;border:1px solid #f0c27a;border-radius:8px;padding:8px 10px;font-size:14px}</style></head><body><div class="card">'
       . '<h1>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>' . $body
       . ($wa !== '' ? '<a class="btn wa" href="' . htmlspecialchars($wa, ENT_QUOTES, 'UTF-8') . '">WhatsApp मा सम्पर्क</a>' : '')
       . '<a class="btn" href="' . $home . '">गृहपृष्ठ · Home</a>'
       . '</div></body></html>';
}

function icici_h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
