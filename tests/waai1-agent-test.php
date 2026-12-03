<?php
/**
 * =====================================================================
 *  waai1-agent-test.php — WhatsApp AI agent: memory, trip review, pay
 *  reminder, owner dashboard (waai1, 1 Dec 2026).
 *
 *   A memory: off = nothing; save / list / forget; digits masked; staff
 *     never; max 10 notes; profile from own bookings; private AI note
 *   B review: off = nothing; one ask per booking (free buttons), no
 *     double; window closed = template only when named; opted-out skipped;
 *     answer 5 = thanks + Google link; answer 1 = Help Desk ticket +
 *     comment kept; a bare "5" with no open ask is never swallowed
 *   C pay reminder: off = nothing; one free line with the pay link;
 *     proof / COD / closed window never sent
 *   D dashboard: summary keys; save allows only its switches, clamps,
 *     refuses a bad link
 *   E WaBot routes "yaad rakha: ..." to memory (router 'memory')
 *   F Nepal saver: a Nepal customer gets a paid template only for ticket / cancel / login
 *
 *  Every WhatsApp send is a stub (closures) - nothing leaves this machine.
 *
 *    php -c .claude/php-dev.ini tests/waai1-agent-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);
require_once $ROOT . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/wamemory.php';
require_once INCLUDE_PATH . '/wareview.php';
require_once INCLUDE_PATH . '/wapaynudge.php';
require_once INCLUDE_PATH . '/waaidash.php';
require_once INCLUDE_PATH . '/waagentroute.php';

const W1_PHONE  = '9000017811';
const W1_PHONE2 = '9000017812';
const W1_PHONE3 = '9000017813';

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

$keep = [];
function setKeep(string $k, ?string $v, string $t = 'string'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]); }
    if ($v === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
    else { Settings::set($k, $v, $t, 'whatsapp', false); }
    Settings::flush();
}
function phones(): array { return [W1_PHONE, W1_PHONE2, W1_PHONE3]; }
function cleanup(): void {
    global $keep;
    foreach (phones() as $p) {
        foreach (Database::fetchAll('SELECT id FROM bookings WHERE contact_phone = :p', ['p' => $p]) as $r) {
            $b = (int) $r['id'];
            foreach (['booking_legs', 'trip_events', 'payment_screenshots', 'payments', 'wa_trip_reviews'] as $t) {
                try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => $b]); } catch (Throwable $e) {}
            }
            try { Database::run("DELETE FROM kv_store WHERE kscope = 'wa_pay_nudge' AND kkey = :k", ['k' => (string) $b]); } catch (Throwable $e) {}
            Database::delete('bookings', 'id = :i', ['i' => $b]);
        }
        foreach ([$p, '91' . $p, '977' . $p] as $k) {
            try { Database::delete('wa_customer_notes', 'phone = :p', ['p' => $k]); } catch (Throwable $e) {}
            try { Database::delete('wa_trip_reviews', 'phone = :p', ['p' => $k]); } catch (Throwable $e) {}
            try { Database::run("DELETE FROM kv_store WHERE kscope = 'wa_mem_off' AND kkey = :k", ['k' => $k]); } catch (Throwable $e) {}
        }
        try { Database::delete('mk_optout', 'phone IN (:a, :b)', ['a' => $p, 'b' => '91' . $p]); } catch (Throwable $e) {}
        foreach (Database::fetchAll("SELECT id FROM support_tickets WHERE phone IN (:a, :b)", ['a' => '91' . $p, 'b' => $p]) as $t) {
            try { Database::run('DELETE FROM support_messages WHERE ticket_id = :t', ['t' => (int) $t['id']]); } catch (Throwable $e) {}
            Database::delete('support_tickets', 'id = :i', ['i' => (int) $t['id']]);
        }
    }
    foreach ($keep as $k => $row) {
        if ($row === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
        else { Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]); }
    }
    $keep = [];
    Settings::flush();
}
register_shutdown_function('cleanup');
cleanup();
WaMemory::ensure();
WaReview::ensure();

$SCHED = (int) Database::scalar('SELECT id FROM schedules ORDER BY id LIMIT 1', [], 0);
function mkBooking(string $phone, array $over = [], ?array $leg = null): int {
    global $SCHED;
    $id = Database::insert('bookings', $over + [
        'pnr' => 'W1T' . strtoupper(bin2hex(random_bytes(4))), 'contact_phone' => $phone, 'contact_country_code' => '91',
        'status' => 'confirmed', 'total_amount' => 2500, 'currency' => 'INR', 'source' => 'web',
    ]);
    if ($leg !== null) {
        Database::insert('booking_legs', $leg + ['booking_id' => $id, 'schedule_id' => $SCHED, 'leg_type' => 'outbound']);
    }
    return $id;
}
$pnrOf = static fn(int $id): string => (string) Database::scalar('SELECT pnr FROM bookings WHERE id = :i', ['i' => $id]);

echo "\n=== waai1: WhatsApp AI agent ===\n\n";

/* ---------------- A memory ---------------- */
echo "-- A memory\n";
WaMemory::$roleOf = static fn(string $f): string => 'customer';
setKeep('wa_memory_on', '0', 'bool');
check('A1 off: "yaad rakha" not caught', WaMemory::handle('+91' . W1_PHONE, 'yaad rakha: window seat chahincha') === null);
check('A1b off: no AI note', WaMemory::promptNote(W1_PHONE) === '');
setKeep('wa_memory_on', '1', 'bool');
$r = WaMemory::handle('+91' . W1_PHONE, 'yaad rakha: window seat chahincha');
check('A2 save answered', is_array($r) && str_contains($r['text'], 'window seat chahincha'), json_encode($r, JSON_UNESCAPED_UNICODE));
$r = WaMemory::handle('+91' . W1_PHONE, 'remember: my aadhaar 1234 5678 9012 please');
$n = WaMemory::notes(W1_PHONE);
check('A3 two notes stored', count($n) === 2);
check('A4 long digits masked', isset($n[1]) && str_contains($n[1]['note'], '[number]') && !str_contains($n[1]['note'], '5678'), $n[1]['note'] ?? '');
$r = WaMemory::handle('+91' . W1_PHONE, 'mero notes');
check('A5 list shows the note', is_array($r) && str_contains($r['text'], 'window seat'));
check('A6b no colon = not a note (a request for the office / AI)', WaMemory::handle('+91' . W1_PHONE, 'remember to send my ticket') === null
    && WaMemory::handle('+91' . W1_PHONE, 'yaad rakha maile paisa pathaye') === null);
