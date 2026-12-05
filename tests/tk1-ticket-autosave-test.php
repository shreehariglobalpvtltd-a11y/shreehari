<?php
/**
 * =====================================================================
 *  tk1-ticket-autosave-test.php — 5 Dec 2026 (owner: "ticket katne jo
 *  fast smooth, details auto identify and save, ticket animate bhayera
 *  generate, auto download hos; pura app lai version update di rahana
 *  paros - purano version na chalos").
 *
 *    A  the one-tap card: the ticket PNG saves itself after the sale
 *       (same-host keyed link, blob -> a[download]), a Download button,
 *       the on/off choice per device, switch onetap_autodl_on, the real
 *       ticket picture, the three step pills, Enter = next passenger
 *    B  a number the company knows shows "चिनिएको ग्राहक" on the desk
 *    C  build label: AppBuild::current() = sw.js VERSION; api/build.php
 *       answers it with no bootstrap; api/app-version.php (the native
 *       apps' APK versions) is untouched
 *    D  staff pages print window.SHG_BUILD + 44-appver.js (admin_footer,
 *       switch app_autoupdate_on); the watcher reloads only for a NEWER
 *       build, once per build, never over typed work / a ticket on screen
 *    E  the customer app asks for a new service worker every 4 minutes
 *       and when the net returns
 *
 *  Static checks + the watcher run in node's vm over a tiny DOM shim.
 *
 *    php -c <ini> tests/tk1-ticket-autosave-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);
$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

$js    = (string) file_get_contents($ROOT . '/assets/js/43-onetap.js');
$css   = (string) file_get_contents($ROOT . '/assets/css/onetap.css');
$av    = (string) file_get_contents($ROOT . '/assets/js/44-appver.js');
$card  = (string) file_get_contents($ROOT . '/admin/_onetap.php');
$guard = (string) file_get_contents($ROOT . '/admin/_guard.php');
$spa   = (string) file_get_contents($ROOT . '/assets/js/13-admin-routes.js');
$sw    = (string) file_get_contents($ROOT . '/sw.js');
$api   = (string) file_get_contents($ROOT . '/api/build.php');
$old   = (string) file_get_contents($ROOT . '/api/app-version.php');

section('A  the ticket saves itself');
check('saveTicket() fetches the keyed PNG on this host', str_contains($js, 'function saveTicket(auto)') && str_contains($js, 'sameHost(x.imageUrl)') && str_contains($js, "credentials: 'same-origin'"));
check('only a real PNG answer is saved', str_contains($js, "/^image\\/png/i.test(r.headers.get('content-type')"));
check('saved as SHG-Ticket-<PNR>.png through a[download]', str_contains($js, "'SHG-Ticket-' + String(x.pnr") && str_contains($js, 'download: file') && str_contains($js, 'a.click()'));
check('a ticket of an earlier passenger is never saved late', str_contains($js, 'if (s.res !== x) return;'));
check('auto-save waits for the print animation, and is cancelled by "next passenger"', str_contains($js, 'dlTmr = setTimeout(function () { saveTicket(true); }') && preg_match('/function again\(\) \{\s*clearTimeout\(dlTmr\);/', $js) === 1);
check('no ticket yet (pending payment) = no download', str_contains($js, 'var canDl = !!x.imageUrl;'));
check('a failed automatic save never navigates away; the button still can', str_contains($js, "if (auto) { setDl('fail'); return; }"));
check('Download button on the desk and on the customer card', substr_count($js, 'dlBtn,') === 2);
check('per-device on/off + server switch', str_contains($js, "C.autodl !== false && store('autodl') !== '0'") && str_contains($card, "Settings::getBool('onetap_autodl_on', true)"));
check('the real ticket picture is shown after the save', str_contains($js, "el.real.hidden = false") && str_contains($css, '.ot-real img'));
check('three step pills', str_contains($js, "'ot-steps'") && str_contains($css, '.ot-st.is-ok') && str_contains($css, '.ot-st.is-late'));
check('desk keyboard: focus lands on "next passenger"', str_contains($js, "el.again.focus({ preventScroll: true })"));
check('motion-off keeps the pills visible', str_contains($css, ":root[data-motion='reduced'] .ot-st{opacity:1}"));

section('B  recognised customer');
check('knownLine() reads the desk profile', str_contains($js, 'function knownLine(p)') && str_contains($js, '(s.data && s.data.profile) || (p && p.personal)'));
check('never on the customer card, only with a full number', str_contains($js, "if (C.cust || !k || !(+k.trips > 0) || digits(s.phone).length !== 10) return null;"));
check('styled', str_contains($css, '.ot-known{'));

section('C  build label');
require_once $ROOT . '/includes/appbuild.php';
$v = AppBuild::current();
check('AppBuild::current() = sw.js VERSION', preg_match('/^shg-v\d+$/', $v) === 1 && str_contains($sw, "var VERSION = '" . $v . "';"), $v);
check('api/build.php: no bootstrap, no-store, GET only', !str_contains($api, 'bootstrap.php') && !str_contains($api, '_init.php') && str_contains($api, 'no-store') && str_contains($api, '405'));
check('api/app-version.php (native apps) untouched', str_contains($old, 'final class AppVersions') && str_contains($old, "'driver' =>"));
$out = [];
$php = PHP_BINARY;
exec(escapeshellarg($php) . ' ' . escapeshellarg($ROOT . '/api/build.php'), $out);
$j = json_decode(implode('', $out), true);
check('api/build.php answers {ok:true, v}', is_array($j) && ($j['ok'] ?? false) === true && ($j['v'] ?? '') === $v, implode('', $out));

section('D  staff pages update themselves');
check('admin_footer prints SHG_BUILD + the watcher behind app_autoupdate_on', str_contains($guard, "Settings::getBool('app_autoupdate_on', true)") && str_contains($guard, 'window.SHG_BUILD=') && str_contains($guard, "admin_asset_url('assets/js/44-appver.js')"));
check('the watcher can never break a page (try / catch)', preg_match('/app_autoupdate_on.*?catch \(Throwable \$e\)/s', $guard) === 1);
check('asks api/build.php, never cached', str_contains($av, "'/api/build.php'") && str_contains($av, "cache: 'no-store'"));

$node = trim((string) @shell_exec('node -v 2>&1'));
if (preg_match('/^v\d+/', $node) !== 1) {
    check('node available for the watcher run', false, 'node not found');
} else {
    $harness = <<<'JS'
const fs = require('fs'), vm = require('vm');
const src = fs.readFileSync(process.argv[2], 'utf8');
function run(opts) {
  const timers = []; const listeners = {}; const store = {};
  const fields = opts.fields || [];
  const doc = {
    hidden: false, body: { appendChild(n) { doc._chip = n; } }, documentElement: {},
    addEventListener(n, f) { (listeners[n] = listeners[n] || []).push(f); },
    querySelectorAll(sel) { return sel.indexOf('input') === 0 ? fields : (opts.blockers || []); },
    createElement() { return { style: {}, setAttribute() {}, addEventListener(n, f) { this._click = f; } }; },
    getElementById() { return null; }
  };
  const win = {
    SHG_BUILD: opts.mine, document: doc, navigator: { onLine: true },
    sessionStorage: { getItem: k => (k in store ? store[k] : null), setItem: (k, v) => { store[k] = String(v); } },
    location: { href: 'http://x/admin/smartbook.php', hash: '', replaced: 0, replace() { this.replaced++; }, reload() { this.replaced++; } },
    addEventListener() {}, setInterval() { return 0; }, clearTimeout() {},
    setTimeout(f, ms) { timers.push({ f, ms }); return timers.length; },
    fetch() { win._asked = (win._asked || 0) + 1; return Promise.resolve({ ok: true, json: () => Promise.resolve({ ok: true, v: opts.server }) }); }
  };
  if (opts.went) store['shg:appver:went'] = opts.went;
  win.window = win;
  vm.runInNewContext(src, { window: win, document: doc, setTimeout: win.setTimeout, setInterval: win.setInterval, clearTimeout: win.clearTimeout, Date });
  return { win, doc, timers, listeners, store };
}
async function settle(r) {
  if (!r.win.shgAppVer) return;
  r.win.shgAppVer.check();
  await new Promise(x => setImmediate(x)); await new Promise(x => setImmediate(x));
  r.timers.filter(t => t.ms === 900).forEach(t => t.f());   // the reload timer
}
(async () => {
  const out = {};
  let r = run({ mine: 'shg-v354', server: 'shg-v355' }); await settle(r);
  out.newer = r.win.location.replaced === 1 && r.store['shg:appver:went'] === 'shg-v355';
  r = run({ mine: 'shg-v355', server: 'shg-v355' }); await settle(r);
  out.same = r.win.location.replaced === 0 && !r.doc._chip;
  r = run({ mine: 'shg-v355', server: 'shg-v354' }); await settle(r);
  out.older = r.win.location.replaced === 0;
  r = run({ mine: 'shg-v354', server: 'shg-v355', went: 'shg-v355' }); await settle(r);
  out.once = r.win.location.replaced === 0;
  const typed = { type: 'text', tagName: 'INPUT', value: 'Ram', hasAttribute: () => false, __av0: '' };
  r = run({ mine: 'shg-v354', server: 'shg-v355', fields: [typed] }); await settle(r);
  out.typed = r.win.location.replaced === 0 && !!r.doc._chip && /version/.test(r.doc._chip.textContent || '');
  r.doc._chip._click(); r.timers.filter(t => t.ms === 900).forEach(t => t.f());
  out.tap = r.win.location.replaced === 1;
  const filled = { type: 'text', tagName: 'INPUT', value: '2026-12-05', hasAttribute: () => false };
  r = run({ mine: 'shg-v354', server: 'shg-v355', fields: [filled] }); await settle(r);
  out.scriptFilled = r.win.location.replaced === 1;
  r = run({ mine: 'shg-v354', server: 'shg-v355', blockers: [{ getClientRects: () => [1] }] }); await settle(r);
  out.ticketOnScreen = r.win.location.replaced === 0 && !!r.doc._chip;
  r = run({ mine: 'shg-v354', server: 'shg-v355', blockers: [{ getClientRects: () => [] }] }); await settle(r);
  out.hiddenDialog = r.win.location.replaced === 1;
  r = run({ mine: '', server: 'shg-v355' });
  out.noLabel = !r.win.shgAppVer;
  console.log(JSON.stringify(out));
})();
JS;
    $tmp = sys_get_temp_dir() . '/tk1-appver-' . getmypid() . '.js';
    file_put_contents($tmp, $harness);
    $raw = (string) shell_exec('node ' . escapeshellarg($tmp) . ' ' . escapeshellarg($ROOT . '/assets/js/44-appver.js') . ' 2>&1');
    @unlink($tmp);
    $r = json_decode(trim($raw), true);
    if (!is_array($r)) { check('watcher harness ran', false, substr($raw, 0, 300)); $r = []; }
    check('a NEWER build reloads the page and remembers it', ($r['newer'] ?? false) === true);
    check('the same build: nothing happens', ($r['same'] ?? false) === true);
    check('an OLDER server build (rollback) never yanks the page', ($r['older'] ?? false) === true);
    check('one reload per build - no loop', ($r['once'] ?? false) === true);
    check('typed work: no reload, an orange chip instead', ($r['typed'] ?? false) === true);
    check('a tap on the chip updates now', ($r['tap'] ?? false) === true);
    check('a box a script filled (never touched) does not block', ($r['scriptFilled'] ?? false) === true);
    check('a ticket / dialog on the screen blocks', ($r['ticketOnScreen'] ?? false) === true);
    check('a dialog that sits hidden in the page does not', ($r['hiddenDialog'] ?? false) === true);
    check('no build label printed = the watcher stays off', ($r['noLabel'] ?? false) === true);
}

section('E  the customer app');
check('asks for a new service worker every 4 minutes while visible', str_contains($spa, 'setInterval(function () { if (!document.hidden) check(); }, 240000);'));
check('and when the net returns', str_contains($spa, "window.addEventListener('online', check);"));

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
