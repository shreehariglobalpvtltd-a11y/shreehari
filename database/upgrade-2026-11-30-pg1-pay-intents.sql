-- =====================================================================
--  pg1 (30 Nov 2026): pay_intents - one row per ONLINE payment attempt the
--  system can ask the bank about (ICICI hosted sale page / in-page UPI QR
--  today; a later provider - PhonePe PG, Paytm, Amazon Pay, BHIM collect -
--  writes the same row). The pay page polls it; the server asks the bank's
--  Status Check at most once every few seconds per row.
--  Safe to run twice. Nothing reads it until the table exists.
-- =====================================================================
CREATE TABLE IF NOT EXISTS pay_intents (
    id            INT UNSIGNED  NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id    INT UNSIGNED  NULL,
    provider      VARCHAR(20)   NOT NULL,
    kind          VARCHAR(12)   NOT NULL,
    ref           VARCHAR(40)   NOT NULL,
    amount        DECIMAL(12,2) NOT NULL,
    currency      CHAR(3)       NOT NULL DEFAULT 'INR',
    upi           VARCHAR(600)  NULL,
    state         ENUM('open','paid','failed','expired') NOT NULL DEFAULT 'open',
    env           VARCHAR(12)   NOT NULL DEFAULT 'uat',
    checks        INT UNSIGNED  NOT NULL DEFAULT 0,
    last_check_at DATETIME      NULL,
    last_code     VARCHAR(20)   NULL,
    expires_at    DATETIME      NULL,
    created_by    INT UNSIGNED  NULL,
    created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME      NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pay_intents_ref (ref),
    KEY idx_pay_intents_booking (booking_id, state, created_at),
    KEY idx_pay_intents_state (state, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
