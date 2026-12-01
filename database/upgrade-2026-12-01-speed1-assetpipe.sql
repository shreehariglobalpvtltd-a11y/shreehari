-- =====================================================================
--  speed1 (owner 1 Dec 2026: "speed ni gardeu") - the app's scripts and
--  stylesheets are sent as comment-free copies named by their content
--  (includes/assetpipe.php, assets/m/), so a phone downloads less and,
--  after a deploy, only the files that changed.
--    asset_pipe_on 0 = the page is sent exactly as before this release
--    asset_min_on  0 = content-named URLs, but the files as they are
--  Safe to run twice.
-- =====================================================================
INSERT IGNORE INTO settings (skey, svalue, stype, sgroup, label, is_public) VALUES
  ('asset_pipe_on', '1', 'bool', 'speed', 'App speed: name scripts and stylesheets by content (a deploy re-downloads only what changed)', 0),
  ('asset_min_on',  '1', 'bool', 'speed', 'App speed: send comment-free copies of scripts and stylesheets', 0);
