-- ROLLBACK: DELETE FROM settings WHERE skey IN ('api_v2_agent_on','api_v2_offline_on')
--           (both switches default 0 = every Part 3 path answers 404 API_OFF, so removing
--           the rows changes nothing. No table or column is added by this file.)
-- =====================================================================
-- 3 Dec 2026 (ag1, Session A Part 3): the agent / counter staff app on /api/v2.
--
--   api_v2_agent_on    /api/v2/agent/* and /api/v2/counter/*  -  Quick Ticket
--                      plan / sell (chosen seats), QuickBot, own wallet + ledger,
--                      commission, deposit and payout REQUESTS (the office decides
--                      by hand), passenger list, boarding scan, KYC, ID card,
--                      counter shift open / close and day close
--   api_v2_offline_on  /api/v2/offline/*  -  offline sync v2 on the existing uuid
--                      rule (offline_queue_on must be on too). Cash requests only,
--                      a paid / online-payment booking is always refused.
--
-- Both need api_v2_on. Additive and re-runnable (INSERT IGNORE).
-- Apply (after a mysqldump of settings)
--   mysql ... shari < database/upgrade-2026-12-03-ag1-agent-api.sql
-- =====================================================================

SET NAMES utf8mb4;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('api_v2_agent_on', '0', 'bool', 'api_v2', 'API v2 agent / counter staff app (Quick Ticket, wallet, scan, shift)', 0),
  ('api_v2_offline_on', '0', 'bool', 'api_v2', 'API v2 offline sync (cash requests only, uuid once)', 0);
