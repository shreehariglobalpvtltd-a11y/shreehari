-- =====================================================================
--  cs1 (owner 3 Dec 2026): the SIMPLE counter form - people + money.
--    counter_simple_on  - the counter's morning link (and ?simple=1 when signed
--                         in) opens one phone screen: passengers, cash, QR,
--                         expense, sent to office, name. It saves the same
--                         counter_forms row as the A4 sheet, so the office's
--                         "main account" (India ₹ / Nepal रू, two accounts)
--                         adds it at once. OFF = the A4 sheet, as before.
--  includes/counterform.php (simpleOn, mainHisab). No table change.
--  Safe to run twice.
--
--  ROLLBACK: DELETE FROM settings WHERE skey = 'counter_simple_on'
-- =====================================================================

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('counter_simple_on', '0', 'bool', 'counter', 'Counter form: the morning link opens the SIMPLE form (people + money); main account India / Nepal', 0);
