-- =====================================================================
--  cc1 (owner 1 Dec 2026): the owner's two paper forms, in the system.
--    counter_forms       - "DAILY COUNTER ACCOUNT / दैनिक काउन्टर हिसाब", one
--                          sheet per counter + date (+ bus), as typed (data JSON)
--                          with the money columns copied out for the HO report.
--    counter_ho_reports  - "HEAD OFFICE DAILY COLLECTION REPORT / हेड अफिस
--                          दैनिक संकलन विवरण", one per date (+ bus): the HO's own
--                          lines (location pax, en-route expenses, names) and
--                          prepared -> checked -> approved.
--  includes/counterform.php. Never writes a booking, payment or ledger row.
--  Safe to run twice.
-- =====================================================================
CREATE TABLE IF NOT EXISTS counter_forms (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  form_date     DATE NOT NULL,
  desk_key      VARCHAR(20) NOT NULL,
  bus_code      VARCHAR(16) NOT NULL DEFAULT '',
  schedule_id   INT UNSIGNED NULL,
  data          MEDIUMTEXT NOT NULL,
  pax           INT NOT NULL DEFAULT 0,
  gross_fare    DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount      DECIMAL(12,2) NOT NULL DEFAULT 0,
  net_fare      DECIMAL(12,2) NOT NULL DEFAULT 0,
  cash          DECIMAL(12,2) NOT NULL DEFAULT 0,
  online        DECIMAL(12,2) NOT NULL DEFAULT 0,
  expenses      DECIMAL(12,2) NOT NULL DEFAULT 0,
  handover      DECIMAL(12,2) NOT NULL DEFAULT 0,
  cash_left     DECIMAL(12,2) NOT NULL DEFAULT 0,
  filled_by     VARCHAR(80) NOT NULL DEFAULT '',
  via           VARCHAR(8) NOT NULL DEFAULT 'login',
  source        VARCHAR(8) NOT NULL DEFAULT 'manual',
  created_by    INT UNSIGNED NULL,
  updated_by    INT UNSIGNED NULL,
  status        VARCHAR(12) NOT NULL DEFAULT 'saved',
  checked_by    INT UNSIGNED NULL,
  checked_at    DATETIME NULL,
  approved_by   INT UNSIGNED NULL,
  approved_at   DATETIME NULL,
  client_uuid   CHAR(36) NULL,
  version       INT UNSIGNED NOT NULL DEFAULT 1,
  ip            VARCHAR(45) NOT NULL DEFAULT '',
  deleted_at    DATETIME NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cf_uuid (client_uuid),
  KEY ix_cf_day (form_date, desk_key),
  KEY ix_cf_bus (form_date, bus_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS counter_ho_reports (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  report_date   DATE NOT NULL,
  bus_code      VARCHAR(16) NOT NULL DEFAULT '',
  data          MEDIUMTEXT NOT NULL,
  extra_expenses DECIMAL(12,2) NOT NULL DEFAULT 0,
  status        VARCHAR(12) NOT NULL DEFAULT 'prepared',
  prepared_by   INT UNSIGNED NULL,
  prepared_at   DATETIME NULL,
  checked_by    INT UNSIGNED NULL,
  checked_at    DATETIME NULL,
  approved_by   INT UNSIGNED NULL,
  approved_at   DATETIME NULL,
  version       INT UNSIGNED NOT NULL DEFAULT 1,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ho_day (report_date, bus_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('counter_form_on',       '1',  'bool',   'counter', 'Counter paper forms (daily counter account + HO collection report) on', 0),
  ('counter_form_link_on',  '1',  'bool',   'counter', 'Counter form: per-counter morning link fills and saves without a login', 0),
  ('counter_form_link_ver', '{}', 'json',   'counter', 'Counter form: link version per counter (a reset makes the old link stop)', 0),
  ('counter_form_ho_desks', 'AMD,MSA,SRT,RJT,BRD,EMB', 'string', 'counter', 'HO collection report: counter rows in this order', 0);
