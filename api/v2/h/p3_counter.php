<?php
/**
 * =====================================================================
 *  Part 3 (ag1, 3 Dec 2026): the counter drawer in the staff app.
 *  Switch api_v2_agent_on, permission bookings.view (admin/shift.php's door).
 *
 *    GET  /counter/shift        my open shift + live expected cash, the note pad, recent shifts
 *    POST /counter/shift/open   CounterShift::open            (audit shift.open)
 *    POST /counter/shift/close  CounterShift::close           (audit shift.close) - signed count
 *    POST /counter/day-close    CounterShift::closeDay        (audit dayclose.save, by the service)
 *
 *  The same rules as admin/shift.php: own shift only unless an office login
 *  (dashboard.view); the closer signs by typing their name; a day close is
 *  own desk / own sales, today or yesterday, unless the office. The closing
 *  slip goes to the office numbers on WhatsApp only while counter_shift_notify
 *  is on - exactly as the page does. Nothing here changes a booking or a payment.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/p3_lib.php';
require_once INCLUDE_PATH . '/countershift.php';

function p3_shift_row(?array $r): ?array
{
    if ($r === null) {
        return null;
    }
    $num = static fn(string $k): ?float => isset($r[$k]) && $r[$k] !== null ? round((float) $r[$k], 2) : null;
    $den = null;
    if (!empty($r['denominations'])) {
        $d = json_decode((string) $r['denominations'], true);
        $den = is_array($d) ? $d : null;
    }
    $open = (int) ($r['is_open'] ?? 0) === 1;
    return [
        'id' => (int) $r['id'], 'admin_id' => (int) $r['admin_id'], 'open' => $open,
        'desk' => (string) ($r['counter_code'] ?? ''), 'currency' => CounterShift::currencyOf($r),
        'opened_at' => (string) ($r['opened_at'] ?? ''), 'closed_at' => $r['closed_at'] ?? null,
        'opening_cash' => $num('opening_cash'), 'cash_sales' => $num('cash_sales'), 'upi_sales' => $num('upi_sales'),
        'tickets' => isset($r['tickets']) ? (int) $r['tickets'] : null, 'seats' => isset($r['seats']) ? (int) $r['seats'] : null,
        'paid_out' => $num('cash_paid_out'), 'expected_cash' => $num('expected_cash'), 'counted_cash' => $num('counted_cash'),
        'variance' => $num('variance'), 'verdict' => $open || !isset($r['variance']) ? null : CounterShift::verdict((float) $r['variance']),
        'denominations' => $den, 'note' => (string) ($r['note'] ?? ''),
        'signed_name' => (string) ($r['signed_name'] ?? ''), 'handover_to' => (string) ($r['handover_to'] ?? ''),
    ];
}

function p3_is_office(): bool
{
    return Auth::can('dashboard.view') && Auth::bookingScopeAdminId() === null;
}

/** admin/shift.php's $toOffice: the slip to every office number; never fails the close. */
function p3_shift_slip(string $text): int
{
    if (!Settings::getBool('counter_shift_notify', true)) {
        return 0;
    }
    $sent = 0;
    try {
        require_once INCLUDE_PATH . '/officereport.php';
        $nums = OfficeReport::numbers();
        if ($nums === [] && ($one = Settings::getString('admin_whatsapp', Settings::officePhone())) !== '') {
            $nums = [$one];
        }
        foreach ($nums as $n) {
            try {
                if (Notify::whatsapp($n, $text, null, null, [], null, ['purpose' => 'shift_close']) === true) {
                    $sent++;
                }
            } catch (Throwable $e) {
                Logger::error('office slip not sent', ['e' => $e->getMessage(), 'purpose' => 'shift_close']);
            }
        }
    } catch (Throwable $e) {
        Logger::error('office slip not sent', ['e' => $e->getMessage()]);
    }
    return $sent;
}

