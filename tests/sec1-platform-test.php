<?php
/**
 * =====================================================================
 *  sec1-platform-test.php — Part 6 platform pieces, CLI (3 Dec 2026).
 *
 *    m  ApiMonitor: a fixture log -> counts, p95, top paths; check() with the
 *       switch OFF does nothing; ON opens api_v2.errors / api_v2.slow in
 *       health_incidents and resolves them on a clean window
 *    a  AiAssistant: role per subject, driver refused, empty / long question,
 *       per-person daily cap, global daily cap (503), the model sees only the
 *       caller's own facts, fallback text when no model answers
 *    w  WaCampaign: draft + dry run write nothing to the outbox; switch OFF =
 *       queue refused, 0 rows; ON = only free-window, not-STOP people queued
 *       (purpose campaign), second press refused, cancel takes unsent rows out;
 *       a campaign gets at most half of the outbox daily cap (wa_cloud_daily_cap,
 *       shared with tickets / codes) and a row whose window closed is cancelled,
 *       never left 'waiting'
 *    h  HomeFeed regression: an unproven customer session sees only its own PNRs
 *
 *  Nothing is sent: WaSend::queue only writes wa_outbox rows (deleted at the end),
 *  the AI call is a hook. Runs only on a *test* DB outside production.
 *
 *     php -c .claude/php-dev.ini -d extension=php_sodium.dll tests/sec1-platform-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains((string) DB_NAME, 'test') || (defined('APP_ENV') && APP_ENV === 'production')) {
    echo "SKIP: sec1-platform-test runs only on a *test* database outside production (DB_NAME=" . DB_NAME . ").\n";
    exit(0);
}
require_once INCLUDE_PATH . '/apiv2.php';
require_once INCLUDE_PATH . '/apimonitor.php';
require_once INCLUDE_PATH . '/aiassistant.php';
require_once INCLUDE_PATH . '/wacampaign.php';
require_once INCLUDE_PATH . '/wasend.php';
require_once INCLUDE_PATH . '/homefeed.php';
require_once INCLUDE_PATH . '/health.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 400) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }
/** The ApiV2Error code a call throws, '' when it returns. */
function errOf(callable $fn): string {
    try { $fn(); return ''; } catch (ApiV2Error $e) { return $e->errCode; }
}

/* ---- settings + rows put back at the end (also on a fatal) ---- */
$KEYS = ['api_v2_monitor_on', 'api_v2_monitor_window_min', 'api_v2_monitor_min_requests', 'api_v2_monitor_error_pct', 'api_v2_monitor_slow_ms',
         'api_v2_monitor_slow_pct', 'ai_agent_on', 'ai_agent_daily_per_user', 'ai_agent_daily_cap', 'wa_campaign_on', 'mk_max_recipients',
         'mk_require_optin', 'wa_global_daily_cap', 'wa_cloud_daily_cap'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
$incSaved = Database::fetchAll('SELECT * FROM health_incidents WHERE dedupe_key IN (:a, :b)', ['a' => ApiMonitor::KEY_ERRORS, 'b' => ApiMonitor::KEY_SLOW]);
$fixture = (string) tempnam(sys_get_temp_dir(), 'sec1log');
$cmpIds = [];
$optAdded = [];
$legSaved = null;
$restored = false;
$restore = static function () use (&$restored, $KEYS, $saved, $incSaved, $fixture, &$cmpIds, &$optAdded, &$legSaved): void {
    if ($restored) { return; }
    $restored = true;
    foreach ($KEYS as $k) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        if ($saved[$k] !== null) { Database::insert('settings', $saved[$k]); }
    }
    Settings::flush();
    Database::run('DELETE FROM health_incidents WHERE dedupe_key IN (:a, :b)', ['a' => ApiMonitor::KEY_ERRORS, 'b' => ApiMonitor::KEY_SLOW]);
    foreach ($incSaved as $r) { Database::insert('health_incidents', $r); }
    foreach ($cmpIds as $id) {
        Database::run("DELETE FROM wa_outbox WHERE source = 'campaign' AND label = :l", ['l' => 'wacmp#' . $id]);
        Database::run('DELETE FROM wa_campaigns WHERE id = :i', ['i' => $id]);
        Database::run("DELETE FROM audit_logs WHERE entity_type = 'wa_campaign' AND entity_id = :i", ['i' => (string) $id]);
    }
    foreach ($optAdded as $ph) { Database::run('DELETE FROM mk_optout WHERE phone = :p', ['p' => $ph]); }
    Database::run("DELETE FROM rate_limits WHERE bucket IN ('ai_assist_day', 'ai_assist_all')");
    if ($legSaved !== null) {
        Database::run('UPDATE booking_legs SET travel_date = :d WHERE id = :i', ['d' => $legSaved['travel_date'], 'i' => $legSaved['id']]);
        Database::run('UPDATE bookings SET user_id = :u, updated_at = :t WHERE id = :i', ['u' => $legSaved['user_id'], 't' => $legSaved['updated_at'], 'i' => $legSaved['booking_id']]);
    }
    @unlink($fixture);
};
register_shutdown_function($restore);
set_exception_handler(static function (Throwable $e) use ($restore): void {
    $restore();
    echo "\n  UNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n\nFAILED: 1 (uncaught)\n";
    exit(1);
});
function setS(string $k, mixed $v, string $t = 'bool'): void { Settings::set($k, $v, $t, 'api_v2', false); Settings::flush(); }

