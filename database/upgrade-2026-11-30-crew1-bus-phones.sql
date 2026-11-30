-- =====================================================================
--  upgrade-2026-11-30-crew1-bus-phones.sql  (crew1, 30 Nov 2026)
--
--  Owner 30 Nov: "4 ota bus ko staff ko phone number customer app ko
--  sabai bhanda mathi, tespachhi office ko number; har office/location ko
--  photo Ahmedabad jasto."
--
--  1. buses.public_phone / public_wa / show_public / public_sort - the
--     phone that rides WITH the coach (buses rotate daily, so a route's
--     crew_phone does not name the bus). Admin -> Buses -> Edit fills it;
--     only rows with show_public = 1 and a phone reach the customer.
--  2. home_bus_lines_on (public) - the "Our buses" block at the very top
--     of the customer home, /offices, the public footer and the WhatsApp
--     bot directory. OFF = everything exactly as before.
--  3. home_office_photo_fallback_on - an office with no uploaded photo
--     shows the same town's place photo, else its saved satellite view
--     (always labelled "Satellite view", never passed off as a building).
--     OFF = only uploaded office photos, as before.
--
--  The code reads the same defaults and guards every column with
--  CounterDesk::hasColumn(), so a server without this file behaves the
--  same (no bus block, since no bus has a public phone yet).
--  Additive and safe to re-run.
-- =====================================================================

ALTER TABLE buses
  ADD COLUMN IF NOT EXISTS public_phone VARCHAR(20) NULL,
  ADD COLUMN IF NOT EXISTS public_wa    VARCHAR(20) NULL,
  ADD COLUMN IF NOT EXISTS show_public  TINYINT(1)  NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS public_sort  INT         NOT NULL DEFAULT 0,
  -- crew1 (owner's table 30 Nov): short public code shown before the name - JAE-01, GLB-02, KRN-03, GUJ-04
  ADD COLUMN IF NOT EXISTS public_code  VARCHAR(12) NULL;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('home_bus_lines_on',             '1', 'bool', 'general', 'Customer home: "Our buses" block at the very top (bus staff phone + WhatsApp per bus, Admin -> Buses)', 1),
  ('home_office_photo_fallback_on', '1', 'bool', 'general', 'Office cards: no uploaded photo = the town place photo, else its satellite view (labelled)', 0);
