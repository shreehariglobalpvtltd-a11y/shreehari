-- =====================================================================
-- 1 Dec 2026 (waai1, owner): "AiSensy PRO kinē - AI agent lai sabai kaam
-- deu: reminder aafai, manche jasto kura, notes, sikne, review".
--
--   wa_customer_notes  what a customer ASKED the bot to remember
--                      ("yaad rakha: window seat"); "notes mitau" deletes.
--                      includes/wamemory.php (wa_memory_on).
--   wa_trip_reviews    one row per booking = the claim for the "how was
--                      your trip?" ask after arrival + the answer.
--                      includes/wareview.php (wa_review_on).
--
-- Both classes also CREATE TABLE IF NOT EXISTS on first use; this file is
-- the record. Settings: none inserted - every new switch defaults OFF in
-- code (wa_memory_on, wa_review_on, wa_pay_nudge_on) and is turned on from
-- admin/wa-ai-agent.php by the owner.
-- =====================================================================

CREATE TABLE IF NOT EXISTS wa_customer_notes (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    phone VARCHAR(20) NOT NULL,
    note VARCHAR(255) NOT NULL,
    source VARCHAR(20) NOT NULL DEFAULT 'customer',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_phone (phone),
    KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS wa_trip_reviews (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id INT UNSIGNED NOT NULL,
    pnr VARCHAR(40) NOT NULL DEFAULT '',
    phone VARCHAR(20) NOT NULL DEFAULT '',
    status VARCHAR(12) NOT NULL DEFAULT 'claim',
    detail VARCHAR(60) NOT NULL DEFAULT '',
    stars TINYINT UNSIGNED NULL,
    comment VARCHAR(500) NOT NULL DEFAULT '',
    ticket_id INT UNSIGNED NULL,
    asked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    rated_at DATETIME NULL,
    UNIQUE KEY uq_booking (booking_id),
    KEY idx_phone (phone, asked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
