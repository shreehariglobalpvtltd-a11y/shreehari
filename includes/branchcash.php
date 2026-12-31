<?php
/**
 * includes/branchcash.php — BRANCH CASH: "दैनिक काउन्टर हिसाब · Daily counter account" (ops2, owner 30 Nov 2026).
 *
 * ops2 (owner 30 Nov): the owner liked the Drive "Counter Collection" app (counter-wise cash / online /
 * discount, expenses by kind, handover to head office, SHORT / MORE, Pending -> Verified -> Approved,
 * print and WhatsApp). It is rebuilt here, on what the system already knows. The Drive app itself is
 * NOT deployed: one shared key reads every counter, "Approved" can be forged without the PIN.
 *
 *   register  READ from the day book (CounterBook::line: tickets, pax, cash, online, discount, COD
 *             collected, COD pending) and frozen on counter_day_close at submit by
 *             CounterShift::closeDay() - the u10 day close this wraps. Nobody types a register figure.
 *   lines     counter_day_lines: each expense (diesel, toll, tea ...) and each handover to the office
 *             (cash / bank / UPI / Fonepay, to whom), typed as it happens, in the desk's own money,
 *             soft-deleted only. A BUS cost with its trip is written ONCE as a trip_expenses row
 *             (TripExpense::add, paid_from_desk = the desk) and linked here: the drawer and the bus
 *             P&L each count it exactly once.
 *   count     the cash in the drawer now. Should be left = opening float + register drawer - expenses
 *             - handed over; variance = counted - should be left (SHORT / MORE).
 *   check     the head office verifies, approves or returns (with a reason). The maker (closed_by) is
 *             never the checker; a counter or an agent never checks, whatever it holds; an approved
 *             day is read-only everywhere (closeDay refuses it too). Every step is audited.
 *
 * SCOPE: a counter / agent sees and writes ONLY its own line - CounterShift::dayKeyFor(), i.e. the desk
 * from CounterDesk::forAdmin(), else 'AG:<id>' - whatever counter_desk_isolation says, and writes only
 * today or yesterday. The office (mayCheck) may open any desk and any day up to today.
 *
 * OFFLINE: every line and every submit carries the phone's client_uuid (UNIQUE), so a resend after a
 * dropped connection is the same line / the same submit, never a second one.
 *
 * Never writes a booking, a payment or agent_ledger. Switch: branch_cash_on (default 1).
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once INCLUDE_PATH . '/counterbook.php';
require_once INCLUDE_PATH . '/countershift.php';
require_once INCLUDE_PATH . '/tripexpense.php';

/** ops2: a refusal the page can show as it is, with the HTTP status and a short machine reason. */
final class BranchCashError extends RuntimeException
{
    public function __construct(string $message, public readonly int $http = 422, public readonly string $why = '')
    {
        parent::__construct($message);
    }
}

final class BranchCash
{
    /**
     * Expense kinds, in button order: key => [icon, Nepali, English, TripExpense category | null, ask for the bus?].
     * The union of the Drive list, CounterShift::EXPENSE_CATEGORIES and TripExpense::CATEGORIES. A kind with a
     * TripExpense category becomes ONE trip_expenses row when a trip is picked; null = a desk cost only.
     */
    public const CATEGORIES = [
        'diesel'           => ['⛽', 'डिजेल', 'Diesel', 'diesel', true],
        'toll'             => ['🛣️', 'टोल', 'Toll', 'toll', true],
        'driver_allowance' => ['👨‍✈️', 'ड्राइभर भत्ता', 'Driver allowance', 'driver_allowance', true],
        'helper'           => ['🧑‍🔧', 'सहचालक / हेल्पर', 'Helper', 'staff_allowance', true],
        'parking'          => ['🅿️', 'पार्किङ', 'Parking', 'parking', true],
        'police'           => ['👮', 'चेकपोस्ट / प्रहरी', 'Checkpost / police', 'other', true],
        'border'           => ['🛂', 'बोर्डर', 'Border', 'border', true],
        'repair'           => ['🔧', 'मर्मत', 'Repair', 'repair', true],
        'food'             => ['🍛', 'खाना', 'Food', 'food', true],
        'commission'       => ['🤝', 'कमिसन', 'Commission', null, false],
        'office'           => ['🏢', 'अफिस खर्च', 'Office', null, false],
        'tea'              => ['☕', 'चिया नास्ता', 'Tea / snacks', null, false],
        'stationery'       => ['✏️', 'स्टेसनरी', 'Stationery', null, false],
        'cleaning'         => ['🧹', 'सरसफाइ', 'Cleaning', null, false],
        'refund'           => ['↩️', 'फिर्ता दिएको', 'Refund given', null, false],
        'transport'        => ['🛺', 'यातायात', 'Transport', null, false],
        'other'            => ['➕', 'अन्य', 'Other', null, false],
    ];

    /** TripExpense category -> ours, for a bus cost entered elsewhere with paid_from_desk set. */
    private const FROM_TRIP = ['diesel' => 'diesel', 'toll' => 'toll', 'driver_allowance' => 'driver_allowance',
        'staff_allowance' => 'helper', 'repair' => 'repair', 'parking' => 'parking', 'food' => 'food',
        'border' => 'border', 'other' => 'other'];

    /** How money went to the office: key => [icon, Nepali, English]. */
    public const HANDOVER = [
        'cash'    => ['💵', 'नगद हातमा', 'Cash in hand'],
        'bank'    => ['🏦', 'बैंकमा जम्मा', 'Bank deposit'],
        'upi'     => ['📲', 'UPI', 'UPI'],
        'fonepay' => ['🇳🇵', 'फोनपे / QR', 'Fonepay / QR'],
    ];

    /** status => [icon, Nepali, English]. 'none' and 'draft' are derived (no row), never stored. */
    public const STATUS = [
        'none'      => ['⚪', 'हिसाब छैन', 'No entry'],
        'draft'     => ['✍️', 'भर्दैछ', 'In progress'],
        'submitted' => ['📨', 'बुझायो', 'Submitted'],
        'verified'  => ['🔍', 'जाँचियो', 'Verified'],
        'approved'  => ['🔒', 'स्वीकृत', 'Approved'],
        'returned'  => ['↩️', 'फर्काइयो', 'Returned'],
    ];

    /** Typo guards per line, in INR (not a policy). */
    public const MAX_EXPENSE_INR  = 300000.0;
    public const MAX_HANDOVER_INR = 2500000.0;

    /** Most lines one offline batch may carry. */
    public const MAX_BATCH = 40;

    /** Seconds a submit waits for another submit of the same desk-day (tests shorten it). */
    public static int $lockWaitSec = 8;

    private static ?bool $ready = null;

    /** @var array<string,string> */
    private static array $labels = [];

    public static function flush(): void
    {
        self::$ready  = null;
        self::$labels = [];
    }

    public static function on(): bool
    {
        return Settings::getBool('branch_cash_on', true);
    }

    /** The ops2 migration ran (status columns + the lines table). */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                Database::query('SELECT status, version, client_uuid, handed_over, left_in_drawer, opening_cash FROM counter_day_close LIMIT 0');
                Database::query('SELECT id, amount_desk, trip_made FROM counter_day_lines LIMIT 0');
                self::$ready = true;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    private static function guard(): void
    {
        if (!self::ready()) {
            throw new BranchCashError('Not set up yet (database/upgrade-2026-11-30-ops2-branch-cash.sql).', 503, 'not_ready');
        }
        if (!self::on()) {
            throw new BranchCashError('दैनिक हिसाब बन्द छ · The day account is switched off (branch_cash_on).', 409, 'off');
        }
    }

    /* =================================================================
     *  Who may do what
     * ================================================================= */

    /**
     * Does this admins row hold the permission? (No session needed: the role's list with the
     * super-admin's matrix ticks, plus the person's own extra grants.)
     *
     * @param array<string,mixed> $admin
     */
    public static function hasPerm(array $admin, string $perm): bool
    {
        $role = (string) ($admin['role'] ?? '');
        if ($role === 'superadmin') {
            return true;
        }
        if ($role === '' || (array_key_exists('is_active', $admin) && (int) $admin['is_active'] !== 1)) {
            return false;
        }
        $extra = $admin['permissions'] ?? [];
        if (is_string($extra)) {
            $extra = json_decode($extra, true);
        }
        return in_array($perm, Auth::rolePermissions($role), true) || (is_array($extra) && in_array($perm, $extra, true));
    }

    /** Office roles that may check (branch_cash_check_roles); never a field role. @return list<string> */
    public static function checkRoles(): array
    {
        $out = [];
        foreach (explode(',', Settings::getString('branch_cash_check_roles', 'manager,accountant')) as $r) {
            $r = strtolower(trim($r));
            if ($r !== '' && !in_array($r, ['counter', 'agent', 'viewer', 'scanner', 'superadmin'], true)) {
                $out[] = $r;
            }
        }
        return $out;
    }

    /**
     * The head office's check: verify / approve / return. A super-admin; an office role from
     * branch_cash_check_roles holding payments.verify; or anyone given 'dayclose.approve'. Never a
     * counter or an agent - a counter holds payments.verify for its own customers' money, which is
     * exactly why that permission alone is not enough here.
     *
     * @param array<string,mixed>|null $admin
     */
    public static function mayCheck(?array $admin): bool
    {
        if ($admin === null || (int) ($admin['id'] ?? 0) <= 0) {
            return false;
        }
        $role = (string) ($admin['role'] ?? '');
        if ($role === 'superadmin') {
            return true;
        }
        if (in_array($role, ['counter', 'agent', 'viewer', 'scanner'], true)) {
            return false;
        }
        if (self::hasPerm($admin, 'dayclose.approve')) {
            return true;
        }
        return in_array($role, self::checkRoles(), true) && self::hasPerm($admin, 'payments.verify');
    }

