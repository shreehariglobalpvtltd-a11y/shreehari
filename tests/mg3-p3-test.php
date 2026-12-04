<?php
/**
 * =====================================================================
 *  mg3-p3-test.php — 5 Dec 2026 (mg3 pick p3): on a date with TWO buses
 *  on one route (the daily bus = slot 1, an extra bus = slot 2), the three
 *  seat links must open the RIGHT bus, so they carry ?sid=:
 *    - admin/bus-control.php  card "Seat map"      -> seatmap.php?...&sid=<card sid>
 *    - admin/manifest.php     "Add ticket"         -> seatmap.php?...&sid=<trip sid>
 *    - admin/home.php         per-trip "सिट"        -> seatmap.php?sid=<sid>
 *                             (no seatmap.php in the menu -> bus-control.php?date=..#trip<sid>)
 *  Static checks + CLI renders as a throw-away superadmin (mg3p3t_*), on a
 *  throw-away route (route_code MG3P3T) with a slot-1 and a slot-2 schedule
 *  today. Everything is deleted at the end.
 *
 *    php -c <ini> tests/mg3-p3-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

if (($argv[1] ?? '') === '--render') {
    $page = (string) ($argv[3] ?? 'home.php');
    if (!preg_match('/^[a-z0-9-]+\.php$/', $page)) { echo "BAD PAGE\n"; exit(2); }
    $qs = (string) ($argv[4] ?? '');
    parse_str($qs, $get);
    $_GET = $get; $_REQUEST = $get; $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME']    = '/admin/' . $page;
    $_SERVER['PHP_SELF']       = '/admin/' . $page;
    $_SERVER['REQUEST_URI']    = '/admin/' . $page . ($qs !== '' ? '?' . $qs : '');
    $_SERVER['QUERY_STRING']   = $qs;
    $_SERVER['HTTP_HOST']      = 'localhost';
    require_once dirname(__DIR__) . '/includes/bootstrap.php';
    ob_start();
    @session_start();
    $a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => (int) ($argv[2] ?? 0)]);
    if ($a === null) { echo "NO ACCOUNT\n"; exit(2); }
    $_SESSION[ADMIN_SESSION_KEY] = [
        'id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) $a['full_name'],
        'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time(),
        'must_change_pw' => false, 'via_otp' => false,
    ];
    register_shutdown_function(static function (): void { $o = (string) ob_get_clean(); echo $o; });
    require dirname(__DIR__) . '/admin/' . $page;
    exit;
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

$root = dirname(__DIR__);
$bc   = (string) file_get_contents($root . '/admin/bus-control.php');
$mf   = (string) file_get_contents($root . '/admin/manifest.php');
$hm   = (string) file_get_contents($root . '/admin/home.php');
$sm   = (string) file_get_contents($root . '/admin/seatmap.php');

echo "\n=== mg3-p3: seat links carry sid (2-bus date opens the right bus) ===\n\n";
section('static');
check('bus-control: card query $q carries the card sid', str_contains($bc, "\$q     = http_build_query(['date' => \$date, 'sid' => \$sid, 'route' => (int) \$d['route_id']]);"));
check('bus-control: Seat map button uses $q (sid in the link)', str_contains($bc, 'href="/admin/seatmap.php?<?= $e($q) ?>"><?= pc_icon(\'seat\') ?>Seat map</a>'));
check('bus-control: old route+date-only Seat map link is gone', !str_contains($bc, "seatmap.php?<?= \$e(http_build_query(['date' => \$date, 'route' => (int) \$d['route_id']])) ?>"));
check('bus-control: cards carry id="trip<sid>" (home fallback anchor)', str_contains($bc, '<section class="pc-card" id="trip<?= $sid ?>">'));
check('manifest: Add ticket carries sid = $trip[schedule_id]', str_contains($mf, "seatmap.php?<?= Security::e(http_build_query(['route' => \$routeId, 'date' => \$date, 'sid' => (int) \$trip['schedule_id']])) ?>\"><?= pc_icon('plus') ?> Add ticket</a>"));
check('manifest: Add ticket still only when a trip is picked', (bool) preg_match('~<\?php if \(\$trip !== null\): \?>\s*<\?php /\* mg3-p3[^*]*\*/ \?>\s*<a class="btn" href="<\?= \$base \?>/admin/seatmap\.php~', $mf));
check('home: सिट -> seatmap.php?sid= when seatmap.php is in the menu', str_contains($hm, "if (\$btn === 'seat' && isset(\$navOk['seatmap.php'])) {")
    && str_contains($hm, "'<a href=\"/admin/seatmap.php?sid=' . (int) \$t['sid'] . '\">सिट</a>'"));
