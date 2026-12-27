#!/usr/bin/env bash
# Prüft die Verbindung der eigenständigen App mit dem WordPress-Plugin „Kompanie-Verbindung“ (ADR 0010): ein echtes
# WordPress und die App laufen auf zwei Ports und reden nur über HTTP miteinander, wie später auf dem Webspace.
#
#   scripts/setup-test-wp.sh && tests/verbindung/run-tests.sh [VERZEICHNIS_DES_TEST_WORDPRESS]   (Standard: .wp-test)
#
# Einrichtung und Server: lib.sh. Den Vergleich mit dem bisherigen Plugin macht vergleich.sh.
set -euo pipefail
source "$(dirname "$0")/lib.sh"

wp plugin activate kompanie-verbindung --quiet
start_app
start_wp
if ! php "$ROOT/tests/verbindung/run-tests.php"; then
  grep -hE "PHP (Fatal|Warning|Notice|Deprecated)|Kompanie-App:" "$T"/server-*.log | tail -30 >&2 || true
  exit 1
fi
check_logs
