<?php
/**
 * disc2-discount-test.php — 4 Dec 2026 (disc2, owner: "ticket aru katda discount ni
 * add garna milos"): every staff door that cuts a ticket can add a discount, the
 * box is BIG and plain, and the money rules did not move.
 *
 *  A. SmartBook page (source): the big box - 56px amount box with 26px digits, ₹ / %
 *     buttons driving the hidden select the card script reads, 48px chips, a live
 *     line from the server's quote (price.desk / price.total / price.fx), text 14px+;
 *     the Sajilo jump button only where the box is allowed and only while Sajilo is on.
 *  B. The server rule is the same one: deskDiscountIn (who), withDeskDiscount (cap),
 *     api/smartbook.php still hands the sale only what deskDiscountIn allowed; an
 *     agent's own discount stays inside (and comes out of) their commission.
 *  C. The pages, rendered as each login (child PHP process, no web server):
 *     counter clerk = box; agent with no code = the big "no discount" note, no box;
 *     an agent with a code = box (from commission); the Nepal counter home = the
 *     "Ticket with discount" tile (?disc=1) for the office, not for a no-code agent.
 *
 *  Own rows only: staff 'disc2t-*' (deleted again by marker). Nothing else is written.
 *
 *   php -c .claude/php-dev.ini tests/disc2-discount-test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST']      = 'localhost';
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/smartbook.php';
require_once INCLUDE_PATH . '/agentwallet.php';
require_once INCLUDE_PATH . '/counterdesk.php';
if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void
{
    global $PASS, $FAIL;
    $ok ? $PASS++ : $FAIL++;
    echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . ($extra !== '' ? " — $extra" : '') . "\n";
}
$ROOT = dirname(__DIR__);
$src  = static fn(string $f): string => (string) @file_get_contents($ROOT . '/' . $f);
const D2_USER = 'disc2t-';

echo "\n=== disc2: a discount at every staff door, big and plain ===\n\n";

/* ---------------- A. the SmartBook page, source ---------------- */
$sb = $src('admin/smartbook.php');
check('A who gets the box: admin + counter, an agent with a code, the office in Agent mode',
    str_contains($sb, "\$discAgent  = \$mode === 'agent' && \$ownAgent !== '';")
    && str_contains($sb, "\$discOffice = \$mode === 'agent' && \$ownAgent === '' && (string) (\$admin['role'] ?? '') !== 'agent';")
    && str_contains($sb, "\$discOn     = in_array(\$mode, ['admin', 'counter'], true) || \$discAgent || \$discOffice;")
    && str_contains($sb, '<?php if ($discOn):'));
check('A the amount box + the hidden select the card script reads (ids unchanged)',
    str_contains($sb, 'id="sbxDiscVal"') && (bool) preg_match('/<select id="sbxDiscType"[^>]*hidden>/', $sb)
    && str_contains($sb, '<option value="flat">₹</option><option value="percent">%</option>'));
check('A ₹ / % as two big buttons (data-t flat | percent), Nepali first',
    str_contains($sb, '<button type="button" data-t="flat" aria-pressed="true">₹ रकम<small>Amount</small></button>')
    && str_contains($sb, '<button type="button" data-t="percent" aria-pressed="false">% प्रतिशत<small>Percent</small></button>'));
check('A label "छुट · Discount"', str_contains($sb, '🏷️ छुट · Discount'));
check('A the amount box: 56px tall, 26px digits', (bool) preg_match('/#sbxDesk\.sbx-desk \.sbx-disc-in input\{[^}]*min-height:56px[^}]*font-size:26px/', $sb));
check('A ₹ / % buttons 56px tall', (bool) preg_match('/#sbxDesk\.sbx-desk \.sbx-disc-t button\{[^}]*min-height:56px/', $sb));
check('A chips 48px tall', (bool) preg_match('/#sbxDesk\.sbx-desk \.sbx-chips button\{[^}]*min-height:48px/', $sb));
$css = preg_match('~/\* 4 Dec 2026 \(disc2, owner: "ticket aru katda discount ni add garna milos" - easy for every desk\):.*?</style>~s', $sb, $m) === 1 ? $m[0] : '';
preg_match_all('/font-size:(\d+(?:\.\d+)?)px/', $css, $fs);
$small = array_filter(array_map('floatval', $fs[1]), static fn(float $v): bool => $v < 14);
check('A disc2 CSS: every text 14px or more', $css !== '' && $fs[1] !== [] && $small === [], implode(',', $small));
check('A 360px: the chips are a wrapping grid, the boxes wrap (no fixed widths over 360)', str_contains($css, 'grid-template-columns:repeat(auto-fill,minmax(76px,1fr))')
    && str_contains($css, '.sbx-disc-in{display:flex;flex-wrap:wrap') && !preg_match('/(?<!max-)width:(3[6-9]\d|[4-9]\d\d)px/', $css));
