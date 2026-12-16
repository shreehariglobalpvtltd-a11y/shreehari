# Upgrade 16 Dec 2026: Phase 2, part 4 (`release-20261216-p2d`)

Base: `release-20261215-p2c` `5fa0d152`. No migration. Asset stamp `20261216a`, sw `shg-v368`.

## Why

`first_paint_on` was switched on with p2c on 15 Dec 22:27 and off again on 16 Dec 22:18: the booking card jumped while the
page loaded (layout shift 0.8 - 1.7). The cause is older than p2c - the bus routine box (`#rtBox`) was fetched on its own and
pushed the card down whenever it arrived after the first frame - but the faster first frame turned "sometimes" into "always".
The test copy had no bus rotation, so neither it nor GitHub could show it. Both have one now (`tests/speed/home-switches.sql`).

## Change

1. The routine list comes with the page (`BusRoutine::publicList()`, `window.SHG_ROUTINE`); `api/routine.php` answers exactly
   as before and is asked only by a page kept from another day. **Active with the switch off too.**
2. With `first_paint_on`: the card that ends up on top (`#sjCust`) is drawn in the first frame, so the page starts in its
   final layout; on short phones the blessing bar the scripts take away is not shown first.
3. An early tap on that card is carried out even though the card has drawn itself again meanwhile.

## Rollback

`UPDATE settings SET svalue='0' WHERE skey='first_paint_on';` or re-deploy `release-20261215-p2c` with a new sw number.
