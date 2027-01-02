-- sw1 (2 Jan 2027): who opened, held or left a seat on the website. One new table, nothing else is touched. Safe to run twice.
-- Rollback: put the old files back; the table can stay.
CREATE TABLE IF NOT EXISTS seat_watch (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  visitor CHAR(40) NOT NULL COMMENT 'a hash of the browser''s own session key and the day; never a person',
  schedule_id BIGINT UNSIGNED NOT NULL,
  stage ENUM('open','hold','pay','sold','left','expired') NOT NULL DEFAULT 'open',
  seats VARCHAR(120) NOT NULL DEFAULT '',
  source VARCHAR(40) NOT NULL DEFAULT 'web',
  full_name VARCHAR(120) NULL COMMENT 'only when the visitor gave it',
  phone VARCHAR(20) NULL COMMENT 'only when the visitor gave it',
  booking_id BIGINT UNSIGNED NULL,
  notice_id BIGINT UNSIGNED NULL COMMENT 'notifications.id: one notice per visitor and day, kept up to date',
  first_at DATETIME NOT NULL,
  last_at DATETIME NOT NULL,
  UNIQUE KEY uq_watch_visitor (visitor, schedule_id),
  KEY ix_watch_last (stage, last_at),
  KEY ix_watch_first (first_at),
  KEY ix_watch_sched (schedule_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
