<?php
/**
 * admin/_easy-door.php - the EASY door (25 Nov 2026), included by admin/login.php.
 * lg1 (31 Dec 2026, owner: "simple login, name password le, forgot garna milne"): a lock screen with one
 * username and one password for everybody; ?as=driver for the bus crew's app.
 * Nothing else. See includes/easylogin.php for the rules. The old doors stay at ?classic=1.
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
require_once INCLUDE_PATH . '/easylogin.php';
require_once INCLUDE_PATH . '/quickunlock.php';

$h     = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$err   = '';
$mode  = (string) ($_POST['emode'] ?? ($_GET['as'] ?? ''));
$mode  = in_array($mode, EasyLogin::MODES, true) ? $mode : 'admin';   // 'admin' = any account: username, name, mobile or code
$user  = '';

/* bk1 (1 Jan 2027, owner: "kei select garera PIN le matra kholne"): the people who signed in on this
   browser before. The last one is already chosen, so the page asks only the PIN. */
$eid  = (int) ($_POST['eid'] ?? 0);
$epin = (string) ($_POST['epin'] ?? '');
/* lp1 (1 Jan 2027, owner: "select admin, 4 anka ko PIN le khulne; agent, counter ni tei"): on a browser nobody
   signed in on, who is asked first (Admin / Counter / Agent), then only the PIN. EasyLogin::pickAttempt. */
$door = (string) ($_POST['epick'] ?? ($_GET['pick'] ?? ''));
$door = $mode !== 'driver' && in_array($door, EasyLogin::PICKS, true) && EasyLogin::pickOn() ? $door : '';
$dwho = mb_substr(trim((string) (is_scalar($_POST['ewho'] ?? ($_GET['c'] ?? '')) ? ($_POST['ewho'] ?? ($_GET['c'] ?? '')) : '')), 0, 60);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['eforget'])) {
    if (Security::verifyCsrf()) {
        QuickUnlock::forgetPerson((int) $_POST['eforget']);
    }
    Response::redirect('admin/login.php');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $user = trim((string) ($_POST['euser'] ?? ''));
    if (!Security::verifyCsrf()) {
        $err = 'यो पेज धेरै बेर खुला थियो — फेरि प्रयास गर्नुहोस् · This page was open too long, please try again.';
    } else {
        $byPin = $mode !== 'driver' && $eid > 0 && $epin !== '';
        $r = $door !== '' ? EasyLogin::pickAttempt($door, $dwho, $epin) : ($byPin ? EasyLogin::pinAttempt($eid, $epin) : EasyLogin::attempt($mode, $user, (string) ($_POST['epass'] ?? ''), $mode !== 'driver' ? $eid : 0));
        $byPin = $byPin || $door !== '';
        if (!empty($r['ok'])) {
            if ($mode !== 'driver' && Auth::admin() === null && Auth::deviceHold() !== null) {
                Response::redirect('admin/login.php?step=devices');   // the device-limit step (old door) - only when the office set a limit
            }
            if ($mode !== 'driver' && Auth::admin() === null && Auth::newDeviceHold()) {
                Response::redirect('admin/login.php?step=admin_otp');   // 30 Nov 2026 (otp1): new device - one WhatsApp code
            }
            $go = (string) $r['redirect'];
            if ($mode !== 'driver' && isset($safeNext) && $safeNext !== 'index.php' && Auth::admin() !== null) {   // bk1: not while a 2-step code is still asked
                $go = '/admin/' . $safeNext;   // a deep link still wins
            }
            if ($mode !== 'driver' && ($me = Auth::admin()) !== null) {
                QuickUnlock::rememberDevice((int) $me['id']);
                /* no PIN yet: offered (with Skip) at most once a month per browser */
                if (!$byPin && QuickUnlock::peopleOn() && $go !== '/admin/' . $safeNext && empty($_COOKIE['shg_pinask']) && !QuickUnlock::status((int) $me['id'])['pin']) {
                    setcookie('shg_pinask', '1', ['expires' => time() + 30 * 86400, 'path' => '/admin/', 'httponly' => true, 'samesite' => 'Lax']);
                    $go = '/admin/pin-setup.php?offer=1';
                }
            }
            header('Location: ' . $go, true, 303);
            exit;
        }
        $err = (string) ($r['error'] ?? 'मिलेन · Did not match.');
    }
}

