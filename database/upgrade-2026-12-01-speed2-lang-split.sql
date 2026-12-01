-- =====================================================================
--  speed2 (owner 1 Dec 2026: "speed") - one language per phone: the page
--  is sent 04-i18n.js with English and the phone's own language only; the
--  third language is fetched when somebody asks for it
--  (includes/assetpipe.php i18nUrl, assets/js/04-i18n.js shgLangLoad).
--    asset_lang_split_on 0 = every phone gets all three languages again
--  Safe to run twice.
-- =====================================================================
INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('asset_lang_split_on', '1', 'bool', 'speed', 'App speed: send each phone English and its own language only (the third language on demand)', 0);
