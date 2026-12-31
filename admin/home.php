<?php
/**
 * admin/home.php — "🏠 गृह · Home", the ONE dashboard (30 Oct 2026).
 *
 * Owner: "ONE dashboard — agent, admin, staff sabai euta dashboard bhitra,
 * khali kholda pharak. Counter le counter ko kam, agent le agent ko kam,
 * sabai le ticket katna milos, admin le admin ko kam. Euta mobile ma 2-3 ID
 * bhaye sahi ma jaos."
 *
 * Every sign-in lands here (Auth::homeUrl(), admin/login.php — a next= deep
 * link still wins). Same page for everyone, opened differently:
 *   - who you are: photo, name, role, ID number, card status, My ID card,
 *     Switch ID (only when your own mobile carries another active ID),
 *     Admin panel (dashboard.view)
 *   - your numbers: an agent's money + today's sales, a counter's drawer,
 *     the office's "needs you" list — never a company figure to a field role
 *   - big tiles in your role's order, the rest under "＋ थप काम · More"
 * Each tile carries the check its page boots with (includes/homeboard.php),
 * so nothing here opens a door that was shut before.
 *
 * Switch ID: signs this ID out and opens the one door on the same mobile —
 * the other ID's own password, the WhatsApp code or "hi" (then "which ID?").
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/homeboard.php';
require_once INCLUDE_PATH . '/teamportal.php';
if (is_file(INCLUDE_PATH . '/agentpro.php')) {
    require_once INCLUDE_PATH . '/agentpro.php';
}
$admin = admin_boot();
$me    = (int) ($admin['id'] ?? 0);
$e     = static fn($v): string => Security::e((string) ($v ?? ''));
$flash = null;

/* ---- Switch ID: out of this one, into the door with the same mobile ready ---- */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Security::verifyCsrf()) {
        $flash = ['bad', 'यो पेज धेरै बेर खुला थियो — फेरि प्रयास गर्नुहोस् · This page was open too long, please try again.'];
    } elseif ((string) ($_POST['action'] ?? '') === 'switch') {
        $row = Database::fetch('SELECT id, phone FROM admins WHERE id = :i', ['i' => $me]);
        $p10 = TeamPortal::phone10((string) ($row['phone'] ?? ''));
        if ($p10 === '' || HomeBoard::otherIds($me) === 0) {
            $flash = ['bad', 'यो ID मा अर्को ID भएको मोबाइल छैन — कार्यालयलाई भन्नुहोस् · No other ID on this mobile — ask the office.'];
        } else {
            $intl = TeamPortal::intlFor($p10, $row);
            Logger::audit('admin.switch', 'admin', (string) $me, null, null, 'Switch ID: signed out to open another ID on the same mobile');
            Auth::adminLogout();
            $_SESSION['one_door'] = ['kind' => 'mobile', 'phone' => $p10, 'cc' => str_starts_with($intl, '977') ? '977' : '91', 'id' => '', 't' => time()];
            Response::redirect('admin/login.php?step=mobile');
        }
    }
}
if ($flash === null && is_string($_SESSION['home_flash'] ?? null)) {
    $flash = ['ok', (string) $_SESSION['home_flash']];
}
unset($_SESSION['home_flash']);

$m = null;
if (class_exists('AgentPro') && AgentPro::available()) {
    try {
        $m = AgentPro::member($me, false);
    } catch (Throwable $ex) {
        $m = null;
    }
}
$office = HomeBoard::isOffice();
$counts = [];
if ($office && class_exists('AgentPro')) {
    $counts = AgentPro::counts();   // company numbers: the office only
}
$tiles  = HomeBoard::tiles($admin, $m, $counts);
$strip  = HomeBoard::strip($admin, $counts);
$others = (string) ($admin['role'] ?? '') === 'viewer' ? 0 : HomeBoard::otherIds($me);

$name   = trim((string) ($m['name'] ?? ($admin['full_name'] ?? ''))) ?: (string) ($admin['username'] ?? '');
/* mc2 review: an initial alone ("S" of "S Hari Global") is no greeting - take the next word with it ("S Hari") */
$nameW  = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [$name];
$first  = (mb_strlen($nameW[0]) <= 2 && isset($nameW[1])) ? $nameW[0] . ' ' . $nameW[1] : $nameW[0];
$roleL  = (string) ($m['roleLabel'] ?? ucfirst((string) ($admin['role'] ?? '')));
$idNo   = (string) ($m['idNo'] ?? '');
$status = (string) ($m['status'] ?? '');
$chip   = match ($status) {
    'valid'   => ['ok', '✅ मान्य · Valid'],
    'expired' => ['warn', '⏳ म्याद सकियो · Expired'],
    'suspended', 'revoked', 'inactive' => ['bad', '⛔ रोकिएको · Suspended'],
    default   => null,
};
$photo  = (string) ($m['photoUrl'] ?? '');
$viaOtp = !empty($admin['via_otp']) && empty($admin['must_change_pw']);   // same rule as the top bar (_guard.php)
/* mc2 (3 Dec 2026, the owner's "Home" canvas): the greeting is "नमस्ते, <first name>" over today's date in
   Nepali ("बिहीबार ३ डिसेम्बर", the names chalanipdf.php uses) and this person's own desk. No desk on file =
   no office part at all (never the company name or a guessed town). Photo, role and ID number moved into
   the "म · Me" app (सबै), the photo is also in the phone top bar. */
$neDig   = static fn(string $s): string => strtr($s, ['0' => '०', '1' => '१', '2' => '२', '3' => '३', '4' => '४', '5' => '५', '6' => '६', '7' => '७', '8' => '८', '9' => '९']);
$neToday = ['आइतबार', 'सोमबार', 'मङ्गलबार', 'बुधबार', 'बिहीबार', 'शुक्रबार', 'शनिबार'][(int) date('w')] . ' ' . $neDig(date('j')) . ' '
         . ['जनवरी', 'फेब्रुअरी', 'मार्च', 'अप्रिल', 'मे', 'जुन', 'जुलाई', 'अगस्ट', 'सेप्टेम्बर', 'अक्टोबर', 'नोभेम्बर', 'डिसेम्बर'][(int) date('n') - 1];
$deskName = trim((string) ($m['branch'] ?? ''));
if ($deskName === '') {
    try {
        require_once INCLUDE_PATH . '/counterdesk.php';
        $deskName = trim((string) (CounterDesk::forAdmin($me)['name'] ?? ''));
    } catch (Throwable $ex) {
        $deskName = '';
    }
}
$tile = static function (array $t) use ($e): string {
    return '<a class="hb-tile" href="' . $e($t['href']) . '"><i aria-hidden="true">' . $e($t['icon']) . '</i>'
         . '<b>' . $e($t['ne']) . '</b><small>' . $e($t['en']) . '</small>'
         . ($t['badge'] > 0 ? '<span class="hb-badge">' . (int) $t['badge'] . '</span>' : '') . '</a>';
};

/* =====================================================================
 *  12 Nov 2026 — "Management" home (owner: "khulepachhi dherai details —
 *  ticket, bus chalani / seat / fleet, agent: sabai ekai thau ma, minimal,
 *  mobile ra desktop dubai ma"). Three blocks, one screen:
 *    Tickets · Bus · Agents — each: live numbers + the few actions that
 *    matter. Every link is taken from admin_nav() (the permission-filtered
 *    menu), so a block never shows a page the menu would hide. Everything
 *    else stays one tap away under "More".
 * ===================================================================== */
require_once INCLUDE_PATH . '/quickunlock.php';
/* 12 Nov 2026 (owner: "app kholne bittikai setup boot jasto — PIN / pattern ra
   security question"): once per sign-in, an account that has not finished
   the two goes to admin/setup.php first ("Later" there skips it). */
/* 12 Nov 2026 (mg12, owner: "app khulne bittikai pattern / PIN setup hataideu —
   tyo nabhaye password matra aos"): the wizard is no longer forced. It runs
   only when the office switches it on (setting staff_setup_wizard, default
   off); a PIN / pattern stays a choice under "Me". No PIN = the door asks
   for the password, exactly as admin/login.php always did. */
if (PHP_SAPI !== 'cli' && Settings::getBool('staff_setup_wizard', false) && empty($_SESSION['setup_later']) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && !isset($_GET['q']) && $flash === null && QuickUnlock::on()) {
    $suSt = QuickUnlock::status($me);
    if (!($suSt['pin'] || $suSt['pattern']) || (QuickUnlock::secReady() && QuickUnlock::secQuestion($me) === '')) {
        Response::redirect('admin/setup.php');
    }
}
$navOk = [];
foreach (admin_nav() as $n) {
    $navOk[(string) ($n['href'] ?? '')] = true;
}

/* hb1 (owner 4 Dec 2026): "हिसाब-किताब सहायक · Accounts help" - big buttons for the top questions ("आज कति
   बिक्री?", "मेरो कमिसन कति?", "क्यास कति बुझाउनु पर्छ?", "कुन टिकट ड्यू छ?") answered from the books
   (includes/hisabbot.php: SellerDay, AgentWallet, CounterBook, the cc1 counter form). Read-only. Each person
   sees only their own figures, the office everyone's. Answered only when a button / the box was used, so a
   plain Home load runs no extra query. Switch hisab_bot_on (default OFF). */
$hbOn  = false;
$hbWho = null;
$hbAns = null;
$hbQ   = '';
$hbK   = '';
if (is_file(INCLUDE_PATH . '/hisabbot.php')) {
    try {
        require_once INCLUDE_PATH . '/hisabbot.php';
        $hbOn = HisabBot::on();
        if ($hbOn) {
            $hbWho = HisabBot::who($admin, HomeBoard::isOffice());
            $hbQ   = trim(Security::clean((string) ($_GET['hisab_q'] ?? ''), 120));
            $hbK   = (string) ($_GET['hisab'] ?? '');
            if (isset(HisabBot::BUTTONS[$hbK])) {
                $hbAns = HisabBot::answer($hbK, $hbWho, isset($_GET['hijo']) ? addDaysISO(todayISO(), -1) : null);
            } elseif ($hbQ !== '') {
                $hbAns = HisabBot::ask($hbQ, $hbWho);
                $hbK   = (string) $hbAns['intent'];
            }
            /* a link goes only to a page this login's menu already offers */
            if (is_array($hbAns) && is_array($hbAns['link'] ?? null)
                && !isset($navOk[basename((string) parse_url((string) $hbAns['link']['href'], PHP_URL_PATH))])) {
                $hbAns['link'] = null;
            }
        }
    } catch (Throwable $ex) {
        $hbOn = false;
    }
}
$hbView = Auth::can('bookings.view');

/* 12 Nov 2026 (owner: "agent, admin ra customer lai jodne — AI le sahaj, fast"):
   ONE box. A PNR, part of a mobile or a name answers right here with the
   ticket, its customer and the agent who sold it, each one tap from
   WhatsApp. Anything that reads as an order ("Surat ko bhada 2300") goes on
   to S Hari AI exactly as before (it still asks before it changes anything). */
$askQ    = trim(Security::clean((string) ($_GET['q'] ?? ''), 120));
$askHits = [];
$askTeam = [];
$askFwd  = false;
$canAi   = isset($navOk['easy-settings.php']);
$canFind = Auth::can('bookings.view');
$waOf = static function (string $phone, string $cc = ''): string {
    $d = preg_replace('/\D/', '', $phone) ?? '';
    if (strlen($d) === 10) {
        $d = (in_array($cc, ['91', '977'], true) ? $cc : '91') . $d;
    }
    return strlen($d) >= 11 ? 'https://wa.me/' . $d : '';
};
if ($askQ !== '' && mb_strlen($askQ) >= 2) {
    $isCmd = false;
    if ($canAi) {
        try {
            require_once INCLUDE_PATH . '/aiops.php';
            $isCmd = AiOps::parseWords($askQ) !== [];
        } catch (Throwable $ex) {
            $isCmd = false;
        }
    }
    /* 13 Nov 2026 (mg20, owner: "AI lai agent jasto kam garne"): a line that reads as a
       ticket ORDER — a name and a mobile, e.g. "Ram 9812345678 Surat bholi 2 jana" —
       opens SmartBook with the order already read into the card (QuickBot). The person
       checks it and taps Book: the AI fills, a human sells. A bare mobile stays a search. */
    if (!$isCmd && Auth::isSellingStaff() && Auth::can('bookings.view') && preg_match('/\d{10}/', preg_replace('/[\s-]/', '', $askQ) ?? '') === 1) {
        try {
            require_once INCLUDE_PATH . '/smartbookbot.php';
            $ord = SmartBookBot::fields($askQ, 'admin');
            if ($ord['name'] !== '' && $ord['phone'] !== '') {
                Response::redirect('admin/smartbook.php?order=' . rawurlencode($askQ));
            }
        } catch (Throwable $ex) {
            // not an order after all: fall through to the search
        }
    }
    if (!$isCmd && $canFind) {
        try {
            $scopeId = Auth::bookingScopeAdminId();
            $like    = '%' . $askQ . '%';
            $dg      = preg_replace('/\D/', '', $askQ) ?? '';
            $pLike   = strlen($dg) >= 4 ? '%' . $dg . '%' : $like;
            $askHits = Database::fetchAll(
                "SELECT b.id, b.pnr, b.contact_phone, b.contact_country_code, b.status, b.total_amount,
                        r.from_city, r.to_city, s.travel_date,
                        a.id AS agent_id, a.full_name AS agent_name, a.phone AS agent_phone, a.role AS agent_role,
                        (SELECT bp.full_name FROM booking_passengers bp WHERE bp.booking_id = b.id ORDER BY bp.id LIMIT 1) AS pax_name,
                        (SELECT COUNT(*) FROM booking_passengers bp WHERE bp.booking_id = b.id) AS pax_n
                   FROM bookings b
                   LEFT JOIN booking_legs bl ON bl.booking_id = b.id AND bl.leg_type = 'outbound'
                   LEFT JOIN schedules s     ON s.id = bl.schedule_id
                   LEFT JOIN routes r        ON r.id = s.route_id
                   LEFT JOIN admins a        ON a.id = b.sold_by_admin_id
                  WHERE (b.pnr LIKE :qA OR b.contact_phone LIKE :qB
                         OR EXISTS (SELECT 1 FROM booking_passengers bp WHERE bp.booking_id = b.id AND bp.full_name LIKE :qC))"
                . ($scopeId !== null ? ' AND b.sold_by_admin_id = :ag' : '') .
                " ORDER BY b.id DESC LIMIT 6",
                ['qA' => $like, 'qB' => $pLike, 'qC' => $like] + ($scopeId !== null ? ['ag' => $scopeId] : [])
            );
            if ($scopeId === null && isset($navOk['people.php'])) {
                $askTeam = Database::fetchAll(
                    "SELECT id, full_name, phone, role FROM admins
                      WHERE is_active = 1 AND role <> 'superadmin' AND (full_name LIKE :qA OR phone LIKE :qB OR username LIKE :qC)
                      ORDER BY id DESC LIMIT 4",
                    ['qA' => $like, 'qB' => $pLike, 'qC' => $like]
                );
            }
        } catch (Throwable $ex) {
            $askHits = [];
            $askTeam = [];
        }
    }
    // a short miss (a name, a number) is just "not found" — only a sentence goes on to the AI by itself
    $askFwd = $canAi && ($isCmd || ($askHits === [] && $askTeam === [] && count(preg_split('/\s+/', $askQ) ?: []) >= 3));
}
$lnk = static function (string $href, string $icon, string $ne, string $en, int $badge = 0, bool $big = false) use ($navOk, $e): string {
    if (!isset($navOk[$href])) {
        return '';
    }
    $url = str_starts_with($href, '/') ? $href : '/admin/' . $href;
    return '<a class="mg-a' . ($big ? ' big' : '') . '" href="' . $e($url) . '"><i aria-hidden="true">' . $icon . '</i><span><b>' . $e($ne) . '</b><small>' . $e($en) . '</small></span>'
         . ($badge > 0 ? '<em>' . $badge . '</em>' : '') . '</a>';
};

