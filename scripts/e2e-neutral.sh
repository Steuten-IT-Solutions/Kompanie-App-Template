#!/usr/bin/env bash
# Gemeinsames Paket ohne Angaben einer Kompanie (config/neutral, ADR 0012): bauen, packen, wie auf einem Webspace einrichten
# und die Ersteinrichtung im Browser durchgehen (packages/frontend/e2e/neutral.spec.ts).
#   scripts/e2e-neutral.sh [weitere Playwright-Argumente]
# Achtung: Danach liegt der neutrale Build in packages/frontend/dist und in den Adaptern. Vor anderen Tests
# scripts/build-frontend.sh ausführen.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PORT="${KOMPANIE_E2E_PORT:-8893}"
CONFIG="$ROOT/config/neutral/kompanie.json"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/kompanie-neutral.XXXXXX")"
SERVER=
cleanup() {
  if [ -n "$SERVER" ]; then pkill -P "$SERVER" 2>/dev/null || true; kill "$SERVER" 2>/dev/null || true; fi
  rm -rf "$WORK"
}
trap cleanup EXIT
cd "$ROOT"
KOMPANIE_CONFIG="$CONFIG" scripts/build-frontend.sh
php scripts/package.php --config="$CONFIG" --version="$(tr -d '[:space:]' < VERSION).1" --out="$WORK/release"
# Der Installer schickt neben WordPress niemanden zum alten Plugin
mkdir -p "$WORK/wp/app" && touch "$WORK/wp/wp-config.php"
cp "$WORK/release/install.php" "$WORK/wp/install.php" && cp "$WORK/release/install.php" "$WORK/wp/app/install.php"
HERE="$(php "$WORK/wp/install.php")"
BESIDE="$(php "$WORK/wp/app/install.php")"
if ! grep -q 'eigenen Ordner neben WordPress' <<< "$HERE" || ! grep -q 'Hier installieren' <<< "$BESIDE" || grep -q 'Plugin hochladen' <<< "$HERE$BESIDE"; then
  echo "install.php: falscher Hinweis neben WordPress" >&2
  exit 1
fi
unzip -q "$WORK/release/kompanie-app-standalone.zip" -d "$WORK"
APP="$WORK/kompanie-app"
php "$APP/bin/kompanie.php" install --url="http://localhost:$PORT/" --rewrite
php "$APP/bin/kompanie.php" create-admin --name="Erste Admin" --login=admin --password=geheim-12345 > /dev/null
PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-4}" php -S "localhost:$PORT" -t "$APP" "$ROOT/tests/standalone/router.php" > "$WORK/server.log" 2>&1 &
SERVER=$!
for _ in $(seq 1 30); do curl -s -o /dev/null "http://localhost:$PORT/" && break; sleep 0.5; done
if ! kill -0 "$SERVER" 2>/dev/null; then
  echo "Der Testserver auf Port $PORT startet nicht (Port belegt?). Protokoll:" >&2
  cat "$WORK/server.log" >&2
  exit 1
fi
cd packages/frontend
KOMPANIE_E2E_NEUTRAL=1 KOMPANIE_BASE_URL="http://localhost:$PORT" npx playwright test "$@"