check('A6c a question is never a note', WaMemory::handle('+91' . W1_PHONE, 'yaad rakha: mero bus kati baje?') === null);
check('A6d dotted / slashed card numbers masked', !str_contains(WaMemory::clean('card 4111.1111.1111.1111 ok'), '1111')
    && !str_contains(WaMemory::clean('id 12/34/56/78/90'), '56'));
check('A6 a normal line is not a command', WaMemory::handle('+91' . W1_PHONE, 'mero ticket') === null
    && WaMemory::handle('+91' . W1_PHONE, 'bholi 2 seat chahiyo') === null);
WaMemory::$roleOf = static fn(string $f): string => 'staff';
check('A7 staff number never handled', WaMemory::handle('+91' . W1_PHONE, 'yaad rakha: xyz abc') === null);
WaMemory::$roleOf = static fn(string $f): string => 'customer';
for ($i = 0; $i < 12; $i++) { WaMemory::add(W1_PHONE, 'note number ' . $i); }
check('A8 at most 10 notes kept', count(WaMemory::notes(W1_PHONE)) === 10);
// profile from own bookings
mkBooking(W1_PHONE, [], ['travel_date' => date('Y-m-d', strtotime('-40 days')), 'boarding_stop' => 'Ahmedabad', 'drop_stop' => 'Nepalgunj']);
mkBooking(W1_PHONE, [], ['travel_date' => date('Y-m-d', strtotime('-10 days')), 'boarding_stop' => 'Ahmedabad', 'drop_stop' => 'Nepalgunj']);
$up = mkBooking(W1_PHONE, [], ['travel_date' => date('Y-m-d', strtotime('+5 days')), 'boarding_stop' => 'Surat', 'drop_stop' => 'Nepalgunj']);
mkBooking(W1_PHONE, ['status' => 'cancelled'], ['travel_date' => date('Y-m-d', strtotime('-5 days')), 'boarding_stop' => 'Surat', 'drop_stop' => 'X']);
$p = WaMemory::profile(W1_PHONE);
check('A9 profile: 2 past trips, usual pickup Ahmedabad', $p['trips'] === 2 && $p['usual_pickup'] === 'Ahmedabad', json_encode($p));
check('A10 profile: upcoming PNR listed', isset($p['upcoming'][0]) && str_starts_with($p['upcoming'][0], $pnrOf($up)));
$note = WaMemory::promptNote(W1_PHONE);
check('A11 AI note is private + has pickup + note', str_contains($note, 'PRIVATE NOTES') && str_contains($note, 'Ahmedabad') && str_contains($note, 'note number 11'));
check('A12 AI note empty for staff role', WaMemory::promptNote(W1_PHONE, 'staff') === '');
check('A12b a Nepal number with the same 10 digits shares nothing', WaMemory::notes('+977' . W1_PHONE) === []
    && WaMemory::profile('+977' . W1_PHONE)['trips'] === 0 && WaMemory::promptNote('+977' . W1_PHONE) === '');
$r = WaMemory::handle('+91' . W1_PHONE, 'notes mitau');
check('A13 forget deletes all', is_array($r) && WaMemory::notes(W1_PHONE) === []);
check('A13b after forget the trip profile no longer reaches the AI', WaMemory::promptNote(W1_PHONE) === '');
WaMemory::add(W1_PHONE, 'new note after forget');
check('A13c a new note turns memory back on', str_contains(WaMemory::promptNote(W1_PHONE), 'new note after forget'));
check('A14 "forget me" is a forget command', WaMemory::handle('+91' . W1_PHONE, 'forget me') !== null);

