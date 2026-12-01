-- =====================================================================
-- 30 Nov 2026 (ops2 ho-fixes, owner): head-office fixes - the buttons on
-- the owner's screens that looked like they worked but did not.
--
--   1. Pickup call lists that nobody touched ring the office.
--      includes/pickupcalls.php PickupCalls::escalate() (from
--      cron/pickup-calls.php, every 3 min): an agent's or a desk's list
--      with NO mark at all (not even "called") pickup_call_escalate_min
--      minutes after it rang, passengers still to call and the bus not
--      yet at the stop, rings the office ONCE ('pickup_call_office',
--      "escalated"; alert_events src_key 'pcall:<task>:esc').
--
--   2. The dashboard's old "Broadcast to agents" wrote the setting
--      agent_broadcast_active with is_public = 1. Nothing read it, and a
--      public setting is handed to the customer website
--      (Settings::publicSettings -> index.php), so an internal notice
--      could show up in the public page source. admin/index.php now sends
--      the notice through the office chat (StaffMsg::broadcast); the old
--      row is made private here. The row itself is kept (never deleted).
--
-- Settings (INSERT IGNORE, an owner's value is never overwritten):
--   pickup_call_escalate_on   1   ring the office for a list nobody touched
--   pickup_call_escalate_min  10  minutes without a mark before it rings (3-60)
--
-- No schema change. Idempotent (INSERT IGNORE; the UPDATE only ever sets
-- is_public = 0). Apply:
--   mysql ... shari < database/upgrade-2026-11-30-ops2-hofix.sql
-- =====================================================================

INSERT IGNORE INTO `settings` (`skey`, `svalue`, `stype`, `sgroup`, `label`, `is_public`) VALUES
  ('pickup_call_escalate_on',  '1',  'bool', 'trip', 'फोन सूची कसैले नछोए अफिसलाई घण्टी · Pickup call list: ring the office when an agent / desk list has no mark', 0),
  ('pickup_call_escalate_min', '10', 'int',  'trip', 'फोन सूची यति मिनेट नछोए अफिसलाई घण्टी (३-६०) · Pickup call list: minutes without a mark before the office is rung (3-60)', 0);

UPDATE `settings` SET `is_public` = 0 WHERE `skey` = 'agent_broadcast_active' AND `is_public` <> 0;
