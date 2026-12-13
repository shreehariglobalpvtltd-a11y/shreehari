<?php
/**
 * tests/cb2-chatbot-agents-test.php — cb2 (13 Dec 2026): the office's own agent list in the
 * SHG सहायक menu (chatbot_agents), the 🚌 button switch, the booking drop-off chart data.
 *
 * Adds its own chatbot_agents rows named "test:cb2:*" (only when the table is empty, so a live
 * list is never mixed into the test) and its own chatbot_sessions / chatbot_messages rows under
 * "test:cb2:", and deletes them at the end. php tests/cb2-chatbot-agents-test.php [-v]
 */
declare(strict_types=1);
define('SHG_APP', true);
require __DIR__ . '/../includes/bootstrap.php';
require_once INCLUDE_PATH . '/chatmenu.php';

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
$guest = ['role' => 'customer', 'admin' => null, 'adminId' => 0, 'scopeAdminId' => null, 'name' => '', 'phone' => '', 'verified' => false];
$sid = 'test:cb2:' . bin2hex(random_bytes(4));
$web = static function (string $in, string $lang = 'ne') use (&$guest, &$sid, $V): array {
    $r = ChatMenu::web($guest, $sid, $in, $lang);
    echo "  > " . ($in === '' ? '(open)' : $in) . "  -> " . $r['state'] . "\n";
    if ($V) {
        foreach ($r['msgs'] as $m) {
            echo '    | ' . str_replace("\n", "\n    | ", (string) $m['text']) . "\n";
            foreach ($m['buttons'] ?? [] as $b) {
                echo '    [' . $b['n'] . '] ' . $b['label'] . "\n";
            }
            foreach ($m['calls'] ?? [] as $c) {
                echo '    (tel ' . $c['tel'] . ') ' . $c['label'] . "\n";
            }
            foreach ($m['links'] ?? [] as $l) {
                echo '    (link) ' . $l['label'] . ' ' . ($l['url'] ?? '') . "\n";
            }
        }
    }
    return $r;
};
$m0 = static fn(array $r): array => $r['msgs'][0] ?? [];

echo "cb2 chatbot agents\n";
$ok(ChatMenu::ready(), 'cb1 tables exist');
$tbl = true;
try {
    Database::scalar('SELECT 1 FROM chatbot_agents LIMIT 1');
} catch (Throwable $e) {
    $tbl = false;
}
$ok($tbl, 'chatbot_agents table exists');
$pub = Settings::publicSettings();
$ok(array_key_exists('chatmenu_fab_on', $pub), 'chatmenu_fab_on is a public setting (the page can read it)');

