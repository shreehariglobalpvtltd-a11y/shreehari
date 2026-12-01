-- map3a (2 Dec 2026, MAP-100 #26): the road line knows what it was built through.
-- stops_hash = sha1 of the router's pinned stops in order (RouteGeo::stopsKey),
-- router_km = the engine's own km for the line (a cut-off answer is caught by RouteGeo::accept).
-- Additive and re-runnable (MariaDB IF NOT EXISTS). The code works without these columns.
ALTER TABLE `route_geometry`
  ADD COLUMN IF NOT EXISTS `stops_hash` CHAR(40) NULL AFTER `source`,
  ADD COLUMN IF NOT EXISTS `router_km` DECIMAL(8,1) NULL AFTER `stops_hash`;

INSERT IGNORE INTO `settings` (`skey`, `svalue`, `stype`, `sgroup`, `is_public`)
VALUES ('road_line_auto_on', '1', 'bool', 'maps', 0);
