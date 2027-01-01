#!/usr/bin/env bash
# Findet Kompanie-Repos, deren aktueller Stand (Commit auf main und Programmcode des Kerns) noch nicht
# veröffentlicht ist (aus .github/workflows/kompanien-abgleichen.yml). Ausgabe: repos=["Org/Name", …]
#
# Umgebung: GH_TOKEN (nur Lesen), WARTUNG (Variable KOMPANIE_WARTUNG, siehe scripts/wartung.php), optional ONLY
#   (nur dieses Repo), ORG (Standard Steuten-IT-Solutions),
#   UMSTIEG (Variable KOMPANIE_UMSTIEG) und CORE_REPO (siehe scripts/umstieg.sh),
#   ANGEBOT (Variable KOMPANIE_ANGEBOT, siehe scripts/angebot.php), STATUS_URL, REPORT_URL und SUPPORT wie beim Veröffentlichen (gehen in die Prüfsumme der Paket-Konfiguration ein).
# Die Update-Liste wird hier nur gelesen, nicht geprüft: Sie entscheidet nur, ob ein Lauf nötig ist;
# der Veröffentlichungs-Job prüft selbst noch einmal (mit Signatur) und tut nichts doppelt.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
export ORG="${ORG:-Steuten-IT-Solutions}"   # auch für kompanien.sh
export GIT_TERMINAL_PROMPT=0   # nicht nach Zugangsdaten fragen (gelöschtes oder privates Repo)
CODE="$(php "$ROOT/scripts/package.php" --code-hash)"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

# Kompanien mit laufendem Wartungsabo (bei ONLY nur dieses Repo, wenn seine Wartung läuft)
REPOS="$("$ROOT/scripts/kompanien.sh")"   # eigene Zuweisung: Fehler brechen ab

PENDING=()
while IFS= read -r repo; do
  [ -z "$repo" ] && continue
  [[ "$repo" =~ ^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$ ]] || { echo "Übersprungen (Name): $repo" >&2; continue; }
  # Ein nicht erreichbares Repo überspringen, nicht die ganze Suche abbrechen.
  sha="$(git ls-remote "https://github.com/$repo.git" refs/heads/main 2> /dev/null | cut -f1)" || sha=""
  if [ -z "$sha" ]; then
    echo "Übersprungen (main nicht erreichbar): $repo" >&2
    continue
  fi
  OFFER="$(php "$ROOT/scripts/angebot.php" --offer="$repo")"   # eigene Zuweisung: Fehler brechen ab
  BRIDGE="$("$ROOT/scripts/umstieg.sh" "$repo")"   # eigene Zuweisung: Fehler brechen ab
  CONFIG_HASH="$(php "$ROOT/scripts/package.php" --config-hash --kompanie="$repo" --status-url="${STATUS_URL:-}" --report-url="${REPORT_URL:-}" --support="${SUPPORT:-}" --offer="$OFFER" ${BRIDGE:+"--bridge=$BRIDGE"})"   # eigene Zuweisung: Fehler brechen ab
  # Liste als Datei (kann über 100 KB groß sein, zu groß für ein Argument)
  curl -fsSL --max-time 20 -o "$WORK/list.json" "https://raw.githubusercontent.com/$repo/gh-pages/updates.json" 2> /dev/null || echo '{}' > "$WORK/list.json"
  latest="$(php -r '
    $env = json_decode((string) file_get_contents($argv[1]), true);
    $list = is_array($env) ? json_decode((string) base64_decode((string) ($env["payload"] ?? ""), true), true) : null;
    // Je Programmcode zählt nur dessen neueste Version (wie updates.php --find): So stören sich Versionen von
    // develop (early) und main nicht gegenseitig, und ein Revert des Kompanie-Repos ist trotzdem ein neuer Stand.
    $e = null;
    foreach ((array) ($list["versions"] ?? []) as $v) {
        if (is_array($v) && ($v["coreCode"] ?? "") === $argv[3]) { $e = $v; break; }
    }
    $same = is_array($e) && ($e["kompanieCommit"] ?? "") === $argv[2] && ($e["coreCode"] ?? "") === $argv[3] && preg_match("/^[0-9.]+$/", (string) $e["version"]);
    // Zurückgezogener Stand: nicht neu veröffentlichen (wie updates.php --find), auch bei anderer Konfiguration;
    // „-“ heißt: aktuell, ohne die Prüfung auf ein öffentliches Release (ein Entwurf darf es hier bleiben).
    if ($same && in_array($e["version"], (array) ($list["withdrawn"] ?? []), true)) {
        echo "-";
    } elseif ($same && ($e["configHash"] ?? "") === $argv[4]) {
        echo $e["version"];
    }
  ' "$WORK/list.json" "$sha" "$CODE" "$CONFIG_HASH")"
  # Steht der Stand in der Liste, muss sein Release auch öffentlich sein (ein Lauf kann nach dem Eintrag in
  # die Liste, aber vor dem Veröffentlichen des Entwurfs abgebrochen sein; der nächste Lauf holt das nach).
  if [ "$latest" = - ] || { [ -n "$latest" ] && curl -fsIL --max-time 20 -o /dev/null "https://github.com/$repo/releases/download/v$latest/release.json"; }; then
    echo "Aktuell: $repo" >&2
  else
    echo "Neu zu veröffentlichen: $repo" >&2
    PENDING+=("$repo")
  fi
done <<< "$REPOS"

printf 'repos=%s\n' "$(php -r 'echo json_encode(array_slice($argv, 1), JSON_UNESCAPED_SLASHES);' -- "${PENDING[@]}")"
