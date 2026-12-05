<?php
/**
 * tests/mc2-role-cards-test.php — the role card family (3 Dec 2026, mc2).
 *
 *   php -c .claude/php-dev.ini tests/mc2-role-cards-test.php
 *
 * The owner's approved canvas (IdCards + VisitingCards): five template keys
 * rolelead / roleoffice / roleagent / rolecrew / rolenepal, one ID front with a
 * role colour ribbon, one ID back, five visiting card looks. Checks: the keys,
 * ROLE_DESIGNS -> keys, roleGroup -> key, every face as PNG + SVG with nothing
 * off the card, the route arrow drawn as shapes, real data from Settings / the
 * member (never typed in the code), a saved Studio design still wins (one
 * throwaway admin row, removed again), the classic roll-back, and missing
 * facts leave no placeholder or empty label.
 * Every Settings change here is in memory only — nothing is written to the settings table.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/agentpro.php';
require_once INCLUDE_PATH . '/agentpro-card.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $why = ''): void
{
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($why !== '' ? "  ($why)" : '') . "\n"; }
}

/** In-memory settings (the shared test database is never written). */
Settings::getString('ap_card_role_auto', '');
$rp = new ReflectionProperty('Settings', 'cache');
$rp->setAccessible(true);
$set = static function (string $k, string $v, string $type = 'string') use ($rp): void {
    $c = $rp->getValue();
    $c[$k] = ['value' => $v, 'type' => $type, 'public' => false];
    $rp->setValue(null, $c);
};
$set('ap_card_role_auto', '0', 'bool');
$set('ap_card_classic', '0', 'bool');
$set('ap_card_bilingual', '1', 'bool');
$set('ap_card_route_role', '', 'string');
$set('ap_card_route_stops', '', 'string');
$set('nepal_whatsapp', '9779800011111', 'string');
$set('nepal_phone', '+977 97000 11111 / 98000 22222', 'string');

$co   = Settings::company();
$base = ['id' => 0, 'name' => 'Ramu Sawon', 'contact' => '', 'isAgent' => true, 'isOrg' => false, 'idNo' => 'SHG-0041', 'photo' => '',
         'wa' => '917487933824', 'waDisplay' => '+91 74879 33824', 'callDisplay' => '', 'country' => 'IN', 'countryCode' => '91',
         'cardToken' => 'abcdefghijklmnopqrstuvwx', 'cardIssued' => '2026-12-01', 'validUntil' => '2027-11-30', 'kycStatus' => 'verified',
         'branch' => 'Mehsana', 'designation' => '', 'crewRole' => '', 'role' => 'agent', 'roleKey' => 'agent', 'theme' => 'royal',
         'company' => $co, 'department' => '', 'bloodGroup' => ''];
$staff = array_merge($base, ['isAgent' => false, 'role' => 'counter', 'roleKey' => 'counter', 'designation' => 'Counter Staff', 'branch' => '', 'kycStatus' => '']);
$people = [
    'lead'   => array_merge($staff, ['role' => 'superadmin', 'designation' => 'Managing Director', 'department' => 'Management']),
    'office' => array_merge($staff, ['_desk' => ['code' => 'MSA', 'name' => 'Mehsana Booking Office', 'address' => 'Silver Complex, Mehsana, Gujarat', 'hours' => 'Open 7:00 am to 9:00 pm']]),
    'agent'  => $base,
    'crew'   => array_merge($staff, ['crewRole' => 'driver', 'role' => 'scanner', 'designation' => 'Driver', 'bloodGroup' => 'B+', 'busNo' => 'GJ-02-ZZ-4512', 'busFrom' => 'Surat', 'busTo' => 'Rupaidiha']),
    'nepal'  => array_merge($staff, ['country' => 'NP', 'countryCode' => '977', 'designation' => 'Nepal Desk Staff', 'nepalFirst' => true,
                                     '_desk' => ['code' => 'NPJ', 'name' => 'Nepalgunj Counter', 'address' => '', 'hours' => '']]),
];
$KEYS = ['lead' => 'rolelead', 'office' => 'roleoffice', 'agent' => 'roleagent', 'crew' => 'rolecrew', 'nepal' => 'rolenepal'];

