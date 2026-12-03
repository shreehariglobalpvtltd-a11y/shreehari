# Sajilo design system (rev 1, 2 Dec 2026)

The simple role homes (Agent, Quick Ticket, Admin, Driver, Customer) drawn from `window.SJ_HOME`
(shape: `docs/ui/SAJILO-CONTRACT.md`). Look: the owner's mockup `docs/ui/mockup-sajilo-2026-12-02.html`.

| file | what | budget (raw) |
|---|---|---|
| `assets/css/sajilo.css` | every style, scoped to `.sj` / `.sj-*` | <= 12 KB |
| `assets/js/41-sajilo.js` | `window.SHGSajilo` kit (+ customer home appended after the marker line) | kit <= 9 KB, file <= 15 KB |
| `assets/js/42-sajilo-staff.js` | agent / quick / admin / driver renderers | <= 15 KB |
| `docs/ui/tokens.json` | token map: `--sj-*` -> `--fx-*` -> ds.css -> hex | - |
| `tests/fx1-contrast-check.py` | contrast of every sajilo pair, 4 pages + driver | must pass |

## 1. Rules (every screen)

- Home = **max 4 big buttons** (`.sj-tiles`), bottom nav = **4 items** (`.sj-nav`), the 4th is "थप / More" (sheet).
- **One saffron CTA** (`.sj-cta`) per screen. Other buttons are `.sj-btn` (outline) or chips.
- Touch targets **>= 44px** (nav 60, CTA 56, seats 44, chips 44). Text **>= 14px** (body 16).
- **Nepali first**, English tech words kept (Wallet, SOS, GPS, Agent ID). Strings: `SHGSajilo.t(key)` or the server's `*_ne/_hi/_en` via `pick()`.
- **Cards, not tables** on phones. 360px wide, **no sideways scroll**. At >= 768px the column stays 480px and centres (nav too).
- **Second confirm** for delete / refund / SOS (`sos()` arms on tap 1, fires on tap 2 within 4 s).
- **One search box**: ticket no / mobile / Agent ID (`.sj-search`).
- **Red only for SOS / danger.** Warnings use orange text (`--sj-accent-text`), never red.
- **White text on saffron is 2.76:1** - saffron always carries `--sj-on-accent` (dark ink).
- Real data only: Surat / Gujarat <-> Rupaidiha, ₹ with `≈ NPR`, bus GJ-02-T-5580. Never type a phone number in JS/HTML (from JSON / FACTS).
- Server text is shown as text: `h()` has no `html` attribute and turns `javascript:` / `data:` hrefs into `#`.

## 2. Tokens

Defined on `.sj`; full map with dark / driver / AMOLED values in `docs/ui/tokens.json`.

| token | admin (fx1-tokens) | SPA (ds.css) | fallback | on-colour |
|---|---|---|---|---|
| `--sj-primary` | `--fx-primary` | `--royal` | #0054A8 | `--sj-on-primary` |
| `--sj-navy` | `--fx-navy` | `--navy` | #0C306C | `--sj-on-navy` (#FFF) |
| `--sj-royal` | (= `--fx-blue-600`) | | #0054A8 | `--sj-on-navy` |
| `--sj-accent` | `--fx-accent` | `--orange` | #F07C1F | `--sj-on-accent` (#16233C) |
| `--sj-accent-text` | `--fx-accent-text` | `--warm-ink` | #A84300 | (text on surface) |
| `--sj-success` | `--fx-success-solid` | `--success` | #11703F | `--sj-on-success` |
| `--sj-danger` | `--fx-danger-solid` | `--danger` | #B42525 | `--sj-on-danger` |
| `--sj-violet` (NEW) | - | - | #7A3FD1 / dark #B9A6F5 | `--sj-on-violet` #FFF / #0B1220 |
| `--sj-bg` `--sj-surface` `--sj-surface-2` | `--fx-bg` `--fx-surface` `--fx-surface-2` | `--page` `--surface` `--surface-sunken` | #F4F6FB #FFF #F8FAFD | `--sj-ink` |
| `--sj-ink` `--sj-muted` | `--fx-text` `--fx-muted` | `--ink` `--muted` | #16233C #5C6B85 | |
| `--sj-line` / `--sj-line-ctl` | `--fx-line-strong` / `--fx-line-control` | `--line-strong` / `--line-control` | #D5DCE8 / #7D8AA0 | decor / control border 3:1 |
| `--sj-booked(-ink)` `--sj-ladies(-ink,-line)` | - | `--seat-booked*` `--seat-ladies*` | see tokens.json | |
| `--sj-focus` `--sj-radius` `--sj-shadow` | | | primary / 16px / soft | |

