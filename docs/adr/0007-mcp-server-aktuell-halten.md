# ADR 0007: MCP-Server mit den Funktionen der App aktuell halten

- Status: angenommen
- Datum: 2026-12-02
- Durchsetzung: `packages/core/tests/McpCoverageTest.php`, `scripts/check-mcp-backlog.sh`, Punkt in der Pull-Request-Vorlage

## Kontext

Seit Version 0.13 hat jede App einen MCP-Server (`POST /mcp`, `packages/core/src/Mcp/`), über den ein KI-Assistent im
Namen einer Person mit ihren Rechten arbeitet. Jedes Werkzeug ruft genau eine Route der API auf. Kommt in der App eine
Funktion hinzu oder ändert sich eine, merkt das niemand am MCP-Server, wenn es keiner prüft. Der Assistent könnte dann
weniger, als die App kann, oder ein Werkzeug passt nicht mehr zur Route.

## Entscheidung

- Jede Route der API hat ein Werkzeug des MCP-Servers (`packages/core/src/Mcp/Tools.php`) oder ist in
  `api/mcp-coverage.txt` unter `[ausgenommen]` mit Grund bewusst ausgenommen.
- Bewusst ausgenommen sind (Entscheidungen zum MCP-Server vom 22.11.2026): Löschen, Rollen und Rechte, Konten und
  Passwörter, E-Mails, Einstellungen, Updates und Sicherungen. Dazu kommt, was technisch nicht passt: Anmeldung, der
  KI-Zugang selbst, Push-Abos eines Geräts und das Hochladen oder Einlesen von Dateien.
  Seit ADR 0008 (09.12.2026) dürfen Konten und versendete E-Mails gelesen werden, nur in angehakten Bereichen.
- Eine neue Ausnahme ist eine Entscheidung: Sie steht mit Grund in der Datei und wird im Pull Request genannt.
- Routen, die es beim Einführen der Prüfung schon ohne Werkzeug gab, stehen unter `[offen]`. Diese Liste wird nur
  kürzer: Wer ein Werkzeug ergänzt, streicht die Zeile. Eine neue Route kommt nie auf diese Liste.
- Ändert sich eine Route, die ein Werkzeug hat (neue oder geänderte Felder, andere Bedeutung), passt derselbe Pull
  Request das Werkzeug an: Beschreibung, Eingabeschema und Tests in `packages/core/tests/McpServerTest.php`.

## Folgen

- Jede neue Funktion der App ist entweder sofort auch für KI-Assistenten da oder bewusst nicht. Beides ist sichtbar.
- Ein Werkzeug prüft keine Rechte selbst; das macht die Route. Neue Werkzeuge brauchen deshalb keine eigene
  Rechteprüfung, aber einen Test.

## Durchsetzung

- `packages/core/tests/McpCoverageTest.php` (CI-Job `php`) schlägt fehl, wenn eine Route weder ein Werkzeug noch eine
  Ausnahme hat und nicht unter `[offen]` steht, wenn eine Zeile unter `[offen]` schon ein Werkzeug hat oder die Route
  nicht mehr gibt, wenn eine Ausnahme auf keine Route mehr passt, wenn ein Werkzeug eine ausgenommene Route aufruft
  (Widerspruch zur Entscheidung) und wenn ein Werkzeug eine Route aufruft, die es nicht gibt.
- `scripts/check-mcp-backlog.sh` (CI-Job `checks`, bei Pull Requests) schlägt fehl, wenn die Liste `[offen]` länger
  wird als im Ziel-Zweig.
- Dass ein Werkzeug nach einer Änderung an seiner Route noch passt, lässt sich nicht vollständig automatisch prüfen:
  Dafür gibt es den Punkt in der Pull-Request-Vorlage.
