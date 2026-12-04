<?php
/**
 * =====================================================================
 *  mg3-p2-test.php — 5 Dec 2026 (mg3 pick p2): admin/seatmap.php popover pass.
 *
 *   (A) after a seat action the page lands back on the map (#smMap) and the
 *       result shows as a bottom toast (popover POST only, sm_from=map; quick
 *       forms, assign-agent and GET flashes keep their place at the top);
 *   (B) tap-to-move: "सिट सार्ने" in a booked seat's popover, then tap the new
 *       free seat — posts the SAME 'transfer' action (seat + to_seat);
 *   (C) ♀ women seat toggle in the popover, only for routes.edit (SM_POLICY);
 *   (D) Nepali-first labels, notes >= 14px, rows >= 44px, motion only when welcome.
 *
 *  Static checks + CLI renders (GET and a POST with a stale CSRF token, which
 *  changes nothing) as superadmin / agent with throw-away accounts (mg3p2t_*),
 *  deleted at the end. The inline script is syntax-checked with node if present.
 *
 *    php -c <ini> tests/mg3-p2-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

if (($argv[1] ?? '') === '--render') {
    $method = (string) ($argv[4] ?? 'GET');
    $sid    = (int) ($argv[3] ?? 0);
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['SCRIPT_NAME']    = '/admin/seatmap.php';
    $_SERVER['REQUEST_URI']    = '/admin/seatmap.php?sid=' . $sid;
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
    $_GET = ['sid' => $sid];
    $_POST = [];
    if ($method === 'POST') {
        // A stale token: the page refuses the action ("Session expired"), so
        // nothing in the database moves - but the flash is a POST flash.
        $_POST = [CSRF_TOKEN_NAME => 'stale-mg3p2', 'action' => 'transfer', 'seat' => 'L1', 'to_seat' => 'L2'];
        // 'map' = posted by the popover (#seatActForm); anything else = a quick form.
        if (($argv[5] ?? '') === 'map') { $_POST['sm_from'] = 'map'; }
    }
    $_REQUEST = $_GET + $_POST;
    register_shutdown_function(static function (): void { $o = (string) ob_get_clean(); echo $o; });
    chdir(dirname(__DIR__) . '/admin');
    require dirname(__DIR__) . '/admin/seatmap.php';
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

$src = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__) . '/admin/seatmap.php'));
$css = preg_match('~<style>(.*?)</style>~s', $src, $cm) === 1 ? $cm[1] : '';

echo "\n=== mg3-p2: seat map popover pass ===\n\n";
section('A · land back on the map + toast');
check('map wrapper carries id="smMap"', str_contains($src, '<div class="seatmap-visual" id="smMap">'));
check("submitSeatAction posts back to the same URL + '#smMap'", str_contains($src, "f.action = location.pathname + location.search + '#smMap';"));
check('toast class only after a POST from the popover (sm_from=map)', str_contains($src, "\$smToast = (\$_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'\n        && (string) (\$_POST['sm_from'] ?? '') === 'map';")
    && str_contains($src, '<input type="hidden" name="sm_from" value="map">')
    && str_contains($src, "(\$smToast ? ' sm-toast\" role=\"status\" aria-live=\"polite\" id=\"smToast\""));
check('toast: fixed above the bottom bar, 15px, >= 48px tall, z 90', (bool) preg_match('~\.flash\.sm-toast\{position:fixed;left:12px;right:12px;bottom:calc\(76px \+ env\(safe-area-inset-bottom,0px\)\);z-index:90;~', $css)
    && (bool) preg_match('~\.flash\.sm-toast\{[^}]*font-size:15px;min-height:48px~', $css));
check('toast fade only when motion is welcome (OS + data-motion)', str_contains($css, "@media (prefers-reduced-motion:no-preference){\n  html:not([data-motion=\"reduced\"]) .flash.sm-toast{transition:opacity .35s ease}"));
check('toast hides itself (5 s ok), skips the fade when calm', str_contains($src, "setTimeout(hide, t.getAttribute('data-kind') === 'ok' ? 5000 : 10000);")
    && str_contains($src, "if (calm) { t.remove(); return; }") && str_contains($src, "getAttribute('data-motion') === 'reduced'"));

section('B · tap-to-move');
check('#seatActForm carries to_seat + on', str_contains($src, '<input type="hidden" name="to_seat" id="seatActTo" value="">')
    && str_contains($src, '<input type="hidden" name="on" id="seatActOn" value="">'));
check('"सिट सार्ने" starts move mode (not the dropdown)', str_contains($src, "smBtn('🔁','सिट सार्ने · Change seat',function(){smMoveStart(seat, seatLbl);})"));
check('move banner + 48px Cancel', str_contains($src, 'नयाँ खाली सिट थिच्नुहोस् · Tap the new free seat') && str_contains($src, '✕ रद्द · Cancel')
    && (bool) preg_match('~\.sm-move-bar button\{min-height:48px~', $css));
$pMove = strpos($src, 'if (smMove) {'); $pSel = strpos($src, 'if (smOn) { if (smPickable(this))'); $pOpen = strpos($src, "      openSeatMenu(this);\n    });");
check('tile click: select mode, then move mode, then the popover', $pSel !== false && $pMove !== false && $pOpen !== false && $pSel < $pMove && $pMove < $pOpen);
check("move: only an open seat, posts 'transfer' with to_seat", str_contains($src, "if (this.dataset.status === 'open') {")
    && str_contains($src, "submitSeatAction('transfer', from, {to: this.dataset.seat});")
    && str_contains($src, "document.getElementById('seatActTo').value     = opts.to || '';"));
check('move: a taken seat says "Free seats only"', str_contains($src, "smMoveSay('खाली सिट मात्र · Free seats only', true);"));
check('move: green outline; pulse only when motion is welcome', str_contains($css, '.sm-moving .seat-open{outline:3px solid #16a34a')
    && str_contains($css, "@media (prefers-reduced-motion:no-preference){\n  html:not([data-motion=\"reduced\"]) .sm-moving .seat-open{animation:smMovePulse"));
check('dropdown fallback kept (prefillTransfer + Transfer pane)', str_contains($src, 'function prefillTransfer(seat){') && str_contains($src, "prefillTransfer(s);")
    && str_contains($src, 'data-qa-pane="transfer"'));
check('backend transfer branch reads seat + to_seat (unchanged)', str_contains($src, "\$to    = strtoupper(Security::clean(\$_POST['to_seat'] ?? '', 10));")
    && str_contains($src, "Seats::transferSeat(\$scheduleId, \$seat, \$to, \$coach, (int) \$admin['id']"));

section('C · ♀ in the popover');
$pPol = strpos($src, '$canPolicy = Auth::can(\'routes.edit\');'); $pJs = strpos($src, "var SM_POLICY    = <?= \$canPolicy ? 'true' : 'false' ?>;");
check('SM_POLICY from $canPolicy, defined before the script', $pPol !== false && $pJs !== false && $pPol < $pJs);
check('♀ button: make / remove, posts female with on=1/0 + bilingual confirm', str_contains($src, "'महिला सिट हटाउने · Remove women seat' : 'महिला सिट बनाउने · Make women seat'")
    && str_contains($src, "submitSeatAction('female', seat, {on: isF ? '0' : '1', confirm:")
    && str_contains($src, 'यो सबै बसमा लागू हुन्छ · This applies to EVERY bus of this coach type. Continue?'));
check('♀ only with SM_POLICY, on open + blocked seats', str_contains($src, 'if(!(SM_POLICY && SM_CAN_EDIT)) return;') && substr_count($src, 'smFemaleBtn();') === 2);
check('backend female branch still needs routes.edit', str_contains($src, "Auth::requireAdmin('routes.edit');\n                seatmap_toggle_female("));

section('D · labels + sizes');
foreach (["'खाली · Open'", "'बुक · Booked'", "'होल्ड · Held'", "'बन्द · Blocked'", "'स्टाफ · Staff'",
          "'टिकट काट्ने · Book walk-in'", "'सिट बन्द गर्ने · Block seat'", "'होल्ड छोड्ने · Release hold'", "'सिट खोल्ने · Unblock'",
          "'एजेन्ट फेर्ने · Change agent'", "'टिकट हेर्ने · View ticket'", "'यात्रु सच्याउने · Edit passenger'", "'टिकट रद्द · Cancel booking'",
          "'अर्को एजेन्टको बिक्री · Sold by another agent'", "'होल्ड · हेर्न मात्र · Held · view only'", "'सेवा बाहिर · Out of service'",
          "सिट किन बन्द? · Reason (optional)", '>टिकट काट्ने · Counter<', '>सिट बन्द · Block<', '>सिट सार्ने · Transfer<'] as $lbl) {
    check("label $lbl", str_contains($src, $lbl));
}
check('no English-only popover item left', !(bool) preg_match("~sm(Btn|Link)\('',~", $src));
check('.sm-note is 14px', str_contains($css, '.seat-menu .sm-note{padding:8px 12px;font-size:14px;'));
check('popover rows 14px / >= 44px on every screen', str_contains($css, '.seat-menu .sm-item{font-size:14px;min-height:44px}'));

/* ---- renders ------------------------------------------------------ */
$tag = 'mg3p2t_';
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
    return (int) Database::insert('admins', ['username' => $tag . $role, 'password_hash' => password_hash('Mg3p2#' . $role . '2026x', PASSWORD_DEFAULT),
        'full_name' => 'Mg3p2 ' . ucfirst($role), 'phone' => null, 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0]);
};
$render = static function (int $id, int $sid, string $method, string $from = ''): string {
    $ini = (string) php_ini_loaded_file();
    return (string) shell_exec(escapeshellarg(PHP_BINARY) . ($ini !== '' ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__)
        . ' --render ' . $id . ' ' . $sid . ' ' . $method . ($from !== '' ? ' ' . $from : '') . ' 2>&1');
};
$node = '';
foreach (['node', 'node.exe'] as $nb) {
    $v = trim((string) @shell_exec($nb . ' --version 2>&1'));
    if (preg_match('/^v\d+/', $v) === 1) { $node = $nb; break; }
}