/* ---------------- B review ---------------- */
echo "-- B review\n";
$sent = []; $tpl = []; $win = true;
WaReview::$send = static function (string $intl, string $text, ?array $ui, string $purpose, ?int $bid) use (&$sent): bool { $sent[] = compact('intl', 'text', 'ui', 'bid'); return true; };
WaReview::$template = static function (string $intl, string $t, array $params) use (&$tpl): bool { $tpl[] = compact('intl', 't', 'params'); return true; };
WaReview::$windowOpen = static function (string $intl) use (&$win): bool { return $win; };
WaReview::$roleOf = static fn(string $raw): string => 'customer';
$hourNow = 11;
WaReview::$hour = static function () use (&$hourNow): int { return $hourNow; };
$rid = static fn(int $bid): int => (int) Database::scalar('SELECT id FROM wa_trip_reviews WHERE booking_id = :b', ['b' => $bid], 0);
$arr = static function (int $bid, string $ago): void {
    global $SCHED;
    Database::run("INSERT INTO trip_events (booking_id, schedule_id, event, channels, ok, created_at) VALUES (:b, :s, 'arrived', 'whatsapp', 1, NOW() - INTERVAL $ago)",
        ['b' => $bid, 's' => $SCHED]);
};
$b1 = mkBooking(W1_PHONE2);
$arr($b1, '4 HOUR');
setKeep('wa_review_on', '0', 'bool');
check('B1 off: nothing asked', WaReview::tick() === ['asked' => 0, 'template' => 0, 'skipped' => 0] && $sent === []);
setKeep('wa_review_on', '1', 'bool');
setKeep('wa_review_delay_h', '3', 'int');
setKeep('google_review_url', 'https://g.page/r/test-review', 'string');
setKeep('aisensy_tpl_review', '', 'string');
$hourNow = 23;
WaReview::tick();
check('B1b at night nothing is claimed or sent', $sent === [] && $rid($b1) === 0);
$hourNow = 11;
$t = WaReview::tick();
$mine = array_values(array_filter($sent, static fn($s) => $s['bid'] === $b1));
check('B2 one free ask with 3 buttons', count($mine) === 1 && count($mine[0]['ui']['buttons'] ?? []) === 3
    && ($mine[0]['ui']['buttons'][0]['id'] ?? '') === 'shg:rv 5 r' . $rid($b1)
    && !str_contains((string) json_encode($mine[0]['ui']), $pnrOf($b1)), json_encode($t));
check('B2b sent to the intl number', ($mine[0]['intl'] ?? '') === '91' . W1_PHONE2);
$sent = [];
WaReview::tick();
check('B3 second tick never asks again', array_filter($sent, static fn($s) => $s['bid'] === $b1) === []);
check('B4 a bare "5" from a number with no open ask is not swallowed', WaReview::handle('+91' . W1_PHONE3, '5') === null);
check('B4b with an OPEN ask, a typed "2" / tapped booking option "2" / "good" is NOT a rating',
    WaReview::handle('+91' . W1_PHONE2, '2') === null && WaReview::handle('+91' . W1_PHONE2, '2', 'interactive') === null
    && WaReview::handle('+91' . W1_PHONE2, 'good', 'text') === null && WaReview::handle('+91' . W1_PHONE2, 'acha') === null
    && (string) Database::scalar('SELECT status FROM wa_trip_reviews WHERE booking_id = :b', ['b' => $b1]) === 'asked');
$foreign = WaReview::handle('+91' . W1_PHONE3, 'rv 1 r' . $rid($b1), 'interactive');
check('B4c another number cannot rate this review (thanked, row untouched)', is_array($foreign)
    && (string) Database::scalar('SELECT status FROM wa_trip_reviews WHERE booking_id = :b', ['b' => $b1]) === 'asked');
$r = WaReview::handle('+91' . W1_PHONE2, 'rv 5 r' . $rid($b1), 'interactive');
check('B5 5 stars: thanks + Google link', is_array($r) && str_contains($r['text'], 'https://g.page/r/test-review'));
check('B5b stored as rated 5', (int) Database::scalar('SELECT stars FROM wa_trip_reviews WHERE booking_id = :b', ['b' => $b1]) === 5);
check('B6 after rating, an ordinary line carries on', WaReview::handle('+91' . W1_PHONE2, 'bholi ko bus kati baje') === null);
check('B6b a second tap says "already have it"', str_contains((string) (WaReview::handle('+91' . W1_PHONE2, 'rv 1 r' . $rid($b1), 'interactive')['text'] ?? ''), 'already')
    && (int) Database::scalar('SELECT stars FROM wa_trip_reviews WHERE booking_id = :b', ['b' => $b1]) === 5);
// window closed: skipped without a template, template when named
$b2 = mkBooking(W1_PHONE3);
$arr($b2, '5 HOUR');
$win = false; $sent = []; $tpl = [];
WaReview::tick();
check('B7 window closed + no template = skipped, nothing sent', $sent === [] && $tpl === []
    && (string) Database::scalar('SELECT status FROM wa_trip_reviews WHERE booking_id = :b', ['b' => $b2]) === 'skipped');
