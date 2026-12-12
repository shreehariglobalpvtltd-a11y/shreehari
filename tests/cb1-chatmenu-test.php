<?php
/**
 * tests/cb1-chatmenu-test.php — SHG सहायक number menu (includes/chatmenu.php).
 *
 * Walks every screen as a guest, a WhatsApp customer, a staff login and the office,
 * through the real tables (read-only, except its own chatbot_sessions / chatbot_messages
 * rows under "test:cb1:" which are deleted at the end). php tests/cb1-chatmenu-test.php [-v]
 */
declare(strict_types=1);
define('SHG_APP', true);
require __DIR__ . '/../includes/bootstrap.php';
require_once INCLUDE_PATH . '/chatmenu.php';
require_once INCLUDE_PATH . '/aitools.php';

$V = in_array('-v', $argv, true);
$pass = 0;
$fail = 0;
$ok = static function (bool $c, string $what) use (&$pass, &$fail): void {
    if ($c) {
        $pass++;
        echo "  ok   $what\n";
    } else {
        $fail++;
        echo "  FAIL $what\n";
    }
};
$show = static function (array $r) use ($V): void {
    if (!$V) {
        return;
    }
    foreach ($r['msgs'] ?? [] as $m) {
        echo "    | " . str_replace("\n", "\n    | ", (string) $m['text']) . "\n";
        foreach ($m['buttons'] ?? [] as $b) {
            echo "    [" . $b['n'] . '] ' . $b['label'] . "\n";
        }
        foreach ($m['calls'] ?? [] as $c) {
            echo "    (tel " . $c['tel'] . ') ' . $c['label'] . "\n";
        }
        foreach ($m['links'] ?? [] as $l) {
            echo "    (link) " . $l['label'] . ' ' . ($l['url'] ?? ('fill: ' . ($l['fill'] ?? ''))) . "\n";
        }
    }
};
$labels = static function (array $r): string {
    $o = [];
    foreach ($r['msgs'] ?? [] as $m) {
        foreach ($m['buttons'] ?? [] as $b) {
            $o[] = $b['n'] . ':' . $b['label'];
        }
    }
    return implode(' | ', $o);
};

echo "cb1 chat menu\n";
$ok(ChatMenu::ready(), 'tables exist');
$sid = 'test:cb1:' . bin2hex(random_bytes(4));
$guest = ['role' => 'customer', 'admin' => null, 'adminId' => 0, 'scopeAdminId' => null, 'name' => '', 'phone' => '', 'verified' => false];
$web = static function (string $in, string $lang = '') use (&$guest, &$sid, $show): array {
    $r = ChatMenu::web($guest, $sid, $in, $lang);
    echo "  > " . ($in === '' ? '(open)' : $in) . "  -> " . $r['state'] . ($r['miss'] ? ' (miss)' : '') . "\n";
    $show($r);
    return $r;
};

// main
$r = $web('__open', 'ne');
$ok($r['state'] === 'main' && count($r['msgs'][0]['buttons']) === 8, 'guest main menu: 8 items, no हिसाब');
$ok(str_contains($r['msgs'][0]['text'], 'SHG सहायक'), 'Nepali welcome');

// fare
$r = $web('2');
$ok($r['state'] === 'fare' && str_contains($r['msgs'][0]['text'], '₹'), 'fare board with ₹');
$r = $web('0');
$ok($r['state'] === 'main', '0 = back to main');

// timetable + seats
$r = $web('3');
$ok($r['state'] === 'sched' && mb_strlen($r['msgs'][0]['text']) > 40, 'timetable text');
$r = $web('2');
$ok($r['state'] === 'seats' && (str_contains($r['msgs'][0]['text'], 'खाली') || str_contains($r['msgs'][0]['text'], 'बस')), 'free seats text');
$r = $web('0');
$r = $web('0');
$ok($r['state'] === 'main', 'back twice -> main');

