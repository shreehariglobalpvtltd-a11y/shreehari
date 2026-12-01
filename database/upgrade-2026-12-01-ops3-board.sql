-- =====================================================================
--  ops3 (owner 1 Dec 2026): "board in about 1 hour" alarm for waiting
--  passengers (JourneyNotify::boardingReminders, run by cron/eta-alerts.php
--  every 3 min). Timetable time + the trip's delay, or the GPS ETA when the
--  coach sends a fresh fix - always labelled which. One per ticket
--  (journey_notices event 'board_1h'). Safe to run twice.
-- =====================================================================
INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('board_1h_on',  '1',  'bool', 'journey', 'Passengers: alarm about 1 hour before their pickup (push, WhatsApp in the 24 h window)', 0),
  ('board_1h_min', '60', 'int',  'journey', 'Minutes before the pickup for that alarm (30..120)', 0);
