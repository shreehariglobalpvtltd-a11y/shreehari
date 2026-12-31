<?php
/**
 * =====================================================================
 *  SmartBook — ONE booking engine, many faces (15 Oct 2026, SmartBook v5 §4).
 *
 *  Every booking screen calls this: the home BookingCard (customer), the
 *  QuickBot line, Sahayak, Agent mode, Counter mode and Admin. It sits on
 *  top of the engine that has been taking money since August and adds
 *  nothing that could sell a berth twice:
 *
 *      which bus / pickup / date   QuickTicket::plan()  (cut-offs, OFF days,
 *                                   extra buses, booking window — unchanged)
 *      which berths                AutoBerth::pick()    (H1-H5 + S1-S7)
 *      what it costs               BookingService::priceFor() — the very
 *                                   function create() charges with
 *      the sale                    BookingService::create() — row locks,
 *                                   UNIQUE(schedule, seat), gender lock,
 *                                   women-only check, ticket, WhatsApp
 *
 *  What is new here:
 *    - points(direction, mode)  the boarding / drop list with visible_to
 *    - defaults(...)            smart defaults (history, location, most used)
 *    - quote(...)               the card's live summary; never writes
 *    - book(..., pay)           Cash | Online IS the booking; idempotent
 *                               (smartbook_requests.idem_key UNIQUE)
 *
 *  A customer request never carries an agent / counter / staff code (D13):
 *  the mode comes from the SESSION, never from the payload.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/autoberth.php';
require_once __DIR__ . '/quickticket.php';
require_once __DIR__ . '/boarding.php';
require_once __DIR__ . '/sitefacts.php';
require_once __DIR__ . '/normalfare.php';         // 20 Nov 2026 (nf1): the route's real normal fare
require_once __DIR__ . '/emergencycontact.php';   // 15 Nov 2026 (P7): the optional emergency contact
require_once __DIR__ . '/paxid.php';              // 25 Nov 2026 (op5): the optional passenger ID on the desk card

/** An idempotency key presented with another request / by another browser: the card makes a new key. */
final class SmartBookKeyReused extends RuntimeException
{
}

/** A quote that moved since the card showed it — the card re-renders. */
final class SmartBookChanged extends RuntimeException
{
    /** @param array<string, mixed> $quote */
    public function __construct(string $message, public readonly array $quote)
    {
        parent::__construct($message);
    }
}

/** A Cash booking missing a verification detail — the card opens that field. */
final class SmartBookVerifyNeeded extends RuntimeException
{
    public function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }
}

final class SmartBook
{
    public const MODES = ['customer', 'agent', 'counter', 'admin'];

    /**
     * pg3-01 (30 Nov 2026): why a request was marked failed (smartbook_requests.fail_code,
     * database/upgrade-2026-11-30-pg3-pay-meta.sql). Before this nothing was stored, and the
     * live table showed 29 of 74 customer submits "failed" with no way to tell a typo from an
     * outage. VALIDATION = the server refused the request with a message the card shows (the
     * customer can correct it) - reported apart, never counted as a system failure. SYSTEM =
     * our fault: the database, a time-out, an unexpected exception.
     */
    public const FAIL_VALIDATION = ['seat_taken', 'phone_invalid', 'in_progress', 'fare_changed', 'trip_closed', 'validation_other'];
    public const FAIL_SYSTEM     = ['db', 'timeout', 'exception'];

    /** Test seam: called inside book()'s guarded block, before the sale. null in production. */
    public static ?Closure $testFault = null;

    /** One of FAIL_VALIDATION / FAIL_SYSTEM for an exception that stopped a sale. */
    public static function failCode(Throwable $e): string
    {
        $msg = $e->getMessage();
        if ($e instanceof PDOException) {
            return preg_match('/lock wait timeout|timed? ?out|gone away|lost connection/i', $msg) === 1 ? 'timeout' : 'db';
        }
        if (preg_match('/\btimed out\b|timeout exceeded|maximum execution time/i', $msg) === 1) {
            return 'timeout';
        }
        if ($e instanceof SmartBookKeyReused) {
            return 'in_progress';
        }
        if (!($e instanceof RuntimeException)) {
            return 'exception';   // Error / TypeError / LogicException: never a message meant for the card
        }
        if (preg_match('/being made|बुकिङ हुँदैछ/u', $msg) === 1) {
            return 'in_progress';
        }
        if (preg_match('/pay-at-boarding seats|Cash सिट मात्र/u', $msg) === 1) {
            return 'validation_other';   // the cash cap per mobile: neither a seat nor a phone problem
        }
        if (preg_match('/just (been )?taken|not free|out of service|reserved for|no berths|not enough .*free|बिक्यो|खाली छैन/iu', $msg) === 1) {
            return 'seat_taken';
        }
        if (preg_match('/price or date changed|भाडा वा मिति/iu', $msg) === 1) {
            return 'fare_changed';
        }
        if (preg_match('/booking (is )?(closed|paused)|booking opens|open up to|no service ran|already departed|no longer available|not running|cancelled for the day|cut-?off|is closed|बुकिङ बन्द/iu', $msg) === 1) {
            return 'trip_closed';
        }
        if (preg_match('/mobile|phone|मोबाइल/iu', $msg) === 1) {
            return 'phone_invalid';
        }
        return 'validation_other';
    }

    /** Is this fail_code our fault (counts as a system failure)? */
    public static function isSystemFail(string $code): bool
    {
        return in_array($code, self::FAIL_SYSTEM, true);
    }

    /**
     * What the Online popup shows for a pending booking: amount, the UPI QR
     * (amount + PNR filled in), the UPI app link, eSewa, and any gateway
     * button - the same adapters smartpay.php uses. Nothing here confirms.
     *
     * @param array<string, mixed> $booking bookings row
     * @return array<string, mixed>
     */
    public static function payData(array $booking): array
    {
        require_once __DIR__ . '/payadapter.php';
        $due = PaymentAdapters::due($booking);
        $out = ['due' => $due, 'dueLabel' => inr($due), 'npr' => round($due * (float) SiteFacts::all()['npr']),
                'upi' => null, 'esewa' => null, 'gateways' => [],
                'seconds' => max(30, min(600, Settings::getInt('smartbook_qr_seconds', 60))),
                'holdUntil' => (string) ($booking['expires_at'] ?? '')];
        try {
            foreach (PaymentAdapters::all() as $a) {
                $d = $a->start($booking, $due);
                if (($d['kind'] ?? '') === 'qr') {
                    $out['upi']   = $d['upi'] ?? null;
                    $out['esewa'] = $d['esewa'] ?? null;
                } elseif (($d['kind'] ?? '') === 'redirect') {
                    $out['gateways'][] = ['label' => $a->label(), 'url' => (string) $d['url']];
                }
            }
        } catch (Throwable $e) {
            Logger::warning('SmartBook payData failed', ['pnr' => (string) ($booking['pnr'] ?? ''), 'e' => $e->getMessage()]);
        }
        return $out;
    }

    /** The booking mode a SESSION may use — never what the client claims. */
    public static function sessionMode(string $asked = ''): string
    {
        $admin = Auth::admin();
        if ($admin === null || !Auth::isSellingStaff()) {
            return 'customer';
        }
        $role = (string) ($admin['role'] ?? '');
        $own  = $role === 'agent' ? 'agent' : ($role === 'counter' ? 'counter' : 'admin');
        // An admin may open Agent or Counter mode (D2); nobody may go "up".
        if ($own === 'admin' && in_array($asked, ['agent', 'counter', 'admin'], true)) {
            return $asked;
        }
        return $own;
    }

    /* =================================================================
     *  Promo code (15 Nov 2026)
     * ================================================================= */

    private static ?bool $promoOn = null;

    /**
     * Is a coupon running that a passenger TYPES — active, a code (auto_apply
     * = 0; a running offer needs no field), in date, not used up? The customer
     * card shows its "Promo code छ?" link only then, so with no coupon live
     * nothing renders. Cached for the request ($fresh re-reads); false when
     * the table cannot be read.
     */
    public static function promoOn(bool $fresh = false): bool
    {
        if (self::$promoOn !== null && !$fresh) {
            return self::$promoOn;
        }
        try {
            $today = todayISO();
            self::$promoOn = (int) Database::scalar(
                'SELECT COUNT(*) FROM coupons
                  WHERE is_active = 1 AND auto_apply = 0
                    AND (valid_from  IS NULL OR valid_from  <= :d1)
                    AND (valid_until IS NULL OR valid_until >= :d2)
                    AND (usage_limit IS NULL OR used_count < usage_limit)',
                ['d1' => $today, 'd2' => $today],
                0
            ) > 0;
        } catch (Throwable $e) {
            self::$promoOn = false;
        }
        return self::$promoOn;
    }

    /**
     * The typed promo code on a customer quote. The price comes from the same
     * Fare::quote() call BookingService::priceBooking() makes for a typed code,
     * so the card's total is the total the sale charges (bookNow then sends the
     * code to create()). Applied only when valid AND cheaper than the running
     * offer the card already has — a typed code replaces that offer, it never
     * stacks on it, and a passenger is never made to pay more by typing one.
     *
     * @param array<string, mixed> $price priceFor()'s answer
     * @return array{0: array<string, mixed>, 1: array{code: string, ok: bool, amount: float, error: string}}
     */
    private static function withPromo(array $price, string $code, array $route, array $schedule, int $seatCount, string $phone): array
    {
        $res = ['code' => $code, 'ok' => false, 'amount' => 0.0, 'error' => ''];
        if (!self::promoOn()) {
            $res['error'] = 'That coupon code is not valid.';
            return [$price, $res];
        }
        require_once __DIR__ . '/couponguard.php';
        if (!CouponGuard::allow($code)) {
            $res['error'] = 'Too many promo codes tried — please wait 10 minutes. / धेरै code प्रयास भयो — १० मिनेट पर्खनुहोस्।';
            return [$price, $res];
        }
        $departTs = Fare::departTs($schedule, $route);
        $chk = Fare::couponDiscount($code, (float) $price['base'] - (float) $price['groupDiscount'], $phone, (int) $route['id'], $departTs);
        if (empty($chk['ok'])) {
            $res['error'] = (string) ($chk['error'] ?? 'That coupon code is not valid.');
            return [$price, $res];
        }
        $user  = Auth::userRecord();
        $typed = Fare::quote(
            (float) $price['base'],
            $seatCount,
            $user !== null ? (int) $user['lifetime_points'] : 0,
            0,
            $user !== null ? (int) $user['loyalty_points'] : 0,
            $code,
            $phone,
            (int) $route['id'],
            $departTs
        );
        if ((float) $typed['couponDiscount'] <= 0 || (float) $typed['total'] >= (float) $price['total']) {
            $res['error'] = 'The running offer already gives this much or more. / चलिरहेको अफर नै यति वा बढी छ।';
            return [$price, $res];
        }
        foreach (['groupDiscount', 'returnDiscount', 'couponDiscount', 'tierDiscount', 'tierName', 'pointsUsed', 'pointsValue', 'fee', 'tax', 'total'] as $k) {
            if (array_key_exists($k, $typed)) {   // 16 Nov 2026 (X1): + returnDiscount
                $price[$k] = $typed[$k];
            }
        }
        $price['couponCode'] = strtoupper($code);
        $res['ok']     = true;
        $res['amount'] = (float) $typed['couponDiscount'];
        return [$price, $res];
    }

    /* =================================================================
     *  Lists
     * ================================================================= */

    /**
     * The two runs, in the order the switch shows them.
     *
     * @return list<array{direction: string, routeId: int, from: string, to: string, depTime: string}>
     */
    public static function directions(): array
    {
        $out = [];
        foreach (QuickTicket::routes() as $r) {
            $out[] = [
                'direction' => (string) $r['direction'],
                'routeId'   => (int) $r['id'],
                'from'      => (string) $r['from_city'],
                'to'        => (string) $r['to_city'],
                'depTime'   => substr((string) ($r['dep_time'] ?? ''), 0, 5),
            ];
        }
        // 19 Nov 2026 (NP-1): a Nepal-side desk lists its own run (Rupaidiha -> Surat) first
        $first = self::deskDirection() === 'toIndia' ? 'toIndia' : 'toNepal';
        usort($out, static fn(array $a, array $b): int => ($a['direction'] === $first ? 0 : 1) <=> ($b['direction'] === $first ? 0 : 1));
        return $out;
    }