check('home: else bus-control.php?date=..#trip<sid>', str_contains($hm, "} elseif (\$btn === 'seat' && isset(\$navOk['bus-control.php'])) {")
    && str_contains($hm, "'<a href=\"/admin/bus-control.php?date=' . \$e(\$t['travel_date']) . '#trip' . (int) \$t['sid'] . '\">सिट</a>'"));
check('seatmap: still resolves route + date from ?sid=', str_contains($sm, "\$sidReq = (int) (\$_REQUEST['sid'] ?? 0);")
    && str_contains($sm, "\$routeId = \$sidRow !== null ? (int) \$sidRow['route_id']"));

/* ---- throw-away data ------------------------------------------------ */
$tag  = 'mg3p3t_';
$code = 'MG3P3T';
$cleanup = static function () use ($tag, $code): void {
    foreach (Database::fetchAll('SELECT id FROM routes WHERE route_code = :c', ['c' => $code]) as $r) {
        $rid = (int) $r['id'];
        foreach (Database::fetchAll('SELECT id FROM schedules WHERE route_id = :r', ['r' => $rid]) as $s) {
            foreach (['seat_holds' => 'schedule_id', 'seat_blocks' => 'schedule_id'] as $t => $c) {
                try { Database::delete($t, $c . ' = :i', ['i' => (int) $s['id']]); } catch (Throwable $e) {}
            }
        }
        try { Database::delete('schedules', 'route_id = :r', ['r' => $rid]); } catch (Throwable $e) {}
        try { Database::delete('routes', 'id = :r', ['r' => $rid]); } catch (Throwable $e) {}
    }
    foreach (Database::fetchAll('SELECT id FROM admins WHERE username LIKE :u', ['u' => $tag . '%']) as $r) {
        $id = (int) $r['id'];
        foreach (['ap_members' => 'admin_id', 'admin_profiles' => 'admin_id', 'admin_sessions' => 'admin_id', 'agent_ledger' => 'agent_admin_id'] as $t => $c) {
            try { Database::delete($t, $c . ' = :i', ['i' => $id]); } catch (Throwable $e) {}
        }
        Database::delete('admins', 'id = :i', ['i' => $id]);
    }
};
$cleanup();
register_shutdown_function($cleanup);

$render = static function (int $id, string $page, string $qs): string {
    $ini = (string) php_ini_loaded_file();
    return (string) shell_exec(escapeshellarg(PHP_BINARY) . ($ini !== '' ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__)
        . ' --render ' . $id . ' ' . escapeshellarg($page) . ' ' . escapeshellarg($qs) . ' 2>&1');
};
$clean = static fn(string $out): bool => preg_match('/Application error|Warning:|Notice:|Deprecated:|Fatal error|Uncaught/i', $out) !== 1;