Themes: light = `.sj`; dark = `:root[data-theme="dark"] .sj`; AMOLED = `:root[data-display="amoled"][data-theme="dark"] .sj`;
driver = `.sj.sj--dark` (always dark navy, any page theme). Add a pair to `SJ_PAIRS` in the contrast script for every new colour use.

## 3. Kit API (`window.SHGSajilo`, `assets/js/41-sajilo.js`)

ES5 IIFE, no network, defines itself once (a second copy does nothing), touches the page only through `mount()`, `sheet()`, `toast()`.

| function | returns | note |
|---|---|---|
| `h(tag, attrs, kids)` | Element | attrs: `class`, `text`, `on:{click:fn}`, `aria-*`, `data-*`, `style` (string), `href`, `type`, `disabled:true`...; `null`/`false` skipped; kids: array / string / Element / null |
| `t(key)` | string | kit strings, fallback lang -> ne -> en -> key. Keys: retry demo close more empty error seats_free today tomorrow date vs_yday view step free picked booked ladies sos sos_again call loading |
| `add({ne:{},hi:{},en:{}})` | - | merge more strings (42 / customer add theirs) |
| `lang()` | 'ne' / 'hi' / 'en' | SJ_HOME.lang, cookie `shg_lang`, `<html lang>`, default 'ne'; 'gu' -> 'en' |
| `pick(obj, 'label')` | string | `label_<lang>` / `label_ne` / `label_en` / `label` / '' |
| `money(n)` / `npr(n)` / `num(n)` | string | `₹18,450` (en-IN groups) / `≈ NPR 29,520` (`currency.npr_per_inr`, else `FACTS.npr`, else 1.6) / `1,23,456` |
| `tile(o)` | `a` / `button.sj-tile` | `{icon,label_*,sub_*,href | onClick, tone:'blue'|'saffron'|'green'|'violet', key}` |
| `cta(label, fn)` / `btn(label, fn)` | `button` | `.sj-cta` (saffron, once per screen) / `.sj-btn` (outline). Busy: add class `is-busy` + `disabled` |
| `nav(items, activeKey, onMore)` | `nav.sj-nav` | first 4 items; key `more` or href `#more` -> `onMore()`; active gets `is-on` + `aria-current` |
| `sheet(title, el)` | `{el, open(), close()}` | bottom sheet, `role=dialog aria-modal`, focus trap, Esc, backdrop click, focus returns |
| `toast(msg)` | - | `role=status`, 2.8 s |
| `skel(n)` / `empty(icon, text)` | Element | loading lines (`aria-busy`) / `.sj-empty` |
| `kpi(o)` | `div.sj-kpi` | `{label_*, value, format:'money'|'int'|'ratio', of, prev, note_*}`; prev -> `▲ +12% हिजोभन्दा` (`is-up/is-down/is-flat`) |
| `todoRow(o, i)` | `a/div.sj-todo__row` | `{text_*, sub_*, href, tone:'warn'|'info'}`, number bubble i+1 |
| `seatGrid(seats, cols, onChange)` | `{el, legend, picked()}` | seats `{no, state:'free'|'booked', ladies, price}`, `null` = aisle gap; buttons with `aria-pressed`; booked = disabled; `picked()` = the chosen seat objects (server prices, no fare logic here) |
| `steps(n, cur)` | `div.sj-steps` | cur is 1-based; screen-reader text "Step 2/3" |
| `sos({label, onFire, tel})` | `div` | tap 1 arms (`is-armed`, 4 s), tap 2 calls `onFire`; `tel` (from data) adds a call link |
| `register(role, fn)` | - | `fn(rootEl, data, kit)` |
| `mount(el, role, data)` | - | clears `el`, adds `sj`, sets `lang`, runs the renderer; a throw shows `.sj-empty` + retry (never a blank page) |
| `data` | object | last mounted data |

```js
var K = SHGSajilo;
K.register('agent', function (root, d, K) {
  var p = K.h('div', {'class': 'sj-page'});
  var tiles = K.h('div', {'class': 'sj-tiles'});
  (d.tiles || []).slice(0, 4).forEach(function (o, i) { o.tone = ['saffron', 'blue', 'green', 'violet'][i]; tiles.appendChild(K.tile(o)); });
  p.appendChild(tiles);
  root.appendChild(p);
  root.appendChild(K.nav(d.nav, 'home', function () { more.open(); }));
  var more = K.sheet(K.t('more'), K.h('div', null, '...'));
});
K.mount(document.getElementById('sjHome'), 'agent', window.SJ_HOME);
```

