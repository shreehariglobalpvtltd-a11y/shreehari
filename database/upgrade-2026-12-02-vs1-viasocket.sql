-- =====================================================================
-- 2 Dec 2026 (vs1, owner: "viasocket api key ... sab ko lagi jodeu app ma"):
-- the app's events (new booking, ticket confirmed, payment proof, cancel, expired, boarded,
-- bus departed / border / arrived / delayed / cancelled, few seats left, new agent) go to the
-- owner's viaSocket flow (trigger "Webhook"). One outbox row per event; cron/viasocket.php
-- (every minute) POSTs it, retries 1/5/15/60/240 min, keeps rows 30 days.
--
--   viasocket_on           0  master switch (also needs a webhook URL)
--   viasocket_hook_secret  '' the flow's webhook URL (https on viasocket.com / sokt.io only)
--   viasocket_events       '' ticked events, comma list ('' = every event)
--   viasocket_pii_on       1  send passenger names / phone / email (the owner's own account)
--   viasocket_api_key_box  '' the viaSocket API key, sealed (SecretBox 'viasocket'), sent as "authkey"
--
-- Owner page: /admin/viasocket.php (super admin). Idempotent. Apply:
--   mysql ... shari < database/upgrade-2026-12-02-vs1-viasocket.sql
-- =====================================================================

CREATE TABLE IF NOT EXISTS hook_outbox (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  target      VARCHAR(20)  NOT NULL DEFAULT 'viasocket',
  event       VARCHAR(50)  NOT NULL,
  ref         VARCHAR(60)  NULL,
  payload     MEDIUMTEXT   NOT NULL,
  status      ENUM('pending','sending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
  tries       TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_code   SMALLINT     NULL,
  last_error  VARCHAR(255) NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at     DATETIME     NULL,
  KEY idx_hook_due (target, status, next_at),
  KEY idx_hook_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('viasocket_on',          '0', 'bool',   'integrations', 'viaSocket: app events go to the viaSocket flow (needs the webhook URL)', 0),
  ('viasocket_hook_secret', '',  'string', 'integrations', 'viaSocket: webhook URL of the flow (https, viasocket.com / sokt.io)', 0),
  ('viasocket_events',      '',  'string', 'integrations', 'viaSocket: events to send, comma list (empty = all)', 0),
  ('viasocket_pii_on',      '1', 'bool',   'integrations', 'viaSocket: send passenger names / phone / email', 0),
  ('viasocket_api_key_box', '',  'string', 'integrations', 'viaSocket: API key (sealed), sent as authkey', 0);
