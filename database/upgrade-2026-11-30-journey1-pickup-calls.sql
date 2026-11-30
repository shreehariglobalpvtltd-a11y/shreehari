-- journey1 (owner 30 Nov 2026, #56a): "३० मिनेट अगाडि यात्रुलाई फोन · Call pickup passengers 30 min before".
-- About pickup_call_minutes before the bus reaches a pickup point, the agent who sold the ticket (own
-- bookings), the counter desk of that town (counter_locations.default_from) or the office gets ONE ring
-- (AlertBus event 'pickup_call', LOUD) and a call list on admin/pickup-calls.php: name, seats, Call,
-- WhatsApp, and Coming / No answer / Not coming / Wrong number. includes/pickupcalls.php; cron/pickup-calls.php.
--
--   pickup_call_tasks  ONE row per bus departure + pickup town + owner (owner_key 'a:<adminId>' = an agent,
--                      'd:<DESK>' = a counter desk, 'office'). NULLs never collide in a UNIQUE key, so the
--                      owner is spelled out in owner_key. booking_ids = the JSON list of this task's bookings
--                      (a booking is in at most one task of a stop). basis says where the minutes came from:
--                      'gps' = a fresh live fix of this coach, 'timetable' = the timetable + the bus's
--                      delay_minutes (always shown as "तालिका अनुसार · by timetable", never as live).
--                      Closed (closed_at) when every booking is marked or boarded, the bus passed the stop,
--                      or an hour after the expected time.
--   pickup_call_marks  ONE row per task + booking: the caller's mark (status NULL = not marked yet, the row
--                      then only remembers the passenger push), who marked it and when. History: audit_logs.
-- The code checks that both tables exist (PickupCalls::ready()), so nothing breaks before this runs.
CREATE TABLE IF NOT EXISTS pickup_call_tasks (
    id                INT UNSIGNED      NOT NULL AUTO_INCREMENT PRIMARY KEY,
    schedule_id       BIGINT UNSIGNED   NOT NULL,
    route_id          BIGINT UNSIGNED   NOT NULL,
    travel_date       DATE              NOT NULL,
    stop_key          VARCHAR(60)       NOT NULL,
    stop_name         VARCHAR(191)      NOT NULL,
    owner_key         VARCHAR(40)       NOT NULL,
    assignee_admin_id BIGINT UNSIGNED   NULL,
    desk_code         VARCHAR(16)       NULL,
    booking_ids       TEXT              NOT NULL,
    due_at            DATETIME          NOT NULL,
    tt_at             DATETIME          NULL,
    basis             ENUM('gps','timetable') NOT NULL DEFAULT 'timetable',
    eta_min           SMALLINT          NOT NULL DEFAULT 0,
    fix_age_sec       INT UNSIGNED      NULL,
    alert_id          BIGINT UNSIGNED   NULL,
    created_at        DATETIME          NOT NULL,
    updated_at        DATETIME          NOT NULL,
    closed_at         DATETIME          NULL,
    close_reason      VARCHAR(20)       NULL,
    UNIQUE KEY uq_pickup_call_task (schedule_id, stop_key, owner_key),
    KEY idx_pickup_call_open (closed_at, due_at),
    KEY idx_pickup_call_agent (assignee_admin_id, closed_at),
    KEY idx_pickup_call_desk (desk_code, closed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pickup_call_marks (
    id              BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT PRIMARY KEY,
    task_id         INT UNSIGNED      NOT NULL,
    booking_id      BIGINT UNSIGNED   NOT NULL,
    status          ENUM('called','no_answer','coming','not_coming','wrong_number') NULL,
    note            VARCHAR(200)      NULL,
    by_admin_id     BIGINT UNSIGNED   NULL,
    at              DATETIME          NULL,
    pax_notified_at DATETIME          NULL,
    UNIQUE KEY uq_pickup_call_mark (task_id, booking_id),
    KEY idx_pickup_call_mark_booking (booking_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Switches. pickup_call_on = 1: the owner asked for it on 30 Nov. Nothing rings until cron/pickup-calls.php
-- runs (every 3 minutes). pickup_call_pax_push_on = 1: on the TIMETABLE basis only, the passenger's own
-- phone (web push subscribers, free) is told "about N min, by the timetable"; on the GPS basis the
-- passenger is left to the bus-near alert (eta_alert_on) so nobody is told twice.
INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('pickup_call_on',                 '1',  'bool', 'trip', 'Pickup call list: ring the agent / counter / office to phone the passengers before the bus reaches their stop', 0),
  ('pickup_call_minutes',            '30', 'int',  'trip', 'Pickup call list: minutes before the bus reaches a stop (5-120)', 0),
  ('pickup_call_office_fallback_on', '1',  'bool', 'trip', 'Pickup call list: bookings no agent or desk covers go to the office', 0),
  ('pickup_call_pax_push_on',        '1',  'bool', 'trip', 'Pickup call list: also push "bus about N min, by the timetable" to the passenger (timetable basis only)', 0),
  ('pickup_call_include_pending',    '1',  'bool', 'trip', 'Pickup call list: include pending (not yet confirmed, hold still valid) bookings', 0);
