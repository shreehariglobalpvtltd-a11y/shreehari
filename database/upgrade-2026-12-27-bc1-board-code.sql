-- bc1 (27 Dec 2026): the 4-digit boarding number of a ticket. Additive; an older release ignores it.
ALTER TABLE tickets ADD COLUMN IF NOT EXISTS board_code CHAR(4) NULL DEFAULT NULL;