Database::run('DELETE FROM wa_trip_reviews WHERE booking_id = :b', ['b' => $b2]);
setKeep('aisensy_tpl_review', 'shg_trip_review', 'string');
WaReview::tick();
check('B8 window closed + template named = template with [name, PNR]', count($tpl) === 1 && $tpl[0]['t'] === 'shg_trip_review'
    && ($tpl[0]['params'][1] ?? '') === $pnrOf($b2), json_encode($tpl));
// bad rating -> Help Desk ticket, comment kept
check('B9a typed "naramro" (kind text) is not a rating', WaReview::handle('+91' . W1_PHONE3, 'naramro') === null);
$r = WaReview::handle('+91' . W1_PHONE3, '😞 नराम्रो · Bad', 'button');
$rv = Database::fetch('SELECT * FROM wa_trip_reviews WHERE booking_id = :b', ['b' => $b2]);
check('B9 the template quick-reply "😞 नराम्रो · Bad" = 1 star', (int) ($rv['stars'] ?? 0) === 1);
check('B9b STOP / cancel / a question right after a bad rating is NOT swallowed', WaReview::handle('+91' . W1_PHONE3, 'STOP') === null
    && WaReview::handle('+91' . W1_PHONE3, 'cancel garnu cha') === null && WaReview::handle('+91' . W1_PHONE3, 'mero bus kati baje aaucha?') === null);
check('B10 bad rating opens a Help Desk ticket', (int) ($rv['ticket_id'] ?? 0) > 0 && is_array($r) && str_contains($r['text'], 'फोन'), json_encode($r, JSON_UNESCAPED_UNICODE));
$r = WaReview::handle('+91' . W1_PHONE3, 'driver le dherai dhilo garyo');
check('B11 the next line is kept as the comment', is_array($r)
    && (string) Database::scalar('SELECT comment FROM wa_trip_reviews WHERE booking_id = :b', ['b' => $b2]) === 'driver le dherai dhilo garyo');
check('B11b the comment reached the ticket', Database::exists('SELECT 1 FROM support_messages WHERE ticket_id = :t AND message LIKE :m',
    ['t' => (int) $rv['ticket_id'], 'm' => '%dhilo%']));
// opted out
$b3 = mkBooking(W1_PHONE, []);
$arr($b3, '6 HOUR');
Database::run('INSERT IGNORE INTO mk_optout (phone, reason, created_by) VALUES (:p, :r, :c)', ['p' => W1_PHONE, 'r' => 'test', 'c' => 'test']);
$win = true; $sent = [];
WaReview::tick();
check('B12 opted-out number never asked', array_filter($sent, static fn($s) => $s['bid'] === $b3) === []
    && (string) Database::scalar('SELECT detail FROM wa_trip_reviews WHERE booking_id = :b', ['b' => $b3]) === 'opted out');
check('B13 exact review titles only: नराम्रो Bad=1, राम्रो Good=5, ठीकै OK=3',
    WaReview::starsFromButton('😞 नराम्रो Bad') === 1 && WaReview::starsFromButton('⭐ राम्रो · Good') === 5 && WaReview::starsFromButton('🙂 ठीकै · OK') === 3);
check('B13b another template\'s "OK" / "Good", "Not good", "2", "book ticket" are never ratings',
    WaReview::starsFromButton('OK') === null && WaReview::starsFromButton('Good') === null && WaReview::starsFromButton('Not good') === null
    && WaReview::starsFromButton('2') === null && WaReview::starsFromButton('book ticket') === null);
check('B13c a comment is never a command / question / booking line, wherever the word sits',
    !WaReview::looksLikeComment('mero ticket cancel garnu paryo') && !WaReview::looksLikeComment('bus kati baje aaucha')
    && !WaReview::looksLikeComment('2 jana bholi Surat') && !WaReview::looksLikeComment('please STOP these')
    && WaReview::looksLikeComment('driver le dherai dhilo garyo') && WaReview::looksLikeComment('बस धेरै फोहोर थियो।'));
$b4 = mkBooking(W1_PHONE2);
$arr($b4, '7 HOUR');
WaReview::$roleOf = static fn(string $raw): string => 'staff';
$sent = [];
WaReview::tick();
check('B14 a staff / agent number is never asked', array_filter($sent, static fn($s) => $s['bid'] === $b4) === []
    && (string) Database::scalar('SELECT detail FROM wa_trip_reviews WHERE booking_id = :b', ['b' => $b4]) === 'staff number');
WaReview::$roleOf = static fn(string $raw): string => 'customer';

/* ---------------- C pay reminder ---------------- */
echo "-- C pay reminder\n";
$ns = []; $nwin = true;
WaPayNudge::$send = static function (string $intl, string $text, ?int $bid) use (&$ns): bool { $ns[] = compact('intl', 'text', 'bid'); return true; };
WaPayNudge::$windowOpen = static function (string $intl) use (&$nwin): bool { return $nwin; };
$hold = static fn(string $phone, array $o = []): int => mkBooking($phone, $o + ['status' => 'pending', 'is_cod' => 0,
    'expires_at' => date('Y-m-d H:i:s', time() + 600), 'created_at' => date('Y-m-d H:i:s', time() - 600)]);