$drv    = $mode === 'driver';
$people = $drv || $door !== '' || (string) ($_GET['who'] ?? '') === 'new' || ($user !== '' && $eid === 0) ? [] : QuickUnlock::people();
$wantId = $eid > 0 ? $eid : (int) ($_GET['who'] ?? 0);
$pick   = $wantId > 0 ? null : ($people[0] ?? null);   // someone asked for who is no longer on this browser: the plain form, never another person's PIN box
foreach ($people as $p) {
    if ($p['id'] === $wantId) { $pick = $p; }
}
$byPw  = $pick !== null && (!$pick['pin'] || (string) ($_GET['pw'] ?? '') === '1' || isset($_POST['epass']));
/* lp1: nobody chosen yet = the three buttons; ?pw=1 = the username and password form */
$tiles = !$drv && $door === '' && $pick === null && $user === '' && $eid === 0 && (string) ($_GET['pw'] ?? '') !== '1' && EasyLogin::pickOn();
$desks = [];
$dlen  = 0;
if ($door === 'counter') {
    require_once INCLUDE_PATH . '/deskpin.php';
    foreach (CounterDesk::all(true) as $d) {
        $k = DeskPin::clerk((string) $d['code']);
        if ($k !== null && (string) ($k['pin_hash'] ?? '') !== '') {
            $desks[(string) $d['code']] = (string) $d['name'];
            $dlen = (string) $d['code'] === $dwho ? QuickUnlock::pinLen((int) $k['id']) : $dlen;
        }
    }
    $dwho = isset($desks[$dwho]) ? $dwho : '';
} elseif ($door === 'admin') {
    $ids  = EasyLogin::adminIds();
    $dlen = count($ids) === 1 ? QuickUnlock::pinLen($ids[0]) : 0;
}
$doorName = ['admin' => ['👑', 'एडमिन', 'Admin'], 'counter' => ['🏢', 'काउन्टर', 'Counter'], 'agent' => ['🤝', 'एजेन्ट', 'Agent / Staff']];
$roles = ['superadmin' => 'एडमिन · Admin', 'manager' => 'म्यानेजर · Manager', 'agent' => 'एजेन्ट · Agent', 'counter' => 'काउन्टर · Counter', 'scanner' => 'स्क्यानर · Scanner'];
$roleOf = static fn(array $p): string => $roles[$p['role']] ?? 'स्टाफ · Staff';
$ini    = static fn(array $p): string => mb_strtoupper(mb_substr($p['name'], 0, 1));
$link   = static function (array $q) use ($safeNext): string {
    return '/admin/login.php?' . http_build_query($q + (isset($safeNext) && $safeNext !== 'index.php' ? ['next' => $safeNext] : []));
};
/* lp1: the app's and the messages' own links (?portal=agent, ?portal=admin) already say who: straight to that PIN */
if ($tiles && !isset($_GET['who']) && in_array($_GET['portal'] ?? '', ['agent', 'admin'], true)) {
    Response::redirect(ltrim($link(['pick' => (string) $_GET['portal']]), '/'));
}
$csrf = Security::csrfField();
?><!doctype html>
<html lang="ne"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex">
<title>लगइन · Sign in — S Hari Global</title>
<?php /* the staff manifest + service worker (fx7): Chrome can offer "Install app" from here */ ?>
<link rel="manifest" href="/admin/app-manifest.php"><meta name="theme-color" content="#0B1220">
<script>(function(){try{if(!('serviceWorker' in navigator))return;var go=function(){try{navigator.serviceWorker.register('/sw.js',{scope:'/'}).catch(function(){});}catch(e){}};if(document.readyState==='complete')go();else window.addEventListener('load',go);}catch(e){}})();</script>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;min-height:100dvh;font-family:Poppins,system-ui,-apple-system,"Segoe UI",sans-serif;background:#0B1220 radial-gradient(110% 70% at 50% 0%,#1d3f86 0%,#0b1f4d 48%,#0B1220 100%) no-repeat;color:#fff;display:flex;justify-content:center;padding:max(20px,env(safe-area-inset-top)) 18px 24px}
.lk{width:100%;max-width:380px;display:flex;flex-direction:column}
.top{text-align:center;margin:3vh 0 24px}
.top img{width:64px;height:auto}
.clk{font-size:60px;line-height:1.1;font-weight:300;font-variant-numeric:tabular-nums}
.day{font-size:15px;color:#c9d6ef}
h1{font-size:20px;line-height:1.4;margin:0 0 14px;text-align:center;font-weight:700}
.f{display:block;margin:0 0 14px}
.f>span:first-child{display:block;font-size:14px;font-weight:600;margin:0 0 6px;color:#dce6fa}
.f input{width:100%;min-height:54px;border:1.5px solid #5b76ab;border-radius:14px;padding:0 16px;font-size:18px;font-family:inherit;color:#fff;background:#101d3b}
.f input::placeholder{color:#93a5c9}
.f input:focus{outline:3px solid #8fb4ff;outline-offset:1px;border-color:#8fb4ff}
.pw{position:relative;display:block}
.pw input{padding-right:84px}
.pw button{position:absolute;right:5px;top:5px;height:44px;min-width:72px;border:0;border-radius:10px;background:#22386a;color:#fff;font:600 13px/1 inherit;font-family:inherit;cursor:pointer}
.go{width:100%;min-height:56px;border:0;border-radius:14px;background:#ffc94d;color:#0b1f4d;font-weight:800;font-size:18px;font-family:inherit;cursor:pointer}
.go:disabled{opacity:.7}
.fg{display:flex;align-items:center;justify-content:center;min-height:52px;margin-top:10px;border-radius:14px;border:1.5px solid #5b76ab;color:#fff;font-weight:600;font-size:16px;text-decoration:none}
.err{margin:0 0 14px;padding:12px 14px;border-radius:12px;background:#ffe3e3;color:#7d1414;font-size:15px;font-weight:600}
.me{display:flex;align-items:center;gap:14px;margin:0 0 16px}
.av{flex:none;width:52px;height:52px;border-radius:50%;display:grid;place-items:center;background:#ffc94d;color:#0b1f4d;font-weight:800;font-size:22px}
.me b{display:block;font-size:19px;line-height:1.3;overflow-wrap:anywhere}.me small{color:#c9d6ef;font-size:14px}
.f input.pin{text-align:center;font-size:30px;letter-spacing:.45em;padding:0 0 0 .45em;min-height:64px}
.rm{margin:6px 0 0;text-align:center}.rm button{border:0;background:none;color:#c9d6ef;font:14px/1.3 inherit;font-family:inherit;min-height:44px;cursor:pointer;text-decoration:underline}
.ppl{list-style:none;margin:20px 0 0;padding:0}
.ppl li{display:flex;align-items:center;border-top:1px solid #2c4577}
.ppl a{flex:1;min-width:0;display:flex;align-items:center;gap:12px;min-height:60px;color:#fff;text-decoration:none;font-size:16px;font-weight:600}
.ppl .av{width:38px;height:38px;font-size:16px;background:#22386a;color:#fff}
.ppl small{display:block;color:#c9d6ef;font-size:13px;font-weight:400}
.ppl button{border:0;background:none;color:#c9d6ef;min-width:48px;min-height:48px;font-size:20px;cursor:pointer}
.tl{display:grid;gap:12px;margin:0 0 4px}
.tl a{display:flex;align-items:center;gap:16px;min-height:76px;padding:10px 18px;border-radius:16px;background:#fff;color:#0b1f4d;text-decoration:none;font-size:21px;font-weight:800;line-height:1.25}
.tl a i{font-style:normal;font-size:32px;line-height:1}.tl a small{display:block;font-size:14px;font-weight:600;color:#3d5280}
.tl a:active{transform:scale(.98)}
.tl.dk a{min-height:60px;font-size:17px;gap:12px}.tl.dk a i{font-size:22px}
.nt{margin:10px 0 0;color:#c9d6ef;font-size:14px;line-height:1.5;text-align:center}
.more{margin-top:22px;display:flex;flex-wrap:wrap;justify-content:center;gap:4px 18px}
.more a{color:#c9d6ef;font-size:14px;min-height:44px;display:inline-flex;align-items:center}
a:focus-visible,button:focus-visible{outline:3px solid #8fb4ff;outline-offset:2px}
@media (max-height:640px){.clk{font-size:40px}.top{margin:0 0 14px}.top img{width:48px}}
</style>
</head>
<body>
<?php require_once dirname(__DIR__) . '/includes/bootflags.php'; echo BootFlags::html('S Hari Manage'); /* app1226: Nepal + India flags when the app opens */ ?>
<main class="lk">
  <div class="top"><img src="/assets/img/logo-mark-tm.webp" alt="S Hari Global" width="64" height="33"><div class="clk" id="clk" aria-hidden="true">--:--</div><div class="day" id="day" aria-hidden="true">&nbsp;</div></div>
  <h1><?= $drv ? 'चालक लगइन · Driver sign in' : ($tiles ? 'को हुनुहुन्छ? · Who are you?' : ($door === 'counter' && $dwho === '' ? 'कुन काउन्टर? · Which counter?' : 'लगइन · Sign in')) ?></h1>
  <?php if ($err !== ''): ?><p class="err" role="alert"><?= $h($err) ?></p><?php endif; ?>
  <?php if ($tiles): ?>
  <nav class="tl" aria-label="को हुनुहुन्छ? · Who are you?"><?php foreach ($doorName as $k => $n): ?><a href="<?= $h($link(['pick' => $k])) ?>"><i aria-hidden="true"><?= $n[0] ?></i><span><?= $n[1] ?><small><?= $n[2] ?></small></span></a><?php endforeach; ?></nav>
  <a class="fg" href="<?= $h($link(['who' => 'new', 'pw' => 1])) ?>">पासवर्डले खोल्ने · Use password</a>
  <?php elseif ($door === 'counter' && $dwho === ''): ?>
  <nav class="tl dk" aria-label="कुन काउन्टर? · Which counter?"><?php foreach ($desks as $c => $n): ?><a href="<?= $h($link(['pick' => 'counter', 'c' => $c])) ?>"><i aria-hidden="true">📍</i><span><?= $h($n) ?></span></a><?php endforeach; ?></nav>
  <p class="nt"><?= $desks === [] ? 'अझै कुनै काउन्टरको PIN राखिएको छैन। एडमिनले PIN राखेपछि यहाँ देखिन्छ। · No counter has a PIN yet.' : 'आफ्नो काउन्टर देखिएन? एडमिनले PIN राखेपछि देखिन्छ। · Not here? The admin sets its PIN first.' ?></p>
  <a class="fg" href="<?= $h($link(['who' => 'new'])) ?>">‹ फर्कने · Back</a>
  <?php else: ?>
  <form method="post" action="/admin/login.php" autocomplete="on" id="ef">
    <?= $csrf ?>
    <input type="hidden" name="door" value="easy">
    <input type="hidden" name="emode" value="<?= $h($mode) ?>">
    <?php if ($pick !== null): ?><input type="hidden" name="eid" value="<?= (int) $pick['id'] ?>">
    <div class="me"><span class="av" aria-hidden="true"><?= $h($ini($pick)) ?></span><span><b><?= $h($pick['name']) ?></b><small><?= $h($roleOf($pick)) ?></small></span></div><?php endif; ?>
    <?php if (isset($safeNext) && $safeNext !== 'index.php'): ?><input type="hidden" name="next" value="<?= $h($safeNext) ?>"><?php endif; ?>
    <?php if ($door !== ''): ?><input type="hidden" name="epick" value="<?= $h($door) ?>">
    <div class="me"><span class="av" style="background:#fff" aria-hidden="true"><?= $doorName[$door][0] ?></span><span><b><?= $h($door === 'counter' ? $desks[$dwho] : $doorName[$door][1]) ?></b><small><?= $h($doorName[$door][2]) ?></small></span></div>
    <?php if ($door === 'agent'): ?><label class="f"><span>मोबाइल नम्बर वा ID · Mobile or ID</span>
      <input name="ewho" id="ewho" value="<?= $h($dwho) ?>" maxlength="60" required autocomplete="username" autocapitalize="characters" spellcheck="false"></label>
    <?php elseif ($door === 'counter'): ?><input type="hidden" name="ewho" value="<?= $h($dwho) ?>"><?php endif; ?>
    <label class="f"><span>PIN हान्नुहोस् · Enter PIN</span>
      <input class="pin" name="epin" id="epin" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="<?= $dlen ?: 6 ?>" data-len="<?= (int) $dlen ?>" required autocomplete="off"></label>
    <?php elseif ($pick !== null && !$byPw): ?>
    <label class="f"><span>PIN हान्नुहोस् · Enter PIN</span>
      <input class="pin" name="epin" id="epin" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="<?= $pick['len'] ?: 6 ?>" data-len="<?= (int) $pick['len'] ?>" required autocomplete="off"></label>
    <?php else: ?>
    <?php if ($pick !== null): ?><input type="hidden" name="euser" id="euser" value="<?= $h($pick['username']) ?>"><?php else: ?>
    <label class="f"><span><?= $drv ? 'मोबाइल वा चालक नम्बर · Mobile or driver number' : 'युजरनेम वा मोबाइल · Username or mobile' ?></span>
      <input name="euser" id="euser" value="<?= $h($user) ?>" maxlength="60" required autocomplete="username" autocapitalize="none" spellcheck="false"></label>
    <?php endif; ?>
    <label class="f"><span><?= $drv ? 'पासवर्ड वा PIN · Password or PIN' : 'पासवर्ड · Password' ?></span>
      <span class="pw"><input name="epass" id="epass" type="password" maxlength="120" required autocomplete="current-password"><button type="button" id="eshow" aria-pressed="false">देखाउने</button></span></label>
    <?php endif; ?>
    <button class="go" type="submit">भित्र जाने · Sign in</button>
  </form>
  <?php if ($door !== ''): ?><a class="fg" href="<?= $h($link(['who' => 'new', 'pw' => 1])) ?>">पासवर्डले खोल्ने · Use password</a><a class="fg" href="<?= $h($link($door === 'counter' ? ['pick' => 'counter'] : ['who' => 'new'])) ?>">‹ फर्कने · Back</a>
  <?php elseif (!$drv && $pick === null && EasyLogin::pickOn()): ?><a class="fg" href="<?= $h($link(['who' => 'new'])) ?>">PIN ले खोल्ने · Use PIN</a><?php endif; ?>
  <?php endif; ?>
  <?php if ($pick !== null && $pick['pin']): ?><a class="fg" href="<?= $h($link(['who' => $pick['id']] + ($byPw ? [] : ['pw' => 1]))) ?>"><?= $byPw ? 'PIN ले खोल्ने · Use PIN' : 'पासवर्डले खोल्ने · Use password' ?></a><?php endif; ?>
  <?php if (!$drv && !$tiles && $door === '' && ($pick === null || $byPw)): ?><a class="fg" href="/admin/login.php?step=forgot">पासवर्ड बिर्सनुभयो? · Forgot password?</a><?php endif; ?>
  <?php if ($pick !== null): ?><form method="post" action="/admin/login.php" class="rm"><?= $csrf ?><input type="hidden" name="door" value="easy"><button name="eforget" value="<?= (int) $pick['id'] ?>">यो उपकरणबाट मेरो नाम हटाउने · Remove my name</button></form><?php endif; ?>
  <?php if ($people !== []): ?><ul class="ppl" aria-label="यो उपकरणका मान्छे · People on this device">
    <?php foreach ($people as $p): if ($pick !== null && $p['id'] === $pick['id']) { continue; } ?><li><a href="<?= $h($link(['who' => $p['id']])) ?>"><span class="av" aria-hidden="true"><?= $h($ini($p)) ?></span><span><?= $h($p['name']) ?><small><?= $h($roleOf($p)) ?></small></span></a>
      <form method="post" action="/admin/login.php"><?= $csrf ?><input type="hidden" name="door" value="easy"><button name="eforget" value="<?= (int) $p['id'] ?>" aria-label="<?= $h($p['name']) ?> हटाउने · Remove">×</button></form></li><?php endforeach; ?>
    <?php if ($pick !== null): ?><li><a href="<?= $h($link(['who' => 'new'])) ?>"><span class="av" aria-hidden="true">+</span><span>अर्को मान्छे · Someone else</span></a></li><?php endif; ?>
  </ul><?php endif; ?>
  <nav class="more" aria-label="अरू · More">
    <?php if ($drv): ?><a href="/admin/login.php">← स्टाफ लगइन · Staff</a><?php elseif ($pick !== null): ?><a href="/pos/">टिकट काउन्टर</a><a href="/admin/login.php?as=driver">चालक · Driver</a><?php else: ?><a href="/pos/">टिकट काउन्टर</a><?php if (!EasyLogin::pickOn()): ?><a href="/admin/login.php?step=c_code">PIN ले खोल्ने · Use PIN</a><?php endif; ?>
    <a href="/admin/login.php?as=driver">चालक · Driver</a><?php endif; ?>
    <a href="/downloads/<?= $drv ? 'S-Hari-Driver.apk' : 'S-Hari-Manage.apk' ?>" download>App डाउनलोड</a>
  </nav>
</main>
<script>
(function () {
  var g = function (i) { return document.getElementById(i); }, u = g('euser'), p = g('epass'), b = g('eshow'), K = 'shg_last_user', D = <?= $drv ? 'true' : 'false' ?>;
  function t() { var n = new Date(); g('clk').textContent = ('0' + n.getHours()).slice(-2) + ':' + ('0' + n.getMinutes()).slice(-2);
    try { g('day').textContent = n.toLocaleDateString('ne-NP-u-ca-gregory', { weekday: 'long', day: 'numeric', month: 'long' }); } catch (e) { g('day').textContent = n.toDateString(); } }
  t(); setInterval(t, 10000);
  /* the name last typed on this device is waiting; the password never is */
  var n = g('epin'), F = g('ef'), w = g('ewho');
  if (!F) return;   /* lp1: only buttons on this page */
  F.addEventListener('submit', function () { var x = F.querySelector('.go'); x.disabled = true; x.textContent = 'खोल्दैछ…'; });
  window.addEventListener('pageshow', function (e) { if (e.persisted) location.reload(); });
  if (n) {   /* a known PIN length opens by itself at the last digit */
    var L = +n.getAttribute('data-len'), sent = false; (w && !w.value ? w : n).focus();
    n.addEventListener('input', function () { n.value = n.value.replace(/\D/g, ''); if (L && n.value.length === L && !sent) { sent = true; F.requestSubmit ? F.requestSubmit() : F.submit(); } });
    return;
  }
  try { if (!D && !u.value) u.value = localStorage.getItem(K) || ''; } catch (e) {}
  (u.value ? p : u).focus();
  b.addEventListener('click', function () { var s = p.type === 'password'; p.type = s ? 'text' : 'password'; b.textContent = s ? 'लुकाउने' : 'देखाउने'; b.setAttribute('aria-pressed', s); p.focus(); });
  F.addEventListener('submit', function () { try { if (!D) localStorage.setItem(K, u.value.trim()); } catch (e) {} p.type = 'password'; });
})();
</script>
</body></html>
