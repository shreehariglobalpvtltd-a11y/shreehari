-- =====================================================================
-- 2 Dec 2026 (wc1 B3, owner: "reminder bot le bolera sunaos"):
-- "बोल्ने सहायक" - the app SPEAKS the reminders the server already sends
-- (push / WhatsApp claims in trip_events, journey_notices, eta_alert_steps,
-- pickup_call_marks, kv_store 'wa_pay_nudge'). No new schedule, no cron.
--
--   voice_remind_on          0  master switch: /api/reminders.php answers, voice core runs
--   voice_remind_customer_on 0  customer app + track page "बोल्ने सहायक" card (opt-in per phone)
--   voice_remind_staff_on    0  staff / agent panel speaks the ring (opt-in per phone)
--   voice_quiet_from     21:30  no speech from this time ...
--   voice_quiet_to       07:00  ... to this time, except urgent (board now, bus near, SOS)
--   voice_rate             0.9  speaking speed (0.6 - 1.3)
--
-- Customer-side keys are is_public = 1 (they reach the app as SHG_BOOT.settings).
-- The staff switch stays private. Idempotent (INSERT IGNORE only). Apply:
--   mysql ... shari < database/upgrade-2026-12-02-voice-remind.sql
-- Owner page: /admin/voice-reminders.php (super-admin switches + test buttons).
-- =====================================================================

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('voice_remind_on',          '0',     'bool',   'voice', 'बोल्ने सहायक: master switch (reminder feed + voice)', 1),
  ('voice_remind_customer_on', '0',     'bool',   'voice', 'बोल्ने सहायक: customer app + track page speak reminders (opt-in per phone)', 1),
  ('voice_remind_staff_on',    '0',     'bool',   'voice', 'बोल्ने सहायक: staff / agent panel speaks the ring (opt-in per phone)', 0),
  ('voice_quiet_from',         '21:30', 'string', 'voice', 'Voice quiet hours start (HH:MM, urgent still speaks)', 1),
  ('voice_quiet_to',           '07:00', 'string', 'voice', 'Voice quiet hours end (HH:MM)', 1),
  ('voice_rate',               '0.9',   'float',  'voice', 'Voice speaking speed 0.6-1.3', 1);
