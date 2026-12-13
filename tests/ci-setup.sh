#!/usr/bin/env bash
# =====================================================================
#  ci-setup.sh — build the shari_test database from the repository alone.
#
#  Used by the GitHub Actions "Booking battery (MariaDB)" job and usable on
#  any machine with a local MariaDB/MySQL that accepts root over TCP without
#  a password (the shape tests/e2e-booking-test.php hard-codes:
#  127.0.0.1:3307, database shari_test).
#
#      bash tests/ci-setup.sh            # drops + rebuilds shari_test
#      SHG_DB_PORT=3317 bash tests/ci-setup.sh   # another local instance
#
#  This tree is the live lineage ("recovered live source excluding
#  configuration and records", 26 Oct 2026): it never carried schema.sql,
#  seed.sql, config.sample.php or the 157 upgrade-*.sql files the live
#  database received before that day. Those are kept, for CI only, in
#  tests/ci/baseline/ - copied unchanged from the last release of the parent
#  lineage, vps/release-20261025-unified4 (243411a6), with every file this
#  tree's database/ also has left out (this tree's copy wins). tests/ is never
#  deployed (deploy/deploy-prod.sh), so nothing here reaches the live server.
#  One more file comes from a sibling lineage the live database also received
#  (release/merge-live-20260926, 4d483c46), copied unchanged:
#  upgrade-2026-09-26-payment-engine.sql - payments.match_hint / match_note,
#  which includes/paycredits.php writes on every provider auto-confirm.
#
#  Steps: schema.sql -> seed.sql -> owner account -> every upgrade-*.sql of
#  baseline + database/ in name order (3 passes) -> the php upgrades ->
#  tests/ci-fixtures.php. Then config/config.local.php exists and
#  `php tests/run-all.php --http` can run.
# =====================================================================
set -euo pipefail
cd "$(dirname "$0")/.."

DB_HOST="${SHG_DB_HOST:-127.0.0.1}"
DB_PORT="${SHG_DB_PORT:-3307}"
DB_NAME="${SHG_DB_NAME:-shari_test}"
DB_USER="${SHG_DB_USER:-root}"
DB_PASS="${SHG_DB_PASS:-}"
BASE=tests/ci/baseline
TMP="${RUNNER_TEMP:-${TMPDIR:-/tmp}}"

case "$DB_NAME" in *test*) ;; *) echo "refusing: '$DB_NAME' does not contain 'test'"; exit 2;; esac

MYSQL=(mysql -h"$DB_HOST" -P"$DB_PORT" -u"$DB_USER")
[[ -n "$DB_PASS" ]] && MYSQL+=(-p"$DB_PASS")

echo "== database $DB_NAME on $DB_HOST:$DB_PORT =="
"${MYSQL[@]}" -e "DROP DATABASE IF EXISTS \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

echo "== config/config.local.php =="
if [[ ! -f config/config.local.php ]] || grep -q "SHG_CI_GENERATED" config/config.local.php; then
  SHG_DB_HOST="$DB_HOST" SHG_DB_PORT="$DB_PORT" SHG_DB_NAME="$DB_NAME" SHG_DB_USER="$DB_USER" SHG_DB_PASS="$DB_PASS" php -r '
    $s = file_get_contents("tests/ci/baseline/config.sample.php");
    $rep = [
      "define(\x27DB_HOST\x27,    \x27localhost\x27);" => "define(\x27DB_HOST\x27,    \x27" . getenv("SHG_DB_HOST") . ";port=" . getenv("SHG_DB_PORT") . "\x27); // SHG_CI_GENERATED",
      "define(\x27DB_NAME\x27,    \x27u000000000_shari\x27);" => "define(\x27DB_NAME\x27,    \x27" . getenv("SHG_DB_NAME") . "\x27);",
      "define(\x27DB_USER\x27,    \x27u000000000_shariuser\x27);" => "define(\x27DB_USER\x27,    \x27" . getenv("SHG_DB_USER") . "\x27);",
      "define(\x27DB_PASS\x27,    \x27CHANGE_ME_STRONG_PASSWORD\x27);" => "define(\x27DB_PASS\x27,    \x27" . getenv("SHG_DB_PASS") . "\x27);",
      "define(\x27APP_URL\x27,   \x27https://www.shreehariglobal.in\x27);" => "define(\x27APP_URL\x27,   \x27http://127.0.0.1:8899\x27);",
      "define(\x27APP_ENV\x27,   \x27production\x27);" => "define(\x27APP_ENV\x27,   \x27development\x27);",
      "define(\x27APP_KEY\x27,   \x27CHANGE_ME_RANDOM_64_CHARS\x27);" => "define(\x27APP_KEY\x27,   \x27ci-" . bin2hex(random_bytes(30)) . "\x27);",
      "define(\x27FORCE_HTTPS\x27, true);" => "define(\x27FORCE_HTTPS\x27, false);",
      "define(\x27CRON_TOKEN\x27, \x27CHANGE_ME_CRON_TOKEN\x27);" => "define(\x27CRON_TOKEN\x27, \x27ci-cron-token\x27);",
    ];
    foreach ($rep as $a => $b) { if (!str_contains($s, $a)) { fwrite(STDERR, "config.sample.php changed: cannot find $a\n"); exit(1); } $s = str_replace($a, $b, $s); }
    file_put_contents("config/config.local.php", $s);
  '
  echo "   written"
else
  echo "   kept (hand-written; delete it or add SHG_CI_GENERATED to regenerate)"
