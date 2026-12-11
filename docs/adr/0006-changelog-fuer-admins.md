# ADR 0006: Changelog für jede Änderung, die Nutzer merken

- Status: angenommen
- Datum: 2026-12-02
- Durchsetzung: `tests/changelog/run-tests.sh`, Punkt in der Pull-Request-Vorlage

## Kontext

Admins sehen in der App unter „Was ist neu“, was sich mit ihrer Version ändert. Das funktioniert nur, wenn jede
Änderung dort steht. Die Regel steht schon in `CHANGELOG.md` und `docs/RELEASE.md` und ist hier festgehalten.

## Entscheidung

- Jeder Pull Request nach `develop`, der für Nutzer etwas ändert, ergänzt `CHANGELOG.md` unter `[Unveröffentlicht]` im
  passenden Unterabschnitt (`Neu`, `Geändert`, `Behoben`, `Entfernt`, `Sicherheit`), in Worten für Admins.
- Interne Änderungen (Tests, CI, Werkzeuge zum Veröffentlichen) kommen nicht ins Changelog.
- Wege in der App stehen als Verweis `app:…`.

## Folgen

- Ein Release `develop → main` geht nur mit einem Abschnitt zur neuen Version.

## Durchsetzung

`tests/changelog/run-tests.sh` (CI-Job `checks`) prüft Aufbau und Verweise; vor einem Release prüft
`scripts/changelog.php --check --require-version`, dass es den Abschnitt zur Version gibt. Ob ein Pull Request einen
Eintrag braucht, entscheidet der Pull Request selbst (Punkt in der Vorlage).