$live = $tbl ? (int) Database::scalar('SELECT COUNT(*) FROM chatbot_agents', [], 0) : -1;
if ($live === 0) {
    // 1) empty list = the old answer, untouched
    ChatMenu::agentRows(true);
    $web('__open');
    $web('6');
    $r = $web('1');
    $ok($r['state'] === 'agents' && ($m0($r)['calls'] ?? []) === [], 'empty list: old agent answer (no call rows)');

    // 2) a short list = one screen of tap-to-call rows
    $mk = static function (string $name, string $phone, string $town, ?string $wa = null, int $avail = 1): void {
        Database::insert('chatbot_agents', ['name' => 'test:cb2:' . $name, 'phone' => $phone, 'whatsapp' => $wa, 'location' => $town, 'is_available' => $avail, 'sort_order' => 1]);
    };
    $mk('Ram', '+91 98250 11111', 'सुरत', '+91 98250 11111');
    $mk('Shyam', '+91 98250 22222', 'अहमदाबाद');
    $mk('Hari NP', '9812345678', 'नेपालगन्ज');
    $mk('Hidden', '98250 33333', 'सुरत', null, 0);
    ChatMenu::agentRows(true);
    $r = $web('0');
    $r = $web('1');
    $calls = $m0($r)['calls'] ?? [];
    $ok($r['state'] === 'agents' && count($calls) === 3, 'short list: 3 call rows (the unavailable one hidden) — got ' . count($calls));
    $tels = array_column($calls, 'tel');
    $ok(in_array('+919825011111', $tels, true) && in_array('+919825022222', $tels, true), 'Indian numbers get +91');
    $ok(in_array('+9779812345678', $tels, true), 'a bare Nepali mobile gets +977');
    $ok(str_contains((string) ($calls[0]['label'] ?? ''), '📍'), 'call label carries the town');
    $links = $m0($r)['links'] ?? [];
    $ok(count($links) === 1 && str_starts_with((string) $links[0]['url'], 'https://wa.me/919825011111'), 'WhatsApp link only for the agent with a WhatsApp number');
    $r = $web('1');
    $ok($r['state'] === 'help', 'short list: 1 = office numbers');

    // 3) a long list = pick the town first
    for ($i = 1; $i <= 6; $i++) {
        $mk('Surat' . $i, '+91 9825044' . str_pad((string) $i, 3, '0', STR_PAD_LEFT), 'सुरत');
    }
    ChatMenu::agentRows(true);
    $r = $web('1');
    $btn = $m0($r)['buttons'] ?? [];
    $ok($r['state'] === 'agents' && count($btn) === 4, 'long list: 3 towns + back — got ' . count($btn));
    $surat = null;
    foreach ($btn as $b) {
        if (str_contains($b['label'], 'सुरत')) {
            $surat = $b['n'];
        }
    }
    $ok($surat !== null && str_contains((string) ($btn[(int) $surat - 1]['label'] ?? ''), '(7)'), 'town button shows its count');
    $r = $web((string) $surat);
    $calls = $m0($r)['calls'] ?? [];
    $ok($r['state'] === 'agents_town' && count($calls) === 7, 'Surat: 7 call rows — got ' . count($calls));
    $r = $web('0');
    $ok($r['state'] === 'agents', '0 = back to the towns');
    $r = $web('9');
    $ok($r['state'] === 'agents' && str_contains((string) $m0($r)['text'], '🙏'), 'a number with no town = "sorry, tap a number"');

    // 4) WhatsApp text has the numbers written out
    $wa = ChatMenu::waText($r['msgs'], 'ne');
    $ok(str_contains($wa, '1️⃣') && str_contains($wa, '0️⃣'), 'WhatsApp text shows the town numbers');

    Database::run("DELETE FROM chatbot_agents WHERE name LIKE 'test:cb2:%'");
    ChatMenu::agentRows(true);
} else {
    echo "  (skipped the list walk — chatbot_agents already holds $live live rows)\n";
}

// 5) drop-off chart data: an "out" row's state_at counts once per chat
$n0 = (int) Database::scalar("SELECT COUNT(DISTINCT session_id) FROM chatbot_messages WHERE session_id = :s AND direction = 'out' AND state_at = 'main'", ['s' => $sid], 0);
$ok($n0 === 1, 'drop-off: this chat counted once at the main menu (got ' . $n0 . ')');

Database::run("DELETE FROM chatbot_messages WHERE session_id LIKE 'test:cb2:%'");
Database::run("DELETE FROM chatbot_sessions WHERE session_id LIKE 'test:cb2:%'");

// 6) the page pieces are in place
$root = dirname(__DIR__);
$tpl = (string) file_get_contents($root . '/app.template.html');
$js = (string) file_get_contents($root . '/assets/js/16-lazy.js');
$css = (string) file_get_contents($root . '/assets/css/polish.css');
$ok(str_contains($tpl, 'id="cbFab"') && str_contains($tpl, 'hidden'), 'template: #cbFab button, hidden until the script shows it');
$ok(str_contains($js, 'chatmenu_fab_on') && str_contains($js, "getElementById('cbFab')"), '16-lazy.js: CBFab reads the switch');
$ok(str_contains($js, 'SFX.pop()') && str_contains($js, 'CBFab.bounce()'), '16-lazy.js: reply sound + bounce');
$ok(str_contains($css, '.cb-fab{') && str_contains($css, '#d4a537'), 'polish.css: navy + gold button');

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
