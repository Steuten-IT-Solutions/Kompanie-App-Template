#!/usr/bin/env bash
# Tests des Changelogs: Prüfung von CHANGELOG.md, Prüfung zum Release und Ausgabe für die App.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
T="$(mktemp -d "${TMPDIR:-/tmp}/kompanie-changelog.XXXXXX")"
trap 'rm -rf "$T"' EXIT
cd "$ROOT"
pass=0
ok() { echo "  ok   $1"; pass=$((pass + 1)); }
fail() { echo "  FAIL $1"; exit 1; }
check() { php scripts/changelog.php --check --src="$T/$1" "${@:2}" 2>&1; }

php scripts/changelog.php --check > /dev/null && ok "CHANGELOG.md ist gültig" || fail "Prüfung: $(php scripts/changelog.php --check 2>&1)"

# Gültiges Beispiel
cat > "$T/gut.md" <<'MD'
# Changelog
Einleitung mit [Link](https://example.org).

## [Unveröffentlicht]

## [1.2.0] – 2026-11-03
### Neu
- **Fett**: und `Code` <script>alert(1)</script>
  mit Fortsetzung
- **Verweise**: [Verweis](https://example.org) und [kein Verweis](javascript:alert)
- **Titel mit [Weg](app:einstellungen/rollen) <b>**: Unter [Einstellungen → Rollen](app:einstellungen/rollen) und [Verwaltung →
  Einrichtungen → Ämter](app:verwaltung/aemter) etwas Neues
### Behoben
- **Etwas behoben**: Etwas

## [1.1.0] - 2026-11-01
### Geändert
- **Anders**: Anders
MD
OUT="$(check gut.md --version=1.2.0)" || fail "Gültiges Beispiel abgelehnt: $OUT"
OUT="$(check gut.md --version=1.2.0 --require-version)" || fail "Release mit passender Version abgelehnt: $OUT"
ok "Gültiges Changelog wird angenommen, auch zum Release"

# Fehler werden erkannt
cat > "$T/kaputt.md" <<'MD'
# Changelog

## [1.0.0] – 2026-10-01
### Neu
- Älter oben

## [Unveröffentlicht]

## [1.1.0] – 2026-02-30
### Verbessert
- Unbekannter Unterabschnitt
### Behoben

## [1.1.0] – 2026-10-02
Text ohne Unterabschnitt
#### Zu tief
### Neu
Kein Listenpunkt
- **Hilfe**: [Hilfe](seite:kalender)
- Ohne Titel
- **Titel ohne Doppelpunkt** danach

## [2.0] – 2026-10-03
MD
OUT="$(check kaputt.md --version=1.1.0 || true)"
for want in '[Unveröffentlicht] muss der erste Abschnitt sein' 'Abschnitt [Unveröffentlicht] fehlt' 'ungültiges Datum 2026-02-30' 'unbekannter Unterabschnitt „Verbessert“' '„### Behoben“ in [1.1.0] hat keine Einträge' 'Eintrag ohne Unterabschnitt' 'nur Überschriften mit ## und ###' 'Einträge als Liste mit „- “' 'Verweise auf Handbuchseiten (seite:)' 'muss „## [Unveröffentlicht]“ oder „## [x.y.z] – JJJJ-MM-TT“ sein' '[1.1.0] muss älter sein als [1.1.0] darüber' '[1.1.0] muss älter sein als [1.0.0] darüber' 'Zeile 20: Eintrag ohne Titel' 'Zeile 21: Eintrag ohne Titel'; do
  grep -qF "$want" <<< "$OUT" || fail "Fehler nicht erkannt: $want – $OUT"
done
grep -qF 'Zeile 19: Eintrag ohne Titel' <<< "$OUT" && fail "Eintrag mit Titel abgelehnt: $OUT"
ok "Reihenfolge, doppelte Versionen, Datum, Unterabschnitte, leere Abschnitte, Verweise und Einträge ohne Titel werden gemeldet"

printf '# Changelog\n\n## [Unveröffentlicht]\n\n## [1.3.0] – 2026-11-05\n### Neu\n- Zu früh\n\n## [1.2.0] – 2026-11-06\n### Neu\n- Datum später\n' > "$T/zukunft.md"
OUT="$(check zukunft.md --version=1.2.0 || true)"
grep -qF '[1.3.0] ist neuer als die Kern-Version 1.2.0' <<< "$OUT" || fail "Version über VERSION nicht erkannt: $OUT"
grep -qF 'Datum von [1.2.0] liegt nach dem der neueren Version [1.3.0]' <<< "$OUT" || fail "Datum nach der neueren Version nicht erkannt: $OUT"
ok "Version über der Kern-Version und Datum nach einer neueren Version werden gemeldet"

# Zum Release: Abschnitt zur Version aus VERSION, „Unveröffentlicht“ leer
OUT="$(check gut.md --version=1.3.0 --require-version || true)"
grep -qF 'Für die Kern-Version 1.3.0 (Datei VERSION) fehlt der Abschnitt' <<< "$OUT" || fail "Fehlende Version nicht erkannt: $OUT"
check gut.md --version=1.3.0 > /dev/null || fail "Ohne --require-version darf die neue Version noch fehlen"
sed 's/^## \[Unveröffentlicht\]$/## [Unveröffentlicht]\n### Neu\n- **Noch offen**: Noch offen/' "$T/gut.md" > "$T/offen.md"
check offen.md --version=1.2.0 > /dev/null || fail "Einträge unter Unveröffentlicht ohne --require-version abgelehnt"
OUT="$(check offen.md --version=1.2.0 --require-version || true)"
grep -qF '[Unveröffentlicht] ist nicht leer' <<< "$OUT" || fail "Nicht leeres Unveröffentlicht zum Release nicht erkannt: $OUT"
ok "Zum Release: fehlender Abschnitt zur Kern-Version und nicht leeres „Unveröffentlicht“ werden gemeldet"

# Wege in der App als Verweis (app:…), nicht nur als Text
cat > "$T/wege.md" <<'MD'
# Changelog

## [Unveröffentlicht]
### Neu
- Unter *Einstellungen → Navigation* etwas
- Lange Zeile mit *Verwaltung →
  Einrichtungen → Ämter* über zwei Zeilen
- Verweis [falsch](app:#/einstellungen) und [leer](app:)
- Richtig: [Einstellungen → Rollen](app:einstellungen/rollen), nur *Einstellungen* kursiv geht
MD
OUT="$(check wege.md --version=1.2.0 || true)"
for want in 'Eintrag in Zeile 5: „Einstellungen → Navigation“ als Verweis in die App schreiben' 'Eintrag in Zeile 6: „Verwaltung → Einrichtungen → Ämter“ als Verweis' 'Eintrag in Zeile 8: ungültiger Verweis „app:#/einstellungen“' 'Eintrag in Zeile 8: ungültiger Verweis „app:“'; do
  grep -qF "$want" <<< "$OUT" || fail "Fehler nicht erkannt: $want – $OUT"
done
[ "$(grep -c 'Eintrag in Zeile' <<< "$OUT")" = 4 ] || fail "Richtiger Verweis abgelehnt: $OUT"
ok "Wege nur als Text und ungültige Verweise in die App werden gemeldet"

if php scripts/changelog.php --app="$T/x.json" --src="$T/kaputt.md" --version=1.1.0 2> /dev/null; then fail "Fehlerhaftes Changelog ausgegeben"; fi
[ ! -e "$T/x.json" ] || fail "Datei trotz Fehler geschrieben"
ok "Fehlerhaftes Changelog wird nicht ausgegeben"

# Ausgabe für die App
php scripts/changelog.php --app="$T/gut.json" --src="$T/gut.md" --version=1.2.0 > /dev/null
php scripts/changelog.php --app="$T/offen.json" --src="$T/offen.md" --version=1.2.0 > /dev/null
printf '# Changelog\n\n## [Unveröffentlicht]\n### Neu\n- **Fett**: und `Code` <script>alert(1)</script> mit Fortsetzung\n\n## [1.3.0] – 2026-11-05\n### Neu\n- **Fett**: und `Code`\n  <script>alert(1)</script>   mit Fortsetzung\n\n## [1.2.0] – 2026-11-03\n### Neu\n- **Fett**: und `Code` <script>alert(1)</script>\n  mit Fortsetzung\n' > "$T/gleich.md"
php scripts/changelog.php --app="$T/gleich.json" --src="$T/gleich.md" --version=1.3.0 > /dev/null
php -r '
$d = json_decode(file_get_contents($argv[1]), true);
$o = json_decode(file_get_contents($argv[2]), true);
$fail = static function (string $m) { fwrite(STDERR, $m . "\n"); exit(1); };
if (array_column($d["versionen"], "version") !== ["1.2.0", "1.1.0"]) $fail("Versionen: " . json_encode($d["versionen"]));
if ($d["versionen"][1]["datum"] !== "2026-11-01") $fail("Datum fehlt");
if ($d["unveroeffentlicht"] !== null) $fail("Leeres Unveröffentlicht muss null sein");
$v = $d["versionen"][0]["abschnitte"];
if (array_column($v, "art") !== ["Neu", "Behoben"]) $fail("Unterabschnitte: " . json_encode($v));
if (count($v[0]["eintraege"]) !== 3) $fail("Einträge: " . json_encode($v[0]));
$h = implode("\n", array_column($v[0]["eintraege"], "html"));
foreach (["<strong>Fett</strong>", "<code>Code</code>", "&lt;script&gt;", "mit Fortsetzung", "<a href=\"https://example.org\"", "kein Verweis", "<a href=\"#/einstellungen/rollen\">Einstellungen → Rollen</a>", "<a href=\"#/verwaltung/aemter\">Verwaltung → Einrichtungen → Ämter</a>"] as $w) {
    if (!str_contains($h, $w)) $fail("HTML ohne $w: $h");
}
// Titel: der fette Anfang ohne Sternchen und Doppelpunkt, maskiert, Wege als Verweis
$t = array_column($v[0]["eintraege"], "titel");
if ($t[0] !== "Fett" || $t[1] !== "Verweise" || $t[2] !== "Titel mit <a href=\"#/einstellungen/rollen\">Weg</a> &lt;b&gt;") $fail("Titel: " . json_encode($t));
if (str_contains($h, "<script") || str_contains($h, "javascript:") || str_contains($h, "<li>") || str_contains($h, "<ul>")) $fail("HTML nicht sauber: $h");
// Kennungen: aus dem Text, gleich bei gleichem Text unabhängig vom Zeilenumbruch, gleiche Texte -2 ab der älteren Version
$id = $v[0]["eintraege"][0]["id"];
if (!preg_match("/^e[0-9a-f]{8}$/", $id)) $fail("Kennung: $id");
$o0 = $o["unveroeffentlicht"][0]["eintraege"][0];
if (!str_contains($o0["html"], "Noch offen")) $fail("Unveröffentlicht fehlt");
if (!preg_match("/^e[0-9a-f]{8}$/", $o0["id"])) $fail("Kennung Unveröffentlicht: " . $o0["id"]);
$g = json_decode(file_get_contents($argv[3]), true);
$a = $g["versionen"][0]["abschnitte"][0]["eintraege"][0]["id"];
$b = $g["versionen"][1]["abschnitte"][0]["eintraege"][0]["id"];
$c = $g["unveroeffentlicht"][0]["eintraege"][0]["id"];
if ($b !== $id || $a !== "$id-2" || $c !== "$id-3") $fail("Gleiche Texte: $c $a $b (erwartet $id-3 $id-2 $id)");
' "$T/gut.json" "$T/offen.json" "$T/gleich.json" || fail "Ausgabe für die App"
ok "Ausgabe für die App: Versionen, Datum, Unterabschnitte, maskiertes HTML, nur https-Verweise und Verweise in die App, Unveröffentlicht, Kennungen je Eintrag"

# Kennungen im echten Changelog: eindeutig und in der Form, die die App als Link annimmt (src/changelogFocus.ts)
php scripts/changelog.php --app="$T/echt.json" > /dev/null
php -r '
$d = json_decode(file_get_contents($argv[1]), true);
$ids = [];
foreach ([...array_merge(...array_column($d["versionen"], "abschnitte")), ...($d["unveroeffentlicht"] ?? [])] as $a) {
    foreach ($a["eintraege"] as $e) $ids[] = $e["id"];
}
if (!$ids) { fwrite(STDERR, "keine Einträge\n"); exit(1); }
if (count(array_unique($ids)) !== count($ids)) { fwrite(STDERR, "doppelte Kennungen\n"); exit(1); }
foreach ($ids as $id) if (!preg_match("/^e[0-9a-f]{8}(-\\d+)?$/", $id)) { fwrite(STDERR, "Kennung $id\n"); exit(1); }
' "$T/echt.json" || fail "Kennungen in CHANGELOG.md"
ok "Kennungen in CHANGELOG.md sind eindeutig"

echo
echo "$pass bestanden, 0 fehlgeschlagen"
