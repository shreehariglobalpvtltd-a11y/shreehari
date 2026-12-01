<?php
/**
 * =====================================================================
 *  wc1-promo-test.php — offers strip (MK2), refer-a-friend (MK3) and the
 *  offer-message choices (MK4), wc1 B6, 2 Dec 2026.
 *
 *  Local shari_test database, throwaway rows (deleted before and after:
 *  phones 98123991xx, coupon WC1PROMOT, bookings WC1PROMO-*), settings
 *  touched are put back. The API files are run in a child PHP process with
 *  a faked session (this file with --api=...), so nothing leaves this machine.
 *
 *     php -c .claude/php-dev.ini tests/wc1-promo-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- child mode: render one admin page as one admin (the bank1-portals-test harness) ---- */
if (($argv[1] ?? '') === '--hit') {
    $spec = json_decode((string) base64_decode((string) ($argv[2] ?? '')), true);
    ob_start();
    require_once dirname(__DIR__) . '/includes/bootstrap.php';
    $page = (string) ($spec['page'] ?? '');
    if (!defined('DB_NAME') || DB_NAME !== 'shari_test' || preg_match('#^admin/[a-z0-9\-]+\.php$#', $page) !== 1) { exit(2); }
    $a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => (int) $spec['as']]);
    $_SESSION[ADMIN_SESSION_KEY] = [
        'id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) $a['full_name'],
        'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time(),
        'must_change_pw' => false, 'via_otp' => false,
    ];
    $_GET  = is_array($spec['get'] ?? null) ? $spec['get'] : [];
    $_POST = is_array($spec['post'] ?? null) ? $spec['post'] : [];
    if (is_array($spec['post'] ?? null)) { $_POST[CSRF_TOKEN_NAME] = Security::csrfToken(); }
    $_SERVER['REQUEST_METHOD'] = is_array($spec['post'] ?? null) ? 'POST' : 'GET';
    $_SERVER['REQUEST_URI'] = $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/' . $page;
    $_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    register_shutdown_function(static function (): void {
        $body = '';
        while (ob_get_level() > 0) { $body = (string) ob_get_clean() . $body; }
        $loc = '';
        foreach (headers_list() as $h) { if (stripos($h, 'Location:') === 0) { $loc = trim(substr($h, 9)); } }
        echo '@@PM@@' . base64_encode((string) json_encode(['loc' => $loc, 'body' => base64_encode($body)])) . '@@';
    });
    chdir(dirname(__DIR__) . '/admin');
    require dirname(__DIR__) . '/' . $page;
    exit(0);
}

/* ---- child mode: run one API file as a given (verified) customer ---------------- */
$opt = getopt('', ['api:', 'uid::', 'phone::', 'body::', 'get::', 'nocsrf::', 'unverified::', 'keys:']);
if (isset($opt['api'])) {
    $_SESSION = [];
    $_SERVER['REQUEST_METHOD'] = isset($opt['get']) ? 'GET' : 'POST';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.91';
    // JSON travels base64-encoded: Windows' escapeshellarg turns double quotes into spaces.
    $_POST = isset($opt['body']) ? (array) json_decode((string) base64_decode((string) $opt['body']), true) : [];
    $_GET  = isset($opt['get']) ? (array) json_decode((string) base64_decode((string) $opt['get']), true) : [];
    // The API's _init.php loads the app itself, so the session keys come from the parent.
    [$csrfKey, $userKey] = explode(',', (string) $opt['keys']);
    if (!isset($opt['nocsrf'])) {
        $_SESSION[$csrfKey] = 'wc1promotesttoken';
        $_SERVER['HTTP_X_CSRF_TOKEN'] = 'wc1promotesttoken';
    }
    $uid = (int) ($opt['uid'] ?? 0);
    if ($uid > 0) {
        $_SESSION[$userKey] = ['id' => $uid, 'phone' => (string) ($opt['phone'] ?? ''), 'last_seen' => time()];
        if (!isset($opt['unverified'])) {
            $_SESSION['shg_cust_otp'] = $uid;     // CustomerProfile::SESSION_KEY: the WhatsApp code was passed
        }
    }
    require dirname(__DIR__) . '/api/' . basename((string) $opt['api']);
    exit;
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/promostrip.php';
require_once INCLUDE_PATH . '/friendref.php';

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
function setB(string $k, bool $v): void { Settings::set($k, $v, 'bool', 'marketing', true); Settings::flush(); }
/** Run one API in a child process; returns the decoded JSON (or ['raw' => text]). */
function api(string $file, array $args = []): array {
    $php = PHP_BINARY;
    $ini = php_ini_loaded_file();
    $cmd = escapeshellarg($php) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__) . ' --api=' . escapeshellarg($file)
         . ' --keys=' . escapeshellarg(CSRF_TOKEN_NAME . ',' . USER_SESSION_KEY);
    foreach ($args as $k => $v) {
        $cmd .= ' --' . $k . ($v === true ? '' : '=' . escapeshellarg(is_array($v) ? base64_encode((string) json_encode($v)) : (string) $v));
    }
    $out = (string) shell_exec($cmd . ' 2>&1');
    $j = json_decode(trim(substr($out, (int) strpos($out, '{'))), true);
    return is_array($j) ? $j : ['raw' => $out];
}

