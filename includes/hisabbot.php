<?php
/**
 * =====================================================================
 *  includes/hisabbot.php — "हिसाब-किताब सहायक · Accounts help" (hb1, owner 4 Dec 2026).
 *
 *  Owner (4 Dec 2026): a bot that helps with the hisab "like before" - staff and agents ask a plain
 *  question ("आज कति बिक्री?", "मेरो commission कति?", "cash कति बुझाउनु पर्छ?", "कुन ticket due छ?")
 *  and get the answer in big, simple words.
 *
 *  NOT a second set of books. Every figure is read from the code the office already trusts:
 *    sales       SellerDay::figures()  (one person's day = CounterBook's rules: नगद = cash + cod,
 *                अनलाइन, ड्यू बाँकी, today's commission) - the office: CounterBook::day() totals,
 *                desk by desk (the 21:30 all-desk report's numbers)
 *    commission  AgentWallet::balances() + summary() (agent_ledger: what the company owes them)
 *    cash        AgentWallet::balances()['cash'] (what they still owe the office) + today's drawer
 *                from SellerDay - kept apart, never added to commission
 *    due         the same "ड्यू बाँकी" rule as SellerDay: a sold ticket whose LATEST payment is still
 *                cod_pending (to collect at boarding), listed by PNR
 *    form        the cc1 counter form / ops2 day account for today (counter_forms, counter_day_close)
 *                - the office: DayAccount::missing(), the same list the 21:00 reminder uses
 *
 *  WHO SEES WHAT: the person's OWN figures only (their admins.id, their own desk line). Nobody can
 *  pass another person's id - there is no such argument. The office (HomeBoard::isOffice(), i.e.
 *  dashboard.view, and never an agent / counter login) sees everyone's.
 *
 *  READ-ONLY: only SELECTs. Never writes a booking, a payment, a ledger row or a form, never sends a
 *  message, never calls a model. Switch hisab_bot_on (default OFF).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/counterdesk.php';
require_once __DIR__ . '/counterbook.php';
require_once __DIR__ . '/sellerday.php';
require_once __DIR__ . '/agentwallet.php';

final class HisabBot
{
    /** The big buttons, in order: intent => [icon, Nepali question, English]. */
    public const BUTTONS = [
        'sales'      => ['📊', 'आज कति बिक्री?', 'Today\'s sales'],
        'commission' => ['💰', 'मेरो कमिसन कति?', 'My commission'],
        'cash'       => ['💵', 'क्यास कति बुझाउनु पर्छ?', 'Cash to hand over'],
        'due'        => ['⏳', 'कुन टिकट ड्यू छ?', 'Tickets still due'],
        'form'       => ['🧾', 'आजको हिसाब फारम', 'Today\'s account form'],
    ];

    /** The office's wording on the same buttons (they read everyone's). */
    private const OFFICE_Q = [
        'sales'      => ['आज सबैको बिक्री', 'All sales today'],
        'commission' => ['एजेन्टको कमिसन बाँकी', 'Commission owed to agents'],
        'cash'       => ['कसले क्यास बुझाउन बाँकी?', 'Who still owes cash'],
        'due'        => ['ड्यू टिकट सबै', 'All tickets still due'],
        'form'       => ['हिसाब नबुझाएका काउन्टर', 'Counters not filed yet'],
    ];

    /** Words that pick the question - checked in this order (commission before cash, due before sales). */
    private const WORDS = [
        'commission' => ['commission', 'comission', 'commision', 'kamisan', 'komisan', 'kamishan', 'कमिसन', 'कमिशन', 'कमीशन', 'कमिसन', 'कमाइ', 'kamai', 'earning'],
        'due'        => ['due', 'ड्यू', 'डियु', 'udhar', 'udharo', 'उधार', 'उधारो', 'baki ticket', 'बाँकी टिकट', 'pay at boarding'],
        'form'       => ['form', 'फारम', 'फर्म', 'day close', 'filed', 'भरें', 'bhare', 'bhareko', 'भरेको'],
        'cash'       => ['cash', 'क्यास', 'कयास', 'नगद', 'nagad', 'paisa', 'पैसा', 'बुझाउ', 'bujhau', 'bujhaunu', 'handover', 'jamma', 'जम्मा', 'drawer', 'galla', 'गल्ला'],
        'sales'      => ['bikri', 'बिक्री', 'बिक्रि', 'sale', 'sales', 'sold', 'becheko', 'बेचेको', 'ticket', 'टिकट', 'hisab', 'हिसाब', 'kati', 'कति', 'aaja', 'आज', 'today'],
    ];

    private const YESTERDAY = ['hijo', 'हिजो', 'yesterday', 'hijoko', 'हिजोको'];

    /** How many rows a list shows (the rest is "+N more" with a link). */
    private const LIST_MAX = 12;

    public static function on(): bool
    {
        return Settings::getBool('hisab_bot_on', false);
    }

    /**
     * Who is asking and what they may see. $office comes from the caller (HomeBoard::isOffice());
     * an agent or a counter login is never the office here, whatever its permissions say.
     *
     * @param array<string,mixed> $admin Auth::admin() (or an admins row)
     * @return array{id:int, name:string, role:string, office:bool, desk:string, deskName:string, key:string}
     */
    public static function who(array $admin, bool $office): array
    {
        $id   = (int) ($admin['id'] ?? 0);
        $role = (string) ($admin['role'] ?? '');
        $desk = ['code' => '', 'name' => ''];
        if ($id > 0) {
            try {
                $desk = CounterDesk::forAdmin($id) + $desk;
            } catch (Throwable $e) {
            }
        }
        $code = (string) $desk['code'];
        return [
            'id'       => $id,
            'name'     => trim((string) ($admin['full_name'] ?? ($admin['username'] ?? ''))),
            'role'     => $role,
            'office'   => $office && $id > 0 && !in_array($role, ['agent', 'counter'], true),
            'desk'     => $code,
            'deskName' => (string) ($desk['name'] ?? ''),
            'key'      => $code !== '' ? $code : ($id > 0 ? 'AG:' . $id : ''),   // the person's line in CounterBook / counter_forms
        ];
    }

    /**
     * Read a plain question: which answer, and for which day ("हिजो" = yesterday).
     *
     * @return array{intent:string, day:string}
     */
    public static function intent(string $q): array
    {
        $t   = mb_strtolower(trim((string) preg_replace('/[\s?!।.,]+/u', ' ', $q)));
        $day = todayISO();
        foreach (self::YESTERDAY as $w) {
            if ($t !== '' && str_contains($t, $w)) {
                $day = addDaysISO($day, -1);
                break;
            }
        }
        if (isset(self::BUTTONS[$t])) {
            return ['intent' => $t, 'day' => $day];   // a button sends its own key
        }
        foreach (self::WORDS as $intent => $words) {
            foreach ($words as $w) {
                if ($t !== '' && str_contains($t, $w)) {
                    return ['intent' => $intent, 'day' => $day];
                }
            }
        }
        return ['intent' => 'help', 'day' => $day];
    }

    /** The question as typed -> the answer. @return array<string,mixed> */
    public static function ask(string $q, array $who): array
    {
        $i = self::intent($q);
        return self::answer($i['intent'], $who, $i['day']);
    }

    /** The question as the button reads it, for this person. @return array{0:string,1:string,2:string} */
    public static function question(string $intent, array $who): array
    {
        $b = self::BUTTONS[$intent] ?? ['❓', 'सहायता', 'Help'];
        if (!empty($who['office']) && isset(self::OFFICE_Q[$intent])) {
            return [$b[0], self::OFFICE_Q[$intent][0], self::OFFICE_Q[$intent][1]];
        }
        return $b;
    }

    /**
     * One answer. Shape (the home panel and text() both read it):
     *   ok, intent, day, scope (self|all), title, rows [{ne,en,v,tone}], list [{a,b,v}], listHead,
     *   more (rows not shown), note, link {href,label}
     *
     * @param array<string,mixed> $who self::who()
     * @return array<string,mixed>
     */
    public static function answer(string $intent, array $who, ?string $day = null): array
    {
        $day = ($day !== null && Security::isValidDate($day)) ? $day : todayISO();
        $out = ['ok' => true, 'intent' => $intent, 'day' => $day, 'scope' => !empty($who['office']) ? 'all' : 'self',
                'title' => '', 'rows' => [], 'list' => [], 'listHead' => '', 'more' => 0, 'note' => '', 'link' => null];
        if ((int) ($who['id'] ?? 0) <= 0) {
            return ['ok' => false, 'note' => 'पहिले लगइन गर्नुहोस् · Please sign in first.'] + $out;
        }
        try {
            $out = match ($intent) {
                'sales'      => self::sales($who, $day, $out),
                'commission' => self::commission($who, $day, $out),
                'cash'       => self::cash($who, $day, $out),
                'due'        => self::due($who, $day, $out),
                'form'       => self::form($who, $day, $out),
                default      => self::help($who, $out),
            };
        } catch (Throwable $e) {
            Logger::warning('HisabBot ' . $intent . ' failed: ' . $e->getMessage(), ['admin' => (int) $who['id']], 'reports');
            $out['ok']   = false;
            $out['rows'] = [];
            $out['list'] = [];
            $out['note'] = 'अहिले हिसाब पढ्न सकिएन — केही बेरपछि फेरि थिच्नुहोस् · Could not read the books just now, try again shortly.';
        }
        return $out;
    }

    /* =================================================================
     *  The answers
     * ================================================================= */

    private static function sales(array $who, string $day, array $out): array
    {
        $out['title'] = self::dayWord($day) . 'को बिक्री · ' . self::dayWordEn($day) . '\'s sales';
        if ($who['office']) {
            $book = CounterBook::day($day);
            $t    = $book['totals'];
            $out['rows'] = [
                self::row('टिकट', 'Tickets', (string) (int) ($t['tickets'] ?? 0), 'big'),
                self::row('जम्मा बिक्री', 'Total sold', inr((float) ($t['inr'] ?? 0)), 'big'),
                self::row('नगद', 'Cash', inr((float) ($t['cash'] ?? 0))),
                self::row('अनलाइन', 'Online', inr((float) ($t['online'] ?? 0))),
                self::row('ड्यू बाँकी', 'Still due', inr((float) ($t['pending'] ?? 0)), (float) ($t['pending'] ?? 0) > 0 ? 'warn' : ''),
                self::row('कमिसन', 'Commission', inr((float) ($t['commission'] ?? 0))),
            ];
            $rows = array_values(array_filter($book['rows'], static fn(array $r): bool => (int) ($r['tickets'] ?? 0) > 0 || (float) ($r['cash'] ?? 0) > 0));
            usort($rows, static fn(array $a, array $b): int => ((float) $b['inr'] <=> (float) $a['inr']));
            $out['listHead'] = 'काउन्टर / एजेन्ट अनुसार · By counter / agent';
            foreach ($rows as $r) {
                $out['list'][] = ['a' => self::lineLabel((string) $r['key']), 'b' => 'टिकट ' . (int) $r['tickets'] . ' · नगद ' . inr((float) $r['cash']),
                                  'v' => inr((float) $r['inr'])];
            }
            $out['link'] = ['href' => '/admin/counters.php', 'label' => 'काउन्टर हिसाब खोल्ने · Open Counters'];
            return self::cut($out);
        }
        $f = SellerDay::figures((int) $who['id'], $day);
        $out['rows'] = [
            self::row('टिकट', 'Tickets', (string) (int) $f['tickets'] . ((int) $f['seats'] > 0 ? ' (सिट ' . (int) $f['seats'] . ')' : ''), 'big'),
            self::row('जम्मा बिक्री', 'Total sold', SellerDay::money((float) $f['inr'], $f), 'big'),
            self::row('नगद', 'Cash', SellerDay::cashMoney($f)),
            self::row('अनलाइन', 'Online', SellerDay::money((float) $f['online'], $f)),
            self::row('ड्यू बाँकी', 'Still due', SellerDay::money((float) $f['pending'], $f) . ((int) $f['pendingN'] > 0 ? ' (' . (int) $f['pendingN'] . ' टिकट)' : ''),
                (float) $f['pending'] > 0 ? 'warn' : ''),
        ];
        if ((float) $f['commission'] != 0.0) {
            $out['rows'][] = self::row('आजको कमिसन', 'Commission today', SellerDay::money((float) $f['commission'], $f), 'good');
        }
        if ((int) $f['tickets'] === 0) {
            $out['note'] = self::dayWord($day) . ' तपाईंको नाममा टिकट छैन · No tickets in your name ' . strtolower(self::dayWordEn($day)) . '.';
        }
        $out['link'] = ['href' => '/admin/bookings.php?from=' . $day . '&to=' . $day, 'label' => 'टिकटहरू हेर्ने · See the tickets'];
        return $out;
    }

    private static function commission(array $who, string $day, array $out): array
    {
        if ($who['office']) {
            $out['title'] = 'एजेन्टलाई दिन बाँकी कमिसन · Commission owed to agents';
            $all   = self::ledgerByAgent('commission');
            $total = array_sum(array_column($all, 'bal'));
            $out['rows'] = [
                self::row('जम्मा दिन बाँकी', 'Total owed', inr($total), 'big'),
                self::row('एजेन्ट संख्या', 'Agents', (string) count($all)),
            ];
            $out['listHead'] = 'धेरै बाँकी भएका · Largest first';
            foreach ($all as $r) {
                $out['list'][] = ['a' => $r['name'], 'b' => $r['code'], 'v' => inr($r['bal'])];
            }
            $out['link'] = ['href' => '/admin/agent-payouts.php', 'label' => 'कमिसन भुक्तानी पेज · Payouts page'];
            return self::cut($out);
        }
        $out['title'] = 'मेरो कमिसन · My commission';
        $bal = AgentWallet::balances((int) $who['id']) + ['commission' => 0.0, 'cash' => 0.0];
        $sum = AgentWallet::summary((int) $who['id']);
        $f   = SellerDay::figures((int) $who['id'], $day);
        $out['rows'] = [
            self::row('कम्पनीले दिन बाँकी', 'Company owes you', inr((float) $bal['commission']), 'big good'),
            self::row(self::dayWord($day) . 'को कमिसन', 'Earned ' . strtolower(self::dayWordEn($day)), inr((float) $f['commission'])),
            self::row('यो महिना', 'This month', inr((float) ($sum['earnedMonth'] ?? 0))),
            self::row('पाइसकेको', 'Already paid', inr((float) ($sum['paidOut'] ?? 0))),
        ];
        $out['note'] = 'कमिसन र क्यास छुट्टाछुट्टै हुन्छ — क्यास हेर्न "💵" थिच्नुहोस् · Commission and cash are kept apart.';
        $out['link'] = self::statementLink($who);
        return $out;
    }

    private static function cash(array $who, string $day, array $out): array
    {
        if ($who['office']) {
            $out['title'] = 'कसले क्यास बुझाउन बाँकी · Who still owes cash';
            $all   = self::ledgerByAgent('cash');
            $total = array_sum(array_column($all, 'bal'));
            $t     = CounterBook::day($day)['totals'];
            $out['rows'] = [
                self::row('एजेन्टले बुझाउन बाँकी', 'Agents owe the office', inr($total), $total > 0 ? 'big warn' : 'big'),
                self::row(self::dayWord($day) . 'को नगद (सबै काउन्टर)', 'Cash taken ' . strtolower(self::dayWordEn($day)) . ' (all)', inr((float) ($t['cash'] ?? 0))),
            ];
            $out['listHead'] = 'धेरै बाँकी भएका · Largest first';
            foreach ($all as $r) {
                $out['list'][] = ['a' => $r['name'], 'b' => $r['code'], 'v' => inr($r['bal'])];
            }
            $out['link'] = ['href' => '/admin/cash-book.php', 'label' => 'क्यास बुक खोल्ने · Open Cash book'];
            return self::cut($out);
        }
        $out['title'] = 'क्यास कति बुझाउनु पर्छ? · Cash to hand over';
        $bal = AgentWallet::balances((int) $who['id']) + ['commission' => 0.0, 'cash' => 0.0];
        $f   = SellerDay::figures((int) $who['id'], $day);
        $owe = (float) $bal['cash'];
        $out['rows'] = [
            self::row('कार्यालयलाई बुझाउन बाँकी', 'You owe the office', inr(max(0.0, $owe)), $owe > 0 ? 'big warn' : 'big good'),
            self::row(self::dayWord($day) . ' लिएको नगद', 'Cash you took ' . strtolower(self::dayWordEn($day)), SellerDay::cashMoney($f)),
        ];
        if ($owe < 0) {
            $out['rows'][] = self::row('बढी बुझाएको', 'Handed over extra', inr(-$owe), 'good');
        }
        /* the agent Home card's figure (AgentWallet::netPosition, cash - commission), so the two never look different */
        if ((float) $bal['commission'] != 0.0) {
            $net = (float) AgentWallet::netPosition((int) $who['id'])['net'];
            $out['rows'][] = $net >= 0
                ? self::row('कमिसन घटाएर बुझाउने', 'After your commission, you owe', inr($net))
                : self::row('कमिसन घटाएर पाउने', 'After your commission, office owes you', inr(-$net), 'good');
        }
        $out['note'] = $owe > 0
            ? 'यो रकम कार्यालय / हेड अफिसमा बुझाउनुहोस्; बुझाएपछि कार्यालयले चढाउँछ · Hand this to the office; the office enters it.'
            : 'कार्यालयलाई बुझाउन बाँकी छैन · Nothing owed to the office.';
        if ((string) $who['desk'] !== '') {
            $out['note'] .= ' काउन्टरको दिनको नगद "🧾 हिसाब फारम" मा भर्नुहोस् · Enter the counter\'s day cash in the form.';
        }
        $out['link'] = self::statementLink($who);
        return $out;
    }

    private static function due(array $who, string $day, array $out): array
    {
        $out['title'] = $who['office'] ? 'ड्यू टिकट (सबै) · Tickets still due (all)' : 'मेरो ड्यू टिकट · My tickets still due';
        $since  = addDaysISO(todayISO(), -30);
        $params = ['s' => $since];
        $mine   = '';
        if (!$who['office']) {
            $mine = ' AND ' . SellerDay::cutBy() . ' = :a';
            $params['a'] = (int) $who['id'];
        }
        /* SellerDay's "ड्यू बाँकी": a sold ticket whose LATEST payment is still cod_pending */
        $where = "b.status IN ('confirmed','completed')
                  AND (SELECT p2.status FROM payments p2 WHERE p2.booking_id = b.id ORDER BY p2.id DESC LIMIT 1) = 'cod_pending'
                  AND (l.travel_date IS NULL OR l.travel_date >= :s)" . $mine;
        require_once __DIR__ . '/advancepay.php';
        $due = AdvancePay::dueSql('b');   // app1226: less an advance already in
        $tot = Database::fetch(
            "SELECT COUNT(*) AS n, COALESCE(SUM($due), 0) AS amt
               FROM bookings b
               LEFT JOIN booking_legs l ON l.booking_id = b.id AND l.leg_type = 'outbound'
              WHERE $where", $params) ?? [];
        $rows = Database::fetchAll(
            "SELECT b.pnr, $due AS total_amount, l.travel_date,
                    (SELECT bp.full_name FROM booking_passengers bp WHERE bp.booking_id = b.id ORDER BY bp.id LIMIT 1) AS pax,
                    (SELECT COUNT(*) FROM booking_passengers bp WHERE bp.booking_id = b.id) AS pax_n,
                    a.full_name AS seller
               FROM bookings b
               LEFT JOIN booking_legs l ON l.booking_id = b.id AND l.leg_type = 'outbound'
               LEFT JOIN admins a ON a.id = b.sold_by_admin_id
              WHERE $where
              ORDER BY l.travel_date IS NULL, l.travel_date, b.id
              LIMIT " . (self::LIST_MAX + 1), $params);
        $n = (int) ($tot['n'] ?? 0);
        $out['rows'] = [
            self::row('ड्यू टिकट', 'Tickets due', (string) $n, $n > 0 ? 'big warn' : 'big good'),
            self::row('उठाउन बाँकी रकम', 'Money to collect', inr((float) ($tot['amt'] ?? 0)), $n > 0 ? 'big warn' : 'big'),
        ];
        $out['listHead'] = 'यात्रा मिति अनुसार · By travel date';
        foreach ($rows as $r) {
            $pax = trim((string) ($r['pax'] ?? ''));
            $b   = ($r['travel_date'] ? formatDate((string) $r['travel_date'], 'j M') : '—') . ($pax !== '' ? ' · ' . $pax . ((int) $r['pax_n'] > 1 ? ' +' . ((int) $r['pax_n'] - 1) : '') : '')
                 . ($who['office'] && trim((string) ($r['seller'] ?? '')) !== '' ? ' · बेच्ने: ' . trim((string) $r['seller']) : '');
            $out['list'][] = ['a' => (string) $r['pnr'], 'b' => $b, 'v' => inr((float) $r['total_amount']),
                              'href' => '/admin/booking-view.php?pnr=' . rawurlencode((string) $r['pnr'])];
        }
        $out['more'] = max(0, $n - self::LIST_MAX);
        $out['note'] = $n > 0
            ? 'चढ्दा (बोर्डिङमा) पैसा लिनुहोस्; लिएपछि टिकट खोलेर "पैसा लियो" गर्नुहोस् · Collect at boarding, then mark it paid on the ticket.'
            : 'कुनै टिकट ड्यू छैन 👍 · No tickets due.';
        $out['link'] = ['href' => '/admin/bookings.php', 'label' => 'टिकट सूची खोल्ने · Open bookings'];
        return self::cut($out);
    }

    private static function form(array $who, string $day, array $out): array
    {
        if ($who['office']) {
            require_once __DIR__ . '/dayaccount.php';
            $out['title'] = self::dayWord($day) . 'को हिसाब नबुझाएका · Not filed ' . strtolower(self::dayWordEn($day));
            $miss = DayAccount::missing($day);
            $out['rows'] = [self::row('बाँकी काउन्टर / एजेन्ट', 'Not filed yet', (string) count($miss), $miss !== [] ? 'big warn' : 'big good')];
            $out['listHead'] = 'बिक्री भएको तर फारम / दिनको हिसाब छैन · Sold, but no form / day account';
            foreach ($miss as $r) {
                $out['list'][] = ['a' => (string) $r['label'], 'b' => 'टिकट ' . (int) $r['tickets'] . ($r['returned'] !== null ? ' · ↩️ फर्काएको' : ''),
                                  'v' => 'नगद ' . inr((float) $r['cash'])];
            }
            $out['note'] = $miss === [] ? 'सबैले हिसाब बुझाए 👍 · Everyone has filed.' : '';
            $out['link'] = ['href' => '/admin/counter-form.php?day=' . $day, 'label' => 'काउन्टर फारम खोल्ने · Open counter forms'];
            return self::cut($out);
        }
        $key = (string) $who['key'];
        $out['title'] = self::dayWord($day) . 'को हिसाब फारम · ' . self::dayWordEn($day) . '\'s account form';
        $f = ['n' => 0, 'cash' => 0.0, 'handover' => 0.0, 'cash_left' => 0.0];
        try {
            $f = Database::fetch(
                'SELECT COUNT(*) AS n, COALESCE(SUM(cash), 0) AS cash, COALESCE(SUM(handover), 0) AS handover, COALESCE(SUM(cash_left), 0) AS cash_left
                   FROM counter_forms WHERE form_date = :d AND desk_key = :k AND deleted_at IS NULL',
                ['d' => $day, 'k' => $key]) ?? $f;
        } catch (Throwable $e) {
            // the cc1 table is not installed here: no form
        }
        $close = null;
        try {
            $close = Database::fetch('SELECT status, return_reason FROM counter_day_close WHERE business_date = :d AND desk_key = :k LIMIT 1',
                ['d' => $day, 'k' => $key]);
        } catch (Throwable $e) {
        }
        $line = CounterBook::line($day, $key);
        $cur  = (string) ($line['currency'] ?? 'INR');
        $sys  = $cur === 'INR' ? inr((float) ($line['cash'] ?? 0)) : CounterDesk::format((float) round((float) ($line['cashLocal'] ?? 0)), $cur);
        $filed = (int) ($f['n'] ?? 0) > 0 || ($close !== null && (string) $close['status'] !== 'returned');
        $out['rows'][] = self::row('फारम', 'Form', $filed ? '✅ बुझायो · Filed' : '⏳ बाँकी · Not filed', $filed ? 'big good' : 'big warn');
        $out['rows'][] = self::row('सिस्टमको नगद', 'Cash in the system', $sys);
        if ((int) ($f['n'] ?? 0) > 0) {
            $money = static fn(float $v): string => $cur === 'INR' ? inr($v) : CounterDesk::format((float) round($v), $cur);
            $out['rows'][] = self::row('फारमको नगद', 'Cash on the form', $money((float) $f['cash']));
            $out['rows'][] = self::row('बुझाएको', 'Handed over', $money((float) $f['handover']));
            $out['rows'][] = self::row('हातमा बाँकी', 'Cash left with you', $money((float) $f['cash_left']), (float) $f['cash_left'] > 0 ? 'warn' : '');
        }
        if ($close !== null && (string) $close['status'] === 'returned') {
            $out['note'] = '↩️ हेड अफिसले फर्काएको: ' . trim((string) ($close['return_reason'] ?? '')) . ' — फेरि भर्नुहोस् · Returned by the head office, please fill it again.';
        } elseif (!$filed) {
            $out['note'] = (int) ($line['tickets'] ?? 0) > 0 || (float) ($line['cash'] ?? 0) > 0
                ? 'आज बिक्री भयो — बेलुका हिसाब फारम भर्नुहोस् · You sold today, fill the form this evening.'
                : 'आज बिक्री छैन · Nothing sold today.';
        }
        $out['link'] = ['href' => '/admin/counter-form.php?day=' . $day, 'label' => 'हिसाब फारम भर्ने · Fill the form'];
        return $out;
    }

    private static function help(array $who, array $out): array
    {
        $out['ok']    = false;
        $out['title'] = 'के सोध्ने? · What to ask';
        $out['note']  = 'तलको ठूलो बटन थिच्नुहोस्, वा यस्तो लेख्नुहोस्: "आज कति बिक्री?", "मेरो कमिसन कति?", "क्यास कति बुझाउनु पर्छ?", "कुन टिकट ड्यू छ?", "हिजोको बिक्री" · '
                      . 'Tap a big button, or type e.g. "today sales", "my commission", "cash to hand over", "due tickets".';
        return $out;
    }

    /* =================================================================
     *  Small helpers
     * ================================================================= */

    /**
     * Every agent's balance on one account, largest first (> 0 only). Office only.
     *
     * @return list<array{id:int, name:string, code:string, bal:float}>
     */
    private static function ledgerByAgent(string $account): array
    {
        $out = [];
        foreach (Database::fetchAll(
            "SELECT l.agent_admin_id AS id, COALESCE(SUM(l.amount), 0) AS bal, a.full_name, a.username
               FROM agent_ledger l
               LEFT JOIN admins a ON a.id = l.agent_admin_id
              WHERE l.account = :acc
              GROUP BY l.agent_admin_id, a.full_name, a.username
             HAVING bal > 0.004
              ORDER BY bal DESC", ['acc' => $account]) as $r) {
            $name = trim((string) ($r['full_name'] ?? '')) ?: trim((string) ($r['username'] ?? '')) ?: ('#' . (int) $r['id']);
            $code = '';
            try {
                $code = AgentWallet::agentCodeLabel((int) $r['id']);
            } catch (Throwable $e) {
            }
            $out[] = ['id' => (int) $r['id'], 'name' => $name, 'code' => $code, 'bal' => round((float) $r['bal'], 2)];
        }
        return $out;
    }

    /** An agent's own statement (agent-statement.php reads only their own); anyone else: the day's form. */
    private static function statementLink(array $who): array
    {
        return (string) $who['role'] === 'agent'
            ? ['href' => '/admin/agent-statement.php', 'label' => 'पूरा हिसाब (स्टेटमेन्ट) · Full statement']
            : ['href' => '/admin/counter-form.php', 'label' => 'हिसाब फारम खोल्ने · Open the account form'];
    }

    private static function lineLabel(string $key): string
    {
        try {
            require_once __DIR__ . '/branchcash.php';
            return BranchCash::label($key);
        } catch (Throwable $e) {
            return $key === '' ? 'अनलाइन · Online' : $key;
        }
    }

    /** @return array{ne:string,en:string,v:string,tone:string} */
    private static function row(string $ne, string $en, string $v, string $tone = ''): array
    {
        return ['ne' => $ne, 'en' => $en, 'v' => $v, 'tone' => $tone];
    }

    /** Keep the list short; the rest is counted in 'more'. */
    private static function cut(array $out): array
    {
        if (count($out['list']) > self::LIST_MAX) {
            $out['more'] = max((int) $out['more'], count($out['list']) - self::LIST_MAX);
            $out['list'] = array_slice($out['list'], 0, self::LIST_MAX);
        }
        return $out;
    }

    private static function dayWord(string $day): string
    {
        return $day === todayISO() ? 'आज' : ($day === addDaysISO(todayISO(), -1) ? 'हिजो' : formatDate($day, 'j M'));
    }

    private static function dayWordEn(string $day): string
    {
        return $day === todayISO() ? 'Today' : ($day === addDaysISO(todayISO(), -1) ? 'Yesterday' : formatDate($day, 'j M'));
    }

    /** The answer as plain text (a copy / a WhatsApp line). */
    public static function text(array $a): string
    {
        $lines = [];
        if ((string) ($a['title'] ?? '') !== '') {
            $lines[] = '📒 ' . $a['title'];
        }
        foreach ((array) ($a['rows'] ?? []) as $r) {
            $lines[] = '• ' . $r['ne'] . ': ' . $r['v'];
        }
        foreach ((array) ($a['list'] ?? []) as $r) {
            $lines[] = '  - ' . $r['a'] . ($r['b'] !== '' ? ' (' . $r['b'] . ')' : '') . ': ' . $r['v'];
        }
        if ((int) ($a['more'] ?? 0) > 0) {
            $lines[] = '  … +' . (int) $a['more'];
        }
        if ((string) ($a['note'] ?? '') !== '') {
            $lines[] = $a['note'];
        }
        return implode("\n", $lines);
    }
}
