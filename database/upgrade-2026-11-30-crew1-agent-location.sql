-- 30 Nov 2026 (crew1, owner: "hidne field agent ko live location aafno mobile bata office le herna milos"):
-- a field (walking) agent taps "ड्युटीमा छु · On duty" on admin/agent-home.php and their own phone
-- sends its GPS to admin/api/agent-location.php; the office sees them on admin/map.php
-- (permission staff.location, never an agent / counter). includes/stafflocation.php.
--
--   staff_locations       ONE row per agent: on/off duty and only the LATEST fix. Duty off (the agent,
--                         or cron/rotate.php after agent_loc_auto_off_h hours without a fix) empties
--                         lat / lng / acc / speed / battery at once - nothing is shown while off duty.
--                         consent_at = when the agent accepted the one-time notice (audit-logged too).
--   staff_location_trail  the fixes while on duty (only with agent_loc_trail_on = 1), erased by
--                         cron/rotate.php after agent_loc_keep_days days (StaffLocation::prune()).
-- Code checks that these tables exist (StaffLocation::tableReady()), so nothing breaks before this runs.
CREATE TABLE IF NOT EXISTS staff_locations (
    admin_id    BIGINT UNSIGNED   NOT NULL PRIMARY KEY,
    on_duty     TINYINT(1)        NOT NULL DEFAULT 0,
    duty_since  DATETIME          NULL,
    lat         DECIMAL(10,7)     NULL,
    lng         DECIMAL(10,7)     NULL,
    acc_m       SMALLINT UNSIGNED NULL,
    kmh         DECIMAL(5,1)      NULL,
    batt        TINYINT UNSIGNED  NULL,
    fix_at      DATETIME          NULL,
    consent_at  DATETIME          NULL,
    updated_at  TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_staff_locations_duty (on_duty, fix_at),
    CONSTRAINT fk_staff_locations_admin FOREIGN KEY (admin_id) REFERENCES admins (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_location_trail (
    id          BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT PRIMARY KEY,
    admin_id    BIGINT UNSIGNED   NOT NULL,
    lat         DECIMAL(10,7)     NOT NULL,
    lng         DECIMAL(10,7)     NOT NULL,
    acc_m       SMALLINT UNSIGNED NULL,
    recorded_at DATETIME          NOT NULL,
    KEY idx_staff_trail_admin (admin_id, recorded_at),
    KEY idx_staff_trail_time (recorded_at),
    CONSTRAINT fk_staff_trail_admin FOREIGN KEY (admin_id) REFERENCES admins (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Switches. agent_loc_on = 1: the owner asked for it on 30 Nov (an agent still shares nothing until
-- they tap "On duty" and accept the notice). Reused: live_ping_sec (batch interval), track_stale_sec.
INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('agent_loc_on',         '1',  'bool', 'agent', 'Field agents may share their live location while On duty (agent home) - the office sees them on the map', 0),
  ('agent_loc_trail_on',   '1',  'bool', 'agent', 'Keep the agents'' on-duty location trail (erased after agent_loc_keep_days)', 0),
  ('agent_loc_keep_days',  '7',  'int',  'agent', 'Days an agent location trail is kept (at least 1)', 0),
  ('agent_loc_auto_off_h', '12', 'int',  'agent', 'Hours without a location fix before an agent is put Off duty automatically', 0);