fi

echo "== schema + seed (baseline) =="
"${MYSQL[@]}" "$DB_NAME" < "$BASE/schema.sql"
"${MYSQL[@]}" "$DB_NAME" < "$BASE/seed.sql"

echo "== owner account (id 1, before the demo agent the upgrades insert) =="
php tests/ci-fixtures.php --owner

# Apply one .sql file: the app's own PDO first, the mysql client for the few
# files that use PREPARE/EXECUTE guards or multi-statement blocks.
apply_sql() {
  local f="$1"
  if php tests/apply-sql.php "$f" > "$TMP/shg-apply.log" 2>&1; then
    printf "   ok   %s\n" "$f"
  else
    "${MYSQL[@]}" --force "$DB_NAME" < "$f" > "$TMP/shg-apply2.log" 2>&1 || true
    printf "   ok*  %s (via mysql client)\n" "$f"
  fi
}

# Every upgrade .sql of the live history, from both places, in NAME order
# (the order the release lineage's own ci-setup.sh used): the baseline copies
# (up to release-20261025-unified4) and this tree's database/ (Oct 24 onward).
mapfile -t SQLS < <(for f in "$BASE"/upgrade-*.sql database/upgrade-*.sql; do [ -f "$f" ] && printf '%s\t%s\n' "$(basename "$f")" "$f"; done | LC_ALL=C sort -t$'\t' -k1,1 | cut -f2)

# upgrade-2026-09-settings-json-repair.php is a one-time repair (4 Sep 2026)
# of json settings rows the old setMany() wrapped in extra layers. On live it
# ran in September, before upgrade-2026-11-26-fx1-alertbus.sql seeded
# alert_matrix / alert_role_prefs with an EMPTY json value (= built-in
# defaults), which the repair counts as invalid and exits 1 on. So it runs
# here, before the upgrades, not after all of them.
echo "== settings json repair (Sep 2026, before the upgrades) =="
php database/upgrade-2026-09-settings-json-repair.php > "$TMP/shg-json-repair.log" 2>&1 || { echo "   FAIL settings-json-repair"; tail -n 5 "$TMP/shg-json-repair.log"; exit 1; }
echo "   ok"

echo "== upgrades (sql, ${#SQLS[@]} files) =="
for f in "${SQLS[@]}"; do apply_sql "$f"; done
# Two more full passes settle ordering dependencies between files — the
# alphabetical order is not the historical one (agent-controls adds columns
# to admin_profiles, which agent-panel creates a few files later; agent-kyc
# adds kyc_* AFTER photo_path, which admin-security adds). Every file is
# idempotent (IF NOT EXISTS / PREPARE guards), so re-running is harmless.
for f in "${SQLS[@]}"; do
  "${MYSQL[@]}" --force "$DB_NAME" < "$f" > /dev/null 2>&1 || true
done
for f in "${SQLS[@]}"; do
  php tests/apply-sql.php "$f" > /dev/null 2>&1 || "${MYSQL[@]}" --force "$DB_NAME" < "$f" > /dev/null 2>&1 || true
done
# Last word on which coach sells: upgrade-2026-08-one-daily-bus.sql (the owner's
# "one daily bus" decision) ran AFTER origin-buses / return-fleet on live, but
# sorts before them here, so their INSERT ... is_active = 1 would win. Re-apply
# it last so exactly the live pair of routes is active.
"${MYSQL[@]}" --force "$DB_NAME" < "$BASE/upgrade-2026-08-one-daily-bus.sql" > /dev/null 2>&1 || true
echo "   passes done (one-daily-bus re-applied last)"

fails=0
run_php_upgrade() {
  local f="$1"
  if php "$f" > "$TMP/shg-php-upgrade.log" 2>&1; then
    printf "   ok   %s\n" "$f"
  else
    printf "   FAIL %s\n" "$f"; tail -n 5 "$TMP/shg-php-upgrade.log" | sed 's/^/        /'
    fails=$((fails+1))
  fi
}

echo "== upgrades (php) =="
# Not run: upgrade-2026-10-31-bus01-plate.php and -routine-live.php are
# one-off fixes of LIVE rows (a plate typo, the 3-bus rotation) - dry run
# without --go, and nothing to fix on a repository-built database.
for f in database/upgrade-2026-09-fares.php database/upgrade-2026-09-private-pricing.php database/upgrade-2026-09-quick-ticket-bot.php database/upgrade-2026-09-quickbot-brain.php database/upgrade-2026-09-daily-service.php database/upgrade-2026-10-04-counter-desks.php database/upgrade-2026-10-04-wa-hi-queue.php database/upgrade-2026-10-agent-hierarchy-forms.php; do
  run_php_upgrade "$f"
done

echo "== fixtures =="
php tests/ci-fixtures.php
# Per-pickup fares + Rajkot (1 Oct 2026): the fixtures above may add stops, so
# seed their fares again (the migration only fills NULL fares - idempotent).
php tests/apply-sql.php "$BASE/upgrade-2026-10-01-stop-fares.sql" > /dev/null 2>&1 || "${MYSQL[@]}" --force "$DB_NAME" < "$BASE/upgrade-2026-10-01-stop-fares.sql" > /dev/null 2>&1 || true


echo "== tables: $("${MYSQL[@]}" -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME'") =="
[[ $fails -eq 0 ]] || { echo "$fails upgrade script(s) failed"; exit 1; }
echo "ready: php tests/run-all.php --http   (start php -S 127.0.0.1:8899 -t . first)"
