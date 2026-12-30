#!/usr/bin/env bash
# Ende-zu-Ende-Test von Installer und Updates der eigenständigen Version mit einem lokalen Release-Server
# und einem Wegwerf-Schlüssel:
#   install.php (neu) → Update → Zurückrollen (wird danach übersprungen) → Zurückziehen (automatischer
#   Wechsel) → manipuliertes Paket → alte Liste → install.php im Reparaturmodus → Liste einer anderen Kompanie.
# Vorher: scripts/build-frontend.sh (Beispielkonfiguration).
set -euo pipefail
# Ausgaben erst vollständig lesen, dann prüfen: „… | grep -q“ bricht die Pipe ab, und pipefail meldet das als Fehler.
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
T="$(mktemp -d "${TMPDIR:-/tmp}/kompanie-update.XXXXXX")"
PORT_R="${KOMPANIE_UPDATE_PORT:-8897}"
PORT_A=$((PORT_R + 1))
SERVERS=()
cleanup() { for p in "${SERVERS[@]}"; do pkill -P "$p" 2>/dev/null || true; kill "$p" 2>/dev/null || true; done; rm -rf "$T"; }
trap cleanup EXIT
cd "$ROOT"
pass=0
ok() { echo "  ok   $1"; pass=$((pass + 1)); }
fail() { echo "  FAIL $1"; exit 1; }

export KOMPANIE_SIGNING_KEY="$(php scripts/keygen.php | sed -n 2p)"
CORE="$(tr -d '[:space:]' < VERSION)"
SRV="$T/srv"
R="http://127.0.0.1:$PORT_R"
APPURL="http://127.0.0.1:$PORT_A/"
mkdir -p "$SRV" "$T/www"

