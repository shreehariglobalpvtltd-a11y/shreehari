<?php
/**
 * includes/firstpaint.php - p2c (16 Dec 2026, Phase 2): the home page shows its first screen before the 20 stylesheets
 * and ~45 scripts are in.
 *
 * A phone could paint nothing until every stylesheet had arrived, and the scripts shared the same slow line. Now the
 * page carries the styles of its first screen (includes/critical-home.css, made by tests/speed/critical-css.js); the
 * same stylesheets load beside it and are switched on together, in their old order; then the same scripts run in their
 * old order. When that is done the document is the one it always was:
 *   - the copied rules sit BEFORE the stylesheets they were copied from and are removed when those are on;
 *   - scripts see the old sequence: DOM complete, stylesheets in, then each script, then DOMContentLoaded, then load
 *     (listeners added meanwhile are held back and run at that point).
 *
 * tk2 (17 Dec 2026): a link to My Bookings or to a ticket goes the same way; there the first screen is what shgGoDraw()
 * (app.template.html) draws from the phone's own copy.
 *
 * The old way is used, decided in the page before anything is drawn, for: a link into another screen (#/...), a dark or
 * own colour theme, the counter desk. And by the server: switch first_paint_on off (the default), or any home stylesheet
 * changed since the copy was made (signature below) - a stale copy is never sent.
 */
declare(strict_types=1);

final class FirstPaint
{
    private const CSS_RE = '~<link rel="stylesheet" href="(/assets/(?:css|m)/[A-Za-z0-9_\-.]+\.css\?v=[A-Za-z0-9]+)">~';
    private const JS_RE  = '~<script (?:defer src="(/assets/(?:js|m)/[A-Za-z0-9_\-.]+\.js\?v=[A-Za-z0-9]+)"|src="(/assets/(?:js|m)/[A-Za-z0-9_\-.]+\.js\?v=[A-Za-z0-9]+)" defer)></script>~';

    public static function file(): string
    {
        return __DIR__ . '/critical-home.css';
    }

    /** One value for the home stylesheets named in $html (source names, in order) and their content. */
    public static function signature(string $html): string
    {
        if (!preg_match_all(self::CSS_RE, $html, $m)) {
            return '';
        }
        $h = hash_init('md5');
        foreach ($m[1] as $u) {
            $name = (string) preg_replace('~^[0-9a-f]{10}-~', '', basename((string) strtok($u, '?')));
            $src  = @file_get_contents(dirname(__DIR__) . '/assets/css/' . $name);
            if ($src === false) {
                return '';
            }
            /* line ends and the deploy stamp inside url() are not a change of style */
            hash_update($h, $name . "\n" . preg_replace('~\?v=\d{8}[a-z]{1,2}~', '', str_replace("\r", '', $src)));
        }
        return hash_final($h);
    }

