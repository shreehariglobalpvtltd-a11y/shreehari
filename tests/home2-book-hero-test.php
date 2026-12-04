<?php
/**
 * =====================================================================
 *  home2-book-hero-test.php — 4 Dec 2026 (home2, owner: "ticket kaatna
 *  one click mai home page main animate hos" + "pahile first page mai
 *  table-wise herna milthyo ... ek click mai pahile jastai").
 *
 *  admin/home.php now opens with:
 *    - ONE big animated "🎫 टिकट काट्नुहोस् · Book ticket" button under the
 *      greeting, above the tiles -> the 'n' tile's own $bookHref, shown
 *      only with the 'n' tile's permission (quick-ticket.php in the menu)
 *    - "आजका टिकट · Today's tickets": the last 8 bookings made today that
 *      this login may see (bookings.view; an agent = own sales only; a
 *      desk-isolated counter = own desk), View / Edit / Ticket per row
 *
 *  Static checks on the source + CLI renders (the mc1-home-test --render
 *  way) as a superadmin, an agent and a viewer, with throw-away accounts
 *  (home2_*) and two throw-away bookings made "today" (PNR H2T…), all
 *  deleted again at the end.
 *
 *    php -c <ini> tests/home2-book-hero-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- child mode: render admin/home.php for one account with a hand-built session ---- */
