<?php
/**
 * =====================================================================
 *  cb1-p2-safety-test.php — /api/v2 Part 2 review fixes, no server needed (3 Dec 2026).
 *
 *    v2_p2_soft: a step AFTER the booking row exists never turns the answer
 *      into a 5xx (a 5xx drops the idempotency row and a retry would hit its
 *      own seats): it returns the value, or null + a log line on any fault;
 *      an ApiV2Error still goes through.
 *    POST /bookings: every step after BookingService::create runs through it.
 *    v2_p2_canSee: an agent is held to Auth::bookingScopeAdminId.
 *    POST /payments/{pnr}/upi-utr: a PDOException from CodPayClaim::submit is
 *      rethrown (500 INTERNAL), never PAY_NOT_OPEN with SQL text.
 *
 *  Reads code and calls a pure helper: no row is written, no setting changed.
 *
 *     php -c .claude/php-dev.ini -d extension=php_sodium.dll tests/cb1-p2-safety-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (!str_contains(strtolower((string) DB_NAME), 'test') || (defined('APP_ENV') && APP_ENV === 'production')) {
    echo "Refusing: this test runs only on a local *test* database outside production.\n";
    exit(1);
}

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 400) : '') . "\n"; }
}

require_once INCLUDE_PATH . '/apiv2.php';
require_once dirname(__DIR__) . '/api/v2/h/p2_booking.php';

echo "\n=== cb1 Part 2 review fixes (CLI) ===\n\n";

/* ---------------- v2_p2_soft ---------------- */
check('soft step: the value comes back', v2_p2_soft('t', 'SHG-TEST', static fn () => ['x' => 1]) === ['x' => 1]);
check('soft step: a RuntimeException -> null', v2_p2_soft('t', 'SHG-TEST', static function (): never { throw new RuntimeException('boom'); }) === null);
check('soft step: a PDOException -> null', v2_p2_soft('t', 'SHG-TEST', static function (): never { throw new PDOException('SQLSTATE[HY000] gone away'); }) === null);
check('soft step: a TypeError -> null', v2_p2_soft('t', 'SHG-TEST', static fn () => strlen([])) === null);
$passed = false;
try {
    v2_p2_soft('t', 'SHG-TEST', static function (): never { throw new ApiV2Error('NOT_FOUND', 404); });
} catch (ApiV2Error $e) {
    $passed = $e->errCode === 'NOT_FOUND';
}
check('soft step: an ApiV2Error still goes through', $passed);

/* ---------------- POST /bookings: nothing after create can 5xx ---------------- */
$src = (string) file_get_contents(dirname(__DIR__) . '/api/v2/h/p2_booking.php');
$fnStart = strpos($src, 'function v2_bookingCreate(');
$fnEnd = strpos($src, 'function v2_bookingGet(');
$body = $fnStart !== false && $fnEnd !== false ? substr($src, $fnStart, $fnEnd - $fnStart) : '';
$after = (string) substr($body, (int) strpos($body, '$pnr = (string) ($booking[\'pnr\'] ?? \'\');'));
check('bookingCreate found', $body !== '' && $after !== '' && str_contains($body, 'BookingService::create($request, null)'));
foreach (['Auth::rememberOwnPnr', 'CodOtp::stamp', 'AdminAlerts::onlineBooking', 'BookingService::findByPnr', 'Logger::audit', 'AgentWallet::agentCodeLabel', 'v2_p2_payState'] as $call) {
    $n = substr_count($after, $call);
    $line = '';
    foreach (explode("\n", $after) as $l) {
        if (str_contains($l, $call)) { $line = $l; break; }
    }
    // each call sits inside a v2_p2_soft(...) closure: on its own line or the line that opened the closure
    $pos = strpos($after, $call);
    $before = $pos !== false ? substr($after, max(0, $pos - 260), 260) : '';
    check("after create: $call runs inside v2_p2_soft", $n >= 1 && str_contains($before, 'v2_p2_soft('), trim($line));
}
check("the answer's 'pay' is the soft result", str_contains($after, "'pay' => \$pay,"));

/* ---------------- agent scope ---------------- */
$can = substr($src, (int) strpos($src, 'function v2_p2_canSee('), 900);
check('canSee: staff branch applies Auth::bookingScopeAdminId to sold_by_admin_id',
    preg_match('/bookingScopeAdminId\(\);\s*if \(\$scope !== null && \(int\) \(\$booking\[\'sold_by_admin_id\'\] \?\? 0\) !== \$scope\) \{\s*return false;/', $can) === 1);

/* ---------------- COD claim: PDOException rethrown ---------------- */
$pay = (string) file_get_contents(dirname(__DIR__) . '/api/v2/h/p2_pay.php');
check('upi-utr COD claim: catch (PDOException) { throw } before catch (RuntimeException)',
    preg_match('/CodPayClaim::submit\([^;]+\);\s*\} catch \(PDOException \$e\) \{\s*throw \$e;[^\n]*\n\s*\} catch \(RuntimeException \$e\)/', $pay) === 1);
// every engine try in the Part 2 handlers rethrows PDOException before its RuntimeException catch
foreach (['p2_booking.php' => $src, 'p2_pay.php' => $pay] as $file => $code) {
    preg_match_all('/\} catch \(RuntimeException \$e\)/', $code, $m, PREG_OFFSET_CAPTURE);
    $bad = 0;
    foreach ($m[0] as [$txt, $off]) {
        $prev = substr($code, max(0, $off - 400), 400);
        if (!str_contains($prev, 'catch (PDOException $e)')) { $bad++; }
    }
    check("$file: no RuntimeException catch without a PDOException catch before it", $bad === 0, "$bad unguarded");
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