    /**
     * 19 Nov 2026 (NP-1): the run the signed-in seller's DESK opens on
     * (CounterDesk default_direction: a Nepal desk / Nepal agent branch sells
     * Nepal -> India). '' for a customer, a seller with no desk, or a desk that
     * sells both. Customers are never steered by this.
     */
    public static function deskDirection(): string
    {
        $admin = Auth::admin();
        if ($admin === null || self::sessionMode() === 'customer') {
            return '';
        }
        try {
            return CounterDesk::direction(CounterDesk::forAdmin((int) ($admin['id'] ?? 0))['code']);
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * fx1 (26 Nov 2026): the ONE run the signed-in seller's desk may sell, as
     * the sale itself decides it (BookingService::assertDeskDirection - switch
     * desk_one_way_on, the seller's desk, a Nepal desk = entity NP or money
     * NPR, the desk's default_direction). ['code' => desk, 'dir' => run] or
     * null when the seller may sell both runs (a customer, no desk, an India
     * desk, a desk with no run, the switch off).
     *
     * READS the rule, never makes it: the card uses this to open on the right
     * run and to say "this desk sells Rupaidiha -> Gujarat only" BEFORE the
     * clerk has filled the whole ticket. The sale still refuses by itself.
     *
     * @return array{code: string, dir: string}|null
     */
    private static function deskOneWayRow(): ?array
    {
        $admin = Auth::admin();
        if ($admin === null || self::sessionMode() === 'customer' || !Settings::getBool('desk_one_way_on', true)) {
            return null;
        }
        try {
            $code = CounterDesk::codeForSale((int) ($admin['id'] ?? 0));
            if ($code === null || !(CounterDesk::entity($code) === 'NP' || CounterDesk::currency($code) === 'NPR')) {
                return null;
            }
            $dir = CounterDesk::direction($code);

            return $dir === '' ? null : ['code' => $code, 'dir' => $dir];
        } catch (Throwable $e) {
            return null;
        }
    }

    /** fx1: 'toIndia' | 'toNepal' when the seller's desk sells one run only, else ''. */
    public static function deskOneWay(): string
    {
        return (string) (self::deskOneWayRow()['dir'] ?? '');
    }

    /**
     * fx1 (26 Nov 2026): the money a DESK sale of this INR total is frozen in,
     * for the card. At an NPR window the clerk collects रू at the DESK's own
     * rate (CounterDesk::rate - a pinned fx_rate, else the company peg) and
     * BookingService::deskStamp() freezes exactly round(total x that rate) on
     * the ticket; the card showed only "≈ NPR" at the company peg, which is a
     * different figure the day a desk pins its own rate.
     *
     * null for a customer, a seller with no desk and an INR desk. Display
     * only - the price, the discount and the sale are untouched.
     *
     * @return array{currency: string, rate: float, amount: float, desk: string}|null
     */
    private static function deskFx(string $mode, float $inr): ?array
    {
        if ($mode === 'customer') {
            return null;
        }
        try {
            $code = CounterDesk::codeForSale((int) (Auth::admin()['id'] ?? 0));
            if ($code === null) {
                return null;
            }
            $fx = CounterDesk::convert($inr, $code);
            if ($fx['currency'] === 'INR') {
                return null;
            }

            return ['currency' => (string) $fx['currency'], 'rate' => (float) $fx['rate'], 'amount' => (float) $fx['amount'], 'desk' => $code];
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * fx1: the NPR a made sale carries, read from the booking row (fx_currency,
     * fx_rate, fx_total) - the figure on the ticket, never today's rate. null
     * for a customer session, an INR sale, or a database without the columns.
     *
     * @return array{currency: string, rate: float, amount: float}|null
     */
    private static function bookingFx(int $bookingId): ?array
    {
        if ($bookingId <= 0 || self::sessionMode() === 'customer') {
            return null;
        }
        try {
            if (!CounterDesk::hasColumn('bookings', 'fx_total') || !CounterDesk::hasColumn('bookings', 'fx_currency') || !CounterDesk::hasColumn('bookings', 'fx_rate')) {
                return null;
            }
            $r = Database::fetch('SELECT fx_currency, fx_rate, fx_total FROM bookings WHERE id = :id', ['id' => $bookingId]);
            if ($r === null || strtoupper((string) ($r['fx_currency'] ?? '')) !== 'NPR' || (float) ($r['fx_total'] ?? 0) <= 0) {
                return null;
            }

            return ['currency' => 'NPR', 'rate' => (float) $r['fx_rate'], 'amount' => (float) $r['fx_total']];
        } catch (Throwable $e) {
            return null;
        }
    }

    private static ?bool $hasVisibleTo = null;

    private static function hasVisibleTo(): bool
    {
        if (self::$hasVisibleTo === null) {
            try {
                self::$hasVisibleTo = (bool) Database::scalar(
                    "SELECT COUNT(*) FROM information_schema.columns
                      WHERE table_schema = DATABASE() AND table_name = 'route_stops' AND column_name = 'visible_to'"
                );
            } catch (Throwable $e) {
                self::$hasVisibleTo = false;
            }
        }
        return self::$hasVisibleTo;
    }

    /**
     * The points the passenger chooses for a direction: pickups going to
     * Nepal, drops coming back. Only stops switched ON and visible to the
     * mode (D10: Rajkot is visible to every mode like any other stop).
     *
     * @return array{type: string, routeId: int, fixed: string, list: list<array<string, mixed>>}
     */
    public static function points(string $direction, string $mode = 'customer'): array
    {
        $route = null;
        foreach (self::directions() as $d) {
            if ($d['direction'] === $direction) {
                $route = $d;
                break;
            }
        }
        if ($route === null) {
            return ['type' => 'boarding', 'routeId' => 0, 'fixed' => '', 'list' => []];
        }
        $type    = $direction === 'toIndia' ? 'drop' : 'boarding';
        $visible = self::hasVisibleTo() ? ', visible_to' : '';
        $rows = Database::fetchAll(
            "SELECT stop_name, landmark, stop_time, fare, latitude, longitude{$visible}
               FROM route_stops
              WHERE route_id = :r AND stop_type = :t AND is_active = 1
           ORDER BY sort_order, id",
            ['r' => $route['routeId'], 't' => $type]
        );
        $want = $mode === 'admin' ? '' : $mode;
        $list = [];
        foreach ($rows as $r) {
            if ($want !== '' && isset($r['visible_to']) && !in_array($want, explode(',', (string) $r['visible_to']), true)) {
                continue;
            }
            $time = $r['stop_time'] !== null ? substr((string) $r['stop_time'], 0, 5) : '';
            $disp = Boarding::stopDisplay((string) $r['stop_name'] . ($time !== '' ? ' @ ' . $time : ''));
            $list[] = [
                'name'     => (string) $r['stop_name'],
                'short'    => (string) $disp['name'],
                'code'     => (string) $disp['code'],
                'landmark' => (string) ($r['landmark'] ?? ''),
                'time'     => $time,
                'fare'     => $r['fare'] !== null && (float) $r['fare'] > 0 ? (float) $r['fare'] : null,
                'lat'      => $r['latitude'] !== null ? (float) $r['latitude'] : null,
                'lng'      => $r['longitude'] !== null ? (float) $r['longitude'] : null,
            ];
        }
        // The other end of the run is fixed (Rupaidiha going back, the border going out).
        $fixed = $type === 'drop' ? (string) $route['from'] : (string) $route['to'];
        return ['type' => $type, 'routeId' => (int) $route['routeId'], 'fixed' => $fixed, 'list' => $list];
    }

    /* =================================================================
     *  Smart defaults (§8) — Default Rules (§11) are applied on top by
     *  DefaultRules::apply() once the office has saved any.
     * ================================================================= */

    /**
     * @param array<string, mixed> $in phone, lat, lng, direction (optional)
     * @return array<string, mixed> direction, point, pax, type, berth, pay + why{field: {en,hi,ne}} + history bool
     */
    public static function defaults(array $in, string $mode = 'customer'): array
    {
        $phone   = normalisePhone((string) ($in['phone'] ?? ''));
        $history = $phone !== '' && self::mayReadHistory($phone, $mode)
            ? self::history($phone, $mode === 'agent' ? (int) (Auth::admin()['id'] ?? 0) : null)
            : null;
        $why     = [];

        // Direction: opposite of the last one-way trip when it was > 7 days ago, else the same.
        $dir = in_array($in['direction'] ?? '', ['toNepal', 'toIndia'], true) ? (string) $in['direction'] : '';
        /* fx1 (26 Nov 2026): a ONE-WAY desk (the Nepal windows, desk_one_way_on)
           opens on its own run even when the browser remembers the other one - a
           Gujarat -> Nepal ticket filled at Nepalgunj was refused only at the last
           tap. Counter / Admin faces only: every sale there has a desk seller, so
           the other run can never be sold. An agent's face is left as it was (its
           Online sale has no desk seller); the quote tells it about Cash. */
        $only = in_array($mode, ['counter', 'admin'], true) ? self::deskOneWay() : '';
        if ($only !== '') {
            $dir = $only;
            $why['direction'] = $only === 'toIndia'
                ? self::why('Your desk sells Nepal → India only', 'आपका काउंटर सिर्फ नेपाल → भारत बेचता है', 'तपाईंको काउन्टरले नेपाल → भारत मात्र बेच्छ')
                : self::why('Your desk sells India → Nepal only', 'आपका काउंटर सिर्फ भारत → नेपाल बेचता है', 'तपाईंको काउन्टरले भारत → नेपाल मात्र बेच्छ');
        }
        /* 19 Nov 2026 (NP-1): the desk's own run before the phone's history - a
           Nepal counter / Nepal agent opens on Rupaidiha -> Surat. A direction
           the clerk chose still wins; customers are unchanged. */
        if ($dir === '' && $mode !== 'customer' && ($deskDir = self::deskDirection()) !== '') {
            $dir = $deskDir;
            $why['direction'] = $deskDir === 'toIndia'
                ? self::why('Your desk sells Nepal → India', 'आपका काउंटर नेपाल → भारत बेचता है', 'तपाईंको काउन्टरले नेपाल → भारत बेच्छ')
                : self::why('Your desk sells India → Nepal', 'आपका काउंटर भारत → नेपाल बेचता है', 'तपाईंको काउन्टरले भारत → नेपाल बेच्छ');
        }
        if ($dir === '' && $history !== null && $history['direction'] !== '') {
            $dir = $history['direction'];
            if ($history['daysAgo'] !== null && $history['daysAgo'] > 7) {
                $dir = $dir === 'toNepal' ? 'toIndia' : 'toNepal';
                $why['direction'] = self::why('Return trip — your last trip was ' . $history['daysAgo'] . ' days ago',
                    'वापसी — पिछली यात्रा ' . $history['daysAgo'] . ' दिन पहले', 'फर्कने यात्रा — पछिल्लो यात्रा ' . $history['daysAgo'] . ' दिन अघि');
            } else {
                $why['direction'] = self::why('Same as your last trip', 'पिछली यात्रा जैसा', 'पहिलेको यात्रा जस्तै');
            }
        }
        /* 25 Nov 2026 (wx1, owner: "Nepal bata kholda Nepal -> India rute khulos"): no server
           geo - the browser's own timezone (tz). Customer card only, after an explicit / saved
           direction and the phone's history: Asia/Kathmandu opens on Rupaidiha -> Gujarat.
           Switch: geo_direction_on (default on). An office "fixed" direction (Default Rules)
           still wins: then the timezone stays out and DefaultRules::apply() sets it as before. */
        if ($dir === '' && $mode === 'customer' && self::nepalTz((string) ($in['tz'] ?? ''))
            && Settings::getBool('geo_direction_on', true)
            && !self::officeFixedDirection()
            && in_array('toIndia', array_column(self::directions(), 'direction'), true)) {
            $dir = 'toIndia';
            $why['direction'] = self::why('नेपालबाट खोलिएको · Opened from Nepal', 'नेपाल से खोला गया · Opened from Nepal', 'नेपालबाट खोलिएको · Opened from Nepal');
        }
        /* wx1: any other known browser timezone (India or abroad) opens on India -> Nepal, so the
           most-used direction never flips an India visitor onto Rupaidiha -> Gujarat. Same gates. */
        $tzIn = trim((string) ($in['tz'] ?? ''));
        if ($dir === '' && $mode === 'customer' && $tzIn !== '' && !self::nepalTz($tzIn)
            && Settings::getBool('geo_direction_on', true)
            && !self::officeFixedDirection()
            && in_array('toNepal', array_column(self::directions(), 'direction'), true)) {
            $dir = 'toNepal';
            $why['direction'] = self::why('भारतबाट खोलिएको · Opened from India', 'भारत से खोला गया · Opened from India', 'भारतबाट खोलिएको · Opened from India');
        }
        if ($dir === '') {
            $dir = self::mostUsedDirection();
        }

        $points = self::points($dir, $mode);
        $names  = array_map(static fn(array $p): string => $p['name'], $points['list']);
        $point  = '';
        // (1) this mobile's most-used point
        if ($history !== null) {
            $want = $points['type'] === 'drop' ? $history['drop'] : $history['boarding'];
            $hit  = self::matchPoint($want, $names);
            if ($hit !== '') {
                $point = $hit;
                $why['point'] = self::why('You boarded at ' . self::short($hit) . ' before', 'पहले ' . self::short($hit) . ' से चढ़े थे', 'पहिले ' . self::short($hit) . ' बाट चढ्नुभएको');
                if ($points['type'] === 'drop') {
                    $why['point'] = self::why('You got off at ' . self::short($hit) . ' before', 'पहले ' . self::short($hit) . ' उतरे थे', 'पहिले ' . self::short($hit) . ' मा ओर्लनुभएको');
                }
            }
        }
        // (2) the nearest point to the browser's location (asked once, never blocks)
        if ($point === '' && is_numeric($in['lat'] ?? null) && is_numeric($in['lng'] ?? null)) {
            $near = self::nearest((float) $in['lat'], (float) $in['lng'], $points['list']);
            if ($near !== null) {
                $point = $near['name'];
                $why['point'] = self::why('Nearest to you (~' . $near['km'] . ' km)', 'आपके सबसे पास (~' . $near['km'] . ' km)', 'तपाईंको नजिक (~' . $near['km'] . ' km)');
            }
        }
        // (3) the most-used point for this direction (last 90 days)
        if ($point === '') {
            $mu = self::mostUsedPoint($dir, $points['type'], $names);
            if ($mu !== '') {
                $point = $mu;
                $why['point'] = self::why('Most passengers board here', 'ज़्यादातर यात्री यहीं से', 'धेरै यात्रु यहीँबाट चढ्छन्');
                if ($points['type'] === 'drop') {
                    $why['point'] = self::why('Most passengers get off here', 'ज़्यादातर यात्री यहीं उतरते', 'धेरै यात्रु यहीँ ओर्लन्छन्');
                }
            }
        }
        if ($point === '' && $names !== []) {
            $point = $names[0];
        }

        $pax = [['gender' => '', 'band' => 'adult']];
        $name = '';
        if ($history !== null && $history['pax'] !== []) {
            $pax  = $history['pax'];
            $name = $history['name'];
            $why['pax'] = self::why('Same party as last time', 'पिछली बार जैसे यात्री', 'पहिलेकै यात्रुहरू');
        }

        $out = [
            'direction' => $dir,
            'point'     => $point,
            'pointType' => $points['type'],
            'name'      => $name,
            'pax'       => $pax,
            'type'      => 'sharing',
            'cabin'     => 'single',
            'berth'     => 'any',
            'pay'       => Settings::getBool('allow_cod', true) && $mode === 'customer' ? 'cash' : 'online',
            'history'   => $history !== null,
            'why'       => $why,
        ];
        require_once __DIR__ . '/defaultrules.php';
        $ages = [];
        foreach ((array) ($in['ages'] ?? []) as $a) {
            if (is_numeric($a) && (int) $a > 0) {
                $ages[] = (int) $a;
            }
        }
        $res = DefaultRules::apply($out, ['phone' => $phone, 'history' => $history, 'mode' => $mode, 'points' => $names, 'ages' => $ages]);
        if ($only !== '') {
            /* fx1: the card hides the other run's button on this key. An office Default
               Rule that names the other run cannot win over what the sale would refuse:
               the run goes back and the pickup with it (never a pickup of the other run). */
            if ((string) ($res['direction'] ?? '') !== $only) {
                $res['direction'] = $only;
                $res['point']     = $point;
                $res['pointType'] = $points['type'];
            }
            $res['deskOnly'] = $only;
        }
        return $res;
    }

    /**
     * 13 Nov 2026 (mg13, owner: "full form ma naam, number, female / male,
     * miti jasta details automatic bhariyos — agent bhaye agent code, customer
     * bhaye kei garnu naparos"): who is this mobile? The last confirmed
     * ticket's party — name, age, gender per passenger — plus the usual
     * direction and pickup, for the two ticket forms to fill by themselves.
     *
     * Same door as defaults(): selling staff, or the number's own proven
     * owner — a typed number never shows a stranger's party to a customer.
     * An agent reads only the customers of their own sales.
     *
     * @return array{found: bool, name: string, people: list<array{name: string, age: int, gender: string, band: string}>, direction: string, boarding: string, drop: string, trips: int}
     */
    public static function who(string $phone, string $mode = 'customer'): array
    {
        $none  = ['found' => false, 'name' => '', 'people' => [], 'direction' => '', 'boarding' => '', 'drop' => '', 'trips' => 0];
        $phone = normalisePhone($phone);
        if ($phone === '' || !self::mayReadHistory($phone, $mode)) {
            return $none;
        }
        $soldBy = $mode === 'agent' ? (int) (Auth::admin()['id'] ?? 0) : ($mode === 'customer' ? null : Auth::bookingScopeAdminId());
        $h      = self::history($phone, $soldBy);
        if ($h === null) {
            return $none;
        }
        $own    = $soldBy !== null ? ' AND b.sold_by_admin_id = :sb' : '';
        $params = ['p' => $phone] + ($soldBy !== null ? ['sb' => $soldBy] : []);
        $own   .= CounterDesk::andMine('b', $params);   // own1
        $rows   = Database::fetchAll(
            "SELECT bp.full_name, bp.age, bp.gender, bp.special_need, bp.is_primary
               FROM booking_passengers bp
              WHERE bp.booking_id = (SELECT b.id FROM bookings b
                                       JOIN booking_legs l ON l.booking_id = b.id AND l.leg_type = 'outbound'
                                      WHERE b.contact_phone = :p AND b.status IN ('confirmed','completed'){$own}
                                   ORDER BY l.travel_date DESC, b.id DESC LIMIT 1)
           ORDER BY bp.is_primary DESC, bp.id LIMIT 6",
            $params
        );
        $bands  = self::paxFromRows($rows);
        $people = [];
        foreach ($rows as $i => $r) {
            $nm = trim((string) preg_replace('/\s*\(\d+\)$/', '', (string) $r['full_name']));
            // "Passenger 2" is the form's own filler, not a name worth bringing back
            if (preg_match('/^(passenger|यात्री|यात्रु)\s*\d+$/iu', $nm) === 1) {
                $nm = '';
            }
            $people[] = [
                'name'   => $nm,
                'age'    => ($r['age'] ?? null) !== null && (int) $r['age'] > 0 && (int) $r['age'] < 100 ? (int) $r['age'] : 0,
                'gender' => (string) ($bands[$i]['gender'] ?? ''),
                'band'   => (string) ($bands[$i]['band'] ?? 'adult'),
            ];
        }
        $trips = (int) Database::scalar(
            "SELECT COUNT(*) FROM bookings b WHERE b.contact_phone = :p AND b.status IN ('confirmed','completed'){$own}",
            $params, 0
        );
        return [
            'found'     => true,
            'name'      => $h['name'],
            'people'    => $people,
            'direction' => $h['direction'],
            'boarding'  => $h['boarding'],
            'drop'      => $h['drop'],
            'trips'     => $trips,
        ];
    }

    /**
     * 13 Nov 2026 (mg17, owner: "admin portal bata ticket katda discount pani
     * add garna milne"): the discount a desk typed on the fast form.
     * Admin and counter sessions; and (mg20) an AGENT's own session — on a
     * Cash sale only (api/smartbook.php refuses it on Online), never above
     * the commission that sale earns, taken from that commission.
     * Never a customer.
     *
     * @return array{0: string, 1: float}|null [flat|percent, value]
     */
    public static function deskDiscountIn(array $in, string $mode): ?array
    {
        if ($mode === 'agent') {
            require_once __DIR__ . '/agentwallet.php';
            /* 15 Nov 2026 (owner: "discount garne option harayo"): an office login selling in Agent
               mode (for a picked agent) gives a discount too - the company's, capped like Admin mode.
               An agent account with no agent code has no commission to take it from: none. */
            $who = Auth::admin();
            if ($who === null || (!AgentWallet::isAgentRow((int) $who['id']) && (string) ($who['role'] ?? '') === 'agent')) {
                return null;
            }
        } elseif (!in_array($mode, ['admin', 'counter'], true)) {
            return null;
        }
        $type = (string) ($in['discountType'] ?? '');
        $val  = is_numeric($in['discountValue'] ?? null) ? round((float) $in['discountValue'], 2) : 0.0;
        if (!in_array($type, ['flat', 'percent'], true) || $val <= 0) {
            return null;
        }
        return [$type, min($val, $type === 'percent' ? 100.0 : 1000000.0)];
    }

    /**
     * The desk discount laid on a priceFor() result — the SAME arithmetic as
     * BookingService::create(): flat or % of the base, never above
     * counter_max_discount_pct of the base nor above the payable, and never
     * stacked on the office's running offer (the passenger gets the bigger).
     * Keeping the two in step is what lets the quote's total equal the
     * ticket's total (smartbook-discount-test compares them).
     *
     * @param array<string, mixed> $price
     * @return array<string, mixed>
     */
    public static function withDeskDiscount(array $price, string $type, float $value, ?float $maxAmt = null): array
    {
        $base = (float) ($price['base'] ?? 0);
        if ($base <= 0 || $value <= 0) {
            return $price;
        }
        $raw    = $type === 'percent' ? round($base * $value / 100, 2) : round($value, 2);
        $maxPct = max(0.0, Settings::getFloat('counter_max_discount_pct', 15.0));
        $cd     = min($raw, round($base * $maxPct / 100, 2), (float) $price['total']);
        if ($maxAmt !== null) {
            $cd = min($cd, max(0.0, round($maxAmt, 2)));   // mg20: an agent's own discount stays inside their commission
        }
        /* 16 Nov 2026: the return-journey discount is automatic like the offer -
           the desk discount never stacks on (offer + return); the bigger one wins,
           exactly as BookingService::create() charges it. */
        $ret    = (float) ($price['returnDiscount'] ?? 0);
        $offer  = (float) ($price['couponDiscount'] ?? 0);
        if ($cd > 0 && $offer + $ret > 0) {
            if ($cd > $offer + $ret) {
                $price['total']          = round((float) $price['total'] + $offer + $ret - $cd, 2);
                $price['couponDiscount'] = round($cd, 2);
                $price['couponCode']     = null;
                $price['returnDiscount'] = 0.0;
                $price['deskDiscount']   = round($cd, 2);
            }
        } elseif ($cd > 0) {
            $price['couponDiscount'] = round($offer + $cd, 2);
            $price['total']          = round((float) $price['total'] - $cd, 2);
            $price['deskDiscount']   = round($cd, 2);
        }
        $price['deskCap'] = $maxPct;
        $price['deskCut'] = $raw > $cd + 0.004;   // the typed amount was more than the rule allows
        return $price;
    }

    /**
     * History may fill a card only for the number's proven owner (OTP
     * session) or for selling staff — a typed number never reveals a
     * stranger's name, party or habits.
     */
    private static function mayReadHistory(string $phone, string $mode): bool
    {
        if ($mode !== 'customer') {
            return Auth::isSellingStaff();
        }
        $me = Auth::user();
        if ($me === null || normalisePhone((string) ($me['phone'] ?? '')) !== $phone) {
            return false;
        }
        require_once __DIR__ . '/customerprofile.php';
        return CustomerProfile::verifiedUserId() === (int) ($me['id'] ?? 0);
    }

    /** @return array{name: string, direction: string, daysAgo: ?int, boarding: string, drop: string, pax: list<array{gender: string, band: string}>}|null */
    private static function history(string $phone, ?int $soldBy = null): ?array
    {
        // An agent reads only the customers of their own sales.
        $own    = $soldBy !== null ? ' AND b.sold_by_admin_id = :sb' : '';
        $params = ['p' => $phone] + ($soldBy !== null ? ['sb' => $soldBy] : []);
        $own   .= CounterDesk::andMine('b', $params);   // own1
        $b = Database::fetch(
            "SELECT b.id, l.travel_date, l.boarding_stop, l.drop_stop, r.to_city
               FROM bookings b
               JOIN booking_legs l ON l.booking_id = b.id AND l.leg_type = 'outbound'
               JOIN schedules s ON s.id = l.schedule_id
               JOIN routes r ON r.id = s.route_id
              WHERE b.contact_phone = :p AND b.status IN ('confirmed','completed'){$own}
           ORDER BY l.travel_date DESC, b.id DESC LIMIT 1",
            $params
        );
        if ($b === null) {
            return null;
        }
        $dir  = stripos((string) $b['to_city'], 'rupaidiha') !== false || stripos((string) $b['to_city'], 'nepal') !== false ? 'toNepal' : 'toIndia';
        $rows = Database::fetchAll(
            'SELECT full_name, age, gender, special_need, is_primary FROM booking_passengers WHERE booking_id = :b ORDER BY is_primary DESC, id',
            ['b' => (int) $b['id']]
        );
        $pax  = self::paxFromRows($rows);
        $name = '';
        foreach ($rows as $r) {
            if ($name === '' && (int) $r['is_primary'] === 1) {
                $name = (string) preg_replace('/\s*\(\d+\)$/', '', (string) $r['full_name']);
            }
        }
        // The usual pickup across all of this number's trips, not just the last one.
        $most = Database::fetch(
            "SELECT l.boarding_stop, COUNT(*) n FROM bookings b JOIN booking_legs l ON l.booking_id = b.id
              WHERE b.contact_phone = :p AND b.status IN ('confirmed','completed'){$own} GROUP BY l.boarding_stop ORDER BY n DESC LIMIT 1",
            $params
        );
        $days = (int) floor((strtotime(todayISO()) - strtotime((string) $b['travel_date'])) / 86400);
        return [
            'name'      => $name,
            'direction' => $dir,
            'daysAgo'   => $days >= 0 ? $days : null,
            'boarding'  => (string) ($most['boarding_stop'] ?? $b['boarding_stop'] ?? ''),
            'drop'      => (string) ($b['drop_stop'] ?? ''),
            'pax'       => array_slice($pax, 0, 6),
        ];
    }

    /**
     * The party as AutoBerth reads it: one {gender, band} per passenger row
     * (booking_passengers age / gender / special_need), in row order.
     * Extracted 15 Oct 2026 (Quick Edit Auto Assign) from history() above,
     * unchanged, so the ticket page and reschedule place a party the same way
     * SmartBook does.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array{gender: string, band: string}>
     */
    public static function paxFromRows(array $rows): array
    {
        $pax = [];
        foreach ($rows as $r) {
            $age  = ($r['age'] ?? null) !== null ? (int) $r['age'] : null;
            $band = 'adult';
            $sp   = strtolower((string) ($r['special_need'] ?? ''));
            if (in_array($sp, ['patient', 'senior', 'child'], true)) {
                $band = $sp;
            } elseif ($age !== null && $age > 0 && $age < 12) {
                $band = 'child';
            } elseif ($age !== null && $age >= 60) {
                $band = 'senior';
            }
            $pax[] = ['gender' => (string) (AutoBerth::gender($r['gender'] ?? null) ?? ''), 'band' => $band];
        }
        return $pax;
    }

    private static function mostUsedDirection(): string
    {
        $row = Database::fetch(
            "SELECT r.to_city, COUNT(*) n FROM bookings b
               JOIN booking_legs l ON l.booking_id = b.id AND l.leg_type = 'outbound'
               JOIN schedules s ON s.id = l.schedule_id JOIN routes r ON r.id = s.route_id
              WHERE b.status IN ('confirmed','completed') AND b.created_at > NOW() - INTERVAL 90 DAY
           GROUP BY r.to_city ORDER BY n DESC LIMIT 1"
        );
        if ($row !== null && stripos((string) $row['to_city'], 'rupaidiha') === false) {
            return 'toIndia';
        }
        return 'toNepal';
    }

    /** @param list<string> $names */
    private static function mostUsedPoint(string $direction, string $type, array $names): string
    {
        if ($names === []) {
            return '';
        }
        $col  = $type === 'drop' ? 'l.drop_stop' : 'l.boarding_stop';
        $rows = Database::fetchAll(
            "SELECT {$col} AS stop, COUNT(*) n FROM bookings b
               JOIN booking_legs l ON l.booking_id = b.id AND l.leg_type = 'outbound'
               JOIN schedules s ON s.id = l.schedule_id JOIN routes r ON r.id = s.route_id
              WHERE b.status IN ('confirmed','completed') AND b.created_at > NOW() - INTERVAL 90 DAY
                AND " . ($direction === 'toIndia' ? "r.to_city NOT LIKE '%Rupaidiha%'" : "r.to_city LIKE '%Rupaidiha%'") . "
           GROUP BY {$col} ORDER BY n DESC LIMIT 20"
        );
        $score = [];
        foreach ($rows as $r) {
            $hit = self::matchPoint((string) $r['stop'], $names);
            if ($hit !== '') {
                $score[$hit] = ($score[$hit] ?? 0) + (int) $r['n'];
            }
        }
        if ($score === []) {
            return '';
        }
        arsort($score);
        return (string) array_key_first($score);
    }

    /**
     * The configured point a free-text label names ("Baroda @ 17:00",
     * "amd s hari global parking", "Chiloda (AMD) · …") — same ticket code
     * or same town key. '' when none.
     *
     * @param list<string> $names
     */
    public static function matchPoint(string $label, array $names): string
    {
        $label = trim($label);
        if ($label === '') {
            return '';
        }
        $code = (string) Boarding::stopDisplay($label)['code'];
        $key  = Boarding::townKey($label);
        foreach ($names as $n) {
            if ($key !== '' && Boarding::townKey($n) === $key) {
                return $n;
            }
        }
        foreach ($names as $n) {
            if ($code !== '' && $code !== 'SHG' && (string) Boarding::stopDisplay($n)['code'] === $code) {
                return $n;
            }
        }
        foreach ($names as $n) {
            $k = Boarding::townKey($n);
            if ($key !== '' && $k !== '' && (str_contains($k, $key) || str_contains($key, $k))) {
                return $n;
            }
        }
        return '';
    }

    /** @param list<array<string, mixed>> $list */
    private static function nearest(float $lat, float $lng, array $list): ?array
    {
        $best = null;
        foreach ($list as $p) {
            if ($p['lat'] === null || $p['lng'] === null) {
                continue;
            }
            $km = self::haversine($lat, $lng, (float) $p['lat'], (float) $p['lng']);
            if ($best === null || $km < $best['km']) {
                $best = ['name' => $p['name'], 'km' => (int) round($km)];
            }
        }
        $max = Settings::getFloat('nearme_max_km', 150.0);
        return $best !== null && $best['km'] <= $max ? $best : null;
    }

    private static function haversine(float $a1, float $o1, float $a2, float $o2): float
    {
        $r = 6371.0;
        $d1 = deg2rad($a2 - $a1);
        $d2 = deg2rad($o2 - $o1);
        $h  = sin($d1 / 2) ** 2 + cos(deg2rad($a1)) * cos(deg2rad($a2)) * sin($d2 / 2) ** 2;
        return 2 * $r * asin(min(1.0, sqrt($h)));
    }

    /* =================================================================
     *  Quote — what the card shows. Read-only.
     * ================================================================= */

    /**
     * @param array<string, mixed> $in direction, date, point, pax[{gender,band,name}], type, cabin,
     *                                 berth, seats (manual), phone, prefer
     * @return array<string, mixed>
     * @throws RuntimeException passenger-safe
     */
    public static function quote(array $in, string $mode = 'customer'): array
    {
        $t0  = microtime(true);
        $req = self::normalise($in, $mode);
        $n   = count($req['pax']);

        $points = self::points($req['direction'], $mode);
        $point  = self::matchPoint($req['point'], array_map(static fn(array $p): string => $p['name'], $points['list']));
        if ($req['point'] !== '' && $point === '') {
            throw new RuntimeException('That point is not on this bus — choose from the list. / यो ठाउँ यो बसमा छैन — सूचीबाट छान्नुहोस्।');
        }

        $genders = array_values(array_unique(array_filter(array_map(static fn(array $p): ?string => AutoBerth::gender($p['gender']), $req['pax']))));
        $planArgs = [
            'direction' => $req['direction'],
            'date'      => $req['date'],
            'boarding'  => $points['type'] === 'boarding' ? $point : '',
            'seats'     => $req['type'] === 'private' ? 1 : $n,
            'gender'    => count($genders) === 1 ? $genders[0] : null,
            'customer'  => $mode === 'customer',
            'phone'     => $req['phone'],
        ];
        $plan = QuickTicket::plan($planArgs);
        /* wx1 (25 Nov 2026): a Nepal -> India bus offers its real pickups (Nepalgunj office |
           Rupaidiha parking) as chips. The list is the route the plan really chose; a chosen
           pickup that differs from the plan's default re-plans once with that stop. */
        $npPicks = $points['type'] === 'drop' ? self::npPickups((int) $plan['routeId']) : [];
        $npNote  = null;   // {en,hi,ne} when a chosen Nepal-side pickup is closed and the plan boards elsewhere
        if ($npPicks !== [] && $req['pickup'] !== '') {
            $npNames = array_map(static fn(array $p): string => $p['name'], $npPicks);
            $npPick  = self::matchPoint($req['pickup'], $npNames);
            if ($npPick !== '' && self::matchPoint((string) $plan['boardingName'], $npNames) !== $npPick) {
                $plan = QuickTicket::plan(['boarding' => $npPick] + $planArgs);
                if (self::matchPoint((string) $plan['boarding'], $npNames) !== $npPick && self::matchPoint((string) $plan['boardingName'], $npNames) !== $npPick) {
                    $npGot = trim((string) $plan['boardingName'] . ' ' . (string) $plan['boardingTime']);
                    $npNote = self::why(
                        $npPick . ' is closed for this bus. You board at ' . $npGot . ' - for ' . $npPick . ', choose a later date.',
                        $npPick . ' इस बस के लिए बंद है। ' . $npGot . ' से चढ़ें - ' . $npPick . ' के लिए आगे की तारीख चुनें।',
                        $npPick . ' यो बसका लागि बन्द भयो। ' . $npGot . ' बाट चढ्नुहोस् - ' . $npPick . ' का लागि पछिको मिति छान्नुहोस्।'
                    );
                }
            }
        }
        $route    = Database::fetch('SELECT * FROM routes WHERE id = :id LIMIT 1', ['id' => (int) $plan['routeId']]);
        $schedule = Seats::scheduleById((int) $plan['scheduleId']);
        if ($route === null) {
            throw new RuntimeException('That bus is not available. / यो बस उपलब्ध छैन।');
        }
        $coach = Seats::effectiveCoach($schedule, $route);
        $drop  = $points['type'] === 'drop' ? $point : '';

        /* 14 Nov 2026: the pickup the plan REALLY chose, as the card's list names it.
           A passenger's plan drops a pickup that is past / inside the boarding cut-off
           for the day and boards them at the first pickup still ahead (QuickTicket::
           nextDeparture — the same bus, never a silent jump to tomorrow). The card's
           pickup box must then show that pickup, with the reason, not the one asked. */
        $boardStop = '';
        $pointNote = null;
        if ($points['type'] === 'boarding') {
            $boardStop = self::matchPoint((string) $plan['boarding'], array_map(static fn(array $p): string => $p['name'], $points['list']));
            if ($point !== '' && $boardStop !== '' && $boardStop !== $point) {
                $town  = self::short($point);
                $asked = $town;
                foreach ($points['list'] as $p) {
                    if ($p['name'] === $point) {
                        $town  = $p['short'] !== '' ? $p['short'] : $town;
                        $asked = trim($town . ' ' . $p['time']);
                        break;
                    }
                }
                $got  = trim((string) $plan['boardingName'] . ' ' . (string) $plan['boardingTime']);
                $pointNote = !empty($plan['isToday'])
                    ? self::why(
                        $asked . ' is closed for today. Today you board at ' . $got . ' — to board at ' . $town . ', choose a later date.',
                        $asked . ' आज के लिए बंद है। आज ' . $got . ' से चढ़ें — ' . $town . ' से चढ़ने के लिए आगे की तारीख चुनें।',
                        $asked . ' आजका लागि बन्द भयो। आज ' . $got . ' बाट चढ्नुहोस् — ' . $town . ' बाट चढ्न पछिको मिति छान्नुहोस्।'
                    )
                    : self::why(
                        $asked . ' is not a pickup on this bus — you board at ' . $got . '.',
                        $asked . ' इस बस का पिकअप नहीं है — ' . $got . ' से चढ़ें।',
                        $asked . ' यो बसको पिकअप होइन — ' . $got . ' बाट चढ्नुहोस्।'
                    );
            }
        }

        /* ---- berths --------------------------------------------------- */
        $mode2   = $coach === 'sleeper' ? $req['type'] : null;
        $seats   = [];
        $reasons = [];
        $auto    = $req['seats'] === [];
        $err     = '';
        $override = null;
        if ($mode2 === 'private') {
            $av     = Seats::availabilityForSchedule((int) $schedule['id'], 'private');
            $cabins = $req['cabin'] === 'double' ? (int) ceil($n / 2) : $n;
            if ($auto) {
                $seats = self::pickCabins($av, $cabins, $req['berth']);
                if (count($seats) < $cabins) {
                    $err = 'Not enough private cabins free on this bus. / यो बसमा पर्याप्त प्राइभेट क्याबिन खाली छैनन्।';
                    $seats = [];
                }
            } else {
                $free = array_flip(array_map('strval', $av['available'] ?? []));
                foreach ($req['seats'] as $s) {
                    if (!isset($free[$s])) {
                        $err = 'Cabin ' . Seats::displayLabel($s, $coach, 'private') . ' is not free any more. / यो क्याबिन खाली छैन।';
                    }
                }
                if (count($req['seats']) !== $cabins) {
                    $err = 'Choose ' . $cabins . ' cabin(s). / ' . $cabins . ' वटा क्याबिन छान्नुहोस्।';
                }
                $seats = $err === '' ? $req['seats'] : [];
            }
            foreach ($seats as $s) {
                $reasons[] = ['en' => 'Private cabin — only your booking', 'hi' => 'प्राइवेट केबिन — सिर्फ आपकी बुकिंग', 'ne' => 'प्राइभेट क्याबिन — तपाईंको मात्र'];
            }
        } else {
            $bt = $coach === 'sleeper' ? 'sharing' : 'seater';
            $av = Seats::availabilityForSchedule((int) $schedule['id'], $bt);
            if ($auto) {
                $pick = AutoBerth::pick($av, $req['pax'], ['pref' => $req['berth'], 'prefer' => $req['prefer'], 'coach' => $coach]);
                if ($pick['ok']) {
                    $seats   = $pick['seats'];
                    $reasons = $pick['reasons'];
                } else {
                    $err = 'No berths on this bus keep every safety rule for this group. / यो समूहका लागि सबै नियम मिल्ने बर्थ यो बसमा छैनन्।';
                }
            } else {
                $err = AutoBerth::checkManual($av, $req['seats'], $req['pax'], $coach);
                /* §11: only an ADMIN may override a soft-placed hard rule (women-only,
                   child beside an adult), and only with a written reason (audit-logged
                   at the sale). A taken berth or a gender-held cabin is still refused
                   by the sale itself (Seats::assertAvailable / assertGenderAllowed). */
                $why = Security::clean((string) ($in['overrideReason'] ?? ''), 200);
                $canOverride = $mode === 'admin' && in_array((string) (Auth::admin()['role'] ?? ''), ['superadmin', 'manager'], true);
                if ($err !== '' && $canOverride && mb_strlen($why) >= 5 && !str_contains($err, 'not free') && !str_contains($err, 'every passenger')) {
                    $override = ['rule' => $err, 'reason' => $why];
                    $err      = '';
                }
                $seats = $err === '' ? $req['seats'] : [];
                foreach ($seats as $s) {
                    $reasons[] = ['en' => 'You chose this berth', 'hi' => 'आपकी चुनी बर्थ', 'ne' => 'तपाईंले छानेको बर्थ'];
                }
            }
        }

        /* ---- price (the sale's own function) ---------------------------- */
        $price = null;
        if ($seats !== []) {
            $price = BookingService::priceFor($route, $schedule, $seats, $mode2, $req['cabin'], (string) $plan['boarding'], $req['phone'], $drop);
            // 13 Nov 2026 (mg17): the desk's own discount, shown before the sale exactly as create() will charge it
            $desk = self::deskDiscountIn($in, $mode);
            if ($desk !== null) {
                // an agent's own discount: never more than this sale's commission (BookingService::create caps the same)
                $maxAmt = $mode === 'agent' && AgentWallet::isAgentRow((int) (Auth::admin()['id'] ?? 0))
                    ? AgentWallet::commissionForBooking((float) $price['total'], (int) (Auth::admin()['id'] ?? 0), count($seats))
                    : null;
                $price = self::withDeskDiscount($price, $desk[0], $desk[1], $maxAmt);
            }
        }
        // 15 Nov 2026: the promo code a passenger typed (customer card only; normalise() drops it elsewhere)
        $promo = null;
        if ($price !== null && $req['promo'] !== '') {
            [$price, $promo] = self::withPromo($price, $req['promo'], $route, $schedule, count($seats), $req['phone']);
        }
        $npr = round(((float) ($price['total'] ?? 0)) * (float) SiteFacts::all()['npr']);

        /* 5 Nov 2026 (master upgrade §1): the confirm sheet names the real coach —
           the departure's own bus, else the route's (same rule as the chalani). */
        $busNumber = '';
        if ((int) $plan['scheduleId'] > 0) {
            try {
                $busNumber = (string) (Database::scalar(
                    'SELECT bu.bus_number FROM schedules s JOIN routes r ON r.id = s.route_id
                       LEFT JOIN buses bu ON bu.id = COALESCE(s.bus_id, r.bus_id) WHERE s.id = :i',
                    ['i' => (int) $plan['scheduleId']]
                ) ?? '');
            } catch (\Throwable $e) { $busNumber = ''; }
            // A placeholder plate (XXXX-03) is never shown - same rule as the routine page.
            if (!class_exists('Fleet')) { require_once __DIR__ . '/fleet.php'; }
            $busNumber = Fleet::publicNumber($busNumber);
        }

        $out = [
            'ok'           => $seats !== [] && $err === '',
            'error'        => $err,
            'mode'         => $mode,
            'direction'    => (string) $plan['direction'],
            'routeId'      => (int) $plan['routeId'],
            'scheduleId'   => (int) $plan['scheduleId'],
            'slot'         => (int) $plan['slot'],
            'from'         => (string) $plan['from'],
            'to'           => (string) $plan['to'],
            'date'         => (string) $plan['date'],
            'dateLabel'    => (string) $plan['dateLabel'],
            'isToday'      => (bool) $plan['isToday'],
            'nextDate'     => addDaysISO((string) $plan['date'], 1),
            'window'       => $plan['window'] ?? null,
            'depTime'      => (string) $plan['depTime'],
            'boarding'     => (string) $plan['boarding'],
            'boardingName' => (string) $plan['boardingName'],
            'boardingTime' => (string) $plan['boardingTime'],
            'reportTime'   => self::reportTime((string) $plan['boardingTime']),
            'drop'         => $drop,
            'busNumber'    => $busNumber,
            'pointType'    => $points['type'],
            'point'        => $point !== '' ? $point : (string) $plan['boardingName'],
            'boardingStop' => $boardStop,   // the list name of the pickup really booked ('' on a drop run)
            // wx1 (25 Nov 2026): the Nepal-side pickups a passenger may choose (>= 2 ON boarding rows on a toIndia bus), and the one booked
            // wx6 (25 Nov 2026): the Nepal -> India journey (office -> our auto -> Rupaidiha bus) + the one-service line, ne/hi/en
            'journey'      => $points['type'] === 'drop' ? self::npJourney() : null,
            'pickups'      => count($npPicks) > 1 ? $npPicks : [],
            'pickup'       => count($npPicks) > 1 ? (self::matchPoint((string) $plan['boardingName'], array_map(static fn(array $p): string => $p['name'], $npPicks)) ?: (string) $plan['boardingName']) : '',
            'pointNote'    => $pointNote ?? $npNote,   // {en,hi,ne} when the plan moved the pickup that was asked, else null (wx1: also a closed Nepal-side pickup)
            // 19 Nov 2026 (NP-3): {label, at, tz, reason} when today's bus is closed by the sales clock and this is a later day
            'clockNote'    => $plan['clockNote'] ?? null,
            'clockSoon'    => !empty($plan['isToday']) && Settings::getBool('sales_clock_warn_on', true) ? ($plan['clockSoon'] ?? null) : null,   // wx6
            'coach'        => $coach,
            'type'         => $mode2 ?? 'seater',
            'cabin'        => $req['cabin'],
            'auto'         => $auto,
            'pax'          => $req['pax'],
            'seats'        => $seats,
            'seatLabels'   => array_map(static fn(string $s): string => Seats::displayLabel($s, $coach, $mode2 ?? 'sharing'), $seats),
            'floors'       => array_map(static fn(string $s): string => str_starts_with($s, 'U') ? 'upper' : 'lower', $seats),
            'reasons'      => $reasons,
            'seatsLeft'    => (int) ($plan['seatsLeft'] ?? 0),
            'price'        => $price !== null ? [
                'perSeat'  => (float) $price['perSeat'],
                'base'     => (float) $price['base'],
                'discount' => round((float) $price['groupDiscount'] + (float) ($price['returnDiscount'] ?? 0) + (float) $price['couponDiscount'] + (float) $price['tierDiscount'], 2),
                'returnDiscount' => (float) ($price['returnDiscount'] ?? 0),   // 16 Nov 2026 (X1): the 'फिर्ती छुट · Return' line
                'offer'    => (string) ($price['couponCode'] ?? ''),
                'desk'     => (float) ($price['deskDiscount'] ?? 0),
                'deskCap'  => (float) ($price['deskCap'] ?? 0),
                'deskCut'  => !empty($price['deskCut']),
                'fee'      => (float) $price['fee'],
                'tax'      => (float) $price['tax'],
                'total'    => (float) $price['total'],
                // 20 Nov 2026 (nf1): {normal, save} only when the office's real normal fare is higher
                'normal'   => NormalFare::compare((int) $plan['routeId'], count($seats), (float) $price['total']),
                'label'    => (string) ($price['cabinLabel'] ?? ''),
                'npr'      => $npr,
            ] : null,
            'override'     => $override,
            'promo'        => $promo,   // {code, ok, amount, error} when a promo code was sent, else null
            'suggest'      => null,
            'alternatives' => [],
            'ms'           => 0,
        ];

        /* fx1 (26 Nov 2026): a one-way desk (BookingService::assertDeskDirection) - the card
           is told BEFORE the last tap. deskOnly = the run the desk sells; deskBlock = the
           sentence the sale itself would throw for this bus. ok / price are untouched (an
           agent's Online sale has no desk seller and is not refused), the sale decides.
           Both keys exist only for a seller on such a desk. */
        /* fx1: price.fx = {currency, rate, amount, desk} - the रू a desk sale of this total
           would freeze on the ticket (an NPR desk only; the key is absent everywhere else). */
        if ($price !== null && ($deskFx = self::deskFx($mode, (float) $price['total'])) !== null) {
            $out['price']['fx'] = $deskFx;
        }
        $oneWay = $mode !== 'customer' ? self::deskOneWayRow() : null;
        if ($oneWay !== null) {
            $out['deskOnly'] = $oneWay['dir'];
            if (Boarding::routeDirection($route) !== $oneWay['dir']) {
                $out['deskBlock'] = $oneWay['dir'] === 'toIndia'
                    ? 'यो काउन्टर (' . $oneWay['code'] . ') ले रुपैडिहा → गुजरात टिकट मात्र काट्छ। · This desk sells Rupaidiha → Gujarat tickets only.'
                    : 'यो काउन्टर (' . $oneWay['code'] . ') ले गुजरात → नेपाल टिकट मात्र काट्छ। · This desk sells Gujarat → Nepal tickets only.';
            }
        }

        // Two people of mixed gender in Sharing: SUGGEST a private double, never force it.
        if ($mode2 === 'sharing' && $n === 2 && count($genders) === 2) {
            $pv = Seats::availabilityForSchedule((int) $schedule['id'], 'private');
            $cab = self::pickCabins($pv, 1, $req['berth']);
            if ($cab !== []) {
                $pp = BookingService::priceFor($route, $schedule, $cab, 'private', 'double', (string) $plan['boarding'], $req['phone'], $drop);
                $out['suggest'] = ['type' => 'private', 'cabin' => 'double', 'total' => (float) $pp['total'],
                    'en' => 'Travelling as a couple? A private double cabin is ' . inr((float) $pp['total']) . '.',
                    'hi' => 'दो लोग साथ? प्राइवेट डबल केबिन ' . inr((float) $pp['total']) . '।',
                    'ne' => 'दुई जना सँगै? प्राइभेट डबल क्याबिन ' . inr((float) $pp['total']) . '।'];
            }
        }
        // Nothing fits: the two best alternatives instead of an error (§9).
        if (!$out['ok'] && empty($in['nested'])) {
            $out['alternatives'] = self::alternatives($req, $mode, $schedule, $route, (string) $plan['boarding'], $drop, (string) $plan['date']);
        }
        $out['ms'] = (int) round((microtime(true) - $t0) * 1000);
        return $out;
    }

    /** Pickup minus 60 minutes — the reporting time on the card and the ticket. */
    public static function reportTime(string $hhmm): string
    {
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $hhmm, $m) !== 1) {
            return '';
        }
        $min = ((int) $m[1] * 60 + (int) $m[2] - Settings::getInt('report_before_min', 60) + 1440) % 1440;
        return sprintf('%02d:%02d', intdiv($min, 60), $min % 60);
    }

    /**
     * Private cabins: the requested floor first, then the timetable's row
     * order, consecutive cabins of one row preferred.
     *
     * @return list<string>
     */
    private static function pickCabins(array $av, int $count, string $berth): array
    {
        $free = array_values(array_map('strval', $av['available'] ?? []));
        if (count($free) < $count) {
            return [];
        }
        $rear = Settings::getString('seat_ai_row_order', 'rear') !== 'front';
        usort($free, static function (string $a, string $b) use ($berth, $rear): int {
            $pa = AutoBerth::pos($a);
            $pb = AutoBerth::pos($b);
            $da = ($berth === 'upper') === ($pa['deck'] === 'U') ? 0 : 1;
            $db = ($berth === 'upper') === ($pb['deck'] === 'U') ? 0 : 1;
            $na = (int) preg_replace('/\D/', '', $a);
            $nb = (int) preg_replace('/\D/', '', $b);
            return [$da, $rear ? -$na : $na] <=> [$db, $rear ? -$nb : $nb];
        });
        return array_slice($free, 0, $count);
    }

    /** @return list<array<string, mixed>> */
    private static function alternatives(array $req, string $mode, array $schedule, array $route, string $boarding, string $drop, string $date): array
    {
        $alt = [];
        $n   = count($req['pax']);
        if ($req['type'] !== 'private' && Seats::effectiveCoach($schedule, $route) === 'sleeper') {
            $pv  = Seats::availabilityForSchedule((int) $schedule['id'], 'private');
            $cab = self::pickCabins($pv, (int) ceil($n / 2), $req['berth']);
            if ($cab !== []) {
                $pp = BookingService::priceFor($route, $schedule, $cab, 'private', 'double', $boarding, $req['phone'], $drop);
                $alt[] = ['kind' => 'private', 'type' => 'private', 'cabin' => 'double', 'date' => $date, 'total' => (float) $pp['total'],
                          'en' => 'Private cabin on the same bus — ' . inr((float) $pp['total']),
                          'hi' => 'इसी बस में प्राइवेट केबिन — ' . inr((float) $pp['total']),
                          'ne' => 'यही बसमा प्राइभेट क्याबिन — ' . inr((float) $pp['total'])];
            }
        }
        try {
            $next = self::quote(['date' => addDaysISO($date, 1), 'nested' => true] + self::denormalise($req), $mode);
            if ($next['ok']) {
                $alt[] = ['kind' => 'nextDay', 'type' => $req['type'], 'cabin' => $req['cabin'], 'date' => $next['date'], 'total' => (float) ($next['price']['total'] ?? 0),
                          'en' => 'Next day — ' . $next['dateLabel'], 'hi' => 'अगले दिन — ' . $next['dateLabel'], 'ne' => 'भोलिपल्ट — ' . $next['dateLabel']];
            }
        } catch (Throwable $e) {
            // no next-day alternative
        }
        return array_slice($alt, 0, 2);
    }

    /* =================================================================
     *  Book — Cash | Online IS the booking (D4). Idempotent.
     * ================================================================= */

    /**
     * @param array<string, mixed>      $in     quote input + name, phone, country, expect{total,date}
     * @param 'cash'|'online'           $pay
     * @param array<string, mixed>|null $seller BookingService seller context (staff modes)
     * @return array<string, mixed>
     */
    public static function book(array $in, string $pay, string $mode, ?array $seller, string $idemKey): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{16,64}$/', $idemKey) !== 1) {
            throw new RuntimeException('Please tap again. / फेरि ट्याप गर्नुहोस्।');
        }
        $pay = $pay === 'online' ? 'online' : 'cash';
        $fp  = self::fingerprint($in, $pay, $mode);
        $again = 'Please tap again. / फेरि ट्याप गर्नुहोस्।';

        // Claim the key. A second tap / retry / duplicate callback gets the first answer back.
        $claimed = Database::insertIgnore('smartbook_requests', [
            'idem_key'    => $idemKey,
            'mode'        => $mode,
            'fingerprint' => $fp,
            'ip_address'  => Security::clientIp(),
        ]);
        if (!$claimed) {
            $row = Database::fetch('SELECT state, booking_id, pnr, mode, fingerprint, ip_address, response, updated_at FROM smartbook_requests WHERE idem_key = :k LIMIT 1', ['k' => $idemKey]);
            if ($row === null) {
                throw new RuntimeException($again);
            }
            /* A key answers only the SAME request (a counter retrying after a
               timeout must never hand the next customer the previous one's
               ticket) ... */
            if ((string) ($row['fingerprint'] ?? '') !== '' && !hash_equals((string) $row['fingerprint'], $fp)) {
                throw new SmartBookKeyReused($again);
            }
            // ... and only the browser that made it: a made booking only to the session that owns its PNR.
            if ((int) ($row['booking_id'] ?? 0) > 0 && !in_array(strtoupper((string) $row['pnr']), Auth::ownPnrs(), true)) {
                throw new SmartBookKeyReused($again);
            }
            if ((int) ($row['booking_id'] ?? 0) === 0 && ((string) $row['ip_address'] !== Security::clientIp() || (string) $row['mode'] !== $mode)) {
                throw new SmartBookKeyReused($again);
            }
            // A booking already exists for this key - whatever happened after it, answer with it.
            if ((int) ($row['booking_id'] ?? 0) > 0) {
                $prev = $row['state'] === 'done' && $row['response'] !== null ? json_decode((string) $row['response'], true) : null;
                $out  = is_array($prev) ? $prev : self::replay((int) $row['booking_id'], $pay);
                $out['replayed'] = true;
                return $out;
            }
            if ($row['state'] === 'working') {
                // A request that died (fatal / timeout) before creating anything may be taken over after 2 minutes.
                $took = Database::run(
                    "UPDATE smartbook_requests SET state = 'working', updated_at = NOW()
                      WHERE idem_key = :k AND state = 'working' AND booking_id IS NULL AND updated_at < NOW() - INTERVAL 2 MINUTE",
                    ['k' => $idemKey]
                );
                if ($took < 1) {
                    throw new RuntimeException('Your booking is being made — please wait a moment. / बुकिङ हुँदैछ — एकछिन पर्खनुहोस्।');
                }
            } else {
                // 'failed' with no booking: exactly one retry may claim it.
                $took = Database::run(
                    "UPDATE smartbook_requests SET state = 'working', updated_at = NOW() WHERE idem_key = :k AND state = 'failed' AND booking_id IS NULL",
                    ['k' => $idemKey]
                );
                if ($took < 1) {
                    throw new RuntimeException('Your booking is being made — please wait a moment. / बुकिङ हुँदैछ — एकछिन पर्खनुहोस्।');
                }
            }
        }

        try {
            if (self::$testFault !== null) {
                (self::$testFault)();
            }
            $out = self::bookNow($in, $pay, $mode, $seller, $idemKey);
        } catch (Throwable $e) {
            // Only a request that created NOTHING is marked failed (bookNow stamps booking_id the moment create() commits).
            Database::run("UPDATE smartbook_requests SET state = 'failed' WHERE idem_key = :k AND booking_id IS NULL", ['k' => $idemKey]);
            self::noteFail($idemKey, $mode, $e);
            $bid = (int) Database::scalar('SELECT booking_id FROM smartbook_requests WHERE idem_key = :k', ['k' => $idemKey], 0);
            if ($bid > 0) {
                // The sale is made; only the answer failed. Answer from the booking.
                $out = self::replay($bid, $pay);
                Database::run("UPDATE smartbook_requests SET state = 'done' WHERE idem_key = :k", ['k' => $idemKey]);
                return $out;
            }
            throw $e;
        }
        $json = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        Database::run(
            "UPDATE smartbook_requests SET state = 'done', booking_id = :b, pnr = :p, response = :r WHERE idem_key = :k",
            ['b' => (int) $out['bookingId'], 'p' => (string) $out['pnr'], 'r' => $json === false ? null : $json, 'k' => $idemKey]
        );
        return $out;
    }

    /**
     * pg3-01: store WHY a request failed (fail_code) on the row just marked failed. A system
     * failure is also logged - its class, file:line and SQLSTATE only, never the message, which
     * can carry what the customer typed. Never throws: before the migration (no fail_code
     * column) the failure path is exactly as before.
     */
    private static function noteFail(string $idemKey, string $mode, Throwable $e): void
    {
        $code = self::failCode($e);
        try {
            Database::run(
                "UPDATE smartbook_requests SET fail_code = :c WHERE idem_key = :k AND state = 'failed' AND booking_id IS NULL",
                ['c' => $code, 'k' => $idemKey]
            );
        } catch (Throwable $ignored) {
            // the column arrives with upgrade-2026-11-30-pg3-pay-meta.sql
        }
        if (self::isSystemFail($code)) {
            try {
                Logger::warning('smartbook: sale failed', [
                    'fail_code' => $code,
                    'mode'      => $mode,
                    'class'     => get_class($e),
                    'at'        => basename($e->getFile()) . ':' . $e->getLine(),
                    'sqlstate'  => $e instanceof PDOException ? (string) $e->getCode() : '',
                ], 'smartbook');
            } catch (Throwable $ignored) {
            }
        }
    }

    /** What a booking request asked for - same key + different request = refused. */
    private static function fingerprint(array $in, string $pay, string $mode): string
    {
        $pax = [];
        foreach ((array) ($in['pax'] ?? []) as $p) {
            $pax[] = is_array($p) ? strtolower((string) ($p['gender'] ?? '')) . ':' . strtolower((string) ($p['band'] ?? '')) : '';
        }
        $seats = array_map(static fn($x): string => strtoupper((string) $x), (array) ($in['seats'] ?? []));
        sort($seats);
        $parts = [
            $mode, $pay, normalisePhone((string) ($in['phone'] ?? '')), mb_strtolower(trim((string) ($in['name'] ?? ''))),
            implode(',', $pax), implode(',', $seats), (string) ($in['direction'] ?? ''), (string) ($in['date'] ?? ''),
            (string) ($in['point'] ?? ''), (string) ($in['type'] ?? ''), (string) ($in['cabin'] ?? ''),
            // the agent a desk credits (api/smartbook.php sets it; '' for customers): another agent = another request
            $mode !== 'customer' ? strtoupper((string) ($in['referralCode'] ?? '')) : '',
        ];
        /* 15 Nov 2026 (P7): another emergency contact = another request. Added only when
           one was sent, so every request without one keeps the fingerprint it had. */
        $em = EmergencyContact::read($in['emergency'] ?? null, (string) ($in['phone'] ?? ''))['contact'];
        if ($em !== null) {
            $parts[] = 'em:' . $em['phone'] . ':' . mb_strtolower((string) $em['name']) . ':' . (string) $em['relation'];
        }
        if ($mode === 'customer' && $pay === 'online' && is_scalar($in['advance'] ?? null) && (string) $in['advance'] !== '') {
            $parts[] = 'adv:' . Security::clean((string) $in['advance'], 10);   // app1226: another part of the fare = another request
        }
        return hash('sha256', implode('|', $parts));
    }

    /**
     * The answer for a booking that already exists (a replayed key, or a sale
     * whose first answer was lost) - built from the database, never a new sale.
     *
     * @return array<string, mixed>
     */
    private static function replay(int $bookingId, string $pay): array
    {
        $b = Database::fetch('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]);
        if ($b === null) {
            throw new RuntimeException('Booking not found.');
        }
        $leg = Database::fetch(
            "SELECT l.travel_date, l.boarding_stop, l.boarding_time, r.from_city, r.to_city, s.id AS sid
               FROM booking_legs l JOIN schedules s ON s.id = l.schedule_id JOIN routes r ON r.id = s.route_id
              WHERE l.booking_id = :b ORDER BY l.id LIMIT 1",
            ['b' => $bookingId]
        ) ?? [];
        $seats = array_map('strval', pluck(Database::fetchAll('SELECT seat_no FROM booking_seats WHERE booking_id = :b ORDER BY id', ['b' => $bookingId]), 'seat_no'));
        $coach = isset($leg['sid']) ? Seats::coachForSchedule((int) $leg['sid']) : 'sleeper';
        $mode  = (string) ($b['booking_mode'] ?? 'sharing') === 'private' ? 'private' : 'sharing';
        $time  = isset($leg['boarding_time']) && $leg['boarding_time'] ? substr((string) $leg['boarding_time'], 0, 5) : '';
        $q = [
            'seats'        => $seats,
            'seatLabels'   => array_map(static fn(string $s): string => Seats::displayLabel($s, $coach, $mode), $seats),
            'date'         => (string) ($leg['travel_date'] ?? ''),
            'dateLabel'    => isset($leg['travel_date']) ? formatDate((string) $leg['travel_date']) : '',
            'boarding'     => (string) ($leg['boarding_stop'] ?? ''),
            'boardingTime' => $time,
            'reportTime'   => self::reportTime($time),
            'from'         => (string) ($leg['from_city'] ?? ''),
            'to'           => (string) ($leg['to_city'] ?? ''),
        ];
        $name = (string) Database::scalar('SELECT full_name FROM booking_passengers WHERE booking_id = :b ORDER BY is_primary DESC, id LIMIT 1', ['b' => $bookingId], '');
        return self::result($b, $q, $name, (string) $b['contact_phone'], $pay, microtime(true));
    }

    /** @return array<string, mixed> */
    private static function bookNow(array $in, string $pay, string $mode, ?array $seller, string $idemKey = ''): array
    {
        $t0   = microtime(true);
        $req  = self::normalise($in, $mode);
        $name = Security::clean((string) ($in['name'] ?? ''), 120);
        if (mb_strlen($name) < 2) {
            throw new RuntimeException('Enter the lead passenger\'s name. / मुख्य यात्रुको नाम लेख्नुहोस्।');
        }
        $phone = $req['phone'];
        // A counter / admin may record a walk-in with no mobile (create() stores the placeholder).
        $walkIn = $phone === '' && in_array($mode, ['counter', 'admin'], true) && $seller !== null;
        if (!$walkIn && ($phone === '' || !Security::isValidPhone($phone, $mode !== 'customer'))) {
            throw new RuntimeException('Enter a valid mobile number — the ticket goes to its WhatsApp. / सही मोबाइल नम्बर लेख्नुहोस्।');
        }
        if ($mode === 'customer') {
            foreach ($req['pax'] as $p) {
                if (AutoBerth::gender($p['gender']) === null) {
                    throw new RuntimeException('Choose Female or Male for every passenger. / हरेक यात्रुको महिला वा पुरुष छान्नुहोस्।');
                }
            }
        }
        $country = strtoupper((string) ($in['country'] ?? ''));
        $country = in_array($country, ['NP', '977'], true) ? 'NP' : 'IN';

        /* The berths the card SHOWED are the berths sold: an auto pick comes back
           as `seats` + autoPicked and is re-checked like a hand pick. If one was
           taken meanwhile, the fresh auto quote goes back to the card (409) and
           the passenger taps again - the sale never silently moves them. */
        $q = self::quote($in, $mode);
        if (!$q['ok'] && !empty($in['autoPicked']) && !empty($in['seats'])) {
            $fresh = self::quote(['seats' => []] + $in, $mode);
            throw new SmartBookChanged('Those berths were just taken — here are the next best. Please tap again. / ती बर्थ भर्खरै बिक्यो — अर्को राम्रो बर्थ देखाइयो, फेरि थिच्नुहोस्।', $fresh);
        }
        if (!$q['ok']) {
            throw new SmartBookChanged($q['error'] !== '' ? $q['error'] : 'Please check the booking again. / फेरि जाँच गर्नुहोस्।', $q);
        }
        $expect = is_array($in['expect'] ?? null) ? $in['expect'] : [];
        if ((isset($expect['total']) && abs((float) $expect['total'] - (float) $q['price']['total']) > 0.5)
            || (isset($expect['date']) && (string) $expect['date'] !== '' && (string) $expect['date'] !== $q['date'])) {
            throw new SmartBookChanged('The price or date changed since you looked — please check and tap again. / भाडा वा मिति बदलियो — फेरि हेरेर ट्याप गर्नुहोस्।', $q);
        }

        $cod = $pay === 'cash';
        $verify = null;
        if ($mode === 'customer') {
            if ($cod && !Settings::getBool('allow_cod', true)) {
                throw new RuntimeException('Cash is not available right now — tap Online. / अहिले Cash छैन — Online थिच्नुहोस्।');
            }
            if ($cod) {
                $verify = self::codVerify($in, $name, $phone);
                self::assertCodCap($phone, (int) $q['scheduleId'], count($req['pax']));
            }
        }

        /* ---- the request create() takes ------------------------------ */
        $passengers = [];
        $paxFor     = $q['type'] === 'private'
            ? self::cabinLeads($req['pax'], count($q['seats']), $q['cabin'])
            : $req['pax'];
        foreach ($q['seats'] as $i => $seat) {
            $p    = $paxFor[$i] ?? ['gender' => '', 'band' => 'adult', 'name' => ''];
            $nm   = Security::clean((string) ($p['name'] ?? ''), 120);
            $band = AutoBerth::band($p['band'] ?? 'adult');
            $passengers[] = [
                'seat'    => $seat,
                'name'    => $nm !== '' ? $nm : ($i === 0 ? $name : $name . ' (' . ($i + 1) . ')'),
                'age'     => null,
                'gender'  => AutoBerth::gender($p['gender'] ?? null),
                'special' => $band !== 'adult' ? $band : null,
            ];
            // 25 Nov 2026 (op5): BookingService::create stores it (paxIdField); blank stays NULL
            if ($mode !== 'customer' && PaxId::enabled() && ($p['idNum'] ?? '') !== '') {
                $last = (int) array_key_last($passengers);
                $passengers[$last]['idType'] = (string) ($p['idType'] ?? 'Other');
                $passengers[$last]['idNum']  = (string) $p['idNum'];
            }
        }
        $request = [
            'routeId'         => (int) $q['routeId'],
            'travelDate'      => (string) $q['date'],
            'scheduleId'      => (int) $q['slot'] > 1 ? (int) $q['scheduleId'] : 0,
            'seats'           => $q['seats'],
            'passengers'      => $passengers,
            'contact'         => ['phone' => $phone, 'email' => '',
                'idType' => $verify['idType'] ?? ($country === 'NP' ? 'Nepali Citizenship' : ''), 'idNum' => $verify['idNum'] ?? '',
                'altPhone' => $verify['altPhone'] ?? '', 'altCountry' => $verify['altCountry'] ?? '', 'country' => $country],
            'bookingMode'     => $q['type'] === 'seater' ? null : $q['type'],
            'cabinType'       => $q['type'] === 'private' ? $q['cabin'] : ($q['type'] === 'sharing' ? 'single' : null),
            'sharingTier'     => null,
            'boarding'        => (string) $q['boarding'],
            'drop'            => (string) $q['drop'],
            'originTown'      => (string) $q['boardingName'],
            // 15 Nov 2026: a promo code only when the quote above applied it (customer card)
            'couponCode'      => !empty($q['promo']['ok']) ? (string) $q['promo']['code'] : '',
            'pointsRequested' => 0,
            // D13: a customer's request never carries a code. For staff the code
            // is set by api/smartbook.php only: an agent's OWN code from the
            // login, or the agent the desk picked (15 Oct 2026) - create() credits
            // that agent after the sale (attributeDeskSale) while the cash stays
            // with the clerk; 'OTHER' = the company's own code on purpose.
            'referralCode'    => $mode !== 'customer' ? Security::clean((string) ($in['referralCode'] ?? ''), 20) : '',
            'paymentMethod'   => $cod ? 'cod' : 'upi',
            'isCod'           => $cod && $seller === null,
            /* 25 Nov 2026 (wx1, owner: "Nepal ka passenger INR pani bokchan - NPR / INR choose"):
               the money a CUSTOMER chose to pay in. NPR = create() freezes the NPR total on the
               sale (the ticket then prints NPR big); the books stay INR. Switch:
               customer_currency_choice_on (default on). */
            'payCurrency'     => self::payCurrency($in, $mode, $seller),
        ];
        /* app1226: the passenger's Online sale may ask for the advance only - the one-tap card's rule, refused when it is not possible */
        $adv = $seller === null && $mode === 'customer' && !$cod && is_scalar($in['advance'] ?? null) ? Security::clean((string) $in['advance'], 10) : '';
        if ($adv !== '') {
            require_once __DIR__ . '/quickticket.php';
            if ($country === 'NP' || $request['payCurrency'] === 'NPR' || (string) $req['direction'] !== 'toNepal') {
                throw new RuntimeException(QuickTicket::ADV_ONLY);
            }
            $request['advance'] = $adv;
        }
        if ($seller !== null) {
            $seller['paymentMethod'] = $cod ? 'cash' : (string) ($seller['paymentMethod'] ?? 'upi');
            $request['paymentMethod'] = $seller['paymentMethod'];
            /* 19 Nov 2026: the desk card may carry the passenger's optional second
               WhatsApp number (its own country) - the ticket goes to both - and,
               on a cash sale, "पैसा कहिले? · When will they pay" (a note only;
               BookingService::cashNoteClean keeps what is real). */
            $alt = substr(preg_replace('/\D/', '', (string) ($in['altPhone'] ?? '')) ?? '', -10);
            if ($alt !== '' && $request['contact']['altPhone'] === '') {
                if (strlen($alt) !== 10 || $alt === substr($phone, -10)) {
                    throw new RuntimeException('Second mobile: 10 digits, different from the first — or leave it empty. / दोस्रो मोबाइल: १० अङ्क, पहिलोभन्दा फरक — वा खाली छोड्नुहोस्।');
                }
                $request['contact']['altPhone']   = $alt;
                $request['contact']['altCountry'] = in_array(strtoupper((string) ($in['altCountry'] ?? '')), ['NP', '977'], true) ? 'NP'
                    : (in_array(strtoupper((string) ($in['altCountry'] ?? '')), ['IN', '91'], true) ? 'IN' : '');
            }
            if ($cod && isset($in['cashNote'])) {
                $seller['cashNote'] = $in['cashNote'];
            }
        }

        $booking = BookingService::create($request, $seller);
        if (empty($booking['id'])) {
            throw new RuntimeException('The ticket could not be made — please try again. / टिकट बन्न सकेन, फेरि प्रयास गर्नुहोस्।');
        }
        $pnr = (string) $booking['pnr'];
        if ($idemKey !== '') {
            // Stamp the key with the sale at once: nothing after this line may ever book again for it.
            Database::run('UPDATE smartbook_requests SET booking_id = :b, pnr = :p WHERE idem_key = :k',
                ['b' => (int) $booking['id'], 'p' => $pnr, 'k' => $idemKey]);
        }
        // The browser that made the booking may open its ticket / QR page (an agent's too).
        Auth::rememberOwnPnr($pnr);
        if (!empty($q['override'])) {
            Logger::audit('smartbook.override', 'booking', $pnr, null, $q['override'], 'hard-rule override by admin #' . (int) (Auth::admin()['id'] ?? 0));
        }
        // 15 Oct 2026: the lead passenger's name teaches the F / M guess (NameGuess).
        require_once __DIR__ . '/nameguess.php';
        NameGuess::teach($name, (string) ($req['pax'][0]['gender'] ?? ''));
        if ($verify !== null && $verify['address'] !== '') {
            try {
                Database::run('UPDATE bookings SET contact_address = :a WHERE id = :id', ['a' => $verify['address'], 'id' => (int) $booking['id']]);
            } catch (Throwable $e) {
                // the column arrives with upgrade-2026-10-16-unified-booking.sql; the sale stands without it
                Logger::warning('contact_address not saved', ['pnr' => $pnr, 'e' => $e->getMessage()]);
            }
        }
        /* 15 Nov 2026 (P7): the optional emergency contact {name, phone, country, relation},
           stored on the booking the way the Cash address is. Never required: a number that
           is not a valid mobile, or is the passenger's own, is ignored and the card is told
           why (emergency.note) - the sale stands either way. Nothing is ever sent to it. */
        $em = EmergencyContact::read($in['emergency'] ?? null, $phone);
        $emergency = [
            'saved' => $em['contact'] !== null && EmergencyContact::save((int) $booking['id'], $em['contact']),
            'note'  => $em['note'],
        ];
        // Online: the berths are held for the QR payment window, then released by cron/expire.php.
        if (($booking['status'] ?? '') === 'pending') {
            require_once __DIR__ . '/holdrelease.php';
            $hold = HoldRelease::smartbookMinutes();   // op5: never longer than the owner's hold window
            Database::run(
                "UPDATE bookings SET expires_at = DATE_ADD(NOW(), INTERVAL {$hold} MINUTE) WHERE id = :id AND status = 'pending'",
                ['id' => (int) $booking['id']]
            );
            $booking['expires_at'] = date('Y-m-d H:i:s', time() + $hold * 60);
        }

        return self::result($booking, $q, $name, $phone, $pay, $t0) + ['emergency' => $emergency];
    }

    /**
     * Cash = pay at boarding, so the office must be able to find and check the
     * customer (owner, 16 Oct 2026: "cash wala lai verification ko lagi details
     * compulsory"): full name (first + last), the village / city and district,
     * and one ID document the crew can match at the door. A second mobile is
     * optional. Online stays name + mobile - the payment is the proof there.
     *
     * @param array<string, mixed> $in
     * @return array{address: string, idType: string, idNum: string, altPhone: string, altCountry: string}|null
     */
    private static function codVerify(array $in, string $name, string $phone): ?array
    {
        if (!Settings::getBool('cod_verify_on', true)) {
            return null;
        }
        require_once __DIR__ . '/customerprofile.php';
        $v    = is_array($in['verify'] ?? null) ? $in['verify'] : [];
        $txt  = static fn(string $k, int $max): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($v[$k] ?? ''))), 0, $max);
        $addr = Security::clean($txt('address', 191), 191);
        $type = $txt('idType', 60);
        $num  = strtoupper((string) preg_replace('/[^A-Za-z0-9\-\/]/', '', $txt('idNum', 60)));
        $alt  = (string) preg_replace('/\D/', '', $txt('altPhone', 20));
        $altC = strtoupper($txt('altCountry', 3)) === 'IN' ? 'IN' : 'NP';
        $bad  = static fn(string $field, string $msg) => new SmartBookVerifyNeeded($msg, $field);

