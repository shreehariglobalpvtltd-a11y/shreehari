# Upgrade 15 Dec 2026: Phase 2, part 1: home page speed (`release-20261215-p2`)

Base: `release-20261215-p1` `783aaef7`. No migration. No setting changes. Asset stamp `20261215a`, sw `shg-v365`.

## Why the home page froze

Lighthouse (mobile) on the live page: score 58-59, page blocked for 5.1-5.6 s. A trace showed that most of it was not
script but the browser redoing styles and layout while the page loads.

| Cause | Fix | Files |
|---|---|---|
| 28 `body:has(...)` / card `:has(...)` rules took 40% of selector-matching time. The `body:has()` ones were re-checked on every page change. | The screen rules were duplicates of `body.in-flow` and are gone. The panel rules use `body.ov-*`, set by a small observer. | `app.css`, `views.css`, `depth.css`, `05-router.js` |
| Reveal effects measured every block during load (a forced layout each time) | They use the position the IntersectionObserver already reports | `29-scrollfx.js`, `21-showcase.js`, `24-homeinfo.js` |
| The palette check and the one-tap focus forced a style / layout pass during load | Both run after the first paint | `03-accounts.js`, `43-onetap.js` |
| The flag scanner asked its skip rules for every element | Asked only for texts that hold a flag | `23-flags.js` |
| Office satellite photos: 1200x900 JPEG, 350-600 KB, shown 330 px (and 56 px) wide | WebP copies 640 / 160 px wide, made once in `uploads/locations/s/`; originals kept | `includes/imgsmall.php`, `includes/sitefacts.php` |

## Checks

- Screenshots at 360 px, 10 positions down the home page, both pages fully loaded: 0.0% of pixels differ.
- Floating buttons, bottom bar and install sheet with each panel open and closed, and on 5 screens: 18 states, 0 differences.
- `tests/p2-speed-test.php` keeps these rules from being undone by accident.
- CI setup: `session.gc_probability=0`. PHP's random session clean-up is not permitted on the GitHub machine and failed
  `mp1-chalani` at random (the unexplained Phase 0 failure).

## Not done yet in Phase 2

- The gate (Lighthouse mobile 90 or more on home, search, seat, pay, my-ticket) is not met.
- Scripts are about 496 KB (target 150 KB) and CSS about 213 KB (target 60 KB).
- The other four pages are not measured yet.

## How to test / rollback

`php tests/p2-speed-test.php`. On a phone: open the home page, scroll, open the menu, the AI panel and the contact sheet.

Rollback: re-deploy `release-20261215-p1` with a new service worker number. The small photo copies can stay.
