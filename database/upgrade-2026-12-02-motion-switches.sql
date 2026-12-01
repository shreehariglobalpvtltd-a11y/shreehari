-- =====================================================================
-- 2 Dec 2026 (wc1 B4, S Hari Motion, owner: "top-class motion"): one small
-- motion layer (assets/css/motion.css + assets/js/37-motion.js). Every part
-- has its own switch, all OFF; public so SHG_BOOT.settings carries them.
--
--   motion_v2_on          press shrink, seat pop, success burst, list stagger
--   motion_vt_on          + v2: forward/back glide between views (View Transitions)
--   motion_lite_on        low-tier / Save-Data phones: stop decorative loops,
--                         tap ripples, drops and shimmer repaint (visual only;
--                         candidate for ON after a test on a 2 GB phone)
--   motion_ticket_one_on  a confirmed ticket plays the tkMagic overlay alone
--   motion_haptic_one_on  one tap = one buzz (vibrate calls within 80 ms merge)
--   motion_countup_on     [data-shm-count] figures count up once (agent earnings)
--
-- Idempotent: INSERT IGNORE never overwrites an owner's value. Apply:
--   mysql ... shari < database/upgrade-2026-12-02-motion-switches.sql
-- Roll back = switch off in Admin -> Settings (group "app"), no deploy.
-- =====================================================================

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('motion_v2_on',         '0', 'bool', 'app', 'नयाँ चाल · सानो, छिटो एनिमेसन (Motion v2: press, seat pop, success burst, list stagger)', 1),
  ('motion_vt_on',         '0', 'bool', 'app', 'पेज बदल्दा अगाडि/पछाडि सर्ने (View glide; needs Motion v2)', 1),
  ('motion_lite_on',       '0', 'bool', 'app', 'कमजोर फोनमा हल्का एनिमेसन (Lite motion on low-end phones)', 1),
  ('motion_ticket_one_on', '0', 'bool', 'app', 'टिकट बन्दा एउटै एनिमेसन (One ticket reveal at a time)', 1),
  ('motion_haptic_one_on', '0', 'bool', 'app', 'एक थिचाइ = एक कम्पन (One tap, one buzz)', 1),
  ('motion_countup_on',    '0', 'bool', 'app', 'कमिसन/रकम गनिँदै देखिने (Count-up numbers, agent earnings)', 1);