/** Render one admin page in a child process. @return array{loc:string, body:string} */
function hit(int $as, string $page, array $get = [], ?array $post = null): array {
    $ini = php_ini_loaded_file();
    $spec = base64_encode((string) json_encode(['as' => $as, 'page' => $page, 'get' => $get, 'post' => $post]));
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__) . ' --hit ' . $spec . ' 2>&1');
    if (preg_match('/@@PM@@([A-Za-z0-9+\/=]+)@@/', $out, $m) !== 1) {
        return ['loc' => '', 'body' => '(no result) ' . substr($out, 0, 400)];
    }
    $r = json_decode((string) base64_decode($m[1]), true) ?: [];
    return ['loc' => (string) ($r['loc'] ?? ''), 'body' => (string) base64_decode((string) ($r['body'] ?? ''))];
}
function clean(string $b): bool {
    return stripos($b, 'Warning:') === false && stripos($b, 'Fatal error') === false && stripos($b, 'Deprecated:') === false
        && stripos($b, 'Notice:') === false && stripos($b, 'Application error') === false && stripos($b, '(no result)') === false;
}

const OWNER = '9812399101';
const FRIEND = '9812399102';
const FRIEND2 = '9812399103';
const OLDIE = '9812399104';
const MARK_BY = 987650001;
const EP = 'https://fcm.googleapis.com/fcm/send/wc1-promo-test-endpoint-0001';

$KEYS = ['promo_strip_on', 'friend_ref_on', 'friend_ref_reward_text', 'friend_ref_max_month', 'promo_prefs_on', 'festival_cal_on'];
$saved = [];
foreach ($KEYS as $k) {
    $saved[$k] = Database::fetch('SELECT svalue, stype, is_public FROM settings WHERE skey = :k', ['k' => $k]);
}
$phones = [OWNER, FRIEND, FRIEND2, OLDIE];
$cleanup = static function () use ($phones): void {
    Database::run('DELETE FROM promo_items WHERE created_by = :b', ['b' => MARK_BY]);
    Database::run("DELETE FROM coupons WHERE code = 'WC1PROMOT'");
    foreach ($phones as $p) {
        Database::run('DELETE FROM friend_ref_claims WHERE friend_phone10 = :p', ['p' => $p]);
        Database::run('DELETE c FROM friend_ref_claims c JOIN friend_refs r ON r.code = c.code WHERE r.owner_phone10 = :p', ['p' => $p]);
        Database::run('DELETE FROM friend_refs WHERE owner_phone10 = :p', ['p' => $p]);
        Database::run('DELETE FROM mk_optin WHERE phone = :p', ['p' => $p]);
        Database::run('DELETE FROM mk_optout WHERE phone = :p', ['p' => $p]);
        Database::run('DELETE FROM promo_push_optin WHERE phone10 = :p OR endpoint_hash = :h', ['p' => $p, 'h' => sha1('voice:' . $p)]);
    }
    Database::run('DELETE FROM promo_push_optin WHERE endpoint_hash = :h', ['h' => sha1(EP)]);
    Database::run('DELETE FROM push_subscriptions WHERE endpoint_hash = :h', ['h' => sha1(EP)]);
    Database::run("DELETE bl FROM booking_legs bl JOIN bookings b ON b.id = bl.booking_id WHERE b.pnr LIKE 'WC1PROMO-%'");
    Database::run("DELETE FROM bookings WHERE pnr LIKE 'WC1PROMO-%'");
    Database::run("DELETE FROM rate_limits WHERE bucket IN ('promo_prefs', 'friend_ref_get', 'friend_ref_claim')");
    foreach (Database::fetchAll("SELECT id FROM admins WHERE username LIKE 'wc1promo-%'") as $a) {
        try { Database::run('DELETE FROM admin_profiles WHERE admin_id = :a', ['a' => $a['id']]); } catch (Throwable $e) {}
        Database::delete('admins', 'id = :i', ['i' => $a['id']]);
    }
};
$mkAdmin = static function (string $role): int {
    return (int) Database::insert('admins', ['username' => 'wc1promo-' . $role . '-' . bin2hex(random_bytes(3)),
        'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT),
        'full_name' => 'wc1 promo test ' . $role, 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0]);
};
$booking = static function (string $phone, string $status, string $created, string $travel, string $tag): int {
    $sid = (int) Database::scalar('SELECT MIN(id) FROM schedules', [], 0);
    $id = Database::insert('bookings', ['pnr' => 'WC1PROMO-' . $tag, 'contact_phone' => $phone, 'status' => $status, 'created_at' => $created]);
    Database::insert('booking_legs', ['booking_id' => $id, 'schedule_id' => $sid, 'travel_date' => $travel]);
    return $id;
};

