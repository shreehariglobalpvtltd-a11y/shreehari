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

$h     = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$err   = '';
$mode  = (string) ($_POST['emode'] ?? ($_GET['as'] ?? ''));
$mode  = in_array($mode, EasyLogin::MODES, true) ? $mode : 'admin';   // 'admin' = any account: username, name, mobile or code
$user  = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $user = trim((string) ($_POST['euser'] ?? ''));
    if (!Security::verifyCsrf()) {
        $err = 'यो पेज धेरै बेर खुला थियो — फेरि प्रयास गर्नुहोस् · This page was open too long, please try again.';
    } else {
        $r = EasyLogin::attempt($mode, $user, (string) ($_POST['epass'] ?? ''));
        if (!empty($r['ok'])) {
            if ($mode !== 'driver' && Auth::admin() === null && Auth::deviceHold() !== null) {
                Response::redirect('admin/login.php?step=devices');   // the device-limit step (old door) - only when the office set a limit
            }
            if ($mode !== 'driver' && Auth::admin() === null && Auth::newDeviceHold()) {
                Response::redirect('admin/login.php?step=admin_otp');   // 30 Nov 2026 (otp1): new device - one WhatsApp code
            }
            $go = (string) $r['redirect'];
            if ($mode !== 'driver' && isset($safeNext) && $safeNext !== 'index.php') {
                $go = '/admin/' . $safeNext;   // a deep link still wins
            }
            header('Location: ' . $go, true, 303);
            exit;
        }
        $err = (string) ($r['error'] ?? 'मिलेन · Did not match.');
    }
}

$drv  = $mode === 'driver';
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
  <h1><?= $drv ? 'चालक लगइन · Driver sign in' : 'लगइन · Sign in' ?></h1>
  <?php if ($err !== ''): ?><p class="err" role="alert"><?= $h($err) ?></p><?php endif; ?>
  <form method="post" action="/admin/login.php" autocomplete="on" id="ef">
    <?= $csrf ?>
    <input type="hidden" name="door" value="easy">
    <input type="hidden" name="emode" value="<?= $h($mode) ?>">
    <?php if (isset($safeNext) && $safeNext !== 'index.php'): ?><input type="hidden" name="next" value="<?= $h($safeNext) ?>"><?php endif; ?>
    <label class="f"><span><?= $drv ? 'मोबाइल वा चालक नम्बर · Mobile or driver number' : 'युजरनेम वा मोबाइल · Username or mobile' ?></span>
      <input name="euser" id="euser" value="<?= $h($user) ?>" maxlength="60" required autocomplete="username" autocapitalize="none" spellcheck="false"></label>
    <label class="f"><span><?= $drv ? 'पासवर्ड वा PIN · Password or PIN' : 'पासवर्ड · Password' ?></span>
      <span class="pw"><input name="epass" id="epass" type="password" maxlength="120" required autocomplete="current-password"><button type="button" id="eshow" aria-pressed="false">देखाउने</button></span></label>
    <button class="go" type="submit">भित्र जाने · Sign in</button>
  </form>
  <?php if (!$drv): ?><a class="fg" href="/admin/login.php?step=forgot">पासवर्ड बिर्सनुभयो? · Forgot password?</a><?php endif; ?>
  <nav class="more" aria-label="अरू · More">
    <?php if ($drv): ?><a href="/admin/login.php">← स्टाफ लगइन · Staff</a><?php else: ?><a href="/admin/login.php?step=c_code">PIN ले खोल्ने · Use PIN</a>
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
  try { if (!D && !u.value) u.value = localStorage.getItem(K) || ''; } catch (e) {}
  (u.value ? p : u).focus();
  b.addEventListener('click', function () { var s = p.type === 'password'; p.type = s ? 'text' : 'password'; b.textContent = s ? 'लुकाउने' : 'देखाउने'; b.setAttribute('aria-pressed', s); p.focus(); });
  g('ef').addEventListener('submit', function () { try { if (!D) localStorage.setItem(K, u.value.trim()); } catch (e) {} p.type = 'password'; var x = document.querySelector('.go'); x.disabled = true; x.textContent = 'खोल्दैछ…'; });
  window.addEventListener('pageshow', function (e) { if (e.persisted) location.reload(); });
})();
</script>
</body></html>
