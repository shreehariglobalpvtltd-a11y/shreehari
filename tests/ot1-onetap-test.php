<?php
/**
 * =====================================================================
 *  ot1-onetap-test.php — एक क्लिक टिकट · one-tap ticket (owner 4 Dec 2026:
 *  "agent panel, admin panel ani customer app ma same one click ticket,
 *   nam number matra, male/female + seat S Hari AI le decide").
 *
 *   A switch onetap_on: absent = ON, 0 = off, ?classic=1 / ?full=1 = off
 *   B SmartBook includes the card on top and drops the Sajilo quick card while it is on
 *   C the card's config: csrf, company code, agents list (none for an agent's own login)
 *   D the AI: name -> ♀ / ♂ (TicketBot::suggest via NameGuess), a family (2 seats) is
 *     never guessed, an unclear name stays null; the plan comes with seat + fare
 *   E ONE sale: QuickTicket::sell with the bot's gender + expect{} -> confirmed,
 *     the passenger row carries the AI's gender, the seat is the plan's
 *   F the script: bot + sell actions, gender + expect sent, no innerHTML, ES5 (no =>, let, const)
 *   G the customer app adopts the name guess (05-router: source 'name', genderAuto)
 *
 *    php -c .claude/php-dev.ini tests/ot1-onetap-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/quickticket.php';
require_once INCLUDE_PATH . '/ticketbot.php';

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 400) : '') . "\n"; }
}
$root = dirname(__DIR__);
$setSwitch = static function (?string $v): void {
    if ($v === null) {
        Database::query("DELETE FROM settings WHERE skey = 'onetap_on'");
    } else {
        Database::query("INSERT INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES ('onetap_on', :v, 'bool', 'booking', 'test', 0)
                         ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)", ['v' => $v]);
    }
    (new ReflectionProperty('Settings', 'cache'))->setValue(null, null);   // Settings loads once per request
};
$was = Database::scalar("SELECT svalue FROM settings WHERE skey = 'onetap_on'", [], null);

/* ---------------- A switch ---------------- */
echo "A switch\n";
if (!defined('SHG_APP')) { define('SHG_APP', true); }
$src = (string) file_get_contents($root . '/admin/_onetap.php');
check('A1 _onetap.php defines OneTapCard::on() with onetap_on default ON', str_contains($src, "Settings::getBool('onetap_on', true)"));
check('A2 ?classic=1 / ?full=1 turn it off for one page', str_contains($src, "\$_GET['classic']") && str_contains($src, "\$_GET['full']"));
$mig = (string) @file_get_contents($root . '/database/upgrade-2026-12-04-ot1-onetap.sql');
check('A3 migration adds onetap_on = 1 with a rollback note', str_contains($mig, "'onetap_on', '1'") && str_contains($mig, 'ROLLBACK'));

/* ---------------- B SmartBook ---------------- */
echo "B SmartBook\n";
$sb = (string) file_get_contents($root . '/admin/smartbook.php');
check('B1 smartbook.php includes _onetap.php', str_contains($sb, "require __DIR__ . '/_onetap.php'"));
$b0 = strpos($sb, '<?php if (!$otOn):'); $b1 = strpos($sb, "require __DIR__ . '/_sajilo-host.php'"); $b2 = strpos($sb, 'id="sbxDiscJump"'); $b3 = strpos($sb, '<?php endif; /* !$otOn */ ?>');
check('B2 the Sajilo quick card only when the one-tap card is off', $b0 !== false && $b1 !== false && $b3 !== false && $b0 < $b1 && $b1 < $b3);
check('B3 the discount jump only when the one-tap card is off', $b2 !== false && $b0 < $b2 && $b2 < $b3);
$pos1 = strpos($sb, "/_onetap.php'"); $pos2 = strpos($sb, 'class="sbx-top"');
check('B4 the card comes before the full form', $pos1 !== false && $pos2 !== false && $pos1 < $pos2);

