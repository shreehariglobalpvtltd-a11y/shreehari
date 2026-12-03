-- ROLLBACK: DELETE FROM settings WHERE skey IN ('api_v2_book_on','api_v2_loyalty_on')
--           (both default 0 = every Part 2 route answers 404 API_OFF, nothing else reads them)
-- =====================================================================
-- 3 Dec 2026 (cb1, API v2 Part 2): customer booking, payment, ticket and
-- referral / loyalty routes under /api/v2 (api/v2/routes.d/p2-booking.php).
--
-- No new table. The routes wrap what sells today:
--   holds          seat_locks through Seats::lock / Seats::release
--   bookings       BookingService::create (the website checkout's call)
--   UTR            BookingService::submitPaymentProof (office verifies by hand)
--   cancel         ticket_requests through TicketRequests::create (a REQUEST, the
--                  owner settles by hand - nothing is cancelled or refunded)
--   idempotency    api_idempotency (av1 migration)
--
-- Switches (both OFF = old behaviour, every Part 2 route 404 API_OFF):
--   api_v2_book_on     search, holds, quote, bookings, payments, ticket, cancel request
--   api_v2_loyalty_on  my points + history, my friend code, points at booking time
--
-- Additive and re-runnable. Apply (after a mysqldump of settings):
--   mysql ... shari < database/upgrade-2026-12-03-cb1-p2-booking.sql
-- =====================================================================

SET NAMES utf8mb4;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('api_v2_book_on', '0', 'bool', 'api_v2', 'API v2 Part 2: customer search, holds, booking, payment, ticket, cancel request', 0),
  ('api_v2_loyalty_on', '0', 'bool', 'api_v2', 'API v2 Part 2: my points, my friend code, points at booking time', 0);
