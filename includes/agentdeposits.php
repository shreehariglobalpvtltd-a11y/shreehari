<?php
/**
 * =====================================================================
 *  includes/agentdeposits.php — AgentDeposits: "🏦 कम्पनीलाई तिर्नुहोस् ·
 *  Pay the company" for an agent, and the office's check of it
 *  (30 Nov 2026, bank1 - owner: "customer agent dubai portal ma banking
 *  system jodna").
 *
 *  THE AGENT (admin/agent-home.php card + admin/agent-deposits.php):
 *    - sees what they owe the office (AgentWallet cash held, overdue days),
 *    - the company's way to pay for THEIR desk's country:
 *        India  = a UPI QR with the amount and the note "AGT0027" (their
 *                 reference, refFor()) + the UPI id;
 *        Nepal  = the Nepal QR of their desk, else the NP default (PayQr),
 *                 "Remarks मा AGT0027 लेख्नुहोस्" and the रू amount;
 *        both   = the company bank account (CompanyBank) when one is set up;
 *    - reports the payment: amount, UTR / transaction id (required, never
 *      reused anywhere), date, an optional screenshot, a note -> one
 *      agent_deposits row 'pending' + an office bell. They see their own
 *      list with its status. NOTHING is written to the agent ledger.
 *
 *  THE OFFICE (admin/agent-deposits.php, commissions.pay / super-admin):
 *    - every pending deposit with what the bank shows: a bank_credits row
 *      with the same UTR, or the agent's AGT code in the remarks and the
 *      same amount = "🏦 बैंकमा देखियो · seen in bank" (a SUGGESTION only);
 *    - Confirm = ONE AgentWallet cash_handover row (ref AGD-<id>, audited),
 *      under a row lock: a double click or a second tab finds the deposit
 *      no longer pending and writes nothing ("nothing written twice");
 *    - Reject = with a reason. The agent can never confirm their own (an
 *      agent role can never confirm at all).
 *
 *  THE BANK LEDGER (PayCredits, includes/paycredits.php): a credit with NO
 *  PNR whose remarks carry an AGT code, or whose transaction id is a pending
 *  deposit's UTR, is linked to that deposit (bank_credit_id) and kept
 *  'unmatched' with a note for a person - it is never offered to a customer
 *  booking by its amount, and never confirms anything by itself.
 *
 *  Quietly off (ready() = false) until database/upgrade-2026-11-30-bank1-agent-deposits.sql runs.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class AgentDeposits
{
    /** Most deposits one agent may have waiting for the office at once. */
    public const MAX_PENDING = 5;
    /** The largest single report, per currency (a bigger figure is a typo, or belongs at the office). */
    public const MAX_AMOUNT = ['INR' => 500000.0, 'NPR' => 800000.0];
    /** How far back the "paid on" date may be. */
    public const BACK_DAYS = 60;
    /** agent_ledger.ref of the handover a Confirm writes: 'AGD-<deposit id>'. */
    public const LEDGER_PREFIX = 'AGD-';

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = Database::fetch("SHOW TABLES LIKE 'agent_deposits'") !== null;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function flush(): void
    {
        self::$ready = null;
    }

    /* =================================================================
     *  bank2 (30 Nov 2026, owner: "Yes, merge them") - ONE pay-the-company system.
     *  The /me/ "Pay company" sheet, the WhatsApp member "jama <amount> UTR …" and the office's
     *  WhatsApp deposits / jama ok / jama no all go to agent_deposits here; the office confirms in
     *  one place (admin/agent-deposits.php, or the same row from WhatsApp). The older
     *  ap_deposit_requests queue is kept read-only (a legacy row still open can be decided on the
     *  Team page). Rollback: setting ap_deposit_legacy_on = 1 brings the old write path back exactly.
     * ================================================================= */

    /** The rollback switch (ap_deposit_legacy_on, default 0): 1 = members' reports go to the old ap_deposit_requests again. */
    public static function legacyOn(): bool
    {
        try {
            return Settings::getBool('ap_deposit_legacy_on', false);
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Every member report goes here (the migration ran and the rollback switch is off). */
    public static function merged(): bool
    {
        return !self::legacyOn() && self::ready();
    }

    /**
     * May this person report money they paid to the company? The members who could use the old
     * "Pay company" (the /me/ wallet): an agent, a counter, or a staff member who holds company cash
     * (has agent-ledger rows). Never a super-admin (the company itself), never an empty / unknown login.
     */
    public static function mayPay(int $adminId): bool
    {
        if ($adminId <= 0) {
            return false;
        }
        try {
            $role = (string) Database::scalar('SELECT role FROM admins WHERE id = :a', ['a' => $adminId], '');
            if ($role === 'agent' || $role === 'counter') {
                return true;
            }
            if ($role === '' || in_array($role, ['superadmin', 'super_admin'], true)) {
                return false;
            }
            return Database::exists('SELECT 1 FROM agent_ledger WHERE agent_admin_id = :a LIMIT 1', ['a' => $adminId]);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * bank2 review (30 Nov 2026): may this admin DECIDE (Confirm / Reject) deposits? The page's own rule
     * (admin/agent-deposits.php $canDecide) for a person by id - the WhatsApp desk has no session: a
     * super-admin, or a role whose permissions (the code's list with the super-admin's matrix ticks,
     * Auth::rolePermissions) or the person's own extra permissions hold commissions.pay. Never an agent
     * role, never an inactive / unknown login.
     */
    public static function mayDecide(int $adminId): bool
    {
        return self::holds($adminId, 'commissions.pay');
    }

    /** bank2 review: may this admin SEE the deposits queue (the page: commissions.view, or the right to decide)? */
    public static function mayView(int $adminId): bool
    {
        return self::holds($adminId, 'commissions.view') || self::holds($adminId, 'commissions.pay');
    }

    private static function holds(int $adminId, string $perm): bool
    {
        if ($adminId <= 0) {
            return false;
        }
        try {
            $a = Database::fetch('SELECT role, permissions, is_active FROM admins WHERE id = :i', ['i' => $adminId]);
            if ($a === null || (int) ($a['is_active'] ?? 0) !== 1) {
                return false;
            }
            $role = (string) $a['role'];
            if ($role === 'superadmin') {
                return true;
            }
            if ($role === '' || $role === 'agent') {
                return false;
            }
            return in_array($perm, Auth::rolePermissions($role), true) || in_array($perm, jsonColumn($a['permissions'] ?? null), true);
        } catch (Throwable $e) {
            return false;
        }
    }

    /** "AGD-12": the reference a member and the office both use for one deposit. */
    public static function refOf(int $id): string
    {
        return self::LEDGER_PREFIX . $id;
    }

    /* =================================================================
     *  bank2 review (30 Nov 2026): the older "I paid" request and an agent deposit may be the SAME money.
     *  A /me/ report with only a screenshot (ap_deposit_requests, no UTR) and the member's later
     *  "jama 2000 UTR …" (agent_deposits) are two rows for one transfer - confirming both would write
     *  the cash handover twice. A pair "may be the same" when it is the same member, the same INR amount
     *  (an NPR deposit: within 5 %), the older request carries NO UTR, both are still alive (request open
     *  or confirmed, deposit pending or confirmed) and they were reported within TWIN_DAYS of each other.
     *  The office then has to say "not the same money" (a tick on the page) before the second one counts;
     *  the WhatsApp desk sends such a pair to the page. The same UTR on both is never allowed at all.
     * ================================================================= */

    /** Days between an older "I paid" request and a deposit inside which the same amount may be the same money. */
    public const TWIN_DAYS = 60;

    /** Same INR amount? (an NPR deposit was converted at a rate: 5 % either way) */
    private static function sameInr(float $legacyInr, float $depInr, string $depCurrency): bool
    {
        $tol = $depCurrency === 'NPR' ? max(0.01, round($legacyInr * 0.05, 2)) : 0.01;
        return abs(round($legacyInr, 2) - round($depInr, 2)) <= $tol;
    }

    /**
     * The agent deposits that may be the same money as this older "I paid" request (an ap_deposit_requests
     * row): the request's UTR on a deposit (sameUtr - never both), or - a request with no UTR - a deposit
     * of the member pending / confirmed with the same INR amount reported within TWIN_DAYS of it.
     * @param array<string,mixed> $legacy
     * @return list<array<string,mixed>> agent_deposits rows (+ 'sameUtr' bool)
     */
    public static function twinsOfLegacy(array $legacy): array
    {
        if (!self::ready() || (int) ($legacy['admin_id'] ?? 0) <= 0) {
            return [];
        }
        $out = [];
        try {
            $lu = self::normUtr((string) ($legacy['utr'] ?? ''));
            if (strlen($lu) >= 6) {
                foreach (Database::fetchAll("SELECT * FROM agent_deposits WHERE utr = :u AND status <> 'rejected' LIMIT 5", ['u' => $lu]) as $d) {
                    $out[] = $d + ['sameUtr' => true];
                }
                return $out;   // a request WITH a UTR is another transfer than a deposit with another UTR
            }
            $at = strtotime((string) ($legacy['created_at'] ?? '')) ?: time();
            $rows = Database::fetchAll(
                "SELECT * FROM agent_deposits
                  WHERE agent_admin_id = :a AND status IN ('pending', 'confirmed')
                    AND created_at BETWEEN :f AND :t ORDER BY id ASC LIMIT 50",
                ['a' => (int) $legacy['admin_id'], 'f' => date('Y-m-d H:i:s', $at - self::TWIN_DAYS * 86400), 't' => date('Y-m-d H:i:s', $at + self::TWIN_DAYS * 86400)]);
            foreach ($rows as $d) {
                if (self::sameInr((float) ($legacy['amount'] ?? 0), (float) $d['amount_inr'], (string) $d['currency'])) {
                    $out[] = $d + ['sameUtr' => false];
                }
            }
        } catch (Throwable $e) {
            Logger::warning('AgentDeposits: twin check (legacy) failed', ['err' => $e->getMessage()], 'agent');
        }
        return $out;
    }

    /**
     * The reverse: the member's older "I paid" requests (open or confirmed, NO UTR, the same INR amount,
     * reported within TWIN_DAYS) that may be the same money as this deposit.
     * @param array<string,mixed> $dep an agent_deposits row
     * @return list<array<string,mixed>> ap_deposit_requests rows
     */
    public static function legacyTwinsOf(array $dep): array
    {
        if (!self::tableExists('ap_deposit_requests') || (int) ($dep['agent_admin_id'] ?? 0) <= 0) {
            return [];
        }
        try {
            $at = strtotime((string) ($dep['created_at'] ?? '')) ?: time();
            $rows = Database::fetchAll(
                "SELECT * FROM ap_deposit_requests
                  WHERE admin_id = :a AND status IN ('open', 'confirmed') AND (utr IS NULL OR TRIM(utr) = '')
                    AND created_at BETWEEN :f AND :t ORDER BY id ASC LIMIT 50",
                ['a' => (int) $dep['agent_admin_id'], 'f' => date('Y-m-d H:i:s', $at - self::TWIN_DAYS * 86400), 't' => date('Y-m-d H:i:s', $at + self::TWIN_DAYS * 86400)]);
        } catch (Throwable $e) {
            Logger::warning('AgentDeposits: twin check (deposit) failed', ['err' => $e->getMessage()], 'agent');
            return [];
        }
        return array_values(array_filter($rows, static fn(array $r): bool =>
            self::sameInr((float) $r['amount'], (float) ($dep['amount_inr'] ?? 0), (string) ($dep['currency'] ?? 'INR'))));
    }

    /** "#40 ₹2,000 (open)" - an older request as the office sees it next to a deposit. */
    public static function legacyLabel(array $r): string
    {
        return '#' . (int) $r['id'] . ' ' . inr((float) $r['amount']) . ' · ' . strtoupper((string) ($r['method'] ?? ''))
            . ' · ' . ((string) $r['status'] === 'open' ? 'खुला · open' : 'Confirmed') . ' · ' . substr((string) ($r['created_at'] ?? ''), 0, 10);
    }

    /** One member's deposits still waiting for the office (oldest first). @return list<array<string,mixed>> */
    public static function pendingFor(int $agentId): array
    {
        if (!self::ready() || $agentId <= 0) {
            return [];
        }
        return Database::fetchAll(
            "SELECT d.*, a.full_name AS member_name FROM agent_deposits d LEFT JOIN admins a ON a.id = d.agent_admin_id
              WHERE d.agent_admin_id = :a AND d.status = 'pending' ORDER BY d.id ASC LIMIT 50", ['a' => $agentId]);
    }

    private static function boot(): void
    {
        foreach (['agentwallet.php', 'counterdesk.php', 'payqr.php', 'companybank.php', 'paycredits.php'] as $f) {
            if (is_file(__DIR__ . '/' . $f)) {
                require_once __DIR__ . '/' . $f;
            }
        }
    }

    /* =================================================================
     *  Who, how much, where to pay
     * ================================================================= */

    /** The agent's bank reference: "AGT0027" (no SHG number yet: "AGTID<admin id>"). */
    public static function refFor(int $adminId): string
    {
        self::boot();
        $code = AgentWallet::agentCodeFor($adminId);
        return $code !== null ? 'AGT' . str_pad((string) $code, 4, '0', STR_PAD_LEFT) : 'AGTID' . $adminId;
    }

    /**
     * The agent a free text (bank remarks) names, or null: "AGT0027" / "AGT 27" / "agt-0027",
     * "AGTID15", and the older pay-in QR's "SHG SHG-0027" (only the four-digit SHG-dddd form,
     * after every PNR is taken out, so SHG-2026-00842 is never read as agent 2026). Only an
     * agent row counts; the company's own code (company_agent_code) is never an agent deposit.
     */
    public static function agentIn(string $text): ?int
    {
        self::boot();
        $t = strtoupper($text);
        if ($t === '') {
            return null;
        }
        /* (?<![A-Z]) - "AGT" must start a word: "PRAGATI 12" / "MAGT12" never name an agent */
        if (preg_match('/(?<![A-Z])AGT[\s\-_:#.]*ID[\s\-_:#.]*(\d{1,9})(?!\d)/', $t, $m) === 1) {
            $id = (int) $m[1];
            return AgentWallet::isAgentRow($id) ? $id : null;
        }
        $code = null;
        if (preg_match('/(?<![A-Z])AGT[\s\-_:#.]*0*(\d{1,4})(?!\d)/', $t, $m) === 1) {
            $code = (int) $m[1];
        } else {
            $noPnr = (string) preg_replace('/SHG[\s\-_]*(?:19|20)\d{2}[\s\-_]*\d{4,5}/', ' ', $t);
            if (preg_match('/SHG-(\d{4})(?![\d]|-\d)/', $noPnr, $m) === 1) {
                $code = (int) $m[1];
            }
        }
        if ($code === null || $code < 1) {
            return null;
        }
        if (preg_match('/(\d+)$/', Settings::getString('company_agent_code', 'SHG-0001'), $co) === 1 && (int) $co[1] === $code) {
            return null;
        }
        $id = AgentWallet::adminForAgentCode($code);
        return $id !== null && AgentWallet::isAgentRow($id) ? $id : null;
    }

    /**
     * The agent's country: their desk's (India INR unless the desk sells in NPR). An agent with NO
     * desk (most AgentPro sign-ups) goes by their own country - admin_profiles.country_code '977',
     * else a +977 phone - and is India only when neither says Nepal.
     * @return array{country:string, currency:string, rate:float, desk:string}
     */
    public static function countryFor(int $adminId): array
    {
        self::boot();
        $desk = '';
        $cur  = 'INR';
        $rate = 1.0;
        try {
            if (class_exists('CounterDesk')) {
                $desk = (string) (CounterDesk::forAdmin($adminId)['code'] ?? '');
                if ($desk !== '') {
                    $cur  = CounterDesk::currency($desk) === 'NPR' ? 'NPR' : 'INR';
                    $rate = $cur === 'NPR' ? CounterDesk::rate($desk) : 1.0;
                }
            }
            if ($desk === '' && self::nepalPerson($adminId)) {
                $cur  = 'NPR';
                $rate = Settings::getFloat('npr_per_inr', defined('NPR_PER_INR') ? (float) NPR_PER_INR : 1.6);
            }
        } catch (Throwable $e) {
            $desk = '';
            $cur  = 'INR';
            $rate = 1.0;
        }
        return ['country' => $cur === 'NPR' ? 'NP' : 'IN', 'currency' => $cur, 'rate' => $rate > 0 ? round($rate, 4) : 1.6, 'desk' => $desk];
    }

    /** No desk: does the agent's own profile / phone say Nepal? (country_code '977', else a +977 number) */
    private static function nepalPerson(int $adminId): bool
    {
        try {
            $p = Database::fetch(
                'SELECT a.phone, p.country_code, p.display_phone, p.whatsapp
                   FROM admins a LEFT JOIN admin_profiles p ON p.admin_id = a.id
                  WHERE a.id = :a', ['a' => $adminId]);
        } catch (Throwable $e) {
            $p = null;   // an older admin_profiles: no country column
            try {
                $p = Database::fetch('SELECT phone FROM admins WHERE id = :a', ['a' => $adminId]);
            } catch (Throwable $e2) {
                $p = null;
            }
        }
        if ($p === null) {
            return false;
        }
        $cc = trim((string) ($p['country_code'] ?? ''));
        if ($cc === '977') {
            return true;
        }
        if ($cc === '91') {
            return false;
        }
        foreach (['phone', 'whatsapp', 'display_phone'] as $k) {
            $c = resolvePhoneCountry('', (string) ($p[$k] ?? ''));
            if ($c !== '') {
                return $c === 'NP';
            }
        }
        return false;
    }

    /**
     * What the agent owes the office right now (the cash account; INR) and how late it is.
     * @return array{cash:float, overdue:int}
     */
    public static function owed(int $adminId): array
    {
        self::boot();
        $cash = 0.0;
        $late = 0;
        try {
            $cash = max(0.0, round((float) AgentWallet::balances($adminId)['cash'], 2));
            $late = AgentWallet::settlementOverdueDays($adminId);
        } catch (Throwable $e) {
            // a bare database: nothing owed
        }
        return ['cash' => $cash, 'overdue' => $late];
    }

    /** "₹1,500" / "रू 2,400" */
    public static function money(string $currency, float $amount): string
    {
        return $currency === 'NPR'
            ? 'रू ' . number_format($amount, abs($amount - round($amount)) < 0.005 ? 0 : 2)
            : inr($amount);
    }

    /**
     * The company's way to pay for this agent: UPI (India) or the Nepal QR, plus the bank account.
     * $amount is in the agent's own currency (0 = a QR without an amount).
     *
     * @return array{country:string, currency:string, ref:string, amount:float,
     *               upi:?array{id:string,name:string,uri:string,qr:string},
     *               np:?array{qr:string,kind:string,payee:string,note:string},
     *               bank:list<array{0:string,1:string}>}
     */
    public static function payWays(int $adminId, float $amount = 0.0): array
    {
        self::boot();
        $c   = self::countryFor($adminId);
        $ref = self::refFor($adminId);
        $amount = max(0.0, round($amount, 2));
        $upi = null;
        $np  = null;
        if ($c['country'] === 'IN') {
            $id = trim(Settings::getString('upi_id', ''));
            if ($id !== '') {
                $name = Settings::getString('upi_name', Settings::getString('company_name', defined('APP_NAME') ? APP_NAME : 'S Hari'));
                $uri  = $amount > 0
                    ? upiLink($id, $name, $amount, $ref)
                    : 'upi://pay?' . http_build_query(['pa' => $id, 'pn' => $name, 'cu' => 'INR', 'tn' => $ref]);
                $qr = '';
                try {
                    if (!class_exists('QrCode') && is_file(__DIR__ . '/qr.php')) {
                        require_once __DIR__ . '/qr.php';
                    }
                    $qr = class_exists('QrCode') ? QrCode::dataUri($uri, 6, 3) : '';
                } catch (Throwable $e) {
                    $qr = '';
                }
                $upi = ['id' => $id, 'name' => $name, 'uri' => $uri, 'qr' => $qr];
            }
        } elseif (class_exists('PayQr')) {
            try {
                $r  = PayQr::resolve(['counter_code' => $c['desk']], 'NP');
                $qr = $r['row'] !== null ? PayQr::dataUri($r['row']) : '';
                if ($qr === '' && (string) $r['file'] !== '' && is_file((string) $r['file'])) {
                    $raw = (string) @file_get_contents((string) $r['file']);
                    $qr  = $raw !== '' ? 'data:' . ((function_exists('mime_content_type') ? (string) @mime_content_type((string) $r['file']) : '') ?: 'image/png') . ';base64,' . base64_encode($raw) : '';
                }
                $kind  = trim((string) $r['kind']) !== '' ? (string) $r['kind'] : 'eSewa';
                $payee = PayQr::payeeTypeable($kind, (string) $r['payee']) ? (string) $r['payee'] : '';
                if ($qr !== '' || $payee !== '') {
                    $np = ['qr' => $qr, 'kind' => $kind, 'payee' => $payee,
                           'note' => 'Remarks मा ' . $ref . ' लेख्नुहोस् · Write ' . $ref . ' in remarks'];
                }
            } catch (Throwable $e) {
                $np = null;
            }
        }
        $bank = class_exists('CompanyBank') ? CompanyBank::rows($c['country']) : [];
        return ['country' => $c['country'], 'currency' => $c['currency'], 'ref' => $ref, 'amount' => $amount,
                'upi' => $upi, 'np' => $np, 'bank' => $bank];
    }

    /* =================================================================
     *  The agent reports a payment
     * ================================================================= */

    /** A UTR / transaction id as stored: upper-case, letters and digits only. */
    public static function normUtr(string $raw): string
    {
        return substr((string) preg_replace('/[^A-Z0-9]/', '', strtoupper($raw)), 0, 40);
    }

    private static function tableExists(string $t): bool
    {
        static $seen = [];
        if (!array_key_exists($t, $seen)) {
            try {
                $seen[$t] = Database::exists('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t', ['t' => $t]);
            } catch (Throwable $e) {
                $seen[$t] = false;
            }
        }
        return $seen[$t];
    }

    /** A rejected deposit's stored UTR carries "-R<id>" (so the real one can be reported again); shown without it. */
    public static function displayUtr(string $stored): string
    {
        return (string) preg_replace('/-R\d+$/', '', $stored);
    }

    /**
     * '' when $utr (normalised) is a believable bank / UPI / wallet transaction id for this
     * country, else why not. India: 10+ letters/digits (UPI RRN 12 digits, NEFT/IMPS 12-22);
     * Nepal: 6+ (eSewa / Fonepay codes are shorter). Both: at least 3 digits - a word such as
     * "PHONEPE" or "PAYMENTFROM" is never a UTR - and not one digit repeated.
     */
    public static function utrProblem(string $utr, string $country = 'IN'): string
    {
        $min = $country === 'NP' ? 6 : 10;
        $digits = (string) preg_replace('/\D/', '', $utr);
        if (strlen($utr) < $min || strlen($digits) < 3) {
            return 'UTR / Transaction ID मिलेन — बैंक / app को रसिदमा भएको पूरा नम्बर लेख्नुहोस् (कम्तीमा ' . $min . ' अक्षर, अंक सहित) · enter the full transaction number from the bank / app receipt (' . $min . '+ characters with digits)';
        }
        if (preg_match('/^(.)\1+$/', $utr) === 1 || (strlen($digits) >= 8 && preg_match('/^(\d)\1+$/', $digits) === 1)) {
            return 'यो UTR बनावटी जस्तो छ · this UTR looks made up';
        }
        return '';
    }

    /**
     * Is $utr (normalised) in this bank text as a WHOLE token - between non-letters/digits, never
     * part of a longer word or number? "UPI/433512345678/PAYMENT FROM PHONEPE" holds 433512345678,
     * not "PHONEPE5" nor "3351234".
     */
    public static function utrInText(string $utr, string $text): bool
    {
        if ($utr === '' || $text === '') {
            return false;
        }
        $tokens = preg_split('/[^A-Z0-9]+/', strtoupper($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return in_array($utr, $tokens, true);
    }

    /** An SQL expression: $col upper-cased without spaces / - / _ . (the normUtr spelling of a typed UTR). */
    private static function sqlNorm(string $col): string
    {
        return "UPPER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM($col), ' ', ''), '-', ''), '/', ''), '_', ''), '.', ''))";
    }

    /**
     * mod1 (3 Dec 2026, review): the service order (parcel ...) whose payment proof is this UTR -
     * any spelling - as its order number, or ''. So a transaction number first used on an order
     * is never claimed again on a ticket, a deposit or the ledger (the order side already checks
     * those). '' before the mod1 migration (no orders table); never throws.
     */
    public static function orderWithUtr(string $raw, int $exceptOrder = 0): string
    {
        $u = self::normUtr($raw);
        if (strlen($u) < 6 || !self::tableExists('orders')) {
            return '';
        }
        try {
            return (string) Database::scalar('SELECT order_no FROM orders WHERE payment_ref IS NOT NULL AND id <> :i
                                               AND (payment_ref = :u OR ' . self::sqlNorm('payment_ref') . ' = :u2) LIMIT 1',
                ['i' => $exceptOrder, 'u' => $u, 'u2' => $u], '');
        } catch (Throwable $e) {
            Logger::warning('AgentDeposits: order UTR check failed', ['err' => $e->getMessage()], 'payment');
            return '';
        }
    }

    /**
     * The agent deposit (not rejected) that already carries this UTR - any spelling - or 0.
     * For the CUSTOMER proof paths (BookingService::submitPaymentProof, CodPayClaim, WhatsApp
     * proof): a transfer an agent reported as their deposit is never also a ticket's payment.
     * 0 before the migration; never throws.
     */
    public static function depositWithUtr(string $raw): int
    {
        $u = self::normUtr($raw);
        if (strlen($u) < 6) {
            return 0;
        }
        try {
            return self::ready()
                ? (int) Database::scalar("SELECT id FROM agent_deposits WHERE utr = :u AND status <> 'rejected' LIMIT 1", ['u' => $u], 0)
                : 0;
        } catch (Throwable $e) {
            Logger::warning('AgentDeposits: customer UTR check failed', ['err' => $e->getMessage()], 'payment');
            return 0;
        }
    }

    /**
     * '' when this UTR is new everywhere money is recorded; else why it cannot be used again:
     * another agent deposit (not rejected), a member "I paid" request (not declined), a ticket
     * payment or a split-pay share (as typed - spaces / dashes - or as a bank credit's proof
     * reference GIME- / INBANK- / UPIAPI- / BANK-), a bank credit that already paid a ticket,
     * or an agent ledger row, or a service order (mod1 parcel - orders.payment_ref). Every side is
     * compared in the same normalised spelling.
     */
    public static function utrUsedElsewhere(string $utr, int $exceptDeposit = 0, int $exceptOrder = 0): string
    {
        $u = self::normUtr($utr);
        if ($u === '') {
            return '';
        }
        if (self::ready() && Database::exists("SELECT 1 FROM agent_deposits WHERE utr = :u AND id <> :i AND status <> 'rejected'", ['u' => $u, 'i' => $exceptDeposit])) {
            return 'यो UTR पहिले नै पठाइएको छ · this UTR was already reported';
        }
        try {
            if (self::tableExists('ap_deposit_requests')
                && Database::exists("SELECT 1 FROM ap_deposit_requests WHERE (utr = :u OR " . self::sqlNorm('utr') . " = :u2) AND status <> 'declined'", ['u' => $u, 'u2' => $u])) {
                return 'यो UTR "मैले तिरेँ" मा पहिले नै छ · this UTR is already on an "I paid" request';
            }
            $refs = ['u' => $u, 'n0' => $u, 'n1' => 'GIME' . $u, 'n2' => 'INBANK' . $u, 'n3' => 'UPIAPI' . $u, 'n4' => 'BANK' . $u];
            if (Database::exists('SELECT 1 FROM payments WHERE utr_number IS NOT NULL AND utr_number <> \'\'
                                     AND (utr_number = :u OR ' . self::sqlNorm('utr_number') . ' IN (:n0, :n1, :n2, :n3, :n4))', $refs)) {
                return 'यो UTR टिकटको भुक्तानीमा छ · this UTR is on a ticket payment';
            }
            if (self::tableExists('payment_shares')
                && Database::exists('SELECT 1 FROM payment_shares WHERE utr IS NOT NULL AND (utr = :u OR ' . self::sqlNorm('utr') . ' = :u2)', ['u' => $u, 'u2' => $u])) {
                return 'यो UTR टिकटको भुक्तानीमा छ · this UTR is on a ticket payment';
            }
            if (self::tableExists('bank_credits')
                && Database::exists("SELECT 1 FROM bank_credits WHERE (txn_id = :u OR " . self::sqlNorm('txn_id') . " = :u2)
                                        AND booking_id IS NOT NULL AND state IN ('matched','linked') AND acted_at IS NOT NULL", ['u' => $u, 'u2' => $u])) {
                return 'यो UTR ले टिकट तिरिसकेको छ · this bank transaction already paid a ticket';
            }
            if (Database::exists("SELECT 1 FROM agent_ledger WHERE (ref = :u OR " . self::sqlNorm('ref') . " = :u2) AND entry_type IN ('cash_handover','payout')", ['u' => $u, 'u2' => $u])) {
                return 'यो UTR एजेन्ट खातामा पहिले नै छ · this UTR is already in the agent ledger';
            }
            if (self::orderWithUtr($u, $exceptOrder) !== '') {
                return 'यो UTR सेवा अर्डर (पार्सल) मा पहिले नै छ · this UTR is already on a service order';
            }
        } catch (Throwable $e) {
            Logger::warning('AgentDeposits UTR check failed', ['err' => $e->getMessage()], 'agent');
        }
        return '';
    }

    /**
     * The agent reports a deposit. Never touches the ledger.
     *
     * @param array<string,mixed>      $in   amount, utr, paid_on (Y-m-d), note
     * @param array<string,mixed>|null $file a $_FILES row (optional screenshot)
     * @return int the new deposit id
     */
    public static function create(int $agentId, array $in, ?array $file, int $by): int
    {
        if (!self::ready()) {
            throw new RuntimeException('Migration upgrade-2026-11-30-bank1-agent-deposits.sql बाँकी · not set up yet');
        }
        self::boot();
        /* bank2: the same members as the old "Pay company" (agent, counter, staff holding company cash) */
        if ($agentId <= 0 || !self::mayPay($agentId)) {
            throw new RuntimeException('एजेन्ट / सदस्य मात्र · agents and members holding company cash only');
        }
        $c      = self::countryFor($agentId);
        $cur    = $c['currency'];
        $amount = round((float) str_replace(',', '', (string) ($in['amount'] ?? '0')), 2);
        if ($amount < 1) {
            throw new RuntimeException('तिरेको रकम लेख्नुहोस् · enter the amount you paid');
        }
        if ($amount > self::MAX_AMOUNT[$cur]) {
            throw new RuntimeException('एकपटकमा धेरै ठूलो रकम — अफिसमा भन्नुहोस् · too large for one entry, tell the office');
        }
        $utr = self::normUtr((string) ($in['utr'] ?? ''));
        $bad = self::utrProblem($utr, $c['country']);
        if ($bad !== '') {
            throw new RuntimeException($bad);
        }
        $paidOn = trim((string) ($in['paid_on'] ?? ''));
        $paidOn = $paidOn === '' ? todayISO() : $paidOn;
        if (!Security::isValidDate($paidOn) || $paidOn > todayISO() || $paidOn < addDaysISO(todayISO(), -self::BACK_DAYS)) {
            throw new RuntimeException('मिति मिलेन (आज वा ' . self::BACK_DAYS . ' दिनभित्र) · date must be today or within ' . self::BACK_DAYS . ' days');
        }
        $why = self::utrUsedElsewhere($utr);
        if ($why !== '') {
            throw new RuntimeException($why);
        }
        $open = (int) Database::scalar("SELECT COUNT(*) FROM agent_deposits WHERE agent_admin_id = :a AND status = 'pending'", ['a' => $agentId], 0);
        if ($open >= self::MAX_PENDING) {
            throw new RuntimeException(self::MAX_PENDING . ' वटा जम्मा अफिसको जाँचमा छन् — पहिले ती सकिनुपर्छ · ' . self::MAX_PENDING . ' deposits are already waiting for the office');
        }
        $proof = null;
        if ($file !== null && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if (!class_exists('AgentPro') && is_file(__DIR__ . '/agentpro.php')) {
                require_once __DIR__ . '/agentpro.php';
            }
            $proof = AgentPro::storePrivate($file, true)['path'];   // re-encoded JPG, random name, uploads/agents-kyc/ (denied to the web)
        }
        $amountInr = $cur === 'INR' ? $amount : round($amount / $c['rate'], 2);
        try {
            $id = (int) Database::insert('agent_deposits', [
                'agent_admin_id' => $agentId,
                'country'        => $c['country'],
                'currency'       => $cur,
                'amount'         => $amount,
                'amount_inr'     => $amountInr,
                'utr'            => $utr,
                'paid_on'        => $paidOn,
                'proof_file'     => $proof,
                'note'           => Security::clean((string) ($in['note'] ?? ''), 200) ?: null,
                'status'         => 'pending',
                'created_by'     => $by > 0 ? $by : null,
                'created_at'     => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            if (Database::exists("SELECT 1 FROM agent_deposits WHERE utr = :u AND status <> 'rejected'", ['u' => $utr])) {
                throw new RuntimeException('यो UTR पहिले नै पठाइएको छ · this UTR was already reported');
            }
            throw $e;
        }
        Logger::audit('agent.deposit_reported', 'admin', (string) $agentId, null,
            ['deposit' => $id, 'currency' => $cur, 'amount' => $amount, 'amount_inr' => $amountInr, 'utr' => $utr, 'paid_on' => $paidOn],
            'Agent says they paid the company (bank / UPI / QR)');
        $name = (string) Database::scalar('SELECT COALESCE(NULLIF(full_name, \'\'), username) FROM admins WHERE id = :a', ['a' => $agentId], '');
        self::bell('🏦 एजेन्ट जम्मा जाँच्नुहोस् · Agent deposit to check: ' . self::money($cur, $amount),
            $name . ' (' . self::refFor($agentId) . ') · UTR …' . substr($utr, -6) . ' · ' . $paidOn . ' — बैंकमा हेरेर Confirm / Reject.');
        /* bank2 review (30 Nov 2026): the office's WhatsApp alert, as the older "I paid" paths sent it (/me/ and
           WhatsApp "jama … UTR"): one place, so every report - agent card, /me/, WhatsApp - rings the office. */
        try {
            if (!class_exists('Notify') && is_file(__DIR__ . '/notify.php')) {
                require_once __DIR__ . '/notify.php';
            }
            if (class_exists('Notify')) {
                Notify::adminNote('🏦 जम्मा जाँच्नुहोस् · Payment to verify', [
                    'Member' => $name . ' (' . self::refFor($agentId) . ')',
                    'Amount' => self::money($cur, $amount) . ($cur !== 'INR' ? ' = ' . inr($amountInr) : ''),
                    'UTR'    => $utr,
                    'Ref'    => self::refOf($id),
                    'Open'   => appUrl('admin/agent-deposits.php'),
                ]);
            }
        } catch (Throwable $e) {
            Logger::warning('AgentDeposits: office alert failed', ['err' => $e->getMessage()], 'agent');
        }
        self::linkBank($id);
        return $id;
    }

    /* =================================================================
     *  Lists
     * ================================================================= */

    /** @return array<string,mixed>|null */
    public static function get(int $id): ?array
    {
        return self::ready() ? Database::fetch('SELECT * FROM agent_deposits WHERE id = :i', ['i' => $id]) : null;
    }

    /** One agent's own deposits, newest first. @return list<array<string,mixed>> */
    public static function listFor(int $agentId, int $limit = 20): array
    {
        if (!self::ready() || $agentId <= 0) {
            return [];
        }
        return Database::fetchAll(
            'SELECT d.*, ABS(l.amount) AS credited_inr
               FROM agent_deposits d LEFT JOIN agent_ledger l ON l.id = d.ledger_id
              WHERE d.agent_admin_id = :a ORDER BY d.id DESC LIMIT ' . max(1, min(200, $limit)),
            ['a' => $agentId]);
    }

    /**
     * What a confirmed deposit put on the ledger vs what the agent sent (INR): the office may have
     * credited only part (more than the cash held, or the NPR rate). short > 0 = not on the ledger.
     * @param array<string,mixed> $d a listFor / listOffice row
     * @return array{credited:float, short:float}
     */
    public static function creditedOf(array $d): array
    {
        $want = round((float) ($d['amount_inr'] ?? 0), 2);
        $got  = isset($d['credited_inr']) && $d['credited_inr'] !== null ? round((float) $d['credited_inr'], 2) : $want;
        return ['credited' => $got, 'short' => max(0.0, round($want - $got, 2))];
    }

    /** The office list (pending oldest first; decided newest first), with the agent's name. @return list<array<string,mixed>> */
    public static function listOffice(string $status = 'pending', int $limit = 100): array
    {
        if (!self::ready()) {
            return [];
        }
        $status = in_array($status, ['pending', 'confirmed', 'rejected'], true) ? $status : 'pending';
        return Database::fetchAll(
            'SELECT d.*, a.full_name, a.username, b.full_name AS decided_name, b.username AS decided_user, ABS(l.amount) AS credited_inr
               FROM agent_deposits d
               LEFT JOIN admins a ON a.id = d.agent_admin_id
               LEFT JOIN admins b ON b.id = d.decided_by
               LEFT JOIN agent_ledger l ON l.id = d.ledger_id
              WHERE d.status = :s
              ORDER BY d.id ' . ($status === 'pending' ? 'ASC' : 'DESC') . ' LIMIT ' . max(1, min(500, $limit)),
            ['s' => $status]);
    }

    public static function pendingCount(): int
    {
        try {
            return self::ready() ? (int) Database::scalar("SELECT COUNT(*) FROM agent_deposits WHERE status = 'pending'", [], 0) : 0;
        } catch (Throwable $e) {
            return 0;
        }
    }

    public static function statusLabel(string $s): string
    {
        return match ($s) {
            'confirmed' => '✅ प्राप्त भयो · Received',
            'rejected'  => '✗ मिलेन · Rejected',
            default     => '⏳ अफिसको जाँचमा · Office is checking',
        };
    }

    /* =================================================================
     *  The bank ledger (PayCredits) - suggestions only
     * ================================================================= */

    /**
     * bank_credits rows that look like this deposit: the same UTR (txn id, or inside the remarks),
     * or the agent's AGT code in the remarks with the same currency and amount. A SUGGESTION.
     *
     * @param array<string,mixed> $dep
     * @return list<array{credit:array<string,mixed>, utr:bool, ref:bool, amountOk:bool, usedByTicket:bool, otherDeposit:int}>
     */
    public static function bankMatches(array $dep): array
    {
        self::boot();
        if (!class_exists('PayCredits') || !PayCredits::ready()) {
            return [];
        }
        $utr = (string) ($dep['utr'] ?? '');
        $aid = (int) ($dep['agent_admin_id'] ?? 0);
        $cur = (string) ($dep['currency'] ?? 'INR');
        $amt = round((float) ($dep['amount'] ?? 0), 2);
        $since = date('Y-m-d H:i:s', strtotime(((string) ($dep['paid_on'] ?? '') ?: todayISO()) . ' 00:00:00') - 7 * 86400);
        try {
            /* the LIKE only narrows the rows; a UTR counts only as the txn id or a WHOLE token of the remarks */
            $rows = Database::fetchAll(
                "SELECT * FROM bank_credits
                  WHERE state <> 'test'
                    AND (txn_id = :u OR UPPER(COALESCE(ref_text, '')) LIKE :ul
                         OR (currency = :c AND ABS(amount - :a) < 0.005 AND created_at >= :since))
                  ORDER BY id DESC LIMIT 60",
                ['u' => $utr, 'ul' => '%' . $utr . '%', 'c' => $cur, 'a' => $amt, 'since' => $since]);
        } catch (Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $txn    = self::normUtr((string) ($r['txn_id'] ?? ''));
            $utrHit = $utr !== '' && ($txn === $utr || self::utrInText($utr, (string) ($r['ref_text'] ?? '')));
            $refHit = $aid > 0 && self::agentIn((string) ($r['ref_text'] ?? '')) === $aid;
            $amtOk  = (string) $r['currency'] === $cur && abs((float) $r['amount'] - $amt) < 0.005;
            if (!$utrHit && !($refHit && $amtOk)) {
                continue;
            }
            $used  = $r['booking_id'] !== null && in_array((string) $r['state'], ['matched', 'linked'], true) && $r['acted_at'] !== null;
            $other = (int) Database::scalar('SELECT id FROM agent_deposits WHERE bank_credit_id = :c AND id <> :i LIMIT 1',
                ['c' => (int) $r['id'], 'i' => (int) ($dep['id'] ?? 0)], 0);
            $out[] = ['credit' => $r, 'utr' => $utrHit, 'ref' => $refHit, 'amountOk' => $amtOk, 'usedByTicket' => $used, 'otherDeposit' => $other];
        }
        usort($out, static fn(array $a, array $b): int =>
            [(int) $b['amountOk'], (int) $b['utr'], (int) $b['credit']['id']] <=> [(int) $a['amountOk'], (int) $a['utr'], (int) $a['credit']['id']]);
        return $out;
    }

    /** The best clean match (same amount, UTR or AGT code, not a ticket's, not another deposit's), or null. */
    private static function bestMatch(array $dep): ?array
    {
        foreach (self::bankMatches($dep) as $m) {
            if ($m['amountOk'] && ($m['utr'] || $m['ref']) && !$m['usedByTicket'] && $m['otherDeposit'] === 0
                && (string) $m['credit']['state'] !== 'ignored') {
                return $m;
            }
        }
        return null;
    }

    /**
     * Remember on a pending deposit the bank credit that seems to be it (bank_credit_id) and say so
     * on the credit's note when it is still waiting for a person. Returns the credit id (0 = none).
     */
    public static function linkBank(int $depositId): int
    {
        $dep = self::get($depositId);
        if ($dep === null || (string) $dep['status'] !== 'pending' || $dep['bank_credit_id'] !== null) {
            return $dep !== null && $dep['bank_credit_id'] !== null ? (int) $dep['bank_credit_id'] : 0;
        }
        $m = self::bestMatch($dep);
        if ($m === null) {
            return 0;
        }
        $cid = (int) $m['credit']['id'];
        $n = Database::update('agent_deposits', ['bank_credit_id' => $cid], 'id = :i AND bank_credit_id IS NULL', ['i' => $depositId]);
        if ($n === 1) {
            self::noteOnCredit($m['credit'], $dep);
            Logger::info('agent deposit linked to bank credit', ['deposit' => $depositId, 'credit' => $cid], 'agent');
        }
        return $cid;
    }

    /**
     * PayCredits hook: a credit with no PNR. Names an agent (AGT code) or carries a pending
     * deposit's UTR? Link it to that deposit (bank_credit_id) - nothing else, never a confirmation.
     *
     * @return array{agent:int, deposit:int, ref:string}|null null = not an agent deposit
     */
    public static function linkCredit(int $creditId): ?array
    {
        self::boot();
        if (!self::ready() || !class_exists('PayCredits')) {
            return null;
        }
        $c = PayCredits::get($creditId);
        if ($c === null || (string) $c['state'] === 'test') {
            return null;
        }
        $txn  = self::normUtr((string) ($c['txn_id'] ?? ''));
        $text = (string) ($c['ref_text'] ?? '');
        $aid  = self::agentIn($text) ?? 0;
        /* a UTR hit = the credit's txn id, or a WHOLE token of its remarks (never a word inside a longer one) */
        $tokens = array_values(array_unique(array_filter(
            preg_split('/[^A-Z0-9]+/', strtoupper($text), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            static fn(string $t): bool => strlen($t) >= 6 && strlen($t) <= 40)));
        $tokens = array_slice($tokens, 0, 30);
        $in = [];
        $par = ['c' => $creditId, 't' => $txn !== '' ? $txn : '#none#'];
        foreach ($tokens as $i => $t) {
            $in[] = ':k' . $i;
            $par['k' . $i] = $t;
        }
        if ($aid > 0) {
            $par['a'] = $aid;
        }
        $pend = Database::fetchAll(
            "SELECT * FROM agent_deposits
              WHERE status = 'pending' AND (bank_credit_id IS NULL OR bank_credit_id = :c)
                AND (utr = :t" . ($aid > 0 ? ' OR agent_admin_id = :a' : '') . ($in !== [] ? ' OR utr IN (' . implode(', ', $in) . ')' : '') . ')
              ORDER BY id ASC LIMIT 20',
            $par);
        $hit = null;
        foreach ($pend as $d) {
            $utrHit = ($txn !== '' && $txn === (string) $d['utr']) || in_array((string) $d['utr'], $tokens, true);
            $amtOk  = (string) $d['currency'] === (string) $c['currency'] && abs((float) $d['amount'] - (float) $c['amount']) < 0.005;
            if ($amtOk && ($utrHit || ((int) $d['agent_admin_id'] === $aid && $aid > 0))) {
                $hit = $d;
                if ($utrHit) {
                    break;
                }
            }
        }
        if ($hit === null && $aid === 0) {
            return null;
        }
        $agent = $hit !== null ? (int) $hit['agent_admin_id'] : $aid;
        if ($hit !== null && $hit['bank_credit_id'] === null) {
            $n = Database::update('agent_deposits', ['bank_credit_id' => $creditId], 'id = :i AND bank_credit_id IS NULL', ['i' => (int) $hit['id']]);
            if ($n === 1) {
                $name = (string) Database::scalar('SELECT COALESCE(NULLIF(full_name, \'\'), username) FROM admins WHERE id = :a', ['a' => $agent], '');
                self::bell('🏦 बैंकमा देखियो · Seen in bank: ' . $name . ' ' . self::money((string) $hit['currency'], (float) $hit['amount']),
                    'Agent deposit #' . (int) $hit['id'] . ' (' . self::refFor($agent) . ') — बैंक credit #' . $creditId . ' मिल्यो; जाँचेर Confirm गर्नुहोस् · check and confirm.');
            }
        }
        return ['agent' => $agent, 'deposit' => $hit !== null ? (int) $hit['id'] : 0, 'ref' => self::refFor($agent)];
    }

    /** The note PayCredits keeps on such a credit ('unmatched', for a person). */
    public static function creditNote(array $hit): string
    {
        return mb_substr('एजेन्ट जम्मा · Agent deposit ' . (string) $hit['ref']
            . ((int) $hit['deposit'] > 0 ? ' → #' . (int) $hit['deposit'] : ' (एजेन्टले UTR पठाएको छैन · not reported yet)')
            . ' — Agent deposits मा अफिसले Confirm · the office confirms there, not a ticket', 0, 255);
    }

    private static function noteOnCredit(array $credit, array $dep): void
    {
        if ((string) $credit['state'] !== 'unmatched' || $credit['booking_id'] !== null) {
            return;
        }
        try {
            Database::update('bank_credits', ['note' => self::creditNote([
                'ref' => self::refFor((int) $dep['agent_admin_id']), 'deposit' => (int) $dep['id'],
            ])], "id = :i AND state = 'unmatched' AND booking_id IS NULL", ['i' => (int) $credit['id']]);
        } catch (Throwable $e) {
            Logger::warning('agent deposit: credit note not written', ['err' => $e->getMessage()], 'agent');
        }
    }

    /* =================================================================
     *  The office decides
     * ================================================================= */

    /**
     * May this admin decide deposits? Office with commissions.pay / super-admin (mayDecide - the page's rule,
     * also for the WhatsApp desk, which has no session) - never an agent, never for themself.
     */
    private static function assertDecider(int $by, int $agentId): void
    {
        if ($by <= 0) {
            throw new RuntimeException('Sign in first.');
        }
        if ($by === $agentId) {
            throw new RuntimeException('आफ्नै जम्मा आफैं Confirm गर्न मिल्दैन · you cannot decide your own deposit');
        }
        if ((string) Database::scalar('SELECT role FROM admins WHERE id = :i', ['i' => $by], '') === 'agent') {
            throw new RuntimeException('एजेन्टले Confirm गर्न मिल्दैन · an agent cannot confirm deposits');
        }
        if (!self::mayDecide($by)) {
            throw new RuntimeException('Confirm / Reject: commissions.pay चाहिन्छ · you need the settle permission');
        }
    }

    /** Did the last confirm() / reject() reach the member on WhatsApp (message_logs 'sent')? */
    private static bool $told = false;

    public static function lastTold(): bool
    {
        return self::$told;
    }

    /**
     * bank2 review (30 Nov 2026): tell the member what the office decided - ONE place for every decision
     * path (admin/agent-deposits.php, the WhatsApp desk): confirm() / reject() call it after the commit.
     * "✅ <money> received … AGD-<id> · UTR …" (+ the part not credited) / "⚠️ <money> (AGD-<id>) not
     * matched: <reason>". WhatsApp, best effort, never throws; true = WhatsApp took it.
     */
    public static function tellDecision(int $id): bool
    {
        try {
            $d = self::get($id);
            if ($d === null || !in_array((string) $d['status'], ['confirmed', 'rejected'], true)) {
                return false;
            }
            if (!class_exists('AgentPro') && is_file(__DIR__ . '/agentpro.php')) {
                require_once __DIR__ . '/agentpro.php';
            }
            if (!class_exists('AgentPro')) {
                return false;
            }
            $aid   = (int) $d['agent_admin_id'];
            $ref   = self::refOf($id);
            $money = self::money((string) $d['currency'], (float) $d['amount']);
            if ((string) $d['status'] === 'confirmed') {
                $got = $d['ledger_id'] !== null
                    ? abs((float) Database::scalar('SELECT amount FROM agent_ledger WHERE id = :l', ['l' => (int) $d['ledger_id']], 0))
                    : (float) $d['amount_inr'];
                $short = round((float) $d['amount_inr'] - $got, 2);
                $text = '✅ ' . $money . ' प्राप्त भयो, धन्यवाद। / received, thank you. ' . $ref . ' · UTR ' . self::displayUtr((string) $d['utr'])
                    . ($short > 0.009 ? "\n" . 'खातामा ' . inr($got) . ' मात्र घट्यो — बाँकी ' . inr($short) . ' अफिससँग मिलाउनुहोस् / only ' . inr($got) . ' credited, settle ' . inr($short) . ' with the office.' : '');
            } else {
                $text = '⚠️ ' . $money . ' (' . $ref . ') भुक्तानी मिलेन / not matched: ' . (string) ($d['decided_note'] ?? '');
            }
            $digits = normalisePhone((string) (AgentPro::member($aid, false)['phone'] ?? ''));
            $before = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM message_logs', [], 0);
            AgentPro::tellMember($aid, $text);
            return $digits !== '' && Database::exists(
                "SELECT 1 FROM message_logs WHERE id > :i AND channel = 'whatsapp' AND status = 'sent' AND to_number LIKE :p LIMIT 1",
                ['i' => $before, 'p' => '%' . $digits]);
        } catch (Throwable $e) {
            Logger::warning('AgentDeposits: member notice failed', ['err' => $e->getMessage(), 'deposit' => $id], 'agent');
            return false;
        }
    }

    /**
     * Confirm: ONE cash_handover on the agent ledger (ref AGD-<id>), the deposit 'confirmed'.
     * $inr = the INR to credit (null = the deposit's amount_inr); never 0 / negative, never above
     * the deposit (an NPR deposit: 5 % over for a rate difference). Crediting LESS than the deposit
     * (an India deposit at all; an NPR one by more than 5 %) needs $part = true and a reason in
     * $note: the shortfall is kept on the row (amount_inr stays what the bank received), in the
     * decided note and in the audit - never silently dropped. The UTR is checked again here,
     * under the lock, against ticket payments / "I paid" requests / the ledger. Repeating =
     * refused, nothing written twice.
     *
     * bank2 review: an older "I paid" request of the member that may be the same money (legacyTwinsOf:
     * no UTR, the same amount, open or confirmed) is refused unless $notSame - the office's explicit
     * "not the same money" - which is kept in the decided note and the audit. The member is told
     * (tellDecision) after the commit.
     *
     * @return int the agent_ledger id
     */
    public static function confirm(int $id, int $by, ?float $inr = null, string $note = '', bool $part = false, bool $notSame = false): int
    {
        self::$told = false;
        if (!self::ready()) {
            throw new RuntimeException('Migration upgrade-2026-11-30-bank1-agent-deposits.sql बाँकी');
        }
        if ($inr !== null && (!is_finite($inr) || $inr <= 0)) {
            throw new RuntimeException('खातामा घटाउने INR मिलेन (० भन्दा बढी अंक) · INR to credit must be a number above 0');
        }
        $pre = self::get($id);
        if ($pre === null) {
            throw new RuntimeException('यो जम्मा भेटिएन · deposit not found');
        }
        $aid = (int) $pre['agent_admin_id'];
        self::assertDecider($by, $aid);
        self::boot();
        $note = Security::clean($note, 200);
        $ledgerId = Database::transaction(static function () use ($id, $aid, $by, $inr, $note, $part, $notSame): int {
            Database::fetch('SELECT id FROM admins WHERE id = :a FOR UPDATE', ['a' => $aid]);
            $row = Database::fetch('SELECT * FROM agent_deposits WHERE id = :i FOR UPDATE', ['i' => $id]);
            if ($row === null) {
                throw new RuntimeException('यो जम्मा भेटिएन · deposit not found');
            }
            if ((string) $row['status'] !== 'pending') {
                throw new RuntimeException('यो जम्मा पहिले नै ' . $row['status'] . ' भइसक्यो — दोहोर्‍याएर लेखिएन · already ' . $row['status'] . ', nothing written twice');
            }
            $ref = self::LEDGER_PREFIX . $id;
            if (Database::exists("SELECT 1 FROM agent_ledger WHERE ref = :r AND entry_type = 'cash_handover'", ['r' => $ref])) {
                throw new RuntimeException('यो जम्मा खातामा पहिले नै छ · already in the ledger (' . $ref . ')');
            }
            /* the same transfer may have been sent since as a ticket's proof, an "I paid" request ... */
            $why = self::utrUsedElsewhere((string) $row['utr'], $id);
            if ($why !== '') {
                throw new RuntimeException($why . ' — Confirm गरिएन · not confirmed (एउटै पैसा दुई ठाउँमा गन्न मिल्दैन · the same money cannot count twice)');
            }
            /* bank2 review: an older "I paid" request with no UTR of the same amount may be this very money
               (under the member's row lock: the Team page's decide takes the same lock first) */
            $twins = self::legacyTwinsOf($row);
            if ($twins !== [] && !$notSame) {
                throw new RuntimeException('यही सदस्यको पुरानो "मैले तिरेँ" ' . implode(', ', array_map([self::class, 'legacyLabel'], $twins))
                    . ' (UTR बिना) पनि छ — एउटै पैसा हुन सक्छ। फरक पैसा हो भने "एउटै पैसा होइन" मा टिक लगाएर मात्र Confirm गर्नुहोस् · an older "I paid" request with no UTR has the same amount: tick "not the same money" only if it is another payment');
            }
            $isNpr = (string) $row['currency'] === 'NPR';
            $want  = round((float) $row['amount_inr'], 2);
            $max   = round($want * ($isNpr ? 1.05 : 1.0), 2);
            $amt   = round($inr ?? $want, 2);
            if ($amt <= 0) {
                throw new RuntimeException('रकम शून्य · amount is zero');
            }
            if ($amt > $max + 0.004) {
                throw new RuntimeException('जम्मा भन्दा बढी लेख्न मिल्दैन (' . inr($max) . ' सम्म) · cannot credit more than the deposit');
            }
            $short = round($want - $amt, 2);
            $isPart = $short > ($isNpr ? round($want * 0.05, 2) : 0.0) + 0.004;
            if ($isPart && !$part) {
                throw new RuntimeException('बैंकमा ' . inr($want) . ' आयो, तर ' . inr($amt) . ' मात्र लेख्न खोज्नुभयो — "आंशिक मात्र" मा टिक लगाएर कारण लेख्नुहोस् · '
                    . inr($amt) . ' is less than the ' . inr($want) . ' received: tick "credit only part" and write why');
            }
            if ($isPart && mb_strlen($note) < 3) {
                throw new RuntimeException('आंशिक मात्र किन? नोटमा कारण लेख्नुहोस् (जस्तै: बाँकी अग्रिम, फिर्ता गर्ने) · write why only part is credited');
            }
            $held = round(max(0.0, (float) AgentWallet::balances($aid)['cash']), 2);
            if ($amt > $held + 0.004) {
                throw new RuntimeException($held < 0.01
                    ? 'यो एजेन्टको हातमा अहिले नगद छैन (₹0) — हस्तान्तरण लेख्न मिल्दैन। स्टेटमेन्ट हेर्नुहोस्; पैसा अग्रिम हो भने अफिसमा मिलाउनुहोस् वा Reject गर्नुहोस् · the agent holds no cash now, so nothing can be handed over'
                    : 'यो एजेन्टको हातमा अहिले ' . inr($held) . ' मात्र नगद छ — योभन्दा बढी लेख्न मिल्दैन। ' . inr($held) . ' लेखेर "आंशिक मात्र" मा टिक र कारण लेख्नुहोस् · the agent holds only ' . inr($held) . ': credit at most that, tick "credit only part" and write why');
            }
            $partNote = ($isPart
                ? 'आंशिक · part: ' . inr($amt) . ' / ' . inr($want) . ', ' . inr($short) . ' खातामा लेखिएन · not credited — '
                : '')
                . ($twins !== [] ? 'पुरानो #' . implode(', #', array_map(static fn(array $t): int => (int) $t['id'], $twins)) . ' भन्दा फरक पैसा · not the same money — ' : '');
            $ledgerId = AgentWallet::record($aid, 'cash_handover', $amt, [
                'note' => mb_substr('बैंक जम्मा · Bank deposit ' . self::money((string) $row['currency'], (float) $row['amount'])
                    . ' UTR ' . $row['utr'] . ($row['bank_credit_id'] !== null ? ' · bank credit #' . (int) $row['bank_credit_id'] : '')
                    . ($isPart ? ' · ' . inr($amt) . ' of ' . inr($want) : '')
                    . ($note !== '' ? ' · ' . $note : ''), 0, 255),
                'ref'  => $ref,
                'by'   => $by,
            ]);
            /* amount_inr stays what the bank received; the credited figure is the ledger row (ledger_id) */
            $decided = mb_substr($partNote . $note, 0, 255);
            $n = Database::update('agent_deposits', [
                'status' => 'confirmed', 'ledger_id' => $ledgerId,
                'decided_by' => $by, 'decided_at' => date('Y-m-d H:i:s'), 'decided_note' => $decided !== '' ? $decided : null,
            ], "id = :i AND status = 'pending'", ['i' => $id]);
            if ($n !== 1) {
                throw new RuntimeException('अर्को tab मा निर्णय भइसक्यो — दोहोर्‍याएर लेखिएन · decided in another tab, nothing written twice');
            }
            Logger::audit('agent.deposit_confirmed', 'admin', (string) $aid, ['status' => 'pending'],
                ['deposit' => $id, 'ledger' => $ledgerId, 'amount_inr' => $want, 'credited_inr' => $amt,
                 'not_credited_inr' => $short > 0 ? $short : 0.0, 'part' => $isPart, 'utr' => (string) $row['utr'],
                 'bank_credit' => $row['bank_credit_id'] !== null ? (int) $row['bank_credit_id'] : null,
                 'not_same_as_requests' => array_map(static fn(array $t): int => (int) $t['id'], $twins)],
                'Agent deposit confirmed by admin #' . $by . ($isPart ? ' (part: ' . inr($short) . ' not credited)' : '')
                . ($twins !== [] ? ' (office: not the same money as older request #' . implode(', #', array_map(static fn(array $t): int => (int) $t['id'], $twins)) . ')' : ''), $note);
            return $ledgerId;
        }, 1);
        self::$told = self::tellDecision($id);   // bank2 review: every decision path tells the member, after the commit
        return (int) $ledgerId;
    }

    /**
     * Reject with a reason (the agent sees it on their list). The row's UTR is moved aside to
     * "<utr>-R<id>" (normUtr never makes a "-"), so the UNIQUE key still guards every live report
     * while the agent may report the same real transfer again, corrected (a wrong amount, a
     * transfer the bank showed only later). displayUtr() shows it without the suffix.
     */
    public static function reject(int $id, int $by, string $reason): void
    {
        self::$told = false;
        if (!self::ready()) {
            throw new RuntimeException('Migration upgrade-2026-11-30-bank1-agent-deposits.sql बाँकी');
        }
        $reason = Security::clean($reason, 200);
        if (mb_strlen($reason) < 3) {
            throw new RuntimeException('किन मिलेन लेख्नुहोस् (जस्तै: बैंकमा भेटिएन) · write why (e.g. not found in the bank)');
        }
        $pre = self::get($id);
        if ($pre === null) {
            throw new RuntimeException('यो जम्मा भेटिएन · deposit not found');
        }
        $aid = (int) $pre['agent_admin_id'];
        self::assertDecider($by, $aid);
        Database::transaction(static function () use ($id, $aid, $by, $reason): void {
            $row = Database::fetch('SELECT * FROM agent_deposits WHERE id = :i FOR UPDATE', ['i' => $id]);
            if ($row === null || (string) $row['status'] !== 'pending') {
                throw new RuntimeException('यो जम्मा पहिले नै ' . ($row['status'] ?? '?') . ' भइसक्यो · already ' . ($row['status'] ?? 'gone'));
            }
            $aside = mb_substr(self::displayUtr((string) $row['utr']), 0, 40 - strlen('-R' . $id)) . '-R' . $id;
            Database::update('agent_deposits', [
                'status' => 'rejected', 'utr' => $aside, 'bank_credit_id' => null,
                'decided_by' => $by, 'decided_at' => date('Y-m-d H:i:s'), 'decided_note' => $reason,
            ], "id = :i AND status = 'pending'", ['i' => $id]);
            Logger::audit('agent.deposit_rejected', 'admin', (string) $aid, ['status' => 'pending'],
                ['deposit' => $id, 'utr' => (string) $row['utr'], 'amount' => (float) $row['amount'], 'currency' => (string) $row['currency']],
                'Agent deposit rejected by admin #' . $by, $reason);
        }, 1);
        self::$told = self::tellDecision($id);   // bank2 review: the member hears the reason on every path
    }

    /** The office bell (notifications, audience admin) - best effort. */
    private static function bell(string $title, string $body): void
    {
        try {
            Database::insert('notifications', [
                'audience' => 'admin',
                'icon'     => '🏦',
                'title'    => mb_substr(Security::clean($title, 191), 0, 191),
                'body'     => mb_substr(Security::clean($body, 500), 0, 500),
                'link'     => '/admin/agent-deposits.php',
            ]);
        } catch (Throwable $e) {
            Logger::warning('AgentDeposits bell failed', ['err' => $e->getMessage()], 'agent');
        }
    }
}
