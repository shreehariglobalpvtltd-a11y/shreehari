-- =====================================================================
-- 30 Nov 2026 (journey1, owner): "बुढापाका र पढ्न नजान्ने यात्रुले पनि
-- बुझ्ने सजिलो यात्रा स्क्रिन; परिवारलाई लाइभ लोकेसन; आवाजसहित सूचना".
--
-- track.php?pnr&k[&simple=1] gets a "सजिलो यात्रा · Simple journey" mode
-- (assets/js/track-simple.js + assets/css/track-simple.css): a big status
-- line, a CSS road scene with the bus moving by the REAL progress, big
-- timeline with pictures, next halt card, border step cards, Speak /
-- Family / Office buttons and "turn on alerts with sound".
--
-- Settings (INSERT IGNORE, an owner's value is never overwritten):
--   track_simple_on       1   the Simple / Details toggle on track.php (0 = the page exactly as before)
--   track_simple_pics_on  1   pictures on the simple timeline + border cards (uploaded photo,
--                             else the saved satellite view, always labelled; needs
--                             home_office_photo_on + home_office_photo_fallback_on too)
--
-- Idempotent. Apply:
--   mysql ... shari < database/upgrade-2026-11-30-journey1-track.sql
-- =====================================================================

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('track_simple_on',      '1', 'bool', 'gps', 'Track page: "Simple journey" mode for elderly passengers (big status, pictures, Speak / Family / Office, alerts with sound)', 0),
  ('track_simple_pics_on', '1', 'bool', 'gps', 'Track page Simple mode: stop and border pictures (uploaded photo, else the saved satellite view, labelled)', 0);
