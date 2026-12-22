-- =====================================================================
--  upgrade-2026-12-23-tkt.sql  -  release-20261222-tkt
--
--  ADDITIVE and IDEMPOTENT: run it as often as you like. It adds
--  columns only where they are missing. No row is read, changed or deleted.
--
--  Why: admin/bookings.php, admin/agents.php and admin/agent.php read these
--  columns. PRODUCTION already has all of them (checked 22 Dec 2026), so there the
--  first two statements do nothing; the last one adds one empty column. A fresh install / staging / CI database built from the
--  .sql files did not, and the Tickets register answered 500.
--
--  ROLLBACK: none needed - an unused column is harmless and the previous
--  release reads the same columns. Do NOT drop them on production:
--  they hold luggage tags, border-ID ticks and the agent hierarchy.
-- =====================================================================
ALTER TABLE bookings
  ADD COLUMN IF NOT EXISTS sub_agent_admin_id BIGINT UNSIGNED NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS parent_agent_id BIGINT UNSIGNED NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS parcel_tag VARCHAR(50) NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS border_id_verified TINYINT(1) NOT NULL DEFAULT 0;

ALTER TABLE admin_profiles
  ADD COLUMN IF NOT EXISTS parent_agent_id BIGINT UNSIGNED NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS assigned_bus_id BIGINT UNSIGNED NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS monthly_salary DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  ADD COLUMN IF NOT EXISTS duty_status ENUM('on_duty','off_duty','on_leave') NOT NULL DEFAULT 'on_duty';

-- The crew's "did not come" mark from the driver app (includes/crewboard.php).
-- NEW on production too. Until this line has run the app simply hides nothing
-- and answers "not ready yet" to a no-show tap; boarding works without it.
ALTER TABLE booking_passengers
  ADD COLUMN IF NOT EXISTS no_show_at DATETIME NULL DEFAULT NULL;