echo "\n=== wc1 B6: offers strip, refer-a-friend, offer-message choices ===\n\n";
$cleanup();
try {
    section('migrations: tables + switches (all OFF, public where the app reads them)');
    foreach (['promo_items', 'friend_refs', 'friend_ref_claims', 'promo_push_optin'] as $t) {
        check("table $t exists", Database::fetch("SHOW TABLES LIKE '$t'") !== null);
    }
    foreach (['promo_strip_on' => 1, 'friend_ref_on' => 1, 'promo_prefs_on' => 1, 'friend_ref_reward_text' => 0, 'friend_ref_max_month' => 0] as $k => $pub) {
        check("$k is_public = $pub", $saved[$k] !== null && (int) $saved[$k]['is_public'] === $pub);
    }
    check('promo_items has push_ok', Database::fetch("SHOW COLUMNS FROM promo_items LIKE 'push_ok'") !== null);

    section('MK2 honesty rules');
    $e = [];
    $base = ['kind' => 'notice', 'start_date' => todayISO(), 'end_date' => addDaysISO(todayISO(), 5)];
    foreach ([
        'दशैंमा ५०% छुट' => '%', 'Free ticket for Tihar' => 'free', 'टिकटमा छुट पाउनुहोस्' => 'छुट',
        'सिट बाँकी कम छ, बुक गर्नुहोस्' => 'seat count', 'Only 3 seats left' => 'only N', 'आज मात्र बुक गर्नुहोस्' => 'today only',
        'टिकट ₹500 मा' => 'amount without coupon', 'हेर्नुहोस् www.example.com' => 'link', 'Hurry, book now' => 'rush',
        'बस नम्बर 123457 चल्छ' => 'number not a real fare/time',
    ] as $text => $why) {
        check("rejected: $why", PromoStrip::validate($base + ['text_ne' => $text], $e) === null && isset($e['text_ne']), $e['text_ne'] ?? '');
    }
    check('"departs" (छुट्छ) is not a discount word', PromoStrip::wordsWhy('बस सुरतबाट छुट्छ', false) === '');
    check('a plain greeting passes', PromoStrip::validate(array_merge($base, ['kind' => 'festival', 'text_ne' => 'दशैंको शुभकामना 🙏 घर जाने बस अनलाइन']), $e) !== null, json_encode($e, JSON_UNESCAPED_UNICODE));
    check('over 90 characters is refused (never cut silently)', PromoStrip::validate($base + ['text_ne' => str_repeat('क', 95)], $e) === null);
    check('offer kind without a coupon is refused', PromoStrip::validate(array_merge($base, ['kind' => 'offer', 'text_ne' => 'तिहार अफर']), $e) === null && isset($e['coupon_id']));
    check('end before start is refused', PromoStrip::validate(['kind' => 'notice', 'text_ne' => 'सूचना', 'start_date' => todayISO(), 'end_date' => addDaysISO(todayISO(), -1)], $e) === null && isset($e['end_date']));
    check('BS label: 2027-01-14 = माघ १', PromoStrip::bsLabel('2027-01-14') === 'माघ १', PromoStrip::bsLabel('2027-01-14'));

    section('MK2 strip: switch, dates, coupon-derived amount, country');
    setB('promo_strip_on', false);
    $cid = Database::insert('coupons', ['code' => 'WC1PROMOT', 'title' => 'wc1 test', 'discount_type' => 'flat', 'discount_value' => 100,
        'min_amount' => 0, 'auto_apply' => 1, 'is_active' => 1, 'valid_from' => todayISO(), 'valid_until' => addDaysISO(todayISO(), 3)]);
    $row = PromoStrip::validate(array_merge($base, ['kind' => 'offer', 'coupon_id' => $cid, 'text_ne' => 'तिहार अफर — घर जाने बस', 'cta' => 'book', 'dir' => 'go', 'push_ok' => '1']), $e);
    check('  kind stored as offer', ($row['kind'] ?? '') === 'offer');
    check('offer row with a running coupon validates', $row !== null, json_encode($e, JSON_UNESCAPED_UNICODE));
    $idOffer = PromoStrip::save((array) $row, 0, MARK_BY);
    check('  push_ok stored', (int) Database::scalar('SELECT push_ok FROM promo_items WHERE id = :i', ['i' => $idOffer]) === 1);
    $idNp = PromoStrip::save(['kind' => 'notice', 'text_ne' => 'नेपाल नम्बरलाई सूचना', 'text_hi' => '', 'text_en' => '', 'start_date' => todayISO(),
        'end_date' => addDaysISO(todayISO(), 2), 'coupon_id' => null, 'festival_id' => null, 'cta' => 'none', 'dir' => '', 'town' => '', 'country' => 'NP', 'push_ok' => 0, 'sort' => 0], 0, MARK_BY);
    $idOld = PromoStrip::save(['kind' => 'notice', 'text_ne' => 'पुरानो सूचना', 'text_hi' => '', 'text_en' => '', 'start_date' => addDaysISO(todayISO(), -9),
        'end_date' => addDaysISO(todayISO(), -1), 'coupon_id' => null, 'festival_id' => null, 'cta' => 'none', 'dir' => '', 'town' => '', 'country' => 'all', 'push_ok' => 0, 'sort' => 0], 0, MARK_BY);
    $idRaw = Database::insert('promo_items', ['kind' => 'notice', 'text_ne' => '50% off today only', 'start_date' => todayISO(), 'end_date' => todayISO(), 'created_by' => MARK_BY]);
    check('switch OFF: nothing', PromoStrip::active() === []);
    setB('promo_strip_on', true);
    $ids = static fn (array $l): array => array_column($l, 'id');
    $all = PromoStrip::active();
    $mine = array_values(array_filter($all, static fn ($i) => in_array((int) $i['id'], [$idOffer, $idNp, $idOld, $idRaw], true)));
    check('switch ON: the offer row shows', in_array((string) $idOffer, $ids($mine), true));
    $o = $mine[array_search((string) $idOffer, $ids($mine), true)] ?? [];
    check('  amount comes from the coupon (flat 100)', ($o['offer']['amt'] ?? null) == 100 && ($o['offer']['type'] ?? '') === 'flat');
    check('  Nepali second line: ₹100 छुट · … सम्म', str_contains((string) ($o['sub']['ne'] ?? ''), '₹100 छुट') && str_contains((string) ($o['sub']['ne'] ?? ''), 'सम्म'), (string) ($o['sub']['ne'] ?? ''));
    check('  until = the coupon end when sooner', ($o['until'] ?? '') === addDaysISO(todayISO(), 3));
    check('  no seat counts / countdown fields', !isset($o['left']) && !isset($o['offer']['left']));
    check('ended row hidden', !in_array((string) $idOld, $ids($mine), true));
    check('raw DB row with "50% off today only" hidden on read', !in_array((string) $idRaw, $ids($mine), true));
    check('Nepal-only row hidden for unknown country', !in_array((string) $idNp, $ids($mine), true));
    check('Nepal-only row shown for NP', in_array((string) $idNp, $ids(PromoStrip::active(null, 'NP')), true));
    Database::run('UPDATE coupons SET is_active = 0 WHERE id = :i', ['i' => $cid]);
    check('coupon stopped → its offer row disappears', !in_array((string) $idOffer, $ids(PromoStrip::active()), true));
    Database::run('UPDATE coupons SET is_active = 1 WHERE id = :i', ['i' => $cid]);
    // review fix: the coupon's own limits are printed, never a bare "₹100 छुट" for everyone
    $rt = Database::fetch('SELECT id, from_city, to_city FROM routes ORDER BY id LIMIT 1');
    Database::run('UPDATE coupons SET first_booking_only = 1, per_user_limit = 1, route_id = :r WHERE id = :i', ['r' => $rt !== null ? (int) $rt['id'] : null, 'i' => $cid]);
    $l = PromoStrip::active();
    $o = $l[array_search((string) $idOffer, $ids($l), true)] ?? [];
    $sub = (string) ($o['sub']['ne'] ?? '');
    check('limited coupon: "पहिलो बुकिङमा मात्र" in the line', str_contains($sub, 'पहिलो बुकिङमा मात्र'), $sub);
    check('  "एक व्यक्तिलाई एक पटक मात्र" in the line', str_contains($sub, 'एक व्यक्तिलाई एक पटक मात्र'), $sub);
    check('  English says first booking only + once per person', str_contains((string) ($o['sub']['en'] ?? ''), 'first booking only') && str_contains((string) ($o['sub']['en'] ?? ''), 'once per person'));
    if ($rt !== null) {
        check('  route coupon names its route', str_contains($sub, (string) $rt['from_city'] . ' → ' . (string) $rt['to_city'] . ' बसमा मात्र'), $sub);
    }
    check('  offer carries the limits', !empty($o['offer']['first']) && (int) ($o['offer']['perUser'] ?? 0) === 1);
    check('subLine without limits has no "मात्र"', !str_contains(PromoStrip::subLine(['type' => 'flat', 'amt' => 50, 'max' => 0, 'min' => 0, 'ahead' => 0], '')['ne'], 'मात्र'));
    Database::run('UPDATE coupons SET first_booking_only = 0, per_user_limit = 0, route_id = NULL WHERE id = :i', ['i' => $cid]);
    setB('festival_cal_on', false);
    check('festival greeting off while festival_cal_on = 0', PromoStrip::festivalGreeting(todayISO()) === []);

    section('MK2 api/promos.php');
    setB('promo_strip_on', false);
    $r = api('promos.php', ['get' => []]);
    check('off → {on:false, items:[]}', ($r['ok'] ?? false) === true && ($r['data']['on'] ?? true) === false && ($r['data']['items'] ?? null) === []);
    setB('promo_strip_on', true);
    $r = api('promos.php', ['get' => []]);
    check('on → lists the offer row', in_array((string) $idOffer, array_column($r['data']['items'] ?? [], 'id'), true), substr(json_encode($r, JSON_UNESCAPED_UNICODE), 0, 200));

    section('MK3 FriendRef core');
    setB('friend_ref_on', false);
    check('switch OFF: claim refused (off)', FriendRef::claim('FAAAAAA', FRIEND)['why'] === 'off');
    setB('friend_ref_on', true);
    Settings::set('friend_ref_max_month', 1, 'int', 'marketing', false); Settings::flush();
    $code = FriendRef::codeFor(OWNER);
    check('code format F + 6', FriendRef::normCode($code) === $code && strlen($code) === 7, $code);
    check('same phone → same code', FriendRef::codeFor(OWNER) === $code);
    check('link uses ?fr= and src=fr, never ?ref=', str_contains(FriendRef::link($code), '?fr=' . $code) && str_contains(FriendRef::link($code), 'src=fr') && !str_contains(FriendRef::link($code), 'ref='));
    check('share text is Nepali first and has the link', str_contains(FriendRef::shareText($code), 'यात्रा') && str_contains(FriendRef::shareText($code), $code));
    check('bad code refused', FriendRef::claim('XYZ', FRIEND)['why'] === 'bad_code');
    check('own code refused (self)', FriendRef::claim($code, OWNER)['why'] === 'self');
    $booking(OLDIE, 'completed', date('Y-m-d H:i:s', time() - 40 * 86400), addDaysISO(todayISO(), -38), 'OLD1');
    check('old customer refused (not_new)', FriendRef::claim($code, OLDIE)['why'] === 'not_new');
    $c1 = FriendRef::claim(strtolower($code), FRIEND);
    check('new friend recorded (code case-insensitive)', $c1['ok'] === true, $c1['msg']);
    check('  state pending', Database::scalar('SELECT state FROM friend_ref_claims WHERE friend_phone10 = :p', ['p' => FRIEND]) === 'pending');
    check('same friend again refused', FriendRef::claim($code, FRIEND)['why'] === 'already');
    check('monthly cap (1) refuses the next friend', FriendRef::claim($code, FRIEND2)['why'] === 'cap');

    section('MK3 evaluate: due only after a confirmed, travelled, unrefunded trip');
    $bCan = $booking(FRIEND, 'cancelled', date('Y-m-d H:i:s'), addDaysISO(todayISO(), -1), 'F1C');
    FriendRef::evaluate();
    check('cancelled trip → still pending', Database::scalar('SELECT state FROM friend_ref_claims WHERE friend_phone10 = :p', ['p' => FRIEND]) === 'pending');
    $bFut = $booking(FRIEND, 'confirmed', date('Y-m-d H:i:s'), addDaysISO(todayISO(), 2), 'F1F');
    FriendRef::evaluate();
    check('confirmed but not travelled → pending, booking linked', Database::fetch('SELECT state, booking_id FROM friend_ref_claims WHERE friend_phone10 = :p', ['p' => FRIEND]) == ['state' => 'pending', 'booking_id' => $bFut]);
    Database::run('UPDATE booking_legs SET travel_date = :d WHERE booking_id = :b', ['d' => addDaysISO(todayISO(), -1), 'b' => $bFut]);
    check('travelled → evaluate moves 1 to due', FriendRef::evaluate() === 1);
    $claimId = (int) Database::scalar('SELECT id FROM friend_ref_claims WHERE friend_phone10 = :p', ['p' => FRIEND]);
    $walletBefore = (int) Database::scalar('SELECT COUNT(*) FROM commissions', [], 0);
    check('paid_by_hand records who + note', FriendRef::decide($claimId, 'paid', 1, 'हातैले ५०० दिइयो'));
    $row = Database::fetch('SELECT state, decided_by, paid_note FROM friend_ref_claims WHERE id = :i', ['i' => $claimId]);
    check('  state paid_by_hand, decided_by 1', ($row['state'] ?? '') === 'paid_by_hand' && (int) $row['decided_by'] === 1);
    check('  no commissions row written', (int) Database::scalar('SELECT COUNT(*) FROM commissions', [], 0) === $walletBefore);
    check('paid twice refused', FriendRef::decide($claimId, 'paid', 1, '') === false);
    check('reject after paid refused', FriendRef::decide($claimId, 'reject', 1, 'x') === false);
    check('counts for the owner card', FriendRef::counts($code) === ['pending' => 0, 'due' => 0, 'paid' => 1]);
    unset($bCan);

    section('MK3 api/friend-ref.php');
    $r = api('friend-ref.php', ['get' => ['action' => 'mine']]);
    check('mine without a session → 401', ($r['ok'] ?? true) === false && str_contains((string) ($r['error'] ?? ''), 'WhatsApp'));
    $r = api('friend-ref.php', ['get' => ['action' => 'mine', 'lang' => 'ne'], 'uid' => 987650011, 'phone' => OWNER, 'unverified' => true]);
    check('mine with name+mobile session (no code) → 401', ($r['ok'] ?? true) === false);
    $r = api('friend-ref.php', ['get' => ['action' => 'mine', 'lang' => 'ne'], 'uid' => 987650011, 'phone' => OWNER]);
    check('mine verified → own code + share text + ui, no money fields', ($r['data']['code'] ?? '') === $code && isset($r['data']['ui']['t'])
        && !preg_match('/amount|wallet|commission|paid_note/i', json_encode($r['data'])), substr(json_encode($r, JSON_UNESCAPED_UNICODE), 0, 160));
    $r = api('friend-ref.php', ['body' => ['action' => 'claim', 'code' => $code], 'uid' => 987650012, 'phone' => FRIEND2, 'nocsrf' => true]);
    check('claim without CSRF → refused', ($r['ok'] ?? true) === false);
    setB('friend_ref_on', false);
    $r = api('friend-ref.php', ['get' => ['action' => 'mine'], 'uid' => 987650011, 'phone' => OWNER]);
    check('switch OFF → {on:false}', ($r['data']['on'] ?? true) === false && !isset($r['data']['code']));
    setB('friend_ref_on', true);

    section('MK4 api/promo-prefs.php');
    setB('promo_prefs_on', false);
    $r = api('promo-prefs.php', ['body' => ['action' => 'status']]);
    check('switch OFF → {on:false}', ($r['data']['on'] ?? true) === false);
    setB('promo_prefs_on', true);
    $r = api('promo-prefs.php', ['body' => ['action' => 'status'], 'nocsrf' => true]);
    check('no CSRF → refused', ($r['ok'] ?? true) === false);
    $r = api('promo-prefs.php', ['body' => ['action' => 'status', 'lang' => 'ne']]);
    check('anonymous status: all off, wa = signin, Nepali card words', ($r['data']['push'] ?? true) === false && ($r['data']['wa'] ?? '') === 'signin'
        && ($r['data']['voice'] ?? true) === false && ($r['data']['ui'][0] ?? '') === '🔔 सूचना छनोट');
    $r = api('promo-prefs.php', ['body' => ['action' => 'set', 'push' => true, 'endpoint' => EP]]);
    check('push yes for an endpoint that is not a trip-alert subscription → refused', ($r['ok'] ?? true) === false);
    Database::insert('push_subscriptions', ['endpoint' => EP, 'endpoint_hash' => sha1(EP), 'p256dh' => 'x', 'auth' => 'y', 'phone' => FRIEND, 'is_active' => 1]);
    $before = (int) Database::scalar('SELECT COUNT(*) FROM promo_push_optin', [], 0);
    $r = api('promo-prefs.php', ['body' => ['action' => 'status', 'endpoint' => EP]]);
    check('a trip-alert subscription alone is NOT an offer yes', ($r['data']['push'] ?? true) === false && ($r['data']['pushSub'] ?? false) === true
        && (int) Database::scalar('SELECT COUNT(*) FROM promo_push_optin', [], 0) === $before);
    $r = api('promo-prefs.php', ['body' => ['action' => 'set', 'push' => true, 'endpoint' => EP, 'lang' => 'hi']]);
    check('push yes → opted_in', ($r['data']['push'] ?? false) === true
        && Database::scalar('SELECT state FROM promo_push_optin WHERE endpoint_hash = :h', ['h' => sha1(EP)]) === 'opted_in');
    $r = api('promo-prefs.php', ['body' => ['action' => 'set', 'push' => false, 'endpoint' => EP]]);
    check('push no → opted_out (trip-alert subscription untouched)', ($r['data']['push'] ?? true) === false
        && (int) Database::scalar('SELECT is_active FROM push_subscriptions WHERE endpoint_hash = :h', ['h' => sha1(EP)]) === 1);
    $r = api('promo-prefs.php', ['body' => ['action' => 'set', 'wa' => true]]);
    check('WhatsApp yes without the code session → 401', ($r['ok'] ?? true) === false);
    $as = ['uid' => 987650012, 'phone' => FRIEND2];
    $r = api('promo-prefs.php', ['body' => ['action' => 'set', 'wa' => true]] + $as);
    check('WhatsApp yes → mk_optin (source app)', ($r['data']['wa'] ?? '') === 'on' && Database::scalar('SELECT source FROM mk_optin WHERE phone = :p', ['p' => FRIEND2]) === 'app');
    $r = api('promo-prefs.php', ['body' => ['action' => 'set', 'wa' => false]] + $as);
    check('WhatsApp no → mk_optout reason app-prefs', ($r['data']['wa'] ?? '') === 'off' && Database::scalar('SELECT reason FROM mk_optout WHERE phone = :p', ['p' => FRIEND2]) === 'app-prefs');
    $r = api('promo-prefs.php', ['body' => ['action' => 'set', 'wa' => true]] + $as);
    check('WhatsApp yes again lifts only the app\'s own no', ($r['data']['wa'] ?? '') === 'on' && !Database::exists('SELECT 1 FROM mk_optout WHERE phone = :p', ['p' => FRIEND2]));
    Database::run("INSERT INTO mk_optout (phone, reason) VALUES (:p, 'STOP on WhatsApp')", ['p' => FRIEND2]);
    $r = api('promo-prefs.php', ['body' => ['action' => 'set', 'wa' => true]] + $as);
    check('a WhatsApp STOP wins: state stop, row kept', ($r['data']['wa'] ?? '') === 'stop' && Database::scalar('SELECT reason FROM mk_optout WHERE phone = :p', ['p' => FRIEND2]) === 'STOP on WhatsApp');
    $r = api('promo-prefs.php', ['body' => ['action' => 'set', 'wa' => false]] + $as);
    check('  and an app "no" never overwrites the STOP reason', Database::scalar('SELECT reason FROM mk_optout WHERE phone = :p', ['p' => FRIEND2]) === 'STOP on WhatsApp');
    $r = api('promo-prefs.php', ['body' => ['action' => 'set', 'voice' => true]] + $as);
    check('voice yes (no push) recorded on the phone row, push stays out', ($r['data']['voice'] ?? false) === true
        && Database::scalar('SELECT state FROM promo_push_optin WHERE endpoint_hash = :h', ['h' => sha1('voice:' . FRIEND2)]) === 'opted_out');

    section('admin pages');
    $SUP = $mkAdmin('superadmin');
    $CTR = $mkAdmin('counter');
    $AGT = $mkAdmin('agent');
    $pg = hit($SUP, 'admin/promo-strip.php');
    check('promo-strip renders for the owner, clean', clean($pg['body']) && str_contains($pg['body'], 'Offers strip') && str_contains($pg['body'], 'push_ok'), substr(strip_tags($pg['body']), 0, 200));
    check('  shows the running offer in the coupon list', str_contains($pg['body'], 'WC1PROMOT'));
    check('  a plain coupon shows no limit warning', !preg_match('/WC1PROMOT[^<]*⚠/u', $pg['body']));
    Database::run("UPDATE coupons SET first_booking_only = 1 WHERE code = 'WC1PROMOT'");
    $pg = hit($SUP, 'admin/promo-strip.php');
    check('  a first-booking coupon shows "⚠ पहिलो बुकिङ मात्र" in the list', preg_match('/WC1PROMOT[^<]*⚠ पहिलो बुकिङ मात्र/u', $pg['body']) === 1);
    Database::run("UPDATE coupons SET first_booking_only = 0 WHERE code = 'WC1PROMOT'");
    $pg = hit($SUP, 'admin/promo-strip.php', [], ['do' => 'save', 'kind' => 'notice', 'text_ne' => 'आज ५०% छुट', 'start_date' => todayISO(), 'end_date' => todayISO()]);
    check('save with "%" is refused with a Nepali note', str_contains($pg['body'], 'सेभ भएन') && (int) Database::scalar("SELECT COUNT(*) FROM promo_items WHERE text_ne = 'आज ५०% छुट'") === 0);
    $pg = hit($SUP, 'admin/promo-strip.php', [], ['do' => 'save', 'kind' => 'festival', 'text_ne' => 'छठ पर्वको शुभकामना 🙏', 'start_date' => todayISO(), 'end_date' => addDaysISO(todayISO(), 2), 'push_ok' => '1']);
    $pid = (int) Database::scalar("SELECT id FROM promo_items WHERE text_ne = 'छठ पर्वको शुभकामना 🙏' ORDER BY id DESC LIMIT 1", [], 0);
    check('save a greeting from the page', $pid > 0 && clean($pg['body']));
    Database::run('UPDATE promo_items SET created_by = :b WHERE id = :i', ['b' => MARK_BY, 'i' => $pid]);
    hit($SUP, 'admin/promo-strip.php', [], ['do' => 'toggle', 'id' => (string) $pid]);
    check('toggle hides it', (int) Database::scalar('SELECT is_active FROM promo_items WHERE id = :i', ['i' => $pid]) === 0);
    $pg = hit($AGT, 'admin/promo-strip.php');
    check('an agent cannot open the page (no form)', !str_contains($pg['body'], 'name="text_ne"'), $pg['loc'] . ' ' . substr(trim(strip_tags($pg['body'])), -200));
    $pg = hit($CTR, 'admin/promo-strip.php', [], ['do' => 'save', 'kind' => 'notice', 'text_ne' => 'काउन्टर सूचना', 'start_date' => todayISO(), 'end_date' => todayISO()]);
    check('a ticket window (no coupons.edit) cannot save', (int) Database::scalar("SELECT COUNT(*) FROM promo_items WHERE text_ne = 'काउन्टर सूचना'") === 0);
    $pg = hit($CTR, 'admin/friend-refs.php', [], ['do' => 'reject', 'id' => '1', 'note' => 'x']);
    check('  nor decide a friend claim', str_contains($pg['body'], 'coupons.edit') || $pg['loc'] !== '');
    $pg = hit($SUP, 'admin/friend-refs.php');
    check('friend-refs renders for the owner, clean', clean($pg['body']) && str_contains($pg['body'], 'Refer a friend'), substr(strip_tags($pg['body']), 0, 200));
    check('  lists the paid-by-hand claim with its note', str_contains($pg['body'], FRIEND) && str_contains($pg['body'], 'हातैले ५०० दिइयो'));

    section('40-promo.js');
    $js = dirname(__DIR__) . '/assets/js/40-promo.js';
    check('size <= 9 KB', filesize($js) <= 9216, filesize($js) . ' bytes');
    $src = (string) file_get_contents($js);
    check('no innerHTML (textContent only)', !str_contains($src, 'innerHTML'));
    check('no ?ref= capture (agent code untouched)', preg_match('/ref=/', $src) !== 1);
    check('no optional chaining / arrow functions / let / const', preg_match('/\?\.|=>|\blet\b|\bconst\b/', $src) !== 1);
    // review fix: signed-out push row is disabled (push.php would 401), and the server row,
    // not the browser's local subscription, decides whether to register first
    check('offer-push row disabled when signed out with no server sub', str_contains($src, "row(t[2], st.push, !cp || anon,"));
    check('push tick registers whenever the server has no row (st.pushSub, not ep)', str_contains($src, "!i.checked || st.pushSub) { setPref(b); return; }") && !str_contains($src, '!i.checked || ep)'));
    $node = trim((string) shell_exec('node -v 2>&1'));
    if (str_starts_with($node, 'v')) {
        // All switches off: the file must return before touching document (none exists in this sandbox).
        // single quotes only: Windows' escapeshellarg blanks double quotes
        $harness = "var vm=require('vm'),fs=require('fs');var src=fs.readFileSync(process.argv[1],'utf8');"
            . "var ctx={window:{SHG_BOOT:{settings:{promo_strip_on:false,friend_ref_on:false,promo_prefs_on:false}}},shgApi:{}};"
            . "try{vm.runInNewContext(src,ctx);console.log('OFF-OK');}catch(e){console.log('OFF-ERR '+e.message);}"
            . "ctx={window:{SHG_BOOT:{settings:{promo_strip_on:true}}},shgApi:{}};"
            . "try{vm.runInNewContext(src,ctx);console.log('ON-RAN');}catch(e){console.log('ON-TOUCHED-DOM');}";
        $out = (string) shell_exec('node -e ' . escapeshellarg($harness) . ' ' . escapeshellarg($js) . ' 2>&1');
        check('switches off: returns at once (no DOM touched)', str_contains($out, 'OFF-OK'), trim($out));
        check('switch on: it does reach for the DOM (gate is real)', str_contains($out, 'ON-TOUCHED-DOM'), trim($out));
    }
} finally {
    $cleanup();
    foreach ($saved as $k => $row) {
        if ($row === null) {
            Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        } else {
            Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]);
        }
    }
    Settings::flush();
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
