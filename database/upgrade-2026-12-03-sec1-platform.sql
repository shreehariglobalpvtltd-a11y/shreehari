-- ROLLBACK: DROP TABLE IF EXISTS wa_campaigns, then
--           DELETE FROM settings WHERE skey IN ('api_v2_admin_bearer_on','ai_agent_on','wa_campaign_on','api_v2_monitor_on')
--           (all four switches default 0 = nothing reads the table or the new code paths, dropping them changes no old page)
-- =====================================================================
-- 3 Dec 2026 (sec1, Session A Part 6): security audit, monitoring, AI assistant
-- per role, WhatsApp campaign engine. Additive and re-runnable.
--
--   wa_campaigns  drafts of the WhatsApp campaign engine (admin/wa-campaigns.php).
--                 A draft holds the text + an audience filter (the All Customers
--                 filter string). Queueing writes rows into the EXISTING WaSend
--                 outbox (wa_outbox, purpose 'campaign') - free 24 h window only,
--                 opt-outs and the saver rules respected. Nothing here sends.
--
-- Switches (all OFF = exactly the old behaviour):
--   api_v2_admin_bearer_on  superadmin / manager / accountant may get an app token
--                           (POST /api/v2/auth/admin/token) after a second step
--   ai_agent_on             POST /api/v2/assistant (read-only helper per role)
--   wa_campaign_on          the campaign engine may queue into the WhatsApp outbox
--   api_v2_monitor_on       cron/api-monitor.php turns v2 errors / slow answers into
--                           health incidents, GET /api/v2/admin/monitor
--
-- Apply (after a mysqldump of settings):
--   mysql ... shari < database/upgrade-2026-12-03-sec1-platform.sql
-- =====================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS wa_campaigns (
  id            INT UNSIGNED   NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(120)   NOT NULL,
  body          TEXT           NOT NULL COMMENT 'message text, {name} {first} {link} {phone} filled per person',
  link_url      VARCHAR(500)   NULL,
  audience      VARCHAR(1000)  NOT NULL DEFAULT '' COMMENT 'CustomerDirectory filter query string',
  status        VARCHAR(12)    NOT NULL DEFAULT 'draft' COMMENT 'draft | queued | cancelled',
  preview_json  TEXT           NULL COMMENT 'the last dry-run counts',
  queued_n      INT UNSIGNED   NOT NULL DEFAULT 0,
  created_by    INT UNSIGNED   NULL,
  queued_by     INT UNSIGNED   NULL,
  created_at    DATETIME       NOT NULL,
  updated_at    DATETIME       NOT NULL,
  queued_at     DATETIME       NULL,
  KEY ix_wacmp_status (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('api_v2_admin_bearer_on', '0', 'bool', 'api_v2', 'API v2: app tokens for superadmin / manager / accountant after a second step (WhatsApp code or passkey)', 0),
  ('ai_agent_on',            '0', 'bool', 'api_v2', 'API v2: read-only AI assistant per role (POST /api/v2/assistant)', 0),
  ('wa_campaign_on',         '0', 'bool', 'api_v2', 'WhatsApp campaign engine may queue into the outbox (free window only)', 0),
  ('api_v2_monitor_on',      '0', 'bool', 'api_v2', 'API v2 monitor: error rate + slow answers -> health incidents', 0);
