<?php
/**
 * =====================================================================
 *  hi1-seller-hi-test.php - hi1 (5 Dec 2026): an agent's "hi" brings the tickets they cut,
 *  free; with wa_paid_ticket_only_on a customer gets a paid template for the ticket only.
 *    php -c .claude/php-dev.ini tests/hi1-seller-hi-test.php
 *
 *  (header below kept from u1-wa-ticket-queue-test.php) — WA-1 (19 Nov 2026): a ticket the Meta
 *  number could not deliver waits in the "hi" queue, for India AND Nepal.
 *
 *  Live 18 Nov: the Nepal customer's ticket failed (template 132001, then
 *  the free picture outside the window), the customer wrote a minute later
 *  and still got nothing - with AiSensy off no queue row was ever made.
 *
 *    A. WaRoute::intl / waCleanPhone take a country hint (NP / 977 / IN / 91)
 *    B. Nepal booking, window closed, template refused (132001):
 *       - exactly ONE template call for the ticket (no second one from the
 *         Cloud API driver), the refusal is remembered (WaTplMeta)
 *       - WaQueue::afterNotify leaves a pending customer row on 977… and a
 *         pending row for the second number (alt) on its own country (91…)
 *       - the customer writes "hi" (window opens): onInbound(…, 'meta')
 *         delivers the ticket free to the 977 number, row 'sent'
 *    C. India booking, window open: delivered free, recorded 'sent' once,
 *       no template at all
 *    D. wa_queue_meta_on = 0: no rows
 *
 *  Settings are overridden in-process only (the shared test DB's settings
 *  table is not touched). Rows: PNR SHG-2099-901xx, phones 90000123xx / 9890000123.
 *    php -c .claude/php-dev.ini tests/u1-wa-ticket-queue-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

// Fake Meta credentials for THIS process (no network: every call is stubbed below).
define('META_ACCESS_TOKEN', 'HI1_TEST_TOKEN');
define('META_PHONE_NUMBER_ID', '555000111000999');
define('META_WABA_ID', '555000111000888');
define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/notify.php';
require_once INCLUDE_PATH . '/waroute.php';
require_once INCLUDE_PATH . '/waqueue.php';
require_once INCLUDE_PATH . '/watplmeta.php';
require_once ROOT_PATH . '/whatsapp/api.php';

if (stripos((string) DB_NAME, 'test') === false) {
    exit("Refusing: DB_NAME must be a test database.\n");
}

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

/** In-process setting override (never written to the shared settings table). */
function tset(string $k, mixed $v): void {
    Settings::get('__load__');
    $r = new ReflectionProperty(Settings::class, 'cache');
    $c = (array) $r->getValue();
    $type = is_bool($v) ? 'bool' : (is_int($v) ? 'int' : 'string');
    $c[$k] = ['value' => is_bool($v) ? ($v ? '1' : '0') : (string) $v, 'type' => $type, 'public' => false];
    $r->setValue(null, $c);
}


const H1_PNR_A = 'SHG-2099-90201';   // cut by the agent, 1 h ago
const H1_PNR_B = 'SHG-2099-90202';   // cut by the agent, 3 days ago (too old)
const H1_PNR_C = 'SHG-2099-90203';   // cut by someone else
const H1_AGENT = '9000012401';       // agent's phone (India)
const H1_CUST  = '9000012402';       // the customer (window closed)
const H1_OTHER = '9000012403';       // a stranger who writes hi
const H1_USER  = 'hi1_test_agent';

