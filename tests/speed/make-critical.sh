#!/usr/bin/env bash
# bash tests/speed/make-critical.sh <home url of a running copy of this checkout> - remakes includes/critical-home.css
set -e; cd "$(dirname "$0")/../.."; PHP="${PHP:-php}"; T=$(mktemp -d)
curl -s "$1?fp=0" -o "$T/h.html"
grep -q 'id="sjCust"' "$T/h.html" || { echo "sajilo_ui_on is OFF on this copy: production serves the page with it ON"; exit 1; }
export SIG=$("$PHP" -r 'require $argv[1]; echo FirstPaint::signature(preg_replace("~<noscript id=.fpCss.>|</noscript>~", "", file_get_contents($argv[2])));' includes/firstpaint.php "$T/h.html")
[ ${#SIG} = 32 ] || { echo "no signature"; exit 1; }
node tests/speed/critical-css.js "$1?fp=0" "$T/c.css"; cp "$T/c.css" includes/critical-home.css; rm -r "$T"; echo "sig $SIG"