echo "\n=== sec1 platform (CLI) ===\n\n";

/* ================= m: monitor ================= */
section('m: ApiMonitor scan of a fixture log');
$now = time();
$line = static function (int $ago, string $m, string $p, int $st, int $ms) use ($now): string {
    return '[' . date('Y-m-d H:i:s', $now - $ago) . '] api.INFO: api.v2 ' . json_encode(['method' => $m, 'path' => $p, 'status' => $st, 'ms' => $ms, 'who' => '-']) . "\n";
};
$log = '';
for ($i = 0; $i < 30; $i++) { $log .= $line(60 + $i, 'GET', '/api/v2/health', 200, 40); }
for ($i = 0; $i < 6; $i++)  { $log .= $line(120, 'GET', '/api/v2/bookings/' . (1000 + $i), 500, 90); }
for ($i = 0; $i < 5; $i++)  { $log .= $line(130, 'GET', '/api/v2/schedules', 200, 3500); }
$log .= $line(140, 'POST', '/api/v2/auth/otp/request', 429, 10);
$log .= $line(150, 'GET', '/api/v2/me', 401, 10);
$log .= $line(3 * 3600, 'GET', '/api/v2/health', 500, 10);                       // outside the window
$log .= '[' . date('Y-m-d H:i:s', $now - 100) . "] api.ERROR: something else {\"status\":500}\n";   // not an api.v2 line
file_put_contents($fixture, $log);
ApiMonitor::$files = [$fixture];
setS('api_v2_monitor_window_min', 15, 'int'); setS('api_v2_monitor_min_requests', 20, 'int');
setS('api_v2_monitor_error_pct', 5, 'int'); setS('api_v2_monitor_slow_ms', 2000, 'int'); setS('api_v2_monitor_slow_pct', 10, 'int');
$s = ApiMonitor::scan($now);
check('counts only api.v2 lines inside the window (43)', $s['total'] === 43, json_encode($s));
check('5xx = 6, 429 = 1, other 4xx = 1', $s['errors'] === 6 && $s['rate_limited'] === 1 && $s['client'] === 1, json_encode($s));
check('slow (>= 2000 ms) = 5, p95 = 3500', $s['slow'] === 5 && $s['p95_ms'] === 3500, json_encode($s));
check('error % = 14', abs($s['error_pct'] - 14.0) < 0.01, (string) $s['error_pct']);
check('ids in paths folded: /api/v2/bookings/{id} x6', ($s['top_errors']['GET /api/v2/bookings/{id}'] ?? 0) === 6, json_encode($s['top_errors']));

section('m: check() switch OFF = nothing');
Database::run('DELETE FROM health_incidents WHERE dedupe_key IN (:a, :b)', ['a' => ApiMonitor::KEY_ERRORS, 'b' => ApiMonitor::KEY_SLOW]);
setS('api_v2_monitor_on', false);
$r = ApiMonitor::check($now);
check('OFF: skipped', isset($r['skipped']), json_encode($r));
check('OFF: no incident row', !Database::exists('SELECT 1 FROM health_incidents WHERE dedupe_key IN (:a, :b)', ['a' => ApiMonitor::KEY_ERRORS, 'b' => ApiMonitor::KEY_SLOW]));

