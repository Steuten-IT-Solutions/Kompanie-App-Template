#!/usr/bin/env bash
# Gemeinsames Paket (ADR 0013) von Anfang bis Ende mit einer Attrappe des Cockpits (router.php) und einem Wegwerf-Schlüssel:
#   veröffentlichen → abgebrochene Läufe nachholen → install.php mit Update-Schlüssel → Update → gesperrter Schlüssel →
#   Zurückziehen → install.php im Reparaturmodus.
# Vorher: scripts/build-frontend.sh (beliebige Konfiguration).
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
T="$(mktemp -d "${TMPDIR:-/tmp}/kompanie-cockpit.XXXXXX")"
PORT="${KOMPANIE_COCKPIT_PORT:-8885}"
SERVERS=()
cleanup() { for p in "${SERVERS[@]}"; do pkill -P "$p" 2>/dev/null || true; kill "$p" 2>/dev/null || true; done; rm -rf "$T"; }
trap cleanup EXIT
cd "$ROOT"
pass=0
ok() { echo "  ok   $1"; pass=$((pass + 1)); }
fail() { echo "  FAIL $1"; exit 1; }
text() { sed 's|.*<main>||; s|<[^>]*>| |g' "$1" | tr -s ' ' | head -c 500; }
start() { # start <port> <Argumente von php -S …>
  local port="$1"; shift
  PHP_CLI_SERVER_WORKERS=4 php -S "127.0.0.1:$port" "$@" > "$T/server-$port.log" 2>&1 &
  SERVERS+=($!)
  for _ in $(seq 1 30); do curl -s -o /dev/null "http://127.0.0.1:$port/" && return; sleep 0.3; done
  fail "Server auf Port $port startet nicht"
}

KEYS="$(php scripts/keygen.php)"
export KOMPANIE_SIGNING_KEY="$(sed -n 2p <<< "$KEYS")"
export KOMPANIE_COCKPIT="$T/cockpit" KOMPANIE_COCKPIT_KEY="$(sed -n "s/.*=> '\(.*\)',/\1/p" <<< "$KEYS")"
CORE="$(tr -d '[:space:]' < VERSION)"
C="$KOMPANIE_COCKPIT"
KEY=KA-TEST1-TEST2-TEST3-TEST4-TEST5
mkdir -p "$C" "$T/brand" "$T/www" "$T/www2"
echo "{\"$KEY\": {\"kompanie\": \"org/kunde\", \"name\": \"Kunde\", \"allowed\": null}}" > "$C/keys.json"
start "$PORT" tests/cockpit/router.php
git init --quiet --bare "$T/remote.git"
php -r 'echo json_encode(["name" => json_decode(file_get_contents($argv[1]), true)["name"]]);' config/neutral/kompanie.json > "$T/brand/brand.json"
export REPO=org/kern STATUS_URL=https://status.example.org/ UPDATES_BASE="http://127.0.0.1:$PORT/updates/" GIT_REMOTE="file://$T/remote.git" TRUST_SIGNING_KEY=1 STABLE_CORE=
pub() { SUPPORT="$1" DIST=packages/frontend/dist BRAND="$T/brand" scripts/publish-shared.sh; } # anderer Kontakt = neuer Stand
state() { php -r '$l = json_decode(base64_decode(json_decode(file_get_contents($argv[1]), true)["payload"]), true); echo implode(",", array_column($l["versions"], "version")), " ", $l["channels"]["early"] ?? "-", " ", $l["channels"]["stable"] ?? "-";' "$C/list.json"; }
branch() { rm -rf "$T/branch" && git clone --quiet --branch gemeinsam "$GIT_REMOTE" "$T/branch"; }

# 1. Veröffentlichen
pub a > "$T/p1.log" 2>&1 || fail "Veröffentlichen: $(cat "$T/p1.log")"
[ "$(state)" = "$CORE.1 $CORE.1 -" ] && ok "Paket und Liste im Cockpit, zuerst early" || fail "Liste: $(state)"
branch
cmp -s "$T/branch/updates.json" "$T/branch/gesendet.json" && [ -f "$T/branch/install.php" ] && [ -z "$(find "$T/branch" -name '*.zip')" ] \
  && ok "Branch „gemeinsam“: Liste, Vermerk und install.php, kein Paket" || fail "Branch: $(ls "$T/branch")"
ZIP="$(ls "$C"/*.zip)"
[ "$(stat -c %s "$ZIP")" -gt 3000000 ] && ok "Paket in mehreren Stücken angekommen" || fail "Paket: $(ls -l "$C")"
UPDATE_JSON="$(unzip -p "$ZIP" kompanie-app/update.json)"
grep -q '"updateKey": true' <<< "$UPDATE_JSON" && grep -q "\"updatesUrl\": \"${UPDATES_BASE}check\"" <<< "$UPDATE_JSON" && ok "Paket fragt beim Cockpit nach Updates" || fail "update.json: $UPDATE_JSON"
if grep -rq "$KEY" "$T/branch"; then fail "Update-Schlüssel im Branch"; fi
grep -q "schon als Version $CORE.1 im Cockpit" <<< "$(pub a 2>&1)" && ok "Gleicher Stand: nichts doppelt" || fail "Zweiter Lauf"

