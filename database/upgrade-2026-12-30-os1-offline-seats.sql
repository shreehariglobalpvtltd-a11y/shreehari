-- os1 (30 Dec 2026): berths of a counter's own, sold with no internet too (includes/offlineseats.php). Only adds; run before the code. Safe to run twice.
CREATE TABLE IF NOT EXISTS offline_seat_plan (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  desk_code  VARCHAR(16)  NOT NULL,
  direction  VARCHAR(10)  NOT NULL,
  seats      VARCHAR(255) NOT NULL,
  updated_by BIGINT UNSIGNED NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_desk_dir (desk_code, direction)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS offline_seat_bus (
  schedule_id BIGINT UNSIGNED NOT NULL,
  desk_code   VARCHAR(16) NOT NULL,
  station     VARCHAR(40) NULL,
  prev        VARCHAR(40) NULL,
  seen_at     DATETIME NULL,
  freed_at    DATETIME NULL,
  PRIMARY KEY (schedule_id, desk_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE seat_blocks ADD COLUMN IF NOT EXISTS desk_code VARCHAR(16) NULL;