    /**
     * The finished page (after AssetPipe) -> the same page, first screen first. Anything unexpected: unchanged.
     * $palette / $ui = the owner's default look (settings app_theme_palette, app_ui_style).
     */
    public static function apply(string $html, string $palette, string $ui): string
    {
        $crit = @file_get_contents(self::file());
        if ($crit === false || !preg_match('~^/\*.*? sig:([0-9a-f]{32}) attrs:(\{[^}]*\}) \*/\r?\n~', $crit, $head)) {
            return $html;
        }
        $look = json_decode($head[2], true);
        $ui   = in_array($ui, ['classic', 'glass'], true) ? $ui : 'pixel';
        if (!is_array($look) || ($look['palette'] ?? '') !== $palette || ($look['ui'] ?? '') !== $ui) {
            return $html;
        }
        $end = stripos($html, '</head>');
        if ($end === false || self::signature($html) !== $head[1]) {
            return $html;
        }
        $top = substr($html, 0, $end);
        if (!preg_match_all(self::CSS_RE, $top, $css) || !preg_match_all(self::JS_RE, $top, $js) || count($css[0]) < 5 || count($js[0]) < 5) {
            return $html;
        }
        $crit = trim(substr($crit, strlen($head[0])));
        if (stripos($crit, '</style') !== false) {
            return $html;
        }
        /* the original tags stay in the page, readable for a browser without scripts and for sw.js storeShell() */
        $cssBlock = '<noscript id="fpCss">' . implode("\n", $css[0]) . '</noscript>' . "\n"
            /* on a short phone the booking script takes the blessing bar and the ribbon away (smartbook.css); not shown first, so
               nothing moves up later. The class goes when the scripts are in: without SmartBook the bar is back. */
            . '<style>@media (max-width:859px) and (max-height:780px){html.fp-top .divine-bar,html.fp-top #offerRibbon{display:none !important}}</style>'
            . '<style id="fpCrit">' . $crit . '</style>' . "\n"
            . '<script>' . str_replace('/*ATTRS*/', $head[2], self::LOADER) . '</script>';
        $jsBlock = '<noscript id="fpJs">' . implode("\n", $js[0]) . '</noscript><script>window.SHG_FP.js();</script>';
        /* the card that ends up on top of the home page (#sjCust) is drawn by one small script that needs only SHG_BOOT:
           it runs right where the card stands, so the first frame already has the final order of the page */
        $rest = substr($html, $end);
        $spot = '<div id="sjCust" class="sj" hidden></div>';
        $src  = @file_get_contents(dirname(__DIR__) . '/assets/js/41-sajilo.js');
        if (substr_count($rest, $spot) === 1 && is_string($src) && stripos($src, '</script') === false && preg_match('~41-sajilo\.js~', implode('', $js[0]))) {
            $min  = class_exists('AssetPipe') ? AssetPipe::minifyJs($src) : null;
            $rest = str_replace($spot, $spot . '<script>if (window.SHG_FP && SHG_FP.on && !SHG_FP.deep) { SHG_FP.early = 1;' . "\n" . self::CARD_BEFORE . "\n" . ($min ?? $src) . "\n" . self::CARD_AFTER . "\n" . '}</script>', $rest);
        }
        $top = self::swap($top, $css[0], $cssBlock);
        $top = self::swap($top, $js[0], $jsBlock);
        return $top . $rest;
    }

    /** @param list<string> $tags */
    private static function swap(string $html, array $tags, string $block): string
    {
        $html = substr_replace($html, "\x01FP\x01", (int) strpos($html, $tags[0]), strlen($tags[0]));
        foreach (array_slice($tags, 1) as $t) {
            $p = strpos($html, $t);
            if ($p !== false) {
                $html = substr_replace($html, '', $p, strlen($t));
            }
        }
        return str_replace("\x01FP\x01", $block, $html);
    }

    /**
     * 41-sajilo.js is sent as it is. What it asks other scripts for, and they are not in yet, stands in here: the two
     * routes (from the routine in the page) and, behind it, the words of the one-tap steps. 02-config.js and
     * 43-onetap.js put the real ones in the same names later, and finish() draws the card once more.
     */
    private const CARD_BEFORE = <<<'JS'
window.seedRoutes = function () {
  var a = (window.SHG_ROUTINE && SHG_ROUTINE.departures) || [], o = [], s = {}, i, id;
  for (i = 0; i < a.length; i++) { id = a[i].toNepal ? 'r2' : 'r7'; if (a[i].depTime && !s[id]) { s[id] = 1; o.push({ id: id, from: a[i].from, to: a[i].to, depTime: a[i].depTime }); } }
  return o;
};
JS;
    private const CARD_AFTER = <<<'JS'
if (window.SHGSajilo && window.shgSjCust && !/^(false|0)$/.test(((window.SHG_BOOT || {}).settings || {}).onetap_cust_on)) {
  window.shgOneTapLand = function () { return false; };
  SHGSajilo.add({
    ne: { c_o1: 'नाम · Name', c_o2: 'मोबाइल · Mobile', c_o3: '⚡ एक ट्याप · One tap' },
    hi: { c_o1: 'नाम · Name', c_o2: 'मोबाइल · Mobile', c_o3: '⚡ एक टैप · One tap' },
    en: { c_o1: 'Name', c_o2: 'Mobile', c_o3: '⚡ One tap' }
  });
  shgSjCust();
}
JS;

