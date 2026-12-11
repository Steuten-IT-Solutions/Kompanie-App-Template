# ADR 0008: KI-Zugang liest alles, was die Person sieht, nur in angehakten Bereichen

- Status: angenommen
- Datum: 2026-12-09
- Durchsetzung: `packages/core/tests/McpServerTest.php`, `packages/core/tests/OAuthTest.php`, `packages/core/tests/McpCoverageTest.php`

## Kontext

Bis Dezember 2026 konnte ein KI-Assistent über den MCP-Server vieles, aber nicht alles lesen; Konten und E-Mails waren
nach ADR 0007 ganz ausgenommen. Christian wollte am 09.12.2026 per KI-Assistent herausfinden, zu welchem Konto eine
Mailadresse gehört, und das ging nicht. Sein Wunsch: Der MCP-Server soll alles lesen können, und beim Verbinden soll man
per Häkchen festlegen, worauf er zugreifen darf. Konten (mit der Mailadresse des Logins) und versendete E-Mails sollen
lesbar sein, mit eigenem Häkchen (Entscheidung vom 09.12.2026).

## Entscheidung

- Jede lesende Route, die eine Person in der App nutzen kann, hat ein Werkzeug, auch Konten und versendete E-Mails. Es
  gelten immer die Rechte der Person (z. B. `view_accounts`, `view_personal`, `view_mail`), geprüft von der Route.
- Ausgenommen bleiben nur Einstellungen, Updates und Sicherungen (dort können Zugangsdaten stehen), Dateien zum
  Herunterladen und Hilfen für Formulare der App ohne eigene Daten; jeweils mit Grund in `api/mcp-coverage.txt`.
- Ändern bleibt so eingeschränkt wie in ADR 0007: kein Löschen, keine Rollen und Rechte, keine Konten ändern, keine
  E-Mails versenden, keine Einstellungen.
- Beim Verbinden hakt die Person die Bereiche an (`packages/core/src/Mcp/Areas.php`). Ein Werkzeug gehört zum Bereich
  seiner Route (`Route::$feature`); nur Routen ohne Bereich nennen ihn im Werkzeug (`accounts`, `admin`, `general`).
  `general` (eigene Daten, „wer bin ich“) gilt immer.
- Der Server muss die Bereiche bei jeder Anfrage mit Token prüfen, nicht nur in der Liste der Werkzeuge.
- Zugänge von vor den Häkchen (leere Liste) gelten für alle Bereiche.

## Folgen

- Ein neues Werkzeug braucht keinen eigenen Eintrag für die Häkchen, solange seine Route einen Bereich hat.
- ADR 0007 gilt weiter; seine Liste der Ausnahmen ist für das Lesen von Konten und E-Mails durch dieses ADR geändert.

## Durchsetzung

- `McpServerTest::testEveryToolHasAKnownArea`: Jedes Werkzeug hat einen bekannten Bereich, und einen eigenen nur bei
  Routen ohne Bereich.
- `McpServerTest::testAreasLimitToolsAndRoutes` und `testAccountsAndMailsNeedTheirArea`: Werkzeuge und Routen nicht
  angehakter Bereiche sind gesperrt.
- `OAuthTest::testAreasChosenAtConsent`: Auswahl beim Verbinden.
- `McpCoverageTest` (ADR 0007): jede Route hat ein Werkzeug oder eine Ausnahme mit Grund.
