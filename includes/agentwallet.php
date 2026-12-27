<?php
/**
 * =====================================================================
 *  AgentWallet — the counter agent's profile, money ledger and the
 *  register of physical (paper) tickets they sold away from the system.
 *
 *  WHY A LEDGER AND NOT A PERCENTAGE
 *  ---------------------------------
 *  Commission used to be recomputed on every page load as
 *  "this month's confirmed sales x agent_commission_percent". A number
 *  like that can be shown but never paid: it has no history, it silently
 *  rewrites itself the day someone edits the percentage, and a booking
 *  cancelled in April quietly changes what March said it owed. Here every
 *  rupee is a row, a reversal is another row, and a balance is a SUM().
 *
 *  TWO BALANCES, one table, distinguished by `account`:
 *
 *    commission  what the COMPANY OWES THE AGENT
 *                + commission earned on a confirmed sale
 *                − payout, when the office pays them
 *
 *    cash        what the AGENT OWES THE COMPANY
 *                + cash taken across the counter
 *                − handover, when they deposit it at the office
 *
 *  Amounts are stored SIGNED, so a balance can never disagree with the
 *  rows that make it up.
 *
 *  ONE DELIBERATE ASYMMETRY: cancelling a booking reverses the
 *  commission (it was plainly not earned) but NEVER the cash. Whether the
 *  agent refunded the passenger from their drawer or still holds the
 *  money is something only the office knows — so cash is settled by an
 *  explicit handover or adjustment, exactly like a real counter.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class AgentWallet
{
    /** Payment methods that mean the agent physically holds the money. */
    private const CASH_METHODS = ['cash', 'cod'];

    /** Profile defaults, merged over whatever admin_profiles holds. */
    private const PROFILE_DEFAULTS = [
        'display_phone'      => '',
        'whatsapp'           => '',
        'display_email'      => '',
        'counter_name'       => '',
        // Agent CRM (5 Sep 2026): 'org' = organization / travel agency
        // (serial band 1-20), 'person' = individual agent (serial 21+).
        'agent_kind'         => 'org',
        'contact_person'     => '',
        'address'            => '',
        'id_type'            => '',
        'id_number'          => '',
        'photo_path'         => '',
        'commission_percent' => null,
        'cash_limit'         => 0.0,
        // 0 = no cap, matching cash_limit. A COUNT of bookings per day —
        // cash_limit is an AMOUNT of money, and neither substitutes for
        // the other.
        'daily_booking_limit' => 0,
        'suspended_reason'   => '',
        'suspended_at'       => null,
        'payout_method'      => '',
        'payout_account'     => '',
        'joined_on'          => null,
        'notes'              => '',
        // 17 Sep 2026 (upgrade-2026-09-wa-templates.sql): 977 or 91 — the
        // country of the agent's phone / WhatsApp, set once by the office.
        'country_code'       => '',
        // KYC (17 Sep 2026, database/upgrade-2026-09-agent-kyc.sql). The
        // document paths are relative to UPLOAD_PATH ('agents-kyc/<file>')
        // and are NEVER handed to the browser as a /uploads URL — that tree
        // is public; a gated admin script streams them.
        'kyc_doc_path'       => '',
        'kyc_doc2_path'      => '',
        'kyc_status'         => 'none',
        'kyc_note'           => '',
        'kyc_verified_by'    => null,
        'kyc_verified_at'    => null,
        'id_expires_on'      => null,
    ];

    /** ID documents an agent may be registered against. */
    public const ID_TYPES = ['Aadhaar', 'PAN', 'Citizenship', 'Passport', 'Voter ID', 'Driving Licence'];

    /** KYC verification states — the ENUM on admin_profiles.kyc_status. */
    public const KYC_STATUSES = ['none', 'submitted', 'verified', 'rejected'];

    /** The profile columns that only exist once the KYC migration has run. */
    private const KYC_KEYS = ['kyc_doc_path', 'kyc_doc2_path', 'kyc_status', 'kyc_note',
                              'kyc_verified_by', 'kyc_verified_at', 'id_expires_on'];


    /* =================================================================
     *  Configuration
     * ================================================================= */

    public static function enabled(): bool
    {
        return Settings::getBool('agent_wallet_enabled', true);
    }

    public static function offlineTicketsEnabled(): bool
    {
        return Settings::getBool('agent_offline_tickets', true);
    }

    /**
     * The commission rate for one agent: their own override when set,
     * otherwise the company-wide rate.
     */
    public static function commissionPercentFor(int $adminId): float
    {
        $own = Database::scalar(
            'SELECT commission_percent FROM admin_profiles WHERE admin_id = :a',
            ['a' => $adminId]
        );

        if ($own !== null && $own !== '') {
            return (float) $own;
        }

        return Settings::getFloat('agent_commission_percent', 5.0);
    }

    /** What this sale earns its seller. */
    public static function commissionOn(float $amount, int $adminId): float
    {
        return round($amount * self::commissionPercentFor($adminId) / 100, 2);
    }

    /* =================================================================
     *  Flat per-seat commission (owner decision 26 Aug 2026)
     *
     *  A direct agent earns a flat ₹200 PER PASSENGER; an agent who works
     *  as a team / organisation — 4-5 travellers booked under one name —
     *  earns ₹400 per passenger. Both amounts stay editable in
     *  Admin -> Settings, because the owner expects to move them up or
     *  down as the business settles.
     *
     *  ZERO SQL by design: which agents are "joint" lives in an
     *  `agent_types` settings JSON map, exactly like salaryMap() and
     *  depositMap() above, so this ships without a migration on the live
     *  server. The percent engine is left completely intact — set
     *  `agent_commission_mode` to 'percent' and everything reverts.
     * ================================================================= */

    /** @return array<string, string> admin_id => 'joint' */
    private static function agentTypeMap(): array
    {
        $raw = Settings::getArray('agent_types', []);
        $out = [];
        foreach ($raw as $k => $v) {
            if (strtolower(trim((string) $v)) === 'joint') {
                $out[(string) (int) $k] = 'joint';
            }
        }
        return $out;
    }

    /** 'joint' for a team/organisation agent, otherwise 'direct'. */
    public static function agentTypeFor(int $adminId): string
    {
        return self::agentTypeMap()[(string) $adminId] ?? 'direct';
    }

    /** Mark an agent as a team/organisation ('joint') or a plain 'direct' agent. */
    public static function setAgentType(int $adminId, string $type, int $by = 0): void
    {
        if ($adminId <= 0) {
            throw new RuntimeException('Choose an agent first.');
        }
        $type = strtolower(trim($type)) === 'joint' ? 'joint' : 'direct';

        $map = self::agentTypeMap();
        $old = $map[(string) $adminId] ?? 'direct';
        if ($type === 'joint') {
            $map[(string) $adminId] = 'joint';
        } else {
            unset($map[(string) $adminId]);   // 'direct' is the absence of a flag
        }

        // Same call shape as setSalary()/saveDeposit(): hand Settings the array
        // itself (it owns the encoding and the cache invalidation) and keep the
        // row private. Passing a pre-encoded string here left the in-process
        // cache stale, so a freshly-set tier read back as the old one.
        Settings::set('agent_types', $map, 'json', 'agent', false);

        if ($old !== $type) {
            Logger::audit(
                'agent.type_changed',
                'admin',
                (string) $adminId,
                ['agent_type' => $old],
                ['agent_type' => $type],
                'Commission tier changed by admin #' . $by
            );
        }
    }

    /* =================================================================
     *  Agent code — a short unique number, 1..1000
     *
     *  The office wanted every agent to carry a number a passenger and the
     *  desk can both quote ("agent 27"), printed on every ticket that agent
     *  sells. It is deliberately NOT the admins.id: ids are database
     *  plumbing, they skip after a deletion and they run past 1000.
     *
     *  Stored in an `agent_codes` settings map, same zero-SQL shape as the
     *  tier map above. Uniqueness is enforced here on write, because a
     *  settings blob has no UNIQUE index to lean on.
     * ================================================================= */

    public const AGENT_CODE_MIN = 1;
    public const AGENT_CODE_MAX = 1000;

    /* -----------------------------------------------------------------
     *  Agent kind + serial bands (owner ask, 5 Sep 2026)
     *
     *  Organization agents (travel agencies, counters) carry serial 1-20,
     *  person agents (individuals) carry 21 and up. The kind lives on
     *  admin_profiles.agent_kind; the serial stays in the agent_codes map
     *  above, so switching an agent's kind never touches their number,
     *  their wallet ledger or their commission tier.
     *
     *  12 Nov 2026 (owner: "serial wise 1 bata suru, staff dekhi agent sab
     *  ko"): the two bands are now ONE run — every agent, organization or
     *  person, is numbered 1, 2, 3... The kind stays (it still decides the
     *  form and the label); it no longer decides the number.
     * ----------------------------------------------------------------- */
    public const KIND_ORG    = 'org';
    public const KIND_PERSON = 'person';
    public const ORG_CODE_MIN    = 1;
    public const ORG_CODE_MAX    = 1000;
    public const PERSON_CODE_MIN = 1;

    /** 'org' | 'person' — anything unknown reads as 'org'. */
    public static function normaliseKind(string $kind): string
    {
        return strtolower(trim($kind)) === self::KIND_PERSON ? self::KIND_PERSON : self::KIND_ORG;
    }

    /** Human label for a kind. */
    public static function kindLabel(string $kind): string
    {
        return self::normaliseKind($kind) === self::KIND_PERSON ? 'Person' : 'Organization';
    }

    /** Digits-only phone (WhatsApp) — empty when nothing usable was typed. */
    public static function cleanPhone(string $raw): string
    {
        $d = preg_replace('/\D+/', '', $raw) ?? '';
        return (strlen($d) >= 8 && strlen($d) <= 15) ? $d : '';
    }

    /** This agent's kind ('org' | 'person'); 'org' when no profile exists yet. */
    public static function agentKindFor(int $adminId): string
    {
        try {
            $v = Database::scalar('SELECT agent_kind FROM admin_profiles WHERE admin_id = :a', ['a' => $adminId]);
        } catch (Throwable $e) {
            $v = null;   // migration not run yet — every agent reads as org
        }
        return self::normaliseKind((string) ($v ?? self::KIND_ORG));
    }

    /**
     * Switch an agent between Organization and Person. The serial they hold
     * is kept on purpose (the owner's "serial nabigrine"): a number printed
     * on tickets must never change behind the office's back. New numbers
     * follow the band; an existing one is only moved by hand (setAgentCode).
     */
    public static function setAgentKind(int $adminId, string $kind, int $by = 0): void
    {
        if ($adminId <= 0) {
            throw new RuntimeException('Choose an agent first.');
        }
        $kind = self::normaliseKind($kind);
        $old  = self::agentKindFor($adminId);
        if ($old === $kind && Database::exists('SELECT 1 FROM admin_profiles WHERE admin_id = :a', ['a' => $adminId])) {
            return;
        }
        $exists = Database::exists('SELECT 1 FROM admin_profiles WHERE admin_id = :a', ['a' => $adminId]);
        if ($exists) {
            Database::update('admin_profiles', ['agent_kind' => $kind], 'admin_id = :a', ['a' => $adminId]);
        } else {
            Database::insert('admin_profiles', ['admin_id' => $adminId, 'agent_kind' => $kind]);
        }
        if ($old !== $kind) {
            Logger::audit('agent.kind_changed', 'admin', (string) $adminId,
                ['agent_kind' => $old], ['agent_kind' => $kind],
                'Agent kind changed by admin #' . $by . ' (serial, wallet and tier kept)');
        }
    }

    /** The band a kind's new serials are issued from: [min, max]. */
    public static function codeBandFor(string $kind): array
    {
        return self::normaliseKind($kind) === self::KIND_PERSON
            ? [self::PERSON_CODE_MIN, self::AGENT_CODE_MAX]
            : [self::ORG_CODE_MIN, self::ORG_CODE_MAX];
    }

    /** "1-20" / "21-1000" — for form hints. */
    public static function codeBandLabel(string $kind): string
    {
        [$lo, $hi] = self::codeBandFor($kind);
        return $lo . '-' . $hi;
    }

    /** True when a serial sits inside the band its kind should use. */
    public static function codeInBand(?int $code, string $kind): bool
    {
        if ($code === null) { return true; }
        [$lo, $hi] = self::codeBandFor($kind);
        return $code >= $lo && $code <= $hi;
    }

    /** @return array<string, int> admin_id => code */
    private static function agentCodeMap(): array
    {
        $raw = Settings::getArray('agent_codes', []);
        $out = [];
        foreach ($raw as $k => $v) {
            $n = (int) $v;
            if ($n >= self::AGENT_CODE_MIN && $n <= self::AGENT_CODE_MAX) {
                $out[(string) (int) $k] = $n;
            }
        }
        return $out;
    }

    /** This agent's number, or null when the office has not issued one yet. */
    public static function agentCodeFor(int $adminId): ?int
    {
        return self::agentCodeMap()[(string) $adminId] ?? null;
    }

    /** Which admin holds a given code, or null when it is free. */
    public static function adminForAgentCode(int $code): ?int
    {
        $id = array_search($code, self::agentCodeMap(), true);
        return $id === false ? null : (int) $id;
    }

    /**
     * Public booking pipeline resolver (master-prompt §3).
     *
     * Takes the customer's raw typed string ("SHG-027", "SHG027", "27",
     * "shg 27"…) and returns the counter-agent's admin_id — but ONLY when
     * every guard passes: the pattern parses, the number is in range, the
     * code is currently assigned, and the admin behind it is an ACTIVE
     * (not locked, not soft-deleted) agent. Anything else returns null so
     * the booking silently falls through to a normal direct sale.
     *
     * This is the one place the server trusts a customer-supplied code —
     * the agent's admin_id itself is never accepted from the browser.
     */
    public static function resolveAgentCodeFromString(string $raw): ?int
    {
        // Uppercase FIRST so a lowercase "shg-42" survives the filter — a
        // case-blind /[^A-Z0-9]/i would still strip lowercase before we
        // could hoist them, so the order matters.
        $s = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $raw)) ?? '';
        if ($s === '') {
            return null;
        }
        if (!preg_match('/^SHG(\d{1,4})$/', $s, $m)) {
            return null;
        }
        $code = (int) $m[1];
        if ($code < self::AGENT_CODE_MIN || $code > self::AGENT_CODE_MAX) {
            return null;
        }
        $adminId = self::adminForAgentCode($code);
        if ($adminId === null) {
            return null;
        }
        // Refuse a disabled / locked agent so a suspended code cannot silently
        // keep earning commissions on the public checkout.
        $row = Database::fetch(
            "SELECT id FROM admins
              WHERE id = :id AND role = 'agent' AND is_active = 1
                    AND (locked_until IS NULL OR locked_until < NOW())
              LIMIT 1",
            ['id' => $adminId]
        );
        return $row === null ? null : $adminId;
    }

    /**
     * The lowest unissued number, or null once all 1000 are taken.
     *
     * With a kind the search follows its band: 'org' walks 1-20 first (and
     * only spills past 20 when every org number is held, so a 21st agency
     * still gets an account rather than an error), 'person' starts at 21.
     * Without a kind it is the old flat scan, kept for existing callers.
     */
    public static function nextFreeAgentCode(?string $kind = null): ?int
    {
        $taken = array_flip(self::agentCodeMap());
        /* 30 Oct 2026: the company's own code (company_agent_code, SHG-0001) is never handed out by
           itself — when its old account is deleted the number is free, and an agency issued it would
           be credited every "Other / company" desk sale. The office may still set it by hand. */
        if (preg_match('/(\d+)$/', Settings::getString('company_agent_code', 'SHG-0001'), $co) === 1) {
            $taken[(int) $co[1]] = true;
        }
        $scan  = static function (int $lo, int $hi) use ($taken): ?int {
            for ($n = $lo; $n <= $hi; $n++) {
                if (!isset($taken[$n])) {
                    return $n;
                }
            }
            return null;
        };
        if ($kind === null) {
            return $scan(self::AGENT_CODE_MIN, self::AGENT_CODE_MAX);
        }
        [$lo, $hi] = self::codeBandFor($kind);
        $n = $scan($lo, $hi);
        if ($n === null && self::normaliseKind($kind) === self::KIND_ORG) {
            $n = $scan(self::PERSON_CODE_MIN, self::AGENT_CODE_MAX);   // org band full — spill over
        }
        return $n;
    }

    /**
     * Issue (or clear, with null/0) one agent's number.
     *
     * @throws RuntimeException when out of range, or already held by someone else
     */
    public static function setAgentCode(int $adminId, ?int $code, int $by = 0): void
    {
        if ($adminId <= 0) {
            throw new RuntimeException('Choose an agent first.');
        }

        $map = self::agentCodeMap();
        $old = $map[(string) $adminId] ?? null;

        if ($code === null || $code === 0) {
            unset($map[(string) $adminId]);
        } else {
            if ($code < self::AGENT_CODE_MIN || $code > self::AGENT_CODE_MAX) {
                throw new RuntimeException(
                    'The agent number must be between ' . self::AGENT_CODE_MIN . ' and ' . self::AGENT_CODE_MAX . '.'
                );
            }
            // Two agents sharing a number would make every ticket ambiguous
            // and mis-credit the commission conversation at the counter.
            $holder = self::adminForAgentCode($code);
            if ($holder !== null && $holder !== $adminId) {
                throw new RuntimeException('Agent number ' . $code . ' is already used by another agent.');
            }
            $map[(string) $adminId] = $code;
        }

        Settings::set('agent_codes', $map, 'json', 'agent', false);

        if ($old !== $code) {
            Logger::audit('agent.code_set', 'admin', (string) $adminId,
                ['agent_code' => $old], ['agent_code' => $code], 'by admin#' . $by);
        }
    }

    /** "SHG-0027" — the form printed on tickets. Empty when none is issued. */
    /**
     * Is this admins row a counter agent (role = agent)? Cached per request:
     * accrue(), assertMaySell() and the statements ask several times.
     */
    public static function isAgentRow(int $adminId): bool
    {
        static $cache = [];
        if ($adminId <= 0) {
            return false;
        }
        if (!array_key_exists($adminId, $cache)) {
            try {
                $role = (string) Database::scalar('SELECT role FROM admins WHERE id = :id', ['id' => $adminId], '');
            } catch (Throwable $e) {
                $role = '';
            }
            $cache[$adminId] = $role === 'agent';
        }
        return $cache[$adminId];
    }

    /**
     * SHG codes 1..agent_company_max_code (default 10) belong to the company
     * itself (the private limited's own desks); higher codes are individual
     * agents. Only drives colour/icon in the panels, never money.
     */
    public static function isCompanyCode(string $label): bool
    {
        return preg_match('/(\d+)$/', $label, $m) === 1
            && (int) $m[1] <= Settings::getInt('agent_company_max_code', 10);
    }

    public static function agentCodeLabel(int $adminId): string
    {
        $code = self::agentCodeFor($adminId);
        return $code === null ? '' : 'SHG-' . str_pad((string) $code, 4, '0', STR_PAD_LEFT);
    }

    /**
     * The agents a desk may credit a sale to (15 Oct 2026, SmartBook agent
     * attribution): every ACTIVE agent that holds an SHG number, sorted by
     * code, with the fields the pickers show (counter mode's #cAgentCode,
     * QuickBot's #qtAgent, the SmartBook card's #sbAgent). One list for
     * all three doors, so a code the counter can pick is a code
     * resolveAgentCodeFromString() accepts.
     *
     * @return array<int, array{code: string, name: string, type: string, co: bool, city: string}>
     */
    public static function sellableAgents(): array
    {
        try {
            $rows = Database::fetchAll(
                "SELECT a.id, a.username, a.full_name, COALESCE(p.counter_name, '') AS city
                   FROM admins a LEFT JOIN admin_profiles p ON p.admin_id = a.id
                  WHERE a.role = 'agent' AND a.is_active = 1 ORDER BY a.full_name, a.username"
            );
        } catch (Throwable $e) {
            return [];
        }
        $list = [];
        foreach ($rows as $ar) {
            $aid   = (int) $ar['id'];
            $aCode = self::agentCodeLabel($aid);
            if ($aCode === '') {
                continue;   // no SHG number yet: nothing a desk could type
            }
            $list[] = [
                'code' => $aCode,
                'name' => (string) ($ar['full_name'] ?: $ar['username']),
                'type' => self::agentTypeFor($aid),
                'co'   => self::isCompanyCode($aCode),
                'city' => trim((string) ($ar['city'] ?? '')),
            ];
        }
        usort($list, static fn(array $x, array $y): int => strnatcmp($x['code'], $y['code']));
        // 30 Oct 2026: then the staff, by staff number (credited at the same fixed rate)
        try {
            $staff = Database::fetchAll(
                "SELECT a.id, a.username, a.full_name, m.staff_no, COALESCE(p.counter_name, '') AS city
                   FROM admins a JOIN ap_members m ON m.admin_id = a.id LEFT JOIN admin_profiles p ON p.admin_id = a.id
                  WHERE a.role <> 'agent' AND a.is_active = 1 AND m.staff_no IS NOT NULL ORDER BY m.staff_no"
            );
        } catch (Throwable $e) {
            $staff = [];
        }
        foreach ($staff as $sr) {
            $list[] = [
                'code' => 'SHG-S-' . str_pad((string) (int) $sr['staff_no'], 4, '0', STR_PAD_LEFT),
                'name' => (string) ($sr['full_name'] ?: $sr['username']),
                'type' => 'staff',
                'co'   => false,
                'city' => trim((string) ($sr['city'] ?? '')),
                'noComm' => self::staffCommissionOff((int) $sr['id']),   // AG-3: counted, not paid per head
            ];
        }
        return $list;
    }

    /**
     * What a desk typed or picked as "the agent" → the code the sale is
     * credited to (15 Oct 2026). '' = nothing chosen; 'OTHER' = the company's
     * own code on purpose; else the canonical SHG-NNNN label of an ACTIVE
     * agent. Returns null for anything that resolves to nobody (a typo, a
     * suspended agent), so the caller can refuse instead of silently
     * handing the commission to the company.
     */
    public static function deskAgentCode(string $raw): ?string
    {
        $raw = strtoupper(trim($raw));
        if ($raw === '') {
            return '';
        }
        if ($raw === 'OTHER' || $raw === 'COMPANY' || $raw === 'OFFICE') {
            return 'OTHER';
        }
        if (preg_match('/^\d{1,4}$/', $raw) === 1) {
            $raw = 'SHG-' . $raw;   // a desk types the number alone
        }
        if (self::isStaffCode($raw)) {
            $sid = self::resolveStaffCode($raw);
            return $sid === null ? null : self::staffCodeLabel($sid);
        }
        $aid = self::resolveAgentCodeFromString($raw);
        return $aid === null ? null : self::agentCodeLabel($aid);
    }

    /* 30 Oct 2026 (owner: "ticket katda list ma S Hari Global Pvt Ltd, staff, agent — jaslai ni mention
       garna milos, commission fix"): a desk may credit a sale to a member of STAFF too, by their staff
       number SHG-S-0004 (ap_members.staff_no). The commission is the same fixed flat rate. */

    /** "SHG-S-0004", "shg s 4", "S-4" … */
    public static function isStaffCode(string $raw): bool
    {
        return preg_match('/^(?:SHG)?S(\d{1,5})$/', preg_replace('/[^A-Z0-9]/', '', strtoupper($raw)) ?? '') === 1;
    }

    /** The active office login (not an agent) holding that staff number, or null. */
    public static function resolveStaffCode(string $raw): ?int
    {
        if (preg_match('/^(?:SHG)?S(\d{1,5})$/', preg_replace('/[^A-Z0-9]/', '', strtoupper($raw)) ?? '', $m) !== 1) {
            return null;
        }
        try {
            $id = Database::scalar(
                "SELECT a.id FROM ap_members m JOIN admins a ON a.id = m.admin_id
                  WHERE m.staff_no = :n AND a.role <> 'agent' AND a.is_active = 1
                    AND (a.locked_until IS NULL OR a.locked_until < NOW()) LIMIT 1",
                ['n' => (int) $m[1]], null
            );
        } catch (Throwable $e) {
            return null;   // AgentPro not installed
        }
        return $id !== null ? (int) $id : null;
    }

    public static function staffCodeLabel(int $adminId): string
    {
        try {
            $n = (int) Database::scalar('SELECT staff_no FROM ap_members WHERE admin_id = :a', ['a' => $adminId], 0);
        } catch (Throwable $e) {
            $n = 0;
        }
        return $n > 0 ? 'SHG-S-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT) : '';
    }

    /** An agent code or a staff code → the login a desk sale is credited to (null = nobody). */
    public static function resolveDeskCode(string $raw): ?int
    {
        return self::isStaffCode($raw) ? self::resolveStaffCode($raw) : self::resolveAgentCodeFromString($raw);
    }

    /**
     * Is this sale already credited to ANOTHER agent? Returns that agent's
     * code ("SHG-0007", or "AGENT #42" when un-numbered), '' when the ticket
     * is free to take: no seller, an office / counter seller, the company's
     * own "Other" code, or already the agent it is going to.
     *
     * 2 Oct 2026: on 1 Oct a bulk "Select seats → assign agent" on the seat
     * map credited 10 tickets to SHG-0006 — and silently took three berths
     * (A11, A12, D10) that had been SHG-0007's since the minute they were
     * sold, with their commission. The bulk tools now skip such tickets
     * unless the operator explicitly says to take them too.
     *
     * @param array<string,mixed> $booking needs sold_by_admin_id
     */
    public static function heldByOtherAgent(array $booking, int $newAgentId): string
    {
        $cur = (int) ($booking['sold_by_admin_id'] ?? 0);
        if ($cur <= 0 || $cur === $newAgentId) {
            return '';
        }
        $company = self::resolveAgentCodeFromString(Settings::getString('company_agent_code', 'SHG-0001'));
        if ($company !== null && $cur === $company) {
            return '';
        }
        $role = (string) Database::scalar('SELECT role FROM admins WHERE id = :i', ['i' => $cur], '');
        if ($role !== 'agent') {
            return '';
        }
        $label = self::agentCodeLabel($cur);
        return $label !== '' ? $label : 'AGENT #' . $cur;
    }

    /**
     * Renumber every agent to a clean 1..N sequence (owner ask, 2 Sep 2026:
     * "0001 bata suru, S Hari Global ko 1 ma"). Order: agents that already
     * hold a code, by that code ascending (so the lowest existing number —
     * S Hari Global — lands on 1), then any un-numbered agents by id. The
     * whole agent_codes map is rebuilt, dropping stale entries left by
     * deleted agents (which is what made numbers look "reserved up to 27").
     *
     * @return array{count:int, changes:array<int,array{id:int,name:string,old:?int,new:int}>}
     */
    public static function resequenceAgentCodes(int $by = 0): array
    {
        // One run since 12 Nov 2026: organization agents first (S Hari Global
        // keeps 1), then person agents straight after — 1, 2, 3... with no
        // gap. Each group is ordered by its current number, then id.
        $agents = Database::fetchAll(
            "SELECT a.id, a.full_name, a.username, COALESCE(p.agent_kind, 'org') AS agent_kind
               FROM admins a LEFT JOIN admin_profiles p ON p.admin_id = a.id
              WHERE a.role = 'agent'"
        );
        $cur    = self::agentCodeMap();   // id => current code

        usort($agents, static function (array $a, array $b) use ($cur): int {
            $ca = $cur[(string) (int) $a['id']] ?? PHP_INT_MAX;
            $cb = $cur[(string) (int) $b['id']] ?? PHP_INT_MAX;
            if ($ca !== $cb) { return $ca <=> $cb; }
            return (int) $a['id'] <=> (int) $b['id'];
        });

        $orgs    = array_values(array_filter($agents, static fn(array $a) => self::normaliseKind((string) $a['agent_kind']) === self::KIND_ORG));
        $persons = array_values(array_filter($agents, static fn(array $a) => self::normaliseKind((string) $a['agent_kind']) === self::KIND_PERSON));

        $map = [];
        $changes = [];
        $assign = static function (array $a, int $n) use (&$map, &$changes, $cur): void {
            $id  = (int) $a['id'];
            $old = $cur[(string) $id] ?? null;
            $map[(string) $id] = $n;
            if ($old !== $n) {
                $changes[] = ['id' => $id, 'name' => (string) ($a['full_name'] ?: $a['username']), 'old' => $old, 'new' => $n];
            }
        };

        $n = self::ORG_CODE_MIN;
        $overflow = [];
        foreach ($orgs as $a) {
            if ($n > self::ORG_CODE_MAX) { $overflow[] = $a; continue; }
            $assign($a, $n++);
        }
        $n = max($n, self::PERSON_CODE_MIN);   // carry on where the organizations stopped
        foreach (array_merge($persons, $overflow) as $a) {
            if ($n > self::AGENT_CODE_MAX) { break; }   // never exceed the ceiling
            $assign($a, $n++);
        }

        Settings::set('agent_codes', $map, 'json', 'agent', false);
        Logger::audit('agent.resequence', 'settings', 'agent_codes',
            null, ['count' => count($map), 'org' => count($orgs), 'person' => count($persons)],
            'Agents renumbered 1, 2, 3... (organizations first) by admin #' . $by);

        return ['count' => count($map), 'changes' => $changes];
    }

    /** The flat per-passenger commission this agent earns. */
    public static function flatRateFor(int $adminId): float
    {
        return self::agentTypeFor($adminId) === 'joint'
            ? Settings::getFloat('agent_flat_joint', 400.0)
            : Settings::getFloat('agent_flat_direct', 200.0);
    }

    /**
     * Edit the two company tier amounts (direct / team-organisation, ₹ per
     * passenger) — the ₹200/₹400 the owner wants to move without a deploy.
     * Same store the flat engine already reads (agent_flat_direct /
     * agent_flat_joint), same call shape as the other settings writers.
     */
    public static function setFlatRates(int $direct, int $joint, int $by = 0, string $reason = ''): void
    {
        foreach (['direct' => $direct, 'team/organisation' => $joint] as $label => $v) {
            if ($v < 0 || $v > 10000) {
                throw new RuntimeException('The ' . $label . ' tier rate must be between 0 and 10000.');
            }
        }

        $oldD = Settings::getFloat('agent_flat_direct', 200.0);
        $oldJ = Settings::getFloat('agent_flat_joint', 400.0);

        Settings::set('agent_flat_direct', (string) $direct, 'float', 'agent');
        Settings::set('agent_flat_joint',  (string) $joint,  'float', 'agent');

        if ($oldD !== (float) $direct || $oldJ !== (float) $joint) {
            Logger::audit('agent.tier_rates', 'settings', 'agent_flat',
                ['direct' => $oldD, 'joint' => $oldJ],
                ['direct' => $direct, 'joint' => $joint],
                'Tier rates changed by admin #' . $by, $reason);
        }
    }

    /* =================================================================
     *  PER-AGENT commission override (owner ask, 27 Aug 2026:
     *  "commission 200/400 aru editable percentage / direct amount")
     *
     *  One agent can be paid differently from the company scheme: a flat
     *  ₹ amount per passenger of their own, or forced onto the percent
     *  engine, regardless of the global agent_commission_mode. Stored in
     *  an `agent_commission_overrides` settings JSON map (admin_id ->
     *  {mode, flat}) — the same zero-SQL shape as agent_types /
     *  agent_salaries, so nothing needs a migration on the live server.
     * ================================================================= */

    /** @return array<string, array{mode: string, flat: float|null}> */
    private static function commissionOverrideMap(): array
    {
        $raw = Settings::getArray('agent_commission_overrides', []);
        $out = [];
        foreach ($raw as $k => $v) {
            if (!is_array($v)) { continue; }
            $mode = strtolower(trim((string) ($v['mode'] ?? '')));
            if (!in_array($mode, ['flat', 'booking', 'percent'], true)) { continue; }
            $flat = isset($v['flat']) && is_numeric($v['flat']) ? round((float) $v['flat'], 2) : null;
            if ($flat !== null && ($flat < 0 || $flat > 10000)) { $flat = null; }
            $out[(string) (int) $k] = ['mode' => $mode, 'flat' => $flat];
        }
        return $out;
    }

    /**
     * This agent's override, or nulls when they follow the company scheme.
     *
     * @return array{mode: string|null, flat: float|null}
     */
    public static function commissionOverrideFor(int $adminId): array
    {
        return self::commissionOverrideMap()[(string) $adminId]
            ?? ['mode' => null, 'flat' => null];
    }

    /**
     * Set (mode 'flat'|'percent') or clear (mode null) one agent's override.
     *
     * @throws RuntimeException on a bad mode, a flat amount out of 0..10000,
     *                          or a 'flat' override with no amount
     */
    public static function setCommissionOverride(int $adminId, ?string $mode, ?float $flat, int $by = 0): void
    {
        if ($adminId <= 0) {
            throw new RuntimeException('Choose an agent first.');
        }

        $mode = $mode === null ? null : strtolower(trim($mode));
        if ($mode !== null && !in_array($mode, ['flat', 'booking', 'percent'], true)) {
            throw new RuntimeException('Unknown commission override mode.');
        }
        if ($flat !== null) {
            $flat = round($flat, 2);
            if ($flat < 0 || $flat > 10000) {
                throw new RuntimeException('The flat override must be between ₹0 and ₹10,000 per passenger.');
            }
        }
        if (in_array($mode, ['flat', 'booking'], true) && $flat === null) {
            throw new RuntimeException('Enter the flat ₹ amount per passenger for the override.');
        }

        $map = self::commissionOverrideMap();
        $old = $map[(string) $adminId] ?? null;

        if ($mode === null) {
            unset($map[(string) $adminId]);   // back to the company scheme
        } else {
            $map[(string) $adminId] = [
                'mode' => $mode,
                'flat' => in_array($mode, ['flat', 'booking'], true) ? $flat : null,
            ];
        }

        Settings::set('agent_commission_overrides', $map, 'json', 'agent', false);

        if ($old !== ($map[(string) $adminId] ?? null)) {
            Logger::audit('agent.commission_override', 'admin', (string) $adminId,
                ['override' => $old], ['override' => $map[(string) $adminId] ?? null],
                'Commission override changed by admin #' . $by);
        }
    }

    /** True while the company pays a flat per-seat commission (the default). */
    public static function flatMode(): bool
    {
        return Settings::getString('agent_commission_mode', 'flat_per_seat') !== 'percent';
    }

    /**
     * Passengers actually sold on a booking — the unit the flat commission is
     * paid on. Counts live seats only, so a released/cancelled berth never
     * earns commission.
     */
    public static function seatCountFor(int $bookingId): int
    {
        return (int) Database::scalar(
            'SELECT COUNT(*) FROM booking_seats WHERE booking_id = :b AND released_at IS NULL',
            ['b' => $bookingId],
            0
        );
    }

    /**
     * 16 Nov 2026 (X1): the part of a booking's total that commission is
     * worked on = total_amount minus the desk extras (extra-luggage fee +
     * infant fee). Those are charges, never commissionable; cash_due keeps
     * the full total. Reads the extras from the row, or from the DB when the
     * caller's row did not select them; a DB without the columns gives 0.
     */
    public static function commissionBase(array $booking, int $bookingId = 0): float
    {
        $total = (float) ($booking['total_amount'] ?? 0);
        if (array_key_exists('luggage_fee', $booking) || array_key_exists('infant_fee', $booking)) {
            $extras = max(0.0, (float) ($booking['luggage_fee'] ?? 0)) + max(0.0, (float) ($booking['infant_fee'] ?? 0));
        } else {
            $extras = 0.0;
            $id = $bookingId > 0 ? $bookingId : (int) ($booking['id'] ?? 0);
            if ($id > 0) {
                try {
                    $row = Database::fetch('SELECT luggage_fee, infant_fee FROM bookings WHERE id = :i', ['i' => $id]);
                    $extras = max(0.0, (float) ($row['luggage_fee'] ?? 0)) + max(0.0, (float) ($row['infant_fee'] ?? 0));
                } catch (Throwable $e) {
                    $extras = 0.0;   // columns not migrated yet: no extras can exist
                }
            }
        }
        return max(0.0, round($total - $extras, 2));
    }

    /* =================================================================
     *  ar1 (28 Dec 2026, owner: "agent ko dar 200-400 jati pani huna sakchha"): a rate for ONE ticket, agreed while it is cut.
     *  Kept beside the booking (kv_store 'ticket_rate'), for that agent only: moved to another agent, theirs applies.
     *  Without one everything below is as before.
     * ================================================================= */

    public const RATE_MAX = 1000;

    /** The sale being made now. @var array{agent:int, rate:float, by:int}|null */
    private static ?array $saleRate = null;

    /** Who may set what an agent earns: the rule of admin/people.php. */
    public static function maySetRate(): bool
    {
        return Auth::isSuperadmin() || (Auth::can('staff.manage') && Auth::canManageSettings());
    }

    /** Run a sale whose agent earns $rate a passenger on this ticket (null = the agent's own rate). */
    public static function sellingAt(int $agentId, ?float $rate, int $by, callable $sale): mixed
    {
        $was = self::$saleRate;
        self::$saleRate = $agentId > 0 && $rate !== null && $rate >= 0 && $rate <= self::RATE_MAX ? ['agent' => $agentId, 'rate' => round($rate, 2), 'by' => $by] : null;
        try {
            return $sale();
        } finally {
            self::$saleRate = $was;
        }
    }

    /** Keep the agreed rate with the ticket. */
    public static function keepTicketRate(int $bookingId, int $agentId, float $rate, int $by): void
    {
        Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('ticket_rate', :k, :v, :b) ON DUPLICATE KEY UPDATE kvalue = VALUES(kvalue), updated_by = VALUES(updated_by)",
            ['k' => (string) $bookingId, 'v' => json_encode(['agent' => $agentId, 'rate' => $rate]), 'b' => 'admin #' . $by]);
    }

    /** What this agent earns a passenger on this ticket, when it was agreed for the ticket itself; null = their own rate. */
    public static function ticketRate(int $bookingId, int $agentId): ?float
    {
        if ($bookingId <= 0 || $agentId <= 0) {
            return null;
        }
        if (self::$saleRate !== null && self::$saleRate['agent'] === $agentId) {
            self::keepTicketRate($bookingId, $agentId, self::$saleRate['rate'], self::$saleRate['by']);
            return self::$saleRate['rate'];
        }
        $v = json_decode((string) Database::scalar("SELECT kvalue FROM kv_store WHERE kscope = 'ticket_rate' AND kkey = :k LIMIT 1", ['k' => (string) $bookingId], ''), true);
        return is_array($v) && (int) ($v['agent'] ?? 0) === $agentId && is_numeric($v['rate'] ?? null) ? (float) $v['rate'] : null;
    }

    /**
     * What one confirmed booking earns its seller, under whichever scheme is
     * active. Flat mode pays per passenger; percent mode is the original
     * "x% of the sale" behaviour.
     */
    public static function commissionForBooking(float $total, int $adminId, int $seats, ?string $at = null, int $bookingId = 0): float
    {
        // 19 Nov 2026 (AG-3, owner: "staff = manpower only, no commission"): an office login / staff
        // member earns nothing NEW; their passengers are still counted (headcount()). Past rows untouched.
        if (self::staffCommissionOff($adminId)) {
            return 0.0;
        }
        $own = self::ticketRate($bookingId, $adminId);
        if ($own !== null) {
            return round(min(max(0.0, $total), $own * max(1, $seats)), 2);
        }
        require_once __DIR__.'/teamfinance.php';
        $term=TeamFinance::term($adminId,$at);
        if ($term !== null) { return round(match($term['basis']) { 'percent'=>max(0,$total)*(float)$term['rate']/100, 'booking'=>(float)$term['rate'], 'flat'=>max(0,$seats)*(float)$term['rate'], default=>0.0 },2); }
        // A per-agent override beats the company scheme entirely: their own
        // flat ₹ per passenger, or forced onto the percent engine (which in
        // turn honours their commission_percent when one is set).
        $ov = self::commissionOverrideFor($adminId);
        if ($ov['mode'] === 'booking') {
            return round((float) $ov['flat'], 2);
        }
        if ($ov['mode'] === 'flat') {
            return round(($ov['flat'] ?? self::flatRateFor($adminId)) * max(1, $seats), 2);
        }
        if ($ov['mode'] === 'percent') {
            return self::commissionOn($total, $adminId);
        }

        if (!self::flatMode()) {
            return self::commissionOn($total, $adminId);
        }

        // A booking always carries at least one passenger; guard against a
        // zero count so a seat-row hiccup cannot silently pay nothing.
        return round(self::flatRateFor($adminId) * max(1, $seats), 2);
    }

    /** Human note for the ledger row, so the agent can see how it was worked out. */
    public static function commissionNoteFor(int $adminId, int $seats, float $total, ?string $at = null, int $bookingId = 0): string
    {
        if (self::staffCommissionOff($adminId)) {
            return max(1, $seats) . ' passengers · staff — passenger count only, no commission';
        }
        $own = self::ticketRate($bookingId, $adminId);
        if ($own !== null) {
            return max(1, $seats) . ' x ' . inr($own) . ' (agreed for this ticket)';
        }
        require_once __DIR__.'/teamfinance.php';$t=TeamFinance::term($adminId,$at);if($t){return match($t['basis']){'percent'=>$t['rate'].'% of eligible fare '.inr($total),'flat'=>$seats.' passengers × '.inr((float)$t['rate']),'booking'=>'1 booking × '.inr((float)$t['rate']),default=>'Salary only'}.' (terms #'.$t['id'].')';}
        // Says what was ACTUALLY paid — an override note must not read like
        // the company tier, or the office can never explain a payout.
        $ov = self::commissionOverrideFor($adminId);
        if ($ov['mode'] === 'booking') {
            return '1 ticket x ' . inr((float) $ov['flat']) . ' (agent override)';
        }
        if ($ov['mode'] === 'flat') {
            return max(1, $seats) . ' x ' . inr($ov['flat'] ?? self::flatRateFor($adminId)) . ' (agent override)';
        }
        if ($ov['mode'] === 'percent') {
            return self::commissionPercentFor($adminId) . '% of ' . inr($total) . ' (agent override)';
        }

        if (!self::flatMode()) {
            return self::commissionPercentFor($adminId) . '% of ' . inr($total);
        }
        $seats = max(1, $seats);
        return $seats . ' x ' . inr(self::flatRateFor($adminId))
             . ' (' . (self::agentTypeFor($adminId) === 'joint' ? 'team/organisation' : 'direct') . ' agent)';
    }

    /* =================================================================
     *  19 Nov 2026 (u5: AG-1 / AG-3) — per-head tracking, staff = manpower
     *
     *  Owner: "per head kati — agent le kati yatru lyayo, ₹ kati, staff lai
     *  commission chhaina, manpower matra". One rate resolver (it lived as a
     *  closure inside ticket-statement.php) and one passenger counter that
     *  uses Ticket Statement's counting rule, so the agent's own app, the
     *  agents list, the Agent Portal and Ticket Statement show one number.
     * ================================================================= */

    /** The admins.role of one login ('' when gone). Cached per request. */
    public static function roleOf(int $adminId): string
    {
        static $cache = [];
        if ($adminId <= 0) {
            return '';
        }
        if (!array_key_exists($adminId, $cache)) {
            try {
                $cache[$adminId] = (string) Database::scalar('SELECT role FROM admins WHERE id = :id', ['id' => $adminId], '');
            } catch (Throwable $e) {
                $cache[$adminId] = '';
            }
        }
        return $cache[$adminId];
    }

    /**
     * AG-3: true while staff_commission_off (default ON — owner, 19 Nov) says this
     * seller earns no NEW commission: every office / staff login (superadmin, manager,
     * accountant, support, operations, scanner crew, a SHG-S staff code credited at
     * the desk). A role 'agent' keeps their commission exactly as before.
     *
     * Fix 19 Nov (review): a role 'counter' login is a desk, but on live every active
     * counter login is ALSO a SHG-S staff member (ap_members.staff_no) — and the desk
     * lists (desk picker, quick-ticket) label every SHG-S entry "staff (no commission)".
     * So a counter login holding a staff number counts as staff too while
     * staff_commission_counter_staff_off is on (default ON — the owner's "staff =
     * manpower only"); 0 = counter logins keep earning even with a staff number.
     * A counter desk WITHOUT a staff number always keeps its commission.
     * Ledger rows already posted are never touched; cash_due is unaffected.
     */
    public static function staffCommissionOff(int $adminId): bool
    {
        if ($adminId <= 0 || !Settings::getBool('staff_commission_off', true)) {
            return false;
        }
        $role = self::roleOf($adminId);
        if ($role === '' || $role === 'agent') {
            return false;
        }
        if ($role === 'counter') {
            return Settings::getBool('staff_commission_counter_staff_off', true) && self::staffNoOf($adminId) > 0;
        }
        return true;
    }

    /** The SHG-S staff number (ap_members.staff_no) this login holds, 0 = none. Cached per request. */
    public static function staffNoOf(int $adminId): int
    {
        static $cache = [];
        if ($adminId <= 0) {
            return 0;
        }
        if (isset($cache[$adminId])) {
            return $cache[$adminId];   // only a held number is cached: one handed out mid-request is seen
        }
        try {
            $n = (int) Database::scalar('SELECT COALESCE(staff_no, 0) FROM ap_members WHERE admin_id = :a', ['a' => $adminId], 0);
        } catch (Throwable $e) {
            return 0;   // AgentPro not installed
        }
        if ($n > 0) {
            $cache[$adminId] = $n;
        }
        return $n;
    }

    /**
     * The per-passenger price this seller earns, as the office set it:
     * TeamFinance terms > per-agent override > company tier rate.
     * Moved verbatim from admin/ticket-statement.php ($rateOf, 9 Nov 2026).
     *
     * @return array{amount: float, label: string, source: string, basis: string}
     *         source: terms | own | company | staff; basis: flat | booking | percent | salary | none
     */
    public static function perHeadRate(int $adminId): array
    {
        $pct = static fn(float $p): string => rtrim(rtrim(number_format($p, 2), '0'), '.') . '%';
        if (self::staffCommissionOff($adminId)) {
            return ['amount' => 0.0, 'label' => 'यात्रु गन्ती मात्र · passenger count only', 'source' => 'staff', 'basis' => 'none'];
        }
        require_once __DIR__ . '/teamfinance.php';
        $t = TeamFinance::term($adminId);
        if ($t !== null) {
            $r = (float) $t['rate'];
            return match ((string) $t['basis']) {
                'flat'    => ['amount' => $r, 'label' => inr($r) . ' / passenger', 'source' => 'terms', 'basis' => 'flat'],
                'booking' => ['amount' => $r, 'label' => inr($r) . ' / booking', 'source' => 'terms', 'basis' => 'booking'],
                'percent' => ['amount' => $r, 'label' => $pct($r) . ' of fare', 'source' => 'terms', 'basis' => 'percent'],
                default   => ['amount' => 0.0, 'label' => 'Salary only', 'source' => 'terms', 'basis' => 'salary'],
            };
        }
        $ov = self::commissionOverrideFor($adminId);
        if ($ov['mode'] === 'flat' || $ov['mode'] === 'booking') {
            $r = (float) ($ov['flat'] ?? self::flatRateFor($adminId));
            return ['amount' => $r, 'label' => inr($r) . ($ov['mode'] === 'booking' ? ' / booking' : ' / passenger'),
                    'source' => 'own', 'basis' => $ov['mode']];
        }
        if ($ov['mode'] === 'percent' || !self::flatMode()) {
            $p = (float) self::commissionPercentFor($adminId);
            return ['amount' => $p, 'label' => $pct($p) . ' of fare', 'source' => $ov['mode'] === 'percent' ? 'own' : 'company', 'basis' => 'percent'];
        }
        $r = self::flatRateFor($adminId);
        return ['amount' => $r, 'label' => inr($r) . ' / passenger', 'source' => 'company', 'basis' => 'flat'];
    }

    /**
     * Tickets, passengers ("heads"), ticket value (sales) and commission earned on
     * the sales credited to this seller (sold_by_admin_id) made between $from and
     * $to (both inclusive, Y-m-d). Same rule as Ticket Statement: a passenger =
     * one outbound seat; confirmed / completed / desk-pending count, cancelled
     * are given apart and never in the totals. commission = the net commission
     * rows (commission + reversals) on exactly those bookings.
     * 'sales' is the ticket VALUE (total_amount) of those bookings — it includes
     * pending and unsettled COD, so it is never shown as money "collected"
     * (review fix 19 Nov). 'collected' is kept as an alias of 'sales' for old callers.
     *
     * @return array{tickets: int, heads: int, sales: float, collected: float, commission: float, cancelled: int}
     */
    public static function headcount(int $adminId, string $from, string $to): array
    {
        $out = ['tickets' => 0, 'heads' => 0, 'sales' => 0.0, 'collected' => 0.0, 'commission' => 0.0, 'cancelled' => 0];
        $ok = static fn(string $d): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;
        if ($adminId <= 0 || !$ok($from) || !$ok($to)) {
            return $out;
        }
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $p = ['a' => $adminId, 'f' => $from . ' 00:00:00', 't' => date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00'];
        $seat = "GREATEST(1, COALESCE((SELECT SUM(l.seat_count) FROM booking_legs l WHERE l.booking_id = b.id AND l.leg_type = 'outbound'), 0))";
        try {
            $r = Database::fetch(
                "SELECT SUM(CASE WHEN b.status <> 'cancelled' THEN 1 ELSE 0 END) AS tickets,
                        SUM(CASE WHEN b.status <> 'cancelled' THEN $seat ELSE 0 END) AS heads,
                        SUM(CASE WHEN b.status <> 'cancelled' THEN b.total_amount ELSE 0 END) AS collected,
                        SUM(CASE WHEN b.status = 'cancelled' THEN $seat ELSE 0 END) AS cancelled
                   FROM bookings b
                  WHERE b.sold_by_admin_id = :a AND b.created_at >= :f AND b.created_at < :t
                    AND b.status IN ('confirmed','completed','pending','cancelled')",
                $p
            );
            $c = Database::scalar(
                "SELECT COALESCE(SUM(l.amount), 0) FROM agent_ledger l JOIN bookings b ON b.id = l.booking_id
                  WHERE l.agent_admin_id = :a AND l.entry_type IN ('commission','commission_void')
                    AND b.created_at >= :f AND b.created_at < :t",
                $p, 0
            );
        } catch (Throwable $e) {
            Logger::warning('AgentWallet::headcount failed: ' . $e->getMessage(), [], 'agent');
            return $out;
        }
        return [
            'tickets'    => (int) ($r['tickets'] ?? 0),
            'heads'      => (int) ($r['heads'] ?? 0),
            'sales'      => round((float) ($r['collected'] ?? 0), 2),
            'collected'  => round((float) ($r['collected'] ?? 0), 2),   // alias of 'sales' (ticket value, not cash in hand)
            'commission' => round((float) $c, 2),
            'cancelled'  => (int) ($r['cancelled'] ?? 0),
        ];
    }

    /**
     * Today / this month / all time, for the agent's app and the office tiles.
     *
     * @return array{today: array, month: array, all: array}
     */
    public static function headcountSet(int $adminId): array
    {
        $today = date('Y-m-d');
        return [
            'today' => self::headcount($adminId, $today, $today),
            'month' => self::headcount($adminId, date('Y-m-01'), $today),
            'all'   => self::headcount($adminId, '2000-01-01', $today),
        ];
    }

    /* =================================================================
     *  Profile
     * ================================================================= */

    /**
     * One agent's profile, defaults filled in. Never returns null so the
     * admin screens can read fields without guarding every one.
     *
     * @return array<string, mixed>
     */
    public static function profile(int $adminId): array
    {
        try {
            $row = Database::fetch('SELECT * FROM admin_profiles WHERE admin_id = :a', ['a' => $adminId]);
        } catch (Throwable $e) {
            $row = null;   // migration not run yet — degrade to defaults
        }

        $profile = self::PROFILE_DEFAULTS;
        if ($row !== null) {
            foreach (self::PROFILE_DEFAULTS as $k => $_) {
                if (array_key_exists($k, $row) && $row[$k] !== null) {
                    $profile[$k] = $row[$k];
                }
            }
        }
        if ($profile['cash_limit'] === 0.0 || $profile['cash_limit'] === '0.00') {
            $profile['cash_limit'] = Settings::getFloat('agent_cash_limit_default', 0.0);
        }

        return $profile;
    }

    /**
     * The cash-in-hand limit the lists highlight against (15 Oct 2026, owner:
     * "agents holding more than Rs 10,000 — show them in red"). The agent's
     * own profile cash_limit, else the company default
     * (agent_cash_limit_default), else the amount of the "Ticket cash held too
     * long" alert (Admin -> Notifications), so the register, the settlement
     * list and the ranking all name the same agents the bell does.
     * 0 = no limit anywhere. DISPLAY ONLY — nothing here blocks a sale
     * (agent_cash_limit_enforce in assertMaySell() does that, unchanged).
     */
    public static function effectiveCashLimit(float $own): float
    {
        if ($own > 0.009) {
            return round($own, 2);
        }
        // Both reads come from the Settings cache - cheap per row.
        $fallback = Settings::getFloat('agent_cash_limit_default', 0.0);
        if ($fallback <= 0.009) {
            try {
                require_once INCLUDE_PATH . '/adminalerts.php';
                $fallback = (float) Settings::getInt('alert_cash_holding_amount', (int) (AdminAlerts::RULES['cash_holding'][3]['amount'][1] ?? 0));
            } catch (Throwable $e) {
                $fallback = 0.0;
            }
        }
        return max(0.0, round($fallback, 2));
    }

    /**
     * effectiveCashLimit() for many sellers in ONE profile read (the
     * settlement list and the ranking board show every agent at once).
     *
     * @param  list<int> $ids
     * @return array<int, float> admin id => limit (0 = none)
     */
    public static function cashLimitMap(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
        $own = [];
        if ($ids !== []) {
            try {
                foreach (Database::fetchAll(
                    'SELECT admin_id, cash_limit FROM admin_profiles WHERE admin_id IN (' . implode(',', $ids) . ')'   // ints only - safe to inline
                ) as $p) {
                    $own[(int) $p['admin_id']] = (float) ($p['cash_limit'] ?? 0);
                }
            } catch (Throwable $e) {
                $own = [];
            }
        }
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = self::effectiveCashLimit($own[$id] ?? 0.0);
        }
        return $out;
    }

    /**
     * Create or update a profile. Only the keys given are written, so a
     * form that shows half the fields cannot blank the other half.
     *
     * @param array<string, mixed> $data
     */
    public static function saveProfile(int $adminId, array $data): void
    {
        $clean = [];

        if (array_key_exists('display_phone', $data))  { $clean['display_phone']  = Security::clean((string) $data['display_phone'], 20); }
        if (array_key_exists('whatsapp', $data))       { $clean['whatsapp']       = self::cleanPhone((string) $data['whatsapp']); }
        if (array_key_exists('display_email', $data))  { $clean['display_email']  = Security::email((string) $data['display_email']); }
        if (array_key_exists('counter_name', $data))   { $clean['counter_name']   = Security::clean((string) $data['counter_name'], 120); }
        /* The desk's short code — NPJ, MSA, RPD (24 Sep 2026). Upper-cased
           and reduced to letters, digits and a dash, because it is printed
           on a ticket and read back over a phone: a code with a space or an
           emoji in it is a code nobody can say. Free text on purpose — a new
           desk can be given one before anybody edits the counter_locations
           list, which only supplies the suggestions. */
        if (array_key_exists('counter_code', $data)) {
            $cc = mb_strtoupper(trim((string) $data['counter_code']));
            $cc = preg_replace('/[^A-Z0-9\-]/', '', $cc) ?? '';
            $clean['counter_code'] = mb_substr($cc, 0, 16);
        }
        if (array_key_exists('agent_kind', $data))     { $clean['agent_kind']     = self::normaliseKind((string) $data['agent_kind']); }
        if (array_key_exists('contact_person', $data)) { $clean['contact_person'] = Security::clean((string) $data['contact_person'], 120); }
        if (array_key_exists('address', $data))        { $clean['address']        = Security::clean((string) $data['address'], 255); }
        if (array_key_exists('payout_method', $data))  { $clean['payout_method']  = Security::clean((string) $data['payout_method'], 40); }
        if (array_key_exists('payout_account', $data)) { $clean['payout_account'] = Security::clean((string) $data['payout_account'], 120); }
        if (array_key_exists('notes', $data))          { $clean['notes']          = Security::clean((string) $data['notes'], 500); }

        if (array_key_exists('commission_percent', $data)) {
            $pct = trim((string) $data['commission_percent']);
            // Blank means "use the company rate", which is a real choice —
            // it must be storable, so it maps to NULL rather than to 0.
            if ($pct === '') {
                $clean['commission_percent'] = null;
            } else {
                $pct = (float) $pct;
                if ($pct < 0 || $pct > 100) {
                    throw new RuntimeException('Commission % must be between 0 and 100.');
                }
                $clean['commission_percent'] = $pct;
            }
        }

        if (array_key_exists('cash_limit', $data)) {
            $clean['cash_limit'] = max(0.0, round((float) $data['cash_limit'], 2));
        }

        if (array_key_exists('id_type', $data)) {
            $t = Security::clean((string) $data['id_type'], 40);
            $clean['id_type'] = in_array($t, self::ID_TYPES, true) ? $t : '';
        }
        if (array_key_exists('id_number', $data)) {
            $clean['id_number'] = Security::clean((string) $data['id_number'], 60);
        }
        if (array_key_exists('photo_path', $data)) {
            // Stored, never echoed as a path the browser controls — see
            // savePhoto(), which is the only thing that should set this.
            $clean['photo_path'] = Security::clean((string) $data['photo_path'], 255);
        }

        if (array_key_exists('daily_booking_limit', $data)) {
            $clean['daily_booking_limit'] = max(0, (int) $data['daily_booking_limit']);
        }

        if (array_key_exists('suspended_reason', $data)) {
            $clean['suspended_reason'] = Security::clean((string) $data['suspended_reason'], 255);
        }
        if (array_key_exists('suspended_at', $data)) {
            $v = $data['suspended_at'];
            $clean['suspended_at'] = ($v === null || $v === '') ? null : (string) $v;
        }

        if (array_key_exists('joined_on', $data)) {
            $d = trim((string) $data['joined_on']);
            $clean['joined_on'] = ($d !== '' && Security::isValidDate($d)) ? $d : null;
        }

        /* KYC (17 Sep 2026). Whitelisted like id_type: a status outside the
           ENUM would make the UPDATE fail on a strict server, so it is
           refused here with a message the form can show. */
        if (array_key_exists('kyc_status', $data)) {
            $s = strtolower(trim((string) $data['kyc_status']));
            if (!in_array($s, self::KYC_STATUSES, true)) {
                throw new RuntimeException('Unknown KYC status.');
            }
            $clean['kyc_status'] = $s;
        }
        if (array_key_exists('kyc_note', $data)) {
            $clean['kyc_note'] = Security::clean((string) $data['kyc_note'], 255);
        }
        if (array_key_exists('id_expires_on', $data)) {
            $d = trim((string) $data['id_expires_on']);
            $clean['id_expires_on'] = ($d !== '' && Security::isValidDate($d)) ? $d : null;
        }
        if (array_key_exists('kyc_verified_by', $data)) {
            $clean['kyc_verified_by'] = (int) $data['kyc_verified_by'] > 0 ? (int) $data['kyc_verified_by'] : null;
        }
        if (array_key_exists('kyc_verified_at', $data)) {
            $v = $data['kyc_verified_at'];
            $clean['kyc_verified_at'] = ($v === null || $v === '') ? null : (string) $v;
        }
        foreach (['kyc_doc_path', 'kyc_doc2_path'] as $pk) {
            if (array_key_exists($pk, $data)) {
                // Stored, never echoed — saveKycDoc() is the only thing that
                // should set these, exactly like photo_path above.
                $clean[$pk] = Security::clean((string) $data[$pk], 255);
            }
        }
        /* Country of the agent's number (17 Sep 2026): only the two the
           company dials. Blank clears it; dropped on an un-migrated DB. */
        if (array_key_exists('country_code', $data)) {
            $cc = preg_replace('/\D/', '', (string) $data['country_code']) ?? '';
            $clean['country_code'] = in_array($cc, ['977', '91'], true) ? $cc : null;
            if (!self::profileHasColumn('country_code')) {
                unset($clean['country_code']);
            }
        }

        // An un-migrated database has no KYC columns: drop those keys so the
        // rest of the profile still saves, rather than failing the whole form.
        if (!self::kycAvailable()) {
            foreach (self::KYC_KEYS as $kk) {
                unset($clean[$kk]);
            }
        }

        if ($clean === []) {
            return;
        }

        $exists = Database::exists('SELECT 1 FROM admin_profiles WHERE admin_id = :a', ['a' => $adminId]);
        if ($exists) {
            Database::update('admin_profiles', $clean, 'admin_id = :a', ['a' => $adminId]);
        } else {
            Database::insert('admin_profiles', $clean + ['admin_id' => $adminId]);
        }

        Logger::audit('agent.profile', 'admin', (string) $adminId, null, $clean, 'Agent profile updated');
    }

    /**
     * Create one agent account — THE creation path (15 Oct 2026, owner: "add a
     * new agent in under 30 seconds, minimal fields"). The register's Quick add
     * (admin/agents.php) and Staff & Approvals' agent form (admin/staff.php)
     * both come through here, so a new agent is always made the same way:
     *
     *   username  = the mobile (the agent-signup.php rule; 'agent_<mobile>' when
     *               that is taken) unless the caller typed one
     *   password  = the one typed, else an unguessable random hash — the office
     *               issues the real one later (agent.php#loginCredentials);
     *               until then the code + mobile + OTP door works
     *   active, never forced to change the password (the agent rule)
     *   profile   = kind, contact person, WhatsApp, display phone, city
     *   SHG code  = the next free number in the kind's band (org 1-20, person 21+)
     *   then agent.registered (the welcome WhatsApp) and one staff.create audit row.
     *
     * The mobile and the email must not belong to any other staff account.
     *
     * @param  array{username?: string, password?: string, contact_person?: string, whatsapp?: string} $opt
     * @return int the new admins.id
     * @throws RuntimeException with a message the form can show as it is
     */
    public static function createAgent(string $name, string $mobile, string $kind, string $city, ?string $email, int $by, array $opt = []): int
    {
        $name     = trim(Security::clean($name, 120));
        $phone    = trim(Security::clean($mobile, 20));
        $digits   = preg_replace('/\D+/', '', $phone) ?? '';
        $kind     = self::normaliseKind($kind);
        $city     = trim(Security::clean($city, 120));
        $emailRaw = trim((string) $email);
        $emailOk  = $emailRaw === '' ? '' : Security::email($emailRaw);
        $username = strtolower(trim(Security::clean((string) ($opt['username'] ?? ''), 60)));
        $password = (string) ($opt['password'] ?? '');

        if (mb_strlen($name) < 2) {
            throw new RuntimeException('Enter the agent\'s name (at least 2 letters).');
        }
        // No typed username: the mobile IS the username, so it must be real.
        if ($username === '' && (strlen($digits) < 10 || strlen($digits) > 15)) {
            throw new RuntimeException('Enter a valid mobile number (10 to 15 digits).');
        }
        if ($username !== '' && !preg_match('/^[a-z0-9_.@\-]{3,60}$/', $username)) {
            throw new RuntimeException('Username must be 3–60 chars: letters, numbers, . _ - @ only.');
        }
        if ($password !== '' && strlen($password) < 8) {
            throw new RuntimeException('The password must be at least 8 characters.');
        }
        if ($emailRaw !== '' && $emailOk === '') {
            throw new RuntimeException('Enter a valid email address (or leave it blank).');
        }
        if ($emailOk !== '' && Database::exists('SELECT 1 FROM admins WHERE LOWER(email) = :e LIMIT 1', ['e' => strtolower($emailOk)])) {
            throw new RuntimeException('That email is already used by another staff account.');
        }
        // The same mobile on two accounts makes the register's Edit refuse both
        // (agents.php) and the OTP door ambiguous — checked as typed and as digits.
        // review fix: compare the last 10 digits too, so '98765 43210' / '+91 9876543210' stored by staff.php match
        $last10 = strlen($digits) >= 10 ? substr($digits, -10) : '';
        if ($phone !== '' && Database::exists("SELECT 1 FROM admins WHERE phone = :p1 OR phone = :p2 OR (:p3 <> '' AND RIGHT(REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', ''), 10) = :p4) LIMIT 1", ['p1' => $phone, 'p2' => $digits !== '' ? $digits : $phone, 'p3' => $last10, 'p4' => $last10])) {
            throw new RuntimeException('That mobile number already belongs to another staff account.');
        }
        if ($username === '') {
            $username = $digits;
            if (Database::exists('SELECT 1 FROM admins WHERE username = :u LIMIT 1', ['u' => $username])) {
                $username = 'agent_' . $digits;
            }
        }
        if (Database::exists('SELECT 1 FROM admins WHERE username = :u LIMIT 1', ['u' => $username])) {
            throw new RuntimeException('That username is already taken.');
        }

        $newId = Database::insert('admins', [
            'username'       => $username,
            'password_hash'  => Security::hashPassword($password !== '' ? $password : bin2hex(random_bytes(12))),
            'full_name'      => $name,
            'email'          => $emailOk !== '' ? $emailOk : null,
            'phone'          => $phone !== '' ? $phone : null,
            'role'           => 'agent',
            'is_active'      => 1,
            // An agent's password is issued by the office and used as handed
            // over; the forced change bounces them to a page built for staff.
            'must_change_pw' => 0,
        ]);
        Logger::audit('staff.create', 'admin', $username, null,
            ['role' => 'agent', 'kind' => $kind, 'by' => $by, 'password' => $password !== '' ? 'typed' : 'not issued yet'], 'new agent account');

        // Kind first, so the serial below follows the right band.
        try {
            $prof = [
                'agent_kind'     => $kind,
                'contact_person' => (string) ($opt['contact_person'] ?? ''),
                'whatsapp'       => (string) ($opt['whatsapp'] ?? ''),
                'display_phone'  => $digits !== '' ? $digits : $phone,
            ];
            if ($city !== '') {
                $prof['counter_name'] = $city;
            }
            self::saveProfile($newId, $prof);
        } catch (Throwable $e) {
            Logger::error('Agent profile save failed on create', ['e' => $e->getMessage()], 'automation');
        }
        // Login-ready in one step. Best effort: a full code map never blocks the account.
        try {
            $code = self::nextFreeAgentCode($kind);
            if ($code !== null) {
                self::setAgentCode($newId, $code, $by);
            }
        } catch (Throwable $e) {
            Logger::error('Auto agent-code failed', ['e' => $e->getMessage()], 'automation');
        }
        // Welcome WhatsApp with the code + agent-portal link (agent_notify_enabled).
        // 23 Oct 2026 (owner: "admin approve paxi ID password WhatsApp ma aaos"): the approve door sends
        // ONE message with the username + password itself (Notify::agentCredentials), so it asks for no welcome here.
        if (empty($opt['no_welcome'])) {
            EventBus::emit('agent.registered', ['admin_id' => $newId, 'full_name' => $name, 'phone' => $phone]);
        }

        return $newId;
    }

    /**
     * A first password the office hands over on WhatsApp (23 Oct 2026). 8 characters from an alphabet
     * without look-alikes (no 0/O, 1/l/I), always at least one letter and one digit, so it passes
     * TeamPortal::PW_MIN and is typed right from a phone screen. Changed at the first sign-in (must_change_pw).
     */
    public static function tempPassword(): string
    {
        $letters = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz';
        $digits  = '23456789';
        $all     = $letters . $digits;
        $out     = [$letters[random_int(0, strlen($letters) - 1)], $digits[random_int(0, strlen($digits) - 1)]];
        while (count($out) < 8) {
            $out[] = $all[random_int(0, strlen($all) - 1)];
        }
        shuffle($out);
        return implode('', $out);
    }


    /**
     * Store an agent's photo and return the value to record on the profile.
     *
     * Reuses the payment-proof validator, so the real MIME type is read out
     * of the file rather than trusted from the browser, and the same
     * unguessable filename, so a photo cannot be found by walking uploads/.
     * That tree is served but never executed (uploads/.htaccess), which is
     * what makes handing the path straight to an <img> safe here.
     *
     * @param array<string, mixed> $file entry from $_FILES
     */
    public static function savePhoto(int $adminId, array $file): string
    {
        $check = Security::validateUpload($file);
        if (!$check['ok']) {
            throw new RuntimeException($check['error'] ?? 'Upload failed.');
        }

        // The shared validator also accepts PDF, which is right for payment
        // proof and wrong for a face — narrow it here.
        $ext = strtolower((string) ($check['ext'] ?? ''));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            throw new RuntimeException('The photo must be a JPG, PNG or WEBP image.');
        }

        $dir = UPLOAD_PATH . '/agents';
        ensureDir($dir);

        $filename = Security::safeFilename($ext);
        if (!move_uploaded_file((string) $file['tmp_name'], $dir . '/' . $filename)) {
            throw new RuntimeException('Could not save the photo.');
        }

        // One current photo per agent — replace rather than accumulate, or
        // every re-upload leaves an orphan nobody ever cleans up.
        $old = (string) (self::profile($adminId)['photo_path'] ?? '');
        if ($old !== '' && str_starts_with($old, 'agents/')) {
            @unlink(UPLOAD_PATH . '/' . $old);
        }

        return 'agents/' . $filename;
    }


    /* =================================================================
     *  KYC — the ID document on file and whether the office verified it
     *  (17 Sep 2026, database/upgrade-2026-09-agent-kyc.sql)
     *
     *  Two files (front / back or address proof), a four-state status and
     *  who verified it when. The files live under uploads/agents-kyc/ but,
     *  unlike a face photo, are NEVER linked as /uploads/... — nginx serves
     *  that tree to anyone, and an ID card is not a thing to leave on a
     *  public URL. Pages stream them through an admin-gated script.
     * ================================================================= */

    /** Cached per request: which optional admin_profiles columns exist. @var array<string,bool> */
    private static array $profileCols = [];

    /** True when admin_profiles has $col (optional columns added by later migrations). */
    public static function profileHasColumn(string $col): bool
    {
        if (!array_key_exists($col, self::$profileCols)) {
            try {
                self::$profileCols[$col] = Database::exists(
                    "SELECT 1 FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_profiles' AND COLUMN_NAME = :c",
                    ['c' => $col]
                );
            } catch (Throwable $e) {
                self::$profileCols[$col] = false;
            }
        }
        return self::$profileCols[$col];
    }

    /** Cached per request: does admin_profiles carry the KYC columns yet? */
    private static ?bool $kycAvailable = null;

    /** True once database/upgrade-2026-09-agent-kyc.sql has been applied. */
    public static function kycAvailable(): bool
    {
        if (self::$kycAvailable === null) {
            try {
                self::$kycAvailable = Database::exists(
                    "SELECT 1 FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_profiles'
                        AND COLUMN_NAME = 'kyc_status'"
                );
            } catch (Throwable $e) {
                self::$kycAvailable = false;
            }
        }
        return self::$kycAvailable;
    }

    /**
     * Store one KYC document for an agent and record it on the profile.
     *
     * $slot '1' = the ID document (kyc_doc_path), '2' = the second page /
     * back side / address proof (kyc_doc2_path). Same validator as the
     * photo (real MIME read from the bytes, unguessable filename) but
     * WITHOUT the image-only narrowing: a scanned PDF is the commonest
     * shape an ID arrives in. The previous file in that slot is deleted so
     * a re-upload never leaves an orphan. Unlike savePhoto() this writes
     * the profile itself — a caller that forgot would strand the file.
     *
     * An upload onto a 'none' or 'rejected' profile moves it to
     * 'submitted' (a fresh document is a re-submission); a 'verified' or
     * 'submitted' status is left for the office to decide.
     *
     * @param array<string, mixed> $file entry from $_FILES
     * @return string the stored path, 'agents-kyc/<file>'
     */
    public static function saveKycDoc(int $adminId, array $file, string $slot = '1'): string
    {
        if ($adminId <= 0) {
            throw new RuntimeException('Choose an agent first.');
        }
        if (!self::kycAvailable()) {
            throw new RuntimeException('KYC is not set up yet — run database/upgrade-2026-09-agent-kyc.sql first.');
        }
        $slot   = $slot === '2' ? '2' : '1';
        $column = $slot === '2' ? 'kyc_doc2_path' : 'kyc_doc_path';

        $check = Security::validateUpload($file);
        if (!$check['ok']) {
            throw new RuntimeException($check['error'] ?? 'Upload failed.');
        }
        $ext = strtolower((string) ($check['ext'] ?? ''));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true)) {
            throw new RuntimeException('The ID document must be a JPG, PNG, WEBP image or a PDF.');
        }

        $dir = UPLOAD_PATH . '/agents-kyc';
        ensureDir($dir);

        $filename = Security::safeFilename($ext);
        if (!move_uploaded_file((string) $file['tmp_name'], $dir . '/' . $filename)) {
            throw new RuntimeException('Could not save the document.');
        }
        $path = 'agents-kyc/' . $filename;

        $profile = self::profile($adminId);
        $old     = (string) ($profile[$column] ?? '');
        if ($old !== '' && str_starts_with($old, 'agents-kyc/')) {
            @unlink(UPLOAD_PATH . '/' . $old);
        }

        $data = [$column => $path];
        if (in_array((string) ($profile['kyc_status'] ?? 'none'), ['none', 'rejected'], true)) {
            $data['kyc_status'] = 'submitted';
        }
        self::saveProfile($adminId, $data);

        Logger::audit('agent.kyc_doc', 'admin', (string) $adminId,
            ['slot' => $slot, 'path' => $old !== '' ? '(replaced)' : ''],
            ['slot' => $slot, 'ext' => $ext, 'size' => (int) ($check['size'] ?? 0)],
            'KYC document ' . $slot . ' uploaded');

        return $path;
    }

    /** Signed agreement file (relative path under uploads/agents-kyc/), or ''. */
    public static function agreementPath(int $adminId): string
    {
        $map = Settings::getArray('agent_agreements', []);
        return (string) ($map[(string) $adminId] ?? '');
    }

    /**
     * Store the agent's signed agreement next to the KYC documents (same
     * private folder, same viewer). Kept in the agent_agreements setting
     * like agent_salaries, so no table change is needed on the live server.
     */
    public static function saveAgreementDoc(int $adminId, array $file): string
    {
        if ($adminId <= 0) {
            throw new RuntimeException('Choose an agent first.');
        }
        $check = Security::validateUpload($file);
        if (!$check['ok']) {
            throw new RuntimeException($check['error'] ?? 'Upload failed.');
        }
        $ext = strtolower((string) ($check['ext'] ?? ''));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true)) {
            throw new RuntimeException('The agreement must be a JPG, PNG, WEBP image or a PDF.');
        }
        $dir = UPLOAD_PATH . '/agents-kyc';
        ensureDir($dir);
        $filename = Security::safeFilename($ext);
        if (!move_uploaded_file((string) $file['tmp_name'], $dir . '/' . $filename)) {
            throw new RuntimeException('Could not save the agreement.');
        }
        $path = 'agents-kyc/' . $filename;
        $map  = Settings::getArray('agent_agreements', []);
        $old  = (string) ($map[(string) $adminId] ?? '');
        if ($old !== '' && str_starts_with($old, 'agents-kyc/')) {
            @unlink(UPLOAD_PATH . '/' . $old);
        }
        $map[(string) $adminId] = $path;
        Settings::set('agent_agreements', $map, 'json', 'agent', false);
        Logger::audit('agent.agreement', 'admin', (string) $adminId, null,
            ['ext' => $ext, 'size' => (int) ($check['size'] ?? 0)], 'Agent agreement uploaded');
        return $path;
    }

    /**
     * The office's verdict on an agent's KYC: 'verified' (stamps who / when),
     * 'rejected' (with the reason in $note so the agent knows what to fix),
     * 'submitted' or 'none' (clears the stamp). Throws on an unknown status
     * or before the KYC migration has run — a silent no-op here would let
     * "Mark verified" appear to succeed while agent_kyc_required then
     * refused every sale.
     */
    public static function kycVerify(int $adminId, string $status, string $note, int $by): void
    {
        if ($adminId <= 0) {
            throw new RuntimeException('Choose an agent first.');
        }
        if (!self::kycAvailable()) {
            throw new RuntimeException('KYC is not set up yet — run database/upgrade-2026-09-agent-kyc.sql first.');
        }
        $status = strtolower(trim($status));
        if (!in_array($status, self::KYC_STATUSES, true)) {
            throw new RuntimeException('Unknown KYC status.');
        }

        $before = self::profile($adminId);
        $data   = [
            'kyc_status'      => $status,
            'kyc_note'        => $note,
            'kyc_verified_by' => $status === 'verified' ? $by : null,
            'kyc_verified_at' => $status === 'verified' ? date('Y-m-d H:i:s') : null,
        ];
        self::saveProfile($adminId, $data);

        Logger::audit(
            $status === 'verified' ? 'agent.kyc_verified' : 'agent.kyc_status',
            'admin',
            (string) $adminId,
            ['kyc_status' => (string) ($before['kyc_status'] ?? 'none')],
            ['kyc_status' => $status, 'note' => Security::clean($note, 255)],
            'KYC ' . $status . ' by admin #' . $by
        );
    }


    /* =================================================================
     *  Selling controls — which routes, and how many a day
     * ================================================================= */

    /**
     * Route ids this agent is restricted to.
     *
     * AN EMPTY ARRAY MEANS "EVERY ROUTE", not "no routes". Restriction is
     * opt-in: an agent is unrestricted until somebody names the routes they
     * are allowed to sell. Default-closed would have silently stopped every
     * existing agent from selling the day the migration ran.
     *
     * @return array<int, int>
     */
    public static function routePermissions(int $adminId): array
    {
        try {
            return array_map('intval', pluck(Database::fetchAll(
                'SELECT route_id FROM agent_route_permissions WHERE admin_id = :a ORDER BY route_id',
                ['a' => $adminId]
            ), 'route_id'));
        } catch (Throwable $e) {
            return [];   // migration not run yet — unrestricted, as before
        }
    }

    /**
     * Replace an agent's route permissions. An empty list clears the
     * restriction entirely (back to "may sell every route").
     *
     * @param array<int, int|string> $routeIds
     */
    public static function setRoutePermissions(int $adminId, array $routeIds, int $by = 0): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $routeIds), static fn(int $i): bool => $i > 0)));

        Database::transaction(static function () use ($adminId, $ids, $by): void {
            Database::delete('agent_route_permissions', 'admin_id = :a', ['a' => $adminId]);
            foreach ($ids as $rid) {
                Database::insert('agent_route_permissions', [
                    'admin_id'   => $adminId,
                    'route_id'   => $rid,
                    'created_by' => $by ?: null,
                ]);
            }
        });

        Logger::audit('agent.routes', 'admin', (string) $adminId, null,
            ['routes' => $ids], $ids === [] ? 'Route restriction cleared' : 'Route permissions set');
    }

    public static function maySellRoute(int $adminId, int $routeId): bool
    {
        $allowed = self::routePermissions($adminId);

        return $allowed === [] || in_array($routeId, $allowed, true);
    }

    /** How many bookings this agent has created today. */
    public static function bookingsToday(int $adminId): int
    {
        $today = date('Y-m-d');

        return (int) Database::scalar(
            'SELECT COUNT(*) FROM bookings
              WHERE sold_by_admin_id = :a AND created_at >= :d0 AND created_at < :d1',
            ['a' => $adminId, 'd0' => $today, 'd1' => date('Y-m-d', strtotime($today . ' +1 day'))],
            0
        );
    }

    /**
     * The daily cap for this agent — their own, else the company default.
     * 0 means no cap.
     */
    public static function dailyLimitFor(int $adminId): int
    {
        $own = (int) (self::profile($adminId)['daily_booking_limit'] ?? 0);

        return $own > 0 ? $own : Settings::getInt('agent_daily_booking_limit', 0);
    }

    /**
     * Gate a counter sale before it is written. Throws with a message meant
     * to be shown to the agent at the counter, so it says what to do next.
     *
     * Only counter agents are constrained: a manager or superadmin selling
     * from the same screen is not subject to an agent's route list or cap.
     */
    public static function assertMaySell(int $adminId, int $routeId): void
    {
        /* Who is bound: a signed-in counter agent (their own sale), or an
           agent sold FOR by a channel with no admin session at all — the
           WhatsApp assistant's staff_sell, which used to bypass every route
           list and daily cap. An office member (manager, owner) selling
           under an agent's code from their own screen is not bound. */
        if ($adminId <= 0) {
            return;
        }
        if (Auth::admin() !== null) {
            if (!Auth::isCounterAgent()) {
                return;                     // the office selling under an agent's code
            }
        } elseif (PHP_SAPI === 'cli') {
            return;                         // tests and cron act as the office
        }
        // A web request with no admin session can only be a machine channel
        // (the WhatsApp webhook) selling AS the agent: bound like the agent.
        if (!self::isAgentRow($adminId)) {
            return;
        }

        if (!self::maySellRoute($adminId, $routeId)) {
            throw new RuntimeException('You are not assigned to this route. Ask the office to add it to your account.');
        }

        $limit = self::dailyLimitFor($adminId);
        if ($limit > 0 && self::bookingsToday($adminId) >= $limit) {
            throw new RuntimeException(
                'You have reached your daily limit of ' . $limit . ' bookings. Ask the office to raise it.'
            );
        }

        /* 17 Sep 2026 — two office-switchable gates, BOTH OFF BY DEFAULT so
           nothing changes on deploy (upgrade-2026-09-agent-rules.sql):

           agent_cash_limit_enforce: the per-agent cash limit used to be a
           red card only. Switched on, an agent holding more than their limit
           must hand cash over before selling again. */
        if (Settings::getBool('agent_cash_limit_enforce', false)) {
            $cashLimit = (float) (self::profile($adminId)['cash_limit'] ?? 0);
            if ($cashLimit > 0) {
                $held = self::balances($adminId)['cash'];
                if ($held > $cashLimit + 0.009) {
                    throw new RuntimeException(
                        'You are holding ' . inr($held) . ' in cash, above your limit of ' . inr($cashLimit)
                        . '. Hand cash over to the office before selling again.'
                        . ' / तपाईंसँग नगद सीमाभन्दा बढी छ — पहिले अफिसमा नगद बुझाउनुहोस्।'
                    );
                }
            }
        }

        /* agent_kyc_required: selling needs a verified ID on file. */
        if (Settings::getBool('agent_kyc_required', false)) {
            $kyc = (string) (self::profile($adminId)['kyc_status'] ?? 'none');
            if ($kyc !== 'verified') {
                throw new RuntimeException(
                    'Your KYC is not verified yet (' . $kyc . '). Send your ID document to the office to be verified before selling.'
                    . ' / तपाईंको KYC प्रमाणित भएको छैन — अफिसमा परिचयपत्र बुझाउनुहोस्।'
                );
            }
        }

        /* 25 Nov 2026 (op5-credit): credit limit + the office's "Stop selling"
           hold (agent_credit_block_on, default on; no limit and no hold = no
           change). The rule lives in AgentCredit; this is only its door. */
        require_once INCLUDE_PATH . '/agentcredit.php';
        AgentCredit::assertRoom($adminId);
    }


    /* =================================================================
     *  Automatic accrual
     * ================================================================= */

    /**
     * A booking became confirmed — credit its seller.
     *
     * Idempotent by construction: the UNIQUE(booking_id, entry_type) index
     * means a second call inserts nothing, so re-approving a reversed
     * booking cannot pay commission twice.
     *
     * Never throws — a wallet problem must not be able to block a booking
     * confirmation.
     */
    public static function accrue(array $booking): void
    {
        try {
            if (!self::enabled()) {
                return;
            }

            $agentId   = (int) ($booking['sold_by_admin_id'] ?? 0);
            $bookingId = (int) ($booking['id'] ?? 0);
            if ($agentId <= 0 || $bookingId <= 0) {
                return;   // an online sale has no counter agent
            }
            /* Only a counter AGENT earns commission and owes cash through
               this ledger. sold_by_admin_id is stamped for every staff
               seller — the owner, a manager, a company ticket window — and
               each of them used to accrue ₹200 a seat of phantom commission
               plus a cash_due row, so the agent reports and the accounting
               page counted office sales as agent liabilities. */
            /* Integration 24 Sep 2026: behind commission_agent_only (OFF).
               On live the owner's and the counter's own sales carry these rows
               (≈ ₹10 lakh of cash_due across 272 bookings) and the reports read
               them; stopping them is the owner's accounting call, not a merge's. */
            if (Settings::getBool('commission_agent_only', false) && !self::isAgentRow($agentId)) {
                return;
            }

            /* Reversal-aware (§4 reversible payment review).
               A previous reject/cancel wrote a negative 'commission_void' row
               that nets this booking's commission to zero. The ORIGINAL
               'commission' row is still there, and UNIQUE(booking_id,
               entry_type) makes the insert below a silent no-op — so without
               this the agent would stay permanently unpaid after a
               reject -> re-approve cycle. Dropping the reversal restores the
               net to exactly the original commission, and still cannot pay
               twice (the commission row itself is never duplicated). */
            $unvoided = Database::delete(
                'agent_ledger',
                "booking_id = :b AND entry_type = 'commission_void'",
                ['b' => $bookingId]
            );
            if ($unvoided > 0) {
                Logger::audit(
                    'agent.commission_restored',
                    'booking',
                    (string) ($booking['pnr'] ?? ''),
                    ['commission' => 'voided'],
                    ['commission' => 'restored'],
                    'Re-approved after reversal — commission reinstated for agent #' . $agentId
                );
            }

            /* pro1: the agent's own discount comes out of the commission again - it stayed returned, so a reject by
               mistake followed by an approve paid the agent the discount too. Only a row voidFor() emptied. */
            foreach (Database::fetchAll(
                "SELECT id, note FROM agent_ledger
                  WHERE booking_id = :b AND entry_type = 'adjustment' AND ref LIKE 'DISCOUNT %' AND amount = 0 AND note LIKE '%[was -%'",
                ['b' => $bookingId]
            ) as $dr) {
                if (preg_match('/\[was (-\d+(?:\.\d+)?)\]$/', (string) $dr['note'], $was) === 1) {
                    Database::update('agent_ledger', [
                        'amount' => (float) $was[1],
                        'note'   => 'Discount given on ' . ($booking['pnr'] ?? '') . ' — taken from commission again after re-approval · छुट कमिसनबाट',
                    ], 'id = :i AND amount = 0', ['i' => (int) $dr['id']]);
                }
            }

            $total = (float) ($booking['total_amount'] ?? 0);
            // Flat commission is paid PER PASSENGER, so the seat count is part
            // of the sum — read from the live seat rows rather than trusting a
            // caller-supplied figure.
            $seats = self::seatCountFor($bookingId);
            $commBase = self::commissionBase($booking, $bookingId);   // 16 Nov 2026 (X1): no commission on luggage / infant fees
            $comm  = self::commissionForBooking($commBase, $agentId, $seats, (string)($booking['created_at'] ?? date('Y-m-d H:i:s')), $bookingId);

            if ($comm > 0) {
                self::insertEntry([
                    'agent_admin_id' => $agentId,
                    'booking_id'     => $bookingId,
                    'account'        => 'commission',
                    'entry_type'     => 'commission',
                    'amount'         => $comm,
                    'note'           => 'Commission on ' . ($booking['pnr'] ?? '')
                                        . ' (' . self::commissionNoteFor($agentId, $seats, $commBase, (string)($booking['created_at']??date('Y-m-d H:i:s')), $bookingId) . ')',
                    'ref'            => (string) ($booking['pnr'] ?? ''),
                ]);
            }

            /* 3 Oct 2026: re-approved AFTER a per-seat cancel. Dropping the
               reversal above restored the commission row, which still covers
               the seats the ticket had at sale — the agent would be paid for a
               seat that no longer travels. Keep the net at what the ticket
               earns today (never more than was first credited). */
            if ($unvoided > 0) {
                $orig = (float) Database::scalar(
                    "SELECT amount FROM agent_ledger WHERE booking_id = :b AND entry_type = 'commission'",
                    ['b' => $bookingId], 0
                );
                if ($orig > $comm) {
                    self::insertEntry([
                        'agent_admin_id' => $agentId,
                        'booking_id'     => $bookingId,
                        'account'        => 'commission',
                        'entry_type'     => 'commission_void',
                        'amount'         => round($comm - $orig, 2),
                        'note'           => 'Seats cancelled earlier stay reversed (' . ($booking['pnr'] ?? '') . ')',
                        'ref'            => (string) ($booking['pnr'] ?? ''),
                    ]);
                }
            }

            /* app1226: an advance booking - the seller holds only what reached their hand (the advance taken in cash is on
               the ledger since the sale), never the whole fare. */
            if ((float) ($booking['advance_amount'] ?? 0) > 0) {
                self::holdBalance($booking, $agentId);
                return;
            }

            /* Cash across the counter is money the agent now holds for us.
               17 Nov 2026 (S2): a pay-at-boarding fare settled with the cash
               holder 'office' (bus crew / office took it) or 'online' (UTR /
               UPI / eSewa into the company account) is NOT with the selling
               agent — commission above stays exactly as before, no cash_due. */
            if ($total > 0 && self::isCashSale($bookingId, $booking)) {
                self::insertEntry([
                    'agent_admin_id' => $agentId,
                    'booking_id'     => $bookingId,
                    'account'        => 'cash',
                    'entry_type'     => 'cash_due',
                    'amount'         => $total,
                    'note'           => 'Cash collected for ' . ($booking['pnr'] ?? ''),
                    'ref'            => (string) ($booking['pnr'] ?? ''),
                ]);
            }
        } catch (Throwable $e) {
            Logger::error('AgentWallet::accrue failed', ['booking' => $booking['pnr'] ?? '', 'err' => $e->getMessage()], 'agent');
        }
    }

    /**
     * A booking was cancelled or rejected — take the commission back.
     *
     * Cash is deliberately left alone: see the class docblock.
     */
    /**
     * 13 Nov 2026 (mg20): the discount an agent gave on their own sale comes out
     * of their commission — one 'adjustment' row on the commission account,
     * tied to the booking (UNIQUE(booking_id, entry_type) makes a replay a
     * no-op), ref "DISCOUNT <PNR>". voidFor() hands it back if the ticket is
     * cancelled or rejected.
     */
    public static function chargeDeskDiscount(int $agentId, int $bookingId, string $pnr, float $amount): void
    {
        $amount = round($amount, 2);
        if ($agentId <= 0 || $bookingId <= 0 || $amount <= 0) {
            return;
        }
        self::insertEntry([
            'agent_admin_id' => $agentId,
            'booking_id'     => $bookingId,
            'account'        => 'commission',
            'entry_type'     => 'adjustment',
            'amount'         => -$amount,
            'note'           => 'Discount given on ' . $pnr . ' — taken from commission · छुट कमिसनबाट',
            'ref'            => 'DISCOUNT ' . $pnr,
            'created_by'     => $agentId,
        ]);
        Logger::audit('agent.discount_from_commission', 'booking', $pnr, null, ['amount' => $amount], 'Agent #' . $agentId . ' gave a desk discount');
    }

    public static function voidFor(array $booking, string $reason = ''): void
    {
        try {
            $bookingId = (int) ($booking['id'] ?? 0);
            if ($bookingId <= 0) {
                return;
            }

            // 13 Nov 2026 (mg20): a cancelled ticket gives the agent back the discount taken from their commission
            // pro1 (24 Dec 2026): the amount stays readable in the note ([was -200.00]) - accrue() puts it back if the
            // ticket is approved again. `note` is written before `amount` (MySQL evaluates SET from left to right).
            Database::run(
                "UPDATE agent_ledger SET note = CONCAT(:n, ' [was ', amount, ']'), amount = 0
                  WHERE booking_id = :b AND entry_type = 'adjustment' AND ref LIKE 'DISCOUNT %' AND amount < 0",
                ['n' => 'Discount returned — ' . ($reason !== '' ? mb_substr($reason, 0, 80) : 'booking cancelled') . ' (' . ($booking['pnr'] ?? '') . ')',
                 'b' => $bookingId]
            );

            $earned = Database::fetch(
                "SELECT agent_admin_id, amount FROM agent_ledger
                  WHERE booking_id = :b AND entry_type = 'commission'",
                ['b' => $bookingId]
            );
            if ($earned === null || (float) $earned['amount'] <= 0) {
                return;
            }

            /* 3 Oct 2026: a per-seat cancel already wrote a PARTIAL void
               (BookingService::cancelSeat). UNIQUE(booking_id, entry_type)
               made the insert below a silent no-op, so cancelling the rest of
               the ticket left the agent holding the remaining seats'
               commission. Top the existing void up to the full amount so the
               booking nets to exactly zero. */
            $full = -1 * round((float) $earned['amount'], 2);
            $void = Database::fetch(
                "SELECT id, amount, note FROM agent_ledger WHERE booking_id = :b AND entry_type = 'commission_void' LIMIT 1",
                ['b' => $bookingId]
            );
            if ($void !== null) {
                if (round((float) $void['amount'], 2) > $full) {
                    Database::update('agent_ledger', [
                        'amount' => $full,
                        'note'   => mb_substr((string) $void['note'] . '; rest reversed — ' . ($reason !== '' ? $reason : 'booking cancelled'), 0, 255),
                    ], 'id = :i', ['i' => (int) $void['id']]);
                    Logger::audit('agent.commission_void_topup', 'booking', (string) ($booking['pnr'] ?? $bookingId),
                        ['void' => (float) $void['amount']], ['void' => $full], 'Partial reversal completed — ' . $reason);
                }
                return;
            }

            self::insertEntry([
                'agent_admin_id' => (int) $earned['agent_admin_id'],
                'booking_id'     => $bookingId,
                'account'        => 'commission',
                'entry_type'     => 'commission_void',
                'amount'         => -1 * (float) $earned['amount'],
                'note'           => 'Reversed — ' . ($reason !== '' ? $reason : 'booking cancelled')
                                    . ' (' . ($booking['pnr'] ?? '') . ')',
                'ref'            => (string) ($booking['pnr'] ?? ''),
            ]);
        } catch (Throwable $e) {
            Logger::error('AgentWallet::voidFor failed', ['booking' => $booking['pnr'] ?? '', 'err' => $e->getMessage()], 'agent');
        }
    }

    /**
     * app1226: a desk sale with an advance - the clerk holds the advance when it was cash (nothing for UPI / eSewa).
     * No commission yet: like every pay-at-boarding ticket it is earned when the balance is in (settleCod -> accrue).
     */
    public static function holdAdvance(array $booking, int $clerkId): void
    {
        try {
            $bid  = (int) ($booking['id'] ?? 0);
            $cash = $bid > 0 ? self::advanceCash($bid) : 0.0;
            if (!self::enabled() || $clerkId <= 0 || $cash <= 0
                || (Settings::getBool('commission_agent_only', false) && !self::isAgentRow($clerkId))) {
                return;
            }
            self::insertEntry([
                'agent_admin_id' => $clerkId,
                'booking_id'     => $bid,
                'account'        => 'cash',
                'entry_type'     => 'cash_due',
                'amount'         => $cash,
                'note'           => 'Advance cash taken for ' . ($booking['pnr'] ?? '') . ' · अग्रिम',
                'ref'            => (string) ($booking['pnr'] ?? ''),
            ]);
        } catch (Throwable $e) {
            Logger::error('AgentWallet::holdAdvance failed', ['booking' => $booking['pnr'] ?? '', 'err' => $e->getMessage()], 'agent');
        }
    }

    /** The part of an advance booking that a desk took in cash. */
    private static function advanceCash(int $bookingId): float
    {
        require_once __DIR__ . '/advancepay.php';
        return AdvancePay::deskCash($bookingId);
    }

    /** SQL: a settled boarding balance that is cash - 'cod', or corrected to 'cash' (settleCod's holder mark stays on the row). */
    private const BALANCE_CASH = "status = 'verified' AND (method = 'cod' OR (method = 'cash' AND COALESCE(gateway_payload, '') LIKE '%\"cod_holder\":%'))";

    /** The boarding balance (its 'cod' row) that is in the seller's own hand: 0 when the office, the crew or the bank has it. */
    private static function balanceWithSeller(int $bookingId, array $booking): float
    {
        if (self::codCashOffSeller($bookingId, $booking) || (($booking['_cod_holder'] ?? '') ?: self::codHolder($bookingId)) === 'online') {
            return 0.0;
        }
        /* a staff seller holds it only when they settled it themselves - a colleague's drawer is not theirs */
        $seller = (int) ($booking['sold_by_admin_id'] ?? 0);
        $mine   = (($booking['_cod_holder'] ?? '') ?: self::codHolder($bookingId)) === 'agent' ? '' : ' AND verified_by = ' . $seller;
        return round((float) Database::scalar(
            'SELECT COALESCE(SUM(amount), 0) FROM payments WHERE booking_id = :b AND ' . self::BALANCE_CASH . $mine,
            ['b' => $bookingId], 0
        ), 2);
    }

    /**
     * app1226: the balance of an advance booking was settled into the seller's hand. UNIQUE(booking_id, entry_type) allows one
     * cash_due row per booking: the same person's row grows to advance + balance; when somebody else took the advance the
     * balance is its own row (no booking_id, ref "BALANCE <PNR>"). Safe to run twice.
     */
    private static function holdBalance(array $booking, int $sellerId): void
    {
        $bid  = (int) $booking['id'];
        $pnr  = (string) ($booking['pnr'] ?? '');
        $bal  = self::balanceWithSeller($bid, $booking);
        $row  = Database::fetch("SELECT id, agent_admin_id, amount FROM agent_ledger WHERE booking_id = :b AND entry_type = 'cash_due' LIMIT 1", ['b' => $bid]);
        if ($bal <= 0) {
            return;
        }
        $base = ['agent_admin_id' => $sellerId, 'account' => 'cash', 'entry_type' => 'cash_due'];
        if ($row === null) {
            self::insertEntry($base + ['booking_id' => $bid, 'amount' => $bal, 'note' => 'Balance collected for ' . $pnr . ' · बाँकी', 'ref' => $pnr]);
        } elseif ((int) $row['agent_admin_id'] === $sellerId) {
            $sum = round(self::advanceCash($bid) + $bal, 2);
            if (abs($sum - (float) $row['amount']) > 0.009) {
                Database::update('agent_ledger', ['amount' => $sum, 'note' => 'Advance + balance collected for ' . $pnr], 'id = :i', ['i' => (int) $row['id']]);
                Logger::audit('agent.cash_due_balance', 'booking', $pnr, ['cash_due' => (float) $row['amount']], ['cash_due' => $sum, 'agent' => $sellerId], 'Balance settled into the seller\'s hand');
            }
        } elseif (!Database::exists("SELECT 1 FROM agent_ledger WHERE entry_type = 'cash_due' AND ref = :r", ['r' => 'BALANCE ' . $pnr])) {
            self::insertEntry($base + ['booking_id' => null, 'amount' => $bal, 'note' => 'Balance collected for ' . $pnr . ' · बाँकी', 'ref' => 'BALANCE ' . $pnr]);
        }
    }

    /** Did the agent physically take money for this booking? */
    private static function isCashSale(int $bookingId, array $booking): bool
    {
        if ((int) ($booking['is_cod'] ?? 0) === 1) {
            return !self::codCashOffSeller($bookingId, $booking);
        }

        $method = (string) Database::scalar(
            'SELECT method FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1',
            ['b' => $bookingId],
            ''
        );

        return in_array($method, self::CASH_METHODS, true);
    }

    /** 17 Nov 2026 (S2): who may hold a settled pay-at-boarding fare. */
    public const COD_HOLDERS = ['office', 'agent', 'online'];

    /**
     * 17 Nov 2026 (S2, owner decision 2): who holds the cash of a settled
     * pay-at-boarding (COD) booking — 'office' (bus crew / office), 'agent'
     * (the selling agent recorded it as theirs), 'online' (UTR / UPI / eSewa
     * into the company account), or '' (not settled yet, or settled before
     * this rule — those keep the old reading: the seller holds it).
     *
     * BookingService::settleCod() stamps it on the payment row's
     * gateway_payload as "cod_holder" (no new column, no migration).
     */
    public static function codHolder(int $bookingId): string
    {
        if ($bookingId <= 0) { return ''; }
        try {
            $gp = trim((string) Database::scalar(
                'SELECT gateway_payload FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1',
                ['b' => $bookingId], ''
            ));
        } catch (Throwable $e) {
            return '';
        }
        if ($gp === '' || $gp[0] !== '{') { return ''; }
        $j = json_decode($gp, true);
        $h = is_array($j) ? (string) ($j['cod_holder'] ?? '') : '';
        return in_array($h, self::COD_HOLDERS, true) ? $h : '';
    }

    /**
     * True when a COD fare is NOT in the selling AGENT's hands: settled with
     * holder 'office' or 'online' and sold by an agent account. A staff /
     * office seller and every pre-rule booking keep the old reading
     * (non-agent COD unchanged). $booking['_cod_holder'] (set by settleCod
     * for the accrue it runs) wins over the stored marker.
     */
    private static function codCashOffSeller(int $bookingId, array $booking): bool
    {
        $h = (string) ($booking['_cod_holder'] ?? '');
        if (!in_array($h, self::COD_HOLDERS, true)) {
            $h = self::codHolder($bookingId);
        }
        if ($h !== 'office' && $h !== 'online') {
            return false;
        }
        $seller = (int) ($booking['sold_by_admin_id'] ?? 0);
        return $seller > 0 && self::isAgentRow($seller);
    }

    /**
     * Should the seller of this booking carry a cash_due row? The same rule
     * accrue() and syncCashDue() use — for the ledger check and reports.
     */
    public static function sellerHoldsCash(int $bookingId, array $booking): bool
    {
        if ((float) ($booking['advance_amount'] ?? 0) > 0) {   // app1226: any part of it in their hand
            return self::advanceCash($bookingId) + self::balanceWithSeller($bookingId, $booking) > 0.009;
        }
        return self::isCashSale($bookingId, $booking);
    }

    /**
     * Is the fare actually collected? False only for a cash-on-delivery
     * booking whose cash has not been marked collected (settleCod()), which
     * is exactly when confirm() holds the commission back.
     */
    public static function moneyInHand(int $bookingId, array $booking = []): bool
    {
        $isCod = array_key_exists('is_cod', $booking)
            ? (int) $booking['is_cod'] === 1
            : (int) Database::scalar('SELECT is_cod FROM bookings WHERE id = :b', ['b' => $bookingId], 0) === 1;
        if (!$isCod) {
            return true;
        }
        $st = (string) Database::scalar(
            'SELECT status FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1',
            ['b' => $bookingId], ''
        );
        return $st === 'verified';
    }

    /**
     * Keep the booking's cash_due row in step with HOW it was paid
     * (3 Oct 2026). The payment method can be corrected after the sale
     * (booking-view "edit payment"); cash_due was only ever decided at
     * accrual, so a sale first keyed as cash and corrected to UPI kept
     * the seller "owing" money they never held — and the reverse.
     *
     * @return string 'added' | 'removed' | '' (nothing to do)
     */
    public static function syncCashDue(array $booking, string $why = ''): string
    {
        try {
            if (!self::enabled()) { return ''; }
            $bookingId = (int) ($booking['id'] ?? 0);
            if ($bookingId <= 0) { return ''; }
            $row = Database::fetch(
                "SELECT id, agent_admin_id, amount FROM agent_ledger WHERE booking_id = :b AND entry_type = 'cash_due' LIMIT 1",
                ['b' => $bookingId]
            );
            $live  = in_array((string) ($booking['status'] ?? ''), ['confirmed', 'completed'], true);
            $total = (float) ($booking['total_amount'] ?? 0);
            $cash  = self::isCashSale($bookingId, $booking);
            $pnr   = (string) ($booking['pnr'] ?? '');
            $seller = (int) ($booking['sold_by_admin_id'] ?? 0);

            /* app1226: an advance booking's row is the CLERK's advance (+ a balance they took), never the fare. It goes only
               when no cash was taken at all; a balance settled by the office leaves the advance where it is. */
            if ((float) ($booking['advance_amount'] ?? 0) > 0) {
                $adv = self::advanceCash($bookingId);
                if ($row !== null && $adv + self::balanceWithSeller($bookingId, $booking) <= 0.009) {
                    Database::delete('agent_ledger', 'id = :i', ['i' => (int) $row['id']]);
                    Logger::audit('agent.cash_due_removed', 'booking', $pnr, ['cash_due' => (float) $row['amount'], 'agent' => (int) $row['agent_admin_id']], null,
                        'No cash was taken for this ticket — cash held removed' . ($why !== '' ? ' (' . $why . ')' : ''));
                    return 'removed';
                }
                if ($row === null && $live && $adv <= 0 && $seller > 0) {
                    self::holdBalance($booking, $seller);   // the advance came in online, the seller took the balance
                    return '';
                }
                if ($row === null && $live && $adv > 0) {
                    self::holdAdvance($booking, (int) Database::scalar(
                        "SELECT verified_by FROM payments WHERE booking_id = :b AND status = 'verified' AND method = 'cash' ORDER BY id LIMIT 1", ['b' => $bookingId], 0));
                    return 'added';
                }
                /* The balance's method was corrected. Online money now: it leaves the hand it was in, and the note keeps "[was X]".
                   Cash again: the row that carries that mark - the same person - gets it back. */
                $balCash = round((float) Database::scalar('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE booking_id = :b AND ' . self::BALANCE_CASH, ['b' => $bookingId], 0), 2);
                $own = Database::fetch("SELECT id, agent_admin_id, amount, note FROM agent_ledger WHERE booking_id = :b AND entry_type = 'cash_due' LIMIT 1", ['b' => $bookingId]);
                $sep = $pnr === '' ? null : Database::fetch("SELECT id, agent_admin_id, amount, note FROM agent_ledger WHERE booking_id IS NULL AND entry_type = 'cash_due' AND ref = :r LIMIT 1", ['r' => 'BALANCE ' . $pnr]);
                foreach ([[$own, $adv], [$sep, 0.0]] as [$l, $keep]) {
                    if ($l === null) { continue; }
                    $was  = (float) $l['amount'];
                    $mark = str_contains((string) $l['note'], '[was ');
                    if ($balCash <= 0.009 && $was - $keep > 0.009) { $to = $keep; $note = 'Balance paid online for ' . $pnr . ' [was ' . number_format($was, 2, '.', '') . ']'; }
                    elseif ($balCash > 0.009 && $mark && $keep + $balCash - $was > 0.009) { $to = round($keep + $balCash, 2); $note = 'Balance collected for ' . $pnr . ' · बाँकी'; }
                    else { continue; }
                    Database::update('agent_ledger', ['amount' => $to, 'note' => $note], 'id = :i', ['i' => (int) $l['id']]);
                    Logger::audit('agent.cash_due_balance', 'booking', $pnr, ['cash_due' => $was], ['cash_due' => $to, 'agent' => (int) $l['agent_admin_id']],
                        ($to < $was ? 'The balance is not cash any more' : 'The balance is cash again') . ($why !== '' ? ' (' . $why . ')' : ''));
                }
                return '';
            }

            if ($row !== null && !$cash) {
                Database::delete('agent_ledger', 'id = :i', ['i' => (int) $row['id']]);
                Logger::audit('agent.cash_due_removed', 'booking', $pnr, ['cash_due' => (float) $row['amount'], 'agent' => (int) $row['agent_admin_id']], null,
                    'Payment is not cash any more — cash held removed' . ($why !== '' ? ' (' . $why . ')' : ''));
                return 'removed';
            }
            /* app1226: a pay-at-boarding ticket nobody has collected yet is not cash in anyone's hand (an edit of its
               method charged the agent the whole fare) */
            if ($row === null && $cash && $live && $total > 0 && $seller > 0 && self::moneyInHand($bookingId, $booking)) {
                if (Settings::getBool('commission_agent_only', false) && !self::isAgentRow($seller)) {
                    return '';
                }
                self::insertEntry([
                    'agent_admin_id' => $seller,
                    'booking_id'     => $bookingId,
                    'account'        => 'cash',
                    'entry_type'     => 'cash_due',
                    'amount'         => $total,
                    'note'           => 'Cash collected for ' . $pnr . ($why !== '' ? ' (' . $why . ')' : ''),
                    'ref'            => $pnr,
                ]);
                Logger::audit('agent.cash_due_added', 'booking', $pnr, null, ['cash_due' => $total, 'agent' => $seller],
                    'Payment is cash — cash held recorded' . ($why !== '' ? ' (' . $why . ')' : ''));
                return 'added';
            }
        } catch (Throwable $e) {
            Logger::error('AgentWallet::syncCashDue failed', ['booking' => $booking['pnr'] ?? '', 'err' => $e->getMessage()], 'agent');
        }
        return '';
    }

    /**
     * Remove every ledger row of a booking that no longer exists (hard
     * delete, 3 Oct 2026). booking_id has no foreign key here, so the rows
     * used to survive the delete and keep counting in the seller's
     * commission and cash-held balances. The rows go to the audit log first.
     */
    public static function purgeBookingRows(int $bookingId, string $why = ''): int
    {
        if ($bookingId <= 0) { return 0; }
        /* app1226: an advance's balance may sit in its own row without a booking_id (holdBalance: ref "BALANCE <PNR>") */
        $pnr = (string) Database::scalar('SELECT pnr FROM bookings WHERE id = :b', ['b' => $bookingId], '');
        if ($pnr === '') {
            $pnr = (string) Database::scalar("SELECT ref FROM agent_ledger WHERE booking_id = :b AND entry_type IN ('cash_due','commission') AND ref <> '' LIMIT 1", ['b' => $bookingId], '');
        }
        $own = 'booking_id = :b'; $w = ['b' => $bookingId];
        if ($pnr !== '') { $own = "(booking_id = :b OR (booking_id IS NULL AND entry_type = 'cash_due' AND ref = :r))"; $w['r'] = 'BALANCE ' . $pnr; }
        $rows = Database::fetchAll("SELECT id, agent_admin_id, entry_type, amount, ref, created_at FROM agent_ledger WHERE $own", $w);
        if ($rows === []) { return 0; }
        $n = Database::delete('agent_ledger', $own, $w);
        Logger::audit('agent.ledger_purged', 'booking', (string) ($rows[0]['ref'] ?: $bookingId), ['rows' => $rows], null,
            'Ledger rows of a deleted booking removed' . ($why !== '' ? ' — ' . $why : ''));
        return $n;
    }

    /**
     * Move a booking's COMMISSION from one seller to another — the office
     * correcting who really sold a ticket, even after it exists (requirement 3:
     * "ticket banisakepachhi pani agent assign/change garna milne").
     *
     * COMMISSION ONLY — cash is never moved. Cash-in-hand is physical custody:
     * whoever actually took the money still owes it until they hand it over
     * (recorded as a booking_id-NULL handover). Rewriting a per-booking cash_due
     * after a handover would corrupt both agents' cash balances, so this leaves
     * every 'cash' row exactly where it is.
     *
     * agent_ledger is keyed UNIQUE(booking_id, entry_type), so there can only be
     * ONE 'commission' row per booking — the row every future cancel/re-approve
     * reads. Rather than delete-and-re-mint (which can pay an unearned credit on
     * a cancelled booking, and relies on accrue()'s error-swallowing), this
     * re-owns the existing commission-account rows with a direct UPDATE and only
     * re-rates / mints a live credit when the booking is actually
     * commission-eligible (confirmed/completed). Every write throws on failure,
     * so a hiccup rolls the whole transaction back rather than committing a
     * half-move.
     *
     * Passing 0/null as $newAgentId detaches the sale to the office: the old
     * seller's commission is reversed (netted to zero), cash left untouched.
     *
     * $atSale (30 Sep 2026): true only when the desk credits the picked agent
     * in the same request that made the sale (BookingService::attributeDeskSale).
     * Nobody has seen that ticket yet, so it is refreshed WITHOUT counting a
     * revision; otherwise every new desk ticket printed "CORRECTED TICKET · REV 1".
     *
     * @param array<string,mixed> $booking a bookings row (needs id, pnr,
     *                                      sold_by_admin_id, status, total_amount)
     * @return array{old:int, new:int, commission:float}
     */
    public static function reassignSeller(array $booking, int $newAgentId, int $by = 0, bool $atSale = false): array
    {
        $bookingId = (int) ($booking['id'] ?? 0);
        if ($bookingId <= 0) {
            throw new RuntimeException('Unknown booking.');
        }
        $oldAgentId = (int) ($booking['sold_by_admin_id'] ?? 0);

        if ($newAgentId > 0) {
            // 30 Oct 2026: at the sale a desk may credit a member of staff too (SHG-S-…); a later
            // correction still moves a sale only to an agent.
            $ok = Database::exists(
                $atSale ? 'SELECT 1 FROM admins WHERE id = :i AND is_active = 1' : "SELECT 1 FROM admins WHERE id = :i AND role = 'agent'",
                ['i' => $newAgentId]
            );
            if (!$ok) {
                throw new RuntimeException('Choose an active agent to assign this booking to.');
            }
        }
        if ($newAgentId === $oldAgentId) {
            return ['old' => $oldAgentId, 'new' => $newAgentId, 'commission' => 0.0];
        }

        // Commission is only earned once a booking is actually paid/travelled.
        $status     = strtolower((string) ($booking['status'] ?? ''));
        // 3 Oct 2026: an unsettled cash-on-delivery booking is confirmed but
        // no money is in hand yet — confirm() holds its commission until
        // settleCod(); reassigning it must not pay early.
        $eligible   = in_array($status, ['confirmed', 'completed'], true) && self::moneyInHand($bookingId, $booking);
        $total      = (float) ($booking['total_amount'] ?? 0);
        $pnr        = (string) ($booking['pnr'] ?? '');
        $commission = 0.0;

        Database::transaction(function () use ($booking, $bookingId, $newAgentId, $eligible, $total, $pnr, &$commission): void {
            // 1. Reattribute the booking itself — valid whatever its state.
            Database::update(
                'bookings',
                ['sold_by_admin_id' => $newAgentId > 0 ? $newAgentId : null],
                'id = :i',
                ['i' => $bookingId]
            );

            if (!self::enabled()) {
                return;
            }

            // 2a. Detach to office: reverse the old seller's commission so they
            //     net zero, and stop. Cash is deliberately left with them.
            if ($newAgentId <= 0) {
                self::voidFor($booking, 'Sale reassigned to office (no agent)');
                return;
            }

            // 2b. Re-own every COMMISSION-account row for this booking (the live
            //     credit and any historical reversal) so nothing is orphaned and
            //     no 'cash' row is ever touched.
            Database::update(
                'agent_ledger',
                ['agent_admin_id' => $newAgentId],
                "booking_id = :b AND account = 'commission'",
                ['b' => $bookingId]
            );

            // 3. Only a LIVE booking mints / re-rates commission. A pending or
            //    cancelled one just carries its (already-netted) rows across, so
            //    a later confirm credits the right person and a cancel stays 0.
            if (!$eligible) {
                return;
            }

            $seats      = self::seatCountFor($bookingId);
            $commBase   = self::commissionBase($booking, $bookingId);   // 16 Nov 2026 (X1): no commission on luggage / infant fees
            $commission = self::commissionForBooking($commBase, $newAgentId, $seats, null, $bookingId);
            $note       = 'Commission on ' . $pnr . ' ('
                        . self::commissionNoteFor($newAgentId, $seats, $commBase, null, $bookingId) . ') · reassigned';

            $commRow = Database::fetch(
                "SELECT id FROM agent_ledger WHERE booking_id = :b AND entry_type = 'commission' LIMIT 1",
                ['b' => $bookingId]
            );
            if ($commRow !== null) {
                // Re-rate the moved row to the NEW agent's tier (a direct agent
                // must not inherit a joint agent's ₹400).
                Database::update('agent_ledger',
                    ['amount' => $commission, 'note' => $note],
                    'id = :i', ['i' => (int) $commRow['id']]);
                // A live booking should carry no reversal; drop a stale one so the
                // net equals the re-rated commission.
                Database::delete('agent_ledger',
                    "booking_id = :b AND entry_type = 'commission_void'", ['b' => $bookingId]);
            } elseif ($commission > 0) {
                // No prior commission (e.g. an online sale first attributed to an
                // agent now) — mint one for the new seller.
                self::insertEntry([
                    'agent_admin_id' => $newAgentId,
                    'booking_id'     => $bookingId,
                    'account'        => 'commission',
                    'entry_type'     => 'commission',
                    'amount'         => $commission,
                    'note'           => $note,
                    'ref'            => $pnr,
                ]);
            }
        });

        Logger::audit(
            'booking.reassign_agent',
            'booking',
            $pnr !== '' ? $pnr : (string) $bookingId,
            ['sold_by_admin_id' => $oldAgentId],
            ['sold_by_admin_id' => $newAgentId, 'commission' => $commission, 'status' => $status],
            ($atSale ? 'Desk sale credited to agent by admin #' : 'Selling agent changed by admin #') . $by
        );

        // The ticket prints ISSUED BY / AGENT CODE: regenerate it through the
        // one hook (1 Oct 2026) — new link, PNG redrawn before any WhatsApp
        // fetch, one audit row. Silent at the moment of sale (nobody has seen
        // that ticket, so no CORRECTED · REV 1); the passenger is not messaged
        // for an office-side attribution change.
        try {
            if (!class_exists('TicketSync')) {
                require_once __DIR__ . '/ticketsync.php';
            }
            TicketSync::afterBookingChange($bookingId, 'agent', ['old' => $oldAgentId, 'new' => $newAgentId], [
                'silent' => $atSale,
                'notify' => false,
                'reason' => $atSale ? 'Desk sale credited to agent' : 'Selling agent changed by admin #' . $by,
            ]);
        } catch (Throwable $e) {
            Logger::warning('Ticket sync after agent change failed', ['pnr' => $pnr, 'e' => $e->getMessage()]);
        }

        return ['old' => $oldAgentId, 'new' => $newAgentId, 'commission' => $commission];
    }


    /* =================================================================
     *  Manual entries — payout, handover, correction
     * ================================================================= */

    /**
     * Record a money movement by hand. Returns the new row id.
     *
     * The sign is derived from the entry type, not taken from the caller,
     * so a mistyped minus in a form can never turn a payout into a credit.
     */
    /* =================================================================
     *  SALARY
     *
     *  A counter agent can be on commission, on a fixed monthly salary, or
     *  on both. Salary deliberately reuses the existing ledger instead of
     *  adding an `entry_type`: changing that ENUM means an ALTER TABLE on a
     *  live database days before launch, and the owner runs migrations by
     *  hand. An 'adjustment' credit tagged `SALARY YYYY-MM` in `ref` gives
     *  the same audit trail, the same balance arithmetic and the same
     *  payout flow, with nothing to migrate.
     *
     *  The per-agent amount lives in the `agent_salaries` setting (a JSON
     *  map of admin_id -> monthly rupees) for the same reason: no new
     *  column on admin_profiles.
     * ================================================================= */

    private const SALARY_REF_PREFIX = 'SALARY ';

    /** @return array<string, float> admin_id => monthly amount */
    private static function salaryMap(): array
    {
        $raw = Settings::getArray('agent_salaries', []);
        $out = [];
        foreach ($raw as $k => $v) {
            if (is_numeric($v) && (float) $v > 0) {
                $out[(string) (int) $k] = round((float) $v, 2);
            }
        }
        return $out;
    }

    /** This agent's agreed monthly salary, or 0.0 when they are commission-only. */
    public static function salaryFor(int $adminId): float
    {
        require_once __DIR__.'/teamfinance.php';
        $term=TeamFinance::term($adminId); if ($term !== null) { return (float)$term['salary']; }
        return self::salaryMap()[(string) $adminId] ?? 0.0;
    }

    /** Set (or clear, with 0) one agent's monthly salary. */
    public static function setSalary(int $adminId, float $amount, int $by = 0): void
    {
        if ($adminId <= 0) {
            throw new RuntimeException('Choose an agent first.');
        }
        $amount = round(max(0.0, $amount), 2);
        if ($amount > 10000000) {
            throw new RuntimeException('That salary looks wrong — check the amount.');
        }

        $map = self::salaryMap();
        $old = $map[(string) $adminId] ?? 0.0;
        if ($amount > 0) {
            $map[(string) $adminId] = $amount;
        } else {
            unset($map[(string) $adminId]);
        }

        Settings::set('agent_salaries', $map, 'json', 'agent', false);
        Logger::audit('agent.salary_set', 'admin', (string) $adminId,
            ['salary' => $old], ['salary' => $amount], 'by admin#' . $by);
    }

    /** Has this agent's salary for `$month` (YYYY-MM) already been posted? */
    public static function salaryPosted(int $adminId, string $month): bool
    {
        $row = Database::fetch(
            "SELECT id FROM agent_ledger
              WHERE agent_admin_id = :a AND ref = :r AND entry_type = 'adjustment'
              LIMIT 1",
            ['a' => $adminId, 'r' => self::SALARY_REF_PREFIX . $month]
        );
        return $row !== null;
    }

    /**
     * Credit one month's salary to an agent's commission account, so it is
     * paid out through the same "payout" flow as commission.
     *
     * Idempotent by an explicit check, NOT by the unique index: that index
     * is on (booking_id, entry_type) and booking_id is NULL here — MySQL
     * treats NULLs as distinct, so it would happily insert the same salary
     * twice and quietly double what the company owes.
     *
     * @param string $month YYYY-MM
     */
    public static function postSalary(int $adminId, string $month, int $by = 0): float
    {
        return Database::transaction(static function()use($adminId,$month,$by):float {
            Database::fetch('SELECT id FROM admins WHERE id=:a FOR UPDATE',['a'=>$adminId]);
            return self::postSalaryLocked($adminId,$month,$by);
        });
    }
    private static function postSalaryLocked(int $adminId, string $month, int $by): float
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw new RuntimeException('Pick a month in YYYY-MM form.');
        }
        if ($month > date('Y-m')) {
            throw new RuntimeException('That month has not started yet.');
        }
        $amount = self::salaryFor($adminId);
        if ($amount <= 0) {
            throw new RuntimeException('No monthly salary is set for this agent.');
        }
        if (self::salaryPosted($adminId, $month)) {
            throw new RuntimeException('Salary for ' . $month . ' has already been posted for this agent.');
        }

        self::record($adminId, 'adjustment', $amount, [
            'account'   => 'commission',
            'direction' => 'credit',
            'note'      => 'Monthly salary ' . $month,
            'ref'       => self::SALARY_REF_PREFIX . $month,
            'by'        => $by,
        ]);

        return $amount;
    }

    /**
     * Salary credited to this agent so far, all months.
     * Read back off the ledger rather than recomputed, so it always agrees
     * with what was actually posted.
     */
    public static function salaryPaidTotal(int $adminId): float
    {
        $row = Database::fetch(
            "SELECT COALESCE(SUM(amount), 0) AS total FROM agent_ledger
              WHERE agent_admin_id = :a AND entry_type = 'adjustment'
                AND ref LIKE :r",
            ['a' => $adminId, 'r' => self::SALARY_REF_PREFIX . '%']
        );
        return round((float) ($row['total'] ?? 0), 2);
    }

    /* =================================================================
     *  AGENT SECURITY DEPOSIT
     *
     *  Before a counter agent starts selling, the company holds a security
     *  deposit from them (owner: "agent ko nsuruma company deposit hunu
     *  paryo"). This is the company's money-held-as-trust, refundable when
     *  the agent leaves — genuinely a THIRD kind of money, neither the
     *  agent's commission nor the cash they collected for us.
     *
     *  Kept ENTIRELY in a setting (`agent_deposits`, a JSON map of
     *  admin_id -> {required, paid}), NOT in agent_ledger. The ledger's
     *  `account` ENUM is only 'commission'|'cash'; putting a deposit on
     *  either would corrupt the wallet balances an agent is paid out on, and
     *  adding a third ENUM value means an ALTER TABLE on a live DB the owner
     *  migrates by hand. A setting needs no migration and cannot pollute the
     *  payout maths.
     * ================================================================= */

    /** @return array<string, array{required: float, paid: float}> */
    private static function depositMap(): array
    {
        $raw = Settings::getArray('agent_deposits', []);
        $out = [];
        foreach ($raw as $k => $v) {
            if (!is_array($v)) { continue; }
            $out[(string) (int) $k] = [
                'required' => round(max(0.0, (float) ($v['required'] ?? 0)), 2),
                'paid'     => round(max(0.0, (float) ($v['paid'] ?? 0)), 2),
            ];
        }
        return $out;
    }

    /** required + paid + shortfall for one agent. */
    public static function depositInfo(int $adminId): array
    {
        $row = self::depositMap()[(string) $adminId] ?? ['required' => 0.0, 'paid' => 0.0];
        $row['short'] = round(max(0.0, $row['required'] - $row['paid']), 2);
        $row['met']   = $row['required'] <= 0 || $row['paid'] + 0.001 >= $row['required'];
        return $row;
    }

    private static function saveDeposit(int $adminId, array $row, int $by, string $what): void
    {
        $map = self::depositMap();
        $map[(string) $adminId] = [
            'required' => round(max(0.0, (float) ($row['required'] ?? 0)), 2),
            'paid'     => round(max(0.0, (float) ($row['paid'] ?? 0)), 2),
        ];
        // Drop a fully-zero row so the setting does not grow forever.
        if ($map[(string) $adminId]['required'] <= 0 && $map[(string) $adminId]['paid'] <= 0) {
            unset($map[(string) $adminId]);
        }
        Settings::set('agent_deposits', $map, 'json', 'agent', false);
        Logger::audit('agent.' . $what, 'admin', (string) $adminId, null, $map[(string) $adminId] ?? [], 'by admin#' . $by);
    }

    /** Set the agreed deposit the company expects from this agent. */
    public static function setDepositRequired(int $adminId, float $amount, int $by = 0): void
    {
        if ($adminId <= 0) { throw new RuntimeException('Choose an agent first.'); }
        $amount = round(max(0.0, $amount), 2);
        if ($amount > 10000000) { throw new RuntimeException('That deposit looks wrong — check the amount.'); }
        $info = self::depositInfo($adminId);
        self::saveDeposit($adminId, ['required' => $amount, 'paid' => $info['paid']], $by, 'deposit_required');
    }

    /**
     * Record that the agent handed the company more deposit money (or, with
     * a negative amount, that some was refunded). Returns the new paid total.
     *
     * 17 Sep 2026: the settings pair stays the source of truth for "is the
     * deposit met", but each call now ALSO writes one dated row to
     * agent_deposit_txns so the office can see when each rupee arrived and
     * who took it. The row is best-effort: on a database where
     * upgrade-2026-09-agent-deposit-txns.sql has not run, the pair is still
     * updated and only the history is missing — same degrade as balances().
     */
    public static function recordDeposit(int $adminId, float $amount, int $by = 0, string $note = '', string $ref = ''): float
    {
        if ($adminId <= 0) { throw new RuntimeException('Choose an agent first.'); }
        $amount = round($amount, 2);
        if ($amount == 0.0) { throw new RuntimeException('Enter an amount (use a minus figure to refund).'); }
        $info = self::depositInfo($adminId);
        $newPaid = round($info['paid'] + $amount, 2);
        if ($newPaid < 0) { throw new RuntimeException('That is more than the ' . inr($info['paid']) . ' deposit on file.'); }
        self::saveDeposit($adminId, ['required' => $info['required'], 'paid' => $newPaid], $by, $amount > 0 ? 'deposit_received' : 'deposit_refunded');

        try {
            Database::insert('agent_deposit_txns', [
                'agent_admin_id' => $adminId,
                'amount'         => $amount,
                'ref'            => Security::clean($ref, 80) ?: null,
                'note'           => Security::clean($note, 255) ?: null,
                'created_by'     => $by ?: null,
            ]);
        } catch (Throwable $e) {
            Logger::warning('agent_deposit_txns unavailable: ' . $e->getMessage(), [], 'agent');
        }

        return $newPaid;
    }

    /**
     * Dated deposit movements for one agent, newest first (+ received,
     * − refunded). Empty on an un-migrated database.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function depositHistory(int $adminId, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        try {
            return Database::fetchAll(
                "SELECT d.*, a.full_name AS by_name
                   FROM agent_deposit_txns d
                   LEFT JOIN admins a ON a.id = d.created_by
                  WHERE d.agent_admin_id = :a
                  ORDER BY d.id DESC
                  LIMIT " . $limit,
                ['a' => $adminId]
            );
        } catch (Throwable $e) {
            return [];
        }
    }

    public static function record(int $agentId, string $entryType, float $amount, array $meta = []): int
    {
        return Database::transaction(static function()use($agentId,$entryType,$amount,$meta):int {
            Database::fetch('SELECT id FROM admins WHERE id=:a FOR UPDATE',['a'=>$agentId]);
            if ($entryType==='payout') {
                if (mb_strlen(trim((string)($meta['ref']??'')))<5) { throw new RuntimeException('Confirmed payment reference is required before recording a payout.'); }
                $req=(int)($meta['request_id']??0);
                $reserved=(float)Database::scalar("SELECT COALESCE(SUM(amount),0) FROM agent_payout_requests WHERE agent_admin_id=:a AND status='open' AND id<>:i",['a'=>$agentId,'i'=>$req],0);
                $due=self::balances($agentId)['commission'];
                // 16 Nov 2026 (F1-3): "reserved" only when an open withdrawal is what stands in the way; a balance simply too low says so
                if (abs($amount)>$due-$reserved+0.001) { throw new RuntimeException($reserved>0.001 && abs($amount)<=$due+0.001 ? 'Funds are reserved for an open withdrawal. Use Team Management → Withdrawals.' : 'That is more than the ' . inr(max(0.0,$due)) . ' currently owed to this agent.'); }
                if(Database::exists("SELECT 1 FROM agent_ledger WHERE entry_type='payout' AND ref=:r",['r'=>$meta['ref']])) { throw new RuntimeException('Payment reference already recorded.'); }
            }
            return self::recordLocked($agentId,$entryType,$amount,$meta);
        });
    }
    private static function recordLocked(int $agentId, string $entryType, float $amount, array $meta): int
    {
        $amount = round(abs($amount), 2);
        if ($amount <= 0) {
            throw new RuntimeException('Enter an amount greater than zero.');
        }
        if ($agentId <= 0) {
            throw new RuntimeException('Choose an agent first.');
        }

        [$account, $sign] = match ($entryType) {
            'payout'        => ['commission', -1],   // we paid the agent
            'cash_handover' => ['cash',       -1],   // the agent paid us
            'commission'    => ['commission', +1],   // manual credit
            'cash_due'      => ['cash',       +1],   // manual debit
            'adjustment'    => [
                ($meta['account'] ?? 'commission') === 'cash' ? 'cash' : 'commission',
                (($meta['direction'] ?? 'credit') === 'debit' ? -1 : +1),
            ],
            default => throw new RuntimeException('Unknown wallet entry type.'),
        };

        if ($entryType === 'payout') {
            $due = self::balances($agentId)['commission'];
            if ($amount > $due + 0.001) {
                throw new RuntimeException('That is more than the ' . inr($due) . ' currently owed to this agent.');
            }
            // 17 Sep 2026 — agent_payout_min (0 = off): a floor on PARTIAL
            // payouts so the office is not asked to settle ₹50 at a time.
            // Paying the whole balance is always allowed, or a final
            // settlement smaller than the floor could never be closed.
            $min = Settings::getFloat('agent_payout_min', 0.0);
            if ($min > 0 && $amount < $min - 0.001 && $amount < $due - 0.001) {
                throw new RuntimeException(
                    'The minimum payout is ' . inr($min) . ' (or the full ' . inr($due) . ' balance).'
                );
            }
        }
        if ($entryType === 'cash_handover') {
            $held = self::balances($agentId)['cash'];
            if ($amount > $held + 0.001) {
                throw new RuntimeException('That is more than the ' . inr($held) . ' this agent is currently holding.');
            }
        }

        $ref = Security::clean((string) ($meta['ref'] ?? ''), 80);

        $id = self::insertEntry([
            'agent_admin_id' => $agentId,
            'booking_id'     => null,
            'account'        => $account,
            'entry_type'     => $entryType,
            'amount'         => $sign * $amount,
            'note'           => Security::clean((string) ($meta['note'] ?? ''), 255),
            'ref'            => $ref,
            'created_by'     => (int) ($meta['by'] ?? 0) ?: null,
        ]);

        /* 17 Sep 2026 — settlement voucher number. A payout or a cash
           handover is a receipt the agent may be shown or handed, so it
           needs a number the office can quote. The ledger id is unique and
           never reused, which makes 'SV-<yymmdd>-<id>' collision-free with
           no counter row to maintain. Only when the office typed no ref of
           its own (a UPI reference / receipt-book number wins). */
        if ($id > 0 && $ref === '' && in_array($entryType, ['payout', 'cash_handover'], true)) {
            $ref = 'SV-' . date('ymd') . '-' . $id;
            try {
                Database::update('agent_ledger', ['ref' => $ref], 'id = :i', ['i' => $id]);
            } catch (Throwable $e) {
                Logger::warning('voucher number not written: ' . $e->getMessage(), [], 'agent');
            }
        }

        Logger::audit('agent.' . $entryType, 'admin', (string) $agentId, null,
            ['amount' => $sign * $amount, 'account' => $account, 'ref' => $ref], (string) ($meta['note'] ?? ''));

        return $id;
    }

    /**
     * The voucher / reference on one ledger row ('SV-260917-123' for a
     * settlement, the PNR for a sale …), or '' when it has none.
     */
    public static function voucherFor(int $ledgerId): string
    {
        try {
            return (string) Database::scalar('SELECT ref FROM agent_ledger WHERE id = :i', ['i' => $ledgerId], '');
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * Record an ADVANCE paid to an agent against FUTURE commission (Point 7 —
     * "treat the agent like an employee"). Modelled as a DEBIT on the
     * commission account tagged ref 'ADVANCE', so the existing balances() SUM
     * nets it automatically: every commission the agent later earns lifts the
     * balance back toward zero, and the advance is "settled" the moment the
     * commission balance is no longer negative. Deliberately UNCAPPED — an
     * advance is precisely money handed over BEFORE it has been earned, so
     * unlike a payout it is allowed to exceed the commission owed to date.
     *
     * A POSITIVE $amount records an advance GIVEN (debit); a NEGATIVE $amount
     * records a repayment / correction the agent returns in cash (credit).
     *
     * @param array{note?:string,ref?:string,by?:int} $meta
     */
    public static function recordAdvance(int $agentId, float $amount, array $meta = []): int
    {
        $amount = round($amount, 2);
        if ($amount == 0.0) {
            throw new RuntimeException('Enter an advance amount (use a minus figure to record a repayment).');
        }
        if ($agentId <= 0) {
            throw new RuntimeException('Choose an agent first.');
        }
        $isAgent = (int) Database::scalar(
            "SELECT 1 FROM admins WHERE id = :i AND role = 'agent'", ['i' => $agentId], 0
        ) === 1;
        if (!$isAgent) {
            throw new RuntimeException('Advances can only be recorded for counter agents.');
        }
        if ($amount > 0) {
            self::assertAdvanceCap($agentId, $amount);
        }

        // amount > 0 → advance GIVEN → commission DEBIT (−). amount < 0 → repayment → CREDIT (+).
        $signed  = -$amount;
        $extra   = Security::clean((string) ($meta['ref'] ?? ''), 60);
        $refTag  = 'ADVANCE' . ($extra !== '' ? ' ' . $extra : '');

        $id = self::insertEntry([
            'agent_admin_id' => $agentId,
            'booking_id'     => null,
            'account'        => 'commission',
            'entry_type'     => 'adjustment',
            'amount'         => $signed,
            'note'           => Security::clean((string) ($meta['note'] ?? ''), 255),
            'ref'            => $refTag,
            'created_by'     => (int) ($meta['by'] ?? 0) ?: null,
        ]);

        Logger::audit('agent.advance', 'admin', (string) $agentId, null,
            ['amount' => $signed, 'account' => 'commission',
             'kind'   => $amount > 0 ? 'advance_given' : 'advance_repaid'],
            (string) ($meta['note'] ?? ''));

        return $id;
    }

    /**
     * Advance figures for an agent's employee-style card (Point 7).
     *   given       — lifetime advance handed to the agent
     *   repaid       — advance the agent returned in cash (rare)
     *   outstanding  — advance not yet recovered from earnings = the amount by
     *                  which the commission balance is currently negative
     *                  (only an advance debit can push it below zero, since a
     *                  payout is capped at the balance owed)
     *   netCommission— the live commission balance (already advance-adjusted)
     *
     * @return array{given: float, repaid: float, outstanding: float, netCommission: float}
     */
    public static function advanceSummary(int $adminId): array
    {
        $out = ['given' => 0.0, 'repaid' => 0.0, 'outstanding' => 0.0, 'netCommission' => 0.0];
        try {
            $r = Database::fetch(
                "SELECT
                    COALESCE(SUM(CASE WHEN amount < 0 THEN -amount END), 0) AS given,
                    COALESCE(SUM(CASE WHEN amount > 0 THEN  amount END), 0) AS repaid
                   FROM agent_ledger
                  WHERE agent_admin_id = :a AND entry_type = 'adjustment'
                    AND account = 'commission' AND ref LIKE 'ADVANCE%'",
                ['a' => $adminId]
            );
            $out['given']  = round((float) ($r['given'] ?? 0), 2);
            $out['repaid'] = round((float) ($r['repaid'] ?? 0), 2);
        } catch (Throwable $e) {
            Logger::warning('AgentWallet advanceSummary unavailable: ' . $e->getMessage(), [], 'agent');
        }
        $net = self::balances($adminId)['commission'];
        $out['netCommission'] = $net;
        $out['outstanding']   = $net < 0 ? round(-$net, 2) : 0.0;
        return $out;
    }

    /**
     * agent_advance_max (17 Sep 2026, 0 = no cap — today's behaviour): the
     * most an agent may have out in advances at once. Measured on the
     * ledger (advanceSummary outstanding = how far the commission balance
     * is below zero) plus the new amount, so a second advance on top of an
     * unrecovered one is what gets refused, not just a single big one.
     */
    private static function assertAdvanceCap(int $agentId, float $amount): void
    {
        $max = Settings::getFloat('agent_advance_max', 0.0);
        if ($max <= 0) {
            return;
        }
        $outstanding = self::advanceSummary($agentId)['outstanding'];
        if ($amount > $max + 0.001 || $outstanding + $amount > $max + 0.001) {
            throw new RuntimeException(
                'That would take this agent\'s advance to ' . inr($outstanding + $amount)
                . ', above the company limit of ' . inr($max)
                . ($outstanding > 0 ? ' (' . inr($outstanding) . ' is still outstanding)' : '') . '.'
            );
        }
    }

    /* =================================================================
     *  LOANS & ADVANCES REGISTER (17 Sep 2026)
     *  database/upgrade-2026-09-agent-loans.sql
     *
     *  recordAdvance() above is the right MONEY model and stays exactly as
     *  it is: an advance is a debit on the commission account that future
     *  commission nets off through the same SUM() the panel shows. What it
     *  never gave the office was a per-item view — this advance, that
     *  loan, how much of each is still out, and the dated repayments.
     *
     *  agent_loans is that register. THE MONEY STAYS IN agent_ledger:
     *    issueLoan()   writes the usual recordAdvance() debit, ref
     *                  'ADVANCE L<id>' — the 'ADVANCE' prefix keeps
     *                  advanceSummary() and the ledger tags working,
     *                  the L<id> suffix ties the row to its register entry.
     *    repayLoan()   writes the usual recordAdvance() credit, same ref.
     *    recovered     = cash repaid + commission ALLOCATED to the loan
     *                  by syncLoanRecovery(), a display figure recomputed
     *                  from the ledger. No balance is ever read from this
     *                  table, so a wrong row here cannot pay anyone the
     *                  wrong amount ("simplest safe variant").
     * ================================================================= */

    public const LOAN_KINDS         = ['advance', 'loan'];
    public const LOAN_RECOVER_MODES = ['full', 'fixed', 'percent'];
    public const LOAN_STATUSES      = ['open', 'settled', 'written_off'];

    /** Cached per request: which of the new tables exist. @var array<string,bool> */
    private static array $tableCache = [];

    /** True when a table exists — the new registers are optional until migrated. */
    private static function tableExists(string $table): bool
    {
        if (!array_key_exists($table, self::$tableCache)) {
            try {
                self::$tableCache[$table] = Database::exists(
                    'SELECT 1 FROM information_schema.TABLES
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t',
                    ['t' => $table]
                );
            } catch (Throwable $e) {
                self::$tableCache[$table] = false;
            }
        }
        return self::$tableCache[$table];
    }

    /** Human label for a register row: 'Advance #12' / 'Loan #12'. */
    public static function loanLabel(array $loan): string
    {
        return ((string) ($loan['kind'] ?? 'advance') === 'loan' ? 'Loan' : 'Advance') . ' #' . (int) ($loan['id'] ?? 0);
    }

    /** One register row with its outstanding figure, or null. */
    public static function loan(int $loanId): ?array
    {
        try {
            $row = Database::fetch('SELECT * FROM agent_loans WHERE id = :i LIMIT 1', ['i' => $loanId]);
        } catch (Throwable $e) {
            return null;
        }
        if ($row === null) {
            return null;
        }
        $row['outstanding'] = round(max(0.0, (float) $row['principal'] - (float) $row['recovered']), 2);
        return $row;
    }

    /**
     * Issue an advance or loan: one register row + the existing
     * recordAdvance() debit tagged 'ADVANCE L<id>'. Both or neither — the
     * pair is written in one transaction. Enforces agent_advance_max.
     *
     * @param string $kind         'advance' | 'loan'
     * @param string $recoverMode  'full' (commission nets it, today's rule)
     *                             | 'fixed' (₹recoverValue per payout)
     *                             | 'percent' (recoverValue % of each payout)
     * @return int the agent_loans id
     */
    public static function issueLoan(int $adminId, string $kind, float $principal, string $recoverMode, float $recoverValue, string $note, int $by): int
    {
        if ($adminId <= 0) {
            throw new RuntimeException('Choose an agent first.');
        }
        if (!self::tableExists('agent_loans')) {
            throw new RuntimeException('The loan register is not set up yet — run database/upgrade-2026-09-agent-loans.sql first.');
        }
        $kind = strtolower(trim($kind));
        if (!in_array($kind, self::LOAN_KINDS, true)) {
            throw new RuntimeException('Choose whether this is an advance or a loan.');
        }
        $principal = round($principal, 2);
        if ($principal <= 0) {
            throw new RuntimeException('Enter the amount given to the agent.');
        }
        if ($principal > 10000000) {
            throw new RuntimeException('That amount looks wrong — check it.');
        }
        $recoverMode  = strtolower(trim($recoverMode));
        $recoverValue = round(max(0.0, $recoverValue), 2);
        if (!in_array($recoverMode, self::LOAN_RECOVER_MODES, true)) {
            throw new RuntimeException('Unknown recovery mode.');
        }
        if ($recoverMode === 'percent' && ($recoverValue <= 0 || $recoverValue > 100)) {
            throw new RuntimeException('Recovery % must be between 0 and 100.');
        }
        if ($recoverMode === 'fixed' && $recoverValue <= 0) {
            throw new RuntimeException('Enter the ₹ amount to recover per payout.');
        }
        if ($recoverMode === 'full') {
            $recoverValue = 0.0;
        }
        $isAgent = (int) Database::scalar(
            "SELECT 1 FROM admins WHERE id = :i AND role = 'agent'", ['i' => $adminId], 0
        ) === 1;
        if (!$isAgent) {
            throw new RuntimeException('Advances can only be recorded for counter agents.');
        }
        // Refuse BEFORE writing anything, with the register's own message;
        // recordAdvance() repeats the same check and would agree.
        self::assertAdvanceCap($adminId, $principal);

        $note   = Security::clean($note, 255);
        $loanId = 0;
        Database::transaction(function () use ($adminId, $kind, $principal, $recoverMode, $recoverValue, $note, $by, &$loanId): void {
            $loanId = Database::insert('agent_loans', [
                'agent_admin_id' => $adminId,
                'kind'           => $kind,
                'principal'      => $principal,
                'issued_on'      => date('Y-m-d'),
                'recover_mode'   => $recoverMode,
                'recover_value'  => $recoverValue,
                'recovered'      => 0.0,
                'status'         => 'open',
                'note'           => $note !== '' ? $note : null,
                'created_by'     => $by ?: null,
            ]);
            self::recordAdvance($adminId, $principal, [
                'note' => ($kind === 'loan' ? 'Loan' : 'Advance') . ' #' . $loanId . ' given' . ($note !== '' ? ' — ' . $note : ''),
                'ref'  => 'L' . $loanId,
                'by'   => $by,
            ]);
        });

        Logger::audit('agent.loan_issued', 'admin', (string) $adminId, null,
            ['loan_id' => $loanId, 'kind' => $kind, 'principal' => $principal,
             'recover_mode' => $recoverMode, 'recover_value' => $recoverValue],
            ($kind === 'loan' ? 'Loan' : 'Advance') . ' #' . $loanId . ' issued by admin #' . $by);

        return $loanId;
    }

    /**
     * The agent returned cash against one loan: the usual recordAdvance()
     * credit (same 'ADVANCE L<id>' ref) and the register's recovered figure
     * moves up; the loan settles itself once recovered reaches principal.
     * More than the outstanding amount is refused — that is a typo, not a
     * repayment.
     *
     * @return int the agent_ledger row id of the repayment
     */
    public static function repayLoan(int $loanId, float $amount, string $note, int $by): int
    {
        $loan = self::loan($loanId);
        if ($loan === null) {
            throw new RuntimeException('That loan no longer exists.');
        }
        if ((string) $loan['status'] !== 'open') {
            throw new RuntimeException(self::loanLabel($loan) . ' is already ' . str_replace('_', ' ', (string) $loan['status']) . '.');
        }
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new RuntimeException('Enter the amount repaid.');
        }
        $outstanding = (float) $loan['outstanding'];
        if ($amount > $outstanding + 0.009) {
            throw new RuntimeException('That is more than the ' . inr($outstanding) . ' still outstanding on ' . self::loanLabel($loan) . '.');
        }
        $note    = Security::clean($note, 255);
        $agentId = (int) $loan['agent_admin_id'];

        $ledgerId = self::recordAdvance($agentId, -$amount, [
            'note' => 'Repayment on ' . self::loanLabel($loan) . ($note !== '' ? ' — ' . $note : ''),
            'ref'  => 'L' . $loanId,
            'by'   => $by,
        ]);

        $recovered = round((float) $loan['recovered'] + $amount, 2);
        $data      = ['recovered' => $recovered];
        if ($recovered + 0.001 >= (float) $loan['principal']) {
            $data['status']     = 'settled';
            $data['settled_at'] = date('Y-m-d H:i:s');
        }
        Database::update('agent_loans', $data, 'id = :i', ['i' => $loanId]);

        Logger::audit('agent.loan_repaid', 'admin', (string) $agentId,
            ['recovered' => (float) $loan['recovered']],
            ['loan_id' => $loanId, 'amount' => $amount, 'recovered' => $recovered, 'status' => $data['status'] ?? 'open'],
            self::loanLabel($loan) . ' repayment by admin #' . $by);

        return $ledgerId;
    }

    /**
     * Forgive what is still outstanding on a loan. This IS a money movement:
     * the ledger debit that issued it still nets the agent's commission, so
     * forgiving it means a matching credit (recordAdvance negative, same
     * ref) — otherwise "written off" on the register would keep silently
     * deducting from every payout. Superadmin/commissions.pay decision.
     */
    public static function writeOffLoan(int $loanId, string $note, int $by): void
    {
        $loan = self::loan($loanId);
        if ($loan === null) {
            throw new RuntimeException('That loan no longer exists.');
        }
        if ((string) $loan['status'] !== 'open') {
            throw new RuntimeException(self::loanLabel($loan) . ' is already ' . str_replace('_', ' ', (string) $loan['status']) . '.');
        }
        $note        = Security::clean($note, 255);
        $outstanding = (float) $loan['outstanding'];
        $agentId     = (int) $loan['agent_admin_id'];
        if ($outstanding > 0) {
            self::recordAdvance($agentId, -$outstanding, [
                'note' => self::loanLabel($loan) . ' written off' . ($note !== '' ? ' — ' . $note : ''),
                'ref'  => 'L' . $loanId,
                'by'   => $by,
            ]);
        }
        Database::update('agent_loans', [
            'status'     => 'written_off',
            'settled_at' => date('Y-m-d H:i:s'),
            'note'       => $note !== '' ? $note : ($loan['note'] ?? null),
        ], 'id = :i', ['i' => $loanId]);

        Logger::audit('agent.loan_written_off', 'admin', (string) $agentId,
            ['outstanding' => $outstanding], ['loan_id' => $loanId, 'forgiven' => $outstanding],
            self::loanLabel($loan) . ' written off by admin #' . $by);
    }

    /**
     * The register for one agent, newest first, each row carrying
     * outstanding = principal − recovered. Optional status filter
     * ('open' | 'settled' | 'written_off'). Empty on an un-migrated DB.
     *
     * NB: outstanding here is REGISTER-based (cash repaid + commission
     * allocated by syncLoanRecovery). advanceSummary()['outstanding'] is
     * LEDGER-based (how far the commission balance is below zero). They
     * agree in the common case and legitimately differ when the agent had
     * a positive balance before the loan — the register is for reading,
     * the ledger is what gets paid.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function loans(int $adminId, string $status = ''): array
    {
        $where  = 'l.agent_admin_id = :a';
        $params = ['a' => $adminId];
        if (in_array($status, self::LOAN_STATUSES, true)) {
            $where .= ' AND l.status = :s';
            $params['s'] = $status;
        }
        try {
            $rows = Database::fetchAll(
                "SELECT l.*, a.full_name AS by_name
                   FROM agent_loans l
                   LEFT JOIN admins a ON a.id = l.created_by
                  WHERE $where
                  ORDER BY (l.status = 'open') DESC, l.issued_on DESC, l.id DESC
                  LIMIT 500",
                $params
            );
        } catch (Throwable $e) {
            return [];
        }
        foreach ($rows as &$r) {
            $r['outstanding'] = round(max(0.0, (float) $r['principal'] - (float) $r['recovered']), 2);
        }
        unset($r);
        return $rows;
    }

    /**
     * Refresh the register's `recovered` figures from the ledger — a
     * DISPLAY step, never a money movement. For each open loan:
     *
     *   recovered = cash the agent repaid against it (ledger credits with
     *               its 'ADVANCE L<id>' ref)
     *             + commission earned since it was issued, allocated to
     *               open loans OLDEST FIRST
     *
     * The allocation walks the commission rows (earned and reversed) in
     * time order, and a loan only becomes eligible from its issued_on, so
     * commission earned before a second loan existed can never be shown
     * as recovering it. A loan whose recovered reaches its principal is
     * marked settled. Cheap enough to call on every page render; the
     * pages call it before loans().
     */
    public static function syncLoanRecovery(int $adminId): void
    {
        try {
            $open = Database::fetchAll(
                "SELECT * FROM agent_loans WHERE agent_admin_id = :a AND status = 'open'
                  ORDER BY issued_on ASC, id ASC",
                ['a' => $adminId]
            );
            if ($open === []) {
                return;
            }

            $cash = [];
            foreach ($open as $l) {
                $id  = (int) $l['id'];
                $ref = 'ADVANCE L' . $id;
                $cash[$id] = round((float) Database::scalar(
                    "SELECT COALESCE(SUM(amount), 0) FROM agent_ledger
                      WHERE agent_admin_id = :a AND entry_type = 'adjustment' AND account = 'commission'
                        AND amount > 0 AND (ref = :r1 OR ref LIKE :r2)",
                    ['a' => $adminId, 'r1' => $ref, 'r2' => $ref . ' %'],
                    0
                ), 2);
            }

            $earned = Database::fetchAll(
                "SELECT amount, created_at FROM agent_ledger
                  WHERE agent_admin_id = :a AND account = 'commission'
                    AND entry_type IN ('commission', 'commission_void')
                    AND created_at >= :f
                  ORDER BY created_at ASC, id ASC",
                ['a' => $adminId, 'f' => (string) $open[0]['issued_on'] . ' 00:00:00']
            );

            $remaining = [];
            $allocated = [];
            foreach ($open as $l) {
                $id = (int) $l['id'];
                $remaining[$id] = round(max(0.0, (float) $l['principal'] - $cash[$id]), 2);
                $allocated[$id] = 0.0;
            }

            $pool = 0.0;
            foreach ($earned as $row) {
                $pool += (float) $row['amount'];
                if ($pool <= 0) {
                    continue;   // a reversal pulled the pool below zero — wait for more earnings
                }
                $at = (string) $row['created_at'];
                foreach ($open as $l) {
                    $id = (int) $l['id'];
                    if ((string) $l['issued_on'] . ' 00:00:00' > $at) {
                        continue;   // this loan did not exist yet
                    }
                    $take = min($pool, $remaining[$id]);
                    if ($take > 0) {
                        $allocated[$id] += $take;
                        $remaining[$id] -= $take;
                        $pool           -= $take;
                    }
                    if ($pool <= 0) {
                        break;
                    }
                }
            }

            foreach ($open as $l) {
                $id        = (int) $l['id'];
                $recovered = round(min((float) $l['principal'], $cash[$id] + $allocated[$id]), 2);
                $data      = [];
                if (abs($recovered - (float) $l['recovered']) > 0.005) {
                    $data['recovered'] = $recovered;
                }
                if ($recovered + 0.001 >= (float) $l['principal']) {
                    $data['status']     = 'settled';
                    $data['settled_at'] = date('Y-m-d H:i:s');
                }
                if ($data !== []) {
                    Database::update('agent_loans', $data, 'id = :i', ['i' => $id]);
                }
            }
        } catch (Throwable $e) {
            Logger::warning('AgentWallet syncLoanRecovery unavailable: ' . $e->getMessage(), [], 'agent');
        }
    }

    /**
     * The ledger rows behind one loan — the issuing debit and every cash
     * repayment / write-off credit — oldest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function loanEntries(int $loanId): array
    {
        $loan = self::loan($loanId);
        if ($loan === null) {
            return [];
        }
        $ref = 'ADVANCE L' . $loanId;
        try {
            return Database::fetchAll(
                "SELECT l.*, a.full_name AS by_name
                   FROM agent_ledger l
                   LEFT JOIN admins a ON a.id = l.created_by
                  WHERE l.agent_admin_id = :a AND l.entry_type = 'adjustment'
                    AND (l.ref = :r1 OR l.ref LIKE :r2)
                  ORDER BY l.id ASC",
                ['a' => (int) $loan['agent_admin_id'], 'r1' => $ref, 'r2' => $ref . ' %']
            );
        } catch (Throwable $e) {
            return [];
        }
    }

    /* =================================================================
     *  PAYOUT REQUESTS (17 Sep 2026)
     *  database/upgrade-2026-09-agent-payout-requests.sql
     *
     *  "Please pay out my commission" used to be an audit_logs row whose
     *  pending-ness was inferred from timestamps. Now it is a row of its
     *  own: open until the office records the payout (paid, with the
     *  ledger row that settled it) or declines it with a note. The audit
     *  row is still written, unchanged, so the activity log and the
     *  page's older pending check keep working.
     * ================================================================= */

    /**
     * 19 Nov 2026 (u5 AG-2): may this member ASK for a withdrawal? Before, only a
     * legacy agent_applications + team_identity.payout_verified row passed, which no
     * AgentPro / quick agent has — so every live agent was refused. Now:
     *   agent_payout_verify_required = 0 (default): yes — the office's own approval
     *     (paid with a UTR / reference, or declined) is the check;
     *   = 1: the office ticked "payout details checked" (ap_members.payout_verified_at,
     *     cleared again whenever the UPI / bank / QR changes) or the legacy tick.
     */
    public static function payoutVerified(int $adminId): bool
    {
        if ($adminId <= 0) {
            return false;
        }
        if (!Settings::getBool('agent_payout_verify_required', false)) {
            return true;
        }
        try {
            if (Database::exists('SELECT 1 FROM ap_members WHERE admin_id = :a AND payout_verified_at IS NOT NULL', ['a' => $adminId])) {
                return true;
            }
        } catch (Throwable $e) {
            // column not migrated yet: only the legacy tick below can pass
        }
        try {
            return Database::exists(
                "SELECT 1 FROM team_identity i JOIN agent_applications a ON i.person_key = CONCAT('agent:', a.id)
                  WHERE a.admin_id = :a AND i.payout_verified = 1", ['a' => $adminId]);
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Payout methods a member may name on a request. */
    public const PAYOUT_METHODS = ['upi', 'bank', 'qr', 'esewa', 'khalti'];

    /**
     * Where the office should send this member's money, read from their saved
     * payout details (ap_members): what the request snapshots, so a later edit
     * cannot silently redirect a payout already asked for.
     * $method '' = the first one they have (UPI, bank, QR, eSewa, Khalti).
     *
     * @return array{method: string, to: string, qr: string} method '' = nothing saved
     */
    public static function payoutTarget(int $adminId, string $method = ''): array
    {
        $none = ['method' => '', 'to' => '', 'qr' => ''];
        try {
            $m = Database::fetch('SELECT * FROM ap_members WHERE admin_id = :a', ['a' => $adminId]);
        } catch (Throwable $e) {
            $m = null;
        }
        if ($m === null) {
            return $none;
        }
        $have = [
            'upi'    => trim((string) ($m['upi_id'] ?? '')) !== '' ? 'UPI ' . trim((string) $m['upi_id']) : '',
            'bank'   => trim((string) ($m['bank_account_last4'] ?? '')) !== ''
                ? trim(trim((string) ($m['bank_holder'] ?? '')) . ' · ' . trim((string) ($m['bank_name'] ?? '')) . ' ••••' . $m['bank_account_last4']
                    . ' ' . trim((string) ($m['bank_ifsc'] ?? '')) . (trim((string) ($m['bank_branch'] ?? '')) !== '' ? ' · ' . trim((string) $m['bank_branch']) : ''), ' ·')
                : '',
            'qr'     => trim((string) ($m['payout_qr_path'] ?? '')) !== '' ? 'QR (uploaded bank / UPI QR)' : '',
            'esewa'  => trim((string) ($m['esewa_id'] ?? '')) !== '' ? 'eSewa ' . trim((string) $m['esewa_id']) : '',
            'khalti' => trim((string) ($m['khalti_id'] ?? '')) !== '' ? 'Khalti ' . trim((string) $m['khalti_id']) : '',
        ];
        $method = strtolower(trim($method));
        if ($method === '') {
            foreach ($have as $k => $v) {
                if ($v !== '') { $method = $k; break; }
            }
            if ($method === '') {
                return $none;
            }
        }
        if (!isset($have[$method])) {
            throw new RuntimeException('Choose how you want to be paid: UPI, bank account or QR.');
        }
        if ($have[$method] === '') {
            throw new RuntimeException(match ($method) {
                'upi'  => 'Add your UPI ID first (Profile → Payout details) · पहिले UPI ID थप्नुहोस्।',
                'bank' => 'Add your bank account first (Profile → Payout details) · पहिले बैंक खाता थप्नुहोस्।',
                'qr'   => 'Upload your bank / UPI QR first · पहिले QR अपलोड गर्नुहोस्।',
                default => 'Add those payout details first (Profile → Payout details).',
            });
        }
        return ['method' => $method, 'to' => mb_substr($have[$method], 0, 160),
                'qr' => $method === 'qr' ? (string) $m['payout_qr_path'] : ''];
    }

    /**
     * An agent asks for a payout. 0 / blank amount = everything due.
     * Refused above the commission due, below agent_payout_min (unless it
     * is the whole balance), or while an earlier request is still open.
     * 19 Nov 2026 (AG-2): $method ('' | upi | bank | qr | esewa | khalti) is
     * snapshotted from the saved payout details (payoutTarget()).
     *
     * @return int the agent_payout_requests id (0 on an un-migrated DB —
     *             the audit row is still written)
     */
    public static function requestPayout(int $adminId, float $amount, string $note = '', string $method = ''): int
    {
        if ($adminId <= 0 || !is_finite($amount) || $amount < 0) {
            throw new RuntimeException('Choose an agent and a valid withdrawal amount.');
        }
        /* 23 Oct 2026 review: two taps / two tabs at once made two open requests (check-then-insert with no
           lock). The agent's own admins row is the lock: one request at a time per agent. */
        return Database::transaction(static function () use ($adminId, $amount, $note, $method): int {
        Database::fetchForUpdate('SELECT id FROM admins WHERE id = :i', ['i' => $adminId]);
        if (!self::payoutVerified($adminId)) { throw new RuntimeException('Ask the office to verify your payout recipient details before requesting a withdrawal.'); }
        // 19 Nov 2026 (AG-2): an explicit method must exist; none named = the first saved one (or none: the office asks).
        $target = self::payoutTarget($adminId, $method);
        $due    = self::balances($adminId)['commission'];
        $amount = round($amount, 2);
        if ($amount <= 0) {
            $amount = $due;
        }
        if ($due <= 0 || $amount > $due + 0.009) {
            throw new RuntimeException('You can request up to your commission due (' . inr($due) . ').');
        }
        $min = Settings::getFloat('agent_payout_min', 0.0);
        if ($min > 0 && $amount < $min - 0.001 && $amount < $due - 0.001) {
            throw new RuntimeException('The minimum payout is ' . inr($min) . ' (or your full ' . inr($due) . ' balance).');
        }
        $note = Security::clean($note, 200);

        $open = self::openPayoutRequests($adminId);
        if ($open !== []) {
            throw new RuntimeException(
                'Your payout request from ' . formatDate(substr((string) $open[0]['created_at'], 0, 10)) . ' is still with the office.'
            );
        }

        $id = 0;
        $row = [
            'agent_admin_id' => $adminId,
            'amount'         => $amount,
            'note'           => $note !== '' ? $note : null,
            'status'         => 'open',
        ];
        if ($target['method'] !== '' && self::payoutRequestHasMethod()) {
            $row += ['pay_method' => $target['method'], 'pay_to' => $target['to'], 'pay_qr_path' => $target['qr'] !== '' ? $target['qr'] : null];
        }
        try {
            $id = Database::insert('agent_payout_requests', $row);
        } catch (Throwable $e) {
            throw new RuntimeException('Withdrawal request could not be saved. Please retry.');
        }

        // Same audit row as before — new_value.amount is what the panel reads.
        Logger::audit('agent.payout_request', 'admin', (string) $adminId, null,
            ['amount' => $amount, 'due' => $due, 'note' => $note, 'request_id' => $id,
             'method' => $target['method'], 'to' => $target['to']],
            'Agent requested a commission payout');

        // 9 Oct 2026 (Office chat): a payout conversation the office can answer
        // in ("paid today", "send your UPI"). Best-effort — never fails the
        // request; a no-op without the chat tables. Pays nothing by itself.
        if ($id > 0) {
            try {
                require_once __DIR__ . '/staffmsg.php';
                StaffMsg::payoutRequested($id, $adminId, $amount, $note);
            } catch (Throwable $e) {
                Logger::warning('payout chat hook failed: ' . $e->getMessage(), [], 'agent');
            }
        }

        return $id;
        });
    }

    /** agent_payout_requests carries pay_method / pay_to / pay_qr_path (upgrade-2026-11-19-u5-agent-payout.sql). */
    public static function payoutRequestHasMethod(): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = Database::fetch("SHOW COLUMNS FROM agent_payout_requests LIKE 'pay_method'") !== null;
            } catch (Throwable $e) {
                $has = false;
            }
        }
        return $has;
    }

    /**
     * Open requests, oldest first — for one agent or (null) the whole
     * office. Empty on an un-migrated database. Rows carry pay_method /
     * pay_to / pay_qr_path once the u5 migration is applied.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function openPayoutRequests(?int $adminId = null): array
    {
        $where  = "r.status = 'open'";
        $params = [];
        if ($adminId !== null) {
            $where .= ' AND r.agent_admin_id = :a';
            $params['a'] = $adminId;
        }
        try {
            return Database::fetchAll(
                /* 31 Oct 2026 (owner sim: "withdraw: 4", three of them "member #148 · ₹0 due"): a request whose
                   member row is gone (delete-with-history purge) is nobody's pending work — not listed, not counted. */
                "SELECT r.*, a.full_name AS agent_name, a.username AS agent_username
                   FROM agent_payout_requests r
                   JOIN admins a ON a.id = r.agent_admin_id
                  WHERE $where
                  ORDER BY r.created_at ASC, r.id ASC
                  LIMIT 500",
                $params
            );
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Every request one agent ever made, newest first (open, paid, declined).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function payoutRequests(int $adminId, int $limit = 50): array
    {
        $limit = max(1, min(500, $limit));
        try {
            return Database::fetchAll(
                "SELECT r.*, d.full_name AS decided_by_name
                   FROM agent_payout_requests r
                   LEFT JOIN admins d ON d.id = r.decided_by
                  WHERE r.agent_admin_id = :a
                  ORDER BY r.id DESC
                  LIMIT " . $limit,
                ['a' => $adminId]
            );
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * The office answers a request: 'paid' (pass the agent_ledger id of
     * the payout that settled it) or 'declined' (with a note the agent
     * will read). Only an open request can be decided.
     */
    public static function decidePayoutRequest(int $id, string $decision, int $by, string $note = '', ?int $ledgerId = null): void
    {
        Database::transaction(static function()use($id,$decision,$by,$note,$ledgerId):void {
            $row=Database::fetch('SELECT agent_admin_id FROM agent_payout_requests WHERE id=:i',['i'=>$id]);
            if($row){Database::fetch('SELECT id FROM admins WHERE id=:a FOR UPDATE',['a'=>$row['agent_admin_id']]);}
            Database::fetch('SELECT id FROM agent_payout_requests WHERE id=:i FOR UPDATE',['i'=>$id]);
            self::decidePayoutLocked($id,$decision,$by,$note,$ledgerId);
        });
    }
    private static function decidePayoutLocked(int $id,string $decision,int $by,string $note,?int $ledgerId): void
    {
        $decision = strtolower(trim($decision));
        if (!in_array($decision, ['paid', 'declined'], true)) {
            throw new RuntimeException('Decide paid or declined.');
        }
        try {
            $row = Database::fetch('SELECT * FROM agent_payout_requests WHERE id = :i LIMIT 1', ['i' => $id]);
        } catch (Throwable $e) {
            throw new RuntimeException('Payout requests are not set up yet — run database/upgrade-2026-09-agent-payout-requests.sql first.');
        }
        if ($row === null) {
            throw new RuntimeException('That payout request no longer exists.');
        }
        if ((string) $row['status'] !== 'open') {
            throw new RuntimeException('That payout request was already ' . (string) $row['status'] . '.');
        }
        if ($decision === 'paid') {
            $payment=$ledgerId ? Database::fetch("SELECT * FROM agent_ledger WHERE id=:i AND entry_type='payout'",['i'=>$ledgerId]) : null;
            if (!$payment || (int)$payment['agent_admin_id']!==(int)$row['agent_admin_id'] || abs((float)$payment['amount'])+0.001<(float)$row['amount'] || mb_strlen(trim((string)$payment['ref']))<5) { throw new RuntimeException('A matching confirmed payout ledger reference is required.'); }
            if(Database::exists("SELECT 1 FROM agent_payout_requests WHERE ledger_id=:l AND id<>:i AND status='paid'",['l'=>$ledgerId,'i'=>$id])){throw new RuntimeException('This payment already settled another request.');}
        }
        $note = Security::clean($note, 255);
        if ($decision === 'declined' && $note === '') {
            throw new RuntimeException('Tell the agent why the request is declined.');
        }

        Database::update('agent_payout_requests', [
            'status'       => $decision,
            'decided_by'   => $by ?: null,
            'decided_at'   => date('Y-m-d H:i:s'),
            'decided_note' => $note !== '' ? $note : null,
            'ledger_id'    => $decision === 'paid' && $ledgerId !== null && $ledgerId > 0 ? $ledgerId : null,
        ], "id = :i AND status = 'open'", ['i' => $id]);   // two office tabs: the second decision changes nothing (23 Oct 2026)

        Logger::audit('agent.payout_request_' . $decision, 'admin', (string) $row['agent_admin_id'],
            ['status' => 'open', 'amount' => (float) $row['amount']],
            ['status' => $decision, 'request_id' => $id, 'ledger_id' => $ledgerId, 'note' => $note],
            'Payout request #' . $id . ' ' . $decision . ' by admin #' . $by);
    }

    /**
     * The one place a ledger row is written. INSERT IGNORE so the
     * UNIQUE(booking_id, entry_type) index silently absorbs a repeat
     * rather than throwing into the middle of a booking transaction.
     *
     * @param array<string, mixed> $row
     */
    private static function insertEntry(array $row): int
    {
        $row += ['created_by' => null, 'note' => '', 'ref' => ''];
        $row['note'] = mb_substr((string) $row['note'], 0, 255);
        $row['ref']  = mb_substr((string) $row['ref'], 0, 80);

        return Database::insertIgnore('agent_ledger', $row);
    }


    /* =================================================================
     *  Reading the wallet
     * ================================================================= */

    /**
     * Both balances for one agent.
     *
     * @return array{commission: float, cash: float}
     */
    public static function balances(int $adminId): array
    {
        $out = ['commission' => 0.0, 'cash' => 0.0];

        try {
            foreach (Database::fetchAll(
                'SELECT account, COALESCE(SUM(amount), 0) AS bal
                   FROM agent_ledger WHERE agent_admin_id = :a GROUP BY account',
                ['a' => $adminId]
            ) as $r) {
                $out[(string) $r['account']] = round((float) $r['bal'], 2);
            }
        } catch (Throwable $e) {
            Logger::warning('AgentWallet balances unavailable: ' . $e->getMessage(), [], 'agent');
        }

        return $out;
    }

    /**
     * Lifetime and this-month figures behind the two balances, so the
     * panel can show "earned 12,400 · paid 9,000 · due 3,400" rather than
     * a single number nobody can check.
     *
     * @return array<string, float>
     */
    public static function summary(int $adminId): array
    {
        $zero = ['earned' => 0.0, 'paidOut' => 0.0, 'collected' => 0.0,
                 'handedOver' => 0.0, 'earnedMonth' => 0.0, 'reversed' => 0.0];

        try {
            $r = Database::fetch(
                "SELECT
                    COALESCE(SUM(CASE WHEN entry_type = 'commission'      THEN amount END), 0) AS earned,
                    COALESCE(SUM(CASE WHEN entry_type = 'commission_void' THEN -amount END), 0) AS reversed,
                    COALESCE(SUM(CASE WHEN entry_type = 'payout'          THEN -amount END), 0) AS paidOut,
                    COALESCE(SUM(CASE WHEN entry_type = 'cash_due'        THEN amount END), 0) AS collected,
                    COALESCE(SUM(CASE WHEN entry_type = 'cash_handover'   THEN -amount END), 0) AS handedOver,
                    COALESCE(SUM(CASE WHEN entry_type = 'commission'
                                       AND NOT (booking_id IS NULL AND COALESCE(ref, '') LIKE '%#V%')   /* a voided paper ticket earned 0 */
                                       AND created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
                                      THEN amount END), 0)
                    /* 3 Oct 2026: NET — less the reversals of the sales made
                       this month (a ticket sold and cancelled this month earned 0).
                       Every earned-this-month figure reads this one sum. */
                  + COALESCE(SUM(CASE WHEN entry_type = 'commission_void'
                                       AND booking_id IN (SELECT c2.booking_id FROM agent_ledger c2
                                                           WHERE c2.agent_admin_id = :a2 AND c2.entry_type = 'commission'
                                                             AND c2.created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01'))
                                      THEN amount END), 0) AS earnedMonth
                   FROM agent_ledger WHERE agent_admin_id = :a",
                ['a' => $adminId, 'a2' => $adminId]
            );
        } catch (Throwable $e) {
            return $zero;
        }

        if ($r === null) {
            return $zero;
        }

        $out = [];
        foreach ($zero as $k => $_) {
            $out[$k] = round((float) ($r[$k] ?? 0), 2);
        }

        return $out;
    }

    /**
     * Recent ledger rows for one agent, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function entries(int $adminId, int $limit = 40, string $account = ''): array
    {
        $limit  = max(1, min(500, $limit));
        $where  = 'l.agent_admin_id = :a';
        $params = ['a' => $adminId];

        if (in_array($account, ['commission', 'cash'], true)) {
            $where .= ' AND l.account = :acc';
            $params['acc'] = $account;
        }

        try {
            return Database::fetchAll(
                "SELECT l.*, b.pnr, a.full_name AS by_name
                   FROM agent_ledger l
                   LEFT JOIN bookings b ON b.id = l.booking_id
                   LEFT JOIN admins   a ON a.id = l.created_by
                  WHERE $where
                  ORDER BY l.id DESC
                  LIMIT " . $limit,
                $params
            );
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Ledger rows for an agent within an inclusive [$from, $to] day window,
     * OLDEST first — the shape a printable / CSV statement wants (Point 6:
     * "a clear statement per agent, like a mini bank statement"). Dates are
     * Y-m-d; $to covers the whole day. Uses the ix_ledger_agent index. Every
     * named placeholder is bound once (this PDO does not emulate prepares).
     *
     * @return array<int,array<string,mixed>>
     */
    public static function entriesBetween(int $adminId, string $from, string $to, string $account = ''): array
    {
        $where  = 'l.agent_admin_id = :a AND l.created_at >= :f AND l.created_at < :t';
        $params = [
            'a' => $adminId,
            'f' => $from . ' 00:00:00',
            't' => date('Y-m-d', (int) strtotime($to . ' +1 day')) . ' 00:00:00',
        ];
        if (in_array($account, ['commission', 'cash'], true)) {
            $where .= ' AND l.account = :acc';
            $params['acc'] = $account;
        }
        try {
            return Database::fetchAll(
                "SELECT l.*, b.pnr, a.full_name AS by_name
                   FROM agent_ledger l
                   LEFT JOIN bookings b ON b.id = l.booking_id
                   LEFT JOIN admins   a ON a.id = l.created_by
                  WHERE $where
                  ORDER BY l.id ASC
                  LIMIT 5000",
                $params
            );
        } catch (Throwable $e) {
            return [];
        }
    }

    /* =================================================================
     *  Statement helpers (17 Sep 2026) — one net figure, an opening
     *  balance, a running column, and commission by month.
     *
     *  SIGN OF THE NET POSITION: net = cash − commission.
     *    positive  the agent owes the company on balance
     *    negative  the company owes the agent on balance
     *  Chosen so the office's question ("how much should this agent bring
     *  in?") reads as a positive number.
     * ================================================================= */

    /**
     * Both balances plus their net, as one read.
     *
     * @return array{cash: float, commission: float, net: float}
     */
    public static function netPosition(int $adminId): array
    {
        $b = self::balances($adminId);
        return [
            'cash'       => $b['cash'],
            'commission' => $b['commission'],
            'net'        => round($b['cash'] - $b['commission'], 2),
        ];
    }

    /**
     * The balance carried INTO a statement window: SUM of every row dated
     * before $from (Y-m-d, midnight). $account 'commission' or 'cash' gives
     * that account's balance; '' gives the net position (cash − commission).
     */
    public static function openingBalance(int $adminId, string $from, string $account = ''): float
    {
        $c = 0.0;
        $k = 0.0;
        try {
            foreach (Database::fetchAll(
                'SELECT account, COALESCE(SUM(amount), 0) AS bal
                   FROM agent_ledger WHERE agent_admin_id = :a AND created_at < :f
                  GROUP BY account',
                ['a' => $adminId, 'f' => $from . ' 00:00:00']
            ) as $r) {
                if ((string) $r['account'] === 'cash') {
                    $k = (float) $r['bal'];
                } else {
                    $c = (float) $r['bal'];
                }
            }
        } catch (Throwable $e) {
            return 0.0;
        }
        if ($account === 'commission') { return round($c, 2); }
        if ($account === 'cash')       { return round($k, 2); }
        return round($k - $c, 2);
    }

    /**
     * A mini bank statement for [$from, $to] (Y-m-d, inclusive): the
     * opening balance, every row with a running balance, and the closing
     * balance. With $account set, 'running' is that account's balance
     * after the row. With '' (both accounts), 'running' is the NET
     * position after the row and each row also carries
     * 'running_commission' and 'running_cash' so a page can show all three.
     *
     * @return array{opening: float, rows: array<int, array<string, mixed>>, closing: float,
     *               account: string, from: string, to: string}
     */
    public static function statement(int $adminId, string $from, string $to, string $account = ''): array
    {
        $account = in_array($account, ['commission', 'cash'], true) ? $account : '';
        $openC   = self::openingBalance($adminId, $from, 'commission');
        $openK   = self::openingBalance($adminId, $from, 'cash');
        $runC    = $openC;
        $runK    = $openK;

        $rows = self::entriesBetween($adminId, $from, $to, $account);
        foreach ($rows as &$r) {
            $amt = (float) $r['amount'];
            if ((string) $r['account'] === 'cash') {
                $runK = round($runK + $amt, 2);
            } else {
                $runC = round($runC + $amt, 2);
            }
            $r['running_commission'] = $runC;
            $r['running_cash']       = $runK;
            $r['running'] = match ($account) {
                'commission' => $runC,
                'cash'       => $runK,
                default      => round($runK - $runC, 2),
            };
        }
        unset($r);

        $opening = match ($account) {
            'commission' => $openC,
            'cash'       => $openK,
            default      => round($openK - $openC, 2),
        };
        $closing = match ($account) {
            'commission' => $runC,
            'cash'       => $runK,
            default      => round($runK - $runC, 2),
        };

        return [
            'opening' => $opening,
            'rows'    => $rows,
            'closing' => $closing,
            'account' => $account,
            'from'    => $from,
            'to'      => $to,
        ];
    }

    /**
     * Commission-account movement per calendar month for the last $months
     * months (oldest first, every month present even when zero):
     *   earned      commission credited on sales
     *   reversed    commission taken back on cancellations (positive figure)
     *   paidOut     payouts (positive figure)
     *   adjustment  signed net of salary / advances / corrections
     *   net         earned − reversed − paidOut + adjustment
     *
     * @return array<int, array{month: string, earned: float, reversed: float,
     *                          paidOut: float, adjustment: float, net: float}>
     */
    public static function commissionByMonth(int $adminId, int $months = 12): array
    {
        $months = max(1, min(60, $months));
        $first  = (int) strtotime(date('Y-m-01') . ' -' . ($months - 1) . ' months');
        $out    = [];
        for ($i = 0; $i < $months; $i++) {
            $ym = date('Y-m', (int) strtotime(date('Y-m-01', $first) . ' +' . $i . ' months'));
            $out[$ym] = ['month' => $ym, 'earned' => 0.0, 'reversed' => 0.0, 'paidOut' => 0.0, 'adjustment' => 0.0, 'net' => 0.0];
        }
        try {
            $rows = Database::fetchAll(
                "SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym,
                        COALESCE(SUM(CASE WHEN entry_type = 'commission'      THEN amount END), 0)  AS earned,
                        COALESCE(SUM(CASE WHEN entry_type = 'commission_void' THEN -amount END), 0) AS reversed,
                        COALESCE(SUM(CASE WHEN entry_type = 'payout'          THEN -amount END), 0) AS paidOut,
                        COALESCE(SUM(CASE WHEN entry_type = 'adjustment'      THEN amount END), 0)  AS adjustment
                   FROM agent_ledger
                  WHERE agent_admin_id = :a AND account = 'commission' AND created_at >= :f
                  GROUP BY ym",
                ['a' => $adminId, 'f' => date('Y-m-01', $first) . ' 00:00:00']
            );
        } catch (Throwable $e) {
            return array_values($out);
        }
        foreach ($rows as $r) {
            $ym = (string) $r['ym'];
            if (!isset($out[$ym])) {
                continue;
            }
            $e = round((float) $r['earned'], 2);
            $v = round((float) $r['reversed'], 2);
            $p = round((float) $r['paidOut'], 2);
            $j = round((float) $r['adjustment'], 2);
            $out[$ym] = ['month' => $ym, 'earned' => $e, 'reversed' => $v, 'paidOut' => $p,
                         'adjustment' => $j, 'net' => round($e - $v - $p + $j, 2)];
        }
        return array_values($out);
    }

    /**
     * How many days PAST the company's settlement window this agent's cash
     * has been sitting (agent_settlement_due_days; 0 = the rule is off).
     * Measured from the oldest cash that is still unpaid, a handover paying
     * the oldest sale first (DeskTools::agingBuckets, as admin/agent-aging.php).
     * 0 when nothing is overdue or the agent holds no cash. pro1 (24 Dec 2026):
     * it used to count from the last handover, so handing in ₹100 of ₹50,000
     * made an overdue agent look up to date.
     */
    public static function settlementOverdueDays(int $adminId): int
    {
        $dueDays = Settings::getInt('agent_settlement_due_days', 0);
        if ($dueDays <= 0) {
            return 0;
        }
        try {
            if (self::balances($adminId)['cash'] <= 0.009) {
                return 0;
            }
            require_once __DIR__ . '/desktools.php';
            $oldest = DeskTools::agingBuckets(Database::fetchAll(
                "SELECT amount, created_at FROM agent_ledger WHERE agent_admin_id = :a AND account = 'cash' AND NOT (booking_id IS NULL AND COALESCE(ref, '') LIKE '%#V%') ORDER BY id",
                ['a' => $adminId]
            ))['oldestDays'];
            if ($oldest === null) {
                return 0;
            }
            $ageDays = (int) $oldest;
            return $ageDays > $dueDays ? $ageDays - $dueDays : 0;
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * Every agent with their two balances — the office's settlement view.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function roster(): array
    {
        $agents = Database::fetchAll(
            "SELECT id, username, full_name, role, is_active, last_login_at
               FROM admins WHERE role = 'agent' ORDER BY is_active DESC, full_name, username"
        );

        foreach ($agents as &$a) {
            $id            = (int) $a['id'];
            $a['balances'] = self::balances($id);
            $a['summary']  = self::summary($id);
            $a['profile']  = self::profile($id);
            $a['pct']      = self::commissionPercentFor($id);
        }
        unset($a);

        return $agents;
    }


    /* =================================================================
     *  Physical (paper) ticket register
     * ================================================================= */

    /**
     * Record a ticket the agent sold on paper, away from the system.
     *
     * Two shapes, both valid:
     *
     *   with seats  — a real confirmed booking is created through
     *                 BookingService::counterSale(), so seat inventory,
     *                 the manifest and the QR ticket all stay truthful.
     *                 Commission accrues from that booking, not from here.
     *
     *   no seats    — a register-only sale. Nothing touches seat
     *                 inventory; commission (and cash, when it was a cash
     *                 sale) is written straight to the ledger against the
     *                 paper ticket number.
     *
     * @param array<string, mixed> $data
     * @return array{id: int, pnr: string, commission: float, mode: string}
     */
    public static function recordOfflineTicket(array $data, int $createdBy): array
    {
        if (!self::offlineTicketsEnabled()) {
            throw new RuntimeException('Offline ticket entry is switched off in Settings.');
        }

        $agentId = (int) ($data['agentId'] ?? 0);
        if ($agentId <= 0) {
            throw new RuntimeException('Choose which agent sold this ticket.');
        }

        $paperNo = strtoupper(Security::clean((string) ($data['paperNo'] ?? ''), 60));
        if ($paperNo === '') {
            throw new RuntimeException('Enter the number printed on the paper ticket.');
        }

        $name = Security::clean((string) ($data['name'] ?? ''), 120);
        if ($name === '') {
            throw new RuntimeException('Enter the passenger name.');
        }

        $travelDate = Security::clean((string) ($data['travelDate'] ?? ''), 10);
        if (!Security::isValidDate($travelDate)) {
            throw new RuntimeException('Enter a valid journey date.');
        }

        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            throw new RuntimeException('Enter the fare that was collected.');
        }

        $routeId     = (int) ($data['routeId'] ?? 0);
        $phone       = normalisePhone((string) ($data['phone'] ?? ''));
        $paymentMode = in_array($data['paymentMode'] ?? '', ['cash', 'upi', 'other'], true)
            ? (string) $data['paymentMode'] : 'cash';
        $note = Security::clean((string) ($data['note'] ?? ''), 255);

        $seats = array_values(array_filter(array_map(
            static fn($s): string => strtoupper(trim((string) $s)),
            (array) ($data['seats'] ?? [])
        ), static fn(string $s): bool => $s !== ''));

        // Passenger count is the unit the flat commission is paid on, so it
        // has to be settled before commission is worked out — not derived a
        // second, possibly different way when the row is inserted.
        $paxCount = max(1, (int) ($data['paxCount'] ?? max(1, count($seats))));

        /* Commission is paid per passenger, so an uncapped count is a way to
           pay yourself: 500 passengers on one paper ticket at ₹1 was accepted
           and credited ₹200 × 500 to the agent's own wallet. A paper ticket
           is one party, so it obeys the counter's party cap, and the money
           collected must be at least a quarter of the cheapest fare per head
           — a real discount still passes, an invented sale does not. */
        $partyCap = max(1, Settings::getInt('counter_max_seats_per_booking', 20));
        if ($paxCount > $partyCap) {
            throw new RuntimeException('A paper ticket may carry at most ' . $partyCap . ' passengers. Enter the rest as a second ticket.');
        }
        if ($seats !== [] && count($seats) > $partyCap) {
            throw new RuntimeException('A paper ticket may carry at most ' . $partyCap . ' seats.');
        }
        require_once __DIR__ . '/fare.php';
        $cheapest = 0.0;
        try {
            $dir = Fare::dirFares();
            $cheapest = (float) min(array_filter(array_map('floatval', (array) $dir), static fn(float $v): bool => $v > 0) ?: [0.0]);
        } catch (Throwable $e) {
            $cheapest = 0.0;
        }
        $floor = round($cheapest * 0.25 * $paxCount, 2);
        if ($floor > 0 && $amount < $floor) {
            throw new RuntimeException(
                'The fare collected (' . inr($amount) . ') is too low for ' . $paxCount
                . ' passenger(s) — at least ' . inr($floor) . ' is expected. Check the passenger count.'
            );
        }

        // Refuse the duplicate up front so the agent gets a clear message
        // instead of a raw constraint violation from deep inside a booking.
        if (Database::exists(
            'SELECT 1 FROM offline_tickets WHERE agent_admin_id = :a AND paper_ticket_no = :p',
            ['a' => $agentId, 'p' => $paperNo]
        )) {
            throw new RuntimeException('Paper ticket ' . $paperNo . ' has already been entered for this agent.');
        }

        $bookingId = null;
        $pnr       = '';
        $mode      = 'register';

        if ($seats !== []) {
            if ($routeId <= 0) {
                throw new RuntimeException('Choose the route before naming seats.');
            }
            $route = Database::fetch('SELECT * FROM routes WHERE id = :i LIMIT 1', ['i' => $routeId]);
            if ($route === null) {
                throw new RuntimeException('That route no longer exists.');
            }

            $schedule = Seats::schedule($routeId, $travelDate);
            /* pro1 (24 Dec 2026): the seat as printed on the ticket and the coach (E1, B5-6) - only the stored id (L9, U3)
               was accepted, so clerks left the seat empty and the berth stayed on sale. A stored id still works. */
            $coach = Seats::coachForSchedule((int) $schedule['id']);
            $ids   = [];
            foreach ($seats as $typed) {
                if (preg_match('/^[LU]\d{1,2}$/', $typed) === 1) {
                    $ids[] = $typed;
                    continue;
                }
                $map = Seats::storageIdsForLabel($typed, $coach, 'sharing');
                if ($map === []) {
                    throw new RuntimeException('सिट "' . $typed . '" यो बसमा छैन — टिकटमा छापिएको नाम लेख्नुहोस् (जस्तै E1) · Seat "' . $typed . '" is not on this bus. Type it as printed, e.g. E1.');
                }
                $ids = array_merge($ids, $map);
            }
            $seats    = array_values(array_unique($ids));
            $booking  = BookingService::counterSale($route, (int) $schedule['id'], $travelDate, $seats, [
                'name'          => $name,
                'phone'         => $phone,
                'gender'        => $data['gender'] ?? null,
                'amount'        => $amount,
                'paymentMethod' => $paymentMode === 'cash' ? 'cash' : ($paymentMode === 'upi' ? 'upi' : 'cash'),
                'note'          => 'Paper ticket ' . $paperNo . ($note !== '' ? ' · ' . $note : ''),
            ], $agentId, 'agent');

            $bookingId = (int) $booking['id'];
            $pnr       = (string) $booking['pnr'];
            $mode      = 'booking';
        }

        // Commission must come from the SAME flat ₹200/₹400-per-passenger
        // engine as every other sale (accrue → commissionForBooking). The
        // old percent engine (commissionOn, default 5%) paid a register-only
        // paper ticket roughly half of what a seated sale earned, and made
        // the stored figure below disagree with the ledger the agent is
        // actually paid from. commissionForBooking still honours a per-agent
        // override or the company 'percent' mode, so the escape hatch stays.
        //
        // For a SEATED sale the wallet was already credited by
        // counterSale → accrue(), which pays on the LIVE seat rows — so use
        // that same count for the stored figure, or the register table and the
        // ledger disagree when the entered passenger count differs from the
        // seats actually named. A register-only sale has no seats and uses the
        // entered passenger count.
        $commSeats  = $bookingId !== null ? self::seatCountFor($bookingId) : $paxCount;
        $commission = self::commissionForBooking($amount, $agentId, max(1, $commSeats));

        $id = Database::insert('offline_tickets', [
            'agent_admin_id'  => $agentId,
            'paper_ticket_no' => $paperNo,
            'booking_id'      => $bookingId,
            'route_id'        => $routeId ?: null,
            'travel_date'     => $travelDate,
            'passenger_name'  => $name,
            'passenger_phone' => $phone !== '' ? $phone : null,
            'seat_text'       => $seats !== [] ? implode(', ', $seats) : Security::clean((string) ($data['seatText'] ?? ''), 120),
            'pax_count'       => $paxCount,
            'amount'          => $amount,
            'commission'      => $commission,
            'payment_mode'    => $paymentMode,
            'note'            => $note !== '' ? $note : null,
            'created_by'      => $createdBy ?: null,
        ]);

        // A real booking already credited the agent through accrue(); only
        // the register-only shape needs its own ledger rows, or the agent
        // would be paid twice for the same ticket.
        if ($bookingId === null && self::enabled()) {
            if ($commission > 0) {
                self::insertEntry([
                    'agent_admin_id' => $agentId,
                    'booking_id'     => null,
                    'account'        => 'commission',
                    'entry_type'     => 'commission',
                    'amount'         => $commission,
                    'note'           => 'Paper ticket ' . $paperNo . ' · ' . $name
                                        . ' (' . self::commissionNoteFor($agentId, $paxCount, $amount) . ')',
                    'ref'            => $paperNo,
                    'created_by'     => $createdBy ?: null,
                ]);
            }
            if ($paymentMode === 'cash') {
                self::insertEntry([
                    'agent_admin_id' => $agentId,
                    'booking_id'     => null,
                    'account'        => 'cash',
                    'entry_type'     => 'cash_due',
                    'amount'         => $amount,
                    'note'           => 'Cash for paper ticket ' . $paperNo,
                    'ref'            => $paperNo,
                    'created_by'     => $createdBy ?: null,
                ]);
            }
        }

        Logger::audit('agent.offline_ticket', 'admin', (string) $agentId, null,
            ['paper' => $paperNo, 'amount' => $amount, 'pnr' => $pnr], $mode);

        return ['id' => $id, 'pnr' => $pnr, 'commission' => $commission, 'mode' => $mode];
    }

    /**
     * pro1 (24 Dec 2026): a paper ticket written wrong (₹20,000 for ₹2,000). The register-only row is marked void, its commission and
     * cash are taken back by OPPOSITE ledger rows (nothing is deleted) and its number is free again for the right entry.
     * One with a real booking is refused: that ticket is cancelled on its booking page, where the seat and the refund are.
     */
    public static function voidOfflineTicket(int $id, int $byAdminId, string $reason, ?int $onlyAgentId = null): string
    {
        $reason = Security::clean($reason, 100);
        if (!Settings::getBool('offline_ticket_void_on', true)) {
            throw new RuntimeException('यो सुविधा बन्द छ · Switched off.');
        }
        if (mb_strlen($reason) < 3) {
            throw new RuntimeException('कारण लेख्नुहोस् · Write the reason.');
        }
        return Database::transaction(static function () use ($id, $byAdminId, $reason, $onlyAgentId): string {
            $t = Database::fetchForUpdate('SELECT * FROM offline_tickets WHERE id = :i', ['i' => $id])[0] ?? null;
            if ($t === null || ($onlyAgentId !== null && (int) $t['agent_admin_id'] !== $onlyAgentId)) {
                throw new RuntimeException('कागजी टिकट भेटिएन · Paper ticket not found.');
            }
            if ((string) $t['status'] === 'void') {
                throw new RuntimeException('यो पहिले नै रद्द छ · Already voided.');
            }
            if ($t['booking_id'] !== null) {
                throw new RuntimeException('यसको असली booking छ: booking page बाट रद्द गर्नुहोस् · This one has a real booking: cancel it on its booking page.');
            }
            if ($onlyAgentId !== null && ((int) $t['created_by'] !== $byAdminId || substr((string) $t['created_at'], 0, 10) !== date('Y-m-d'))) {
                throw new RuntimeException('आजको आफ्नै entry मात्र; अरू अफिसले गर्छ · Only your own entry of today; ask the office for the rest.');
            }
            $no    = (string) $t['paper_ticket_no'];
            $agent = (int) $t['agent_admin_id'];
            /* what was really written then (the wallet may have been switched off): the rows of this number, same minute */
            /* both halves of the pair carry "<number>#V<id>": a second entry with the same number never meets them again, and the
               overdue clock and "earned this month" leave the pair out (it adds up to zero) */
            $vref = mb_substr($no, 0, 48) . '#V' . $id;
            foreach (Database::fetchForUpdate(
                "SELECT id, account, amount FROM agent_ledger WHERE agent_admin_id = :a AND booking_id IS NULL AND ref = :r
                    AND entry_type IN ('commission','cash_due') AND amount > 0 AND created_at BETWEEN :c - INTERVAL 2 MINUTE AND :c2 + INTERVAL 2 MINUTE",
                ['a' => $agent, 'r' => mb_substr($no, 0, 80), 'c' => $t['created_at'], 'c2' => $t['created_at']]) as $l) {
                self::insertEntry(['agent_admin_id' => $agent, 'booking_id' => null, 'account' => (string) $l['account'],
                    'entry_type' => $l['account'] === 'cash' ? 'adjustment' : 'commission_void', 'amount' => -1 * round((float) $l['amount'], 2),
                    'note' => 'Paper ticket ' . $no . ' voided — ' . $reason, 'ref' => 'VOID ' . $vref, 'created_by' => $byAdminId]);
                Database::update('agent_ledger', ['ref' => $vref], 'id = :i', ['i' => (int) $l['id']]);
            }
            Database::update('offline_tickets', ['status' => 'void', 'paper_ticket_no' => $vref,
                'note' => mb_substr(trim('VOID: ' . $reason . ' · ' . (string) ($t['note'] ?? '')), 0, 255)], 'id = :i', ['i' => $id]);
            Logger::audit('agent.offline_ticket_void', 'admin', (string) $agent, ['paper' => $no, 'amount' => (float) $t['amount']], ['status' => 'void'], $reason);
            return $no;
        });
    }

    /**
     * Paper tickets recorded by (or for) one agent. Pass 0 for every agent.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function offlineTickets(int $agentId = 0, int $limit = 50): array
    {
        $limit  = max(1, min(500, $limit));
        $where  = '1 = 1';
        $params = [];

        if ($agentId > 0) {
            $where           = 'o.agent_admin_id = :a';
            $params['a']     = $agentId;
        }

        try {
            return Database::fetchAll(
                "SELECT o.*, r.from_city, r.to_city, a.full_name AS agent_name, b.pnr
                   FROM offline_tickets o
                   LEFT JOIN routes   r ON r.id = o.route_id
                   LEFT JOIN admins   a ON a.id = o.agent_admin_id
                   LEFT JOIN bookings b ON b.id = o.booking_id
                  WHERE $where
                  ORDER BY o.id DESC
                  LIMIT " . $limit,
                $params
            );
        } catch (Throwable $e) {
            return [];
        }
    }
}
