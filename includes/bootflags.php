<?php
/**
 * includes/bootflags.php (26 Dec 2026, app1226, owner: "boot animation Nepal ko flag, India ko flag ni rakhera").
 *
 * The short opening scene for the two doors an app starts on that have no page shell: the staff sign-in
 * (admin/login.php, admin/_easy-door.php) and the driver page. India's flag from the left, Nepal's from the
 * right, the road between them, 0.7 s, once per session, only inside the installed app. Decoration only: it
 * is drawn hidden, a finger goes through it, and it needs no database (the driver page works offline).
 */
declare(strict_types=1);

if (!defined('SHG_APP')) { http_response_code(403); exit; }

require_once __DIR__ . '/brand.php';

final class BootFlags
{
    /** @param string $name shown under the flags  @param string $skipKey a localStorage key that means "work is running": no scene */
    public static function html(string $name, bool $dark = false, string $skipKey = ''): string
    {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
            return '';   // a wrong password comes back at once
        }
        try {
            $in = Brand::flagSvg('IN', 40, 'en', true);
            $np = Brand::flagSvg('NP', 52, 'en', true);
        } catch (Throwable $e) {
            return '';
        }
        $h  = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $bg = $dark ? '#08122A' : '#F3F6FC';
        $fg = $dark ? '#EEF1F8' : '#13244A';
        $rail = $dark ? 'rgba(238,241,248,.18)' : 'rgba(19,36,74,.14)';
        $key = json_encode($skipKey, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return <<<HTML
<div id="shgBf" aria-hidden="true"><div><span>{$in}<i><u></u></i>{$np}</span><b>{$h($name)}</b></div></div>
<style>#shgBf{display:none}
#shgBf.on{position:fixed;inset:0;z-index:2147483000;display:grid;place-items:center;background:{$bg};color:{$fg};pointer-events:none;animation:bfOut .2s .6s ease-in forwards}
#shgBf>div{text-align:center}#shgBf span{display:flex;align-items:center;justify-content:center;gap:12px;height:56px}
#shgBf svg{flex:none;animation:bfL .35s ease-out both}#shgBf svg:last-child{animation-name:bfR}
#shgBf i{display:block;width:84px;height:5px;border-radius:3px;overflow:hidden;background:{$rail}}
#shgBf u{display:block;height:100%;background:linear-gradient(90deg,#FF9933,#138808 46%,#003893 54%,#DC143C);transform-origin:0 50%;animation:bfW .4s .15s ease-out both}
#shgBf b{display:block;margin-top:14px;font:700 18px/1.2 system-ui,sans-serif;letter-spacing:.3px}
@keyframes bfL{from{opacity:0;transform:translateX(-34px)}}@keyframes bfR{from{opacity:0;transform:translateX(34px)}}@keyframes bfW{from{transform:scaleX(0)}}@keyframes bfOut{to{opacity:0;visibility:hidden}}
@media (prefers-reduced-motion:reduce){#shgBf svg,#shgBf u{animation:none}}@media print{#shgBf.on{display:none}}</style>
<script>(function(){var s=document.getElementById('shgBf'),k={$key};if(!s)return;try{
var app=(window.matchMedia&&matchMedia('(display-mode: standalone)').matches)||navigator.standalone===true||/[?&](app|twa)=1/.test(location.search)||document.referrer.indexOf('android-app://')===0;
if(app&&!sessionStorage.getItem('shg_staff_boot')&&!(k&&localStorage.getItem(k))){sessionStorage.setItem('shg_staff_boot','1');s.className='on';setTimeout(function(){if(s.parentNode)s.parentNode.removeChild(s);},900);return;}}catch(e){}
if(s.parentNode)s.parentNode.removeChild(s);})();</script>
HTML;
    }
}