    private const LOADER = <<<'JS'
(function (W, D) {
  var R = D.documentElement, A = /*ATTRS*/, h = location.hash, deep = /^#\/(ticket\/[A-Za-z0-9-]+|my(\?.*)?|track)$/.test(h), g = function (k) { return R.getAttribute('data-' + k) || ''; };
  var txt = function (id) { return D.getElementById(id).textContent; }, crit = D.getElementById('fpCrit'), ok = false;
  var own = function (k) { return (localStorage.getItem('shg:' + k) || '').replace(/"/g, ''); };
  try {
    ok = (!h || h === '#' || h === '#/' || h === '#/home' || deep) && !/[?&](counter|fp)=/.test(location.search)
      /* the owner's default look is stamped further down (index.php); apply() has checked it is the one copied here */
      && (!own('palette') || own('palette') === A.palette) && (!own('ui') || own('ui') === A.ui) && g('display') === A.display && (g('theme') || 'light') === (A.theme || 'light')
      && !!(W.CSS && CSS.supports && CSS.supports('selector(:is(a))')) && !!W.requestAnimationFrame;
  } catch (e) { ok = false; }
  if (!ok) {                                        /* exactly the old page */
    crit.parentNode.removeChild(crit);
    D.write(txt('fpCss'));
    W.SHG_FP = { on: false, js: function () { D.write(txt('fpJs')); } };
    return;
  }
  R.classList.add('fp-wait'); if (!deep) R.classList.add('fp-top');
  var FP = W.SHG_FP = { on: true, deep: deep, wait: true, js: function () {} };
  /* 1. what scripts see: DOMContentLoaded / load come after the last of them, as with defer */
  var done = false, qd = [], ql = [], rs = Object.getOwnPropertyDescriptor(Document.prototype, 'readyState').get, st = function () { return rs.call(D); };
  var dAdd = D.addEventListener, wAdd = W.addEventListener;
  D.addEventListener = function (t, f) { if (!done && t === 'DOMContentLoaded') { qd.push([D, f]); return; } return dAdd.apply(D, arguments); };
  W.addEventListener = function (t, f) {
    if (!done && t === 'DOMContentLoaded') { qd.push([W, f]); return; }
    if (!done && t === 'load') { ql.push([W, f, arguments[2]]); return; }
    return wAdd.apply(W, arguments);
  };
  Object.defineProperty(D, 'readyState', { configurable: true, get: function () { var s = st(); return !done && s === 'complete' ? 'interactive' : s; } });
  var run = function (x, n) { try { var e = new Event(n); if (typeof x[1] === 'function') x[1].call(x[0], e); else if (x[1]) x[1].handleEvent(e); } catch (er) { setTimeout(function () { throw er; }); } };
  /* a button tapped while the page is drawn but its scripts are not in yet: the last tap is kept and done at the end */
  var tap = null, at = -1, card = function () { return [].slice.call(D.querySelectorAll('#sjCust button')); };   /* the top card draws itself again: its button is found by its place */
  var early = function (e) { var b = e.target && e.target.closest ? e.target.closest('button') : null; if (b && !b.disabled) { tap = b; at = card().indexOf(b); e.preventDefault(); e.stopImmediatePropagation(); } };
  wAdd.call(W, 'click', early, true);
  /* each listener in a task of its own, in order, so the phone can answer a touch between two of them */
  var finish = function () {
    var dq = qd.slice(), i = 0;
    try { if (W.shgAccent) W.shgAccent.apply(); } catch (e) {}
    (function next() {
      if (i < dq.length) { run(dq[i++], 'DOMContentLoaded'); setTimeout(next, 0); return; }
      done = true;
      W.removeEventListener('click', early, true);
      delete D.addEventListener; delete W.addEventListener; delete D.readyState;
      var lq = ql.slice(), k = 0, over = st() === 'complete';
      if (!over) lq.forEach(function (x) { wAdd.call(W, 'load', x[1], x[2]); });
      else (function more() { if (k < lq.length) { run(lq[k++], 'load'); setTimeout(more, 0); } })();
      FP.wait = false; R.classList.remove('fp-top');
      try { if (FP.early && W.shgSjCust) W.shgSjCust(); } catch (e) {}
      if (tap) setTimeout(function () { var b = tap.isConnected ? tap : at >= 0 ? card()[at] : null; if (b && b.getClientRects().length) b.click(); }, 60);
    })();
  };
  /* 2. the stylesheets: fetched beside the page, switched on together, in their order */
  var links = [], left = 0, lost = false, cssIn = false, dom = false, started = false, me = D.currentScript;
  var urls = function (s, re) { var o = [], m; while ((m = re.exec(s))) o.push(m[1]); return o; };
  var go = function () {
    if (cssIn) return;
    links.forEach(function (l) { l.media = 'all'; });
    if (!lost && crit.parentNode) crit.parentNode.removeChild(crit);   /* a stylesheet that never came: the copy keeps the page in shape */
    R.classList.remove('fp-wait');
    cssIn = true; start();
  };
  var one = function () { if (!--left) go(); };
  var mk = function (u, i) {
    var l = D.createElement('link'); l.rel = 'stylesheet'; l.media = cssIn ? 'all' : 'print'; l.href = u;
    l.onload = function () { l.onload = l.onerror = null; one(); };
    l.onerror = function () {
      l.onload = l.onerror = null;
      if (tries[i]++) { lost = true; one(); return; }
      setTimeout(function () { var n = mk(u, i); if (l.parentNode) l.parentNode.replaceChild(n, l); links[i] = n; }, 400);   /* a weak line: asked for once more, as a new element in the same place */
    };
    try { l.fetchPriority = 'high'; } catch (e) {}
    return l;
  };
  var scripts = function () { return urls(txt('fpJs'), /src="([^"]+)"/g).filter(function (u) { return !(FP.early && u.indexOf('41-sajilo.js') > 0); }); };
  var tries = [];
  urls(txt('fpCss'), /href="([^"]+)"/g).forEach(function (u, i) { tries[i] = 0; links.push(mk(u, i)); left++; });
  var mark = D.createComment('fp'); me.parentNode.insertBefore(mark, me);
  var fetchCss = function () { if (!mark.parentNode) return; links.forEach(function (l) { mark.parentNode.insertBefore(l, mark); }); mark.parentNode.removeChild(mark);
    /* pro1: the scripts are fetched beside the stylesheets (they still run after them, in order): a slow phone used to wait for one, then ask for the other */
    scripts().forEach(function (u) { var l = D.createElement('link'); l.rel = 'preload'; l.as = 'script'; l.href = u; try { l.fetchPriority = 'low'; } catch (e) {} D.head.appendChild(l); });
    setTimeout(function () { if (!cssIn) { lost = true; go(); } }, 20000); };   /* one that hangs does not hold the page back */
  /* 3. the scripts: after the DOM, the stylesheets and one drawn frame */
  var add = function () {
    if (started) return; started = true;
    var js = scripts(), n = js.length, f = D.createDocumentFragment();
    js.forEach(function (u) { var s = D.createElement('script'); s.async = false; s.src = u; s.onload = s.onerror = function () { if (!--n) finish(); }; f.appendChild(s); });
    D.head.appendChild(f);
  };
  var start = function () { if (!cssIn || !dom || started) return; requestAnimationFrame(function () { requestAnimationFrame(add); }); setTimeout(add, 400); };
  /* the page itself first: the stylesheets are asked for once it is read and its first frame is drawn */
  dAdd.call(D, 'DOMContentLoaded', function () { dom = true; requestAnimationFrame(function () { requestAnimationFrame(fetchCss); }); setTimeout(fetchCss, 400); });
})(window, document);
JS;
}
