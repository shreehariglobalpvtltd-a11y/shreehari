-- =====================================================================
--  adv1 (20 Dec 2026, owner 19-20 Dec): pay only an ADVANCE (₹100+) now to
--  hold the seat; the rest is paid at boarding or online before departure.
--  includes/advancepay.php explains the flow.
--
--  Additive and idempotent: safe to run twice. Nothing existing changes:
--  advance_amount is NULL on every booking until a passenger chooses an
--  advance, and the switch starts OFF.
--
--  Rollback: deploy the previous release (no code reads the column then).
--  The column and the two settings rows can stay. Only if the owner wants
--  them gone AND no booking used an advance
--  (SELECT COUNT(*) FROM bookings WHERE advance_amount > 0 -> 0):
--    ALTER TABLE bookings DROP COLUMN advance_amount;
--    DELETE FROM settings WHERE skey IN ('advance_pay_on','advance_pay_min');
--  (never run by any script)
-- =====================================================================

ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS advance_amount DECIMAL(10,2) NULL DEFAULT NULL
    COMMENT 'adv1: part of the fare paid online to hold the seat (INR); NULL = whole fare';

INSERT IGNORE INTO settings (skey, svalue) VALUES
    ('advance_pay_on', '0'),
    ('advance_pay_min', '100');