$h1 = $hold(W1_PHONE2);
setKeep('wa_pay_nudge_on', '0', 'bool');
WaPayNudge::tick();
check('C1 off: nothing', $ns === []);
setKeep('wa_pay_nudge_on', '1', 'bool');
setKeep('wa_pay_nudge_after_min', '6', 'int');
$h2 = $hold(W1_PHONE2, ['is_cod' => 1]);
$h3 = $hold(W1_PHONE2);
Database::insert('payments', ['booking_id' => $h3, 'payment_ref' => 'W1T' . $h3, 'method' => 'upi', 'amount' => 2500, 'status' => 'pending', 'utr_number' => '123456789012']);
$h4 = $hold(W1_PHONE2, ['created_at' => date('Y-m-d H:i:s', time() - 60)]);
WaPayNudge::tick();
$got = array_column($ns, 'bid');
check('C2 the unpaid hold gets one line with the pay link', in_array($h1, $got, true)
    && str_contains($ns[array_search($h1, $got, true)]['text'], 'pay.php?pnr=' . $pnrOf($h1)));
check('C3 COD, UTR-sent and a fresh hold are not nudged', !in_array($h2, $got, true) && !in_array($h3, $got, true) && !in_array($h4, $got, true));
$ns = [];
WaPayNudge::tick();
check('C4 never twice', !in_array($h1, array_column($ns, 'bid'), true));
$h5 = $hold(W1_PHONE3);
$nwin = false; $ns = [];
WaPayNudge::tick();
check('C5 closed window: nothing sent (never a paid template)', !in_array($h5, array_column($ns, 'bid'), true));
check('C6 the booking is still pending (nothing marked paid)', (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => $h1]) === 'pending');
/* pn1 (3 Dec 2026): live runs the connection as utf8mb4_general_ci while kv_store.kkey is
   utf8mb4_unicode_ci - CAST(b.id AS CHAR) then broke the query every minute ("Illegal mix of
   collations") and no reminder ever went. Re-run the tick under the live collation. */
$prevColl = (string) Database::scalar('SELECT @@collation_connection');
Database::run('SET collation_connection = utf8mb4_general_ci');
$h6 = $hold(W1_PHONE3);
$nwin = true; $ns = [];
WaPayNudge::tick();
check('C7 live collation (general_ci connection vs unicode_ci kv_store): the hold is still nudged', in_array($h6, array_column($ns, 'bid'), true));
Database::run('SET collation_connection = ' . preg_replace('/[^a-z0-9_]/', '', $prevColl));
/* MariaDB 11+/12 (dev) tolerates the mix, live 10.11 does not - so also pin the source. */
$bare = 0;
foreach (['wapaynudge.php', 'voicefeed.php'] as $f) {
    $bare += preg_match_all('/kkey\s*=\s*CAST\(b\.id AS CHAR\)/', (string) file_get_contents(INCLUDE_PATH . '/' . $f));
}
check('C8 no bare CAST(b.id AS CHAR) against kv_store.kkey (pay nudge + voice feed)', $bare === 0, (string) $bare);

/* ---------------- D dashboard ---------------- */
echo "-- D dashboard\n";
$s = WaAiDash::summary();
foreach (['chats24', 'waBook7', 'aiUsdToday', 'mkSent7', 'helpOpen', 'kbDrafts', 'review', 'notesPeople'] as $k) {
    if (!array_key_exists($k, $s)) { check('D1 summary has ' . $k, false); }
}
check('D1 summary has every key', true);
check('D2 an unknown key is refused', WaAiDash::save('mk_auto_mode', 'auto') === null && WaAiDash::save('ai_cancel_request_all_on', '0') === null);
check('D3 int clamped', WaAiDash::save('wa_review_delay_h', '99') === '24');
check('D4 http (not https) review link refused', WaAiDash::save('google_review_url', 'http://evil.example/x') === null);
check('D5 template name must be a plain name, stored lower-case', WaAiDash::save('aisensy_tpl_review', 'bad name; drop') === null
    && WaAiDash::save('aisensy_tpl_review', 'Shg_Trip_Review') === 'shg_trip_review');
$k = WaAiDash::aisensyKey();
check('D6 key info never carries the key itself', !array_key_exists('key', $k) && isset($k['source']));
Settings::flush();

/* ---------------- E WaBot route ---------------- */
echo "-- E WaBot\n";
WaMemory::$roleOf = null;
setKeep('wa_memory_on', '1', 'bool');
require_once INCLUDE_PATH . '/wabot.php';
$out = WaBot::reply('whatsapp:+91' . W1_PHONE3, 'yaad rakha: aama sanga yatra garchu');
check('E1 WaBot hands "yaad rakha" to memory', ($out['text'] ?? '') !== '' && str_contains((string) $out['text'], 'aama sanga'), mb_substr((string) ($out['text'] ?? ''), 0, 120));
check('E2 stored for that number', count(WaMemory::notes(W1_PHONE3)) === 1);

