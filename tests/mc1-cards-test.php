<?php
/**
 * =====================================================================
 *  mc1-cards-test.php — five card designs, one per role (3 Dec 2026, mc1).
 *
 *  Owner: the card choices were confusing — ONLY five designs, one per
 *  kind of member, for the ID card and the visiting card alike:
 *  Director / Admin, Office & counter staff, Agent, Driver & crew,
 *  Nepal desk / customer care; and the office prints everyone's cards in
 *  their role design without picking anything.
 *
 *    - ApTpl::roleGroup() for every kind of member
 *    - ApTpl::ROLE_DESIGNS: exactly five, valid keys, five different templates
 *      (3 Dec 2026, mc2: the role card family rolelead … rolenepal from the
 *      owner's approved canvas; tests/mc2-role-cards-test.php draws them)
 *    - auto() = the role design (Nepal's colours for any +977 member)
 *    - pick('') : null with ap_card_role_auto OFF, the role design with it
 *      ON, a saved Studio row still wins, an old design asked by name still
 *      draws the old card, ap_card_classic still rolls back
 *    - every role design x every side renders as a PNG of the right size
 *    - the print sheet picker label, people.php, team-member.php,
 *      easy-settings.php, and admin/agent-cards.php (rendered as the
 *      super-admin: five role tiles, colours in one closed box, the old
 *      design note, no PHP warning)
 *
 *  ap_card_role_auto is set with Settings::set (it writes the row and the
 *  in-memory cache together) and put back exactly afterwards (no row =
 *  no row). ap_card_classic is pinned in MEMORY only. One throwaway admin
 *  row (inactive) is made and removed with everything it touched.
 *
 *    php -c .claude/php-dev.ini tests/mc1-cards-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- child: render one admin page as a given admin (same way as tests/i4-easy-settings-test.php) ---- */
if (($argv[1] ?? '') === '--child') {
    $cfg = json_decode((string) base64_decode((string) ($argv[2] ?? '')), true) ?: [];
    $page = (string) ($cfg['page'] ?? 'agent-cards.php');
    $_GET = (array) ($cfg['get'] ?? []);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME']    = '/admin/' . $page;
    $_SERVER['REQUEST_URI']    = '/admin/' . $page . ($_GET !== [] ? '?' . http_build_query($_GET) : '');
    $_SERVER['QUERY_STRING']   = http_build_query($_GET);
    $_SERVER['HTTP_HOST']      = 'localhost';
    define('SHG_APP', true);
    require_once dirname(__DIR__) . '/includes/bootstrap.php';
    $a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => (int) ($cfg['admin'] ?? 0)]);
    if ($a === null) { fwrite(STDERR, "no admin\n"); exit(2); }
    $_SESSION[ADMIN_SESSION_KEY] = [
        'id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) ($a['full_name'] ?? ''),
        'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time(),
    ];
    require dirname(__DIR__) . '/admin/' . basename($page);
    exit(0);
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/agentpro.php';
require_once INCLUDE_PATH . '/agentpro-card.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l\n"; } else { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function page(array $cfg): string {
    $ini = php_ini_loaded_file();
    $cmd = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__)
         . ' --child ' . escapeshellarg(base64_encode((string) json_encode($cfg)));
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) { return ''; }
    $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    return $out;
}
/** Pin one setting in the in-memory cache only (no DB write); null = drop it from the cache. */
function memSet(string $key, ?string $value, string $type = 'bool'): void {
    Settings::get($key);                                    // make sure the cache is loaded
    $rp = new ReflectionProperty('Settings', 'cache');
    $rp->setAccessible(true);
    $c = (array) $rp->getValue();
    if ($value === null) { unset($c[$key]); } else { $c[$key] = ['value' => $value, 'type' => $type, 'public' => false]; }
    $rp->setValue(null, $c);
}

echo "\n=== mc1: five card designs, one per role ===\n\n";

