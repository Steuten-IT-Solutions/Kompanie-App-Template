#!/usr/bin/env bash
# Prüft die Verbindung der eigenständigen App mit dem WordPress-Plugin „Kompanie-Verbindung“ (ADR 0010): ein echtes
# WordPress und die App laufen auf zwei Ports und reden nur über HTTP miteinander, wie später auf dem Webspace.
#
#   scripts/setup-test-wp.sh && tests/verbindung/run-tests.sh [VERZEICHNIS_DES_TEST_WORDPRESS]   (Standard: .wp-test)
#
# Einrichtung und Server: lib.sh. Den Vergleich mit dem bisherigen Plugin macht vergleich.sh.
set -euo pipefail
source "$(dirname "$0")/lib.sh"

# Pakete für die Updates des Plugins: richtig signiert, mit fremdem Schlüssel und nach dem Signieren geändert. Das Plugin
# liegt hier als Kopie, weil WordPress beim Update den alten Ordner löscht.
rm "$T/wp/wp-content/plugins/kompanie-verbindung"
cp -r "$ROOT/adapters/wordpress-verbindung" "$T/wp/wp-content/plugins/kompanie-verbindung"
PACKAGED="$ROOT/adapters/standalone/src/lib/verbindung"
trap 'rm -rf "$PACKAGED"; cleanup' EXIT
mkdir -p "$PACKAGED" "$T/pakete" "$T/wp/wp-content/mu-plugins"
export PAKETE="$T/pakete"
php "$ROOT/tests/verbindung/pakete.php" "$PAKETE" "$T/wp/wp-content/plugins/kompanie-verbindung"
cp "$PAKETE/echt.zip" "$PACKAGED/kompanie-verbindung.zip"
# wordpress.org ohne Netz: Erst nach seiner Antwort fragt WordPress die Plugins mit eigener Update URI.
cat > "$T/wp/wp-content/mu-plugins/ohne-wordpress-org.php" <<'PHP'
<?php
add_filter('pre_http_request', static fn ($pre, $args, $url) => str_contains((string) $url, 'api.wordpress.org')
    ? ['headers' => [], 'body' => '{"plugins":[],"no_update":[],"translations":[]}', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null] : $pre, 10, 3);
PHP

wp plugin activate kompanie-verbindung --quiet
start_app
start_wp
if ! php "$ROOT/tests/verbindung/run-tests.php"; then
  grep -hE "PHP (Fatal|Warning|Notice|Deprecated)|Kompanie-App:" "$T"/server-*.log | tail -30 >&2 || true
  exit 1
fi
check_logs
