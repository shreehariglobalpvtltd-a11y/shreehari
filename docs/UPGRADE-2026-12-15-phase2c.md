# Upgrade 15 Dec 2026: Phase 2, part 3 (`release-20261215-p2c`)

Base: `release-20261215-p2b` `0f96d8f7`. No migration. Asset stamp `20261215c`, sw `shg-v367`.

## Change

1. **First screen first** (`includes/firstpaint.php`, `includes/critical-home.css`, a few lines in `index.php`). The home page
   carries the styles of its first screen; the 20 stylesheets and ~45 scripts load right after the first frame, in their old
   order. Switch **`first_paint_on`, default off**. The old page is sent for deep links (`#/...`), dark or own themes, the
   staff desk, and whenever a home stylesheet or the owner's default theme differs from what the copy was made from.
   A button tapped before the scripts are in is remembered and done when they are.
2. **Help buttons** (`27-smartbook.js`): on some loads the S Hari AI and WhatsApp buttons stayed hidden for the whole visit
   (the code used the first instead of the latest report from the browser). Not behind the switch.
3. Test only: `u9-X1-money` could not read about 1 PDF in 256.

## After changing any home stylesheet

`bash tests/speed/make-critical.sh <url of a running copy of this checkout>` and commit `includes/critical-home.css`.
If forgotten, nothing breaks: the old, slower loading is used and `p2-firstpaint-test` fails.

## Turn on / off

    INSERT INTO settings (skey,svalue,stype,sgroup,label,is_public)
    SELECT 'first_paint_on','1','bool','speed','Home page: draw the first screen first',0
    WHERE NOT EXISTS (SELECT 1 FROM settings WHERE skey='first_paint_on');
    UPDATE settings SET svalue='1' WHERE skey='first_paint_on';   -- '0' = off

## Rollback

Switch off (at once), or re-deploy `release-20261215-p2b` with a new service worker number.
