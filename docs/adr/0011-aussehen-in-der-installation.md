# ADR 0011: Das Aussehen steht in der Installation

- Status: angenommen
- Datum: 2026-12-31
- Durchsetzung: `packages/core/tests/BrandingTest.php`, `packages/core/tests/ThemeTest.php`

## Kontext

Bisher kommen Name, Texte, Farben, Schrift und Logo nur aus dem Repo der Kompanie und werden beim Bauen in das Paket
gelegt (ADR 0002). Darum braucht jede Kompanie ein eigenes Repo und ein eigenes Paket. Christian hat am 30. und 31.12.2026
entschieden, die Kompanie-Repos durch ein Paket für alle zu ersetzen. Admins der Kompanie ändern das Aussehen selbst, ohne
Freigabe durch uns.

## Entscheidung

- Name, Texte, Farben, Schrift und Logo lassen sich unter Einstellungen → Aussehen festlegen (Recht `manage_settings`). Sie
  stehen in der Datenbank der Installation und gehören zur Sicherung.
- Angaben der Installation gehen vor denen aus dem Paket (`kompanie.json`). Was nicht eingetragen ist, gilt weiter wie im
  Paket. Ein Update ändert eigene Angaben nie.
- Die dunkle Darstellung berechnet die App aus den hellen Farben. Der Admin kann sie stattdessen selbst festlegen, dann immer
  alle fünf Grundfarben (Haupt-, Akzent-, Hintergrundfarbe, Karten, Schrift).
- Das ganze Aussehen lässt sich als Variante speichern und wieder auswählen. Eine Variante hält nur eigene Angaben fest; was
  darin fehlt, kommt auch später aus dem Paket.
- Das gilt nur für die eigenständige Version. Im bisherigen WordPress-Plugin bleibt es bei `kompanie.json`.
- Der Kern bleibt neutral: ADR 0002 gilt weiter, bis auf den Satz, dass Branding nur aus dem Repo der Kompanie kommt.
- Farben, mit denen Text nicht lesbar wäre, lehnt der Server ab, wie der Build.

## Folgen

- Die Farbberechnung gibt es zweimal: beim Bauen und in der Vorschau in JavaScript (`packages/branding/theme.mjs`), auf dem
  Server in PHP (`packages/core/src/Config/Theme.php`). Beide müssen gleich rechnen.
- Die Maße der App-Symbole stehen einmal in `packages/branding/icon-geometry.mjs`, für Build und Browser.
- Neue Stellen, die Name, Farbe oder Logo zeigen, nehmen sie aus `KompanieConfig`, `BrandingService` (Server) oder
  `generated/brand` und `logo.ts` (App), nie direkt aus den Dateien des Builds.

## Durchsetzung

- `packages/core/tests/BrandingTest.php`: Eigene Angaben gehen vor, nur eigenständig, nur mit Recht, nur gültige Werte.
- `packages/core/tests/ThemeTest.php` und `packages/branding/test/branding.test.mjs`: PHP und JavaScript rechnen an
  denselben Beispielen (`packages/branding/test/theme-fixtures.json`) dieselben Farben aus.
