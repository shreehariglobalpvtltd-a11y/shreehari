# web1 - 25 Dec 2026: the customer home on a phone

On top of release-20261225-tix2. No database file. sw shg-v383, stamp 20261225b.

1. **Whole page squeezed by 16 px a side (live since adv1, 20 Dec).** The page put the class `ot-in` on `<html>` to say
   "the one-tap card has been drawn"; `.ot-in` is also the style of the card's text boxes (padding, border, radius).
   The flag is now `ot-shown`. At 360 px the card is 316 px wide instead of 284.
2. **The welcome sheet covered a form in use.** The form works after about 1 second, the sheet came at 3-7 seconds.
   A visitor who has touched the page or typed is left alone for this visit (`25-onboard.js`, `inUse()`).
   `document.activeElement` cannot be used for this: the page puts the cursor in the name box itself.
3. **320 px phones:** the menu button stayed half outside the bar; the bar's gap and padding are smaller there.

Rollback: release-20261225-tix2.
