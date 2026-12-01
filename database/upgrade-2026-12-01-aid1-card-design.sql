-- 1 Dec 2026 (aid1) — Card Studio: the design the office saved for one member.
-- One row per member: template family, palette, background pattern, and the small
-- hand edits (photo fit, role line, tag line) as JSON. No row = the office's default
-- design, exactly as before. Safe to run twice.

CREATE TABLE IF NOT EXISTS ap_card_design (
    admin_id   BIGINT UNSIGNED NOT NULL,
    tpl        VARCHAR(20)  NOT NULL DEFAULT 'trust',
    pal        VARCHAR(20)  NOT NULL DEFAULT 'brand',
    bg         VARCHAR(20)  NOT NULL DEFAULT 'plain',
    opts       TEXT         NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (admin_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
