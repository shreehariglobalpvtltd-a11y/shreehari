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
require_once __DIR__ . '/icici_config.php';

/** Bank codes that mean the money was taken. */
const ICICI_SUCCESS_CODES = ['0', '00', '000', '0000', 'P1000'];
/** Bank codes that mean "still in progress". */
const ICICI_PENDING_CODES = ['P0030', 'U1000', 'R1001'];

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
function icici_verify_response_hash(array $d): bool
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
    foreach ([['', 'true'], ['', '1'], ['false', 'true']] as [$f, $t]) {
        $text = '';
        foreach ($keys as $k) {
            $v = $d[$k];
            $text .= is_array($v) ? (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                : (is_bool($v) ? ($v ? $t : $f) : (string) $v);
        }
        if (hash_equals(hash_hmac('sha256', $text, (string) ICICI_SECRET_KEY), $recv)) {
            return true;
        }
    }
    return false;
}

/**
 * pg1: one HTTPS POST to the bank; the raw answer text, or null. A test config may define
 * icici_test_transport() instead (never present on the server).
 */
function icici_http_post(string $url, string $body, string $contentType): ?string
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
        CURLOPT_HTTPHEADER     => ['Content-Type: ' . $contentType, 'Accept: application/json'],
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 20,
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
 * @return array{state: string, verified: bool, code: string, txnCode: string, txnStatus: string,
 *               amount: string, txnID: string, desc: string, data: array<string, mixed>}
 *   state: success | pending | failed | unknown (no answer, or not signed by the bank)
 */