$cleanup = static function (): void {
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE pnr LIKE 'SHG-2099-902%'") as $r) {
        Database::run('DELETE FROM wa_ticket_queue WHERE booking_id = :b', ['b' => (int) $r['id']]);
        Database::run('DELETE FROM message_logs WHERE booking_id = :b', ['b' => (int) $r['id']]);
        Database::run('DELETE FROM bookings WHERE id = :b', ['b' => (int) $r['id']]);
    }
    foreach (['%90000124%'] as $like) {
        Database::run('DELETE FROM message_logs WHERE to_number LIKE :l', ['l' => $like]);
        Database::run('DELETE FROM wa_ticket_queue WHERE phone LIKE :l', ['l' => $like]);
        Database::run("DELETE FROM kv_store WHERE kscope = 'wa_inbound' AND kkey LIKE :l", ['l' => $like]);
    }
    foreach (Database::fetchAll('SELECT id FROM admins WHERE username = :u', ['u' => H1_USER]) as $r) {
        Database::run('DELETE FROM admin_profiles WHERE admin_id = :a', ['a' => (int) $r['id']]);
        Database::run('DELETE FROM admins WHERE id = :a', ['a' => (int) $r['id']]);
    }
};
$cleanup();

tset('whatsapp_driver', 'cloud_api');
tset('wa_policy', 'meta_only');
tset('aisensy_mode', 'off');
tset('whatsapp_template_name', 'shg_ticket_image');
tset('whatsapp_template_lang', 'en');
tset('whatsapp_default_country', '91');
tset('wa_hi_queue_on', true);
tset('wa_queue_meta_on', true);
tset('wa_seller_copy_on', true);
tset('wa_seller_hi_on', true);
tset('wa_cloud_fallback_on', false);
tset('wa_global_daily_cap', 0);
tset('wa_paid_daily_limit', '');

$calls = [];
WaRoute::$transport = static function (string $to, string $text, ?string $image) use (&$calls): array {
    $calls[] = ['to' => $to, 'what' => $text, 'image' => $image];
    return ['success' => true, 'message_id' => 'wamid.HI1' . count($calls), 'error' => ''];
};
$GLOBALS['WA_GRAPH_HOOK'] = static function (string $to, array $body, string $type) use (&$calls): array {
    $calls[] = ['to' => $to, 'what' => 'graph:' . $type, 'image' => null];
    return ['success' => true, 'message_id' => 'wamid.HI1G' . count($calls), 'error' => ''];
};

$agentId = (int) Database::insert('admins', [
    'username' => H1_USER, 'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'full_name' => 'Hi1 Agent',
    'phone' => H1_AGENT, 'is_active' => 1,
]);
$mk = static function (string $pnr, ?int $sold, string $age) use ($agentId): array {
    $id = Database::insert('bookings', [
        'pnr' => $pnr, 'contact_phone' => H1_CUST, 'contact_country_code' => '91',
        'status' => 'confirmed', 'total_amount' => 1500, 'source' => 'agent', 'sold_by_admin_id' => $sold,
    ]);
    Database::run('UPDATE bookings SET created_at = NOW() - INTERVAL ' . $age . ' WHERE id = :i', ['i' => (int) $id]);
    return Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => (int) $id]) ?? [];
};
$a = $mk(H1_PNR_A, $agentId, '1 HOUR');
$b = $mk(H1_PNR_B, $agentId, '3 DAY');
$c = $mk(H1_PNR_C, null, '1 HOUR');
$agent = '91' . H1_AGENT;
$open = static function (string $n): void {
    Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('wa_inbound', :k, :v, 'hi1test') ON DUPLICATE KEY UPDATE kvalue = VALUES(kvalue)",
        ['k' => $n, 'v' => (string) time()]);
};

echo "\n=== hi1: agent's hi brings their tickets; paid = ticket only ===\n\n";
check('test agent + 3 bookings made', $agentId > 0 && ($a['id'] ?? 0) > 0 && ($b['id'] ?? 0) > 0 && ($c['id'] ?? 0) > 0);
check('sellerPhone of the agent booking = agent number', WaQueue::sellerPhone($a) === $agent, WaQueue::sellerPhone($a));