/* ---------------- C config ---------------- */
echo "C config\n";
ob_start(); require_once $root . '/admin/_onetap.php'; ob_end_clean();   // defines the class (its card output is dropped here)
check('C1 OneTapCard class loaded', class_exists('OneTapCard'));
$setSwitch(null);
check('C2 no row = ON', OneTapCard::on() === true);
$setSwitch('0');
check('C3 onetap_on 0 = OFF', OneTapCard::on() === false);
$setSwitch('1');
check('C4 onetap_on 1 = ON', OneTapCard::on() === true);
$_GET['classic'] = '1';
check('C5 ?classic=1 = OFF', OneTapCard::on() === false);
unset($_GET['classic']);
$render = static function (array $vars): string {
    extract($vars);
    ob_start();
    try { include dirname(__DIR__) . '/admin/_onetap.php'; } catch (Throwable $e) { echo 'ERR ' . $e->getMessage(); }
    return (string) ob_get_clean();
};
$coCode = 'SHG-0001';
$html = $render(['ownAgent' => '', 'agents' => [['code' => 'SHG-0003', 'name' => 'Test Agent', 'city' => 'Vadodara']], 'coCode' => $coCode, 'discOn' => true, 'discAgent' => false, 'admin' => ['full_name' => 'Desk', 'username' => 'desk']]);
$cfg = preg_match('~window\.OT_CFG = (\{.*?\});</script>~s', $html, $m) === 1 ? json_decode($m[1], true) : null;
check('C6 office card: config with csrf + company + agents', is_array($cfg) && ($cfg['company'] ?? '') === 'SHG-0001' && ($cfg['agents'][0]['code'] ?? '') === 'SHG-0003' && ($cfg['csrf'] ?? '') !== '', substr($html, 0, 300));
check('C7 the card, the full-form button, the script and the css', str_contains($html, 'id="otCard"') && str_contains($html, 'id="otMore"') && str_contains($html, '43-onetap.js') && str_contains($html, 'onetap.css'));
check('C8 office with discount: cap > 0', is_array($cfg) && (float) $cfg['disc'] > 0);
$html2 = $render(['ownAgent' => 'SHG-0003', 'agents' => [['code' => 'SHG-0009', 'name' => 'X', 'city' => '']], 'coCode' => $coCode, 'discOn' => true, 'discAgent' => true, 'admin' => ['full_name' => 'Agent Ram', 'username' => 'a']]);
$cfg2 = preg_match('~window\.OT_CFG = (\{.*?\});</script>~s', $html2, $m2) === 1 ? json_decode($m2[1], true) : null;
check('C9 an agent: own code locked, no agents list, discount from commission', is_array($cfg2) && $cfg2['own'] === 'SHG-0003' && $cfg2['agents'] === [] && $cfg2['discAgent'] === true);
$setSwitch('0');
check('C10 switch off: the include prints nothing', trim($render(['coCode' => $coCode])) === '');
$setSwitch('1');
/* ot1b: a Nepal window (NPJ: NPR, Rupaidiha -> Gujarat) */
require_once INCLUDE_PATH . '/counterdesk.php';
$html3 = $render(['ownAgent' => '', 'agents' => [], 'coCode' => $coCode, 'discOn' => true, 'sbDesk' => 'NPJ', 'admin' => ['full_name' => 'NPJ clerk', 'username' => 'npj']]);
$cfg3 = preg_match('~window\.OT_CFG = (\{.*?\});</script>~s', $html3, $m3) === 1 ? json_decode($m3[1], true) : null;
check('C11 Nepal desk: opens on its own direction (toIndia), NPR at the desk rate, +977',
    is_array($cfg3) && $cfg3['dir'] === CounterDesk::direction('NPJ') && $cfg3['dir'] === 'toIndia' && $cfg3['cur'] === 'NPR' && (float) $cfg3['rate'] === CounterDesk::rate('NPJ') && $cfg3['cc'] === 'NP', json_encode($cfg3));
check('C12 India desk / office: no direction forced, INR', is_array($cfg) && $cfg['dir'] === '' && $cfg['cur'] === 'INR');

