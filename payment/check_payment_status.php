<?php
/**
 * ICICI Payment Gateway - Check Transaction Status (staff only, 6 Oct 2026)
 * shreehariglobal.in
 *
 * Signed-in admin/staff only (it used to answer anyone with the bank's raw reply).
 *   https://www.shreehariglobal.in/payment/check_payment_status.php?txn_no=SHG436T20261006003228123
 *
 * Read-only: shows what the bank says. It does not change the booking —
 * the return page / webhook record payments, and staff confirm them.
 */

declare(strict_types=1);

require_once __DIR__ . '/icici_booking.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

/* 16 Nov 2026 (G1): staffActive(), not admin() - a session on a temporary password
   (must_change_pw) asks the bank nothing until the password is changed. */
if (Auth::staffActive() === null) {
    $tempPw = Auth::admin() !== null;
    http_response_code($tempPw ? 403 : 401);
    echo json_encode(['error' => $tempPw ? 'Change your temporary password first' : 'Staff sign-in required']);
    exit;
}

$merchantTxnNo = trim((string) ($_GET['txn_no'] ?? $_POST['txn_no'] ?? ''));
if (icici_booking_id_from_txn($merchantTxnNo) === null && !preg_match('/^[A-Za-z0-9_]{6,40}$/', $merchantTxnNo)) {
    http_response_code(400);
    echo json_encode(['error' => 'valid txn_no parameter required']);
    exit;
}

/* pg1 (30 Nov 2026): the kit's own Status Check form (a new request number, originalTxnNo = the
   sale; no txnDate). The old form here - the same number twice plus txnDate - was refused on
   UAT with P1006 "Secure hash does not match". Still read-only: nothing on the booking changes. */
$st = icici_status_check($merchantTxnNo);
if ($st['data'] === []) {
    http_response_code(502);
    echo json_encode(['error' => 'API call failed']);
    exit;
}

$status = ['success' => 'SUCCESS', 'pending' => 'PENDING', 'failed' => 'FAILED'][$st['state']] ?? 'UNKNOWN';

$bid = icici_booking_id_from_txn($merchantTxnNo);
$pnr = $bid !== null ? (string) Database::scalar('SELECT pnr FROM bookings WHERE id = :i', ['i' => $bid], '') : '';

echo json_encode([
    'status'        => $status,
    'signed'        => $st['verified'],
    'environment'   => ICICI_ENVIRONMENT,
    'pnr'           => $pnr,
    'responseCode'  => $st['code'],
    'txnStatus'     => $st['txnStatus'],
    'description'   => $st['desc'],
    'merchantTxnNo' => $merchantTxnNo,
    'txnID'         => $st['txnID'],
    'amount'        => $st['amount'],
    'paymentMode'   => (string) ($st['data']['paymentMode'] ?? ''),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