// a tapped review button reaches WaBot as kind 'interactive' (whatsapp/webhook.php wh_tapped strips "shg:")
setKeep('wa_review_on', '1', 'bool');
$b9 = mkBooking(W1_PHONE3);
Database::run("INSERT INTO wa_trip_reviews (booking_id, pnr, phone, status, asked_at) VALUES (:b, :p, :ph, 'asked', NOW())",
    ['b' => $b9, 'p' => $pnrOf($b9), 'ph' => '91' . W1_PHONE3]);
$out = WaBot::reply('+91' . W1_PHONE3, 'rv 5 r' . $rid($b9), 'interactive');
check('E3 a tapped review button (interactive) is answered by the review', str_contains((string) ($out['text'] ?? ''), 'धन्यवाद')
    && (int) Database::scalar('SELECT stars FROM wa_trip_reviews WHERE booking_id = :b', ['b' => $b9]) === 5, mb_substr((string) ($out['text'] ?? ''), 0, 120));
$b10 = mkBooking(W1_PHONE2);
Database::run("INSERT INTO wa_trip_reviews (booking_id, pnr, phone, status, asked_at) VALUES (:b, :p, :ph, 'asked', NOW())",
    ['b' => $b10, 'p' => $pnrOf($b10), 'ph' => '91' . W1_PHONE2]);
$out = WaBot::reply('+91' . W1_PHONE2, '😞 नराम्रो Bad', 'button');
check('E4 a template quick-reply ("😞 नराम्रो Bad", kind button) = 1 star + Help Desk', (int) Database::scalar('SELECT stars FROM wa_trip_reviews WHERE booking_id = :b', ['b' => $b10]) === 1);

setKeep('wa_review_on', '0', 'bool');
check('E5 an old review button tapped after reviews are switched off gets a thank-you, not the bot',
    str_contains((string) (WaReview::handle('+91' . W1_PHONE2, 'rv 5 r999999', 'interactive')['text'] ?? ''), 'Thank you')
    && WaReview::handle('+91' . W1_PHONE2, 'hello', 'text') === null);
setKeep('wa_review_on', '1', 'bool');
check('E6 a stale / foreign review id is thanked and never reaches the bot',
    str_contains((string) (WaReview::handle('+91' . W1_PHONE2, 'rv 1 r999999', 'interactive')['text'] ?? ''), 'Thank you'));
$adm = Database::fetch("SELECT phone FROM admins WHERE phone IS NOT NULL AND LENGTH(phone) >= 10 ORDER BY id LIMIT 1");
if ($adm !== null) {
    WaTeamNumber::reset();
    check('E7 any admins row phone counts as our team (staff), never a customer', WaTeamNumber::role('+91' . substr(preg_replace('/\D/', '', (string) $adm['phone']) ?? '', -10)) !== 'customer');
}
check('E8 the Meta webhook lets a review tap through the ticket-queue flush; AiSensy keeps kind button',
    str_contains((string) file_get_contents(ROOT_PATH . '/whatsapp/webhook.php'), 'a review tap still reaches WaReview')
    && str_contains((string) file_get_contents(ROOT_PATH . '/whatsapp/aisensy-webhook.php'), "\$kind = 'button';"));

/* ---------------- F Nepal saver (1 Dec 2026) ---------------- */
require_once INCLUDE_PATH . '/waroute.php';
setKeep('wa_np_saver_on', null);
setKeep('wa_saver_all_on', null);
WaRoute::$npRoleOf = static fn (string $i): string => 'customer';
$NP = '9779812345678';
$IN = '919000017811';
check('F1 an India number is never held back (reminder)', WaRoute::nepalRefusal($IN, 'shg_departure_reminder', 'reminder_12h') === '');
check('F2 a Nepal customer gets no PAID reminder (default ON)', str_starts_with(WaRoute::nepalRefusal($NP, 'shg_departure_reminder', 'reminder_12h'), 'Nepal saver'));
check('F3 the Nepal ticket always goes', WaRoute::nepalRefusal($NP, 'shg_ticket_image', 'ticket') === ''
    && WaRoute::nepalRefusal($NP, 'shg_ticket_confirmed') === '' && WaRoute::nepalRefusal($NP, 'shg_booking_received', 'ticket_rescue') === '');
check('F4 trip update by template name alone is held for Nepal', WaRoute::nepalRefusal($NP, 'shg_trip_update') !== ''
    && WaRoute::nepalRefusal($NP, 'shg_trip_review', 'review') !== '');
check('F5 a marketing template never goes paid to Nepal', WaRoute::nepalRefusal($NP, 'shg_offer_dashain') !== '');
check('F6 cancel / refund / payment / login code to Nepal still go', WaRoute::nepalRefusal($NP, 'shg_booking_cancelled', 'booking_cancelled') === ''
    && WaRoute::nepalRefusal($NP, 'shg_message', 'refund') === '' && WaRoute::nepalRefusal($NP, 'shg_login_otp', 'otp') === '');
