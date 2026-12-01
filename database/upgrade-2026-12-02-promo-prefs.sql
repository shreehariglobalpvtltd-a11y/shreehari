-- =====================================================================
-- 2 Dec 2026 (wc1 B6 / MK4): offer messages need their OWN yes, separate
-- from trip alerts (owner rule: a trip-alert push is never used for offers).
--
--   promo_push_optin  one row per browser push endpoint (sha1, the same
--                     key as push_subscriptions.endpoint_hash) that said
--                     yes / no to OFFER pushes from the app's
--                     "सूचना छनोट" card. voice_ok only records consent;
--                     nothing reads it for marketing today. A row whose
--                     endpoint_hash = sha1('voice:' + phone10) carries a
--                     signed-in phone's voice choice when no push exists
--                     (state stays opted_out, so a push sender never
--                     matches it).
--   promo_prefs_on    0  card + /api/promo-prefs.php stay off (public)
--
-- WhatsApp offer consent is NOT here: it goes to the existing books
-- (mk_optin via CustomerDirectory::optIn, mk_optout via Campaigns::optOut).
-- Idempotent, additive only. Apply:
--   mysql ... shari < database/upgrade-2026-12-02-promo-prefs.sql
-- =====================================================================

CREATE TABLE IF NOT EXISTS promo_push_optin (
  endpoint_hash CHAR(40)    NOT NULL,
  phone10       CHAR(10)    NULL,
  lang          VARCHAR(5)  NOT NULL DEFAULT 'ne',
  state         ENUM('opted_in','opted_out') NOT NULL DEFAULT 'opted_out',
  voice_ok      TINYINT(1)  NOT NULL DEFAULT 0,
  source        VARCHAR(20) NOT NULL DEFAULT 'app',
  updated_at    TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (endpoint_hash),
  KEY ix_ppo_phone (phone10),
  KEY ix_ppo_state (state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('promo_prefs_on', '0', 'bool', 'marketing', 'App card: offer push / offer WhatsApp / voice opt-in, separate from trip alerts (wc1 MK4)', 1);