check('A the live line reads the SERVER quote (price.desk, price.total, price.fx) - no cap or % worked out in the page',
    str_contains($sb, 'id="sbxDiscLive"') && str_contains($sb, "cut = Number(p.desk) || 0, tot = Number(p.total) || 0")
    && str_contains($sb, "'छुट: ' + esc(inr(cut)) + ' → तिर्ने: ' + esc(inr(tot))") && str_contains($sb, "'छुट: ' + esc(rs(cut * Number(fx.rate))) + ' → तिर्ने: '")
    && !str_contains($sb, 'counter_max_discount_pct\', 15.0)) / 100') && !preg_match('/tot\s*\*\s*v\s*\/\s*100|base\s*\*\s*v/', $sb));
check('A ₹ / % buttons fire the select\'s change (the card re-quotes on it)', str_contains($sb, "dt.dispatchEvent(new Event('change', { bubbles: true }))"));
check('A an agent with no agent code: no box, the reason big and plain',
    str_contains($sb, '<?php elseif ($mode === \'agent\'): ?>') && str_contains($sb, 'class="sbx-disc sbx-disc-no" role="note"')
    && str_contains($sb, '🏷️ छुट दिन मिल्दैन · No discount here') && (bool) preg_match('/\.sbx-disc-no b\{font-size:19px\}/', $sb));
check('A Sajilo jump button only where the box is allowed and Sajilo is on',
    str_contains($sb, "if (\$discOn && class_exists('SajiloHome') && SajiloHome::on()): ?>") && str_contains($sb, 'id="sbxDiscJump"'));
check('A ?disc=1 lands on the full form with the box lit', str_contains($sb, "new URLSearchParams(location.search).get('disc') === '1'") && str_contains($sb, "desk.classList.add('sbx-hl')"));
check('A the Sajilo host include line is untouched', substr_count($sb, "<?php \$sjRole = 'quick'; require __DIR__ . '/_sajilo-host.php'; /* av1 k: Sajilo quick ticket, prints nothing while sajilo_ui_on is off */ ?>\n") === 1);
$js = $src('assets/js/27-smartbook.js');
check('A the card script still reads the same two ids', str_contains($js, "var dv = document.getElementById('sbxDiscVal');")
    && str_contains($js, "(document.getElementById('sbxDiscType') || {}).value === 'percent' ? 'percent' : 'flat'"));

/* ---------------- B. the server rule did not move ---------------- */
$inc = $src('includes/smartbook.php');
$api = $src('api/smartbook.php');
check('B deskDiscountIn: the Agent-mode rule text is unchanged (an agent\'s own discount is always capped by, and taken from, their commission)',
    str_contains($inc, "if (\$who === null || (!AgentWallet::isAgentRow((int) \$who['id']) && (string) (\$who['role'] ?? '') === 'agent')) {"));
check('B withDeskDiscount: capped by counter_max_discount_pct, the payable, and an agent\'s commission',
    str_contains($inc, "\$cd     = min(\$raw, round(\$base * \$maxPct / 100, 2), (float) \$price['total']);")
    && str_contains($inc, "\$cd = min(\$cd, max(0.0, round(\$maxAmt, 2)));"));
check('B api/smartbook.php: the sale gets only what deskDiscountIn allowed; an agent\'s Online discount is refused',
    str_contains($api, '$desk = SmartBook::deskDiscountIn($in, $mode);') && str_contains($api, "\$seller['discountFromCommission'] = \$me;")
    && str_contains($api, 'A discount works on Cash sales only'));
