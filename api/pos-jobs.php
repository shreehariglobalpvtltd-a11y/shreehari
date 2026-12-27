<?php
/**
 * /api/pos-jobs.php - a counter's printer reached through the server (sf1, 27 Dec 2026; includes/posjobs.php). Selling staff only.
 *   GET  ?desk=AMD&station=UUID[&print=1][&kiosk=KEY]  this device prints for that counter: what is waiting for it
 *   GET  ?state=UUID                       how my own print job went        GET ?on=1  which counters have a printer on now
 *   POST {action:'print', uuid, pnr, desk}   {action:'done', uuid, desk, ok, note}   {action:'ask', uuid, desk, ok, pnr?}
 */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/posjobs.php';
require_once INCLUDE_PATH . '/ticketactions.php';

try {
    header('Cache-Control: no-store');
    $staff = Auth::staffActive();
    if ($staff === null || !Auth::isSellingStaff()) {
        Response::error('लगइन गर्नुहोस् · Sign in', 401);
    }
    if (!PosJobs::ready()) {
        Response::error('यो सुविधा server मा तयार छैन · Not ready on the server', 503);
    }
    $me = (int) $staff['id'];
    if (session_status() === PHP_SESSION_ACTIVE && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        session_write_close();                                   // asked every few seconds: never in front of a sale
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        Security::requireRateLimit('pos_jobs', 'admin:' . $me, 400, 300);
        if (isset($_GET['on'])) {
            Response::success(['on' => array_keys(PosJobs::stations())]);
        }
        if (isset($_GET['state'])) {
            $s = PosJobs::state(PosJobs::uuid($_GET['state']), $me);
            $s === null ? Response::error('?', 404) : Response::success($s);
        }
        $desk = strtoupper(trim((string) ($_GET['desk'] ?? '')));
        $uid  = PosJobs::uuid($_GET['station'] ?? '');
        if ($uid === '' || !PosJobs::mayServe($staff, $desk)) {
            Response::error('यो काउन्टर तपाईंको होइन · Not your counter', 403);
        }
        Response::success(PosJobs::poll($desk, $uid, $staff, preg_match('/^[a-z0-9]{10,24}$/', (string) ($_GET['kiosk'] ?? '')) === 1 ? (string) $_GET['kiosk'] : '', !empty($_GET['print'])));
    }

    Security::requireCsrf();
    Security::requireRateLimit('pos_jobs_w', 'admin:' . $me, 120, 300);
    $in   = Response::input();
    $uid  = PosJobs::uuid($in['uuid'] ?? '');
    $desk = strtoupper(trim(is_scalar($in['desk'] ?? null) ? (string) $in['desk'] : ''));
    if ($uid === '' || CounterDesk::get($desk) === null) {
        Response::error('काउन्टर मिलेन · Unknown counter', 422);
    }
    switch ((string) ($in['action'] ?? '')) {
        case 'print':
            $pnr   = strtoupper(trim(is_scalar($in['pnr'] ?? null) ? (string) $in['pnr'] : ''));
            $b     = Security::isValidPnr($pnr) ? BookingService::findByPnr($pnr) : null;
            $scope = Auth::bookingScopeAdminId();
            if ($b === null || (string) $b['status'] !== 'confirmed' || ($scope !== null && (int) $b['sold_by_admin_id'] !== $scope) || !CounterDesk::bookingVisible((int) $b['id'])) {
                Response::error('टिकट भेटिएन · Ticket not found', 404);
            }
            if ((string) ($b['counter_code'] ?? '') !== $desk && !PosJobs::mayServe($staff, $desk)) {
                Response::error('यो काउन्टरमा छाप्न मिल्दैन · Not allowed at this counter', 403);
            }
            Response::success(PosJobs::send($uid, $desk, $pnr, $me));
        case 'done':
        case 'ask':
            if (!PosJobs::mayServe($staff, $desk)) {
                Response::error('यो काउन्टर तपाईंको होइन · Not your counter', 403);
            }
            $pnr = is_string($in['pnr'] ?? null) && Security::isValidPnr(strtoupper($in['pnr'])) ? strtoupper($in['pnr']) : null;
            Response::success(['ok' => PosJobs::finish($uid, $desk, !empty($in['ok']), Security::clean(is_scalar($in['note'] ?? null) ? (string) $in['note'] : '', 190), $in['action'] === 'ask' ? 'ask' : 'print', $pnr)]);
    }
    Response::error('?', 422);
} catch (Throwable $e) {
    Response::serverError($e);
}