$KEY    = 'ap_card_role_auto';
$wasRow = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $KEY]);
$wasClassic = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => 'ap_card_classic']);
$tid = 0;
$restore = static function () use ($KEY, $wasRow, &$tid): void {
    static $done = false;
    if ($done) { return; }
    $done = true;
    try {
        Database::delete('settings', 'skey = :k', ['k' => $KEY]);
        if (is_array($wasRow)) { Database::insert('settings', $wasRow); }
    } catch (Throwable $e) {
        echo "  !! could not put $KEY back: " . $e->getMessage() . "\n";
    }
    Settings::flush();
    if ($tid > 0) {
        foreach (['ap_card_design' => 'admin_id', 'ap_members' => 'admin_id', 'admin_profiles' => 'admin_id', 'admin_sessions' => 'admin_id'] as $t => $c) {
            try { Database::delete($t, $c . ' = :i', ['i' => $tid]); } catch (Throwable $e) {}
        }
        try { Database::delete('audit_logs', "entity_type = 'admin' AND entity_id = :a AND action = 'agentpro.card_design'", ['a' => (string) $tid]); } catch (Throwable $e) {}
        try { Database::delete('admins', 'id = :i', ['i' => $tid]); } catch (Throwable $e) {}
        foreach (glob((defined('TICKET_PATH') ? TICKET_PATH : sys_get_temp_dir()) . '/apcard/m' . $tid . '-*') ?: [] as $f) { @unlink($f); }
    }
};
register_shutdown_function($restore);

$base = ['id' => 0, 'name' => 'Ramu Sawon', 'contact' => '', 'isAgent' => true, 'isOrg' => false, 'agentKind' => 'person', 'idNo' => 'SHG-0041', 'photo' => '',
         'wa' => '917487933824', 'waDisplay' => '+91 74879 33824', 'callDisplay' => '', 'country' => 'IN', 'countryCode' => '91',
         'cardToken' => 'abcdefghijklmnopqrstuvwx', 'cardIssued' => '2026-12-01', 'validUntil' => '2027-11-30', 'kycStatus' => 'verified',
         'branch' => 'Mehsana', 'designation' => '', 'crewRole' => '', 'role' => 'agent', 'roleKey' => 'agent', 'theme' => 'royal',
         'company' => Settings::company()];
$staff = static fn(string $role, array $more = []): array
    => $more + ['role' => $role, 'roleKey' => $role, 'isAgent' => false, 'agentKind' => '', 'idNo' => 'SHG-S-0007', 'designation' => ucfirst($role)] + $base;
$np = ['country' => 'NP', 'countryCode' => '977'];
$who = [
    'superadmin'        => [$staff('superadmin'), 'lead'],
    'manager'           => [$staff('manager'), 'lead'],
    'counter'           => [$staff('counter'), 'office'],
    'accountant'        => [$staff('accountant'), 'office'],
    'official'          => [$staff('official'), 'office'],
    'agent (person)'    => [$base, 'agent'],
    'agent (agency)'    => [['isOrg' => true, 'agentKind' => 'org', 'name' => 'Ramu Travels'] + $base, 'agent'],
    'crew driver'       => [$staff('scanner', ['crewRole' => 'driver', 'roleKey' => 'driver', 'designation' => 'Driver']), 'crew'],
    'crew conductor'    => [$staff('scanner', ['crewRole' => 'conductor', 'roleKey' => 'conductor', 'designation' => 'Conductor']), 'crew'],
    'Nepal (977) staff' => [$staff('official', $np), 'nepal'],
    'Nepal counter'     => [$staff('counter', $np), 'nepal'],
    'support'           => [$staff('support'), 'nepal'],
    'Nepal super-admin' => [$staff('superadmin', $np), 'lead'],
    'Nepal agent'       => [$np + $base, 'agent'],
    'Nepal driver'      => [$staff('scanner', $np + ['crewRole' => 'driver', 'roleKey' => 'driver']), 'crew'],
];
$sample = ['lead' => $who['superadmin'][0], 'office' => $who['counter'][0], 'agent' => $who['agent (person)'][0],
           'crew' => $who['crew driver'][0], 'nepal' => $who['Nepal (977) staff'][0]];

