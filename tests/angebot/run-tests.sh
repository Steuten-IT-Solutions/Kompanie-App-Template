#!/usr/bin/env bash
# Tests des gebuchten Angebots (scripts/angebot.php, ohne Netz).
set -euo pipefail
cd "$(dirname "$0")/../.."
pass=0
ok() { echo "  ok   $1"; pass=$((pass + 1)); }
fail() { echo "  FAIL $1"; exit 1; }
LIST=$'# Kommentar\n\nkompanie-a app\r\nOrg/Kompanie-B Webseite\nkompanie-c kombi'
offer() { ANGEBOT="$LIST" php scripts/angebot.php --offer="$1"; }

[ "$(offer Org/kompanie-a)" = app ] && [ "$(offer Org/kompanie-b)" = website ] && [ "$(offer kompanie-c)" = both ] \
  && ok "Angebot je Kompanie (Groß-/Kleinschreibung, mit und ohne Organisation)" || fail "Angebot"
[ -z "$(offer Org/kompanie-d)" ] && [ -z "$(ANGEBOT='' php scripts/angebot.php --offer=Org/kompanie-a)" ] && ok "Ohne Eintrag keine Angabe" || fail "Ohne Eintrag"
for bad in 'kompanie-a' 'kompanie-a alles' 'kompanie a app' $'kompanie-a app\nKompanie-A kombi'; do
  if ANGEBOT="$bad" php scripts/angebot.php --offer=kompanie-x > /dev/null 2>&1; then fail "Angenommen: $bad"; fi
done
ok "Fehler im Aufbau brechen ab"
ANGEBOT="$LIST" php scripts/angebot.php --check 2> /dev/null && ok "--check" || fail "--check"

H0="$(php scripts/package.php --config-hash --kompanie=org/k)"
[ "$H0" = "$(php scripts/package.php --config-hash --kompanie=org/k --offer=)" ] && [ "$H0" != "$(php scripts/package.php --config-hash --kompanie=org/k --offer=app)" ] \
  && ok "Paket: ohne Angebot gleiche Prüfsumme, mit Angebot eine neue" || fail "Prüfsumme"
if php scripts/package.php --config-hash --kompanie=org/k --offer=alles > /dev/null 2>&1; then fail "Unbekanntes Angebot im Paket"; else ok "Paket: unbekanntes Angebot abgelehnt"; fi

echo "$pass Tests bestanden"
