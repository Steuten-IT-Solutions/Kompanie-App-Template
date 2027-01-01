#!/usr/bin/env bash
# Baut das gemeinsame Paket aller Kompanien (config/neutral), signiert es und legt es ins Cockpit (aus
# .github/workflows/publish-gemeinsam.yml, Job „publish“). Von dort holen es die Apps mit ihrem Update-Schlüssel (ADR 0013).
# Wie bei publish-release.sh kommt aus dem Build-Job nur die geprüfte Oberfläche; der Rest entsteht hier.
#
# Umgebung: wie scripts/shared-lib.sh, dazu DIST, BRAND (Ordner mit brand.json), optional REPORT_URL, SUPPORT, OTHER_LISTS
#   (Update-Listen der Kompanien: gleicher Programmcode, gleiche Versionsnummer). Für Tests: STABLE_CORE, TRUST_SIGNING_KEY=1.
#
# Reihenfolge: Paket hochladen, Liste in den Branch „gemeinsam“, Liste ans Cockpit. Bricht ein Lauf ab, holt der nächste
# den fehlenden Schritt nach; doppelt veröffentlicht wird nichts.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
: "${REPO:?}" "${STATUS_URL:?}" "${DIST:?}" "${BRAND:?}" "${KOMPANIE_SIGNING_KEY:?}"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
source "$ROOT/scripts/shared-lib.sh"
STABLE_CORE="${STABLE_CORE-$(cat "$ROOT/STABLE_CORE" 2>/dev/null || true)}"
CORE="$(tr -d '[:space:]' < "$ROOT/VERSION")"
PACKAGE=(--shared --kompanie="$REPO" --updates-url="${UPDATES_BASE}check" --status-url="$STATUS_URL" --report-url="${REPORT_URL:-}" --support="${SUPPORT:-}")
[ "${TRUST_SIGNING_KEY:-}" = 1 ] && PACKAGE+=(--trust-signing-key)
# Stand der Vorgaben: config/neutral gehört nicht zur Prüfsumme des Programmcodes
COMMIT="$(git -C "$ROOT" rev-parse HEAD:config/neutral)"
CODE="$(php "$ROOT/scripts/package.php" --code-hash)"
CONFIG_HASH="$(php "$ROOT/scripts/package.php" --config-hash "${PACKAGE[@]}")"
known() { updates --find="$COMMIT" --core-code="$CODE" --config-hash="$CONFIG_HASH"; }

fetch_shared
if [ -f "$SITE/updates.json" ] && ! is_sent; then
  send_shared   # ein früherer Lauf brach davor ab
fi
KNOWN="$(known)"
if [ -n "$KNOWN" ]; then
  [[ "$KNOWN" == *withdrawn ]] && echo "Dieser Stand (Version ${KNOWN% *}) wurde zurückgezogen und wird nicht neu veröffentlicht." \
    || echo "Dieser Stand ist schon als Version ${KNOWN% *} im Cockpit."
  exit 0
fi
VERSION="$(updates --next-version="$CORE" --core-code="$CODE" ${OTHER_LISTS:+--others="$OTHER_LISTS"})"
php "$ROOT/scripts/package.php" --config="$ROOT/config/neutral/kompanie.json" --dist="$DIST" --brand="$BRAND/brand.json" --version="$VERSION" \
  --out="$WORK/release" --kompanie-commit="$COMMIT" --require-signature "${PACKAGE[@]}"
php "$ROOT/scripts/changelog.php" --app="$WORK/changelog.json" > /dev/null
php "$ROOT/scripts/cockpit-send.php" --base="$UPDATES_BASE" --package="$WORK/release/kompanie-app-standalone.zip"
for attempt in 1 2 3 4 5; do
  [ "$attempt" -gt 1 ] && fetch_shared
  updates --add="$WORK/release/release.json" --base-url="${UPDATES_BASE}packages/$VERSION/" --stable-core="$STABLE_CORE" \
    --changelog="$WORK/changelog.json" --changelog-version="$VERSION" --embed-changelog
  cp "$WORK/release/install.php" "$SITE/install.php"
  if push_shared "Version $VERSION"; then
    send_shared
    [ -n "$(known)" ] || { echo "Version $VERSION ist nicht im Cockpit angekommen." >&2; exit 1; }
    echo "Gemeinsames Paket: Version $VERSION ist im Cockpit."
    exit 0
  fi
  sleep $((attempt * 3))
done
echo "Der Branch $BRANCH ließ sich nicht aktualisieren (immer wieder gleichzeitige Änderungen)." >&2
exit 1