$in = ['discountType' => 'flat', 'discountValue' => 50];
check('B counter: ₹50 asked = ₹50', SmartBook::deskDiscountIn($in, 'counter') === ['flat', 50.0]);
check('B customer: none', SmartBook::deskDiscountIn($in, 'customer') === null);
$cap = max(0.0, Settings::getFloat('counter_max_discount_pct', 15.0));
$p   = SmartBook::withDeskDiscount(['base' => 1000.0, 'total' => 1000.0, 'couponDiscount' => 0.0, 'returnDiscount' => 0.0], 'percent', 90.0);
check('B 90% asked on ₹1000 = held to the cap', abs((float) $p['deskDiscount'] - round(1000 * $cap / 100, 2)) < 0.005 && !empty($p['deskCut']),
    (string) ($p['deskDiscount'] ?? 'none'));
$p   = SmartBook::withDeskDiscount(['base' => 1000.0, 'total' => 1000.0, 'couponDiscount' => 0.0, 'returnDiscount' => 0.0], 'flat', 100.0, 40.0);
check('B an agent\'s ₹100 with ₹40 commission = ₹40', abs((float) ($p['deskDiscount'] ?? 0) - min(40.0, round(1000 * $cap / 100, 2))) < 0.005);

/* ---------------- C. the pages, rendered as each login ---------------- */
$clean = static function (): void {
    foreach (Database::fetchAll("SELECT id FROM admins WHERE username LIKE '" . D2_USER . "%'") as $a) {
        $aid = (int) $a['id'];
        foreach (['admin_profiles', 'admin_sessions', 'activity_log', 'audit_log'] as $t) {
            try { Database::delete($t, 'admin_id = :a', ['a' => $aid]); } catch (Throwable $e) {}
        }
        try { Database::delete('admins', 'id = :a', ['a' => $aid]); } catch (Throwable $e) {}
    }
    try { Database::run("DELETE FROM audit_logs WHERE actor_name LIKE '" . D2_USER . "%'"); } catch (Throwable $e) {}
};
$mkAdmin = static function (string $tail, string $role, string $desk = ''): array {
    $id = (int) Database::insert('admins', [
        'username' => D2_USER . $tail, 'password_hash' => password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT),
        'full_name' => 'Disc2 Test ' . ucfirst($tail), 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0,
    ]);
    if ($desk !== '') {
        Database::insert('admin_profiles', ['admin_id' => $id, 'counter_code' => $desk]);
    }
    return Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => $id]) ?? [];
};
$harness = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'disc2-page-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($harness, <<<'PHP'
<?php
$root = $argv[1]; $page = $argv[2]; $aid = (int) $argv[3]; parse_str($argv[4] ?? '', $_GET);
$_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['REQUEST_URI'] = '/admin/' . $page; $_SERVER['SCRIPT_NAME'] = '/admin/' . $page;
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
register_shutdown_function(static function (): void { echo "\n##CODE=" . var_export(http_response_code(), true) . "\n"; });
require $root . '/includes/bootstrap.php';
$a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => $aid]);
if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
$_SESSION[ADMIN_SESSION_KEY] = ['id' => (int) $a['id'], 'username' => $a['username'], 'full_name' => $a['full_name'], 'role' => $a['role'],
    'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time(), 'must_change_pw' => false, 'via_otp' => false];
chdir($root . '/admin');
require $root . '/admin/' . $page;
PHP);
$page = static function (string $file, int $adminId, string $query = '') use ($ROOT, $harness): array {
    $ini  = (string) php_ini_loaded_file();
    $cmd  = array_merge([PHP_BINARY], $ini !== '' ? ['-c', $ini] : [], [$harness, $ROOT, $file, (string) $adminId, $query]);
    $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ROOT);
    if (!is_resource($proc)) { return ['code' => 0, 'main' => '', 'all' => '']; }
    $out = (string) stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]); fclose($pipes[2]);
    proc_close($proc);
    $code = preg_match('/##CODE=(\d+|false)/', $out, $m) === 1 ? (int) $m[1] : 0;
    $main = ($p = strpos($out, '<main')) !== false ? substr($out, $p) : $out;
    return ['code' => $code === 0 ? 200 : $code, 'main' => $main, 'all' => $out . $err];
};
$warn = static fn(array $p): bool => (bool) preg_match('/(Warning|Notice|Deprecated|Fatal error)\b.* in .* on line/i', $p['all']);

