-- map3b (2 Dec 2026, MAP-100 #29 + #48): automatic trip events from GPS, LOG-ONLY.
-- includes/tripgeo.php writes ONLY this table (+ its kv_store state, scope geo_shadow).
-- It never changes a trip, never sends anything. One row per trip, event and stop.
-- Times are the fix's own recorded_at. No FK, so GPS retention keeps the history.
CREATE TABLE IF NOT EXISTS `trip_geo_events` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `live_trip_id` BIGINT UNSIGNED NOT NULL,
  `schedule_id` BIGINT UNSIGNED NULL,
  `route_id` BIGINT UNSIGNED NOT NULL,
  `event` ENUM('departed','stop','border','arrived') NOT NULL,
  `stop_id` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'route_stops.id for stop rows, 0 for the trip-level events',
  `fence` VARCHAR(120) NULL COMMENT 'the stop name that decided it',
  `at` DATETIME NOT NULL COMMENT 'the fix time, never the receive time',
  `left_at` DATETIME NULL,
  `dwell_sec` INT UNSIGNED NULL,
  `how` ENUM('fix','interp','replay') NOT NULL DEFAULT 'fix',
  `dist_m` SMALLINT UNSIGNED NULL,
  `acc_m` SMALLINT UNSIGNED NULL,
  `plan_at` DATETIME NULL COMMENT 'the timetable moment of this stop on this trip',
  `fix_id` BIGINT UNSIGNED NULL COMMENT 'trip_locations.id',
  `rule_ver` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tge_once` (`live_trip_id`, `event`, `stop_id`),
  KEY `ix_tge_sched` (`schedule_id`, `at`),
  KEY `ix_tge_route` (`route_id`, `stop_id`, `at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `settings` (`skey`, `svalue`, `stype`, `sgroup`, `is_public`)
VALUES ('geo_shadow_on', '1', 'bool', 'maps', 0);
