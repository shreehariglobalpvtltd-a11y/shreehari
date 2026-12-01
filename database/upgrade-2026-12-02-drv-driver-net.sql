-- =====================================================================
-- 2 Dec 2026 (wc1 B2-driver, owner 1 Dec: "API best practice, whole
-- Android app with full care"): the S Hari Driver app 1.7.0 network and
-- battery switches. api/driver.php sends them to the phone (crew in `me`,
-- `net` in start / ping / busping). Every switch ships OFF: with all of
-- them off the 1.7.0 app sends exactly like 1.6.0.
--
--   driver_net_backoff_on   0  after a failed send wait longer each time (pingSec x 2^n,
--                              at most 5 min, +-20 % jitter, Retry-After honoured; an SOS
--                              waiting caps it at 30 s); no send while the phone has no
--                              network, one at once when it comes back; a dead-zone
--                              backlog drains every 3 s (under the 40/min ping limit);
--                              the queue file is written at most once a minute; keep-alive
--                              connections and a short GET retry for the screens
--   driver_park_sec         0  the parked-bus share sends at most every N s (10-600;
--                              0 = the phone's pingSec as before)
--   driver_battery_save_on  0  the compass runs only below ~8 km/h (GPS heading above,
--                              as before) at a lower rate while the screen is off; the
--                              screen's 60 s polls stop while the app is in the background
--   driver_gzip_in_on       0  also in upgrade-2026-12-02-net-switches.sql (B1, the
--                              server side): big bodies may come gzipped
--   driver_update_card_on   0  the app shows "new version" when /api/app-version.php?app=driver
--                              has a higher versionCode and an https APK link on our site
--                              (fill admin/driver-app.php first, then turn this on)
--
-- INSERT IGNORE: an owner's value is never overwritten. Idempotent.
--   mysql ... shari < database/upgrade-2026-12-02-drv-driver-net.sql
-- =====================================================================

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('driver_net_backoff_on',  '0', 'bool', 'general', 'Driver app: back off after failed sends, send when the network returns, fast backlog drain, fewer queue writes', 0),
  ('driver_park_sec',        '0', 'int',  'general', 'Driver app: the parked-bus share sends at most every N seconds (10-600; 0 = ping interval)', 0),
  ('driver_battery_save_on', '0', 'bool', 'general', 'Driver app: compass only when slow, no screen polls in the background', 0),
  ('driver_gzip_in_on',      '0', 'bool', 'general', 'Accept gzip-compressed JSON bodies (driver app GPS backlog, size-capped)', 0),
  ('driver_update_card_on',  '0', 'bool', 'general', 'Driver app: show the "new version" card when admin/driver-app.php has a higher versionCode', 0);
