<?php
/**
 * includes/seattable.php - one bus, one date, one row per seat (sw1, 2 Jan 2027).
 *
 * Owner: "एक बस र मितिको एउटै table, एक सिट एक लाइन। जोड टिकट, चलानी र हिसाबसँग रुपैयाँसम्म मिल्ने।"
 *
 * Nothing is counted here: every passenger and every rupee comes from ChalaniPng::departureMoney(), the chalani's own figures.
 * This only lays them out by seat and adds who cut the ticket (booked_by_admin_id) and in whose account it is (sold_by_admin_id).
 * A counter or an agent reads its own sales; another's seat says only that it is taken.
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Forbidden'); }

foreach (['seats', 'chalanipng', 'counterdesk', 'opshub', 'qr', 'pdf', 'ticket', 'bookingchannel', 'soldvia'] as $f) { require_once __DIR__ . '/' . $f . '.php'; }

final class SeatTable
{
    public const STATE = ['sold' => 'बिक्यो', 'wait' => 'पैसा पर्खँदै', 'hold' => 'समातेको', 'shut' => 'रोकेको', 'free' => 'खाली', 'other' => 'बिक्यो'];

    /** @return list<array<string,mixed>> the buses of a day */
    public static function buses(string $date): array
    {
        return Database::fetchAll(
            "SELECT s.id, s.slot, s.status, r.id AS route_id, r.from_city, r.to_city, COALESCE(s.dep_time_override, r.dep_time) AS dep, bu.bus_number, bu.bus_name
               FROM schedules s JOIN routes r ON r.id = s.route_id LEFT JOIN buses bu ON bu.id = COALESCE(s.bus_id, r.bus_id)
              WHERE s.travel_date = :d AND s.status <> 'cancelled' ORDER BY dep, s.slot, s.id", ['d' => $date]);
    }

    private static function stop(string $s): string
    {
        return trim((string) preg_replace(['/\s*\[[^\]]*\]\s*/u', '/\s*@.*$/u', '/\s{2,}/u'], [' ', '', ' '], $s)) ?: trim($s);
    }

    /** The agent the sale is credited to; the company's own sales belong to the counter that made them, else to the company. */
    private static function account(array $c, string $desk): string
    {
        $sold = (int) ($c['sold_by_admin_id'] ?? 0);
        if ($sold > 0 && $sold !== SoldVia::companyId() && (string) ($c['acc_role'] ?? '') === 'agent') {
            return trim((string) ($c['acc'] ?? '')) ?: (string) ($c['accu'] ?? '');
        }
        return $desk !== '' ? $desk : 'कम्पनी';
    }

    /**
     * @param string $order 'seat' = every seat of the bus; 'stop' = the passengers in route order (the chalani)
     * @param bool $all read every sale whoever asks (crew and office paper); false = by the person signed in
     * @return array{rows:list<array<string,mixed>>,sum:array<string,float|int>,desks:list<array<string,string>>,lack:list<string>,clash:list<string>}
     */
    public static function of(int $sid, string $order = 'seat', bool $all = false): array
    {
        $dm    = ChalaniPng::departureMoney($sid, null, $order === 'stop' ? 'stop' : 'seat');
        $coach = Seats::effectiveCoach(Seats::scheduleById($sid), Database::fetch('SELECT r.* FROM routes r JOIN schedules s ON s.route_id = r.id WHERE s.id = :s', ['s' => $sid]));
        $ids   = array_values(array_unique(array_map(static fn(array $r): int => (int) $r['booking_id'], $dm['rows'])));
        $cut   = [];
        if ($ids !== []) {
            $by = CounterDesk::hasColumn('bookings', 'booked_by_admin_id') ? 'b.booked_by_admin_id' : 'NULL';
            foreach (Database::fetchAll("SELECT b.id, b.source, b.sold_by_admin_id, b.total_amount, " . (BookingChannel::hasTagColumn() ? 'b.channel_tag' : 'NULL') . " AS tag, a.full_name AS who, a.username AS whou, s.full_name AS acc, s.username AS accu, s.role AS acc_role,
                (SELECT COALESCE(SUM(pv.amount), 0) FROM payments pv WHERE pv.booking_id = b.id AND pv.method = 'cash' AND pv.status = 'verified' AND pv.verified_by = b.sold_by_admin_id) AS self_cash FROM bookings b
                LEFT JOIN admins a ON a.id = $by LEFT JOIN admins s ON s.id = b.sold_by_admin_id WHERE b.id IN (" . implode(',', $ids) . ')') as $c) {
                $cut[(int) $c['id']] = $c;
            }
        }
        $end   = (string) Database::scalar('SELECT r.to_city FROM routes r JOIN schedules s ON s.route_id = r.id WHERE s.id = :s', ['s' => $sid], '');      // no drop chosen = the last stop, as the crew's chalani says
        $scope = Auth::bookingScopeAdminId();
        $mine  = [];
        foreach ($ids as $i) {
            $mine[$i] = $all || (CounterDesk::bookingVisible($i) && ($scope === null || (int) ($cut[$i]['sold_by_admin_id'] ?? 0) === $scope));
        }
        $sum  = ['seats' => 0, 'sold' => 0, 'free' => 0, 'hold' => 0, 'shut' => 0, 'fare' => 0.0, 'cash' => 0.0, 'online' => 0.0, 'agent' => 0.0, 'balance' => 0.0];
        $on   = [];
        $rows = [];
        $left = [];
        $rest = [];      // what rounding left over, carried to the booking's next seat
        $clash = [];
        $desks = [];
        /* nobody signed in = the passenger; an office or counter ticket with nobody written on it is never given a name */
        $src = ['web' => 'आफैँ, वेबसाइट', 'app' => 'आफैँ, App', 'whatsapp' => 'आफैँ, WhatsApp', 'messenger' => 'आफैँ, Facebook', 'facebook' => 'आफैँ, Facebook'];
        $how = static fn(array $c, array $r): string => $src[strtolower((string) ($c['tag'] ?? ''))] ?? ($src[strtolower((string) $r['source'])] ?? 'लेखिएको छैन');
        $npr = ['fare' => 0.0, 'cash' => 0.0, 'online' => 0.0, 'agent' => 0.0, 'balance' => 0.0]; $inr = $npr;
        foreach ($dm['rows'] as $r) {
            $bid  = (int) $r['booking_id'];
            $mode = (string) ($r['booking_mode'] ?: 'sharing');
            $c    = $cut[$bid] ?? [];
            $row  = ['seat' => Seats::displayLabel((string) $r['seat_no'], $coach, $mode), 'state' => 'other', 'n' => 1];
            $beds = Seats::physicalSeats((string) $r['seat_no'], $mode, $coach) ?: [(string) $r['seat_no']];
            $row['n'] = count($beds);
            if ($mine[$bid] ?? false) {
                $m    = ($dm['money'])($r);
                $fare = $m['ticket'] + $m['extra'];
                $st   = (string) ($dm['state'][$bid] ?? 'due');
                /* of which: cash the agent took himself and nobody has ticked as handed in; cash a counter took on his code is the counter's */
                $self = (float) ($c['self_cash'] ?? 0);
                $all1 = max(0.01, (float) ($c['total_amount'] ?? 0));
                $part = $self > 0 ? $self * $fare / $all1 + ($left[$bid] ?? 0.0) : 0.0;
                $left[$bid] = $part - round($part);
                $held = (string) ($c['acc_role'] ?? '') !== 'agent' ? 0.0 : ($st === 'agent' ? ($self > 0 || (string) ($r['cod_holder'] ?? '') === 'agent' ? max(0.0, round($fare - $m['online'], 2)) : 0.0) : ($self < $all1 - 0.5 ? round($part) : 0.0));
                $desk = strtoupper(trim((string) ($r['counter_code'] ?? '')));
                $d    = $desk !== '' ? CounterDesk::get($desk) : null;
                $row  = ['state' => $r['booking_status'] === 'pending' ? 'wait' : 'sold', 'pnr' => (string) $r['pnr'], 'name' => (string) $r['full_name'], 'phone' => isPlaceholderPhone((string) $r['contact_phone']) ? '' : (string) $r['contact_phone'],
                    'from' => self::stop((string) $r['boarding_stop']), 'to' => self::stop((string) $r['drop_stop']) ?: $end, 'boarded' => !empty($r['boarded_at']), 'fare' => $fare, 'cash' => $m['cash'], 'online' => $m['online'], 'agent' => $held,
                    'balance' => in_array($st, ['agent', 'paid'], true) ? 0.0 : max(0.0, round($fare - $m['cash'] - $m['online'], 2)), 'pay' => ChalaniPng::payModeLabel((string) ($dm['pmBook'][$bid] ?? '')),
                    'who' => trim((string) ($c['who'] ?? '')) ?: (trim((string) ($c['whou'] ?? '')) ?: $how($c, $r)), 'desk' => $d !== null ? (string) $d['name'] : '',
                    'account' => self::account($c, $d !== null ? (string) $d['name'] : '')] + $row;
                /* a sale a Nepal counter took in NPR: the rupees frozen on the ticket, shared the same way; never added to INR */
                $k2 = (string) ($r['fx_currency'] ?? '') === 'NPR' && (float) ($r['fx_total'] ?? 0) > 0 && (float) ($c['total_amount'] ?? 0) > 0 ? (float) $r['fx_total'] / (float) $c['total_amount'] : 0.0;
                $row['npr'] = [];
                foreach (array_keys($inr) as $k) {
                    $sum[$k] += $row[$k];
                    if ($k2 > 0) { $v = $row[$k] * $k2; $row['npr'][$k] = round($v + ($rest[$bid][$k] ?? 0.0)); $rest[$bid][$k] = ($rest[$bid][$k] ?? 0.0) + $v - $row['npr'][$k]; $npr[$k] += $row['npr'][$k]; } else { $inr[$k] += $row[$k]; }
                }
                if ($desk !== '') { $desks[$desk] = true; }
            }
            $sum['sold'] += $row['n'];
            foreach ($beds as $b) {
                if (isset($on[$b])) { $clash[] = $row['seat']; }
                $on[$b] = $row;
            }
            $rows[] = $row;
        }
        $beds = Seats::seatIdsForSchedule($sid);
        $sum['seats'] = count($beds);
        $held = array_flip(Seats::lockedSeats($sid));
        $shut = array_flip(Seats::blockedSeats($sid));
        $twin = $coach === 'sleeper' ? array_flip(Seats::usedNames($sid, 'sharing')) : [];      // empty, but a sold cabin has its name: cannot be sold
        if ($order !== 'stop') {
            $out = [];
            $put = [];
            foreach ($beds as $b) {
                if (isset($on[$b])) {
                    $k = $on[$b]['seat'] . '|' . ($on[$b]['pnr'] ?? '');
                    if (!isset($put[$k])) { $put[$k] = true; $out[] = $on[$b]; }
                } else {
                    $st = isset($held[$b]) ? 'hold' : (isset($shut[$b]) || isset($twin[$b]) ? 'shut' : 'free');
                    $sum[$st]++;
                    $out[] = ['seat' => Seats::displayLabel($b, $coach), 'state' => $st, 'n' => 1];
                }
            }
            foreach (array_diff_key($on, array_flip($beds)) as $x) { $out[] = $x; }      // an extra seat outside the map is never hidden
            usort($out, static fn(array $x, array $y): int => strnatcmp((string) $x['seat'], (string) $y['seat']));
            $rows = $out;
        } else {
            $sum['free'] = max(0, $sum['seats'] - $sum['sold']);
            $rows = array_values(array_filter($rows, static fn(array $x): bool => $x['state'] !== 'other'));
        }
        /* each counter's own name, person, number and place, as that counter filled them in; what is missing is said, never guessed */
        $list = []; $lack = [];
        foreach (array_keys($desks) as $code) {
            $f = CounterDesk::slipFacts((string) $code);
            if ($f === null) { continue; }
            $d = (array) CounterDesk::get((string) $code);
            $own = Ticket::mapLink((string) ($d['map_url'] ?? '')) ?: ((float) ($d['lat'] ?? 0) !== 0.0 && (float) ($d['lng'] ?? 0) !== 0.0 ? Ticket::mapLink(['lat' => (float) $d['lat'], 'lng' => (float) $d['lng']]) : '');
            $man = (string) Database::scalar("SELECT a.full_name FROM admins a JOIN admin_profiles p ON p.admin_id = a.id WHERE a.role = 'counter' AND a.is_active = 1 AND p.counter_code = :c ORDER BY a.id LIMIT 1", ['c' => (string) $code], '');
            $list[] = ['code' => (string) $code, 'name' => (string) $d['name'], 'person' => $man, 'phone' => (string) $f['phone'], 'map' => $own];
            $miss = array_keys(array_filter(['मान्छेको नाम' => $man === '', 'मोबाइल' => $f['phone'] === '', 'लोकेसन' => $own === '']));
            if ($miss !== []) { $lack[] = $d['name'] . ': ' . implode(', ', $miss) . ' छैन'; }
        }
        /* how often a visitor held this berth without buying it (sw1) */
        $tries = [];
        if (CounterDesk::hasColumn('seat_watch', 'visitor')) {
            foreach (Database::fetchAll("SELECT seats FROM seat_watch WHERE schedule_id = :s AND stage <> 'sold' AND seats <> ''", ['s' => $sid]) as $w) {
                foreach (explode(',', (string) $w['seats']) as $b) { $l = Seats::displayLabel($b, $coach); $tries[$l] = ($tries[$l] ?? 0) + 1; }
            }
        }
        $gone = [];
        foreach (Database::fetchAll("SELECT b.id, b.pnr, b.sold_by_admin_id, b.booking_mode, p.seat_no, p.full_name, b.cancelled_at FROM booking_passengers p JOIN bookings b ON b.id = p.booking_id JOIN booking_legs l ON l.id = p.leg_id
            WHERE l.schedule_id = :s AND b.status = 'cancelled' ORDER BY b.id, p.id", ['s' => $sid]) as $g) {
            if ($all || (CounterDesk::bookingVisible((int) $g['id']) && ($scope === null || (int) $g['sold_by_admin_id'] === $scope))) {
                $gone[] = ['seat' => Seats::displayLabel((string) $g['seat_no'], $coach, (string) ($g['booking_mode'] ?: 'sharing')), 'pnr' => (string) $g['pnr'], 'name' => (string) $g['full_name'], 'at' => (string) $g['cancelled_at']];
            }
        }
        return ['inr' => $inr, 'npr' => $npr, 'tries' => $tries, 'gone' => $gone, 'rows' => $rows, 'sum' => $sum, 'desks' => $list, 'lack' => $lack, 'clash' => array_values(array_unique($clash))];
    }
}
