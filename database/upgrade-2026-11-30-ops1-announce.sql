-- =====================================================================
-- 30 Nov 2026 (ops1, owner): "बस ड्राइभर, कार्यालय र काउन्टरले यात्रुलाई
-- लाइभ खबर दिइरहोस् — खाना बिसौनी, चिया, ढिला, बसमा फर्कनुहोस्, बोर्डर;
-- यात्रुको मोबाइल बज्ने र भाइब्रेट हुने".
--
-- includes/journeynotify.php JourneyNotify::announce() - a crew member
-- (driver app, api/driver.php action=announce), the office or a counter
-- (admin/bus-control.php "Tell passengers", admin/api/trip-announce.php)
-- taps or types ONE announcement for a departure; the passengers of that
-- departure's confirmed bookings hear it (web push that rings + vibrates;
-- free WhatsApp text only inside the 24 h window when no push reached).
--
-- REALISTIC ONLY: a row exists only because a named person sent it -
-- by_type / by_id / by_name say who. Nothing here is ever invented by code.
--
--   trip_announcements   one row per announcement (kind, minutes, text, who,
--                        and how many passengers it reached). The passenger
--                        track page (WhereIs::status announcements) reads the
--                        last 6 hours of its own departure.
--   journey_notices      (journey1) each passenger is claimed once per
--                        announcement: event 'ann', ekey = the announcement id.
--
-- Settings (INSERT IGNORE, an owner's value is never overwritten):
--   trip_announce_on   1   crew / office / counter may send announcements
--
-- Idempotent (CREATE TABLE IF NOT EXISTS, INSERT IGNORE). Never drops,
-- never changes an existing row. Needs the journey1 migration
-- (upgrade-2026-11-30-journey1-notify.sql) for journey_notices. Apply:
--   mysql ... shari < database/upgrade-2026-11-30-ops1-announce.sql
-- =====================================================================

CREATE TABLE IF NOT EXISTS `trip_announcements` (
  `id`          BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `schedule_id` BIGINT UNSIGNED  NOT NULL,
  `kind`        VARCHAR(16)      NOT NULL COMMENT 'meal | tea | toilet | fuel | late | board_back | border | halt_over | custom',
  `minutes`     SMALLINT UNSIGNED NULL,
  `text`        VARCHAR(200)     NULL COMMENT 'what the sender typed (max 160 chars, no links / phone numbers)',
  `by_type`     VARCHAR(10)      NOT NULL COMMENT 'crew | office | counter',
  `by_id`       BIGINT UNSIGNED  NOT NULL DEFAULT 0 COMMENT 'drivers.id (crew) or admins.id',
  `by_name`     VARCHAR(120)     NOT NULL DEFAULT '',
  `sent`        INT UNSIGNED     NOT NULL DEFAULT 0 COMMENT 'passengers reached (push or WhatsApp)',
  `push`        INT UNSIGNED     NOT NULL DEFAULT 0,
  `wa`          INT UNSIGNED     NOT NULL DEFAULT 0,
  `created_at`  DATETIME         NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_trip_ann_sched` (`schedule_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `settings` (`skey`, `svalue`, `stype`, `sgroup`, `label`, `is_public`) VALUES
  ('trip_announce_on', '1', 'bool', 'journey', 'बस स्टाफ / कार्यालयबाट यात्रुलाई सूचना · Crew / office announcements to passengers', 0);