/* numbers — an agent sees only their own tickets, a counter only its desk (same rule as admin/hub.php) */
$scopeId = Auth::bookingScopeAdminId();
$deskSc  = null;
if ($scopeId === null) {
    require_once INCLUDE_PATH . '/counterdesk.php';
    $d = Auth::deskScopeCode();
    $deskSc = ($d !== null && CounterDesk::stampColumn()) ? $d : null;
}
$bkCount = static function (string $cond) use ($scopeId, $deskSc): int {
    $w = [$cond];
    $pr = [];
    if ($scopeId !== null) {
        $w[] = 'b.sold_by_admin_id = :sc';
        $pr['sc'] = $scopeId;
    } elseif ($deskSc !== null) {
        $w[] = CounterDesk::scopeClause('b', 'dk');
        $pr['dk'] = $deskSc;
    }
    try {
        return (int) Database::scalar('SELECT COUNT(*) FROM bookings b WHERE ' . implode(' AND ', $w), $pr, 0);
    } catch (Throwable $ex) {
        return 0;
    }
};
$canTk   = Auth::can('bookings.view');
$tkToday = $canTk ? $bkCount("b.status IN ('confirmed','completed') AND DATE(b.created_at) = CURDATE()") : 0;
$tkPend  = $canTk ? $bkCount("b.status = 'pending'") : 0;

$trips = [];
if (Auth::can('schedules.view') && $scopeId === null) {
    try {
        $trips = Database::fetchAll(
            "SELECT s.id AS sid, s.travel_date, s.seats_booked, s.total_seats,
                    r.from_city, r.to_city, COALESCE(s.dep_time_override, r.dep_time) AS dep_time,
                    bu.bus_number, bu.bus_name
               FROM schedules s
               JOIN routes r      ON r.id = s.route_id
               LEFT JOIN buses bu ON bu.id = COALESCE(s.bus_id, r.bus_id)
              WHERE s.travel_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 1 DAY)
                AND r.is_active = 1 AND s.is_blocked = 0
              ORDER BY s.travel_date, COALESCE(s.dep_time_override, r.dep_time), s.id
              LIMIT 8"
        );
    } catch (Throwable $ex) {
        $trips = [];
    }
}
$nAgents = (int) ($counts['agents'] ?? 0);
$nApps   = (int) ($counts['applications'] ?? 0);
$nMoney  = (int) ($counts['withdrawals'] ?? 0) + (int) ($counts['deposits'] ?? 0);
$nLive   = (int) ($counts['liveBuses'] ?? 0);
$qk      = QuickUnlock::on() ? QuickUnlock::status($me) : ['pin' => true, 'pattern' => true];
$agentV  = $scopeId !== null;

/* =====================================================================
 *  12 Nov 2026 (mg12) — the home is a LAUNCHER, like a phone's home screen
 *  (owner: "open bhayepachhi main main widget haru ko list dekhiyos, tes
 *  bhitra gayera management garna milos — tracking chuttai, chalani
 *  chuttai, Android OS jasto"). One icon per job; a tap opens that app's
 *  own window (a sheet on a phone, a window on a desktop) with its few
 *  actions. Every link still comes from admin_nav(), so an app only shows
 *  what the menu would, and an app with nothing in it is not drawn.
 * ===================================================================== */
$fmtT = static fn($t): string => $t ? date('g:i A', (int) strtotime((string) $t)) : '';
$tripRows = static function (string $btn) use ($trips, $navOk, $e, $fmtT): string {
    if ($trips === []) {
        return '';
    }
    $h = '<h4 class="os-h">आज र भोलिका बस · Today &amp; tomorrow</h4><div class="mg-trips">';
    foreach ($trips as $t) {
        $tot  = max(1, (int) $t['total_seats']);
        $sold = (int) $t['seats_booked'];
        $day  = (string) $t['travel_date'] === date('Y-m-d') ? 'आज' : 'भोलि';
        $h .= '<div class="mg-trip"><div><b>' . $e($t['from_city']) . ' → ' . $e($t['to_city']) . '</b>'
            . '<small>' . $e($day) . ' ' . $e($fmtT($t['dep_time'])) . ' · ' . $e($t['bus_name'] ?: ($t['bus_number'] ?: 'Bus —')) . ' · ' . $sold . '/' . $tot . ' seat</small>'
            . '<div class="mg-bar2"><u style="width:' . min(100, (int) round($sold * 100 / $tot)) . '%"></u></div></div>';
        if ($btn === 'chalani' && isset($navOk['manifest.php'])) {
            $h .= '<a href="/admin/manifest.php?date=' . $e($t['travel_date']) . '&amp;sid=' . (int) $t['sid'] . '">चलानी</a>';
        }
        /* mg3-p3 (5 Dec 2026): open THIS bus - seatmap.php?sid= when allowed, else its own bus-control card */
        if ($btn === 'seat' && isset($navOk['seatmap.php'])) {
            $h .= '<a href="/admin/seatmap.php?sid=' . (int) $t['sid'] . '">सिट</a>';
        } elseif ($btn === 'seat' && isset($navOk['bus-control.php'])) {
            $h .= '<a href="/admin/bus-control.php?date=' . $e($t['travel_date']) . '#trip' . (int) $t['sid'] . '">सिट</a>';
        }
        if ($btn === 'live' && isset($navOk['map.php'])) {
            $h .= '<a href="/admin/map.php">🛰 Live</a>';
        }
        $h .= '</div>';
    }
    return $h . '</div>';
};
$nums = static function (array $pairs) use ($e): string {
    $h = '<div class="mg-n">';
    foreach ($pairs as [$href, $n, $label, $hot]) {
        $h .= '<a class="' . ($hot ? 'hot' : '') . '" href="' . $e($href) . '"><b>' . (int) $n . '</b><small>' . $e($label) . '</small></a>';
    }
    return $h . '</div>';
};
$raw = static fn(string $href, string $icon, string $ne, string $en): string
    => '<a class="mg-a" href="' . $e($href) . '"><i aria-hidden="true">' . $icon . '</i><span><b>' . $e($ne) . '</b><small>' . $e($en) . '</small></span></a>';

/* mc1 (3 Dec 2026, owner: big easy icons on the phone - the "S Hari Manage" app is this page): one plain
   line icon per app, white on the app's colour, the same drawing on the open window's header and in the
   dock. Drawn here, not an emoji (an emoji looks different on every phone). viewBox 0 0 24 24, currentColor. */
$osPaths = [
    /* mc2 (3 Dec 2026): the owner's "Home" canvas drawings (two paths each) for the 12 menu tiles and the bottom bar */
    'book'    => '<path d="M3 7h18v3a2 2 0 0 0 0 4v3H3v-3a2 2 0 0 0 0-4z"/><path d="M12 9.5v5M9.5 12h5"/>',
    'ticket'  => '<path d="M3 7h18v3a2 2 0 0 0 0 4v3H3v-3a2 2 0 0 0 0-4z"/><path d="M15 7v10"/>',
    'doc'     => '<path d="M6 4h12v17H6z"/><path d="M9 9h6M9 13h6M9 17h3"/>',
    'seats'   => '<path d="M4 4h6v7H4zM14 4h6v7h-6z"/><path d="M4 14h6v6H4zM14 14h6v6h-6z"/>',
    'card'    => '<path d="M3 6h18v12H3z"/><path d="M3 10h18M7 15h4"/>',
    'people'  => '<path d="M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM2 21c0-4 3-6 7-6s7 2 7 6"/><path d="M16 3.5a4 4 0 0 1 0 7.5M22 21c0-3-2-5-4-5.6"/>',
    'idcard'  => '<path d="M3 5h18v14H3z"/><path d="M8 13a2 2 0 1 0 0-4 2 2 0 0 0 0 4zM5.5 16c.5-1.5 1.5-2 2.5-2s2 .5 2.5 2M14 9h4M14 13h4"/>',
    'pin'     => '<path d="M12 22s7-6 7-12a7 7 0 0 0-14 0c0 6 7 12 7 12z"/><path d="M12 12.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z"/>',
    'calc'    => '<path d="M5 3h14v18H5z"/><path d="M8 7h8M8 12h2M14 12h2M8 16h2M14 16h2"/>',
    'chart'   => '<path d="M4 20V4M4 20h16"/><path d="M8 16v-4M12 16V8M16 16v-6"/>',
    'user'    => '<path d="M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8z"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6"/>',
    'sliders' => '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><path d="M16 4v4M10 10v4M18 16v4"/>',
    'home'    => '<path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/>',
    'plus'    => '<path d="M12 5v14M5 12h14"/>',
    'menu'    => '<path d="M4 6h16M4 12h16M4 18h16"/>',
    'search'  => '<circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/>',
    /* the apps that live under "सबै · All" (not on the first screen) and the agent's wallet: the same line style */
    'phone'   => '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/>',
    'bus'     => '<rect x="4" y="3" width="16" height="15" rx="3"/><path d="M4 11h16M8 6.5h8M8 14.5h.01M16 14.5h.01M7 18v3M17 18v3"/>',
    'route'   => '<circle cx="6" cy="19" r="2"/><circle cx="18" cy="5" r="2"/><path d="M8 19h8.5a3.5 3.5 0 0 0 0-7h-9a3.5 3.5 0 0 1 0-7H16"/>',
    'chat'    => '<path d="M5 4h14a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-8l-5 4v-4H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z"/><path d="M8 9h8M8 12.5h5"/>',
    'me'      => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="10" r="3"/><path d="M6.7 18.4a6 6 0 0 1 10.6 0"/>',
    'wallet'  => '<path d="M17 9V4H5.5a2.5 2.5 0 0 0 0 5H20v11H5a2 2 0 0 1-2-2V6.5"/><path d="M20 12.5h-3a1.5 1.5 0 0 0 0 3h3"/>',
    'grid'    => '<rect x="4" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="4" y="13.5" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1.5"/>',
];
$osSvg = static fn(string $n): string => '<svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
    . ($osPaths[$n] ?? $osPaths['grid']) . '</svg>';
$osIcon = ['n' => 'book', 't' => 'ticket', 'c' => 'doc', 's' => 'seats', 'v' => 'card', 'a' => $agentV ? 'wallet' : 'people', 'q' => 'idcard', 'y' => 'idcard',
    'l' => 'pin', 'm' => 'calc', 'h' => 'chart', 'f' => 'user', 'g' => 'sliders',
    'k' => 'phone', 'b' => 'bus', 'p' => 'route', 'w' => 'chat', 'u' => 'me', 'x' => 'menu'];
/* the tile tint (canvas): blue by default, green for money (भुक्तानी, हिसाब), warm for कार्ड प्रिन्ट */
$osTone = static fn(string $k): string => match ($k) { 'v', 'm' => 'green', 'q', 'y' => 'warm', default => 'blue' };

$apps = [];   // key => [icon (emoji, kept for other uses; the launcher draws $osIcon), ne, en, colour, top widget html, links html, badge]
$apps['t'] = ['🎫', 'टिकट', 'Tickets', '#0054A8',
    $canTk ? $nums([
        ['/admin/bookings.php', $tkToday, $agentV ? 'मेरो आज · Mine today' : 'आजको टिकट · Today', false],
        ['/admin/' . (isset($navOk['payments.php']) ? 'payments.php' : 'bookings.php?status=pending'), $tkPend, 'भुक्तानी बाँकी · Pending', $tkPend > 0],
    ]) : '',
    $lnk('quick-ticket.php', '⚡', 'छिटो फारम', 'Fast form — ticket in 10 s', 0, true)
    . $lnk('/index.php?counter=1#/', '📝', 'पूरा फारम (सिट नक्सा)', 'Full form — seat map, all details')
    . $lnk('bookings.php', '🔎', $agentV ? 'मेरा टिकट' : 'सबै टिकट', 'Find · edit · print')
    . $lnk('payments.php', '✅', 'भुक्तानी जाँच', 'Verify payments', $tkPend)
    . $lnk('reschedule.php', '🔁', 'मिति / सिट सार्ने', 'Change date · transfer')
    . $lnk('refunds.php', '↩️', 'रद्द / फिर्ता', 'Cancel & refund')
    . $lnk('missed-bus.php', '⏰', 'बस छुटेको', 'Missed-bus rebooking')
    . $lnk('scan.php', '📷', 'टिकट स्क्यान', 'Scan boarding QR')
    . $lnk('wa-queue.php', '💬', 'WhatsApp टिकट', 'Tickets asked on WhatsApp')
    . $lnk('wa-pending.php', '📮', 'टिकट नपुगेका यात्रु', 'Tickets not delivered yet')
    . $lnk('offers.php', '🏷️', 'अफर / छुट', 'Offers & discounts'),
    $tkPend];
/* ops2 (owner 30 Nov): the 30-minute pickup call list gets its own app - it was reachable only from its ring.
   This person's open lists (an agent's own sales, a counter's own desk, the office all), each one tap, with
   the minutes and where they come from (📡 GPS or 🕒 by timetable - never a bare number). */
$nCalls   = 0;
$callsTop = '';
if (isset($navOk['pickup-calls.php'])) {
    try {
        require_once INCLUDE_PATH . '/pickupcalls.php';
        $openCalls = PickupCalls::openFor($admin);
        $nCalls    = count($openCalls);
        if ($openCalls !== []) {
            $callsTop = '<h4 class="os-h">अहिले फोन गर्नुपर्ने · Call now</h4><div class="mg-trips">';
            foreach (array_slice($openCalls, 0, 5) as $oc) {
                $ocMin  = (int) floor(((int) strtotime((string) $oc['due_at']) - time()) / 60);
                $ocLeft = (int) ($oc['progress']['left'] ?? 0);
                $callsTop .= '<div class="mg-trip"><div><b>📞 ' . $e($oc['stop_name']) . '</b><small>' . $ocLeft . ' यात्रु बाँकी · '
                    . ($ocMin > 0 ? 'करिब ' . PickupCalls::said($ocMin) . ' मिनेट · about ' . PickupCalls::said($ocMin) . ' min' : 'बस आइपुग्ने बेला · bus due now')
                    . ' · ' . $e(PickupCalls::basisLabel((string) $oc['basis'])) . '</small></div>'
                    . '<a href="/admin/pickup-calls.php?t=' . (int) $oc['id'] . '">खोल्ने</a></div>';
            }
            $callsTop .= '</div>';
        }
    } catch (Throwable $ex) {
        $nCalls   = 0;
        $callsTop = '';
    }
}
$apps['k'] = ['📞', 'यात्रुलाई फोन', 'Pickup calls', '#B91C1C',
    $callsTop,
    $lnk('pickup-calls.php', '📞', 'फोन गर्नुपर्ने यात्रु', 'Pickup calls — every open list', $nCalls, true),
    $nCalls];