$sid = (int) Database::scalar('SELECT s.id FROM schedules s JOIN routes r ON r.id = s.route_id ORDER BY s.id DESC LIMIT 1', [], 0);
if ($sid <= 0) {
    echo "  SKIP  renders — no schedule in the test database\n";
} else {
    try {
        $ids = ['superadmin' => $mk('superadmin'), 'agent' => $mk('agent')];
        foreach ($ids as $role => $id) {
            section("seatmap.php GET as $role (sid $sid)");
            $out = $render($id, $sid, 'GET');
            $bad = preg_match('/Application error|Warning:|Notice:|Deprecated:|Fatal error|Uncaught/i', $out) === 1;
            check("$role: renders, no PHP warning", !$bad && str_contains($out, 'id="smMap"'), $bad ? mb_substr(strip_tags($out), 0, 300) : strlen($out) . ' bytes');
            check("$role: GET draws no toast", !str_contains($out, 'id="smToast"'));
            check("$role: move banner + form fields drawn", str_contains($out, 'id="smMoveBar"') && str_contains($out, 'id="seatActTo"') && str_contains($out, 'id="seatActOn"'));
            if ($role === 'superadmin') {
                check('superadmin: SM_POLICY = true (♀ offered)', str_contains($out, 'var SM_POLICY    = true;'));
            } else {
                check('agent: SM_POLICY = false (no ♀ item)', str_contains($out, 'var SM_POLICY    = false;'));
            }
            if ($node !== '' && preg_match_all('~<script>(.*?)</script>~s', $out, $sm) > 0) {
                $js = '';
                foreach ($sm[1] as $chunk) { if (str_contains($chunk, 'SM_POLICY')) { $js = $chunk; } }
                $tmpBase = (string) tempnam(sys_get_temp_dir(), 'mg3p2');
                $tmp = $tmpBase . '.js';
                file_put_contents($tmp, $js);
                $res = (string) shell_exec($node . ' --check ' . escapeshellarg($tmp) . ' 2>&1');
                @unlink($tmp); @unlink($tmpBase);
                check("$role: seat-map script parses (node --check)", $js !== '' && trim($res) === '', trim($res));
            }
        }
        section('seatmap.php POST from the popover (stale token) as superadmin');
        $out = $render($ids['superadmin'], $sid, 'POST', 'map');
        $bad = preg_match('/Application error|Warning:|Notice:|Deprecated:|Fatal error|Uncaught/i', $out) === 1;
        check('POST: renders, no PHP warning', !$bad && str_contains($out, 'id="smMap"'), $bad ? mb_substr(strip_tags($out), 0, 300) : '');
        check('POST: the flash is a bottom toast (role=status, aria-live)', (bool) preg_match('~<div class="flash bad sm-toast" role="status" aria-live="polite" id="smToast" data-kind="bad">[^<]+</div>~', $out));
        section('seatmap.php POST from a quick form (stale token) as superadmin');
        $out = $render($ids['superadmin'], $sid, 'POST');
        $bad = preg_match('/Application error|Warning:|Notice:|Deprecated:|Fatal error|Uncaught/i', $out) === 1;
        check('quick-form POST: renders, no PHP warning', !$bad && str_contains($out, 'id="smMap"'), $bad ? mb_substr(strip_tags($out), 0, 300) : '');
        check('quick-form POST: the flash stays at the top (no toast, no auto-hide)', !str_contains($out, 'id="smToast"') && (bool) preg_match('~<div class="flash bad">[^<]+</div>~', $out));
    } catch (Throwable $ex) {
        check('no exception', false, get_class($ex) . ': ' . $ex->getMessage());
    }
}
$cleanup();
check('clean-up: no test account left', (int) Database::scalar('SELECT COUNT(*) FROM admins WHERE username LIKE :u', ['u' => $tag . '%'], 0) === 0);
echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
