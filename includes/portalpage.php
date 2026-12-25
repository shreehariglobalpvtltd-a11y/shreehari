<?php
/**
 * includes/portalpage.php - the pages of the counter portals (25 Dec 2026). Rules: includes/portal.php.
 *
 *    /counter                     the counters (a browser that has used one goes straight to it)
 *    /counter?pick=1              always the list
 *    /counter/<slug>              mobile + password for that counter; /counter/agent = no counter
 *    /counter/app.webmanifest     ?c=<slug>: this counter as its own app (Windows, Android, iPhone)
 *
 * Built to open at once on an old counter PC: one HTML answer, styles and script inside, no web
 * font, no app bundle, one 12 KB logo. Works with JavaScript off.
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class CounterPortalPage
{
    public static function dispatch(string $path): never
    {
        if ($path === '/counter/app.webmanifest') {
            self::manifest((string) ($_GET['c'] ?? ''));
        }
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        if (!CounterPortal::on()) {
            Response::redirect('admin/login.php');   // the switch is off: the old door, never a dead link
        }

        $slug = strtolower(ltrim(substr($path, strlen('/counter')), '/'));
        $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        $desks = CounterPortal::desks();
        $keep  = self::keep();

        if ($slug !== '' && $slug !== CounterPortal::AGENT && !isset($desks[$slug])) {
            Response::redirect('counter?pick=1' . ($keep !== [] ? '&' . http_build_query($keep) : ''));
        }

        $me = Auth::admin();
        if ($me !== null && !$post && !isset($_GET['pick'])) {
            Response::redirect(ltrim(self::dest(CounterPortal::home((string) ($me['role'] ?? ''))), '/'));
        }
        if ($slug === '') {
            $last = CounterPortal::rememberedDoor();
            if ($last !== '' && !isset($_GET['pick'])) {
                Response::redirect('counter/' . $last . ($keep !== [] ? '?' . http_build_query($keep) : ''));
            }
            self::render('', $desks, ['me' => $me]);
        }

        $state = ['mobile' => '', 'error' => '', 'go' => '', 'me' => $me];
        if ($post) {
            $state['mobile'] = mb_substr(trim((string) ($_POST['mobile'] ?? '')), 0, 24);
            if (!Security::verifyCsrf()) {
                $state['error'] = 'यो पेज धेरै बेर खुला थियो — फेरि थिच्नुहोस् · This page was open too long: press the button again.';
            } else {
                $r = CounterPortal::attempt($slug, $state['mobile'], (string) ($_POST['password'] ?? ''));
                if (!empty($r['ok'])) {
                    CounterPortal::rememberDoor($slug);
                    unset($_SESSION['portal_office']);
                    $to = ($r['why'] ?? '') === 'held' ? (string) $r['redirect'] : self::dest((string) $r['redirect']);
                    Response::redirect(ltrim($to, '/'), 303);
                }
                $state['error'] = (string) ($r['error'] ?? 'मिलेन · Did not match.');
                $state['go']    = (string) ($r['go'] ?? '');
                $state['why']   = (string) ($r['why'] ?? '');
            }
        }
        self::render($slug, $desks, $state);
    }

    /** next / back, only in the forms admin/login.php accepts (never a URL from outside). */
    private static function keep(): array
    {
        $in   = static fn(string $k): string => (string) ($_POST[$k] ?? ($_GET[$k] ?? ''));
        $next = $in('next');
        $back = $in('back');
        return array_filter([
            'next' => preg_match('/^[A-Za-z0-9_\-]+\.php(\?[A-Za-z0-9_=&%.\-]*)?$/', $next) === 1 && !in_array($next, ['index.php', 'login.php', 'logout.php'], true) ? $next : '',
            'back' => in_array($back, ['me', 'team'], true) ? $back : '',
        ], 'strlen');
    }

    private static function dest(string $home): string
    {
        $k = self::keep();
        return isset($k['next']) ? '/admin/' . $k['next'] : (isset($k['back']) ? '/' . $k['back'] . '/' : $home);
    }

    /** This counter as an app: its own name in the Start menu / home screen, opening on its own door. */
    private static function manifest(string $slug): never
    {
        $d    = CounterPortal::desks()[$slug] ?? null;
        $slug = $d !== null ? $slug : ($slug === CounterPortal::AGENT ? $slug : '');
        $name = $d !== null ? $d['en'] . ' Counter' : ($slug === CounterPortal::AGENT ? 'S Hari Agent' : 'S Hari Counter');
        $url  = CounterPortal::url($slug);
        $icon = static fn(string $f, string $s, string $p): array => ['src' => '/assets/img/' . $f . '?v=20261112a', 'sizes' => $s, 'type' => 'image/png', 'purpose' => $p];
        header('Content-Type: application/manifest+json; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        echo json_encode([
            'id' => $url, 'name' => $name . ' · S Hari Global', 'short_name' => $name,
            'description' => 'Cut a ticket, scan a ticket and see the day at this counter.',
            'start_url' => $url . '?app=1', 'scope' => '/', 'display' => 'standalone', 'orientation' => 'any',
            'background_color' => '#0A1B42', 'theme_color' => '#0A1B42', 'lang' => 'ne', 'categories' => ['business'],
            'launch_handler' => ['client_mode' => 'navigate-existing'],
            'icons' => [$icon('mgmt-192.png', '192x192', 'any'), $icon('mgmt-512.png', '512x512', 'any'), $icon('mgmt-maskable-512.png', '512x512', 'maskable')],
            'shortcuts' => [
                ['name' => 'टिकट काट्ने · New ticket', 'short_name' => 'Ticket', 'url' => '/admin/smartbook.php'],
                ['name' => 'QR स्क्यान · Scan', 'short_name' => 'Scan', 'url' => '/admin/scan.php'],
                ['name' => 'आजका टिकट · Tickets', 'short_name' => 'Tickets', 'url' => '/admin/bookings.php'],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * @param array<string, array<string, string>> $desks
     * @param array<string, mixed>                 $s
     */
    private static function render(string $slug, array $desks, array $s): never
    {
        $h     = static fn($v): string => Security::e((string) ($v ?? ''));
        $d     = $desks[$slug] ?? null;
        $agent = $slug === CounterPortal::AGENT;
        $pick  = $slug === '';
        $keep  = self::keep();
        $qs    = $keep !== [] ? '?' . http_build_query($keep) : '';
        $code  = $d['code'] ?? ($agent ? 'AGT' : 'SHG');
        $ne    = $d['ne'] ?? ($agent ? 'एजेन्ट' : 'काउन्टर');
        $en    = $d['en'] ?? ($agent ? 'Agent' : 'Counter');
        $np    = ($d['country'] ?? 'IN') === 'NP';
        $me    = $s['me'] ?? null;
        $title = $pick ? 'काउन्टर लगइन · Counter sign in' : $ne . ' · ' . $en . ($agent ? '' : ' Counter');
        $tiles = '';
        foreach (str_split($code) as $c) {
            $tiles .= '<i>' . $h($c) . '</i>';
        }
        $office = '/admin/login.php?office=1' . (isset($keep['next']) ? '&next=' . rawurlencode($keep['next']) : '');
        $goUrl  = '';
        $goTxt  = '';
        if (($s['go'] ?? '') !== '') {
            [$goUrl, $goTxt] = $s['go'] === 'code' ? [$office . '&once=1' . (($s['why'] ?? '') === 'locked' ? '&classic=1' : ''), 'आज WhatsApp कोडबाट खोल्नुहोस् · Use the WhatsApp code today']
                : ($s['go'] === 'office' ? [$office, 'अफिसको ढोका खोल्नुहोस् · Open the office door']
                : [CounterPortal::url((string) $s['go']) . $qs, ($s['go'] === CounterPortal::AGENT ? 'एजेन्ट ढोकामा जानुहोस् · Go to the agent door'
                    : ($desks[$s['go']]['ne'] ?? '') . ' काउन्टरमा जानुहोस् · Go to ' . ($desks[$s['go']]['en'] ?? ''))]);
        }
        ?><!doctype html>
<html lang="ne"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex"><title><?= $h($title) ?> — S Hari Global</title>
<link rel="manifest" href="/counter/app.webmanifest?c=<?= $h($slug) ?>"><meta name="theme-color" content="#0A1B42">
<link rel="icon" type="image/png" href="/assets/img/favicon-32.png"><link rel="apple-touch-icon" href="/assets/img/mgmt-apple-180.png">
<style>
*{box-sizing:border-box}
:root{color-scheme:light;--navy:#0A1B42;--blue:#1F4FA3;--ink:#14213D;--mut:#55627D;--line:#D5DDEA;--paper:#F3F6FB;--org:#F07C1F}
html,body{margin:0;min-height:100%}
body{font:16px/1.45 Poppins,"Segoe UI","Nirmala UI","Noto Sans Devanagari",system-ui,sans-serif;color:var(--ink);background:var(--paper)}
a{color:var(--blue)}
.wrap{min-height:100vh;min-height:100dvh;display:grid;grid-template-columns:minmax(0,1fr);grid-template-areas:"head" "door" "list";align-content:start}
.head{grid-area:head;background:var(--navy);color:#fff;padding:max(16px,env(safe-area-inset-top)) 20px 20px}
.brand{display:flex;align-items:center;gap:10px;font-size:14px;color:#C6D2EA}
.brand img{width:56px;height:auto}
.brand b{display:block;color:#fff;font-size:15px}
.town{display:flex;align-items:center;gap:14px;margin-top:16px}
.flap{display:flex;gap:4px}
.flap i{position:relative;font:700 32px/52px "Segoe UI",system-ui,sans-serif;width:38px;text-align:center;border-radius:6px;background:#152C63;color:#FFD9A8;overflow:hidden}
.flap i::after{content:"";position:absolute;left:0;right:0;top:50%;height:1px;background:var(--navy)}
.town h1{margin:0;font-size:26px;line-height:1.2;font-weight:700}
.town p{margin:2px 0 0;font-size:14px;color:#C6D2EA}
.door{grid-area:door;padding:20px;width:100%;max-width:460px;margin:0 auto}
.door h2{font-size:18px;margin:0 0 14px}
.f{display:block;margin:0 0 14px}
.f>span{display:block;font-size:14px;font-weight:600;margin:0 0 6px}
.f input{width:100%;height:54px;border:1.5px solid #B9C5D9;border-radius:10px;padding:0 14px;font:inherit;font-size:19px;color:var(--ink);background:#fff}
.f input:focus{outline:3px solid rgba(31,79,163,.25);border-color:var(--blue)}
.pw{position:relative;display:block}.pw input{padding-right:96px}
.pw button{position:absolute;right:5px;top:5px;height:44px;min-width:84px;border:0;border-radius:8px;background:#E8EEF8;color:var(--blue);font:600 14px/1 inherit;font-family:inherit;cursor:pointer}
.go,.inst{display:block;width:100%;min-height:54px;border:0;border-radius:10px;font:inherit;font-weight:700;font-size:17px;cursor:pointer;text-align:center}
.go{background:var(--blue);color:#fff}.go:hover{background:#183F85}.go[disabled]{opacity:.65;cursor:default}
.inst{margin-top:12px;background:#fff;color:var(--ink);border:1.5px solid var(--org);font-size:15px}
.go:focus-visible,.inst:focus-visible,.pw button:focus-visible,a:focus-visible{outline:3px solid var(--org);outline-offset:2px}
.err{margin:0 0 14px;padding:12px 14px;border-left:4px solid #C0392B;background:#FCECEA;color:#7D1D14;border-radius:6px;font-size:15px}
.err a{display:inline-block;margin-top:8px;font-weight:700;color:#7D1D14}
.in{margin:0 0 14px;padding:12px 14px;border-radius:6px;background:#E6F4EC;color:#14532D;font-size:15px}
.in a{color:#14532D;font-weight:700;margin-right:14px}
.help{margin:14px 0 0;font-size:14px;color:var(--mut)}
.list{grid-area:list;padding:0 20px max(24px,env(safe-area-inset-bottom));width:100%;max-width:460px;margin:0 auto}
.list h2{font-size:14px;font-weight:600;color:var(--mut);margin:0 0 8px}
.rows{list-style:none;margin:0;padding:0;border-top:1px solid var(--line)}
.rows a{display:flex;align-items:center;gap:12px;min-height:52px;padding:6px 4px;border-bottom:1px solid var(--line);color:var(--ink);text-decoration:none}
.rows a:hover{background:#E9EFF9}
.rows b{font:700 14px/1 "Segoe UI",system-ui,sans-serif;width:44px;color:var(--blue)}
.rows span{flex:1;min-width:0;font-weight:600}.rows small{display:block;font-size:14px;font-weight:400;color:var(--mut)}
.rows em{font-style:normal;color:var(--mut)}
.pick .list{padding-top:20px}.pick .list h2{font-size:18px;color:var(--ink);font-weight:700}
.pick .rows a{min-height:68px}.pick .rows span{font-size:19px}
.foot{margin:16px 0 0;font-size:14px;display:flex;flex-wrap:wrap;gap:6px 18px}.foot a{display:inline-flex;align-items:center;min-height:44px}
[hidden]{display:none!important}
@media (min-width:860px){
 .wrap{grid-template-columns:minmax(0,1.05fr) minmax(0,1fr);grid-template-rows:auto 1fr;grid-template-areas:"head door" "list door"}
 .head{padding:40px 48px 24px}.town{margin-top:44px;gap:20px}.flap i{font-size:52px;line-height:84px;width:60px}
 .town h1{font-size:38px}.town p{font-size:16px}
 .door{align-self:center;padding:40px 48px}
 .in-door .list{background:var(--navy);max-width:none;margin-top:-1px;padding:9px 48px 32px}
 .in-door .list h2{color:#C6D2EA}.in-door .rows,.in-door .rows a{border-color:#22376D}.in-door .rows a{color:#fff}.in-door .rows a:hover{background:#13275A}
 .in-door .rows b{color:#FFD9A8}.in-door .rows small,.in-door .rows em{color:#AEBCD9}
 .in-door .foot a{color:#C6D2EA}
 .pick .wrap{grid-template-areas:"head list" "door list"}
 .pick .door{align-self:stretch;background:var(--navy);color:#fff;max-width:none;margin-top:-1px;padding:13px 48px 40px}.pick .door h2{font-size:22px}.pick .door .help{color:#C6D2EA;font-size:16px;max-width:34em}
 .pick .list{align-self:center;max-width:560px;padding:32px 48px}
}
@media (max-width:859px){.pick .door{padding-bottom:0}}
@media (prefers-reduced-motion:no-preference){.flap i{animation:fl .28s ease-out both}.flap i:nth-child(2){animation-delay:.05s}.flap i:nth-child(3){animation-delay:.1s}@keyframes fl{from{transform:rotateX(-80deg)}to{transform:none}}}
</style></head>
<body class="<?= $pick ? 'pick' : 'in-door' ?>"><div class="wrap">
<header class="head">
  <div class="brand"><img src="/assets/img/logo-mark-96h-tmw.webp" alt="" width="56" height="29"><div><b>S HARI GLOBAL PVT LTD</b>काउन्टर लगइन · Counter sign in</div></div>
  <div class="town"><div class="flap" aria-hidden="true"><?= $tiles ?></div>
    <div><h1><?= $h($ne) ?></h1><p><?= $pick ? 'आफ्नो काउन्टर छान्नुहोस् · Choose your counter' : $h($agent ? 'काउन्टर नभएका एजेन्ट · Agents with no counter' : $d['name']) ?></p></div></div>
</header>
<main class="door">
<?php if ($me !== null): ?>
  <p class="in"><?= $h($me['full_name'] ?? $me['username'] ?? '') ?> भित्रै हुनुहुन्छ · already signed in.<br><a href="<?= $h(CounterPortal::home((string) ($me['role'] ?? ''))) ?>">काममा फर्कनुहोस् · Go back</a><a href="/admin/logout.php">साइन आउट · Sign out</a></p>
<?php endif; ?>
<?php if ($pick): ?>
  <h2>कुन काउन्टरबाट टिकट काट्नुहुन्छ?</h2>
  <p class="help" style="margin-top:0">Which counter do you sell from? एक पटक छानेपछि यो कम्प्युटर / फोनले सम्झिन्छ · this device remembers it.</p>
<?php else: ?>
  <?php if (($s['error'] ?? '') !== ''): ?><div class="err" role="alert"><?= $h($s['error']) ?><?php if ($goUrl !== ''): ?><br><a href="<?= $h($goUrl) ?>"><?= $h($goTxt) ?> →</a><?php endif; ?></div><?php endif; ?>
  <form method="post" action="<?= $h(CounterPortal::url($slug)) ?>" id="f">
    <?= Security::csrfField() ?>
    <?php foreach ($keep as $k => $v): ?><input type="hidden" name="<?= $h($k) ?>" value="<?= $h($v) ?>"><?php endforeach; ?>
    <label class="f"><span>मोबाइल नम्बर · Mobile number</span>
      <input id="m" name="mobile" type="tel" inputmode="tel" autocomplete="username" required maxlength="24" placeholder="<?= $np ? '98XXXXXXXX' : '9XXXXXXXXX' ?>" value="<?= $h($s['mobile']) ?>"<?= $s['mobile'] === '' ? ' autofocus' : '' ?>></label>
    <label class="f" for="p"><span>पासवर्ड · Password</span>
      <span class="pw"><input id="p" name="password" type="password" autocomplete="current-password" autocapitalize="none" autocorrect="off" spellcheck="false" required maxlength="100"<?= $s['mobile'] !== '' ? ' autofocus' : '' ?>><button type="button" id="eye" hidden>देखाउनु</button></span></label>
    <button class="go" id="go" type="submit"><?= $agent ? 'भित्र जानुहोस् · Sign in' : 'काउन्टर खोल्नुहोस् · Open the counter' ?></button>
  </form>
  <button class="inst" id="inst" type="button" hidden>यो काउन्टरलाई app बनाएर राख्नुहोस् · Install as an app</button>
  <p class="help">पासवर्ड बिर्सनुभयो? अफिसलाई नयाँ राख्न भन्नुहोस् · Forgot it? The office sets a new one.</p>
<?php endif; ?>
</main>
<nav class="list" aria-label="Counters">
  <h2><?= $pick ? 'काउन्टर · Counters' : 'अर्को काउन्टर · Other counters' ?></h2>
  <ul class="rows">
  <?php foreach ($desks as $k => $o): if ($k === $slug) { continue; } ?>
    <li><a href="<?= $h(CounterPortal::url($k) . $qs) ?>"><b><?= $h($o['code']) ?></b><span><?= $h($o['ne']) ?><small><?= $h($o['en']) ?></small></span><em aria-hidden="true">→</em></a></li>
  <?php endforeach; if (!$agent): ?>
    <li><a href="<?= $h(CounterPortal::url(CounterPortal::AGENT) . $qs) ?>"><b>AGT</b><span>एजेन्ट<small>Agent · काउन्टर नभएको</small></span><em aria-hidden="true">→</em></a></li>
  <?php endif; ?>
  </ul>
  <p class="foot"><a href="<?= $h($office) ?>">अफिस / म्यानेजर · Office</a><a href="/driver/">चालक · Driver</a></p>
</nav>
</div>
<script>
(function(){
  var $=function(i){return document.getElementById(i)},m=$('m'),p=$('p'),eye=$('eye'),f=$('f'),go=$('go'),inst=$('inst'),K='shg_ctr_m_<?= $h($slug) ?>';
  // the number is remembered for the counter it opened; after a refusal only for this tab (the link to the right counter)
  try{if(m&&m.value)localStorage.removeItem(K);if(m&&!m.value){var v=sessionStorage.getItem('shg_ctr_try')||localStorage.getItem(K);if(v&&/^[+\d\s-]{10,20}$/.test(v)){m.value=v;p.focus();}}}catch(e){}
  if(eye){eye.hidden=false;eye.onclick=function(){var s=p.type==='password';p.type=s?'text':'password';eye.textContent=s?'लुकाउनु':'देखाउनु';p.focus();};}
  if(f)f.addEventListener('submit',function(){try{localStorage.setItem(K,m.value.trim());sessionStorage.setItem('shg_ctr_try',m.value.trim());}catch(e){}p.type='password';go.disabled=true;go.textContent='खुल्दैछ… · Opening…';});
  addEventListener('pageshow',function(e){if(e.persisted)location.reload();});
  var ask=null;
  addEventListener('beforeinstallprompt',function(e){e.preventDefault();ask=e;if(inst)inst.hidden=false;});
  addEventListener('appinstalled',function(){if(inst)inst.hidden=true;});
  if(inst)inst.onclick=function(){if(ask){ask.prompt();ask=null;inst.hidden=true;}};
  try{if('serviceWorker' in navigator)addEventListener('load',function(){navigator.serviceWorker.register('/sw.js',{scope:'/'}).catch(function(){});});}catch(e){}
})();
</script>
</body></html>
<?php
        exit;
    }
}