if (($argv[1] ?? '') === '--render') {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME']    = '/admin/home.php';
    $_SERVER['REQUEST_URI']    = '/admin/home.php';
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
    require dirname(__DIR__) . '/admin/home.php';
    exit;
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/ticket.php';   // admin/_guard.php loads it for the page; the test builds the expected key with it

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

$src = (string) file_get_contents(dirname(__DIR__) . '/admin/home.php');
$css = preg_match('~<style>(.*?)</style>~s', $src, $cm) === 1 ? $cm[1] : '';

echo "\n=== home2: one-click Book ticket + today's tickets on Home (admin/home.php) ===\n\n";

section('static: the Book ticket hero');
check('the hero uses the n tile\'s permission (quick-ticket.php in the menu) and its $bookHref',
    str_contains($src, "\$h2Book    = isset(\$navOk['quick-ticket.php']);")
    && str_contains($src, "'n' => isset(\$navOk['quick-ticket.php']) ? [\$bookHref,")
    && str_contains($src, '<a class="h2-book" id="h2Book" href="<?= $e($bookHref) ?>"'));
check('Nepali first, then English: "🎫 टिकट काट्नुहोस् · Book ticket"',
    str_contains($src, 'aria-label="टिकट काट्नुहोस् · Book ticket"') && str_contains($src, '🎫</i>')
    && str_contains($src, '<b>टिकट काट्नुहोस्</b><small>· Book ticket</small>'));
check('full width, >= 72px tall, brand orange #ea580c on a navy key',
    (bool) preg_match('/\.h2-book\{[^}]*width:100%[^}]*min-height:7[2-9]px[^}]*border-bottom:4px solid #0B1F44[^}]*#ea580c/', $css));
check('a gentle attention loop of about 2.5 s (pulse + shine)',
    (bool) preg_match('/\.h2-book\{[^}]*animation:h2Pulse 2\.5s[^}]*\}/', $css) && str_contains($css, 'animation:h2Shine 2.5s')
    && str_contains($css, '@keyframes h2Pulse') && str_contains($css, '@keyframes h2Shine'));
check('prefers-reduced-motion stops every hero animation',
    str_contains($css, '@media (prefers-reduced-motion:reduce){.h2-book,.h2-book::after{animation:none}'));
check('hero text is large (>= 19px) so white on the orange passes as large text', (bool) preg_match('/\.h2-book-tx b\{font-size:2[2-9]px/', $css)
    && (bool) preg_match('/\.h2-book-tx small\{font-size:(19|2\d)px[^}]*font-weight:700/', $css));

section("static: today's tickets");
check('the block only for bookings.view ($canTk) and only when its query ran', str_contains($src, '<?php if ($canTk && $h2Ok): ?>')
    && str_contains($src, '$canTk   = Auth::can(\'bookings.view\');'));
check('scoped like admin/bookings.php: agent = own sales, desk isolation via shg_booking_trip_filters',
    str_contains($src, "\$h2W[] = 'b.sold_by_admin_id = :h2Scope';") && str_contains($src, 'shg_booking_trip_filters($h2W, $h2P, []);')
    && str_contains($src, '$scopeId = Auth::bookingScopeAdminId();'));
check('one query on the created_at index, LIMIT 8, in try/catch',
    str_contains($src, "\$h2W = ['b.created_at >= CURDATE()', 'b.created_at < CURDATE() + INTERVAL 1 DAY'];")
    && (bool) preg_match('/ORDER BY b\.created_at DESC, b\.id DESC\s+LIMIT 8",/', $src)
    && (bool) preg_match('/\$h2Ok = true;\s*\} catch \(Throwable \$ex\) \{\s*\$h2Rows = \[\];\s*\$h2Ok   = false;/', $src));
check('bilingual heading + columns', str_contains($src, 'आजका टिकट <small>Today\'s tickets</small>') && str_contains($src, 'यात्रु · Passenger')
    && str_contains($src, 'रुट / समय · Route / time') && str_contains($src, 'सिट · Seats') && str_contains($src, 'रकम · Amount') && str_contains($src, 'स्थिति · Status'));
check('row buttons: View (booking-view.php), Edit (bookings.edit + open), Ticket (Ticket::downloadUrl)',
    str_contains($src, "\$bView = '/admin/booking-view.php?pnr=' . rawurlencode(\$bPnr);") && str_contains($src, '👁 हेर्नुहोस् · View')
    && str_contains($src, '<?php if ($h2CanEdit && $bOpen): ?>') && str_contains($src, '$bTk = Ticket::downloadUrl($bPnr);') && str_contains($src, '🎫 टिकट · Ticket'));
check('own phone layout (cards), so _guard.php\'s automatic card-table stays away', str_contains($src, '<table class="h2-tbl no-card">')
    && str_contains($css, '@media (max-width:700px){') && str_contains($css, 'grid-template-areas:"pax st" "rt amt" "pnr seat" "act act"'));
check('rows >= 52px, buttons >= 48px', str_contains($css, '.h2-tbl td{height:52px;') && (bool) preg_match('/\.h2-go a\{[^}]*min-height:48px;min-width:48px/', $css)
    && (bool) preg_match('/\.h2-head a\{[^}]*min-height:48px/', $css));
preg_match_all('/\n\s*([^{}\n]*\.h2-[^{}\n]*)\{([^}]*)\}/', $css, $rules, PREG_SET_ORDER);
$small = [];
foreach ($rules as $r) {
    if (preg_match_all('/font-size:(\d+(?:\.\d+)?)px/', $r[2], $fs)) {
        foreach ($fs[1] as $px) { if ((float) $px < 14) { $small[] = trim($r[1]) . ' ' . $px . 'px'; } }
    }
}
check('no text under 14px in any home2 rule', $rules !== [] && $small === [], implode('; ', $small));
check('dated comments', substr_count($src, '4 Dec 2026 (home2)') >= 4);

/* ---------------- renders ---------------- */
$tag = 'home2_' . getmypid() . '_';
$pnrPfx = 'H2T' . substr((string) getmypid(), -4);
$cleanup = static function () use ($tag, $pnrPfx): void {
    foreach (Database::fetchAll('SELECT id FROM bookings WHERE pnr LIKE :p', ['p' => $pnrPfx . '%']) as $r) {
        foreach (['tickets', 'booking_passengers'] as $t) {
            try { Database::delete($t, 'booking_id = :i', ['i' => (int) $r['id']]); } catch (Throwable $e) {}
        }
        try { Database::delete('bookings', 'id = :i', ['i' => (int) $r['id']]); } catch (Throwable $e) {}
    }
    foreach (Database::fetchAll('SELECT id FROM admins WHERE username LIKE :u', ['u' => $tag . '%']) as $r) {
        $id = (int) $r['id'];
        foreach (['ap_members' => 'admin_id', 'admin_profiles' => 'admin_id', 'admin_sessions' => 'admin_id', 'agent_ledger' => 'agent_admin_id'] as $t => $c) {
            try { Database::delete($t, $c . ' = :i', ['i' => $id]); } catch (Throwable $e) {}
        }
        Database::delete('admins', 'id = :i', ['i' => $id]);
    }
};
register_shutdown_function($cleanup);

$mk = static function (string $role) use ($tag): int {
    return (int) Database::insert('admins', ['username' => $tag . $role, 'password_hash' => password_hash('H2#' . $role . '2026x', PASSWORD_DEFAULT),
        'full_name' => 'Home2 ' . ucfirst($role), 'phone' => null, 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0]);
};
$mkBooking = static function (string $pnr, int $soldBy, string $pax) : int {
    $id = (int) Database::insert('bookings', ['pnr' => $pnr, 'contact_phone' => '9800000000', 'status' => 'confirmed', 'total_amount' => 2300,
        'sold_by_admin_id' => $soldBy, 'source' => 'admin', 'created_at' => date('Y-m-d H:i:s')]);
    Database::insert('booking_passengers', ['booking_id' => $id, 'passenger_ref' => $pnr . '-1', 'seat_no' => 'A1', 'full_name' => $pax]);
    Database::insert('tickets', ['booking_id' => $id, 'ticket_number' => $pnr, 'qr_payload' => $pnr, 'qr_hash' => hash('sha256', $pnr), 'issued_at' => date('Y-m-d H:i:s')]);
    return $id;
};
$render = static function (int $id): string {
    $php = PHP_BINARY;
    $ini = (string) php_ini_loaded_file();
    $cmd = escapeshellarg($php) . ($ini !== '' ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__) . ' --render ' . $id . ' 2>&1';
    return (string) shell_exec($cmd);
};

try {
    $ids = ['superadmin' => $mk('superadmin'), 'agent' => $mk('agent'), 'viewer' => $mk('viewer')];
    $pnrOffice = $pnrPfx . 'OF';
    $pnrAgent  = $pnrPfx . 'AG';
    $mkBooking($pnrOffice, $ids['superadmin'], 'Home2 Office Pax');
    $mkBooking($pnrAgent, $ids['agent'], 'Home2 Agent Pax');

    foreach ($ids as $role => $id) {
        section("home.php as $role (CLI)");
        $out = $render($id);
        $bad = preg_match('/Application error|Warning:|Notice:|Deprecated:|Fatal error|Uncaught/i', $out) === 1;
        check("$role: renders, no PHP warning", !$bad && str_contains($out, 'mg-me'), $bad ? mb_substr(strip_tags($out), 0, 300) : strlen($out) . ' bytes');
        $hero  = preg_match('~<a class="h2-book" id="h2Book" href="([^"]+)"[^>]*>(.*?)</a>~s', $out, $hm) === 1;
        $today = preg_match('~<section class="h2-today" id="h2Today"[^>]*>(.*?)</section>~s', $out, $tm) === 1 ? $tm[1] : '';
        $nTile = preg_match('~<a class="os-app" href="([^"]+)" data-tone="[a-z]+">\s*<i aria-hidden="true"><svg[^>]*>.*?</svg></i><b>नयाँ बुकिङ</b>~s', $out, $nm) === 1 ? $nm[1] : '';

        if ($role === 'viewer') {
            check('viewer: no Book ticket button when the n tile is not there either', !$hero && $nTile === '');
            check('viewer (no bookings.view): no today\'s tickets block, no PNR', $today === '' && !str_contains($out, $pnrOffice) && !str_contains($out, $pnrAgent));
            continue;
        }
        check("$role: the Book ticket button is there", $hero);
        check("$role: one click = the n tile's own page", $hero && $nTile !== '' && $hm[1] === $nTile, ($hm[1] ?? '') . ' vs ' . $nTile);
        $pMe = strpos($out, '<section class="mg-me"'); $pHero = strpos($out, 'id="h2Book"'); $pToday = strpos($out, 'id="h2Today"'); $pGrid = strpos($out, '<nav class="os-grid"');
        check("$role: order = greeting, Book ticket, today's tickets, tiles", $pMe !== false && $pHero !== false && $pToday !== false && $pGrid !== false
            && $pMe < $pHero && $pHero < $pToday && $pToday < $pGrid);
        check("$role: today's tickets block with its bilingual heading + See all (today)", str_contains($today, 'आजका टिकट <small>Today\'s tickets</small>')
            && str_contains($today, '/admin/bookings.php?from=' . date('Y-m-d') . '&amp;to=' . date('Y-m-d')));
        $mine  = $role === 'agent' ? $pnrAgent : $pnrOffice;
        check("$role: its own booking of today is listed with passenger, amount, status", str_contains($today, '>' . $mine . '</a>')
            && str_contains($today, $role === 'agent' ? 'Home2 Agent Pax' : 'Home2 Office Pax') && str_contains($today, 'पक्का · Confirmed'));
        check("$role: View opens booking-view.php for that PNR", str_contains($today, 'href="/admin/booking-view.php?pnr=' . $mine . '"'));
        check("$role: Ticket = the keyed download link of that PNR", str_contains($today, 'download-ticket.php?pnr=' . $mine . '&amp;k=' . Ticket::downloadToken($mine)));
        if ($role === 'agent') {
            check('agent: never sees the office\'s booking (scope not widened)', !str_contains($out, $pnrOffice) && !str_contains($out, 'Home2 Office Pax'));
        } else {
            check('superadmin: sees every booking of today (the agent\'s too) and the Edit button', str_contains($today, '>' . $pnrAgent . '</a>')
                && str_contains($today, 'href="/admin/booking-view.php?pnr=' . $pnrOffice . '#edit"'));
            check('superadmin: at most 8 rows', substr_count($today, '<td class="c-pnr">') <= 8 && substr_count($today, '<td class="c-pnr">') >= 2);
        }
    }
} catch (Throwable $ex) {
    check('no exception', false, get_class($ex) . ': ' . $ex->getMessage());
}

$cleanup();
$left = (int) Database::scalar('SELECT COUNT(*) FROM admins WHERE username LIKE :u', ['u' => $tag . '%'], 0)
      + (int) Database::scalar('SELECT COUNT(*) FROM bookings WHERE pnr LIKE :p', ['p' => $pnrPfx . '%'], 0);
check('clean-up: no test account or booking left', $left === 0);

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
