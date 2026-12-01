-- =====================================================================
-- ops2 (owner 30 Nov 2026): BRANCH CASH - "दैनिक काउन्टर हिसाब · Daily counter account",
-- rebuilt INSIDE the system (includes/branchcash.php, admin/day-close.php, admin/branch-cash.php,
-- api/day-close.php). The other session's Drive "Counter Collection" app is NOT deployed: one shared
-- key reads every counter, "Approved" can be forged without the PIN, PIN 1234, no throttle.
--
-- The register figures are never typed: they are READ from the day book (CounterBook) and frozen
-- on the row at submit, exactly as CounterShift::closeDay() already does. People type only the
-- expenses, what they handed to the office, the cash they counted and their name.
--
-- 1. counter_day_close (u10) - extended, never replaced, so admin/reconcile.php, admin/day-memo.php,
--    admin/payment-center.php and the 21:30 office report keep reading it unchanged:
--      status          submitted -> verified -> approved, or returned (to the counter, with a reason).
--                      Existing rows stay 'submitted'. 'draft' is reserved: this release never stores a
--                      draft row (the readers above treat every row as a closed day); a day "in progress"
--                      is a day with lines and no row.
--      discount_inr    the discounts on the tickets that line sold (CounterBook 'discount', info only)
--      cod_collected_inr  the pay-at-boarding cash collected that day (CounterBook 'cod', already inside cash)
--      opening_cash    change float that was already in the drawer (optional, typed; desk money)
--      handed_over     SUM of the handover lines (desk money): cash / bank / UPI / Fonepay to the office
--      left_in_drawer  what SHOULD be in the drawer at close = opening + expected_cash - handed_over;
--                      variance = counted_cash - left_in_drawer (expected_cash keeps its u10 meaning:
--                      register drawer - expenses, so reconcile.php's drawer check stays right)
--      denominations   the note pad (JSON), when it was used
--      submitted_at / verified_* / approved_* / returned_* / return_reason - the check, who and when.
--                      Maker (closed_by) is never the checker (BranchCash::check).
--      client_uuid     UNIQUE: the phone's id for one submit, so a resend after lost signal is the same submit
--      version         +1 on every save, verify, approve and return (the board and the page send the
--                      version they saw; a stale one is refused)
-- 2. counter_day_lines - ONE row per expense or handover of a desk's day (day_key = counter_day_close.day_key,
--    by value, no FK: a line may exist before the day is submitted). Soft delete only (deleted_at).
--      category        expense kinds (BranchCash::CATEGORIES): diesel, toll, driver_allowance, helper,
--                      parking, police, border, repair, food, commission, office, tea, stationery,
--                      cleaning, refund, transport, other; 'handover' for a handover line
--      amount / currency / fx_rate / amount_inr / amount_desk - typed in the desk's own money; fx_rate =
--                      NPR per 1 INR used (NPR desks), frozen; amount_desk is what left the drawer
--      schedule_id / bus_id / trip_expense_id / trip_made - a BUS cost paid from the drawer is written ONCE
--                      as a trip_expenses row (TripExpense::add, so bus P&L counts it) and linked here, so
--                      the drawer and the P&L each count it exactly once. trip_made = 1: this line wrote
--                      that trip_expenses row (removing the line removes it); 0: the line only points at a
--                      cost entered elsewhere with paid_from_desk set
--      handover_method / handover_to / handover_to_admin_id - how and to whom the money went
-- 3. trip_expenses.paid_from_desk - the desk (or 'AG:<id>') whose drawer paid this bus cost.
--
-- Switches (settings): branch_cash_on (1), branch_cash_check_roles ('manager,accountant' - office roles
-- that, holding payments.verify, may verify / approve / return; super-admin always; a counter or an
-- agent never), branch_cash_alert_on (1 - a submitted day reaches the office bell, AlertBus report_ready).
--
-- Idempotent: ADD ... IF NOT EXISTS / CREATE ... IF NOT EXISTS / INSERT IGNORE. Never drops, never
-- changes an existing value. Apply:
--   mysql ... shari < database/upgrade-2026-11-30-ops2-branch-cash.sql
-- =====================================================================

