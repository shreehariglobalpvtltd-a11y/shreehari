-- =====================================================================
--  hb1 (owner 4 Dec 2026): हिसाब-किताब सहायक · Accounts help on the staff Home.
--    hisab_bot_on - big buttons + one box on admin/home.php that answer
--                   "आज कति बिक्री?", "मेरो कमिसन कति?", "क्यास कति बुझाउनु पर्छ?",
--                   "कुन टिकट ड्यू छ?" and "आजको हिसाब फारम" from the books
--                   (includes/hisabbot.php: SellerDay, AgentWallet, CounterBook,
--                   the cc1 counter form). Read-only. Own figures only; the
--                   office (dashboard.view, never an agent / counter) sees all.
--                   Ships OFF.
--  No table change. Safe to run twice.
--
--  ROLLBACK: DELETE FROM settings WHERE skey = 'hisab_bot_on'
-- =====================================================================

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('hisab_bot_on', '0', 'bool', 'reports', 'Home: हिसाब-किताब सहायक (accounts help buttons) - own figures only, office sees all; read-only', 0);
