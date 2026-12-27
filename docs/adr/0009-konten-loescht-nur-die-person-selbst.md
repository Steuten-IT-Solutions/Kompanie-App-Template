# ADR 0009: Konten löscht nur die Person selbst

- Status: angenommen
- Datum: 2026-12-26
- Durchsetzung: `packages/core/tests/FormerMembersTest.php`

## Kontext

Bis Dezember 2026 löschte die Aufbewahrungsfrist bei Ehemaligen auch Anmeldung, E-Mail-Adresse und Einstellungen; in der
eigenständigen Version war die Anmeldung schon mit dem Austritt gesperrt. Christian hat am 26.12.2026 entschieden: Konten
sollen nur durch die Person selbst gelöscht werden, nicht, weil sie ehemalig wird. Ehemalige sind danach Gäste und können
weiter Interesse an der App haben. Die Daten für die Chronik sollen auch beim Löschen des eigenen Kontos bleiben.

## Entscheidung

- Die App löscht oder sperrt kein Konto von selbst: nicht beim Austritt, nicht nach der Aufbewahrungsfrist, nicht wegen
  langer Untätigkeit. Ehemalige melden sich als Gast an.
- Die Aufbewahrungsfrist löscht nur persönliche Angaben. Es bleiben das Konto (`UserData::ACCOUNT`, Anmeldung, zweiter
  Faktor, Push-Abos) und die Chronik (`UserData::CHRONICLE`, Ämter, Listen, Ausrüstung).
- Jede Person kann ihr Konto in der App selbst löschen (`POST /me/account/delete`, mit Passwort), außer dem letzten Admin.
  Mitglieder werden dabei als ausgetreten eingetragen. Konto und persönliche Angaben fallen weg, die Chronik bleibt. Wer nie
  Mitglied war, verschwindet ganz.
- „Konto löschen“ in der Verwaltung bleibt für Wünsche der Person (z. B. wenn auch die Chronik weg soll) und für Konten, die
  es nicht geben sollte. Es löscht weiterhin alles.

## Folgen

- Neue Tabellen mit Daten einer Person gehören in `UserData` zu genau einer Gruppe: Chronik, Konto oder persönliche Angaben.
- In WordPress gehört der Benutzer der Webseite. Die App löscht nur ihre Daten; den Benutzer löscht ein Administrator dort.
- KI-Assistenten bekommen kein Werkzeug zum Löschen eines Kontos (Ausnahme in `api/mcp-coverage.txt`).

## Durchsetzung

- `FormerMembersTest`: Anmeldung nach dem Austritt, Konto nach Ablauf der Frist, Löschen des eigenen Kontos
  (`testMemberDeletesOwnAccount`, `testFormerMemberAndGuestDeleteOwnAccount`, `testLastAdminCannotDeleteOwnAccount`).