# 2. Abgebrochene Läufe: Liste nicht angekommen (Paket da) → nur nachschicken; Paket inzwischen weg → neu veröffentlichen
cp "$C/list.json" "$T/liste-1.json"
pub b > /dev/null 2>&1
unsend() { # Stand wie nach einem Abbruch vor dem Schicken der Liste
  cp "$T/liste-1.json" "$C/list.json"
  branch && cp "$T/liste-1.json" "$T/branch/gesendet.json" && git -C "$T/branch" -c user.name=t -c user.email=t@example.org commit --quiet -am Abbruch && git -C "$T/branch" push --quiet
}
unsend
grep -q "schon als Version $CORE.2" <<< "$(pub b 2>&1)" && [ "$(state)" = "$CORE.2,$CORE.1 $CORE.2 -" ] && ok "Nicht angekommene Liste wird nachgeschickt" || fail "Nachschicken: $(state)"
unsend
for z in "$C"/*.zip; do [ "$z" = "$ZIP" ] || rm "$z"; done
pub b > "$T/p3.log" 2>&1 || fail "Paket fehlt: $(cat "$T/p3.log")"
grep -q "Version wieder herausgenommen: $CORE.2" "$T/p3.log" && [ "$(state)" = "$CORE.2,$CORE.1 $CORE.2 -" ] && ok "Nie angekommenes Paket: Version wird neu gebaut" || fail "Neu gebaut: $(state) $(cat "$T/p3.log")"

# 3. Freigeben und install.php mit Update-Schlüssel
VERSION="$CORE.1" ACTION=promote scripts/control-shared.sh > /dev/null 2>&1
[ "$(state)" = "$CORE.2,$CORE.1 $CORE.2 $CORE.1" ] && ok "Freigeben ändert die Liste im Cockpit" || fail "Freigeben: $(state)"
branch
installer() { # installer <Port> <ausgabe> [Felder …]
  local url="http://127.0.0.1:$1/install.php" out="$2"; shift 2
  rm -f "$T/jar"
  curl -s -c "$T/jar" "$url" > "$T/form.html"
  curl -s -b "$T/jar" --data-urlencode "csrf=$(sed -n 's/.*name="csrf" value="\([^"]*\)".*/\1/p' "$T/form.html" | head -1)" \
    --data-urlencode "installation=$(sed -n 's/.*name="installation" value="\([^"]*\)".*/\1/p' "$T/form.html" | head -1)" "$@" "$url" > "$out"
}
setup=(--data-urlencode "name=Erste Admin" --data-urlencode "login=admin" --data-urlencode "password=geheim-12345" --data-urlencode "password2=geheim-12345" --data-urlencode "db=sqlite")
A=$((PORT + 1)); B=$((PORT + 2))
cp "$T/branch/install.php" "$T/www/install.php"
cp "$T/branch/install.php" "$T/www2/install.php"
start "$A" -t "$T/www"
start "$B" -t "$T/www2"
installer "$A" "$T/i0.html" "${setup[@]}" --data-urlencode "url=http://127.0.0.1:$A/" --data-urlencode "update_key=KA-FALSCH-FALSCH"
grep -q "Update-Schlüssel gibt es nicht" "$T/i0.html" && [ ! -d "$T/www/core" ] && ok "Falscher Schlüssel: Hinweis, nichts installiert" || fail "Falscher Schlüssel: $(text "$T/i0.html")"
installer "$A" "$T/i1.html" "${setup[@]}" --data-urlencode "url=http://127.0.0.1:$A/" --data-urlencode "update_key= ${KEY,,} "
grep -q "Die App ist eingerichtet" "$T/i1.html" && [ "$(cat "$T/www/VERSION" | tr -d '[:space:]')" = "$CORE.1" ] && ok "install.php lädt mit dem Schlüssel die freigegebene Version" || fail "Installer: $(text "$T/i1.html")"
kernel() { # kernel <Ordner> '<PHP mit $app>'
  php -r 'require $argv[1] . "/autoload.php";
    $k = new KompanieApp\Standalone\Kernel($argv[1], new KompanieApp\Standalone\HttpContext([], ["REQUEST_METHOD" => "GET", "HTTP_HOST" => "127.0.0.1"], "/"));
    $k->upgrade(); $app = $k->app(); eval($argv[2]);' "$1" "$2"
}
[ "$(kernel "$T/www" '$s = $app->updates()->status(); echo $s["key"]["hint"], " ", $s["key"]["name"], " ", KompanieApp\Core\Update\UpdateKey::kompanie($app->settings, $app->packageConfig);')" = "TEST5 Kunde org/kunde" ] \
  && ok "App kennt danach Schlüssel und Kompanie" || fail "Schlüssel nach der Einrichtung"
