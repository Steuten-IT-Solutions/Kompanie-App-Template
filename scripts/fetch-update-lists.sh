#!/usr/bin/env bash
# Holt die Update-Listen der anderen Kompanien mit laufender Wartung (scripts/kompanien.sh) in einen Ordner, damit
# derselbe Programmcode überall dieselbe Versionsnummer bekommt (scripts/updates.php --next-version --others):
#   scripts/fetch-update-lists.sh ausgabe-ordner
#
# Umgebung: GH_TOKEN (nur Lesen), WARTUNG (Inhalt von KOMPANIE_WARTUNG), REPO (diese Kompanie, wird ausgelassen),
#   optional ORG. Eine nicht erreichbare Liste wird mit Warnung ausgelassen. Die Signatur prüft updates.php.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="${1:?Aufruf: scripts/fetch-update-lists.sh ausgabe-ordner}"
export GIT_TERMINAL_PROMPT=0
rm -rf "$OUT" && mkdir -p "$OUT"
REPOS="$("$ROOT/scripts/kompanien.sh")"   # eigene Zuweisung: Fehler brechen ab
while IFS= read -r repo; do
  [ -z "$repo" ] || [ "$repo" = "${REPO:-}" ] && continue
  [[ "$repo" =~ ^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$ ]] || { echo "Übersprungen (Name): $repo" >&2; continue; }
  # Über den Commit statt den Branch: raw.githubusercontent.com liefert für den Branch minutenlang den alten Stand.
  sha="$(git ls-remote "https://github.com/$repo.git" refs/heads/gh-pages 2> /dev/null | cut -f1)" || sha=""
  file="$OUT/${repo#*/}.json"
  if [ -n "$sha" ] && curl -fsSL --retry 3 --max-time 20 -o "$file" "https://raw.githubusercontent.com/$repo/$sha/updates.json"; then
    echo "Update-Liste: $repo" >&2
  else
    rm -f "$file"
    echo "::warning::Update-Liste von $repo nicht erreichbar; sie zählt für die Versionsnummer nicht mit." >&2
  fi
done <<< "$REPOS"
