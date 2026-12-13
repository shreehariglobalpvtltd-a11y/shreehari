-- =====================================================================
--  cb2 (owner 13 Dec 2026, blueprint items 1 + 2 + 5): SHG सहायक extras.
--
--    chatbot_agents     the office's own click-to-call agent list for the
--                       menu's "📞 एजेन्ट / हेल्पलाइन → 👥 एजेन्ट सूची"
--                       (admin/chatbot.php edits it). Empty = the old
--                       public agent directory answer, unchanged.
--    chatmenu_fab_on    the round 🚌 "सहायक" button on the website that
--                       opens the chat straight on the number menu
--                       (public, ships ON).
--
--  Safe to run twice.
--  ROLLBACK: UPDATE settings SET svalue = '0' WHERE skey = 'chatmenu_fab_on';
--            (DELETE FROM chatbot_agents = old agent answer; DROP TABLE chatbot_agents to remove)
-- =====================================================================

CREATE TABLE IF NOT EXISTS chatbot_agents (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    agent_id      INT UNSIGNED NULL,
    name          VARCHAR(100) NOT NULL,
    phone         VARCHAR(20)  NOT NULL,
    whatsapp      VARCHAR(20)  NULL,
    location      VARCHAR(100) NOT NULL,
    location_code VARCHAR(10)  NULL,
    is_available  TINYINT(1)   NOT NULL DEFAULT 1,
    sort_order    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_location (location_code),
    KEY idx_avail (is_available, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('chatmenu_fab_on', '1', 'bool', 'general', 'SHG सहायक: round 🚌 button on the website that opens the number menu', 1);