installer "$B" "$T/i2.html" "${setup[@]}" --data-urlencode "url=http://127.0.0.1:$B/" --data-urlencode "update_key=$KEY"
grep -q "schon von einer anderen App benutzt" "$T/i2.html" && ok "Zweite echte App mit demselben Schlüssel abgelehnt" || fail "Zweite App: $(text "$T/i2.html")"
installer "$B" "$T/i3.html" "${setup[@]}" --data-urlencode "url=http://127.0.0.1:$B/" --data-urlencode "update_key=$KEY" --data-urlencode "test_copy=1"
grep -q "Die App ist eingerichtet" "$T/i3.html" && [ "$(cat "$T/www2/VERSION" | tr -d '[:space:]')" = "$CORE.2" ] && ok "Testsystem daneben bekommt die Vorabversion" || fail "Testsystem: $(text "$T/i3.html")"
kernel "$T/www2" '$app->updates()->check();' && ok "Testsystem fragt selbst nach Updates (gleiche Installations-ID)" || fail "Testsystem: Prüfen"

# 4. Abgelaufene Wartung, Update, gesperrter Schlüssel, Zurückziehen
VERSION="$CORE.2" ACTION=promote scripts/control-shared.sh > /dev/null 2>&1
cp "$C/keys.json" "$T/keys.json"
sed -i "s/\"allowed\": *null/\"allowed\": [\"$CORE.1\"]/" "$C/keys.json" # wie nach dem Ende der Wartung: nur, was vorher erschien
grep -q "\"allowed\": \[\"$CORE.1\"\]" "$C/keys.json" || fail "Attrappe: allowed"
kernel "$T/www" '$app->updates()->runTask();'
[ "$(tr -d '[:space:]' < "$T/www/VERSION")" = "$CORE.1" ] && [ "$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$A/index.php?r=/api/v1/config")" = 200 ] \
  && kernel "$T/www" '$s = $app->updates()->status(); exit($s["available"] === false && $s["error"] === "" ? 0 : 1);' && ok "Wartung abgelaufen: keine neuere Version, die App läuft weiter" || fail "Wartung abgelaufen"
cp "$T/keys.json" "$C/keys.json"
kernel "$T/www" '$app->updates()->runTask();'
version() { tr -d '[:space:]' < "$T/www/VERSION"; }
[ "$(version)" = "$CORE.2" ] && ok "Wartung verlängert: automatisches Update mit Schlüssel" || fail "Version nach Update: $(version)"
kernel "$T/www" 'exit($app->updates()->newerChanges()["versionen"] === [] && is_array($app->settings->get("update_changelog")) ? 0 : 1);' && ok "Changelog kam mit der Liste" || fail "Changelog"
cp "$C/keys.json" "$T/keys.json"
sed -i 's/"allowed"/"blocked": true, "allowed"/' "$C/keys.json"
[ "$(kernel "$T/www" 'try { $app->updates()->check(); } catch (Throwable $e) { echo $e->getMessage(); }' | grep -c gesperrt)" = 1 ] \
  && [ "$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$A/index.php?r=/api/v1/config")" = 200 ] && ok "Gesperrter Schlüssel: keine Updates, die App läuft weiter" || fail "Gesperrter Schlüssel"
cp "$T/keys.json" "$C/keys.json"
VERSION="$CORE.2" ACTION=withdraw scripts/control-shared.sh > /dev/null 2>&1
kernel "$T/www" '$app->updates()->runTask();'
[ "$(version)" = "$CORE.1" ] && ok "Zurückgezogene Version: automatisch zurück auf $CORE.1" || fail "Nach dem Zurückziehen: $(version)"
grep -q "zurückgezogen und wird nicht neu veröffentlicht" <<< "$(pub b 2>&1)" && ok "Zurückgezogener Stand kommt nicht wieder" || fail "Zurückgezogen neu veröffentlicht"

# 5. Reparaturmodus: Schlüssel und Installations-ID aus der Datenbank
cp "$T/branch/install.php" "$T/www/install.php"
installer "$A" "$T/i4.html" --data-urlencode "login=admin" --data-urlencode "password=geheim-12345"
grep -q "Version $CORE.1 ist eingespielt" "$T/i4.html" && ok "Reparaturmodus lädt mit dem gespeicherten Schlüssel" || fail "Reparatur: $(text "$T/i4.html")"

echo; echo "$pass bestanden, 0 fehlgeschlagen"
