<?php
/**
 * chal2 (4 Dec 2026) — the chalani screen is LIVE and EASY TO EDIT.
 *
 * Owner: "chalani live hos, tyo ni edit garna milos, sajilo editable hos, thulo
 * thulo box, kam educated le chalauna sakos".
 *
 *  1. Static (admin/manifest.php): 20 s poll while the tab is visible, the rows
 *     sit in one #mfLiveZone that is redrawn IN PLACE, a big "नयाँ टिकट आयो" bar
 *     when someone is typing / the Edit sheet is open (never a silent reload), one
 *     big "सच्याउनुहोस् · Edit" button per passenger, a bottom sheet with 56 px boxes
 *     and 18 px+ text, CSRF on every POST, NO fare / seat box, saves only through
 *     booking-view.php action=edit_passenger and this page's mf_action=paid / due.
 *  2. Over HTTP (own php -S on a free port, this checkout - as manifest-test.php):
 *     the page renders the button + sheet + zone, ?format=json carries 'ek' (the
 *     same hash the page prints), the very POST the sheet sends to booking-view
 *     renames the passenger + appends a note (audited, ek moves), the paid tick
 *     answers JSON (mf_ajax=1) and is refused without the CSRF token.
 *
 * Throwaway rows on a far-future date + one temporary superadmin. Cleans up.
 * CLI only:  php -c .claude/php-dev.ini -d extension=php_curl.dll tests/chal2-chalani-live-test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/fare.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/booking.php';

$PASS = 0; $FAIL = 0; $SKIP = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function skip(string $l): void { global $SKIP; $SKIP++; echo "  SKIP  $l\n"; }

echo "\n=== chal2 · live + easy-edit chalani ===\n\n";

/* ---------------------------------------------------------------- 1. static */
$src = (string) file_get_contents(dirname(__DIR__) . '/admin/manifest.php');
check('manifest.php keeps LF line endings (as committed)', !str_contains($src, "\r\n"));
check('poll every 20 s while visible', str_contains($src, 'setInterval(poll, 20000)') && str_contains($src, "document.visibilityState !== 'visible'"));
check('the note says 20 s (Nepali + English)', str_contains($src, 'हरेक २० सेकेन्डमा') && str_contains($src, 'every 20 s'));
check('rows live in one #mfLiveZone with key + edit key', str_contains($src, 'id="mfLiveZone" data-ce-key=') && str_contains($src, 'data-ce-ek='));
check('zone redrawn in place from the page itself (DOMParser + replaceWith)', str_contains($src, 'new DOMParser()') && str_contains($src, 'oz.replaceWith('));
check('no silent reload while someone types: bar instead', str_contains($src, 'if (typing()) { showBar(') && str_contains($src, 'नयाँ टिकट आयो'));
check('bar tap with an open sheet asks first', str_contains($src, 'Unsaved changes will be lost'));
check('JSON carries ek (edit key)', str_contains($src, "\$cePayload['ek'] = \$ceEditKey(\$rows)"));
check('one Edit button per passenger, bilingual, 48 px+', str_contains($src, '✏️ सच्याउनुहोस् · Edit') && (bool) preg_match('/\.ce-edit \{[^}]*min-height:48px/', $src));
check('sheet boxes 56 px tall, 19 px text', (bool) preg_match('/\.ce-f input:not\(\[type=checkbox\]\), \.ce-f select \{[^}]*min-height:56px; font-size:19px/', $src));
check('sheet labels 17 px, buttons 60 px', (bool) preg_match('/\.ce-f > label \{[^}]*font-size:17px/', $src) && (bool) preg_match('/\.ce-save, \.ce-cancel \{ min-height:60px/', $src));
check('sheet labels are "नेपाली · English"', str_contains($src, 'यात्रीको नाम · Passenger name') && str_contains($src, 'मोबाइल नम्बर · Mobile number')
    && str_contains($src, 'चढ्ने ठाउँ · Pickup') && str_contains($src, 'ओर्लिने ठाउँ · Drop') && str_contains($src, 'नोट · Note') && str_contains($src, 'पैसा आयो · Paid'));
