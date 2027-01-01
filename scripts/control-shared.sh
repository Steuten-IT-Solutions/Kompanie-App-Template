#!/usr/bin/env bash
# Gibt eine Version des gemeinsamen Pakets für alle frei (promote) oder zieht sie zurück (withdraw); wie
# scripts/control-release.sh, nur mit der Liste im Branch „gemeinsam“ und im Cockpit (scripts/shared-lib.sh).
#
# Umgebung: wie scripts/shared-lib.sh, dazu ACTION (promote|withdraw|promote-checked), VERSION (leer bei
#   promote-checked), optional STABLE_CORE_VALUE (statt der Datei STABLE_CORE)
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
: "${REPO:?}" "${ACTION:?}" "${KOMPANIE_SIGNING_KEY:?}"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
source "$ROOT/scripts/shared-lib.sh"
fetch_shared
if [ ! -f "$SITE/updates.json" ]; then
  echo "Es gibt noch keine Version des gemeinsamen Pakets."
  [ "$ACTION" = promote-checked ] && exit 0 || exit 1
fi
: "${STATUS_URL:?}"
if [ "$ACTION" = promote-checked ]; then
  VERSION="$(updates --checked-version --stable-core="${STABLE_CORE_VALUE:-$(cat "$ROOT/STABLE_CORE" 2> /dev/null || true)}")"
  if [ -z "$VERSION" ]; then
    echo "Gemeinsames Paket: keine geprüfte Version freizugeben."
    exit 0
  fi
  ACTION=promote
fi
[[ "$ACTION" == promote || "$ACTION" == withdraw ]] || { echo "Unbekannte Aktion: $ACTION" >&2; exit 1; }
[[ "${VERSION:-}" =~ ^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}(\.[0-9]{1,6})?$ ]] || { echo "Ungültige Version: ${VERSION:-}" >&2; exit 1; }
for attempt in 1 2 3 4 5; do
  [ "$attempt" -gt 1 ] && fetch_shared
  updates --"$ACTION"="$VERSION"
  if push_shared "$ACTION $VERSION"; then
    send_shared
    exit 0
  fi
  sleep $((attempt * 3))
done
echo "Der Branch $BRANCH ließ sich nicht aktualisieren." >&2
exit 1
