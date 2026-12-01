-- =====================================================================
-- 2 Dec 2026 (wc1 B6 / MK2, owner: "app bhitra Nepali ma marketing -
-- dashain/tihar/chhath shubhakamana, sachai offer, kuro jhuto navaos").
--
--   promo_items     the office's own list for the home-screen strip
--                   (Admin -> Offers strip, admin/promo-strip.php):
--                   greeting / notice / real offer, Nepali first, each
--                   text <= 90 characters, shown only between start_date
--                   and end_date. An 'offer' row points at a running
--                   auto-apply coupon; the discount words are written by
--                   the server from that coupon, never typed by hand.
--                   push_ok = the office allows this row in the opt-in
--                   offer push (cron/promo-push.php, B7) - nothing reads
--                   it while promo_push_on is off.
--   promo_strip_on  0  the strip and /api/promos.php stay silent (public:
--                      the app reads it from SHG_BOOT.settings)
--
-- Idempotent, additive only. Apply:
--   mysql ... shari < database/upgrade-2026-12-02-promo-strip.sql
-- =====================================================================

CREATE TABLE IF NOT EXISTS promo_items (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind        ENUM('offer','festival','notice') NOT NULL DEFAULT 'notice',
  text_ne     VARCHAR(90)  NOT NULL,
  text_hi     VARCHAR(90)  NOT NULL DEFAULT '',
  text_en     VARCHAR(90)  NOT NULL DEFAULT '',
  start_date  DATE         NOT NULL,
  end_date    DATE         NOT NULL,
  coupon_id   BIGINT UNSIGNED NULL COMMENT 'coupons.id of the running auto-apply offer this row talks about',
  festival_id INT UNSIGNED NULL COMMENT 'festival_days.id (B7) when the row is a festival greeting',
  cta         ENUM('book','none') NOT NULL DEFAULT 'book',
  dir         ENUM('','go','back') NOT NULL DEFAULT '' COMMENT 'book button points the search at this run',
  town        VARCHAR(60)  NOT NULL DEFAULT '',
  country     ENUM('all','IN','NP') NOT NULL DEFAULT 'all',
  push_ok     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'office allows this row in the opt-in offer push',
  sort        SMALLINT     NOT NULL DEFAULT 0,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  created_by  BIGINT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_promo_live (is_active, start_date, end_date),
  KEY ix_promo_coupon (coupon_id),
  CONSTRAINT fk_promo_coupon FOREIGN KEY (coupon_id) REFERENCES coupons (id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('promo_strip_on', '0', 'bool', 'marketing', 'Home-screen offers / festival strip from Admin -> Offers strip (wc1 MK2)', 1);
