-- ROLLBACK: DROP TABLE IF EXISTS nav_place_info
--           (read-only map data, rebuilt from OpenStreetMap; nothing else points at it)
-- =====================================================================
-- 3 Dec 2026 (g4c, owner: "Google Maps jasto sabai"): phone, website and
-- opening hours for SHARI NAV's place card (call / website / "open now").
--
-- Filled by deploy/navdata/02-build.sh info + deploy/navdata/import-info.php
-- from the OpenStreetMap extract already on the server (region.osm.pbf).
-- osm_ref = "n123" / "w456" / "r789", the same key nav_places uses.
-- Public business facts only (ODbL), read by api/nav-place-info.php.
-- Idempotent: safe to run twice.
-- =====================================================================
CREATE TABLE IF NOT EXISTS nav_place_info (
  osm_ref  VARCHAR(24)  NOT NULL,
  name     VARCHAR(150) NOT NULL DEFAULT '',
  lat      DECIMAL(9,6) NOT NULL,
  lng      DECIMAL(9,6) NOT NULL,
  phone    VARCHAR(20)  NOT NULL DEFAULT '',
  website  VARCHAR(200) NOT NULL DEFAULT '',
  hours    VARCHAR(160) NOT NULL DEFAULT '',
  PRIMARY KEY (osm_ref),
  KEY ix_npi_ll (lat, lng)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