echo "-- A. agent writes hi --\n";
$open($agent);
$calls = [];
$n = WaQueue::onInbound($agent, '', 'meta');      // a desk member's text arrives as ''
check('the agent\'s "hi" sent 1 ticket (the fresh one)', $n === 1, 'sent ' . $n);
$row = Database::fetch('SELECT * FROM wa_ticket_queue WHERE booking_id = :b AND phone = :p', ['b' => (int) $a['id'], 'p' => $agent]);
check('row is seller + sent', $row !== null && $row['role'] === 'seller' && $row['status'] === 'sent', $row ? $row['role'] . '/' . $row['status'] : 'none');
check('the 3-day-old ticket did not go', Database::fetch('SELECT 1 FROM wa_ticket_queue WHERE booking_id = :b', ['b' => (int) $b['id']]) === null);
check('someone else\'s ticket did not go', Database::fetch('SELECT 1 FROM wa_ticket_queue WHERE booking_id = :b AND phone = :p', ['b' => (int) $c['id'], 'p' => $agent]) === null);
check('everything sent went to the agent only', array_filter($calls, static fn($x) => $x['to'] !== $agent) === [] && $calls !== []);
check('no paid template was used (free window)', array_filter($calls, static fn($x) => str_starts_with((string) $x['what'], 'template:') || $x['what'] === 'graph:template') === []);

echo "-- B. second hi: nothing again --\n";
$calls = [];
check('second "hi" sends nothing', WaQueue::onInbound($agent, 'hi', 'meta') === 0 && $calls === []);

echo "-- C. stranger / switch off --\n";
$open('91' . H1_OTHER);
check('a stranger\'s "hi" gets no agent tickets', WaQueue::sellerHi('91' . H1_OTHER) === 0);
Database::run('DELETE FROM wa_ticket_queue WHERE booking_id = :b', ['b' => (int) $a['id']]);
tset('wa_seller_hi_on', false);
check('wa_seller_hi_on = 0 -> nothing', WaQueue::sellerHi($agent) === 0);
tset('wa_seller_hi_on', true);
check('switch back on -> it goes again (row had been cleared)', WaQueue::sellerHi($agent) === 1);

echo "-- D. paid = ticket only (WaRoute::nepalRefusal) --\n";
WaRoute::$npRoleOf = static fn(string $intl): string => $intl === $agent ? 'agent' : 'customer';
$cust = '91' . H1_CUST;
tset('wa_saver_all_on', false);
tset('wa_np_saver_on', false);
tset('wa_paid_ticket_only_on', false);
check('switches off: paid cancel to an Indian customer allowed', WaRoute::nepalRefusal($cust, 'shg_booking_cancelled', 'cancel') === '');
tset('wa_paid_ticket_only_on', true);
check('ticket only: ticket allowed', WaRoute::nepalRefusal($cust, 'shg_ticket_image', 'ticket') === '');
check('ticket only: ticket_resend allowed', WaRoute::nepalRefusal($cust, 'shg_ticket_image', 'ticket_resend') === '');
check('ticket only: rescue template for a ticket allowed', WaRoute::nepalRefusal($cust, 'shg_booking_received', 'ticket_rescue') === '');
check('ticket only: no purpose + ticket template allowed', WaRoute::nepalRefusal($cust, 'shg_ticket_v2', '') === '');
$why = WaRoute::nepalRefusal($cust, 'shg_booking_cancelled', 'cancel');
check('ticket only: paid cancel to a customer held', str_starts_with($why, 'Ticket only:'), $why);
check('ticket only: paid payment to a customer held', WaRoute::nepalRefusal($cust, 'shg_payment_received', 'payment') !== '');
check('ticket only: reminder held', WaRoute::nepalRefusal($cust, 'shg_trip_reminder', 'reminder_2h') !== '');
check('ticket only: login code still allowed', WaRoute::nepalRefusal($cust, 'shg_login_code', 'otp') === '');
check('ticket only: staff/agent never held', WaRoute::nepalRefusal($agent, 'shg_office_alert', 'office_report') === '');
WaRoute::$npRoleOf = null;

$cleanup();
echo "\nhi1: $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
