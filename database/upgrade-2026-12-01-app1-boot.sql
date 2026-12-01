-- =====================================================================
--  upgrade-2026-12-01-app1-boot.sql  (app1 A2, 1 Dec 2026)
--
--  app_boot_v2_on  boot animation v2 (app.template.html #appSplash .av2):
--                  transform + opacity only, 1.2 s first open, 0.4 s quick
--                  fade on repeat opens, 150 ms fade for reduced motion.
--                  Shipped OFF = the old logo/flag/3D bus scene.
--
--  is_public = 0: index.php sends the key to the browser only while it is on.
--  INSERT IGNORE: an owner's value is never overwritten. Idempotent.
--    mysql ... shari < database/upgrade-2026-12-01-app1-boot.sql
-- =====================================================================

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('app_boot_v2_on', '0', 'bool', 'general', 'Boot animation v2 (fast 1.2 s, smooth on 120 Hz phones) - off = the old 3-second scene', 0);
