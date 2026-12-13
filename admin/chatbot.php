<?php
/**
 * admin/chatbot.php — SHG सहायक number menu, the office's page (cb1, 12 Dec 2026).
 *
 * One page: is it on (web / WhatsApp / staff हिसाब), how much it is used (local
 * log, no cost), which menu items people tap, where they stop, and the office's
 * own extra questions shown under ❓ FAQ (ne / hi / en). Engine:
 * includes/chatmenu.php. Switches and FAQ edits are for settings.manage.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('dashboard.view');
require_once INCLUDE_PATH . '/chatmenu.php';

$e       = static fn($v): string => Security::e((string) $v);
$canEdit = Auth::isSuperadmin() || Auth::can('settings.manage');
$ready   = ChatMenu::ready();
$flash   = null;
$SW = [
    'chatmenu_on'       => ['🌐 Website chat मेनु', 'general'],
    'chatmenu_wa_on'    => ['💬 WhatsApp मेनु ("0" / "सहायक")', 'whatsapp'],
    'chatmenu_hisab_on' => ['📒 स्टाफ हिसाब-किताब मेनुमा', 'reports'],
    'chatmenu_fab_on'   => ['🚌 Website को गोल "सहायक" बटन', 'general'],
    'chatmenu_wa_buttons_on' => ['👆 WhatsApp मेनुमा थिच्ने बटन / सूची', 'whatsapp'],
];
// cb2 (13 Dec 2026): the office's own click-to-call agent list for the menu
$agReady = false;
try {
    Database::scalar('SELECT 1 FROM chatbot_agents LIMIT 1');
    $agReady = true;
} catch (Throwable $ex) {
    $agReady = false;
}
/* A number the menu can dial: always with its country code. A bare 10-digit 97…/98… number can be an
   Indian (98250…) or a Nepali (9812…) mobile, so it comes back with $ask = true instead of a guess. */
$agPhone = static function (string $raw, bool &$ask = false): string {
    $ask = false;
    $p = trim((string) preg_replace('/\s+/', ' ', preg_replace('/[^\d+\s-]/', '', $raw) ?? ''));
    $d = preg_replace('/\D/', '', $p) ?? '';
    if ($d === '') {
        return '';
    }
    if (str_starts_with($p, '+')) {
        return strlen($d) >= 11 && strlen($d) <= 15 ? mb_substr('+' . $d, 0, 20) : '';
    }
    if (strlen($d) === 12 && str_starts_with($d, '91')) {
        return '+' . $d;
    }
    if (strlen($d) === 13 && str_starts_with($d, '977')) {
        return '+' . $d;
    }
    if (strlen($d) === 11 && str_starts_with($d, '0')) {
        $d = substr($d, 1);
    }
    if (strlen($d) !== 10) {
        return '';
    }
    if (preg_match('/^9[78]/', $d) === 1) {
        $ask = true;
        return $d;
    }
    return preg_match('/^[6-9]/', $d) === 1 ? '+91' . $d : '';
};

