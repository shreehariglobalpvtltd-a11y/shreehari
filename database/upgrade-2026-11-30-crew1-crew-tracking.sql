-- =====================================================================
-- 30 Nov 2026 (crew1, owner): the bus's live location comes from the
-- crew's OWN phone - "बस नम्बर N को लोकेसन = त्यो बसको स्टाफको मोबाइल".
--
--   drivers.bus_id   which bus this crew member works on (कुन बस). The
--                    driver app then starts that bus's departure by itself
--                    (LiveTrips::autoTripFor, api/driver.php `me`) - no
--                    picking from the list. NULL = as before (the bus's
--                    default_driver_id, else the trip's own driver_id).
--   bus_crew_fix     ONE row per bus: the newest position a crew phone sent
--                    while NO trip of that bus was running (parked at the
--                    garage, between trips). api/driver.php action=busping.
--                    The latest fix only - never a history, never logged.
--
-- Settings (all INSERT IGNORE, the owner's value is never overwritten):
--   driver_auto_trip_on       1    the crew phone starts its own bus's trip
--   driver_auto_takeover_sec  180  a phone that sent a fix this recently keeps
--                                  the trip (driver + conductor never fight)
--   driver_auto_nav_on        1    the app opens navigation when a trip starts
--   driver_collect_on         1    fares still due on the passenger list + pay link
--   driver_expense_on         1    the crew writes trip costs (office reviews)
--   driver_busping_on         1    a parked bus's position from the crew phone
--
-- Idempotent (ADD COLUMN IF NOT EXISTS, CREATE TABLE IF NOT EXISTS,
-- INSERT IGNORE). Never drops, never changes an existing row. Apply:
--   mysql ... shari < database/upgrade-2026-11-30-crew1-crew-tracking.sql
-- =====================================================================

ALTER TABLE `drivers`
  ADD COLUMN IF NOT EXISTS `bus_id` BIGINT UNSIGNED NULL DEFAULT NULL COMMENT 'crew1: the bus this crew member works on' AFTER `role`;

ALTER TABLE `drivers`
  ADD INDEX IF NOT EXISTS `ix_drivers_bus` (`bus_id`);

-- crew1: who on the crew entered a trip cost from the driver app (office reviews it)
ALTER TABLE `trip_expenses`
  ADD COLUMN IF NOT EXISTS `driver_id` BIGINT UNSIGNED NULL DEFAULT NULL COMMENT 'crew1: entered from the driver app by this crew member' AFTER `created_by`;

CREATE TABLE IF NOT EXISTS `bus_crew_fix` (
  `bus_id`     BIGINT UNSIGNED NOT NULL,
  `driver_id`  BIGINT UNSIGNED NULL,
  `lat`        DECIMAL(10,7) NOT NULL,
  `lng`        DECIMAL(10,7) NOT NULL,
  `acc`        SMALLINT UNSIGNED NULL COMMENT 'metres',
  `kmh`        DECIMAL(6,2) NULL,
  `batt`       TINYINT UNSIGNED NULL COMMENT 'battery percent',
  `fix_at`     DATETIME NOT NULL COMMENT 'GPS time of this position',
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`bus_id`),
  KEY `ix_bus_crew_fix_at` (`fix_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `settings` (`skey`, `svalue`, `stype`, `sgroup`, `label`, `is_public`) VALUES
  ('driver_auto_trip_on',      '1',   'bool', 'driver', 'स्टाफको फोनले आफ्नै बसको ट्रिप आफैं सुरु गर्छ · Crew phone starts its own bus trip', 0),
  ('driver_auto_takeover_sec', '180', 'int',  'driver', 'अर्को फोन यति सेकेन्डभित्र चलेको भए ट्रिप नलिने · Keep a trip with a phone seen this recently (s)', 0),
  ('driver_auto_nav_on',       '1',   'bool', 'driver', 'ट्रिप सुरु हुँदा नेभिगेसन आफैं खुल्छ · Open navigation when a trip starts', 0),
  ('driver_collect_on',        '1',   'bool', 'driver', 'यात्रु सूचीमा बाँकी भाडा + तिर्ने लिंक · Fares due + pay link on the crew list', 0),
  ('driver_expense_on',        '1',   'bool', 'driver', 'स्टाफले ट्रिप खर्च लेख्छ (अफिसले जाँच्छ) · Crew enters trip costs (office reviews)', 0),
  ('driver_busping_on',        '1',   'bool', 'driver', 'पार्क गरेको बसको लोकेसन स्टाफको फोनबाट · Parked bus position from the crew phone', 0);
