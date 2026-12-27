-- =====================================================================
--  sf1 (owner 27 Dec 2026): the seat-first POS.
--    pos_jobs - a ticket cut in one town and printed at another counter (kind 'print'), and a passenger who
--               scanned the counter's code and wrote their own name (kind 'ask'). An 'ask' is NOT a booking: it
--               holds no seat, has no PNR and is in no report until a person takes the money and sells it.
--               kind 'station' = a PC / phone that prints for its counter right now (one row each).
--    offline_requests.notified_at - when the messages of a POS sale were taken in hand (they now go out AFTER
--               the paper); cron/lifecycle.php sends for a sale whose worker died before that.
--  Safe to run twice.
--  ROLLBACK: DROP TABLE pos_jobs; ALTER TABLE offline_requests DROP COLUMN notified_at;
-- =====================================================================
CREATE TABLE IF NOT EXISTS pos_jobs (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  uuid       CHAR(36)     NOT NULL,
  kind       ENUM('print','ask','station') NOT NULL,
  desk       VARCHAR(20)  NOT NULL,
  state      ENUM('new','taken','done','failed') NOT NULL DEFAULT 'new',
  pnr        VARCHAR(32)  NULL,
  data       TEXT         NULL,
  note       VARCHAR(190) NULL,
  by_admin   BIGINT UNSIGNED NULL,
  station    CHAR(36)     NULL,
  ip         VARCHAR(45)  NULL,
  created_at DATETIME     NOT NULL,
  seen_at    DATETIME     NOT NULL,
  UNIQUE KEY uq_pos_jobs_uuid (uuid),
  KEY ix_pos_jobs_desk (desk, kind, state, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE offline_requests ADD COLUMN IF NOT EXISTS notified_at DATETIME NULL;
UPDATE offline_requests SET notified_at = received_at WHERE notified_at IS NULL;
