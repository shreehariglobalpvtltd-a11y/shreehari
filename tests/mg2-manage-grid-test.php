<?php
/**
 * =====================================================================
 *  mg2-manage-grid-test.php — 4 Dec 2026 (mg2, owner: "website / app ma
 *  admin agent panel jata kartai same, sajilo, ek click, animated; seat
 *  management ani agent card management pani thau ma hos").
 *
 *  admin/home.php shows "एक क्लिक व्यवस्थापन" (#mg2) under the Book button:
 *  big tiles for seats, shift seat, chalani, tickets, cards, card print,
 *  agents, हिसाब - each only when admin_nav() lets this login open it.
 *  Static checks + CLI renders as superadmin / agent / viewer with
 *  throw-away accounts (mg2t_*), deleted at the end.
 *
 *    php -c <ini> tests/mg2-manage-grid-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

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

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

$src = (string) file_get_contents(dirname(__DIR__) . '/admin/home.php');
$css = preg_match('~<style>(.*?)</style>~s', $src, $cm) === 1 ? $cm[1] : '';

echo "\n=== mg2: one-click manage grid on Home ===\n\n";
section('static');
foreach (['bus-control.php', 'seatmap.php', 'manifest.php', 'bookings.php', 'visiting-cards.php', 'card-print.php', 'people.php'] as $pg) {
    check("tile $pg is gated on admin_nav() (\$navOk)", str_contains($src, "isset(\$navOk['$pg'])     ? ['/admin/$pg'")
        || str_contains($src, "isset(\$navOk['$pg']) ? ['/admin/$pg'") || (bool) preg_match('~isset\(\$navOk\[\'' . preg_quote($pg, '~') . '\'\]\)\s+\? \[\'/admin/' . preg_quote($pg, '~') . '\'~', $src));
}
check('the हिसाब tile only when the hisab panel is drawn', str_contains($src, "\$hbOn && \$hbWho !== null ? ['#hisab'"));
check('tiles pop in one after another (mg2In + --i delay)', str_contains($css, '@keyframes mg2In') && str_contains($css, 'animation-delay:calc(var(--i,0) * 55ms)'));
check('prefers-reduced-motion: no animation, tiles visible', str_contains($css, '@media (prefers-reduced-motion:reduce){.mg2-t{animation:none;opacity:1;transform:none;transition:none}'));
check('tiles >= 72px tall, title >= 16px', (bool) preg_match('/\.mg2-t\{[^}]*min-height:7[2-9]px/', $css) && (bool) preg_match('/\.mg2-t b\{font-size:1[6-9]px/', $css));
check('Sajilo home: the grid moves with the Book button', str_contains($src, "var g = document.getElementById('mg2');") && str_contains($src, 'b.parentNode.insertBefore(g, b.nextSibling);'));

$tag = 'mg2t_';
$cleanup = static function () use ($tag): void {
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
$mk = static function (string $role) use ($tag): int {
    return (int) Database::insert('admins', ['username' => $tag . $role, 'password_hash' => password_hash('Mg2#' . $role . '2026x', PASSWORD_DEFAULT),
        'full_name' => 'Mg2 ' . ucfirst($role), 'phone' => null, 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0]);
};
$render = static function (int $id): string {
    $ini = (string) php_ini_loaded_file();
    return (string) shell_exec(escapeshellarg(PHP_BINARY) . ($ini !== '' ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__) . ' --render ' . $id . ' 2>&1');
};

try {
    $ids = ['superadmin' => $mk('superadmin'), 'agent' => $mk('agent'), 'viewer' => $mk('viewer')];
    foreach ($ids as $role => $id) {
        section("home.php as $role");
        $out = $render($id);
        $bad = preg_match('/Application error|Warning:|Notice:|Deprecated:|Fatal error|Uncaught/i', $out) === 1;
        check("$role: renders, no PHP warning", !$bad && str_contains($out, 'mg-me'), $bad ? mb_substr(strip_tags($out), 0, 300) : strlen($out) . ' bytes');
        $grid = preg_match('~<nav class="mg2" id="mg2"[^>]*>(.*?)</nav>~s', $out, $gm) === 1 ? $gm[1] : '';
        preg_match_all('~<a class="mg2-t" data-tone="[a-z]+" href="([^"]+)"~', $grid, $hm);
        $hrefs = $hm[1] ?? [];
        echo '        tiles: ' . implode(' ', $hrefs) . "\n";
        if ($role === 'superadmin') {
            foreach (['/admin/bus-control.php', '/admin/seatmap.php', '/admin/manifest.php', '/admin/bookings.php', '/admin/visiting-cards.php', '/admin/card-print.php', '/admin/people.php'] as $h) {
                check("superadmin: tile $h", in_array($h, $hrefs, true));
            }
            check('superadmin: card tile says एजेन्ट कार्ड', str_contains($grid, '<b>एजेन्ट कार्ड</b>'));
            $pHero = strpos($out, 'id="h2Book"'); $pGrid = strpos($out, 'id="mg2"');
            check('superadmin: grid right after the Book button', $pHero !== false && $pGrid !== false && $pHero < $pGrid);
        } elseif ($role === 'agent') {
            check('agent: grid shown', $grid !== '');
            check('agent: own card tile (मेरो कार्ड), no card print, no people', str_contains($grid, '<b>मेरो कार्ड</b>')
                && !in_array('/admin/card-print.php', $hrefs, true) && !in_array('/admin/people.php', $hrefs, true));
            check('agent: मेरा टिकट', str_contains($grid, '<b>मेरा टिकट</b>'));
        } else {
            check('viewer: no office-only tiles', !in_array('/admin/people.php', $hrefs, true) && !in_array('/admin/card-print.php', $hrefs, true));
        }
        $navOkLike = true;
        foreach ($hrefs as $h) {
            if ($h !== '#hisab' && !str_contains($out, 'href="' . $h)) { $navOkLike = false; }
        }
        check("$role: every tile is a real link", $navOkLike);
    }
} catch (Throwable $ex) {
    check('no exception', false, get_class($ex) . ': ' . $ex->getMessage());
}
$cleanup();
check('clean-up: no test account left', (int) Database::scalar('SELECT COUNT(*) FROM admins WHERE username LIKE :u', ['u' => $tag . '%'], 0) === 0);
echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
