-- 1 Dec 2026 (app1 W3): non-stop ring until Seen + escalation ladder, ring tone files, app versions.
-- Additive and idempotent: settings rows only (INSERT IGNORE), nothing existing is altered.
-- Every new behaviour is OFF here (alert_ring_nonstop_on = 0, alert_ring_tone_files_on = 0):
-- until the office switches it on, the ring works exactly as before.
-- Rollback: set the two switches to 0 (or delete these rows - the code defaults are the same).

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('alert_ring_nonstop_on',    '0',  'bool',   'alerts', 'Non-stop ring: SOS / office pickup-call alerts ring again every few minutes with no limit until someone taps Seen (max alert_nonstop_max_min)', 0),
  ('alert_nonstop_kinds',      'driver_sos,pickup_call_office', 'string', 'alerts', 'Alert kinds that ring non-stop (comma list; a routine sale can never be listed)', 0),
  ('alert_nonstop_max_min',    '60', 'int',    'alerts', 'Non-stop ring gives up after this many minutes unseen (logged)', 0),
  ('alert_escalate_after_min', '4',  'int',    'alerts', 'Every this many unseen minutes the next tier also gets the non-stop alert: head office, then owner (+ WhatsApp with alert_wa_on); 0 = no ladder', 0),
  ('alert_ring_tone_files_on', '0',  'bool',   'alerts', 'Play the ring tone files (assets/sounds/shg-*.wav) instead of the built-in tones', 0);

-- App versions read by GET /api/app-version.php?app=driver|travel|manage (public, no secrets),
-- edited on admin/driver-app.php. min_code 0 = no forced update.
INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('app_ver_driver_version',  '1.6.0', 'string', 'apps', 'S Hari Driver: newest version', 0),
  ('app_ver_driver_code',     '9',     'int',    'apps', 'S Hari Driver: newest versionCode', 0),
  ('app_ver_driver_url',      '/downloads/S-Hari-Driver.apk', 'string', 'apps', 'S Hari Driver: download link', 0),
  ('app_ver_driver_sha256',   '4997c85aefdbe7fe2135981ab06057d7ce67e5a19db9bbcd4ae41a04462cf23a', 'string', 'apps', 'S Hari Driver: APK sha256', 0),
  ('app_ver_driver_notes',    '', 'string', 'apps', 'S Hari Driver: what is new', 0),
  ('app_ver_driver_min_code', '0',     'int',    'apps', 'S Hari Driver: oldest versionCode that may keep running', 0),
  ('app_ver_driver_updated',  '2026-12-01T00:00:00Z', 'string', 'apps', 'S Hari Driver: version info updated', 0),
  ('app_ver_travel_version',  '1.0.2', 'string', 'apps', 'S Hari Travel: newest version', 0),
  ('app_ver_travel_code',     '3',     'int',    'apps', 'S Hari Travel: newest versionCode', 0),
  ('app_ver_travel_url',      '/downloads/S-Hari-Travel.apk', 'string', 'apps', 'S Hari Travel: download link', 0),
  ('app_ver_travel_sha256',   '', 'string', 'apps', 'S Hari Travel: APK sha256', 0),
  ('app_ver_travel_notes',    '', 'string', 'apps', 'S Hari Travel: what is new', 0),
  ('app_ver_travel_min_code', '0',     'int',    'apps', 'S Hari Travel: oldest versionCode that may keep running', 0),
  ('app_ver_travel_updated',  '2026-12-01T00:00:00Z', 'string', 'apps', 'S Hari Travel: version info updated', 0),
  ('app_ver_manage_version',  '1.0.2', 'string', 'apps', 'S Hari Manage: newest version', 0),
  ('app_ver_manage_code',     '3',     'int',    'apps', 'S Hari Manage: newest versionCode', 0),
  ('app_ver_manage_url',      '/downloads/S-Hari-Manage.apk', 'string', 'apps', 'S Hari Manage: download link', 0),
  ('app_ver_manage_sha256',   '', 'string', 'apps', 'S Hari Manage: APK sha256', 0),
  ('app_ver_manage_notes',    '', 'string', 'apps', 'S Hari Manage: what is new', 0),
  ('app_ver_manage_min_code', '0',     'int',    'apps', 'S Hari Manage: oldest versionCode that may keep running', 0),
  ('app_ver_manage_updated',  '2026-12-01T00:00:00Z', 'string', 'apps', 'S Hari Manage: version info updated', 0);
