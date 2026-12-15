# Upgrade 15 Dec 2026: Phase 2, part 2 (`release-20261215-p2b`)

Base: `release-20261215-p2` `404cd407`. No migration, no setting changes. Asset stamp `20261215b`, sw `shg-v366`.

## Change

`assets/css/liquid.css` only (plus the stamp): the four-part home's cards below the booking card (offices, agents, guide,
luggage, live tracking) are laid out when you scroll near them. The closed provider form on the page is not laid out at all.

## Neutral measurement

The office PC exaggerates the freeze several times over, so speed is now judged on GitHub's Linux machine with
Android's Noto fonts and the switches the live page has on: push to a `speed-*` branch (`.github/workflows/lighthouse.yml`,
`tests/speed/`). Medians of 7 alternating runs, mobile:

| Home page | Score | Blocking time | Style + layout |
|---|---|---|---|
| before Phase 2 (`783aaef7`) | 59 | 631 ms | 1779 ms |
| part 1, live (`404cd407`) | 65 | 382 ms | 1030 ms |
| part 2 (this) | 69 | 287 ms | 980 ms |

LCP reads about 5.3 s there for all three, because that test server speaks HTTP/1.1 and the page has some 20 stylesheets.
It is the next thing to fix: CSS (213 KB, all render-blocking) and scripts (537 KB).

`look-*` branches run `tests/speed/live-look.js`: what a fresh Chrome elsewhere gets from the live page (15 Dec: 87 requests,
none failed, first paint 1.7 s).

## Checks

11 screens at 360 px against the live version: same layout; some text lines sit one pixel higher or lower (rounding).

## Rollback

Re-deploy `release-20261215-p2` with a new service worker number.
