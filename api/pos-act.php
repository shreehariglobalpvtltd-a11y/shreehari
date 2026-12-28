<?php
/**
 * /api/pos-act.php - everything the ticket POS does with one ticket or one bus (tl1, 27 Dec 2026). Selling staff only; the
 * rules are in includes/posact.php and in the panel functions it calls. An agent: only what they sold.
 *   GET  ?pnr=PNR   the ticket card        GET ?bus=SID   { where, links:{p,c} }
 *   POST {action:'pay',pnr,mode,ref}   {action:'move',pnr,sid,from,to}   {action:'quote',pnr,seats?}   {action:'cancel',pnr,seats?,reason[,expect]}   expect = the refund that was shown
 *        {action:'note',pnr,text}   {action:'check',code[,sid]}   {action:'board',pnr[,sid,note,idok,cash]}   {action:'newlink',sid}
 *        multipart {action:'photo',pnr,kind:'id'|'pay',file[,pax]}
 */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/posact.php';
require_once INCLUDE_PATH . '/offlinequeue.php';

try {
    header('Cache-Control: no-store');
    $staff = Auth::staffActive();
    if ($staff === null || !Auth::isSellingStaff() || !Auth::can('bookings.view')) {
        Response::error('लगइन गर्नुहोस् · Sign in', 401);
    }
    $me = (int) $staff['id'];
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();                 // a look: never in front of a sale
        }
        Security::requireRateLimit('pos_act', 'admin:' . $me, 240, 300);
        if (isset($_GET['bus'])) {
            Response::success(PosAct::bus((int) $_GET['bus']));
        }
        Response::success(PosAct::card(PosAct::booking($_GET['pnr'] ?? '')));
    }

    Security::requireCsrf();
    Security::requireRateLimit('pos_act_w', 'admin:' . $me, 120, 300);
    $in  = Response::input();
    $str = static fn(string $k): string => is_scalar($in[$k] ?? null) ? (string) $in[$k] : '';
    $act = $str('action');
    if ($act === '' && $in === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        Response::error('फोटो धेरै ठूलो भयो · That file is too large', 413);      // PHP drops the whole form over post_max_size
    }
    if ($act !== 'check' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();                     // check remembers what was scanned; the rest only read
    }
    $send = static function (array $r, array $more = []): never {
        $m = (string) ($r['message'] ?? '');
        unset($r['message'], $r['booking']);
        Response::success($r + $more, $m);
    };
    /* the answer and the paper first, the WhatsApp messages after it (as a sale does) */
    if (in_array($act, ['pay', 'cancel', 'photo'], true)) {
        EventBus::hold();
        OfflineQueue::afterReply([]);
    }
    switch ($act) {
        case 'pay':
            $r = PosAct::pay(PosAct::booking($in['pnr'] ?? ''), $str('mode'), $str('ref'), $staff);
            $send($r, ['card' => PosAct::card($r['booking']), 'slip' => PosAct::slip($r['booking'], $staff)]);
        case 'move':
            $r = PosAct::move(PosAct::booking($in['pnr'] ?? ''), (int) $str('sid'), $str('from'), $str('to'), $staff);
            $send($r, ['slip' => PosAct::slip($r['booking'], $staff)]);
        case 'swap':
            $r = PosAct::swap(PosAct::booking($in['pnr'] ?? ''), PosAct::booking($in['pnr2'] ?? ''), (int) $str('sid'), $in, $staff);
            $send($r);
        case 'quote':
            $send(PosAct::quote(PosAct::booking($in['pnr'] ?? ''), $in['seats'] ?? null));
        case 'cancel':
            $send(PosAct::cancel(PosAct::booking($in['pnr'] ?? ''), $in['seats'] ?? null, $str('reason'), $staff, is_numeric($in['expect'] ?? null) ? (float) $in['expect'] : null));
        case 'edit':
            $r = PosAct::edit(PosAct::booking($in['pnr'] ?? ''), is_array($in['names'] ?? null) ? $in['names'] : [], $str('phone'), $str('address'), $staff);
            $send($r, ['slip' => $r['changed'] > 0 ? PosAct::slip($r['booking'], $staff) : '']);
        case 'note':
            $send(PosAct::note(PosAct::booking($in['pnr'] ?? ''), $str('text'), $staff));
        case 'photo':
            $send(PosAct::photo(PosAct::booking($in['pnr'] ?? ''), $str('kind'), is_array($_FILES['file'] ?? null) ? $_FILES['file'] : null, (int) $str('pax'), $staff));
        case 'check':
            $send(PosAct::check($str('code'), (int) $str('sid'), $staff));
        case 'board':
            $send(PosAct::board($in['pnr'] ?? '', (int) $str('sid'), ['note' => $str('note'), 'idok' => !empty($in['idok']), 'cash' => !empty($in['cash'])], $staff));
        case 'newlink':
            Response::success(PosAct::newLink((int) $str('sid')), 'नयाँ लिङ्क बन्यो, पुरानो बन्द भयो · New link made, the old ones stopped');
    }
    Response::error('?', 422);
} catch (PosActRefused $e) {
    Response::error($e->getMessage(), $e->http);
} catch (PDOException $e) {
    Response::serverError($e);
} catch (RuntimeException $e) {                    // a rule of the engine, in words the counter may read
    Response::error(PosAct::nepali($e->getMessage()), 422);
} catch (Throwable $e) {
    Response::serverError($e);
}
