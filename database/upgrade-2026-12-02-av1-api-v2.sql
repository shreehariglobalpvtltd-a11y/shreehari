-- ROLLBACK: DROP TABLE IF EXISTS api_handoffs; DROP TABLE IF EXISTS api_idempotency; DROP TABLE IF EXISTS api_tokens;
--           DELETE FROM settings WHERE skey IN ('api_v2_on','api_v2_auth_on','api_v2_home_on','sajilo_ui_on','door_check_on');
--           (all four switches default 0 = nothing reads the tables; dropping them changes no old page)
-- =====================================================================
-- 2 Dec 2026 (av1, Session A Part 1): one versioned JSON API at /api/v2 for
-- shreehariglobal.in, shreehariglobal.network and the Android apps.
--
--   api_tokens       bearer tokens for native apps. Opaque bin2hex(random_bytes(24)),
--                    only sha256 stored (the driver_devices / customer_sessions pattern).
--                    Access 60 min; refresh = otp_trust_days, rotated on every refresh
--                    (prev_refresh_hash valid 60 s); reuse of an older refresh revokes the row.
--   api_idempotency  Idempotency-Key replay store for money / booking POSTs (Part 2+).
--                    Rows older than 48 h are pruned by cron/rotate.php.
--   api_handoffs     one-time .in -> .network handoff codes (60 s, single use, hashed).
--
-- Switches (all OFF = every /api/v2 path answers 404 API_OFF; old /api/*.php unchanged):
--   api_v2_on       master switch for /api/v2
--   api_v2_auth_on  /auth/* login, refresh, devices, bearer tokens, handoff
--   api_v2_home_on  GET /home + GET /admin/today
--   sajilo_ui_on    Session B's "Sajilo" staff home inside admin/home.php etc.
--
-- Additive and re-runnable. Apply (after a mysqldump of settings):
--   mysql ... shari < database/upgrade-2026-12-02-av1-api-v2.sql
-- =====================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS api_tokens (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  subject_kind        VARCHAR(10)  NOT NULL COMMENT 'customer | staff',
  subject_id          BIGINT UNSIGNED NOT NULL COMMENT 'users.id or admins.id',
  role                VARCHAR(20)  NULL,
  trusted_device_id   INT UNSIGNED NULL COMMENT 'trusted_devices.id (not a FK, that table is not altered)',
  access_hash         CHAR(64)     NOT NULL,
  access_expires_at   DATETIME     NOT NULL,
  refresh_hash        CHAR(64)     NOT NULL,
  prev_refresh_hash   CHAR(64)     NULL,
  prev_valid_until    DATETIME     NULL,
  refresh_expires_at  DATETIME     NOT NULL,
  lock_token          CHAR(48)     NOT NULL COMMENT 'owner of seat holds made with this token',
  app                 VARCHAR(20)  NULL COMMENT 'travel | manage | driver | web',
  door                VARCHAR(10)  NULL COMMENT 'customer | staff',
  ip                  VARCHAR(45)  NULL,
  user_agent          VARCHAR(255) NULL,
  created_at          DATETIME     NOT NULL,
  last_seen_at        DATETIME     NULL,
  revoked_at          DATETIME     NULL,
  revoke_reason       VARCHAR(120) NULL,
  UNIQUE KEY uq_api_access (access_hash),
  UNIQUE KEY uq_api_refresh (refresh_hash),
  KEY ix_api_prev_refresh (prev_refresh_hash),
  KEY ix_api_subject (subject_kind, subject_id),
  KEY ix_api_device (trusted_device_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_idempotency (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  subject_key    VARCHAR(40)  NOT NULL COMMENT 'customer:12 | staff:3 | driver:5 | anon:<lock token hash prefix>',
  idem_key       VARCHAR(64)  NOT NULL,
  route          VARCHAR(80)  NOT NULL,
  body_hash      CHAR(64)     NOT NULL,
  status_code    SMALLINT     NOT NULL,
  response_json  MEDIUMTEXT   NOT NULL,
  created_at     DATETIME     NOT NULL,
  UNIQUE KEY uq_api_idem (subject_key, idem_key),
  KEY ix_api_idem_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_handoffs (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code_hash   CHAR(64)     NOT NULL,
  admin_id    BIGINT UNSIGNED NOT NULL,
  from_host   VARCHAR(80)  NULL,
  ip          VARCHAR(45)  NULL,
  created_at  DATETIME     NOT NULL,
  expires_at  DATETIME     NOT NULL,
  used_at     DATETIME     NULL,
  UNIQUE KEY uq_api_handoff (code_hash),
  KEY ix_api_handoff_exp (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('api_v2_on',      '0', 'bool', 'general', 'नयाँ API v2 (/api/v2) · New versioned JSON API for the website and the apps', 0),
  ('api_v2_auth_on', '0', 'bool', 'security', 'API v2 लगइन · Sign-in, app tokens and device list through /api/v2/auth', 0),
  ('api_v2_home_on', '0', 'bool', 'general', 'API v2 गृह पृष्ठ · Role home (/api/v2/home) and today numbers (/api/v2/admin/today)', 0),
  ('sajilo_ui_on',   '0', 'bool', 'general', 'सजिलो स्टाफ गृह · Sajilo staff home screens (agent / counter / admin / driver)', 0),
  ('door_check_on',  '0', 'bool', 'general', 'दुवै ढोका जाँच · Hourly check that .in and .network answer (Health card)', 0);