try {
    $date = (string) Database::scalar('SELECT CURDATE()', [], date('Y-m-d'));
    $adm  = (int) Database::insert('admins', ['username' => $tag . 'superadmin', 'password_hash' => password_hash('Mg3#p3super2026x', PASSWORD_DEFAULT),
        'full_name' => 'Mg3 P3 Super', 'phone' => null, 'role' => 'superadmin', 'is_active' => 1, 'must_change_pw' => 0]);
    $rid  = (int) Database::insert('routes', ['route_code' => $code, 'from_city' => 'Mg3From', 'to_city' => 'Mg3To', 'coach_type' => 'sleeper',
        'dep_time' => '00:00:01', 'arr_time' => '23:00:00', 'day_offset' => 1, 'base_fare' => 1000, 'is_active' => 1, 'sort_order' => 9999]);
    $sid1 = (int) Database::insert('schedules', ['route_id' => $rid, 'travel_date' => $date, 'slot' => 1, 'total_seats' => 40, 'seats_booked' => 0, 'status' => 'scheduled', 'is_blocked' => 0]);
    $sid2 = (int) Database::insert('schedules', ['route_id' => $rid, 'travel_date' => $date, 'slot' => 2, 'total_seats' => 40, 'seats_booked' => 0, 'status' => 'scheduled', 'is_blocked' => 0]);
    check('setup: route + slot 1 + slot 2 on one date', $adm > 0 && $rid > 0 && $sid1 > 0 && $sid2 > 0, "date $date, sid1 $sid1, sid2 $sid2");

    /* ---- bus-control ---- */
    section('bus-control.php as superadmin');
    $out = $render($adm, 'bus-control.php', http_build_query(['date' => $date]));
    check('bus-control: renders, no PHP warning', $clean($out) && str_contains($out, 'id="trip' . $sid2 . '"'), $clean($out) ? strlen($out) . ' bytes' : mb_substr(strip_tags($out), 0, 300));
    $card = static function (string $html, int $sid): string {
        $p = strpos($html, 'id="trip' . $sid . '"');
        if ($p === false) { return ''; }
        $q = strpos($html, '<section class="pc-card" id="trip', $p + 10);
        return substr($html, $p, $q === false ? 20000 : $q - $p);
    };
    $seatHref = static function (string $html): string {
        return preg_match('~href="(/admin/seatmap\.php\?[^"]*)"><svg[^>]*>.*?</svg>Seat map</a>~s', $html, $m) === 1
            ? html_entity_decode($m[1], ENT_QUOTES)
            : (preg_match('~href="(/admin/seatmap\.php\?[^"]*)"[^>]*>(?:(?!</a>).)*Seat map</a>~s', $html, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES) : '');
    };
    $h1 = $seatHref($card($out, $sid1));
    $h2 = $seatHref($card($out, $sid2));
    check('bus-control: slot-1 card Seat map has sid=' . $sid1, str_contains($h1, 'sid=' . $sid1 . '&') || str_ends_with($h1, 'sid=' . $sid1), $h1);
    check('bus-control: slot-2 card Seat map has sid=' . $sid2, str_contains($h2, 'sid=' . $sid2 . '&') || str_ends_with($h2, 'sid=' . $sid2), $h2);

    /* ---- the slot-2 Seat map link really opens bus 2 ---- */
    section('seatmap.php from the slot-2 link');
    $qs2 = (string) parse_url($h2, PHP_URL_QUERY);
    $sm2 = $h2 !== '' ? $render($adm, 'seatmap.php', $qs2) : '';
    check('seatmap: renders, no PHP warning', $sm2 !== '' && $clean($sm2), $sm2 !== '' && !$clean($sm2) ? mb_substr(strip_tags($sm2), 0, 300) : strlen($sm2) . ' bytes');
    $onChip = preg_match('~<a class="sm-bus on"[^>]*aria-current="page">\s*<b>Bus (\d+)~', $sm2, $cm) === 1 ? (int) $cm[1] : 0;
    check('seatmap: the "on" bus chip is Bus 2', $onChip === 2, 'on chip = Bus ' . $onChip);
    check('seatmap: its forms keep sid=' . $sid2, str_contains($sm2, '<input type="hidden" name="sid" value="' . $sid2 . '">') || str_contains($sm2, 'var _pollSid   = ' . $sid2 . ';'));
    $qs1 = (string) parse_url($h1, PHP_URL_QUERY);
    $sm1 = $h1 !== '' ? $render($adm, 'seatmap.php', $qs1) : '';
    $onChip1 = preg_match('~<a class="sm-bus on"[^>]*aria-current="page">\s*<b>Bus (\d+)~', $sm1, $cm) === 1 ? (int) $cm[1] : 0;
    check('seatmap: the slot-1 link opens Bus 1', $onChip1 === 1, 'on chip = Bus ' . $onChip1);

    /* ---- manifest ---- */
    section('manifest.php?sid=<slot 2> as superadmin');
    $mo = $render($adm, 'manifest.php', http_build_query(['date' => $date, 'sid' => $sid2]));
    check('manifest: renders, no PHP warning', $clean($mo) && str_contains($mo, 'Add ticket'), $clean($mo) ? strlen($mo) . ' bytes' : mb_substr(strip_tags($mo), 0, 300));
    $add = preg_match('~href="[^"]*(/admin/seatmap\.php\?[^"]*)">(?:(?!</a>).)*Add ticket</a>~s', $mo, $am) === 1 ? html_entity_decode($am[1], ENT_QUOTES) : '';
    parse_str((string) parse_url($add, PHP_URL_QUERY), $aq);
    check('manifest: Add ticket has sid=' . $sid2 . ' (+ route, date)', (int) ($aq['sid'] ?? 0) === $sid2 && (int) ($aq['route'] ?? 0) === $rid && ($aq['date'] ?? '') === $date, $add);

    /* ---- home ---- */
    section('home.php as superadmin');
    $ho = $render($adm, 'home.php', '');
    check('home: renders, no PHP warning', $clean($ho) && str_contains($ho, 'mg-me'), $clean($ho) ? strlen($ho) . ' bytes' : mb_substr(strip_tags($ho), 0, 300));
    $inTrips = str_contains($ho, 'Mg3From');
    check('home: the test trips are in the today list', $inTrips);
    check('home: सिट opens seatmap.php?sid=' . $sid2, str_contains($ho, '<a href="/admin/seatmap.php?sid=' . $sid2 . '">सिट</a>'));
    check('home: सिट opens seatmap.php?sid=' . $sid1, str_contains($ho, '<a href="/admin/seatmap.php?sid=' . $sid1 . '">सिट</a>'));
    check('home: no old date-only सिट link', !str_contains($ho, '">सिट</a>') || !preg_match('~<a href="/admin/bus-control\.php\?date=[0-9-]+">सिट</a>~', $ho));
    check('home: चलानी still carries sid', str_contains($ho, '/admin/manifest.php?date=' . $date . '&amp;sid=' . $sid2 . '">चलानी</a>'));

    /* ---- home fallback (no seatmap.php in the menu) - the same closure body, run on a fake menu ---- */
    section('home: fallback when seatmap.php is not in the menu');
    if (preg_match("~(if \(\\\$btn === 'seat' && isset\(\\\$navOk\['seatmap\.php'\]\)\) \{.*?\} elseif \(\\\$btn === 'seat'.*?\n        \})~s", $hm, $fm) === 1) {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $runSeat = static function (array $navOk) use ($fm, $e, $date, $sid2): string {
            $h = ''; $btn = 'seat'; $t = ['sid' => $sid2, 'travel_date' => $date];
            eval($fm[1] . ';');
            return $h;
        };
        $fb = $runSeat(['bus-control.php' => true]);
        check('fallback: bus-control.php?date=..#trip' . $sid2, $fb === '<a href="/admin/bus-control.php?date=' . $date . '#trip' . $sid2 . '">सिट</a>', $fb);
        $both = $runSeat(['bus-control.php' => true, 'seatmap.php' => true]);
        check('both allowed: seatmap wins', $both === '<a href="/admin/seatmap.php?sid=' . $sid2 . '">सिट</a>', $both);
        check('neither allowed: no सिट button', $runSeat([]) === '');
    } else {
        check('fallback: seat block found in home.php', false);
    }
} catch (Throwable $ex) {
    check('no exception', false, get_class($ex) . ': ' . $ex->getMessage());
}
$cleanup();
check('clean-up: no test route / schedule / account left',
    (int) Database::scalar('SELECT COUNT(*) FROM routes WHERE route_code = :c', ['c' => $code], 0) === 0
    && (int) Database::scalar('SELECT COUNT(*) FROM admins WHERE username LIKE :u', ['u' => $tag . '%'], 0) === 0);
echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