if ($ready && $canEdit && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Security::verifyCsrf()) {
        $flash = ['bad', 'Session expired — please try again.'];
    } else {
        $do = (string) ($_POST['do'] ?? '');
        try {
            if ($do === 'switch' && isset($SW[(string) ($_POST['key'] ?? '')])) {
                $k = (string) $_POST['key'];
                $v = (string) ($_POST['val'] ?? '0') === '1' ? '1' : '0';
                Settings::set($k, $v, 'bool', $SW[$k][1], $k === 'chatmenu_fab_on');
                Logger::audit('chatbot.switch', 'setting', $k, null, ['value' => $v], 'admin/chatbot.php');
                $flash = ['ok', $SW[$k][0] . ($v === '1' ? ' — ON' : ' — OFF')];
            } elseif ($do === 'faq_save') {
                $id = (int) ($_POST['id'] ?? 0);
                $row = [
                    'question_ne' => Security::clean((string) ($_POST['question_ne'] ?? ''), 255),
                    'question_hi' => Security::clean((string) ($_POST['question_hi'] ?? ''), 255),
                    'question_en' => Security::clean((string) ($_POST['question_en'] ?? ''), 255),
                    'answer_ne'   => Security::clean((string) ($_POST['answer_ne'] ?? ''), 2000),
                    'answer_hi'   => Security::clean((string) ($_POST['answer_hi'] ?? ''), 2000),
                    'answer_en'   => Security::clean((string) ($_POST['answer_en'] ?? ''), 2000),
                    'sort_order'  => max(0, min(999, (int) ($_POST['sort_order'] ?? 0))),
                    'is_active'   => !empty($_POST['is_active']) ? 1 : 0,
                ];
                if ($row['question_ne'] === '' || $row['answer_ne'] === '') {
                    $flash = ['bad', 'नेपाली प्रश्न र जवाफ चाहिन्छ · Nepali question and answer are required.'];
                } elseif ($id > 0) {
                    Database::update('chatbot_faq', $row, 'id = :id', ['id' => $id]);
                    $flash = ['ok', 'सेभ भयो · Saved.'];
                } else {
                    Database::insert('chatbot_faq', $row);
                    $flash = ['ok', 'थपियो · Added.'];
                }
                Logger::audit('chatbot.faq', 'chatbot_faq', (string) $id, null, ['q' => $row['question_ne']], 'admin/chatbot.php');
            } elseif ($agReady && $do === 'ag_save') {
                $id = (int) ($_POST['id'] ?? 0);
                $askP = $askW = false;
                $row = [
                    'name'          => Security::clean((string) ($_POST['name'] ?? ''), 100),
                    'phone'         => $agPhone((string) ($_POST['phone'] ?? ''), $askP),
                    'whatsapp'      => $agPhone((string) ($_POST['whatsapp'] ?? ''), $askW) ?: null,
                    'location'      => Security::clean((string) ($_POST['location'] ?? ''), 100),
                    'location_code' => strtoupper(Security::clean((string) ($_POST['location_code'] ?? ''), 10)) ?: null,
                    'sort_order'    => max(0, min(999, (int) ($_POST['sort_order'] ?? 0))),
                    'is_available'  => !empty($_POST['is_available']) ? 1 : 0,
                ];
                if ($askP || $askW) {
                    $flash = ['bad', '97/98 बाट सुरु हुने नम्बरमा देश कोड लेख्नुहोस्: भारत +91… वा नेपाल +977… · Add +91 or +977 to a number starting 97/98.'];
                } elseif ($row['name'] === '' || $row['phone'] === '' || $row['location'] === '') {
                    $flash = ['bad', 'नाम, ठाउँ र सही फोन नम्बर चाहिन्छ · Name, town and a valid phone are required.'];
                } elseif ($id > 0) {
                    Database::update('chatbot_agents', $row, 'id = :id', ['id' => $id]);
                    $flash = ['ok', 'एजेन्ट सेभ भयो · Agent saved.'];
                } else {
                    Database::insert('chatbot_agents', $row);
                    $flash = ['ok', 'एजेन्ट थपियो · Agent added.'];
                }
                Logger::audit('chatbot.agent', 'chatbot_agents', (string) $id, null, ['name' => $row['name'], 'location' => $row['location']], 'admin/chatbot.php');
            } elseif ($agReady && $do === 'ag_delete') {
                $id = (int) ($_POST['id'] ?? 0);
                if ($id > 0) {
                    Database::delete('chatbot_agents', 'id = :id', ['id' => $id]);
                    Logger::audit('chatbot.agent_delete', 'chatbot_agents', (string) $id, null, [], 'admin/chatbot.php');
                    $flash = ['ok', 'हटाइयो · Removed.'];
                }
            } elseif ($agReady && $do === 'ag_import') {
                /* The same list the website shows (api/agent-directory.php: AgentApplications + AgentPro).
                   Only agents whose FULL number the website may show ("wa" = digits with the country code),
                   so the +91 / +977 is the website's own, never a guess, and a private mobile never comes in.
                   An agent already in the list (same number) is skipped, so the button is safe to press again. */
                require_once INCLUDE_PATH . '/agentapplications.php';
                $dir = AgentApplications::directory();
                try {
                    require_once INCLUDE_PATH . '/agentpro-web.php';
                    $dir = ApWeb::merge(ApWeb::directory(), $dir);
                } catch (Throwable $ex2) {
                    Logger::warning('chatbot agent import (AgentPro): ' . $ex2->getMessage());
                }
                $have = [];
                foreach (Database::fetchAll('SELECT phone FROM chatbot_agents') as $h) {
                    $have[substr(preg_replace('/\D/', '', (string) $h['phone']) ?? '', -10)] = true;
                }
                $TOWN = ['vadodara' => ['वडोदरा', 'BRD'], 'baroda' => ['वडोदरा', 'BRD'], 'ahmedabad' => ['अहमदाबाद', 'AMD'], 'surat' => ['सुरत', 'SRT'],
                    'mehsana' => ['मेहसाणा', 'MHS'], 'kalol' => ['कलोल', 'KLL'], 'gandhinagar' => ['गान्धीनगर', 'GNR'], 'rupaidiha' => ['रुपैडिहा', 'RPD'],
                    'nepalgunj' => ['नेपालगन्ज', 'NPJ'], 'baitadi' => ['बैतडी (नेपाल)', 'BTD'], 'dhangadhi' => ['धनगढी (नेपाल)', 'DHN'], 'kathmandu' => ['काठमाडौं (नेपाल)', 'KTM']];
                $added = $skipped = 0;
                foreach ($dir as $r) {
                    $wa = preg_replace('/\D/', '', (string) ($r['wa'] ?? '')) ?? '';
                    $nm = trim((string) ($r['name'] ?? ''));
                    if ($nm === '' || !(preg_match('/^91[6-9]\d{9}$/', $wa) === 1 || preg_match('/^977\d{9,10}$/', $wa) === 1)) {
                        $skipped++;
                        continue;
                    }
                    if (isset($have[substr($wa, -10)])) {
                        continue;
                    }
                    $ph = str_starts_with($wa, '977') ? '+977 ' . substr($wa, 3) : '+91 ' . substr($wa, 2, 5) . ' ' . substr($wa, 7);
                    $area = mb_strtolower(trim((string) ($r['area'] ?? '')));
                    [$loc, $code] = [str_starts_with($wa, '977') ? 'नेपाल' : 'गुजरात', null];
                    foreach ($TOWN as $k => $t) {
                        if ($area !== '' && str_contains($area, $k)) {
                            [$loc, $code] = $t;
                            break;
                        }
                    }
                    if ($code === null && $area !== '') {
                        $loc = mb_substr(trim((string) $r['area']), 0, 100);
                    }
                    Database::insert('chatbot_agents', ['name' => mb_substr($nm, 0, 100), 'phone' => $ph, 'whatsapp' => $ph,
                        'location' => $loc, 'location_code' => $code, 'sort_order' => !empty($r['verified']) ? 40 : 60, 'is_available' => 1]);
                    $have[substr($wa, -10)] = true;
                    $added++;
                }
                Logger::audit('chatbot.agent_import', 'chatbot_agents', '', null, ['added' => $added, 'skipped' => $skipped], 'admin/chatbot.php');
                $flash = ['ok', $added . ' नयाँ एजेन्ट website सूचीबाट थपियो · ' . $added . ' new agents imported from the website list.'
                    . ($skipped > 0 ? ' ' . $skipped . ' जनाको पूरा नम्बर website मा देखाउने अनुमति छैन — थपिएन।' : '')];
            } elseif ($do === 'faq_delete') {
                $id = (int) ($_POST['id'] ?? 0);
                if ($id > 0) {
                    Database::delete('chatbot_faq', 'id = :id', ['id' => $id]);
                    Logger::audit('chatbot.faq_delete', 'chatbot_faq', (string) $id, null, [], 'admin/chatbot.php');
                    $flash = ['ok', 'हटाइयो · Removed.'];
                }
            }
        } catch (Throwable $ex) {
            Logger::exception($ex, 'admin');
            $flash = ['bad', 'Could not save: ' . $ex->getMessage()];
        }
    }
}

