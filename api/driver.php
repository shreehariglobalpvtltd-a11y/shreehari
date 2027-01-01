<?php
/**
 * =====================================================================
 *  /api/driver.php - the driver app's only door (20 Oct 2026).
 *  (driver/ app, includes/livetrips.php, includes/driverauth.php)
 *
 *    POST {action:'login', phone, pin}      -> {token, driver}   (driver.role: driver / co-driver / conductor / host
 *                                              - a conductor shares the bus location exactly like the driver)
 *    GET  ?action=me                         -> {driver, trip, trips[], pingSec}
 *    POST {action:'start', scheduleId}       -> {trip}
 *    POST {action:'ping', tripId, points[], battery?}  -> {ack, stored, moved}
 *                                              (battery {pct, charging}: TripEvents::noteBattery, optional)
 *                                              (26 Nov 2026: me / start / ping also answer netTimeoutSec, clockFix and,
 *                                               while clockFix is on, nowMs = this server's clock - the web app
 *                                               measures its phone's clock against it and sends real fix times)
 *    POST {action:'end', tripId}             -> {}
 *    POST {action:'logout'}                  -> {}
 *
 *  15 Nov 2026 (includes/tripevents.php, table driver_events):
 *    GET  ?action=trip&tripId=N              -> {nav, manifest, rest, recent, startedTs, now}
 *    POST {action:'event', tripId, kind, stop?, minutes?, note?, lat?, lng?, t?}
 *                                            -> {event, repeat, alert, nav?, rest?}
 *         kind: stop_reached | delay | breakdown | sos | rest_start | rest_end.
 *         SOS / breakdown tell the owner + office at once (bell + WhatsApp).
 *    `me` also carries crew {actions, speedWarnKmh, restSoftMin, …, officeTel}.
 *
 *    POST {action:'pair', code}             -> {token, driver}   (one-time office link / QR, no PIN)
 *
 *  30 Nov 2026 (crew1, owner: "बसको लोकेसन स्टाफको आफ्नै मोबाइलबाट"):
 *    `me`  - when this phone runs no trip, the crew's OWN bus's departure starts by itself
 *            (LiveTrips::autoTripFor: drivers.bus_id / buses.default_driver_id / the trip's
 *            driver_id; never an ended trip, never a trip another live phone holds; switch
 *            driver_auto_trip_on). trips[] = the crew's own departures first, each with mine.
 *            crew += {autoNav, collect, expense, expenseCategories[{key,ne,en}], busId, busName,
 *            busNumber} (officePhone = for display, officeTel = '+' digits to dial).
 *    `trip` - manifest pax rows carry pay {pnr, due, dueLabel, state, url} on the FIRST seat of
 *            each booking still owing (switch driver_collect_on); totals.dueSum (INR) + dueCount.
 *            The app only shows the pay link / QR; the office confirms money, never the app.
 *    POST {action:'busping', points[], battery?}   -> {stored, busId, parkSec, trip}
 *            no trip running: the bus's parked place from its crew phone (bus_crew_fix, newest
 *            only, never logged); a departure that became due is started and returned in trip.
 *            (switch driver_busping_on)
 *    POST {action:'expense', tripId, category, amount, currency ('INR'|'NPR'), litres?, note?} -> {id}
 *            a trip cost on THIS phone's trip, for the office to review (TripExpense::addByDriver;
 *            switches driver_expense_on + trip_expenses_on).
 *
 *  30 Nov 2026 (ops1, owner: "ड्राइभर/कन्डक्टरले यात्रुलाई खबर - मोबाइल बजोस्"):
 *    POST {action:'announce', tripId, kind, minutes?, text?} -> {id, sent, dup}
 *            kind: meal | tea | toilet | fuel | late | board_back | border | halt_over | custom;
 *            JourneyNotify::announce on THIS phone's running trip (10 per 10 min per phone;
 *            switch trip_announce_on). `me`.crew += {announce, announceKinds[{key,ne,en,hi,icon,minutes[]}]}.
 *
 *  26 Dec 2026 (app1226): start with askTakeover:1 (the web page) answers 409 + fields.need = 'takeover' while another live phone
 *    runs that departure; the same call without it takes the trip over, as the native app always did.
 *    POST {action:'release', tripId} -> "wrong bus": the phone leaves the departure without ending it.
 *
 *  Every action but login / pair needs the device token (X-Driver-Token). No
 *  session cookie is read or written, so no CSRF token is needed: a page on
 *  another site cannot read the token out of the driver's phone.
 *
 *  A driver can only ever write the trip HIS phone started - ping and end
 *  check that the trip's device_id is this device.
 * ===================================================================== */