$apps['c'] = ['📋', 'चलानी', 'Chalani', '#0F766E',
    $tripRows('chalani'),
    $lnk('manifest.php', '📋', 'चलानी र सिट चार्ट', 'Chalani — screen · print · PDF', 0, true)
    . $lnk('agent-passengers.php', '🧍', $agentV ? 'मेरा यात्रु' : 'एजेन्टका यात्रु', 'Passengers by agent')
    . ($scopeId === null && isset($navOk['manifest.php']) ? $raw('/chalani-live.php', '🔗', 'लाइभ चलानी लिंक', 'Public live chalani') : ''),
    0];
$apps['s'] = ['💺', 'सिट चार्ट', 'Seat chart', '#7C3AED',
    $tripRows('seat'),
    $lnk('bus-control.php', '💺', 'आजको सिट (पैसा अनुसार)', 'Seats of a date — paid · due · free', 0, true)
    . $lnk('seatmap.php', '🪑', 'सिट नक्सा · सिट सार्ने', 'Seat layout & shift seat')
    . $lnk('extra-seats.php', '➕', 'थप सिट (EX)', 'Extra seats'),
    0];
$apps['b'] = ['🚌', 'बस', 'Bus', '#B45309',
    '',
    $lnk('bus-control.php', '🚌', 'बस कन्ट्रोल', 'Trips · fleet · add bus · on/off', 0, true)
    . $lnk('schedule.php', '🗓️', 'बस रुटिन', 'Which bus, which day')
    . $lnk('calendar.php', '📅', 'बस क्यालेन्डर', 'Bus calendar')
    . $lnk('trips.php', '🔄', 'बसको पालो', '3-bus rotation · trips board')
    . $lnk('buses.php', '🛠️', 'बस र layout', 'Fleet & seat layout')
    . $lnk('drivers.php', '👨‍✈️', 'चालक / स्टाफ', 'Drivers & crew'),
    0];
$apps['l'] = ['🛰️', 'बस ट्र्याक', 'Bus track', '#0369A1',
    $tripRows('live'),
    $lnk('map.php', '🛰️', 'बस कहाँ छ (लाइभ)', 'Live bus map', $nLive, true)
    . $lnk('gps-trackers.php', '📡', 'बसमा GPS जोड्ने', 'Connect a GPS tracker to a bus')
    . $lnk('gps-center.php', '🧭', 'GPS कन्ट्रोल', 'GPS control center')
    . $lnk('/navigate.html', '🗺️', 'यात्रुको नक्सा', 'Passenger live map')
    . $lnk('nav-reports.php', '⚠️', 'बाटोको रिपोर्ट', 'Road reports'),
    $nLive];
$apps['p'] = ['📍', 'पिकअप / ड्रप', 'Pickup · Drop', '#BE123C',
    '',
    $lnk('routes.php', '📍', 'स्टप र भाडा', 'Pickup / drop stops & fares', 0, true)
    . $lnk('counters.php', '🏪', 'काउन्टर', 'Counters & collection')
    . $lnk('agreements.php', '🧭', 'ठाउँ अनुसार एजेन्ट', 'Agents by location')
    . $lnk('places.php', '🏞️', 'घुम्ने ठाउँ', 'Places to visit'),
    0];
$apps['a'] = ['👥', $agentV ? 'मेरो वालेट' : 'एजेन्ट', $agentV ? 'My wallet' : 'Agents', '#15803D',   // mc2: an agent's wallet (the हिसाब tile is the money app)
    !$agentV && $office ? $nums([
        ['/admin/people.php', $nAgents, 'सक्रिय एजेन्ट · Active', false],
        ['/admin/team.php?tab=approvals', $nApps + $nMoney, 'पर्खिरहेको काम · Waiting', $nApps + $nMoney > 0],
    ]) : '',
    $agentV
        ? $lnk('agent.php', '💼', 'मेरो हिसाब', 'My wallet & commission', 0, true)
        : $lnk('agent-quick.php', '➕', 'नयाँ एजेन्ट', 'Quick agent + ID card', 0, true)
          . $lnk('people.php', '👥', 'एजेन्ट र स्टाफ', 'List · login · commission')
          . $lnk('team.php', '🪪', 'स्वीकृति र ID कार्ड', 'Approvals · wallets · ID cards', $nApps + $nMoney)
          . $lnk('team-invite.php', '✉️', 'निम्तो / नवीकरण', 'Invites & renewals'),
    $agentV ? 0 : $nApps + $nMoney];
$apps['h'] = ['📊', 'रिपोर्ट', 'Reports', '#4338CA',   // mc2: was "एजेन्ट ३६० · हिसाब"; Analytics moved in from the money app
    '',
    $lnk('ticket-statement.php', '📊', $agentV ? 'मेरो टिकट (मिति अनुसार)' : 'कसले कति काट्यो (मिति अनुसार)', 'Date-wise tickets · fix commission', 0, true)
    . $lnk('agent-statement.php', '📜', $agentV ? 'मेरो स्टेटमेन्ट' : 'एजेन्ट स्टेटमेन्ट', 'From–to date statement · PDF')
    . $lnk('agent-360.php', '💰', 'एजेन्ट ३६०', 'Everything about one agent')
    . $lnk('settlements.php', '🤝', 'हिसाब मिलान', 'Commission & wallet settlement')
    . $lnk('agent-sales.php', '🧾', $agentV ? 'मेरो बिक्री' : 'एजेन्ट बिक्री', 'Sales by agent')
    . $lnk('agent-ranking.php', '🏆', 'र्‍याङ्किङ', 'Agent rankings')
    . $lnk('analytics.php', '📉', 'बिक्री रिपोर्ट', 'Analytics'),
    0];
$apps['m'] = ['💵', 'हिसाब', 'Accounts', '#166534',   // mc2: was "पैसा · Money"
    '',
    $lnk('counter-form.php', '🧾', 'दैनिक काउन्टर हिसाब', 'Daily counter form · A4 print', 0, true)   // cc1 (owner 1 Dec): the paper form
    . $lnk('counter-ho-report.php', '🏢', 'HO संकलन विवरण', 'HO daily collection report')
    . $lnk('cash-book.php', '📒', 'क्यास बुक', 'Cash book', 0, true)
    . $lnk('payments.php', '✅', 'भुक्तानी जाँच', 'Verify payments', $tkPend)
    . $lnk('shift.php', '🕒', 'सिफ्ट र नगद', 'Shift & cash handover')
    . $lnk('accounting.php', '📚', 'लेखा / ऋण', 'Accounting, loans & ledgers')
    . $lnk('payroll.php', '💼', 'तलब', 'Salary / payroll')
    . $lnk('reconcile.php', '⚖️', 'पैसा मिलान', 'Money reconciliation')
    . $lnk('pnl.php', '📈', 'नाफा / घाटा', 'Profit & loss'),
    0];
/* 16 Nov 2026 (Master v2 P6-10b): today's WhatsApp reply time — the AI against
   its 30-second target, a person against 5 minutes — on top of Messages & AI.
   Shown only once WaInbox::responseStats() exists and to whoever may open the inbox. */
$replyTime = '';
if (isset($navOk['wa-inbox.php'])) {
    try {
        require_once INCLUDE_PATH . '/wainbox.php';
        if (method_exists('WaInbox', 'responseStats')) {
            $rs   = WaInbox::responseStats(date('Y-m-d'));
            $secs = static function ($s): string {
                if ($s === null) {
                    return '—';
                }
                $s = (int) round((float) $s);
                return $s < 60 ? $s . ' s' : intdiv($s, 60) . 'm ' . ($s % 60) . 's';
            };
            $pct  = static fn($p): string => $p === null ? '' : ' · ' . (int) round((float) $p) . '% ✓';
            $cell = static function (string $val, string $label, bool $hot) use ($e): string {
                return '<a class="' . ($hot ? 'hot' : '') . '" href="/admin/wa-inbox.php"><b>' . $e($val) . '</b><small>' . $e($label) . '</small></a>';
            };
            $replyTime = '<div class="mg-n" aria-label="Reply time today">'
                . $cell($secs($rs['ai_avg_s'] ?? null), 'AI जवाफ · AI reply (' . (int) ($rs['ai_n'] ?? 0) . ') · target <30 s' . $pct($rs['ai_within_30s_pct'] ?? null),
                    ($rs['ai_avg_s'] ?? null) !== null && (float) $rs['ai_avg_s'] > 30)
                . $cell($secs($rs['agent_avg_s'] ?? null), 'मान्छे · Person (' . (int) ($rs['agent_n'] ?? 0) . ') · target <5 min' . $pct($rs['agent_within_5m_pct'] ?? null),
                    ($rs['agent_avg_s'] ?? null) !== null && (float) $rs['agent_avg_s'] > 300)
                . '</div>';
        }
    } catch (Throwable $ex) {
        $replyTime = '';
    }
}
$apps['w'] = ['💬', 'म्यासेज र AI', 'Messages & AI', '#128C4A',
    $replyTime,
    $lnk('wa-inbox.php', '💬', 'WhatsApp इनबक्स', 'Chats & groups', 0, true)
    . $lnk('messenger-inbox.php', '📘', 'Messenger इनबक्स', 'Facebook chats — reply in 24 h')
    . $lnk('wa-manager.php', '📲', 'WhatsApp म्यानेजर', 'Sending, wallet, API status')
    . $lnk('wa-outbox.php', '📤', 'पठाएको', 'Outbox')
    . $lnk('wa-templates.php', '🧩', 'टेम्प्लेट', 'WhatsApp templates')
    . $lnk('facebook.php', '📘', 'Messenger AI', 'Facebook Messenger')
    . $lnk('ai-brain.php', '🤖', 'AI ले के जवाफ दिन्छ', 'One AI — the WhatsApp brain')
    . $lnk('ai-activity.php', '🧠', 'AI ले के गर्‍यो', 'AI activity')
    . $lnk('messages-log.php', '🗒️', 'म्यासेज लग', 'WhatsApp & SMS logs')
    . (isset($navOk['settings.php']) ? $raw('/admin/settings.php#cat=messages', '🔑', 'API key र सेटिङ', 'WhatsApp API · Messenger · AI keys') : ''),
    0];
/* pro1 (24 Dec 2026): a critical fault is counted on the tile - it stood on the Health page only, which nobody opens unasked */
$hBad = '';
if (Auth::isSuperadmin()) {
    require_once INCLUDE_PATH . '/health.php';
    $hN   = Health::summary()['critical'];
    $hBad = $hN > 0 ? ' 🔴' . $hN : '';
}
$apps['g'] = ['⚙️', 'सेटिङ', 'Settings', '#475569',
    '',
    $lnk('easy-settings.php', '🤖', 'AI लाई भनेर बदल्ने', 'Tell S Hari AI — it shows, then changes', 0, true)
    . $lnk('settings.php', '⚙️', 'सबै सेटिङ (५ भाग)', 'All settings in 5 groups')
    . $lnk('company.php', '🏢', 'कम्पनी र शाखा', 'Company & branches')
    . $lnk('sessions.php', '🛡️', 'लगइन सुरक्षा', 'Sessions & login security')
    . $lnk('backup.php', '💾', 'ब्याकअप', 'Backups')
    . $lnk('health.php', '🩺', 'सिस्टम ठीक छ?' . $hBad, 'System health')
    . $lnk('activity-log.php', '🧾', 'कसले के गर्‍यो', 'Activity log'),
    0];
/* mc2 (3 Dec 2026, canvas tile "स्टाफ"): staff logins, roles and drivers in one app (staff.php and
   permissions.php moved here from the Agents app; every link keeps its own menu permission). */
$apps['f'] = ['🧑', 'स्टाफ', 'Staff', '#334155',
    '',
    $lnk('staff.php', '🔑', 'स्टाफ लगइन र पासवर्ड', 'Staff logins & passwords', 0, true)
    . $lnk('permissions.php', '🛡️', 'अधिकार', 'Roles & permissions')
    . $lnk('login-reset.php', '🔑', 'सजिलो लगइन', 'Easy login & reset')
    . $lnk('login-requests.php', '🆔', 'लगइन तयार', 'Login setup & PIN')
    . $lnk('drivers.php', '👨‍✈️', 'चालक र बस स्टाफ', 'Drivers & bus crew')
    . $lnk('sessions.php', '🛡️', 'लगइन सुरक्षा', 'Sessions & login security'),
    0];
$meLinks = '';
if ((string) ($admin['role'] ?? '') !== 'viewer') {
    $meLinks .= '<a class="mg-a big" href="/me/"><i aria-hidden="true">🪪</i><span><b>मेरो विवरण र कागजात</b><small>My details · ID card · documents</small></span></a>';
}
$meLinks .= $raw('/admin/quick-unlock.php', '🔐', 'लक: Pattern / PIN', ($qk['pin'] || $qk['pattern']) ? 'Change or remove' : 'Optional — opens faster next time');
if (!$viaOtp) {
    $meLinks .= $raw('/admin/change-password.php', '🔑', 'पासवर्ड', 'Change password');
}
$meLinks .= AdminSessions::signOutHidden() ? '' : $raw('/admin/logout.php', '🔒', 'लक गर्ने', 'Lock this app now');
/* mc2: who you are (photo, full name, role, ID number, card status) - left the greeting line, kept here */
$meWho = '<div class="mg-who">' . ($photo !== '' ? '<img class="mg-av" src="' . $e($photo) . '" alt="" width="44" height="44">'
         : '<span class="mg-ini" aria-hidden="true">' . $e(mb_strtoupper(mb_substr($name, 0, 1)) ?: '★') . '</span>')
       . '<div><b>' . $e($name) . '</b><small>' . $e($roleL) . ($idNo !== '' ? ' · ' . $e($idNo) : '') . ($chip !== null ? ' · ' . $e($chip[1]) : '') . '</small></div></div>';
$apps['u'] = ['🙂', 'म', 'Me', '#0B1220', $meWho, $meLinks, 0];

$rest = array_merge($tiles['hero'], $tiles['more']);
$restH = '';
foreach ($rest as $t) {
    $restH .= '<a class="mg-a" href="' . $e($t['href']) . '"><i aria-hidden="true">' . $e($t['icon']) . '</i><span><b>' . $e($t['ne']) . '</b><small>' . $e($t['en']) . '</small></span>'
            . ($t['badge'] > 0 ? '<em>' . (int) $t['badge'] . '</em>' : '') . '</a>';
}
if ($office) {
    $restH .= $raw('/admin/index.php', '📈', 'ड्यासबोर्ड', 'Full dashboard') . $raw('/admin/hub.php', '🗂️', 'सबै पेज', 'All pages by category');
}
$apps = array_filter($apps, static fn(array $a): bool => $a[5] !== '');

