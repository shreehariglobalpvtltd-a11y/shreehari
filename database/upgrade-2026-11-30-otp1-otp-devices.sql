-- =====================================================================
-- 30 Nov 2026 (otp1, owner): "agent, customer, admin sabai ko lagi OTP
-- system A to Z. AiSensy kinchhu - tyo din samma sab ready hos. Ek choti
-- OTP pachi device database ma register hos, feri feri sajilai login hos."
--
-- includes/otpservice.php    one sender order for every login code
--                            (AiSensy -> Meta auth template -> free window),
--                            otp_log audit (never the code)
-- includes/trusteddevices.php registered devices (sha256 of the shg_dev
--                            device cookie; a browser / app cannot read a MAC)
-- admin/otp.php              switches, AiSensy key + template, test code, devices, log
-- api/devices.php            "मेरा फोनहरू" for the traveller
--
-- Both tables are also created on first use (CREATE TABLE IF NOT EXISTS in
-- the classes), so a missed migration never breaks a sign-in.
--
-- Settings (INSERT IGNORE, an owner's value is never overwritten). The
-- master switch ships OFF: nothing changes for anybody until the owner ticks
-- it (or adds a test number) on Admin -> OTP & AiSensy.
--
-- Idempotent. Apply:
--   mysql ... shari < database/upgrade-2026-11-30-otp1-otp-devices.sql
-- =====================================================================

CREATE TABLE IF NOT EXISTS trusted_devices (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    subject        VARCHAR(10)  NOT NULL,
    subject_id     INT UNSIGNED NOT NULL,
    role           VARCHAR(20)  NULL,
    device_hash    CHAR(64)     NOT NULL,
    label          VARCHAR(120) NULL,
    user_agent     VARCHAR(255) NULL,
    app            VARCHAR(20)  NULL,
    first_ip       VARCHAR(45)  NULL,
    last_ip        VARCHAR(45)  NULL,
    ip_country     CHAR(2)      NULL,
    via            VARCHAR(20)  NOT NULL DEFAULT 'otp',
    created_at     DATETIME     NOT NULL,
    last_seen_at   DATETIME     NOT NULL,
    revoked_at     DATETIME     NULL,
    revoked_by     VARCHAR(40)  NULL,
    revoke_reason  VARCHAR(120) NULL,
    UNIQUE KEY uq_trusted_device (subject, subject_id, device_hash),
    KEY idx_trusted_seen (last_seen_at),
    KEY idx_trusted_device (device_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS otp_log (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    created_at DATETIME        NOT NULL,
    event      VARCHAR(24)     NOT NULL,
    audience   VARCHAR(12)     NOT NULL DEFAULT 'customer',
    subject    VARCHAR(40)     NULL,
    phone_mask VARCHAR(20)     NULL,
    phone_hash CHAR(64)        NULL,
    channel    VARCHAR(12)     NULL,
    ip         VARCHAR(45)     NULL,
    detail     VARCHAR(255)    NULL,
    KEY idx_otp_log_at (created_at),
    KEY idx_otp_log_phone (phone_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('otp_on',              '0',  'bool',   'security', 'OTP system master switch (off = every login exactly as before, except otp_test_phones)', 0),
  ('otp_customer_on',     '1',  'bool',   'security', 'OTP system: customers (website + S Hari Travel app) - under otp_on', 0),
  ('otp_staff_on',        '1',  'bool',   'security', 'OTP system: staff / agents / admins - one WhatsApp code on a NEW device (under otp_on)', 0),
  ('otp_test_phones',     '',   'string', 'security', 'OTP test mode: whole numbers (91.../977...) the OTP system works for while otp_on is off', 0),
  ('otp_channel_order',   'aisensy,meta,free', 'string', 'security', 'Login code senders in order: aisensy, meta (own auth template), free (open 24 h window)', 0),
  ('otp_expiry_min',      '5',  'int',    'security', 'Login code valid (minutes) while the OTP system is on', 0),
  ('otp_trust_days',      '60', 'int',    'security', 'A registered device asks the code again after this many days without use', 0),
  ('otp_aisensy_on',      '1',  'bool',   'security', 'Send login codes through AiSensy (skipped while the AiSensy plan is not active)', 0),
  ('otp_fail_open',       '1',  'bool',   'security', 'No lockout: when no channel can carry a staff code, password / PIN alone + office bell', 0),
  ('otp_trust_skips_2fa', '0',  'bool',   'security', 'A registered device also skips the per-account 2FA code (off = 2FA asks every time)', 0);
