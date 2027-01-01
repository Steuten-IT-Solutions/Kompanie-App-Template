#!/usr/bin/env bash
# Gemeinsame Teile von publish-shared.sh und control-shared.sh (gemeinsames Paket aller Kompanien, ADR 0013).
# Stand im Branch „gemeinsam“ des Kern-Repos: updates.json (signierte Liste), gesendet.json (Liste, die das Cockpit
# zuletzt angenommen hat; gleich heißt: alles verteilt) und install.php. Die Pakete liegen nur im Cockpit.
#
# Umgebung: REPO (Kern-Repo), STATUS_URL (Adresse der Statusmeldungen; die Updates liegen auf demselben Server unter
#   /updates/), KOMPANIE_SIGNING_KEY, GH_TOKEN; für Tests GIT_REMOTE und UPDATES_BASE. Erwartet ROOT und WORK.
BRANCH=gemeinsam
REMOTE="${GIT_REMOTE:-https://x-access-token:${GH_TOKEN:-}@github.com/${REPO}.git}"
SITE="$WORK/site"
UPDATES_BASE="${UPDATES_BASE:-$(php -r '$u = parse_url($argv[1]); echo isset($u["scheme"], $u["host"]) ? $u["scheme"] . "://" . $u["host"] . (isset($u["port"]) ? ":" . $u["port"] : "") . "/updates/" : "";' -- "${STATUS_URL:-}")}"

# Branch holen; neu anlegen nur, wenn es ihn sicher nicht gibt (Exit-Code 2), nicht bei Netzfehlern
fetch_shared() {
  rm -rf "$SITE"
  local code=0
  git ls-remote --exit-code "$REMOTE" "refs/heads/$BRANCH" > /dev/null || code=$?
  if [ "$code" = 0 ]; then
    git clone --quiet --depth 1 --branch "$BRANCH" "$REMOTE" "$SITE"
  elif [ "$code" = 2 ]; then
    git init --quiet -b "$BRANCH" "$SITE"
    git -C "$SITE" remote add origin "$REMOTE"
  else
    echo "Branch $BRANCH von $REPO nicht erreichbar." >&2
    exit 1
  fi
}
updates() { php "$ROOT/scripts/updates.php" --list="$SITE/updates.json" --kompanie="$REPO" "$@"; }
# Änderungen eintragen; Rückgabe 1, wenn sich der Branch gleichzeitig geändert hat
push_shared() {
  git -C "$SITE" add -A
  git -C "$SITE" diff --cached --quiet && return 0
  git -C "$SITE" -c user.name="github-actions[bot]" -c user.email="41898282+github-actions[bot]@users.noreply.github.com" \
    commit --quiet -m "$1 [skip ci]"
  git -C "$SITE" push --quiet origin "HEAD:refs/heads/$BRANCH"
}
is_sent() { cmp -s "$SITE/updates.json" "$SITE/gesendet.json"; }
# Liste ans Cockpit schicken und das vermerken. Versionen, deren Paket nie ankam (Lauf vor mehr als einem Tag abgebrochen),
# kommen vorher aus der Liste; ihr Programmcode wird dann neu veröffentlicht.
send_shared() {
  local missing code gone
  for _ in 1 2; do
    code=0
    missing="$(php "$ROOT/scripts/cockpit-send.php" --base="$UPDATES_BASE" --list="$SITE/updates.json")" || code=$?
    if [ "$code" = 0 ]; then
      cp "$SITE/updates.json" "$SITE/gesendet.json"
      push_shared "Liste im Cockpit" || echo "::warning::Vermerk nicht gespeichert; der nächste Lauf schickt die Liste noch einmal." >&2
      return 0
    fi
    [ "$code" = 3 ] || exit 1
    gone="$(updates --forget-unsent="$missing" --sent="$SITE/gesendet.json")"   # eigene Zuweisung: Fehler brechen ab
    echo "Paket fehlt im Cockpit, Version wieder herausgenommen: ${gone//$'\n'/, }" >&2
    push_shared "Ohne Paket: ${gone//$'\n'/, }" || { echo "Der Branch $BRANCH hat sich gleichzeitig geändert. Bitte erneut laufen lassen." >&2; exit 1; }
  done
  echo "Das Cockpit nimmt die Liste nicht an (Pakete fehlen)." >&2
  exit 1
}
