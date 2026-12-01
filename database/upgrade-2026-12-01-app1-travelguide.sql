-- =====================================================================
--  upgrade-2026-12-01-app1-travelguide.sql  (app1 B1 / W2, 1 Dec 2026)
--
--  AI travel help in the website / app chat (includes/travelhelp.php,
--  hooked into api/ai-chat.php for customers only):
--   food / tea halts from route_halts, places to visit from the owner's own
--   list, Google directions to our offices / pickups, the bus phone, how to
--   install the app - answered locally, no AI call.
--
--  1. travel_guide_places - the owner's list per town (Admin -> AI travel
--     help, admin/travel-places.php). Shipped EMPTY: nothing is typed here
--     by us (owner rule "realistic only"). A town with no rows gets a
--     clearly labelled Google Maps search link instead.
--     (The older travel_places table is the /explore content list - a
--     different shape; it is only READ by the guide, never changed.)
--  2. Switch ai_travel_guide_on, shipped OFF (= the chat exactly as before).
--
--  Additive and safe to re-run.
-- =====================================================================

CREATE TABLE IF NOT EXISTS travel_guide_places (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  city       VARCHAR(80)  NOT NULL COMMENT 'town as customers say it - Nepalgunj, Rupaidiha, Lucknow',
  name       VARCHAR(160) NOT NULL,
  kind       ENUM('temple','sight','food','stay') NOT NULL DEFAULT 'sight',
  note_ne    VARCHAR(400) NULL,
  note_en    VARCHAR(400) NULL,
  lat        DECIMAL(10,7) NULL,
  lng        DECIMAL(10,7) NULL,
  maps_url   VARCHAR(500) NULL COMMENT 'https Google Maps link the owner pasted',
  is_active  TINYINT(1)   NOT NULL DEFAULT 1 COMMENT '0 = hidden from the chat, never deleted',
  sort       INT          NOT NULL DEFAULT 0,
  created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_tgp_city (is_active, city, sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('ai_travel_guide_on', '0', 'bool', 'general', 'Chat: AI travel help - meal halts, places to visit, directions, bus phone, app install (answered locally)', 0);
