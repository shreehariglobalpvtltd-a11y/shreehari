-- =====================================================================
--  upgrade-2026-12-01-app1-codotp.sql  (app1 A3, 1 Dec 2026)
--
--  Phone check for CASH (pay-at-boarding) bookings a customer makes on
--  the website / app — includes/codotp.php, api/cod-otp.php,
--  assets/js/26-codotp.js.
--
--  bookings.phone_check (nullable, written only while cod_otp_on is ON,
--  only on is_cod = 1 bookings):
--     NULL         switch off / not a customer cash booking (as before)
--     'unverified' the code could not be sent -> booked anyway; the office
--                  list (admin/bookings.php) shows "📞 call to confirm"
--     'signin' | 'device' | 'proof'   how the mobile was proven
--  The code reads the column only after checking it exists, so the app
--  runs the same before this file is applied.
--
--  Switch cod_otp_on ships OFF (is_public = 0: the browser never needs it;
--  the server answers need_otp only while it is on). INSERT IGNORE keeps an
--  owner's value. Idempotent.
--    mysql ... shari < database/upgrade-2026-12-01-app1-codotp.sql
-- =====================================================================

ALTER TABLE bookings ADD COLUMN IF NOT EXISTS phone_check VARCHAR(16) NULL DEFAULT NULL;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('cod_otp_on', '0', 'bool', 'security', 'Cash (pay at boarding) bookings by customers: prove the mobile with a WhatsApp code first (never blocks when no code can be sent - the office sees "call to confirm")', 0);
