-- 30 Nov 2026 (bank1 "banking in both portals"): an agent reports a bank / UPI / Fonepay deposit
-- they made to the company ("Pay the company" on admin/agent-home.php and admin/agent-deposits.php).
--   amount / currency  = what the agent sent, in the money of their desk (INR India, NPR Nepal)
--   amount_inr         = the same in INR (the agent ledger is kept in INR): NPR / the desk rate at
--                        the time of the report (what the bank received; never overwritten)
--   utr                = the bank / UPI / wallet transaction id, upper-case, letters and digits only;
--                        UNIQUE - one transfer can never be reported (or confirmed) twice; a REJECTED
--                        row's utr is moved aside to "<utr>-R<id>" so the agent may report it again, corrected
--   bank_credit_id     = a bank_credits row (PayCredits: Gmail bank alert / bank API) that SEEMS to be
--                        this money (same UTR, or the agent's AGT code in the remarks + the same amount).
--                        Only a SUGGESTION for the office; nothing is confirmed by it.
--   ledger_id          = the agent_ledger cash_handover row the office's Confirm wrote (ref AGD-<id>); its
--                        amount is what was credited (it may be less than amount_inr only with an explicit
--                        "credit only part" + reason, kept in decided_note and the audit)
-- status pending -> confirmed (office: commissions.pay, never the agent) | rejected (office, with a reason).
-- Code checks that this table exists (AgentDeposits::ready()), so nothing breaks before this file runs.
CREATE TABLE IF NOT EXISTS agent_deposits (
    id             INT UNSIGNED  NOT NULL AUTO_INCREMENT PRIMARY KEY,
    agent_admin_id INT UNSIGNED  NOT NULL,
    country        ENUM('IN','NP')   NOT NULL DEFAULT 'IN',
    currency       ENUM('INR','NPR') NOT NULL DEFAULT 'INR',
    amount         DECIMAL(12,2) NOT NULL,
    amount_inr     DECIMAL(12,2) NOT NULL,
    utr            VARCHAR(40)   NOT NULL,
    paid_on        DATE          NULL,
    proof_file     VARCHAR(255)  NULL,
    note           VARCHAR(255)  NULL,
    status         ENUM('pending','confirmed','rejected') NOT NULL DEFAULT 'pending',
    bank_credit_id INT UNSIGNED  NULL,
    ledger_id      INT UNSIGNED  NULL,
    decided_by     INT UNSIGNED  NULL,
    decided_at     DATETIME      NULL,
    decided_note   VARCHAR(255)  NULL,
    created_by     INT UNSIGNED  NULL,
    created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_agent_deposits_utr (utr),
    KEY idx_agent_deposits_agent (agent_admin_id, status, created_at),
    KEY idx_agent_deposits_status (status, created_at),
    KEY idx_agent_deposits_credit (bank_credit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
