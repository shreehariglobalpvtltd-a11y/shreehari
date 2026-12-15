-- =====================================================================
--  p1 (14 Dec 2026, P4-2 / P4-6): the refund desk's own trail.
--
--  Rollback: nothing reads this table except includes/refunddesk.php and
--            admin/refunds.php. To undo, deploy the previous admin/refunds.php
--            (it never reads `refunds`); the table can stay. Only if the
--            owner explicitly wants it gone: DROP TABLE refunds;
--            (never dropped by any script).
--
--  One row per refund DECISION on a booking, written only by RefundDesk
--  (includes/refunddesk.php), only from an admin click on admin/refunds.php:
--
--    approved  the owner approved the amount; the money has not left yet
--    paid      the money went back - method + (for UPI / bank / gateway /
--              eSewa) the transfer's UTR, unique per method
--    failed    reserved for a transfer that bounced (set by hand only)
--    denied    the owner declined, with the reason in `note`
--
--  bookings.refund_* stays the summary every report reads (pending /
--  processed / denied); RefundDesk keeps it in step in the same transaction.
--  Nothing here moves money: no gateway call, no cron, no bulk action.
--
--  Additive and idempotent: safe to run twice.
-- =====================================================================

CREATE TABLE IF NOT EXISTS refunds (
    id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    booking_id         BIGINT UNSIGNED NOT NULL,
    payment_id         BIGINT UNSIGNED NULL DEFAULT NULL,
    amount             DECIMAL(10,2)   NOT NULL DEFAULT 0.00,
    method             VARCHAR(20)     NULL DEFAULT NULL,
    utr                VARCHAR(40)     NULL DEFAULT NULL,
    gateway_refund_id  VARCHAR(60)     NULL DEFAULT NULL,
    status             ENUM('approved','paid','failed','denied') NOT NULL DEFAULT 'approved',
    approved_by        BIGINT UNSIGNED NULL DEFAULT NULL,
    approved_at        DATETIME        NULL DEFAULT NULL,
    paid_by            BIGINT UNSIGNED NULL DEFAULT NULL,
    paid_at            DATETIME        NULL DEFAULT NULL,
    note               VARCHAR(255)    NULL DEFAULT NULL,
    created_at         TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         TIMESTAMP       NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_refunds_method_utr (method, utr),
    KEY idx_refunds_booking (booking_id, status),
    KEY idx_refunds_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
