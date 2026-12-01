<?php
/**
 * =====================================================================
 *  wc1-fest-test.php — festival calendar (MK1), one promo a day (MK5),
 *  offer push sender (MK6). 2 Dec 2026.
 *
 *  Local shari_test database, throwaway rows (prefix wc1test, phones
 *  98123007xx) deleted before and after; the push network is replaced by
 *  PromoPush::$sendHook so nothing leaves this machine. Settings touched are
 *  put back.
 *
 *     php -c .claude/php-dev.ini tests/wc1-fest-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
// This test flips mk_auto_mode / promo_push_on and adds a coupon: never on a live DB.
if (DB_NAME !== 'shari_test') { fwrite(STDERR, "not the test database
"); exit(2); }
require_once INCLUDE_PATH . '/festivals.php';
require_once INCLUDE_PATH . '/mktouch.php';
require_once INCLUDE_PATH . '/promopush.php';
require_once INCLUDE_PATH . '/mkautopilot.php';

set_exception_handler(static function (Throwable $e): void {
    echo "\n  UNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n\nFAILED: 1 (uncaught)\n";
    exit(1);
});

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }
function setS(string $k, mixed $v, string $type = 'string'): void { Settings::set($k, $v, $type, 'marketing', false); Settings::flush(); }

// Tables the offers builder (B6) owns: created here only when missing, and left.
Database::run("CREATE TABLE IF NOT EXISTS promo_items (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind ENUM('offer','festival','notice') NOT NULL DEFAULT 'notice', text_ne VARCHAR(120) NOT NULL, text_hi VARCHAR(120) NOT NULL DEFAULT '',
    text_en VARCHAR(120) NOT NULL DEFAULT '', start_date DATE NOT NULL, end_date DATE NOT NULL, coupon_id BIGINT UNSIGNED NULL, festival_id INT UNSIGNED NULL,
    cta ENUM('book','none') NOT NULL DEFAULT 'book', dir VARCHAR(8) NOT NULL DEFAULT '', town VARCHAR(60) NOT NULL DEFAULT '',
    country ENUM('all','IN','NP') NOT NULL DEFAULT 'all', push_ok TINYINT(1) NOT NULL DEFAULT 0, sort INT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1, created_by INT NULL, updated_at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
Database::run("CREATE TABLE IF NOT EXISTS promo_push_optin (endpoint_hash CHAR(64) NOT NULL PRIMARY KEY, phone10 VARCHAR(10) NULL, lang VARCHAR(5) NOT NULL DEFAULT 'ne',
    state ENUM('opted_in','opted_out') NOT NULL DEFAULT 'opted_out', voice_ok TINYINT(1) NOT NULL DEFAULT 0, source VARCHAR(20) NOT NULL DEFAULT 'app',
    updated_at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$KEYS = ['festival_cal_on', 'mk_touch_guard_on', 'promo_push_on', 'promo_push_daily_cap', 'promo_push_gap_days', 'promo_push_from', 'promo_push_to',
         'mk_auto_festivals', 'mk_auto_hour', 'mk_auto_mode'];
$saved = [];
foreach ($KEYS as $k) {
    $saved[$k] = Database::fetch('SELECT svalue, stype, sgroup, is_public FROM settings WHERE skey = :k', ['k' => $k]);
}
// Put settings back; also run on shutdown so a fatal error cannot leave them flipped.
$restored = false;
$restore = static function () use (&$restored, $saved): void {
    if ($restored) {
        return;
    }
    $restored = true;
    foreach ($saved as $k => $row) {
        if ($row === null) {
            Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        } else {
            Database::run('UPDATE settings SET svalue = :v, stype = :t, sgroup = :g, is_public = :p WHERE skey = :k',
                ['v' => $row['svalue'], 't' => $row['stype'], 'g' => $row['sgroup'], 'p' => $row['is_public'], 'k' => $k]);
        }
    }
    Settings::flush();
};
register_shutdown_function($restore);
$H = static fn (string $n): string => sha1('https://fcm.googleapis.com/fcm/send/wc1test-' . $n);
$MINE = array_map($H, ['A', 'B', 'C', 'D', 'E', 'F', 'Z']);
$cleanup = static function () use ($H): void {
    $hashes = array_map($H, ['A', 'B', 'C', 'D', 'E', 'F', 'Z']);
    $in = "'" . implode("','", $hashes) . "'";
    Database::run("DELETE FROM promo_push_log WHERE endpoint_hash IN ($in) OR phone10 LIKE '98123007%'
        OR promo_id IN (SELECT id FROM promo_items WHERE text_ne LIKE 'wc1test%')");
    Database::run("DELETE FROM promo_push_optin WHERE endpoint_hash IN ($in)");
    Database::run("DELETE FROM push_subscriptions WHERE endpoint_hash IN ($in)");
    Database::run("DELETE FROM promo_items WHERE text_ne LIKE 'wc1test%'");
    Database::run("DELETE FROM coupons WHERE code = 'WC1TEST'");
    Database::run("DELETE r FROM mk_recipients r JOIN mk_campaigns c ON c.id = r.campaign_id WHERE c.name = 'wc1test'");
    Database::run("DELETE FROM mk_campaigns WHERE name = 'wc1test'");
    Database::run("DELETE r FROM wa_marketing_recipients r JOIN wa_marketing_campaigns c ON c.id = r.campaign_id WHERE c.title = 'wc1test'");
    Database::run("DELETE FROM wa_marketing_campaigns WHERE title = 'wc1test'");
    Database::run("DELETE FROM festival_days WHERE slug LIKE 'wc1test%' OR slug = 'legacy-2031-01-01'");
};

echo "\n=== wc1 fest: festival calendar, one promo a day, offer push ===\n\n";
$cleanup();
$today = date('Y-m-d');
$plus = static fn (int $d): string => date('Y-m-d', strtotime($today . ' ' . ($d >= 0 ? '+' : '') . $d . ' days'));
try {
    setS('festival_cal_on', false, 'bool'); setS('mk_touch_guard_on', false, 'bool'); setS('promo_push_on', false, 'bool');
    setS('promo_push_daily_cap', 200, 'int'); setS('promo_push_gap_days', 3, 'int'); setS('promo_push_from', 10, 'int'); setS('promo_push_to', 19, 'int');
    setS('mk_auto_hour', 10, 'int');

    section('MK1 calendar: seed + BS label');
    check('festival_days ready', Festivals::ready());
    check('BS label of 2027-01-14 = माघ १, २०८३', Festivals::bsLabel('2027-01-14') === 'माघ १, २०८३', Festivals::bsLabel('2027-01-14'));
    check('BS label blank for no date', Festivals::bsLabel(null) === '' && Festivals::bsLabel('') === '');
    $seed = Database::fetchAll("SELECT slug, verified, note FROM festival_days WHERE slug IN ('dashain-2027','tihar-2027','chhath-2027','holi-2027','teej-2027','maghe-sankranti-2027','sonam-lhosar-2027','eid-ul-fitr-2027','navratri-2027','tamu-lhosar-2026')");
    check('seed: 10 key festivals present', count($seed) === 10, (string) count($seed));
    check('seed: every note asks the owner to check', array_filter($seed, static fn ($r) => !str_contains((string) $r['note'], Festivals::NOTE_CHECK)) === []);
    check('seed: shipped unverified', array_filter($seed, static fn ($r) => (int) $r['verified'] !== 0) === []);

    section('MK1 calendar: save / verify rules');
    $a = Festivals::save(0, ['slug' => 'wc1test-a', 'name_ne' => 'परीक्षण चाड', 'name_en' => 'Test fest', 'ad_date' => $plus(5),
        'go_days_before' => 10, 'back_days_after' => 7, 'verified' => '1'], 0);
    check('new row with date + tick is verified', Festivals::isVerified($a));
    Festivals::save($a, ['name_ne' => 'परीक्षण चाड', 'ad_date' => $plus(6), 'go_days_before' => 10, 'back_days_after' => 7, 'verified' => '1'], 0);
    check('moving the date clears the tick (even with the box ticked)', !Festivals::isVerified($a));
    check('tick again', Festivals::setVerified($a, true, 0) && Festivals::isVerified($a));
    Festivals::save($a, ['name_ne' => 'परीक्षण चाड २', 'ad_date' => $plus(6), 'go_days_before' => 10, 'back_days_after' => 7, 'verified' => '1'], 0);
    check('renaming with the same date keeps the tick', Festivals::isVerified($a));
    $b = Festivals::save(0, ['slug' => 'wc1test-b', 'name_ne' => 'BS परीक्षण', 'bs_date' => '२०८४-०६-२३', 'verified' => '0'], 0);
    $bRow = Database::fetch('SELECT ad_date, verified FROM festival_days WHERE id = :i', ['i' => $b]);
    check('BS date 2084-06-23 is stored as AD 2027-10-09, unverified', ($bRow['ad_date'] ?? '') === '2027-10-09' && (int) $bRow['verified'] === 0, (string) ($bRow['ad_date'] ?? ''));
    $c = Festivals::save(0, ['slug' => 'wc1test-c', 'name_ne' => 'मिति नभएको', 'ad_date' => '', 'verified' => '1'], 0);
    check('a row without a date can never be verified', !Festivals::isVerified($c) && !Festivals::setVerified($c, true, 0));
    $threw = false;
    try { Festivals::save(0, ['name_ne' => '  ', 'ad_date' => $plus(3)], 0); } catch (InvalidArgumentException $e) { $threw = true; }
    check('Nepali name required', $threw);
    $threw = false;
    try { Festivals::save(0, ['name_ne' => 'x', 'ad_date' => '2027-02-31'], 0); } catch (InvalidArgumentException $e) { $threw = true; }
    check('bad AD date refused', $threw);
    $ids = array_map(static fn ($r) => (int) $r['id'], Festivals::verified());
    check('verified() has the ticked row, not the unticked ones', in_array($a, $ids, true) && !in_array($b, $ids, true) && !in_array($c, $ids, true));

    section('MK1 autopilot: festival_cal_on');
    setS('mk_auto_festivals', "2030-05-05 | पुरानो चाड");
    setS('festival_cal_on', false, 'bool');
    $f0 = MkAutopilot::festivals();
    check('switch OFF: autopilot reads the old text exactly', count($f0) === 1 && $f0[0] === ['date' => '2030-05-05', 'name' => 'पुरानो चाड']);
    setS('festival_cal_on', true, 'bool');
    $f1 = MkAutopilot::festivals();
    $names = array_column($f1, 'name');
    check('switch ON: verified calendar row used', in_array('परीक्षण चाड २', $names, true));
    check('switch ON: unverified rows never used', !in_array('BS परीक्षण', $names, true) && !in_array('मिति नभएको', $names, true));
    check('switch ON: the old text is not mixed in', !in_array('पुरानो चाड', $names, true));
    $now = MkAutopilot::festivalNow($today);
    check('festivalNow: own 10-day window picks the row 6 days away', ($now['go']['name'] ?? '') === 'परीक्षण चाड २' && (int) ($now['go']['days'] ?? 0) === 6);
    Database::run('UPDATE festival_days SET go_days_before = 4 WHERE id = :i', ['i' => $a]);
    $now = MkAutopilot::festivalNow($today);
    check('festivalNow: a 4-day window does not pick it 6 days early', ($now['go']['name'] ?? '') !== 'परीक्षण चाड २');
    Database::run('UPDATE festival_days SET go_days_before = 10 WHERE id = :i', ['i' => $a]);
    Festivals::setVerified($a, false, 0);
    if (Festivals::verified() === []) {
        $f2 = MkAutopilot::festivals();
        check('switch ON, nothing verified: falls back to the old text', count($f2) === 1 && $f2[0]['name'] === 'पुरानो चाड');
    } else {
        check('switch ON, nothing verified: (skipped, locally ticked rows exist)', true);
    }
    Festivals::setVerified($a, true, 0);
    $cur = Festivals::current($today);
    check('Festivals::current() go = the verified row', (int) ($cur['go']['id'] ?? 0) === $a);
    setS('festival_cal_on', false, 'bool');

    section('MK1 import of the old list');
    setS('mk_auto_festivals', "2031-01-01 | पुरानो परीक्षण\nnot a line");
    check('import adds 1 unverified row', Festivals::importLegacy(0) === 1
        && (int) Database::scalar("SELECT verified FROM festival_days WHERE slug = 'legacy-2031-01-01'", [], 9) === 0);
    check('import again adds nothing', Festivals::importLegacy(0) === 0);

    section('MK5 MkTouch: one promo per person per day');
    $P = ['A' => '9812300701', 'B' => '9812300702', 'C' => '9812300703', 'D' => '9812300704', 'F' => '9812300706', 'M' => '9812300707', 'Q' => '9812300708'];
    check('nobody touched before', !MkTouch::touchedToday($P['B']) && !MkTouch::touchedToday('91' . $P['M']));
    $camp = Database::insert('mk_campaigns', ['name' => 'wc1test', 'channel' => 'wa_template', 'status' => 'done']);
    Database::insert('mk_recipients', ['campaign_id' => $camp, 'phone' => '91' . $P['B'], 'state' => 'sent', 'sent_at' => date('Y-m-d H:i:s')]);
    Database::insert('mk_recipients', ['campaign_id' => $camp, 'phone' => '91' . $P['Q'], 'state' => 'read', 'sent_at' => date('Y-m-d H:i:s', strtotime('-1 day'))]);
    check('AiSensy/autopilot send today = touched (any phone form)', MkTouch::touchedToday($P['B']) && MkTouch::touchedToday('+91 ' . $P['B']));
    check('a send yesterday is not today', !MkTouch::touchedToday($P['Q']));
    $run = Database::insert('mk_campaigns', ['name' => 'wc1test', 'channel' => 'wa_template', 'status' => 'running']);
    Database::insert('mk_recipients', ['campaign_id' => $run, 'phone' => '91' . $P['M'], 'state' => 'queued']);
    $man = Database::insert('mk_campaigns', ['name' => 'wc1test', 'channel' => 'wa_manual', 'status' => 'running']);
    Database::insert('mk_recipients', ['campaign_id' => $man, 'phone' => '91' . $P['Q'], 'state' => 'queued']);
    check('queued in a running automatic campaign = touched', MkTouch::touchedToday($P['M']));
    check('waiting in a one-tap (wa_manual) list = not touched', !MkTouch::touchedToday($P['Q']));
    $wc = Database::insert('wa_marketing_campaigns', ['created_by' => 1, 'title' => 'wc1test', 'template_name' => 'x', 'template_lang' => 'ne',
        'body_vars' => '[]', 'country' => 'all', 'state' => 'complete', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
    Database::insert('wa_marketing_recipients', ['campaign_id' => $wc, 'phone' => '977' . $P['F'], 'state' => 'delivered',
        'attempted_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
    check('Meta-direct marketing attempted today = touched', MkTouch::touchedToday($P['F']));
    MkTouch::note($H('Z'), null, null, false, 500);
    check('a FAILED push touched nobody', !MkTouch::touchedToday($H('Z')));
    $set = MkTouch::touchedSet();
    check('touchedSet keys use the autopilot "k"+phone form', isset($set['k' . $P['B']]) && !isset($set[$P['B']]));

    section('MK6 promo push: candidates + preview');
    $mkSub = static function (string $n, string $phone, string $lang, int $active = 1) use ($H): void {
        Database::insert('push_subscriptions', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/wc1test-' . $n, 'endpoint_hash' => $H($n),
            'p256dh' => 'x', 'auth' => 'y', 'phone' => $phone, 'lang' => $lang, 'is_active' => $active]);
    };
    $optin = static function (string $n, string $phone, string $state) use ($H): void {
        Database::run('INSERT INTO promo_push_optin (endpoint_hash, phone10, lang, state, source, updated_at) VALUES (:h, :p, :l, :s, :src, NOW())',
            ['h' => $H($n), 'p' => $phone, 'l' => 'ne', 's' => $state, 'src' => 'test']);
    };
    $mkSub('A', $P['A'], 'hi'); $optin('A', $P['A'], 'opted_in');               // gets it
    $mkSub('B', $P['B'], 'ne'); $optin('B', $P['B'], 'opted_in');               // had a WhatsApp promo today
    $mkSub('C', $P['C'], 'ne'); $optin('C', $P['C'], 'opted_in');               // pushed yesterday (gap)
    $mkSub('D', $P['D'], 'ne'); $optin('D', $P['D'], 'opted_out');              // said no
    $mkSub('E', $P['A'], 'ne'); $optin('E', $P['A'], 'opted_in');               // second phone of A
    $mkSub('F', '', 'ne', 0); $optin('F', '', 'opted_in');                      // dead subscription
    $mkSub('Z', '9812300709', 'ne');                                            // trip alerts only, never opted in
    Database::insert('promo_push_log', ['endpoint_hash' => $H('C'), 'phone10' => $P['C'], 'promo_id' => null, 'channel' => 'push', 'state' => 'sent',
        'sent_at' => date('Y-m-d H:i:s', strtotime('-1 day'))]);

    $fid = Festivals::save(0, ['slug' => 'wc1test-fest', 'name_ne' => 'परीक्षण शुभकामना', 'ad_date' => $today, 'verified' => '0'], 0);
    $pFest = Database::insert('promo_items', ['kind' => 'festival', 'text_ne' => 'wc1test शुभ चाड', 'start_date' => $today, 'end_date' => $today,
        'festival_id' => $fid, 'push_ok' => 1, 'sort' => -32000]);
    $pFake = Database::insert('promo_items', ['kind' => 'offer', 'text_ne' => 'wc1test १०% छुट आज', 'start_date' => $today, 'end_date' => $today,
        'push_ok' => 1, 'sort' => -31999]);
    $pNp = Database::insert('promo_items', ['kind' => 'notice', 'text_ne' => 'wc1test नेपाल मात्र', 'start_date' => $today, 'end_date' => $today,
        'country' => 'NP', 'push_ok' => 1, 'sort' => -31998]);
    $pNoPush = Database::insert('promo_items', ['kind' => 'notice', 'text_ne' => 'wc1test push होइन', 'start_date' => $today, 'end_date' => $today,
        'push_ok' => 0, 'sort' => -31997]);
    $pOk = Database::insert('promo_items', ['kind' => 'notice', 'text_ne' => 'wc1test बस सेवा सुरु', 'text_hi' => 'wc1test बस सेवा शुरू', 'start_date' => $today,
        'end_date' => $plus(2), 'push_ok' => 1, 'dir' => 'go', 'sort' => -31996]);
    $pick = PromoPush::promo();
    check('unverified festival item skipped, fake discount skipped, NP-only and push_ok=0 skipped', (int) ($pick['id'] ?? 0) === $pOk, (string) ($pick['id'] ?? 'null'));
    $cand = PromoPush::candidates($pick);
    $got = array_map(static fn ($r) => trim((string) $r['endpoint_hash']), $cand['list']);
    check('A is in the list (newest device of the number)', in_array($H('E'), $got, true) xor in_array($H('A'), $got, true));
    check('B (WhatsApp promo today) removed', !in_array($H('B'), $got, true) && $cand['removedWa'] >= 1);
    check('C (pushed yesterday, gap 3) removed', !in_array($H('C'), $got, true) && $cand['removedGap'] >= 1);
    check('D opted out / F inactive / Z never opted in: not there', !in_array($H('D'), $got, true) && !in_array($H('F'), $got, true) && !in_array($H('Z'), $got, true));
    check('second device of the same number removed', $cand['removedDup'] >= 1);
    $pv = PromoPush::preview();
    check('preview returns {reach, removedWa}', isset($pv['reach'], $pv['removedWa']) && $pv['reach'] >= 1 && $pv['removedWa'] >= 1, json_encode(['reach' => $pv['reach'], 'removedWa' => $pv['removedWa']]));

    section('MK6 promo push: window, switch, send');
    $at = static fn (int $h): int => (int) strtotime($today . sprintf(' %02d:05:00', $h));
    setS('mk_auto_mode', 'auto');
    check('09:05 outside the window', PromoPush::outsideWindow($at(9)) !== '');
    check('10:05 waits for the autopilot (mk_auto_hour 10 + 1)', str_contains(PromoPush::outsideWindow($at(10)), 'autopilot'));
    check('12:05 inside', PromoPush::outsideWindow($at(12)) === '');
    check('19:05 outside', PromoPush::outsideWindow($at(19)) !== '');
    $sent = [];
    // Only this test's endpoints "succeed"; any other local row fails and its log row goes in cleanup.
    PromoPush::$sendHook = static function (array $sub, array $payload, int $ttl, string $urg, string $topic) use (&$sent, $MINE): array {
        $h = trim((string) $sub['endpoint_hash']);
        $sent[] = ['hash' => $h, 'payload' => $payload, 'ttl' => $ttl, 'urg' => $urg, 'topic' => $topic];
        return in_array($h, $MINE, true) ? ['ok' => true, 'http' => 201, 'error' => ''] : ['ok' => false, 'http' => 0, 'error' => 'test: not mine'];
    };
    $r = PromoPush::run(false, $at(12));
    check('switch OFF: nothing sent', $sent === [] && $r['sent'] === 0 && str_contains((string) $r['skipped'], 'off'));
    setS('promo_push_on', true, 'bool');
    $r = PromoPush::run(false, $at(21));
    check('switch ON at 21:05: nothing sent (window)', $sent === [] && $r['sent'] === 0);
    $r = PromoPush::run(false, $at(12));
    $mine = array_values(array_filter($sent, static fn ($s) => in_array($s['hash'], [$H('A'), $H('B'), $H('C'), $H('D'), $H('E'), $H('F'), $H('Z')], true)));
    check('switch ON at 12:05: exactly one of my phones got it (A)', count($mine) === 1 && in_array($mine[0]['hash'], [$H('A'), $H('E')], true), json_encode($r));
    $one = $mine[0] ?? ['payload' => [], 'ttl' => 0, 'urg' => '', 'topic' => ''];
    check('silent, low urgency, 12 h TTL, topic shgpromo, tag shg-promo', ($one['payload']['silent'] ?? false) === true && $one['urg'] === 'low'
        && $one['ttl'] === 43200 && $one['topic'] === 'shgpromo' && ($one['payload']['tag'] ?? '') === 'shg-promo');
    check('link counts as a campaign landing (?src=push&dir=go)', ($one['payload']['url'] ?? '') === '/?src=push&dir=go', (string) ($one['payload']['url'] ?? ''));
    check('Nepali text (opt-in language ne)', ($one['payload']['body'] ?? '') === 'wc1test बस सेवा सुरु' && ($one['payload']['lang'] ?? '') === 'ne');
    check('promo_push_log row written', Database::exists("SELECT id FROM promo_push_log WHERE endpoint_hash = :h AND promo_id = :p AND state = 'sent'",
        ['h' => $mine[0]['hash'] ?? '', 'p' => $pOk]));
    check('MkTouch now says A was touched today (push book)', MkTouch::touchedToday($P['A']) && MkTouch::touchedToday((string) ($mine[0]['hash'] ?? 'x')));
    $sent = [];
    PromoPush::run(false, $at(13));
    $again = array_filter($sent, static fn ($s) => in_array($s['hash'], [$H('A'), $H('E')], true));
    check('second run the same day: A not pushed again', $again === []);
    setS('promo_push_daily_cap', PromoPush::sentToday(), 'int');
    $r = PromoPush::run(false, $at(14));
    check('daily cap reached -> skipped', str_contains((string) $r['skipped'], 'cap'), (string) $r['skipped']);
    setS('promo_push_daily_cap', 200, 'int');

    section('MK6 honesty');
    check('discount words need a coupon', PromoPush::claimsDiscount('१०% छुट') && PromoPush::claimsDiscount('Rs 200 off') && !PromoPush::claimsDiscount('दशैंको शुभकामना'));
    Festivals::setVerified($fid, true, 0);
    check('festival item goes once its date is verified', (int) (PromoPush::promo()['id'] ?? 0) === $pFest);
    Database::run('UPDATE promo_items SET is_active = 0 WHERE id = :i', ['i' => $pFest]);
    $cid = Database::insert('coupons', ['code' => 'WC1TEST', 'title' => 'wc1test', 'discount_type' => 'percent', 'discount_value' => 10, 'max_discount' => 200,
        'min_amount' => 0, 'valid_from' => $today, 'valid_until' => $today, 'is_active' => 1, 'auto_apply' => 1]);
    Database::run('UPDATE promo_items SET coupon_id = :c WHERE id = :i', ['c' => $cid, 'i' => $pFake]);
    check('discount item goes when its coupon runs today', (int) (PromoPush::promo()['id'] ?? 0) === $pFake);
    Database::run('UPDATE coupons SET is_active = 0 WHERE id = :c', ['c' => $cid]);
    check('...and not when the coupon is off', (int) (PromoPush::promo()['id'] ?? 0) !== $pFake);
    unset($pNp, $pNoPush);

    section('review fixes');
    $src = (string) file_get_contents(__FILE__);
    check('test stops unless DB_NAME is shari_test', str_contains($src, "if (DB_NAME !== 'shari_test')"));
    $pids = array_map('intval', array_column(Database::fetchAll("SELECT id FROM promo_items WHERE text_ne LIKE 'wc1test%'"), 'id'));
    check('every promo_push_log row of the test promos is removed by cleanup (not only test hashes)',
        str_contains($src, "promo_id IN (SELECT id FROM promo_items WHERE text_ne LIKE 'wc1test%')") && $pids !== []);
    check('sendHook succeeds only for the test endpoints', (PromoPush::$sendHook)(['endpoint_hash' => sha1('someone-else')], [], 0, 'low', 't')['ok'] === false
        && (PromoPush::$sendHook)(['endpoint_hash' => $H('A')], [], 0, 'low', 't')['ok'] === true);
    $adm = (string) file_get_contents(dirname(__DIR__) . '/admin/festivals.php');
    check('WhatsApp guard hooks marked not wired', MkTouch::WA_HOOKS_WIRED === false);
    check('admin: guard checkbox disabled + "not active yet" while hooks are not wired',
        str_contains($adm, '<input type="checkbox" disabled> WhatsApp मा पनि') && str_contains($adm, 'not active yet'));
    check('admin: mk_touch_guard_on only saved once hooks are wired',
        (bool) preg_match("/if \(MkTouch::WA_HOOKS_WIRED\) \{\s*Settings::set\('mk_touch_guard_on'/", $adm));
    check('admin: honesty text no longer promises one promo a day across WhatsApp',
        !str_contains($adm, 'एक जनालाई दिनमा एक promo भन्दा बढी कहिल्यै होइन') && str_contains($adm, 'push book अझै हेर्दैन'));
} finally {
    PromoPush::$sendHook = null;
    $cleanup();
    $restore();
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