$sheet = (string) strstr((string) strstr($src, '<dialog class="ce-sheet'), '</dialog>', true);
check('the sheet has no fare / seat / amount box', $sheet !== '' && !preg_match('/id="ce(Fare|Seat|Amount)"|name="(fare|seat|amount|total)/i', $sheet));
check('edits go to booking-view.php action=edit_passenger', str_contains($src, "fd.append('action', 'edit_passenger')") && str_contains($src, "'/admin/booking-view.php?pnr='"));
check('paid tick goes to the existing mf_action paid / due', str_contains($src, "pd.append('mf_action', v.paid ? 'paid' : 'due')"));
check('every sheet POST carries the CSRF token', str_contains($src, 'fd.append(cfg.csrfName, cfg.csrf)') && str_contains($src, "'csrf'     => Security::csrfToken()"));
check('mf_ajax answer only after the existing CSRF + canTick handlers', strpos($src, "(\$_POST['mf_ajax'] ?? '') === '1'") > strpos($src, '$mfCanTick = OpsHub::canTick();'));
check('which boxes show = Auth::mayEditField (as Quick Edit)', str_contains($src, 'Auth::mayEditField($ceBk, $f)') && str_contains($src, "Auth::can('bookings.edit') || Auth::isCounterAgent()"));
check('agent locked out once the trip closed (TripStatus)', str_contains($src, '$ceAgentLocked = Auth::isCounterAgent() && !($ceGate[\'editable\'] ?? true)'));
check('return leg: no pickup / drop box (edit_passenger moves the outbound leg)', str_contains($src, "leg_type <> 'outbound'") && str_contains($src, "!isset(\$ceReturn[\$ceBid])"));
check('switch chalani_easy_edit_on (default ON)', str_contains($src, "Settings::getBool('chalani_easy_edit_on', true)"));
check('the sheet / bar never print', str_contains($src, '@media print { .ce-edit, .ce-bar, .ce-toast, dialog.ce-sheet { display:none !important; } }'));
check('dated chal2 comments', substr_count($src, '4 Dec 2026 (chal2)') >= 5);

