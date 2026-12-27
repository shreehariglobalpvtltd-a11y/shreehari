<?php
/**
 * admin/ticket-80mm.php?pnr=… — the counter's 80 mm thermal receipt
 * (15 Oct 2026, SmartBook v5 §11). Opens the print dialog by itself; the
 * A4 ticket stays the PDF (download-ticket.php). Same facts as the ticket:
 * PNR + verify QR (the scanner reads it), route, date, pickup + reporting
 * time, berths, total, payment state, the one cancellation policy and the
 * helpline. Staff only; an agent prints only what they sold.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('bookings.view');
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/boarding.php';
require_once INCLUDE_PATH . '/sitefacts.php';
require_once INCLUDE_PATH . '/seats.php';

$pnr = strtoupper(trim((string) ($_GET['pnr'] ?? '')));
$b   = Security::isValidPnr($pnr) ? BookingService::findByPnr($pnr) : null;
$scope = Auth::bookingScopeAdminId();
if ($b === null || ($scope !== null && (int) $b['sold_by_admin_id'] !== $scope)
    || !CounterDesk::bookingVisible((int) $b['id'])) {
    http_response_code(404);
    exit('Ticket not found.');
}
if ((string) $b['status'] !== 'confirmed') {
    exit('This booking is not confirmed yet — no ticket to print.');
}
require_once INCLUDE_PATH . '/ticketactions.php';
TicketActions::auditPrint($pnr, '80mm');
require_once INCLUDE_PATH . '/slip80.php';
echo Slip80::html($b, $admin);
