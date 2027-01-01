<?php
/**
 * /api/pos-door.php - the ticket POS's own sign-in (pe1, 28 Dec 2026).
 *   GET                       { counters: [{code, name}] }   the open counters, for the picker
 *   POST {counter, pin}       a counter by its PIN (includes/deskpin.php)
 *   POST {id, password}       an agent by ID / mobile and password, or the PIN in the same box (lp1)
 *                              (includes/easylogin.php, the portal's own door)
 * The office signs in on the full page (WhatsApp code, 2FA). Every lock and budget is the one the portal uses.
 */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
foreach (['deskpin', 'easylogin', 'loginlog'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }

try {
    header('Cache-Control: no-store');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        Security::requireRateLimit('pos_door_list', Security::clientIp(), 60, 300);
        Response::success(['counters' => array_values(array_map(static fn(array $d): array => ['code' => (string) $d['code'], 'name' => (string) $d['name']], CounterDesk::all(true)))]);
    }
    Security::requirePost();
    Security::requireCsrf();
    Security::requireRateLimit('pos_door_ip', Security::clientIp(), 40, 600);
    $in = Response::input();
    $s  = static fn(string $k): string => is_scalar($in[$k] ?? null) ? (string) $in[$k] : '';
    if ($s('counter') !== '') {
        $r = DeskPin::open($s('counter'), $s('pin'));
    } else {
        if (!EasyLogin::on()) {
            Response::error('यो login बन्द छ — "पूरा login" बाट खोल्नुहोस् · Use the full sign-in.', 403);
        }
        $id = mb_substr(trim($s('id')), 0, 60);
        $pw = mb_substr($s('password'), 0, 120);
        $r  = ['ok' => false];
        if (preg_match('/^(\d{4}|\d{6})$/', $pw) === 1 && EasyLogin::pickOn()) {   // lp1: four or six digits = the PIN
            $r = EasyLogin::pickAttempt('agent', $id, $pw);
        }
        if (!$r['ok']) {
            $p = EasyLogin::attempt('agent', $id, $pw);
            $r = $p['ok'] || empty($r['error']) ? $p : $r;
        }
    }
    if (!$r['ok']) {
        Response::error((string) ($r['error'] ?? 'मिलेन'), 401);
    }
    if (Auth::admin() === null) {   // lg1: held for one WhatsApp check, or 2FA
        Response::error('यो फोनमा पहिलो पटक — "पूरा login" थिचेर WhatsApp ले एक पटक पुष्टि गर्नुहोस् · First time here: use the full sign-in once.', 401);
    }
    Response::success(['ok' => 1]);
} catch (PDOException $e) {
    Response::serverError($e);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 422);
} catch (Throwable $e) {
    Response::serverError($e);
}
