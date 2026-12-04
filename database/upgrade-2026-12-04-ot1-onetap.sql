-- =====================================================================
--  ot1 (owner 4 Dec 2026): एक क्लिक टिकट · one-tap ticket on every desk.
--    onetap_on - admin/smartbook.php (the booking screen of admin, counter and
--                agent) opens on ONE card: name + mobile, S Hari AI picks the
--                bus, pickup, seat, ♂/♀ and fare (api/quick-ticket.php bot),
--                one button sells (QuickTicket::sell), the ticket comes out
--                with an animation. The full form is one tap away.
--                Ships ON (the page also defaults it ON when the row is absent).
--  No table change. Safe to run twice.
--
--  ROLLBACK: UPDATE settings SET svalue = '0' WHERE skey = 'onetap_on'
-- =====================================================================

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('onetap_on', '1', 'bool', 'booking', 'Booking: एक क्लिक टिकट - name + mobile only, S Hari AI picks bus/seat/gender/fare (0 = the full SmartBook form as before)', 0);