section('m: check() switch ON');
setS('api_v2_monitor_on', true);
$r = ApiMonitor::check($now);
$inc = Database::fetch("SELECT * FROM health_incidents WHERE dedupe_key = :k AND status = 'open'", ['k' => ApiMonitor::KEY_ERRORS]);
check('errors over 5 % -> api_v2.errors open (warn below 25 %)', $inc !== null && (string) $inc['severity'] === Health::WARN, json_encode($r));
check('slow over 10 % -> api_v2.slow open', Database::exists("SELECT 1 FROM health_incidents WHERE dedupe_key = :k AND status = 'open'", ['k' => ApiMonitor::KEY_SLOW]));
check('incident text names the worst path', $inc !== null && str_contains((string) $inc['detail'], '/api/v2/bookings/{id}'));
$clean = '';
for ($i = 0; $i < 25; $i++) { $clean .= $line(60 + $i, 'GET', '/api/v2/health', 200, 30); }
file_put_contents($fixture, $clean);
$r = ApiMonitor::check($now);
check('clean window -> both resolved', !Database::exists("SELECT 1 FROM health_incidents WHERE dedupe_key IN (:a, :b) AND status = 'open'",
    ['a' => ApiMonitor::KEY_ERRORS, 'b' => ApiMonitor::KEY_SLOW]), json_encode($r));
file_put_contents($fixture, $line(60, 'GET', '/api/v2/x', 500, 10));
$r = ApiMonitor::check($now);
check('fewer than min_requests -> quiet, nothing opened', isset($r['quiet']) && empty($r['opened']), json_encode($r));
ApiMonitor::$files = null;

/* ================= a: assistant ================= */
section('a: AiAssistant roles + limits');
$uid = (int) Database::scalar("SELECT id FROM users WHERE phone IS NOT NULL AND phone <> '' ORDER BY id LIMIT 1", [], 0);
check('a test customer exists in the test DB', $uid > 0);
$cust = ['kind' => 'customer', 'id' => $uid, 'role' => 'customer', 'name' => 'Test Person', 'perms' => [], 'carrier' => 'bearer'];
ApiV2::$carrier = 'bearer';
check('customer -> customer', AiAssistant::roleOf($cust) === 'customer');
check('agent -> agent', AiAssistant::roleOf(['kind' => 'staff', 'id' => 1, 'role' => 'agent']) === 'agent');
check('driver -> none', AiAssistant::roleOf(['kind' => 'driver', 'id' => 1, 'role' => 'driver']) === null);
check('driver asking -> FORBIDDEN', errOf(static fn() => AiAssistant::answer(['kind' => 'driver', 'id' => 1, 'role' => 'driver'], 'hi')) === 'FORBIDDEN');
Database::run("DELETE FROM rate_limits WHERE bucket IN ('ai_assist_day', 'ai_assist_all')");
check('empty question -> VALIDATION', errOf(static fn() => AiAssistant::answer($cust, '   ')) === 'VALIDATION');
check('501 chars -> VALIDATION', errOf(static fn() => AiAssistant::answer($cust, str_repeat('क', 501))) === 'VALIDATION');

$seen = ['system' => '', 'q' => ''];
AiAssistant::$askHook = static function (string $sys, string $q) use (&$seen): ?string { $seen = ['system' => $sys, 'q' => $q]; return 'तपाईंको टिकट ठीक छ।'; };
setS('ai_agent_daily_per_user', 2, 'int'); setS('ai_agent_daily_cap', 300, 'int');
$out = AiAssistant::answer($cust, 'मेरो   बस कहिले?');
check('answer from the model, ai true, role customer', $out['ai'] === true && $out['role'] === 'customer' && $out['answer'] === 'तपाईंको टिकट ठीक छ।', json_encode($out));
check('question whitespace folded before the model', $seen['q'] === 'मेरो बस कहिले?', $seen['q']);
check('system prompt says read-only + no refund promise', str_contains($seen['system'], 'cannot book, cancel, refund') && str_contains($seen['system'], 'never promise'));
$facts = json_decode((string) substr($seen['system'], (int) strpos($seen['system'], "FACTS (JSON, this person's own data only):\n") + strlen("FACTS (JSON, this person's own data only):\n")), true);
check('facts = the caller\'s own home (role customer, my_tickets), no name', is_array($facts) && ($facts['role'] ?? '') === 'customer'
    && array_key_exists('my_tickets', $facts) && !array_key_exists('name', $facts) && !str_contains($seen['system'], 'Test Person'), substr($seen['system'], -400));