$clean();
try {
    $clerk = $mkAdmin('clerk', 'counter');
    $p = $page('smartbook.php', (int) $clerk['id'], '');
    check('C counter clerk: the big box, the live line, no "no discount" note', $p['code'] === 200 && str_contains($p['main'], 'id="sbxDiscVal"')
        && str_contains($p['main'], 'id="sbxDiscLive"') && str_contains($p['main'], 'data-t="percent"') && !str_contains($p['main'], 'class="sbx-disc sbx-disc-no"'), 'code ' . $p['code']);
    check('C ... no PHP warning on the page', !$warn($p));

    $noCode = $mkAdmin('agnc', 'agent', CounterDesk::currency('NPJ') === 'NPR' ? 'NPJ' : '');
    $p = $page('smartbook.php', (int) $noCode['id'], '');
    check('C agent with NO agent code: no box, the big "no discount" note', $p['code'] === 200 && !str_contains($p['main'], 'id="sbxDiscVal"')
        && str_contains($p['main'], 'छुट दिन मिल्दैन · No discount here') && !str_contains($p['main'], 'id="sbxDiscJump"'), 'code ' . $p['code']);
    check('C ... no PHP warning on the page', !$warn($p));

    $withCode = null;
    foreach (AgentWallet::sellableAgents() as $ag) {
        if (!preg_match('/^SHG-(\d+)$/', (string) $ag['code'], $mm)) { continue; }
        $aid = AgentWallet::adminForAgentCode((int) $mm[1]);
        if ($aid !== null && AgentWallet::isAgentRow($aid)) { $withCode = $aid; break; }
    }
    if ($withCode !== null) {
        $p = $page('smartbook.php', $withCode, '');
        check('C agent WITH a code: the box, from their commission (Cash)', $p['code'] === 200 && str_contains($p['main'], 'id="sbxDiscVal"')
            && str_contains($p['main'], 'कमिसनबाट कट्छ'), 'code ' . $p['code']);
    } else {
        echo "  (no agent with an agent code in this database - the agent-with-code render is skipped)\n";
    }

    if (CounterDesk::currency('NPJ') === 'NPR' && isset(CounterDesk::all(true)['NPJ'])) {
        $office = $mkAdmin('mgr', 'manager');
        $p = $page('nepal-counter.php', (int) $office['id'], 'desk=NPJ');
        check('C Nepal counter (office): "Ticket with discount" tile opens SmartBook counter mode with ?disc=1',
            $p['code'] === 200 && str_contains($p['main'], 'href="/admin/smartbook.php?mode=counter&amp;disc=1"')
            && str_contains($p['main'], 'छुट दिएर टिकट · Ticket with discount') && str_contains($p['main'], 'class="nc-disc-tip"'), 'code ' . $p['code']);
        check('C ... no PHP warning on the page', !$warn($p));
        $p = $page('nepal-counter.php', (int) $noCode['id'], '');
        check('C Nepal counter (agent, no code): no discount tile, told to ask the office',
            $p['code'] === 200 && !str_contains($p['main'], '&amp;disc=1') && str_contains($p['main'], 'छुट दिन आफ्नो agent code चाहिन्छ'), 'code ' . $p['code']);
    } else {
        echo "  (no active NPR desk NPJ in this database - the Nepal counter renders are skipped)\n";
    }
    $nc = $src('admin/nepal-counter.php');
    check('C nepal-counter.php hands off only - no price, no discount sum of its own',
        !str_contains($nc, 'deskDiscountIn(') && !str_contains($nc, 'withDeskDiscount(') && !str_contains($nc, "getFloat('counter_max_discount_pct'") && !str_contains($nc, 'discountValue')
        && str_contains($nc, "\$sbDisc = \$sb() . '&disc=1';"));
} catch (Throwable $e) {
    check('the suite ran to the end (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')', false);
} finally {
    $clean();
    @unlink($harness);
}

echo "\n  disc2-discount-test: $PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