/**
 * The card's text as a reader sees it: mixed() draws one line as several runs (Nepali,
 * Latin, the arrows), so runs on one baseline that touch are joined again; runs far
 * apart on the same baseline (a label and its value) stay separate.
 */
$texts = static function (ApScene $s): array {
    $rows = [];
    foreach ($s->ops as $o) {
        if ($o['t'] !== 'text') {
            continue;
        }
        $x0 = match ($o['anchor']) { 'middle' => $o['x'] - $o['w'] / 2, 'end' => $o['x'] - $o['w'], default => $o['x'] };
        $rows[(string) round($o['y'], 1)][] = [$x0, $x0 + $o['w'], (string) $o['text'], (float) $o['size']];
    }
    $out = [];
    foreach ($rows as $runs) {
        usort($runs, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $line = '';
        $end  = null;
        foreach ($runs as [$x0, $x1, $t, $size]) {
            if ($end !== null && $x0 - $end > $size * 1.6) {
                $out[] = $line;
                $line = '';
            }
            $line .= $t;
            $end = max($end ?? $x1, $x1);
        }
        $out[] = $line;
    }
    return $out;
};
$has = static function (ApScene $s, string $needle) use ($texts): bool {
    // a space between a Nepali run and the next run is drawn as a gap, not a character: compare without spaces
    $n = (string) preg_replace('/\s+/u', '', $needle);
    foreach ($texts($s) as $t) {
        if (str_contains((string) preg_replace('/\s+/u', '', $t), $n)) {
            return true;
        }
    }
    return false;
};
$sc = static fn(array $m, string $side, string $tpl): ApScene => ApTpl::scene($m, $side, ['tpl' => $tpl]);

try {
    echo "\n  The five keys\n";
    $all = true;
    foreach ($KEYS as $rk => $tpl) {
        $all = $all && isset(ApTpl::TEMPLATES[$tpl]) && isset(ApCard::ID_STYLES[$tpl]) && ApTpl::isRole($tpl);
    }
    check('rolelead / roleoffice / roleagent / rolecrew / rolenepal are templates, ID styles and role keys', $all);
    check('older templates are not role keys', !ApTpl::isRole('trust') && !ApTpl::isRole('filigree') && !ApTpl::isRole('roleX') && !ApTpl::isRole('role'));
    $ok = true;
    foreach ($KEYS as $rk => $tpl) {
        $ok = $ok && ApTpl::ROLE_DESIGNS[$rk]['tpl'] === $tpl && ApTpl::roleKeyOf($tpl) === $rk;
    }
    check('ROLE_DESIGNS points each role at its own key (and back)', $ok && count(ApTpl::ROLE_DESIGNS) === 5);
    check('label() names a role key in both languages', ApTpl::label('roleagent') === ApTpl::ROLE_DESIGNS['agent']['ne'] . ' · ' . ApTpl::ROLE_DESIGNS['agent']['en']);

    echo "\n  Which role a member gets\n";
    $cases = [
        'driver -> crew'          => [array_merge($staff, ['crewRole' => 'driver']), 'rolecrew'],
        'conductor -> crew'       => [array_merge($staff, ['crewRole' => 'conductor']), 'rolecrew'],
        'agent -> agent'          => [$base, 'roleagent'],
        'agency -> agent'         => [array_merge($base, ['isOrg' => true]), 'roleagent'],
        '+977 agent -> agent'     => [array_merge($base, ['countryCode' => '977', 'country' => 'NP']), 'roleagent'],
        'superadmin -> lead'      => [array_merge($staff, ['role' => 'superadmin']), 'rolelead'],
        'manager -> lead'         => [array_merge($staff, ['role' => 'manager']), 'rolelead'],
        '+977 staff -> nepal'     => [array_merge($staff, ['countryCode' => '977']), 'rolenepal'],
        'support -> nepal'        => [array_merge($staff, ['role' => 'support']), 'rolenepal'],
        'counter -> office'       => [$staff, 'roleoffice'],
        'accountant -> office'    => [array_merge($staff, ['role' => 'accountant']), 'roleoffice'],
    ];
    foreach ($cases as $l => [$m, $want]) {
        check("auto(): $l", ApTpl::auto($m)['tpl'] === $want, 'got ' . ApTpl::auto($m)['tpl']);
    }
    check('a +977 member gets Nepal\'s colours', ApTpl::auto(array_merge($base, ['countryCode' => '977']))['pal'] === 'nepal');

    echo "\n  Every face: PNG + SVG, nothing off the card\n";
    foreach ($people as $rk => $m) {
        $tpl = $KEYS[$rk];
        foreach (ApCard::SIDES as $side) {
            $s   = $sc($m, $side, $tpl);
            $png = ApCard::png($s, 1.0);
            $sz  = @getimagesizefromstring($png);
            $wantW = str_starts_with($side, 'id') ? 540 : 889;
            $svg = ApCard::svg($s);
            $xmlOk = @simplexml_load_string($svg) !== false;
            $off = [];
            foreach ($s->ops as $op) {
                if ($op['t'] !== 'text') {
                    continue;
                }
                $x0 = match ($op['anchor']) { 'middle' => $op['x'] - $op['w'] / 2, 'end' => $op['x'] - $op['w'], default => $op['x'] };
                if (($op['max'] > 0 && $op['w'] > $op['max'] + 0.5) || $x0 < -0.5 || $x0 + $op['w'] > $s->w + 0.5 || $op['y'] > $s->h || $op['y'] < 0) {
                    $off[] = $op['text'];
                }
            }
            check("$tpl $side: PNG {$wantW} wide, well-formed SVG, every text on the card",
                str_starts_with($png, "\x89PNG") && $sz !== false && $sz[0] === $wantW && str_starts_with(ltrim($svg), '<svg') && $xmlOk && $off === [],
                $off !== [] ? 'off: ' . implode(' | ', $off) : '');
        }
    }
    $print = @getimagesizefromstring(ApCard::png($sc($base, 'id-front', 'roleagent'), 300 / 25.4 / 10));
    check('print size: the ID front at 300 dpi is 638 px wide (54 mm)', $print !== false && abs($print[0] - 638) <= 2);
    check('ApCard::scene() draws a role key asked by name', ApCard::sceneHash(ApCard::scene($base, 'id-front', 'roleagent'), 1.0) === ApCard::sceneHash($sc($base, 'id-front', 'roleagent'), 1.0));

    // 3 Dec 2026 (mc3): a designation can be 80 characters (Security::clean(.., 80)) - it ends in "…", never off the card
    echo "\n  Long designations stay on the card (mc3)\n";
    $offOf = static function (ApScene $s): array {
        $off = [];
        foreach ($s->ops as $op) {
            if ($op['t'] !== 'text') {
                continue;
            }
            $x0 = match ($op['anchor']) { 'middle' => $op['x'] - $op['w'] / 2, 'end' => $op['x'] - $op['w'], default => $op['x'] };
            if (($op['max'] > 0 && $op['w'] > $op['max'] + 0.5) || $x0 < -0.5 || $x0 + $op['w'] > $s->w + 0.5) {
                $off[] = $op['text'] . ' (x1=' . round($x0 + $op['w'], 1) . ')';
            }
        }
        return $off;
    };
    $longEn = 'Accounts and Ticketing Supervisor, Head Office, Mehsana, Gujarat, India Region';
    $longNe = 'लेखा तथा टिकट सुपरिवेक्षक, मुख्य कार्यालय, मेहसाणा, गुजरात, भारत क्षेत्र';
    foreach (['en' => $longEn, 'ne' => $longNe] as $lang => $ds) {
        $longPeople = [
            'rolelead'   => array_merge($people['lead'], ['designation' => $ds]),
            'roleoffice' => array_merge($people['office'], ['designation' => $ds]),
            'rolenepal'  => array_merge($staff, ['role' => 'support', 'designation' => $ds]),
        ];
        foreach ($longPeople as $tpl => $m) {
            foreach (ApCard::SIDES as $side) {
                $off = $offOf($sc($m, $side, $tpl));
                check("$tpl $side, $lang designation of " . mb_strlen($ds) . ' letters: every text inside its box', $off === [], implode(' | ', $off));
            }
        }
    }
    $lf = $sc(array_merge($people['lead'], ['designation' => $longEn]), 'vc-front', 'rolelead');
    $ell = array_filter($lf->ops, static fn(array $o): bool => $o['t'] === 'text' && str_ends_with((string) $o['text'], '…') && str_starts_with((string) $o['text'], 'Accounts and Ticketing'));
    check('the Director card ends a too-long designation in "…"', $ell !== []);
    $shortOk = array_filter($sc($people['lead'], 'vc-front', 'rolelead')->ops, static fn(array $o): bool => $o['t'] === 'text' && (string) $o['text'] === 'Managing Director');
    check('a normal designation is drawn whole (no "…")', $shortOk !== []);

    echo "\n  The ID card\n";
    foreach ($people as $rk => $m) {
        $L = ApTpl::ROLE_LOOK[$rk];
        $s = $sc($m, 'id-front', $KEYS[$rk]);
        $rib = array_filter($s->ops, static fn(array $o): bool => $o['t'] === 'rect' && abs($o['y'] - 524) < 0.01 && abs($o['h'] - 60) < 0.01 && $o['w'] >= 540 && strcasecmp($o['fill'], $L['ribbon']) === 0);
        check("$rk ID front: the role ribbon in its own colour, with the role named", $rib !== [] && $has($s, $L['en']) && $has($s, $L['ne']));
        check("$rk ID front: the name and the code", $has($s, (string) $m['name']) && $has($s, (string) $m['idNo']));
        $b = $sc($m, 'id-back', $KEYS[$rk]);
        $duty = ApTpl::ROLE_DUTY[$rk][1];
        check("$rk ID back: owner line, the duty, the company phone and website, a QR",
            $has($b, 'यो कार्ड') && $has($b, mb_substr($duty, 0, 20)) && ($co['phone'] ?? '') !== '' && $has($b, (string) $co['phone'])
            && $has($b, ApCard::web($co)) && array_filter($b->ops, static fn(array $o): bool => $o['t'] === 'rect' && abs($o['x'] - 353) < 0.01 && abs($o['w'] - 148) < 0.01) !== []);
    }
    $agencyFront = $sc(array_merge($base, ['isOrg' => true]), 'id-front', 'roleagent');
    check('an agency\'s ribbon reads AGENCY', $has($agencyFront, 'AGENCY'));
    $careFront = $sc(array_merge($staff, ['role' => 'support']), 'id-front', 'rolenepal');
    check('a support member outside Nepal: CUSTOMER CARE', $has($careFront, 'CUSTOMER CARE'));
    check('the KYC mark is for agents only (a staff ID front has no KYC text)', !$has($sc($staff, 'id-front', 'roleoffice'), 'KYC'));

    echo "\n  The route: ⇄ drawn as shapes, from Settings\n";
    $back = $sc($base, 'id-back', 'roleagent');
    $glyph = array_filter($texts($back), static fn(string $t): bool => str_contains($t, '⇄') || str_contains($t, '→'));
    $tri = count(array_filter($back->ops, static fn(array $o): bool => $o['t'] === 'shape'));
    check('the ID back route has no ⇄ glyph in any text, and its arrow heads are shapes', $glyph === [] && $tri >= 2);
    check('the route foot reads the default route', $has($back, 'GUJARAT') && $has($back, 'RUPAIDIHA / NEPALGUNJ'));
    $r = ApTpl::roleRoute($people['nepal']);
    check('a Nepal-first member\'s route is turned round', $r['from'] === 'Rupaidiha / Nepalgunj' && $r['to'] === 'Gujarat');
    $set('ap_card_route_role', 'Surat → Kathmandu', 'string');
    $r = ApTpl::roleRoute($base);
    check('ap_card_route_role (→ works too) sets the route', $r['full'] === 'Surat ⇄ Kathmandu' && $r['toLast'] === 'Kathmandu'
        && $has($sc($base, 'id-back', 'roleagent'), 'SURAT') && $has($sc($base, 'id-back', 'roleagent'), 'KATHMANDU'));
    $set('ap_card_route_role', '', 'string');
    foreach ($people as $rk => $m) {
        foreach (ApCard::SIDES as $side) {
            $g = array_filter($texts($sc($m, $side, $KEYS[$rk])), static fn(string $t): bool => str_contains($t, '⇄'));
            if ($g !== []) {
                check("$rk $side: no ⇄ glyph text", false, implode(' | ', $g));
                continue 2;
            }
        }
    }
    check('no face of any role prints ⇄ as a font glyph', true);

    echo "\n  Real data on the visiting cards\n";
    $of = $sc($people['office'], 'vc-front', 'roleoffice');
    check('office front: the desk\'s name and the company help number', $has($of, 'MEHSANA') && $has($of, 'OFFICE') && $has($of, (string) $co['phone']));
    $ob = $sc($people['office'], 'vc-back', 'roleoffice');
    check('office back: the desk\'s address and hours', $has($ob, 'Silver Complex') && $has($ob, 'Open 7:00 am'));
    check('office booking link is counted per desk', ApTpl::officeLink(ApCard::prepare($people['office'])) === 'https://' . ApCard::web($co) . '/?src=card-msa');
    $af = $sc($base, 'vc-front', 'roleagent');
    $big = array_filter($af->ops, static fn(array $o): bool => $o['t'] === 'text' && $o['text'] === 'SHG-0041' && $o['font'] === 'monoB' && $o['size'] > 50);
    check('agent front: the agent code biggest (monoB 60)', $big !== []);
    check('agent link drops the hyphen (?ref=SHG0041), none for staff', ApTpl::agentLink(ApCard::prepare($base)) === 'https://' . ApCard::web($co) . '/#/?ref=SHG0041'
        && ApTpl::agentLink(ApCard::prepare($staff)) === '');
    $cf = $sc($people['crew'], 'vc-front', 'rolecrew');
    check('crew front: BUS chip with the bus number', $has($cf, 'BUS GJ-02-ZZ-4512'));
    $cf2 = $sc(array_merge($people['crew'], ['busNo' => '']), 'vc-front', 'rolecrew');
    check('crew front: no bus known, no BUS chip', !$has($cf2, 'BUS'));
    $cb = $sc($people['crew'], 'vc-back', 'rolecrew');
    check('crew back: the bus\'s own route ends', $has($cb, 'Surat') && $has($cb, 'Rupaidiha'));
    $set('ap_card_route_stops', 'Lucknow', 'string');
    check('crew back: route stops only when set', $has($sc($people['crew'], 'vc-back', 'rolecrew'), 'Lucknow') && !$has($cb, 'Lucknow'));
    $set('ap_card_route_stops', '', 'string');
    $nf = $sc($people['nepal'], 'vc-front', 'rolenepal');
    check('Nepal front: the Nepal WhatsApp from Settings, formatted', ApTpl::npWa() === ['9779800011111', '+977 980 001 1111'] && $has($nf, '+977 980 001 1111'));
    $nb = $sc($people['nepal'], 'id-back', 'rolenepal');
    check('Nepal ID back: the WhatsApp line under the duty', $has($nb, 'WhatsApp: +977 980 001 1111'));
    $set('nepal_whatsapp', '', 'string');
    $fb = ApTpl::npWa();
    check('no nepal_whatsapp: the first nepal_phone number instead', $fb[0] === '9779700011111' && $has($sc($people['nepal'], 'vc-front', 'rolenepal'), $fb[1]));
    $set('nepal_phone', '', 'string');
    $nf3 = $sc(array_merge($people['nepal'], ['waDisplay' => '', 'callDisplay' => '']), 'vc-front', 'rolenepal');
    check('neither set: no WhatsApp label, the company help number instead', ApTpl::npWa() === ['', ''] && !$has($nf3, 'WHATSAPP') && $has($nf3, (string) $co['phone']));
    check('the Nepal ID back has no empty "WhatsApp:" line', !$has($sc($people['nepal'], 'id-back', 'rolenepal'), 'WhatsApp:'));
    $set('nepal_whatsapp', '9779800011111', 'string');
    $set('nepal_phone', '+977 97000 11111 / 98000 22222', 'string');

    echo "\n  Missing facts: no placeholder, no empty label\n";
    $bare = array_merge($staff, ['name' => 'Sita', 'idNo' => '', 'wa' => '', 'waDisplay' => '', 'callDisplay' => '', 'validUntil' => '', 'designation' => '',
                                 'department' => '', 'bloodGroup' => '', 'branch' => '', 'address' => '', 'cardToken' => '', '_desk' => [], 'busNo' => '']);
    foreach ($KEYS as $rk => $tpl) {
        $m = match ($rk) {
            'lead'  => array_merge($bare, ['role' => 'superadmin']),
            'agent' => array_merge($bare, ['isAgent' => true, 'role' => 'agent']),
            'crew'  => array_merge($bare, ['crewRole' => 'driver']),
            'nepal' => array_merge($bare, ['countryCode' => '977', 'country' => 'NP']),
            default => $bare,
        };
        $bad = [];
        foreach (ApCard::SIDES as $side) {
            foreach ($texts($sc($m, $side, $tpl)) as $t) {
                $tt = trim($t);
                if ($tt === '' || preg_match('/\[[^\]]*\]|\{[a-z_]+\}|undefined|null/i', $tt) === 1
                    || preg_match('/^[·:\-]|[·\-]$|·\s*·|:\s*·/u', $tt) === 1
                    || preg_match('/(?:MOBILE|VALID|DEPT|AREA|BLOOD|DESK|OFFICE)\s*$/u', $tt) === 1 && preg_match('/BOOKING OFFICE|OFFICE STAFF|NEPAL DESK/u', $tt) !== 1) {
                    $bad[] = "$side: '$tt'";
                }
            }
        }
        $front = $sc($m, 'id-front', $tpl);
        check("$tpl with nothing known: no placeholder, no empty label, code PENDING", $bad === [] && $has($front, 'PENDING')
            && !$has($front, 'MOBILE') && !$has($front, 'VALID'), implode(' | ', $bad));
    }

    echo "\n  Review fixes (3 Dec 2026): no PENDING for customers, care number, English alone, crew route fits\n";
    // a member with no code yet: the ID card may say PENDING (staff), a visiting card never does
    foreach ($people as $rk => $m) {
        $nc = array_merge($m, ['idNo' => '']);
        $bad = [];
        foreach (['vc-front', 'vc-back'] as $side) {
            $sx = $sc($nc, $side, $KEYS[$rk]);
            if ($has($sx, 'PENDING')) {
                $bad[] = $side;
            }
        }
        check("$rk, no code yet: no visiting card face prints PENDING", $bad === [], implode(', ', $bad));
    }
    $ncA = array_merge($base, ['idNo' => '']);
    $af0 = $sc($ncA, 'vc-front', 'roleagent');
    $ab0 = $sc($ncA, 'vc-back', 'roleagent');
    check('agent, no code yet: no AGENT CODE label, the name in its place, the QR still there', !$has($af0, 'AGENT CODE') && $has($af0, 'Ramu Sawon')
        && array_filter($af0->ops, static fn(array $o): bool => $o['t'] === 'text' && $o['text'] === 'Ramu Sawon' && $o['y'] < 330) !== []);
    check('agent back, no code yet: "Book a ticket" + one "Open the website" box, no "Enter code" step', $has($ab0, 'Book a ticket') && $has($ab0, 'Open the website')
        && !$has($ab0, 'Enter code') && !$has($ab0, 'Book with my code') && $has($ab0, ApCard::web($co)));
    check('agent back WITH a code: both steps, the code to type', $has($sc($base, 'vc-back', 'roleagent'), 'Enter code') && $has($sc($base, 'vc-back', 'roleagent'), 'SHG-0041'));
    check('the ID front of a code-less agent still says PENDING (staff only)', $has($sc($ncA, 'id-front', 'roleagent'), 'PENDING'));

    // an India customer-care member: their own number (else the help line) is the big one, not the Nepal +977
    $care = array_merge($staff, ['role' => 'support', 'designation' => 'Customer Support']);
    $bigOf = static function (ApScene $s): string {
        foreach ($s->ops as $o) {
            if ($o['t'] === 'text' && $o['font'] === 'popB' && abs($o['y'] - 360.5) < 0.01) {
                return (string) $o['text'];
            }
        }
        return '';
    };
    $cf = $sc($care, 'vc-front', 'rolenepal');
    check('customer care front: own mobile big (MOBILE), the Nepal WhatsApp only small below', $bigOf($cf) === '+91 74879 33824' && $has($cf, 'MOBILE')
        && !$has($cf, 'WHATSAPP') && $has($cf, 'Nepal WhatsApp +977 980 001 1111'), 'big: ' . $bigOf($cf));
    $cf2 = $sc(array_merge($care, ['waDisplay' => '', 'callDisplay' => '']), 'vc-front', 'rolenepal');
    check('customer care, no own number: the company help line big (HELP)', $bigOf($cf2) === (string) $co['phone'] && $has($cf2, 'HELP'), 'big: ' . $bigOf($cf2));
    check('the Nepal desk itself keeps the Nepal WhatsApp big', $bigOf($sc($people['nepal'], 'vc-front', 'rolenepal')) === '+977 980 001 1111');

    // ap_card_bilingual OFF: every face of every role in English alone (no Nepali line left over)
    $set('ap_card_bilingual', '0', 'bool');
    foreach ($people as $rk => $m) {
        $deva = [];
        foreach (ApCard::SIDES as $side) {
            foreach ($texts($sc($m, $side, $KEYS[$rk])) as $t) {
                if (preg_match('/\p{Devanagari}/u', $t) === 1) {
                    $deva[] = "$side: $t";
                }
            }
        }
        check("$rk, bilingual OFF: no Nepali text on any face", $deva === [], implode(' | ', array_slice($deva, 0, 4)));
    }
    $eb = $sc($people['office'], 'id-back', 'roleoffice');
    check('bilingual OFF: the ID back in English (owner line, duty, "If found")', $has($eb, 'This card belongs to') && $has($eb, mb_substr(ApTpl::ROLE_DUTY['office'][1], 0, 20))
        && $has($eb, 'If found / Help'));
    $ens = $sc($people['crew'], 'vc-back', 'rolecrew');
    check('bilingual OFF: the crew SOS line in English', $has($ens, 'Emergency:') && $has($ens, 'SOS app'));
    $set('ap_card_bilingual', '1', 'bool');
    check('bilingual ON: the ID back keeps Nepali + English', $has($sc($people['office'], 'id-back', 'roleoffice'), 'यो कार्ड')
        && $has($sc($people['office'], 'id-back', 'roleoffice'), 'If found / Help'));

    // the crew back: long stops and long route ends stay in their own boxes (no overlap, nothing past the card)
    $set('ap_card_route_stops', 'Lucknow / Gorakhpur / Bahraich Junction / Nanpara Bus Stand', 'string');
    $long = array_merge($people['crew'], ['busFrom' => 'Ahmedabad Geeta Mandir Bus Port / Vadodara', 'busTo' => 'Kathmandu Gongabu Bus Park / Pokhara']);
    $cb = $sc($long, 'vc-back', 'rolecrew');
    $runs = [];
    foreach ($cb->ops as $o) {
        if ($o['t'] === 'text' && $o['y'] > 230 && $o['y'] < 300) {
            $x0 = match ($o['anchor']) { 'middle' => $o['x'] - $o['w'] / 2, 'end' => $o['x'] - $o['w'], default => $o['x'] };
            $runs[] = [$x0, $x0 + $o['w'], round($o['y'], 1), $o['text']];
        }
    }
    $clash = [];
    foreach ($runs as $i => $a) {
        foreach ($runs as $j => $b2) {
            if ($j > $i && abs($a[2] - $b2[2]) < 12 && $a[0] < $b2[1] && $b2[0] < $a[1]) {
                $clash[] = $a[3] . ' / ' . $b2[3];
            }
        }
    }
    $edge = array_filter($runs, static fn(array $r): bool => $r[0] < 56 || $r[1] > 833);
    check('crew back, long stops + long ends: from / stops / to never overlap and stay on the card', count($runs) >= 3 && $clash === [] && $edge === [],
        implode(' | ', $clash) . ' ' . count($runs) . ' runs');
    $set('ap_card_route_stops', '', 'string');
    echo "\n  A saved design still wins; the classic roll-back still works\n";
    $set('ap_card_role_auto', '1', 'bool');
    check('role cards ON, nothing saved: the member\'s role design', (ApTpl::pick($base, '') ?? [])['tpl'] === 'roleagent'
        && (ApTpl::pick($people['crew'], '') ?? [])['tpl'] === 'rolecrew');
    check('…and ApCard::scene() with no design asked draws it', ApCard::sceneHash(ApCard::scene($base, 'vc-front', ''), 1.0) === ApCard::sceneHash($sc($base, 'vc-front', 'roleagent'), 1.0));
    check('an old design asked by name stays old', ApTpl::pick($base, 'royal') === null && ApTpl::pick($base, 'portrait') === null);
    if (!ApTpl::ready()) {
        check('table ap_card_design exists (run database/upgrade-2026-12-01-aid1-card-design.sql)', false);
    } else {
        $u = 'mc2-test-' . bin2hex(random_bytes(4));
        Database::pdo()->prepare('INSERT INTO admins (username, password_hash, full_name, role, permissions, is_active) VALUES (?, ?, ?, ?, ?, 0)')
            ->execute([$u, Security::hashPassword(bin2hex(random_bytes(12))), 'Mc2 Test Row', 'agent', '[]']);
        $tid = (int) Database::pdo()->lastInsertId();
        try {
            $mm = ['id' => $tid] + $base;
            check('throwaway member, nothing saved: role design', ApTpl::designFor($tid) === null && (ApTpl::pick($mm, '') ?? [])['tpl'] === 'roleagent');
            $d = ApTpl::save($tid, ['tpl' => 'trust', 'pal' => 'ocean'], 0);
            check('a saved Studio design wins over the role design', ApTpl::pick($mm, '') === $d && $d['tpl'] === 'trust'
                && ApCard::sceneHash(ApCard::scene($mm, 'id-front', ''), 1.0) === ApCard::sceneHash(ApTpl::scene($mm, 'id-front', $d), 1.0));
            $d2 = ApTpl::save($tid, ['tpl' => 'rolecrew'], 0);
            check('a role key can be saved in the Studio too', (ApTpl::pick($mm, '') ?? [])['tpl'] === 'rolecrew' && $d2['tpl'] === 'rolecrew');
            ApTpl::clear($tid, 0);
            check('clear(): back to the role design', ApTpl::designFor($tid) === null && (ApTpl::pick($mm, '') ?? [])['tpl'] === 'roleagent');
        } finally {
            Database::delete('ap_card_design', 'admin_id = :a', ['a' => $tid]);
            Database::delete('audit_logs', "entity_type = 'admin' AND entity_id = :a AND action = 'agentpro.card_design'", ['a' => (string) $tid]);
            Database::delete('admins', 'id = :a', ['a' => $tid]);
            foreach (glob((defined('TICKET_PATH') ? TICKET_PATH : sys_get_temp_dir()) . '/apcard/m' . $tid . '-*') ?: [] as $f) { @unlink($f); }
        }
    }
    $set('ap_card_classic', '1', 'bool');
    check('classic roll-back ON: no role design (pick = null), the older card draws', ApTpl::roleAuto() === false && ApTpl::pick($base, '') === null);
    $set('ap_card_role_auto', '0', 'bool');
    $oldHash = ApCard::sceneHash(ApCard::scene($base, 'id-front', ''), 1.0);
    $set('ap_card_role_auto', '1', 'bool');
    check('…the very same card as with the role cards OFF', ApCard::sceneHash(ApCard::scene($base, 'id-front', ''), 1.0) === $oldHash);
    $set('ap_card_classic', '0', 'bool');
    $set('ap_card_role_auto', '0', 'bool');
    check('role cards OFF (the default): pick = null', ApTpl::pick($base, '') === null);

    echo "\n  No number typed in the code\n";
    $src = '';
    foreach (['/includes/agentpro-tpl.php', '/admin/agent-cards.php'] as $f) {
        $src .= (string) file_get_contents(dirname(__DIR__) . $f);
    }
    $hits = [];
    preg_match_all('/\+?977[ -]?9\d[\d -]{6,}|\b9\d{9}\b|\+91[ -]?[6-9]\d{4}[ -]?\d{5}|\b[6-9]\d{4} \d{5}\b/', $src, $hits);
    check('agentpro-tpl.php and agent-cards.php hold no phone number', ($hits[0] ?? []) === [], implode(', ', $hits[0] ?? []));
    $tpl = (string) file_get_contents(dirname(__DIR__) . '/includes/agentpro-tpl.php');
    check('the Nepal WhatsApp comes from Settings nepal_whatsapp / nepal_phone', str_contains($tpl, "Settings::getString('nepal_whatsapp'") && str_contains($tpl, "Settings::getString('nepal_phone'"));
} catch (Throwable $e) {
    check('unexpected error: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), false);
}

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
