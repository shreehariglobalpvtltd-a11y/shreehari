<?php
/**
 * includes/agentearnings.php — मेरो कमाइ · an agent's earnings trend (wc1 AE1, 2 Dec 2026).
 *
 * READ-ONLY. No money logic of its own and never a ledger write. Every figure
 * repeats a rule that already exists, so the earnings page can never disagree
 * with the agent home or the statement:
 *
 *   commission   agent_ledger, account 'commission', entry_type commission +
 *                commission_void, by LEDGER date (created_at) - exactly the
 *                "earned + reversed" lines of AgentStatement::data(), which is
 *                what AgentReport::home() prints as the month's commission.
 *   desk discount  the mg20 cut taken from commission: entry_type 'adjustment'
 *                with ref 'DISCOUNT <PNR>' (AgentWallet::chargeDeskDiscount).
 *   tickets / heads / ticket value  AgentWallet::headcount() (by the day the
 *                ticket was CUT; the per-day bars use the same SQL grouped by day).
 *   target / rank  AgentTargets::progress() / rankFor() - own rank only, never
 *                another agent's figure.
 *
 * Switch: agent_earnings_on (default 0). Off = the card and the page are not shown.
 *
 * Also home to the one "whose figures may this login see" rule the wc1 agent
 * pages share (viewFor), copied from admin/agent-home.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/agentwallet.php';

final class AgentEarnings
{
    public const DAYS = 14;

    public static function enabled(): bool
    {
        return Settings::getBool('agent_earnings_on', false);
    }

    /**
     * Whose figures this login may see - the agent-home rule:
     *   an agent: always self (Auth::bookingScopeAdminId wins over ?agent=);
     *   an office user: needs commissions.view (checked by the page) and, with
     *   dashboard.view, may open a real agent with ?agent=<id>. 0 = nobody picked.
     *
     * @return array{id:int, own:bool, self:int}
     */
    public static function viewFor(array $admin, mixed $agentParam): array
    {
        $self = (int) ($admin['id'] ?? 0);
        $id   = Auth::isCounterAgent() ? $self : 0;
        $want = is_scalar($agentParam) ? (int) $agentParam : 0;
        if (!Auth::isCounterAgent() && Auth::can('dashboard.view') && $want > 0 && AgentWallet::isAgentRow($want)) {
            $id = $want;
        }
        $scope = Auth::bookingScopeAdminId();
        if ($scope !== null) {
            $id = $scope;
        }
        return ['id' => $id, 'own' => $id > 0 && $id === $self, 'self' => $self];
    }

    /** [from 00:00:00, day after $to 00:00:00] - the half-open window every reader here uses. */
    private static function window(string $from, string $to): array
    {
        return [$from . ' 00:00:00', date('Y-m-d', (int) strtotime($to . ' 12:00:00 +1 day')) . ' 00:00:00'];
    }

    /** Net commission (earned less reversed) credited between two days, by ledger date. */
    public static function commissionBetween(int $agentId, string $from, string $to): float
    {
        [$f, $t] = self::window($from, $to);
        try {
            return round((float) Database::scalar(
                "SELECT COALESCE(SUM(amount), 0) FROM agent_ledger
                  WHERE agent_admin_id = :a AND account = 'commission'
                    AND entry_type IN ('commission','commission_void')
                    AND created_at >= :f AND created_at < :t",
                ['a' => $agentId, 'f' => $f, 't' => $t], 0
            ), 2);
        } catch (Throwable $e) {
            return 0.0;
        }
    }

    /** The mg20 desk discounts taken from commission between two days (a positive figure). */
    public static function discountBetween(int $agentId, string $from, string $to): float
    {
        [$f, $t] = self::window($from, $to);
        try {
            return round(-1 * (float) Database::scalar(
                "SELECT COALESCE(SUM(amount), 0) FROM agent_ledger
                  WHERE agent_admin_id = :a AND account = 'commission' AND entry_type = 'adjustment'
                    AND ref LIKE 'DISCOUNT %' AND created_at >= :f AND created_at < :t",
                ['a' => $agentId, 'f' => $f, 't' => $t], 0
            ), 2);
        } catch (Throwable $e) {
            return 0.0;
        }
    }

    /**
     * One row per day, oldest first, every day present (zeros included):
     * date, commission (ledger rule), tickets / heads / sales (headcount rule).
     *
     * @return list<array{date:string, commission:float, tickets:int, heads:int, sales:float}>
     */
    public static function series(int $agentId, int $days = self::DAYS, ?string $today = null): array
    {
        $days  = max(1, min(62, $days));
        $today = $today ?? todayISO();
        $from  = addDaysISO($today, -($days - 1));
        [$f, $t] = self::window($from, $today);

        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $d = addDaysISO($from, $i);
            $out[$d] = ['date' => $d, 'commission' => 0.0, 'tickets' => 0, 'heads' => 0, 'sales' => 0.0];
        }
        if ($agentId <= 0) {
            return array_values($out);
        }
        try {
            foreach (Database::fetchAll(
                "SELECT DATE(created_at) AS d, COALESCE(SUM(amount), 0) AS s FROM agent_ledger
                  WHERE agent_admin_id = :a AND account = 'commission'
                    AND entry_type IN ('commission','commission_void')
                    AND created_at >= :f AND created_at < :t
                  GROUP BY DATE(created_at)",
                ['a' => $agentId, 'f' => $f, 't' => $t]
            ) as $r) {
                if (isset($out[(string) $r['d']])) {
                    $out[(string) $r['d']]['commission'] = round((float) $r['s'], 2);
                }
            }
            // the AgentWallet::headcount() SQL, grouped by the day the ticket was cut
            $seat = "GREATEST(1, COALESCE((SELECT SUM(l.seat_count) FROM booking_legs l WHERE l.booking_id = b.id AND l.leg_type = 'outbound'), 0))";
            foreach (Database::fetchAll(
                "SELECT DATE(b.created_at) AS d,
                        SUM(CASE WHEN b.status <> 'cancelled' THEN 1 ELSE 0 END) AS tickets,
                        SUM(CASE WHEN b.status <> 'cancelled' THEN $seat ELSE 0 END) AS heads,
                        SUM(CASE WHEN b.status <> 'cancelled' THEN b.total_amount ELSE 0 END) AS sales
                   FROM bookings b
                  WHERE b.sold_by_admin_id = :a AND b.created_at >= :f AND b.created_at < :t
                    AND b.status IN ('confirmed','completed','pending','cancelled')
                  GROUP BY DATE(b.created_at)",
                ['a' => $agentId, 'f' => $f, 't' => $t]
            ) as $r) {
                if (isset($out[(string) $r['d']])) {
                    $out[(string) $r['d']]['tickets'] = (int) $r['tickets'];
                    $out[(string) $r['d']]['heads']   = (int) $r['heads'];
                    $out[(string) $r['d']]['sales']   = round((float) $r['sales'], 2);
                }
            }
        } catch (Throwable $e) {
            Logger::warning('AgentEarnings::series failed: ' . $e->getMessage(), [], 'agent');
        }
        return array_values($out);
    }

    /** headcount() + the ledger commission for one span. */
    public static function span(int $agentId, string $from, string $to): array
    {
        $h = AgentWallet::headcount($agentId, $from, $to);
        return [
            'from'       => $from,
            'to'         => $to,
            'tickets'    => (int) $h['tickets'],
            'heads'      => (int) $h['heads'],
            'sales'      => (float) $h['sales'],
            'commission' => self::commissionBetween($agentId, $from, $to),
            'discount'   => self::discountBetween($agentId, $from, $to),
        ];
    }

    /** Monday of the week $day falls in (the agent-sales.php "this week" preset). */
    public static function weekStart(string $day): string
    {
        $n = (int) date('N', (int) strtotime($day . ' 12:00:00'));   // 1 = Monday
        return addDaysISO($day, -($n - 1));
    }

    /**
     * The same day-span of last month: 1st .. the same day number (or the
     * last day when last month is shorter). 31 Mar -> 1 Feb .. 28 Feb.
     *
     * @return array{0:string, 1:string}
     */
    public static function lastMonthSpan(string $day): array
    {
        $ts    = (int) strtotime(date('Y-m-01', (int) strtotime($day . ' 12:00:00')) . ' 12:00:00 -1 month');
        $first = date('Y-m-01', $ts);
        $end   = min((int) date('j', (int) strtotime($day . ' 12:00:00')), (int) date('t', $ts));
        return [$first, date('Y-m-', $ts) . str_pad((string) $end, 2, '0', STR_PAD_LEFT)];
    }

    /** Signed % change, null when last time was zero (no fake "+100%"). */
    public static function change(float $now, float $before): ?int
    {
        if (abs($before) < 0.5) {
            return null;
        }
        return (int) round(($now - $before) * 100 / abs($before));
    }

    /** Sales of this month that came in through the agent's link (no desk login booked them). */
    public static function linkBookings(int $agentId, string $from, string $to): int
    {
        if (!CounterDesk::hasColumn('bookings', 'booked_by_admin_id')) {
            return 0;
        }
        [$f, $t] = self::window($from, $to);
        try {
            return (int) Database::scalar(
                "SELECT COUNT(*) FROM bookings
                  WHERE sold_by_admin_id = :a AND booked_by_admin_id IS NULL
                    AND status IN ('confirmed','completed','pending')
                    AND created_at >= :f AND created_at < :t",
                ['a' => $agentId, 'f' => $f, 't' => $t], 0
            );
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * Everything the card and the page draw for one agent.
     *
     * @return array<string,mixed>
     */
    public static function summary(int $agentId, ?string $today = null): array
    {
        $today = $today ?? todayISO();
        $first = date('Y-m-01', (int) strtotime($today . ' 12:00:00'));
        [$lf, $lt] = self::lastMonthSpan($today);

        $series = self::series($agentId, self::DAYS, $today);
        $month  = self::span($agentId, $first, $today);
        $last   = self::span($agentId, $lf, $lt);
        $week   = self::span($agentId, self::weekStart($today), $today);
        $day    = self::span($agentId, $today, $today);

        $target = null;
        try {
            require_once __DIR__ . '/agenttargets.php';
            $p = AgentTargets::progress($agentId);
            if ((float) ($p['target']['amount'] ?? 0) > 0.009) {
                $rank   = AgentTargets::rankFor($agentId, (string) $p['month']);
                $target = [
                    'amount'   => (float) $p['target']['amount'],
                    'sales'    => (float) ($p['sales']['money'] ?? 0),
                    'pct'      => (int) $p['pct'],
                    'left'     => (float) $p['remaining'],
                    'daysLeft' => (int) $p['days_left'],
                    'perDay'   => (float) $p['per_day'],
                    'rank'     => (int) $rank['rank'],     // own place only: no gap, no other agent's money
                    'of'       => (int) $rank['of'],
                ];
            }
        } catch (Throwable $e) {
            $target = null;
        }

        $max = 0.0;
        foreach ($series as $s) {
            $max = max($max, $s['commission']);
        }
        return [
            'today'   => $day,
            'week'    => $week,
            'month'   => $month,
            'last'    => $last,
            'change'  => self::change($month['commission'], $last['commission']),
            'series'  => $series,
            'max'     => $max,
            'link'    => self::linkBookings($agentId, $first, $today),
            'target'  => $target,
            'staff'   => AgentWallet::staffCommissionOff($agentId),
        ];
    }

    /** Short Nepali weekday + day number for a bar label ("सो 1"). */
    public static function dayLabel(string $day): string
    {
        $ne = ['', 'सो', 'मं', 'बु', 'बि', 'शु', 'श', 'आ'];
        $ts = (int) strtotime($day . ' 12:00:00');
        return $ne[(int) date('N', $ts)] . ' ' . date('j', $ts);
    }

    /** "↑ 12%" / "↓ 5%" / "—" with a class for the colour. @return array{0:string,1:string} */
    public static function changeLabel(?int $pct): array
    {
        if ($pct === null) {
            return ['—', ''];
        }
        if ($pct === 0) {
            return ['= 0%', ''];
        }
        return [($pct > 0 ? '↑ ' : '↓ ') . abs($pct) . '%', $pct > 0 ? 'up' : 'down'];
    }

    /** The plain-CSS 14-day bars (no SVG, no library) - shared by the card and the page. */
    public static function barsHtml(array $series, float $max): string
    {
        $e   = static fn($v): string => Security::e((string) $v);
        $max = max(1.0, $max);
        $html = '<div class="aeb" role="img" aria-label="' . $e('पछिल्ला ' . count($series) . ' दिनको कमिसन · commission, last ' . count($series) . ' days') . '">';
        foreach ($series as $s) {
            $h = $s['commission'] > 0 ? max(4, (int) round($s['commission'] * 100 / $max)) : 0;
            $html .= '<span class="aeb-c' . ($s['commission'] < 0 ? ' neg' : '') . '" title="' . $e($s['date'] . ' · ' . inr($s['commission']) . ' · ' . $s['tickets'] . ' टिकट') . '">'
                   . '<i style="height:' . $h . '%"></i><small>' . $e(date('j', (int) strtotime($s['date'] . ' 12:00:00'))) . '</small></span>';
        }
        return $html . '</div>';
    }

    /**
     * AE3: tell each agent, in their payout chat thread, that the office decided
     * a payout request (cron/agent-payout-tell.php, every 15 min). A MESSAGE ONLY:
     * it never pays, never decides and never touches agent_ledger or the request.
     * Covers every decision path (decidePayoutRequest has many callers) because it
     * reads the table, not a hook. Exactly once per request via EventBus::claim;
     * a failed post gives the claim back so the next run tries again. The first
     * run after switching on only stamps agent_payout_tell_since - old decisions
     * are never announced. Switch agent_payout_tell_on (default 0).
     *
     * @return array<string, int|string>
     */
    public static function tellDecided(int $max = 50): array
    {
        if (!Settings::getBool('agent_payout_tell_on', false)) {
            return ['skipped' => 'off'];
        }
        require_once __DIR__ . '/staffmsg.php';
        if (!StaffMsg::available()) {
            return ['skipped' => 'office chat off'];
        }
        $since = Settings::getString('agent_payout_tell_since', '');
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $since) !== 1) {
            Settings::set('agent_payout_tell_since', date('Y-m-d H:i:s'), 'string', 'agent', false);
            return ['started' => 1];
        }
        // a short look-back keeps the scan small; the claim stops any repeat inside it
        $from = max($since, date('Y-m-d H:i:s', time() - 3 * 86400));
        $rows = Database::fetchAll(
            "SELECT id, agent_admin_id, amount, status, decided_note, decided_by, ledger_id
               FROM agent_payout_requests
              WHERE status IN ('paid','declined') AND decided_at >= :f
              ORDER BY decided_at ASC, id ASC LIMIT 300",
            ['f' => $from]
        );
        $told = 0;
        $failed = 0;
        $pages = Settings::getBool('agent_payouts_page_on', false);
        foreach ($rows as $r) {
            if ($told >= max(1, $max)) {
                break;
            }
            $key = 'payout_told:' . (int) $r['id'];
            if (!EventBus::claim($key, 'agent.payout_told')) {
                continue;
            }
            $amt  = inr((float) $r['amount']);
            $note = trim((string) ($r['decided_note'] ?? ''));
            if ((string) $r['status'] === 'paid') {
                $voucher = (int) ($r['ledger_id'] ?? 0) > 0 ? AgentWallet::voucherFor((int) $r['ledger_id']) : '';
                $text = '✅ ' . $amt . ' भुक्तानी भयो · Paid'
                      . ($voucher !== '' ? "\nभौचर · Voucher: " . $voucher : '')
                      . ($note !== '' ? "\nनोट · Note: " . $note : '');
            } else {
                $text = '❌ ' . $amt . ' को माग अस्वीकृत · Declined'
                      . ($note !== '' ? "\nकारण · Reason: " . $note : '');
            }
            if ($pages) {
                $text .= "\n💸 मेरो भुक्तानी माग · My payouts: /admin/agent-payouts.php";
            }
            try {
                $by  = (int) ($r['decided_by'] ?? 0);
                $tid = StaffMsg::ensureThread('payout', (int) $r['agent_admin_id'], null, (int) $r['id'], '', $by > 0 ? $by : null);
                StaffMsg::post($tid, $text, 'office', $by > 0 ? $by : null);
                $told++;
            } catch (Throwable $e) {
                $failed++;
                try {
                    Database::run('DELETE FROM automation_log WHERE dedupe_key = :k', ['k' => $key]);   // let the next run try again
                } catch (Throwable $ignored) {
                }
                Logger::warning('agent payout tell failed', ['request' => (int) $r['id'], 'e' => $e->getMessage()], 'agent');
            }
        }
        return ['told' => $told, 'failed' => $failed, 'seen' => count($rows)];
    }

    /** CSS for the card + page (theme tokens only, light + dark, 360 px first). */
    public static function css(): string
    {
        return '<style>'
            . '.aeb{display:flex;align-items:flex-end;gap:3px;height:96px;margin:10px 0 4px;padding:0 2px}'
            . '.aeb-c{flex:1 1 0;min-width:0;height:100%;display:flex;flex-direction:column;justify-content:flex-end;align-items:center}'
            . '.aeb-c i{display:block;width:100%;max-width:22px;border-radius:5px 5px 2px 2px;background:#0a8b4b;min-height:0}'
            . '.aeb-c.neg i{background:#c0392b}'
            . '.aeb-c small{font-size:10px;color:var(--mut);margin-top:3px;font-variant-numeric:tabular-nums}'
            . '.ae-g{display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px;margin-top:10px}'
            . '.ae-g div{background:var(--head);border:1px solid var(--line);border-radius:12px;padding:9px 10px;min-width:0}'
            . '.ae-g span{display:block;font-size:11px;font-weight:700;color:var(--mut)}'
            . '.ae-g b{display:block;font-size:16px;font-variant-numeric:tabular-nums;color:var(--ink);overflow-wrap:anywhere}'
            . '.ae-g em{display:block;font-style:normal;font-size:11.5px;color:var(--mut)}'
            . '.ae-up{color:#0a8b4b !important;font-weight:800}.ae-down{color:#c0392b !important;font-weight:800}'
            . '.ae-link{display:flex;align-items:center;justify-content:space-between;gap:8px;min-height:44px;margin-top:10px;font-weight:800;color:var(--ink);text-decoration:none}'
            . '@media(max-width:380px){.ae-g{grid-template-columns:1fr 1fr}.ae-g b{font-size:15px}}'
            . '</style>';
    }
}
