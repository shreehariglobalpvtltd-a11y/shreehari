-- =====================================================================
--  ops4 (owner 1 Dec 2026, MAP-100 #36): the crew phone's duty window -
--  the parked-bus share runs only from N h before the bus's departure to
--  N h after its arrival (CrewDuty::window, sent in the driver app's 'me').
--  Safe to run twice.
-- =====================================================================
INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('driver_duty_before_h', '3', 'int', 'driver', 'Crew phone: bus location starts this many hours before the departure (0..12)', 0),
  ('driver_duty_after_h',  '2', 'int', 'driver', 'Crew phone: bus location stops this many hours after the arrival (0..12)', 0);
