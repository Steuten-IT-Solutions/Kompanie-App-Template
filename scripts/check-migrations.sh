#!/usr/bin/env bash
# ADR 0004: Innerhalb einer Hauptversion ändern Migrationen nur additiv (neue Tabellen, Spalten, Indizes; Spalten
# höchstens vergrößern). Nie löschen, umbenennen oder leeren, damit Zurückrollen nur den Programmcode tauscht.
# Erst eine neue Hauptversion darf das, mit einem neuen ADR, das ADR 0004 ablöst.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
FILE="$ROOT/packages/core/src/Storage/Sql/Migrations.php"
PATTERN='\bDROP[[:space:]]+(TABLE|COLUMN)\b|\bRENAME\b|\bTRUNCATE\b|\bDELETE[[:space:]]+FROM\b|\bALTER[[:space:]]+TABLE[^;]*\bDROP\b'
# Kommentarzeilen (/** … */, //, #) dürfen die Wörter nennen.
HITS=$(grep -niE "$PATTERN" "$FILE" | grep -vE '^[0-9]+:[[:space:]]*(\*|/\*|//|#)' || true)
if [ -n "$HITS" ]; then
  echo "$HITS"
  echo "Fehler: Migrationen dürfen innerhalb einer Hauptversion nichts löschen, umbenennen oder leeren (siehe oben," >&2
  echo "docs/adr/0004-migrationen-nur-additiv.md)." >&2
  exit 1
fi
echo "OK: Migrationen sind additiv."
