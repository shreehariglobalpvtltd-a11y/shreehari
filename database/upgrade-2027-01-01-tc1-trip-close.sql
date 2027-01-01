-- tc1 (1 Jan 2027): a conductor on each trip, and the one-press trip close.
-- One new column (NULL for every old trip) and one new table. No row is changed. Safe to run twice.
-- Rollback: put the old files back; the column and the table can stay.
ALTER TABLE `schedules`
  ADD COLUMN IF NOT EXISTS `conductor_id` BIGINT UNSIGNED NULL DEFAULT NULL COMMENT 'tc1: drivers.id of this trip''s conductor; NULL = the bus''s own conductor';

CREATE TABLE IF NOT EXISTS trip_closes (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  schedule_id BIGINT UNSIGNED NOT NULL,
  live_key BIGINT UNSIGNED NULL COMMENT 'schedule_id while closed, NULL once opened again: one live close per trip',
  seats SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  boarded SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  no_show SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  income DECIMAL(14,2) NOT NULL DEFAULT 0,
  expenses DECIMAL(14,2) NOT NULL DEFAULT 0,
  due DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT 'fares still unpaid when it was closed',
  cash_handed DECIMAL(14,2) NULL COMMENT 'typed: cash the crew handed over; a note, never income',
  conductor_id BIGINT UNSIGNED NULL,
  driver_id BIGINT UNSIGNED NULL,
  note VARCHAR(190) NULL,
  closed_by BIGINT UNSIGNED NULL,
  closed_at DATETIME NOT NULL,
  reopened_by BIGINT UNSIGNED NULL,
  reopened_at DATETIME NULL,
  reopen_reason VARCHAR(190) NULL,
  UNIQUE KEY uq_trip_close_live (live_key),
  KEY ix_trip_close_trip (schedule_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