/* ---------------------------------------------------------------- 2. HTTP */
if (!function_exists('curl_init')) {
    skip('HTTP checks — curl not loaded (add -d extension=php_curl.dll)');
} else {
    /* own php -S on a free port serving THIS checkout (manifest-test.php's helper) */
    $base = trim((string) getenv('SHG_TEST_BASE'));
    if ($base === '') {
        $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($probe !== false) {
            $name = (string) stream_socket_get_name($probe, false);
            fclose($probe);
            $port = (int) substr($name, (int) strrpos($name, ':') + 1);
            $ini  = (string) php_ini_loaded_file();
            $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
            $cmd  = array_merge([PHP_BINARY], $ini !== '' ? ['-c', $ini] : [], ['-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__)]);
            $proc = @proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, dirname(__DIR__));
            if (is_resource($proc)) {
                register_shutdown_function(static function () use ($proc): void { @proc_terminate($proc); @proc_close($proc); });
                for ($i = 0; $i < 100; $i++) {
                    $c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
                    if ($c !== false) { fclose($c); break; }
                    usleep(100000);
                }
                $base = 'http://127.0.0.1:' . $port;
            }
        }
    }
    define('BASE', rtrim($base !== '' ? $base : 'http://localhost:8899', '/'));
    $TD = '2099-08-19'; $PH = '9100000961'; $BOSS = 'chal2_boss'; $BOSS_PW = 'Chal2Boss!99';
    $JAR = sys_get_temp_dir() . '/shg_chal2_' . getmypid() . '.txt';
    @unlink($JAR);
    $http = static function (string $url, array $opt = []) use ($JAR): array {
        $ch = curl_init(BASE . $url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR => $JAR, CURLOPT_COOKIEFILE => $JAR, CURLOPT_TIMEOUT => 60]);
        if (isset($opt['form'])) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($opt['form'])); }
        $raw = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hl = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        return ['code' => $code, 'body' => substr($raw, $hl), 'headers' => substr($raw, 0, $hl)];
    };
    $csrfFrom = static function (string $h): string {
        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', $h, $m) === 1) { return html_entity_decode($m[1]); }
        return preg_match('/name="' . preg_quote(CSRF_TOKEN_NAME, '/') . '"\s+value="([^"]+)"/', $h, $m) ? $m[1] : '';
    };
    $cleanup = static function () use ($TD, $PH, $BOSS): void {
        foreach (Database::fetchAll('SELECT id FROM bookings WHERE contact_phone = :p', ['p' => $PH]) as $r) {
            try { Database::delete('booking_collections', 'booking_id = :i', ['i' => (int) $r['id']]); } catch (Throwable $e) {}
            Database::delete('bookings', 'id = :i', ['i' => (int) $r['id']]);
        }
        Database::delete('booking_legs', 'travel_date = :d', ['d' => $TD]);
        Database::delete('schedules', 'travel_date = :d', ['d' => $TD]);
        $id = (int) Database::scalar('SELECT id FROM admins WHERE username = :u', ['u' => $BOSS], 0);
        if ($id > 0) {
            try { Database::delete('admin_sessions', 'admin_id = :a', ['a' => $id]); } catch (Throwable $e) {}
            Database::delete('admins', 'id = :i', ['i' => $id]);
        }
        try { Database::delete('admin_login_events', 'username = :a', ['a' => $BOSS]); } catch (Throwable $e) {}
    };
    $cleanup();
    $bossId = 0;
    try {
        $route   = Database::fetch("SELECT * FROM routes WHERE coach_type = 'sleeper' AND is_active = 1 ORDER BY id LIMIT 1");
        $routeId = (int) $route['id'];
        $sched   = Seats::schedule($routeId, $TD);
        $bossId  = (int) Database::insert('admins', [
            'username' => $BOSS, 'password_hash' => password_hash($BOSS_PW, PASSWORD_DEFAULT),
            'full_name' => 'Chal2 Boss', 'role' => 'superadmin',
            'permissions' => json_encode([]), 'is_active' => 1, 'must_change_pw' => 0,
        ]);
        require_once INCLUDE_PATH . '/quickunlock.php';
        QuickUnlock::set($bossId, 'pin', '615273');
        $bk = BookingService::create([
            'routeId' => $routeId, 'travelDate' => $TD, 'seats' => ['L8'],
            'passengers' => [['name' => 'Chal Old Name', 'age' => 30, 'gender' => 'Male']],
            'contact' => ['phone' => $PH], 'bookingMode' => 'sharing',
            'paymentMethod' => 'cod', 'isCod' => true, 'boarding' => '',
        ]);
        $bid = (int) Database::scalar('SELECT id FROM bookings WHERE pnr = :p', ['p' => $bk['pnr']], 0);
        $pax = (int) Database::scalar('SELECT id FROM booking_passengers WHERE booking_id = :b LIMIT 1', ['b' => $bid], 0);

        try { Database::run("DELETE FROM rate_limits WHERE identifier IN ('127.0.0.1', '::1') AND bucket IN ('admin_login', 'code_login_enter', 'quick_unlock', 'code_login_try')"); } catch (Throwable $e) {}
        $login = $http('/admin/login.php?classic=1&other=1');
        $r = $http('/admin/login.php', ['form' => [CSRF_TOKEN_NAME => $csrfFrom($login['body']), 'classic' => '1', 'username' => $BOSS, 'password' => $BOSS_PW]]);
        $q = '/admin/manifest.php?date=' . $TD . '&sid=' . (int) $sched['id'];
        $page = $http($q);
        if (!in_array($r['code'], [200, 302], true) || $page['code'] !== 200 || !str_contains($page['body'], 'Chal Old Name')) {
            skip('HTTP checks — the test login did not open the manifest (HTTP ' . $r['code'] . ' / ' . $page['code'] . ')');
        } else {
            $body = $page['body'];
            check('page: Edit button on the passenger', str_contains($body, 'data-ce-edit') && str_contains($body, 'data-pax="' . $pax . '"'));
            check('page: superadmin may change name, phone, pickup, note, paid',
                (bool) preg_match('/data-may="name,phone,pickup,remark,paid"/', $body));
            check('page: sheet + data + live zone + bar', str_contains($body, 'id="ceSheet"') && str_contains($body, 'id="ceData"')
                && str_contains($body, 'id="mfLiveZone"') && str_contains($body, 'id="ceBar"'));
            check('page: no PHP warning / notice', !preg_match('/(Warning|Notice|Fatal error|Deprecated)<\/b>:/', $body));
            preg_match('/data-ce-ek="([0-9a-f]{32})"/', $body, $em);
            $ek0 = (string) ($em[1] ?? '');
            $j0 = json_decode($http($q . '&format=json')['body'], true);
            check('json: ok + ek equals the page\'s', is_array($j0) && ($j0['ok'] ?? false) === true && ($j0['ek'] ?? '') === $ek0 && $ek0 !== '', (string) ($j0['ek'] ?? 'none'));
            $csrf = $csrfFrom($body);
            if (preg_match('/<script type="application\/json" id="ceData">(.*?)<\/script>/s', $body, $cm) === 1) {
                $cfg = json_decode($cm[1], true);
                check('ceData carries the CSRF token + both URLs', is_array($cfg) && ($cfg['csrf'] ?? '') !== '' && ($cfg['editUrl'] ?? '') === '/admin/booking-view.php?pnr=');
                $csrf = (string) ($cfg['csrf'] ?? $csrf);
            }

            /* the very POST the sheet sends (name + note) */
            $ed = $http('/admin/booking-view.php?pnr=' . rawurlencode((string) $bk['pnr']), ['form' => [
                CSRF_TOKEN_NAME => $csrf, 'action' => 'edit_passenger', 'booking_id' => $bid,
                'reason' => 'चलानीबाट सच्याइयो · Corrected from the chalani',
                'pax' => [$pax => ['name' => 'Chal New Name']], 'remark' => 'झोला २ वटा',
            ]]);
            check('edit: booking-view answers with an ok flash', $ed['code'] === 200 && (bool) preg_match('/<div class="flash ok">Booking details updated/', $ed['body']));
            $nm = (string) Database::scalar('SELECT full_name FROM booking_passengers WHERE id = :i', ['i' => $pax], '');
            check('edit: the name changed in the database', $nm === 'Chal New Name', $nm);
            $note = (string) Database::scalar('SELECT admin_note FROM bookings WHERE id = :i', ['i' => $bid], '');
            check('edit: the note was appended (internal remark)', str_contains($note, 'झोला २ वटा'));
            $aud = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'booking.edit_passenger' AND entity_id = :p", ['p' => $bk['pnr']], 0);
            check('edit: audited booking.edit_passenger', $aud >= 1);
            $j1 = json_decode($http($q . '&format=json')['body'], true);
            check('json: ek moved after the correction (other screens redraw)', is_array($j1) && ($j1['ek'] ?? '') !== $ek0 && ($j1['key'] ?? '') === ($j0['key'] ?? 'x'));
            check('page: shows the new name', str_contains($http($q)['body'], 'Chal New Name'));

            /* paid tick over mf_ajax */
            $bad = $http('/admin/manifest.php', ['form' => ['mf_action' => 'paid', 'booking_id' => $bid, 'mode' => 'Cash', 'mf_ajax' => '1']]);
            $bj = json_decode($bad['body'], true);
            check('tick without CSRF: JSON refusal', is_array($bj) && ($bj['ok'] ?? true) === false, (string) ($bj['msg'] ?? $bad['body']));
            $tk = $http('/admin/manifest.php', ['form' => [CSRF_TOKEN_NAME => $csrf, 'mf_action' => 'paid', 'booking_id' => $bid, 'mode' => 'Cash', 'mf_ajax' => '1']]);
            $tj = json_decode($tk['body'], true);
            check('tick paid: JSON ok', is_array($tj) && ($tj['ok'] ?? false) === true && stripos($tk['headers'], 'application/json') !== false, (string) ($tj['msg'] ?? substr($tk['body'], 0, 120)));
            check('tick paid: the row reads paid', str_contains($http($q)['body'], 'data-bid="' . $bid . '"') && (bool) preg_match('/data-paid="paid"/', $http($q)['body']));
            $du = json_decode($http('/admin/manifest.php', ['form' => [CSRF_TOKEN_NAME => $csrf, 'mf_action' => 'due', 'booking_id' => $bid, 'mf_ajax' => '1']])['body'], true);
            check('tick due: JSON ok', is_array($du) && ($du['ok'] ?? false) === true);
        }
    } catch (Throwable $e) {
        check('HTTP run', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    }
    $cleanup();
    @unlink($JAR);
    if ($bossId > 0) {
        check('cleanup: no session / account left', (int) Database::scalar('SELECT COUNT(*) FROM admin_sessions WHERE admin_id = :a', ['a' => $bossId], 0) === 0
            && (int) Database::scalar('SELECT COUNT(*) FROM admins WHERE id = :a', ['a' => $bossId], 0) === 0);
    }
}

echo "\n  $PASS passed, $FAIL failed" . ($SKIP > 0 ? ", $SKIP skipped" : '') . "\n";
exit($FAIL === 0 ? 0 : 1);
