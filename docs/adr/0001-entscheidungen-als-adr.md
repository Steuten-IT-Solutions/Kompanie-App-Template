# ADR 0001: Entscheidungen als ADR festhalten und prüfen

- Status: angenommen
- Datum: 2026-12-02
- Durchsetzung: `scripts/check-adr.php`

## Kontext

Viele Regeln für den Kern standen bisher verteilt in Projektanweisungen, Kommentaren, `docs/ARCHITEKTUR.md` und der
Pull-Request-Vorlage. Wer eine Änderung macht (auch ein KI-Assistent in einer neuen Sitzung), kennt die früheren
Entscheidungen nicht immer und kann sie so versehentlich brechen.

## Entscheidung

- Dauerhafte Entscheidungen für den Kern stehen als Architecture Decision Record (ADR) in `docs/adr/`, eine Datei je
  Entscheidung, nummeriert, nach [0000-vorlage.md](0000-vorlage.md), mit einer Zeile in [README.md](README.md).
- Jedes ADR nennt unter „Durchsetzung“, wie die Entscheidung geprüft wird. Wo es geht, prüft ein Skript oder Test in
  der CI automatisch und verweist in der Fehlermeldung auf das ADR. Was sich nicht automatisch prüfen lässt, steht als
  Punkt in der Pull-Request-Vorlage.
- Wer eine Entscheidung ändern will, schreibt ein neues ADR, das das alte ablöst. Eine Prüfung wird nicht abgeschaltet
  oder umgangen, nur weil sie gerade im Weg ist.

## Folgen

- Vor einer Änderung am Kern `docs/adr/README.md` lesen; `CLAUDE.md` weist KI-Assistenten darauf hin.
- Eine neue Entscheidung kostet eine kurze Datei und, wenn möglich, eine Prüfung.

## Durchsetzung

`scripts/check-adr.php` (CI-Job `checks`) prüft, dass jedes ADR Titel mit passender Nummer, Status, Datum und
Durchsetzung hat, dass die Liste in `README.md` jedes ADR mit Titel und Status nennt und dass jedes Skript und jeder
Test, den ein ADR unter „Durchsetzung“ nennt, existiert.
