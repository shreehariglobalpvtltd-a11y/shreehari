#!/usr/bin/env bash
# =====================================================================
#  build-pos-installer.sh — Build a single-file POS installer package.
#
#  Creates: dist/shg-pos-installer.sh (self-extracting)
#           dist/shg-pos.tar.gz       (archive)
#           dist/shg-pos-setup.html   (web installer redirect)
#
#  Usage:  bash build-pos-installer.sh
# =====================================================================
set -euo pipefail
cd "$(dirname "$0")"

DIST="dist"
VERSION="1.0.0"
BUILD_DATE=$(date -u '+%Y-%m-%d %H:%M UTC')

echo "=== SHG POS Installer Builder v${VERSION} ==="
echo "    Build: ${BUILD_DATE}"
echo ""

mkdir -p "$DIST"

# --- 1. Build POS client package -------------------------------------
echo "== Packaging POS client files =="

STAGING=$(mktemp -d)
trap 'rm -rf "$STAGING"' EXIT

mkdir -p "$STAGING/shg-pos/pos"
mkdir -p "$STAGING/shg-pos/api"
mkdir -p "$STAGING/shg-pos/docker"
mkdir -p "$STAGING/shg-pos/database"

# POS client (PWA)
cp pos/index.html pos/setup.html pos/app.js pos/setup.js \
   pos/style.css pos/sw.js pos/manifest.json \
   "$STAGING/shg-pos/pos/"

# API endpoints
cp api/pos-heartbeat.php api/pos-licence.php api/pos-packaging.php \
   api/pos-register.php \
   "$STAGING/shg-pos/api/"

# Docker
cp docker/docker-compose.yml docker/Dockerfile docker/nginx.conf \
   "$STAGING/shg-pos/docker/"

# Migration
cp database/upgrade-2026-12-pos-global.php \
   "$STAGING/shg-pos/database/"

# Cron
mkdir -p "$STAGING/shg-pos/cron"
cp cron/pos-sweep.php "$STAGING/shg-pos/cron/"

# POS class
mkdir -p "$STAGING/shg-pos/includes"
cp includes/pos.php "$STAGING/shg-pos/includes/"

# --- 2. Create installer script inside package -----------------------
cat > "$STAGING/shg-pos/install.sh" << 'INSTALL_EOF'
#!/usr/bin/env bash
# SHG POS Installer — run on new device or server
set -euo pipefail

RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'; NC='\033[0m'

echo ""
echo -e "${GREEN}╔══════════════════════════════════════════╗${NC}"
echo -e "${GREEN}║   Shree Hari Global — POS Installer      ║${NC}"
echo -e "${GREEN}╚══════════════════════════════════════════╝${NC}"
echo ""

# Detect what we're installing on
detect_platform() {
    if command -v docker &>/dev/null; then
        echo "docker"
    elif command -v php &>/dev/null; then
        echo "php"
    else
        echo "client"
    fi
}

PLATFORM=$(detect_platform)
echo -e "Platform detected: ${YELLOW}${PLATFORM}${NC}"
echo ""

case "$PLATFORM" in
  docker)
    echo "=== Docker Server Setup ==="
    echo "Starting containers..."
    if [ -f docker/docker-compose.yml ]; then
        echo -e "${YELLOW}Set passwords in .env first:${NC}"
        echo "  DB_ROOT_PASS=your_root_password"
        echo "  DB_PASS=your_app_password"
        echo ""
        read -p "Continue with docker-compose up? [y/N] " yn
        case $yn in
            [Yy]* )
                docker compose -f docker/docker-compose.yml up -d
                echo -e "${GREEN}Containers started!${NC}"
                echo ""
                echo "Run migration:"
                echo "  docker compose exec web php database/upgrade-2026-12-pos-global.php"
                echo ""
                echo "Add cron (host):"
                echo "  */5 * * * * docker compose exec -T web php cron/pos-sweep.php"
                ;;
            * ) echo "Skipped.";;
        esac
    fi
    ;;

  php)
    echo "=== PHP Server Setup ==="
    echo ""
    echo "1. Copy files to your web root:"
    echo "   cp -r pos/ /var/www/html/"
    echo "   cp -r api/pos-*.php /var/www/html/api/"
    echo "   cp includes/pos.php /var/www/html/includes/"
    echo "   cp cron/pos-sweep.php /var/www/html/cron/"
    echo ""
    echo "2. Run migration:"
    echo "   php database/upgrade-2026-12-pos-global.php"
    echo ""
    echo "3. Add cron:"
    echo "   */5 * * * * php /var/www/html/cron/pos-sweep.php"
    echo ""
    echo "4. Enable POS:"
    echo "   mysql -e \"UPDATE settings SET value='1' WHERE name='pos_enabled'\" shari"
    echo ""
    echo "5. Open in browser:"
    echo "   https://your-domain.com/pos/setup.html"
    ;;

  client)
    echo "=== Client Device Setup ==="
    echo ""
    echo "This device has no server software."
    echo "Open the POS setup wizard in your browser:"
    echo ""
    echo "  1. Open: https://www.shreehariglobal.in/pos/setup.html"
    echo "  2. Follow the setup wizard"
    echo "  3. Install as app when prompted"
    echo ""
    echo "For Android:"
    echo "  - Open Chrome → Menu → 'Add to Home Screen'"
    echo "  - Or scan this URL as QR code"
    echo ""
    echo "For Windows/Mac:"
    echo "  - Open Chrome → Menu → 'Install Shree Hari Global POS'"
    ;;
