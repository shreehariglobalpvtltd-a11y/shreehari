-- vc1 (4 Dec 2026): saved visiting-card template + edited lines per person (admin/visiting-cards.php).
-- The page also creates it on first use; this file is for a hand run.
CREATE TABLE IF NOT EXISTS vc_cards (
    admin_id   INT UNSIGNED NOT NULL PRIMARY KEY,
    tpl        VARCHAR(20)  NOT NULL DEFAULT 'royal',
    data       TEXT         NULL,
    updated_by INT UNSIGNED NULL,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