release() { # release <build> [kompanie]: Pakete bauen und in die Liste aufnehmen (immer early, wie ein neuer Kern)
  php scripts/package.php --config=config/kompanie.example.json --version="$CORE.$1" --out="$SRV/r$1" \
    --kompanie="${2:-org/test}" --updates-url="$R/updates.json" --require-signature --trust-signing-key > /dev/null
  [ -n "${2:-}" ] && return
  php scripts/updates.php --list="$SRV/updates.json" --add="$SRV/r$1/release.json" --base-url="$R/r$1/" --kompanie=org/test --channel=early > /dev/null
}
promote() { php scripts/updates.php --list="$SRV/updates.json" --promote="$CORE.$1" > /dev/null; }
withdraw() { php scripts/updates.php --list="$SRV/updates.json" --withdraw="$CORE.$1" > /dev/null; }
start() { # start <port> <docroot>
  PHP_CLI_SERVER_WORKERS=4 php -S "127.0.0.1:$1" -t "$2" > "$T/server-$1.log" 2>&1 &
  SERVERS+=($!)
  for _ in $(seq 1 30); do curl -s -o /dev/null "http://127.0.0.1:$1/" && return; sleep 0.3; done
  fail "Server auf Port $1 startet nicht"
}
version() { curl -s "${APPURL}index.php?r=/api/v1/config" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["version"] ?? "";'; }
cli() { php "$T/www/bin/kompanie.php" "$@"; }
task() { # tägliche Update-Aufgabe sofort ausführen
  php -r 'require $argv[1] . "/autoload.php";
    $k = new KompanieApp\Standalone\Kernel($argv[1], new KompanieApp\Standalone\HttpContext([], ["REQUEST_METHOD" => "GET", "HTTP_HOST" => "127.0.0.1"], "/"));
    $k->upgrade(); $k->app()->updates()->runTask();' "$T/www"
}
installer() { # installer <ausgabe> [Felder …]: Formular laden (CSRF) und absenden
  local out="$1"; shift
  rm -f "$T/jar"
  local token
  token="$(curl -s -c "$T/jar" "${APPURL}install.php" | sed -n 's/.*name="csrf" value="\([^"]*\)".*/\1/p' | head -1)"
  curl -s -b "$T/jar" --data-urlencode "csrf=$token" "$@" "${APPURL}install.php" > "$out"
}

release 1 && promote 1
start "$PORT_R" "$SRV"

# 1. Neu installieren mit install.php (aus dem Release, mit Update-Adresse und Schlüssel)
cp "$SRV/r1/install.php" "$T/www/install.php"
start "$PORT_A" "$T/www"
installer "$T/i1.html" --data-urlencode "url=$APPURL" --data-urlencode "name=Erste Admin" --data-urlencode "login=admin" \
  --data-urlencode "password=geheim-12345" --data-urlencode "password2=geheim-12345" --data-urlencode "db=sqlite"
grep -q "Die App ist eingerichtet" "$T/i1.html" || { sed 's/<[^>]*>/ /g' "$T/i1.html" | tr -s ' ' | head -c 600; fail "Installer"; }
[ ! -f "$T/www/install.php" ] && ok "install.php richtet die App ein und löscht sich selbst" || fail "install.php noch da"
grep -q "Cronjob.*cron.*key=" "$T/i1.html" && ok "Installer empfiehlt einen Cronjob mit der Cron-Adresse" || fail "Kein Hinweis auf einen Cronjob"
[ "$(version)" = "$CORE.1" ] && ok "Installierte Version $CORE.1 läuft" || fail "Version: $(version)"
if [ -f "$T/www/data-dir.php" ]; then
  ok "Datenverzeichnis wäre erreichbar gewesen (kein .htaccess): nach außerhalb verlegt"
  [ "$(curl -s -o /dev/null -w '%{http_code}' "${APPURL}data/config.php")" = 404 ] && ok "Keine Daten mehr im Web-Verzeichnis" || fail "Daten im Web-Verzeichnis"
fi

# Daten, die alle Updates, das Zurückrollen und die Reparatur überstehen müssen
# (Bereich „Termine“ einschalten wie in der Ersteinrichtung; eine neue Installation hat keine Bereiche)
php -r 'require $argv[1] . "/autoload.php";
  $k = new KompanieApp\Standalone\Kernel($argv[1], new KompanieApp\Standalone\HttpContext([], ["REQUEST_METHOD" => "GET", "HTTP_HOST" => "127.0.0.1"], "/"));
  $k->upgrade(); $k->app()->features()->update(["events" => true]); $k->db()->insert("events", ["title" => "Bleibt erhalten", "start_date" => "2030-01-01", "description" => "", "created_by" => 1, "created_at" => "2026-01-01 00:00:00", "updated_at" => "2026-01-01 00:00:00"]);' "$T/www"

# 2. Neue Version: erst early (keine Wirkung auf stable), nach der Freigabe Update
release 2
grep -q "Keine neuere Version" <<< "$(cli update-check)" && ok "Version im Kanal early wird nicht angeboten" || fail "early angeboten"
promote 2
grep -q "Neue Version: $CORE.2" <<< "$(cli update-check)" && ok "Freigegebene Version wird angeboten" || fail "update-check"
task
[ "$(version)" = "$CORE.2" ] && ok "Automatisches Update auf $CORE.2" || fail "Version nach Update: $(version)"
# Der Aufruf in version() lief schon mit der neuen Version: Sie hat das selbst eingespielte Update einmal gemeldet.
php -r 'require $argv[1] . "/autoload.php";
  $k = new KompanieApp\Standalone\Kernel($argv[1], new KompanieApp\Standalone\HttpContext([], ["REQUEST_METHOD" => "GET", "HTTP_HOST" => "127.0.0.1"], "/"));
  $s = $k->app()->settings; $last = $s->get("update_last");
  exit($last["kind"] === "auto" && $s->get("update_installed_notified") === $last["at"] ? 0 : 1);' "$T/www" \
  && ok "Neue Version meldet das automatische Update an die Admins" || fail "Automatisches Update nicht gemeldet"

# 3. Zurückrollen: danach wird $CORE.2 beim automatischen Update übersprungen
cli rollback --version="$CORE.1" > /dev/null
[ "$(version)" = "$CORE.1" ] && ok "Zurückrollen auf $CORE.1" || fail "Version nach Zurückrollen: $(version)"
task
[ "$(version)" = "$CORE.1" ] && ok "Zurückgerollte Version wird nicht automatisch wieder eingespielt" || fail "Übersprungen: $(version)"

# 4. Neuere Version: wieder automatisch; dann zurückgezogen → automatisch auf die zuletzt freigegebene
release 3 && promote 3
task
[ "$(version)" = "$CORE.3" ] && ok "Neuere Version wird wieder automatisch eingespielt" || fail "Version: $(version)"
withdraw 3
task
[ "$(version)" = "$CORE.2" ] && ok "Zurückgezogene Version: automatisch zurück auf $CORE.2" || fail "Version nach Zurückziehen: $(version)"

# Statusmeldungen (Issue #20): mit Zustimmung kommt das gescheiterte Update (Schritt 5) sofort als Ereignis an.
cat > "$SRV/status.php" <<'PHP'
<?php
file_put_contents(__DIR__ . '/status.log', json_encode(['sig' => $_SERVER['HTTP_X_KOMPANIE_SIGNATURE'] ?? '', 'body' => file_get_contents('php://input')]) . "\n", FILE_APPEND);
http_response_code(201);
echo '{}';
PHP
php -r '$f = $argv[1] . "/update.json"; $d = json_decode(file_get_contents($f), true); $d["statusUrl"] = $argv[2]; file_put_contents($f, json_encode($d));' "$T/www" "$R/status.php"
kernel() { # kernel '<PHP mit $app>'
  php -r 'require $argv[1] . "/autoload.php";
    $k = new KompanieApp\Standalone\Kernel($argv[1], new KompanieApp\Standalone\HttpContext([], ["REQUEST_METHOD" => "GET", "HTTP_HOST" => "127.0.0.1"], "/"));
    $k->upgrade(); $app = $k->app(); eval($argv[2]);' "$T/www" "$1"
}
kernel '$app->settings->set("status_reports", true); $app->scheduleTasks(); $app->runTask("status_report");'

# 5. Manipuliertes Paket wird abgelehnt, die bisherige Version läuft weiter
cp "$SRV/updates.json" "$T/alte-liste.json"
release 4 && promote 4
echo "manipuliert" >> "$SRV/r4/kompanie-app-standalone.zip"
if cli update > "$T/u4.log" 2>&1; then fail "Manipuliertes Paket eingespielt"; fi
grep -q "stimmt nicht mit der signierten Liste" "$T/u4.log" && [ "$(version)" = "$CORE.2" ] && ok "Manipuliertes Paket abgelehnt, $CORE.2 läuft weiter" || fail "Manipulation: $(cat "$T/u4.log")"
kernel '$app->runTask("status_report");'
php -r '
$lines = array_map(fn ($l) => json_decode($l, true), file($argv[1], FILE_IGNORE_NEW_LINES));
$first = json_decode($lines[0]["body"], true);
$key = $first["key"] ?? "";
$ok = count($lines) === 3 && $first["format"] === 3 && $first["kind"] === "heartbeat" && strlen($key) === 64
  && is_int($first["usage"]["users"] ?? null) && is_array($first["usage"]["active"] ?? null);
foreach ($lines as $l) {
    $ok = $ok && hash_equals("sha256=" . hash_hmac("sha256", $l["body"], $key), $l["sig"]);
}
$ev = json_decode($lines[1]["body"], true);
$ok = $ok && $ev["kind"] === "event" && !isset($ev["usage"]) && $ev["event"] === "UPDATE_FAILED" && ($ev["detail"] ?? "") === "download" && !isset($ev["key"]) && ($ev["errors"]["UPDATE_FAILED"] ?? 0) === 1
  && !str_contains($lines[1]["body"], "stimmt nicht");
$red = json_decode($lines[2]["body"], true);
$ok = $ok && $red["event"] === "CHECK_ERROR" && $red["checks"]["updates"] === "error";
exit($ok ? 0 : 1);' "$SRV/status.log" && ok "Statusmeldung: Lebenszeichen (Format 3, mit Nutzungszahlen) mit Geheimnis, gescheitertes Update und rote Ampel sofort als signierte Ereignisse ohne Fehlertext" \
  || fail "Statusmeldungen: $(php -r 'foreach (file($argv[1]) as $l) { $b = json_decode(json_decode($l, true)["body"], true); echo $b["kind"], ":", $b["event"] ?? "", " errors=", json_encode($b["errors"]), " checks=", json_encode($b["checks"]), "\n"; }' "$SRV/status.log")"

# 6. Eine ältere (ebenfalls signierte) Liste wird nicht angenommen
cp "$T/alte-liste.json" "$SRV/updates.json"
if cli update-check > "$T/u5.log" 2>&1; then fail "Ältere Liste angenommen"; fi
grep -q "älter als die zuletzt geladene" "$T/u5.log" && ok "Ältere Liste abgelehnt" || fail "Alte Liste: $(cat "$T/u5.log")"

# 7. install.php im Reparaturmodus: nur mit Admin-Anmeldung, spielt die freigegebene Version neu ein
release 5 && promote 5
cp "$SRV/r5/install.php" "$T/www/install.php"
installer "$T/i2.html" --data-urlencode "login=admin" --data-urlencode "password=falsch-falsch"
grep -q "Passwort ist falsch" "$T/i2.html" && ok "Reparaturmodus verlangt einen Admin" || fail "Reparatur ohne Anmeldung"
installer "$T/i3.html" --data-urlencode "login=admin" --data-urlencode "password=geheim-12345"
grep -q "Version $CORE.5 ist eingespielt" "$T/i3.html" && [ "$(version)" = "$CORE.5" ] && ok "Reparaturmodus spielt $CORE.5 ein, Daten bleiben" || fail "Reparatur: $(sed 's/<[^>]*>/ /g' "$T/i3.html" | tr -s ' ' | head -c 400)"
grep -q '"auth"' <<< "$(curl -s "${APPURL}index.php?r=/api/v1/config")" && ok "App läuft nach der Reparatur" || fail "App nach Reparatur"
EV="$(curl -s "${APPURL}index.php?r=/api/v1/events")"; ST="$(cli status)"
grep -q "Bleibt erhalten" <<< "$EV" && grep -qx "Benutzer: 1" <<< "$ST" && ok "Termine und Konten sind nach allen Updates und der Reparatur noch da" || fail "Daten verloren: $EV / $ST"

# 7b. Reparaturmodus wechselt nie die Hauptversion (stable zeigt schon auf eine neue)
NEXT_MAJOR="$(( ${CORE%%.*} + 1 )).0.0.1"
php scripts/package.php --config=config/kompanie.example.json --version="$NEXT_MAJOR" --out="$SRV/rmajor" \
  --kompanie=org/test --updates-url="$R/updates.json" --require-signature --trust-signing-key > /dev/null
php scripts/updates.php --list="$SRV/updates.json" --add="$SRV/rmajor/release.json" --base-url="$R/rmajor/" --kompanie=org/test --channel=stable > /dev/null
cp "$SRV/rmajor/install.php" "$T/www/install.php"
installer "$T/i5.html" --data-urlencode "login=admin" --data-urlencode "password=geheim-12345"
grep -q "Version $CORE.5 ist eingespielt" "$T/i5.html" && [ "$(version)" = "$CORE.5" ] && ok "Reparaturmodus bleibt bei der installierten Hauptversion (keine $NEXT_MAJOR ohne Sicherung)" \
  || fail "Hauptversion: $(sed 's/<[^>]*>/ /g' "$T/i5.html" | tr -s ' ' | head -c 400)"

# 7c. Datei VERSION fehlt: laufende Version aus der Datenbank (trägt die App selbst ein), Hauptversion bleibt
rm "$T/www/VERSION"
cp "$SRV/rmajor/install.php" "$T/www/install.php"
installer "$T/i6.html" --data-urlencode "login=admin" --data-urlencode "password=geheim-12345"
grep -q "Version $CORE.5 ist eingespielt" "$T/i6.html" && [ "$(version)" = "$CORE.5" ] && ok "VERSION fehlt: Hauptversion aus der Datenbank, Reparatur bleibt bei $CORE.x" \
  || fail "Ohne VERSION: $(sed 's/<[^>]*>/ /g' "$T/i6.html" | tr -s ' ' | head -c 400)"
# … und ohne diesen Eintrag bei mehreren Hauptversionen: nichts einspielen
php -r 'require $argv[1] . "/autoload.php";
  $k = new KompanieApp\Standalone\Kernel($argv[1], new KompanieApp\Standalone\HttpContext([], ["REQUEST_METHOD" => "GET", "HTTP_HOST" => "127.0.0.1"], "/"));
  $k->db()->execute("DELETE FROM {settings} WHERE name IN (?, ?)", ["running_version", "update_last"]);' "$T/www"
cp "$T/www/VERSION" "$T/version.bak" && rm "$T/www/VERSION"
cp "$SRV/rmajor/install.php" "$T/www/install.php"
installer "$T/i7.html" --data-urlencode "login=admin" --data-urlencode "password=geheim-12345"
grep -q "nicht zu erkennen" "$T/i7.html" && [ ! -f "$T/www/VERSION" ] && ok "Version unbekannt und mehrere Hauptversionen: Reparaturmodus spielt nichts ein" || fail "Unbekannt: $(sed 's/<[^>]*>/ /g' "$T/i7.html" | tr -s ' ' | head -c 400)"
cp "$T/version.bak" "$T/www/VERSION" && rm -f "$T/www/install.php"

# 8. Neben WordPress: nur im eigenen Ordner und nach Bestätigung, dort auch als Testkopie (mit der Vorabversion)
PREVIEW="${NEXT_MAJOR%.*}.2"
php scripts/package.php --config=config/kompanie.example.json --version="$PREVIEW" --out="$SRV/rpreview" \
  --kompanie=org/test --updates-url="$R/updates.json" --require-signature --trust-signing-key > /dev/null
php scripts/updates.php --list="$SRV/updates.json" --add="$SRV/rpreview/release.json" --base-url="$R/rpreview/" --kompanie=org/test --channel=early > /dev/null
mkdir -p "$T/www3/kopie" && touch "$T/www3/wp-load.php" && printf '<?php echo "WordPress";' > "$T/www3/index.php"
cp "$SRV/r5/install.php" "$T/www3/kopie/install.php" && cp "$SRV/r5/install.php" "$T/www3/install.php"
start $((PORT_R + 3)) "$T/www3"
W="http://127.0.0.1:$((PORT_R + 3))/"
curl -s "${W}install.php?neben-wordpress=1" > "$T/w1.html"
grep -q "Hier läuft WordPress" "$T/w1.html" && ! grep -q 'name="login"' "$T/w1.html" && ok "Im Ordner von WordPress selbst installiert der Installer nie" || fail "Installer im Ordner von WordPress"
curl -s "${W}kopie/install.php" > "$T/w2.html"
grep -q "neben-wordpress=1" "$T/w2.html" && ! grep -q 'name="login"' "$T/w2.html" && ok "Neben WordPress fragt der Installer erst nach" || fail "Keine Rückfrage neben WordPress"
rm -f "$T/jar3"
token="$(curl -s -c "$T/jar3" "${W}kopie/install.php?neben-wordpress=1" | sed -n 's/.*name="csrf" value="\([^"]*\)".*/\1/p' | head -1)"
curl -s -b "$T/jar3" --data-urlencode "csrf=$token" --data-urlencode "url=${W}kopie/" --data-urlencode "name=Test Kopie" --data-urlencode "login=admin" \
  --data-urlencode "password=geheim-12345" --data-urlencode "password2=geheim-12345" --data-urlencode "test_copy=1" "${W}kopie/install.php?neben-wordpress=1" > "$T/w3.html"
grep -q "Die App ist eingerichtet" "$T/w3.html" || fail "Neben WordPress: $(sed 's|.*<main>||; s|<[^>]*>| |g' "$T/w3.html" | tr -s ' ' | head -c 400)"
curl -s "${W}kopie/index.php?r=/api/v1/config" | php -r 'exit((json_decode(stream_get_contents(STDIN), true)["testCopy"] ?? null) === true ? 0 : 1);' \
  && ok "Testkopie neben WordPress eingerichtet" || fail "Keine Testkopie"
[ "$(tr -d '[:space:]' < "$T/www3/kopie/VERSION")" = "$PREVIEW" ] && ok "Testkopie bekommt die Vorabversion" || fail "Testkopie: $(cat "$T/www3/kopie/VERSION") statt $PREVIEW"
[ "$(curl -s "$W")" = WordPress ] && ok "Startseite von WordPress bleibt" || fail "Startseite von WordPress verändert"

# 9. Installer einer anderen Kompanie nimmt diese Liste nicht an
release 6 org/andere
rm -rf "$T/www2" && mkdir "$T/www2" && cp "$SRV/r6/install.php" "$T/www2/install.php"
start $((PORT_R + 2)) "$T/www2"
APPURL="http://127.0.0.1:$((PORT_R + 2))/" installer "$T/i4.html" --data-urlencode "url=http://127.0.0.1:$((PORT_R + 2))/" --data-urlencode "name=X" \
  --data-urlencode "login=admin" --data-urlencode "password=geheim-12345" --data-urlencode "password2=geheim-12345"
grep -q "gehört nicht zu dieser Kompanie" "$T/i4.html" && [ ! -d "$T/www2/core" ] && ok "Liste einer anderen Kompanie abgelehnt, nichts installiert" || fail "Fremde Liste: $(sed 's/<[^>]*>/ /g' "$T/i4.html" | tr -s ' ' | head -c 400)"

echo; echo "$pass bestanden, 0 fehlgeschlagen"
