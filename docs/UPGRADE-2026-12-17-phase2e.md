# Phase 2 part 5 (p2e) - search, seat, pay and ticket pages

Base: release-20261216-p2d (74d3cab1). Stamp 20261216b, sw shg-v369. No migration, no new setting.

- Ticket, trip, My Bookings and terms links no longer draw the home page first (`#goWait` in app.template.html,
  removed by `showView()`; home returns after 15 s if the scripts do not arrive). `#view-status` and `#view-trip`
  keep one screen of height, so the footer does not move.
- The customer's "Choose my own seat" button (`#otMore`, 43-onetap.js) was created but hidden by the cp1 home's
  list of shown blocks. It is on the list now.
- The round call button no longer stands over "Book - Online" on the SmartBook form (05-router.js, fab-quiet).
- `tests/speed/flow.js` walks the real booking steps on a local copy and lists freezes and jumps (it books one unpaid
  test seat; it refuses any address that is not local). lighthouse.yml measures home, pay, ticket and My Bookings.

Rollback: deploy release-20261216-p2d's files again (deploy-prod.sh backup folder). Nothing in the database changes.