declare(strict_types=1);

if (!defined('SHG_APP')) {   // av1: api/v2/h/driver.php runs this file in-process
    define('SHG_APP', true);
}
/* 2 Dec 2026 (wc1 SRV-1): the phones keep no cookie, so every ping / busping / me opened a new
   PHP session file. This only ASKS for no session: bootstrap.php honours it only while the
   setting api_stateless_on is on (off = a session as before). The driver is known by the
   X-Driver-Token header (DriverAuth), never by the PHP session. */
if (!defined('SHG_STATELESS')) {
    define('SHG_STATELESS', true);
}
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/etaalerts.php';
require_once INCLUDE_PATH . '/livetrips.php';
require_once INCLUDE_PATH . '/tripcrew.php';
require_once INCLUDE_PATH . '/driverauth.php';
require_once INCLUDE_PATH . '/tripevents.php';
require_once INCLUDE_PATH . '/tripexpense.php';
require_once INCLUDE_PATH . '/journeynotify.php';
require_once INCLUDE_PATH . '/crewinbox.php';   // ops3: office -> crew messages (alerts[])
require_once INCLUDE_PATH . '/crewduty.php';    // ops4: the crew's duty window (#36)

header('X-Content-Type-Options: nosniff');

try {
    Response::$maxInputBytes = 96 * 1024;   // 300 points ≈ 30 KB
    /* wc1 (DRV-1): the app gzips a big body only after the server said gzipIn:true. If the office
       switched driver_gzip_in_on off since, say 415 (not a silent "unknown action"): the app 1.7.0
       then turns gzip off and sends the same body plain at once. */
    if (strtolower(trim((string) ($_SERVER['HTTP_CONTENT_ENCODING'] ?? ''))) === 'gzip'
        && !Settings::getBool('driver_gzip_in_on', false)) {
        Response::error('Send this without gzip.', 415);
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $action = (string) Response::field('action', $method === 'GET' ? 'me' : '');

    if (!LiveTrips::enabled()) {
        Response::error('The driver app is switched off by the office.', 503);
    }
    if (!LiveTrips::available()) {
        Response::error('The driver app is not set up on this server yet.', 503);
    }

    /* ---------------- connect by link / QR (19 Nov 2026) ---------------- */
    if ($action === 'pair') {
        if ($method !== 'POST') { Response::error('Method not allowed.', 405); }
        Security::requireRateLimit('driver_pair', Security::clientIp(), 10, 600);
        $ua  = Security::clean((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 160);
        $res = DriverAuth::pairRedeem(Security::clean((string) Response::field('code', ''), 40), $ua);
        if ($res === null) {
            Response::error('यो लिंक पुरानो वा प्रयोग भइसकेको छ — कार्यालयसँग नयाँ माग्नुहोस् · This link is used or expired: ask the office for a new one.', 401);
        }
        Response::success(['token' => $res['token'], 'driver' => [
            'name' => (string) $res['driver']['full_name'], 'phone' => (string) $res['driver']['phone'],
            'role' => (string) ($res['driver']['role'] ?? 'driver'),
        ]]);
    }

    /* ---------------- sign in ---------------- */
    if ($action === 'login') {
        if ($method !== 'POST') { Response::error('Method not allowed.', 405); }
        $phone = Security::clean((string) Response::field('phone', ''), 20);
        $pin   = Security::clean((string) Response::field('pin', ''), 64);   // 25 Nov 2026: a PIN or a password (FirstName@2026)
        Security::requireRateLimit('driver_login', Security::clientIp(), 10, 600);
        /* 16 Nov 2026: 5 tries per phone in 15 minutes, then that phone waits 15 minutes. The old
           6 per 10 minutes never locked, so a 4-digit PIN could be walked through in days.
           Failed tries are audited in DriverAuth::login (driver.app_login_fail). */
        $tooMany = 'धेरै पटक प्रयास भयो — १५ मिनेटपछि फेरि, वा कार्यालयलाई PIN बदल्न भन्नुहोस् · Too many tries: wait 15 minutes, or ask the office to reset your PIN.';
        /* 29 Nov 2026 (fx5): "12", "012", "0012", "D12" all open driver 12, and each spelling had its own
           5 tries. Now the wait is on the driver the text opens ('d:<id>', shared with the easy-login
           door, wrong tries only); text that opens nobody counts every try under its canonical form.
           Switch login_lock_by_account_on (default ON - security fix) = 0 -> the old per-spelling bucket. */
        require_once INCLUDE_PATH . '/easylogin.php';
        $byAcct  = EasyLogin::lockByAccountOn();
        $lockKey = '';
        if (!$byAcct) {
            if (!Security::rateLimit('driver_login_phone', normalisePhone($phone) ?: ('n' . preg_replace('/\D/', '', $phone)), 5, 900, 900)) {   // a driver number has its own bucket
                Response::error($tooMany, 429);
            }
        } else {
            $who     = EasyLogin::findDriver($phone);
            $lockKey = EasyLogin::lockKey('driver', $phone, $who);
            if ($who === null) {
                if (!Security::rateLimit('driver_login_phone', $lockKey, 5, 900, 900)) {
                    Response::error($tooMany, 429);
                }
                $lockKey = '';   // counted above
            } elseif (!EasyLogin::precount($lockKey)) {   // fx5 review: counted BEFORE the PIN check, one atomic step (a burst gets 5 guesses, not 30)
                Logger::audit('driver.app_login_locked', 'driver', (string) $who['id'], null, null, 'driver app: waiting after 5 wrong tries');
                Response::error($tooMany, 429);
            }
        }
        $ua  = Security::clean((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 160);
        $res = DriverAuth::login($phone, $pin, $ua);
        if ($lockKey !== '') {
            if ($res === null) {
                EasyLogin::failed($lockKey);   // the 5th wrong PIN starts the 15-minute wait
            } else {
                EasyLogin::refund($lockKey);   // a right PIN costs nothing
            }
        }
        if ($res === null) {
            Response::error('मोबाइल/नम्बर वा पासवर्ड मिलेन · Mobile / number or password is wrong. Ask the office to reset it.', 401);
        }
        Response::success(['token' => $res['token'], 'driver' => [
            'name' => (string) $res['driver']['full_name'], 'phone' => (string) $res['driver']['phone'],
            'role' => (string) ($res['driver']['role'] ?? 'driver'),
        ]]);
    }

    $token  = DriverAuth::requestToken();
    $driver = DriverAuth::current($token);
    if ($driver === null) {
        Response::error('Please sign in again.', 401);
    }

    if ($action === 'logout') {
        DriverAuth::logout($token);
        Response::success();
    }

    /* 26 Nov 2026 (fx1): the web app gives a stuck request up after this many seconds
       (0 = never, as before). It rides on answers the app already reads; the native
       app ignores a field it does not know. */
    $netTimeout = max(0, min(120, Settings::getInt('driver_net_timeout_sec', 20)));
    /* A phone whose clock is wrong was never live ("position is 10 min old" for a fix taken now).
       While this switch is on the answers carry the server's clock; the web app works out how far
       its phone is off and sends each fix with its real time (driver/index.php fixTime). The
       points are taken exactly as sent, as always. Off = no clock in the answers, the app sends
       the phone's own times as before. */
    $clockFix   = Settings::getBool('driver_clock_fix_on', true);
    $appNet     = static fn(): array => ['netTimeoutSec' => $netTimeout, 'clockFix' => $clockFix]
        + ($clockFix ? ['nowMs' => (int) round(microtime(true) * 1000)] : []);
    /* 2 Dec 2026 (wc1, driver app 1.7.0): how the native app uses the network and the battery.
       In `me` they ride in crew; start / ping / busping carry them as `net`, so a running phone
       follows a change without the screen open. All off / 0 = the 1.6.0 behaviour; an older
       app ignores them.
         netBackoff  driver_net_backoff_on  wait longer after each failed send (with jitter,
                     Retry-After honoured), skip sends while the phone has no network, send at
                     once when it comes back, drain a dead-zone backlog every 3 s, write the
                     queue file at most once a minute
         parkSec     driver_park_sec        the parked-bus share sends at most this often (0 = pingSec)
         gzipIn      driver_gzip_in_on      big bodies may come gzipped (Response::input unzips)
         batterySave driver_battery_save_on compass only below ~8 km/h, screen polls stop while
                     the app is in the background
         updateCard  driver_update_card_on  the app asks /api/app-version.php?app=driver and shows
                     "new version" when its versionCode is higher (admin/driver-app.php fills it) */
    $netCfg = static fn(): array => [
        'netBackoff'  => Settings::getBool('driver_net_backoff_on', false),
        'parkSec'     => max(0, min(600, Settings::getInt('driver_park_sec', 0))),
        'gzipIn'      => Settings::getBool('driver_gzip_in_on', false),
        'batterySave' => Settings::getBool('driver_battery_save_on', false),
        'updateCard'  => Settings::getBool('driver_update_card_on', false),
    ];
    /* ops3 (owner 1 Dec): the office's messages + the SOS "office has seen it" reply ride in every
       me / ping / busping answer; the app (1.2.0+) rings each id once on its alert channel */
    $crewAlerts = static function () use ($driver): array {
        try {
            return CrewInbox::forDriver((int) $driver['driverId']);
        } catch (Throwable $e) {
            return [];
        }
    };

    /* pro1 (24 Dec 2026): END TRIP was forgotten - the phone stayed on the old bus for ever and the next one was not tracked. The
       old trip ends when it left over 30 hours ago AND this crew's next departure is due, or after 72 h (`me`, `busping`, `ping`). */
    $endOld = static function (array $trip) use ($driver): bool {
        $dep = (int) strtotime((string) $trip['departure_at']);
        if ($dep <= 0 || time() - $dep <= 30 * 3600 || !Settings::getBool('driver_auto_end_old_trip_on', true)) {
            return false;
        }
        try {
            $due = LiveTrips::crewRun((int) $driver['driverId']);
            if (time() - $dep <= 72 * 3600 && ($due === null || (int) $due['scheduleId'] === (int) $trip['schedule_id'] || (int) $due['depTs'] <= $dep
                    || in_array((string) ($due['tripStatus'] ?? ''), ['completed', 'cancelled'], true))) {
                return false;
            }
            LiveTrips::end((int) $trip['id']);
            Logger::audit('trip.live_end', 'schedule', (string) $trip['schedule_id'], null,
                ['trip' => (int) $trip['id'], 'driver' => $driver['driverId'], 'reason' => 'next departure due'], 'driver app');
            return true;
        } catch (Throwable $e) {
            Logger::warning('driver old trip check failed', ['driver' => $driver['driverId'], 'error' => $e->getMessage()]);
            return false;
        }
    };

    /* The trip this phone runs now; crew1: none -> the crew's own bus's departure starts by itself.
       30 Nov 2026 (Map Wave 0, #99): a running trip past its duty window (driver_duty_max_h) ends
       here first - for `me` and `busping` alike - and is never restarted (autoTripFor skips an
       ended trip; LiveTrips::start refuses a departure past its duty time). */
    $runningTrip = static function () use ($driver, $endOld): ?array {
        $sql = "SELECT id, schedule_id, status, last_seq, last_ping_at, started_at, departure_at FROM live_trips
                 WHERE device_id = :dev AND status = 'running' ORDER BY id DESC LIMIT 1";
        $trip = Database::fetch($sql, ['dev' => $driver['deviceId']]);
        if ($trip !== null && LiveTrips::offDuty($trip)) {
            LiveTrips::end((int) $trip['id']);
            Logger::audit('trip.live_end', 'schedule', (string) $trip['schedule_id'], null,
                ['trip' => (int) $trip['id'], 'driver' => $driver['driverId'], 'reason' => 'off duty'], 'driver app');
            $trip = null;
        }
        if ($trip !== null && $endOld($trip)) {
            $trip = null;
        }
        if ($trip === null) {
            try {
                if (LiveTrips::autoTripFor($driver['driverId'], $driver['deviceId']) !== null) {
                    $trip = Database::fetch($sql, ['dev' => $driver['deviceId']]);
                }
            } catch (Throwable $e) {
                Logger::warning('driver auto trip failed', ['driver' => $driver['driverId'], 'error' => $e->getMessage()]);
            }
        }
        return $trip === null ? null : [
            'tripId' => (int) $trip['id'], 'scheduleId' => (int) $trip['schedule_id'],
            'lastSeq' => (int) $trip['last_seq'], 'lastPingAt' => $trip['last_ping_at'],
            'startedTs' => $trip['started_at'] !== null ? (int) strtotime((string) $trip['started_at']) : null,
        ];
    };

    /* ---------------- who am I, what can I start ---------------- */
    if ($action === 'me') {
        $trip  = $runningTrip();   // Map Wave 0: an off-duty trip has ended inside it
        $busId = LiveTrips::crewBus($driver['driverId']);
        $bus   = LiveTrips::busInfo($busId);
        /* crew1: the crew's own departures first (their bus, or the office put them on it), each marked mine */
        $trips = array_map(static fn(array $c): array => $c + ['mine' => ($busId !== null && ($c['busId'] ?? null) === $busId)
            || in_array($driver['driverId'], [$c['driverId'] ?? null, $c['conductorId'] ?? null], true)], LiveTrips::choosable());
        usort($trips, static fn(array $a, array $b): int => (int) $b['mine'] <=> (int) $a['mine']);   // stable: nearest first within each
        $crew = TripEvents::config() + [
            'busId'     => $bus['id'] ?? null,
            'busName'   => $bus !== null ? ($bus['name'] !== '' ? $bus['name'] : $bus['number']) : '',
            'busNumber' => $bus['number'] ?? '',
        ];
        /* ops1 (owner 30 Nov): the crew tells the passengers (meal / tea / late / back to the bus ...) */
        $annOn = JourneyNotify::announceOn() && JourneyNotify::annAvailable();
        $crew += ['announce' => $annOn, 'announceKinds' => $annOn ? JourneyNotify::announceKinds() : []];
        /* ops4 (owner 1 Dec, MAP #36): the parked-bus share runs only inside this window (unix s; state on |
           before | none). The app keeps it off outside - a crew member at home is never tracked. */
        $duty = CrewDuty::window($busId, (int) $driver['driverId']);
        $crew += ['dutyFrom' => $duty['from'], 'dutyTo' => $duty['to'], 'dutyState' => $duty['state'], 'crewSos' => true];
        $crew += $netCfg();   // wc1: netBackoff, parkSec, gzipIn, batterySave
        // av1 k: the web driver page shows the Sajilo screen (key absent while off).
        // sj2 (3 Dec): not while sajilo_ui_users limits it to named staff (drivers are not on that list).
        if (Settings::getBool('sajilo_ui_on', false) && trim(Settings::getString('sajilo_ui_users', '')) === '') {
            $crew['sajiloUi'] = true;
        }
        Response::success([
            'driver'  => ['name' => $driver['name'], 'phone' => $driver['phone'], 'role' => $driver['role']],
            'trip'    => $trip,
            'trips'   => $trips,
            'pingSec' => LiveTrips::pingSeconds(),
            'crew'    => $crew,
            'alerts'  => $crewAlerts(),
        ] + $appNet());
    }

    /* The trip this phone runs, or 409: a driver can only ever read or write
       the trip HIS phone started (the co-driver's phone took it over, or it
       never existed - the app drops its queue and goes back to the list). */
    $ownTrip = static function () use ($driver): array {
        $tripId = (int) Response::field('tripId', 0);
        $trip   = $tripId > 0 ? LiveTrips::find($tripId) : null;
        if ($trip === null || (int) ($trip['device_id'] ?? 0) !== $driver['deviceId']) {
            Response::error('This trip is now with another phone.', 409);
        }
        return $trip;
    };

    /* ---------------- the running-trip screen: stops, manifest, rest ---------------- */
    if ($action === 'trip') {
        Security::requireRateLimit('driver_trip', 'dev' . $driver['deviceId'], 60, 600);
        $trip = $ownTrip();
        if (!in_array((string) $trip['status'], ['running', 'paused'], true)) {
            // An ended trip's passengers (first names, phones) are no longer this phone's to read.
            Response::error('This trip has ended.', 409);
        }
        Response::success(TripEvents::tripInfo($trip));
    }

    if ($method !== 'POST') {
        Response::error('Method not allowed.', 405);
    }

    /* ---------------- Start Trip ---------------- */
    if ($action === 'start') {
        Security::requireRateLimit('driver_start', 'dev' . $driver['deviceId'], 20, 600);
        $sid = (int) Response::field('scheduleId', 0);
        if ((int) Response::field('askTakeover', 0) === 1) {
            $held = LiveTrips::liveHolder($sid, (int) $driver['deviceId'], (int) $driver['driverId']);
            if ($held !== null) {
                Response::error('यो बसको लोकेसन अर्को फोनले पठाइरहेको छ · Another phone is sending this bus now.', 409, ['need' => 'takeover', 'name' => $held['name']]);
            }
        }
        try {
            $row = LiveTrips::start($driver['driverId'], $driver['deviceId'], $sid);
        } catch (RuntimeException $e) {
            Response::error($e->getMessage(), 422);
        }
        Response::success(['trip' => ['tripId' => (int) $row['id'], 'scheduleId' => (int) $row['schedule_id'],
            'lastSeq' => (int) $row['last_seq']], 'pingSec' => LiveTrips::pingSeconds(), 'net' => $netCfg()] + $appNet());
    }

    /* ---------------- crew1: a parked bus's place from its crew phone (no trip running) ---------------- */
    if ($action === 'busping') {
        Security::requireRateLimit('driver_busping', 'dev' . $driver['deviceId'], 20, 60);
        if (!Settings::getBool('driver_busping_on', true)) {
            Response::error('यो सुविधा अफिसले बन्द गरेको छ · Switched off by the office.', 503);
        }
        $points = Response::field('points', []);
        if (!is_array($points)) {
            Response::invalid(['points' => 'Expected a list of positions.']);
        }
        $busId = LiveTrips::crewBus($driver['driverId']);
        $trip  = $runningTrip();   // a departure that became due starts now: the app switches to ping
        $res   = ['stored' => false];
        if ($busId !== null && $trip === null && !TripCrew::onOtherBus((int) $driver['driverId'], $busId)) {   // tc1: on another bus today, the own bus did not move
            $res = LiveTrips::storeCrewFix($busId, $driver['driverId'], array_values($points), Response::field('battery', null));
        }
        /* wc1: parkSec was a fixed 60 no app read; now the office's driver_park_sec (0 = not set ->
           the old 60 stays in this field). The 1.7.0 app reads net.parkSec, where 0 means "use pingSec". */
        $net = $netCfg();
        Response::success($res + ['busId' => $busId, 'parkSec' => $net['parkSec'] > 0 ? $net['parkSec'] : 60, 'trip' => $trip,
            'pingSec' => LiveTrips::pingSeconds(), 'alerts' => $crewAlerts(), 'net' => $net]);
    }

    /* ---------------- ops4: SOS WITHOUT a running trip (parked, before the trip, between trips) ----------------
       The crew's emergency must never wait for a trip: the same office bell + WhatsApp as the trip SOS,
       with the crew's bus and the phone's place. A phone that runs a trip keeps using action 'event'. */
    if ($action === 'sos') {
        /* ops4: NEVER refused for bookkeeping, and never through $runningTrip() - that one may start a
           due trip by itself. A phone with a running trip still gets its SOS stored here (no trip link);
           the trip SOS (action 'event') stays the app's first choice while a trip runs. */
        try {
            $busId = LiveTrips::crewBus((int) $driver['driverId']);
            $duty  = CrewDuty::window($busId, (int) $driver['driverId']);
            $res   = TripEvents::crewSos($driver, $busId, $duty['scheduleId'], Response::input());
        } catch (TripEventRefused $e) {
            $code = (int) $e->getCode();
            Response::error($e->getMessage(), in_array($code, [409, 422, 429, 503], true) ? $code : 422);
        }
        Response::success($res + ['alerts' => $crewAlerts()]);
    }

    /* ---------------- ops3: the crew read the office's messages (pro1: also when no trip runs) ---------------- */
    if ($action === 'ack') {
        Security::requireRateLimit('driver_ack', 'dev' . $driver['deviceId'], 60, 600);
        $ids = Response::field('ids', []);
        Response::success(['read' => is_array($ids) ? CrewInbox::ack((int) $driver['driverId'], $ids) : 0]);
    }

    /* ---------------- GPS points / End Trip / buttons: only on this phone's trip ---------------- */
    $trip   = $ownTrip();
    $tripId = (int) $trip['id'];

    if ($action === 'release') {
        if (!in_array((string) $trip['status'], ['running', 'paused'], true)) {
            Response::error('This trip has ended.', 409);
        }
        LiveTrips::release($trip, (int) $driver['deviceId']);
        Logger::audit('trip.live_release', 'schedule', (string) $trip['schedule_id'], null,
            ['trip' => $tripId, 'driver' => $driver['driverId'], 'device' => $driver['deviceId']], 'driver app: wrong bus, left without ending');
        Response::success(['released' => true]);
    }

    /* tkt (22 Dec 2026): boarded / did not come, from a scan or the list; queued on the phone when offline.
       tix2 (25 Dec 2026): also kind board_list = "all at this pickup are on board" (pax = passenger ids) */
    if ($action === 'board') {
        Security::requireRateLimit('driver_board', 'dev' . $driver['deviceId'], 120, 600);
        require_once INCLUDE_PATH . '/crewboard.php';
        try {
            $res = CrewBoard::mark($driver, $trip, Response::input());
        } catch (CrewBoardRefused $e) {
            Response::error($e->getMessage(), (int) $e->getCode() ?: 422, $e->need);
        }
        Response::success($res);
    }

    /* "Stop pugyo", "Dhilo", "Bus bigriyo", SOS, rest (rate-limited per driver inside) */
    if ($action === 'event') {
        try {
            $res = TripEvents::report($driver, $trip, Response::input());
        } catch (TripEventRefused $e) {
            // Only a refusal is the driver's message. A PDOException is a RuntimeException
            // too: it falls through to serverError (500), so the phone keeps the tap.
            $code = (int) $e->getCode();
            Response::error($e->getMessage(), in_array($code, [409, 422, 429, 503], true) ? $code : 422);
        }
        Response::success($res);
    }

    /* ops1 (owner 30 Nov): "🍛 खाना बिसौनी — 30 मिनेट", "⏰ 40 मिनेट ढिला", "🚌 बसमा फर्कनुहोस्" ... from the crew to
       the passengers of THIS phone's trip (JourneyNotify::announce: dedupe 5 min, 12 a day, no links / numbers) */
    if ($action === 'announce') {
        if (!Security::rateLimit('driver_announce', 'dev' . $driver['deviceId'], 10, 600)) {
            // ops1 review: the crew reads Nepali first (requireRateLimit's line is English only)
            Response::error('धेरै सूचना पठाइयो — केही मिनेट पर्खनुहोस् · Too many announcements: wait a few minutes.', 429);
        }
        if (!in_array((string) $trip['status'], ['running', 'paused'], true) || $trip['schedule_id'] === null) {
            Response::error('यो ट्रिप सकियो · This trip has ended.', 409);
        }
        $min = Response::field('minutes', null);
        /* ops1 review: a crew row saved without a name still sends as itself (its id), never "sender not known" */
        $crewName = trim((string) $driver['name']);
        try {
            $res = JourneyNotify::announce((int) $trip['schedule_id'],
                is_string($k = Response::field('kind', '')) ? Security::clean($k, 16) : '',
                is_numeric($min) ? (int) $min : null,
                is_string($t = Response::field('text', '')) ? mb_substr($t, 0, 400) : '',
                ['type' => 'crew', 'id' => (int) $driver['driverId'], 'name' => $crewName !== '' ? $crewName : 'Crew #' . (int) $driver['driverId']]);
        } catch (AnnounceRefused $e) {
            $code = (int) $e->getCode();
            Response::error($e->getMessage(), in_array($code, [404, 409, 422, 429, 503], true) ? $code : 422);
        }
        Response::success(['id' => (int) $res['id'], 'sent' => (int) $res['sent'], 'dup' => !empty($res['dup'])]);
    }

    /* crew1: a trip cost from the road, on this phone's own trip, for the office to review */
    if ($action === 'expense') {
        Security::requireRateLimit('driver_expense', 'dev' . $driver['deviceId'], 20, 600);
        if (!TripEvents::expenseOn()) {
            Response::error('ट्रिप खर्च बन्द छ · Trip expenses are switched off by the office.', 503);
        }
        if ($trip['schedule_id'] === null) {
            Response::error('ट्रिप भेटिएन · Trip not found.', 409);
        }
        $amount = Response::field('amount', null);
        $litres = Response::field('litres', null);
        $cur    = strtoupper(trim((string) Response::field('currency', 'INR')));
        if (!is_numeric($amount)) {
            Response::invalid(['amount' => 'रकम लेख्नुहोस् · Enter the amount.']);
        }
        if (!in_array($cur, ['INR', 'NPR'], true)) {
            Response::invalid(['currency' => 'INR वा NPR · INR or NPR.']);
        }
        try {
            $id = TripExpense::addByDriver($driver['driverId'], (int) $trip['schedule_id'],
                Security::clean((string) Response::field('category', ''), 30), (float) $amount, $cur,
                is_numeric($litres) ? (float) $litres : null, Security::clean((string) Response::field('note', ''), 200));
        } catch (RuntimeException $e) {
            if ($e instanceof PDOException) {
                throw $e;
            }
            Response::error($e->getMessage(), 422);
        }
        Response::success(['id' => $id]);
    }

    if ($action === 'ping') {
        // ~1 request per 10-30 s per phone, plus catch-up batches after a dead zone.
        Security::requireRateLimit('driver_ping', 'dev' . $driver['deviceId'], 40, 60);
        $points = Response::field('points', []);
        if (!is_array($points)) {
            Response::invalid(['points' => 'Expected a list of positions.']);
        }
        /* 30 Nov 2026 (Map Wave 0, #99): past the duty window = the trip ends now and the phone
           gets ended:true, which stops its GPS (driver app + web app). driver_duty_max_h 0 = never. */
        if ((string) $trip['status'] === 'running' && LiveTrips::offDuty($trip)) {
            LiveTrips::end($tripId);
            Logger::audit('trip.live_end', 'schedule', (string) $trip['schedule_id'], null,
                ['trip' => $tripId, 'driver' => $driver['driverId'], 'reason' => 'off duty'], 'driver app');
            $trip['status'] = 'completed';
        }
        if ((string) $trip['status'] === 'running' && $endOld($trip)) {
            $trip['status'] = 'completed';
        }
        if ((string) $trip['status'] !== 'running') {
            // Ended trip: keep nothing new, but acknowledge so the phone empties its queue.
            $max = 0;
            foreach ($points as $p) { if (is_array($p)) { $max = max($max, (int) ($p['seq'] ?? 0)); } }
            Response::success(['ack' => $max, 'stored' => 0, 'moved' => false, 'ended' => true]);
        }
        $res = LiveTrips::ingest($trip, array_values($points));
        TripEvents::noteBattery($tripId, Response::field('battery', null));   // optional, never throws
        /* map2 (1 Dec 2026): a stored fix goes to this departure's track map at once (only when someone watches) */
        if ((int) ($res['stored'] ?? 0) > 0) {
            try { require_once INCLUDE_PATH . '/navlive.php'; NavLive::publishTrip((int) $trip['schedule_id']); } catch (Throwable $e) {}
        }
        Response::success($res + ['pingSec' => LiveTrips::pingSeconds(), 'alerts' => $crewAlerts(), 'net' => $netCfg()] + $appNet());
    }

    if ($action === 'end') {
        LiveTrips::end($tripId);
        Logger::audit('trip.live_end', 'schedule', (string) $trip['schedule_id'], null,
            ['trip' => $tripId, 'driver' => $driver['driverId']], 'driver app');
        Response::success();
    }

    Response::error('Unknown action.', 400);
} catch (Throwable $e) {
    Response::serverError($e);
}
