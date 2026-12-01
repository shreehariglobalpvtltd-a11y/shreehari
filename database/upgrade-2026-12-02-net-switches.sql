-- =====================================================================
-- 2 Dec 2026 (wc1 B1-net, world-class app pass): network best practice
-- for cheap phones on bad links, and a lighter server per API call.
-- Every switch ships OFF; with all of them off the site behaves exactly
-- as before.
--
--   net_kit_on           0  (public) the web app's SHGNet kit: timeouts, GET retry with
--                           backoff + jitter + Retry-After, one request per URL in flight,
--                           pollers that pause while the tab is hidden or offline
--                           (assets/js/36-netkit.js; home hub, roles, route line use it)
--   api_stateless_on     0  public read-only endpoints that define SHG_STATELESS start
--                           no PHP session (no session file per driver ping, no
--                           Set-Cookie, real "public" caching, no session-lock waits)
--   api_etag_on          0  cacheable public JSON answers carry a weak ETag and a
--                           matching If-None-Match gets a 304 with no body
--   api_retry_after_on   0  every 429 from Security::requireRateLimit says Retry-After
--   driver_gzip_in_on    0  JSON request bodies with Content-Encoding: gzip are unzipped
--                           (hard cap on the unzipped size; the driver app gzips only
--                           after the server says gzipIn:true)
--   api_early_unlock_on  0  search.php / my-bookings.php close the session file right
--                           after their sign-in reads, so parallel calls stop queueing
--
-- INSERT IGNORE: an owner's value is never overwritten. Idempotent.
--   mysql ... shari < database/upgrade-2026-12-02-net-switches.sql
-- =====================================================================

INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('net_kit_on',          '0', 'bool', 'general', 'Web app network kit: timeouts, safe GET retry, no duplicate calls, polls pause in background - off = as before', 1),
  ('api_stateless_on',    '0', 'bool', 'general', 'Public read-only API calls start no PHP session (lighter server, real public cache)', 0),
  ('api_etag_on',         '0', 'bool', 'general', 'Public API answers carry an ETag; an unchanged answer is a 304 with no body', 0),
  ('api_retry_after_on',  '0', 'bool', 'security', 'Too-many-requests (429) answers say Retry-After so apps wait instead of hammering', 0),
  ('driver_gzip_in_on',   '0', 'bool', 'general', 'Accept gzip-compressed JSON bodies (driver app GPS backlog, size-capped)', 0),
  ('api_early_unlock_on', '0', 'bool', 'general', 'Search / My bookings release the session lock early so parallel calls do not wait', 0);