function icici_status_check(string $originalTxnNo): array
{
    $out = ['state' => 'unknown', 'verified' => false, 'code' => '', 'txnCode' => '', 'txnStatus' => '',
            'amount' => '', 'txnID' => '', 'desc' => '', 'data' => []];
    if (preg_match('/^[A-Za-z0-9_]{4,40}$/', $originalTxnNo) !== 1 || !defined('ICICI_URL_COMMAND')
        || !function_exists('icici_generate_secure_hash')) {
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
    $raw = icici_http_post(ICICI_URL_COMMAND . '?reqType=JSON', (string) json_encode($req, JSON_UNESCAPED_SLASHES), 'application/json');
    $d   = $raw !== null ? icici_decode_json($raw) : null;
    if ($d === null) {
        icici_log('STATUS_NO_ANSWER', ['txn' => $originalTxnNo]);
        return $out;
    }
    $mid = (string) ($d['merchantId'] ?? '');
    $out['verified']  = icici_verify_response_hash($d) && ($mid === '' || $mid === (string) ICICI_MERCHANT_ID);
    $out['code']      = (string) ($d['responseCode'] ?? '');
    $out['txnCode']   = (string) ($d['txnResponseCode'] ?? '');
    $out['txnStatus'] = strtoupper((string) ($d['txnStatus'] ?? ''));
    $out['amount']    = (string) ($d['amount'] ?? '');
    $out['txnID']     = (string) ($d['txnID'] ?? '');
    $out['desc']      = (string) ($d['txnRespDescription'] ?? $d['respDescription'] ?? '');
    $out['data']      = $d;
    $okCodes = ['0', '00', '000', '0000'];
    if (!$out['verified']) {
        $out['state'] = 'unknown';
    } elseif ($out['txnStatus'] === 'SUC' || (in_array($out['txnCode'], $okCodes, true) && in_array($out['code'], $okCodes, true))) {
        $out['state'] = 'success';
    } elseif (in_array($out['code'], ICICI_PENDING_CODES, true) || in_array($out['txnStatus'], ['PEN', 'PND', 'INI', 'REQ'], true)) {
        $out['state'] = 'pending';
    } elseif (in_array($out['txnStatus'], ['REJ', 'FAI', 'FAIL', 'ERR', 'EXP'], true)
        || in_array($out['code'], ['039', 'P0031', 'P9505', 'P0039', 'P1100'], true)) {
        $out['state'] = 'failed';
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
    /* expiry: minutes ("1440" on UAT) or "dd/mm/YYYY HH:ii:ss" (kit) - our own window is at most 15 min */
    $exp = (string) ($d['respBody']['expiry'] ?? '');
    $at  = ctype_digit($exp) ? time() + 60 * (int) $exp : (int) (DateTime::createFromFormat('d/m/Y H:i:s', $exp, new DateTimeZone('Asia/Kolkata')) ?: new DateTime('+15 minutes'))->format('U');
    icici_log('QR_CREATED', ['ref' => $ref, 'amount' => $amount]);
    return ['upi' => $upi, 'ref' => $ref, 'expiresAt' => min($at, time() + 900)];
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
    return number_format((float) ($booking['total_amount'] ?? 0), 2, '.', '');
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
    if ((float) ($booking['total_amount'] ?? 0) < 1) {
        return 'Amount not set.';
    }
    return '';
}

function icici_admin_alert(?int $bookingId, string $title, string $body): void
{
    try {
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
 * Apply one bank result (return page or webhook). Idempotent: the return
 * POST and the webhook both arrive for the same payment.
 *
 * @return array{state:string, booking:?array, message:string}
 *   state: success | pending | failed | orphan (signed, booking unknown) | invalid (bad hash/merchant)
 */
function icici_apply_result(array $data, string $source): array
{
    /* pg1: the tolerant check (a boolean false is '' in the bank's own hash) */
    if (!icici_verify_response_hash($data)) {
        icici_log($source . '_HASH_MISMATCH', $data);
        return ['state' => 'invalid', 'booking' => null, 'message' => 'Security check failed.'];
    }
    return icici_apply_verified($data, $source, false);
}

/**
 * pg1: the same result, already signed - from the return page / advice (after
 * icici_apply_result's hash check) or from icici_status_check() ($statusConfirmed = true:
 * the Status Check API itself said SUC for this amount, so no second check is made).
 *
 * @return array{state:string, booking:?array, message:string}
 */
function icici_apply_verified(array $data, string $source, bool $statusConfirmed): array
{
    if (icici_is_lab_ref((string) ($data['merchantTxnNo'] ?? ''))) {
        /* a Pay Lab test (UAT): no booking, no office alert */
        icici_log($source . '_LAB', ['txn' => (string) $data['merchantTxnNo'], 'code' => (string) ($data['responseCode'] ?? '')]);
        return ['state' => 'orphan', 'booking' => null, 'message' => 'lab'];
    }

    $code   = (string) ($data['responseCode'] ?? $data['adviceResponseCode'] ?? '');
    $txnNo  = (string) ($data['merchantTxnNo'] ?? '');
    $txnId  = (string) ($data['txnID'] ?? '');
    $amount = (string) ($data['amount'] ?? '');
    $mid    = (string) ($data['merchantId'] ?? '');

    if ($mid !== '' && $mid !== ICICI_MERCHANT_ID) {
        icici_log($source . '_WRONG_MERCHANT', $data);
        return ['state' => 'invalid', 'booking' => null, 'message' => 'Wrong merchant.'];
    }

    $bookingId = icici_booking_id_from_txn($txnNo);
    $booking   = $bookingId !== null ? icici_load_booking(null, $bookingId) : null;
    if ($booking === null) {
        icici_log($source . '_UNKNOWN_BOOKING', $data);
        if (in_array($code, ICICI_SUCCESS_CODES, true)) {
            icici_admin_alert(null, 'ICICI: money for an unknown booking',
                "txn $txnNo / bank id $txnId / Rs $amount — check and refund by hand.");
        }
        // Signed but not ours to match: 'orphan' so the webhook still answers 200 (no retry storm).
        return ['state' => 'orphan', 'booking' => null, 'message' => 'Booking not found.'];
    }
    $pnr = (string) $booking['pnr'];

    if (in_array($code, ICICI_PENDING_CODES, true)) {
        icici_log($source . '_PENDING', ['pnr' => $pnr, 'txn' => $txnNo, 'code' => $code]);
        return ['state' => 'pending', 'booking' => $booking, 'message' => (string) ($data['respDescription'] ?? '')];
    }
    if (!in_array($code, ICICI_SUCCESS_CODES, true)) {
        icici_log($source . '_FAILED', ['pnr' => $pnr, 'txn' => $txnNo, 'code' => $code, 'desc' => $data['respDescription'] ?? '']);
        PayEvents::log((int) $booking['id'], $pnr, 'icici_fail');
        return ['state' => 'failed', 'booking' => $booking, 'message' => (string) ($data['respDescription'] ?? '')];
    }

    // ---- success from here: the bank says money was taken ----
    $utr = 'ICICI-' . ($txnId !== '' ? $txnId : $txnNo);
    $p   = $booking['_payment'] ?? null;

    // Already recorded (return + webhook both land here) — nothing to do.
    if ($p !== null && (string) ($p['utr_number'] ?? '') === $utr) {
        return ['state' => 'success', 'booking' => $booking, 'message' => 'already recorded'];
    }

    $expected = icici_amount_for($booking);
    if ($amount !== '' && abs((float) $amount - (float) $expected) > 0.009) {
        icici_log($source . '_AMOUNT_MISMATCH', ['pnr' => $pnr, 'paid' => $amount, 'expected' => $expected, 'txn' => $txnNo]);
        icici_admin_alert((int) $booking['id'], 'ICICI amount mismatch · ' . $pnr,
            "Paid Rs $amount but booking is Rs $expected (bank id $txnId). Check by hand.");
        return ['state' => 'failed', 'booking' => $booking, 'message' => 'Amount mismatch — our office will contact you.'];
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
            "Rs $amount paid (bank id $txnId) — " . $e->getMessage() . ' Refund or rebook by hand.');
        return ['state' => 'failed', 'booking' => $booking, 'message' => $e->getMessage()];
    }

    // Mark the row so staff can see it came signed from the bank.
    Database::query(
        'UPDATE payments SET match_hint = :h, match_note = :n, gateway_payload = :g
          WHERE booking_id = :b AND utr_number = :u',
        [
            'h' => icici_is_uat() ? 'icici_uat_test' : 'icici_paid',
            'n' => mb_substr($tag . ' · bank txn ' . $txnId . ' · Rs ' . $amount . ' · via ' . strtolower($source), 0, 255),
            'g' => json_encode(['source' => $source, 'env' => ICICI_ENVIRONMENT, 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'b' => $booking['id'],
            'u' => $utr,
        ]
    );
    PayEvents::log((int) $booking['id'], $pnr, 'icici_paid');
    icici_log($source . '_RECORDED', ['pnr' => $pnr, 'txn' => $txnNo, 'bankTxn' => $txnId, 'amount' => $amount, 'env' => ICICI_ENVIRONMENT]);

    /* 19 Nov 2026 (owner: auto-confirm only on an authenticated provider success): the secure
       hash and merchant id were verified above, the booking id is bound into merchantTxnNo and
       the amount equals bookings.total_amount. In PRODUCTION only, PayAuto confirms the booking
       (same gate a person uses; one ticket). UAT / any mismatch: stays in Verify Payments. */
    /* 25 Nov 2026 (mp1, icici_strict_fields_on, default on): a signed payload that leaves out
       the amount or the merchant id is never auto-confirmed - the checks above skip a missing
       field, so PayAuto would have been handed the EXPECTED amount. Both must be present AND
       equal (ours / the booking's). The currency is checked only when ICICI sends one (nothing
       shows the PG always returns it): present = INR (or ISO 356), else left for a person.
       The proof is already recorded; a person approves it in Verify Payments. */
    $curGiven = strtoupper(trim((string) ($data['currencyCode'] ?? $data['currency'] ?? '')));
    if (Settings::getBool('icici_strict_fields_on', true)
        && ($amount === '' || $mid === '' || $mid !== ICICI_MERCHANT_ID || abs((float) $amount - (float) $expected) > 0.009
            || ($curGiven !== '' && $curGiven !== 'INR' && $curGiven !== '356'))) {
        icici_log($source . '_AUTOCONFIRM', ['pnr' => $pnr, 'ok' => false, 'why' => 'missing amount / merchant id, or a currency other than INR - left for a person']);
        return ['state' => 'success', 'booking' => icici_load_booking(null, (int) $booking['id']), 'message' => ''];
    }
    /* pg1 (30 Nov 2026, ICICI kit section 2.2: "the final transaction status should always be
       confirmed independently using the STATUS API rather than relying solely on the return
       redirect"): in PRODUCTION the bank's own Status Check must say SUC for this very amount
       before PayAuto may confirm. No answer / pending / another amount = the proof stays for a
       person in Verify Payments (nothing is lost - it is already recorded above). */
    if (!icici_is_uat() && !$statusConfirmed && Settings::getBool('icici_status_gate_on', true)) {
        $st = icici_status_check($txnNo);
        if ($st['state'] !== 'success' || ($st['amount'] !== '' && abs((float) $st['amount'] - (float) $expected) > 0.009)) {
            icici_log($source . '_AUTOCONFIRM', ['pnr' => $pnr, 'ok' => false, 'why' => 'status check said ' . $st['state'] . ' ' . $st['code'] . ' - left for a person']);
            return ['state' => 'success', 'booking' => icici_load_booking(null, (int) $booking['id']), 'message' => ''];
        }
    }
    try {
        require_once INCLUDE_PATH . '/payauto.php';
        $cur = strtoupper((string) ($data['currencyCode'] ?? $data['currency'] ?? 'INR'));
        $cur = $cur === '356' ? 'INR' : $cur;                       // ISO 4217 numeric for INR
        $auto = PayAuto::confirmFromProvider((int) $booking['id'], 'icici', !icici_is_uat(), $txnId !== '' ? $txnId : $txnNo,
            $utr, (float) ($amount !== '' ? $amount : $expected), $cur);
        icici_log($source . '_AUTOCONFIRM', ['pnr' => $pnr, 'ok' => $auto['ok'], 'why' => $auto['why']]);
    } catch (Throwable $e) {
        icici_log($source . '_AUTOCONFIRM_ERROR', ['pnr' => $pnr, 'e' => $e->getMessage()]);
    }

    return ['state' => 'success', 'booking' => icici_load_booking(null, (int) $booking['id']), 'message' => ''];
}

/**
 * pg1: a signed Status Check that said SUC for $ref is recorded exactly like the bank's own
 * advice (idempotent with the return page and the webhook - the same ICICI-<txnID> proof).
 *
 * @param array<string, mixed> $st icici_status_check($ref)
 * @return array{state:string, booking:?array, message:string}
 */
function icici_apply_status(string $ref, array $st, string $source = 'STATUS'): array
{
    if (($st['state'] ?? '') !== 'success' || empty($st['verified'])) {
        return ['state' => ($st['state'] ?? '') === 'failed' ? 'failed' : 'pending', 'booking' => null, 'message' => (string) ($st['desc'] ?? '')];
    }
    $d = (array) ($st['data'] ?? []);
    $data = [
        'responseCode'    => '0000',
        'merchantTxnNo'   => $ref,
        'txnID'           => (string) ($st['txnID'] ?? ''),
        'amount'          => (string) ($st['amount'] ?? ''),
        'merchantId'      => (string) ($d['merchantId'] ?? ICICI_MERCHANT_ID),
        'respDescription' => (string) ($st['desc'] ?? ''),
    ];
    if (isset($d['currencyCode'])) {
        $data['currencyCode'] = (string) $d['currencyCode'];
    }
    return icici_apply_verified($data, $source, true);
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