    /** May open the head office board (read): a checker, or a non-field role with reports.view. */
    public static function mayViewBoard(?array $admin): bool
    {
        if ($admin === null) {
            return false;
        }
        if (self::mayCheck($admin)) {
            return true;
        }
        return !in_array((string) ($admin['role'] ?? ''), ['counter', 'agent'], true) && self::hasPerm($admin, 'reports.view');
    }

    /**
     * The book line this person works on: their own (desk, else 'AG:<id>') - always, for a counter,
     * whatever counter_desk_isolation says. The office may name another desk or seller.
     *
     * @param array<string,mixed> $admin
     */
    public static function deskFor(array $admin, ?string $asked = null): string
    {
        $own   = CounterShift::dayKeyFor((int) ($admin['id'] ?? 0));
        $asked = strtoupper(trim((string) $asked));
        if ($asked === '' || $asked === $own) {
            if ($own === '') {
                throw new BranchCashError('फेरि लगइन गर्नुहोस् · Sign in again.', 401, 'login');
            }
            return $own;
        }
        if (!self::mayCheck($admin)) {
            throw new BranchCashError('आफ्नै काउन्टरको हिसाब मात्र · Your own desk only.', 403, 'scope');
        }
        if (preg_match('/^(AG:\d{1,10}|[A-Z0-9_-]{1,16})$/', $asked) !== 1
            || (!str_starts_with($asked, 'AG:') && CounterDesk::get($asked) === null)) {
            throw new BranchCashError('यो काउन्टर भेटिएन · Unknown desk.', 404, 'desk');
        }
        return $asked;
    }

    /** May this person WRITE this day? The office: any day up to today; anyone else today or yesterday. */
    public static function mayWriteDay(array $admin, string $day): bool
    {
        if ($day > todayISO()) {
            return false;
        }
        return self::mayCheck($admin) || $day >= addDaysISO(todayISO(), -1);
    }

    /** A valid day up to today (reading); $write also applies mayWriteDay. */
    public static function dayFor(array $admin, string $day, bool $write): string
    {
        if (!Security::isValidDate($day)) {
            $day = todayISO();
        }
        if ($day > todayISO()) {
            throw new BranchCashError('आज वा अघिको दिन छान्नुहोस् · Pick a day up to today.', 422, 'day');
        }
        if ($write && !self::mayWriteDay($admin, $day)) {
            throw new BranchCashError('आज वा हिजोको मात्र · Only today or yesterday - ask the office for an older day.', 403, 'day');
        }
        return $day;
    }

    /* =================================================================
     *  Small helpers
     * ================================================================= */

    public static function currencyOf(string $key): string
    {
        return $key === '' || str_starts_with($key, 'AG:') ? 'INR' : CounterDesk::currency($key);
    }

    public static function rateOf(string $key): float
    {
        return self::currencyOf($key) === 'INR' ? 1.0 : CounterDesk::rate($key);
    }

    public static function label(string $key): string
    {
        if (isset(self::$labels[$key])) {
            return self::$labels[$key];
        }
        if ($key === '') {
            $l = 'अनलाइन · Online';
        } elseif (str_starts_with($key, 'AG:')) {
            $id = (int) substr($key, 3);
            $a  = Database::fetch('SELECT full_name, username FROM admins WHERE id = :i', ['i' => $id]);
            $n  = trim((string) ($a['full_name'] ?? '')) !== '' ? trim((string) $a['full_name']) : trim((string) ($a['username'] ?? ''));
            $l  = ($n !== '' ? $n : 'Staff #' . $id) . ' (' . $key . ')';
        } else {
            $l = CounterDesk::label($key);
        }
        return self::$labels[$key] = $l;
    }

    public static function fmt(float $amount, string $currency): string
    {
        return CounterDesk::format(round($amount, 2), $currency);
    }

    /** "मंसिर १४, २०८३" or '' when outside the BS table. */
    public static function bsLabel(string $day): string
    {
        try {
            require_once INCLUDE_PATH . '/bsdate.php';
            $b = BsDate::fromAd($day);
        } catch (Throwable $e) {
            $b = null;
        }
        if ($b === null) {
            return '';
        }
        $dev = static fn(int $n): string => strtr((string) $n, ['0' => '०', '1' => '१', '2' => '२', '3' => '३', '4' => '४',
            '5' => '५', '6' => '६', '7' => '७', '8' => '८', '9' => '९']);
        return BsDate::MONTH_NAMES[$b['m'] - 1] . ' ' . $dev((int) $b['d']) . ', ' . $dev((int) $b['y']);
    }