$stats = ['s1' => 0, 's7' => 0, 'wa7' => 0, 'web7' => 0, 'in7' => 0, 'book7' => 0];
$top = $stops = $langs = $faq = [];
if ($ready) {
    $q = static fn(string $sql): int => (int) Database::scalar($sql, [], 0);
    $stats['s1']    = $q("SELECT COUNT(*) FROM chatbot_sessions WHERE last_active >= CURDATE()");
    $stats['s7']    = $q("SELECT COUNT(*) FROM chatbot_sessions WHERE last_active >= NOW() - INTERVAL 7 DAY");
    $stats['wa7']   = $q("SELECT COUNT(*) FROM chatbot_sessions WHERE source = 'whatsapp' AND last_active >= NOW() - INTERVAL 7 DAY");
    $stats['web7']  = $stats['s7'] - $stats['wa7'];
    $stats['in7']   = $q("SELECT COUNT(*) FROM chatbot_messages WHERE direction = 'in' AND created_at >= NOW() - INTERVAL 7 DAY");
    $stats['book7'] = $q("SELECT COUNT(*) FROM chatbot_messages WHERE message_type = 'booking' AND created_at >= NOW() - INTERVAL 7 DAY");
    // which screen people were on when they tapped (the menu item they reach is the NEXT state)
    $top = Database::fetchAll(
        "SELECT state_at, COUNT(*) AS n FROM chatbot_messages
          WHERE direction = 'out' AND created_at >= NOW() - INTERVAL 7 DAY AND state_at IS NOT NULL AND state_at <> ''
          GROUP BY state_at ORDER BY n DESC LIMIT 14");
    // where chats stopped (last screen of sessions idle for 30 min+)
    $stops = Database::fetchAll(
        "SELECT current_state, COUNT(*) AS n FROM chatbot_sessions
          WHERE last_active >= NOW() - INTERVAL 7 DAY AND last_active < NOW() - INTERVAL 30 MINUTE
          GROUP BY current_state ORDER BY n DESC LIMIT 10");
    $langs = Database::fetchAll("SELECT lang, COUNT(*) AS n FROM chatbot_sessions WHERE last_active >= NOW() - INTERVAL 30 DAY GROUP BY lang ORDER BY n DESC");
    $faq = Database::fetchAll('SELECT * FROM chatbot_faq ORDER BY sort_order, id');
    /* cb2: the booking drop-off chart — how many chats (7 days) reached each booking step.
       An "out" row's state_at is the screen it showed, so a distinct chat per state = reached it. */
    /* The bot skips a step that has one choice only, so each bar counts the chats that got to that
       step OR any later one ("got at least this far"). */
    $chain = [
        ['🏠 मेनु खोले · opened menu', ['main']],
        ['🎫 बुक थिचे · tapped Book', ['book_dir', 'book_board']],
        ['📍 चढ्ने ठाउँ छाने · picked boarding', ['book_drop']],
        ['🏁 ओर्लने ठाउँ छाने · picked drop', ['book_date', 'book_date_typed']],
        ['📅 मिति छाने · picked date', ['book_pax']],
        ['👥 यात्रु छाने · picked passengers', ['book_ready']],
    ];
    $funnel = [];
    foreach ($chain as $i => [$lbl, $unused]) {
        $states = array_merge(...array_map(static fn(array $c): array => $c[1], array_slice($chain, $i)));
        $in = implode(',', array_map(static fn(string $x): string => "'" . $x . "'", $states));
        $n = $q("SELECT COUNT(DISTINCT session_id) FROM chatbot_messages
                  WHERE created_at >= NOW() - INTERVAL 7 DAY AND (message_type = 'booking' OR (direction = 'out' AND state_at IN ($in)))");
        $funnel[] = [$lbl, $n];
    }
    $funnel[] = ['📝 बुकिङ फाराम खुल्यो · booking form opened', $q("SELECT COUNT(DISTINCT session_id) FROM chatbot_messages WHERE message_type = 'booking' AND created_at >= NOW() - INTERVAL 7 DAY")];
}
$agents = [];
if ($agReady) {
    $agents = Database::fetchAll('SELECT * FROM chatbot_agents ORDER BY sort_order, location, name');
}
$agEdit = null;
foreach ($agents as $a) {
    if ((int) $a['id'] === (int) ($_GET['agent'] ?? 0)) {
        $agEdit = $a;
    }
}
$NAMES = [
    'main' => '🏠 मुख्य मेनु', 'book_dir' => '🎫 बुक: दिशा', 'book_board' => '🎫 बुक: चढ्ने ठाउँ', 'book_drop' => '🎫 बुक: ओर्लने ठाउँ',
    'book_date' => '🎫 बुक: मिति', 'book_date_typed' => '🎫 बुक: मिति लेख्ने', 'book_pax' => '🎫 बुक: यात्रु संख्या', 'book_ready' => '🎫 बुक: तयार',
    'fare' => '💰 भाडा', 'sched' => '🕐 समय तालिका', 'seats' => '💺 खाली सिट', 'status' => '🔍 बुकिङ स्थिति', 'status_pnr' => '🔢 PNR लेख्ने',
    'status_phone' => '📱 मोबाइल लेख्ने', 'status_res' => '🎫 बुकिङ नतिजा', 'track' => '📍 बस कहाँ', 'help' => '📞 एजेन्ट / हेल्पलाइन',
    'agents' => '👥 एजेन्ट सूची', 'agents_town' => '📍 ठाउँको एजेन्ट', 'faq' => '❓ FAQ', 'faq_ans' => '❓ FAQ जवाफ', 'lang' => '🗣️ भाषा', 'hisab' => '📒 हिसाब', 'hisab_ans' => '📒 हिसाब जवाफ', 'idle' => '💤 सामान्य बोटमा फर्कियो',
];
$editId = (int) ($_GET['edit'] ?? 0);
$edit = null;
foreach ($faq as $f) {
    if ((int) $f['id'] === $editId) {
        $edit = $f;
    }
}

admin_header('SHG सहायक मेनु · Chatbot', 'chatbot');
?>
<style>
  .cbp{max-width:1080px;margin:0 auto;padding:4px 4px 40px}
  .cbp h2{margin:6px 0 4px}.cbp .sub{color:var(--muted);margin:0 0 16px}
  .cbp .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-bottom:16px}
  .cbp .kpi{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:12px 14px}
  .cbp .kpi b{display:block;font-size:26px}.cbp .kpi small{color:var(--muted)}
  .cbp .card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:14px 16px;margin-bottom:14px}
  .cbp .row2{display:grid;grid-template-columns:1fr 1fr;gap:14px}
  @media(max-width:760px){.cbp .row2{grid-template-columns:1fr}}
  .cbp table{width:100%;border-collapse:collapse;font-size:13.5px}.cbp td,.cbp th{padding:6px 8px;border-bottom:1px solid var(--line);text-align:left}
  .cbp .sw{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:8px 0;border-bottom:1px solid var(--line)}
  .cbp .on{color:var(--ok);font-weight:800}.cbp .off{color:var(--bad);font-weight:800}
  .cbp .bar{height:8px;border-radius:9px;background:#F07C1F;min-width:4px}
  .cbp label{display:block;font-weight:700;font-size:13px;margin:8px 0 3px}
  .cbp input[type=text],.cbp textarea{width:100%;box-sizing:border-box;border:1px solid var(--line);border-radius:10px;padding:8px 10px;font:inherit;background:var(--bg);color:var(--ink)}
  .cbp textarea{min-height:70px}
  .cbp .flash{padding:10px 14px;border-radius:12px;margin-bottom:12px;font-weight:700}
  .cbp .flash.ok{background:#E8F7EE;color:#11643A}.cbp .flash.bad{background:#FDECEC;color:#9B1C1C}
  .cbp ol{margin:6px 0 0 18px;padding:0;line-height:1.8}
</style>
<div class="cbp">
  <h2>📋 SHG सहायक — नम्बर थिच्ने मेनु बोट</h2>
  <p class="sub">Website chat र WhatsApp मा एउटै बोट: टिकट बुक, भाडा, समय, PNR, बस कहाँ, एजेन्ट, FAQ, भाषा — स्टाफलाई हिसाब-किताब। AI खर्च ₹0 (सबै जवाफ आफ्नै database बाट)।</p>
  <?php if ($flash): ?><div class="flash <?= $e($flash[0]) ?>"><?= $e($flash[1]) ?></div><?php endif; ?>
  <?php if (!$ready): ?>
    <div class="card"><b class="off">Tables not created yet.</b> Run <code>database/upgrade-2026-12-12-cb1-chatbot.sql</code> once.</div>
  <?php else: ?>
  <div class="grid">
    <div class="kpi"><b><?= (int) $stats['s1'] ?></b><small>आजका कुराकानी · chats today</small></div>
    <div class="kpi"><b><?= (int) $stats['s7'] ?></b><small>७ दिन · 7 days (🌐 <?= (int) $stats['web7'] ?> · 💬 <?= (int) $stats['wa7'] ?>)</small></div>
    <div class="kpi"><b><?= (int) $stats['in7'] ?></b><small>थिचाइ / सन्देश · taps (7 d)</small></div>
    <div class="kpi"><b><?= (int) $stats['book7'] ?></b><small>बुकिङ फाराममा पुगे · sent to booking (7 d)</small></div>
  </div>

  <div class="row2">
    <div class="card">
      <h3 style="margin-top:0">⚙️ Switch</h3>
      <?php foreach ($SW as $k => [$label, $grp]): $on = Settings::getBool($k, $k !== 'chatmenu_wa_on'); ?>
        <div class="sw"><span><?= $e($label) ?> — <span class="<?= $on ? 'on' : 'off' ?>"><?= $on ? 'ON' : 'OFF' ?></span></span>
          <?php if ($canEdit): ?>
          <form method="post" data-no-guard><?= Security::csrfField() ?><input type="hidden" name="do" value="switch"><input type="hidden" name="key" value="<?= $e($k) ?>">
            <input type="hidden" name="val" value="<?= $on ? '0' : '1' ?>"><button class="btn <?= $on ? 'ghost' : '' ?>" type="submit"><?= $on ? 'बन्द गर्ने · Off' : 'खोल्ने · On' ?></button></form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
      <p class="sub" style="margin:10px 0 0">हिसाब मेनु <code>hisab_bot_on</code> पनि ON हुँदा मात्र देखिन्छ (अहिले: <?= Settings::getBool('hisab_bot_on', false) ? '<span class="on">ON</span>' : '<span class="off">OFF</span>' ?>).</p>
    </div>
    <div class="card">
      <h3 style="margin-top:0">📖 कसरी चलाउने</h3>
      <ol>
        <li><b>Website:</b> तलको गोल <b>🚌 सहायक</b> बटन थिच्नुहोस् → सिधै नम्बर मेनु (वा "⚡ S Hari AI" → "📋 मेनु")।</li>
        <li><b>WhatsApp:</b> ग्राहक / स्टाफले <b>0</b> वा <b>सहायक</b> लेख्ने → मेनु आउँछ; ३ सम्म रोजाइ = बटन, धेरै = "📋 छान्नुहोस्" सूची (नम्बर लेखे पनि चल्छ)।</li>
        <li><b>0</b> = पछाडि, <b>menu</b> = मुख्य मेनु। नम्बर बाहेक अरू लेखे सामान्य AI बोटले जवाफ दिन्छ।</li>
        <li><b>स्टाफ:</b> मेनुको <b>9 📒 हिसाब-किताब</b> — आजको बिक्री, कमिसन, क्यास, ड्यू, फारम (अफिसले सबैको)।</li>
        <li>बुकिङको अन्तिम चरणले असली बुकिङ फाराम / WhatsApp बिक्री खोल्छ — भाडा र सिट नियम उही।</li>
      </ol>
    </div>
  </div>

  <div class="row2">
    <div class="card">
      <h3 style="margin-top:0">📊 धेरै हेरिएका (७ दिन)</h3>
      <?php $mx = max(1, (int) ($top[0]['n'] ?? 1)); ?>
      <table><?php foreach ($top as $r): ?>
        <tr><td><?= $e($NAMES[(string) $r['state_at']] ?? $r['state_at']) ?></td><td style="width:45%"><div class="bar" style="width:<?= (int) round(100 * (int) $r['n'] / $mx) ?>%"></div></td><td><?= (int) $r['n'] ?></td></tr>
      <?php endforeach; if ($top === []): ?><tr><td>अहिलेसम्म कुनै प्रयोग छैन · no use yet</td></tr><?php endif; ?></table>
    </div>
    <div class="card">
      <h3 style="margin-top:0">🚪 जहाँ छोडे (७ दिन)</h3>
      <table><?php foreach ($stops as $r): ?>
        <tr><td><?= $e($NAMES[(string) $r['current_state']] ?? $r['current_state']) ?></td><td><?= (int) $r['n'] ?></td></tr>
      <?php endforeach; if ($stops === []): ?><tr><td>—</td></tr><?php endif; ?></table>
      <h3>🗣️ भाषा (३० दिन)</h3>
      <table><?php foreach ($langs as $r): ?><tr><td><?= $e(['ne' => 'नेपाली', 'hi' => 'हिन्दी', 'en' => 'English', 'gu' => 'ગુજરાતી'][(string) $r['lang']] ?? $r['lang']) ?></td><td><?= (int) $r['n'] ?></td></tr><?php endforeach; ?></table>
    </div>
  </div>

  <div class="card">
    <h3 style="margin-top:0">📉 बुकिङमा कहाँ छोडे (७ दिन) · booking drop-off</h3>
    <p class="sub">मेनु खोल्नेमध्ये कतिजना कुन चरणसम्म पुगे। ठूलो खसाइ भएको चरण सजिलो बनाउनुपर्ने ठाउँ हो।</p>
    <?php $f0 = max(1, (int) ($funnel[0][1] ?? 0)); $prevN = null; ?>
    <table><?php foreach ($funnel as [$lbl, $nn]): $nn = (int) $nn; $pct = (int) round(100 * $nn / $f0); $drop = ($prevN !== null && $prevN > 0) ? (int) round(100 * ($prevN - $nn) / $prevN) : null; ?>
      <tr><td><?= $e($lbl) ?></td><td style="width:42%"><div class="bar" style="width:<?= max(1, $pct) ?>%"></div></td>
        <td style="white-space:nowrap"><b><?= $nn ?></b> · <?= $pct ?>%<?= $drop !== null && $drop > 0 ? ' <small class="off">−' . $drop . '%</small>' : '' ?></td></tr>
    <?php $prevN = $nn; endforeach; ?></table>
  </div>

  <div class="card" id="agents">
    <h3 style="margin-top:0">👥 एजेन्ट सूची — मेनुको "📞 एजेन्ट / हेल्पलाइन → 👥"</h3>
    <?php if (!$agReady): ?>
      <p class="off">Run <code>database/upgrade-2026-12-13-cb2-chatbot-agents.sql</code> once.</p>
    <?php else: ?>
    <p class="sub">यहाँ राखेका एजेन्ट ग्राहकले थिचेर सिधै फोन / WhatsApp गर्छन्। ८ भन्दा धेरै भए पहिले ठाउँ सोधिन्छ। सूची खाली भए पुरानै website एजेन्ट सूची देखिन्छ।</p>
    <table>
      <tr><th>#</th><th>ठाउँ</th><th>नाम</th><th>फोन</th><th>WhatsApp</th><th>स्थिति</th><th></th></tr>
      <?php foreach ($agents as $a): ?>
        <tr><td><?= (int) $a['sort_order'] ?></td><td><?= $e($a['location']) ?><?= $a['location_code'] ? ' <small>' . $e($a['location_code']) . '</small>' : '' ?></td><td><?= $e($a['name']) ?></td>
          <td><a href="tel:<?= $e(preg_replace('/[^\d+]/', '', (string) $a['phone'])) ?>"><?= $e($a['phone']) ?></a></td><td><?= $e($a['whatsapp'] ?? '') ?></td>
          <td><?= (int) $a['is_available'] === 1 ? '<span class="on">ON</span>' : '<span class="off">OFF</span>' ?></td>
          <td style="white-space:nowrap"><?php if ($canEdit): ?><a class="btn ghost" href="?agent=<?= (int) $a['id'] ?>#agform">सम्पादन</a>
            <form method="post" data-no-guard style="display:inline" onsubmit="return confirm('हटाउने?')"><?= Security::csrfField() ?><input type="hidden" name="do" value="ag_delete"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><button class="btn ghost" type="submit">🗑</button></form><?php endif; ?></td></tr>
      <?php endforeach; if ($agents === []): ?><tr><td colspan="7">अहिले कुनै छैन · none yet</td></tr><?php endif; ?>
    </table>
    <?php if ($canEdit): ?>
    <form method="post" data-no-guard style="margin-top:10px"><?= Security::csrfField() ?><input type="hidden" name="do" value="ag_import">
      <button class="btn ghost" type="submit">⬇️ Website को सार्वजनिक एजेन्ट सूचीबाट थप्ने</button>
      <small class="sub">(website को एजेन्ट सूचीबाट — पूरा नम्बर देखाउने अनुमति भएका मात्र; पहिले नै भएका दोहोरिँदैनन्)</small></form>
    <form method="post" id="agform" data-no-guard style="margin-top:12px">
      <?= Security::csrfField() ?><input type="hidden" name="do" value="ag_save"><input type="hidden" name="id" value="<?= (int) ($agEdit['id'] ?? 0) ?>">
      <h4 style="margin:6px 0"><?= $agEdit ? '✏️ एजेन्ट सम्पादन' : '➕ नयाँ एजेन्ट' ?></h4>
      <div class="row2">
        <div><label>नाम *</label><input type="text" name="name" maxlength="100" value="<?= $e($agEdit['name'] ?? '') ?>" required>
          <label>ठाउँ (जस्तै सुरत, अहमदाबाद, रुपैडिहा) *</label><input type="text" name="location" maxlength="100" value="<?= $e($agEdit['location'] ?? '') ?>" required>
          <label>ठाउँ कोड (SRT, AMD…)</label><input type="text" name="location_code" maxlength="10" value="<?= $e($agEdit['location_code'] ?? '') ?>"></div>
        <div><label>फोन * (+91… / +977…)</label><input type="text" name="phone" maxlength="20" inputmode="tel" value="<?= $e($agEdit['phone'] ?? '') ?>" required>
          <label>WhatsApp</label><input type="text" name="whatsapp" maxlength="20" inputmode="tel" value="<?= $e($agEdit['whatsapp'] ?? '') ?>">
          <label>क्रम · order</label><input type="text" name="sort_order" value="<?= (int) ($agEdit['sort_order'] ?? 0) ?>">
          <label><input type="checkbox" name="is_available" value="1" <?= (int) ($agEdit['is_available'] ?? 1) === 1 ? 'checked' : '' ?>> देखाउने · Available</label>
          <p><button class="btn" type="submit">💾 सेभ</button> <?php if ($agEdit): ?><a class="btn ghost" href="chatbot.php#agents">रद्द</a><?php endif; ?></p></div>
      </div>
    </form>
    <?php endif; ?>
    <?php endif; ?>
  </div>

  <div class="card">
    <h3 style="margin-top:0">❓ अफिसका आफ्नै प्रश्न (FAQ मा थपिन्छ)</h3>
    <p class="sub">कागजात, सामान, फिर्ता, भुक्तानी, खाना, सुविधा, महिला सुरक्षा, नाम/मिति र नेपाल अफिसका जवाफ website कै data बाट आउँछन्। यहाँ अरू प्रश्न थप्नुहोस् (बढीमा १५ देखिन्छ)।</p>
    <table>
      <tr><th>#</th><th>प्रश्न</th><th>स्थिति</th><th></th></tr>
      <?php foreach ($faq as $f): ?>
        <tr><td><?= (int) $f['sort_order'] ?></td><td><?= $e($f['question_ne']) ?></td><td><?= (int) $f['is_active'] === 1 ? '<span class="on">ON</span>' : '<span class="off">OFF</span>' ?></td>
          <td style="white-space:nowrap"><?php if ($canEdit): ?><a class="btn ghost" href="?edit=<?= (int) $f['id'] ?>#faqform">सम्पादन</a>
            <form method="post" data-no-guard style="display:inline" onsubmit="return confirm('हटाउने?')"><?= Security::csrfField() ?><input type="hidden" name="do" value="faq_delete"><input type="hidden" name="id" value="<?= (int) $f['id'] ?>"><button class="btn ghost" type="submit">🗑</button></form><?php endif; ?></td></tr>
      <?php endforeach; if ($faq === []): ?><tr><td colspan="4">अहिले कुनै छैन · none yet</td></tr><?php endif; ?>
    </table>
    <?php if ($canEdit): ?>
    <form method="post" id="faqform" data-no-guard style="margin-top:12px">
      <?= Security::csrfField() ?><input type="hidden" name="do" value="faq_save"><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
      <h4 style="margin:6px 0"><?= $edit ? '✏️ सम्पादन' : '➕ नयाँ प्रश्न' ?></h4>
      <div class="row2">
        <div><label>प्रश्न (नेपाली) *</label><input type="text" name="question_ne" maxlength="255" value="<?= $e($edit['question_ne'] ?? '') ?>" required>
          <label>जवाफ (नेपाली) *</label><textarea name="answer_ne" maxlength="2000" required><?= $e($edit['answer_ne'] ?? '') ?></textarea></div>
        <div><label>प्रश्न (हिन्दी)</label><input type="text" name="question_hi" maxlength="255" value="<?= $e($edit['question_hi'] ?? '') ?>">
          <label>जवाफ (हिन्दी)</label><textarea name="answer_hi" maxlength="2000"><?= $e($edit['answer_hi'] ?? '') ?></textarea></div>
        <div><label>Question (English)</label><input type="text" name="question_en" maxlength="255" value="<?= $e($edit['question_en'] ?? '') ?>">
          <label>Answer (English)</label><textarea name="answer_en" maxlength="2000"><?= $e($edit['answer_en'] ?? '') ?></textarea></div>
        <div><label>क्रम · order</label><input type="text" name="sort_order" value="<?= (int) ($edit['sort_order'] ?? 0) ?>">
          <label><input type="checkbox" name="is_active" value="1" <?= (int) ($edit['is_active'] ?? 1) === 1 ? 'checked' : '' ?>> देखाउने · Active</label>
          <p><button class="btn" type="submit">💾 सेभ</button> <?php if ($edit): ?><a class="btn ghost" href="chatbot.php">रद्द</a><?php endif; ?></p></div>
      </div>
    </form>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>
<?php admin_footer(); ?>
