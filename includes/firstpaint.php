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
            . '<style id="fpCrit">' . $crit . '</style>' . "\n"
            . '<script>' . str_replace('/*ATTRS*/', $head[2], self::LOADER) . '</script>';
        $jsBlock = '<noscript id="fpJs">' . implode("\n", $js[0]) . '</noscript><script>window.SHG_FP.js();</script>';
        $top = self::swap($top, $css[0], $cssBlock);
        $top = self::swap($top, $js[0], $jsBlock);
        return $top . substr($html, $end);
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

    private const LOADER = <<<'JS'
(function (W, D) {
  var R = D.documentElement, A = /*ATTRS*/, h = location.hash, g = function (k) { return R.getAttribute('data-' + k) || ''; };
  var txt = function (id) { return D.getElementById(id).textContent; }, crit = D.getElementById('fpCrit'), ok = false;
  var own = function (k) { return (localStorage.getItem('shg:' + k) || '').replace(/"/g, ''); };
  try {
    ok = (!h || h === '#' || h === '#/' || h === '#/home') && !/[?&](counter|fp)=/.test(location.search)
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
  R.classList.add('fp-wait');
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
  var tap = null, early = function (e) { var b = e.target && e.target.closest ? e.target.closest('button') : null; if (b && !b.disabled) { tap = b; e.preventDefault(); e.stopImmediatePropagation(); } };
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
      if (tap) setTimeout(function () { if (tap.isConnected && tap.getClientRects().length) tap.click(); }, 60);
    })();
  };
  /* 2. the stylesheets: fetched beside the page, switched on together, in their order */
  var links = [], left = 0, cssIn = false, dom = false, started = false, me = D.currentScript;
  var urls = function (s, re) { var o = [], m; while ((m = re.exec(s))) o.push(m[1]); return o; };
  var one = function () {
    if (--left) return;
    links.forEach(function (l) { l.media = 'all'; });
    if (crit.parentNode) crit.parentNode.removeChild(crit);
    R.classList.remove('fp-wait');
    cssIn = true; start();
  };
  urls(txt('fpCss'), /href="([^"]+)"/g).forEach(function (u) {
    var l = D.createElement('link'); l.rel = 'stylesheet'; l.media = 'print'; l.href = u; l.onload = l.onerror = function () { l.onload = l.onerror = null; one(); };
    try { l.fetchPriority = 'high'; } catch (e) {}
    links.push(l); left++;
  });
  var mark = D.createComment('fp'); me.parentNode.insertBefore(mark, me);
  var fetchCss = function () { if (!mark.parentNode) return; links.forEach(function (l) { mark.parentNode.insertBefore(l, mark); }); mark.parentNode.removeChild(mark); };
  /* 3. the scripts: after the DOM, the stylesheets and one drawn frame */
  var add = function () {
    if (started) return; started = true;
    var js = urls(txt('fpJs'), /src="([^"]+)"/g), n = js.length, f = D.createDocumentFragment();
    js.forEach(function (u) { var s = D.createElement('script'); s.async = false; s.src = u; s.onload = s.onerror = function () { if (!--n) finish(); }; f.appendChild(s); });
    D.head.appendChild(f);
  };
  var start = function () { if (!cssIn || !dom || started) return; requestAnimationFrame(function () { requestAnimationFrame(add); }); setTimeout(add, 400); };
  /* the page itself first: the stylesheets are asked for once it is read and its first frame is drawn */
  dAdd.call(D, 'DOMContentLoaded', function () { dom = true; requestAnimationFrame(function () { requestAnimationFrame(fetchCss); }); setTimeout(fetchCss, 400); });
  W.SHG_FP = { on: true, js: function () {} };
})(window, document);
JS;
}
