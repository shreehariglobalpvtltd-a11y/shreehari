-- =====================================================================
-- 30 Nov 2026 (journey1, owner): "टिकट पछि यात्रा सुरु भएको थाहा पाएर
-- सूचना दिने; बस ढिलो भए अपडेट; बसभित्रका यात्रुलाई हरेक ठाउँको अपडेट
-- (अर्को स्टप, खाना बिसौनी, बोर्डर); परिवारलाई पनि".
--
-- includes/journeynotify.php (JourneyNotify::run, from cron/eta-alerts.php
-- every 3 min) tells each passenger ONCE per event, and ONLY from a fresh
-- real GPS fix of the coach or a real driver tap - nothing without data.
--
--   journey_notices        one row per (booking, trip, event, key). The row
--                          is CLAIMED (INSERT IGNORE on the UNIQUE key)
--                          before anything is sent, so an overlapping cron
--                          run or a repeated driver tap can never send twice.
--   push_subscriptions.via 'track' = this phone turned on alerts from the
--                          family track link (Ticket::trackToken). Such a
--                          phone hears started / late / drop_near / reached
--                          of that ticket only - not the on-board halt and
--                          border notices. NULL = as before.
--
-- Settings (INSERT IGNORE, an owner's value is never overwritten):
--   journey_notify_on        1   master switch (still sends nothing without real GPS)
--   journey_started_on       1   "your bus has started" (GPS: moving / left the origin)
--   journey_late_on          1   "bus about N min late" (GPS pace or driver delay tap)
--   journey_late_min         30  minutes late before anyone is told (then every +30)
--   journey_halt_on          1   meal / tea / rest halt: next, arrived, leaving soon
--   journey_border_on        1   "border near: keep ID ready"
--   journey_drop_on          1   "your stop is near" + "reached"
--   journey_drop_min         10  minutes before the drop for "your stop is near"
--   journey_wa_fallback_on   1   free WhatsApp text ONLY when no push reached the
--                                passenger AND their 24 h window is open (never a
--                                paid template from this notifier)
--   journey_night_silent_on  1   23:00-05:00: halt notices arrive without sound
--                                (the "bus leaves soon" call still rings)
--
-- Idempotent (CREATE TABLE IF NOT EXISTS, ADD COLUMN IF NOT EXISTS,
-- INSERT IGNORE). Never drops, never changes an existing row. Apply:
--   mysql ... shari < database/upgrade-2026-11-30-journey1-notify.sql
-- =====================================================================

CREATE TABLE IF NOT EXISTS `journey_notices` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `booking_id`  BIGINT UNSIGNED NOT NULL,
  `schedule_id` BIGINT UNSIGNED NOT NULL,
  `event`       VARCHAR(24)     NOT NULL COMMENT 'started | late | halt_next | halt_on | halt_end | border_near | drop_near | reached',
  `ekey`        VARCHAR(32)     NOT NULL DEFAULT '' COMMENT 'late bucket, halt id ...',
  `channels`    VARCHAR(32)     NULL COMMENT 'push / wa / none',
  `ok`          TINYINT(1)      NULL,
  `detail`      VARCHAR(191)    NULL,
  `created_at`  DATETIME        NOT NULL COMMENT 'claim time (the run clock)',
  `sent_at`     DATETIME        NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_journey_notice` (`booking_id`, `schedule_id`, `event`, `ekey`),
  KEY `ix_journey_notice_sched` (`schedule_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `push_subscriptions`
  ADD COLUMN IF NOT EXISTS `via` VARCHAR(12) NULL DEFAULT NULL COMMENT 'journey1: track = subscribed from the family track link';

INSERT IGNORE INTO `settings` (`skey`, `svalue`, `stype`, `sgroup`, `label`, `is_public`) VALUES
  ('journey_notify_on',       '1',  'bool', 'journey', 'यात्राको लाइभ सूचना (GPS भए मात्र) · Live journey notices (only with real GPS)', 0),
  ('journey_started_on',      '1',  'bool', 'journey', 'बस हिँड्यो भन्ने सूचना · "Your bus has started"', 0),
  ('journey_late_on',         '1',  'bool', 'journey', 'बस ढिलो भएको सूचना · "Bus is late" notice', 0),
  ('journey_late_min',        '30', 'int',  'journey', 'यति मिनेट ढिलो भएपछि मात्र भन्ने · Tell after this many minutes late', 0),
  ('journey_halt_on',         '1',  'bool', 'journey', 'खाना / चिया बिसौनीको सूचना · Meal / tea halt notices', 0),
  ('journey_border_on',       '1',  'bool', 'journey', 'बोर्डर नजिक: ID तयार राख्नुहोस् · "Border near: keep ID ready"', 0),
  ('journey_drop_on',         '1',  'bool', 'journey', 'ओर्लने ठाउँ नजिक / पुग्यो · "Your stop is near" / "Reached"', 0),
  ('journey_drop_min',        '10', 'int',  'journey', 'ओर्लने ठाउँ यति मिनेट बाँकी हुँदा भन्ने · Minutes before the drop', 0),
  ('journey_wa_fallback_on',  '1',  'bool', 'journey', 'पुस नपुगे २४ घण्टाभित्र फ्री WhatsApp · Free WhatsApp (24 h window) when no push reached', 0),
  ('journey_night_silent_on', '1',  'bool', 'journey', 'राति ११ देखि ५ सम्म बिसौनी सूचना आवाज बिना · Night 23-05: halt notices without sound', 0);
