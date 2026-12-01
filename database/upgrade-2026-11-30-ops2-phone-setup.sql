-- =====================================================================
-- 30 Nov 2026 (ops2, owner): "फोन तयार गर्नुहोस् · Phone setup" - one time for every
-- clerk, agent and office user, so the call-style ring (includes/alertbus.php) really
-- reaches their phone: allow notifications, "Ring on this phone", one tap to unlock the
-- sound, location (agents), and a TEST RING the person answers with "देखेँ · Seen".
--
-- admin/phone-setup.php       the page (class StaffPhoneSetup lives at its top)
-- api/alert-push.php          action 'test' (rings ONLY that person: src_key 'test:'),
--                             GET ?setup=1 (status; '&for=<id>' for the office)
-- admin/alert-settings.php    the office readiness board + "send test ring" per person
-- assets/js/admin-ring.js     opens the page once after login while not ready; a
--                             one-line nudge on a browser that does not ring
--
-- staff_phone_ready: ONE row per staff member, written only when that person (or the
-- office for them) sent a test ring or chose "don't ask for 7 days". Never blocks a
-- login - a missing row simply means "not set up yet".
--   phone_ready_at      the first time this person answered a test ring (setup done)
--   last_test_*         the newest test ring: which alert, when, who pressed it, and
--                       when / how / which test was last answered (copied from
--                       alert_events.acked_at / ack_via, so the board keeps it after the
--                       alert log is pruned)
--   skip_until          "७ दिन नसोध्नुहोस् · Don't ask for 7 days" - no auto-open before
--
-- Settings (INSERT IGNORE, an owner's value is never overwritten):
--   phone_setup_on   1   open the page once after login until the phone is ready, and
--                        show the nudge line (0 = the page still works, nothing opens
--                        or nudges by itself)
--
-- Idempotent (CREATE TABLE IF NOT EXISTS, INSERT IGNORE). Never drops, never changes an
-- existing row. Needs upgrade-2026-11-26-fx1-alertbus.sql (alert_events). Apply:
--   mysql ... shari < database/upgrade-2026-11-30-ops2-phone-setup.sql
-- =====================================================================

CREATE TABLE IF NOT EXISTS `staff_phone_ready` (
  `admin_id`           BIGINT UNSIGNED NOT NULL,
  `phone_ready_at`     DATETIME        NULL DEFAULT NULL COMMENT 'first answered test ring = phone setup done',
  `last_test_alert_id` BIGINT UNSIGNED NULL DEFAULT NULL COMMENT 'alert_events.id of the newest test ring (src_key test:<admin>:ps...)',
  `last_test_sent_at`  DATETIME        NULL DEFAULT NULL,
  `last_test_sent_by`  BIGINT UNSIGNED NULL DEFAULT NULL COMMENT 'admins.id who pressed it: the person, or the office',
  `last_test_ack_at`   DATETIME        NULL DEFAULT NULL COMMENT 'when a test ring was last answered (Seen)',
  `last_test_ack_via`  VARCHAR(12)     NULL DEFAULT NULL COMMENT 'panel | push',
  `last_test_ack_alert` BIGINT UNSIGNED NULL DEFAULT NULL COMMENT 'the test ring that Seen belongs to (= last_test_alert_id: the newest one is answered)',
  `skip_until`         DATETIME        NULL DEFAULT NULL COMMENT 'do not open the page by itself before this',
  `updated_at`         DATETIME        NOT NULL,
  PRIMARY KEY (`admin_id`),
  KEY `ix_spr_alert` (`last_test_alert_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('phone_setup_on', '1', 'bool', 'alerts', 'Phone setup: open admin/phone-setup.php once after login until this person''s phone rings and a test ring was answered, and show a one-line nudge on a browser that does not ring (off = the page still works, nothing opens by itself)', 0);
