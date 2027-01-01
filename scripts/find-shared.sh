#!/usr/bin/env bash
# Ist das gemeinsame Paket (config/neutral) mit dem aktuellen Stand schon im Cockpit? Ausgabe: gemeinsam=true|false (true:
# veröffentlichen). Aus .github/workflows/kompanien-abgleichen.yml. Die Liste wird hier wie in find-pending.sh nur gelesen,
# nicht geprüft; der Veröffentlichungs-Job prüft selbst noch einmal.
#
# Umgebung: REPO (Kern-Repo), STATUS_URL, REPORT_URL, SUPPORT wie beim Veröffentlichen; für Tests GIT_REMOTE.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
: "${REPO:?}"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
source "$ROOT/scripts/shared-lib.sh"
if [ -z "$UPDATES_BASE" ]; then
  echo "::notice::KOMPANIE_STATUS_URL ist leer: Das gemeinsame Paket wird nicht veröffentlicht." >&2
  echo "gemeinsam=false"
  exit 0
fi
fetch_shared
CODE="$(php "$ROOT/scripts/package.php" --code-hash)"
CONFIG_HASH="$(php "$ROOT/scripts/package.php" --config-hash --shared --kompanie="$REPO" --updates-url="${UPDATES_BASE}check" --status-url="$STATUS_URL" --report-url="${REPORT_URL:-}" --support="${SUPPORT:-}")"
if is_sent && php -r '
  $env = json_decode((string) file_get_contents($argv[1]), true);
  $list = json_decode((string) base64_decode((string) ($env["payload"] ?? ""), true), true);
  foreach ((array) ($list["versions"] ?? []) as $v) {
      if (($v["coreCode"] ?? "") === $argv[2]) {
          $same = ($v["kompanieCommit"] ?? "") === $argv[3];
          exit($same && (in_array($v["version"], (array) ($list["withdrawn"] ?? []), true) || ($v["configHash"] ?? "") === $argv[4]) ? 0 : 1);
      }
  }
  exit(1);' "$SITE/updates.json" "$CODE" "$(git -C "$ROOT" rev-parse HEAD:config/neutral)" "$CONFIG_HASH"; then
  echo "Aktuell: gemeinsames Paket" >&2
  echo "gemeinsam=false"
else
  echo "Neu zu veröffentlichen: gemeinsames Paket" >&2
  echo "gemeinsam=true"
fi
