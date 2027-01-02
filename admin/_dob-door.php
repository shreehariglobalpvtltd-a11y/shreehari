<?php
/**
 * admin/_dob-door.php - choose who, choose the name, mobile and date of birth (li1, 2 Jan 2027). Included by admin/login.php
 * while login_dob_on = 1. The rule is includes/doblogin.php; the older ways in (PIN, password) stay one tap away.
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Forbidden'); }
require_once INCLUDE_PATH . '/doblogin.php';

$h    = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$in   = static fn(string $k): string => is_scalar($_POST[$k] ?? null) ? trim((string) $_POST[$k]) : '';
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$m    = $post ? $in('m') : (string) (is_scalar($_GET['m'] ?? ($_GET['portal'] ?? '')) ? ($_GET['m'] ?? ($_GET['portal'] ?? '')) : '');
$m    = in_array($m, DobLogin::MODES, true) ? $m : '';
$pid  = $post ? (int) $in('p') : (int) (is_scalar($_GET['p'] ?? 0) ? ($_GET['p'] ?? 0) : 0);
$err  = '';
if ($post) {
    if (!Security::verifyCsrf()) {
        $err = 'यो पेज धेरै बेर खुला थियो — फेरि प्रयास गर्नुहोस् · This page was open too long, please try again.';
    } else {
        $r = DobLogin::attempt($m, $pid, $in('mob'), DobLogin::date($_POST['dd'] ?? '', $_POST['mm'] ?? '', $_POST['yy'] ?? ''), $in('pin'));
        if (!empty($r['ok'])) {
            $go = (string) $r['redirect'];
            if (isset($safeNext) && $safeNext !== 'index.php' && Auth::admin() !== null) { $go = '/admin/' . $safeNext; }
            header('Location: ' . (str_starts_with($go, '/') ? $go : '/' . $go), true, 303);
            exit;
        }
        $err = (string) $r['error'];
    }
}
Security::rateLimit('dob_list', Security::clientIp(), 120, 300) || $m = '';
$people = $m !== '' ? DobLogin::people($m) : [];
$who    = array_values(array_filter($people, static fn(array $p): bool => $p['id'] === $pid))[0] ?? null;
$name   = ['admin' => ['👑', 'एडमिन', 'Admin'], 'counter' => ['🏢', 'काउन्टर', 'Counter'], 'agent' => ['🤝', 'एजेन्ट', 'Agent']];
$link   = static fn(array $q): string => '/admin/login.php' . (($q += isset($safeNext) && $safeNext !== 'index.php' ? ['next' => $safeNext] : []) ? '?' . http_build_query($q) : '');
header('Cache-Control: no-store');
?><!doctype html>
<html lang="ne"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex">
<title>लगइन · Sign in — S Hari Global</title>
<link rel="manifest" href="/admin/app-manifest.php"><meta name="theme-color" content="#0B1F4D">
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100dvh;font-family:Poppins,system-ui,"Noto Sans Devanagari",sans-serif;background:#0B1F4D;color:#fff;display:flex;justify-content:center;padding:max(20px,env(safe-area-inset-top)) 18px 32px}
main{width:100%;max-width:400px}
.top{text-align:center;margin:3vh 0 18px}.top img{width:64px;height:auto}
h1{font-size:22px;line-height:1.4;margin:0 0 16px;text-align:center}
.tl{display:grid;gap:12px}
.tl a{display:flex;align-items:center;gap:16px;min-height:72px;padding:10px 18px;border-radius:16px;background:#fff;color:#0b1f4d;text-decoration:none;font-size:20px;font-weight:700;line-height:1.25}
.tl.nm a{min-height:58px;font-size:17px}.tl i{font-style:normal;font-size:28px}.tl small{display:block;font-size:14px;font-weight:500;color:#3d5280}
.fd,.f input{width:100%;min-height:54px;border:1.5px solid #5b76ab;border-radius:14px;padding:0 14px;font-weight:600;font-size:19px;font-family:inherit;color:#fff;background:#101d3b}
.fd{margin:0 0 12px;font-size:16px;font-weight:400}::placeholder{color:#a9b9da}
.f{display:block;margin:0 0 16px;border:0;padding:0;min-width:0}.f>span,.f>legend{display:block;font-size:15px;font-weight:600;margin:0 0 6px;padding:0}
.d3{display:grid;grid-template-columns:1fr 1fr 1.5fr;gap:10px}.d3 input{text-align:center}
.me{display:flex;align-items:center;gap:14px;margin:0 0 18px;font-size:19px;font-weight:700;overflow-wrap:anywhere}.me small{display:block;font-size:14px;font-weight:400;color:#c9d6ef}
.av{flex:none;width:50px;height:50px;border-radius:50%;display:grid;place-items:center;background:#ffc94d;color:#0b1f4d;font-weight:800;font-size:22px}
.go{width:100%;min-height:58px;border:0;border-radius:14px;background:#ffc94d;color:#0b1f4d;font-family:inherit;font-weight:800;font-size:18px;cursor:pointer}.go:disabled{opacity:.7}
.b{display:flex;align-items:center;justify-content:center;min-height:50px;margin-top:12px;border-radius:14px;border:1.5px solid #5b76ab;color:#fff;font-weight:600;text-decoration:none}
.err{margin:0 0 14px;padding:12px 14px;border-radius:12px;background:#ffe3e3;color:#7d1414;font-size:15px;font-weight:600}
.nt{color:#c9d6ef;font-size:14px;line-height:1.5;text-align:center}
.more{margin-top:22px;display:flex;flex-wrap:wrap;justify-content:center;gap:4px 18px}.more a{color:#c9d6ef;font-size:14px;min-height:44px;display:inline-flex;align-items:center}
:focus-visible{outline:3px solid #8fb4ff;outline-offset:2px}
</style></head><body><main>
<div class="top"><img src="/assets/img/logo-mark-tm.webp" alt="S Hari Global" width="64" height="33"></div>
<h1><?= $m === '' ? 'को हुनुहुन्छ? · Who are you?' : ($who === null ? 'आफ्नो नाम छान्नुहोस् · Choose your name' : 'लगइन · Sign in') ?></h1>
<?php if ($err !== ''): ?><p class="err" role="alert"><?= $h($err) ?></p><?php endif; ?>
<?php if ($m === ''): ?>
<nav class="tl" aria-label="को हुनुहुन्छ? · Who are you?"><?php foreach ($name as $k => $n): ?><a href="<?= $h($link(['m' => $k])) ?>"><i aria-hidden="true"><?= $n[0] ?></i><span><?= $n[1] ?><small><?= $n[2] ?></small></span></a><?php endforeach; ?></nav>
<?php elseif ($who === null): ?>
<?php if (count($people) > 8): ?><input class="fd" id="q" type="search" placeholder="नाम खोज्नुहोस् · Search" aria-label="नाम खोज्नुहोस् · Search" autocomplete="off"><?php endif; ?>
<nav class="tl nm" aria-label="नाम · Names"><?php foreach ($people as $p): ?><a href="<?= $h($link(['m' => $m, 'p' => $p['id']])) ?>"><span><?= $h($p['name']) ?><?php if ($p['sub'] !== ''): ?><small><?= $h($p['sub']) ?></small><?php endif; ?></span></a><?php endforeach; ?></nav>
<p class="nt">नाम देखिएन? एडमिनले तपाईंको मोबाइल र जन्म मिति राखेपछि देखिन्छ। अहिले पुरानै तरिकाले खोल्नुहोस्। · Not in the list? Use the older way below.</p>
<a class="b" href="<?= $h($link([])) ?>">‹ फर्कने · Back</a>
<?php else: ?>
<div class="me"><span class="av" aria-hidden="true"><?= $h(mb_substr($who['name'], 0, 1)) ?></span><span><?= $h($who['name']) ?><small><?= $h($who['sub'] !== '' ? $who['sub'] : $name[$m][1] . ' · ' . $name[$m][2]) ?></small></span></div>
<form method="post" action="/admin/login.php" id="df"><?= Security::csrfField() ?>
<input type="hidden" name="door" value="dob"><input type="hidden" name="m" value="<?= $h($m) ?>"><input type="hidden" name="p" value="<?= (int) $who['id'] ?>">
<?php if (isset($safeNext) && $safeNext !== 'index.php'): ?><input type="hidden" name="next" value="<?= $h($safeNext) ?>"><?php endif; ?>
<label class="f"><span>मोबाइल नम्बर · Mobile number</span><input name="mob" type="tel" inputmode="numeric" maxlength="16" required autocomplete="off" autofocus></label>
<fieldset class="f"><legend>जन्म मिति (अंग्रेजी, AD) · Date of birth</legend><div class="d3">
<input name="dd" inputmode="numeric" pattern="\d{1,2}" maxlength="2" required autocomplete="off" placeholder="गते DD" aria-label="गते · Day"><input name="mm" inputmode="numeric" pattern="\d{1,2}" maxlength="2" required autocomplete="off" placeholder="महिना MM" aria-label="महिना · Month"><input name="yy" inputmode="numeric" pattern="\d{4}" maxlength="4" required autocomplete="off" placeholder="साल YYYY" aria-label="साल · Year"></div></fieldset>
<?php if ($who['pin']): ?><label class="f"><span>एडमिन PIN · Admin PIN</span><input name="pin" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="6" required autocomplete="off"></label><?php endif; ?>
<button class="go">भित्र जाने · Sign in</button></form>
<a class="b" href="<?= $h($link(['m' => $m])) ?>">‹ अर्को नाम · Another name</a>
<?php endif; ?>
<nav class="more" aria-label="अरू · More"><a href="/admin/login.php?old=1&amp;who=new">PIN वा पासवर्ड · PIN or password</a><a href="/admin/login.php?as=driver">चालक · Driver</a><a href="/pos/">टिकट काउन्टर · Ticket counter</a></nav>
</main><script>
(function () {
  var q = document.getElementById('q'), f = document.getElementById('df');
  if (q) q.addEventListener('input', function () { var v = q.value.trim().toLowerCase(); document.querySelectorAll('.nm a').forEach(function (a) { a.style.display = a.textContent.toLowerCase().indexOf(v) < 0 ? 'none' : ''; }); });
  if (!f) return;
  ['dd', 'mm'].forEach(function (n, i) { f[n].addEventListener('input', function () { if (/^\d\d$/.test(f[n].value)) f[['mm', 'yy'][i]].focus(); }); });
  f.addEventListener('submit', function () { f.querySelector('.go').disabled = true; });
  window.addEventListener('pageshow', function (e) { if (e.persisted) location.reload(); });
})();
</script></body></html>
