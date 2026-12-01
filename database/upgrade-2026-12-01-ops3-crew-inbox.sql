-- =====================================================================
--  ops3 (owner 1 Dec 2026): messages TO the bus crew's phone. The office
--  writes one (Bus Control "📨 चालकलाई सन्देश"), the office resolving an SOS
--  writes "✅ अफिसले देख्यो" - and the S Hari Driver app gets them in its
--  ping / busping / me replies (alerts[]), where they ring + vibrate on the
--  app's alert channel. Nothing here is made up: every row is a person's
--  message or the office's real answer to a real SOS.
--  Safe to run twice.
-- =====================================================================
CREATE TABLE IF NOT EXISTS crew_alerts (
    id           INT UNSIGNED  NOT NULL AUTO_INCREMENT PRIMARY KEY,
    driver_id    INT UNSIGNED  NULL,
    bus_id       BIGINT UNSIGNED NULL,
    schedule_id  INT UNSIGNED  NULL,
    kind         VARCHAR(16)   NOT NULL DEFAULT 'office_msg',   -- office_msg | sos_ack | system
    title        VARCHAR(120)  NOT NULL,
    body         VARCHAR(400)  NOT NULL DEFAULT '',
    tel          VARCHAR(20)   NULL,
    urgent       TINYINT(1)    NOT NULL DEFAULT 0,
    created_by   INT UNSIGNED  NULL,
    created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at   DATETIME      NOT NULL,
    read_at      DATETIME      NULL,
    KEY idx_crew_alerts_driver (driver_id, expires_at),
    KEY idx_crew_alerts_bus (bus_id, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('crew_alerts_on',    '1', 'bool', 'driver', 'Office -> bus crew messages in the driver app (ring + vibrate), and the SOS "office has seen it" reply', 0),
  ('crew_alert_hours',  '6', 'int',  'driver', 'Hours a crew message stays deliverable (1..24)', 0);
