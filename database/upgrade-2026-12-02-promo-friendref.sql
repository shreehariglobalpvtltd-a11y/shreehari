-- =====================================================================
-- 2 Dec 2026 (wc1 B6 / MK3, owner: "sathi lai bolaune - inaam chahi ma
-- aafai hatai dinchhu, app le paisa nachalos").
--
--   friend_refs        one share code per verified customer mobile
--                      ('F' + 6 letters; NOT the agent ?ref= code)
--   friend_ref_claims  a friend who opened ?fr=CODE, signed in with the
--                      WhatsApp code and was new. state:
--                        pending       claimed, first trip not travelled yet
--                        due           first trip confirmed + travelled, not
--                                      cancelled / refunded -> office decides
--                        rejected      office said no (reason kept)
--                        paid_by_hand  office gave the reward by hand (who,
--                                      when, note) - the app never moves money
--   friend_ref_on           0  card + claim stay off (public switch)
--   friend_ref_reward_text  '' the owner's own Nepali sentence, shown as-is;
--                              empty = no reward promise at all
--   friend_ref_max_month    10 claims per code per calendar month
--
-- Nothing here writes commissions, wallets, loyalty points or coupons.
-- Idempotent, additive only. Apply:
--   mysql ... shari < database/upgrade-2026-12-02-promo-friendref.sql
-- =====================================================================

CREATE TABLE IF NOT EXISTS friend_refs (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  owner_phone10 CHAR(10)     NOT NULL,
  code          CHAR(7)      NOT NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_fr_owner (owner_phone10),
  UNIQUE KEY uq_fr_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS friend_ref_claims (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code           CHAR(7)      NOT NULL,
  friend_phone10 CHAR(10)     NOT NULL,
  claimed_at     DATETIME     NOT NULL,
  booking_id     BIGINT UNSIGNED NULL COMMENT 'the friend''s first travelled booking (read-only link)',
  state          ENUM('pending','due','rejected','paid_by_hand') NOT NULL DEFAULT 'pending',
  reason         VARCHAR(200) NOT NULL DEFAULT '',
  decided_by     BIGINT UNSIGNED NULL,
  decided_at     DATETIME     NULL,
  paid_note      VARCHAR(200) NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  UNIQUE KEY uq_frc_friend (friend_phone10),
  KEY ix_frc_code (code, claimed_at),
  KEY ix_frc_state (state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('friend_ref_on',          '0',  'bool',   'marketing', 'Refer-a-friend card + claim (reward recorded only, office pays by hand) (wc1 MK3)', 1),
  ('friend_ref_reward_text', '',   'string', 'marketing', 'Refer-a-friend: the owner''s own reward sentence, shown as-is (empty = no promise)', 0),
  ('friend_ref_max_month',   '10', 'int',    'marketing', 'Refer-a-friend: most friends one code may bring per month', 0);
