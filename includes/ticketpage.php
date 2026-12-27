<?php
/**
 * includes/ticketpage.php - the parts of the ONE customer link, ticket/view.php (tl1, 27 Dec 2026, owner: "the counter copies
 * a link, sends it; the customer sees photo and details online, and where the bus is").
 *
 * Facts only, each from the place that already owns it: the bus = TripNow (state) + BusWhere (place) + BusLink (its map), the money = verified
 * payments (AdvancePay::verified), the counter = CutPlace + CounterDesk, the bus line = SiteFacts, its photo = BusPhoto.
 * No passenger's phone or full name and no staff name ever leaves this file: the link is forwarded.
 * assets/js/ticket-live.js repaints the bus card with the same words; keep the two alike.
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

foreach (['ticket', 'counterdesk', 'cutplace', 'sitefacts', 'fleet', 'advancepay', 'payadapter', 'whereis', 'tripnow', 'busphoto', 'imgsmall', 'buslink'] as $fTp) {
    require_once __DIR__ . '/' . $fTp . '.php';
}

final class TicketPage
{
    private const DAYS = ['आइत', 'सोम', 'मंगल', 'बुध', 'बिहि', 'शुक्र', 'शनि'];

    private function __construct() {}

    /** May download-ticket.php serve this ticket? The same two rules (confirmed, not void), so the page never shows a broken picture. */
    public static function hasFiles(array $b): bool
    {
        return (string) ($b['status'] ?? '') === 'confirmed'
            && (int) Database::scalar('SELECT COALESCE(MAX(is_void), 0) FROM tickets WHERE booking_id = :b', ['b' => (int) $b['id']], 0) === 0;
    }

    /* ---------------- where is the bus ---------------- */

    /**
     * The first paint of the bus card, null = nothing to say (no valid ticket, or the trip is cancelled: the page says that itself).
     *
     * @return array<string,mixed>|null state wait|road|arrived, sure, dep / arr / from (unix), delay, live, old, place, fixAt, lat, lng,
     *   plan (the stop the timetable says), next, border, city, small, off '' | 'paused' | 'over', url, q
     */
    public static function where(array $b, ?int $now = null): ?array
    {
        $now = $now ?? time();
        if (!in_array((string) ($b['status'] ?? ''), ['confirmed', 'completed'], true)) {
            return null;
        }
        $s = Database::fetch(
            "SELECT s.*, r.dep_time, r.arr_time, r.day_offset, r.from_city FROM booking_legs l JOIN schedules s ON s.id = l.schedule_id JOIN routes r ON r.id = s.route_id
              WHERE l.booking_id = :b ORDER BY (l.leg_type = 'outbound') DESC, l.id LIMIT 1", ['b' => (int) $b['id']]);   // = the leg WhereIs follows
        if ($s === null) {
            return null;
        }
        $t = TripNow::of($s, $now);
        if ($t['state'] === 'cancelled') {
            return null;
        }
        $w = [];
        try {
            require_once __DIR__ . '/buswhere.php';
            $w = BusWhere::of((int) $s['id'], $now);
        } catch (Throwable $e) {
            Logger::warning('ticket page bus place: ' . $e->getMessage(), ['pnr' => (string) $b['pnr']]);   // the state alone is still true
        }
        $off   = !WhereIs::linksOn() ? 'paused' : (WhereIs::linkExpired($b, $now) ? 'over' : '');
        $state = $t['state'];
        $sure  = $t['sure'];
        $dep   = (int) strtotime($t['dep']);
        $small = $state === 'wait' && date('Y-m-d', $dep) > date('Y-m-d', $now);
        $fix   = $off === '' && !$small && $state !== 'arrived' && ($w['fixAt'] ?? null) !== null;
        $plan = '';
        $ahead = false;   // seen further than the timetable has it: "should have reached" an earlier stop would be nonsense
        foreach ($w['stops'] ?? [] as $x) {
            if ($x['ts'] !== null && $x['ts'] <= $now) { $plan = (string) $x['name']; } elseif ($fix && $x['done']) { $ahead = true; }
        }
        if ($ahead) { $plan = ''; }
        return [
            'state' => $state, 'sure' => $sure, 'dep' => $dep, 'delay' => max(0, (int) ($s['delay_minutes'] ?? 0)), 'arr' => $w['endTs'] ?? null,
            'from'  => (int) strtotime((string) $s['travel_date']), 'city' => trim((string) $s['from_city']), 'end' => $state === 'arrived' ? (string) ($w['place'] ?? '') : '',
            'live'  => $fix && $w['live'], 'old' => $fix && $w['lastKnown'], 'place' => $fix && $w['placeKind'] === 'gps' ? (string) $w['place'] : '',
            'fixAt' => $fix ? intdiv((int) $w['fixAt'], 1000) : null, 'lat' => $fix ? $w['lat'] : null, 'lng' => $fix ? $w['lng'] : null,
            'plan'  => $plan, 'next' => $state === 'road' ? self::next($w, $now, $fix) : null,
            'border' => $state === 'road' && $t['border'] !== '' ? date('H:i', (int) strtotime($t['border'])) : '',
            'small' => $small, 'off' => $off, 'now' => $now,
            /* the bus page draws the position this card tells; track.php measures by the office's list of stops and may refuse the same fix */
            'url'   => $off !== '' ? '' : ($w !== [] && BusLink::expiry((int) $s['id']) > $now ? BusLink::url((int) $s['id'], 'p') : Ticket::trackUrl((string) $b['pnr'])),
            'q'     => $off === '' ? 'pnr=' . rawurlencode((string) $b['pnr']) . '&k=' . Ticket::trackToken((string) $b['pnr']) : '',
        ];
    }

    /** @return array{name:string,time:string,eta:?int}|null with GPS what BusWhere says, without it the timetable's next stop */
    private static function next(array $w, int $now, bool $fix): ?array
    {
        if ($fix && ($w['next'] ?? null) !== null) {
            return ['name' => (string) $w['next']['name'], 'time' => (string) $w['next']['time'], 'eta' => $w['next']['etaMin']];
        }
        foreach ($w['stops'] ?? [] as $x) {
            if ($x['ts'] !== null && $x['ts'] > $now) { return ['name' => (string) $x['name'], 'time' => date('H:i', $x['ts']), 'eta' => null]; }
        }
        return null;
    }

    /** "3 घण्टा 20 मिनेट" - the words of bus-live.js */
    public static function span(int $min): string
    {
        $min = max(0, $min);
        if ($min < 60) { return $min . ' मिनेट'; }
        $h = intdiv($min, 60);
        $m = $min % 60;
        return $h >= 48 ? intdiv($h, 24) . ' दिन' : $h . ' घण्टा' . ($m > 0 && $h < 10 ? ' ' . $m . ' मिनेट' : '');
    }

    private static function day(int $ts): string
    {
        return date('j M', $ts) . ', ' . self::DAYS[(int) date('w', $ts)];
    }

    /** @return array{0:string,1:string,2:string,3:string} tone, tag, headline, line under it (plain text) */
    private static function words(array $w): array
    {
        $pl = $w['place'];
        $by = str_contains($pl, ' – ') ? ' को बीचमा' : ' नजिक';   // two stops: no town name was near
        $tt = 'समयतालिका अनुसार · by timetable, not GPS';
        $hm = date('H:i', $w['dep']);
        if ($w['state'] === 'arrived') {
            return $w['sure']
                ? ['done', '🏁 यात्रा सकियो · Arrived', trim($w['end'] . ' पुग्यो'), 'The bus has arrived.']
                : ['done', '🏁 यात्रा सकियो · Journey over', trim($w['end'] . ' पुगिसकेको हुनुपर्छ'), 'Should have arrived · ' . $tt];
        }
        if ($w['live']) {
            return ['live', 'अहिले GPS बाट · LIVE', $pl !== '' ? $pl . $by : 'बस नक्सामा देखिन्छ',
                $w['state'] === 'wait' ? 'बस अझै छुटेको छैन, ' . $hm . ' मा छुट्छ · Not left yet, leaves ' . $hm : 'The bus is near here now'];
        }
        if ($w['old'] && $w['state'] === 'road') {   // before departure its own hour matters, not where it stood
            $seen = date('H:i', $w['fixAt']) . (date('Y-m-d', $w['fixAt']) === date('Y-m-d', $w['now']) ? '' : ', ' . self::day($w['fixAt']));
            return ['old', '⏸ पुरानो GPS · Not live', $pl !== '' ? $pl . $by . ' देखिएको थियो' : 'पहिलेको ठाउँ नक्सामा छ',
                self::span(intdiv($w['now'] - $w['fixAt'], 60)) . ' अघि (' . $seen . ') · Last seen then, not live.'
                . ($w['plan'] !== '' ? ' अहिले ' . $w['plan'] . ' पुगेको हुनुपर्छ, ' . $tt . '.' : '')];
        }
        if ($w['state'] === 'wait') {
            $left = intdiv($w['dep'] - $w['now'], 60);
            return ['tt', '🕐 छुट्न बाँकी · Not left yet', trim($w['city'] . ' बाट ' . $hm . ' मा छुट्छ'),
                self::day($w['dep']) . ($left > 0 ? ' · ' . self::span($left) . ' बाँकी' : '') . ' · Leaves then'];
        }
        return ['tt', '📋 ' . $tt, $w['plan'] !== '' ? $w['plan'] . ' पुगेको हुनुपर्छ' : 'बस बाटोमा छ',
            'बसको GPS आएको छैन, यो समयतालिकाको अनुमान हो · No GPS from the bus; this is what the timetable says.'];
    }

    /** What the script needs of where() - the card's data-w and the answer of partJson(). */
    private static function data(array $w): array
    {
        return array_intersect_key($w, array_flip(['state', 'sure', 'dep', 'delay', 'arr', 'from', 'city', 'end', 'live', 'old', 'place', 'fixAt', 'lat', 'lng', 'plan', 'next', 'now', 'q']));
    }

    /**
     * ticket/view.php?part=bus&pnr=&k=<TRACK key>: the card's facts again, once a minute. /api/whereis.php tells the position; the
     * crew's marks (TripNow) and the name of the place (BusWhere) are only here, so the page keeps saying what the POS board says.
     *
     * @return array{0:int,1:array<string,mixed>} http code, answer
     */
    public static function part(string $pnr, string $key): array
    {
        $b = Security::isValidPnr($pnr) ? Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $pnr]) : null;
        if ($b === null || !WhereIs::linksOn() || !Ticket::checkTrackToken($pnr, $key) || WhereIs::linkExpired($b)) {
            return [404, ['ok' => false]];
        }
        $w = self::where($b);
        if ($w === null) {   // the trip was cancelled, else the ticket itself is no longer valid
            $live = in_array((string) $b['status'], ['confirmed', 'completed'], true);
            return [200, ['ok' => true, 'data' => ['state' => $live ? 'cancelled' : 'changed']]];
        }
        return [200, ['ok' => true, 'data' => self::data($w)]];
    }

    public static function whereCard(array $w): string
    {
        $e = static fn(mixed $v): string => Security::e((string) $v);
        [$tone, $tag, $big, $sub] = self::words($w);
        $n    = $w['next'];
        $late = $w['delay'] > 0 && $w['state'] !== 'arrived' ? '⏰ ' . self::span($w['delay']) . ' ढिला · late' : '';
        $h  = '<section class="card tw ' . $tone . ($w['small'] ? ' small' : '') . '" id="tw" data-w="' . $e(json_encode(self::data($w), JSON_UNESCAPED_UNICODE)) . '">';
        $h .= '<h2>बस कहाँ पुग्यो · Where is the bus</h2><div class="tw-in" aria-live="polite">';
        $h .= '<span class="tw-tag" data-t="tag">' . $e($tag) . '</span><b class="tw-big" data-t="big">' . $e($big) . '</b><p data-t="sub">' . $e($sub) . '</p>';
        $h .= '<p class="tw-late" data-t="late"' . ($late === '' ? ' hidden' : '') . '>' . $e($late) . '</p>';
        $h .= '<p class="tw-next" data-t="next"' . ($n === null ? ' hidden' : '') . '>' . ($n === null ? '' : $e('अब · Next: ' . $n['name'] . ' ' . ($n['eta'] !== null ? '· लगभग ' . self::span((int) $n['eta']) : ($n['time'] !== '' ? '· ' . $n['time'] . ' (तालिका · timetable)' : '')))) . '</p>';
        $h .= '<p class="tw-own" data-t="own" hidden></p></div>';
        if ($w['border'] !== '') {
            $h .= '<p class="tw-line">🛂 रुपैडिहा बोर्डर पुग्यो ' . $e($w['border']) . ' · Reached the border</p>';
        }
        $h .= '<p class="tw-line" data-t="off"' . ($w['off'] === '' ? ' hidden' : '') . '>' . ($w['off'] === 'paused'
            ? '⏸ लाइभ ठाउँ अहिले बन्द गरिएको छ, कार्यालयमा फोन गर्नुहोस् · Live tracking is paused, please call the office.'
            : '🔗 यो यात्राको लाइभ लिङ्क सकियो · The live link of this journey has ended.') . '</p>';
        if ($w['url'] !== '') {
            $h .= '<a class="btn' . ($w['small'] ? '' : ' pri') . '" data-t="go" href="' . $e($w['url']) . '" rel="noopener">🗺️ ' . ($w['small'] ? 'यात्राको दिन बस यहाँ हेर्नुहोस् · Follow the bus' : 'नक्सामा बस हेर्नुहोस् · Watch on the map') . '</a>';
        }
        $h .= '<p class="hint" data-t="ck">हेरिएको · Checked ' . $e(date('H:i', $w['now'])) . ' (भारतको समय · India time)</p>';
        return $h . '</section>';
    }

    /* ---------------- money ---------------- */

    /**
     * Verified money only. null = no money lines (cancelled, or a ticket without a price).
     *
     * @return array{total:float,paid:float,due:float,ask:float,way:string,checking:bool,pay:string}|null
     */
    public static function money(array $b, bool $tripOff = false): ?array
    {
        $st    = (string) ($b['status'] ?? '');
        $total = round((float) ($b['total_amount'] ?? 0), 2);
        if ($total <= 0 || !in_array($st, ['pending', 'confirmed', 'completed'], true)) {
            return null;
        }
        $bid  = (int) $b['id'];
        $paid = AdvancePay::verified($bid);
        $due  = max(0.0, round($total - $paid, 2));
        $out  = ['total' => $total, 'paid' => $paid, 'due' => $due, 'ask' => AdvancePay::dueNow($b, $paid), 'way' => '', 'checking' => false, 'pay' => ''];
        try {
            if ($due <= 0) {
                $s = Ticket::stampFor($bid)['stamp'];
                $out['way'] = $s['state'] === 'paid' && $s['way'] !== '' ? $s['ne'] . ' · ' . $s['en'] : '';
                return $out;
            }
            $cod = (int) ($b['is_cod'] ?? 0) === 1;
            /* money already sent and not checked yet: never ask for it twice (the old pay.php goes straight into the UPI app) */
            $out['checking'] = $st === 'pending' ? SmartPay::hasProof($bid) : ($cod && CodPayClaim::current($bid) !== null);
            $one = Settings::getBool('pay_one_page_on', false);
            $can = $st === 'pending' || ($st === 'confirmed' && ($cod || $one));   // what pay.php takes money for
            if ($can && !$tripOff && !$out['checking'] && $out['ask'] > 0 && ($one || Settings::getString('upi_id', '') !== '')) {
                $out['pay'] = shg_pay_url((string) $b['pnr'], true);
            }
        } catch (Throwable $e) {
            Logger::warning('ticket page money: ' . $e->getMessage(), ['pnr' => (string) $b['pnr']]);   // the three sums are right without it
        }
        return $out;
    }

    public static function moneyCard(array $b, array $m): string
    {
        $e   = static fn(mixed $v): string => Security::e((string) $v);
        $amt = static fn(float $a): string => Security::e(Ticket::money($b, $a));
        $h   = '<section class="card mny"><h2>पैसा · Money</h2>'
             . '<div class="row"><span>जम्मा भाडा · Total</span><b>' . $amt($m['total']) . '</b></div>'
             . '<div class="row"><span>तिरेको · Paid</span><b>' . $amt($m['paid']) . '</b></div>';
        if ($m['due'] <= 0) {
            return $h . '<p class="mny-ok">✅ पूरा तिरिएको · Fully paid' . ($m['way'] !== '' ? '<small>' . $e($m['way']) . '</small>' : '') . '</p></section>';
        }
        $h .= '<div class="row owe"><span>तिर्न बाँकी · Left to pay</span><b>' . $amt($m['due']) . '</b></div>';
        if ($m['checking']) {
            $h .= '<p class="hint">⏳ तपाईंले पठाएको पैसा कार्यालयले जाँच्दैछ, फेरि नतिर्नुहोस् · The office is checking the money you sent. Please do not pay again.</p>';
        } elseif ($m['pay'] !== '') {
            $h .= '<a class="btn pay" href="' . $e($m['pay']) . '" rel="noopener">💳 ' . $amt($m['ask']) . ' तिर्नुहोस् · Pay now</a>'
                . '<p class="hint">कार्यालयले जाँचेपछि मात्र यहाँ "तिरेको" देखिन्छ · It shows as paid here after the office has checked it.</p>';
        } elseif ((string) $b['status'] === 'confirmed') {
            $h .= '<p class="hint">बाँकी पैसा काउन्टर वा बसमा तिर्नुहोस् · Pay the rest at the counter or on the bus.</p>';
        }
        return $h . '</section>';
    }

    /* ---------------- the counter ---------------- */

    /**
     * The counter that cut the ticket, else the head office. Its own address and map only (CounterDesk::slipFacts - a second
     * counter of a town stands somewhere else), never a person's name.
     *
     * @return array{desk:bool,name:string,address:string,tel:string,phone:string,wa:string,map:string,hours:string,photo:string}
     */
    public static function counter(array $b): array
    {
        $code = '';
        $slip = null;
        try {
            $cut  = CutPlace::of($b);
            $code = $cut['kind'] === 'desk' ? $cut['code'] : '';
            $slip = $code !== '' ? CounterDesk::slipFacts($code) : null;
        } catch (Throwable $e) {
            $slip = null;
        }
        $all = CounterDesk::publicOffices();
        $pub = null;
        foreach ($all as $o) {
            if ($slip !== null ? $o['code'] === $slip['code'] : $o['kind'] === 'head') { $pub = $o; break; }
        }
        if ($slip === null) {
            $co = Settings::companyFor();
            $ph = Settings::officePhone();
            $pub = ($pub ?? []) + ['nameNe' => '', 'label' => '', 'address' => '', 'addressNe' => '', 'hours' => '', 'mapUrl' => '', 'officePhoto' => '', 'officePhotoKind' => ''];
            return ['desk' => false, 'name' => trim($pub['nameNe'] . ' · ' . ($pub['label'] !== '' ? $pub['label'] : (string) ($co['name'] ?? APP_NAME)), ' ·'),
                'address' => $pub['addressNe'] !== '' ? $pub['addressNe'] : ($pub['address'] !== '' ? $pub['address'] : trim((string) ($co['address'] ?? ''))),
                'tel' => CounterDesk::firstDial($ph, 'IN'), 'phone' => $ph, 'wa' => Settings::officeWhatsApp(), 'map' => self::pin($pub['mapUrl']), 'hours' => $pub['hours'],
                'photo' => $pub['officePhotoKind'] === 'photo' ? ImgSmall::path($pub['officePhoto'], 640) : ''];
        }
        $row   = CounterDesk::get($slip['code']) ?? [];
        $np    = (string) ($row['country'] ?? '') === 'NP' ? 'NP' : 'IN';
        $first = count(array_filter($all, static fn(array $o): bool => $pub !== null && $o['city'] === $pub['city'])) === 1;   // a town's picture or pin may stand for its only counter
        $tel   = $slip['phone'] !== '' ? CounterDesk::firstDial($slip['phone'], $np) : '';
        $wa    = CounterDesk::firstDial(trim((string) ($row['whatsapp'] ?? '')), $np);
        $own   = CounterDesk::cleanPhotoPath((string) ($row['office_photo'] ?? '')) !== '';
        $addr  = $slip['address'];
        if ($addr === '' && $pub !== null && $first && $pub['address'] !== '') { $addr = $pub['addressNe'] !== '' ? $pub['addressNe'] : $pub['address']; }
        return ['desk' => true,
            'name' => trim(trim((string) ($row['name_ne'] ?? '')) . ' · ' . $slip['name'], ' ·'), 'address' => $addr,
            'tel' => $tel !== '' ? $tel : (string) ($pub['tel'] ?? ''), 'phone' => $tel !== '' ? $slip['phone'] : (string) ($pub['phone'] ?? ''),
            'wa' => $wa !== '' ? $wa : (string) (($pub['wa'] ?? '') !== '' ? $pub['wa'] : $tel),
            'map' => $slip['map'] !== '' ? $slip['map'] : ($first ? self::pin((string) $pub['mapUrl']) : ''), 'hours' => trim((string) ($row['hours'] ?? '')),
            'photo' => $pub !== null && $pub['officePhotoKind'] === 'photo' && ($own || $first) ? ImgSmall::path((string) $pub['officePhoto'], 640) : ''];
    }

    /** A map link that names a point; a mere town search ("query=Surat India") is no address. */
    private static function pin(string $url): string
    {
        return preg_match('/^https:\/\//', $url) === 1 && preg_match('/[?&]query=[^&]*[a-z]{3}/i', $url) !== 1 ? $url : '';
    }

    public static function counterCard(array $c, string $pnr): string
    {
        $e = static fn(mixed $v): string => Security::e((string) $v);
        $h = '<section class="card ctr"><h2>' . ($c['desk'] ? '🏪 टिकट काटेको काउन्टर · Your counter' : '🏢 हाम्रो कार्यालय · Our office') . '</h2>';
        if ($c['photo'] !== '') {
            $h .= '<img class="ph" src="' . $e($c['photo']) . '" alt="' . $e($c['name']) . '" width="640" height="360" loading="lazy" decoding="async">';
        }
        $h .= '<b class="nm">' . $e($c['name']) . '</b>' . ($c['address'] !== '' ? '<p>' . $e($c['address']) . '</p>' : '') . ($c['hours'] !== '' ? '<p>🕘 ' . $e($c['hours']) . '</p>' : '');
        $a = '';
        if ($c['tel'] !== '') { $a .= '<a class="btn" href="tel:+' . $e($c['tel']) . '">📞 <span>कल · Call<small>' . $e($c['phone']) . '</small></span></a>'; }
        if ($c['wa'] !== '')  { $a .= '<a class="btn wa" href="https://wa.me/' . $e($c['wa']) . '?text=' . $e(rawurlencode('Namaste, ticket ' . $pnr)) . '" target="_blank" rel="noopener">💬 WhatsApp</a>'; }
        if ($c['map'] !== '') { $a .= '<a class="btn" href="' . $e($c['map']) . '" target="_blank" rel="noopener">📍 नक्सा · Map</a>'; }
        return $h . ($a !== '' ? '<div class="acts">' . $a . '</div>' : '') . '</section>';
    }

    /* ---------------- the bus ---------------- */

    /**
     * @param array<string,mixed>|null $line SiteFacts::publicBusForBooking()
     * @return array{line:?array,number:string,photo:string,driver:string,driverTel:string,early:bool}|null null = nothing known
     */
    public static function bus(array $b, ?array $line, ?int $now = null): ?array
    {
        $now = $now ?? time();
        if (!in_array((string) ($b['status'] ?? ''), ['confirmed', 'pending', 'completed'], true)) {
            return null;
        }
        $l = Database::fetch(
            "SELECT l.travel_date, s.id AS sid, s.status, bu.bus_number FROM booking_legs l JOIN schedules s ON s.id = l.schedule_id JOIN routes r ON r.id = s.route_id
               LEFT JOIN buses bu ON bu.id = COALESCE(s.bus_id, r.bus_id) WHERE l.booking_id = :b ORDER BY (l.leg_type = 'outbound') DESC, l.id LIMIT 1", ['b' => (int) $b['id']]);
        if ($l === null || (string) $l['status'] === 'cancelled') {
            return null;
        }
        $today = date('Y-m-d', $now);
        $out = ['line' => $line, 'number' => $line !== null ? $line['number'] : SiteFacts::realBusNumber(Fleet::publicNumber((string) ($l['bus_number'] ?? ''))),   // the plate the tracker shows anyway
                'photo' => '', 'driver' => '', 'driverTel' => '', 'early' => (string) $l['travel_date'] > $today];
        try {
            $ph = BusPhoto::forSchedule((int) $l['sid']);
            $out['photo'] = $ph !== '' ? ImgSmall::path($ph, 960) : '';
            /* the driver's number: the rule of the WhatsApp bot (WaLocal::busCrew) - a real ticket, the travel day and the day after, its switch */
            if ((string) $b['status'] === 'confirmed' && in_array((string) $l['travel_date'], [$today, date('Y-m-d', strtotime('-1 day', $now))], true) && Settings::getBool('wa_driver_phone_on', true)) {
                require_once __DIR__ . '/driverlist.php';
                $p = (string) DriverList::crewFor((int) $l['sid'])['phone'];
                $out['driverTel'] = CounterDesk::firstDial($p, 'IN');
                $out['driver']    = $out['driverTel'] !== '' ? $p : '';
            }
        } catch (Throwable $e) {
            Logger::warning('ticket page bus card: ' . $e->getMessage(), ['pnr' => (string) $b['pnr']]);
        }
        return $line === null && $out['number'] === '' && $out['photo'] === '' && $out['driver'] === '' ? null : $out;
    }

    public static function busCard(array $x, string $pnr): string
    {
        $e = static fn(mixed $v): string => Security::e((string) $v);
        $h = '<section class="card busc">';
        if ($x['photo'] !== '') {
            $h .= '<img class="ph" src="' . $e($x['photo']) . '" alt="बस · Bus ' . $e($x['number']) . '" width="960" height="540" loading="lazy" decoding="async">';
        }
        if ($x['line'] !== null) {
            $l  = $x['line'];
            $nm = SiteFacts::busLineLabel($l);
            $h .= '<div class="row bus-line"><span>तपाईंको बस · Your bus</span><b>' . $e($nm) . ($l['number'] !== '' ? '<small>' . $e($l['number']) . '</small>' : '') . '</b></div><div class="bus-acts">'
                . '<a class="btn wa" href="https://wa.me/' . $e($l['wa']) . '?text=' . $e(rawurlencode('Namaste ' . $nm . ' bus staff, ticket ' . $pnr)) . '" target="_blank" rel="noopener" aria-label="WhatsApp ' . $e($nm) . '">💬 WhatsApp</a>'
                . '<a class="btn" href="tel:+' . $e($l['tel']) . '" aria-label="Call ' . $e($nm) . '">📞 Call · कल</a></div>';
        } elseif ($x['number'] !== '' || $x['photo'] !== '') {
            $h .= '<div class="row"><span>तपाईंको बस · Your bus</span><b>' . $e($x['number'] !== '' ? $x['number'] : 'नम्बर यात्राको दिन') . '</b></div>';
        }
        if ($x['driver'] !== '') {
            $h .= '<a class="btn" href="tel:+' . $e($x['driverTel']) . '">🚌 <span>चालकलाई फोन · Call the driver<small>+' . $e(preg_replace('/^(91|977)(\d{5})(\d+)$/', '$1 $2 $3', $x['driverTel'])) . '</small></span></a>';
        }
        if ($x['early']) {
            $h .= '<p class="hint">बस फेरिन सक्छ, यात्राको दिन फेरि हेर्नुहोस् · The bus can change; look again on the travel day.</p>';
        }
        return $h . '</section>';
    }
}