/* ---------------- D the AI ---------------- */
echo "D the AI\n";
$staff = Database::fetch("SELECT * FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1") ?: ['id' => 1, 'role' => 'superadmin'];
$sugF = TicketBot::suggest(['name' => 'Sita Kumari', 'phone' => '', 'seats' => 1], $staff);
$sugM = TicketBot::suggest(['name' => 'Ram Bahadur', 'phone' => '', 'seats' => 1], $staff);
$sugX = TicketBot::suggest(['name' => 'Xqz Vbn', 'phone' => '', 'seats' => 1], $staff);
$sugP = TicketBot::suggest(['name' => 'Sita Kumari', 'phone' => '', 'seats' => 2], $staff);
check('D1 "Sita Kumari" -> Female from the name', ($sugF['fields']['gender']['value'] ?? null) === 'Female' && ($sugF['fields']['gender']['source'] ?? '') === 'name', json_encode($sugF['fields']['gender'] ?? null));
check('D2 "Ram Bahadur" -> Male from the name', ($sugM['fields']['gender']['value'] ?? null) === 'Male', json_encode($sugM['fields']['gender'] ?? null));
check('D3 an unclear name stays null (the safe lone seat)', array_key_exists('value', $sugX['fields']['gender'] ?? []) && $sugX['fields']['gender']['value'] === null, json_encode($sugX['fields']['gender'] ?? null));
check('D4 a party of 2 is never guessed', array_key_exists('value', $sugP['fields']['gender'] ?? []) && $sugP['fields']['gender']['value'] === null, json_encode($sugP['fields']['gender'] ?? null));
$plan = $sugF['plan'] ?? null;
$sugN = TicketBot::suggest(['name' => 'Sita Kumari', 'phone' => '', 'seats' => 1, 'direction' => 'toIndia'], $staff);
check('D6 the Nepal window direction: a Rupaidiha -> Gujarat plan', is_array($sugN['plan'] ?? null) && $sugN['plan']['direction'] === 'toIndia', (string) ($sugN['planError'] ?? ''));
check('D5 the plan: seat + fare + boarding',is_array($plan) && count((array) $plan['seats']) === 1 && (float) ($plan['fare']['total'] ?? 0) > 0 && (string) $plan['boardingCode'] !== '', (string) ($sugF['planError'] ?? ''));

/* ---------------- E one sale ---------------- */
echo "E one sale\n";
if (is_array($plan)) {
    $agentCode = Settings::getString('company_agent_code', 'SHG-0001');
    // the desk is signed in, as on the real page: without it create() keeps the passenger's 30-minute cut-off (failed 12:30-13:00 IST every day)
    $hadAdmin = $_SESSION[ADMIN_SESSION_KEY] ?? null;
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => (int) $staff['id'], 'username' => (string) ($staff['username'] ?? ''), 'role' => 'superadmin', 'permissions' => [], 'last_seen' => time(), 'logged_in_at' => time()];
    try {
        $res = QuickTicket::sell([
            'name' => 'Sita Kumari', 'phone' => '9811100' . random_int(100, 999), 'country' => 'NP', 'gender' => 'Female',
            'seats' => (int) $plan['seatCount'], 'direction' => $plan['direction'], 'date' => $plan['date'],
            'boarding' => explode(' @ ', (string) $plan['boarding'])[0], 'prefer' => $plan['seats'], 'agentCode' => $agentCode, 'pay' => 'cash',
            'expect' => ['date' => $plan['date'], 'direction' => $plan['direction'], 'boardingCode' => $plan['boardingCode'], 'seats' => $plan['seatCount'], 'total' => $plan['fare']['total']],
        ], $staff);
        check('E1 confirmed sale with a PNR', ($res['status'] ?? '') === 'confirmed' && ($res['pnr'] ?? '') !== '', json_encode($res));
        $g = Database::scalar('SELECT gender FROM booking_passengers WHERE booking_id = :b AND is_primary = 1 LIMIT 1', ['b' => (int) $res['bookingId']], '');
        check('E2 the passenger row carries the AI gender (Female)', $g === 'Female', (string) $g);
        check('E3 the seat is the one the card showed', ($res['seats'] ?? []) === $plan['seats'], json_encode([$res['seats'] ?? null, $plan['seats']]));
        check('E4 ticket links for the animation card', !empty($res['viewUrl']) && !empty($res['printUrl']) && isset($res['whatsapp']));
    } catch (Throwable $e) {
        check('E1 confirmed sale', false, $e->getMessage());
    }
    if ($hadAdmin === null) { unset($_SESSION[ADMIN_SESSION_KEY]); } else { $_SESSION[ADMIN_SESSION_KEY] = $hadAdmin; }
} else {
    check('E0 a plan to sell on', false, 'no plan');
}

