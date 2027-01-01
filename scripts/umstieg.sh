#!/usr/bin/env bash
# Bekommt diese Kompanie ihre Umstiegsversion auf das gemeinsame Paket (ADR 0014)? Dann gibt das Skript das Kern-Repo aus
# (für scripts/package.php --bridge), sonst nichts.
#   scripts/umstieg.sh Organisation/Name
#
# Umgebung: UMSTIEG (Variable KOMPANIE_UMSTIEG des Kern-Repos): eine Kompanie je Zeile, Name des Kompanie-Repos mit oder
#   ohne Organisation; leere Zeilen und Zeilen mit # am Anfang zählen nicht. Leer: niemand steigt um. CORE_REPO: Kern-Repo.
# Ein Fehler im Aufbau bricht ab, statt eine Kompanie still auszulassen.
set -euo pipefail
NAME="${1:?Aufruf: scripts/umstieg.sh Organisation/Name}"
NAME="${NAME##*/}"
FOUND=""
while IFS= read -r line; do
  line="$(sed 's/^[[:space:]]*//; s/[[:space:]]*$//' <<< "$line")"
  [[ -z "$line" || "$line" == \#* ]] && continue
  if ! [[ "$line" =~ ^([A-Za-z0-9._-]+/)?[A-Za-z0-9._-]+$ ]]; then
    echo "::error::Variable KOMPANIE_UMSTIEG: erwartet ein Kompanie-Repo je Zeile, gefunden „$line“." >&2
    exit 1
  fi
  line="${line##*/}"
  [ "${line,,}" = "${NAME,,}" ] && FOUND=1
done <<< "${UMSTIEG:-}"
if [ -n "$FOUND" ]; then
  echo "${CORE_REPO:?CORE_REPO fehlt}"
fi