try {
    echo "1. Who gets which design\n";
    foreach ($who as $label => [$m, $want]) {
        $got = ApTpl::roleGroup($m);
        check("roleGroup: $label -> $want", $got === $want, 'got ' . $got);
    }

    echo "\n2. The five designs\n";
    $RD = ApTpl::ROLE_DESIGNS;
    check('exactly five role designs: lead, office, agent, crew, nepal', array_keys($RD) === ['lead', 'office', 'agent', 'crew', 'nepal']);
    $okKeys = true;
    foreach ($RD as $k => $r) {
        if (!isset(ApTpl::TEMPLATES[$r['tpl'] ?? '']) || !isset(ApTpl::PALETTES[$r['pal'] ?? '']) || !isset(ApTpl::BACKGROUNDS[$r['bg'] ?? ''])
            || preg_match('/\p{Devanagari}/u', (string) ($r['ne'] ?? '')) !== 1 || trim((string) ($r['en'] ?? '')) === '') {
            $okKeys = false;
            check("role design $k has a valid tpl / pal / bg and both names", false);
        }
    }
    check('every role design: tpl, pal, bg exist; Nepali + English name', $okKeys);
    check('five different templates', count(array_unique(array_column($RD, 'tpl'))) === 5);
    // 3 Dec 2026 (mc2): the five point at the role card family ('role' + the role key)
    check('lead = the Director role card (rolelead, brand)', $RD['lead']['tpl'] === 'rolelead' && $RD['lead']['pal'] === 'brand');
    check('office = roleoffice, agent = roleagent, crew = rolecrew (brand), nepal = rolenepal in Nepal colours',
        $RD['office']['tpl'] === 'roleoffice' && $RD['office']['pal'] === 'brand' && $RD['agent']['tpl'] === 'roleagent' && $RD['agent']['pal'] === 'brand'
        && $RD['crew']['tpl'] === 'rolecrew' && $RD['nepal']['tpl'] === 'rolenepal' && $RD['nepal']['pal'] === 'nepal');
    check('roleKeyOf(): each role card finds its role; Filigree and Corporate find none', ApTpl::roleKeyOf('rolelead') === 'lead' && ApTpl::roleKeyOf('rolecrew') === 'crew'
        && ApTpl::roleKeyOf('filigree') === '' && ApTpl::roleKeyOf('corp') === '');
    check('label(): Nepali · English for a role design, the template name otherwise',
        ApTpl::label('roleagent') === 'एजेन्ट · Agent' && ApTpl::label('corp') === ApTpl::TEMPLATES['corp'][0] && ApTpl::label('trust') === ApTpl::TEMPLATES['trust'][0]);

    echo "\n3. auto() = the role design\n";
    foreach ($who as $label => [$m, $want]) {
        $a = ApTpl::auto($m);
        $isNp = ($m['countryCode'] ?? '') === '977';
        $wantPal = $isNp ? 'nepal' : $RD[$want]['pal'];
        check("auto: $label -> {$RD[$want]['tpl']} / $wantPal", $a['tpl'] === $RD[$want]['tpl'] && $a['pal'] === $wantPal && $a['bg'] === $RD[$want]['bg'] && $a === ApTpl::clean($a),
            $a['tpl'] . ' / ' . $a['pal'] . ' / ' . $a['bg']);
    }

    echo "\n4. Which design draws (ap_card_role_auto)\n";
    memSet('ap_card_classic', '0');                                    // pinned in memory: the rollback switch is off
    $royalOff = ApCard::sceneHash(ApCard::scene($base, 'id-front', 'royal'), 1.0);
    Settings::set($KEY, false, 'bool', 'agentpro');
    check('switch OFF: roleAuto() is false', ApTpl::roleAuto() === false);
    $offNull = true;
    foreach ($sample as $g => $m) { if (ApTpl::pick($m, '') !== null) { $offNull = false; } }
    check('switch OFF: nothing saved = the older designs (pick "" = null) for all five roles', $offNull);
    check('switch OFF: a template asked by name still draws', (ApTpl::pick($base, 'bold') ?? [])['tpl'] === 'bold');
    $labelOff = ApCard::printHtml([$sample['agent']], 'id', 'mc1', '');
    check('switch OFF: print sheet "" keeps its old label', str_contains($labelOff, 'Office default design (') && !str_contains($labelOff, 'By role (5 designs)')
        && str_contains($labelOff, 'value="modern"') && str_contains($labelOff, 'value="own"') && str_contains($labelOff, 'value="royal-old"'));

    Settings::set($KEY, true, 'bool', 'agentpro');
    check('switch ON: Settings::set reached the cache (getBool, roleAuto)', Settings::getBool($KEY, false) === true && ApTpl::roleAuto() === true);
    check('switch ON: the row is written as a bool in group agentpro',
        ($r = Database::fetch('SELECT svalue, stype, sgroup FROM settings WHERE skey = :k', ['k' => $KEY])) !== null && $r['svalue'] === '1' && $r['stype'] === 'bool'
        && (is_array($wasRow) || $r['sgroup'] === 'agentpro'));
    foreach ($who as $label => [$m, $want]) {
        $p = ApTpl::pick($m, '');
        check("switch ON: $label, nothing saved -> its role design", $p !== null && $p === ApTpl::auto($m));
    }
    foreach ($sample as $g => $m) {
        $same = ApCard::sceneHash(ApCard::scene($m, 'vc-front', ''), 1.0) === ApCard::sceneHash(ApCard::scene($m + ['_design' => ApTpl::auto($m)], 'vc-front', ''), 1.0);
        check("switch ON: $g card with no design asked draws the role design", $same);
    }
    check('switch ON: old designs asked by name stay old (royal, modern, heritage, portrait)',
        ApTpl::pick($base, 'royal') === null && ApTpl::pick($base, 'modern') === null && ApTpl::pick($base, 'heritage') === null && ApTpl::pick($base, 'portrait') === null
        && ApCard::sceneHash(ApCard::scene($base, 'id-front', 'royal'), 1.0) === $royalOff);
    check('switch ON: a template asked by name wins over the role design', (ApTpl::pick($sample['crew'], 'frame') ?? [])['tpl'] === 'frame');
    check('switch ON: the studio preview (_design) still wins', (ApTpl::pick($base + ['_design' => ['tpl' => 'corp', 'pal' => 'night']], '') ?? [])['tpl'] === 'corp');
    $labelOn = ApCard::printHtml([$sample['agent']], 'id', 'mc1', '');
    check('switch ON: print sheet "" reads "By role (5 designs)", the old options stay',
        str_contains($labelOn, 'भूमिकाअनुसार ५ डिजाइन · By role (5 designs)') && !str_contains($labelOn, 'Office default design (')
        && str_contains($labelOn, 'value="modern"') && str_contains($labelOn, 'value="own"') && str_contains($labelOn, 'value="royal-old"'));
    memSet('ap_card_classic', '1');
    check('switch ON + ap_card_classic ON: the rollback wins (pick "" = null)', ApTpl::roleAuto() === false && ApTpl::pick($base, '') === null);
    memSet('ap_card_classic', '0');

    echo "\n5. A saved Studio design still wins\n";
    if (!ApTpl::ready()) {
        check('table ap_card_design exists (run database/upgrade-2026-12-01-aid1-card-design.sql)', false);
    } else {
        $u = 'mc1-test-' . bin2hex(random_bytes(4));
        Database::pdo()->prepare('INSERT INTO admins (username, password_hash, full_name, role, permissions, is_active) VALUES (?, ?, ?, ?, ?, 0)')
            ->execute([$u, Security::hashPassword(bin2hex(random_bytes(12))), 'Mc1 Test Row', 'agent', '[]']);
        $tid = (int) Database::pdo()->lastInsertId();
        $mm = ['id' => $tid] + $base;
        check('nothing saved, switch ON: the role design', ApTpl::designFor($tid) === null && ApTpl::pick($mm, '') === ApTpl::auto($mm));
        $d = ApTpl::save($tid, ['tpl' => 'spine', 'pal' => 'earth', 'bg' => 'dots'], 0);
        check('a saved row wins over the role design', ApTpl::pick($mm, '') === $d && $d['tpl'] === 'spine' && $d['pal'] === 'earth');
        Settings::set($KEY, false, 'bool', 'agentpro');
        check('…and with the switch OFF too', ApTpl::pick($mm, '') === $d);
        Settings::set($KEY, true, 'bool', 'agentpro');
        ApTpl::clear($tid, 0);
        check('cleared: back to the role design', ApTpl::designFor($tid) === null && ApTpl::pick($mm, '') === ApTpl::auto($mm));
    }

    echo "\n6. Every role design x every side as a PNG\n";
    foreach ($sample as $g => $m) {
        foreach (ApCard::SIDES as $side) {
            [$W, $H] = str_starts_with($side, 'id-') ? [540, 856] : [889, 508];
            try {
                $s   = ApCard::scene($m, $side, '');                  // switch ON: no design asked = the role design
                $png = ApCard::png($s, 1.0);
                $sz  = @getimagesizefromstring($png);
                $bad = [];
                foreach ($s->ops as $op) {
                    if ($op['t'] !== 'text') { continue; }
                    $l = match ($op['anchor']) { 'middle' => $op['x'] - $op['w'] / 2, 'end' => $op['x'] - $op['w'], default => $op['x'] };
                    if ($l < -1 || $l + $op['w'] > $W + 1 || $op['y'] < 4 || $op['y'] > $H + 1) { $bad[] = $op['text']; }
                    if ($op['max'] > 0 && $op['w'] > $op['max'] + 0.5) { $bad[] = 'wider than its box: ' . $op['text']; }   // mc2: text fits its box
                }
                check("$g ({$RD[$g]['tpl']}) $side: PNG {$W}x{$H}, every line on the card",
                    is_array($sz) && $sz[0] === $W && $sz[1] === $H && $sz[2] === IMAGETYPE_PNG && $bad === [], implode(' | ', array_slice($bad, 0, 3)));
            } catch (Throwable $x) {
                check("$g $side renders", false, $x->getMessage());
            }
        }
    }
    Settings::set($KEY, false, 'bool', 'agentpro');

    echo "\n7. The pages\n";
    $root = dirname(__DIR__);
    $ac = (string) file_get_contents($root . '/admin/agent-cards.php');
    // 3 Dec 2026 (mc2 review): the older templates only inside the closed "Older designs" box, role keys skipped there
    check('agent-cards.php: five role tiles in both places (new member + studio); the older templates only in the "Older designs" box',
        substr_count($ac, 'foreach (ApTpl::ROLE_DESIGNS as $rk => $rd): $td = $roleTiles[$rk]; ?>') === 2 && substr_count($ac, 'foreach (ApTpl::TEMPLATES') === 1
        && str_contains($ac, 'foreach (ApTpl::TEMPLATES as $tk => $tv): if (ApTpl::isRole($tk)) { continue; } ?>')
        && strpos($ac, 'id="csOlder"') < strpos($ac, 'foreach (ApTpl::TEMPLATES'));
    check('agent-cards.php: no "Six designs" / "six designs" / "६ डिजाइन" left',
        !str_contains($ac, 'Six designs') && !str_contains($ac, 'six designs') && !str_contains($ac, '६ डिजाइन'));
    check('agent-cards.php: colours + background in one closed box, the fields still there',
        str_contains($ac, 'रङ बदल्ने (ऐच्छिक) · Change colours (optional)') && str_contains($ac, 'name="pal"') && str_contains($ac, 'name="bg"')
        && str_contains($ac, 'name="zoom"') && str_contains($ac, 'name="role"') && str_contains($ac, 'name="tag"'));
    check('agent-cards.php: an old saved design is said so', str_contains($ac, 'पुरानो डिजाइन · Old design'));
    $pp = (string) file_get_contents($root . '/admin/people.php');
    check('people.php: one "कार्ड · Cards" button, no design forced (no Card A / Card B)',
        str_contains($pp, 'कार्ड · Cards') && str_contains($pp, "team-print.php?ids%5B%5D=' . \$id . '\"") && !str_contains($pp, 'Card A') && !str_contains($pp, 'Card B')
        && !str_contains($pp, 'tpl=wave') && !str_contains($pp, 'tpl=minimal'));
    $tm = (string) file_get_contents($root . '/admin/team-member.php');
    check('team-member.php: switch ON = one role-design line to the Studio; OFF = the old chips',
        str_contains($tm, 'if (ApTpl::roleAuto()):') && str_contains($tm, 'भूमिका डिजाइन:') && str_contains($tm, 'foreach ($designChips as $dv => $dl)'));
    $es = (string) file_get_contents($root . '/admin/easy-settings.php');
    check('easy-settings.php: the switch, Nepali first, default OFF',
        preg_match("/'ap_card_role_auto'\s*=>\s*\['५ भूमिका कार्ड डिजाइन आफैं · Role card designs \(5\)', 'bool', '[^']*', \['def' => false\]\]/u", $es) === 1);

    $super = (int) Database::scalar("SELECT id FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1", [], 0);
    $warn = '/(<b>(Warning|Notice|Fatal error|Deprecated)<\/b>|PHP (Warning|Notice|Fatal|Deprecated)|(Warning|Notice|Deprecated|Fatal error): .* on line \d|Application error)/';
    if ($super <= 0 || !defined('DB_NAME') || DB_NAME !== 'shari_test') {
        check('a super-admin on shari_test to render the Card Studio', false);
    } else {
        $h = page(['admin' => $super, 'page' => 'agent-cards.php']);
        check('Card Studio (new member) renders, no PHP warning', str_contains($h, 'id="csDemo"') && preg_match($warn, $h) !== 1,
            preg_match('/.{0,120}(Warning|Notice|Fatal error|Deprecated).{0,160}/', $h, $mw) === 1 ? $mw[0] : substr(strip_tags($h), 0, 200));
        check('new member: five role tiles, each named', substr_count($h, 'name="demoTpl"') === 5
            && count(array_filter($RD, static fn(array $r): bool => str_contains($h, '<b>' . Security::e($r['ne']) . '</b>'))) === 5
            && !str_contains($h, 'Six designs'));
        if ($tid > 0) {
            $h = page(['admin' => $super, 'page' => 'agent-cards.php', 'get' => ['id' => $tid]]);
            check('Card Studio (a member) renders, no PHP warning', str_contains($h, 'id="csForm"') && preg_match($warn, $h) !== 1,
                preg_match('/.{0,120}(Warning|Notice|Fatal error|Deprecated).{0,160}/', $h, $mw) === 1 ? $mw[0] : substr(strip_tags($h), 0, 200));
            check('studio: five role tiles, the member\'s own role ticked (agent = the Agent role card)', substr_count($h, 'data-pal=') >= 5
                && preg_match('/name="tpl" value="roleagent"[^>]*checked/', $h) === 1 && substr_count($h, 'आफ्नो भूमिका · Own role') === 1);
            // 3 Dec 2026 (mc2 review): the six older designs stay reachable in a closed box under the role tiles
            $older = array_values(array_filter(array_keys(ApTpl::TEMPLATES), static fn(string $k): bool => !ApTpl::isRole($k)));
            check('studio: the ' . count($older) . ' older designs in a closed "Older designs" box, one tpl ticked in all',
                str_contains($h, '<details class="cs-more" id="csOlder">') && substr_count($h, 'name="tpl"') === 5 + count($older)
                && preg_match_all('/name="tpl" value="[a-z]+"[^>]*\bchecked\b/', $h) === 1
                && count(array_filter($older, static fn(string $k): bool => preg_match('/name="tpl" value="' . $k . '" data-defpal="/', $h) === 1)) === count($older));
            check('studio: colours + background inside the closed box (8 + 5 choices)', str_contains($h, '<details class="cs-more">')
                && substr_count($h, 'name="pal"') === 8 && substr_count($h, 'name="bg"') === 5 && !str_contains($h, 'id="csOld"'));
            // 3 Dec 2026 (mc2): a role card keeps its own colours — the colour box and the tag line are hidden, a note says why
            check('studio, a role card: colour box + tag line hidden, the role-colour note shown', str_contains($h, '<div id="csColours" hidden>')
                && str_contains($h, 'id="csTag" hidden') && preg_match('/<p class="cs-hint" id="csFixed">/', $h) === 1);
            if (ApTpl::ready()) {
                ApTpl::save($tid, ['tpl' => 'corp', 'pal' => 'night'], 0);
                $h = page(['admin' => $super, 'page' => 'agent-cards.php', 'get' => ['id' => $tid]]);
                check('studio, an old saved template: "Old design" note, the "Older designs" box open with it ticked, colours + tag line shown',
                    str_contains($h, 'id="csOld"') && str_contains($h, '<details class="cs-more" id="csOlder" open>')
                    && preg_match('/name="tpl" value="corp" data-defpal="[a-z]+" checked>/', $h) === 1
                    && str_contains($h, '<div id="csColours">') && !str_contains($h, 'id="csTag" hidden')
                    && preg_match_all('/name="tpl" value="[a-z]+"[^>]*\bchecked\b/', $h) === 1 && preg_match($warn, $h) !== 1);
            }
        }
    }
} catch (Throwable $e) {
    check('unexpected error: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    $restore();
    $now = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $KEY]);
    check("$KEY put back exactly (" . ($wasRow === null ? 'no row' : 'row ' . $wasRow['svalue']) . ')',
        $wasRow === null ? $now === null : ($now !== null && (string) $now['svalue'] === (string) $wasRow['svalue']));
    $cl = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => 'ap_card_classic']);
    check('ap_card_classic untouched in the database', $cl == $wasClassic);
    check('test admin row removed', $tid === 0 || Database::fetch('SELECT id FROM admins WHERE id = :i', ['i' => $tid]) === null);
}

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