check('facts carry no company figures', is_array($facts) && !isset($facts['wallet']) && !isset($facts['revenue']) && !isset($facts['today']['revenue']));
AiAssistant::$askHook = static fn(string $sys, string $q): ?string => null;
$out = AiAssistant::answer($cust, 'hello');
check('no model answer -> Nepali fallback, ai false', $out['ai'] === false && str_contains($out['answer'], 'सहायक अहिले उपलब्ध छैन'), json_encode($out));
check('third question today -> RATE_LIMITED (ai_agent_daily_per_user 2)', errOf(static fn() => AiAssistant::answer($cust, 'again')) === 'RATE_LIMITED');
Database::run("DELETE FROM rate_limits WHERE bucket IN ('ai_assist_day', 'ai_assist_all')");
setS('ai_agent_daily_per_user', 40, 'int'); setS('ai_agent_daily_cap', 1, 'int');
AiAssistant::answer($cust, 'one');
check('global daily cap reached -> ASSISTANT_UNAVAILABLE', errOf(static fn() => AiAssistant::answer($cust, 'two')) === 'ASSISTANT_UNAVAILABLE');
check('ASSISTANT_UNAVAILABLE is 503 with Nepali text', (ApiV2::ERRORS['ASSISTANT_UNAVAILABLE'][0] ?? 0) === 503 && preg_match('/\p{Devanagari}/u', ApiV2::ERRORS['ASSISTANT_UNAVAILABLE'][1]) === 1);
AiAssistant::$askHook = null;
Database::run("DELETE FROM rate_limits WHERE bucket IN ('ai_assist_day', 'ai_assist_all')");

/* ================= w: campaigns ================= */
section('w: WaCampaign draft + dry run');
setS('mk_require_optin', false); setS('wa_global_daily_cap', 0, 'int'); setS('mk_max_recipients', 6, 'int');
$aud = 'status=all';
$people = WaCampaign::audience($aud);
check('the test DB has at least 3 marketable customers', count($people) >= 3, (string) count($people));
$open = [(string) ($people[0]['intl'] ?? ''), (string) ($people[1]['intl'] ?? ''), (string) ($people[2]['intl'] ?? '')];
$stopPh = (string) ($people[1]['ph'] ?? '');
if ($stopPh !== '' && !Database::exists('SELECT 1 FROM mk_optout WHERE phone = :p', ['p' => $stopPh])) {
    Database::insert('mk_optout', ['phone' => $stopPh, 'reason' => 'sec1 test']);
    $optAdded[] = $stopPh;
}
WaSend::$window = static fn(string $intl): bool => in_array($intl, $open, true);
$before = (int) Database::scalar('SELECT COUNT(*) FROM wa_outbox', [], 0);
$id = WaCampaign::save(['name' => 'sec1 test', 'body' => "नमस्ते {first}! {link}", 'audience' => '?status=all&junk=1'], 1);
$cmpIds[] = $id;
$c = WaCampaign::get($id);
check('draft saved, audience cleaned through CustomerDirectory::filters', $c !== null && $c['status'] === 'draft' && !str_contains((string) $c['audience'], 'junk')
    && str_contains((string) $c['audience'], 'status=all'), json_encode($c));
check('empty body refused', (static function (): bool { try { WaCampaign::save(['body' => ' '], 1); return false; } catch (InvalidArgumentException $e) { return true; } })());
$p = WaCampaign::preview($id);
$listed = count(WaCampaign::audience((string) $c['audience']));
check('dry run: total = the list', $p['total'] === $listed, json_encode($p));
check('dry run: STOP number counted (left out of the list), 2 queueable', $p['optout'] >= 1 && $p['window_open'] === 2 && $p['would_queue'] === 2, json_encode($p));
check('the STOP number is not on the marketing list', !in_array($open[1], array_column(WaCampaign::audience((string) $c['audience']), 'intl'), true));
check('dry run: sample text has the STOP line + campaign link tag', isset($p['sample'][0]) && str_contains($p['sample'][0]['text'], 'STOP')
    && str_contains($p['sample'][0]['text'], 'src=wacmp' . $id), json_encode($p['sample'] ?? []));
check('dry run wrote nothing to the outbox', (int) Database::scalar('SELECT COUNT(*) FROM wa_outbox', [], 0) === $before);

