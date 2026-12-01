-- =====================================================================
-- 2 Dec 2026 (wc1 B7, owner): "marketing Nepali ma, chad-parva anusar,
-- ek jana lai din ma ek choti matra."
--
--   festival_days      the festival calendar (admin/festivals.php): AD date with the
--                      BS date shown beside it, Nepali / Hindi / English names, a
--                      travel window per festival and a VERIFIED flag. Only verified
--                      rows with a date are ever used (autopilot, promo push, strip).
--                      Seed rows are the builder's best knowledge, ALL verified = 0:
--                      the owner checks each one against the patro and ticks it.
--   promo_push_log     one row per offer push (cron/promo-push.php); with the two
--                      WhatsApp marketing books it is what MkTouch reads to keep
--                      "one promo per person per day".
--
--   festival_cal_on      0  autopilot reads festival_days (verified rows) instead of
--                           the mk_auto_festivals text; empty -> the old text as today
--   mk_touch_guard_on    0  one-promo-a-day guard for the WhatsApp senders. NOT ACTIVE
--                           yet: no WhatsApp sender reads it (MkTouch::WA_HOOKS_WIRED);
--                           the push sender always applies MkTouch regardless
--   promo_push_on        0  cron/promo-push.php sends offer push (opted-in phones only)
--   promo_push_daily_cap 200, promo_push_gap_days 3, promo_push_from 10, promo_push_to 19
--
-- Idempotent (CREATE TABLE IF NOT EXISTS, INSERT IGNORE). Apply:
--   mysql ... shari < database/upgrade-2026-12-02-fest-calendar.sql
-- =====================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS festival_days (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  slug            VARCHAR(40)  NOT NULL COMMENT 'name-year, e.g. dashain-2027',
  name_ne         VARCHAR(80)  NOT NULL,
  name_hi         VARCHAR(80)  NOT NULL DEFAULT '',
  name_en         VARCHAR(80)  NOT NULL DEFAULT '',
  ad_date         DATE         NULL COMMENT 'main day (AD); NULL = owner still has to fill it',
  region          ENUM('all','NP','IN') NOT NULL DEFAULT 'all',
  go_days_before  TINYINT UNSIGNED NOT NULL DEFAULT 20 COMMENT 'invite home this many days before (0 = greeting only)',
  back_days_after TINYINT UNSIGNED NOT NULL DEFAULT 14 COMMENT 'invite back to Gujarat up to this many days after',
  verified        TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = owner checked the date on the patro; 0 = never used',
  note            VARCHAR(255) NOT NULL DEFAULT '',
  updated_by      INT UNSIGNED NULL,
  updated_at      DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_festival_slug (slug),
  KEY ix_festival_date (verified, ad_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS promo_push_log (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  endpoint_hash CHAR(64)     NOT NULL COMMENT 'push_subscriptions.endpoint_hash',
  phone10       VARCHAR(10)  NULL,
  promo_id      INT UNSIGNED NULL COMMENT 'promo_items.id',
  channel       VARCHAR(10)  NOT NULL DEFAULT 'push',
  state         ENUM('sent','failed') NOT NULL DEFAULT 'sent',
  http          SMALLINT UNSIGNED NULL,
  sent_at       DATETIME     NOT NULL,
  PRIMARY KEY (id),
  KEY ix_ppl_sent (sent_at),
  KEY ix_ppl_endpoint (endpoint_hash, sent_at),
  KEY ix_ppl_phone (phone10, sent_at),
  KEY ix_ppl_promo (promo_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('festival_cal_on',      '0',   'bool', 'marketing', 'AI marketing reads the festival calendar (verified dates only) instead of the old text list', 0),
  ('mk_touch_guard_on',    '0',   'bool', 'marketing', 'One promo per person per day across WhatsApp marketing books and offer push', 0),
  ('promo_push_on',        '0',   'bool', 'marketing', 'Send offer push to phones that opted in to offers (cron/promo-push.php)', 0),
  ('promo_push_daily_cap', '200', 'int',  'marketing', 'Offer push: most phones per day', 0),
  ('promo_push_gap_days',  '3',   'int',  'marketing', 'Offer push: days between two offers to the same phone', 0),
  ('promo_push_from',      '10',  'int',  'marketing', 'Offer push: first hour of the day (IST)', 0),
  ('promo_push_to',        '19',  'int',  'marketing', 'Offer push: stop at this hour (IST)', 0);

-- Seed: best knowledge on 1 Dec 2026, every row verified = 0. Moon festivals move by a day
-- between Nepal and India and between patros - the owner fills / ticks them.
INSERT IGNORE INTO festival_days (slug, name_ne, name_hi, name_en, ad_date, region, go_days_before, back_days_after, verified, note, updated_at) VALUES
  ('dashain-2026',         'दशैं (विजया दशमी)',      'दशहरा (विजयादशमी)',         'Dashain (Vijaya Dashami)',          '2026-10-21', 'all', 20, 14, 0, 'मालिकले मिति जाँच्नु पर्छ · पुरानो सूचीबाट', NOW()),
  ('tihar-2026',           'तिहार (लक्ष्मी पूजा)',    'दीपावली',                   'Tihar / Deepawali',                 '2026-11-08', 'all', 15, 14, 0, 'मालिकले मिति जाँच्नु पर्छ · पुरानो सूचीबाट', NOW()),
  ('chhath-2026',          'छठ',                     'छठ पूजा',                   'Chhath',                            '2026-11-15', 'all', 10, 14, 0, 'मालिकले मिति जाँच्नु पर्छ · पुरानो सूचीबाट', NOW()),
  ('tamu-lhosar-2026',     'तमु ल्होसार',             'तमु ल्होसार',                'Tamu Lhosar',                       '2026-12-30', 'NP',  10,  7, 0, 'मालिकले मिति जाँच्नु पर्छ · पुष १५ २०८३', NOW()),
  ('maghe-sankranti-2027', 'माघे संक्रान्ति',          'मकर संक्रांति / उत्तरायण',     'Maghe Sankranti / Makar Sankranti', '2027-01-14', 'all', 10,  7, 0, 'मालिकले मिति जाँच्नु पर्छ · माघ १ २०८३', NOW()),
  ('sonam-lhosar-2027',    'सोनाम ल्होसार',           'सोनाम ल्होसार',              'Sonam Lhosar',                      '2027-02-07', 'NP',  10,  7, 0, 'मालिकले मिति जाँच्नु पर्छ · चन्द्र पात्रो, अनुमानित', NOW()),
  ('eid-ul-fitr-2027',     'इद (इदुल फित्र)',         'ईद-उल-फ़ित्र',                'Eid al-Fitr',                       '2027-03-10', 'all', 10,  7, 0, 'मालिकले मिति जाँच्नु पर्छ · चन्द्र दर्शन अनुसार, अनुमानित', NOW()),
  ('holi-2027',            'होली (फागु पूर्णिमा)',     'होली',                      'Holi',                              '2027-03-22', 'all', 12, 10, 0, 'मालिकले मिति जाँच्नु पर्छ · तराई/भारत; पहाडमा एक दिन अघि', NOW()),
  ('nepali-new-year-2084', 'नयाँ वर्ष २०८४',          'नेपाली नव वर्ष २०८४',         'Nepali New Year 2084',              '2027-04-14', 'NP',   7,  7, 0, 'मालिकले मिति जाँच्नु पर्छ · बैशाख १ २०८४', NOW()),
  ('eid-ul-adha-2027',     'बकर इद',                 'ईद-उल-अज़हा (बकरीद)',         'Eid al-Adha',                       '2027-05-17', 'all', 10,  7, 0, 'मालिकले मिति जाँच्नु पर्छ · चन्द्र दर्शन अनुसार, अनुमानित', NOW()),
  ('teej-2027',            'हरितालिका तीज',           'हरतालिका तीज',               'Haritalika Teej',                   '2027-09-03', 'all', 12,  7, 0, 'मालिकले मिति जाँच्नु पर्छ · चन्द्र पात्रो, अनुमानित', NOW()),
  ('navratri-2027',        'घटस्थापना (नवरात्रि)',      'नवरात्रि',                   'Navratri (Ghatasthapana)',          '2027-09-30', 'all',  0,  0, 0, 'मालिकले मिति जाँच्नु पर्छ · शुभकामना मात्र, यात्रा दशैंले बोक्छ', NOW()),
  ('dashain-2027',         'दशैं (विजया दशमी)',      'दशहरा (विजयादशमी)',         'Dashain (Vijaya Dashami)',          '2027-10-09', 'all', 20, 14, 0, 'मालिकले मिति जाँच्नु पर्छ · चन्द्र पात्रो, अनुमानित', NOW()),
  ('tihar-2027',           'तिहार (लक्ष्मी पूजा)',    'दीपावली',                   'Tihar / Deepawali',                 '2027-10-29', 'all', 15, 14, 0, 'मालिकले मिति जाँच्नु पर्छ · चन्द्र पात्रो, अनुमानित', NOW()),
  ('chhath-2027',          'छठ',                     'छठ पूजा',                   'Chhath',                            '2027-11-04', 'all', 10, 14, 0, 'मालिकले मिति जाँच्नु पर्छ · चन्द्र पात्रो, अनुमानित', NOW());
