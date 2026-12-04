-- =====================================================================
--  ot1c (owner 4 Dec 2026): the SAME एक क्लिक टिकट card on the customer app
--  home (app.template.html #otCard inside #quickTicket, 43-onetap.js customer
--  mode: customer_plan / customer_sell) + 📍 pickup chosen by S Hari AI, one
--  tap to change it (every portal).
--    onetap_cust_on - public (SHG_BOOT.settings); 0 = the old QuickBot form.
--                     The app treats an absent row as ON.
--  No table change. Safe to run twice.
--
--  ROLLBACK: UPDATE settings SET svalue = '0' WHERE skey = 'onetap_cust_on'
-- =====================================================================

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('onetap_cust_on', '1', 'bool', 'booking', 'Booking: customer app एक क्लिक टिकट card (0 = the old QuickBot form)', 1);