/* ---------------- F the script ---------------- */
echo "F the script\n";
$js = (string) file_get_contents($root . '/assets/js/43-onetap.js');
check('F1 asks the AI (bot) and sells (sell)', str_contains($js, "'customer_plan' : 'bot'") && str_contains($js, "'customer_sell' : 'sell'"));
check('F2 sends the gender + expect{} (what the card showed)', str_contains($js, 'gender: s.gender') && str_contains($js, 'expect: {'));
check('F3 no innerHTML (passenger names are text)', !str_contains($js, 'innerHTML'));
check('F4 ES5: no arrow functions / let / const', !preg_match('~=>|\blet\s|\bconst\s~', $js));
check('F5 plan_changed re-shows the new plan', str_contains($js, "plan_changed"));
$css = (string) file_get_contents($root . '/assets/css/onetap.css');
check('F6 reduced motion turns the animation off', str_contains($css, 'prefers-reduced-motion:reduce'));
check('F7 the rest of the page folds while the card is on (ot7: on the staff-only ot-sfull, toggled with ot-full on the desk)', str_contains($css, 'html.ot-on:not(.ot-sfull) main.wrap') && str_contains($js, "if (d.documentElement.classList.contains('ot-on')) d.documentElement.classList.toggle('ot-sfull', on);"));
check('F7b ot7: no rule ending in "> *" hangs on html.ot-full (a customer tap would restyle the whole page)', !preg_match('~html[^{,]*\\.ot-full\\)?[^{,]*>\\s*\\*~', $css));
check('F8 Nepal window: NPR first, the desk direction, ?sbdate= from "book this bus"', str_contains($js, "C.cur !== 'NPR'") && str_contains($js, "dir: land.dir || C.dir || ''") && str_contains($js, "q.get('sbdate')"));

/* ---------------- G customer app ---------------- */
echo "G customer app\n";
$r = (string) file_get_contents($root . '/assets/js/05-router.js');
check('G1 the card adopts the name guess (source name)', str_contains($r, "f.gender.source === 'name'") && str_contains($r, 'qt.genderAuto = true'));
check('G2 a tapped gender wins over the guess', str_contains($r, "if (k === 'gender') qt.genderAuto = false"));

/* ---------------- H ot1c: the customer home + the 📍 pickup chooser ---------------- */
echo "H ot1c customer home + pickup\n";
$mig = (string) @file_get_contents($root . '/database/upgrade-2026-12-04-ot1c-onetap-cust.sql');
check('H1 migration: onetap_cust_on, public (SHG_BOOT), rollback line', str_contains($mig, "'onetap_cust_on', '1', 'bool'") && str_contains($mig, ', 1);') && str_contains($mig, 'ROLLBACK'));
$tpl = (string) file_get_contents($root . '/app.template.html');
$qtAt = strpos($tpl, 'id="quickTicket"'); $otAt = strpos($tpl, 'id="otCard"');
check('H2 the template mounts the same card inside #quickTicket (hidden until the script)', $qtAt !== false && $otAt !== false && $otAt > $qtAt && str_contains($tpl, '<section class="ot ot--cust" id="otCard" hidden'));
check('H3 the template loads onetap.css + 43-onetap.js (asset version)', str_contains($tpl, '/assets/css/onetap.css?v=') && str_contains($tpl, '/assets/js/43-onetap.js?v='));
check('H4 customer mode: customer_plan / customer_sell, the app\'s own client + COD-OTP sheet', str_contains($js, "'customer_plan'") && str_contains($js, "'customer_sell'") && str_contains($js, 'shgApi.post(') && str_contains($js, 'ShgCodOtp.handle('));
check('H5 customer mode: a mobile is required, no agent / discount sent', str_contains($js, '(ph.length === 0 && !C.cust)') && str_contains($js, 'if (!C.cust) {'));
check('H6 the booking joins the phone\'s list (shgQtAdopt) + "Open my ticket"', str_contains($js, 'w.shgQtAdopt(j.data, r.ph)') && str_contains($js, "'#/ticket/'"));
check('H7 router: shgOneTapCust gate (staff + switch), QuickBot steps aside, Book lands on the card', str_contains($r, 'function shgOneTapCust()') && str_contains($r, 'onetap_cust_on') && str_contains($r, 'if (shgOneTapCust()) return;') && str_contains($r, "classList.contains('ot-cust-on')"));
check('H8 pickup: AI picks, tap lists the stops ahead, the choice is sent as boarding', str_contains($js, 'function pickList(') && str_contains($js, 'boarding: s.board') && str_contains($js, "a[i].ahead !== false") && str_contains($js, "s.board = o.name"));
check('H9 pickup resets on ⇄ and on the next passenger', substr_count($js, "s.board = ''") >= 3);
$cssC = (string) file_get_contents($root . '/assets/css/onetap.css');
check('H10 CSS: SmartBook folds behind the card, the card stands even with sb-on', str_contains($cssC, 'html.ot-cust-on:not(.ot-full) #smartBook{display:none!important}') && str_contains($cssC, 'html.ot-cust-on #quick-ticket{display:block!important'));
/* 14 Dec 2026 (phase0): the ot1c bump was shg-v353; every later release bumps it again (v363 on 13 Dec),
   so "bumped for the new home" = v353 or newer - the old v35[3-9] pattern failed on every release after v359. */