    /** A v4-shaped id from the phone, lower case; null when absent or malformed. */
    public static function uuid(mixed $v): ?string
    {
        $v = strtolower(trim((string) $v));
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $v) === 1 ? $v : null;
    }

    /** "1,250.50" / "1250" / " ₹ 300 " -> float; null for blank; refuses a negative or garbage. */
    public static function num(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            $f = (float) $v;
        } else {
            $s = trim(str_replace([',', ' ', '₹', 'रू'], '', (string) $v));
            if ($s === '') {
                return null;
            }
            if (preg_match('/^\d+(\.\d{1,2})?$/', $s) !== 1) {
                throw new BranchCashError('रकम मिलेन · Amount looks wrong.', 422, 'amount');
            }
            $f = (float) $s;
        }
        if (!is_finite($f) || $f < 0) {
            throw new BranchCashError('रकम ० वा बढी हुनुपर्छ · Amount must be zero or more.', 422, 'amount');
        }
        return round($f, 2);
    }

    /* =================================================================
     *  Read
     * ================================================================= */

    /** @return array<string,mixed>|null the close row with the names of who did what */
    public static function row(string $dayKey): ?array
    {
        return Database::fetch(
            'SELECT c.*, a.full_name AS maker_name, v.full_name AS verifier_name, p.full_name AS approver_name, r.full_name AS returner_name
               FROM counter_day_close c
               LEFT JOIN admins a ON a.id = c.closed_by
               LEFT JOIN admins v ON v.id = c.verified_by
               LEFT JOIN admins p ON p.id = c.approved_by
               LEFT JOIN admins r ON r.id = c.returned_by
              WHERE c.day_key = :k', ['k' => $dayKey]);
    }

    /** @return list<array<string,mixed>> the live (not deleted) lines of a day, oldest first */
    public static function lines(string $dayKey): array
    {
        return Database::fetchAll(
            'SELECT l.*, a.full_name AS by_name FROM counter_day_lines l LEFT JOIN admins a ON a.id = l.created_by
              WHERE l.day_key = :k AND l.deleted_at IS NULL ORDER BY l.id', ['k' => $dayKey]);
    }

    /** @return array{expense:float, handover:float, expenseInr:float, handoverInr:float, n:int} desk money + INR */
    public static function lineTotals(string $dayKey): array
    {
        $t = ['expense' => 0.0, 'handover' => 0.0, 'expenseInr' => 0.0, 'handoverInr' => 0.0, 'n' => 0];
        foreach (Database::fetchAll(
            'SELECT kind, COUNT(*) AS n, COALESCE(SUM(amount_desk), 0) AS d, COALESCE(SUM(amount_inr), 0) AS i
               FROM counter_day_lines WHERE day_key = :k AND deleted_at IS NULL GROUP BY kind', ['k' => $dayKey]) as $r) {
            $k = (string) $r['kind'] === 'handover' ? 'handover' : 'expense';
            $t[$k] = round((float) $r['d'], 2);
            $t[$k . 'Inr'] = round((float) $r['i'], 2);
            $t['n'] += (int) $r['n'];
        }
        return $t;
    }

    /**
     * Bus costs this desk's drawer paid that day (trip_expenses.paid_from_desk) that no live line
     * points at yet - entered elsewhere. They count once: shown and added to the expenses, and turned
     * into lines at submit.
     *
     * @return list<array<string,mixed>>
     */
    public static function orphanTripCosts(string $deskKey, string $day): array
    {
        $rows = TripExpense::paidFromDesk($deskKey, $day);
        if ($rows === []) {
            return [];
        }
        $ids    = implode(',', array_map(static fn(array $r): int => (int) $r['id'], $rows));   // ints only
        $linked = array_map('intval', array_column(Database::fetchAll(
            "SELECT trip_expense_id FROM counter_day_lines WHERE trip_expense_id IN ($ids) AND deleted_at IS NULL"), 'trip_expense_id'));
        return array_values(array_filter($rows, static fn(array $r): bool => !in_array((int) $r['id'], $linked, true)));
    }

    /** A trip_expenses row in this desk's money: [amount_desk, amount_inr, fx]. */
    private static function tripMoney(array $te, string $cur, float $rate): array
    {
        $inr = round((float) ($te['total'] ?? 0), 2);
        $tc  = strtoupper((string) ($te['currency'] ?? 'INR'));
        $amt = (float) ($te['amount'] ?? 0) > 0 ? (float) $te['amount'] : $inr;
        if ($cur === 'INR') {
            return [$inr, $inr, null];
        }
        return [$tc === $cur ? round($amt, 2) : (float) round($inr * $rate), $inr, $rate];
    }

    /** @return array<int,string> schedule id => "30 Nov 07:00 · Mehsana → Rupaidiha · GJ01AB1234" */
    private static function tripLabels(array $ids): array
    {
        $out = [];
        foreach (array_unique(array_filter(array_map('intval', $ids))) as $sid) {
            $t = TripExpense::trip($sid);
            if ($t !== null) {
                $out[$sid] = self::tripLabel($t);
            }
        }
        return $out;
    }

    private static function tripLabel(array $t): string
    {
        return date('j M', (int) strtotime((string) $t['travel_date'])) . ' ' . substr((string) ($t['dep_time'] ?? ''), 0, 5)
            . ' · ' . trim((string) $t['from_city']) . ' → ' . trim((string) $t['to_city'])
            . ((string) ($t['bus_label'] ?? '') !== '' ? ' · ' . $t['bus_label'] : '');
    }

    /**
     * The trips a bus cost may be filed on: yesterday, the day and the next day, where TripExpense lets
     * this person file (a counter: 3 days back to tomorrow). Empty when trip costs are off or not theirs.
     *
     * @return list<array<string,mixed>>
     */
    public static function tripChoices(array $admin, string $day): array
    {
        if (!TripExpense::on() || !TripExpense::hasSchema() || !TripExpense::mayEnter($admin)) {
            return [];
        }
        $out = [];
        foreach ([addDaysISO($day, -1), $day, addDaysISO($day, 1)] as $d) {
            if (!TripExpense::mayFileDate($admin, $d)) {
                continue;
            }
            try {
                foreach (TripExpense::tripsOn($d) as $t) {
                    $out[] = ['id' => (int) $t['id'], 'date' => $d, 'time' => substr((string) ($t['dep_time'] ?? ''), 0, 5),
                        'label' => self::tripLabel($t), 'cancelled' => (string) ($t['status'] ?? '') === 'cancelled'];
                }
            } catch (Throwable $e) {
                // the trips of a day are unreadable: bus costs stay desk costs
            }
        }
        return array_slice($out, 0, 40);
    }

    /** One line as the page shows it. @param array<int,string> $trips */
    public static function lineView(array $l, array $trips = []): array
    {
        $kind = (string) $l['kind'] === 'handover' ? 'handover' : 'expense';
        $cat  = (string) $l['category'];
        $def  = $kind === 'handover'
            ? (self::HANDOVER[(string) ($l['handover_method'] ?? '')] ?? self::HANDOVER['cash'])
            : (self::CATEGORIES[$cat] ?? self::CATEGORIES['other']);
        $sid  = (int) ($l['schedule_id'] ?? 0);
        return [
            'id'          => (int) $l['id'],
            'uuid'        => (string) ($l['client_uuid'] ?? ''),
            'kind'        => $kind,
            'category'    => $cat,
            'icon'        => $def[0],
            'ne'          => $def[1],
            'en'          => $def[2],
            'amount'      => round((float) $l['amount'], 2),
            'currency'    => (string) $l['currency'],
            'amountDesk'  => round((float) $l['amount_desk'], 2),
            'amountInr'   => round((float) $l['amount_inr'], 2),
            'method'      => (string) ($l['handover_method'] ?? ''),
            'to'          => (string) ($l['handover_to'] ?? ''),
            'scheduleId'  => $sid > 0 ? $sid : null,
            'trip'        => $sid > 0 ? ($trips[$sid] ?? ('#' . $sid)) : '',
            'tripExpense' => (int) ($l['trip_expense_id'] ?? 0) > 0 ? (int) $l['trip_expense_id'] : null,
            'tripMade'    => (int) ($l['trip_made'] ?? 0) === 1,
            'note'        => (string) ($l['note'] ?? ''),
            'at'          => substr((string) ($l['created_at'] ?? ''), 11, 5),
            'by'          => (string) ($l['by_name'] ?? ''),
        ];
    }

    /** submitted / verified / approved / returned from the row; draft (lines, no row) / none. */
    public static function statusOf(?array $row, int $linesN): string
    {
        if ($row !== null) {
            $s = (string) ($row['status'] ?? 'submitted');
            return in_array($s, ['submitted', 'verified', 'approved', 'returned'], true) ? $s : 'submitted';
        }
        return $linesN > 0 ? 'draft' : 'none';
    }

    /** A saved row's lines still add up to what was submitted (old shift.php closes have no lines: true). */
    public static function linesMatch(array $row): bool
    {
        if ((string) ($row['submitted_at'] ?? '') === '') {
            return true;
        }
        $t = self::lineTotals((string) $row['day_key']);
        return abs($t['expense'] - (float) $row['expenses']) < 0.01 && abs($t['handover'] - (float) ($row['handed_over'] ?? 0)) < 0.01;
    }

    /**
     * Everything the counter page / the API shows for one line and day. 'figures' are the frozen
     * row once the office has verified / approved it, else the live register (what a submit would
     * freeze) beside the live lines.
     *
     * @param array<string,mixed> $admin
     * @return array<string,mixed>
     */
    public static function state(array $admin, string $day, ?string $desk = null): array
    {
        if (!self::ready()) {
            throw new BranchCashError('Not set up yet (database/upgrade-2026-11-30-ops2-branch-cash.sql).', 503, 'not_ready');
        }
        $day    = self::dayFor($admin, $day, false);
        $key    = self::deskFor($admin, $desk);
        $dayKey = CounterShift::dayKey($day, $key);
        $cur    = self::currencyOf($key);
        $rate   = self::rateOf($key);
        $book   = CounterBook::line($day, $key);
        $row    = self::row($dayKey);
        $raw    = self::lines($dayKey);
        $orph   = self::orphanTripCosts($key, $day);
        $status = self::statusOf($row, count($raw));
        $write  = self::on() && self::mayWriteDay($admin, $day);
        $edit   = $write && ($row === null || in_array($status, ['submitted', 'returned'], true));

        $trips = self::tripLabels(array_merge(array_column($raw, 'schedule_id'), array_column($orph, 'schedule_id')));
        $lines = array_map(static fn(array $l): array => self::lineView($l, $trips), $raw);
        $exp = 0.0; $hand = 0.0;
        foreach ($lines as $l) {
            if ($l['kind'] === 'handover') { $hand += $l['amountDesk']; } else { $exp += $l['amountDesk']; }
        }
        $tripCosts = [];
        foreach ($orph as $te) {
            [$d, $i] = self::tripMoney($te, $cur, $rate);
            $cat = self::FROM_TRIP[TripExpense::categoryOf($te)] ?? 'other';
            $c   = self::CATEGORIES[$cat];
            $sid = (int) ($te['schedule_id'] ?? 0);
            $tripCosts[] = ['tripExpense' => (int) $te['id'], 'category' => $cat, 'icon' => $c[0], 'ne' => $c[1], 'en' => $c[2],
                'amountDesk' => $d, 'amountInr' => $i, 'trip' => $sid > 0 ? ($trips[$sid] ?? '') : '', 'note' => (string) ($te['note'] ?? '')];
            $exp += $d;
        }
        $exp  = round($exp, 2);
        $hand = round($hand, 2);

        $frozen = $row !== null && !$edit;
        $drawerLive = CounterShift::dayDrawer($book);
        if ($frozen) {
            $drawer  = round((float) $row['expected_cash'] + (float) $row['expenses'], 2);
            $opening = round((float) $row['opening_cash'], 2);
            $fx = ['tickets' => (int) $row['tickets'], 'pax' => (int) $row['pax'], 'cash' => (float) $row['cash_inr'],
                'online' => (float) $row['online_inr'], 'discount' => (float) $row['discount_inr'], 'cod' => (float) $row['cod_collected_inr'],
                'pending' => (float) $row['pending_inr'], 'pendingN' => null, 'takenNpr' => (float) $row['npr_register'],
                'drawer' => $drawer, 'expenses' => (float) $row['expenses'], 'handed' => (float) $row['handed_over'], 'opening' => $opening,
                'expected' => (float) $row['expected_cash'],
                'left' => $row['left_in_drawer'] !== null ? (float) $row['left_in_drawer'] : round($opening + (float) $row['expected_cash'] - (float) $row['handed_over'], 2),
                'counted' => (float) $row['counted_cash'], 'variance' => (float) $row['variance']];
        } else {
            $opening = $row !== null ? round((float) $row['opening_cash'], 2) : 0.0;
            $fx = ['tickets' => (int) $book['tickets'], 'pax' => (int) $book['pax'], 'cash' => round((float) $book['cash'], 2),
                'online' => round((float) $book['online'], 2), 'discount' => round((float) ($book['discount'] ?? 0), 2),
                'cod' => round((float) ($book['cod'] ?? 0), 2), 'pending' => round((float) $book['pending'], 2), 'pendingN' => (int) $book['pendingN'],
                'takenNpr' => round((float) $book['takenNpr'], 2), 'drawer' => round($drawerLive, 2), 'expenses' => $exp, 'handed' => $hand,
                'opening' => $opening, 'expected' => round($drawerLive - $exp, 2), 'left' => round($opening + $drawerLive - $exp - $hand, 2),
                'counted' => $row !== null ? (float) $row['counted_cash'] : null, 'variance' => null];
        }

        $prev = null;
        try {
            $prev = Database::fetch('SELECT business_date, counted_cash, currency FROM counter_day_close
                                      WHERE desk_key = :k AND business_date < :d AND business_date >= :f
                                      ORDER BY business_date DESC LIMIT 1', ['k' => $key, 'd' => $day, 'f' => addDaysISO($day, -7)]);
        } catch (Throwable $e) {
            $prev = null;
        }

        $out = [
            'day'       => $day,
            'bs'        => self::bsLabel($day),
            'desk'      => $key,
            'dayKey'    => $dayKey,
            'label'     => self::label($key),
            'kind'      => str_starts_with($key, 'AG:') ? 'seller' : 'desk',
            'currency'  => $cur,
            'symbol'    => CounterDesk::SYMBOL[$cur] ?? $cur,
            'rate'      => $rate,
            'notes'     => CounterShift::denominationsFor($cur),
            'status'    => $status,
            'statusNe'  => self::STATUS[$status][1],
            'statusEn'  => self::STATUS[$status][2],
            'editable'  => $edit,
            'frozen'    => $frozen,
            'version'   => $row !== null ? (int) $row['version'] : 0,
            'figures'   => $fx,
            'registerMoved' => $row !== null && abs($drawerLive - ((float) $row['expected_cash'] + (float) $row['expenses'])) > 0.009,
            'drawerNow' => round($drawerLive, 2),
            'linesChanged' => $row !== null && !self::linesMatch($row),
            'lines'     => $lines,
            'tripCosts' => $tripCosts,
            'row'       => $row === null ? null : [
                'counted' => (float) $row['counted_cash'], 'countedNpr' => $row['counted_npr'] !== null ? (float) $row['counted_npr'] : null,
                'variance' => (float) $row['variance'], 'verdict' => CounterShift::verdict((float) $row['variance']),
                'signed' => (string) ($row['signed_name'] ?? ''), 'note' => (string) ($row['note'] ?? ''), 'opening' => (float) $row['opening_cash'],
                'denoms' => json_decode((string) ($row['denominations'] ?? ''), true) ?: [],
                'maker' => (int) ($row['closed_by'] ?? 0), 'makerName' => (string) ($row['maker_name'] ?? ''),
                'submittedAt' => (string) ($row['submitted_at'] ?? $row['updated_at'] ?? ''),
                'verifiedBy' => (string) ($row['verifier_name'] ?? ''), 'verifiedAt' => (string) ($row['verified_at'] ?? ''),
                'approvedBy' => (string) ($row['approver_name'] ?? ''), 'approvedAt' => (string) ($row['approved_at'] ?? ''),
                'returnedBy' => (string) ($row['returner_name'] ?? ''), 'returnedAt' => (string) ($row['returned_at'] ?? ''),
                'returnReason' => (string) ($row['return_reason'] ?? ''),
            ],
            'lastCount' => $prev === null ? null : ['day' => (string) $prev['business_date'], 'counted' => (float) $prev['counted_cash']],
            'trips'     => $edit ? self::tripChoices($admin, $day) : [],
            'mayCheck'  => self::mayCheck($admin),
            'tolerance' => max(0.0, Settings::getFloat('counter_shift_tolerance', 0.0)),
        ];
        $out['share'] = self::shareText($out);
        return $out;
    }

    /** The spec's name for state(): register (read-only) + lines + the saved row of one line and day. */
    public static function prefill(array $admin, string $day, ?string $desk = null): array
    {
        return self::state($admin, $day, $desk);
    }

    /* =================================================================
     *  Lines
     * ================================================================= */

    /** Lock the day's row; refuse a checked (verified / approved) day. @return array<string,mixed>|null */
    private static function lockEditable(string $dayKey): ?array
    {
        $row = Database::fetchForUpdate('SELECT * FROM counter_day_close WHERE day_key = :k', ['k' => $dayKey])[0] ?? null;
        if ($row !== null && in_array((string) $row['status'], ['verified', 'approved'], true)) {
            throw new BranchCashError('अफिसले जाँचिसकेको हिसाब बदल्न मिल्दैन · The office has already checked this day - it is read-only.', 409, 'readonly');
        }
        return $row;
    }

    /**
     * Add one expense or handover line. A repeated client_uuid returns the line already saved.
     *
     * @param array<string,mixed> $admin
     * @param array<string,mixed> $in kind, category | method, amount, schedule_id?, to?, to_admin_id?, note?, client_uuid?, currency?
     * @return array<string,mixed> lineView + 'duplicate'
     */
    public static function addLine(array $admin, string $day, ?string $desk, array $in): array
    {
        self::guard();
        $by     = (int) ($admin['id'] ?? 0);
        $day    = self::dayFor($admin, $day, true);
        $key    = self::deskFor($admin, $desk);
        $dayKey = CounterShift::dayKey($day, $key);
        $uuid   = self::uuid($in['client_uuid'] ?? '');
        if ($uuid !== null) {
            $have = Database::fetch('SELECT * FROM counter_day_lines WHERE client_uuid = :u', ['u' => $uuid]);
            if ($have !== null) {
                if ((string) $have['day_key'] !== $dayKey) {
                    throw new BranchCashError('यो लाइन अर्को दिनको हो · This line belongs to another day.', 409, 'uuid');
                }
                return self::lineView($have) + ['duplicate' => true];
            }
        }

        $kind = (string) ($in['kind'] ?? '');
        if (!in_array($kind, ['expense', 'handover'], true)) {
            throw new BranchCashError('खर्च वा बुझाएको छान्नुहोस् · Pick an expense or a handover.', 422, 'kind');
        }
        $cat = $kind === 'handover' ? 'handover' : (string) ($in['category'] ?? '');
        $method = $kind === 'handover' ? strtolower((string) ($in['method'] ?? 'cash')) : null;
        if ($kind === 'expense' && !isset(self::CATEGORIES[$cat])) {
            throw new BranchCashError('खर्चको किसिम छान्नुहोस् · Pick the kind of expense.', 422, 'category');
        }
        if ($kind === 'handover' && !isset(self::HANDOVER[$method])) {
            throw new BranchCashError('कसरी बुझाउनुभयो छान्नुहोस् · Pick how the money was handed over.', 422, 'method');
        }
        $amount = self::num($in['amount'] ?? null);
        if ($amount === null || $amount <= 0) {
            throw new BranchCashError('रकम ० भन्दा बढी लेख्नुहोस् · Enter an amount above 0.', 422, 'amount');
        }
        $cur  = self::currencyOf($key);
        $want = strtoupper(trim((string) ($in['currency'] ?? '')));
        if ($want !== '' && $want !== $cur) {
            throw new BranchCashError('यो काउन्टरको हिसाब ' . $cur . ' मा हुन्छ · This desk counts in ' . $cur . '.', 422, 'currency');
        }
        $rate = self::rateOf($key);
        $inr  = $cur === 'INR' ? $amount : round($amount / max(0.0001, $rate), 2);
        if ($inr > ($kind === 'handover' ? self::MAX_HANDOVER_INR : self::MAX_EXPENSE_INR)) {
            throw new BranchCashError('रकम धेरै ठूलो भयो · Amount too large for one line - check the zeros.', 422, 'amount');
        }
        $note = mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($in['note'] ?? ''))) ?? ''), 0, 200);
        $to   = $kind === 'handover' ? mb_substr(trim(Security::clean((string) ($in['to'] ?? ''), 120)), 0, 120) : '';
        $toId = $kind === 'handover' ? max(0, (int) ($in['to_admin_id'] ?? 0)) : 0;
        if ($toId > 0) {
            $toRow = Database::fetch('SELECT id, full_name FROM admins WHERE id = :i AND is_active = 1', ['i' => $toId]);
            if ($toRow === null) {
                $toId = 0;
            } elseif ($to === '') {
                $to = mb_substr((string) $toRow['full_name'], 0, 120);
            }
        }
        if ($kind === 'handover' && $method === 'cash' && $to === '') {
            throw new BranchCashError('कसलाई दिनुभयो लेख्नुहोस् · Write who took the cash.', 422, 'to');
        }
        $sid = $kind === 'expense' ? max(0, (int) ($in['schedule_id'] ?? 0)) : 0;
        if ($sid > 0 && self::CATEGORIES[$cat][3] === null) {
            $sid = 0;   // a desk-only kind (tea, stationery ...) never goes on a bus
        }

        try {
            return self::insertLine($admin, $by, $day, $key, $dayKey, $uuid, $kind, $cat, $method, $amount, $cur, $rate, $inr, $note, $to, $toId, $sid);
        } catch (PDOException $e) {
            /* the same line arriving twice at the same moment (a resend racing the first): the UNIQUE
               client_uuid stops the second - answer it with the line the first one saved */
            $have = $uuid !== null && (string) $e->getCode() === '23000'
                ? Database::fetch('SELECT * FROM counter_day_lines WHERE client_uuid = :u', ['u' => $uuid]) : null;
            if ($have === null) {
                throw $e;
            }
            return self::lineView($have) + ['duplicate' => true];
        }
    }

    /** addLine()'s write: one transaction, the trip_expenses row (a bus cost) and the line together. */
    private static function insertLine(array $admin, int $by, string $day, string $key, string $dayKey, ?string $uuid, string $kind, string $cat,
                                       ?string $method, float $amount, string $cur, float $rate, float $inr, string $note, string $to, int $toId, int $sid): array
    {
        return Database::transaction(static function () use ($admin, $by, $day, $key, $dayKey, $uuid, $kind, $cat, $method, $amount, $cur, $rate, $inr, $note, $to, $toId, $sid): array {
            self::lockEditable($dayKey);
            $tripId = null;
            $bus    = null;
            if ($sid > 0) {
                /* ONE trip_expenses row: the bus P&L counts it there, the drawer counts this line */
                if (!TripExpense::on() || !TripExpense::hasSchema() || !TripExpense::mayEnter($admin)) {
                    throw new BranchCashError('बसको खर्च लेख्ने अनुमति छैन · You may not file bus costs - leave the bus empty.', 403, 'trip');
                }
                $tnote = mb_substr(trim(($cat === 'police' ? '👮 चेकपोस्ट / प्रहरी · ' : '') . '[desk ' . $key . '] ' . $note), 0, 200);
                try {
                    $tripId = TripExpense::add($admin, $sid, (string) self::CATEGORIES[$cat][3], $amount, $cur, null, $tnote);
                } catch (BranchCashError $e) {
                    throw $e;
                } catch (RuntimeException $e) {
                    throw new BranchCashError($e->getMessage(), 422, 'trip');
                }
                TripExpense::setPaidFromDesk($tripId, $key);
                $bus = TripExpense::trip($sid)['bus'] ?? null;
            }
            $row = [
                'day_key'              => $dayKey,
                'business_date'        => $day,
                'desk_key'             => $key,
                'kind'                 => $kind,
                'category'             => $cat,
                'amount'               => $amount,
                'currency'             => $cur,
                'fx_rate'              => $cur === 'INR' ? null : $rate,
                'amount_inr'           => $inr,
                'amount_desk'          => $amount,
                'schedule_id'          => $sid > 0 ? $sid : null,
                'bus_id'               => $bus !== null && (int) $bus > 0 ? (int) $bus : null,
                'trip_expense_id'      => $tripId,
                'trip_made'            => $tripId !== null ? 1 : 0,
                'handover_method'      => $method,
                'handover_to'          => $to !== '' ? $to : null,
                'handover_to_admin_id' => $toId > 0 ? $toId : null,
                'note'                 => $note !== '' ? $note : null,
                'client_uuid'          => $uuid,
                'created_by'           => $by > 0 ? $by : null,
                'created_at'           => date('Y-m-d H:i:s'),
            ];
            $id = Database::insert('counter_day_lines', $row);
            Logger::audit('dayclose.line_add', 'counter_day_lines', (string) $id, null, $row,
                'Day account line ' . $kind . ' ' . $cat . ' ' . $cur . ' ' . $amount . ' for ' . $dayKey . ($tripId !== null ? ' (trip expense #' . $tripId . ')' : ''));
            $saved = Database::fetch('SELECT l.*, a.full_name AS by_name FROM counter_day_lines l LEFT JOIN admins a ON a.id = l.created_by WHERE l.id = :i', ['i' => $id]);
            return self::lineView($saved ?? ($row + ['id' => $id]), self::tripLabels([$sid])) + ['duplicate' => false];
        });
    }

    /**
     * Take back a line (soft delete). A bus cost this line wrote is removed from the trip too
     * (TripExpense::remove - its own rule: a counter its own row the same day, the office any);
     * a cost entered elsewhere only loses its paid_from_desk mark. Removing a removed line is a no-op.
     *
     * @return array{dayKey:string, day:string, desk:string}
     */
    public static function removeLine(array $admin, int $lineId): array
    {
        self::guard();
        $line = $lineId > 0 ? Database::fetch('SELECT * FROM counter_day_lines WHERE id = :i', ['i' => $lineId]) : null;
        $own  = CounterShift::dayKeyFor((int) ($admin['id'] ?? 0));
        if ($line === null || (!self::mayCheck($admin) && (string) $line['desk_key'] !== $own)) {
            throw new BranchCashError('यो लाइन भेटिएन · Line not found.', 404, 'not_found');   // never "exists but not yours"
        }
        $out = ['dayKey' => (string) $line['day_key'], 'day' => (string) $line['business_date'], 'desk' => (string) $line['desk_key']];
        if ($line['deleted_at'] !== null) {
            return $out;
        }
        self::dayFor($admin, (string) $line['business_date'], true);
        $by = (int) ($admin['id'] ?? 0);
        Database::transaction(static function () use ($admin, $by, $lineId): void {
            $l = Database::fetchForUpdate('SELECT * FROM counter_day_lines WHERE id = :i', ['i' => $lineId])[0] ?? null;
            if ($l === null || $l['deleted_at'] !== null) {
                return;
            }
            self::lockEditable((string) $l['day_key']);
            $te = (int) ($l['trip_expense_id'] ?? 0);
            if ($te > 0) {
                if ((int) $l['trip_made'] === 1) {
                    $teRow = TripExpense::row($te);
                    if ($teRow !== null && !TripExpense::mayChange($admin, $teRow)) {
                        throw new BranchCashError('यो बस खर्च अफिसले मात्र हटाउँछ · Only the office can remove this bus cost now.', 403, 'trip');
                    }
                    TripExpense::remove($admin, $te, true);
                } else {
                    TripExpense::setPaidFromDesk($te, null);
                }
            }
            Database::update('counter_day_lines', ['deleted_at' => date('Y-m-d H:i:s'), 'deleted_by' => $by > 0 ? $by : null], 'id = :i', ['i' => $lineId]);
            Logger::audit('dayclose.line_remove', 'counter_day_lines', (string) $lineId, $l, null,
                'Day account line removed by admin #' . $by . ($te > 0 ? ' (trip expense #' . $te . ((int) $l['trip_made'] === 1 ? ' removed)' : ' unmarked)') : ''));
        });
        return $out;
    }

    /**
     * The phone's offline draft in one go: new lines (each with its client_uuid) and removed line ids.
     * Each item stands alone - one refusal does not stop the others.
     *
     * @param list<mixed> $adds
     * @param list<mixed> $removes
     * @return array{added: list<array<string,mixed>>, removed: list<array<string,mixed>>}
     */
    public static function save(array $admin, string $day, ?string $desk, array $adds, array $removes): array
    {
        self::guard();
        $out = ['added' => [], 'removed' => []];
        foreach (array_slice(array_values($adds), 0, self::MAX_BATCH) as $in) {
            $u = is_array($in) ? (string) ($in['client_uuid'] ?? '') : '';
            try {
                if (!is_array($in)) {
                    throw new BranchCashError('Bad line.', 422, 'bad');
                }
                $l = self::addLine($admin, $day, $desk, $in);
                $out['added'][] = ['uuid' => $u, 'ok' => true, 'id' => $l['id'], 'duplicate' => $l['duplicate']];
            } catch (BranchCashError $e) {
                $out['added'][] = ['uuid' => $u, 'ok' => false, 'error' => $e->getMessage(), 'why' => $e->why];
            } catch (RuntimeException $e) {
                $out['added'][] = ['uuid' => $u, 'ok' => false, 'error' => $e->getMessage(), 'why' => 'rule'];
            }
        }
        foreach (array_slice(array_values($removes), 0, self::MAX_BATCH) as $id) {
            try {
                self::removeLine($admin, (int) $id);
                $out['removed'][] = ['id' => (int) $id, 'ok' => true];
            } catch (BranchCashError $e) {
                $out['removed'][] = ['id' => (int) $id, 'ok' => false, 'error' => $e->getMessage(), 'why' => $e->why];
            } catch (RuntimeException $e) {
                $out['removed'][] = ['id' => (int) $id, 'ok' => false, 'error' => $e->getMessage(), 'why' => 'rule'];
            }
        }
        return $out;
    }

    /* =================================================================
     *  Submit (the counter) and check (the head office)
     * ================================================================= */

    /**
     * File the day: the register frozen by CounterShift::closeDay(), the lines' totals, the count.
     * Idempotent on client_uuid: the same submit sent twice is answered with the saved row.
     *
     * @param array<string,mixed> $in client_uuid, base_version, counted, counted_npr?, opening?, denoms?, note?, signed
     * @return array{row: array<string,mixed>, duplicate: bool}
     */
    public static function submit(array $admin, string $day, ?string $desk, array $in): array
    {
        self::guard();
        $by     = (int) ($admin['id'] ?? 0);
        $day    = self::dayFor($admin, $day, true);
        $key    = self::deskFor($admin, $desk);
        $dayKey = CounterShift::dayKey($day, $key);
        $uuid   = self::uuid($in['client_uuid'] ?? '');
        if ($uuid !== null) {
            $dup = Database::fetch('SELECT day_key FROM counter_day_close WHERE client_uuid = :u', ['u' => $uuid]);
            if ($dup !== null) {
                if ((string) $dup['day_key'] !== $dayKey) {
                    throw new BranchCashError('यो पठाइ अर्को दिनको हो · This submit belongs to another day.', 409, 'uuid');
                }
                return ['row' => self::row($dayKey) ?? [], 'duplicate' => true];
            }
        }
        $cur    = self::currencyOf($key);
        $denoms = [];
        foreach ((array) ($in['denoms'] ?? []) as $d => $n) {
            $n = (int) $n;
            if ($n !== 0) {
                $denoms[(int) $d] = $n;
            }
        }
        $counted = self::num($in['counted'] ?? null);
        if ($denoms !== []) {
            $counted = CounterShift::sumDenominations($denoms, $cur);   // the pad IS the count
        }
        if ($counted === null) {
            throw new BranchCashError('दराजमा भएको नगद लेख्नुहोस् · Type the cash in the drawer now.', 422, 'counted');
        }
        $countedNpr = $cur === 'INR' ? self::num($in['counted_npr'] ?? null) : null;
        $opening    = self::num($in['opening'] ?? null) ?? 0.0;
        if ($opening > 10000000 || $counted > 100000000) {
            throw new BranchCashError('रकम धेरै ठूलो भयो · Amount too large - check the zeros.', 422, 'amount');
        }
        $note   = (string) ($in['note'] ?? '');
        $signed = (string) ($in['signed'] ?? '');
        $base   = isset($in['base_version']) && $in['base_version'] !== '' && $in['base_version'] !== null ? (int) $in['base_version'] : null;
        $office = self::mayCheck($admin);

        /* one submit per desk-day at a time: before its first submit a day has no row to lock, and two
           phones submitting together must not both adopt the same outside bus cost */
        $lock = 'shg_dayclose_' . md5($dayKey);
        if ((int) Database::scalar('SELECT GET_LOCK(:n, :w)', ['n' => $lock, 'w' => max(0, min(30, self::$lockWaitSec))], 0) !== 1) {
            throw new BranchCashError('अर्को पठाइ चलिरहेको छ, एकछिन पछि · Another submit of this day is running - it is tried again.', 503, 'busy');
        }
        try {
            $saved = self::writeSubmit($admin, $by, $day, $key, $dayKey, $uuid, $cur, $denoms, $counted, $countedNpr, $opening, $note, $signed, $base, $office);
        } catch (PDOException $e) {
            /* the same submit racing its own resend: the UNIQUE client_uuid stopped the second one */
            if ($uuid === null || (string) $e->getCode() !== '23000'
                || ($dup = Database::fetch('SELECT day_key FROM counter_day_close WHERE client_uuid = :u', ['u' => $uuid])) === null
                || (string) $dup['day_key'] !== $dayKey) {
                throw $e;
            }
            return ['row' => self::row($dayKey) ?? [], 'duplicate' => true];
        } finally {
            Database::scalar('SELECT RELEASE_LOCK(:n)', ['n' => $lock]);
        }
        self::alertSubmitted($saved, $by);
        self::waHook('submit', $saved, $by);   // acct1 (owner 1 Dec): office WhatsApp + the filer's receipt
        return ['row' => $saved, 'duplicate' => false];
    }

    /** submit()'s write: lock, adopt outside bus costs, closeDay, the ops2 columns, audit - one transaction. */
    private static function writeSubmit(array $admin, int $by, string $day, string $key, string $dayKey, ?string $uuid, string $cur, array $denoms,
                                        float $counted, ?float $countedNpr, float $opening, string $note, string $signed, ?int $base, bool $office): array
    {
        return Database::transaction(static function () use ($admin, $by, $day, $key, $dayKey, $uuid, $cur, $denoms, $counted, $countedNpr, $opening, $note, $signed, $base, $office): array {
            $before = self::lockEditable($dayKey);
            if ($base !== null && (int) ($before['version'] ?? 0) !== $base) {
                throw new BranchCashError('यो हिसाब अरू ठाउँबाट बदलियो - पेज फेरि खोल्नुहोस् · This day changed elsewhere - reload and check.', 409, 'stale');
            }
            self::adoptTripCosts($by, $day, $key, $dayKey, $cur);
            $t = self::lineTotals($dayKey);
            /* the u10 close: register frozen, expected = drawer - expenses, audited 'dayclose.save' */
            $row  = CounterShift::closeDay($by, $key, $day, (float) $counted, $t['expense'], $countedNpr, $note, $signed, $office);
            $line = CounterBook::line($day, $key);
            $left = round($opening + (float) $row['expected_cash'] - $t['handover'], 2);
            Database::update('counter_day_close', [
                'status'            => 'submitted',
                'discount_inr'      => round((float) ($line['discount'] ?? 0), 2),
                'cod_collected_inr' => round((float) ($line['cod'] ?? 0), 2),
                'opening_cash'      => $opening,
                'handed_over'       => $t['handover'],
                'left_in_drawer'    => $left,
                'variance'          => round((float) $row['counted_cash'] - $left, 2),
                'denominations'     => $denoms !== [] ? mb_substr((string) json_encode($denoms), 0, 255) : null,
                'submitted_at'      => date('Y-m-d H:i:s'),
                'client_uuid'       => $uuid,
                'verified_by'       => null, 'verified_at' => null,
                'approved_by'       => null, 'approved_at' => null,
                'returned_by'       => null, 'returned_at' => null, 'return_reason' => null,
            ], 'day_key = :k', ['k' => $dayKey]);
            $after = self::row($dayKey) ?? [];
            Logger::audit('dayclose.submit', 'counter_day_close', $dayKey, $before, $after,
                'Day account submitted by admin #' . $by . ' (lines: expenses ' . $t['expense'] . ', handed over ' . $t['handover'] . ')');
            return $after;
        });
    }

    /** Bus costs entered elsewhere for this drawer become lines (pointing at them, trip_made = 0). */
    private static function adoptTripCosts(int $by, string $day, string $key, string $dayKey, string $cur): void
    {
        $rate = self::rateOf($key);
        foreach (self::orphanTripCosts($key, $day) as $te) {
            [$d, $i, $fx] = self::tripMoney($te, $cur, $rate);
            if ($d <= 0) {
                continue;
            }
            $id = Database::insert('counter_day_lines', [
                'day_key' => $dayKey, 'business_date' => $day, 'desk_key' => $key, 'kind' => 'expense',
                'category' => self::FROM_TRIP[TripExpense::categoryOf($te)] ?? 'other',
                'amount' => $d, 'currency' => $cur, 'fx_rate' => $fx, 'amount_inr' => $i, 'amount_desk' => $d,
                'schedule_id' => (int) ($te['schedule_id'] ?? 0) > 0 ? (int) $te['schedule_id'] : null,
                'bus_id' => (int) ($te['bus_id'] ?? 0) > 0 ? (int) $te['bus_id'] : null,
                'trip_expense_id' => (int) $te['id'], 'trip_made' => 0,
                'note' => mb_substr('[trip expense #' . (int) $te['id'] . '] ' . (string) ($te['note'] ?? ''), 0, 255),
                'created_by' => $by > 0 ? $by : null, 'created_at' => date('Y-m-d H:i:s'),
            ]);
            Logger::audit('dayclose.line_adopt', 'counter_day_lines', (string) $id, null, ['trip_expense_id' => (int) $te['id'], 'amount_desk' => $d],
                'Bus cost paid from the ' . $key . ' drawer (entered on Trip expenses) added to ' . $dayKey);
        }
    }

    /** The office bell: AlertBus 'report_ready' ("Day report ready" - the office roles). Never throws. */
    private static function alertSubmitted(array $row, int $by): void
    {
        if ($row === [] || !Settings::getBool('branch_cash_alert_on', true)) {
            return;
        }
        try {
            require_once INCLUDE_PATH . '/alertbus.php';
            if (!class_exists('AlertBus') || !AlertBus::on()) {
                return;
            }
            $key = (string) $row['desk_key'];
            $cur = (string) $row['currency'];
            $v   = (float) $row['variance'];
            $ver = CounterShift::verdict($v);
            AlertBus::raise('report_ready', [
                'title'  => '🧾 ' . self::label($key) . ' · हिसाब बुझायो · Day account submitted',
                'body'   => date('j M', (int) strtotime((string) $row['business_date'])) . ' · गनेको ' . self::fmt((float) $row['counted_cash'], $cur)
                          . ' · ' . ($ver === 'ok' ? '✅ मिल्यो · matches' : ($ver === 'short' ? '🔴 कम · short ' : '🟠 बढी · more ') . self::fmt(abs($v), $cur)),
                'link'   => '/admin/branch-cash.php?day=' . (string) $row['business_date'],
                'desk'   => str_starts_with($key, 'AG:') ? '' : $key,
                'actor'  => $by,
                'amount' => (float) $row['counted_cash'],
            ], 'dayclose:' . $row['day_key'] . ':v' . (int) $row['version']);
        } catch (Throwable $e) {
            Logger::warning('branch cash bell not raised: ' . $e->getMessage());
        }
    }

    /**
     * The head office: 'verify' (submitted -> verified), 'approve' (submitted / verified -> approved,
     * read-only for good), 'return' (submitted / verified -> returned, with a reason, to the counter).
     * Maker != checker; a stale version is refused; a day whose lines changed after submit cannot be
     * verified or approved until it is submitted again.
     *
     * @return array<string,mixed> the row after
     */
    public static function check(array $admin, string $action, string $dayKey, ?int $version, string $reason = ''): array
    {
        self::guard();
        if (!in_array($action, ['verify', 'approve', 'return'], true)) {
            throw new BranchCashError('Unknown action.', 400, 'action');
        }
        if (!self::mayCheck($admin)) {
            throw new BranchCashError('हेड अफिसले मात्र जाँच्छ · Only the head office checks a day account.', 403, 'role');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}\|(AG:\d{1,10}|[A-Z0-9_-]{1,16})$/', $dayKey) !== 1) {
            throw new BranchCashError('Unknown day.', 422, 'day_key');
        }
        $reason = mb_substr(trim(Security::clean($reason, 255)), 0, 255);
        if ($action === 'return' && mb_strlen($reason) < 3) {
            throw new BranchCashError('फर्काउने कारण लेख्नुहोस् · Write why it goes back (3+ letters).', 422, 'reason');
        }
        $by = (int) $admin['id'];
        $after = Database::transaction(static function () use ($action, $dayKey, $version, $reason, $by): array {
            $row = Database::fetchForUpdate('SELECT * FROM counter_day_close WHERE day_key = :k', ['k' => $dayKey])[0] ?? null;
            if ($row === null) {
                throw new BranchCashError('यो दिनको हिसाब बुझाइएको छैन · This day has not been submitted.', 404, 'not_found');
            }
            $st = (string) $row['status'];
            if ($st === 'approved') {
                throw new BranchCashError('स्वीकृत भइसक्यो - बदल्न मिल्दैन · Already approved - read-only.', 409, 'readonly');
            }
            if ($version !== null && (int) $row['version'] !== $version) {
                throw new BranchCashError('काउन्टरले बदल्यो - पेज फेरि खोल्नुहोस् · It changed since you opened it - reload.', 409, 'stale');
            }
            if ((int) ($row['closed_by'] ?? 0) === $by) {
                throw new BranchCashError('आफूले बुझाएको हिसाब आफैं जाँच्न मिल्दैन · You cannot check a day you submitted yourself.', 403, 'maker');
            }
            $allowed = ['verify' => ['submitted'], 'approve' => ['submitted', 'verified'], 'return' => ['submitted', 'verified']][$action];
            if (!in_array($st, $allowed, true)) {
                throw new BranchCashError($st === 'returned'
                    ? 'काउन्टरले फेरि बुझाउन बाँकी · Waiting for the counter to submit again.'
                    : 'यो अवस्थामा मिल्दैन · Not possible in this state (' . $st . ').', 409, 'state');
            }
            if ($action !== 'return' && !self::linesMatch($row)) {
                throw new BranchCashError('बुझाएपछि खर्च बदलियो - फर्काउनुहोस् वा फेरि बुझाउन भन्नुहोस् · Lines changed after submit - return it or ask for a new submit.', 409, 'lines');
            }
            $now = date('Y-m-d H:i:s');
            $upd = match ($action) {
                'verify'  => ['status' => 'verified', 'verified_by' => $by, 'verified_at' => $now],
                'approve' => ['status' => 'approved', 'approved_by' => $by, 'approved_at' => $now],
                default   => ['status' => 'returned', 'returned_by' => $by, 'returned_at' => $now, 'return_reason' => $reason],
            };
            Database::update('counter_day_close', $upd, 'day_key = :k', ['k' => $dayKey]);
            Database::run('UPDATE counter_day_close SET version = version + 1 WHERE day_key = :k', ['k' => $dayKey]);
            $after = self::row($dayKey) ?? [];
            Logger::audit('dayclose.' . $action, 'counter_day_close', $dayKey, $row, $after,
                'Day account ' . $action . ' by admin #' . $by, $reason);
            return $after;
        });
        self::waHook($action, $after, $by);   // acct1 (owner 1 Dec): the filer hears verify / approve / return on WhatsApp
        return $after;
    }

    /**
     * acct1 (owner 1 Dec 2026): the WhatsApp side of a submit / check (includes/dayaccount.php), after the
     * transaction. Never throws and never changes the day: a message that fails is only logged.
     */
    private static function waHook(string $what, array $row, int $by): void
    {
        try {
            if ($row === [] || !is_file(INCLUDE_PATH . '/dayaccount.php')) {
                return;
            }
            require_once INCLUDE_PATH . '/dayaccount.php';
            if ($what === 'submit') {
                DayAccount::onSubmitted($row, $by);
            } else {
                DayAccount::onChecked($row, $what, $by);
            }
        } catch (Throwable $e) {
            Logger::warning('branch cash WhatsApp hook: ' . $e->getMessage());
        }
    }

    /** @return array<string,mixed> */
    public static function verify(array $admin, string $dayKey, ?int $version = null): array
    {
        return self::check($admin, 'verify', $dayKey, $version);
    }

    /** @return array<string,mixed> */
    public static function approve(array $admin, string $dayKey, ?int $version = null): array
    {
        return self::check($admin, 'approve', $dayKey, $version);
    }

    /** @return array<string,mixed> */
    public static function returnDay(array $admin, string $dayKey, string $reason, ?int $version = null): array
    {
        return self::check($admin, 'return', $dayKey, $version, $reason);
    }

    /* =================================================================
     *  Head office board, categories, CSV, WhatsApp text
     * ================================================================= */

    /**
     * One row per desk (every active desk, plus any desk or seller with a row or lines that day).
     *
     * @return array{day:string, bs:string, rows: list<array<string,mixed>>, totals: array<string,array<string,float|int>>, categories: list<array<string,mixed>>, handover: array<string,float>}
     */
    public static function board(string $day): array
    {
        $day  = Security::isValidDate($day) ? $day : todayISO();
        $book = CounterBook::day($day);
        $closes = [];
        foreach (Database::fetchAll(
            'SELECT c.*, a.full_name AS maker_name, v.full_name AS verifier_name, p.full_name AS approver_name, r.full_name AS returner_name
               FROM counter_day_close c
               LEFT JOIN admins a ON a.id = c.closed_by
               LEFT JOIN admins v ON v.id = c.verified_by
               LEFT JOIN admins p ON p.id = c.approved_by
               LEFT JOIN admins r ON r.id = c.returned_by
              WHERE c.business_date = :d', ['d' => $day]) as $c) {
            $closes[(string) $c['desk_key']] = $c;
        }
        $lt = [];
        $hm = [];
        foreach (Database::fetchAll(
            'SELECT desk_key, kind, COALESCE(handover_method, \'\') AS m, COUNT(*) AS n, COALESCE(SUM(amount_desk), 0) AS d, COALESCE(SUM(amount_inr), 0) AS i
               FROM counter_day_lines WHERE business_date = :d AND deleted_at IS NULL GROUP BY desk_key, kind, m', ['d' => $day]) as $l) {
            $k = (string) $l['desk_key'];
            $kind = (string) $l['kind'];
            $lt[$k][$kind]['n']    = ($lt[$k][$kind]['n'] ?? 0) + (int) $l['n'];
            $lt[$k][$kind]['desk'] = round(($lt[$k][$kind]['desk'] ?? 0.0) + (float) $l['d'], 2);
            $lt[$k][$kind]['inr']  = round(($lt[$k][$kind]['inr'] ?? 0.0) + (float) $l['i'], 2);
            if ($kind === 'handover') {
                $m = (string) $l['m'] !== '' ? (string) $l['m'] : 'cash';
                $hm[$m] = round(($hm[$m] ?? 0.0) + (float) $l['i'], 2);
            }
        }

        $desks = CounterDesk::all();
        $keys  = [];
        foreach ($desks as $code => $d) {
            if ((int) ($d['is_active'] ?? 1) === 1) {
                $keys[(string) $code] = true;
            }
        }
        foreach (array_merge(array_map('strval', array_keys($book['rows'])), array_keys($closes), array_keys($lt)) as $k) {
            $k = (string) $k;
            if ($k === '' || (str_starts_with($k, 'AG:') && !isset($closes[$k]) && !isset($lt[$k]))) {
                continue;   // online, and a seller who never opened a day account, are not branches
            }
            $keys[$k] = true;
        }
        $order = array_flip(array_map('strval', array_keys($desks)));
        $keys  = array_keys($keys);
        usort($keys, static function (string $a, string $b) use ($order): int {
            $ga = str_starts_with($a, 'AG:') ? 1 : 0;
            $gb = str_starts_with($b, 'AG:') ? 1 : 0;
            return $ga <=> $gb ?: (($order[$a] ?? 999) <=> ($order[$b] ?? 999)) ?: strcmp($a, $b);
        });

        $rows = [];
        $tot  = [];
        foreach ($keys as $k) {
            $c = $closes[$k] ?? null;
            $b = $book['rows'][$k] ?? null;
            $l = $lt[$k] ?? [];
            $cur    = $c !== null ? (string) $c['currency'] : self::currencyOf($k);
            $nLines = (int) ($l['expense']['n'] ?? 0) + (int) ($l['handover']['n'] ?? 0);
            $status = self::statusOf($c, $nLines);
            $sales  = $b !== null && ((int) $b['tickets'] > 0 || (float) $b['cash'] > 0 || (float) $b['online'] > 0);
            $isDesk = !str_starts_with($k, 'AG:');
            $liveDrawer = $b !== null ? CounterShift::dayDrawer($b) : 0.0;
            $r = [
                'key' => $k, 'label' => self::label($k), 'isDesk' => $isDesk, 'currency' => $cur, 'status' => $status,
                'statusIcon' => self::STATUS[$status][0], 'statusNe' => self::STATUS[$status][1], 'statusEn' => self::STATUS[$status][2],
                'noEntry' => $isDesk && $c === null && $sales, 'noSales' => !$sales && $c === null,
                'tickets' => $c !== null ? (int) $c['tickets'] : (int) ($b['tickets'] ?? 0),
                'pax' => $c !== null ? (int) $c['pax'] : (int) ($b['pax'] ?? 0),
                'cash' => $c !== null ? (float) $c['cash_inr'] : round((float) ($b['cash'] ?? 0), 2),
                'online' => $c !== null ? (float) $c['online_inr'] : round((float) ($b['online'] ?? 0), 2),
                'discount' => $c !== null ? (float) $c['discount_inr'] : round((float) ($b['discount'] ?? 0), 2),
                'cod' => $c !== null ? (float) $c['cod_collected_inr'] : round((float) ($b['cod'] ?? 0), 2),
                'pending' => $c !== null ? (float) $c['pending_inr'] : round((float) ($b['pending'] ?? 0), 2),
                'drawer' => $c !== null ? round((float) $c['expected_cash'] + (float) $c['expenses'], 2) : round($liveDrawer, 2),
                'expenses' => $c !== null ? (float) $c['expenses'] : (float) ($l['expense']['desk'] ?? 0),
                'expensesInr' => (float) ($l['expense']['inr'] ?? 0),
                'handed' => $c !== null ? (float) $c['handed_over'] : (float) ($l['handover']['desk'] ?? 0),
                'opening' => $c !== null ? (float) $c['opening_cash'] : 0.0,
                'left' => $c !== null ? ($c['left_in_drawer'] !== null ? (float) $c['left_in_drawer']
                    : round((float) $c['opening_cash'] + (float) $c['expected_cash'] - (float) $c['handed_over'], 2)) : null,
                'counted' => $c !== null ? (float) $c['counted_cash'] : null,
                'variance' => $c !== null ? (float) $c['variance'] : null,
                'verdict' => $c !== null ? CounterShift::verdict((float) $c['variance']) : '',
                'maker' => $c !== null ? (int) ($c['closed_by'] ?? 0) : 0,
                'makerName' => (string) ($c['maker_name'] ?? ''), 'signed' => (string) ($c['signed_name'] ?? ''),
                'submittedAt' => $c !== null ? (string) ($c['submitted_at'] ?? $c['updated_at'] ?? '') : '',
                'verifiedBy' => (string) ($c['verifier_name'] ?? ''), 'verifiedAt' => (string) ($c['verified_at'] ?? ''),
                'approvedBy' => (string) ($c['approver_name'] ?? ''), 'approvedAt' => (string) ($c['approved_at'] ?? ''),
                'returnedBy' => (string) ($c['returner_name'] ?? ''), 'returnReason' => (string) ($c['return_reason'] ?? ''),
                'note' => (string) ($c['note'] ?? ''), 'version' => $c !== null ? (int) $c['version'] : 0,
                'dayKey' => CounterShift::dayKey($day, $k), 'lines' => $nLines,
                'linesChanged' => $c !== null && (string) ($c['submitted_at'] ?? '') !== ''
                    && (abs((float) ($l['expense']['desk'] ?? 0) - (float) $c['expenses']) >= 0.01 || abs((float) ($l['handover']['desk'] ?? 0) - (float) $c['handed_over']) >= 0.01),
                'registerMoved' => $c !== null && abs($liveDrawer - ((float) $c['expected_cash'] + (float) $c['expenses'])) > 0.009,
            ];
            $rows[] = $r;
            $tot[$cur] ??= ['rows' => 0, 'tickets' => 0, 'pax' => 0, 'cash' => 0.0, 'online' => 0.0, 'discount' => 0.0, 'cod' => 0.0, 'pending' => 0.0,
                            'expenses' => 0.0, 'handed' => 0.0, 'counted' => 0.0, 'variance' => 0.0, 'noEntry' => 0];
            $tot[$cur]['rows']++;
            foreach (['tickets', 'pax', 'cash', 'online', 'discount', 'cod', 'pending', 'expenses', 'handed', 'counted', 'variance'] as $f) {
                $tot[$cur][$f] = is_int($tot[$cur][$f]) ? $tot[$cur][$f] + (int) $r[$f] : round($tot[$cur][$f] + (float) $r[$f], 2);
            }
            $tot[$cur]['noEntry'] += $r['noEntry'] ? 1 : 0;
        }
        return ['day' => $day, 'bs' => self::bsLabel($day), 'rows' => $rows, 'totals' => $tot,
                'categories' => self::categoryTotals($day), 'handover' => $hm];
    }

    /**
     * Expenses by kind for a day, in INR (every desk), with the share and where they were spent.
     *
     * @return list<array<string,mixed>>
     */
    public static function categoryTotals(string $day): array
    {
        $rows = Database::fetchAll(
            "SELECT category, COUNT(*) AS n, COALESCE(SUM(amount_inr), 0) AS inr, GROUP_CONCAT(DISTINCT desk_key ORDER BY desk_key SEPARATOR ',') AS desks
               FROM counter_day_lines WHERE business_date = :d AND kind = 'expense' AND deleted_at IS NULL
              GROUP BY category ORDER BY inr DESC", ['d' => $day]);
        $all = array_sum(array_map(static fn(array $r): float => (float) $r['inr'], $rows));
        $out = [];
        foreach ($rows as $r) {
            $c = self::CATEGORIES[(string) $r['category']] ?? self::CATEGORIES['other'];
            $where = array_map(static fn(string $k): string => self::label($k), array_filter(explode(',', (string) $r['desks'])));
            $out[] = ['category' => (string) $r['category'], 'icon' => $c[0], 'ne' => $c[1], 'en' => $c[2], 'n' => (int) $r['n'],
                      'inr' => round((float) $r['inr'], 2), 'pct' => $all > 0 ? round((float) $r['inr'] / $all * 100, 1) : 0.0, 'where' => $where];
        }
        return $out;
    }

    /**
     * One CSV cell, safe for a spreadsheet: a TEXT cell that starts like a formula (= + - @, tab,
     * carriage return) gets a leading apostrophe; a plain number stays a number.
     */
    public static function csvCell(mixed $v): string|int|float
    {
        if ($v === null) {
            return '';
        }
        if (is_int($v) || is_float($v)) {
            return $v;
        }
        if (is_bool($v)) {
            return $v ? 'yes' : 'no';
        }
        $s = (string) $v;
        if (preg_match('/^-?\d+(\.\d+)?$/', $s) === 1) {
            return $s;
        }
        return preg_match('/^[=+\-@\t\r]/', $s) === 1 ? "'" . $s : $s;
    }

    /** @return list<list<string|int|float>> header + one row per board row */
    public static function csvRows(array $board): array
    {
        $out = [['Date', 'Desk code', 'Desk', 'Currency', 'Status', 'Tickets', 'Pax', 'Cash INR', 'Online INR', 'Discount INR',
                 'COD collected INR', 'COD pending INR', 'Drawer (register)', 'Expenses', 'Handed over', 'Opening float', 'Should be left',
                 'Counted', 'Variance', 'Result', 'Submitted by', 'Signed', 'Submitted at', 'Verified by', 'Approved by', 'Return reason', 'Note', 'No entry']];
        $n = static fn(?float $v): string => $v === null ? '' : number_format($v, 2, '.', '');
        foreach ($board['rows'] as $r) {
            $out[] = array_map([self::class, 'csvCell'], [
                $board['day'], $r['key'], $r['label'], $r['currency'], $r['statusEn'], (int) $r['tickets'], (int) $r['pax'],
                $n((float) $r['cash']), $n((float) $r['online']), $n((float) $r['discount']), $n((float) $r['cod']), $n((float) $r['pending']),
                $n((float) $r['drawer']), $n((float) $r['expenses']), $n((float) $r['handed']), $n((float) $r['opening']), $n($r['left']),
                $n($r['counted']), $n($r['variance']), $r['verdict'], $r['makerName'], $r['signed'], $r['submittedAt'], $r['verifiedBy'],
                $r['approvedBy'], $r['returnReason'], $r['note'], $r['noEntry'] ? 'NO ENTRY' : '',
            ]);
        }
        return $out;
    }

    /** The WhatsApp text of a state(): Nepali first, money and counts only - never a passenger. */
    public static function shareText(array $s): string
    {
        $cur = (string) $s['currency'];
        $f   = $s['figures'];
        $m   = static fn(float $v, string $c = ''): string => self::fmt($v, $c !== '' ? $c : $cur);
        $exp = [];
        $hand = [];
        foreach ($s['lines'] as $l) {
            if ($l['kind'] === 'handover') {
                $hand[] = $l['ne'] . ' ' . $m((float) $l['amountDesk']) . ($l['to'] !== '' ? ' → ' . $l['to'] : '');
            } else {
                $exp[$l['ne']] = ($exp[$l['ne']] ?? 0.0) + (float) $l['amountDesk'];
            }
        }
        foreach ($s['tripCosts'] as $t) {
            $exp[$t['ne']] = ($exp[$t['ne']] ?? 0.0) + (float) $t['amountDesk'];
        }
        $expTxt = implode(', ', array_map(static fn(string $k, float $v): string => $k . ' ' . $m($v), array_keys($exp), $exp));
        $txt = '🧾 दैनिक काउन्टर हिसाब · Daily counter account' . "\n"
             . $s['label'] . ' · ' . date('j M Y', (int) strtotime((string) $s['day'])) . ($s['bs'] !== '' ? ' (' . $s['bs'] . ')' : '') . "\n"
             . 'टिकट ' . (int) $f['tickets'] . ' · यात्रु ' . (int) $f['pax'] . "\n"
             . 'नगद ' . $m((float) $f['cash'], 'INR') . ' · अनलाइन ' . $m((float) $f['online'], 'INR')
             . ((float) $f['discount'] > 0 ? ' · छुट ' . $m((float) $f['discount'], 'INR') : '') . "\n"
             . ((float) $f['cod'] > 0 || (float) $f['pending'] > 0 ? 'COD उठेको ' . $m((float) $f['cod'], 'INR') . ' · COD बाँकी ' . $m((float) $f['pending'], 'INR') . "\n" : '')
             . ($cur !== 'INR' ? 'दराजको नगद ' . $m((float) $f['drawer']) . "\n" : '')
             . ((float) $f['expenses'] > 0 ? 'खर्च ' . $m((float) $f['expenses']) . ($expTxt !== '' ? ' (' . $expTxt . ')' : '') . "\n" : '')
             . ((float) $f['handed'] > 0 ? 'अफिसलाई बुझाएको ' . $m((float) $f['handed']) . ($hand !== [] ? ' (' . implode(', ', $hand) . ')' : '') . "\n" : '')
             . ((float) $f['opening'] > 0 ? 'सुरुको खुद्रा ' . $m((float) $f['opening']) . "\n" : '')
             . 'दराजमा हुनुपर्ने ' . $m((float) $f['left']);
        if ($s['row'] !== null && $s['status'] !== 'returned') {   // a returned day is being redone: no old count
            $v   = (float) $s['row']['variance'];
            $ver = CounterShift::verdict($v);
            $txt .= ' · गनेको ' . $m((float) $s['row']['counted']) . "\n"
                  . ($ver === 'ok' ? '✅ मिल्यो' : ($ver === 'short' ? '🔴 कम ' . $m(abs($v)) : '🟠 बढी ' . $m($v)))
                  . ($s['row']['signed'] !== '' ? ' · सही: ' . $s['row']['signed'] : '');
        }
        return $txt . "\n" . 'स्थिति · Status: ' . $s['statusNe'] . ' · ' . $s['statusEn'];
    }
}