section('w: switch OFF = nothing queued');
setS('wa_campaign_on', false);
$why = '';
try { WaCampaign::queue($id, 1); } catch (RuntimeException $e) { $why = $e->getMessage(); }
check('OFF: queue refused', str_contains($why, 'switched off'), $why);
check('OFF: 0 outbox rows', (int) Database::scalar("SELECT COUNT(*) FROM wa_outbox WHERE label = :l", ['l' => 'wacmp#' . $id], 0) === 0);
check('OFF: still a draft', (string) WaCampaign::get($id)['status'] === 'draft');

section('w: switch ON = free-window, not-STOP people only');
setS('wa_campaign_on', true);
$r = WaCampaign::queue($id, 1);
$rows = Database::fetchAll("SELECT to_number, purpose, source, state, body FROM wa_outbox WHERE label = :l", ['l' => 'wacmp#' . $id]);
$tos = array_column($rows, 'to_number');
sort($tos);
$want = [$open[0], $open[2]];
sort($want);
check('ON: 2 queued (open window, the STOP one left out)', $r['queued'] === 2 && $tos === $want, json_encode($r) . ' ' . json_encode($tos));
check('rows: purpose campaign, source campaign, state queued (never sent here)', $rows !== [] && count(array_filter($rows, static fn($x) =>
    $x['purpose'] === 'campaign' && $x['source'] === 'campaign' && $x['state'] === 'queued')) === count($rows));
