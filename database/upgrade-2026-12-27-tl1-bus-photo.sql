-- 27 Dec 2026 (tl1, owner: "customer le photo ra details online dekhos"): one real photo of each coach, shown on the
-- passenger's own ticket page (ticket/view.php). Uploaded on Admin -> Buses, re-encoded by ContentPages::saveUpload
-- (no EXIF / GPS kept) into uploads/locations; empty = the page looks exactly as before.
-- BusPhoto reads it through hasColumn(), so the code works before this runs.
-- Idempotent (MariaDB ADD COLUMN IF NOT EXISTS) - safe to apply twice.
ALTER TABLE buses
    ADD COLUMN IF NOT EXISTS photo VARCHAR(255) NULL DEFAULT NULL;
