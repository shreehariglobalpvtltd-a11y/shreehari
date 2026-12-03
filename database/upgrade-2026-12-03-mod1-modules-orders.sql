-- ROLLBACK: DROP TABLE IF EXISTS order_events, then DROP TABLE IF EXISTS orders, then DROP TABLE IF EXISTS service_modules,
--           then DELETE FROM settings WHERE skey IN ('modules_on','parcel_rate_base_inr','parcel_rate_per_kg_inr',
--           'parcel_rate_vol_divisor','parcel_rate_max_kg','parcel_terms_ne','parcel_terms_en')
--           (modules_on 0 = nothing reads these tables, dropping them changes no old page or bus booking)
-- =====================================================================
-- 3 Dec 2026 (mod1, Session A Part 5): service modules + orders + pilot
-- parcel shop-to-Nepal on the same payment methods as tickets.
--
--   service_modules  one row per module the office can open or close
--                    (bus = informational only, the bus engine never reads it,
--                    parcel / tour / truck start closed).
--   orders           one order of a module (parcel today), its own number,
--                    amount + currency (NPR = Fonepay QR, INR = UPI QR + UTR),
--                    status draft .. delivered / cancel_requested / cancelled.
--                    Nothing here ever refunds or cancels by itself.
--   order_events     the tracking trail (status, note, place, lat, lng, who).
--
-- Switch (OFF = every /api/v2 module path answers 404 API_OFF, the admin
-- pages say switched off, bus booking untouched):
--   modules_on       the module engine (needs api_v2_on for the API)
-- Settings the owner fills on admin/modules.php (empty = the parcel order
-- flow refuses with PARCEL_RATES_MISSING / PARCEL_TERMS_MISSING):
--   parcel_rate_base_inr, parcel_rate_per_kg_inr  (INR, NPR = INR x npr_per_inr)
--   parcel_rate_vol_divisor  cm3 per chargeable kg for the size (5000 = the
--                            usual courier divisor, empty = weight only)
--   parcel_rate_max_kg       heaviest parcel taken (empty = no limit)
--   parcel_terms_ne, parcel_terms_en  customs / permit / prohibited items text
--
-- Additive and re-runnable. Apply (after a mysqldump of settings):
--   mysql ... shari < database/upgrade-2026-12-03-mod1-modules-orders.sql
-- =====================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS service_modules (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code        VARCHAR(20)  NOT NULL,
  name        VARCHAR(80)  NOT NULL,
  name_ne     VARCHAR(80)  NOT NULL DEFAULT '',
  enabled     TINYINT(1)   NOT NULL DEFAULT 0,
  sort_order  INT          NOT NULL DEFAULT 0,
  config      JSON         NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_service_modules_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO service_modules (code, name, name_ne, enabled, sort_order) VALUES
  ('bus',    'Bus',    'बस',     1, 10),
  ('parcel', 'Parcel', 'पार्सल', 0, 20),
  ('tour',   'Tour',   'टुर',    0, 30),
  ('truck',  'Truck',  'ट्रक',   0, 40);

CREATE TABLE IF NOT EXISTS orders (
  id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  module_code          VARCHAR(20)   NOT NULL,
  order_no             VARCHAR(24)   NOT NULL,
  customer_user_id     BIGINT UNSIGNED NULL COMMENT 'users.id, NULL = office order',
  customer_name        VARCHAR(120)  NOT NULL DEFAULT '',
  customer_phone       VARCHAR(20)   NOT NULL DEFAULT '',
  from_place           VARCHAR(120)  NOT NULL DEFAULT '',
  to_place             VARCHAR(120)  NOT NULL DEFAULT '',
  details              JSON          NULL,
  amount               DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  currency             ENUM('NPR','INR') NOT NULL DEFAULT 'INR',
  status               ENUM('draft','quoted','awaiting_payment','paid','in_transit','delivered','cancel_requested','cancelled') NOT NULL DEFAULT 'draft',
  payment_method       VARCHAR(20)   NULL COMMENT 'fonepay_qr | upi_qr',
  payment_ref          VARCHAR(60)   NULL COMMENT 'UTR / Fonepay transaction code, normalised',
  created_by_admin_id  INT UNSIGNED  NULL,
  created_at           DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME      NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_orders_no (order_no),
  UNIQUE KEY uq_orders_payref (payment_ref),
  KEY ix_orders_customer (customer_user_id, id),
  KEY ix_orders_module_status (module_code, status, id),
  KEY ix_orders_phone (customer_phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_events (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id    BIGINT UNSIGNED NOT NULL,
  status      VARCHAR(20)  NOT NULL,
  note        VARCHAR(255) NULL,
  place       VARCHAR(120) NULL,
  lat         DECIMAL(10,7) NULL,
  lng         DECIMAL(10,7) NULL,
  created_by  VARCHAR(40)  NULL COMMENT 'admin:3 | user:12 | system',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_order_events_order (order_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('modules_on', '0', 'bool', 'api_v2', 'Service modules engine (parcel / tour / truck orders) - needs api_v2_on', 0),
  ('parcel_rate_base_inr', '', 'string', 'modules', 'Parcel: fixed charge per parcel (INR), empty = not set', 0),
  ('parcel_rate_per_kg_inr', '', 'string', 'modules', 'Parcel: charge per chargeable kg (INR), empty = not set', 0),
  ('parcel_rate_vol_divisor', '5000', 'string', 'modules', 'Parcel: cm3 per chargeable kg for the size, empty = weight only', 0),
  ('parcel_rate_max_kg', '', 'string', 'modules', 'Parcel: heaviest parcel taken (kg), empty = no limit', 0),
  ('parcel_terms_ne', '', 'string', 'modules', 'Parcel: customs / permit / prohibited items text (Nepali), from the owner', 0),
  ('parcel_terms_en', '', 'string', 'modules', 'Parcel: customs / permit / prohibited items text (English), from the owner', 0);
