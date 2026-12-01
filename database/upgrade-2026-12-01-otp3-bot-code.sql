-- =====================================================================
-- 1 Dec 2026 (otp3, owner): "number + OTP matra, ekchoti login vaye device
-- permanent register; AiSensy navaye Meta; AI chatbot le unique OTP deos;
-- password required system hatau."
--
--   otp_bot_code_on        1  "code" / "कोड" / "OTP" written to our WhatsApp -> the bot
--                             answers with a login code (free: the person wrote first)
--   login_password_free_on 0  every staff role opens with mobile + WhatsApp code
--                             (Admin -> OTP & AiSensy; OTP system must be on)
--   otp_trust_days         0  = a registered device stays registered until removed
--                             (the shipped 60 is replaced; an owner's own value is kept)
--   otp_tpl_auto_state        written by OtpService::autoTemplate (cron via AiSensyAuto)
--
-- Idempotent. Apply:
--   mysql ... shari < database/upgrade-2026-12-01-otp3-bot-code.sql
-- =====================================================================

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('otp_bot_code_on',        '1', 'bool', 'security', 'WhatsApp bot answers code / OTP / login with a login code (free, customer wrote first)', 0),
  ('login_password_free_on', '0', 'bool', 'security', 'Every staff role opens with mobile + WhatsApp code (no password), OTP system on', 0);

UPDATE settings SET svalue = '0' WHERE skey = 'otp_trust_days' AND svalue = '60';
