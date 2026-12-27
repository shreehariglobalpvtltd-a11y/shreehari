<?php
/**
 * =====================================================================
 *  acct1-day-account-test.php - the day's money on WhatsApp + the company rules + the ticket's
 *  rules / payment-taker / bus phone (acct1, owner 1 Dec 2026; includes/dayaccount.php,
 *  includes/companyrules.php, includes/ticketclean.php, hooks in includes/counterform.php and
 *  includes/branchcash.php). On the test database only, on its own desks (ACQ1 / ACQ2), staff,
 *  bus, route and bookings - all removed afterwards, settings put back exactly. Nothing is sent:
 *  DayAccount::$transport records every message.
 *
 *    1. CompanyRules: built-in lists, the office's text, phones, bus lines, card / text
 *    2. numbers: intl(), office numbers, one message per person
 *    3. cc1 counter form saved -> office (+ system check) + receipt; resend / no-change / throttle
 *    4. cc1 HO report check / approve -> preparer; approve -> office + every counter that filed
 *    5. ops2 day account submit / verify / return -> office + the filer
 *    6. evening: missing(), reminder (morning link), HO summary, cron once per slot
 *    7. ticket: payment taker, bus phone, the rules lines, the PNG grows and nothing breaks
 *    8. pages: company rules (read, poster, save role), driver app carries the crew rules
 *
 *    php -c .claude/php-dev.ini tests/acct1-day-account-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- runner: one page in its own process (the tests/ops2-branch-cash-test.php harness) ---- */
if (($argv[1] ?? '') === '--run') {
    $arg  = static fn(int $i): array => json_decode((string) base64_decode((string) ($argv[$i] ?? ''), true), true) ?: [];
    $page = (string) $argv[2];
    $post = $arg(3);
    $get  = $arg(4);
    $role = (string) ($argv[5] ?? 'superadmin');
    $id   = (int) ($argv[6] ?? 1);
    $root = dirname(__DIR__);
    require_once $root . '/includes/bootstrap.php';
    if (DB_NAME !== 'shari_test') { fwrite(STDERR, "refusing: not shari_test\n"); exit(2); }
    $u = Database::fetch('SELECT username, full_name FROM admins WHERE id = :i', ['i' => $id]) ?? [];
    $_SESSION = [];
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => $id, 'username' => (string) ($u['username'] ?? 'acct1'), 'full_name' => (string) ($u['full_name'] ?? 'Acct1'),
        'role' => $role, 'permissions' => [], 'last_seen' => time(), 'qk_ok' => true];
    $tok = Security::csrfToken();
    $_SERVER['REQUEST_METHOD'] = $post !== [] ? 'POST' : 'GET';
    $_SERVER['SCRIPT_NAME']    = '/' . $page;
    $_SERVER['REQUEST_URI']    = '/' . $page . ($get !== [] ? '?' . http_build_query($get) : '');
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_GET  = $get;
    $_POST = $post !== [] ? $post + [CSRF_TOKEN_NAME => $tok] : [];
    register_shutdown_function(static function (): void {
        $err = error_get_last();
        echo "\n@@META@@" . json_encode(['http' => http_response_code() ?: 200,
            'err' => $err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true) ? $err['message'] : null]);
    });
    try {
        require $root . '/' . $page;
    } catch (Throwable $e) {
        http_response_code(500);
        echo "\nUNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
    }
    exit(0);
}
/** @return array{http:int, body:string, err:string} */
function page(string $page, array $post = [], array $get = [], string $role = 'superadmin', int $id = 1): array {
    $ini = php_ini_loaded_file() ?: '';
    $cmd = escapeshellarg(PHP_BINARY) . ($ini !== '' ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__)
         . ' --run ' . escapeshellarg($page) . ' ' . base64_encode((string) json_encode($post)) . ' ' . base64_encode((string) json_encode($get))
         . ' ' . escapeshellarg($role) . ' ' . $id;
    $out  = (string) shell_exec($cmd . ' 2>&1');
    $meta = ['http' => 0, 'err' => null];
    $p = strrpos($out, '@@META@@');
    if ($p !== false) {
        $meta = json_decode(substr($out, $p + 8), true) ?: $meta;
        $out  = substr($out, 0, $p);
    }
    $unc  = preg_match('/UNCAUGHT [^\n]+/', $out, $u) ? $u[0] : '';
    $warn = preg_match('/(Warning|Notice|Deprecated|Fatal error): [^\n]+/', $out, $w) ? $w[0] : '';
    return ['http' => (int) ($meta['http'] ?? 0), 'body' => $out, 'err' => $unc . (string) ($meta['err'] ?? '') . $warn];
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/dayaccount.php';
require_once INCLUDE_PATH . '/companyrules.php';
require_once INCLUDE_PATH . '/counterform.php';
require_once INCLUDE_PATH . '/ticket.php';

if (DB_NAME !== 'shari_test') { exit("Refusing to run: DB_NAME is not shari_test.\n"); }

const AQ_DESKS = ['ACQ1', 'ACQ2'];
const AQ_USERS = ['acct1_a', 'acct1_b', 'acct1_m1', 'acct1_m2'];
const AQ_TAG   = 'SHG-ACQ-';
const AQ_ROUTE = 'ACQ-RT';
const AQ_BUS   = 'ACQ-09';
const AQ_HODAY = '2025-04-04';
const OFF1 = '919000020490';
const OFF2 = '919000020491';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 700) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

/** @var list<array{to:string,text:string,purpose:string}> */
$OUT = [];
DayAccount::$transport = static function (string $to, string $text, string $purpose) use (&$OUT): bool {
    $OUT[] = ['to' => $to, 'text' => $text, 'purpose' => $purpose];
    return true;
};
$take = static function () use (&$OUT): array { $o = $OUT; $OUT = []; return $o; };
$tos  = static fn(array $msgs): array => array_map(static fn(array $m): string => normalisePhone($m['to']), $msgs);