check('H11 sw cache bumped for the new home', preg_match("~^var VERSION = 'shg-v(\\d+)'~m", (string) file_get_contents($root . '/sw.js'), $swm) === 1 && (int) $swm[1] >= 353, (string) ($swm[1] ?? ''));
/* the server keeps a tapped pickup: ask for the plan's second stop and get it back */
$base = TicketBot::suggest(['name' => 'Ram Bahadur', 'phone' => '', 'seats' => 1], $staff);
$alt = null;
foreach ((array) ($base['plan']['stops'] ?? []) as $st) {
    if (($st['ahead'] ?? true) !== false && ($st['name'] ?? '') !== '' && Boarding::stopDisplay((string) $st['name'])['name'] !== ($base['plan']['boardingName'] ?? '')) { $alt = (string) $st['name']; break; }
}
if ($alt === null) {
    check('H12 (skipped: the plan has one stop ahead)', true);
} else {
    $pick = TicketBot::suggest(['name' => 'Ram Bahadur', 'phone' => '', 'seats' => 1, 'boarding' => $alt], $staff);
    check('H12 a tapped pickup comes back as the plan\'s pickup (' . $alt . ')', /* tkt: the plan answers with the stop's short passenger name ("Nana Chiloda"), the list has the full one */ ($pick['plan']['boardingName'] ?? '') === Boarding::stopDisplay($alt)['name'], (string) ($pick['plan']['boardingName'] ?? ($pick['planError'] ?? '')));
}

/* nf1 (owner 20 Dec 2026): the same card on top of the staff Home (.network); Full form = the ticket page, opened */
$home = (string) file_get_contents($root . '/admin/home.php');
$hAt = strpos($home, "require __DIR__ . '/_onetap.php';"); $sjAt = strpos($home, "require __DIR__ . '/_sajilo-host.php';");
check('N1 Home includes the one-tap card, above the Sajilo home', $hAt !== false && $sjAt !== false && $hAt < $sjAt);
check('N2 Home asks for the home mode and keeps a Nepal desk on its own page', str_contains($home, '$otHome    = true;') && str_contains($home, '!$npDesk && $bookHref === \'/admin/smartbook.php\''));
check('N3 the Book button steps aside only once the card is drawn', str_contains($home, 'html.ot-home:has(#otCard[data-ready]) #h2Book{display:none!important}'));
check('N4 home mode never folds the page (ot-home, not ot-on) and its Full form is the ticket page', str_contains($src, '!empty($otHome) ? "\'ot-home\'" : "\'ot-on\'"') && str_contains($src, "'/admin/smartbook.php#otfull'"));
check('N5 the script follows C.full, and #otfull opens the full form on the ticket page', str_contains($js, 'if (C.full) { w.location.href = C.full; return; }') && str_contains($js, "w.location.hash === '#otfull'"));

/* restore */
if ($was === null) { $setSwitch(null); } else { $setSwitch((string) $was); }

echo "\n  ot1-onetap: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
