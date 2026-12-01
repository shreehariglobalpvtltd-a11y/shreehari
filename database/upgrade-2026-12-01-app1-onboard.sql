-- =====================================================================
--  upgrade-2026-12-01-app1-onboard.sql  (app1 A1, 1 Dec 2026)
--
--  Two switches, both shipped OFF:
--    onboard_on       first-open 3-step sheet in the customer app
--                     (language -> name + mobile -> ready), assets/js/25-onboard.js
--    lang_gu_pick_on  Gujarati in the header language picker (19-premium.js);
--                     gu has ~100 own keys, the rest falls back to English
--
--  is_public = 0 on purpose: Settings::publicSettings() sends each key to the
--  browser ONLY while it is on, so with both off the page is unchanged.
--  INSERT IGNORE: an owner's value is never overwritten. Idempotent.
--    mysql ... shari < database/upgrade-2026-12-01-app1-onboard.sql
-- =====================================================================

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('onboard_on',      '0', 'bool', 'general', 'First-open welcome sheet in the customer app (language, name + mobile, ready) - off = as before', 0),
  ('lang_gu_pick_on', '0', 'bool', 'general', 'Show Gujarati in the header language picker (missing Gujarati words show in English)', 0);