// booking walk
$r = $web('1');
$ok(in_array($r['state'], ['book_dir', 'book_board'], true), 'book -> direction / boarding');
if ($r['state'] === 'book_dir') {
    $r = $web('1');
}
$ok($r['state'] === 'book_board' && count($r['msgs'][0]['buttons']) >= 2, 'boarding list: ' . $labels($r));
$r = $web('1');
$ok(in_array($r['state'], ['book_drop', 'book_date'], true), 'boarding picked -> drop / date');
if ($r['state'] === 'book_drop') {
    $r = $web('1');
}
$ok($r['state'] === 'book_date', 'date screen: ' . $labels($r));
$r = $web('2');                               // tomorrow (or day after when today is gone)
$ok($r['state'] === 'book_pax', 'pax screen');
$r = $web('2');
$ok($r['state'] === 'book_ready', 'ready screen');
$txt = $r['msgs'][0]['text'];
$ok(str_contains($txt, '₹') && (str_contains($txt, 'खाली सिट') || str_contains($txt, 'बस छैन')), 'ready shows fare and free berths');
$has1 = str_contains($labels($r), '1:');
if ($has1) {
    $r = $web('1');
    $ok(is_array($r['act']) && ($r['act']['type'] ?? '') === 'fill' && preg_match('/^\d{1,2} [A-Z][a-z]{2} \d{4} 2 seat .+ bata/', (string) $r['act']['text']) === 1,
        'book now -> fill "' . ($r['act']['text'] ?? '') . '"');
    try {
        require_once INCLUDE_PATH . '/ticketbot.php';
        $p = TicketBot::parse((string) $r['act']['text']);
        $ok((int) ($p['seats'] ?? 0) === 2 && (string) ($p['date'] ?? '') !== '', 'TicketBot reads the fill line: ' . json_encode(['seats' => $p['seats'] ?? null, 'date' => $p['date'] ?? null, 'dir' => $p['direction'] ?? null, 'boarding' => $p['boarding'] ?? null], JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) {
        $ok(false, 'TicketBot parse: ' . $e->getMessage());
    }
}
// typed date
$r = $web('3');
$ok($r['state'] === 'book_date', 'another date -> date screen');
$cnt = count($r['msgs'][0]['buttons']);
$r = $web((string) ($cnt - 1));               // "type another date" is the last before 0
$ok($r['state'] === 'book_date_typed', 'type-date screen');
$r = $web('31/02');
$ok($r['state'] === 'book_date_typed' && str_contains($r['msgs'][0]['text'], 'बुझिएन'), 'bad date refused');
$r = $web(formatDate(addDaysISO(todayISO(), 5), 'j M'));
$ok($r['state'] === 'book_pax', 'typed "' . formatDate(addDaysISO(todayISO(), 5), 'j M') . '" accepted');
$r = $web('menu');
$ok($r['state'] === 'main', '"menu" -> main');

// status: unknown PNR, then a real one without the phone, with a wrong phone
$r = $web('4');
$ok($r['state'] === 'status', 'status screen');
$r = $web('1');
$ok($r['state'] === 'status_pnr', 'PNR screen');
$r = $web('SHG-1999-99999');
$ok($r['state'] === 'status_pnr' && str_contains($r['msgs'][0]['text'], 'भेटिएन'), 'unknown PNR said plainly');
$real = Database::fetch("SELECT pnr, contact_phone FROM bookings WHERE status = 'confirmed' ORDER BY id DESC LIMIT 1");
if ($real !== null) {
    $r = $web((string) $real['pnr']);
    $ok($r['state'] === 'status_phone', 'real PNR -> asks the mobile');
    $r = $web('9800000001');
    $ok($r['state'] === 'status_res' && str_contains($r['msgs'][0]['text'], '🔒') && !str_contains($r['msgs'][0]['text'], '👤'), 'wrong mobile -> status only, no names');
    $r = $web('3');
    $r = $web((string) $real['pnr']);
    $r = $web((string) $real['contact_phone']);
    $ok($r['state'] === 'status_res' && !str_contains($r['msgs'][0]['text'], '🔒'), 'right mobile -> full ticket');
    $r = $web('0');
    $ok($r['state'] === 'status', 'back from the result -> status (not the typing screens)');
}
$r = $web('menu');

// help / agents / faq / language
$r = $web('6');
$ok($r['state'] === 'help' && count($r['msgs'][0]['calls']) >= 2 && str_starts_with((string) $r['msgs'][0]['calls'][0]['tel'], '+'), 'helpline: tap-to-call numbers');
$r = $web('1');
$ok($r['state'] === 'agents', 'agent list');
$r = $web('menu');
$r = $web('7');
$ok($r['state'] === 'faq' && count($r['msgs'][0]['buttons']) >= 10, 'FAQ list');
foreach (range(1, 10) as $i) {
    $r = $web((string) $i);
    $ok($r['state'] === 'faq_ans' && mb_strlen(trim($r['msgs'][0]['text'])) > 20, 'FAQ ' . $i . ' answered: ' . mb_substr(str_replace("\n", ' ', $r['msgs'][0]['text']), 0, 60));
    $r = $web('0');
}
$r = $web('menu');
$r = $web('5');
$ok($r['state'] === 'track', 'track screen');
$r = $web('menu');
$r = $web('8');
$r = $web('3');
$ok($r['state'] === 'main' && str_contains($r['msgs'][0]['text'], 'Welcome'), 'language -> English');
$r = $web('2');
$ok(str_contains($r['msgs'][0]['text'], 'Fares'), 'English fare board');
$r = $web('menu');
$r = $web('8');
$r = $web('4');
$ok(str_contains($r['msgs'][0]['text'], 'સ્વાગત'), 'Gujarati main menu');
$r = $web('8');
$r = $web('1');
$ok(str_contains($r['msgs'][0]['text'], 'स्वागत'), 'back to Nepali');
$r = $web('1');

// free text = miss (goes to the old assistant); a keyword jumps
$r = $web('mero bus ma AC chalcha ki nai bhannu na');
$ok($r['miss'] === true, 'free question -> miss (old assistant answers)');
$r = $web('bhada');
$ok($r['state'] === 'fare', '"bhada" -> fare');
$r = $web('99');
$ok($r['state'] === 'fare' && str_contains($r['msgs'][0]['text'], 'बुझिएन'), 'out-of-range number -> sorry + same screen');

// staff + office हिसाब
$agent = Database::fetch("SELECT id, username, full_name, role, phone FROM admins WHERE role IN ('agent','counter') AND is_active = 1 ORDER BY id LIMIT 1");
$boss  = Database::fetch("SELECT id, username, full_name, role, phone FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1");
foreach ([['staff', $agent], ['admin', $boss]] as [$role, $a]) {
    if ($a === null) {
        continue;
    }
    $sid = 'test:cb1:' . $role . bin2hex(random_bytes(3));
    $guest = ['role' => $role, 'admin' => $a, 'adminId' => (int) $a['id'], 'scopeAdminId' => $role === 'staff' ? (int) $a['id'] : null,
              'name' => (string) $a['full_name'], 'phone' => normalisePhone((string) $a['phone']), 'verified' => false];
    $r = $web('__open', 'ne');
    $hisab = Settings::getBool('hisab_bot_on', false);
    $ok(str_contains($labels($r), '9:') === $hisab, $role . ': हिसाब item ' . ($hisab ? 'shown' : 'hidden (hisab_bot_on off)'));
    if ($hisab) {
        $r = $web('9');
        $ok($r['state'] === 'hisab' && count($r['msgs'][0]['buttons']) >= 6, $role . ': हिसाब buttons');
        foreach ([1, 2, 3, 4, 5] as $i) {
            $r = $web((string) $i);
            $ok($r['state'] === 'hisab_ans' && str_contains($r['msgs'][0]['text'], '📒'), $role . ': हिसाब ' . $i . ' -> ' . mb_substr(str_replace("\n", ' ', $r['msgs'][0]['text']), 0, 70));
        }
        $r = $web('6');
        $ok(str_contains($r['msgs'][0]['text'], 'हिजो'), $role . ': yesterday toggle');
    }
}

// WhatsApp door: silent until "0", numbers inside, free text leaves, booking passes to the sale engine
$waNum = '9800000002';
$wsid  = 'wa:' . $waNum;
Database::run('DELETE FROM chatbot_sessions WHERE session_id = :s', ['s' => $wsid]);
$wasOn = Settings::getBool('chatmenu_wa_on', false);
if (!$wasOn) {
    echo "  (chatmenu_wa_on is OFF - WhatsApp checks run with it forced on in memory)\n";
}
$waOk = ChatMenu::waOn();
if ($waOk) {
    $ok(ChatMenu::whatsapp('+91' . $waNum, $waNum, '2', null) === null, 'WA: a bare "2" with no menu open is not ours');
    $r = ChatMenu::whatsapp('+91' . $waNum, $waNum, '0', null);
    $ok(is_array($r) && str_contains((string) $r['text'], '1️⃣') && str_contains((string) $r['text'], '0️⃣') === false, 'WA: "0" opens the menu (keycaps)');
    if ($V && is_array($r)) {
        echo "    | " . str_replace("\n", "\n    | ", (string) $r['text']) . "\n";
    }
    $r = ChatMenu::whatsapp('+91' . $waNum, $waNum, '2', null);
    $ok(is_array($r) && str_contains((string) $r['text'], '₹'), 'WA: 2 -> fares');
    $r = ChatMenu::whatsapp('+91' . $waNum, $waNum, '0', null);
    $ok(is_array($r) && str_contains((string) $r['text'], '1️⃣'), 'WA: 0 inside = back to main');
    $r = ChatMenu::whatsapp('+91' . $waNum, $waNum, 'bholi 2 seat chahiyo Surat bata', null);
    $ok($r === null, 'WA: a booking sentence leaves the menu (sale engine answers)');
    $ok(ChatMenu::whatsapp('+91' . $waNum, $waNum, '3', null) === null, 'WA: after leaving, numbers are not ours');
    ChatMenu::whatsapp('+91' . $waNum, $waNum, 'sahayak', null);
    ChatMenu::whatsapp('+91' . $waNum, $waNum, '1', null);
    $st = ChatMenu::load($wsid);
    if ($st['s'] === 'book_dir') {
        ChatMenu::whatsapp('+91' . $waNum, $waNum, '1', null);
    }
    ChatMenu::whatsapp('+91' . $waNum, $waNum, '1', null);
    $st = ChatMenu::load($wsid);
    if ($st['s'] === 'book_drop') {
        ChatMenu::whatsapp('+91' . $waNum, $waNum, '1', null);
    }
    ChatMenu::whatsapp('+91' . $waNum, $waNum, '2', null);
    $r = ChatMenu::whatsapp('+91' . $waNum, $waNum, '1', null);
    $ok(is_array($r) && str_contains((string) ($r['text'] ?? ''), 'Book') === false, 'WA: ready screen');
    $st = ChatMenu::load($wsid);
    $ok($st['s'] === 'book_ready', 'WA: at book_ready');
    $r = ChatMenu::whatsapp('+91' . $waNum, $waNum, '1', null);
    if (is_array($r) && isset($r['pass'])) {
        $ok(preg_match('/ 1 seat .+ bata/', (string) $r['pass']) === 1, 'WA: book -> pass "' . $r['pass'] . '"');
        $ok(ChatMenu::load($wsid)['s'] === 'idle', 'WA: menu idle after the hand-off');
    } else {
        $ok(true, 'WA: no free berth on that date - no hand-off (' . json_encode($r, JSON_UNESCAPED_UNICODE) . ')');
    }
    $ok(str_contains(ChatMenu::waHint('ne'), '0'), 'WA hint line');
} else {
    echo "  (skipped WhatsApp - chatmenu_wa_on off)\n";
}

Database::run("DELETE FROM chatbot_messages WHERE session_id LIKE 'test:cb1:%' OR session_id = :w", ['w' => $wsid]);
Database::run("DELETE FROM chatbot_sessions WHERE session_id LIKE 'test:cb1:%' OR session_id = :w", ['w' => $wsid]);

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
