-- =====================================================================
--  cb1 (owner 12 Dec 2026): SHG सहायक — the number-menu chatbot for the
--  website chat and WhatsApp, with हिसाब-किताब for staff (includes/chatmenu.php,
--  api/chatbot.php, admin/chatbot.php). Rule-based, no AI cost.
--
--    chatbot_sessions  where each chat is in the menu (web "w:<id>", WhatsApp "wa:<number>")
--    chatbot_messages  the local usage log (admin/chatbot.php counts), kept 120 days
--    chatbot_faq       the office's own extra questions shown under ❓ FAQ
--
--    chatmenu_on        website chat "📋 मेनु"            (ships ON)
--    chatmenu_wa_on     WhatsApp "0" / "सहायक" number menu (ships ON)
--    chatmenu_hisab_on  staff 📒 हिसाब in the menu         (ships ON; also needs hisab_bot_on)
--
--  Safe to run twice.
--  ROLLBACK: UPDATE settings SET svalue = '0' WHERE skey IN ('chatmenu_on','chatmenu_wa_on');
--            (tables can stay; DROP TABLE chatbot_messages, chatbot_sessions, chatbot_faq to remove)
-- =====================================================================

CREATE TABLE IF NOT EXISTS chatbot_sessions (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    session_id     VARCHAR(80)  NOT NULL,
    admin_id       INT UNSIGNED NULL,
    phone          VARCHAR(20)  NOT NULL DEFAULT '',
    lang           VARCHAR(4)   NOT NULL DEFAULT 'ne',
    current_state  VARCHAR(50)  NOT NULL DEFAULT 'main',
    state_data     TEXT         NULL,
    last_active    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    messages_count INT UNSIGNED NOT NULL DEFAULT 0,
    source         ENUM('web','whatsapp','app') NOT NULL DEFAULT 'web',
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_session (session_id),
    KEY idx_last_active (last_active),
    KEY idx_phone (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chatbot_messages (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    session_id   VARCHAR(80) NOT NULL,
    direction    ENUM('in','out') NOT NULL,
    message_type ENUM('text','button','booking','call','system') NOT NULL DEFAULT 'text',
    content      TEXT NOT NULL,
    state_at     VARCHAR(50) NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_session (session_id),
    KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chatbot_faq (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    question_ne VARCHAR(255) NOT NULL,
    question_hi VARCHAR(255) NULL,
    question_en VARCHAR(255) NULL,
    answer_ne   TEXT NOT NULL,
    answer_hi   TEXT NULL,
    answer_en   TEXT NULL,
    sort_order  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    is_active   TINYINT(1) NOT NULL DEFAULT 1,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('chatmenu_on',       '1', 'bool', 'general',  'SHG सहायक: website chat number menu (📋 मेनु) - rule-based, no AI cost', 0),
  ('chatmenu_wa_on',    '1', 'bool', 'whatsapp', 'SHG सहायक: WhatsApp number menu ("0" / "सहायक") - fares, timings, PNR, agents, FAQ, staff हिसाब', 0),
  ('chatmenu_hisab_on', '1', 'bool', 'reports',  'SHG सहायक: staff 📒 हिसाब-किताब inside the menu (read-only, own figures; office sees all)', 0);
