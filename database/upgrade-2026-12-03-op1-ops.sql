-- ROLLBACK: DROP TABLE IF EXISTS vehicle_maintenance
-- ROLLBACK: DROP TABLE IF EXISTS ops_expense_photos
-- ROLLBACK: DELETE FROM settings WHERE skey IN ('api_v2_ops_on','ops_maintenance_on','ops_expense_photo_on')
-- ROLLBACK: (run each line above as its own statement - all three switches default 0, so nothing
-- ROLLBACK:  reads either table and no old page changes when they are dropped)
-- =====================================================================
-- 3 Dec 2026 (op1, Session A Part 4): staff / admin operations in /api/v2.
--
--   vehicle_maintenance  the maintenance log per bus - date, odometer km,
--                        kind of work, cost, note, an optional bill / repair
--                        photo (re-encoded under uploads/expenses/), who wrote
--                        it. Soft delete only (deleted_at). Read by
--                        admin/maintenance.php and GET /api/v2/ops/maintenance.
--   ops_expense_photos   a photo for one counter / office day-account expense
--                        line (counter_day_lines, written by BranchCash::addLine
--                        unchanged). One photo per line. The line table itself
--                        is NOT altered.
--
-- Switches (all OFF = every /api/v2/ops path answers 404 API_OFF and
-- admin/maintenance.php says it is off):
--   api_v2_ops_on         chalani / manifest, counter + HO collection reports,
--                         refund list (read only), expense list, crew list +
--                         assign, CSV / PDF exports
--   ops_maintenance_on    the maintenance log (page + API)
--   ops_expense_photo_on  day-account expense with a photo (API)
--
-- Additive and re-runnable. Apply (after a mysqldump of settings):
--   mysql ... shari < database/upgrade-2026-12-03-op1-ops.sql
-- =====================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS vehicle_maintenance (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  bus_id        BIGINT UNSIGNED NOT NULL,
  service_date  DATE            NOT NULL,
  km            INT UNSIGNED    NULL COMMENT 'odometer reading',
  type          VARCHAR(24)     NOT NULL DEFAULT 'other' COMMENT 'service, oil, tyre, brake, battery, ac, body, electrical, repair, other',
  cost          DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
  currency      CHAR(3)         NOT NULL DEFAULT 'INR',
  note          VARCHAR(255)    NULL,
  photo         VARCHAR(255)    NULL COMMENT 'uploads/expenses/<file>, re-encoded',
  client_uuid   CHAR(36)        NULL,
  created_by    BIGINT UNSIGNED NULL,
  created_at    DATETIME        NOT NULL,
  deleted_at    DATETIME        NULL,
  deleted_by    BIGINT UNSIGNED NULL,
  UNIQUE KEY uq_vm_uuid (client_uuid),
  KEY ix_vm_bus_date (bus_id, service_date),
  KEY ix_vm_date (service_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ops_expense_photos (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  line_id       BIGINT UNSIGNED NOT NULL COMMENT 'counter_day_lines.id',
  path          VARCHAR(255)    NOT NULL COMMENT 'uploads/expenses/<file>, re-encoded',
  created_by    BIGINT UNSIGNED NULL,
  created_at    DATETIME        NOT NULL,
  UNIQUE KEY uq_oep_line (line_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('api_v2_ops_on',        '0', 'bool', 'api_v2', 'API v2 ops: chalani, counter + HO reports, refund list, expenses, crew, CSV / PDF (staff only)', 0),
  ('ops_maintenance_on',   '0', 'bool', 'api_v2', 'Bus maintenance log (admin/maintenance.php + API)', 0),
  ('ops_expense_photo_on', '0', 'bool', 'api_v2', 'Day-account expense with a photo (API)', 0);