function v2_counterShift(array $ctx): array
{
    $me = p3_me($ctx);
    $on = CounterShift::enabled();
    $shift = $on ? CounterShift::current($me) : null;
    $live = $shift !== null ? CounterShift::live($shift) : null;
    $cur = CounterShift::currencyOf($shift ?? ['currency' => CounterDesk::currency(CounterDesk::forAdmin($me)['code'])]);
    $dayOn = CounterShift::dayCloseOn() && CounterShift::dayCloseReady();
    $deskKey = CounterShift::dayKeyFor($me);
    $today = null;
    if ($dayOn) {
        $today = Database::fetch('SELECT * FROM counter_day_close WHERE day_key = :k', ['k' => CounterShift::dayKey(todayISO(), $deskKey)]);
    }
    return [
        'shift_on' => $on,
        'shift' => p3_shift_row($shift),
        'live' => $live === null ? null : [
            'cash' => round((float) $live['cash'], 2), 'upi' => round((float) $live['upi'], 2), 'tickets' => (int) $live['tickets'],
            'seats' => (int) $live['seats'], 'expenses' => round((float) $live['expenses'], 2), 'expected' => round((float) $live['expected'], 2),
        ],
        'currency' => $cur,
        'denominations' => CounterShift::denominationsFor($cur),
        'recent' => $on ? array_map('p3_shift_row', CounterShift::recent($me, 10)) : [],
        'day_close' => [
            'on' => $dayOn, 'desk_key' => $deskKey,
            'today' => $today === null ? null : [
                'expected_cash' => round((float) $today['expected_cash'], 2), 'counted_cash' => round((float) $today['counted_cash'], 2),
                'variance' => round((float) $today['variance'], 2), 'status' => (string) ($today['status'] ?? ''),
                'signed_name' => (string) $today['signed_name'], 'updated_at' => (string) ($today['updated_at'] ?? ''),
            ],
        ],
    ];
}

function v2_counterShiftOpen(array $ctx): array
{
    $me = p3_me($ctx);
    if (!CounterShift::enabled()) {
        ApiV2::fail('FEATURE_OFF', [], 'Shift and cash count is switched off.', 'शिफ्ट र नगद गन्ती बन्द छ।');
    }
    $in = ApiV2::body();
    $had = CounterShift::current($me);
    try {
        $s = CounterShift::open($me, p3_money(p3_in($in, 'opening_cash', 'openingCash')),
            Security::clean((string) (is_scalar($v = p3_in($in, 'note')) ? $v : ''), 255));
    } catch (PDOException $e) {
        throw $e;
    } catch (RuntimeException $e) {
        p3_refuse('REQUEST_REFUSED', $e);
    }
    if ($had === null) {
        Logger::audit('shift.open', 'counter_shift', (string) $s['id'], null, ['opening_cash' => $s['opening_cash'], 'door' => 'api.v2'], 'opened by admin #' . $me);
    }
    return ['already_open' => $had !== null, 'shift' => p3_shift_row($s)];
}

