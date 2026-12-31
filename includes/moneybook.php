<?php
/**
 * includes/moneybook.php - bk1 (1 Jan 2027): the office bank & cash book, and the one-page money board.
 *
 * Owner: "manually bank statement ra cash opening / closing; match with POS; everything on one screen; internal
 * transfers are not income or expense."
 *
 * THE RULES
 *   - Ticket money is never typed here again: it is read from CounterBook (the day the money was taken). A bank line
 *     that IS ticket money has kind ticket_in: it moves the bank balance and is matched to payments, nothing else.
 *   - Every kind says what it does to profit: income, expense or none. Transfers, handovers, salaries, advances, agent
 *     payouts and refunds move a balance only - their cost is already counted where it was made.
 *   - A supplier is an expense when PAID; an unpaid bill is a due (StoreBook), so a purchase never counts twice.
 *   - Nothing is edited or deleted. A wrong entry is taken back with a reason (voided) and written again.
 *   - A bank reference is unique per account and direction while the row is live.
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Forbidden'); }

require_once __DIR__ . '/counterbook.php';
require_once __DIR__ . '/advancepay.php';

final class MoneyBook
{
    public const MIGRATION = 'database/upgrade-2027-01-01-bk1-books.sql';

    /** kind => [direction, effect on profit, group on the board, Nepali, English] */
    public const KINDS = [
        'charter'        => ['in',  'income',  'other', 'बस रिजर्भ', 'Charter / reserve'],
        'advert'         => ['in',  'income',  'other', 'विज्ञापन', 'Advertising'],
        'interest'       => ['in',  'income',  'other', 'ब्याज आएको', 'Interest received'],
        'other_in'       => ['in',  'income',  'other', 'अन्य आम्दानी', 'Other income'],
        'ticket_in'      => ['in',  'none',    '', 'टिकटको पैसा बैंकमा आएको', 'Ticket money received'],
        'handover_in'    => ['in',  'none',    '', 'काउन्टर / एजेन्टले बुझाएको', 'Handed over by counter or agent'],
        'owner_in'       => ['in',  'none',    '', 'मालिकले हालेको / ऋण', 'Owner money or loan in'],
        'diesel'         => ['out', 'expense', 'diesel', 'डिजेल', 'Diesel'],
        'maintenance'    => ['out', 'expense', 'maintenance', 'बस मर्मत', 'Bus maintenance'],
        'staff'          => ['out', 'expense', 'staff', 'स्टाफ खर्च (तलब बाहेक)', 'Staff cost (not salary)'],
        'store'          => ['out', 'expense', 'store', 'स्टोर खर्च', 'Store cost'],
        'supplier'       => ['out', 'expense', 'store', 'सप्लायरलाई तिरेको', 'Paid to a supplier'],
        'office'         => ['out', 'expense', 'office', 'अफिस खर्च / भाडा', 'Office cost or rent'],
        'bank_charge'    => ['out', 'expense', 'bank', 'बैंक शुल्क', 'Bank charge'],
        'other_out'      => ['out', 'expense', 'other', 'अन्य खर्च', 'Other cost'],
        'salary_paid'    => ['out', 'none',    '', 'तलब / पेस्की दिएको (Payroll मा लेखेको)', 'Salary or advance, already in Payroll'],
        'commission_out' => ['out', 'none',    '', 'एजेन्टको कमिसन तिरेको', 'Agent payout, already in Settlements'],
        'refund_out'     => ['out', 'none',    '', 'टिकट फिर्ता दिएको', 'Refund, already in Refunds'],
        'counted_out'    => ['out', 'none',    '', 'ट्रिप / काउन्टर हिसाबमा लेखिसकेको खर्च', 'Cost already on a trip or day account'],
        'owner_out'      => ['out', 'none',    '', 'मालिकले लिएको / ऋण तिरेको', 'Owner drawing or loan repaid'],
    ];

    /** group => [Nepali, English] - the expense lines of the board */
    public const GROUPS = [
        'diesel' => ['डिजेल', 'Diesel'], 'road' => ['टोल, पार्किङ, बोर्डर', 'Toll, parking, border'], 'maintenance' => ['बस मर्मत', 'Maintenance'],
        'staff' => ['स्टाफ र तलब', 'Staff and salaries'], 'commission' => ['एजेन्ट कमिसन', 'Agent commission'], 'store' => ['स्टोर', 'Store'],
        'office' => ['अफिस', 'Office'], 'bank' => ['बैंक शुल्क', 'Bank charges'], 'other' => ['अन्य', 'Other'],
    ];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try { self::$ready = Database::fetch("SHOW TABLES LIKE 'money_entries'") !== null && Database::fetch("SHOW TABLES LIKE 'store_moves'") !== null; }
            catch (Throwable) { self::$ready = false; }
        }
        return self::$ready;
    }

    public static function mayRead(): bool  { return Auth::isSuperadmin() || Auth::can('reports.view'); }
    public static function mayWrite(): bool { return Auth::isSuperadmin() || (Auth::can('reports.view') && Auth::can('payments.verify')); }

    public static function peg(): float
    {
        $p = Settings::getFloat('npr_per_inr', 1.6);
        return $p > 0 ? $p : 1.6;
    }

    public static function inrOf(float $amount, ?string $currency): float
    {
        return strtoupper((string) $currency) === 'NPR' ? $amount / self::peg() : $amount;
    }

    public static function fmt(float $v, string $cur = 'INR'): string
    {
        return ($v < 0 ? '−' : '') . ($cur === 'NPR' ? 'रू ' : '₹') . indianNumber(abs($v), abs($v - round($v)) > 0.004 ? 2 : 0);
    }

    /* ---------------- typed values ---------------- */

    public static function money(mixed $v, bool $allowZero = false): float
    {
        $s = strtr(trim(is_scalar($v) ? (string) $v : ''), ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9', ',' => '', ' ' => '', '₹' => '']);
        if (preg_match('/^-?\d{1,11}(\.\d{1,2})?$/', $s) !== 1 || (!$allowZero && (float) $s <= 0)) {
            throw new RuntimeException('रकम मिलेन · Enter a correct amount.');
        }
        return round((float) $s, 2);
    }

    public static function date(mixed $v): string
    {
        $d = is_string($v) ? trim($v) : '';
        if (!Security::isValidDate($d) || $d > todayISO()) {
            throw new RuntimeException('मिति मिलेन (आज वा त्यसअघि) · Choose today or an earlier date.');
        }
        return $d;
    }

    public static function uuid(mixed $v): ?string
    {
        $s = is_string($v) ? strtolower(trim($v)) : '';
        return preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $s) === 1 ? $s : null;
    }

    private static function text(mixed $v, int $max): ?string
    {
        $s = Security::clean(is_string($v) ? $v : '', $max);
        return $s !== '' ? $s : null;
    }

    public static function reason(mixed $v): string
    {
        $s = (string) self::text($v, 190);
        if (mb_strlen($s) < 3) {
            throw new RuntimeException('कारण लेख्नुहोस् · Write why.');
        }
        return $s;
    }

    /* ---------------- accounts ---------------- */

    /** @return array<int, array<string, mixed>> */
    public static function accounts(bool $activeOnly = true): array
    {
        $out = [];
        foreach (Database::fetchAll('SELECT * FROM money_accounts' . ($activeOnly ? ' WHERE is_active = 1' : '') . " ORDER BY kind = 'bank', id") as $r) {
            $out[(int) $r['id']] = $r;
        }
        return $out;
    }

    public static function account(int $id): array
    {
        $a = self::accounts()[$id] ?? null;
        if ($a === null) {
            throw new RuntimeException('खाता छान्नुहोस् · Choose the account.');
        }
        return $a;
    }

    public static function addAccount(array $in, int $by): int
    {
        $name = (string) self::text($in['name'] ?? '', 80);
        $kind = ($in['kind'] ?? '') === 'cash' ? 'cash' : 'bank';
        $cur  = ($in['currency'] ?? '') === 'NPR' ? 'NPR' : 'INR';
        if (mb_strlen($name) < 2) { throw new RuntimeException('खाताको नाम लेख्नुहोस् · Name the account.'); }
        if (Database::exists('SELECT 1 FROM money_accounts WHERE name = :n', ['n' => $name])) { throw new RuntimeException('यो नामको खाता छ · That account is already there.'); }
        $row = ['name' => $name, 'kind' => $kind, 'currency' => $cur, 'opening_balance' => self::money(($in['opening'] ?? '') === '' ? '0' : $in['opening'], true),
            'opening_on' => self::date($in['opening_on'] ?? ''), 'created_by' => $by, 'created_at' => date('Y-m-d H:i:s')];
        $id = Database::insert('money_accounts', $row);
        Logger::audit('money.account_add', 'money_account', (string) $id, null, $row, 'Money account added');
        return $id;
    }

    /** The first balance of an account, set once and corrected with a reason. */
    public static function setOpening(int $id, array $in, int $by): void
    {
        $a = self::account($id);
        $new = ['opening_balance' => self::money(($in['opening'] ?? '') === '' ? '0' : $in['opening'], true), 'opening_on' => self::date($in['opening_on'] ?? '')];
        $why = self::reason($in['reason'] ?? '');
        if (Database::exists('SELECT 1 FROM money_entries WHERE account_id = :a AND voided_at IS NULL AND entry_date < :d', ['a' => $id, 'd' => $new['opening_on']])) {
            throw new RuntimeException('त्यो मितिअघिको कारोबार छ — अघिल्लो मिति राख्नुहोस् · There are entries before that date; choose an earlier one.');
        }
        Database::update('money_accounts', $new, 'id = :i', ['i' => $id]);
        Logger::audit('money.opening', 'money_account', (string) $id, ['opening_balance' => $a['opening_balance'], 'opening_on' => $a['opening_on']], $new, $why . ' (admin #' . $by . ')');
    }

    /** Balance in the account's own money at the END of $day (or before it starts). */
    public static function balance(array $a, string $day, bool $before = false): float
    {
        $sum = (float) Database::scalar(
            "SELECT COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END), 0) FROM money_entries
              WHERE account_id = :a AND voided_at IS NULL AND entry_date " . ($before ? '<' : '<=') . ' :d', ['a' => (int) $a['id'], 'd' => $day], 0);
        return round((float) $a['opening_balance'] + $sum, 2);
    }

    /* ---------------- entries ---------------- */

    /** @return int the entry id (the same id again when the same form arrives twice) */
    public static function add(array $in, int $by, int $purchase = 0): int
    {
        $uuid = self::uuid($in['client_uuid'] ?? null);
        if ($uuid !== null && ($old = (int) Database::scalar('SELECT id FROM money_entries WHERE client_uuid = :u', ['u' => $uuid], 0)) > 0) {
            return $old;
        }
        $a    = self::account((int) ($in['account_id'] ?? 0));
        $kind = is_string($in['kind'] ?? null) ? $in['kind'] : '';
        if (!isset(self::KINDS[$kind])) { throw new RuntimeException('के को पैसा हो, छान्नुहोस् · Choose what the money is for.'); }
        $sup = null;
        if ($kind === 'supplier') {
            $sup = (int) ($in['supplier_id'] ?? 0);
            if (!Database::exists('SELECT 1 FROM suppliers WHERE id = :i', ['i' => $sup])) { throw new RuntimeException('सप्लायर छान्नुहोस् · Choose the supplier.'); }
        }
        return self::write($a, self::KINDS[$kind][0], $kind, $in, $by, ['client_uuid' => $uuid, 'supplier_id' => $sup, 'purchase_id' => $sup !== null && $purchase > 0 ? $purchase : null]);
    }

    private static function write(array $a, string $dir, string $kind, array $in, int $by, array $extra): int
    {
        $day = self::date($in['entry_date'] ?? '');
        if ($day < (string) $a['opening_on']) {
            throw new RuntimeException('यो खाता ' . formatDate((string) $a['opening_on']) . ' देखि सुरु भएको हो · This account starts on that date.');
        }
        $amt = self::money($in['amount'] ?? '');
        $ref = self::text($in['reference'] ?? '', 80);
        $key = $ref !== null ? strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $ref)) : '';
        $dup = $key !== '' ? mb_substr((int) $a['id'] . '|' . $dir . '|' . $key, 0, 140) : null;
        if ($dup !== null && ($o = Database::fetch('SELECT id, entry_date FROM money_entries WHERE dup_key = :d', ['d' => $dup])) !== null) {
            throw new RuntimeException('यो reference ' . formatDate((string) $o['entry_date']) . ' मा लेखिसकियो (#' . $o['id'] . ') · That reference is already in the book.');
        }
        if ($dup === null && empty($in['same_ok']) && Database::exists(
            'SELECT 1 FROM money_entries WHERE account_id = :a AND entry_date = :d AND direction = :r AND kind = :k AND amount = :m AND voided_at IS NULL',
            ['a' => (int) $a['id'], 'd' => $day, 'r' => $dir, 'k' => $kind, 'm' => $amt])) {
            throw new RuntimeException('आज यही रकम यही कामको लागि लेखिसकियो। फरक कारोबार हो भने "फरक कारोबार हो" मा ठिक लगाउनुहोस् · The same amount is already written for that day. Tick "It is a different one" to add it.');
        }
        $npr = (string) $a['currency'] === 'NPR';
        $row = ['account_id' => (int) $a['id'], 'entry_date' => $day, 'direction' => $dir, 'kind' => $kind, 'amount' => $amt,
            'amount_inr' => round(self::inrOf($amt, (string) $a['currency']), 2), 'fx_rate' => $npr ? self::peg() : null, 'reference' => $ref, 'dup_key' => $dup,
            'party' => self::text($in['party'] ?? '', 120), 'note' => self::text($in['note'] ?? '', 255), 'created_by' => $by, 'created_at' => date('Y-m-d H:i:s')] + $extra;
        try {
            $id = Database::insert('money_entries', $row);
        } catch (PDOException $e) {
            if ((string) $e->getCode() !== '23000') { throw $e; }
            $same = $row['client_uuid'] !== null ? (int) Database::scalar('SELECT id FROM money_entries WHERE client_uuid = :u', ['u' => $row['client_uuid']], 0) : 0;
            if ($same > 0) { return $same; }   // two taps at once
            throw new RuntimeException('यो कारोबार भर्खरै लेखिसकियो · Already in the book.');
        }
        Logger::audit('money.add', 'money_entry', (string) $id, null, $row, $dir . ' ' . $kind . ' ' . $a['currency'] . ' ' . $amt);
        return $id;
    }

    /** Own money from one account to another (cash to bank, bank to cash): two rows, never income or expense. */
    public static function transfer(array $in, int $by): string
    {
        $uuid = self::uuid($in['client_uuid'] ?? null) ?? throw new RuntimeException('पेज फेरि खोल्नुहोस् · Open the page again.');
        if (Database::exists('SELECT 1 FROM money_entries WHERE transfer_id = :t', ['t' => $uuid])) { return $uuid; }
        $from = self::account((int) ($in['account_id'] ?? 0));
        $to   = self::account((int) ($in['to_account_id'] ?? 0));
        if ($from['id'] === $to['id']) { throw new RuntimeException('दुई फरक खाता छान्नुहोस् · Choose two different accounts.'); }
        $got = $in;
        if ($from['currency'] !== $to['currency']) {
            $got['amount'] = trim((string) ($in['amount_to'] ?? '')) !== '' ? $in['amount_to']
                : (string) round($from['currency'] === 'INR' ? self::money($in['amount'] ?? '') * self::peg() : self::money($in['amount'] ?? '') / self::peg(), 2);
        }
        Database::transaction(static function () use ($from, $to, $in, $got, $by, $uuid): void {
            self::write($from, 'out', 'transfer', $in, $by, ['client_uuid' => $uuid, 'transfer_id' => $uuid]);
            self::write($to, 'in', 'transfer', $got, $by, ['client_uuid' => null, 'transfer_id' => $uuid]);
        });
        return $uuid;
    }

    /** Take an entry back: it stays in the book, struck through, with who and why. A transfer goes back on both sides. */
    public static function void(int $id, string $reason, int $by): void
    {
        $why = self::reason($reason);
        Database::transaction(static function () use ($id, $why, $by): void {
            $r = Database::fetchForUpdate('SELECT * FROM money_entries WHERE id = :i', ['i' => $id])[0] ?? null;
            if ($r === null || $r['voided_at'] !== null) { return; }
            $rows = $r['transfer_id'] !== null ? Database::fetchForUpdate('SELECT * FROM money_entries WHERE transfer_id = :t AND voided_at IS NULL', ['t' => $r['transfer_id']]) : [$r];
            foreach ($rows as $x) {
                Database::update('money_entries', ['voided_at' => date('Y-m-d H:i:s'), 'voided_by' => $by, 'void_reason' => $why, 'dup_key' => null], 'id = :i', ['i' => (int) $x['id']]);
                $m = Database::fetchAll('SELECT target, target_id FROM money_matches WHERE entry_id = :i', ['i' => (int) $x['id']]);
                Database::delete('money_matches', 'entry_id = :i', ['i' => (int) $x['id']]);
                Logger::audit('money.void', 'money_entry', (string) $x['id'], $x + ['matches' => $m], null, $why);
            }
        });
    }

    /** @return list<array<string, mixed>> newest first */
    public static function entries(string $from, string $to, int $account = 0, int $limit = 500): array
    {
        return Database::fetchAll(
            'SELECT e.*, a.name AS account, a.currency, a.kind AS account_kind, s.name AS supplier, COALESCE(NULLIF(u.full_name, \'\'), u.username, \'\') AS by_name,
                    (SELECT COUNT(*) FROM money_matches m WHERE m.entry_id = e.id) AS matched
               FROM money_entries e JOIN money_accounts a ON a.id = e.account_id
               LEFT JOIN suppliers s ON s.id = e.supplier_id LEFT JOIN admins u ON u.id = e.created_by
              WHERE e.entry_date BETWEEN :f AND :t' . ($account > 0 ? ' AND e.account_id = ' . $account : '') . '
              ORDER BY e.entry_date DESC, e.id DESC LIMIT ' . max(1, min(5000, $limit)), ['f' => $from, 't' => $to]);
    }

    /** @return array{0: string, 1: string} Nepali, English */
    public static function kindLabel(string $k): array
    {
        return $k === 'transfer' ? ['आफ्नै खातामा सारेको', 'Moved between own accounts'] : [self::KINDS[$k][3] ?? $k, self::KINDS[$k][4] ?? $k];
    }

    /* ---------------- counted cash / bank balance ---------------- */

    public static function count(int $account, mixed $day, string $moment, mixed $counted, string $note, int $by): float
    {
        $a   = self::account($account);
        $d   = self::date($day);
        $m   = $moment === 'opening' ? 'opening' : 'closing';
        $v   = self::money($counted, true);
        $old = Database::fetch('SELECT * FROM money_counts WHERE account_id = :a AND on_date = :d AND moment = :m', ['a' => $account, 'd' => $d, 'm' => $m]);
        Database::run('INSERT INTO money_counts (account_id, on_date, moment, counted, note, created_by, updated_at) VALUES (:a, :d, :m, :c, :n, :b, NOW())
            ON DUPLICATE KEY UPDATE counted = VALUES(counted), note = VALUES(note), created_by = VALUES(created_by), updated_at = NOW()',
            ['a' => $account, 'd' => $d, 'm' => $m, 'c' => $v, 'n' => self::text($note, 190), 'b' => $by]);
        $sys = self::balance($a, $d, $m === 'opening');
        Logger::audit('money.count', 'money_account', (string) $account, $old, ['on_date' => $d, 'moment' => $m, 'counted' => $v, 'system' => $sys], 'Counted balance');
        return round($v - $sys, 2);
    }

    /** One line per account for a period: opening, in, out, closing, the last count in it and its difference. @return list<array<string, mixed>> */
    public static function accountLines(string $from, string $to): array
    {
        $sum = [];
        foreach (Database::fetchAll("SELECT account_id, direction, SUM(amount) AS s, SUM(CASE WHEN kind = 'transfer' THEN amount ELSE 0 END) AS tr,
                SUM(CASE WHEN kind = 'bank_charge' THEN amount ELSE 0 END) AS ch FROM money_entries
              WHERE voided_at IS NULL AND entry_date BETWEEN :f AND :t GROUP BY account_id, direction", ['f' => $from, 't' => $to]) as $r) {
            $sum[(int) $r['account_id']][(string) $r['direction']] = $r;
        }
        $out = [];
        foreach (self::accounts(false) as $id => $a) {
            $c = Database::fetch("SELECT * FROM money_counts WHERE account_id = :a AND on_date BETWEEN :f AND :t ORDER BY on_date DESC, moment = 'closing' DESC LIMIT 1", ['a' => $id, 'f' => $from, 't' => $to]);
            $open  = (string) $a['opening_on'] > $to ? 0.0 : ((string) $a['opening_on'] > $from ? (float) $a['opening_balance'] : self::balance($a, $from, true));
            $close = (string) $a['opening_on'] > $to ? 0.0 : self::balance($a, $to);
            $line  = $a + ['open' => $open, 'in' => (float) ($sum[$id]['in']['s'] ?? 0), 'out' => (float) ($sum[$id]['out']['s'] ?? 0),
                'moved_in' => (float) ($sum[$id]['in']['tr'] ?? 0), 'moved_out' => (float) ($sum[$id]['out']['tr'] ?? 0), 'charges' => (float) ($sum[$id]['out']['ch'] ?? 0),
                'close' => $close, 'count' => $c, 'diff' => $c !== null ? round((float) $c['counted'] - self::balance($a, (string) $c['on_date'], $c['moment'] === 'opening'), 2) : null];
            if ((int) $a['is_active'] === 1 || $line['in'] != 0.0 || $line['out'] != 0.0 || $close != 0.0) { $out[] = $line; }
        }
        return $out;
    }

    /* ---------------- matching bank lines with the POS ---------------- */

    private static function payMoney(array $p, string $cur): float
    {
        if ($cur === 'NPR') {
            return strtoupper((string) ($p['local_currency'] ?? '')) === 'NPR' && (float) $p['local_amount'] > 0 ? (float) $p['local_amount'] : round((float) $p['amount'] * self::peg(), 2);
        }
        return (float) $p['amount'];
    }

    /** Verified online payments of the period that no bank line is matched to. @return list<array<string, mixed>> */
    public static function openPayments(string $from, string $to, int $limit = 300): array
    {
        $loc = CounterDesk::hasColumn('payments', 'local_amount') ? 'p.local_currency, p.local_amount' : "'' AS local_currency, 0 AS local_amount";
        return Database::fetchAll(
            "SELECT p.id, p.amount, p.method, p.utr_number, p.verified_at, $loc, b.pnr FROM payments p JOIN bookings b ON b.id = p.booking_id
              WHERE p.status = 'verified' AND " . AdvancePay::onlineSql('p') . " AND p.verified_at >= :f AND p.verified_at < :t
                AND NOT EXISTS (SELECT 1 FROM money_matches m WHERE m.target = 'payment' AND m.target_id = p.id)
              ORDER BY p.verified_at DESC LIMIT " . max(1, min(5000, $limit)), ['f' => $from, 't' => addDaysISO($to, 1)]);
    }

    /** Counter handovers to the bank / by UPI that no bank line is matched to. @return list<array<string, mixed>> */
    public static function openHandovers(string $from, string $to): array
    {
        try {
            return Database::fetchAll(
                "SELECT l.id, l.desk_key, l.business_date, l.amount, l.currency, l.amount_inr, l.handover_method, l.note FROM counter_day_lines l
                  WHERE l.kind = 'handover' AND l.deleted_at IS NULL AND l.handover_method IN ('bank','upi','fonepay') AND l.business_date BETWEEN :f AND :t
                    AND NOT EXISTS (SELECT 1 FROM money_matches m WHERE m.target = 'day_line' AND m.target_id = l.id) ORDER BY l.business_date DESC LIMIT 300", ['f' => $from, 't' => $to]);
        } catch (Throwable) {
            return [];
        }
    }

    /** Bank lines that say "ticket money" or "handover" and are matched to nothing yet. @return list<array<string, mixed>> */
    public static function openLines(string $from, string $to): array
    {
        return array_values(array_filter(self::entries($from, $to, 0, 5000), static fn(array $e): bool => $e['voided_at'] === null
            && $e['account_kind'] === 'bank' && in_array($e['kind'], ['ticket_in', 'handover_in'], true) && (int) $e['matched'] === 0));
    }

    /** What one bank line may belong to: the same reference first, then the same amount within 4 days. @return list<array<string, mixed>> */
    public static function suggest(array $entry): array
    {
        $f = addDaysISO((string) $entry['entry_date'], -4);
        $t = addDaysISO((string) $entry['entry_date'], 2);
        $cur = (string) $entry['currency'];
        $key = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($entry['reference'] ?? '')));
        $out = [];
        if ($entry['kind'] === 'ticket_in') {
            foreach (self::openPayments($f, $t, 2000) as $p) {
                $u    = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $p['utr_number']));
                $same = $key !== '' && $u === $key;
                $amt  = self::payMoney($p, $cur);
                if ($same || abs($amt - (float) $entry['amount']) < 0.01) {
                    $out[] = ['target' => 'payment', 'id' => (int) $p['id'], 'text' => $p['pnr'] . ' · ' . self::fmt($amt, $cur) . ' · ' . formatDate(substr((string) $p['verified_at'], 0, 10)) . ($p['utr_number'] ? ' · ' . $p['utr_number'] : ''),
                        'sure' => $same && abs($amt - (float) $entry['amount']) < 0.01];
                }
            }
        } else {
            foreach (self::openHandovers($f, $t) as $l) {
                if ((string) $l['currency'] === $cur && abs((float) $l['amount'] - (float) $entry['amount']) < 0.01) {
                    $out[] = ['target' => 'day_line', 'id' => (int) $l['id'], 'text' => $l['desk_key'] . ' · ' . self::fmt((float) $l['amount'], $cur) . ' · ' . formatDate((string) $l['business_date']), 'sure' => false];
                }
            }
        }
        usort($out, static fn(array $x, array $y): int => (int) $y['sure'] <=> (int) $x['sure']);
        return array_slice($out, 0, 8);
    }

    /** Tie a bank line to payments (or a counter handover). It confirms no ticket and moves no money. */
    public static function match(int $entryId, string $target, array $ids, int $by): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === [] || !in_array($target, ['payment', 'day_line'], true)) { throw new RuntimeException('मिलाउने कारोबार छान्नुहोस् · Choose what it belongs to.'); }
        return Database::transaction(static function () use ($entryId, $target, $ids, $by): int {
            $e = Database::fetchForUpdate('SELECT * FROM money_entries WHERE id = :i', ['i' => $entryId])[0] ?? null;
            if ($e === null || $e['voided_at'] !== null || (string) $e['kind'] !== ($target === 'payment' ? 'ticket_in' : 'handover_in')) {
                throw new RuntimeException('यो लाइन मिलाउन मिल्दैन · That line cannot be matched.');
            }
            $n = 0;
            foreach ($ids as $id) {
                $ok = $target === 'payment'
                    ? Database::exists("SELECT 1 FROM payments p WHERE p.id = :i AND p.status = 'verified' AND " . AdvancePay::onlineSql('p'), ['i' => $id])
                    : Database::exists("SELECT 1 FROM counter_day_lines WHERE id = :i AND kind = 'handover' AND deleted_at IS NULL", ['i' => $id]);
                if (!$ok) { throw new RuntimeException('त्यो भुक्तानी भेटिएन · Payment not found.'); }
                if (Database::insertIgnore('money_matches', ['entry_id' => $entryId, 'target' => $target, 'target_id' => $id, 'created_by' => $by, 'created_at' => date('Y-m-d H:i:s')]) < 1) {
                    throw new RuntimeException('त्यो अर्को बैंक लाइनसँग मिलिसकेको छ · Already matched to another bank line.');
                }
                $n++;
            }
            Logger::audit('money.match', 'money_entry', (string) $entryId, null, ['target' => $target, 'ids' => $ids], 'Bank line matched');
            return $n;
        });
    }

    public static function unmatch(int $entryId): void
    {
        $m = Database::fetchAll('SELECT target, target_id FROM money_matches WHERE entry_id = :i', ['i' => $entryId]);
        if ($m === []) { return; }
        Database::delete('money_matches', 'entry_id = :i', ['i' => $entryId]);
        Logger::audit('money.unmatch', 'money_entry', (string) $entryId, ['matches' => $m], null, 'Bank line unmatched');
    }

    /** Match every line whose reference AND amount are exactly one payment. Returns how many. */
    public static function matchSure(string $from, string $to, int $by): int
    {
        $n = 0;
        foreach (self::openLines($from, $to) as $e) {
            $s = array_values(array_filter(self::suggest($e), static fn(array $x): bool => $x['sure']));
            if (count($s) === 1) {
                try { $n += self::match((int) $e['id'], $s[0]['target'], [$s[0]['id']], $by); } catch (RuntimeException) { }
            }
        }
        return $n;
    }

    /* ---------------- the money board ---------------- */

    private static function q(string $sql, array $p): array
    {
        try { return Database::fetchAll($sql, $p); }
        catch (Throwable $e) { Logger::warning('money board: ' . $e->getMessage()); return []; }
    }

    /**
     * Of these paid refunds (id, booking_id, amount), the part that gives back money the bank held on a ticket that never took it
     * (RefundDesk `held`): that money was never counted as income, so giving it back is not a loss. Held money goes back first.
     */
    private static function heldPart(array $rows, string $states = "'paid'"): float
    {
        if ($rows === []) { return 0.0; }
        require_once __DIR__ . '/refunddesk.php';
        $part = 0.0;
        try {
            foreach (RefundDesk::capMany(array_column($rows, 'booking_id')) as $bid => $c) {
                if ($c['held'] <= 0) { continue; }
                $left = $c['held'];
                $mine = array_map('intval', array_column($rows, 'id'));
                foreach (Database::fetchAll("SELECT id, amount FROM refunds WHERE booking_id = :b AND status IN ($states) ORDER BY COALESCE(paid_at, approved_at), id", ['b' => $bid]) as $r) {
                    $x = min($left, (float) $r['amount']);
                    $left -= $x;
                    if (in_array((int) $r['id'], $mine, true)) { $part += $x; }
                }
            }
        } catch (Throwable $e) { Logger::warning('money board, held refunds: ' . $e->getMessage()); }
        return $part;
    }

    /** For Accounting: money received on tickets cancelled later, less what was given back on them while valid, plus held money already refunded. */
    public static function cancelledMoney(string $from, string $to): float
    {
        $w = ['f' => $from, 't' => addDaysISO($to, 1)];
        $s = 0.0;
        foreach (self::q("SELECT b.currency, SUM(p.amount) AS s FROM payments p JOIN bookings b ON b.id = p.booking_id WHERE p.status = 'verified' AND b.status = 'cancelled' AND b.confirmed_at >= :f AND b.confirmed_at < :t GROUP BY b.currency", $w) as $r) { $s += self::inrOf((float) $r['s'], $r['currency']); }
        foreach (self::q("SELECT COALESCE(SUM(x.amount), 0) AS s FROM refunds x JOIN bookings b ON b.id = x.booking_id WHERE x.kind = 'over' AND x.status = 'paid' AND b.status = 'cancelled' AND b.confirmed_at >= :f AND b.confirmed_at < :t", $w) as $r) { $s -= (float) $r['s']; }
        return round($s + self::heldPart(self::q("SELECT x.id, x.booking_id, x.amount FROM refunds x JOIN bookings b ON b.id = x.booking_id WHERE x.status IN ('approved','paid') AND b.refund_status = 'processed' AND b.cancelled_at >= :f AND b.cancelled_at < :t", $w), "'approved','paid'"), 2);   // Accounting takes a refund off from its approval
    }

    /** Income and expense of a period in rupees, each figure from the one place that already owns it. @return array<string, mixed> */
    public static function profit(string $from, string $to): array
    {
        $w   = ['f' => $from, 't' => $to];
        $w1  = ['f' => $from, 't' => addDaysISO($to, 1)];
        $accrued = 0.0;
        $in  = ['cash' => 0.0, 'online' => 0.0, 'paper' => 0.0, 'refund' => 0.0, 'parcel' => 0.0, 'orders' => 0.0, 'other' => 0.0];
        $ex  = array_fill_keys(array_keys(self::GROUPS), 0.0);
        foreach (CounterBook::range($from, $to)['rows'] as $r) { $in['cash'] += (float) $r['cash']; $in['online'] += (float) $r['online']; }
        foreach (self::q("SELECT COALESCE(SUM(amount), 0) AS s FROM offline_tickets WHERE booking_id IS NULL AND status <> 'void' AND created_at >= :f AND created_at < :t", $w1) as $r) { $in['paper'] = (float) $r['s']; }
        $back = self::q("SELECT id, booking_id, amount FROM refunds WHERE status = 'paid' AND paid_at >= :f AND paid_at < :t", $w1);
        $in['refund'] = array_sum(array_map(static fn(array $r): float => (float) $r['amount'], $back)) - self::heldPart($back);
        foreach (self::q("SELECT COALESCE(SUM(b.refund_amount), 0) AS s FROM bookings b WHERE b.refund_status = 'processed' AND b.cancelled_at >= :f AND b.cancelled_at < :t
                AND NOT EXISTS (SELECT 1 FROM refunds x WHERE x.booking_id = b.id)", $w1) as $r) { $in['refund'] += (float) $r['s']; }   // settled before the refund desk existed
        foreach (self::q("SELECT currency, SUM(amount) AS s FROM parcels WHERE pay = 'paid' AND status <> 'cancelled' AND created_at >= :f AND created_at < :t GROUP BY currency", $w1) as $r) { $in['parcel'] += self::inrOf((float) $r['s'], $r['currency']); }
        foreach (self::q("SELECT currency, SUM(amount) AS s FROM parcels WHERE pay = 'to_pay' AND status = 'delivered' AND delivered_at >= :f AND delivered_at < :t GROUP BY currency", $w1) as $r) { $in['parcel'] += self::inrOf((float) $r['s'], $r['currency']); }   // the receiver paid on delivery
        foreach (self::q("SELECT o.currency, o.amount FROM orders o JOIN (SELECT order_id, MIN(created_at) AS paid_at FROM order_events WHERE status = 'paid' GROUP BY order_id) x ON x.order_id = o.id
                WHERE o.status <> 'cancelled' AND x.paid_at >= :f AND x.paid_at < :t", $w1) as $r) { $in['orders'] += self::inrOf((float) $r['amount'], $r['currency']); }

        foreach (self::q('SELECT * FROM trip_expenses WHERE expense_date BETWEEN :f AND :t', $w) as $r) {
            $ex['diesel'] += (float) $r['diesel'];
            $ex['road']   += (float) $r['toll'];
            $ex['staff']  += (float) $r['driver_pay'];
            $misc = (float) $r['misc'];
            $cat  = (string) ($r['category'] ?? '');
            $tag  = preg_match('/^\[(\w+)\]/', (string) $r['note'], $m) === 1 ? $m[1] : '';
            $ex[match (true) { $cat === 'repair' || $tag === 'repair' => 'maintenance', in_array($cat, ['staff_allowance', 'driver_allowance'], true) || $tag === 'salary' => 'staff',
                in_array($cat, ['parking', 'border'], true) => 'road', $tag === 'office' => 'office', default => 'other' }] += $misc;
        }
        /* a counter's costs that are not on a trip (a line with trip_expense_id is counted above); commission and refund lines are counted where they were earned / paid */
        $desk = [];
        foreach (self::q("SELECT desk_key, business_date, category, amount_inr, trip_expense_id FROM counter_day_lines WHERE kind = 'expense' AND deleted_at IS NULL AND business_date BETWEEN :f AND :t", $w) as $r) {
            if ((int) $r['trip_expense_id'] > 0 || in_array($r['category'], ['commission', 'refund'], true)) { continue; }
            $desk[$r['desk_key'] . '|' . $r['business_date'] . '|' . $r['category']] = true;
            $ex[match ((string) $r['category']) { 'diesel' => 'diesel', 'toll', 'parking', 'police', 'border' => 'road', 'driver_allowance', 'helper' => 'staff', 'repair' => 'maintenance',
                'office', 'tea', 'stationery', 'cleaning' => 'office', default => 'other' }] += (float) $r['amount_inr'];
        }
        /* the older shift screen: only a kind that desk's day account does not have that day, so one tea is not two */
        foreach (self::q("SELECT x.category, x.amount, s.currency, s.counter_code, s.admin_id, DATE(s.opened_at) AS d FROM counter_shift_expenses x JOIN counter_shifts s ON s.id = x.shift_id
                WHERE x.category <> 'refund' AND s.opened_at >= :f AND s.opened_at < :t", $w1) as $r) {
            $k = ((string) $r['counter_code'] !== '' ? $r['counter_code'] : 'AG:' . $r['admin_id']) . '|' . $r['d'] . '|' . $r['category'];
            if (!isset($desk[$k])) { $ex[in_array($r['category'], ['tea', 'stationery', 'cleaning'], true) ? 'office' : 'other'] += self::inrOf((float) $r['amount'], $r['currency']); }
        }
        foreach (self::q('SELECT currency, SUM(cost) AS s FROM vehicle_maintenance WHERE deleted_at IS NULL AND service_date BETWEEN :f AND :t GROUP BY currency', $w) as $r) { $ex['maintenance'] += self::inrOf((float) $r['s'], $r['currency']); }
        foreach (self::q('SELECT currency, SUM(gross + bonus - other_deduction) AS s FROM staff_salary_payments WHERE paid_on BETWEEN :f AND :t GROUP BY currency', $w) as $r) { $ex['staff'] += self::inrOf((float) $r['s'], $r['currency']); }
        foreach (self::q("SELECT SUM(CASE WHEN entry_type = 'adjustment' AND ref LIKE 'SALARY%' THEN amount ELSE 0 END) AS sal, SUM(CASE WHEN entry_type <> 'adjustment' THEN amount ELSE 0 END) AS com,
                SUM(CASE WHEN entry_type = 'adjustment' AND account = 'commission' AND COALESCE(ref, '') NOT LIKE 'SALARY%' THEN amount ELSE 0 END) AS adj FROM agent_ledger
                WHERE created_at >= :f AND created_at < :t AND ((account = 'commission' AND entry_type IN ('commission','commission_void')) OR (entry_type = 'adjustment' AND ref LIKE 'SALARY%')
                  OR (account = 'commission' AND entry_type = 'adjustment' AND COALESCE(ref, '') NOT LIKE 'ADVANCE%'))", $w1) as $r) {   // adj: bonuses, corrections, a discount charged to the agent
            $ex['staff'] += (float) $r['sal'];
            $ex['commission'] += (float) $r['com'] + (float) $r['adj'];
            $accrued = (float) $r['com'];
        }
        if (self::ready()) {
            foreach (self::q('SELECT kind, SUM(amount_inr) AS s FROM money_entries WHERE voided_at IS NULL AND entry_date BETWEEN :f AND :t GROUP BY kind', $w) as $r) {
                $k = self::KINDS[(string) $r['kind']] ?? null;
                if ($k === null) { continue; }   // a transfer
                if ($k[1] === 'income')  { $in['other'] += (float) $r['s']; }
                if ($k[1] === 'expense') { $ex[$k[2]] += (float) $r['s']; }
            }
        }
        $ticket = $in['cash'] + $in['online'] + $in['paper'] - $in['refund'];
        $other  = $in['parcel'] + $in['orders'] + $in['other'];
        $cost   = array_sum($ex);
        $r2 = static fn(float $v): float => round($v, 2);
        return ['from' => $from, 'to' => $to, 'in' => array_map($r2, $in), 'out' => array_map($r2, $ex), 'ticket' => $r2($ticket), 'other' => $r2($other),
            'income' => $r2($ticket + $other), 'expense' => $r2($cost), 'accrued' => $r2($accrued), 'net' => $r2($ticket + $other - $cost)];
    }

    /** Costs and income the older Accounting page cannot see (desk-only costs, maintenance, this book). @return array{income: float, expense: float} */
    public static function beyondAccounting(string $from, string $to): array
    {
        $p = self::profit($from, $to);
        $w = ['f' => $from, 't' => $to];
        $w1 = ['f' => $from, 't' => addDaysISO($to, 1)];
        $known = (float) (self::q('SELECT COALESCE(SUM(diesel + toll + driver_pay + misc), 0) AS s FROM trip_expenses WHERE expense_date BETWEEN :f AND :t', $w)[0]['s'] ?? 0);
        foreach (self::q('SELECT currency, SUM(gross + bonus - other_deduction) AS s FROM staff_salary_payments WHERE paid_on BETWEEN :f AND :t GROUP BY currency', $w) as $r) { $known += self::inrOf((float) $r['s'], $r['currency']); }
        $known += (float) (self::q("SELECT COALESCE(SUM(amount), 0) AS s FROM agent_ledger WHERE created_at >= :f AND created_at < :t AND entry_type = 'adjustment' AND ref LIKE 'SALARY%'", $w1)[0]['s'] ?? 0);
        return ['income' => $p['other'], 'expense' => round($p['expense'] - $p['accrued'] - $known, 2)];
    }

    /** Pieces of a period for the table: days up to 31, else weeks up to 26 weeks, else months. @return list<array{0: string, 1: string}> */
    public static function pieces(string $from, string $to, string $by = ''): array
    {
        $n  = (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1;
        $by = in_array($by, ['day', 'week', 'month'], true) ? $by : ($n <= 31 ? 'day' : ($n <= 100 ? 'week' : 'month'));
        if ($by === 'day' && $n > 62) { $by = 'week'; }
        if ($by === 'week' && $n > 371) { $by = 'month'; }
        $out = [];
        for ($d = $from; $d <= $to && count($out) < 64;) {
            $end = match ($by) { 'day' => $d, 'week' => addDaysISO($d, 7 - (int) date('N', strtotime($d))), default => date('Y-m-t', strtotime($d)) };
            $end = min($end, $to);
            $out[] = [$d, $end];
            $d = addDaysISO($end, 1);
        }
        return $out;
    }

    /** Money still to come in and still to pay, today. @return array<string, float> */
    public static function dues(): array
    {
        require_once __DIR__ . '/moneysummary.php';
        $m = MoneySummary::window(todayISO(), todayISO());
        $o = ['cod' => $m['codOutstanding'], 'held' => $m['agentCash'], 'verify' => 0.0, 'refund' => 0.0, 'payout' => 0.0, 'supplier' => 0.0, 'parcel' => 0.0];
        foreach (self::q("SELECT currency, SUM(amount) AS s FROM parcels WHERE pay = 'to_pay' AND status NOT IN ('cancelled','delivered') GROUP BY currency", []) as $r) { $o['parcel'] += self::inrOf((float) $r['s'], $r['currency']); }
        foreach (self::q("SELECT COALESCE(SUM(p.amount), 0) AS s FROM payments p JOIN bookings b ON b.id = p.booking_id WHERE p.status = 'pending' AND b.status = 'pending' AND COALESCE(p.utr_number, '') <> ''", []) as $r) { $o['verify'] = (float) $r['s']; }
        foreach (self::q("SELECT COALESCE(SUM(b.refund_amount), 0) AS s FROM bookings b WHERE b.refund_status = 'pending' AND b.refund_amount > 0", []) as $r) { $o['refund'] += (float) $r['s']; }
        foreach (self::q("SELECT COALESCE(SUM(amount), 0) AS s FROM refunds WHERE status = 'approved'", []) as $r) { $o['refund'] += (float) $r['s']; }
        foreach (self::q("SELECT COALESCE(SUM(amount), 0) AS s FROM agent_payout_requests WHERE status = 'open'", []) as $r) { $o['payout'] = (float) $r['s']; }
        if (self::ready()) { require_once __DIR__ . '/storebook.php'; $o['supplier'] = array_sum(array_map(static fn(array $s): float => max(0.0, (float) $s['due']), StoreBook::suppliers())); }
        return $o;
    }

    /** Counter drawers in the period: what the counts were short or over, and the days still not closed. @return array<string, mixed> */
    public static function drawers(string $from, string $to): array
    {
        $o = ['short' => 0.0, 'over' => 0.0, 'days' => 0, 'spent' => 0.0];
        foreach (self::q('SELECT * FROM counter_day_close WHERE business_date BETWEEN :f AND :t', ['f' => $from, 't' => $to]) as $r) {
            $v = self::inrOf((float) ($r['variance'] ?? 0), (string) ($r['currency'] ?? 'INR'));
            $o['days']++;
            $o[$v < 0 ? 'short' : 'over'] += abs($v);
        }
        foreach (self::q("SELECT COALESCE(SUM(amount_inr), 0) AS s FROM counter_day_lines WHERE kind = 'expense' AND deleted_at IS NULL AND business_date BETWEEN :f AND :t", ['f' => $from, 't' => $to]) as $r) { $o['spent'] = (float) $r['s']; }
        return $o;
    }
}