/* =====================================================================
 *  mc2 (3 Dec 2026) - the owner's "Home" canvas: the first screen is 12
 *  card tiles in the canvas order. Three open a page straight away
 *  (नयाँ बुकिङ, भुक्तानी, कार्ड प्रिन्ट), the rest open their app window as
 *  before. A tile shows only when this person may open what is behind it
 *  (the same admin_nav() check as every link here), so an agent never sees
 *  the office's tiles. Pickup calls, Bus, Pickup / Drop, Messages & AI and
 *  Me left the first screen: each is still its own app, one tap away under
 *  "सबै · All" in the bottom bar, with its badge (and the pickup-call count
 *  also rides on that सबै button and on the strip chip).
 * ===================================================================== */
$osOrder = ['n', 't', 'c', 's', 'v', 'a', 'q', 'y', 'l', 'm', 'h', 'f', 'g'];
$osExtra = ['k', 'b', 'p', 'w', 'u'];
/* a Nepal desk books on its own counter page - the menu's "Book ticket" rule (RoleMenu::build np_desk) */
$npDesk = false;
try {
    require_once INCLUDE_PATH . '/counterdesk.php';
    $npCode = (string) (CounterDesk::forAdmin($me)['code'] ?? '');
    $npDesk = $npCode !== '' && CounterDesk::currency($npCode) === 'NPR';
} catch (Throwable $ex) {
    $npDesk = false;
}
$bookHref = $npDesk && isset($navOk['nepal-counter.php']) ? '/admin/nepal-counter.php' : '/admin/smartbook.php';   // quick-ticket.php only redirects to smartbook.php
$osLinks = array_filter([   // key => [href, ne, en, badge]
    'n' => isset($navOk['quick-ticket.php']) ? [$bookHref, 'नयाँ बुकिङ', 'New booking', 0] : null,
    'v' => isset($navOk['payments.php']) ? ['/admin/payments.php', 'भुक्तानी', 'Payments', $tkPend]
         : ($agentV && isset($navOk['agent-deposits.php']) ? ['/admin/agent-deposits.php', 'भुक्तानी', 'Pay company', 0] : null),
    'q' => isset($navOk['card-print.php']) ? ['/admin/card-print.php', 'कार्ड प्रिन्ट', 'Card print', 0] : null,
    'y' => isset($navOk['visiting-cards.php']) ? ['/admin/visiting-cards.php', 'भिजिटिङ कार्ड', 'Visiting cards', 0] : null,   // 4 Dec 2026 (vc1)
]);
$osRow = static function (string $k, array $a) use ($e, $osSvg, $osIcon, $osTone): string {   // an app row in "सबै" - opens that app's window
    return '<button type="button" class="mg-a" data-os="' . $k . '" data-tone="' . $osTone($k) . '" aria-haspopup="dialog"><i class="os-ic" aria-hidden="true">' . $osSvg($osIcon[$k] ?? 'grid') . '</i>'
         . '<span><b>' . $e($a[1]) . '</b><small>' . $e($a[2]) . '</small></span>' . ($a[6] > 0 ? '<em>' . (int) $a[6] . '</em>' : '') . '</button>';
};
$osGo = static function (string $k, array $l) use ($e, $osSvg, $osIcon, $osTone): string {     // a page row in "सबै"
    return '<a class="mg-a" href="' . $e($l[0]) . '" data-tone="' . $osTone($k) . '"><i class="os-ic" aria-hidden="true">' . $osSvg($osIcon[$k] ?? 'grid') . '</i>'
         . '<span><b>' . $e($l[1]) . '</b><small>' . $e($l[2]) . '</small></span>' . ($l[3] > 0 ? '<em>' . (int) $l[3] . '</em>' : '') . '</a>';
};
$xMore = '';
foreach ($osExtra as $k) {
    if (isset($apps[$k])) {
        $xMore .= $osRow($k, $apps[$k]);
    }
}
$xMenu = '';
foreach ($osOrder as $k) {
    if (isset($osLinks[$k])) {
        $xMenu .= $osGo($k, $osLinks[$k]);
    } elseif (isset($apps[$k])) {
        $xMenu .= $osRow($k, $apps[$k]);
    }
}
$apps['x'] = ['🧩', 'सबै', 'All apps', '#64748B', '',
    ($xMore !== '' ? '<h4 class="os-h">थप एप · More apps</h4>' . $xMore : '')
    . ($xMenu !== '' ? '<h4 class="os-h">मेनु · Menu</h4>' . $xMenu : '')
    . ($restH !== '' ? '<h4 class="os-h">छिटो काम · Shortcuts</h4>' . $restH : ''),
    $nCalls];

/* 16 Nov 2026 (Master v2 P3-3a): the office's "what needs you now" under the
   apps — slow buses (make a promo card), refunds waiting (settled by hand),
   idle agents, payments to verify … Read-only: every card only opens the
   page that does the job, and each is gated on that page's permission. */
$watchHtml = '';
if ($office) {
    try {
        require_once INCLUDE_PATH . '/aiwatch.php';
        $watchHtml = AiWatch::render(AiWatch::forOffice());
    } catch (Throwable $ex) {
        $watchHtml = '';
    }
}

/* mc2 (3 Dec 2026, canvas): the bottom bar - गृह (this page) · बुकिङ · टिकट · सबै (every app, the window "x").
   [href, $osPaths icon, Nepali label, English for the aria-label, this page?] */
$dock = array_values(array_filter([
    ['/admin/home.php', 'home', 'गृह', 'Home', true],
    isset($navOk['quick-ticket.php']) ? [$bookHref, 'plus', 'बुकिङ', 'Booking', false] : null,
    isset($navOk['bookings.php']) ? ['/admin/bookings.php', 'ticket', 'टिकट', 'Tickets', false] : null,
]));

/* =====================================================================
 *  4 Dec 2026 (home2) - owner: "ticket kaatna one click mai home page main
 *  animate hos" + "admin panel ma pahile first page mai table-wise herna
 *  milthyo ... ek click mai pahile jastai".
 *    1. ONE big orange "टिकट काट्नुहोस् · Book ticket" button under the
 *       greeting -> the same $bookHref as the 'n' tile (SmartBook, or the
 *       Nepal counter page at an NPR desk), only for a login the 'n' tile
 *       shows to (the same admin_nav() check: quick-ticket.php).
 *    2. "आजका टिकट · Today's tickets": the last 8 bookings made today that
 *       this login may see - bookings.view only, an agent's own sales only
 *       (Auth::bookingScopeAdminId), a counter clerk's own desk only when
 *       desk isolation is on (shg_booking_trip_filters, the very function
 *       admin/bookings.php runs) - each with View / Edit / Ticket one tap away.
 *  One query on the created_at index, LIMIT 8, in try/catch: a failure only
 *  hides the block, Home itself always opens.
 * ===================================================================== */
$h2Book    = isset($navOk['quick-ticket.php']);   // 4 Dec 2026 (home2): the same check as the 'n' tile and the dock's बुकिङ
/* mg2 (owner 4 Dec 2026): "website / app ma admin + agent panel jata kartai same, sajilo, ek click, animated;
   seat management ra agent card management pani thau ma hos". One grid of big animated tiles under the Book
   button - the same on the website and inside the Android app (both open this page). Each tile shows only when
   this login may open that page (the same admin_nav() check as every other link here), so an agent sees
   own tickets / own card / chalani, the office sees seats, cards, agents too. Links only - no new query. */
$mgTiles = array_values(array_filter([
    isset($navOk['bus-control.php']) ? ['/admin/bus-control.php', '💺', 'सिट व्यवस्थापन', 'Seat management', 'blue'] : null,
    isset($navOk['seatmap.php'])     ? ['/admin/seatmap.php', '🪑', 'सिट सार्ने', 'Shift / block seat', 'blue'] : null,
    isset($navOk['manifest.php'])    ? ['/admin/manifest.php', '📋', 'चलानी', 'Chalani · seat chart', 'teal'] : null,
    isset($navOk['bookings.php'])    ? ['/admin/bookings.php', '🎫', $agentV ? 'मेरा टिकट' : 'सबै टिकट', 'Find · edit · print', 'blue'] : null,
    isset($navOk['visiting-cards.php']) ? ['/admin/visiting-cards.php', '🪪', Auth::can('staff.manage') ? 'एजेन्ट कार्ड' : 'मेरो कार्ड', 'Visiting · ID card', 'warm'] : null,
    isset($navOk['card-print.php'])  ? ['/admin/card-print.php', '🖨️', 'कार्ड प्रिन्ट', 'Print many cards', 'warm'] : null,
    isset($navOk['people.php'])      ? ['/admin/people.php', '👥', 'एजेन्ट / स्टाफ', 'Agents & staff', 'green'] : null,
    $hbOn && $hbWho !== null ? ['#hisab', '📒', 'हिसाब-किताब', 'Accounts help', 'green'] : null,
]));
$h2Rows    = [];
$h2Ok      = false;
$h2Desk    = '';
$h2CanEdit = Auth::can('bookings.edit');
if ($canTk) {
    try {
        require_once __DIR__ . '/_booking_filters.php';
        $h2W = ['b.created_at >= CURDATE()', 'b.created_at < CURDATE() + INTERVAL 1 DAY'];
        $h2P = [];
        if ($scopeId !== null) {   // an agent: own sales only (admin/bookings.php line "b.sold_by_admin_id = :scope")
            $h2W[] = 'b.sold_by_admin_id = :h2Scope';
            $h2P['h2Scope'] = $scopeId;
        }
        shg_booking_trip_filters($h2W, $h2P, []);   // desk isolation, exactly as the register applies it (no user input here)
        $h2Desk = (string) (Auth::deskScopeCode() ?? '');
        $h2Fx   = CounterDesk::frozenColumns()['bookings'] ? 'b.fx_currency, b.fx_total, b.fx_rate' : 'NULL AS fx_currency, NULL AS fx_total, NULL AS fx_rate';
        $h2Rows = Database::fetchAll(
            "SELECT b.id, b.pnr, b.status, b.total_amount, b.booking_mode, b.created_at, " . $h2Fx . ",
                    r.from_city, r.to_city, bl.travel_date, COALESCE(s.dep_time_override, r.dep_time) AS dep_time,
                    (SELECT GROUP_CONCAT(bs.seat_no ORDER BY bs.seat_no SEPARATOR ' ')
                       FROM booking_seats bs WHERE bs.booking_id = b.id AND bs.released_at IS NULL) AS seats,
                    (SELECT bp.full_name FROM booking_passengers bp WHERE bp.booking_id = b.id ORDER BY bp.is_primary DESC, bp.id LIMIT 1) AS passenger,
                    (SELECT COUNT(*) FROM booking_passengers bp WHERE bp.booking_id = b.id) AS pax_count,
                    EXISTS (SELECT 1 FROM tickets t WHERE t.booking_id = b.id AND COALESCE(t.is_void, 0) = 0) AS has_ticket
               FROM bookings b
               LEFT JOIN booking_legs bl ON bl.booking_id = b.id AND bl.leg_type = 'outbound'
               LEFT JOIN schedules s     ON s.id = bl.schedule_id
               LEFT JOIN routes r        ON r.id = s.route_id
              WHERE " . implode(' AND ', $h2W) . "
              ORDER BY b.created_at DESC, b.id DESC
              LIMIT 8",
            $h2P
        );
        $h2Ok = true;
    } catch (Throwable $ex) {
        $h2Rows = [];
        $h2Ok   = false;
    }
}
$h2St = static fn(string $s): string => match ($s) {
    'confirmed' => 'पक्का · Confirmed',
    'completed' => 'पूरा · Completed',
    'pending'   => 'बाँकी · Pending',
    'cancelled' => 'रद्द · Cancelled',
    'expired'   => 'समाप्त · Expired',
    default     => ucfirst($s),
};
$h2Seats = static function (array $b): string {
    $toks = array_values(array_filter(explode(' ', (string) ($b['seats'] ?? '')), static fn($t) => $t !== ''));
    if ($toks === []) {
        return '—';
    }
    if (class_exists('Seats')) {
        try {
            return implode(' ', array_map(static fn($t) => Seats::displayLabel((string) $t, 'sleeper', (string) ($b['booking_mode'] ?? 'sharing') ?: 'sharing'), $toks));
        } catch (Throwable $ex) {
            // fall back to the stored seat numbers
        }
    }
    return implode(' ', $toks);
};
$h2Money = static function (array $b) use ($h2Desk): string {
    try {
        return $h2Desk !== '' ? shg_booking_desk_money((float) $b['total_amount'], $h2Desk, $b) : inr((float) $b['total_amount']);
    } catch (Throwable $ex) {
        return inr((float) $b['total_amount']);
    }
};

admin_header('Management', 'home.php');
?>
<style>
.mg{max-width:1120px;margin:0 auto;padding-bottom:84px}
/* mc2 (3 Dec 2026, the owner's "Home" canvas): the page opens on the greeting. "Management" stays the page's
   heading for screen readers only. Colours come from the admin theme (light or dark, per device) - never forced. */
