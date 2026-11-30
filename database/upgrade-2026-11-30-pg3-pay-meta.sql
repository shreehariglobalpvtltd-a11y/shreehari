-- =====================================================================
--  pg3 Wave 0 (30 Nov 2026): measure first.
--
--  payment_events.meta       the pay-sheet funnel's allow-listed detail (PayEvents::meta():
--                            app / pl / sf / ms / act, each [a-z0-9_]{1,12}, never 8+ digits)
--                            as "app=gpay&pl=android&ms=420". NULL for every older row.
--  smartbook_requests.fail_code
--                            why a SmartBook request was marked failed (SmartBook::failCode):
--                            validation = seat_taken | phone_invalid | in_progress | fare_changed |
--                            trip_closed | validation_other; system = db | timeout | exception.
--                            NULL for every older row and for every request that did not fail.
--
--  Settings (INSERT IGNORE: a row the owner already changed is kept):
--    upi_link_bankqr_on       0   pg3-00: upiLink() copies the ICICI eazypay QR's merchant fields
--                                 (OFF = the UPI link exactly as before). Turn on only after the
--                                 bank-field link paid Rs 1,800 and Rs 3,400 in GPay, PhonePe,
--                                 Paytm and BHIM (admin/pay-linkcheck.php).
--    upi_bankqr_template      ''  the text the ICICI eazypay QR reads as (pasted on that page)
--    upi_bankqr_tested_sha        (no row here - written by that page when the switch goes ON)
--                                 sha256 of the text that passed the real-fare test. Any other
--                                 text, even with the switch ON, gives the ordinary link.
--    pay3_beacon_on           1   api/paybeacon.php writes funnel rows (nothing a customer sees)
--    alert_proof_waiting_on   1   pg3-21 night cover: a payment proof waiting > N minutes rings the
--                                 owner's phone (alert-ring cron), max 3 times a night per proof
--    alert_proof_waiting_min  10  ... N
--
--  The code works before this runs: PayEvents writes rows without meta and SmartBook skips
--  fail_code until the columns exist. Idempotent (MariaDB ADD COLUMN IF NOT EXISTS).
-- =====================================================================
ALTER TABLE payment_events
    ADD COLUMN IF NOT EXISTS meta VARCHAR(80) NULL DEFAULT NULL;

ALTER TABLE smartbook_requests
    ADD COLUMN IF NOT EXISTS fail_code VARCHAR(40) NULL DEFAULT NULL;

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('upi_link_bankqr_on',      '0',  'bool',   'payments', 'UPI link copies the ICICI eazypay QR merchant fields (pg3-00, on only after the real-fare test on 4 apps)', 0),
  ('upi_bankqr_template',     '',   'string', 'payments', 'The text the ICICI eazypay QR reads as (admin/pay-linkcheck.php)', 0),
  ('pay3_beacon_on',          '1',  'bool',   'payments', 'Pay-sheet funnel beacon (api/paybeacon.php) records where people drop off', 0),
  ('alert_proof_waiting_on',  '1',  'bool',   'alerts',   'Night cover: ring the owner when a payment proof waits for an office decision', 0),
  ('alert_proof_waiting_min', '10', 'int',    'alerts',   'Night cover: ring after a proof has waited this many minutes', 0);
