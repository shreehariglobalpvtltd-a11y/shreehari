-- =====================================================================
--  fp1 (1 Dec 2026): Fonepay Gmail alerts auto-accepted by the customer's own RRN,
--  and the ground-staff (crew) live chalani link.
--
--  Owner: "yei gmail ma aunx payment notification nepali account ma ayko paisa ko,
--  tyo watcher auto accept system chalos; ... permanent ticket ground staff lai
--  whatsapp live link chalani ko" and, asked whether to finish and go live: "हो, live गर".
--
--  No table changes. The new switches are seeded ON (the code default is the same) so the
--  owner sees them in Settings / Easy Settings; INSERT IGNORE keeps any choice already made
--  - running this file again never switches anything back on.
--
--  bankmail_on is the Gmail auto-PAID master switch (with pay_bankmail_autoconfirm_on,
--  already 1 on live since pg1). It has no row on live yet; this release seeds it 1 on
--  purpose (the owner: "tyo watcher auto accept system chalos"): a Gmail alert can
--  mark a ticket PAID only when every money rule holds (DKIM, our account / To: this Gmail,
--  an unused txn - in any spelling, never an agent's deposit -, the booking named by its PNR
--  or by the customer's own RRN claim, the exact amount). A Fonepay match, and any match by a
--  typed reference, is PAID 10 minutes after its alert and never while a person verified a
--  payment of the same amount on another booking around that time (then a person confirms).
--  An amount-only match always stays a suggestion.
--  Rollback of the auto part: UPDATE settings SET svalue = '0' WHERE skey = 'bankmail_on';
--  (alerts are still read and offered as suggestions).
-- =====================================================================

INSERT IGNORE INTO `settings` (`skey`, `svalue`, `stype`, `sgroup`, `label`, `is_public`) VALUES
  ('chalani_crew_on', '1', 'bool', 'chalani', 'Ground staff live chalani link (full phones, names, cash / online / due) · Bus Control -> Share link', 0),
  ('pay_bankmail_claim_ref_on', '1', 'bool', 'payments', 'A bank / Fonepay alert with no PNR is matched by the RRN the customer sent', 0),
  ('bankmail_on', '1', 'bool', 'payments', 'Gmail bank alerts may confirm tickets by themselves (with pay_bankmail_autoconfirm_on)', 0);
