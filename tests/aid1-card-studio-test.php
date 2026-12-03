<?php
/**
 * tests/aid1-card-studio-test.php — the Card Studio templates (1 Dec 2026, aid1).
 *
 *   php -c .claude/php-dev.ini tests/aid1-card-studio-test.php
 *
 * Five template families x four sides: sizes (screen + 300 dpi), SVG, nothing
 * off the card, the company half + the agent half on the back, the Nepal office
 * number from Settings (never typed in the code), photo fit, the saved design
 * (one throwaway admin row, removed again), and the older designs untouched.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/agentpro-card.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok): void { global $PASS, $FAIL; if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; } else { $FAIL++; echo "  \033[31mFAIL\033[0m  $l\n"; } }

/* The Nepal office line as the office types it — in memory only, nothing is written to the settings table. */
Settings::getString('nepal_phone', '');
$rp = new ReflectionProperty('Settings', 'cache');
$rp->setAccessible(true);
$cache = $rp->getValue();
$cache['nepal_phone'] = ['value' => '+977 97000 11111 / 98000 22222', 'type' => 'string', 'public' => false];
$rp->setValue(null, $cache);

$photoRel = '';
$photoTmp = '';
if (is_dir(UPLOAD_PATH . '/agents') || @mkdir(UPLOAD_PATH . '/agents', 0775, true)) {
    $photoTmp = UPLOAD_PATH . '/agents/aid1-test-' . bin2hex(random_bytes(4)) . '.jpg';
    if (@copy(dirname(__DIR__) . '/assets/img/ceo.jpg', $photoTmp)) {
        $photoRel = 'agents/' . basename($photoTmp);
    }
}
$base = ['id' => 0, 'name' => 'Ramu Sawon', 'contact' => '', 'isAgent' => true, 'isOrg' => false, 'idNo' => 'SHG-0041', 'photo' => $photoRel,
         'wa' => '917487933824', 'waDisplay' => '+91 74879 33824', 'callDisplay' => '', 'country' => 'IN', 'countryCode' => '91',
         'cardToken' => 'abcdefghijklmnopqrstuvwx', 'cardIssued' => '2026-12-01', 'validUntil' => '2027-11-30', 'kycStatus' => 'verified',
         'branch' => 'Mehsana', 'designation' => '', 'crewRole' => '', 'role' => 'agent', 'roleKey' => 'agent', 'theme' => 'royal',
         'company' => Settings::company()];
$people = [
    'agent'     => $base,
    'long name' => array_merge($base, ['name' => 'Shree Krishna Bahadur Bishwokarma Travels and Tours', 'isOrg' => true, 'branch' => 'Nepalgunj Counter Road Office']),
    'nepali staff, no photo, no number' => array_merge($base, ['name' => 'राम बहादुर थापा', 'isAgent' => false, 'photo' => '', 'wa' => '', 'waDisplay' => '',
        'kycStatus' => 'pending', 'idNo' => 'SHG-S-0007', 'designation' => 'Counter Staff', 'validUntil' => '', 'country' => 'NP', 'countryCode' => '977']),
];
$texts = static function (ApScene $s): string {
    $t = [];
    foreach ($s->ops as $op) {
        if (in_array($op['t'], ['text', 'vtext'], true)) { $t[] = (string) $op['text']; }
    }
    return implode("\n", $t);
};
$scene = static fn(array $m, string $side, array $d): ApScene => ApCard::scene($m + ['_design' => $d], $side, '');

