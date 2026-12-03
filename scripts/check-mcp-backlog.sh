#!/usr/bin/env bash
# ADR 0007: Die Liste [offen] in api/mcp-coverage.txt (Routen ohne Werkzeug des MCP-Servers, Stand beim Einführen der
# Prüfung) darf nur kürzer werden. Eine neue Route bekommt ein Werkzeug oder eine Ausnahme mit Grund, kommt aber nie
# auf die Liste [offen]. Vergleicht mit dem Stand im Ziel-Zweig, z. B. scripts/check-mcp-backlog.sh origin/develop.
# Ohne Angabe: origin/develop.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
BASE="${1:-origin/develop}"
FILE=api/mcp-coverage.txt
cd "$ROOT"

# Zeilen unter [offen], ohne Kommentare und Leerzeilen, sortiert
open_entries() { awk '/^\[/{s=$0; next} s=="[offen]" && !/^[[:space:]]*(#|$)/{gsub(/^[[:space:]]+|[[:space:]]+$/, ""); print}' | sort -u; }

if ! BEFORE="$(git show "$BASE:$FILE" 2>/dev/null)"; then
  echo "OK: $FILE gibt es in $BASE noch nicht (Prüfung wird gerade eingeführt)."
  exit 0
fi
ADDED="$(comm -13 <(printf '%s\n' "$BEFORE" | open_entries) <(open_entries < "$FILE"))"
if [ -n "$ADDED" ]; then
  echo "$ADDED"
  echo "Fehler: Neue Zeilen unter [offen] in $FILE (siehe oben). Die Liste darf nur kürzer werden: Lege ein Werkzeug des" >&2
  echo "MCP-Servers an oder trage die Route mit Grund unter [ausgenommen] ein (docs/adr/0007-mcp-server-aktuell-halten.md)." >&2
  exit 1
fi
echo "OK: Die Liste [offen] in $FILE ist nicht länger geworden."
