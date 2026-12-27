#!/usr/bin/env bash
# Prüft die Verbindung der eigenständigen App mit dem WordPress-Plugin „Kompanie-Verbindung“ (ADR 0010): ein echtes
# WordPress und die App laufen auf zwei Ports und reden nur über HTTP miteinander, wie später auf dem Webspace.
#
#   scripts/setup-test-wp.sh && tests/verbindung/run-tests.sh [VERZEICHNIS_DES_TEST_WORDPRESS]   (Standard: .wp-test)
#
# Benutzt eine Kopie der WordPress-Dateien und eine eigene, neue Datenbank (SQLite, bei KOMPANIE_WP_DB_HOST eigene
# Tabellen in derselben Datenbank); das Test-WordPress selbst bleibt unverändert.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
SOURCE="$(cd "${1:-$ROOT/.wp-test}" && pwd)"
PORT_W="${KOMPANIE_VERBINDUNG_PORT:-8893}"
PORT_A=$((PORT_W + 1))
T="$(mktemp -d "${TMPDIR:-/tmp}/kompanie-verbindung.XXXXXX")"
SERVERS=()
cleanup() { for p in "${SERVERS[@]}"; do pkill -P "$p" 2>/dev/null || true; kill "$p" 2>/dev/null || true; done; rm -rf "$T"; }
trap cleanup EXIT

mkdir -p "$T/www"
cp -a "$SOURCE/wp" "$T/wp"
cp "$SOURCE/router.php" "$T/router.php"
rm -rf "$T/wp/wp-content/mu-plugins" "$T/wp/wp-content/plugins/kompanie-app" "$T/wp/wp-content/uploads" "$T/wp/wp-config.php"
ln -s "$ROOT/adapters/wordpress-verbindung" "$T/wp/wp-content/plugins/kompanie-verbindung"
ln -s "$ROOT/adapters/standalone" "$T/www/app"
export WP_CLI="$SOURCE/wp-cli.phar"
export WP_PATH="$T/wp"
export WP_URL="http://localhost:$PORT_W"
export APP_URL="http://localhost:$PORT_A/app/"
export KOMPANIE_DATA_DIR="$T/data"
wp() { php "$WP_CLI" --allow-root --path="$WP_PATH" "$@"; }

if [ -n "${KOMPANIE_WP_DB_HOST:-}" ]; then
  wp config create --dbname="$KOMPANIE_WP_DB_NAME" --dbuser="$KOMPANIE_WP_DB_USER" --dbpass="$KOMPANIE_WP_DB_PASS" \
    --dbhost="$KOMPANIE_WP_DB_HOST" --dbprefix=kpv_ --skip-check --quiet
  wp db query "$(wp db tables --all-tables-with-prefix --format=csv 2>/dev/null | tr ',' '\n' | sed '/^$/d; s/.*/DROP TABLE IF EXISTS `&`;/')" >/dev/null 2>&1 || true
else
  # Eigene Datenbank statt der des Test-WordPress; Pfade in db.php zeigen sonst auf das Original.
  sed -i "s#$SOURCE/wp/#$T/wp/#g" "$T/wp/wp-content/db.php"
  wp config create --dbname=wp --dbuser=x --dbpass=x --skip-check --quiet
  rm -rf "$T/wp/wp-content/database"
fi
wp core install --url="$WP_URL" --title="Musterkompanie" --admin_user=admin --admin_password=admin-pass --admin_email=admin@example.com --skip-email --quiet
wp option update home "$WP_URL" --quiet
wp option update siteurl "$WP_URL" --quiet
wp plugin activate kompanie-verbindung --quiet

serve() { # serve <port> <docroot> <router>
  PHP_CLI_SERVER_WORKERS=4 php -S "localhost:$1" -t "$2" "$3" > "$T/server-$1.log" 2>&1 &
  SERVERS+=($!)
  for _ in $(seq 1 60); do
    curl -s -o /dev/null "http://localhost:$1/" && kill -0 "${SERVERS[-1]}" 2>/dev/null && return
    sleep 0.25
  done
  echo "Server auf Port $1 startet nicht:" >&2
  cat "$T/server-$1.log" >&2
  exit 1
}
php "$ROOT/adapters/standalone/bin/kompanie.php" install --url="$APP_URL" > /dev/null
serve "$PORT_W" "$T/wp" "$T/router.php"
serve "$PORT_A" "$T/www" "$ROOT/tests/verbindung/router.php"

if ! php "$ROOT/tests/verbindung/run-tests.php"; then
  grep -hE "PHP (Fatal|Warning|Notice|Deprecated)|Kompanie-App:" "$T"/server-*.log | tail -30 >&2 || true
  exit 1
fi
# Ohne die Meldung von PHP selbst beim Start, wenn Xdebug geladen ist (CI): Sie betrifft keinen Code von uns.
if grep -hE "PHP (Fatal|Warning|Notice|Deprecated)" "$T"/server-*.log | grep -v "JIT is incompatible with third party extensions"; then
  echo "PHP-Meldungen im Protokoll der Server (oben)." >&2
  exit 1
fi