/* ---------------- settings this test changes: snapshot, put back exactly ---------------- */
$KEYS = ['admin_whatsapp', 'ceo_whatsapp', 'office_report_numbers', 'counter_day_report_numbers', 'day_acct_on', 'day_acct_wa_on', 'day_acct_form_wa_on',
         'day_acct_receipt_on', 'day_acct_remind_on', 'day_acct_remind_time', 'day_acct_remind_last', 'day_acct_report_on', 'day_acct_report_time',
         'day_acct_report_last', 'day_acct_match_tolerance', 'rules_crew', 'rules_passenger', 'rules_counter', 'ticket_rules_on', 'ticket_paid_to_on',
         'ticket_bus_phone_on', 'counter_form_on', 'counter_form_link_on', 'branch_cash_on', 'branch_cash_check_roles', 'counter_desk_isolation', 'alert_bus_on'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT skey, svalue, stype, sgroup, label, is_public FROM settings WHERE skey = :k', ['k' => $k]); }
$restoreSettings = static function () use ($KEYS, $saved): void {
    foreach ($KEYS as $k) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        if ($saved[$k] !== null) { Database::insert('settings', $saved[$k]); }
    }
    Settings::flush();
    CompanyRules::flush();
};
foreach ($KEYS as $k) { Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]); }
Settings::set('admin_whatsapp', OFF1, 'string', 'general');
Settings::set('ceo_whatsapp', OFF2, 'string', 'general');
Settings::set('counter_desk_isolation', false, 'bool', 'agent');
Settings::set('alert_bus_on', false, 'bool', 'alerts');
Settings::flush();

$TODAY = todayISO();
$cleanup = static function (): void {
    $ids = [];
    foreach (AQ_USERS as $u) {
        foreach (Database::fetchAll('SELECT id FROM admins WHERE username = :u', ['u' => $u]) as $a) { $ids[] = (int) $a['id']; }
    }
    $in = "'" . implode("','", AQ_DESKS) . "'";
    foreach (Database::fetchAll("SELECT id FROM counter_forms WHERE desk_key IN ($in)") as $f) {
        Database::run("DELETE FROM rate_limits WHERE bucket = 'day_acct_form_wa' AND identifier = :i", ['i' => 'form:' . (int) $f['id']]);
        Database::run("DELETE FROM audit_logs WHERE entity_type = 'counter_forms' AND entity_id = :i", ['i' => (string) $f['id']]);
    }
    Database::run("DELETE FROM counter_forms WHERE desk_key IN ($in)");
    Database::run("DELETE FROM counter_ho_reports WHERE report_date = :d", ['d' => AQ_HODAY]);
    Database::run("DELETE FROM kv_store WHERE kscope = 'day_acct_wa'");
    Database::run("DELETE FROM audit_logs WHERE action LIKE 'counterform.ho_%' AND entity_id LIKE :d", ['d' => AQ_HODAY . '|%']);
    Database::run("DELETE FROM counter_day_lines WHERE desk_key IN ($in)");
    Database::run("DELETE FROM audit_logs WHERE action LIKE 'dayclose.%' AND (entity_id LIKE '%|ACQ1' OR entity_id LIKE '%|ACQ2')");
    Database::run("DELETE FROM counter_day_close WHERE desk_key IN ($in)");
    foreach (Database::fetchAll("SELECT id, pnr FROM bookings WHERE pnr LIKE '" . AQ_TAG . "%'") as $b) {
        $t = Database::fetch('SELECT png_path, pdf_path FROM tickets WHERE booking_id = :b', ['b' => (int) $b['id']]);
        foreach (['png_path', 'pdf_path'] as $c) {
            if ($t !== null && (string) ($t[$c] ?? '') !== '' && is_file(TICKET_PATH . '/' . basename((string) $t[$c]))) { @unlink(TICKET_PATH . '/' . basename((string) $t[$c])); }
        }
        foreach (['tickets', 'booking_seats', 'booking_passengers', 'booking_legs', 'payments'] as $tb) {
            Database::delete($tb, 'booking_id = :b', ['b' => (int) $b['id']]);
        }
        Database::delete('bookings', 'id = :b', ['b' => (int) $b['id']]);
    }
    foreach (Database::fetchAll('SELECT id FROM routes WHERE route_code = :c', ['c' => AQ_ROUTE]) as $r) {
        Database::delete('schedules', 'route_id = :r', ['r' => (int) $r['id']]);
        Database::delete('routes', 'id = :r', ['r' => (int) $r['id']]);
    }
    Database::run('DELETE FROM buses WHERE public_code = :c', ['c' => AQ_BUS]);
    Database::run("DELETE FROM counter_locations WHERE code IN ($in)");
    foreach ($ids as $id) {
        Database::run("DELETE FROM rate_limits WHERE identifier = :i", ['i' => 'admin:' . $id]);
        Database::delete('admin_profiles', 'admin_id = :a', ['a' => $id]);
        Database::delete('admins', 'id = :a', ['a' => $id]);
    }
    Database::run("DELETE FROM audit_logs WHERE action = 'rules.save' AND entity_id LIKE 'rules_%'");
    CounterDesk::flush();
    BranchCash::flush();
    CounterForm::flush();
    CompanyRules::flush();
};

