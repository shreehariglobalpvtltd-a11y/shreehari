-- =====================================================================
--  portal1 (25 Dec 2026, owner): one simple login per counter - mobile +
--  password set by the office - and the counter's name in the ticket QR.
--  includes/portal.php and includes/cutplace.php explain the rules.
--
--  Additive and idempotent: safe to run twice, never overwrites a switch the
--  office has already moved. No table changes.
--
--  portal_login_on       master switch. OFF here: nothing changes until the
--                        owner opens it on Admin -> Counter logins.
--  portal_no_otp_on      while the master is on: no WhatsApp code for agents,
--                        counters and scanners at their portal.
--  portal_no_pin_on      while the master is on: no PIN / pattern for them.
--  portal_desks          the counters that have a door, in order.
--  ticket_qr_counter_on  the counter that cut the ticket is in its QR.
--
--  Rollback: switch portal_login_on off (the old login is back at once), or
--  deploy the previous release. The rows can stay; no older code reads them.
-- =====================================================================

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup) VALUES
    ('portal_login_on',      '0', 'bool',   'login'),
    ('portal_no_otp_on',     '1', 'bool',   'login'),
    ('portal_no_pin_on',     '1', 'bool',   'login'),
    ('portal_desks',         'RJT,AMD,SRT,MSA,NPJ', 'string', 'login'),
    ('ticket_qr_counter_on', '1', 'bool',   'tickets');
