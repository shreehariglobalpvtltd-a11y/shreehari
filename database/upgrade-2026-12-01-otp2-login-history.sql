-- =====================================================================
-- 1 Dec 2026 (otp2, owner): "number + OTP le matra login hos; WhatsApp bot le
-- automatic; device details + login history pachi ko lagi; Zepto jasto
-- sajilo; Facebook bata naam matra."
--
-- login_events   one row per sign-in (and per wrong code) for customers AND
--                staff: who, how (otp / whatsapp / device / email / passkey /
--                facebook / quick / password / pin ...), device label, app,
--                IP. Never a code. includes/loginevents.php (also created on
--                first use, so a missed migration never breaks a sign-in).
--
-- Settings (INSERT IGNORE, an owner's value is never overwritten):
--   fb_login_on            0   "Continue with Facebook" (name only) - needs App ID + Secret
--   otp_door_roles         []  extra staff roles for mobile + WhatsApp code (never superadmin / manager / accountant)
--   otp_trusted_skip_roles ["agent"]  number alone on the person's own registered phone
--   geo_cf_header_on       0   trust a CF-IPCountry header (only behind Cloudflare)
--   login_events_days      365 history kept this long
--
-- Idempotent. Apply:
--   mysql ... shari < database/upgrade-2026-12-01-otp2-login-history.sql
-- =====================================================================

CREATE TABLE IF NOT EXISTS login_events (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    created_at    DATETIME        NOT NULL,
    subject       VARCHAR(10)     NOT NULL,
    subject_id    INT UNSIGNED    NOT NULL DEFAULT 0,
    role          VARCHAR(20)     NULL,
    how           VARCHAR(20)     NOT NULL,
    outcome       VARCHAR(12)     NOT NULL DEFAULT 'ok',
    phone_mask    VARCHAR(20)     NULL,
    phone_hash    CHAR(64)        NULL,
    number_cc     CHAR(2)         NULL,
    device_hash   CHAR(64)        NULL,
    device_label  VARCHAR(120)    NULL,
    app           VARCHAR(20)     NULL,
    ip            VARCHAR(45)     NULL,
    ip_country    CHAR(2)         NULL,
    user_agent    VARCHAR(160)    NULL,
    KEY idx_login_events_at (created_at),
    KEY idx_login_events_who (subject, subject_id, created_at),
    KEY idx_login_events_phone (phone_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('fb_login_on',            '0',         'bool',   'security', '"Continue with Facebook" on the customer sign-in (name only, needs fb_login_app_id + secret)', 0),
  ('otp_door_roles',         '[]',        'json',   'security', 'Extra staff roles that open with mobile + WhatsApp code while the OTP system is on (never superadmin/manager/accountant)', 0),
  ('otp_trusted_skip_roles', '["agent"]', 'json',   'security', 'Roles that open with the number alone on their own registered phone (OTP system on)', 0),
  ('geo_cf_header_on',       '0',         'bool',   'security', 'Trust the CF-IPCountry header for login history (only when Cloudflare is in front)', 0),
  ('login_events_days',      '365',       'int',    'security', 'Login history kept this many days', 0);