ALTER TABLE counter_day_close
  ADD COLUMN IF NOT EXISTS status            ENUM('draft','submitted','verified','approved','returned') NOT NULL DEFAULT 'submitted',
  ADD COLUMN IF NOT EXISTS discount_inr      DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
  ADD COLUMN IF NOT EXISTS cod_collected_inr DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
  ADD COLUMN IF NOT EXISTS opening_cash      DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
  ADD COLUMN IF NOT EXISTS handed_over       DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
  ADD COLUMN IF NOT EXISTS left_in_drawer    DECIMAL(12,2)   NULL,
  ADD COLUMN IF NOT EXISTS denominations     VARCHAR(255)    NULL,
  ADD COLUMN IF NOT EXISTS submitted_at      DATETIME        NULL,
  ADD COLUMN IF NOT EXISTS verified_by       BIGINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS verified_at       DATETIME        NULL,
  ADD COLUMN IF NOT EXISTS approved_by       BIGINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS approved_at       DATETIME        NULL,
  ADD COLUMN IF NOT EXISTS returned_by       BIGINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS returned_at       DATETIME        NULL,
  ADD COLUMN IF NOT EXISTS return_reason     VARCHAR(255)    NULL,
  ADD COLUMN IF NOT EXISTS client_uuid       CHAR(36)        NULL,
  ADD COLUMN IF NOT EXISTS version           INT UNSIGNED    NOT NULL DEFAULT 1;

ALTER TABLE counter_day_close
  ADD UNIQUE KEY IF NOT EXISTS uq_day_close_uuid (client_uuid),
  ADD KEY IF NOT EXISTS idx_day_close_status (status, business_date);

CREATE TABLE IF NOT EXISTS counter_day_lines (
    id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    day_key              VARCHAR(48)     NOT NULL,              -- = counter_day_close.day_key ('YYYY-MM-DD|<desk or AG:id>')
    business_date        DATE            NOT NULL,
    desk_key             VARCHAR(24)     NOT NULL DEFAULT '',
    kind                 ENUM('expense','handover') NOT NULL,
    category             VARCHAR(24)     NOT NULL,              -- BranchCash::CATEGORIES key, or 'handover'
    amount               DECIMAL(12,2)   NOT NULL,              -- as typed, in `currency` (the desk's money)
    currency             CHAR(3)         NOT NULL DEFAULT 'INR',
    fx_rate              DECIMAL(10,4)   NULL,                  -- NPR per 1 INR used, frozen (NPR lines)
    amount_inr           DECIMAL(12,2)   NOT NULL,
    amount_desk          DECIMAL(12,2)   NOT NULL,              -- what left the drawer, in the drawer's money
    schedule_id          BIGINT UNSIGNED NULL,                  -- the trip of a bus cost
    bus_id               BIGINT UNSIGNED NULL,
    trip_expense_id      BIGINT UNSIGNED NULL,                  -- the ONE trip_expenses row of a bus cost
    trip_made            TINYINT(1)      NOT NULL DEFAULT 0,    -- 1 = this line wrote that trip_expenses row
    handover_method      ENUM('cash','bank','upi','fonepay') NULL,
    handover_to          VARCHAR(120)    NULL,
    handover_to_admin_id BIGINT UNSIGNED NULL,
    note                 VARCHAR(255)    NULL,
    client_uuid          CHAR(36)        NULL,                  -- the phone's id for this line (offline resend = same line)
    created_by           BIGINT UNSIGNED NULL,
    created_at           DATETIME        NOT NULL,
    deleted_at           DATETIME        NULL,                  -- soft delete only
    deleted_by           BIGINT UNSIGNED NULL,
    UNIQUE KEY uq_day_line_uuid (client_uuid),
    KEY idx_day_line_key (day_key, deleted_at),
    KEY idx_day_line_date (business_date, kind),
    KEY idx_day_line_trip (trip_expense_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE trip_expenses
  ADD COLUMN IF NOT EXISTS paid_from_desk VARCHAR(24) NULL;

ALTER TABLE trip_expenses
  ADD KEY IF NOT EXISTS ix_expense_paid_desk (paid_from_desk, created_at);

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('branch_cash_on',          '1',                  'bool',   'agent', 'Branch cash: counters file the day account (admin/day-close.php), the head office verifies / approves (admin/branch-cash.php)', 0),
  ('branch_cash_check_roles', 'manager,accountant', 'string', 'agent', 'Branch cash: office roles that, holding payments.verify, may verify / approve / return a day (super-admin always; never counter / agent)', 0),
  ('branch_cash_alert_on',    '1',                  'bool',   'agent', 'Branch cash: a submitted day reaches the office bell (AlertBus report_ready)', 0);
