-- =====================================================================
--  upgrade-2026-12-01-app1-install-places.sql  (app1 A4, 1 Dec 2026)
--
--  Three switches, all shipped OFF (= every screen exactly as before):
--   1. install_guide_v2_on  - the iPhone / iPad Add-to-Home-Screen picture
--      guide in every iOS browser (Safari, Chrome 16.4+; Edge / Firefox /
--      in-app browsers get "Open in Safari" + copy link) and the desktop
--      footer card "फोनमा खोल्नुहोस्" with a QR of the site (17-pwa.js).
--   2. place_directions_on  - "बाटो देखाउ · Directions" (Google Maps driving
--      directions to the saved pin) on the home office / pickup cards.
--   3. ticket_bus_line_on   - "तपाईंको बस · Your bus: JAE-01 ..." with
--      WhatsApp + Call on the app ticket and ticket/view.php, when the trip's
--      bus is public (Admin -> Buses: show on website + bus phone).
--
--  index.php reads each with Settings::getBool(key, false), so a server
--  without this file behaves the same. Additive and safe to re-run.
-- =====================================================================

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('install_guide_v2_on', '0', 'bool', 'general', 'Install: iPhone Add-to-Home-Screen guide in every iOS browser + desktop "open on your phone" QR', 0),
  ('place_directions_on', '0', 'bool', 'general', 'Home office / pickup cards: "Directions" button (Google Maps to the saved pin)', 0),
  ('ticket_bus_line_on',  '0', 'bool', 'general', 'Ticket: "Your bus" line with the bus WhatsApp + Call (public buses only, Admin -> Buses)', 0);
