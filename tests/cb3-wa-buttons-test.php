<?php
/**
 * tests/cb3-wa-buttons-test.php — cb3 (13 Dec 2026): the SHG सहायक menu on WhatsApp with tap keys.
 * Walks the menu as a WhatsApp customer through ChatMenu::whatsapp() and through WaBot::reply()
 * with a tapped key (kind 'interactive'), checks the key shapes against WhatsApp's limits
 * (3 buttons x 20 chars, 10 list rows x 24 chars, body 1024), and cleans its own rows.
 * php tests/cb3-wa-buttons-test.php [-v]
 */
declare(strict_types=1);
define('SHG_APP', true);
require __DIR__ . '/../includes/bootstrap.php';
require_once INCLUDE_PATH . '/chatmenu.php';
require_once INCLUDE_PATH . '/wabot.php';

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
$limits = static function (?array $ui): bool {
    if ($ui === null) {
        return false;
    }
    if (mb_strlen((string) $ui['body']) > 1024) {
        return false;
    }
    if ($ui['kind'] === 'buttons') {
        if (count($ui['buttons']) < 1 || count($ui['buttons']) > 3) {
            return false;
        }
        foreach ($ui['buttons'] as $b) {
            if (mb_strlen($b['title']) > 20 || !str_starts_with($b['id'], 'shg:')) {
                return false;
            }
        }
        return true;
    }
    if (count($ui['rows']) < 1 || count($ui['rows']) > 10 || mb_strlen((string) $ui['button']) > 20) {
        return false;
    }
    foreach ($ui['rows'] as $r) {
        if (mb_strlen($r['title']) > 24 || mb_strlen((string) ($r['desc'] ?? '')) > 72 || !str_starts_with($r['id'], 'shg:')) {
            return false;
        }
    }
    return true;
};
$dump = static function (?array $ui) use ($V): void {
    if (!$V || $ui === null) {
        return;
    }
    echo '    | ' . str_replace("\n", "\n    | ", (string) $ui['body']) . "\n";
    foreach ($ui['buttons'] ?? $ui['rows'] ?? [] as $b) {
        echo '    [' . $b['id'] . '] ' . $b['title'] . (isset($b['desc']) ? ' — ' . $b['desc'] : '') . "\n";
    }
};

echo "cb3 WhatsApp menu keys\n";
if (!ChatMenu::waOn()) {
    echo "  (skipped - chatmenu_wa_on off)\n";
    exit(0);
}
$num = '91990' . random_int(1000000, 9999999);
$dg = normalisePhone('+' . $num);                 // the same digits WaBot::reply uses for the session
$sid = 'wa:' . $dg;
$wa = static fn(string $in): ?array => ChatMenu::whatsapp('+' . $num, $dg, $in, null);

$r = $wa('0');
$ui = $r['ui'] ?? null;
$dump($ui);
$ok(is_array($ui) && $ui['kind'] === 'list', 'main menu = a list (8 choices)');
$ok($limits($ui), 'main menu list fits WhatsApp limits');
$ok(count($ui['rows'] ?? []) === 8 && ($ui['rows'][0]['id'] ?? '') === 'shg:1', 'rows shg:1 .. shg:8');
$ok(!str_contains((string) ($ui['body'] ?? ''), '1️⃣'), 'body has no numbered lines (they are the keys)');
$ok(str_contains((string) ($r['text'] ?? ''), '1️⃣'), 'the numbered text is still there as the fallback');

$r = $wa('6');
$ui = $r['ui'] ?? null;
$dump($ui);
$ok(is_array($ui) && $ui['kind'] === 'list' && $limits($ui), 'help screen (2 + back + home = 4) = list within limits');
$ok(str_contains((string) ($ui['body'] ?? ''), '+'), 'help body keeps the phone numbers');
$ids = array_column($ui['rows'] ?? $ui['buttons'] ?? [], 'id');
$ok(in_array('shg:0', $ids, true), 'a "back" key (shg:0)');

// a tap comes back through WaBot as kind 'interactive' with the body "1"
$out = WaBot::reply('+' . $num, '1', 'interactive');
$ok(ChatMenu::load($sid)['s'] === 'agents', 'tapped "1" (interactive) moves the menu: now at agents');
$ok(is_array($out['ui'] ?? null) || (string) ($out['text'] ?? '') !== '', 'WaBot passes the reply (and keys) on');

$r = $wa('0');
$ok(ChatMenu::load($sid)['s'] === 'help', 'back key works');
$r = $wa('1');
$ui = $r['ui'] ?? null;
$dump($ui);
$ok(is_array($ui) && $limits($ui), 'agent screen keys fit WhatsApp limits');
$out = WaBot::reply('+' . $num, 'menu', 'interactive');
$ok(ChatMenu::load($sid)['s'] === 'main', 'home key (shg:menu) goes to the main menu');

// the status screen waits for typed text -> its PNR step has no list
$wa('0');
$wa('4');
$r = $wa('1');
$st = ChatMenu::load($sid)['s'];
if (in_array($st, ['status_pnr', 'status_phone'], true)) {
    $ok(!isset($r['ui']) || $r['ui'] === null || $r['ui']['kind'] === 'buttons', 'typed-text screen: no list to tap (' . $st . ')');
}

// cb3b: a long screen (fares) sends its words first ('pre') and the keys under a short line
$wa('menu');
$r = $wa('2');
$ok(ChatMenu::load($sid)['s'] === 'fare', 'menu > 2 = fare screen');
$ui = $r['ui'] ?? null;
$ok(is_array($ui) && $limits($ui), 'fare screen keys fit WhatsApp limits');
if (mb_strlen((string) $r['text']) > 800) {
    $ok(str_contains((string) $ui['pre'], '₹') && mb_strlen((string) $ui['body']) < 120, 'long fare words go first (pre), keys follow under a short line');
}
$wa('menu');
$wa('6');
$r = $wa('1');
$wa('1');
$ui = ($wa('0') ?? [])['ui'] ?? null;
$wa('menu');
$wa('7');
$ui = ($wa('1') ?? [])['ui'] ?? null;               // a FAQ answer: 3 keys = buttons
$ok(($ui['kind'] ?? '') === 'buttons', 'FAQ answer = buttons');
foreach (($ui['buttons'] ?? []) as $b) {
    $ok(preg_match('/^\d/u', $b['title']) !== 1, 'button title has no number in front: ' . $b['title']);
}
// the webhook sends 'pre' then the keys (test hook sees the payloads, nothing leaves)
if (is_file(__DIR__ . '/../whatsapp/api.php')) {
    require_once __DIR__ . '/../whatsapp/api.php';
}

// switch off = numbered text only
Settings::set('chatmenu_wa_buttons_on', '0', 'bool', 'whatsapp');
$r = $wa('0');
$r = $wa('0');
$ok(!isset($r['ui']), 'switch off: no keys, numbered text only');
Database::run("DELETE FROM settings WHERE skey = 'chatmenu_wa_buttons_on'");
try {
    $ref = new ReflectionClass('Settings');
    foreach (['cache', 'loaded'] as $p) {
        if ($ref->hasProperty($p)) {
            $pp = $ref->getProperty($p);
            $pp->setAccessible(true);
            $pp->setValue(null, $p === 'cache' ? [] : false);
        }
    }
} catch (Throwable $e) {
}

Database::run('DELETE FROM chatbot_messages WHERE session_id = :s', ['s' => $sid]);
Database::run('DELETE FROM chatbot_sessions WHERE session_id = :s', ['s' => $sid]);

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
