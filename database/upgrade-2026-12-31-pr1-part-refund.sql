-- pr1 (31 Dec 2026): refunds.kind - 'cancel' = the refund of a cancellation (every row so far);
-- 'over' = extra money given back on a ticket that stays valid (RefundDesk::giveBack).
-- Additive, safe to run twice. Without it the new card is hidden and nothing else changes.
-- Rollback: put the old files back; the column can stay.
ALTER TABLE refunds ADD COLUMN IF NOT EXISTS kind VARCHAR(12) NOT NULL DEFAULT 'cancel' AFTER payment_id;