esac

echo ""
echo -e "${GREEN}=== Done ===${NC}"
INSTALL_EOF
chmod +x "$STAGING/shg-pos/install.sh"

# --- 3. Create README ------------------------------------------------
cat > "$STAGING/shg-pos/README.txt" << 'README_EOF'
Shree Hari Global — POS Terminal System
========================================

QUICK START
-----------
1. Run: bash install.sh
2. Follow the on-screen instructions

WHAT'S INCLUDED
---------------
- pos/           POS terminal web app (PWA — works on all devices)
- api/           Server API endpoints
- includes/      POS business logic
- cron/          Heartbeat sweep cron job
- database/      Database migration
- docker/        Docker Compose setup for VPS
- install.sh     Interactive installer

PLATFORMS
---------
- Android: Open pos/setup.html in Chrome → Install as app
- iPhone/iPad: Open in Safari → Share → Add to Home Screen
- Windows/Mac: Open in Chrome → Install app
- Linux: Open in Chrome/Firefox → Install as app

SERVER REQUIREMENTS
-------------------
- PHP 8.3+ with PDO MySQL
- MariaDB 10.11+ or MySQL 8.0+
- nginx or Apache

SUPPORT
-------
Shree Hari Global Pvt. Ltd.
https://www.shreehariglobal.in
README_EOF

# --- 4. Create tar.gz ------------------------------------------------
echo "== Creating archive =="
tar -czf "$DIST/shg-pos.tar.gz" -C "$STAGING" shg-pos/
echo "   ${DIST}/shg-pos.tar.gz"

# --- 5. Create self-extracting installer ------------------------------
echo "== Creating self-extracting installer =="
cat > "$DIST/shg-pos-installer.sh" << 'HEADER_EOF'
#!/usr/bin/env bash
# SHG POS — Self-Extracting Installer
# Run: bash shg-pos-installer.sh
set -euo pipefail
echo "Extracting SHG POS..."
TMPDIR=$(mktemp -d)
trap 'rm -rf "$TMPDIR"' EXIT
SKIP=$(awk '/^__ARCHIVE__$/{print NR + 1; exit 0}' "$0")
tail -n +"$SKIP" "$0" | tar -xzf - -C "$TMPDIR"
cd "$TMPDIR/shg-pos"
bash install.sh
exit 0
__ARCHIVE__
HEADER_EOF
cat "$DIST/shg-pos.tar.gz" >> "$DIST/shg-pos-installer.sh"
chmod +x "$DIST/shg-pos-installer.sh"
echo "   ${DIST}/shg-pos-installer.sh"

# --- 6. Web installer redirect ---------------------------------------
cat > "$DIST/shg-pos-setup.html" << 'HTML_EOF'
<!DOCTYPE html>
<html>
<head>
  <meta charset="UTF-8">
  <meta http-equiv="refresh" content="2;url=https://www.shreehariglobal.in/pos/setup.html">
  <title>SHG POS Setup</title>
  <style>body{font-family:sans-serif;text-align:center;padding:60px 20px;background:#1a1a2e;color:#eee;}a{color:#e94560;}</style>
</head>
<body>
  <h1>Shree Hari Global POS</h1>
  <p>Redirecting to setup wizard...</p>
  <p><a href="https://www.shreehariglobal.in/pos/setup.html">Click here if not redirected</a></p>
</body>
</html>
HTML_EOF
echo "   ${DIST}/shg-pos-setup.html"

# --- Summary ----------------------------------------------------------
echo ""
echo "=== Build Complete ==="
echo ""
echo "Files created in ${DIST}/:"
ls -lh "$DIST"/shg-pos*
echo ""
echo "Distribution:"
echo "  1. Single installer:  ${DIST}/shg-pos-installer.sh"
echo "     (Download → bash shg-pos-installer.sh)"
echo ""
echo "  2. Archive:           ${DIST}/shg-pos.tar.gz"
echo "     (Extract → bash install.sh)"
echo ""
echo "  3. Web redirect:      ${DIST}/shg-pos-setup.html"
echo "     (Open in browser → auto-redirects to setup wizard)"
echo ""
echo "  4. PWA (any device):  https://www.shreehariglobal.in/pos/setup.html"
echo "     (Works on Android, iOS, Windows, Mac, Linux)"