check('STOP number never in the outbox', !in_array($open[1], $tos, true));
check('campaign marked queued with queued_n 2', (string) WaCampaign::get($id)['status'] === 'queued' && (int) WaCampaign::get($id)['queued_n'] === 2);
check('audit row written', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'marketing.wa_campaign_queue' AND entity_id = :i", ['i' => (string) $id]));
$why = '';
try { WaCampaign::queue($id, 1); } catch (RuntimeException $e) { $why = $e->getMessage(); }
check('second press refused (already queued), still 2 rows', str_contains($why, 'already') && (int) Database::scalar("SELECT COUNT(*) FROM wa_outbox WHERE label = :l", ['l' => 'wacmp#' . $id], 0) === 2);
$n = WaCampaign::cancel($id, 1);
check('cancel takes the 2 unsent rows out (state cancelled)', $n === 2 && (int) Database::scalar("SELECT COUNT(*) FROM wa_outbox WHERE label = :l AND state = 'cancelled'", ['l' => 'wacmp#' . $id], 0) === 2);

section('w: the outbox daily cap stays free for tickets / login codes');
check('campaign quota is never more than half of the day cap', WaCampaign::quota() > 0 && WaCampaign::quota() <= (int) floor(WaSend::dailyCap() * WaCampaign::CAP_SHARE),
    WaCampaign::quota() . ' of ' . WaSend::dailyCap());
setS('wa_cloud_daily_cap', WaSend::sentToday() + 2, 'int');   // 2 sends left today -> 1 for campaigns
check('wa_cloud_daily_cap = sent today + 2: campaign quota 1', WaCampaign::quota() === 1, 'quota ' . WaCampaign::quota() . ', sent ' . WaSend::sentToday());
$id2 = WaCampaign::save(['name' => 'sec1 cap test', 'body' => 'नमस्ते {first}!', 'audience' => 'status=all'], 1);
$cmpIds[] = $id2;
$p = WaCampaign::preview($id2);
check('dry run shows the limit: 2 open windows, quota 1, would queue 1, 1 over', $p['window_open'] === 2 && $p['quota'] === 1 && $p['over_quota'] === 1
    && $p['would_queue'] === 1 && $p['ceiling'] === '', json_encode(array_diff_key($p, ['sample' => 1])));
$r = WaCampaign::queue($id2, 1);
check('queue: only 1 row queued, 1 left out by the cap share', $r['queued'] === 1 && $r['over_quota'] === 1
    && (int) Database::scalar('SELECT COUNT(*) FROM wa_outbox WHERE label = :l', ['l' => 'wacmp#' . $id2], 0) === 1, json_encode($r));
check('the queued row now uses the share: quota 0', WaCampaign::quota() === 0, (string) WaCampaign::quota());
$id3 = WaCampaign::save(['name' => 'sec1 cap test 2', 'body' => 'नमस्ते!', 'audience' => 'status=all'], 1);
$cmpIds[] = $id3;
$p = WaCampaign::preview($id3);
check('dry run with no room: would queue 0 + a plain reason', $p['would_queue'] === 0 && str_contains($p['ceiling'], 'no room'), json_encode(array_diff_key($p, ['sample' => 1])));
$why = '';
try { WaCampaign::queue($id3, 1); } catch (RuntimeException $e) { $why = $e->getMessage(); }
check('queue with no room: refused, 0 rows, still a draft', str_contains($why, 'Not queued') && (string) WaCampaign::get($id3)['status'] === 'draft'
    && (int) Database::scalar('SELECT COUNT(*) FROM wa_outbox WHERE label = :l', ['l' => 'wacmp#' . $id3], 0) === 0, $why);
Database::run('UPDATE wa_campaigns SET preview_json = NULL WHERE id = :i', ['i' => $id3]);
$p = WaCampaign::preview($id3, 5, false);
check('preview(store false) - the admin GET dry run - writes nothing on the draft', isset($p['total'])
    && WaCampaign::get($id3)['preview_json'] === null);
setS('wa_cloud_daily_cap', 0, 'int');
check('wa_cloud_daily_cap 0 (outbox paused): quota 0', WaCampaign::quota() === 0);
setS('wa_cloud_daily_cap', WaSend::sentToday() + 50, 'int');

section('w: a campaign row whose window closed is cancelled, never waiting');
$rowId = (int) Database::scalar('SELECT id FROM wa_outbox WHERE label = :l', ['l' => 'wacmp#' . $id2], 0);
WaSend::$window = static fn(string $intl): bool => false;
$pr = $rowId > 0 ? WaSend::process($rowId) : ['state' => 'none'];
$st = Database::fetch('SELECT state, error FROM wa_outbox WHERE id = :i', ['i' => $rowId]);
check('process(): window closed -> cancelled (not waiting), Meta never called', $pr['state'] === 'cancelled' && ($st['state'] ?? '') === 'cancelled'
    && (str_contains((string) ($st['error'] ?? ''), 'campaign - free window closed') || str_contains((string) ($st['error'] ?? ''), 'SHG_SEND_DISABLED')), json_encode([$pr, $st]));
check('no campaign row left waiting', (int) Database::scalar("SELECT COUNT(*) FROM wa_outbox WHERE source = 'campaign' AND state = 'waiting' AND label IN (:a, :b)",
    ['a' => 'wacmp#' . $id, 'b' => 'wacmp#' . $id2], 0) === 0);
WaSend::$window = null;

/* ================= h: HomeFeed regression ================= */
section('h: HomeFeed unproven customer = own PNRs only');
// a booking of the test DB is lent to the test customer for a moment (user_id + leg date put back at the end)
$b = Database::fetch("SELECT b.id, b.user_id AS orig_user, b.pnr, b.updated_at, bl.id AS leg_id, bl.travel_date FROM bookings b
    JOIN booking_legs bl ON bl.booking_id = b.id WHERE b.status IN ('pending','confirmed') ORDER BY b.id DESC LIMIT 1");
if ($b === null || $uid <= 0) {
    check('(no booking in the test DB - HomeFeed rows not checked)', true);
} else {
    $b['user_id'] = $uid;
    $legSaved = ['id' => (int) $b['leg_id'], 'travel_date' => (string) $b['travel_date'], 'booking_id' => (int) $b['id'],
        'user_id' => $b['orig_user'], 'updated_at' => (string) $b['updated_at']];
    Database::run('UPDATE booking_legs SET travel_date = :d WHERE id = :i', ['d' => date('Y-m-d', strtotime('+1 day')), 'i' => (int) $b['leg_id']]);
    Database::run('UPDATE bookings SET user_id = :u WHERE id = :i', ['u' => $uid, 'i' => (int) $b['id']]);
    $all = HomeFeed::customer((int) $b['user_id']);
    $none = HomeFeed::customer((int) $b['user_id'], []);
    $one = HomeFeed::customer((int) $b['user_id'], [(string) $b['pnr']]);
    check('proven (null) lists the account tickets', in_array((string) $b['pnr'], array_column($all['my_tickets'], 'pnr'), true), json_encode($all['my_tickets']));
    check('unproven with no own PNR lists nothing', $none['my_tickets'] === [] && $none['next_departure'] === null, json_encode($none));
    check('unproven sees exactly its own PNR', array_column($one['my_tickets'], 'pnr') === [(string) $b['pnr']], json_encode($one['my_tickets']));
}

$restore();
echo "\nPASSED: $PASS  FAILED: $FAIL\n";
exit($FAIL === 0 ? 0 : 1);