$cleanup();
try {
    /* ================================================================= */
    section('0. desks, staff, a bus, a trip, the day\'s sales');
    Database::insert('counter_locations', ['code' => 'ACQ1', 'name' => 'Acqtown — Bazar', 'currency' => 'INR', 'country' => 'IN', 'is_active' => 1, 'sort_order' => 995, 'phone' => '+91 90000 20480']);
    Database::insert('counter_locations', ['code' => 'ACQ2', 'name' => 'Acqpur', 'currency' => 'INR', 'country' => 'IN', 'is_active' => 1, 'sort_order' => 996, 'phone' => '+91 90000 20470']);
    CounterDesk::flush();
    $mk = static fn(string $u, string $role, string $name, string $phone): int => Database::insert('admins', ['username' => $u,
        'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT), 'full_name' => $name, 'role' => $role,
        'permissions' => json_encode([]), 'is_active' => 1, 'phone' => $phone]);
    $A  = $mk('acct1_a', 'counter', 'Counter Asha', '9000020481');
    $B  = $mk('acct1_b', 'counter', 'Counter Bina', '9000020471');
    $M1 = $mk('acct1_m1', 'manager', 'Manager Mohan', '9000020482');
    $M2 = $mk('acct1_m2', 'manager', 'Manager Maya', '9000020483');
    Database::insert('admin_profiles', ['admin_id' => $A, 'counter_code' => 'ACQ1', 'country_code' => '91']);
    Database::insert('admin_profiles', ['admin_id' => $B, 'counter_code' => 'ACQ2']);
    $adm = static fn(int $id): array => Database::fetch('SELECT id, role, username, full_name, permissions, is_active FROM admins WHERE id = :i', ['i' => $id]);
    $aA = $adm($A); $aB = $adm($B); $aM1 = $adm($M1); $aM2 = $adm($M2);

    $busId = Database::insert('buses', ['bus_number' => 'GJ-ACQ-0909', 'bus_name' => 'Acq Test Express', 'coach_type' => 'sleeper', 'total_seats' => 36,
        'is_active' => 1, 'public_code' => AQ_BUS, 'public_phone' => '9000020499', 'show_public' => 1, 'public_sort' => 998]);
    $rid = Database::insert('routes', ['route_code' => AQ_ROUTE, 'from_city' => 'Acqtown', 'to_city' => 'Acqnagar', 'coach_type' => 'sleeper',
        'dep_time' => '07:00:00', 'arr_time' => '20:00:00', 'is_active' => 0]);
    $sid = Database::insert('schedules', ['route_id' => $rid, 'travel_date' => $TODAY, 'bus_id' => $busId, 'status' => 'scheduled']);
    $now = date('Y-m-d H:i:s');
    $n = 0;
    $sell = static function (string $desk, int $seller, float $total, string $method, ?int $verifier, string $payStatus = 'verified') use (&$n, $now, $sid, $TODAY): int {
        $n++;
        $bid = Database::insert('bookings', ['pnr' => AQ_TAG . $n . strtoupper(bin2hex(random_bytes(2))), 'contact_phone' => '90000204' . sprintf('%02d', 50 + $n),
            'fare_per_seat' => $total, 'base_total' => $total, 'total_amount' => $total, 'status' => 'confirmed', 'confirmed_at' => $now, 'source' => 'admin',
            'counter_code' => $desk, 'sold_by_admin_id' => $seller]);
        $lid = Database::insert('booking_legs', ['booking_id' => $bid, 'schedule_id' => $sid, 'leg_type' => 'outbound', 'travel_date' => $TODAY,
            'boarding_stop' => 'Acqtown', 'drop_stop' => 'Acqnagar', 'seat_count' => 1, 'fare_per_seat' => $total, 'leg_total' => $total]);
        Database::insert('booking_passengers', ['booking_id' => $bid, 'leg_id' => $lid, 'passenger_ref' => 'AQ' . bin2hex(random_bytes(6)), 'seat_no' => 'L' . (40 + $n), 'full_name' => 'Acq Yatri ' . $n]);
        Database::insert('booking_seats', ['schedule_id' => $sid, 'seat_no' => 'L' . (40 + $n), 'booking_id' => $bid, 'leg_id' => $lid]);
        Database::insert('payments', ['booking_id' => $bid, 'payment_ref' => 'PAY-ACQ-' . bin2hex(random_bytes(5)), 'method' => $method, 'amount' => $total,
            'status' => $payStatus, 'verified_by' => $payStatus === 'verified' ? $verifier : null, 'verified_at' => $payStatus === 'verified' ? $now : null]);
        return $bid;
    };
    $b1 = $sell('ACQ1', $A, 2000, 'cash', $A);              // ACQ1 took ₹2,000 cash today
    $b2 = $sell('ACQ2', $B, 900, 'cash', $B);               // ACQ2 sold, files nothing (reminder)
    $b3 = $sell('ACQ1', $A, 1500, 'cash', null, 'pending'); // still due (ticket "pay only to")
    $b4 = $sell('ACQ2', $B, 800, 'cod', $M1);                // pay at boarding, ticked "collected" by the office
    Database::run("UPDATE payments SET gateway_payload = '{\"cod_holder\":\"office\"}' WHERE booking_id = :b", ['b' => $b4]);
    Database::update('bookings', ['is_cod' => 1], 'id = :i', ['i' => $b4]);
    check('test data made', $sid > 0 && $n === 4 && CounterDesk::get('ACQ1') !== null && CounterBook::line($TODAY, 'ACQ1')['cash'] >= 2000);

    /* ================================================================= */
    section('1. CompanyRules');
    check('crew: the owner\'s 8 poster rules', count(CompanyRules::get('crew')) === 8 && str_starts_with(CompanyRules::get('crew')[0], 'यात्रा अघिको जाँच'));
    check('passenger: 8 short rules', count(CompanyRules::get('passenger')) === 8);
    $cr = CompanyRules::get('counter');
    /* cc2 (owner 2 Dec 2026): the counter sheet carries the owner's 4 short rules - no phone line in them any more */
    check('counter: the owner\'s 4 short rules, no placeholder left', count($cr) === count(CompanyRules::COUNTER) && count($cr) === 4 && !str_contains(implode(' ', $cr), '{'), json_encode($cr, JSON_UNESCAPED_UNICODE));
    $after = CompanyRules::save('crew', "1. पहिलो नियम\n- दोस्रो नियम\n\n• तेस्रो नियम");
    check('the office\'s text wins; "1." / "-" / "•" are dropped, blank lines skipped', $after === ['पहिलो नियम', 'दोस्रो नियम', 'तेस्रो नियम'], json_encode($after, JSON_UNESCAPED_UNICODE));
    $back = CompanyRules::save('crew', '');
    check('empty text = back to the built-in list (the setting is emptied)', count($back) === 8 && Settings::getString('rules_crew', 'x') === '');
    check('saving the built-in words stores nothing extra', count(CompanyRules::save('passenger', implode("\n", CompanyRules::PASSENGER))) === 8 && Settings::getString('rules_passenger', 'x') === '');
    check('raw() keeps the placeholders the editor shows ({report}, {office}, {wa})', str_contains(CompanyRules::raw('passenger')[0], '{report}'));
    check('saving the read-out text (numbers filled in) keeps following the settings', count(CompanyRules::save('passenger', implode("\n", CompanyRules::get('passenger')))) === 8
        && Settings::getString('rules_passenger', 'x') === '' && count(CompanyRules::save('counter', implode("\n", CompanyRules::get('counter')))) === 4 && Settings::getString('rules_counter', 'x') === '');
    check('pretty(): +91 / +977 shapes', CompanyRules::pretty('9712901507') === '+91 97129 01507' && CompanyRules::pretty('9779866201375') === '+977 98662 01375');
    $bl = CompanyRules::buses();
    check('bus lines come from the fleet (our test bus is listed with its phone)', in_array(AQ_BUS, array_column($bl, 'code'), true)
        && (CompanyRules::bus($busId)['phone'] ?? '') === '+91 90000 20499', json_encode(CompanyRules::bus($busId)));
    $txt = CompanyRules::text('crew');
    check('crew text: heading, numbered, services, bus phones', str_contains($txt, 'बस कर्मचारीका') && str_contains($txt, '१.') && str_contains($txt, 'CCTV') && str_contains($txt, AQ_BUS));
    $card = CompanyRules::card('crew', true, 'dark');
    check('card(): a <details> with every rule, escaped', str_starts_with($card, '<details') && substr_count($card, '<li') === 8 && str_contains($card, ' open>'));

    /* ================================================================= */
    section('2. numbers');
    check('intl(): with a country it is prefixed; an Indian-only prefix gets 91; a 96x/97x/98x number with no country is NOT guessed',
        DayAccount::intl('9712901507', '91') === '919712901507' && DayAccount::intl('90000 20481') === '919000020481'
        && DayAccount::intl('97129 01507') === '' && DayAccount::intl('9812345678') === '' && DayAccount::intl('+977 9866201375') === '9779866201375');
    check('intl(): a walk-in stand-in, a short number, a landline are not phones',
        DayAccount::intl('0000000000') === '' && DayAccount::intl('12345') === '' && DayAccount::intl('2223334445') === '');
    $off = DayAccount::officeNumbers();
    check('office numbers: admin + CEO, once each', $off === [OFF1, OFF2], json_encode($off));
    check('staff phone: the profile country in front', DayAccount::staffPhones($A) === ['919000020481'], json_encode(DayAccount::staffPhones($A)));
    check('a counter\'s own registered number (Locations)', DayAccount::deskPhones('ACQ1') === ['919000020480'], json_encode(DayAccount::deskPhones('ACQ1')));
    check('desk staff = the people whose profile carries the desk', DayAccount::deskStaff('ACQ1') === [$A]);
    check('no country on the profile: the desk\'s country decides (ACQ2 is in India)', DayAccount::staffPhones($B) === ['919000020471'], json_encode(DayAccount::staffPhones($B)));
    Database::update('admins', ['phone' => '9812340001'], 'id = :i', ['i' => $B]);
    Database::update('admin_profiles', ['counter_code' => null], 'admin_id = :i', ['i' => $B]);
    check('a 98x number with no country and no desk is never sent (it could be a stranger in the other country)', DayAccount::staffPhones($B) === []);
    Database::update('admin_profiles', ['counter_code' => 'ACQ2', 'id_type' => 'Citizenship'], 'admin_id = :i', ['i' => $B]);
    Database::update('admins', ['phone' => '9000020471'], 'id = :i', ['i' => $B]);

    /* ================================================================= */
    section('3. cc1 counter form saved -> office + receipt');
    $take();
    $uuid = sprintf('%08x-%04x-4%03x-a%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));
    $fA = static fn(array $pay) => ['date' => $TODAY, 'filled_by' => 'Asha', 'pay' => $pay, 'received' => ['name' => 'Ram HO']];
    $s1 = CounterForm::save(CounterForm::actorAdmin($aA), ['client_uuid' => $uuid, 'data' => $fA(['cash' => 2000, 'online' => 0, 'handover' => 1500])]);
    $m = $take();
    $office = array_values(array_filter($m, static fn($x) => $x['purpose'] === 'counter_day'));
    $rec    = array_values(array_filter($m, static fn($x) => $x['purpose'] === 'staff_note'));
    check('the office numbers get the form (purpose counter_day)', count($office) === 2 && $tos($office) === [normalisePhone(OFF1), normalisePhone(OFF2)], json_encode($m, JSON_UNESCAPED_UNICODE));
    $t = $office[0]['text'] ?? '';
    check('…with the figures, the filler, the links', str_contains($t, 'दैनिक काउन्टर हिसाब आयो') && str_contains($t, '₹2,000') && str_contains($t, 'Ram HO')
        && str_contains($t, 'Asha') && str_contains($t, 'admin/counter-form.php?id=' . $s1['form']['id']) && str_contains($t, 'counter-ho-report.php'), $t);
    check('…and the system check: typed cash ₹2,000 = the register ₹2,000 ✅', str_contains($t, 'सिस्टमसँग मिलान') && str_contains($t, 'नगद फारम ₹2,000 / सिस्टम ₹2,000 ✅'), $t);
    check('the filler (counter A, signed in) gets a receipt on its registered number', count($rec) === 1 && normalisePhone($rec[0]['to']) === '9000020481'
        && str_contains($rec[0]['text'], 'हेड अफिसमा पुग्यो') && !str_contains($rec[0]['text'], 'counter-form.php?id='), json_encode($rec, JSON_UNESCAPED_UNICODE));
    check('no passenger name or booking number in any message', !str_contains(implode(' ', array_column($m, 'text')), 'Acq Yatri') && !str_contains(implode(' ', array_column($m, 'text')), AQ_TAG));
    $s1b = CounterForm::save(CounterForm::actorAdmin($aA), ['client_uuid' => $uuid, 'data' => $fA(['cash' => 2000])]);
    check('the same submit again (client_uuid) sends nothing', $s1b['duplicate'] === true && $take() === []);
    $f1 = $s1['form'];
    $s2 = CounterForm::save(CounterForm::actorAdmin($aA), ['id' => $f1['id'], 'version' => $f1['version'], 'data' => $fA(['cash' => 2000, 'online' => 0, 'handover' => 1500]) + ['note' => 'typo']]);
    check('an edit that moves no money sends nothing', $take() === []);
    $s3 = CounterForm::save(CounterForm::actorAdmin($aA), ['id' => $f1['id'], 'version' => $s2['form']['version'], 'data' => $fA(['cash' => 1900, 'online' => 0, 'handover' => 1500])]);
    $m = $take();
    check('a money edit: the office hears "सच्याइयो", no second receipt', count($m) === 2 && str_contains($m[0]['text'], 'सच्याइयो') && $m[0]['purpose'] === 'counter_day', json_encode($m, JSON_UNESCAPED_UNICODE));
    check('…and the system check shows the counter is ₹100 SHORT', str_contains($m[0]['text'] ?? '', '🔴 कम ₹100'), $m[0]['text'] ?? '');
    CounterForm::save(CounterForm::actorAdmin($aA), ['id' => $f1['id'], 'version' => $s3['form']['version'], 'data' => $fA(['cash' => 2000, 'online' => 0, 'handover' => 1500])]);
    $heldKey = static fn(): ?array => Database::fetch("SELECT kkey FROM kv_store WHERE kscope = 'day_acct_wa' AND kkey = :k", ['k' => 'form:' . $f1['id']]);
    check('a second money edit within 10 minutes is HELD, not dropped (nothing now, remembered)', $take() === [] && $heldKey() !== null);
    check('…the cron leaves it while the form is still busy (< 10 min quiet)', DayAccount::flushHeld() === 0 && $take() === [] && $heldKey() !== null);
    Database::run("UPDATE kv_store SET updated_at = NOW() - INTERVAL 11 MINUTE WHERE kscope = 'day_acct_wa' AND kkey = :k", ['k' => 'form:' . $f1['id']]);
    $nHeld = DayAccount::flushHeld();
    $m = $take();
    check('…after 10 quiet minutes the office gets the form\'s LATEST figures once', $nHeld === 1 && count($m) === 2 && str_contains($m[0]['text'], 'सच्याइयो')
        && str_contains($m[0]['text'], 'नगद ₹2,000') && $heldKey() === null, json_encode($m, JSON_UNESCAPED_UNICODE));
    /* the morning link: the receipt goes to the counter's own registered number, never a typed one */
    $L = CounterForm::actorLink('ACQ1');
    CounterForm::save($L, ['data' => ['date' => $TODAY, 'filled_by' => 'Asha (link)', 'counter_mob' => '9999999999', 'pay' => ['cash' => 0, 'online' => 0]]]);
    $m = $take();
    $rec = array_values(array_filter($m, static fn($x) => $x['purpose'] === 'staff_note'));
    check('morning link: receipt to the counter\'s registered number only (not the number typed on the form)',
        count($rec) === 1 && normalisePhone($rec[0]['to']) === '9000020480' && !in_array('9999999999', $tos($m), true), json_encode($m, JSON_UNESCAPED_UNICODE));
    check('…the office message says it came by the morning link', str_contains((string) ($m[0]['text'] ?? ''), 'बिहानको लिंक'));
    $sb = CounterForm::save(CounterForm::actorAdmin($aA), ['schedule_id' => $sid, 'data' => ['date' => $TODAY, 'filled_by' => 'Asha', 'bus' => AQ_BUS, 'pay' => ['cash' => 2000, 'online' => 0]]]);
    $m = $take();
    $t = $m[0]['text'] ?? '';
    check('a bus sheet is checked against that run\'s own sales (🚌, ₹2,000 = ₹2,000 ✅), never against the whole day',
        str_contains($t, 'System check (🚌 ' . AQ_BUS . ')') && str_contains($t, 'नगद फारम ₹2,000 / सिस्टम ₹2,000 ✅'), $t);
    CounterForm::save(CounterForm::actorAdmin($aA), ['id' => $sb['form']['id'], 'version' => $sb['form']['version'], 'data' => ['date' => $TODAY, 'filled_by' => 'Asha', 'bus' => AQ_BUS, 'pay' => ['cash' => 1700]]]);
    $m = $take();
    check('…a wrong bus sheet shows SHORT for that bus', str_contains($m[0]['text'] ?? '', '🔴 कम ₹300'), $m[0]['text'] ?? '');
    $wd = DayAccount::systemMatch('ACQ1', $TODAY, ['bus' => '']);
    check('the whole-day check adds only whole-day sheets (the bus sheet is not mixed in)', $wd['typedCash'] === 2000.0 && $wd['ok'] === true, json_encode($wd));
    Settings::set('day_acct_form_wa_on', false, 'bool', 'reports'); Settings::flush();
    CounterForm::save(CounterForm::actorAdmin($aB), ['data' => ['date' => $TODAY, 'filled_by' => 'Bina', 'pay' => ['cash' => 5]]]);
    check('day_acct_form_wa_on = 0: a form saves, nothing is sent', $take() === []);
    Database::run("DELETE FROM counter_forms WHERE desk_key = 'ACQ2'");
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'day_acct_form_wa_on']); Settings::flush();

    /* ================================================================= */
    section('4. cc1 HO report check / approve');
    $mkF = static fn(array $actor, string $desk, array $data) => CounterForm::save($actor, ['desk' => $desk, 'data' => $data + ['date' => AQ_HODAY]])['form'];
    $aM1f = CounterForm::actorAdmin($aM1);
    $mkF($aM1f, 'ACQ1', ['filled_by' => 'Mohan for ACQ1', 'pay' => ['cash' => 3000, 'online' => 500, 'handover' => 2000]]);
    $mkF($aM1f, 'ACQ2', ['filled_by' => 'Mohan for ACQ2', 'pay' => ['cash' => 1000]]);
    $take();
    $st = CounterForm::hoSave($aM1, AQ_HODAY, '', CounterForm::hoFromForms(AQ_HODAY, ''), null);
    check('HO save (prepare) sends nothing', $take() === [] && $st['status'] === 'prepared');
    $st = CounterForm::hoMark($aM2, AQ_HODAY, '', 'check', $st['version']);
    $m = $take();
    check('check: only the preparer hears it', count($m) === 1 && normalisePhone($m[0]['to']) === '9000020482' && str_contains($m[0]['text'], 'HO रिपोर्ट जाँचियो'), json_encode($m, JSON_UNESCAPED_UNICODE));
    check('…with the counter rows and the final balance', str_contains($m[0]['text'] ?? '', 'Final balance') && str_contains($m[0]['text'] ?? '', '₹3,000'), $m[0]['text'] ?? '');
    $st = CounterForm::hoMark($aM2, AQ_HODAY, '', 'check', $st['version']);
    check('a second "check" of the same report (the API allows it) sends nothing', $take() === [] && $st['status'] === 'checked');
    $st = CounterForm::hoMark($aM2, AQ_HODAY, '', 'approve', $st['version']);
    $m = $take();
    $by = static fn(string $p) => array_values(array_filter($m, static fn($x) => $x['purpose'] === $p));
    check('approve: preparer (staff_note) + office numbers (office_report)', count(array_filter($by('office_report'), static fn($x) => in_array(normalisePhone($x['to']), [normalisePhone(OFF1), normalisePhone(OFF2)], true))) === 2
        && in_array('9000020482', $tos($by('staff_note')), true), json_encode($m, JSON_UNESCAPED_UNICODE));
    check('…and every counter that filed that day, on its registered number', in_array('9000020480', $tos($by('staff_note')), true) && in_array('9000020470', $tos($by('staff_note')), true));
    check('…the approver is never sent its own message; one message per person', !in_array('9000020483', $tos($m), true) && count($tos($m)) === count(array_unique($tos($m))), json_encode($tos($m)));
    $ctr = array_values(array_filter($m, static fn($x) => normalisePhone($x['to']) === '9000020480'));
    check('…a whole-day report tells the counter "your day account is approved"', str_contains($ctr[0]['text'] ?? '', 'Your day account is approved'), $ctr[0]['text'] ?? '');
    $mkF($aM1f, 'ACQ1', ['filled_by' => 'Mohan for ACQ1 bus', 'bus' => AQ_BUS, 'pay' => ['cash' => 700]]);
    $take();
    $sb = CounterForm::hoSave($aM1, AQ_HODAY, AQ_BUS, CounterForm::hoFromForms(AQ_HODAY, AQ_BUS), null);
    $sb = CounterForm::hoMark($aM2, AQ_HODAY, AQ_BUS, 'check', $sb['version']);
    $take();
    CounterForm::hoMark($aM2, AQ_HODAY, AQ_BUS, 'approve', $sb['version']);
    $m = $take();
    $ctr = array_values(array_filter($m, static fn($x) => normalisePhone($x['to']) === '9000020480'));
    check('a BUS report names the bus and says that bus sheet is approved, not the whole day', count($ctr) === 1 && str_contains($ctr[0]['text'], AQ_BUS . ' bus sheet is approved')
        && !str_contains($ctr[0]['text'], 'day account is approved') && str_contains($ctr[0]['text'], '₹700'), json_encode($m, JSON_UNESCAPED_UNICODE));

    /* ================================================================= */
    section('5. ops2 day account submit / verify / return');
    if (!BranchCash::ready()) {
        check('ops2 branch cash migration applied', false);
    } else {
        $take();
        $sub = BranchCash::submit($aA, $TODAY, null, ['counted' => 2000, 'signed' => 'Counter Asha']);
        $m = $take();
        $office = array_values(array_filter($m, static fn($x) => $x['purpose'] === 'counter_day'));
        $rec    = array_values(array_filter($m, static fn($x) => $x['purpose'] === 'staff_note'));
        check('submit: office numbers (counter_day) + the filer\'s receipt', count($office) === 2 && count($rec) === 1 && normalisePhone($rec[0]['to']) === '9000020481', json_encode($m, JSON_UNESCAPED_UNICODE));
        check('…office text: register figures, verdict, verify link', str_contains($office[0]['text'], 'आजको हिसाब बुझायो') && str_contains($office[0]['text'], 'branch-cash.php'), $office[0]['text'] ?? '');
        $row = $sub['row'];
        BranchCash::verify($aM2, (string) $row['day_key'], (int) $row['version']);
        $m = $take();
        check('verify: the filer hears it', count($m) === 1 && normalisePhone($m[0]['to']) === '9000020481' && str_contains($m[0]['text'], 'जाँचियो'), json_encode($m, JSON_UNESCAPED_UNICODE));
        $row = BranchCash::row((string) $row['day_key']);
        BranchCash::returnDay($aM2, (string) $row['day_key'], 'नगद गन्ती फेरि', (int) $row['version']);
        $m = $take();
        check('return: the filer hears it with the reason and the fix link', count($m) === 1 && str_contains($m[0]['text'], 'नगद गन्ती फेरि') && str_contains($m[0]['text'], 'day-close.php'), json_encode($m, JSON_UNESCAPED_UNICODE));
    }

    /* ================================================================= */
    section('6. evening: missing, reminder, HO summary, cron');
    $miss = DayAccount::missing($TODAY);
    $keys = array_column($miss, 'key');
    check('ACQ2 sold and filed nothing -> missing; ACQ1 filed a form -> not missing', in_array('ACQ2', $keys, true) && !in_array('ACQ1', $keys, true), json_encode($keys));
    $take();
    $r = DayAccount::remindMissing($TODAY);
    $m = array_values(array_filter($take(), static fn($x) => normalisePhone($x['to']) === '9000020471'));
    check('the ACQ2 counter person is reminded, with the figures', count($m) === 1 && str_contains($m[0]['text'], 'बुझाउन बाँकी') && str_contains($m[0]['text'], '₹1,700'), json_encode($m, JSON_UNESCAPED_UNICODE));
    check('…with the signed-in form page, never the no-login morning link (a message body is logged)', str_contains($m[0]['text'] ?? '', 'admin/counter-form.php?day=')
        && !str_contains($m[0]['text'] ?? '', '?k='), $m[0]['text'] ?? '');
    check('…and how to get the no-login link from its own phone (write "हिसाब" to us, cc1b)', !method_exists('CounterForm', 'botLink') || str_contains($m[0]['text'] ?? '', '"हिसाब"'), $m[0]['text'] ?? '');
    $r = DayAccount::sendHoReport(AQ_HODAY);
    $m = $take();
    check('HO summary: the office numbers, with the approved sheet\'s final balance', $r['numbers'] === 2 && $r['sent'] === 2 && str_contains($m[0]['text'] ?? '', 'अन्तिम बाँकी')
        && str_contains($m[0]['text'] ?? '', 'स्वीकृत'), json_encode($m, JSON_UNESCAPED_UNICODE));
    check('summary stays under the WhatsApp limit', mb_strlen($m[0]['text'] ?? '') < 4000);
    Settings::set('day_acct_remind_time', date('H:i'), 'string', 'reports');
    Settings::set('day_acct_report_time', date('H:i'), 'string', 'reports');
    Settings::flush();
    $c1 = DayAccount::cron(date('Y-m-d H:i'));
    $m1 = $take();
    $c2 = DayAccount::cron(date('Y-m-d H:i'));
    check('cron: reminder + report at their time', isset($c1['remind'], $c1['report']) && $m1 !== [], json_encode($c1));
    check('cron: never twice for one slot', !isset($c2['remind']) && !isset($c2['report']) && $take() === [], json_encode($c2));
    Settings::set('day_acct_on', false, 'bool', 'reports'); Settings::flush();
    check('day_acct_on = 0: cron does nothing', DayAccount::cron(date('Y-m-d H:i')) === ['skipped' => 'off'] && $take() === []);
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'day_acct_on']); Settings::flush();

    /* ================================================================= */
    section('7. ticket: payment taker, bus phone, rules');
    $bk1 = (static function (int $id): array { $r = new ReflectionMethod('Ticket', 'loadBooking'); return $r->invoke(null, $id); })($b1);
    $bk3 = (static function (int $id): array { $r = new ReflectionMethod('Ticket', 'loadBooking'); return $r->invoke(null, $id); })($b3);
    $pt = Ticket::payTakerRow($bk1, Ticket::paidStamp($bk1));
    check('paid: "भुक्तानी लिने · Received by" = who verified it, desk, cash', str_contains($pt[0], 'भुक्तानी लिने') && str_contains($pt[1], 'Counter Asha') && str_contains($pt[1], 'ACQ1') && str_contains($pt[1], 'Cash'), json_encode($pt, JSON_UNESCAPED_UNICODE));
    $pd = Ticket::payTakerRow($bk3, Ticket::paidStamp($bk3));
    check('due: "भुक्तानी गर्ने · Pay only to" (the QR only when the ticket prints one)', str_contains($pd[0], 'Pay only to') && $pd[1] !== ''
        && (str_contains($pd[1], 'QR') === in_array(Ticket::v2PayCard($bk3), ['qr', 'img'], true)), json_encode([$pd, Ticket::v2PayCard($bk3)], JSON_UNESCAPED_UNICODE));
    $noQr = Ticket::payTakerRow($bk3, Ticket::paidStamp($bk3), false);
    $yesQr = Ticket::payTakerRow($bk3, Ticket::paidStamp($bk3), true);
    check('due without a pay QR never says "QR"; with one it does', !str_contains($noQr[1], 'QR') && str_contains($noQr[1], 'counter') && str_contains($yesQr[1], 'QR'),
        json_encode([$noQr, $yesQr], JSON_UNESCAPED_UNICODE));
    check('a counter sale never says "the agent"', !str_contains($noQr[1] . $yesQr[1], 'agent') && str_contains($yesQr[1], 'or the counter'), json_encode([$noQr, $yesQr], JSON_UNESCAPED_UNICODE));
    $bk4 = (static function (int $id): array { $r = new ReflectionMethod('Ticket', 'loadBooking'); return $r->invoke(null, $id); })($b4);
    $cod = Ticket::payTakerRow($bk4, Ticket::paidStamp($bk4));
    check('pay at boarding settled by the office: "Received by" = bus staff / counter, not the clerk who ticked it', str_contains($cod[1], 'Bus staff / counter') && !str_contains($cod[1], 'Mohan'),
        json_encode($cod, JSON_UNESCAPED_UNICODE));
    $board = Ticket::payTakerRow($bk3, ['state' => 'board', 'way' => ''], false);
    check('pay at boarding (no pay QR on it): bus staff or the counter only', str_contains($board[1], 'Bus staff or the counter only') && !str_contains($board[1], 'QR'), json_encode($board, JSON_UNESCAPED_UNICODE));
    $bp = Ticket::busPhoneRow($bk1);
    check('bus phone: code, name, +91 number', str_contains($bp[1], AQ_BUS) && str_contains($bp[1], 'Acq Test Express') && str_contains($bp[1], '+91 90000 20499'), json_encode($bp, JSON_UNESCAPED_UNICODE));
    Database::update('buses', ['show_public' => 0], 'id = :i', ['i' => $busId]);
    check('a bus hidden from the public prints no phone', Ticket::busPhoneRow($bk1)[1] === '');
    Database::update('buses', ['show_public' => 1], 'id = :i', ['i' => $busId]);
    check('rule 1 carries the report minutes of the setting (default ६०)', str_contains(CompanyRules::get('passenger')[0], CompanyRules::digits((string) Settings::getInt('report_before_min', 60)))
        && !str_contains(implode(' ', CompanyRules::get('passenger')), '{'));
    $rl = Ticket::v2RuleLines(1080 - 128 - 84);
    check('rules: 8, each one or two lines', count($rl) === 8 && max(array_map('count', $rl)) <= 2 && min(array_map('count', $rl)) >= 1, json_encode($rl, JSON_UNESCAPED_UNICODE));
    if (Ticket::cleanV2On()) {
        $h1 = getimagesize(Ticket::pngPath($b1, true))[1] ?? 0;
        Settings::set('ticket_rules_on', false, 'bool', 'rules'); Settings::set('ticket_paid_to_on', false, 'bool', 'rules'); Settings::set('ticket_bus_phone_on', false, 'bool', 'rules');
        Settings::flush();
        check('switches off: no rules, no rows', Ticket::v2RuleLines(900) === [] && Ticket::payTakerRow($bk1, Ticket::paidStamp($bk1))[1] === '' && Ticket::busPhoneRow($bk1)[1] === '');
        $h0 = getimagesize(Ticket::pngPath($b1, true))[1] ?? 0;
        check('the PNG grows by the new blocks only (and still draws)', $h1 > $h0 + 300 && $h0 > 1500, "$h0 -> $h1");
        foreach (['ticket_rules_on', 'ticket_paid_to_on', 'ticket_bus_phone_on'] as $k) { Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]); }
        Settings::flush();
        check('a ticket that still owes money draws too', (getimagesize(Ticket::pngPath($b3, true))[1] ?? 0) > $h0);
    }

    /* ================================================================= */
    section('8. pages');
    $p = page('admin/company-rules.php', [], [], 'superadmin', 1);
    check('company rules page: 200, three lists, the poster link', $p['http'] === 200 && $p['err'] === '' && str_contains($p['body'], 'बस कर्मचारीका') && str_contains($p['body'], 'यात्रुका लागि')
        && str_contains($p['body'], 'poster=crew'), $p['err'] . mb_substr(strip_tags($p['body']), 0, 300));
    $p = page('admin/company-rules.php', [], ['poster' => 'crew'], 'superadmin', 1);
    check('crew poster: the A4 page with the bus phones', $p['http'] === 200 && str_contains($p['body'], 'हाम्रा') && str_contains($p['body'], AQ_BUS), $p['err']);
    $p = page('admin/company-rules.php', ['kind' => 'crew', 'text' => 'hack'], [], 'counter', $A);
    check('a counter cannot change the rules', $p['http'] === 403 && Settings::getString('rules_crew', '') === '', (string) $p['http']);
    $pnr1 = (string) Database::scalar('SELECT pnr FROM bookings WHERE id = :b', ['b' => $b1], '');
    $slipRules = Settings::getBool('slip_rules_on', false);   // mp27 (27 Dec 2026): off by default - the owner wants a short slip
    Settings::set('slip_rules_on', '1', 'bool');
    $p = page('admin/ticket-80mm.php', [], ['pnr' => $pnr1], 'superadmin', 1);
    Settings::set('slip_rules_on', $slipRules ? '1' : '0', 'bool');
    check('80 mm receipt: who took the money + the first 4 passenger rules', $p['http'] === 200 && $p['err'] === '' && str_contains($p['body'], 'Received by')
        && str_contains($p['body'], 'नियम · Rules') && substr_count($p['body'], '<br>') >= 4, $p['err'] . mb_substr(strip_tags($p['body']), 0, 400));
    CompanyRules::save('counter', "{office} मा सोध्नुहोस्\nACQ नियम दुई");
    $p = page('counter-form.php', [], [], 'superadmin', 1);
    check('the counter form prints the office\'s counter rules ({office} = the form\'s HO number)', str_contains($p['body'], 'ACQ नियम दुई') && str_contains($p['body'], '+91 91048 01507 मा सोध्नुहोस्'),
        $p['err'] . mb_substr(strip_tags($p['body']), 0, 300));
    CompanyRules::save('counter', '');
    $p = page('driver/index.php', [], [], 'superadmin', 1);
    check('the driver app carries the crew rules (no database needed)', str_contains($p['body'], 'बस कर्मचारीका') && str_contains($p['body'], 'shg-rules'), $p['err']);

    /* ================================================================= */
    section('10. the real send: the outbox, the office template outside the 24 h window');
    require_once INCLUDE_PATH . '/wasend.php';
    $tset = static function (string $k, mixed $v): void {   // in-memory only (the tests/… probe way): the settings table is not touched
        Settings::get('__load__');
        $r = new ReflectionProperty(Settings::class, 'cache');
        $c = (array) $r->getValue();
        $c[$k] = ['value' => is_bool($v) ? ($v ? '1' : '0') : (string) $v, 'type' => is_bool($v) ? 'bool' : 'string', 'public' => false];
        $r->setValue(null, $c);
    };
    foreach (['whatsapp_driver' => 'cloud_api', 'aisensy_mode' => 'off', 'wa_cloud_tpl_message' => 'shg_office_alert', 'wa_policy' => 'meta_first',
              'wa_paid_daily_limit' => '', 'wa_global_daily_cap' => '0', 'wa_billing_hold_on' => false, 'wa_thread_block_on' => false,
              'wa_cloud_fallback_on' => true, 'wa_cloud_daily_cap' => '300'] as $k => $v) {
        $tset($k, $v);
    }
    $TO = '919000020489';
    $http = [];
    $outStart = 0;
    try { WaSend::ensure(); $outStart = (int) Database::scalar('SELECT COALESCE(MAX(id),0) FROM wa_outbox', [], 0); } catch (Throwable $e) { $outStart = 0; }
    $oldHttp = WaSend::$http; $oldCreds = WaSend::$creds; $oldSleep = WaSend::$sleeper;
    WaSend::$http = static function (string $url, array $body) use (&$http): array {
        $http[] = $body;
        return ['http' => 200, 'body' => json_encode(['messages' => [['id' => 'wamid.ACQ' . count($http)]]])];
    };
    WaSend::$creds = ['token' => 'ACQ_TOKEN', 'phone_id' => '555000111000777'];
    WaSend::$sleeper = static function (float $s): void {};
    DayAccount::$transport = null;
    try {
        Database::run("DELETE FROM kv_store WHERE kscope = 'wa_inbound' AND kkey = :k", ['k' => $TO]);
        $multi = "🧾 *हिसाब* · Day account\n📍 ACQ1\tTAB · ₹1,000";
        $ok = DayAccount::send($TO, $multi, 'counter_day');
        $b  = $http[0] ?? [];
        $ps = array_map(static fn($p) => (string) ($p['text'] ?? ''), (array) ($b['template']['components'][0]['parameters'] ?? []));
        check('closed window: the approved office template (shg_office_alert), not free text Meta would drop', $ok && ($b['type'] ?? '') === 'template'
            && ($b['template']['name'] ?? '') === 'shg_office_alert', json_encode($b, JSON_UNESCAPED_UNICODE));
        check('…{{1}} = the label, {{2}} = the text with no newline / tab (Meta refuses those)', count($ps) === 2 && str_contains($ps[0], 'Counter account')
            && !preg_match('/[\r\n\t]/', $ps[1]) && str_contains($ps[1], '₹1,000'), json_encode($ps, JSON_UNESCAPED_UNICODE));
        $last = end(DayAccount::$sent) ?: [];
        check('…the send is recorded with its outbox state', ($last['state'] ?? '') === 'sent' && ($last['purpose'] ?? '') === 'counter_day', json_encode($last));
        Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('wa_inbound', :k, :v, 'acct1') ON DUPLICATE KEY UPDATE kvalue = :v2",
            ['k' => $TO, 'v' => (string) time(), 'v2' => (string) time()]);
        $http = [];
        WaSend::$creds = ['token' => 'ACQ_TOKEN', 'phone_id' => '555000111000777'];
        $tset('wa_cloud_gap_sec', '1');
        usleep(1100000);
        DayAccount::send($TO, $multi . ' (2)', 'staff_note');
        $b = $http[0] ?? [];
        check('open window: the whole multi-line text goes free', ($b['type'] ?? '') === 'text' && str_contains((string) ($b['text']['body'] ?? ''), "\n"), json_encode($b, JSON_UNESCAPED_UNICODE));
    } finally {
        WaSend::$http = $oldHttp; WaSend::$creds = $oldCreds; WaSend::$sleeper = $oldSleep;
        Database::run("DELETE FROM kv_store WHERE kscope = 'wa_inbound' AND kkey = :k", ['k' => $TO]);
        try { Database::run('DELETE FROM wa_outbox WHERE id > :s AND to_number = :t', ['s' => $outStart, 't' => $TO]); } catch (Throwable $e) { /* none */ }
        Database::run("DELETE FROM message_logs WHERE to_number LIKE :t AND created_at >= :d", ['t' => '%9000020489%', 'd' => date('Y-m-d H:i:s', time() - 3600)]);
        Settings::flush();
        DayAccount::$transport = static function (string $to, string $text, string $purpose) use (&$OUT): bool {
            $OUT[] = ['to' => $to, 'text' => $text, 'purpose' => $purpose];
            return true;
        };
    }

    /* ================================================================= */
    section('9. the hooks are wired');
    $bc = (string) file_get_contents(INCLUDE_PATH . '/branchcash.php');
    $cf = (string) file_get_contents(INCLUDE_PATH . '/counterform.php');
    check('BranchCash submit + check call DayAccount after the write', substr_count($bc, "self::waHook(") === 2);
    check('CounterForm new save, edit and HO mark call DayAccount after the write', substr_count($cf, "self::waHook(") === 3);
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    DayAccount::$transport = null;
    $cleanup();
    $restoreSettings();
}

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