## 4. Components (class names)

| component | classes | kit |
|---|---|---|
| root | `.sj` (`.sj--dark` driver) | `mount` |
| page column | `.sj-page` (bottom padding for the nav) | - |
| greeting header | `.sj-head` > `.sj-head__hi` `.sj-head__name` `.sj-head__sub`, `.sj-avatar`; put it first inside `.sj-page` (bleeds to the edges) | - |
| wallet | `.sj-wallet` (a or div, inside the header) > `.sj-wallet__row` > `.sj-wallet__label` `.sj-wallet__big` | `money` `npr` |
| 4 tiles | `.sj-tiles` > `.sj-tile.sj-tile--blue|--saffron|--green|--violet` > `__ic __t __s` | `tile` |
| section title / card | `.sj-h`, `.sj-card` | - |
| bus row | `.sj-bus` > `.sj-bus__t` `.sj-bus__s` `.sj-bus__badge.is-open|is-filling|is-full` | - |
| chips | `.sj-chips` > `.sj-chip(.is-on or aria-pressed=true)` | - |
| buttons | `.sj-cta(.is-busy)`, `.sj-btn` | `cta` `btn` |
| bottom nav | `.sj-nav` > `.sj-nav__item(.is-on)` > `.sj-nav__ic` `.sj-nav__l` | `nav` |
| sheet / toast | `.sj-sheet(.is-open)` > `.sj-sheet__bg` `.sj-sheet__card`; `.sj-toast(.is-on)` | `sheet` `toast` |
| loading / empty | `.sj-skel`, `.sj-empty` > `.sj-empty__ic` | `skel` `empty` |
| KPIs | `.sj-kpis` > `.sj-kpi` > `__l __v __d(.is-up|is-down|is-flat)` | `kpi` |
| to-do | `.sj-todo` > `.sj-todo__row(.is-warn|is-info)` > `__n __t __s __go` | `todoRow` |
| search | `form.sj-search` > `input` + `button` | - |
| steps | `.sj-steps` > `.sj-step(.is-done|is-on)` | `steps` |
| route | `.sj-route` > `.sj-route__from` (small + b) `.sj-route__swap` `.sj-route__to` | - |
| seats | `.sj-seats` (style `--sj-cols:N`) > `.sj-seat.is-free|is-picked|is-booked|is-ladies|is-gap`, `.sj-legend` | `seatGrid` |
| field | `.sj-field` > `label` + `input/select/textarea` | - |
| driver strip | `.sj-strip` > `.sj-strip__gps(.is-ok|is-bad)` `.sj-strip__speed` `.sj-strip__next` | - |
| route progress | `.sj-progress` > `.sj-progress__bar` (style `--sj-p:.35`) + `.sj-progress__stop(.is-done)` | - |
| duty ring | `div.sj-ring(.is-on)[role=status]` (180px), status only | - |
| quick 4 | `.sj-quick4` > 4 buttons/links | - |
| SOS | `.sj-sos(.is-armed)` full width, 60px, red | `sos` |
| helpers | `.sj-row`, `.sj-muted`, `.sj-sr` | - |

Seat states: free = outlined (`--sj-line-ctl`), picked = saffron + dark ink, booked = grey + line-through + disabled, ladies = pink outline (ds `--seat-ladies*`).

## 5. Accessibility

- Contrast AA everywhere (`python tests/fx1-contrast-check.py`, 38 sajilo pairs on admin/SPA light+dark and the driver block).
- Focus: 3px `--sj-focus` ring on `:focus-visible`. Sheets trap focus and give it back.
- Icons/emoji are `aria-hidden`; the label is text. Seats say "A1 · महिला · खाली". Steps have screen-reader text.
- State is never colour-only: picked seats are `aria-pressed`, booked are line-through + disabled, active nav is bold + top bar + `aria-current`, KPI change has ▲/▼ + text.
- Inputs are 16px (no iOS zoom) and >= 52px tall.

## 6. Motion

- Only `transform` / `opacity`, 150-250 ms: press scale, sheet slide-up, toast fade, skeleton pulse, SOS armed pulse.
- No animation or transition inside `.sj` when `prefers-reduced-motion: reduce` or `html[data-motion="reduced"]`.
- No map tiles and no timers in the kit (GPS is the driver page's only battery cost).
