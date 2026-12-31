-- bk1 (1 Jan 2027): bank and cash book, store stock, suppliers, attendance.
-- New tables only; no existing table, row or rule is touched. Safe to run twice.
-- Rollback: put the old files back; the tables can stay.
CREATE TABLE IF NOT EXISTS money_accounts (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  kind ENUM('cash','bank') NOT NULL,
  currency CHAR(3) NOT NULL DEFAULT 'INR',
  opening_balance DECIMAL(14,2) NOT NULL DEFAULT 0,
  opening_on DATE NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_money_account (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS money_entries (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  account_id INT UNSIGNED NOT NULL,
  entry_date DATE NOT NULL,
  direction ENUM('in','out') NOT NULL,
  kind VARCHAR(24) NOT NULL COMMENT 'MoneyBook::KINDS',
  amount DECIMAL(14,2) NOT NULL COMMENT 'in the account currency',
  amount_inr DECIMAL(14,2) NOT NULL,
  fx_rate DECIMAL(10,4) NULL,
  reference VARCHAR(80) NULL,
  dup_key VARCHAR(140) NULL COMMENT 'account|direction|reference of a live row: the same bank line never twice',
  party VARCHAR(120) NULL,
  note VARCHAR(255) NULL,
  supplier_id INT UNSIGNED NULL,
  purchase_id BIGINT UNSIGNED NULL COMMENT 'paid together with this bill',
  transfer_id CHAR(36) NULL COMMENT 'the two sides of one transfer',
  client_uuid CHAR(36) NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  voided_at DATETIME NULL,
  voided_by BIGINT UNSIGNED NULL,
  void_reason VARCHAR(190) NULL,
  UNIQUE KEY uq_money_dup (dup_key),
  UNIQUE KEY uq_money_uuid (client_uuid),
  KEY ix_money_date (entry_date, voided_at),
  KEY ix_money_account (account_id, entry_date),
  KEY ix_money_supplier (supplier_id),
  KEY ix_money_transfer (transfer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS money_counts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  account_id INT UNSIGNED NOT NULL,
  on_date DATE NOT NULL,
  moment ENUM('opening','closing') NOT NULL,
  counted DECIMAL(14,2) NOT NULL,
  note VARCHAR(190) NULL,
  created_by BIGINT UNSIGNED NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_money_count (account_id, on_date, moment)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS money_matches (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  entry_id BIGINT UNSIGNED NOT NULL,
  target ENUM('payment','day_line') NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_money_target (target, target_id),
  KEY ix_money_match_entry (entry_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS suppliers (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  phone VARCHAR(20) NULL,
  note VARCHAR(190) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_supplier_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS store_items (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  unit VARCHAR(20) NOT NULL DEFAULT 'pcs',
  min_qty DECIMAL(12,3) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_store_item (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS store_purchases (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  supplier_id INT UNSIGNED NOT NULL,
  bill_no VARCHAR(60) NULL,
  dup_key VARCHAR(90) NULL COMMENT 'supplier|bill of a live row',
  bill_date DATE NOT NULL,
  total_inr DECIMAL(14,2) NOT NULL,
  note VARCHAR(190) NULL,
  client_uuid CHAR(36) NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  voided_at DATETIME NULL,
  voided_by BIGINT UNSIGNED NULL,
  void_reason VARCHAR(190) NULL,
  UNIQUE KEY uq_purchase_bill (dup_key),
  UNIQUE KEY uq_purchase_uuid (client_uuid),
  KEY ix_purchase_supplier (supplier_id, voided_at),
  KEY ix_purchase_date (bill_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS store_moves (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  item_id INT UNSIGNED NOT NULL,
  move_date DATE NOT NULL,
  kind ENUM('in','out','count') NOT NULL,
  qty DECIMAL(12,3) NOT NULL COMMENT 'signed: in +, out -, count = the correction',
  rate_inr DECIMAL(12,2) NULL,
  purchase_id BIGINT UNSIGNED NULL,
  bus_id BIGINT UNSIGNED NULL,
  given_to VARCHAR(120) NULL,
  note VARCHAR(190) NULL,
  client_uuid CHAR(36) NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  voided_at DATETIME NULL,
  voided_by BIGINT UNSIGNED NULL,
  void_reason VARCHAR(190) NULL,
  UNIQUE KEY uq_move_uuid (client_uuid),
  KEY ix_move_item (item_id, voided_at),
  KEY ix_move_date (move_date),
  KEY ix_move_purchase (purchase_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_attendance (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  person_kind ENUM('staff','login') NOT NULL COMMENT 'staff = staff_members.id, login = admins.id',
  person_id BIGINT UNSIGNED NOT NULL,
  work_date DATE NOT NULL,
  status ENUM('present','half','leave','absent') NOT NULL,
  marked_by BIGINT UNSIGNED NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_attendance (person_kind, person_id, work_date),
  KEY ix_attendance_date (work_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One cash box to start with; the owner adds the real bank accounts on the page.
INSERT IGNORE INTO money_accounts (name, kind, currency, opening_balance, opening_on, created_at)
VALUES ('अफिस नगद · Office cash', 'cash', 'INR', 0, CURDATE(), NOW());