        if (count(preg_split('/\s+/u', trim($name)) ?: []) < 2) {
            throw $bad('name', 'Cash booking: write the full name (first name and surname). / नगद बुकिङ: पूरा नाम (नाम र थर) लेख्नुहोस्।');
        }
        if (mb_strlen($addr) < 5) {
            throw $bad('address', 'Cash booking: write your address — village / city and district. / नगद बुकिङ: ठेगाना लेख्नुहोस् — गाउँ / सहर र जिल्ला।');
        }
        if (!in_array($type, CustomerProfile::ID_TYPES, true)) {
            throw $bad('idType', 'Cash booking: choose your ID document. / नगद बुकिङ: परिचयपत्रको प्रकार छान्नुहोस्।');
        }
        if (strlen($num) < 4) {
            throw $bad('idNum', 'Cash booking: write the ID number — show this ID when you board. / नगद बुकिङ: परिचयपत्र नम्बर लेख्नुहोस् — चढ्दा यही देखाउनुहोस्।');
        }
        if ($alt !== '') {
            $alt = substr($alt, -10);
            if (strlen($alt) !== 10 || $alt === substr($phone, -10)) {
                throw $bad('altPhone', 'Second mobile: 10 digits, different from the first — or leave it empty. / दोस्रो मोबाइल: १० अङ्क, पहिलोभन्दा फरक — वा खाली छोड्नुहोस्।');
            }
        }
        return ['address' => $addr, 'idType' => $type, 'idNum' => $num, 'altPhone' => $alt, 'altCountry' => $altC];
    }

    /**
     * What the Cash sheet can fill in for a customer who proved their number
     * by OTP (their saved profile). Never for an unverified session.
     *
     * @return array{name: string, address: string, idType: string, idNum: string}
     */
    public static function verifyPrefill(): array
    {
        $out = ['name' => '', 'address' => '', 'idType' => '', 'idNum' => ''];
        try {
            require_once __DIR__ . '/customerprofile.php';
            $uid = CustomerProfile::verifiedUserId();
            if ($uid <= 0) {
                return $out;
            }
            $p = CustomerProfile::forApp($uid);
            $u = Auth::user();
            $out['name']    = (string) ($u['full_name'] ?? $u['name'] ?? '');
            $out['address'] = (string) ($p['address'] ?? '');
            $out['idType']  = (string) ($p['idType'] ?? '');
            $out['idNum']   = (string) ($p['idNumber'] ?? '');
        } catch (Throwable $e) {
            // a missing profile column never blocks the card
        }
        return $out;
    }

    /** Pay-at-boarding passengers one mobile may hold on one departure (§7, default 6). */
    private static function assertCodCap(string $phone, int $scheduleId, int $adding): void
    {
        $cap = Settings::getInt('cod_max_pax_per_mobile', 6);
        if ($cap <= 0) {
            return;
        }
        $have = (int) Database::scalar(
            "SELECT COUNT(*) FROM bookings b
               JOIN booking_passengers bp ON bp.booking_id = b.id
               JOIN booking_legs l ON l.booking_id = b.id AND l.leg_type = 'outbound'
              WHERE b.contact_phone = :p AND l.schedule_id = :s AND b.is_cod = 1 AND b.status = 'confirmed'
                AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.booking_id = b.id AND p.status = 'verified')",
            ['p' => $phone, 's' => $scheduleId]
        );
        if ($have + $adding > $cap) {
            throw new RuntimeException('One mobile can hold ' . $cap . ' pay-at-boarding seats on a bus — tap Online for more. / एउटा मोबाइलमा एउटा बसका ' . $cap . ' Cash सिट मात्र — थपका लागि Online थिच्नुहोस्।');
        }
    }

    /** One name per private cabin: the first passenger of each cabin. */
    private static function cabinLeads(array $pax, int $cabins, string $cabin): array
    {
        $per = $cabin === 'double' ? 2 : 1;
        $out = [];
        for ($c = 0; $c < $cabins; $c++) {
            $out[] = $pax[$c * $per] ?? ['gender' => '', 'band' => 'adult'];
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private static function result(array $booking, array $q, string $name, string $phone, string $pay, float $t0): array
    {
        $bid       = (int) $booking['id'];
        $pnr       = (string) $booking['pnr'];
        $confirmed = (string) ($booking['status'] ?? '') === 'confirmed';
        $total     = (float) ($booking['total_amount'] ?? 0);
        $detail    = null;
        try {
            $detail = BookingService::detail($pnr);
        } catch (Throwable $e) {
            Logger::error('SmartBook detail failed', ['pnr' => $pnr, 'e' => $e->getMessage()]);
        }
        // fx1 (26 Nov 2026): the NPR frozen on THIS sale (the ticket's own figure), staff faces only; no key otherwise
        $fxKey = ($fxRow = self::bookingFx($bid)) !== null ? ['fx' => $fxRow] : [];
        /* pay1: with the one payment page (pay_one_page_on) the keyed link is pay.php, and payUrl = the same on the
           customer site (.in, opens in S Hari Travel) for the desk's WhatsApp / Copy - never a .network link */
        $onePay = Settings::getBool('pay_one_page_on', false);
        $fxKey += $onePay && !$confirmed ? ['payUrl' => shg_pay_url($pnr, true)] : [];
        return $fxKey + [
            'ok'          => true,
            'pnr'         => $pnr,
            'bookingId'   => $bid,
            'status'      => (string) ($booking['status'] ?? ''),
            'isCod'       => !empty($booking['is_cod']),
            'pay'         => $pay,
            'name'        => $name,
            'phone'       => $phone,
            'total'       => $total,
            'totalLabel'  => inr($total),
            'normal'      => NormalFare::forBooking($booking),   // 20 Nov 2026 (nf1): {normal, save} or null
            'npr'         => round($total * (float) SiteFacts::all()['npr']),
            'seats'       => $q['seats'],
            'seatLabels'  => $q['seatLabels'],
            'date'        => $q['date'],
            'dateLabel'   => $q['dateLabel'],
            'boarding'    => $q['boarding'],
            'boardingTime'=> $q['boardingTime'],
            'reportTime'  => $q['reportTime'],
            'route'       => $q['from'] . ' → ' . $q['to'],
            'ticket'      => $confirmed ? [
                'view'  => Ticket::imageUrl($pnr) . '&view=1',
                'png'   => Ticket::imageUrl($pnr),
                'pdf'   => Ticket::downloadUrl($pnr),
                'print' => Ticket::downloadUrl($pnr) . '&print=1',
                'home'  => '/#/?ticket=' . rawurlencode($pnr),
            ] : null,
            'payPage'     => !$confirmed ? ($onePay ? shg_pay_url($pnr, true, true)
                : '/smartpay.php?pnr=' . rawurlencode($pnr) . '&k=' . rawurlencode(Ticket::downloadToken($pnr))) : null,
            'expiresAt'   => !$confirmed ? (string) ($booking['expires_at'] ?? '') : null,
            // The Online popup (16 Oct 2026): QR, UPI link, eSewa and the key the proof form and the ticket links need.
            'payKey'      => Ticket::downloadToken($pnr),
            'pay'         => !$confirmed ? self::payData($booking) : null,
            'customer'    => $detail !== null ? shg_customer_payload($detail) : null,
            'elapsedMs'   => (int) round((microtime(true) - $t0) * 1000),
        ];
    }

    /* =================================================================
     *  Input
     * ================================================================= */

    /** wx6: TravelGuide::nepalJourney in the three card languages, or null (switch off / no rows). */
    private static function npJourney(): ?array
    {
        try {
            require_once __DIR__ . '/travelguide.php';
            $out = [];
            foreach (['ne', 'hi', 'en'] as $l) {
                $j = TravelGuide::nepalJourney($l);
                if ($j === [] || ($j['steps'] ?? []) === []) {
                    return null;
                }
                $out[$l] = ['steps' => $j['steps'], 'one' => $j['one']];
            }
            $j = TravelGuide::nepalJourney('en');
            $out['maps'] = ['office' => $j['office']['map'] ?? '', 'bus' => $j['bus']['map'] ?? ''];
            return $out;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * wx1 (25 Nov 2026, owner: "Nepal tarfa pickup ma Nepalgunj office ra Rupaidiha parking - duita
     * matra"): the switched-ON boarding rows of a Nepal -> India bus, so the card can offer them
     * as chips. The office keeps exactly the real ones in Admin -> Routes; nothing is invented.
     * Empty when the switch sb_np_pickup_choice_on is off or the route has no row.
     * @return list<array{name: string, time: string}>
     */
    private static function npPickups(int $routeId): array
    {
        if ($routeId <= 0 || !Settings::getBool('sb_np_pickup_choice_on', true)) {
            return [];
        }
        $out = [];
        try {
            foreach (Boarding::stopsFor($routeId) as $s) {
                $out[] = ['name' => (string) $s['name'], 'time' => $s['time'] !== null ? substr((string) $s['time'], 0, 5) : ''];
            }
        } catch (Throwable $e) {
            return [];
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private static function normalise(array $in, string $mode): array
    {
        $dir = in_array($in['direction'] ?? '', ['toNepal', 'toIndia'], true) ? (string) $in['direction'] : 'toNepal';
        $max = BookingService::maxSeatsFor($mode !== 'customer');
        $pax = [];
        foreach (array_slice((array) ($in['pax'] ?? []), 0, $max) as $p) {
            if (!is_array($p)) {
                continue;
            }
            $row = [
                'gender' => (string) (AutoBerth::gender($p['gender'] ?? '') ?? ''),
                'band'   => AutoBerth::band($p['band'] ?? 'adult'),
                'name'   => Security::clean((string) ($p['name'] ?? ''), 120),
            ];
            /* 25 Nov 2026 (op5): the optional per-passenger ID for the border - a staff
               desk only (switch pax_id_field_on); a customer card never sends one. */
            if ($mode !== 'customer' && isset($p['idNum']) && PaxId::enabled()) {
                $id = PaxId::clean($p['idType'] ?? '', $p['idNum']);
                if ($id !== null) {
                    $row['idType'] = $id['type'];
                    $row['idNum']  = $id['num'];
                }
            }
            $pax[] = $row;
        }
        if ($pax === []) {
            $pax[] = ['gender' => '', 'band' => 'adult', 'name' => ''];
        }
        $seats = [];
        foreach (array_slice((array) ($in['seats'] ?? []), 0, $max) as $s) {
            $s = strtoupper(Security::clean((string) $s, 6));
            if ($s !== '' && Security::isValidSeat($s)) {
                $seats[] = $s;
            }
        }
        $prefer = [];
        foreach (array_slice((array) ($in['prefer'] ?? []), 0, 6) as $s) {
            $s = strtoupper(Security::clean((string) $s, 6));
            if ($s !== '' && Security::isValidSeat($s)) {
                $prefer[] = $s;
            }
        }
        return [
            'direction' => $dir,
            'date'      => Security::isValidDate((string) ($in['date'] ?? '')) ? (string) $in['date'] : '',
            'point'     => Security::clean((string) ($in['point'] ?? ''), 191),
            'pickup'    => Security::clean((string) ($in['pickup'] ?? ''), 191),   // wx1: Nepal-side pickup (toIndia), see npPickups()
            'pax'       => $pax,
            'type'      => ($in['type'] ?? '') === 'private' ? 'private' : 'sharing',
            'cabin'     => ($in['cabin'] ?? '') === 'double' ? 'double' : 'single',
            'berth'     => in_array($in['berth'] ?? '', ['lower', 'upper'], true) ? (string) $in['berth'] : 'any',
            'seats'     => array_values(array_unique($seats)),
            'prefer'    => $prefer,
            'phone'     => normalisePhone((string) ($in['phone'] ?? '')),
            // 15 Nov 2026: the promo field exists on the customer card only
            'promo'     => $mode === 'customer' && is_scalar($in['promo'] ?? null)
                ? strtoupper(Security::clean((string) $in['promo'], 40)) : '',
        ];
    }

    /** normalise() back into quote() input (for the next-day alternative). */
    private static function denormalise(array $req): array
    {
        return [
            'direction' => $req['direction'], 'point' => $req['point'], 'pax' => $req['pax'], 'type' => $req['type'],
            'cabin' => $req['cabin'], 'berth' => $req['berth'], 'phone' => $req['phone'], 'prefer' => $req['prefer'],
        ];
    }

    /**
     * 25 Nov 2026 (wx1): 'NPR' when a customer (never a desk) chose to pay in NPR and the
     * owner's switch customer_currency_choice_on is on; '' otherwise (= INR, as before).
     *
     * @param array<string, mixed> $in
     * @param array<string, mixed>|null $seller
     */
    public static function payCurrency(array $in, string $mode, ?array $seller): string
    {
        return $mode === 'customer' && $seller === null
            && strtoupper(trim((string) ($in['cur'] ?? ''))) === 'NPR'
            && Settings::getBool('customer_currency_choice_on', true) ? 'NPR' : '';
    }

    /** 25 Nov 2026 (wx1): is this browser timezone Nepal's? (both IANA spellings) */
    public static function nepalTz(string $tz): bool
    {
        return in_array(trim($tz), ['Asia/Kathmandu', 'Asia/Katmandu'], true);
    }

    /** 25 Nov 2026 (wx1): has the office fixed the card's direction in Default Rules? */
    private static function officeFixedDirection(): bool
    {
        require_once __DIR__ . '/defaultrules.php';
        return isset(DefaultRules::config()['fixed']['direction']);
    }

    /** @return array{en: string, hi: string, ne: string} */

    private static function why(string $en, string $hi, string $ne): array
    {
        return ['en' => $en, 'hi' => $hi, 'ne' => $ne];
    }

    private static function short(string $name): string
    {
        return (string) Boarding::stopDisplay($name)['name'];
    }
}
