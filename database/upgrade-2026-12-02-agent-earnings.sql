-- =====================================================================
-- 2 Dec 2026 (wc1, owner: "agent commission features ... world class"):
-- the agent's own earnings, a commission estimate before the sale, their
-- payout-request history and their return-trip leads. Read-only pages;
-- nothing here pays, decides, refunds or writes agent_ledger.
--
--   agent_earnings_on      0  AE1 💰 मेरो कमाइ card on the agent home + admin/agent-earnings.php
--                             (today / week / month vs last month, 14 daily bars, own target rank)
--   agent_earn_preview_on  0  AE2 "तपाईंको कमिसन ≈ ₹X" on SmartBook in Agent mode
--                             (admin/api/agent-earn.php + assets/js/agent-earn.js)
--   agent_payouts_page_on  0  AE3 admin/agent-payouts.php + the home card (own requests only)
--   agent_payout_tell_on   0  AE3 cron/agent-payout-tell.php writes "paid / declined" into the
--                             agent's payout chat thread (a message only; first run just stamps
--                             agent_payout_tell_since so old decisions are never announced)
--   agent_leads_on         0  AE4 फर्कने यात्रु: admin/agent-leads.php + the home card
--   agent_leads_days    7-120 AE4 days since the one-way trip that count as a lead
--
-- No new table: the payout notice claims each request once through automation_log
-- (EventBus::claim, key payout_told:<id>). Idempotent: INSERT IGNORE never
-- overwrites an owner's value. Apply:
--   mysql ... shari < database/upgrade-2026-12-02-agent-earnings.sql
-- =====================================================================

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('agent_earnings_on',     '0',     'bool',   'agent', 'मेरो कमाइ · Agent earnings card + page (today / week / month, 14-day bars)', 0),
  ('agent_earn_preview_on', '0',     'bool',   'agent', 'टिकट काट्नु अघि कमिसन अनुमान · Commission estimate on SmartBook (Agent mode)', 0),
  ('agent_payouts_page_on', '0',     'bool',   'agent', 'मेरो भुक्तानी माग · Agent sees own payout-request history', 0),
  ('agent_payout_tell_on',  '0',     'bool',   'agent', 'भुक्तानी निर्णय च्याटमा · Tell the agent in chat when a payout is paid / declined (cron)', 0),
  ('agent_leads_on',        '0',     'bool',   'agent', 'फर्कने यात्रु · Return-trip leads for agents (own customers only)', 0),
  ('agent_leads_days',      '7-120', 'string', 'agent', 'फर्कने यात्रु: यात्रा पछि कति दिन · Lead window in days after the trip (min-max)', 0);