WaRoute::$npRoleOf = static fn (string $i): string => 'staff';
check('F7 a Nepal STAFF / agent number is never held back', WaRoute::nepalRefusal($NP, 'shg_trip_update', 'departed') === '');
WaRoute::$npRoleOf = static fn (string $i): string => 'customer';
check('F8 a bare 10-digit 98… number with the India default is treated as India (no wrong hold)', WaRoute::nepalRefusal('9812345678', 'shg_trip_update') === ''
    || Settings::getString('whatsapp_default_country', '91') === '977');
setKeep('wa_np_saver_on', '0', 'bool');
check('F9 switch OFF = everything as before', WaRoute::nepalRefusal($NP, 'shg_departure_reminder', 'reminder_12h') === '');
setKeep('wa_np_saver_on', '1', 'bool');
// wasave1 (2 Dec 2026): wa_saver_all_on = the same ticket-only rule for every customer
setKeep('wa_saver_all_on', '1', 'bool');
check('F9a all-saver ON: an India customer gets no PAID reminder', str_starts_with(WaRoute::nepalRefusal($IN, 'shg_departure_reminder', 'reminder_12h'), 'Customer saver'));
check('F9b all-saver ON: India ticket / cancel / refund / login code still go', WaRoute::nepalRefusal($IN, 'shg_ticket_image', 'ticket') === ''
    && WaRoute::nepalRefusal($IN, 'shg_booking_cancelled', 'booking_cancelled') === '' && WaRoute::nepalRefusal($IN, 'shg_message', 'refund') === ''
    && WaRoute::nepalRefusal($IN, 'shg_login_otp', 'otp') === '');
check('F9c all-saver ON: India marketing / trip update held, Nepal keeps its own text', WaRoute::nepalRefusal($IN, 'shg_offer_dashain') !== ''
    && WaRoute::nepalRefusal($IN, 'shg_trip_update') !== '' && str_starts_with(WaRoute::nepalRefusal($NP, 'shg_trip_update'), 'Nepal saver'));
WaRoute::$npRoleOf = static fn (string $i): string => 'staff';
check('F9d all-saver ON: an India STAFF / agent number is never held back', WaRoute::nepalRefusal($IN, 'shg_trip_update', 'departed') === '');
WaRoute::$npRoleOf = static fn (string $i): string => 'customer';
setKeep('wa_np_saver_on', '0', 'bool');
check('F9e all-saver ON + Nepal saver OFF: Nepal customer still held (all covers it)', str_starts_with(WaRoute::nepalRefusal($NP, 'shg_trip_update'), 'Customer saver'));
setKeep('wa_np_saver_on', '1', 'bool');
setKeep('wa_saver_all_on', '0', 'bool');
check('F9f all-saver OFF: India as before (never held)', WaRoute::nepalRefusal($IN, 'shg_departure_reminder', 'reminder_12h') === '');
// metaTemplate: the Nepal reminder never reaches the transport
setKeep('wa_meta_templates_on', '1', 'bool');
setKeep('wa_paid_daily_limit', '', 'string');
$calls = [];
$tplKey = date('Y-m-d') . ':meta_tpl';
$tplBefore = Database::fetch("SELECT kvalue FROM kv_store WHERE kscope = 'wa_route' AND kkey = :k", ['k' => $tplKey]);
WaRoute::$transport = static function (string $to, string $text, ?string $img) use (&$calls): array { $calls[] = $to; return ['success' => true, 'message_id' => 'wamid.T' . count($calls)]; };
$r1 = WaRoute::metaTemplate($NP, 'shg_departure_reminder', 'en', ['A', 'B'], null, 'reminder_2h');
check('F10 metaTemplate: Nepal reminder not sent (null, transport untouched)', $r1 === null && !in_array($NP, $calls, true));
$r2 = WaRoute::metaTemplate($NP, 'shg_ticket_image', 'en', ['A', 'B'], null, 'ticket');
check('F11 metaTemplate: the Nepal ticket is sent', in_array($NP, $calls, true), 'calls=' . implode(',', $calls) . ' r=' . json_encode($r2));
WaRoute::$transport = null;
// F11 sent one stub "paid" ticket: put today's paid counter and the log rows back as they were
if ($tplBefore === null) { Database::run("DELETE FROM kv_store WHERE kscope = 'wa_route' AND kkey = :k", ['k' => $tplKey]); }
else { Database::run("UPDATE kv_store SET kvalue = :v WHERE kscope = 'wa_route' AND kkey = :k", ['v' => $tplBefore['kvalue'], 'k' => $tplKey]); }
Database::run("DELETE FROM message_logs WHERE to_number IN ('9779812345678', '+9779812345678')");
check('F12 Notify Cloud path and AiSensy sendMessage both ask the Nepal saver',
    str_contains((string) file_get_contents(INCLUDE_PATH . '/notify.php'), 'WaRoute::nepalRefusal($number, $template)')
    && str_contains((string) file_get_contents(ROOT_PATH . '/whatsapp/aisensy.php'), 'WaRoute::nepalRefusal($to, $templateName, $purpose)'));