main.wrap>h1{position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
.tb{box-shadow:inset 0 -3px 0 #DC143C,0 1px 8px rgba(0,0,0,.15)}
:root[data-theme="dark"] .tb{box-shadow:inset 0 -3px 0 #FF5C74,0 1px 8px rgba(0,0,0,.15)}
.tb .brand-logo{box-sizing:border-box;width:44px;height:36px;padding:5px 4px;border-radius:10px;background:#fff;object-fit:contain;filter:none}
/* mc2 review: on a phone Home's bar has no search pill, so the brand shows - the canvas's short wordmark
   "S HARI GLOBAL", not the full company name cut off with "…". Wider screens keep the full name + Manage.
   (The top bar is outside main.wrap, so admin_bigtext_js never touches the hidden text.) */
@media (max-width:600px){
  .tb .brand,.tb:not(:has(.tb-search)) .brand{display:flex;align-items:center;gap:8px;min-width:0;font-size:0!important;overflow:hidden;white-space:nowrap}
  .tb .brand span{display:none}
  .tb .brand::after{content:"S HARI GLOBAL";font-family:var(--font-brand,Cinzel,Georgia,serif);font-size:17px;line-height:24px;font-weight:800;letter-spacing:.02em;color:var(--on-navy,#fff);overflow:hidden;text-overflow:ellipsis}
}
@media (max-width:399px){   /* 360-399px phones (375 measured 3 Dec): the whole word still fits next to the photo and the lock */
  .tb .brand,.tb:not(:has(.tb-search)) .brand{gap:6px}
  .tb .brand-logo{width:40px;height:34px;padding:5px 3px}
  .tb .brand::after{font-size:15px;letter-spacing:0}
}
.mg-me{display:flex;align-items:center;gap:10px;margin:4px 0 16px}
.mg-me div{flex:1;min-width:0}.mg-me h2{margin:0;font-size:22px;line-height:28px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.mg-me p{margin:2px 0 0;font-size:14px;line-height:20px;color:var(--mut)}
.mg-ib{display:inline-flex;align-items:center;justify-content:center;gap:5px;min-width:48px;min-height:48px;padding:0 12px;border-radius:99px;border:1px solid var(--line);background:var(--card);color:inherit;font:inherit;font-size:18px;font-weight:700;text-decoration:none;cursor:pointer}
.mg-who{display:flex;align-items:center;gap:12px;margin:0 0 12px}
.mg-who div{min-width:0}.mg-who b{display:block;font-size:17px;line-height:22px}.mg-who small{display:block;font-size:14px;line-height:20px;color:var(--mut)}
.mg-av{width:44px;height:44px;border-radius:50%;object-fit:cover;flex:0 0 auto}
.mg-ini{width:44px;height:44px;border-radius:50%;flex:0 0 auto;display:flex;align-items:center;justify-content:center;font-weight:900;color:#fff;background:#0054A8}
/* the canvas search field: 52px, the magnifier inside, no button - Enter / the phone's search key sends,
   and a sentence with no hit still goes on to S Hari AI (as before) */
.mg-find{margin:0 0 16px}
.mg-find label{display:flex;align-items:center;gap:10px;height:52px;padding:0 14px;border-radius:14px;border:1px solid var(--fx-line-control,#7D8AA0);background:var(--card);cursor:text}
.mg-find label:focus-within{outline:3px solid var(--fx-focus,#0054A8);outline-offset:2px}
.mg-find label svg{width:22px;height:22px;color:var(--mut);flex:0 0 auto}
main.wrap .mg-find input{flex:1;min-width:0;height:100%;min-height:0;margin:0;padding:0;border:0;border-radius:0;outline:0;box-shadow:none;background:transparent;color:var(--ink);font:inherit;font-size:16px;-webkit-appearance:none;appearance:none}
.mg-find input::placeholder{color:var(--mut);opacity:1}
.mg-sr{position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
.mg-ask{margin:0 0 12px;padding:10px;border-radius:14px;border:1px solid var(--line);background:var(--card);display:grid;gap:8px}
.mg-ask p{margin:0;font-size:13.5px;opacity:.85}.mg-ask .more a{color:inherit}
.mg-ask>button{justify-self:start;min-height:40px;padding:0 14px;border-radius:10px;border:0;background:#F07C1F;color:#fff;font:inherit;font-weight:800}
.mg-hit{display:flex;gap:10px;align-items:center;justify-content:space-between;flex-wrap:wrap;padding:8px 10px;border-radius:10px;background:rgba(127,127,127,.08)}
.mg-hit b{font-size:15px}.mg-hit small{display:block;font-size:12.5px;opacity:.75;margin-top:2px}
.mg-hit .st{font-size:11px;font-weight:800;text-transform:uppercase;padding:2px 7px;border-radius:99px;background:rgba(127,127,127,.2);margin-left:4px}
.mg-hit .st.confirmed,.mg-hit .st.completed{background:#DCFCE7;color:#166534}.mg-hit .st.pending{background:#FEF3C7;color:#92400E}.mg-hit .st.cancelled{background:#FEE2E2;color:#991B1B}
.mg-hit .go{display:flex;gap:6px;flex-wrap:wrap}
.mg-hit .go a{display:inline-flex;align-items:center;min-height:38px;padding:0 12px;border-radius:99px;border:1px solid var(--line);color:inherit;text-decoration:none;font-weight:800;font-size:13px;white-space:nowrap}
.mg-hit .go a.wa{border-color:#128C4A;color:#128C4A}
.mg-strip{display:flex;gap:8px;overflow-x:auto;margin:0 0 10px;padding-bottom:2px;scrollbar-width:none}
.mg-strip a{flex:0 0 auto;max-width:86vw;padding:9px 13px;border-radius:99px;border:1px solid var(--line);background:var(--card);color:inherit;text-decoration:none;font-weight:700;font-size:14px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.mg-strip a.hot{border-color:#F07C1F;color:#B4560C}
.mg-n{display:flex;gap:8px;margin:0 0 10px}
.mg-n a{flex:1;padding:9px 10px;border-radius:12px;background:rgba(0,84,168,.07);color:inherit;text-decoration:none}
.mg-n b{display:block;font-size:22px;line-height:1.1}.mg-n small{font-size:11.5px;color:var(--mut);font-weight:700}
.mg-n a.hot{background:rgba(240,124,31,.14)}
.mg-list{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
.mg-list>.os-h{grid-column:1/-1;margin:10px 0 0}.mg-list>.os-h:first-child{margin-top:0}
button.mg-a{width:100%;background:transparent;font:inherit;color:inherit;text-align:left;cursor:pointer}
.mg-a i.os-ic{width:36px;height:36px;border-radius:11px;display:flex;align-items:center;justify-content:center;background:var(--tb);color:var(--tf)}
.mg-a i.os-ic svg{width:22px;height:22px}
.mg-a{position:relative;display:flex;align-items:center;gap:9px;min-height:56px;padding:8px 10px;border-radius:12px;border:1px solid var(--line);color:inherit;text-decoration:none;min-width:0}
.mg-a:active{background:rgba(0,84,168,.08)}
.mg-a i{font-style:normal;font-size:20px;flex:0 0 auto}
.mg-a span{min-width:0}.mg-a b{display:block;font-size:15px;line-height:1.25}.mg-a small{display:block;font-size:14px;color:var(--mut);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.mg-a.big{grid-column:1/-1;min-height:60px;background:var(--osc,#0054A8);border-color:var(--osc,#0054A8);color:#fff}
.mg-a.big b{font-size:16px}.mg-a.big small{color:rgba(255,255,255,.85)}
.mg-a em{position:absolute;top:-6px;right:-4px;min-width:24px;height:24px;padding:0 6px;border-radius:99px;background:#D7263D;color:#fff;font-style:normal;font-size:14px;font-weight:800;display:flex;align-items:center;justify-content:center}
.mg-trips{display:grid;gap:6px;margin:0 0 10px}
.mg-trip{display:flex;align-items:center;gap:8px;padding:8px 10px;border-radius:12px;border:1px solid var(--line);font-size:13px}
.mg-trip div{flex:1;min-width:0}.mg-trip b{display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.mg-trip small{color:var(--mut)}
.mg-trip a{flex:0 0 auto;min-height:36px;display:inline-flex;align-items:center;padding:0 10px;border-radius:9px;border:1px solid var(--line);color:inherit;text-decoration:none;font-weight:700;font-size:12px}
.mg-bar2{height:4px;border-radius:9px;background:rgba(127,127,127,.2);margin-top:4px;overflow:hidden}.mg-bar2 u{display:block;height:100%;background:#1E9E5A}
.mg-flash{padding:10px 13px;border-radius:11px;font-weight:700;margin-bottom:10px}
.mg-flash.ok{background:#DEF4E4;color:#14602E}.mg-flash.bad{background:#F7DCDC;color:#8A1F1F}
/* ---- launcher ---- */
/* mc2 (3 Dec 2026, canvas): "मेनु" over the tiles; each tile is a card with a tinted icon chip -
   blue, green for money (भुक्तानी, हिसाब), warm for कार्ड प्रिन्ट. The same card tiles on a phone,
   a tablet and a desktop ("एप र वेबसाइट उस्तै"); only the number per row changes. */
.os-head{display:flex;align-items:baseline;justify-content:space-between;flex-wrap:wrap;gap:2px 12px;margin:4px 0 10px}
.os-head h2{margin:0;font-size:18px;line-height:24px;font-weight:700}
.os-head h2 small{margin-left:4px;font-size:14px;font-weight:500;color:var(--mut)}
.os-head span{font-size:14px;line-height:20px;color:var(--mut)}
.os-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:0 0 12px}
@media (min-width:620px){.os-grid{grid-template-columns:repeat(6,minmax(0,1fr));gap:12px}}
@media (min-width:980px){.os-grid{gap:14px}}   /* mc2: 6 a row on a desktop too - the 12 tiles = two full rows (was 8) */
.os-app,.mg-a{--tb:var(--fx-primary-tint,#EEF4FC);--tf:var(--fx-primary,#0054A8)}
.os-app[data-tone=green],.mg-a[data-tone=green]{--tb:var(--fx-success-soft,#E4F6EC);--tf:var(--fx-success,#11703F)}
.os-app[data-tone=warm],.mg-a[data-tone=warm]{--tb:var(--fx-accent-soft,#FFE4C7);--tf:var(--fx-accent-text,#9A4A00)}
:root[data-theme="dark"] .os-app,:root[data-theme="dark"] .mg-a{--tb:var(--fx-primary-tint,#152645);--tf:var(--fx-primary,#5B9BE8)}
:root[data-theme="dark"] .os-app[data-tone=green],:root[data-theme="dark"] .mg-a[data-tone=green]{--tb:var(--fx-success-soft,#12321F);--tf:var(--fx-success,#5FD39A)}
:root[data-theme="dark"] .os-app[data-tone=warm],:root[data-theme="dark"] .mg-a[data-tone=warm]{--tb:var(--fx-accent-soft,#3B2610);--tf:var(--fx-accent-text,#FFB15C)}
.os-app{position:relative;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px;min-height:104px;padding:12px 6px 10px;border-radius:18px;border:1px solid var(--line);background:var(--card);box-shadow:var(--fx-shadow-1,0 1px 2px rgba(18,38,78,.06),0 1px 6px rgba(18,38,78,.05));color:var(--ink);font:inherit;text-align:center;text-decoration:none;cursor:pointer;min-width:0;-webkit-tap-highlight-color:transparent;touch-action:manipulation;transition:background .12s ease,transform .12s ease}
.os-app:hover{background:var(--hover)}
.os-app:active{transform:scale(.97)}
.os-app:focus-visible{outline:3px solid var(--fx-focus,#0054A8);outline-offset:2px}
.os-app i{font-style:normal;width:52px;height:52px;border-radius:16px;display:flex;align-items:center;justify-content:center;flex:0 0 auto;background:var(--tb);color:var(--tf)}
.os-app i svg{width:30px;height:30px;flex:0 0 auto}
.os-app b{font-size:15px;font-weight:600;line-height:20px;text-align:center;max-width:100%;white-space:normal;overflow-wrap:break-word}
.os-app small{font-size:14px;line-height:18px;color:var(--mut);margin-top:-6px;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.os-app em{position:absolute;top:6px;right:6px;min-width:24px;height:24px;padding:0 6px;border-radius:99px;background:#D7263D;color:#fff;font-style:normal;font-size:14px;font-weight:800;display:flex;align-items:center;justify-content:center;border:2px solid var(--card)}
@media (min-width:980px){.os-app{min-height:120px}.os-app i{width:56px;height:56px}.os-app i svg{width:32px;height:32px}}
/* the bottom bar (canvas): गृह · बुकिङ · टिकट · सबै. A flat bar on a phone; on a wider screen it floats, same colours */
.os-dock{position:fixed;left:50%;bottom:calc(10px + env(safe-area-inset-bottom,0px));transform:translateX(-50%);z-index:30;display:flex;gap:4px;padding:6px;border-radius:22px;border:1px solid var(--line);background:var(--card);box-shadow:var(--fx-shadow-2,0 4px 14px rgba(18,38,78,.08),0 2px 6px rgba(18,38,78,.05))}
.os-dock a,.os-dock button{position:relative;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;width:84px;min-height:58px;padding:0;border:0;border-radius:16px;background:none;color:var(--mut);font:inherit;font-size:14px;font-weight:600;line-height:18px;text-decoration:none;cursor:pointer;-webkit-tap-highlight-color:transparent}
.os-dock a:hover,.os-dock button:hover{color:var(--ink)}
.os-dock a:focus-visible,.os-dock button:focus-visible{outline:3px solid var(--fx-focus,#0054A8);outline-offset:-3px}
.os-dock i{font-style:normal;display:flex;align-items:center;justify-content:center;padding:2px 16px;border-radius:999px}
.os-dock i svg{width:24px;height:24px}
.os-dock [aria-current=page]{color:var(--fx-primary-strong,#003C90);font-weight:700}
.os-dock [aria-current=page] i{background:var(--fx-primary-soft,#D9E7FA)}
:root[data-theme="dark"] .os-dock [aria-current=page]{color:var(--fx-primary-strong,#8FBFFF)}
:root[data-theme="dark"] .os-dock [aria-current=page] i{background:var(--fx-primary-soft,#1B2F55)}
.os-dock em{position:absolute;top:2px;left:calc(50% + 10px);min-width:24px;height:24px;padding:0 6px;border-radius:99px;background:#D7263D;color:#fff;font-style:normal;font-size:14px;font-weight:800;display:flex;align-items:center;justify-content:center;border:2px solid var(--card)}
/* mc1 (3 Dec 2026): phones - 3 big tiles a row, the Nepali name in full (2 lines, never "…"), English one line;
   the dock = 4 equal buttons across the screen. body + !important: _guard.php admin_phone_css sets .os-app b 14px!important.
   mc2 (3 Dec 2026): the canvas sizes - 104px card, 52px chip, 30px icon, 10px gap; the dock is the flat 64px bar. */
@media (max-width:600px){
  .os-grid{grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}
  /* mc2 review: 104px min, about 108px with the English line (the canvas has none) - 4 rows clear the bar at 390x844 */
  .os-app{min-height:104px;padding:8px 4px 6px;gap:6px}
  .os-app i{width:48px;height:48px;border-radius:15px}
  .os-app i svg{width:28px;height:28px}
  body .os-app b{font-size:15px!important;font-weight:600;line-height:20px;white-space:normal;overflow:hidden;text-overflow:clip;display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2}
  body .os-app small{font-size:14px!important;margin-top:-6px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .os-dock{left:0;right:0;bottom:0;transform:none;max-width:none;margin:0;display:grid;grid-auto-flow:column;grid-auto-columns:minmax(0,1fr);gap:0;padding:0 0 env(safe-area-inset-bottom,0px);border:0;border-top:1px solid var(--line);border-radius:0;background:var(--card);box-shadow:var(--fx-shadow-2,0 4px 14px rgba(18,38,78,.08),0 2px 6px rgba(18,38,78,.05))}
  .os-dock a,.os-dock button{width:auto;min-width:0;min-height:64px;border-radius:0}
  body .os-dock a,body .os-dock button{font-size:14px!important}
  .mg{padding-bottom:96px}
}
.os-win{position:fixed;inset:0;z-index:60;display:flex;align-items:flex-end;justify-content:center;background:rgba(7,11,20,.55);-webkit-backdrop-filter:blur(3px);backdrop-filter:blur(3px)}
.os-win[hidden]{display:none}
.os-sheet{width:100%;max-width:760px;max-height:88vh;max-height:88dvh;display:flex;flex-direction:column;border-radius:22px 22px 0 0;background:var(--bg,#fff);color:var(--ink,inherit);box-shadow:0 -18px 50px -18px rgba(0,0,0,.6);animation:osUp .2s ease-out}
.os-sheet header{display:flex;align-items:center;gap:10px;padding:12px 14px 10px;border-bottom:1px solid var(--line)}
.os-sheet header i{font-style:normal;width:38px;height:38px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:20px;color:#fff;background:var(--osc)}
.os-sheet header i svg{width:22px;height:22px}
.os-sheet header h3{flex:1;margin:0;font-size:17px;font-weight:800;min-width:0}
.os-sheet header h3 small{display:block;font-size:14px;font-weight:600;color:var(--mut)}
.os-x{width:44px;height:44px;border-radius:50%;border:0;background:rgba(127,127,127,.16);color:inherit;font-size:20px;cursor:pointer}
.os-body{overflow-y:auto;overscroll-behavior:contain;padding:12px 14px calc(18px + env(safe-area-inset-bottom,0px))}
.os-body section[hidden]{display:none}
.os-h{margin:16px 0 8px;font-size:14px;font-weight:800;letter-spacing:.04em;text-transform:uppercase;color:var(--mut)}
@media (min-width:760px){.os-win{align-items:center}.os-sheet{border-radius:20px;max-height:80vh;animation-name:osIn}.os-body .mg-list{grid-template-columns:repeat(3,minmax(0,1fr))}}
@keyframes osUp{from{transform:translateY(40px);opacity:.4}to{transform:none;opacity:1}}
@keyframes osIn{from{transform:scale(.96);opacity:.4}to{transform:none;opacity:1}}
@media (prefers-reduced-motion:reduce){.os-sheet{animation:none}.os-app{transition:none}.os-app:active{transform:none}}
/* ---- 16 Nov 2026 (P2-1g): "Install app" chip - hidden until the browser can install ---- */
.mg-inst{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 10px}
.mg-inst[hidden],.mg-inst ol[hidden]{display:none}
.mg-inst-go{flex:1 1 0;min-width:0;min-height:48px;display:flex;align-items:center;justify-content:center;gap:8px;padding:6px 14px;border-radius:14px;border:0;background:#0054A8;color:#fff;font:inherit;font-size:15px;font-weight:800;line-height:1.2;text-align:center;cursor:pointer;-webkit-tap-highlight-color:transparent}
.mg-inst-go:active{transform:scale(.98)}
.mg-inst-x{flex:0 0 48px;width:48px;min-height:48px;border-radius:14px;border:1px solid var(--line);background:var(--card);color:inherit;font:inherit;font-size:18px;cursor:pointer}
.mg-inst-go:focus-visible,.mg-inst-x:focus-visible{outline:3px solid #F07C1F;outline-offset:2px}
.mg-inst ol{flex:1 1 100%;margin:0;padding:10px 12px 10px 32px;border-radius:12px;border:1px solid var(--line);background:var(--card);color:var(--ink);font-size:13.5px;line-height:1.45}
.mg-inst ol li+li{margin-top:4px}
.mg-inst ol small{display:block;color:var(--mut);font-size:12px}
:root[data-theme="dark"] .mg-inst-go{background:#2F6FD0}
@media (prefers-reduced-motion:reduce){.mg-inst-go:active{transform:none}}
/* ---- 4 Dec 2026 (home2): the one-click "Book ticket" hero - brand orange on a navy key, a soft pulse + shine
   every 2.5 s (none at all with prefers-reduced-motion). White text is 24px / 19px bold = large text on the orange. ---- */
.h2-book{position:relative;overflow:hidden;display:flex;align-items:center;gap:14px;width:100%;box-sizing:border-box;min-height:76px;margin:0 0 14px;padding:12px 18px;border-radius:18px;border:0;border-bottom:4px solid #0B1F44;background:linear-gradient(135deg,#ea580c 0%,#dc4f0b 55%,#c2410c 100%);color:#fff;text-decoration:none;box-shadow:0 0 0 0 rgba(234,88,12,.55),0 6px 18px -6px rgba(11,31,68,.6);animation:h2Pulse 2.5s ease-out infinite;-webkit-tap-highlight-color:transparent;touch-action:manipulation}
.h2-book::after{content:"";position:absolute;top:0;bottom:0;left:-60%;width:40%;background:linear-gradient(100deg,rgba(255,255,255,0) 0%,rgba(255,255,255,.32) 50%,rgba(255,255,255,0) 100%);transform:skewX(-18deg);animation:h2Shine 2.5s ease-in-out infinite;pointer-events:none}
.h2-book:hover{filter:brightness(1.06)}
.h2-book:active{transform:translateY(2px);border-bottom-width:2px}
.h2-book:focus-visible{outline:3px solid var(--fx-focus,#0054A8);outline-offset:3px}
.h2-book-ic{flex:0 0 auto;width:52px;height:52px;border-radius:16px;background:#0B1F44;display:flex;align-items:center;justify-content:center;font-size:28px;line-height:1;font-style:normal}
.h2-book-tx{flex:1;min-width:0;display:flex;flex-wrap:wrap;align-items:baseline;gap:0 8px}
.h2-book-tx b{font-size:24px;line-height:30px;font-weight:800;color:#fff}
.h2-book-tx small{font-size:19px;line-height:26px;font-weight:700;color:#fff}
.h2-book-go{flex:0 0 auto;font-size:28px;line-height:1;font-weight:800;font-style:normal}
@keyframes h2Pulse{0%{box-shadow:0 0 0 0 rgba(234,88,12,.55),0 6px 18px -6px rgba(11,31,68,.6)}70%{box-shadow:0 0 0 12px rgba(234,88,12,0),0 6px 18px -6px rgba(11,31,68,.6)}100%{box-shadow:0 0 0 0 rgba(234,88,12,0),0 6px 18px -6px rgba(11,31,68,.6)}}
@keyframes h2Shine{0%{left:-60%}60%,100%{left:130%}}
@media (prefers-reduced-motion:reduce){.h2-book,.h2-book::after{animation:none}.h2-book::after{display:none}.h2-book:active{transform:none}}
/* ---- mg2 (4 Dec 2026): one-click manage grid under Book - as many 120px+ columns as fit (2 on a 320-360px phone); tiles pop in
   one after another, lift on hover, press down on tap. Tiles >= 72px tall, text >= 14px. ---- */
.mg2{display:grid;grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:10px;margin:0 0 16px}
.mg2-t{--c:#0054A8;--bg:rgba(0,84,168,.07);position:relative;display:flex;flex-direction:column;align-items:flex-start;gap:2px;min-height:76px;padding:10px 12px;border-radius:16px;border:2px solid var(--line);border-left:5px solid var(--c);background:var(--bg);color:var(--ink);text-decoration:none;box-sizing:border-box;-webkit-tap-highlight-color:transparent;touch-action:manipulation;opacity:0;transform:translateY(10px) scale(.97);animation:mg2In .42s cubic-bezier(.2,.8,.2,1) forwards;animation-delay:calc(var(--i,0) * 55ms);transition:transform .15s,box-shadow .15s}
.mg2-t[data-tone="teal"]{--c:#0F766E;--bg:rgba(15,118,110,.07)}
.mg2-t[data-tone="warm"]{--c:#C2410C;--bg:rgba(234,88,12,.07)}
.mg2-t[data-tone="green"]{--c:#067647;--bg:rgba(6,118,71,.07)}
.mg2-t i{font-style:normal;font-size:26px;line-height:30px;transition:transform .2s}
.mg2-t b{font-size:17px;line-height:22px;font-weight:800}
.mg2-t small{font-size:14px;line-height:18px;color:var(--mut)}
.mg2-t:hover{box-shadow:0 8px 18px -10px rgba(11,31,68,.55);transform:translateY(-2px)}
.mg2-t:hover i{transform:scale(1.15) rotate(-6deg)}
.mg2-t:active{transform:translateY(1px) scale(.98);box-shadow:none}
.mg2-t:focus-visible{outline:3px solid var(--fx-focus,#0054A8);outline-offset:2px}
@keyframes mg2In{to{opacity:1;transform:none}}
@media (prefers-reduced-motion:reduce){.mg2-t{animation:none;opacity:1;transform:none;transition:none}.mg2-t:hover,.mg2-t:active,.mg2-t:hover i{transform:none}}
/* ---- 4 Dec 2026 (home2): "आजका टिकट · Today's tickets" - a table on a tablet / desktop, one card per ticket on a
   phone (own layout, so .no-card keeps _guard.php's automatic card-table away). Rows >= 52px, buttons 48px, text >= 14px. ---- */
.h2-today{margin:0 0 16px;border:1px solid var(--line);border-radius:16px;background:var(--card);overflow:hidden}
.h2-head{display:flex;align-items:center;justify-content:space-between;gap:4px 10px;flex-wrap:wrap;padding:4px 8px 4px 14px;border-bottom:1px solid var(--line)}
.h2-head h2{margin:0;font-size:18px;line-height:24px;font-weight:700}
.h2-head h2 small{margin-left:4px;font-size:14px;font-weight:500;color:var(--mut)}
.h2-head a{display:inline-flex;align-items:center;min-height:48px;padding:0 8px;font-size:14px;font-weight:700;color:var(--fx-primary,#0054A8);text-decoration:none}
.h2-tbl{width:100%;border-collapse:collapse;font-size:15px}
.h2-tbl th{padding:8px 10px;text-align:left;font-size:14px;font-weight:700;color:var(--mut);border-bottom:1px solid var(--line);white-space:nowrap}
.h2-tbl td{height:52px;padding:6px 10px;border-bottom:1px solid var(--line);vertical-align:middle;font-size:15px}
.h2-tbl tbody tr:last-child td{border-bottom:0}
.h2-tbl td small{display:block;font-size:14px;line-height:18px;color:var(--mut)}
.h2-pnr{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-weight:700;color:inherit;text-decoration:none}
.h2-st{display:inline-block;padding:3px 10px;border-radius:99px;font-size:14px;font-weight:700;white-space:nowrap;background:rgba(127,127,127,.16)}
.h2-st.confirmed,.h2-st.completed{background:#DCFCE7;color:#166534}.h2-st.pending{background:#FEF3C7;color:#92400E}.h2-st.cancelled,.h2-st.expired{background:#FEE2E2;color:#991B1B}
.h2-go{display:flex;gap:6px;justify-content:flex-end;flex-wrap:wrap}
.h2-go a{display:inline-flex;align-items:center;justify-content:center;gap:4px;min-height:48px;min-width:48px;box-sizing:border-box;padding:0 12px;border-radius:12px;border:1px solid var(--line);color:inherit;text-decoration:none;font-size:14px;font-weight:700;white-space:nowrap}
.h2-go a:focus-visible,.h2-head a:focus-visible,.h2-pnr:focus-visible{outline:3px solid var(--fx-focus,#0054A8);outline-offset:2px}
.h2-go a.tk{background:#0B1F44;border-color:#0B1F44;color:#fff}
:root[data-theme="dark"] .h2-go a.tk{background:#1B3A75;border-color:#1B3A75}
.h2-empty{margin:0;padding:14px;font-size:15px;color:var(--mut)}
@media (max-width:700px){
  .h2-tbl thead{position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0,0,0,0);border:0}
  .h2-tbl,.h2-tbl tbody{display:block}
  .h2-tbl tr{display:grid;grid-template-columns:minmax(0,1fr) auto;grid-template-areas:"pax st" "rt amt" "pnr seat" "act act";gap:4px 10px;padding:12px 14px;border-bottom:1px solid var(--line)}
  .h2-tbl tbody tr:last-child{border-bottom:0}
  .h2-tbl td{display:block;height:auto;min-width:0;padding:0;border:0}
  .h2-tbl td.c-pax{grid-area:pax;font-size:16px;font-weight:700;overflow-wrap:anywhere}
  .h2-tbl td.c-st{grid-area:st;justify-self:end}
  .h2-tbl td.c-rt{grid-area:rt}
  .h2-tbl td.c-amt{grid-area:amt;justify-self:end;font-weight:800}
  .h2-tbl td.c-pnr{grid-area:pnr}
  .h2-tbl td.c-seat{grid-area:seat;justify-self:end;font-size:14px}
  .h2-tbl td.c-seat::before{content:"सिट · ";color:var(--mut)}
  .h2-tbl td.c-act{grid-area:act;margin-top:6px}
  .h2-tbl td.c-rt small{display:inline}
  .h2-go{justify-content:stretch}
  .h2-go a{flex:1 1 0;padding:4px 8px;white-space:normal;text-align:center;line-height:18px}   /* 360px: three buttons share the row, a label may take 2 lines */
}
@media (max-width:380px){.h2-book{gap:10px;padding:12px 14px}.h2-book-tx b{font-size:22px;line-height:28px}.h2-book-ic{width:48px;height:48px}}
/* hb1 (4 Dec 2026): हिसाब-किताब सहायक - big targets (56px+), 17px words, two buttons a row on a phone */
.hb{margin:0 0 14px;padding:14px;border-radius:18px;border:1px solid var(--line);background:var(--card)}
.hb-head{display:flex;align-items:baseline;justify-content:space-between;gap:8px;flex-wrap:wrap;margin:0 0 10px}
.hb-head h2{margin:0;font-size:20px;line-height:26px}.hb-head h2 small{margin-left:4px;font-size:14px;font-weight:500;color:var(--mut)}
.hb-head span{font-size:14px;color:var(--mut)}
.hb-btns{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px}
.hb-b{display:flex;flex-direction:column;align-items:flex-start;gap:2px;min-height:64px;padding:10px 12px;border-radius:14px;border:2px solid var(--line);color:var(--ink);text-decoration:none;-webkit-tap-highlight-color:transparent}
.hb-b i{font-style:normal;font-size:24px;line-height:28px}.hb-b b{font-size:17px;line-height:22px}.hb-b small{font-size:13px;color:var(--mut)}
.hb-b.on{border-color:#F07C1F;background:rgba(240,124,31,.08)}
.hb-ask{display:flex;gap:8px;margin:10px 0 0}
main.wrap .hb-ask input{flex:1;min-width:0;height:52px;margin:0;padding:0 12px;border-radius:12px;border:1px solid var(--fx-line-control,#7D8AA0);background:var(--card);color:var(--ink);font:inherit;font-size:16px}
.hb-ask button{flex:0 0 auto;min-height:52px;padding:0 16px;border:0;border-radius:12px;background:#F07C1F;color:#fff;font:inherit;font-size:16px;font-weight:800;cursor:pointer}
.hb-ans{scroll-margin-top:72px;margin:12px 0 0;padding:12px;border-radius:14px;background:rgba(27,58,117,.05);border:1px solid var(--line)}
.hb-ans h3{margin:0 0 8px;font-size:18px;line-height:24px}
.hb-rows{margin:0;display:grid;gap:6px}
.hb-r{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:8px 10px;border-radius:10px;background:var(--card)}
.hb-r dt{font-size:16px;font-weight:700}.hb-r dt small{display:block;font-size:13px;font-weight:500;color:var(--mut)}
.hb-r dd{margin:0;font-size:18px;font-weight:800;text-align:right;white-space:nowrap}
.hb-r.big dd{font-size:24px}.hb-r.warn dd{color:#B54708}.hb-r.good dd{color:#067647}
.hb-lh{margin:12px 0 4px;font-size:14px;font-weight:700;color:var(--mut)}
.hb-list{margin:0;padding:0;list-style:none;display:grid;gap:4px}
.hb-list li{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:8px 10px;border-radius:10px;background:var(--card);font-size:15px}
.hb-list li span{min-width:0}.hb-list li small{display:block;font-size:13px;color:var(--mut);overflow-wrap:anywhere}
.hb-list li a{color:inherit}.hb-list li em{font-style:normal;font-weight:800;white-space:nowrap}
.hb-more,.hb-note{margin:8px 0 0;font-size:15px;line-height:22px}
.hb-go{display:flex;flex-wrap:wrap;gap:8px;margin:10px 0 0}
.hb-go a{display:inline-flex;align-items:center;min-height:44px;padding:0 14px;border-radius:99px;border:1px solid var(--line);background:var(--card);color:inherit;text-decoration:none;font-weight:700;font-size:15px}
:root[data-theme="dark"] .hb-r.warn dd{color:#FDB022}:root[data-theme="dark"] .hb-r.good dd{color:#47CD89}
@media (max-width:380px){.hb-btns{grid-template-columns:1fr 1fr}.hb-b b{font-size:16px}}
/* 4 Dec 2026: the jump to the हिसाब panel, under the Book button when the Sajilo home is on */
.h2-hb{display:flex;align-items:center;gap:10px;min-height:58px;margin:0 0 14px;padding:8px 16px;border-radius:16px;border:2px solid #0B1F44;background:#fff;color:#0B1F44;text-decoration:none;box-sizing:border-box}
.h2-hb i{font-style:normal;font-size:26px;line-height:1}.h2-hb b{font-size:20px;line-height:26px;font-weight:800}.h2-hb small{flex:1;font-size:16px;font-weight:600}
.h2-hb em{font-style:normal;font-size:24px;font-weight:800}
:root[data-theme="dark"] .h2-hb{background:transparent;color:#fff;border-color:#93c5fd}
#hisab{scroll-margin-top:72px}
</style>
<?php /* nf1 (owner 20 Dec 2026: ".network ma pani suruma fast mode ma ticket katne thau"): the same one-tap card
         on top of Home for every desk that sells on the ticket page (a Nepal desk keeps its own counter page).
         The big Book button below steps aside once the card is drawn. onetap_on 0 = Home exactly as before. */
if ($h2Book && !$npDesk && $bookHref === '/admin/smartbook.php' && Auth::can('bookings.view')) {
    (static function (array $admin): void {
        require_once INCLUDE_PATH . '/smartbook.php';
        require_once INCLUDE_PATH . '/agentwallet.php';
        $mode = SmartBook::sessionMode('');
        if ($mode === 'customer') {
            return;
        }
        /* the same values as admin/smartbook.php gives the card */
        $ownAgent  = AgentWallet::isAgentRow((int) $admin['id']) ? AgentWallet::agentCodeLabel((int) $admin['id']) : '';
        $agents    = $ownAgent !== '' ? [] : AgentWallet::sellableAgents();
        $coCode    = Settings::getString('company_agent_code', 'SHG-0001');
        $sbDesk    = (string) (CounterDesk::forAdmin((int) $admin['id'])['code'] ?? '');
        $discAgent = $mode === 'agent' && $ownAgent !== '';
        $discOffice = $mode === 'agent' && $ownAgent === '' && (string) ($admin['role'] ?? '') !== 'agent';
        $discOn    = in_array($mode, ['admin', 'counter'], true) || $discAgent || $discOffice;
        $otHome    = true;
        require __DIR__ . '/_onetap.php';
    })($admin);
    ?><style>html.ot-home #otCard,html.ot-home #otMore{margin-left:auto;margin-right:auto}html.ot-home:has(#otCard[data-ready]) #h2Book{display:none!important}</style><?php
}
?>
<?php $sjRole = (string) ($admin['role'] ?? '') === 'agent' ? 'agent' : 'admin'; require __DIR__ . '/_sajilo-host.php'; /* av1 k: Sajilo home, prints nothing while sajilo_ui_on is off */ ?>
<div class="mg">
  <?php if ($flash !== null): ?><div class="mg-flash <?= $e($flash[0]) ?>" role="status"><?= $e($flash[1]) ?></div><?php endif; ?>

  <?php /* mc2 (3 Dec 2026, canvas): "नमस्ते, <name>" + today in Nepali · this person's desk. Lock = the top bar's 🔒
           (phone) and "म · Me" under सबै; photo, role and ID number = the "म · Me" app. */ ?>
  <section class="mg-me" aria-label="You">
    <div><h2>नमस्ते, <?= $e($first) ?></h2><p><?= $e($neToday) ?><?= $deskName !== '' ? ' · कार्यालय: ' . $e($deskName) : '' ?><?= $chip !== null && $chip[0] !== 'ok' ? ' · ' . $e($chip[1]) : '' ?></p></div>
    <?php if ($others > 0): ?>
    <form method="post" action="/admin/home.php"><?= Security::csrfField() ?><input type="hidden" name="action" value="switch">
      <button class="mg-ib" type="submit" title="ID बदल्नुहोस् · Switch ID" aria-label="Switch ID">🔁</button></form>
    <?php endif; ?>
  </section>

  <?php /* 4 Dec 2026 (home2): cutting a ticket = ONE tap from Home (same door and same permission as the 'n' tile) */ ?>
  <?php if ($h2Book): ?>
  <a class="h2-book" id="h2Book" href="<?= $e($bookHref) ?>" aria-label="टिकट काट्नुहोस् · Book ticket">
    <i class="h2-book-ic" aria-hidden="true">🎫</i>
    <span class="h2-book-tx"><b>टिकट काट्नुहोस्</b><small>· Book ticket</small></span>
    <i class="h2-book-go" aria-hidden="true">→</i>
  </a>
  <?php endif; ?>
  <?php if (count($mgTiles) >= 2): ?>
  <nav class="mg2" id="mg2" aria-label="एक क्लिक व्यवस्थापन · One-click manage">
    <?php foreach ($mgTiles as $i => $t): ?>
    <a class="mg2-t" data-tone="<?= $e($t[4]) ?>" href="<?= $e($t[0]) ?>" style="--i:<?= (int) $i ?>"><i aria-hidden="true"><?= $e($t[1]) ?></i><b><?= $e($t[2]) ?></b><small><?= $e($t[3]) ?></small></a>
    <?php endforeach; ?>
  </nav>
  <?php endif; ?>
  <?php if ($h2Book): ?>
  <?php /* 4 Dec 2026 (owner, item 8): with the Sajilo home on, this button sat BELOW the whole Sajilo card. Move it
           up, right under the Sajilo header (name / wallet), once that header is drawn; no Sajilo = it stays here. */ ?>
  <script>(function () {
    var b = document.getElementById('h2Book'), sj = document.getElementById('sjHome');
    if (!b || !sj) { return; }
    function put() {
      var h = sj.querySelector('.sj-head');
      if (!h) { return false; }
      b.style.margin = '14px 0'; h.parentNode.insertBefore(b, h.nextSibling);
      var g = document.getElementById('mg2');   /* mg2: the one-click manage grid rides with the Book button */
      if (g) { b.parentNode.insertBefore(g, b.nextSibling); }
      /* the हिसाब-किताब panel sits far below the Sajilo card - one big jump button under Book (the grid has it already) */
      if (document.getElementById('hisab') && !document.getElementById('h2Hb') && !(g && g.querySelector('a[href="#hisab"]'))) {
        var a = document.createElement('a');
        a.id = 'h2Hb'; a.className = 'h2-hb'; a.href = '#hisab';
        a.innerHTML = '<i aria-hidden="true">📒</i><b>हिसाब-किताब</b><small>· Accounts help</small><em aria-hidden="true">↓</em>';
        b.parentNode.insertBefore(a, b.nextSibling);
      }
      return true;
    }
    if (put() || !('MutationObserver' in window)) { return; }
    var mo = new MutationObserver(function () { if (put()) { mo.disconnect(); } });
    mo.observe(sj, { childList: true, subtree: true });
    setTimeout(function () { mo.disconnect(); }, 8000);
  })();</script>
  <?php endif; ?>

  <?php /* hb1 (4 Dec 2026): हिसाब-किताब सहायक - big buttons, one box, the answer in big numbers. No script needed. */ ?>
  <?php if ($hbOn && $hbWho !== null): ?>
  <section class="hb" id="hisab" aria-labelledby="hbH">
    <div class="hb-head"><h2 id="hbH">📒 हिसाब-किताब <small>Accounts help</small></h2>
      <span><?= $hbWho['office'] ? 'सबैको हिसाब · Everyone' : 'तपाईंको मात्र · Only yours' ?></span></div>
    <nav class="hb-btns" aria-label="हिसाबका प्रश्न · Accounts questions">
      <?php foreach (array_keys(HisabBot::BUTTONS) as $k): $bq = HisabBot::question($k, $hbWho); ?>
      <a class="hb-b<?= $hbK === $k ? ' on' : '' ?>" href="/admin/home.php?hisab=<?= $e($k) ?>#hbAns"<?= $hbK === $k ? ' aria-current="true"' : '' ?>><i aria-hidden="true"><?= $e($bq[0]) ?></i><b><?= $e($bq[1]) ?></b><small><?= $e($bq[2]) ?></small></a>
      <?php endforeach; ?>
    </nav>
    <form method="get" action="/admin/home.php#hbAns" class="hb-ask">
      <input type="text" name="hisab_q" value="<?= $e($hbQ) ?>" maxlength="120" placeholder="लेख्नुहोस्: हिजोको बिक्री, मेरो कमिसन…" aria-label="हिसाबको प्रश्न लेख्नुहोस् · Type an accounts question" autocomplete="off" enterkeyhint="send">
      <button type="submit">सोध्ने · Ask</button>
    </form>
    <?php if (is_array($hbAns)): ?>
    <div class="hb-ans" id="hbAns" role="status" aria-live="polite">
      <h3><?= $e($hbAns['title']) ?></h3>
      <?php if ($hbAns['rows'] !== []): ?>
      <dl class="hb-rows">
        <?php foreach ($hbAns['rows'] as $r): ?><div class="hb-r <?= $e($r['tone']) ?>"><dt><?= $e($r['ne']) ?> <small><?= $e($r['en']) ?></small></dt><dd><?= $e($r['v']) ?></dd></div><?php endforeach; ?>
      </dl>
      <?php endif; ?>
      <?php if ($hbAns['list'] !== []): ?>
      <p class="hb-lh"><?= $e($hbAns['listHead']) ?></p>
      <ul class="hb-list">
        <?php foreach ($hbAns['list'] as $r): ?>
        <li><span><?php if (!empty($r['href']) && $hbView): ?><a href="<?= $e($r['href']) ?>"><b><?= $e($r['a']) ?></b></a><?php else: ?><b><?= $e($r['a']) ?></b><?php endif; ?><?= $r['b'] !== '' ? '<small>' . $e($r['b']) . '</small>' : '' ?></span><em><?= $e($r['v']) ?></em></li>
        <?php endforeach; ?>
      </ul>
      <?php if ((int) $hbAns['more'] > 0): ?><p class="hb-more">… र अरू <?= (int) $hbAns['more'] ?> · and <?= (int) $hbAns['more'] ?> more</p><?php endif; ?>
      <?php endif; ?>
      <?php if ($hbAns['note'] !== ''): ?><p class="hb-note"><?= $e($hbAns['note']) ?></p><?php endif; ?>
      <div class="hb-go">
        <?php if (is_array($hbAns['link'])): ?><a href="<?= $e($hbAns['link']['href']) ?>"><?= $e($hbAns['link']['label']) ?> →</a><?php endif; ?>
        <?php if ($hbAns['ok'] && in_array($hbK, ['sales', 'commission', 'cash', 'form'], true) && $hbAns['day'] === todayISO()): ?><a href="/admin/home.php?hisab=<?= $e($hbK) ?>&amp;hijo=1#hbAns">हिजोको हेर्ने · Yesterday</a><?php endif; ?>
        <a href="/admin/home.php">✕ बन्द · Close</a>
      </div>
    </div>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php /* 4 Dec 2026 (home2): today's tickets this login may see (bookings.view; agent = own, desk-isolated counter = own desk),
           each one tap from View / Edit / Ticket - the register's first page, back on Home */ ?>
  <?php if ($canTk && $h2Ok): ?>
  <section class="h2-today" id="h2Today" aria-labelledby="h2TodayH">
    <div class="h2-head"><h2 id="h2TodayH">आजका टिकट <small>Today's tickets</small></h2>
      <a href="/admin/bookings.php?from=<?= $e(date('Y-m-d')) ?>&amp;to=<?= $e(date('Y-m-d')) ?>">सबै हेर्नुहोस् · See all →</a></div>
    <?php if ($h2Rows === []): ?>
    <p class="h2-empty">आज अहिलेसम्म टिकट छैन · No tickets yet today.</p>
    <?php else: ?>
    <table class="h2-tbl no-card">
      <thead><tr><th scope="col">PNR</th><th scope="col">यात्रु · Passenger</th><th scope="col">रुट / समय · Route / time</th><th scope="col">सिट · Seats</th><th scope="col">रकम · Amount</th><th scope="col">स्थिति · Status</th><th scope="col"><span class="mg-sr">काम · Actions</span></th></tr></thead>
      <tbody>
      <?php foreach ($h2Rows as $b):
          $bPnr  = (string) $b['pnr'];
          $bSt   = (string) $b['status'];
          $bView = '/admin/booking-view.php?pnr=' . rawurlencode($bPnr);
          $bOpen = in_array($bSt, ['pending', 'confirmed'], true);
          $bTk   = '';
          if ((int) ($b['has_ticket'] ?? 0) === 1 && in_array($bSt, ['confirmed', 'completed'], true) && class_exists('Ticket')) {
              try {
                  $bTk = Ticket::downloadUrl($bPnr);
              } catch (Throwable $ex) {
                  $bTk = '';
              }
          }
          $bDay  = !empty($b['travel_date']) ? ((string) $b['travel_date'] === date('Y-m-d') ? 'आज' : formatDate((string) $b['travel_date'], 'j M')) : '';
          $bWhen = trim($bDay . ' ' . $fmtT($b['dep_time'] ?? null));
          $bPax  = trim((string) ($b['passenger'] ?? '')); ?>
        <tr>
          <td class="c-pnr"><a class="h2-pnr" href="<?= $e($bView) ?>"><?= $e($bPnr) ?></a></td>
          <td class="c-pax"><?= $e($bPax !== '' ? $bPax : '—') ?><?= (int) ($b['pax_count'] ?? 0) > 1 ? ' +' . ((int) $b['pax_count'] - 1) : '' ?></td>
          <td class="c-rt"><?= !empty($b['from_city']) ? $e($b['from_city'] . ' → ' . $b['to_city']) : '—' ?><?= $bWhen !== '' ? ' <small>' . $e($bWhen) . '</small>' : '' ?></td>
          <td class="c-seat"><?= $e($h2Seats($b)) ?></td>
          <td class="c-amt"><?= $e($h2Money($b)) ?></td>
          <td class="c-st"><span class="h2-st <?= $e($bSt) ?>"><?= $e($h2St($bSt)) ?></span></td>
          <td class="c-act"><div class="h2-go">
            <a href="<?= $e($bView) ?>" aria-label="हेर्नुहोस् · View <?= $e($bPnr) ?>">👁 हेर्नुहोस् · View</a>
            <?php if ($h2CanEdit && $bOpen): ?><a href="<?= $e($bView) ?>#edit" aria-label="बदल्नुहोस् · Edit <?= $e($bPnr) ?>">📝 बदल्नुहोस् · Edit</a><?php endif; ?>
            <?php if ($bTk !== ''): ?><a class="tk" href="<?= $e($bTk) ?>" target="_blank" rel="noopener" aria-label="टिकट · Ticket <?= $e($bPnr) ?>">🎫 टिकट · Ticket</a><?php endif; ?>
          </div></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php /* 16 Nov 2026 (P2-1g): install S Hari Manage on this phone. Hidden until the browser can
           install (beforeinstallprompt) or on iPhone Safari (Share -> Add to Home Screen steps);
           never inside the installed app; "✕" keeps it away for 30 days (shm:installDismiss). */ ?>
  <div class="mg-inst" id="mgInst" hidden>
    <button type="button" class="mg-inst-go" id="mgInstGo" aria-controls="mgInstIos">📲 एप राख्नुहोस् · Install app</button>
    <button type="button" class="mg-inst-x" id="mgInstX" title="पछि · Not now" aria-label="पछि · Not now">✕</button>
    <ol id="mgInstIos" hidden>
      <li>Safari मा <b>Share ⬆️</b> थिच्नुहोस्<small>Tap Share in Safari</small></li>
      <li><b>Add to Home Screen ➕</b> छान्नुहोस्<small>Choose Add to Home Screen</small></li>
      <li><b>Add</b> थिच्नुहोस् — होम स्क्रिनमा S Hari Manage<small>Tap Add — S Hari Manage is on your home screen</small></li>
    </ol>
  </div>

  <?php if ($canAi || $canFind): ?>
  <form method="get" action="/admin/home.php" class="mg-bar mg-find" role="search">
    <label><?= $osSvg('search') ?><input type="search" name="q" value="<?= $askFwd ? '' : $e($askQ) ?>" maxlength="120" placeholder="<?= $canFind ? 'PNR, मोबाइल, नाम खोज्नुहोस्' : 'AI लाई भन्नुहोस्' ?>" aria-label="<?= $canFind ? 'खोज्नुहोस् · Find a ticket, customer or agent' : 'S Hari AI लाई भन्नुहोस् · Tell S Hari AI' ?><?= $canAi && $canFind ? ' — or tell S Hari AI (Surat ko bhada 2300)' : '' ?>" autocomplete="off" enterkeyhint="search"></label>
    <button type="submit" class="mg-sr" tabindex="-1">खोज्नुहोस् · Search</button>
  </form>
  <?php endif; ?>

  <?php if ($askFwd): ?>
  <form method="post" action="/admin/easy-settings.php" id="mgFwd" class="mg-ask">
    <?= Security::csrfField() ?><input type="hidden" name="act" value="cmd"><input type="hidden" name="cmd" value="<?= $e($askQ) ?>">
    <p>🤖 “<?= $e($askQ) ?>” — S Hari AI लाई पठाउँदै…</p><button type="submit">AI ➜</button>
  </form>
  <script>document.getElementById('mgFwd').submit();</script>
  <?php elseif ($askQ !== '' && mb_strlen($askQ) >= 2): ?>
  <section class="mg-ask" aria-label="Answer">
    <?php if ($askHits === [] && $askTeam === []): ?>
      <p>“<?= $e($askQ) ?>” — केही भेटिएन · nothing found.</p>
      <?php if ($canAi): ?><form method="post" action="/admin/easy-settings.php"><?= Security::csrfField() ?><input type="hidden" name="act" value="cmd"><input type="hidden" name="cmd" value="<?= $e($askQ) ?>"><button type="submit" style="min-height:40px;padding:0 14px;border-radius:10px;border:0;background:#F07C1F;color:#fff;font:inherit;font-weight:800">🤖 AI लाई सोध्ने</button></form><?php endif; ?>
    <?php endif; ?>
    <?php foreach ($askHits as $h):
        $cWa = $waOf((string) $h['contact_phone'], (string) ($h['contact_country_code'] ?? ''));
        $aWa = '';
        if ((int) ($h['agent_id'] ?? 0) > 0 && (int) $h['agent_id'] !== $me) {
            try {
                $p10 = TeamPortal::phone10((string) ($h['agent_phone'] ?? ''));
                $aWa = $p10 !== '' ? 'https://wa.me/' . TeamPortal::intlFor($p10, ['id' => (int) $h['agent_id'], 'phone' => (string) $h['agent_phone']]) : '';
            } catch (Throwable $ex) {
                $aWa = $waOf((string) ($h['agent_phone'] ?? ''));
            }
        }
        $st = (string) $h['status']; ?>
    <div class="mg-hit">
      <div><b><?= $e($h['pax_name'] ?: 'Passenger') ?><?= (int) $h['pax_n'] > 1 ? ' +' . ((int) $h['pax_n'] - 1) : '' ?></b>
        <span class="st <?= $e($st) ?>"><?= $e($st) ?></span>
        <small><?= $e($h['pnr']) ?><?= !empty($h['from_city']) ? ' · ' . $e($h['from_city'] . ' → ' . $h['to_city']) : '' ?><?= !empty($h['travel_date']) ? ' · ' . $e(formatDate((string) $h['travel_date'], 'j M')) : '' ?> · <?= $e(inr((float) $h['total_amount'])) ?><?= !empty($h['agent_name']) ? ' · बेच्ने: ' . $e($h['agent_name']) : '' ?></small></div>
      <div class="go">
        <a href="/admin/booking-view.php?pnr=<?= urlencode((string) $h['pnr']) ?>">टिकट</a>
        <?php if ($cWa !== ''): ?><a class="wa" target="_blank" rel="noopener" href="<?= $e($cWa) ?>">💬 ग्राहक</a><?php endif; ?>
        <?php if ($aWa !== ''): ?><a class="wa" target="_blank" rel="noopener" href="<?= $e($aWa) ?>">💬 एजेन्ट</a><?php endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
    <?php foreach ($askTeam as $t):
        $tWa = '';
        try {
            $p10 = TeamPortal::phone10((string) ($t['phone'] ?? ''));
            $tWa = $p10 !== '' ? 'https://wa.me/' . TeamPortal::intlFor($p10, ['id' => (int) $t['id'], 'phone' => (string) $t['phone']]) : '';
        } catch (Throwable $ex) {
            $tWa = '';
        } ?>
    <div class="mg-hit">
      <div><b><?= $e($t['full_name']) ?></b> <span class="st"><?= $e($t['role']) ?></span><small><?= $e($t['phone']) ?></small></div>
      <div class="go">
        <a href="/admin/team-member.php?id=<?= (int) $t['id'] ?>">खोल्ने</a>
        <a href="/admin/agent-statement.php?agent=<?= (int) $t['id'] ?>">हिसाब</a>
        <a href="/admin/bookings.php?agent=<?= (int) $t['id'] ?>">टिकट</a>
        <?php if ($tWa !== ''): ?><a class="wa" target="_blank" rel="noopener" href="<?= $e($tWa) ?>">💬</a><?php endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
    <p class="more"><a href="/admin/search.php?q=<?= urlencode($askQ) ?>">सबै नतिजा · all results</a> · <a href="/admin/home.php">✕ बन्द</a></p>
  </section>
  <?php endif; ?>

  <div class="os-head"><h2>मेनु <small>Menu</small></h2><span>एप र वेबसाइट उस्तै · Same in app &amp; web</span></div>
  <nav class="os-grid" aria-label="Apps">
    <?php foreach ($osOrder as $k):
        if (isset($osLinks[$k])): $l = $osLinks[$k]; /* opens its page straight away */ ?>
    <a class="os-app" href="<?= $e($l[0]) ?>" data-tone="<?= $osTone($k) ?>">
      <i aria-hidden="true"><?= $osSvg($osIcon[$k] ?? 'grid') ?></i><b><?= $e($l[1]) ?></b><small><?= $e($l[2]) ?></small><?= $l[3] > 0 ? '<em>' . (int) $l[3] . '</em>' : '' ?>
    </a>
    <?php elseif (isset($apps[$k])): $a = $apps[$k]; /* opens its app window */ ?>
    <button type="button" class="os-app" data-os="<?= $k ?>" data-tone="<?= $osTone($k) ?>" aria-haspopup="dialog">
      <i aria-hidden="true"><?= $osSvg($osIcon[$k] ?? 'grid') ?></i><b><?= $e($a[1]) ?></b><small><?= $e($a[2]) ?></small><?= $a[6] > 0 ? '<em>' . (int) $a[6] . '</em>' : '' ?>
    </button>
    <?php endif; endforeach; ?>
  </nav>

  <?php /* mc2 review: the live-number chips (payments, KYC ...) sit under the tiles, so the canvas's 12 tiles
           all fit the first phone screen above the bottom bar. Same chips, same links, only lower down. */ ?>
  <?php if ($strip !== []): ?>
  <div class="mg-strip">
    <?php foreach ($strip as $s): ?><a class="<?= $s['hot'] ? 'hot' : '' ?>" href="<?= $e($s['href']) ?>"><?= $e($s['text']) ?></a><?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?= $watchHtml /* AiWatch::render escapes every value itself */ ?>
</div>

<nav class="os-dock" aria-label="तलको मेनु · Bottom menu">
  <?php foreach ($dock as $d): ?><a href="<?= $e($d[0]) ?>" aria-label="<?= $e($d[2] . ' · ' . $d[3]) ?>"<?= $d[4] ? ' aria-current="page"' : '' ?>><i aria-hidden="true"><?= $osSvg($d[1]) ?></i><?= $e($d[2]) ?></a><?php endforeach; ?>
  <?php if (isset($apps['x'])): ?><button type="button" data-os="x" aria-haspopup="dialog" aria-label="सबै · All apps<?= $apps['x'][6] > 0 ? ' (' . (int) $apps['x'][6] . ')' : '' ?>"><i aria-hidden="true"><?= $osSvg('menu') ?></i>सबै<?= $apps['x'][6] > 0 ? '<em aria-hidden="true">' . (int) $apps['x'][6] . '</em>' : '' ?></button>
  <?php else: ?><button type="button" onclick="document.body.classList.toggle('nav-open')" aria-label="सबै · All"><i aria-hidden="true"><?= $osSvg('menu') ?></i>सबै</button><?php endif; ?>
</nav>

<div class="os-win" id="osWin" hidden>
  <div class="os-sheet" role="dialog" aria-modal="true" aria-labelledby="osTitle">
    <header><i id="osIcon" aria-hidden="true"></i><h3 id="osTitle"></h3><button type="button" class="os-x" id="osX" aria-label="Close">✕</button></header>
    <div class="os-body">
      <?php foreach ($apps as $k => $a): ?>
      <section data-osw="<?= $k ?>" data-icon="<?= $e($osIcon[$k] ?? 'grid') ?>" data-ne="<?= $e($a[1]) ?>" data-en="<?= $e($a[2]) ?>" style="--osc:<?= $e($a[3]) ?>" hidden>
        <?php $numsTop = str_starts_with($a[4], '<div class="mg-n"') || str_starts_with($a[4], '<div class="mg-who"'); /* live numbers / who you are lead; a trip list follows the actions */ ?>
        <?= $numsTop ? $a[4] : '' ?>
        <div class="mg-list"><?= $a[5] ?></div>
        <?= $numsTop ? '' : $a[4] ?>
      </section>
      <?php endforeach; ?>
    </div>
  </div>
</div>
<script>
(function(){
  var win=document.getElementById('osWin'),ttl=document.getElementById('osTitle'),ic=document.getElementById('osIcon'),last=null;
  if(!win)return;
  function secs(){return win.querySelectorAll('[data-osw]');}
  function open(k,push){
    var hit=null;secs().forEach(function(s){var on=s.getAttribute('data-osw')===k;s.hidden=!on;if(on)hit=s;});
    if(!hit)return;
    ttl.textContent=hit.getAttribute('data-ne');
    var sm=document.createElement('small');sm.textContent=hit.getAttribute('data-en');ttl.appendChild(sm);
    var src=document.querySelector('[data-os="'+k+'"] i svg');ic.textContent='';if(src)ic.appendChild(src.cloneNode(true));   /* mc1: the tile's own line icon (mc2: or its row under सबै / the bottom bar) */
    win.querySelector('.os-sheet').style.setProperty('--osc',hit.style.getPropertyValue('--osc'));
    win.hidden=false;document.documentElement.style.overflow='hidden';
    win.querySelector('.os-body').scrollTop=0;
    if(push!==false){try{history.pushState({os:k},'','#app-'+k);}catch(e){}}
    var f=hit.querySelector('a');if(f&&window.matchMedia('(min-width:760px)').matches)f.focus();
  }
  function shut(){win.hidden=true;document.documentElement.style.overflow='';if(last){try{last.focus();}catch(e){}}}
  function close(){if(win.hidden)return;if(/^#app-/.test(location.hash)){try{history.back();return;}catch(e){}}shut();}
  document.querySelectorAll('[data-os]').forEach(function(b){b.addEventListener('click',function(){last=b;open(b.getAttribute('data-os'));});});
  document.getElementById('osX').addEventListener('click',close);
  win.addEventListener('click',function(ev){if(ev.target===win)close();});
  document.addEventListener('keydown',function(ev){if(ev.key==='Escape')close();});
  window.addEventListener('popstate',function(){var m=location.hash.match(/^#app-([a-z])$/);if(m)open(m[1],false);else shut();});
  var m=location.hash.match(/^#app-([a-z])$/);if(m)open(m[1],false);
})();
/* 16 Nov 2026 (P2-1g): the "Install app" chip. Every storage access is in try/catch (private
   mode, blocked storage): without it the chip simply shows. */
(function(){
  var box=document.getElementById('mgInst'),go=document.getElementById('mgInstGo'),x=document.getElementById('mgInstX'),ios=document.getElementById('mgInstIos');
  if(!box||!go||!x||!ios)return;
  var KEY='shm:installDismiss',KEEP=30*86400000,deferred=null;
  function standalone(){try{return (window.matchMedia&&window.matchMedia('(display-mode: standalone)').matches)||window.navigator.standalone===true;}catch(e){return false;}}
  function quiet(){var at=0;try{at=+(localStorage.getItem(KEY)||0)||0;}catch(e){at=0;}return at>0&&(Date.now()-at)<KEEP;}
  function show(){if(standalone()||quiet())return;box.hidden=false;}
  function hide(){box.hidden=true;ios.hidden=true;}
  var ua=navigator.userAgent||'';
  var iosSafari=(/iPhone|iPad|iPod/i.test(ua)||(/Macintosh/i.test(ua)&&(navigator.maxTouchPoints||0)>1))&&/Safari/i.test(ua)&&!/CriOS|FxiOS|EdgiOS|OPiOS/i.test(ua);
  window.addEventListener('beforeinstallprompt',function(ev){ev.preventDefault();deferred=ev;ios.hidden=true;go.removeAttribute('aria-expanded');show();});
  window.addEventListener('appinstalled',function(){deferred=null;hide();});
  go.addEventListener('click',function(){
    if(deferred){
      var p=deferred;deferred=null;hide();   /* a prompt can be used once; Chrome sends a new one later */
      try{p.prompt();if(p.userChoice)p.userChoice.catch(function(){});}catch(e){}
      return;
    }
    if(iosSafari){var open=ios.hidden;ios.hidden=!open;go.setAttribute('aria-expanded',open?'true':'false');}
  });
  x.addEventListener('click',function(){try{localStorage.setItem(KEY,String(Date.now()));}catch(e){}hide();});
  if(iosSafari&&!standalone()){go.setAttribute('aria-expanded','false');show();}
  /* the same service worker the sign-in door registers (scope '/', /admin/* stays network-only),
     for a session that reached this page without passing the door */
  try{if('serviceWorker' in navigator){var reg=function(){try{navigator.serviceWorker.register('/sw.js',{scope:'/'}).catch(function(){});}catch(e){}};if(document.readyState==='complete')reg();else window.addEventListener('load',reg);}}catch(e){}
})();
</script>
<?php admin_footer();