try {
    echo "\n  The catalogue\n";
    // 3 Dec 2026 (mc2): + the five role cards (rolelead … rolenepal) = eleven
    check('eleven templates (five + Filigree + the five role cards)', count(ApTpl::TEMPLATES) === 11 && isset(ApTpl::TEMPLATES['filigree'])
        && array_diff(['rolelead', 'roleoffice', 'roleagent', 'rolecrew', 'rolenepal'], array_keys(ApTpl::TEMPLATES)) === []);
    check('every template has a palette that exists', array_filter(ApTpl::TEMPLATES, static fn(array $t): bool => !isset(ApTpl::PALETTES[$t[2]])) === []);
    check('every template key is an ID style the card API accepts', array_diff_key(ApTpl::TEMPLATES, ApCard::ID_STYLES) === []);
    check('the three old designs are still the only prerendered ones', ApCard::VARIANTS === ['royal', 'modern', 'heritage']);
    $c = ApTpl::clean(['tpl' => 'nope', 'pal' => 'x', 'bg' => 'y', 'zoom' => 9, 'fx' => -3, 'fy' => 'abc', 'role' => " <b>Senior</b>   Agent \n", 'tag' => str_repeat('x', 200)]);
    check('clean(): unknown keys fall back, numbers are clamped, text is plain and short',
        $c['tpl'] === 'trust' && $c['pal'] === 'brand' && $c['bg'] === 'plain' && $c['zoom'] === 2.5 && $c['fx'] === 0.0 && $c['fy'] === 0.3
        && $c['role'] === 'Senior Agent' && mb_strlen($c['tag']) === 60);
    // 3 Dec 2026 (mc1): five role designs — an agency is still an agent; (mc2) the agent role card
    check('auto(): a person agent gets the agent role card, an agency too (mc2 role design), Nepal its own colours',
        ApTpl::auto($base)['tpl'] === 'roleagent' && ApTpl::auto(['isOrg' => true] + $base)['tpl'] === 'roleagent'
        && ApTpl::auto(['countryCode' => '977'] + $base)['pal'] === 'nepal');

    echo "\n  Every template x side\n";
    $hashes = [];
    foreach (array_keys(ApTpl::TEMPLATES) as $tpl) {
        foreach (ApCard::SIDES as $side) {
            [$W, $H] = str_starts_with($side, 'id-') ? [540, 856] : [889, 508];
            foreach ($people as $who => $m) {
                $s = $scene($m, $side, ['tpl' => $tpl]);
                $bad = [];
                foreach ($s->ops as $op) {
                    if ($op['t'] !== 'text') { continue; }
                    $l = match ($op['anchor']) { 'middle' => $op['x'] - $op['w'] / 2, 'end' => $op['x'] - $op['w'], default => $op['x'] };
                    if ($l < -1 || $l + $op['w'] > $W + 1 || $op['y'] < 4 || $op['y'] > $H + 1) { $bad[] = $op['text']; }
                }
                check("$tpl $side · $who: " . ($bad === [] ? 'every line is on the card' : 'OFF THE CARD: ' . implode(' | ', array_slice($bad, 0, 3))), $bad === [] && $s->w == $W && $s->h == $H);
                if ($who === 'agent') { $hashes[$tpl . $side] = ApCard::sceneHash($s, 1.0); }
            }
            $png = ApCard::png($scene($base, $side, ['tpl' => $tpl, 'bg' => 'waves']), 1.0);
            $sz  = @getimagesizefromstring($png);
            check("$tpl $side: PNG {$W}x{$H}", is_array($sz) && $sz[0] === $W && $sz[1] === $H && $sz[2] === IMAGETYPE_PNG);
        }
        $print = @getimagesizefromstring(ApCard::png($scene($base, 'id-front', ['tpl' => $tpl]), 300 / 25.4 / 10));
        check("$tpl id-front at 300 dpi is a CR80 card (638x1011)", is_array($print) && abs($print[0] - 638) <= 1 && abs($print[1] - 1011) <= 1);
        check("$tpl vc-front draws as SVG too", str_starts_with(ltrim(ApCard::svg($scene($base, 'vc-front', ['tpl' => $tpl]))), '<svg'));
    }
    check('every ID front is a different drawing', count(array_unique(array_map(static fn(string $t): string => $hashes[$t . 'id-front'], array_keys(ApTpl::TEMPLATES)))) === count(ApTpl::TEMPLATES));
    // Filigree: an engraved field of many lines parting round the photo, and exactly ONE warm line
    foreach (['id-front' => 60, 'vc-front' => 40] as $side => $min) {
        $fs = $scene($base, $side, ['tpl' => 'filigree']);
        $pal = ApTpl::pal('ink');
        $ink = 0; $warm = 0; $round = false;
        foreach ($fs->ops as $op) {
            if ($op['t'] === 'line' && $op['color'] === $pal['dark']) { $ink++; }
            if ($op['t'] === 'line' && $op['color'] === $pal['accent']) { $warm++; }
            if ($op['t'] === 'image' && $op['shape'] === 'circle') { $round = true; }
        }
        check("filigree $side: $ink engraved lines (>= $min), one warm line, the photo in a round aperture", $ink >= $min && $warm === 1 && ($round || $photoRel === ''));
    }
    check('filigree: the microprint carries the card\'s own code', str_contains($texts($scene($base, 'id-front', ['tpl' => 'filigree'])), 'SHG-0041 · S HARI GLOBAL · SHG-0041'));
    check('a palette changes the drawing', ApCard::sceneHash($scene($base, 'id-front', ['tpl' => 'spine', 'pal' => 'night']), 1.0) !== $hashes['spineid-front']);
    foreach (array_keys(ApTpl::BACKGROUNDS) as $bg) {
        if ($bg === 'plain') { continue; }
        check("background '$bg' changes the drawing", ApCard::sceneHash($scene($base, 'id-back', ['tpl' => 'bold', 'bg' => $bg]), 1.0) !== $hashes['boldid-back']);
    }

    echo "\n  What the sides say\n";
    $web = (string) preg_replace('~^(https?://)?(www\.)?~i', '', (string) (Settings::company()['web'] ?? 'shreehariglobal.in'));
    foreach (array_keys(ApTpl::TEMPLATES) as $tpl) {
        if (ApTpl::isRole($tpl)) {                       // 3 Dec 2026 (mc2): the role cards say other things (tests/mc2-role-cards-test.php)
            $back = $texts($scene($base, 'id-back', ['tpl' => $tpl]));
            check("$tpl id-back: whose card, the office number, the website", str_contains($back, 'S Hari Global') && str_contains($back, (string) Settings::company()['phone']) && str_contains($back, $web));
            $vf = $texts($scene($base, 'vc-front', ['tpl' => $tpl]));
            check("$tpl vc-front: the name", str_contains($vf, 'Ramu Sawon'));
            continue;
        }
        $back = $texts($scene($base, 'id-back', ['tpl' => $tpl]));
        check("$tpl id-back: company half (WhatsApp · Booking, office number, website) + agent half (scan to chat, code, own number)",
            str_contains($back, 'WhatsApp · Booking') && str_contains($back, (string) Settings::company()['phone']) && str_contains($back, 'www.' . $web)
            && str_contains($back, 'SCAN TO CHAT') && str_contains($back, 'SHG-0041') && str_contains($back, '+91 74879 33824'));
        check("$tpl id-back: the Nepal office number comes from Settings", str_contains($back, '+977 97000 11111'));
        $vb = $texts($scene($base, 'vc-back', ['tpl' => $tpl]));
        check("$tpl vc-back: both Nepal numbers, the bare second one with +977", str_contains($vb, '+977 97000 11111') && str_contains($vb, '+977 98000 22222'));
        $vf = $texts($scene($base, 'vc-front', ['tpl' => $tpl]));
        check("$tpl vc-front: name, code, number, website, scan to chat", str_contains($vf, 'Ramu Sawon') && str_contains($vf, 'SHG-0041')
            && str_contains($vf, '+91 74879 33824') && str_contains($vf, $web) && str_contains($vf, 'SCAN TO CHAT'));
    }
    $src = (string) file_get_contents(INCLUDE_PATH . '/agentpro-tpl.php') . (string) file_get_contents(dirname(__DIR__) . '/admin/agent-cards.php');
    check('no phone number is typed into the template or the page', preg_match('/(?<![#\dA-Fa-f])[6-9]\d{4}[ ]?\d{5}(?!\d)/', $src) !== 1);
    $noWa = array_merge($base, ['wa' => '', 'waDisplay' => '']);
    check('no WhatsApp number: the agent QR is the verify page, said so', str_contains($texts($scene($noWa, 'id-back', ['tpl' => 'corp'])), 'SCAN TO VERIFY'));
    check('no number and no card yet: the QR books with the company', str_contains($texts($scene(['cardToken' => ''] + $noWa, 'id-front', ['tpl' => 'bold'])), 'SCAN TO BOOK'));
    $r = $texts($scene($base, 'id-front', ['tpl' => 'corp', 'role' => 'Senior Booking Partner']));
    check('the typed role line prints (in capitals on the corporate card)', str_contains($r, 'SENIOR BOOKING PARTNER') && !str_contains($r, 'AUTHORISED AGENT'));
    check('the typed tag line prints on the visiting card', str_contains($texts($scene($base, 'vc-front', ['tpl' => 'spine', 'tag' => 'Nepal ko saathi'])), 'Nepal ko saathi'));

    echo "\n  Photo fit\n";
    if ($photoRel === '') {
        check('a test photo could be placed under uploads/agents', false);
    } else {
        $img = static function (ApScene $s): array { foreach ($s->ops as $op) { if ($op['t'] === 'image') { return $op; } } return []; };
        $plain = $img($scene($base, 'id-front', ['tpl' => 'frame']));
        $fit   = $img($scene($base, 'id-front', ['tpl' => 'frame', 'zoom' => 1.6, 'fx' => 0.2, 'fy' => 0.8]));
        check('untouched fit: the photo op is the old one (no zoom keys)', $plain !== [] && !isset($plain['zoom']));
        check('zoom / left-right / up-down reach the photo', ($fit['zoom'] ?? 0) === 1.6 && ($fit['fx'] ?? 0) === 0.2 && ($fit['fy'] ?? 0) === 0.8);
        check('…and change the picture', ApCard::png($scene($base, 'id-front', ['tpl' => 'frame']), 0.5) !== ApCard::png($scene($base, 'id-front', ['tpl' => 'frame', 'zoom' => 1.6]), 0.5));
        $old = $img(ApCard::scene($base, 'id-front', 'royal'));
        check('an old design keeps its photo crop exactly', $old !== [] && !isset($old['zoom']) && !isset($old['fx']));
    }

    echo "\n  Which design draws\n";
    check('nothing asked, nothing saved: the older designs (pick = null)', ApTpl::pick($base, '') === null);
    check('an old design asked by name stays old', ApTpl::pick($base, 'royal') === null && ApTpl::pick($base, 'portrait') === null);
    check('a template asked by name draws with its own colours', (ApTpl::pick($base, 'bold') ?? [])['pal'] === 'forest');
    check('the studio preview (_design) wins over everything', (ApTpl::pick($base + ['_design' => ['tpl' => 'corp', 'pal' => 'night']], 'royal') ?? [])['pal'] === 'night');

    echo "\n  The saved design\n";
    if (!ApTpl::ready()) {
        check('table ap_card_design exists (run database/upgrade-2026-12-01-aid1-card-design.sql)', false);
    } else {
        $u = 'aid1-test-' . bin2hex(random_bytes(4));
        Database::pdo()->prepare('INSERT INTO admins (username, password_hash, full_name, role, permissions, is_active) VALUES (?, ?, ?, ?, ?, 0)')
            ->execute([$u, Security::hashPassword(bin2hex(random_bytes(12))), 'Aid1 Test Row', 'agent', '[]']);
        $tid = (int) Database::pdo()->lastInsertId();
        try {
            $mm = ['id' => $tid] + $base;
            check('before saving: no design', ApTpl::designFor($tid) === null && ApTpl::pick($mm, '') === null);
            $d = ApTpl::save($tid, ['tpl' => 'spine', 'pal' => 'earth', 'bg' => 'dots', 'zoom' => '1.4', 'fx' => '0.4', 'fy' => '0.2', 'role' => 'Lead Agent', 'tag' => 'Hello'], 0);
            $row = Database::fetch('SELECT tpl, pal, bg, opts FROM ap_card_design WHERE admin_id = :a', ['a' => $tid]);
            check('save() writes one clean row', $row !== null && $row['tpl'] === 'spine' && $row['pal'] === 'earth' && $row['bg'] === 'dots'
                && (json_decode((string) $row['opts'], true)['role'] ?? '') === 'Lead Agent');
            check('…and the card with no design asked now draws it', ApTpl::pick($mm, '') === $d
                && ApCard::sceneHash(ApCard::scene($mm, 'id-front', ''), 1.0) === ApCard::sceneHash($scene($mm, 'id-front', $d), 1.0));
            check('another template asked by name keeps the saved photo fit and role line',
                (ApTpl::pick($mm, 'corp') ?? [])['zoom'] === 1.4 && (ApTpl::pick($mm, 'corp') ?? [])['role'] === 'Lead Agent' && (ApTpl::pick($mm, 'corp') ?? [])['pal'] === 'corporate');
            check('an old design asked by name still draws the old card', ApCard::sceneHash(ApCard::scene($mm, 'id-front', 'royal'), 1.0) === ApCard::sceneHash(ApCard::scene($base, 'id-front', 'royal'), 1.0));
            $bin = ApCard::cachedPng($mm, 'vc-front', '', 1.0);
            $hit = glob((defined('TICKET_PATH') ? TICKET_PATH : sys_get_temp_dir()) . '/apcard/m' . $tid . '-vc-front-tplspine-*.png') ?: [];
            check('the cache keeps it under its template name', str_starts_with($bin, "\x89PNG") && (count($hit) === 1 || !Settings::getBool('ap_card_cache', true)));
            ApTpl::save($tid, ['tpl' => 'bold'], 0);
            check('saving again replaces the row (one per member)', (int) Database::scalar('SELECT COUNT(*) FROM ap_card_design WHERE admin_id = :a', ['a' => $tid], 0) === 1
                && (ApTpl::designFor($tid) ?? [])['tpl'] === 'bold');
            ApTpl::clear($tid, 0);
            check('clear(): back to the office design', ApTpl::designFor($tid) === null && ApTpl::pick($mm, '') === null
                && Database::fetch('SELECT admin_id FROM ap_card_design WHERE admin_id = :a', ['a' => $tid]) === null);
            $threw = false;
            try { ApTpl::save(0, ['tpl' => 'spine'], 0); } catch (RuntimeException $x) { $threw = true; }
            check('save() refuses a member that does not exist', $threw);
        } finally {
            Database::delete('ap_card_design', 'admin_id = :a', ['a' => $tid]);
            Database::delete('audit_logs', "entity_type = 'admin' AND entity_id = :a AND action = 'agentpro.card_design'", ['a' => (string) $tid]);
            Database::delete('admins', 'id = :a', ['a' => $tid]);
            foreach (glob((defined('TICKET_PATH') ? TICKET_PATH : sys_get_temp_dir()) . '/apcard/m' . $tid . '-*') ?: [] as $f) { @unlink($f); }
        }
    }
} catch (Throwable $e) {
    check('unexpected error: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    if ($photoTmp !== '' && is_file($photoTmp)) { @unlink($photoTmp); }
}

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