function v2_counterShiftClose(array $ctx): array
{
    $me = p3_me($ctx);
    if (!CounterShift::enabled()) {
        ApiV2::fail('FEATURE_OFF', [], 'Shift and cash count is switched off.', 'शिफ्ट र नगद गन्ती बन्द छ।');
    }
    $in = ApiV2::body();
    $sid = (int) (is_numeric($v = p3_in($in, 'shift_id')) ? $v : 0);
    if ($sid <= 0) {
        $cur = CounterShift::current($me);
        $sid = $cur !== null ? (int) $cur['id'] : 0;
    }
    $row = $sid > 0 ? Database::fetch('SELECT * FROM counter_shifts WHERE id = :i', ['i' => $sid]) : null;
    if ($row === null || ((int) $row['admin_id'] !== $me && !p3_is_office())) {
        ApiV2::fail('NOT_FOUND', ['shift_id' => 'No open shift of yours.']);
    }
    if ((int) ($row['is_open'] ?? 0) !== 1) {
        ApiV2::fail('CONFLICT', ['shift_id' => 'This shift is already closed.']);
    }
    $sign = trim(Security::clean((string) (is_scalar($v = p3_in($in, 'sign_name')) ? $v : ''), 120));
    if (mb_strlen($sign) < 3) {
        ApiV2::fail('VALIDATION', ['sign_name' => 'Type your full name to sign the count.'], '', 'गन्ती पुष्टि गर्न आफ्नो पूरा नाम लेख्नुहोस्।');
    }
    $denoms = [];
    $raw = p3_in($in, 'denominations');
    if ($raw !== null) {
        if (!is_array($raw)) {
            ApiV2::fail('VALIDATION', ['denominations' => 'An object of note => count, e.g. {"500": 3}.']);
        }
        $notes = CounterShift::denominationsFor(CounterShift::currencyOf($row));
        foreach ($raw as $d => $n) {
            if (!in_array((int) $d, $notes, true) || !is_numeric($n) || (int) $n < 0) {
                ApiV2::fail('VALIDATION', ['denominations' => 'Not a note of this drawer: ' . mb_substr((string) $d, 0, 8)]);
            }
            $denoms[(int) $d] = (int) $n;
        }
    }
    try {
        $closed = CounterShift::close($sid, $me, p3_money(p3_in($in, 'counted_cash')), p3_money(p3_in($in, 'paid_out')), $denoms,
            Security::clean((string) (is_scalar($v = p3_in($in, 'note')) ? $v : ''), 255), $sign,
            (string) (is_scalar($v = p3_in($in, 'handover_to')) ? $v : ''));
    } catch (PDOException $e) {
        throw $e;
    } catch (RuntimeException $e) {
        p3_refuse('REQUEST_REFUSED', $e);
    }
    Logger::audit('shift.close', 'counter_shift', (string) $sid, null, [
        'expected' => $closed['expected_cash'], 'counted' => $closed['counted_cash'], 'variance' => $closed['variance'],
        'paid_out' => $closed['cash_paid_out'], 'signed' => $sign, 'door' => 'api.v2',
    ], 'closed by admin #' . $me);
    $who = (string) (Database::scalar('SELECT full_name FROM admins WHERE id = :i', ['i' => (int) $closed['admin_id']], '') ?: ('#' . $closed['admin_id']));
    $sent = p3_shift_slip(CounterShift::summaryText($closed, $who));
    return ['shift' => p3_shift_row($closed), 'office_sent' => $sent];
}

function v2_counterDayClose(array $ctx): array
{
    $me = p3_me($ctx);
    if (!CounterShift::dayCloseOn() || !CounterShift::dayCloseReady()) {
        ApiV2::fail('FEATURE_OFF', [], 'Day close is switched off.', 'दिनको हिसाब बन्द छ।');
    }
    $in = ApiV2::body();
    $office = p3_is_office();
    $desk = $office ? (string) (is_scalar($v = p3_in($in, 'desk_key')) ? $v : CounterShift::dayKeyFor($me)) : CounterShift::dayKeyFor($me);
    $day = (string) (is_scalar($v = p3_in($in, 'day')) ? $v : todayISO());
    $npr = p3_in($in, 'counted_npr');
    try {
        $row = CounterShift::closeDay($me, $desk, $day, p3_money(p3_in($in, 'counted_cash')), p3_money(p3_in($in, 'expenses')),
            $npr !== null && $npr !== '' ? p3_money($npr) : null,
            (string) (is_scalar($v = p3_in($in, 'note')) ? $v : ''), (string) (is_scalar($v = p3_in($in, 'sign_name')) ? $v : ''), $office);
    } catch (PDOException $e) {
        throw $e;
    } catch (RuntimeException $e) {
        p3_refuse('REQUEST_REFUSED', $e);
    }
    $sent = 0;
    if (Settings::getBool('counter_shift_notify', true)) {
        require_once INCLUDE_PATH . '/counterbook.php';
        $label = (string) (CounterBook::line($day, (string) $row['desk_key'])['label'] ?? $row['desk_key']);
        $sent = p3_shift_slip(CounterShift::dayCloseText($row, $label !== '' ? $label : 'अनलाइन'));
    }
    return [
        'day_key' => (string) $row['day_key'], 'day' => (string) $row['business_date'], 'desk_key' => (string) $row['desk_key'],
        'currency' => (string) $row['currency'], 'expected_cash' => round((float) $row['expected_cash'], 2),
        'counted_cash' => round((float) $row['counted_cash'], 2), 'variance' => round((float) $row['variance'], 2),
        'status' => (string) ($row['status'] ?? ''), 'signed_name' => (string) $row['signed_name'], 'office_sent' => $sent,
    ];
}