$sum = WaAiDash::summary();
check('F13 dashboard shows free / paid / Nepal paid (30 d) and the switch', array_key_exists('free30', $sum) && array_key_exists('npPaid30', $sum)
    && isset(WaAiDash::SWITCHES['wa_np_saver_on']) && WaAiDash::value('wa_np_saver_on') === true);

// review fixes (npsave1 review): essential first, bus_near, trip cancel on AiSensy, review + Notify behaviour
check('F14 a ticket / payment purpose goes even when its template looks MARKETING', WaRoute::nepalRefusal($NP, 'shg_ticket_offer', 'ticket') === ''
    && WaRoute::nepalRefusal($NP, 'shg_promo_receipt', 'payment_received') === '' && WaRoute::nepalRefusal($NP, 'shg_offer_x', 'offer') !== '');
check('F15 "bus near" (shg_bus_live) is a trip update - free window only for Nepal', WaRoute::nepalRefusal($NP, 'shg_bus_live', 'bus_near') !== ''
    && WaRoute::nepalRefusal($NP, 'shg_bus_live') !== '');
check('F16 a bus CANCELLED trip update (AiSensy purpose trip_cancelled) always goes; trip_delayed waits', WaRoute::nepalRefusal($NP, 'shg_trip_update', 'trip_cancelled') === ''
    && WaRoute::nepalRefusal($NP, 'shg_trip_update', 'trip_delayed') !== ''
    && str_contains((string) file_get_contents(ROOT_PATH . '/whatsapp/aisensy.php'), "null, false, 'trip_' . \$event);"));
// WaReview: a Nepal customer, window closed, template named -> skipped, no paid template
$bNp = mkBooking(W1_PHONE3, ['contact_country_code' => '977']);
$arr($bNp, '5 HOUR');
$win = false; $sent = []; $tpl = []; $hourNow = 11;
setKeep('aisensy_tpl_review', 'shg_trip_review', 'string');
setKeep('wa_review_delay_h', '3', 'int');      // section D set it to 24
$npTick = WaReview::tick(500);
$npRow = Database::fetch('SELECT status, detail FROM wa_trip_reviews WHERE booking_id = :b', ['b' => $bNp]);
check('F17 trip review: Nepal customer + closed window = skipped, no paid template', $npRow !== null && $npRow['status'] === 'skipped'
    && str_contains((string) $npRow['detail'], 'Nepal') && array_filter($tpl, static fn($x) => str_starts_with((string) $x['intl'], '977')) === [], json_encode([$npRow, $tpl, $npTick]));
// Notify: a Nepal reminder outside the window is HELD as 'skipped' - never 'failed', never sent
$calls = [];
WaRoute::$transport = static function (string $to, string $text, ?string $img) use (&$calls): array { $calls[] = [$to, $text]; return ['success' => true, 'message_id' => 'wamid.N' . count($calls)]; };
$npTo = '977' . W1_PHONE3;
Database::run('DELETE FROM message_logs WHERE to_number = :t', ['t' => $npTo]);
$res = Notify::whatsapp(W1_PHONE3, 'तपाईंको बस २ घण्टामा छुट्छ', null, 'NP', [], $bNp,
    ['purpose' => 'reminder_2h', 'meta_tpl' => ['name' => 'shg_departure_reminder', 'lang' => 'en', 'vars' => ['A', 'B']]]);
$npLog = Database::fetchAll('SELECT status, error FROM message_logs WHERE to_number = :t', ['t' => $npTo]);
check('F18 Notify: Nepal reminder outside the window = not sent, one SKIPPED row (no office "failed" alert)', $res === false && $calls === []
    && count($npLog) === 1 && $npLog[0]['status'] === 'skipped' && str_starts_with((string) $npLog[0]['error'], 'Nepal saver'), json_encode([$res, $calls, $npLog]));
$calls = [];
Notify::whatsapp(W1_PHONE3, 'ticket', null, 'NP', [], $bNp,
    ['purpose' => 'booking_cancelled', 'meta_tpl' => ['name' => 'shg_booking_cancelled', 'lang' => 'en', 'vars' => ['A', 'B']]]);
check('F19 Notify: a Nepal CANCEL notice still goes on its template', count(array_filter($calls, static fn($c) => $c[0] === $npTo)) >= 1, json_encode($calls));
WaRoute::$transport = null;
Database::run('DELETE FROM message_logs WHERE to_number = :t', ['t' => $npTo]);
if ($tplBefore === null) { Database::run("DELETE FROM kv_store WHERE kscope = 'wa_route' AND kkey = :k", ['k' => $tplKey]); }
else { Database::run("UPDATE kv_store SET kvalue = :v WHERE kscope = 'wa_route' AND kkey = :k", ['v' => $tplBefore['kvalue'], 'k' => $tplKey]); }
WaRoute::$npRoleOf = null;

WaReview::$send = WaReview::$template = WaReview::$windowOpen = WaReview::$roleOf = WaReview::$hour = null;
WaPayNudge::$send = WaPayNudge::$windowOpen = null;
echo "\n  $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
